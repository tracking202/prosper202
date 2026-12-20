<?php

declare(strict_types=1);

namespace Prosper202\Ltv\Cohort;

use Prosper202\Database\Connection;
use Prosper202\Ltv\RevenueEventSql;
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
 * A customer whose refunds and chargebacks took back everything they paid,
 * in each currency they paid in, is left out of the cohorts, revenue and all:
 * they never kept anything, and counted as a customer who stayed until their
 * last payment they read as retention that did not happen. makeup() counts
 * them, so the report can say how many.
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

    /** Old same-second visits have no row key. Choose the same route for each dimension. */
    private const string SOURCE_VISIT_ORDER = 'ck.click_time DESC, ck.aff_campaign_id, ck.ppc_account_id';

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

    /** The revenue event (`re`) is not the offsetting adjustment of a deleted conversion. */
    private const string EVENT_NOT_A_VOID = "(re.idempotency_key IS NULL OR re.idempotency_key NOT LIKE 'void:conv:%')";

    /**
     * A deleted purchase and its void are excluded as a pair. If the writer
     * voided only the remaining balance, the linked debits before that void
     * must leave with the sale. A later revival already carries the net amount.
     * Old gross voids and debits arriving after the last void stay unchanged.
     */
    private const string NOT_NETTED_BY_VOID = "CASE WHEN re.source IN ('api', 'import') AND re.amount < 0
                      AND re.event_type IN ('refund', 'chargeback', 'adjustment')
                      AND re.external_ref IS NOT NULL AND re.external_ref <> ''
            THEN NOT EXISTS (
                SELECT 1 FROM 202_revenue_events sale
                JOIN 202_revenue_events v ON v.user_id = sale.user_id AND v.customer_id = sale.customer_id
                    AND v.currency = sale.currency AND v.source = 'conversion' AND v.event_type = 'adjustment'
                    AND (v.idempotency_key = CONCAT('void:conv:', sale.conv_id)
                         OR v.idempotency_key LIKE CONCAT('void:conv:', sale.conv_id, ':%'))
                WHERE sale.user_id = re.user_id AND sale.customer_id = re.customer_id
                  AND sale.transaction_id = re.external_ref AND sale.transaction_id = BINARY re.external_ref
                  AND sale.currency = re.currency AND sale.conv_id IS NOT NULL AND sale.event_type = 'purchase'
                  AND v.event_id > re.event_id AND sale.amount + v.amount > 0
            ) ELSE TRUE END";

    private bool $populationCreated = false;
    private bool $sourceMapCreated = false;

    public function __construct(private readonly Connection $conn)
    {
    }

    /**
     * Stage the paying population and first-click sources once for a source
     * report. With no temporary-table privilege the original reads still work.
     */
    public function stageSources(int $userId, string $by, int $from, int $to, int $now): bool
    {
        $dimension = self::JOINS[$by] ?? throw new \InvalidArgumentException("No source dimension named $by");
        try {
            $this->run("CREATE TEMPORARY TABLE p202_cohort_people (
                customer_id BIGINT UNSIGNED NOT NULL PRIMARY KEY, user_id BIGINT UNSIGNED NOT NULL,
                first_click_id BIGINT UNSIGNED NULL, first_paid BIGINT UNSIGNED NOT NULL,
                last_active BIGINT UNSIGNED NOT NULL, latest_time BIGINT UNSIGNED NULL,
                INDEX by_latest (latest_time), INDEX by_click (first_click_id, user_id, latest_time)
            ) ENGINE=InnoDB");
            $this->populationCreated = true;
            $this->run("CREATE TEMPORARY TABLE p202_cohort_sources (
                customer_id BIGINT UNSIGNED NOT NULL PRIMARY KEY, user_id BIGINT UNSIGNED NOT NULL,
                source_id BIGINT UNSIGNED NULL, source_name TEXT CHARACTER SET utf8mb4 NULL,
                INDEX by_source (source_id)
            ) ENGINE=InnoDB");
            $this->sourceMapCreated = true;
        } catch (\Throwable $error) {
            $this->clearStaging();
            error_log('Cohort temporary tables unavailable: ' . $error->getMessage());

            return false;
        }

        $this->copyRows(
            "SELECT cu.customer_id, cu.user_id, cu.first_click_id, cu.first_paid, cu.last_active, lv.click_time
             FROM (" . $this->paying() . ") cu
             LEFT JOIN 202_click_latest_visits lv ON lv.click_id = cu.first_click_id
             WHERE cu.first_paid >= ? AND cu.first_paid < ?",
            'iiiiiiiii',
            [$userId, $userId, $now, $now, $now, $userId, $userId, $from, $to],
            'INSERT INTO p202_cohort_people VALUES ',
            'ssssss'
        );

        $rank = self::SOURCE_VISIT_ORDER;
        $select = "SELECT p.customer_id, p.user_id, {$dimension['id']} AS source_id, {$dimension['name']} AS source_name,
            ROW_NUMBER() OVER (PARTITION BY p.customer_id ORDER BY $rank) AS visit_rank";
        $sourceRows = 'SELECT customer_id, user_id, source_id, source_name FROM';
        $stmt = $this->conn->prepareRead(
            'SELECT MIN(latest_time) AS lo, MAX(latest_time) AS hi FROM p202_cohort_people
             WHERE latest_time IS NOT NULL GROUP BY latest_time DIV 604800'
        );
        foreach ($this->conn->fetchAll($stmt) as $week) {
            $lo = (int) $week['lo'];
            $hi = (int) $week['hi'];
            // Constant time bounds let both engines prune the click partitions
            // before probing the primary key for the tracked latest visit.
            $this->copyRows(
                "$sourceRows ($select FROM p202_cohort_people p
                 INNER JOIN 202_clicks ck ON ck.click_id = p.first_click_id AND ck.user_id = p.user_id
                    AND ck.click_time = p.latest_time AND ck.click_time BETWEEN ? AND ?
                 {$dimension['join']} WHERE p.latest_time BETWEEN ? AND ?) visits WHERE visit_rank = 1",
                'iiii',
                [$lo, $hi, $lo, $hi],
                'INSERT INTO p202_cohort_sources VALUES ',
                'ssss'
            );
        }

        // Ordinary clicks and old data need not have a latest-visit entry.
        $missing = $this->conn->fetchOne($this->conn->prepareRead(
            'SELECT MIN(first_click_id) AS lo, MAX(first_click_id) AS hi, COUNT(DISTINCT first_click_id) AS clicks
             FROM p202_cohort_people WHERE latest_time IS NULL AND first_click_id IS NOT NULL'
        ));
        if ($missing === null) {
            throw new \UnexpectedValueException('The unindexed first-click range query answered no row');
        }
        $clicks = self::count($missing['clicks'], 'unindexed first clicks');
        if ($clicks > 0) {
            $lo = (int) $missing['lo'];
            $hi = (int) $missing['hi'];
            // A range with relatively few rows is cheaper to scan once than
            // to probe each ID across all partitions.
            if ($hi - $lo < 4 * $clicks || $this->fitsClickRange($lo, $hi, $clicks)) {
                $this->copyRows(
                    "$sourceRows ($select FROM 202_clicks ck FORCE INDEX (click_id)
                     STRAIGHT_JOIN p202_cohort_people p ON p.first_click_id = ck.click_id AND p.user_id = ck.user_id
                     {$dimension['join']} WHERE ck.click_id BETWEEN ? AND ? AND ck.user_id = ?
                        AND p.latest_time IS NULL) visits WHERE visit_rank = 1",
                    'iii',
                    [$lo, $hi, $userId],
                    'INSERT INTO p202_cohort_sources VALUES ',
                    'ssss'
                );
            } else {
                $this->copyRows(
                    "$sourceRows ($select FROM p202_cohort_people p
                     STRAIGHT_JOIN 202_clicks ck FORCE INDEX (click_id)
                        ON ck.click_id = p.first_click_id AND ck.user_id = p.user_id
                     {$dimension['join']} WHERE p.latest_time IS NULL AND p.first_click_id IS NOT NULL) visits
                     WHERE visit_rank = 1",
                    '',
                    [],
                    'INSERT INTO p202_cohort_sources VALUES ',
                    'ssss'
                );
            }
        }

        return true;
    }

    /**
     * Sparsely allocated IDs can still have few rows. Limit the index walk
     * used to decide whether the range is crowded with unrelated clicks.
     */
    private function fitsClickRange(int $lo, int $hi, int $clicks): bool
    {
        $stmt = $this->conn->prepareRead(
            'SELECT click_id FROM 202_clicks FORCE INDEX (click_id)
             WHERE click_id BETWEEN ? AND ? LIMIT ?, 1'
        );
        $this->conn->bind($stmt, 'iii', [$lo, $hi, 12 * $clicks]);

        return $this->conn->fetchOne($stmt) === null;
    }

    /** Drop the request's connection-local tables. */
    public function clearStaging(): void
    {
        try {
            if ($this->sourceMapCreated) {
                $this->run('DROP TEMPORARY TABLE IF EXISTS p202_cohort_sources');
            }
        } catch (\Throwable $error) {
            error_log('Cohort source staging cleanup failed: ' . $error->getMessage());
        }
        try {
            if ($this->populationCreated) {
                $this->run('DROP TEMPORARY TABLE IF EXISTS p202_cohort_people');
            }
        } catch (\Throwable $error) {
            error_log('Cohort population staging cleanup failed: ' . $error->getMessage());
        }
        $this->sourceMapCreated = $this->populationCreated = false;
    }

    /** @return array{string, list<int>} */
    private function population(int $userId, int $now): array
    {
        return $this->populationCreated
            ? ['p202_cohort_people', []]
            : ['(' . $this->paying() . ')', [$userId, $userId, $now, $now, $now, $userId, $userId]];
    }

    /**
     * Stream a plain read to a private temporary file. The connection can
     * insert rows after the read ends, without a locking INSERT ... SELECT
     * or a result set sized to the account in PHP memory.
     *
     * @param list<int> $values
     */
    private function copyRows(string $query, string $types, array $values, string $insert, string $rowTypes): void
    {
        $stream = tmpfile();
        if ($stream === false) {
            throw new \RuntimeException('Could not allocate a cohort staging file');
        }
        try {
            $stmt = $this->conn->prepareRead($query);
            $this->conn->bind($stmt, $types, $values);
            $this->conn->eachRow($stmt, static function (array $row) use ($stream): void {
                $line = json_encode(array_values($row), JSON_THROW_ON_ERROR) . "\n";
                if (fwrite($stream, $line) !== strlen($line)) {
                    throw new \RuntimeException('Could not write cohort staging rows');
                }
            });
            rewind($stream);
            $placeholders = '(' . implode(',', array_fill(0, strlen($rowTypes), '?')) . ')';
            while (!feof($stream)) {
                $batch = [];
                for ($count = 0; $count < 750 && ($line = fgets($stream)) !== false; $count++) {
                    array_push($batch, ...json_decode($line, true, 512, JSON_THROW_ON_ERROR));
                }
                if ($count > 0) {
                    $this->run($insert . implode(',', array_fill(0, $count, $placeholders)), str_repeat($rowTypes, $count), $batch);
                }
            }
        } finally {
            fclose($stream);
        }
    }

    /** @param list<int|string|null> $values */
    private function run(string $query, string $types = '', array $values = []): void
    {
        $stmt = $this->conn->prepareRead($query);
        try {
            $this->conn->bind($stmt, $types, $values);
            $this->conn->execute($stmt);
        } finally {
            $stmt->close();
        }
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
        [$sourceJoin, $id, $name, $sourceBinds] = $this->source($by, $userId);
        [$population, $populationBinds] = $this->population($userId, $now);
        [$only, $onlyTypes, $onlyValues] = self::only($id, $sourceIds);
        $first = LocalTime::datetimeSql('cu.first_paid', $timezone, $now);
        $last = LocalTime::datetimeSql('cu.last_active', $timezone, $now);
        $stmt = $this->conn->prepareRead(
            "SELECT $id AS id, $name AS name,
                    EXTRACT(YEAR_MONTH FROM $first) AS cohort_ym,
                    EXTRACT(YEAR_MONTH FROM $last) AS last_ym,
                    COUNT(*) AS customers
             FROM $population cu
             $sourceJoin
             WHERE cu.first_paid >= ? AND cu.first_paid < ? $only
             GROUP BY $id, $name, cohort_ym, last_ym"
        );
        $this->conn->bind($stmt, str_repeat('i', count($populationBinds) + count($sourceBinds) + 2) . $onlyTypes, [
            ...$populationBinds, ...$sourceBinds, $from, $to, ...$onlyValues,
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
     * Stream revenue buckets. A source page can receive account totals from
     * the same ledger pass through $accountFn, including sources off the page.
     *
     * @param ?list<?int> $sourceIds
     * @param callable(array{id: ?int, name: ?string, cohort: int, month: int, revenue: float,
     *     other_currency: int}): void $fn
     * @param ?callable(array{id: ?int, name: ?string, cohort: int, month: int, revenue: float,
     *     other_currency: int}): void $accountFn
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
        callable $fn,
        ?callable $accountFn = null
    ): void {
        [$sourceJoin, $id, $name, $sourceBinds] = $this->source($by, $userId);
        [$population, $populationBinds] = $this->population($userId, $now);
        [$only, $sourceTypes, $sourceValues] = self::only($id, $sourceIds);
        if ($accountFn !== null) {
            if ($by === null || $sourceIds === null) {
                throw new \InvalidArgumentException('Revenue totals with a source page require source IDs');
            }
            // Source IDs are positive. Keep a bucket for selected unassigned
            // customers (0), and one combined bucket for sources off-page (-1).
            // ROLLUP then sums every source in SQL decimal precision.
            $selected = substr($only, strlen('AND '));
            $sourceColumns = "CASE WHEN $selected THEN COALESCE($id, 0) ELSE -1 END AS id, NULL AS name";
            $groupBy = 'cohort_ym, ym, id WITH ROLLUP';
            $only = '';
            $selectTypes = $sourceTypes;
            $selectValues = $sourceValues;
            $sourceTypes = '';
            $sourceValues = [];
        } else {
            $sourceColumns = "$id AS id, $name AS name";
            $groupBy = "$id, $name, cohort_ym, ym";
            $selectTypes = '';
            $selectValues = [];
        }
        $first = LocalTime::datetimeSql('cu.first_paid', $timezone, $now);
        $occurred = LocalTime::datetimeSql('re.occurred_at', $timezone, $now);
        $stmt = $this->conn->prepareRead(
            "WITH voids AS (
                 SELECT DISTINCT idempotency_key FROM 202_revenue_events
                 WHERE user_id = ? AND idempotency_key LIKE 'void:conv:%'
             )
             SELECT $sourceColumns,
                    EXTRACT(YEAR_MONTH FROM $first) AS cohort_ym,
                    EXTRACT(YEAR_MONTH FROM $occurred) AS ym,
                    COALESCE(SUM(CASE WHEN re.currency = ? THEN re.amount END), 0) AS revenue,
                    COALESCE(SUM(re.currency <> ?), 0) AS other_currency
             FROM $population cu
             INNER JOIN 202_revenue_events re ON re.customer_id = cu.customer_id AND re.user_id = cu.user_id
             LEFT JOIN voids vd ON vd.idempotency_key = CASE
                 WHEN re.conv_id IS NOT NULL THEN CONCAT('void:conv:', re.conv_id)
                 WHEN re.idempotency_key LIKE 'reinstate:conv:%'
                     THEN CONCAT('void:', SUBSTRING(re.idempotency_key, 11))
             END
             $sourceJoin
             WHERE cu.first_paid >= ? AND cu.first_paid < ? AND re.occurred_at < ?
               AND " . self::EVENT_NOT_A_VOID . " AND " . self::NOT_NETTED_BY_VOID . " AND vd.idempotency_key IS NULL $only
             GROUP BY $groupBy"
        );
        $this->conn->bind(
            $stmt,
            'i' . $selectTypes . 'ss' . str_repeat('i', count($populationBinds) + count($sourceBinds) + 3) . $sourceTypes,
            [$userId, ...$selectValues, $currency, $currency, ...$populationBinds, ...$sourceBinds, $from, $to, $to, ...$sourceValues]
        );
        $this->conn->eachRow($stmt, static function (array $row) use ($fn, $accountFn): void {
            if ($row['cohort_ym'] === null || $row['ym'] === null || (string) $row['id'] === '-1') {
                return;
            }
            $isAccountTotal = $accountFn !== null && $row['id'] === null;
            $receive = $isAccountTotal ? $accountFn : $fn;
            $receive([
                'id' => $accountFn !== null && (string) $row['id'] === '0' ? null : self::idOf($row['id']),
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
        [$sourceJoin, $id, $name, $sourceBinds] = $this->source($by, $userId);
        [$population, $populationBinds] = $this->population($userId, $now);
        $stmt = $this->conn->prepareRead(
            "SELECT $id AS id, $name AS name, COUNT(*) AS customers
             FROM $population cu
             $sourceJoin
             WHERE cu.first_paid >= ? AND cu.first_paid < ?
             GROUP BY $id, $name
             ORDER BY customers DESC, $id IS NULL, $id
             LIMIT ? OFFSET ?"
        );
        $this->conn->bind(
            $stmt,
            str_repeat('i', count($populationBinds) + count($sourceBinds) + 4),
            [...$populationBinds, ...$sourceBinds, $from, $to, $limit, $offset]
        );

        return array_map(static fn (array $row): array => [
            'id' => self::idOf($row['id']),
            'name' => $row['name'] === null ? null : (string) $row['name'],
            'customers' => self::count($row['customers'], 'customers'),
        ], $this->conn->fetchAll($stmt));
    }

    /**
     * The source page, its cohort measures and the account totals in one
     * statement for connections that cannot create temporary tables.
     *
     * @param callable(string, array<string, mixed>): void $receive
     */
    public function unstagedSourcePage(
        int $userId,
        string $by,
        string $currency,
        string $timezone,
        int $from,
        int $to,
        int $now,
        int $limit,
        int $offset,
        callable $receive
    ): void {
        $dim = self::JOINS[$by] ?? throw new \InvalidArgumentException("No source dimension named $by");
        $rank = self::SOURCE_VISIT_ORDER;
        $first = LocalTime::datetimeSql('cu.first_paid', $timezone, $now);
        $last = LocalTime::datetimeSql('cu.last_active', $timezone, $now);
        $occurred = LocalTime::datetimeSql('re.occurred_at', $timezone, $now);
        $paying = $this->paying();
        // Keep the cohort rows and their source attribution materialized so
        // MySQL can reuse them in the page, customer and revenue queries.
        $stmt = $this->conn->prepareRead(
            "WITH payers AS (
                SELECT cu.*, EXTRACT(YEAR_MONTH FROM $first) AS first_month,
                       EXTRACT(YEAR_MONTH FROM $last) AS last_month
                FROM ($paying) cu WHERE cu.first_paid >= ? AND cu.first_paid < ?
                LIMIT 18446744073709551615
            ), first_clicks AS (
                SELECT DISTINCT first_click_id, user_id FROM payers WHERE first_click_id IS NOT NULL
            ), visits AS (
                SELECT ck.click_id, ck.user_id, ck.aff_campaign_id, ck.ppc_account_id,
                       ROW_NUMBER() OVER (PARTITION BY ck.click_id, ck.user_id ORDER BY $rank) AS visit_rank
                FROM first_clicks fc
                STRAIGHT_JOIN 202_clicks ck FORCE INDEX (click_id)
                    ON ck.click_id = fc.first_click_id AND ck.user_id = fc.user_id
                LEFT JOIN 202_click_latest_visits lv ON lv.click_id = ck.click_id
                WHERE lv.click_id IS NULL OR ck.click_time = lv.click_time
            ), members AS (
                SELECT p.customer_id, p.user_id, p.first_month AS cohort_ym, p.last_month AS last_ym,
                       {$dim['id']} AS id, {$dim['name']} AS name
                FROM payers p
                LEFT JOIN visits ck ON ck.click_id = p.first_click_id AND ck.user_id = p.user_id AND ck.visit_rank = 1
                {$dim['join']}
                LIMIT 18446744073709551615
            ), source_page AS (
                SELECT id, name, COUNT(*) AS customers
                FROM members GROUP BY id, name
                ORDER BY customers DESC, id IS NULL, id
                LIMIT ? OFFSET ?
            ), scoped AS (
                SELECT m.customer_id, m.user_id, m.cohort_ym, m.last_ym,
                       CASE WHEN sp.customers IS NULL THEN -1 ELSE COALESCE(sp.id, 0) END AS bucket
                FROM members m LEFT JOIN source_page sp ON sp.id <=> m.id
                LIMIT 18446744073709551615
            ), counts AS (
                SELECT cohort_ym, last_ym, bucket, COUNT(*) AS customers
                FROM scoped GROUP BY cohort_ym, last_ym, bucket WITH ROLLUP
            ), voids AS (
                SELECT DISTINCT idempotency_key FROM 202_revenue_events
                WHERE user_id = ? AND idempotency_key LIKE 'void:conv:%'
            ), income AS (
                SELECT m.cohort_ym, EXTRACT(YEAR_MONTH FROM $occurred) AS ym, m.bucket,
                       COALESCE(SUM(CASE WHEN re.currency = ? THEN re.amount END), 0) AS revenue,
                       COALESCE(SUM(re.currency <> ?), 0) AS other_currency
                FROM scoped m
                STRAIGHT_JOIN 202_revenue_events re FORCE INDEX (user_customer_time)
                    ON re.customer_id = m.customer_id AND re.user_id = m.user_id
                LEFT JOIN voids vd ON vd.idempotency_key = CASE
                    WHEN re.conv_id IS NOT NULL THEN CONCAT('void:conv:', re.conv_id)
                    WHEN re.idempotency_key LIKE 'reinstate:conv:%'
                        THEN CONCAT('void:', SUBSTRING(re.idempotency_key, 11))
                END
                WHERE re.occurred_at < ? AND " . self::EVENT_NOT_A_VOID . " AND " . self::NOT_NETTED_BY_VOID . " AND vd.idempotency_key IS NULL
                GROUP BY m.cohort_ym, ym, m.bucket WITH ROLLUP
            )
            SELECT 0 AS kind, id, name, NULL AS cohort_ym, NULL AS ym, customers, NULL AS revenue, NULL AS other_currency
            FROM source_page
            UNION ALL
            SELECT 1, bucket, NULL, cohort_ym, last_ym, customers, NULL, NULL
            FROM counts WHERE cohort_ym IS NOT NULL AND last_ym IS NOT NULL AND (bucket IS NULL OR bucket >= 0)
            UNION ALL
            SELECT 2, bucket, NULL, cohort_ym, ym, NULL, revenue, other_currency
            FROM income WHERE cohort_ym IS NOT NULL AND ym IS NOT NULL AND (bucket IS NULL OR bucket >= 0)
            ORDER BY kind, customers DESC, id IS NULL, id"
        );
        $this->conn->bind($stmt, 'iiiiiiiiiiiissi', [
            $userId, $userId, $now, $now, $now, $userId, $userId, $from, $to, $limit, $offset,
            $userId, $currency, $currency, $to,
        ]);
        $this->conn->eachRow($stmt, static function (array $row) use ($receive): void {
            if ((int) $row['kind'] === 0) {
                $receive('page', [
                    'id' => self::idOf($row['id']),
                    'name' => $row['name'] === null ? null : (string) $row['name'],
                    'customers' => self::count($row['customers'], 'customers'),
                ]);

                return;
            }
            $account = $row['id'] === null;
            $id = (string) $row['id'] === '0' ? null : self::idOf($row['id']);
            $common = ['id' => $id, 'cohort' => self::monthKey($row['cohort_ym'])];
            if ((int) $row['kind'] === 1) {
                $receive($account ? 'customers' : 'sourceCustomers', $common + [
                    'last' => self::monthKey($row['ym']),
                    'customers' => self::count($row['customers'], 'customers'),
                ]);

                return;
            }
            $receive($account ? 'revenue' : 'sourceRevenue', $common + [
                'month' => self::monthKey($row['ym']),
                'revenue' => self::money($row['revenue'], 'revenue'),
                'other_currency' => self::count($row['other_currency'], 'other_currency'),
            ]);
        });
    }

    /**
     * Who first paid in [$from, $to): `refunded`, the customers then
     * refunded in full, whom every other read here leaves out; and of the
     * others, `customers` and how many have no subscription
     * (`without_subscription`), whose activity ends with their last payment.
     *
     * @return array{refunded: int, customers: int, without_subscription: int}
     */
    public function makeup(int $userId, int $from, int $to, int $now): array
    {
        $stmt = $this->conn->prepareRead(
            'SELECT COALESCE(SUM(cu.kept = 0), 0) AS refunded, COALESCE(SUM(cu.kept = 1), 0) AS customers,
                    COALESCE(SUM(cu.kept = 1 AND cu.covered_until IS NULL), 0) AS without_subscription
             FROM (' . $this->paying(null) . ') cu
             WHERE cu.first_paid >= ? AND cu.first_paid < ?'
        );
        $this->conn->bind($stmt, 'iiiiiiiii', [$userId, $userId, $now, $now, $now, $userId, $userId, $from, $to]);
        $rows = $this->conn->fetchAll($stmt);
        if (count($rows) !== 1) {
            throw new \UnexpectedValueException('Who first paid is not one row');
        }

        return [
            'refunded' => self::count($rows[0]['refunded'], 'refunded customers'),
            'customers' => self::count($rows[0]['customers'], 'customers'),
            'without_subscription' => self::count($rows[0]['without_subscription'], 'customers without a subscription'),
        ];
    }

    /**
     * How far apart in calendar months, in the account's zone, the payments
     * of each customer fall who pays without a subscription, before $to:
     * months apart => how many times, one per pair of consecutive months a
     * customer paid in. CohortReport::maturingMonths() reads it. Customers
     * with a subscription are active through what it covers, so how often
     * they pay says nothing about when they left.
     *
     * @return array<int, int>
     */
    public function paymentGaps(int $userId, string $timezone, int $to, int $now): array
    {
        $paid = LocalTime::datetimeSql('pr.occurred_at', $timezone, $now);
        $stmt = $this->conn->prepareRead(
            "SELECT g.gap, COUNT(*) AS pairs
             FROM (
                 SELECT FLOOR(pm.ym / 100) * 12 + MOD(pm.ym, 100)
                        - LAG(FLOOR(pm.ym / 100) * 12 + MOD(pm.ym, 100))
                            OVER (PARTITION BY pm.customer_id ORDER BY pm.ym) AS gap
                 FROM (
                     SELECT DISTINCT pr.customer_id, EXTRACT(YEAR_MONTH FROM $paid) AS ym
                     FROM 202_revenue_events pr
                     INNER JOIN 202_customers c ON c.customer_id = pr.customer_id AND c.user_id = pr.user_id
                     LEFT JOIN (
                         SELECT DISTINCT idempotency_key FROM 202_revenue_events
                         WHERE user_id = ? AND idempotency_key LIKE 'void:conv:%'
                     ) vd ON vd.idempotency_key = CASE
                         WHEN pr.conv_id IS NOT NULL THEN CONCAT('void:conv:', pr.conv_id)
                         WHEN pr.idempotency_key LIKE 'reinstate:conv:%'
                             THEN CONCAT('void:', SUBSTRING(pr.idempotency_key, 11))
                     END
                     WHERE pr.user_id = ? AND pr.event_type IN ('purchase', 'renewal', 'one_time')
                       AND (pr.amount > 0 OR (pr.amount = 0 AND pr.event_type = 'purchase'
                           AND pr.source = 'conversion' AND pr.idempotency_key LIKE 'reinstate:conv:%'
                           AND EXISTS (
                               SELECT 1 FROM 202_revenue_events original
                               WHERE original.user_id = pr.user_id AND original.customer_id = pr.customer_id
                                 AND original.currency = pr.currency
                                 AND original.event_type = 'purchase' AND original.amount > 0
                                 AND original.conv_id = SUBSTRING_INDEX(SUBSTRING(pr.idempotency_key, 16), ':', 1)
                           )))
                       AND pr.occurred_at < ? AND c.merged_into_customer_id IS NULL AND vd.idempotency_key IS NULL
                       AND NOT EXISTS (SELECT 1 FROM 202_subscriptions sb
                           WHERE sb.user_id = pr.user_id AND sb.customer_id = pr.customer_id
                             AND sb.status <> 'trialing')
                 ) pm
             ) g
             WHERE g.gap IS NOT NULL
             GROUP BY g.gap"
        );
        $this->conn->bind($stmt, 'iii', [$userId, $userId, $to]);
        $gaps = [];
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $gap = self::count($row['gap'], 'payment gap');
            $gaps[$gap] = self::count($row['pairs'], 'payment pairs');
        }

        return $gaps;
    }

    /**
     * One row per paying customer of the account: first payment, the moment
     * they were last active (both unix seconds), their first click, when a
     * subscription of theirs covers them to (null with none) and whether they
     * kept anything they paid (`kept`); only those who did unless $kept is
     * false (only those refunded in full) or null (both). Binds, in order:
     * user (voids), user, now (event cutoff), now, now, user, user. Read
     * events in customer order to avoid walking the account's full time
     * index and sorting the ledger again for the customer groups.
     *
     * Refunded in full is per currency: what they paid in it, less the
     * refunds and chargebacks in it, is nothing (half a cent or less) in
     * every currency they paid in.
     */
    private function paying(?bool $kept = true): string
    {
        $pay = RevenueEventSql::PAYMENT;
        $which = $kept === null ? '' : ' AND p.kept = ' . ($kept ? '1' : '0');

        return "SELECT c.customer_id, c.user_id, c.first_click_id, p.first_paid, p.kept, s.covered_until,
                       GREATEST(p.last_paid, COALESCE(s.covered_until, 0)) AS last_active
                FROM 202_customers c
                INNER JOIN (
                    SELECT pc.customer_id, MIN(pc.first_paid) AS first_paid, MAX(pc.last_paid) AS last_paid,
                           MAX(pc.paid - pc.taken_back) > 0.005 AS kept
                    FROM (
                        SELECT re.customer_id,
                               MIN(CASE WHEN $pay THEN re.occurred_at END) AS first_paid,
                               MAX(CASE WHEN $pay THEN re.occurred_at END) AS last_paid,
                               SUM(CASE WHEN $pay THEN re.amount ELSE 0 END) AS paid,
                               SUM(CASE WHEN re.event_type IN ('refund', 'chargeback')
                                             AND " . self::NOT_NETTED_BY_VOID . "
                                        THEN -re.amount ELSE 0 END)
                                   AS taken_back
                        FROM 202_revenue_events re FORCE INDEX (user_customer_time)
                        LEFT JOIN (
                            SELECT DISTINCT idempotency_key FROM 202_revenue_events
                            WHERE user_id = ? AND idempotency_key LIKE 'void:conv:%'
                        ) vd ON vd.idempotency_key = CASE
                            WHEN re.conv_id IS NOT NULL THEN CONCAT('void:conv:', re.conv_id)
                            WHEN re.idempotency_key LIKE 'reinstate:conv:%'
                                THEN CONCAT('void:', SUBSTRING(re.idempotency_key, 11))
                        END
                        WHERE re.user_id = ? AND re.occurred_at <= ?
                          AND re.event_type IN ('purchase', 'renewal', 'one_time', 'refund', 'chargeback')
                          AND vd.idempotency_key IS NULL
                        GROUP BY re.customer_id, re.currency
                    ) pc
                    GROUP BY pc.customer_id
                    HAVING MIN(pc.first_paid) IS NOT NULL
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
                WHERE c.user_id = ? AND c.merged_into_customer_id IS NULL$which";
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
     * @return array{0: string, 1: string, 2: string, 3: list<int>}
     */
    private function source(?string $by, int $userId): array
    {
        if ($by === null) {
            return ['', 'NULL', 'NULL', []];
        }
        if (!isset(self::JOINS[$by])) {
            throw new \InvalidArgumentException("No source dimension named $by");
        }
        if ($this->sourceMapCreated) {
            return [
                'LEFT JOIN p202_cohort_sources sm ON sm.customer_id = cu.customer_id AND sm.user_id = cu.user_id',
                'sm.source_id',
                'sm.source_name',
                [],
            ];
        }
        $dim = self::JOINS[$by];
        $rank = self::SOURCE_VISIT_ORDER;
        // Without a staged source map, rank visits only for first clicks
        // referenced by the account's customers, even with sparse click IDs.
        $join = "LEFT JOIN (
                    SELECT ck.click_id, ck.user_id, ck.aff_campaign_id, ck.ppc_account_id,
                        ROW_NUMBER() OVER (PARTITION BY ck.click_id ORDER BY $rank) AS visit_rank
                    FROM (
                        SELECT DISTINCT c.first_click_id, c.user_id FROM 202_customers c
                        WHERE c.user_id = ? AND c.merged_into_customer_id IS NULL AND c.first_click_id IS NOT NULL
                    ) first_clicks
                    STRAIGHT_JOIN 202_clicks ck FORCE INDEX (click_id)
                        ON ck.click_id = first_clicks.first_click_id AND ck.user_id = first_clicks.user_id
                    LEFT JOIN 202_click_latest_visits lv ON lv.click_id = ck.click_id
                    WHERE lv.click_id IS NULL OR ck.click_time = lv.click_time
                 ) ck ON ck.click_id = cu.first_click_id AND ck.user_id = cu.user_id AND ck.visit_rank = 1
                 {$dim['join']}";

        return [$join, $dim['id'], $dim['name'], [$userId]];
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
