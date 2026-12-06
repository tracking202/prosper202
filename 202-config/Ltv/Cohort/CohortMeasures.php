<?php

declare(strict_types=1);

namespace Prosper202\Ltv\Cohort;

use Prosper202\Click\LatestVisit;
use Prosper202\Database\Connection;
use Prosper202\Report\LocalTime;

/**
 * Monthly customer cohorts from an account's own Customer LTV data: how many
 * customers first paid in each month, how many were still active in
 * each month after, and what they paid each month.
 *
 * A customer's cohort is the month of their first payment (a purchase,
 * renewal or one-time payment above zero), in the account's zone, the offset
 * in force at each row's own moment (CLAUDE.md #29). They are active until the
 * later of their last payment and the end of what a subscription of theirs
 * covers: today for one that is active or past due, the end of the paid
 * period for one that was canceled or paused. A customer on a yearly plan is
 * active through the year they paid for, not only the month they paid in.
 * Merged customers are read through the customer they were merged into, which
 * holds their payments.
 *
 * Revenue is every revenue event in the account's currency (refunds and
 * chargebacks subtract), by the month it happened; events in another currency
 * are counted, not added. A payment whose conversion was deleted was never
 * made: neither it nor the adjustment that took it back is counted
 * (EVENT_NOT_VOIDED).
 *
 * With a source dimension each row also carries the source of the customer's
 * first click, read at that click's latest visit; each dimension row is joined
 * from the click's own account (CLAUDE.md #27), so a click naming another
 * account's source names none. Customers with no source are the row whose id
 * is null.
 */
final class CohortMeasures
{
    /** The dimensions a source can be, the reports' breakdown names. */
    public const array SOURCES = ['ppc_network', 'ppc_account', 'campaign'];

    private const array JOINS = [
        'ppc_network' => [
            'join' => 'LEFT JOIN 202_ppc_accounts pa
                           ON pa.ppc_account_id = ck.ppc_account_id AND pa.user_id = ck.user_id
                       LEFT JOIN 202_ppc_networks ref
                           ON ref.ppc_network_id = pa.ppc_network_id AND ref.user_id = pa.user_id',
            'id' => 'ref.ppc_network_id',
            'name' => 'ref.ppc_network_name',
        ],
        'ppc_account' => [
            'join' => 'LEFT JOIN 202_ppc_accounts ref
                           ON ref.ppc_account_id = ck.ppc_account_id AND ref.user_id = ck.user_id',
            'id' => 'ref.ppc_account_id',
            'name' => 'ref.ppc_account_name',
        ],
        'campaign' => [
            'join' => 'LEFT JOIN 202_aff_campaigns ref
                           ON ref.aff_campaign_id = ck.aff_campaign_id AND ref.user_id = ck.user_id',
            'id' => 'ref.aff_campaign_id',
            'name' => 'ref.aff_campaign_name',
        ],
    ];

