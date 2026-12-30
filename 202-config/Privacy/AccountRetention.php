<?php

declare(strict_types=1);

namespace Prosper202\Privacy;

use Prosper202\Attribution\AttributionStore;
use Prosper202\Click\ClickDeletion;
use Prosper202\Click\ClickRetention;
use Prosper202\Click\MysqlClickRepository;
use Prosper202\DataEngine\IpAddressSql;
use Prosper202\Database\Connection;
use Prosper202\Delivery\Outbox;
use Prosper202\Http\StoredVisitorIp;
use Prosper202\Identity\IdentityGraph;
use Prosper202\InboundLog\InboundReplay;
use Prosper202\Report\RollupDirty;
use Prosper202\Repository\Mysql\MysqlLocationRepository;

/**
 * Carries out each account's retention windows (RetentionWindows), hourly:
 *
 *  - clicks: as the install's own retention deletes them (ClickRetention).
 *    The conversions window counts here too, so a conversion never outlives
 *    its window because its click was kept, nor goes while reports still
 *    count the click.
 *  - conversions: the ledger row, its attribution, deliveries, postbacks and
 *    goal rows, once its click is gone. The customer's revenue in LTV is the
 *    customer's record and stays.
 *  - IP addresses: a click's and a conversion's address is shortened as the
 *    masking switch shortens one, and the conversion's user agent removed.
 *  - identity: the identity-graph rows of the account's older clicks.
 *  - webhooks: finished deliveries, whose payloads name customers.
 *
 * Each batch is one transaction and leaves the selection, so what a deadline
 * or a failure leaves is taken next hour. One account's failure, or one
 * window's, is reported and the rest go on.
 */
final class AccountRetention
{
    public const RUN_SECONDS = 60;
    private const BATCH = 500;
    /** What a conversion stores where a visitor's user agent would be. */
    private const MARKERS = ['subid-upload', 'revenue-upload', InboundReplay::USER_AGENT];

    public function __construct(private readonly Connection $conn, private readonly int $batch = self::BATCH)
    {
    }

    /**
     * @return array{done: array<string, int>, errors: list<string>, complete: bool} rows (or clicks) removed or shortened per window
     */
    public function run(int $now, float $deadline): array
    {
        $done = array_fill_keys(array_keys(RetentionWindows::SHORTEST), 0);
        $errors = [];
        $complete = true;
        foreach ($this->accounts() as $row) {
            $user = (int) $row['user_id'];
            foreach (array_keys(RetentionWindows::SHORTEST) as $column) {
                try {
                    $days = $this->window($column, $row);
                    if ($days === 0) {
                        continue;
                    }
                    $cutoff = ClickRetention::cutoff($days, $now);
                    do {
                        if (microtime(true) >= $deadline) {
                            $complete = false;
                            break 3;
                        }
                        [$n, $more] = match ($column) {
                            RetentionWindows::CLICKS => $this->clicks($user, $cutoff),
                            RetentionWindows::CONVERSIONS => $this->conversions($user, $cutoff),
                            RetentionWindows::IPS => $this->addresses($user, $cutoff),
                            RetentionWindows::IDENTITY => $this->identity($user, $cutoff),
                            RetentionWindows::WEBHOOKS => $this->webhooks($user, $cutoff),
                        };
                        $done[$column] += $n;
                    } while ($more);
                } catch (\Throwable $e) {
                    $errors[] = "account $user, $column: " . $e->getMessage();
                }
            }
        }

        return ['done' => $done, 'errors' => $errors, 'complete' => $complete && $errors === []];
    }

    /** @param array<string, mixed> $row */
    private function window(string $column, array $row): int
    {
        $days = RetentionWindows::fromStored($column, $row[$column] ?? null);
        if ($column === RetentionWindows::CLICKS) {
            $conversions = RetentionWindows::fromStored(RetentionWindows::CONVERSIONS, $row[RetentionWindows::CONVERSIONS] ?? null);
            $days = min(array_filter([$days, $conversions]) ?: [0]);
        }

        return $days;
    }

