<?php

declare(strict_types=1);

namespace Prosper202\Rotator;

use Prosper202\Click\CampaignUrls;
use Prosper202\Database\Connection;

/**
 * When a redirector rule's split was last set (202_rotator_rules.split_set_at),
 * as a landing page's test keeps for its variants: clicks from before it were
 * sent another way, or somewhere else under the same destination id, so they
 * are no sample of the split as it is.
 *
 * null is "not known": a rule no writer has changed since the column was
 * added (the 1.9.82 upgrade leaves every stored rule so).
 */
final class RuleSplitTime
{
    /** A destination's own record: its table, its id and the columns that say where a visitor sent to it goes. */
    public const CAMPAIGN = '202_aff_campaigns';
    public const PAGE = '202_landing_pages';
    public const ADDRESS = [
        self::CAMPAIGN => ['aff_campaign_url', 'aff_campaign_url_2', 'aff_campaign_url_3', 'aff_campaign_url_4', 'aff_campaign_url_5', 'aff_campaign_rotate'],
        self::PAGE => ['landing_page_url'],
    ];
    private const ID = [self::CAMPAIGN => 'aff_campaign_id', self::PAGE => 'landing_page_id'];

    private function __construct()
    {
    }

    public static function of(Connection $conn, int $rotatorId, int $ruleId): ?int
    {
        try {
            $stmt = $conn->prepareWrite('SELECT split_set_at FROM 202_rotator_rules WHERE id = ? AND rotator_id = ?');
        } catch (\RuntimeException $e) {
            if (self::notAddedYet($e)) {
                return null;
            }
            throw $e;
        }
        $conn->bind($stmt, 'ii', [$ruleId, $rotatorId]);
        $at = $conn->fetchOne($stmt)['split_set_at'] ?? null;

        return $at === null ? null : (int) $at;
    }

    /** @return array<int, int> by rule id, the account's rules that have a time */
    public static function ofAccount(Connection $conn, int $userId): array
    {
        try {
            $stmt = $conn->prepareRead('SELECT ru.id, ru.split_set_at FROM 202_rotators AS ro JOIN 202_rotator_rules AS ru ON ru.rotator_id = ro.id'
                . ' WHERE ro.user_id = ? AND ru.split_set_at IS NOT NULL');
        } catch (\RuntimeException $e) {
            if (self::notAddedYet($e)) {
                return [];
            }
            throw $e;
        }
        $conn->bind($stmt, 'i', [$userId]);

        return array_map(intval(...), array_column($conn->fetchAll($stmt), 'split_set_at', 'id'));
    }

    /**
     * Run $write, which writes the address columns of the account's campaigns
     * or landing pages $ids, and restart the results of the account's rules
     * that send to one whose address it changed: the split is as it was, and
     * its visitors now go somewhere else. In a transaction with the write,
     * the caller's when one is open; the time is its last statement.
     *
     * The locks are the record, then the account's rotators, rules and
     * destinations in the order a rule's save takes them. No rule save locks
     * a campaign or a page.
     *
     * @template T
     * @param self::CAMPAIGN|self::PAGE $table
     * @param list<int> $ids
     * @param callable(): T $write
     * @return T
     */
    public static function withAddressWrite(Connection $conn, int $userId, string $table, array $ids, callable $write): mixed
    {
        $run = static function () use ($conn, $userId, $table, $ids, $write): mixed {
            $before = self::addresses($conn, $userId, $table, $ids);
            $result = $write();
            $after = $before === [] ? [] : self::addresses($conn, $userId, $table, $ids);
            foreach ($before as $id => $address) {
                if (($after[$id] ?? $address) !== $address) {
                    $conn->beforeCommit(self::class, [$userId, $table, $id], static function (array $changed) use ($conn): void {
                        self::restart($conn, $changed);
                    });
                }
            }

            return $result;
        };

        return $conn->inTransaction() ? $conn->joinTransaction($run) : $conn->transaction($run);
    }