    /**
     * The revenue event (`re`) was not taken back by a
     * deleted conversion. A deletion keeps the conversion's event and adds an
     * offsetting adjustment keyed void:conv:<id> (void:conv:<id>:<n> for the
     * event a revival posted again as reinstate:conv:<id>:<n>), dated at the
     * deletion; a payment taken back was never made, so neither counts.
     * paying() asks the same of each payment (`pr`), written out there so
     * AccountScopedJoinTest can read its account tie.
     */
    private const string EVENT_NOT_VOIDED = "NOT EXISTS (SELECT 1 FROM 202_revenue_events vd
            WHERE vd.user_id = re.user_id
              AND vd.idempotency_key = CASE
                  WHEN re.conv_id IS NOT NULL THEN CONCAT('void:conv:', re.conv_id)
                  WHEN re.idempotency_key LIKE 'reinstate:conv:%'
                      THEN CONCAT('void:', SUBSTRING(re.idempotency_key, 11))
              END)";

    /** The revenue event (`re`) is not the offsetting adjustment of a deleted conversion. */
    private const string EVENT_NOT_A_VOID = "(re.idempotency_key IS NULL OR re.idempotency_key NOT LIKE 'void:conv:%')";

    public function __construct(private readonly Connection $conn)
    {
    }

    /**
     * Customers by first-payment month and last active month, for customers
     * who first paid in [$from, $to).
     *
     * @param ?list<?int> $sourceIds only these sources (null: the customers with none), or every one
     * @return list<array{id: ?int, name: ?string, cohort: int, last: int, customers: int}>
     *     cohort and last as months since year 0 (year * 12 + month - 1)
     */
    public function customers(
        int $userId,
        ?string $by,
        string $timezone,
        int $from,
        int $to,
        int $now,
        ?array $sourceIds = null
    ): array {
        $rows = [];
        $collect = static function (array $row) use (&$rows): void {
            $rows[] = $row;
        };
        $this->eachCustomers($userId, $by, $timezone, $from, $to, $now, $sourceIds, $collect);

        return $rows;
    }

    /**
     * customers(), handed to $fn a row at a time as the server sends them,
     * so a read of many sources holds one row rather than all of them.
     *
     * @param ?list<?int> $sourceIds
     * @param callable(array{id: ?int, name: ?string, cohort: int, last: int, customers: int}): void $fn
     */
    public function eachCustomers(
        int $userId,
        ?string $by,
        string $timezone,
        int $from,
        int $to,
        int $now,
        ?array $sourceIds,
        callable $fn
    ): void {
        [$sourceJoin, $id, $name] = $this->source($by);
        [$only, $onlyTypes, $onlyValues] = self::only($id, $sourceIds);
        $first = LocalTime::datetimeSql('cu.first_paid', $timezone, $now);
        $last = LocalTime::datetimeSql('cu.last_active', $timezone, $now);
        $stmt = $this->conn->prepareRead(
            "SELECT $id AS id, $name AS name,
                    EXTRACT(YEAR_MONTH FROM $first) AS cohort_ym,
                    EXTRACT(YEAR_MONTH FROM $last) AS last_ym,
                    COUNT(*) AS customers
             FROM (" . $this->paying() . ") cu
             $sourceJoin
             WHERE cu.first_paid >= ? AND cu.first_paid < ? $only
             GROUP BY $id, $name, cohort_ym, last_ym"
        );
        $this->conn->bind($stmt, 'iiiiiiii' . $onlyTypes, [
            $userId, $now, $now, $now, $userId, $userId, $from, $to, ...$onlyValues,
        ]);
        $this->conn->eachRow($stmt, static function (array $row) use ($fn): void {
            $fn([
                'id' => self::idOf($row['id']),
                'name' => $row['name'] === null ? null : (string) $row['name'],
                'cohort' => self::monthKey($row['cohort_ym']),
                'last' => self::monthKey($row['last_ym']),
                'customers' => self::count($row['customers'], 'customers'),
            ]);
        });
    }

    /**
     * Revenue by first-payment month and the month it happened, for customers
     * who first paid in [$from, $to) and events before $to.
     *
     * @param ?list<?int> $sourceIds only these sources (null: the customers with none), or every one
     * @return list<array{id: ?int, name: ?string, cohort: int, month: int, revenue: float, other_currency: int}>
     */
    public function revenue(
        int $userId,
        ?string $by,
        string $currency,
        string $timezone,
        int $from,
        int $to,
        int $now,
        ?array $sourceIds = null
    ): array {
        $rows = [];
        $collect = static function (array $row) use (&$rows): void {
            $rows[] = $row;
        };
        $this->eachRevenue($userId, $by, $currency, $timezone, $from, $to, $now, $sourceIds, $collect);

        return $rows;
    }

    /**
     * revenue(), handed to $fn a row at a time as the server sends them.
     *
     * @param ?list<?int> $sourceIds
     * @param callable(array{id: ?int, name: ?string, cohort: int, month: int, revenue: float,
     *     other_currency: int}): void $fn
     */
    public function eachRevenue(
        int $userId,
        ?string $by,
        string $currency,
        string $timezone,
        int $from,
        int $to,
        int $now,
        ?array $sourceIds,
        callable $fn
    ): void {
        [$sourceJoin, $id, $name] = $this->source($by);
        [$only, $onlyTypes, $onlyValues] = self::only($id, $sourceIds);
        $first = LocalTime::datetimeSql('cu.first_paid', $timezone, $now);
        $occurred = LocalTime::datetimeSql('re.occurred_at', $timezone, $now);
        $stmt = $this->conn->prepareRead(
            "SELECT $id AS id, $name AS name,
                    EXTRACT(YEAR_MONTH FROM $first) AS cohort_ym,
                    EXTRACT(YEAR_MONTH FROM $occurred) AS ym,
                    COALESCE(SUM(CASE WHEN re.currency = ? THEN re.amount END), 0) AS revenue,
                    COALESCE(SUM(re.currency <> ?), 0) AS other_currency
             FROM (" . $this->paying() . ") cu
             INNER JOIN 202_revenue_events re ON re.customer_id = cu.customer_id AND re.user_id = cu.user_id
             $sourceJoin
             WHERE cu.first_paid >= ? AND cu.first_paid < ? AND re.occurred_at < ?
               AND " . self::EVENT_NOT_A_VOID . ' AND ' . self::EVENT_NOT_VOIDED . " $only
             GROUP BY $id, $name, cohort_ym, ym"
        );
        $this->conn->bind($stmt, 'ssiiiiiiiii' . $onlyTypes, [
            $currency, $currency, $userId, $now, $now, $now, $userId, $userId, $from, $to, $to, ...$onlyValues,
        ]);
        $this->conn->eachRow($stmt, static function (array $row) use ($fn): void {
            $fn([
                'id' => self::idOf($row['id']),
                'name' => $row['name'] === null ? null : (string) $row['name'],
                'cohort' => self::monthKey($row['cohort_ym']),
                'month' => self::monthKey($row['ym']),
                'revenue' => self::money($row['revenue'], 'revenue'),
                'other_currency' => self::count($row['other_currency'], 'other_currency'),
            ]);
        });
    }

    /**
     * The sources of the customers who first paid in [$from, $to), most
     * customers first and the customers with no source after the sources
     * with as many: at most $limit of them, after the first $offset.
     *
     * @return list<array{id: ?int, name: ?string, customers: int}>
     */
    public function sources(
        int $userId,
        string $by,
        int $from,
        int $to,
        int $now,
        int $limit,
        int $offset
    ): array {
        [$sourceJoin, $id, $name] = $this->source($by);
        $stmt = $this->conn->prepareRead(
            "SELECT $id AS id, $name AS name, COUNT(*) AS customers
             FROM (" . $this->paying() . ") cu
             $sourceJoin
             WHERE cu.first_paid >= ? AND cu.first_paid < ?
             GROUP BY $id, $name
             ORDER BY customers DESC, $id IS NULL, $id
             LIMIT ? OFFSET ?"
        );
        $this->conn->bind($stmt, 'iiiiiiiiii', [$userId, $now, $now, $now, $userId, $userId, $from, $to, $limit, $offset]);

        return array_map(static fn (array $row): array => [
            'id' => self::idOf($row['id']),
            'name' => $row['name'] === null ? null : (string) $row['name'],
            'customers' => self::count($row['customers'], 'customers'),
        ], $this->conn->fetchAll($stmt));
    }

    /**
     * One row per paying customer of the account: first payment, the moment
     * they were last active (both unix seconds) and their first click. Binds,
     * in order: user, now (payment cutoff), now, now, user, user.
     */
    private function paying(): string
    {
        return "SELECT c.customer_id, c.user_id, c.first_click_id, p.first_paid,
                       GREATEST(p.last_paid, COALESCE(s.covered_until, 0)) AS last_active
                FROM 202_customers c
                INNER JOIN (
                    SELECT pr.customer_id, MIN(pr.occurred_at) AS first_paid, MAX(pr.occurred_at) AS last_paid
                    FROM 202_revenue_events pr
                    WHERE pr.user_id = ? AND pr.occurred_at <= ? AND pr.amount > 0 AND pr.event_type IN ('purchase', 'renewal', 'one_time')
                      AND NOT EXISTS (SELECT 1 FROM 202_revenue_events vd
                          WHERE vd.user_id = pr.user_id
                            AND vd.idempotency_key = CASE
                                WHEN pr.conv_id IS NOT NULL THEN CONCAT('void:conv:', pr.conv_id)
                                WHEN pr.idempotency_key LIKE 'reinstate:conv:%'
                                    THEN CONCAT('void:', SUBSTRING(pr.idempotency_key, 11))
                            END)
                    GROUP BY pr.customer_id
                ) p ON p.customer_id = c.customer_id
                LEFT JOIN (
                    SELECT sb.customer_id,
                           MAX(CASE WHEN sb.status IN ('active', 'past_due') THEN ?
                                    ELSE LEAST(GREATEST(CAST(sb.current_period_end AS SIGNED) - 1, 0), ?) END)
                               AS covered_until
                    FROM 202_subscriptions sb
                    WHERE sb.user_id = ? AND sb.status <> 'trialing'
                    GROUP BY sb.customer_id
                ) s ON s.customer_id = c.customer_id
                WHERE c.user_id = ? AND c.merged_into_customer_id IS NULL";
    }

    /**
     * A condition keeping only the rows of $sourceIds (null among them: the
     * rows with no source), its bind types and values; nothing for null.
     *
     * @param ?list<?int> $sourceIds
     * @return array{0: string, 1: string, 2: list<int>}
     */
    private static function only(string $id, ?array $sourceIds): array
    {
        if ($sourceIds === null) {
            return ['', '', []];
        }
        if ($id === 'NULL') {
            throw new \InvalidArgumentException('Sources named without a source dimension');
        }
        $ids = array_values(array_filter($sourceIds, static fn (?int $v): bool => $v !== null));
        $parts = [];
        if ($ids !== []) {
            $parts[] = "$id IN (" . implode(', ', array_fill(0, count($ids), '?')) . ')';
        }
        if (in_array(null, $sourceIds, true)) {
            $parts[] = "$id IS NULL";
        }
        if ($parts === []) {
            return ['AND FALSE', '', []];
        }

        return ['AND (' . implode(' OR ', $parts) . ')', str_repeat('i', count($ids)), $ids];
    }

    /**
     * The joins from a paying customer (`cu`) to its source, and the source's
     * id and name; both NULL for a customer with no first click, one whose
     * first click's source is not the account's, or with no dimension.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private function source(?string $by): array
    {
        if ($by === null) {
            return ['', 'NULL', 'NULL'];
        }
        if (!isset(self::JOINS[$by])) {
            throw new \InvalidArgumentException("No source dimension named $by");
        }
        $dim = self::JOINS[$by];
        $join = 'LEFT JOIN 202_clicks ck ON ck.click_id = cu.first_click_id AND ck.user_id = cu.user_id AND '
            . LatestVisit::isLatest('ck') . "\n" . $dim['join'];

        return [$join, $dim['id'], $dim['name']];
    }

    /** A YYYYMM number as months since year 0. */
    private static function monthKey(mixed $value): int
    {
        if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
            throw new \UnexpectedValueException('A month that is not a YYYYMM number');
        }
        $ym = (int) $value;
        $month = $ym % 100;
        if ($month < 1 || $month > 12) {
            throw new \UnexpectedValueException("Not a month: $ym");
        }

        return intdiv($ym, 100) * 12 + $month - 1;
    }

    private static function idOf(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }
        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            return (int) $value;
        }
        throw new \UnexpectedValueException('A source id that is not a whole number');
    }

    private static function count(mixed $value, string $what): int
    {
        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            return (int) $value;
        }
        throw new \UnexpectedValueException("$what is not a count");
    }

    private static function money(mixed $value, string $what): float
    {
        if (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))) {
            return (float) $value;
        }
        throw new \UnexpectedValueException("$what is not a number");
    }
}