    /** @return list<array<string, mixed>> the accounts that set a window; none before the 1.9.83 upgrade */
    private function accounts(): array
    {
        $columns = array_keys(RetentionWindows::SHORTEST);
        try {
            return $this->conn->fetchAll($this->conn->prepareWrite('SELECT user_id, ' . implode(', ', $columns)
                . ' FROM 202_users_pref WHERE ' . implode(' + ', $columns) . ' > 0 ORDER BY user_id'));
        } catch (\RuntimeException $e) {
            for ($current = $e; $current !== null; $current = $current->getPrevious()) {
                if (Connection::isMysqlError($current, 1054, '')) {
                    return [];
                }
            }
            throw $e;
        }
    }

    // Each of these takes one batch: how many it changed, and whether to ask again.

    /** @return array{int, bool} */
    private function clicks(int $user, int $cutoff): array
    {
        $n = (new ClickRetention($this->conn))->deleteBatchOfAccount($user, $cutoff, $this->batch);

        return [$n, $n > 0];
    }

    /** @return array{int, bool} */
    private function addresses(int $user, int $cutoff): array
    {
        [$clicks, $moreClicks] = $this->clickAddresses($user, $cutoff);
        $conversions = $this->conversionAddresses($user, $cutoff);

        return [$clicks + $conversions, $moreClicks || $conversions > 0];
    }

    /** @return array{int, bool} */
    private function conversions(int $user, int $cutoff): array
    {
        // The newest row stays: an emptied AUTO_INCREMENT table can start its
        // ids again, and LTV's revenue still names the old ones.
        $newest = $this->conn->fetchOne($this->conn->prepareWrite('SELECT MAX(conv_id) AS newest FROM 202_conversion_logs'));
        $stmt = $this->conn->prepareWrite(
            'SELECT cl.conv_id, cl.click_id FROM 202_conversion_logs AS cl WHERE cl.user_id = ? AND cl.conv_time < ?'
            . ' AND cl.conv_id < ?'
            . ' AND NOT EXISTS (SELECT 1 FROM 202_clicks AS c WHERE c.click_id = cl.click_id AND c.user_id = cl.user_id)'
            . ' AND NOT EXISTS (SELECT 1 FROM 202_conversion_logs AS r WHERE r.reverses_conv_id = cl.conv_id'
            . ' AND r.user_id = cl.user_id AND r.conv_time >= ?)'
            . ' ORDER BY cl.conv_time LIMIT ' . $this->batch
        );
        $this->conn->bind($stmt, 'iiii', [$user, $cutoff, (int) ($newest['newest'] ?? 0), $cutoff]);
        $rows = $this->conn->fetchAll($stmt);
        if ($rows === []) {
            return [0, false];
        }

        return $this->conn->transaction(function () use ($user, $rows): array {
            RollupDirty::holdAccounts($this->conn, [$user]);
            $store = new AttributionStore($this->conn);
            $goals = new ClickDeletion($this->conn, null, new ClickRetention($this->conn));
            $ids = array_map(static fn (array $row): int => (int) $row['conv_id'], $rows);
            $in = implode(',', $ids);
            foreach ($ids as $id) {
                $store->clear($id);
            }
            foreach (
                [
                "DELETE FROM 202_destination_deliveries WHERE user_id = ? AND conv_id IN ($in)",
                "DELETE FROM 202_notification_pending WHERE user_id = ? AND conv_id IN ($in)",
                "DELETE FROM 202_ledger_records WHERE user_id = ? AND conv_id IN ($in)",
                "DELETE FROM 202_conversion_contact_hashes WHERE user_id = ? AND conv_id IN ($in)",
                "DELETE p FROM 202_attribution_pending AS p JOIN 202_conversion_logs AS cl ON cl.conv_id = p.conv_id"
                    . " WHERE cl.user_id = ? AND cl.conv_id IN ($in)",
                ] as $sql
            ) {
                $this->delete($sql, $user);
            }
            $deleted = $this->delete("DELETE FROM 202_conversion_logs WHERE user_id = ? AND conv_id IN ($in)", $user);
            foreach (array_unique(array_map(static fn (array $row): int => (int) $row['click_id'], $rows)) as $clickId) {
                $left = $this->conn->prepareWrite('SELECT 1 AS one FROM 202_conversion_logs WHERE user_id = ? AND click_id = ? LIMIT 1');
                $this->conn->bind($left, 'ii', [$user, $clickId]);
                if ($clickId > 0 && $this->conn->fetchOne($left) === null) {
                    $goals->deleteGoalRows($user, $clickId);
                }
            }

            return [$deleted, true];
        });
    }