    /**
     * Where a visitor sent to each record goes, read under its lock: a
     * campaign's URLs in rotation (its other URLs send nobody anywhere).
     *
     * @param list<int> $ids
     * @return array<int, list<string>> by id, the account's own only
     */
    private static function addresses(Connection $conn, int $userId, string $table, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $id = self::ID[$table];
        $stmt = $conn->prepareWrite("SELECT $id AS id, " . implode(', ', self::ADDRESS[$table]) . " FROM $table"
            . " WHERE $id IN (" . implode(', ', array_fill(0, count($ids), '?')) . ") AND user_id = ? ORDER BY $id FOR UPDATE");
        $conn->bind($stmt, str_repeat('i', count($ids) + 1), [...$ids, $userId]);
        $out = [];
        foreach ($conn->fetchAll($stmt) as $row) {
            $out[(int) $row['id']] = array_map(
                static fn (mixed $url): string => trim((string) $url),
                $table === self::CAMPAIGN ? CampaignUrls::inRotation($row) : [$row['landing_page_url']]
            );
        }

        return $out;
    }

    /** @param list<array{int, string, int}> $changed the account, the table and the id of each record whose address changed */
    private static function restart(Connection $conn, array $changed): void
    {
        $to = [];
        foreach ($changed as [$userId, $table, $id]) {
            $to[$userId][$table][$id] = $id;
        }
        $rules = [];
        foreach ($to as $userId => $records) {
            foreach (self::sendingTo($conn, $userId, $records[self::CAMPAIGN] ?? [], $records[self::PAGE] ?? []) as $rule) {
                $rules[$rule] = $userId;
            }
        }
        $at = time();
        foreach ($rules as $rule => $userId) {
            $stmt = $conn->prepareWrite('UPDATE 202_rotator_rules AS ru INNER JOIN 202_rotators AS ro ON ro.id = ru.rotator_id AND ro.user_id = ?'
                . ' SET ru.split_set_at = ? WHERE ru.id = ?');
            $conn->bind($stmt, 'iii', [$userId, $at, $rule]);
            $conn->executeUpdate($stmt);
        }
    }

    /**
     * The account's rules with a destination on one of these, locked: a rule
     * saved meanwhile is waited for, and read as it was left. The hints keep
     * the locks to the account's rows, whatever the tables' size.
     *
     * @param array<int, int> $campaigns
     * @param array<int, int> $pages
     * @return list<int>
     */
    private static function sendingTo(Connection $conn, int $userId, array $campaigns, array $pages): array
    {
        $on = [];
        foreach (['redirect_campaign' => $campaigns, 'redirect_lp' => $pages] as $column => $ids) {
            if ($ids !== []) {
                $on[] = "rr.$column IN (" . implode(', ', array_fill(0, count($ids), '?')) . ')';
            }
        }
        $sql = static fn (bool $indexed): string => 'SELECT ru.id, ru.split_set_at FROM 202_rotators AS ro' . ($indexed ? ' FORCE INDEX (user_id)' : '')
            . ' STRAIGHT_JOIN 202_rotator_rules AS ru' . ($indexed ? ' FORCE INDEX (rotator_id)' : '') . ' ON ru.rotator_id = ro.id'
            . ' STRAIGHT_JOIN 202_rotator_rules_redirects AS rr' . ($indexed ? ' FORCE INDEX (rule_id)' : '') . ' ON rr.rule_id = ru.id'
            . ' WHERE ro.user_id = ? AND (' . implode(' OR ', $on) . ') FOR UPDATE';
        try {
            try {
                $stmt = $conn->prepareWrite($sql(true));
            } catch (\RuntimeException $e) {
                if (!Connection::isMysqlError($e, 1176, "doesn't exist in table")) {
                    throw $e;
                }
                // Before the 1.9.82 upgrade has added the indexes.
                $stmt = $conn->prepareWrite($sql(false));
            }
        } catch (\RuntimeException $e) {
            if (self::notAddedYet($e)) {
                return [];
            }
            throw $e;
        }
        $conn->bind($stmt, str_repeat('i', 1 + count($campaigns) + count($pages)), [$userId, ...array_values($campaigns), ...array_values($pages)]);

        return array_values(array_unique(array_map(intval(...), array_column($conn->fetchAll($stmt), 'id'))));
    }

