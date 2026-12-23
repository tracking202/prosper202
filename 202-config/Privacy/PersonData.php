<?php

declare(strict_types=1);

namespace Prosper202\Privacy;

use Prosper202\Click\ClickDeletion;
use Prosper202\Click\ClickRetention;
use Prosper202\Click\MysqlClickRepository;
use Prosper202\Conversion\MysqlConversionRepository;
use Prosper202\Conversion\PostbackQueue\PostbackWorker;
use Prosper202\Database\Connection;
use Prosper202\DataEngine\IpAddressSql;
use Prosper202\Http\StoredVisitorIp;
use Prosper202\Identity\IdentityGraph;
use Prosper202\Identity\IdentityKeys;
use Prosper202\Identity\IdentitySignal;
use Prosper202\Identity\SignalType;
use Prosper202\InboundLog\InboundReplay;
use Prosper202\Ltv\MysqlCustomerCrmRepository;
use Prosper202\Ltv\MysqlCustomerFieldRepository;
use Prosper202\Ltv\MysqlCustomerRepository;
use Prosper202\Ltv\MysqlWebhookRepository;
use Prosper202\Repository\Mysql\MysqlLocationRepository;

/**
 * What an account holds about one person, found from one thing that names
 * them, and its deletion (POST /api/v3/privacy/export and /delete).
 *
 * A person is the clicks the identity graph gives one visitor and the
 * customers those clicks' conversions name, followed both ways until nothing
 * new is found.
 */
final class PersonData
{
    public const VISITOR_ID = 'visitor_id';
    public const CLICK_ID = 'click_id';
    public const EMAIL = 'email_sha256';
    public const REQUEST_ID = 'request_id';
    public const KINDS = [self::VISITOR_ID, self::CLICK_ID, self::EMAIL, self::REQUEST_ID];

    /** Clicks one request exports or deletes. */
    public const MAX_CLICKS = 2000;
    /** Times the click-customer links are followed. */
    private const ROUNDS = 6;

    public function __construct(private readonly Connection $conn)
    {
    }