    /**
     * The clicks up to the cutoff, oldest first; how far it got is kept, as a
     * shortened address looks like any other.
     *
     * @return array{int, bool}
     */
    private function clickAddresses(int $user, int $cutoff): array
    {
        $stmt = $this->conn->prepareWrite('SELECT through_time FROM 202_ip_retention WHERE user_id = ?');
        $this->conn->bind($stmt, 'i', [$user]);
        $from = (int) ($this->conn->fetchOne($stmt)['through_time'] ?? 0);
        if ($from >= $cutoff) {
            return [0, false];
        }
        // The batch ends at a whole second, so none of it is left behind or taken twice.
        $stmt = $this->conn->prepareWrite('SELECT click_time FROM 202_clicks'
            . ' WHERE user_id = ? AND click_time >= ? AND click_time < ? ORDER BY click_time LIMIT ' . $this->batch);
        $this->conn->bind($stmt, 'iii', [$user, $from, $cutoff]);
        $times = array_column($this->conn->fetchAll($stmt), 'click_time');
        $more = count($times) === $this->batch;
        $to = $more ? (int) end($times) + 1 : $cutoff;
        $stmt = $this->conn->prepareWrite(
            'SELECT ca.ip_id, ' . IpAddressSql::address('ip', 'ip6') . ' AS address, ca.click_id FROM 202_clicks AS c'
            . ' JOIN 202_clicks_advance AS ca ON ca.click_id = c.click_id'
            . ' JOIN 202_ips AS ip ON ip.ip_id = ca.ip_id' . IpAddressSql::join('ip', 'ip6')
            . ' LEFT JOIN 202_clicks AS later ON later.click_id = c.click_id AND later.user_id = c.user_id AND later.click_time >= ?'
            . ' WHERE c.user_id = ? AND c.click_time >= ? AND c.click_time < ? AND later.click_id IS NULL'
        );
        $this->conn->bind($stmt, 'iiii', [$cutoff, $user, $from, $to]);
        $byAddress = [];
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $byAddress[(string) $row['address']][(int) $row['ip_id']][(int) $row['click_id']] = true;
        }
        $changes = [];
        $locations = new MysqlLocationRepository($this->conn);
        foreach ($byAddress as $address => $clicksById) {
            if (StoredVisitorIp::mask((string) $address) !== (string) $address) {
                // An address of its own: found or added outside the transaction below.
                $changes[] = [$locations->findOrCreateIp(StoredVisitorIp::mask((string) $address)), $clicksById];
            }
        }

        $shortened = $this->conn->transaction(function () use ($user, $to, $changes): int {
            $n = 0;
            $click = new MysqlClickRepository($this->conn);
            foreach ($changes as [$newId, $clicksById]) {
                foreach ($clicksById as $oldId => $clicks) {
                    $n += $click->shortenAddresses($user, $oldId, $newId, array_keys($clicks));
                }
            }
            $stmt = $this->conn->prepareWrite('INSERT INTO 202_ip_retention (user_id, through_time) VALUES (?, ?)'
                . ' ON DUPLICATE KEY UPDATE through_time = VALUES(through_time)');
            $this->conn->bind($stmt, 'ii', [$user, $to]);
            $this->conn->executeUpdate($stmt);

            return $n;
        });