    /** Code served before the 1.9.82 upgrade has run: the rule stays "not known", which offers nothing. */
    public static function notAddedYet(\RuntimeException $e): bool
    {
        return Connection::isMysqlError($e, 1054, 'Unknown column');
    }

    /**
     * Whether a planned write changes who the rule sends where: its on/off
     * state, its criteria, its destinations or their weights. Names, the
     * rule's place and `splittest` (which the redirects do not read) are not
     * the split, and neither is a value written another way ('050' and '50',
     * a country as `US` and as `United States(US)`).
     *
     * @param array<string, mixed> $planned a rule as RotatorsController::planRule() plans it
     * @param array<string, mixed> $held the rule as RotatorsController::get() reads it
     */
    public static function changed(array $planned, array $held): bool
    {
        return ((int) $planned['status'] === 1) !== ((int) $held['status'] === 1)
            || self::criteria((array) $planned['criteria']) !== self::criteria((array) $held['criteria'])
            || self::destinations((array) $planned['redirects']) !== self::destinations((array) $held['redirects']);
    }

    /**
     * @param array<array-key, array<string, mixed>> $rows
     * @return list<string>
     */
    private static function criteria(array $rows): array
    {
        return self::sorted($rows, static fn (array $c): array
            => [(string) $c['type'], (string) $c['statement'], ...self::matched((string) $c['type'], (string) $c['value'])]);
    }

    /**
     * A criterion's values as the redirects compare them (CriterionMatcher), so
     * a value stored before the writers wrote their present spelling equals the
     * one a save makes of it. A country's name without its code matches nobody
     * and its present spelling does, so those two differ.
     *
     * @return list<string>
     */
    private static function matched(string $type, string $value): array
    {
        $values = Criterion::values($value);
        if (Criterion::matchesEveryone($values)) {
            return [Criterion::EVERYONE];
        }
        $values = array_unique(match ($type) {
            'ip' => Criterion::values(IpCriterion::normalize($value)['value']),
            'country' => array_map(static fn (string $v): string => Criterion::countryCode($v) ?? $v, $values),
            'device', 'eu', 'fraud', 'visitor' => array_map(strtolower(...), $values),
            default => $values,
        });
        // Any one of them matches, in whatever order.
        sort($values, SORT_STRING);

        return $values;
    }

    /**
     * By id: a click names its destination by it, so the same URL under a new id is a new version.
     *
     * @param array<array-key, array<string, mixed>> $rows planned (url, campaign, lp, monetizer) or stored (redirect_url, …)
     * @return list<string>
     */
    private static function destinations(array $rows): array
    {
        return self::sorted($rows, static fn (array $d): array => [
            (int) ($d['id'] ?? 0),
            trim((string) ($d['url'] ?? $d['redirect_url'] ?? '')),
            (int) ($d['campaign'] ?? $d['redirect_campaign'] ?? 0),
            (int) ($d['lp'] ?? $d['redirect_lp'] ?? 0),
            (string) ($d['monetizer'] ?? $d['auto_monetizer'] ?? ''),
            self::weight($d['weight'] ?? null),
        ]);
    }

    /** A stored weight as getSplitTestValue() reads it: a number, else 0. */
    public static function weight(mixed $stored): int
    {
        return is_numeric($stored) ? max(0, (int) $stored) : 0;
    }

    /**
     * @param array<array-key, array<string, mixed>> $rows
     * @param callable(array<string, mixed>): list<int|string> $read
     * @return list<string>
     */
    private static function sorted(array $rows, callable $read): array
    {
        $out = array_map(static fn (array $row): string => serialize($read($row)), array_values($rows));
        sort($out);

        return $out;
    }
}
