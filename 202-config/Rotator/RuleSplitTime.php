<?php

declare(strict_types=1);

namespace Prosper202\Rotator;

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