        return [$shortened, $more];
    }

    private function conversionAddresses(int $user, int $cutoff): int
    {
        $markers = "'" . implode("','", self::MARKERS) . "'";
        // An address already shortened ends in .0, or is at most three groups and '::'.
        $stmt = $this->conn->prepareWrite(
            'SELECT conv_id, ip FROM 202_conversion_logs WHERE user_id = ? AND conv_time < ? AND ('
            . "(user_agent <> '' AND user_agent NOT IN ($markers))"
            . " OR (ip <> '' AND ip NOT LIKE '%.0' AND ip <> '::' AND ip NOT REGEXP '^[0-9a-f]{1,4}(:[0-9a-f]{1,4}){0,2}::$')"
            . ') ORDER BY conv_time LIMIT ' . $this->batch
        );
        $this->conn->bind($stmt, 'ii', [$user, $cutoff]);
        $rows = $this->conn->fetchAll($stmt);
        if ($rows === []) {
            return 0;
        }

        return $this->conn->transaction(function () use ($user, $rows, $markers): int {
            foreach ($rows as $row) {
                $stmt = $this->conn->prepareWrite(
                    "UPDATE 202_conversion_logs SET ip = ?, user_agent = IF(user_agent IN ($markers), user_agent, '')"
                    . ' WHERE conv_id = ? AND user_id = ?'
                );
                $this->conn->bind($stmt, 'sii', [StoredVisitorIp::mask((string) $row['ip']), (int) $row['conv_id'], $user]);
                $this->conn->executeUpdate($stmt);
            }

            return count($rows);
        });
    }

    /** @return array{int, bool} */
    private function identity(int $user, int $cutoff): array
    {
        $stmt = $this->conn->prepareWrite('SELECT click_id FROM 202_clicks_visitor WHERE user_id = ? AND click_time < ?'
            . ' ORDER BY click_time LIMIT ' . $this->batch);
        $this->conn->bind($stmt, 'ii', [$user, $cutoff]);
        $clicks = array_map(static fn (array $row): int => (int) $row['click_id'], $this->conn->fetchAll($stmt));
        if ($clicks !== []) {
            $this->conn->transaction(fn () => (new IdentityGraph($this->conn))->forgetClicks($user, $clicks));
        }

        return [count($clicks), $clicks !== []];
    }

    /** @return array{int, bool} */
    private function webhooks(int $user, int $cutoff): array
    {
        $n = 0;
        // 202_ltv_webhook_deliveries is the queue of before 1.9.82, emptied a little each minute.
        foreach ([
            "SELECT delivery_id FROM 202_ltv_webhook_deliveries WHERE user_id = ? AND status <> 'pending' AND updated_at < ?"
                => 'DELETE FROM 202_ltv_webhook_deliveries WHERE delivery_id = ? AND user_id = ?',
            "SELECT delivery_id FROM 202_outbox WHERE user_id = ? AND channel = 'webhook' AND status IN ('delivered', 'failed') AND updated_at < ?"
                => "DELETE FROM 202_outbox WHERE delivery_id = ? AND user_id = ? AND status <> 'pending'",
        ] as $select => $delete) {
            $stmt = $this->conn->prepareWrite($select . ' LIMIT ' . $this->batch);
            $this->conn->bind($stmt, 'ii', [$user, $cutoff]);
            $ids = array_map('intval', array_column($this->conn->fetchAll($stmt), 'delivery_id'));
            (new Outbox($this->conn))->eachByKey($delete, $user, $ids);
            $n += count($ids);
        }

        return [$n, $n > 0];
    }

    private function delete(string $sql, int $user): int
    {
        $stmt = $this->conn->prepareWrite($sql);
        $this->conn->bind($stmt, 'i', [$user]);

        return $this->conn->executeUpdate($stmt);
    }
}