    /**
     * @param string $value 32 hex, a click id, 64 hex; for REQUEST_ID the
     *        hash a visitor's own request was filed under
     * @param array{clicks: list<int>, customers: list<int>, visitors: list<int>} $known what an earlier deletion found and did not finish
     * @return array{clicks: list<int>, customers: list<int>, visitors: list<int>, complete: bool, all: list<int>} the
     *         customers not yet erased; complete is false when the person has more than MAX_CLICKS clicks: all names them
     */
    public function find(int $userId, string $kind, #[\SensitiveParameter] string $value, array $known = ['clicks' => [], 'customers' => [], 'visitors' => []]): array
    {
        ['clicks' => $clicks, 'customers' => $customers, 'visitors' => $visitors] = $known;
        switch ($kind) {
            case self::CLICK_ID:
                $clicks[] = (int) $value;
                break;
            case self::EMAIL:
                $customers = [...$customers, ...$this->ids(
                    "SELECT customer_id AS id FROM 202_customer_aliases WHERE user_id = ? AND alias_type = 'email_sha256' AND alias_hash = ?"
                    . ' UNION SELECT customer_id FROM 202_customers WHERE user_id = ? AND email_hash = ?',
                    $userId,
                    hash('sha256', $value, true),
                    $userId,
                    (string) hex2bin($value)
                )];
                // A signed id links clicks before any customer record exists.
                $signal = new IdentitySignal(SignalType::CUSTOMER, 'email_sha256:' . $value);
                foreach ((new IdentityKeys($this->conn))->hashesIfAny($userId, $signal) as $hash) {
                    $visitors = [...$visitors, ...$this->ids(
                        "SELECT visitor_key AS id FROM 202_identity_signals WHERE user_id = ? AND signal_type = 'cust'"
                        . ' AND signal_hash = ? AND visitor_key > 0 AND quarantined_at IS NULL',
                        $userId,
                        $hash
                    )];
                }
                break;
            default:
                $hashes = $kind === self::REQUEST_ID ? [$value] : $this->visitorHashes($userId, $value);
                foreach ($hashes as $hash) {
                    $clicks = [...$clicks, ...$this->clicksOfBrowser($userId, $hash)];
                    $visitors = [...$visitors, ...$this->ids(
                        "SELECT visitor_key AS id FROM 202_identity_signals WHERE user_id = ? AND signal_type = 'vid'"
                        . ' AND signal_hash = ? AND visitor_key > 0',
                        $userId,
                        $hash
                    )];
                }
        }

        $clicks = array_fill_keys($clicks, true);
        $customers = array_fill_keys($customers, true);
        $visitors = array_fill_keys($visitors, true);
        for ($round = 0; $round < self::ROUNDS && count($clicks) <= self::MAX_CLICKS; $round++) {
            $before = [count($clicks), count($customers), count($visitors)];
            if ($clicks !== []) {
                $in = implode(',', array_keys($clicks));
                $visitors += $this->set("SELECT DISTINCT visitor_key AS id FROM 202_clicks_visitor WHERE user_id = ? AND click_id IN ($in)", $userId);
                $customers += $this->set("SELECT DISTINCT customer_id AS id FROM 202_conversion_logs WHERE user_id = ? AND customer_id > 0 AND click_id IN ($in)", $userId);
                $customers += $this->set('SELECT DISTINCT ct.customer_id AS id FROM 202_clicks_tracking AS ct JOIN 202_clicks AS c ON c.click_id = ct.click_id'
                    . " WHERE c.user_id = ? AND ct.customer_id > 0 AND ct.click_id IN ($in)", $userId);
                $customers += $this->set("SELECT customer_id AS id FROM 202_customers WHERE user_id = ? AND first_click_id IN ($in)", $userId);
            }
            if ($customers !== []) {
                $in = implode(',', array_keys($customers));
                $customers += $this->set("SELECT merged_into_customer_id AS id FROM 202_customers WHERE user_id = ? AND customer_id IN ($in) AND merged_into_customer_id > 0", $userId);
                $customers += $this->set("SELECT customer_id AS id FROM 202_customers WHERE user_id = ? AND merged_into_customer_id IN ($in)", $userId);
                $in = implode(',', array_keys($customers));
                $clicks += $this->set('SELECT DISTINCT cl.click_id AS id FROM 202_conversion_logs AS cl JOIN 202_clicks AS c ON c.click_id = cl.click_id AND c.user_id = cl.user_id'
                    . " WHERE cl.user_id = ? AND cl.customer_id IN ($in)" . self::limit(), $userId);
                $clicks += $this->set('SELECT DISTINCT c.click_id AS id FROM 202_clicks AS c JOIN 202_clicks_tracking AS ct ON ct.click_id = c.click_id'
                    . " WHERE c.user_id = ? AND ct.customer_id IN ($in)" . self::limit(), $userId);
                $clicks += $this->set('SELECT c.click_id AS id FROM 202_customers AS cu JOIN 202_clicks AS c ON c.click_id = cu.first_click_id AND c.user_id = cu.user_id'
                    . " WHERE cu.user_id = ? AND cu.customer_id IN ($in)" . self::limit(), $userId);
            }
            foreach (array_keys($visitors) as $key) {
                $visitors += array_fill_keys((new IdentityGraph($this->conn))->keysOfPerson($userId, (int) $key), true);
            }
            if ($visitors !== []) {
                $in = implode(',', array_keys($visitors));
                $clicks += $this->set("SELECT click_id AS id FROM 202_clicks_visitor WHERE user_id = ? AND visitor_key IN ($in) ORDER BY click_time"
                    . self::limit(), $userId);
            }
            if ($before === [count($clicks), count($customers), count($visitors)]) {
                break;
            }
        }
        if ($clicks !== []) {
            // A click deleted since, or one the graph kept after its click went.
            $clicks = $this->set('SELECT DISTINCT click_id AS id FROM 202_clicks WHERE user_id = ? AND click_id IN ('
                . implode(',', array_keys($clicks)) . ')', $userId);
        }
        if ($customers !== []) {
            $customers = $this->set('SELECT customer_id AS id FROM 202_customers WHERE user_id = ? AND customer_id IN ('
                . implode(',', array_keys($customers)) . ") AND status <> 'anonymized'", $userId);
        }
        ksort($clicks);
        ksort($customers);
        ksort($visitors);

        return [
            'clicks' => array_slice(array_keys($clicks), 0, self::MAX_CLICKS),
            'customers' => array_keys($customers),
            'visitors' => array_keys($visitors),
            'complete' => count($clicks) <= self::MAX_CLICKS,
            'all' => array_keys($clicks),
        ];
    }

    /**
     * Record the postbacks waiting on these clicks: one can name a customer
     * nothing else does. True when there were any, so the person is read again.
     *
     * @param list<int> $clicks
     */
    public function recordWaiting(int $userId, array $clicks): bool
    {
        if ($clicks === []) {
            return false;
        }
        $waiting = $this->ids("SELECT DISTINCT click_id AS id FROM 202_postback_queue WHERE user_id = ? AND status = 'queued' AND click_id IN ("
            . implode(',', $clicks) . ')', $userId);
        foreach ($waiting as $clickId) {
            PostbackWorker::settleClick($this->conn, $clickId);
        }

        return $waiting !== [];
    }

    /** @return list<int> the account's clicks that carried this very cookie */
    public function clicksOfBrowser(int $userId, string $hash): array
    {
        // The hash is keyed by the account; the join proves the click is still its.
        return $this->ids(
            'SELECT DISTINCT o.click_id AS id FROM 202_identity_observations AS o JOIN 202_clicks AS c ON c.click_id = o.click_id'
            . " WHERE c.user_id = ? AND o.signal_type = 'vid' AND o.signal_hash = ? ORDER BY o.click_id" . self::limit(),
            $userId,
            $hash
        );
    }

    /** @return list<string> the hashes this p202vid is stored under; none for an account that never made a key */
    public function visitorHashes(int $userId, #[\SensitiveParameter] string $visitorId): array
    {
        return array_values((new IdentityKeys($this->conn))->hashesIfAny($userId, new IdentitySignal(SignalType::VISITOR_COOKIE, $visitorId)));
    }

    /**
     * The person's clicks an app install was matched to: ClickDeletion does
     * not delete these, so their links and address go and the click stays.
     *
     * @param list<int> $clicks
     * @return list<int>
     */
    public function clicksWithInstalls(int $userId, array $clicks): array
    {
        $named = [];
        foreach (array_chunk($clicks, ClickDeletion::MAX_CLICKS) as $part) {
            $named = [...$named, ...array_keys($this->deletion()->namedByInstalls($userId, $part))];
        }

        return array_map('intval', $named);
    }

    /**
     * @param array{clicks: list<int>, customers: list<int>, visitors: list<int>, complete: bool} $person
     * @return array{delete: array<string, int>, kept: list<array{what: string, count: int, why: string}>}
     */
    public function preview(int $userId, array $person): array
    {
        $installs = $this->clicksWithInstalls($userId, $person['clicks']);
        $clicks = array_values(array_diff($person['clicks'], $installs));
        $totals = ['clicks' => count($clicks), 'conversions' => 0, 'customers' => count($person['customers']), 'identity_signals' => 0];
        if ($person['clicks'] !== []) {
            $in = implode(',', $person['clicks']);
            $totals['conversions'] = $this->count("SELECT COUNT(*) AS n FROM 202_conversion_logs WHERE user_id = ? AND deleted = 0 AND click_id IN ($in)", $userId);
        }
        if ($person['visitors'] !== []) {
            $in = implode(',', $person['visitors']);
            $totals['identity_signals'] = $this->count("SELECT COUNT(*) AS n FROM 202_identity_signals WHERE user_id = ? AND visitor_key IN ($in)", $userId);
        }

        return ['delete' => $totals, 'kept' => $this->kept($userId, $person, $installs)];
    }

    /**
     * Deletes the person, click by click and customer by customer. The caller
     * keeps $person until this returns: once its clicks are gone, what named
     * the person no longer finds the rest.
     *
     * @param array{clicks: list<int>, customers: list<int>, visitors: list<int>, complete: bool} $person
     * @return array{delete: array<string, int>, kept: list<array{what: string, count: int, why: string}>}
     */
    public function delete(int $userId, array $person): array
    {
        $answer = $this->preview($userId, $person);
        $installs = $this->clicksWithInstalls($userId, $person['clicks']);
        foreach (array_chunk(array_values(array_diff($person['clicks'], $installs)), ClickDeletion::MAX_CLICKS) as $part) {
            // Before the click: a click already gone is not found again.
            $this->blankConversions($userId, $part);
            $this->deletion()->delete($userId, $part);
        }
        foreach ($installs as $clickId) {
            $this->blankInstallClick($userId, $clickId);
        }
        $this->blankConversions($userId, $installs);
        foreach ($person['customers'] as $customerId) {
            $this->eraseCustomer($userId, $customerId);
        }
        $this->conn->transaction(function () use ($userId, $person, $installs): void {
            $graph = new IdentityGraph($this->conn);
            $graph->forgetClicks($userId, $installs);
            if ($person['complete']) {
                $graph->forgetVisitors($userId, $person['visitors']);
            }
        });

        return $answer;
    }

    private function eraseCustomer(int $userId, int $customerId): void
    {
        $customers = new MysqlCustomerRepository($this->conn);
        (new MysqlCustomerCrmRepository($this->conn, $customers, new MysqlCustomerFieldRepository($this->conn)))->erase($userId, $customerId);
        // Payloads already sent name the customer; one still waiting is sent and goes with the deliveries window.
        $stmt = $this->conn->prepareWrite("DELETE FROM 202_ltv_webhook_deliveries WHERE user_id = ? AND status <> 'pending'"
            . " AND JSON_VALID(payload) AND JSON_EXTRACT(payload, '$' '.data.customer_id') = ?");
        $this->conn->bind($stmt, 'ii', [$userId, $customerId]);
        $this->conn->executeUpdate($stmt);
        try {
            // As DELETE /ltv/customers/{id} says it, so a CRM that copies the customer hears of it.
            (new MysqlWebhookRepository($this->conn))->enqueue($userId, 'customer.updated', ['customer_id' => $customerId, 'erased' => true]);
        } catch (\Throwable $e) {
            error_log('p202 privacy: the webhook saying customer ' . $customerId . ' was erased was not queued: ' . $e->getMessage());
        }
    }

    /**
     * A conversion's row stays after its click is deleted, marked deleted:
     * the visitor's address and browser go, and what is kept of the requests that sent it.
     *
     * @param list<int> $clicks
     */
    private function blankConversions(int $userId, array $clicks): void
    {
        if ($clicks === []) {
            return;
        }
        $in = implode(',', $clicks);
        $this->conn->transaction(function () use ($userId, $in): void {
            $markers = "'subid-upload', 'revenue-upload', '" . InboundReplay::USER_AGENT . "'";
            $stmt = $this->conn->prepareWrite("UPDATE 202_conversion_logs SET ip = '', user_agent = IF(user_agent IN ($markers), user_agent, '')"
                . " WHERE user_id = ? AND click_id IN ($in)");
            $this->conn->bind($stmt, 'i', [$userId]);
            $this->conn->executeUpdate($stmt);
            $stmt = $this->conn->prepareWrite('DELETE FROM 202_inbound_log WHERE user_id = ? AND click_id IN (' . $in . ')');
            $this->conn->bind($stmt, 'i', [$userId]);
            $this->conn->executeUpdate($stmt);
            $stmt = $this->conn->prepareWrite('DELETE FROM 202_postback_queue WHERE user_id = ? AND click_id IN (' . $in . ')');
            $this->conn->bind($stmt, 'i', [$userId]);
            $this->conn->executeUpdate($stmt);
        });
    }

    private function blankInstallClick(int $userId, int $clickId): void
    {
        $stmt = $this->conn->prepareWrite('SELECT DISTINCT ca.ip_id, ' . IpAddressSql::address('ip', 'ip6') . ' AS address'
            . ' FROM 202_clicks AS c JOIN 202_clicks_advance AS ca ON ca.click_id = c.click_id JOIN 202_ips AS ip ON ip.ip_id = ca.ip_id'
            . IpAddressSql::join('ip', 'ip6') . ' WHERE c.user_id = ? AND c.click_id = ?');
        $this->conn->bind($stmt, 'ii', [$userId, $clickId]);
        $changes = [];
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $masked = StoredVisitorIp::mask((string) $row['address']);
            if ($masked !== (string) $row['address']) {
                $changes[(int) $row['ip_id']] = (new MysqlLocationRepository($this->conn))->findOrCreateIp($masked);
            }
        }
        $this->conn->transaction(function () use ($userId, $clickId, $changes): void {
            foreach ($changes as $from => $to) {
                (new MysqlClickRepository($this->conn))->shortenAddresses($userId, $from, $to, [$clickId]);
            }
            $stmt = $this->conn->prepareWrite("UPDATE 202_app_installs SET remote_ip = '' WHERE user_id = ? AND click_id = ?");
            $this->conn->bind($stmt, 'ii', [$userId, $clickId]);
            $this->conn->executeUpdate($stmt);
        });
    }

    /**
     * @param array{clicks: list<int>, customers: list<int>, visitors: list<int>, complete: bool} $person
     * @param list<int> $installs
     * @return list<array{what: string, count: int, why: string}>
     */
    private function kept(int $userId, array $person, array $installs): array
    {
        $kept = [];
        if ($installs !== []) {
            $kept[] = ['what' => 'clicks with an app install', 'count' => count($installs),
                'why' => 'the install\'s goals count from them; their visitor link goes and the address is shortened'];
        }
        if ($person['customers'] !== []) {
            $in = implode(',', $person['customers']);
            $kept[] = ['what' => 'revenue events', 'count' => $this->count("SELECT COUNT(*) AS n FROM 202_revenue_events WHERE user_id = ? AND customer_id IN ($in)", $userId),
                'why' => 'the amounts stay in your totals, under a customer with no name, contact or alias'];
            $kept[] = ['what' => 'subscriptions', 'count' => $this->count("SELECT COUNT(*) AS n FROM 202_subscriptions WHERE user_id = ? AND customer_id IN ($in)", $userId),
                'why' => 'as the revenue events'];
        }

        return array_values(array_filter($kept, static fn (array $row): bool => $row['count'] > 0));
    }

    private function deletion(): ClickDeletion
    {
        return new ClickDeletion($this->conn, new MysqlConversionRepository($this->conn), new ClickRetention($this->conn));
    }

    private static function limit(): string
    {
        // One more than is taken, so "there is more" is seen.
        return ' LIMIT ' . (self::MAX_CLICKS + 1);
    }

    private function count(string $sql, int $userId): int
    {
        $stmt = $this->conn->prepareWrite($sql);
        $this->conn->bind($stmt, 'i', [$userId]);

        return (int) ($this->conn->fetchOne($stmt)['n'] ?? throw new \RuntimeException('a count returned no row'));
    }

    /** @return array<int, true> */
    private function set(string $sql, int $userId): array
    {
        return array_fill_keys($this->ids($sql, $userId), true);
    }

    /** @return list<int> */
    private function ids(string $sql, int|string ...$binds): array
    {
        $stmt = $this->conn->prepareWrite($sql);
        $this->conn->bind($stmt, implode('', array_map(static fn (int|string $v): string => is_int($v) ? 'i' : 's', $binds)), $binds);

        return array_map(static fn (array $row): int => (int) $row['id'], $this->conn->fetchAll($stmt));
    }
}
