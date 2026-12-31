<?php

declare(strict_types=1);

namespace Prosper202\Ltv;

use Prosper202\Click\LatestVisit;
use Prosper202\Database\Connection;
use Prosper202\Report\LocalTime;
use Prosper202\Spend\ClickRowCost;
use RuntimeException;

/**
 * LTV analytics reads, mirroring the Report/ layer conventions. Customer
 * views read the cached rollups on 202_customers (reconciled from the
 * 202_revenue_events ledger by ltv_maintenance); product breakdowns read the
 * ledger line items directly.
 */
final class MysqlLtvRepository implements LtvRepositoryInterface
{
    /**
     * Acquisition breakdowns join the customer's first click to a dimension
     * table. All columns here are code-owned constants, never user input.
     * A dimension row is joined only from the click's own account: a click
     * names its campaign, traffic source and landing page by id, and nothing
     * stopped a tracker naming another account's before the API checked
     * linked ids (229df10). Such a customer drops out of the breakdown, as a
     * click with no campaign does from GET /reports/breakdown.
     *
     * The first click is read at its latest visit (a redirector re-click's
     * row; breakdown() asks for it), as the spend beside it is: once, under
     * that visit's campaign, traffic source and landing page.
     *
     * acquisitionClick() joins the click itself, as ck.
     */
    private const ACQUISITION_BREAKDOWNS = [
        'campaign' => [
            'join' => 'INNER JOIN 202_aff_campaigns ref ON ref.aff_campaign_id = ck.aff_campaign_id AND ref.user_id = ck.user_id',
            'id' => 'ref.aff_campaign_id',
            'name' => 'ref.aff_campaign_name',
            'spend_col' => 'aff_campaign_id',
        ],
        'ppc_account' => [
            'join' => 'INNER JOIN 202_ppc_accounts ref ON ref.ppc_account_id = ck.ppc_account_id AND ref.user_id = ck.user_id',
            'id' => 'ref.ppc_account_id',
            'name' => 'ref.ppc_account_name',
            'spend_col' => 'ppc_account_id',
        ],
        'landing_page' => [
            'join' => 'INNER JOIN 202_landing_pages ref ON ref.landing_page_id = ck.landing_page_id AND ref.user_id = ck.user_id',
            'id' => 'ref.landing_page_id',
            'name' => 'ref.landing_page_url',
            'spend_col' => 'landing_page_id',
        ],
    ];

    /**
     * The orders GET /ltv/customers takes (`sort`, `dir`). Public so the
     * controller names them when it refuses another; the Go CLI's
     * ltvCustomerSorts and sortDirections are held to these lists
     * (TestLtvListsAreTheServers).
     */
    public const CUSTOMER_SORTS = [
        'total_revenue', 'order_count', 'last_activity_time', 'first_seen_time', 'mrr',
    ];
    public const SORT_DIRECTIONS = ['ASC', 'DESC'];

    /**
     * Actionable customer segments. Each is a self-contained WHERE fragment
     * against the `c` alias — code-owned SQL, never user input.
     */
    private const CUSTOMER_SEGMENTS = [
        'repeat' => 'c.order_count >= 2',
        'subscribers' => 'c.active_subscription_count > 0',
        'at_risk' => "EXISTS (SELECT 1 FROM 202_subscriptions s
                      WHERE s.customer_id = c.customer_id AND s.user_id = c.user_id
                        AND s.status = 'past_due')",
    ];

    /**
     * acquisitionClick()'s arithmetic: lookups of a click in one week's
     * partition that are cheaper than asking how many clicks there are, and
     * how many of them cost what reading one click does (measured: 0.6 and
     * 2.9 microseconds).
     */
    private const FREE_CLICK_LOOKUPS = 300_000;
    private const CLICK_LOOKUPS_PER_READ = 3;

    /** predict() guards — documented in every response. */
    private const CHURN_FLOOR_MONTHLY = 0.01;
    private const SUBSCRIBER_LTV_CAP_MONTHS = 60;
    private const REPEAT_RATE_CAP = 0.95;
    private const MIN_COHORT_SIZE = 20;

    /** How the last breakdown() costed its spend. */
    private ?ClickRowCost $cost = null;

    public function __construct(private Connection $conn)
    {
    }

    /** The segments customers() filters by. @return list<string> */
    public static function customerSegments(): array
    {
        return array_keys(self::CUSTOMER_SEGMENTS);
    }

    /**
     * What breakdown() (and predict()'s `by`) groups by: the acquisition
     * dimensions, and product. @return list<string>
     */
    public static function breakdowns(): array
    {
        return [...array_keys(self::ACQUISITION_BREAKDOWNS), 'product'];
    }

    public function summary(LtvQuery $query): array
    {
        return $this->conn->atOneMoment(fn (): array => $this->summaryNow($query));
    }

    /** @return array<string, mixed> summary()'s answer */
    private function summaryNow(LtvQuery $query): array
    {
        [$joins, $where, $types, $binds] = $this->buildCustomerScope($query);
        $cur = LtvCurrencies::of($this->conn, $query->userId);

        $sql = "SELECT
                COUNT(*) AS customers,
                COALESCE(SUM(c.total_revenue), 0) AS total_revenue,
                COALESCE(SUM(c.refunded_amount), 0) AS refunded_amount,
                COALESCE(SUM(c.order_count), 0) AS total_orders,
                COALESCE(AVG(c.total_revenue), 0) AS avg_ltv,
                CASE WHEN SUM(c.order_count) > 0 THEN SUM(c.total_revenue) / SUM(c.order_count) ELSE 0 END AS aov,
                SUM(CASE WHEN c.order_count >= 2 THEN 1 ELSE 0 END) AS repeat_customers,
                SUM(CASE WHEN c.order_count >= 1 THEN 1 ELSE 0 END) AS purchasing_customers,
                CASE WHEN SUM(CASE WHEN c.order_count >= 1 THEN 1 ELSE 0 END) > 0
                     THEN SUM(CASE WHEN c.order_count >= 2 THEN 1 ELSE 0 END) / SUM(CASE WHEN c.order_count >= 1 THEN 1 ELSE 0 END)
                     ELSE 0 END AS repeat_rate,
                COALESCE(SUM(c.mrr), 0) AS mrr,
                COALESCE(SUM(c.active_subscription_count), 0) AS active_subscriptions
            FROM {$cur->customers('c')}
            {$joins}
            {$where}";

        $stmt = $this->conn->prepareRead($sql);
        $this->conn->bind($stmt, $types, $binds);
        $row = $this->conn->fetchOne($stmt);
        if ($row === null) {
            return [];
        }

        // Numbers, not the DECIMAL and SUM() strings mysqli hands back
        // ("80.57000", and "2" for an order count).
        foreach (['customers', 'total_orders', 'repeat_customers', 'purchasing_customers', 'active_subscriptions'] as $count) {
            $row[$count] = (int) $row[$count];
        }
        foreach (['total_revenue', 'refunded_amount', 'avg_ltv', 'aov', 'repeat_rate', 'mrr'] as $amount) {
            $row[$amount] = (float) $row[$amount];
        }
        $others = $cur->byKey("''", "202_customers c {$joins}", $where, $types, $binds)[''] ?? [];

        return $cur->stated($row, $others, ['avg_ltv', 'aov']);
    }

    public function customers(
        LtvQuery $query,
        string $sortBy,
        string $sortDir,
        int $limit,
        int $offset,
        ?string $search = null,
        ?string $segment = null,
        ?int $updatedSince = null
    ): array {
        return $this->conn->atOneMoment(
            fn (): array => $this->customersNow($query, $sortBy, $sortDir, $limit, $offset, $search, $segment, $updatedSince)
        );
    }

    /** @return array{rows: list<array<string, mixed>>, total: int} customers()'s answer */
    private function customersNow(
        LtvQuery $query,
        string $sortBy,
        string $sortDir,
        int $limit,
        int $offset,
        ?string $search,
        ?string $segment,
        ?int $updatedSince
    ): array {
        // Refused, never replaced: an unknown sort read as total_revenue and
        // an unknown direction as DESC, so `sort=revenue` came back ranked by
        // revenue-the-default and read as the order asked for (CLAUDE.md #4).
        // LtvController refuses both first, naming the parameter.
        if (!in_array($sortBy, self::CUSTOMER_SORTS, true)) {
            throw new LtvInputException(
                'sort',
                'Invalid sort: ' . $sortBy . ' (expected ' . implode(', ', self::CUSTOMER_SORTS) . ')'
            );
        }
        $sortDir = strtoupper($sortDir);
        if (!in_array($sortDir, self::SORT_DIRECTIONS, true)) {
            throw new LtvInputException('dir', 'Invalid dir: ' . $sortDir . ' (expected ASC or DESC)');
        }

        [$joins, $where, $types, $binds] = $this->buildCustomerScope($query);

        $search = $search !== null ? trim($search) : '';
        if ($search !== '') {
            // Escape LIKE metacharacters so a literal "50%" searches for
            // "50%", then match ref, email, company or full name.
            $term = '%' . addcslashes($search, '%_\\') . '%';
            $where .= " AND (c.primary_ref LIKE ? OR c.email LIKE ? OR c.company LIKE ?
                        OR CONCAT(COALESCE(c.first_name, ''), ' ', COALESCE(c.last_name, '')) LIKE ?)";
            $types .= 'ssss';
            array_push($binds, $term, $term, $term, $term);
        }

        $segment = $segment !== null ? trim($segment) : '';
        if ($segment !== '') {
            if (!isset(self::CUSTOMER_SEGMENTS[$segment])) {
                throw new LtvInputException(
                    'segment',
                    'Invalid segment: ' . $segment . ' (expected ' . implode(', ', array_keys(self::CUSTOMER_SEGMENTS)) . ')'
                );
            }
            $where .= ' AND ' . self::CUSTOMER_SEGMENTS[$segment];
        }

        if ($updatedSince !== null) {
            $where .= ' AND c.updated_at >= ?';
            $types .= 'i';
            $binds[] = $updatedSince;
        }

        $cur = LtvCurrencies::of($this->conn, $query->userId);
        $countStmt = $this->conn->prepareRead("SELECT COUNT(*) AS total FROM 202_customers c {$joins} {$where}");
        $this->conn->bind($countStmt, $types, $binds);
        $total = (int) ($this->conn->fetchOne($countStmt)['total'] ?? 0);

        $sql = "SELECT
                c.customer_id, c.primary_ref, c.first_name, c.last_name, c.email, c.company,
                c.city, c.region, c.country, c.status,
                c.first_seen_time, c.last_activity_time, c.first_click_id,
                c.order_count, c.total_revenue, c.refunded_amount,
                c.active_subscription_count, c.mrr
            FROM {$cur->customers('c')}
            {$joins}
            {$where}
            ORDER BY c.{$sortBy} {$sortDir}, c.customer_id DESC
            LIMIT ? OFFSET ?";

        $binds[] = $limit;
        $binds[] = $offset;
        $types .= 'ii';

        $stmt = $this->conn->prepareRead($sql);
        $this->conn->bind($stmt, $types, $binds);
        $rows = $this->conn->fetchAll($stmt);

        // Numbers, as summary() answers them: mysqli hands DECIMAL back as a
        // string ("54.12500").
        $others = $cur->byCustomer(array_map(static fn (array $r): int => (int) $r['customer_id'], $rows));
        foreach ($rows as &$row) {
            foreach (['total_revenue', 'refunded_amount', 'mrr'] as $amount) {
                $row[$amount] = (float) $row[$amount];
            }
            $row = $cur->stated($row, $others[(string) $row['customer_id']] ?? []);
        }
        unset($row);

        return ['rows' => $rows, 'total' => $total];
    }

    /**
     * What the last breakdown()'s reader is told beside its spend when the
     * spend ledger has a part in its window (LedgerCost::meta()); null when
     * it has none, or for the product breakdown, which has no spend.
     *
     * @return array<string, mixed>|null
     */
    public function spendLedger(string $timezone): ?array
    {
        return $this->cost?->meta($timezone);
    }

    public function breakdown(LtvQuery $query, string $breakdownType, int $limit, int $offset): array
    {
        return $this->conn->atOneMoment(fn (): array => $this->breakdownNow($query, $breakdownType, $limit, $offset));
    }

    /** @return list<array<string, mixed>> breakdown()'s answer */
    private function breakdownNow(LtvQuery $query, string $breakdownType, int $limit, int $offset): array
    {
        $this->cost = null;
        if ($breakdownType === 'product') {
            return $this->productBreakdown($query, $limit, $offset);
        }
        if (!isset(self::ACQUISITION_BREAKDOWNS[$breakdownType])) {
            throw new LtvInputException(
                'by',
                'Invalid breakdown type: ' . $breakdownType . ' (expected campaign, ppc_account, landing_page or product)'
            );
        }
        $bd = self::ACQUISITION_BREAKDOWNS[$breakdownType];

        [$joins, $where, $types, $binds] = $this->buildCustomerScope($query);

        // Ad spend for the SAME dimension and window, from the click log,
        // costed as the reports cost it (ClickRowCost) —
        // this is what turns LTV into a scaling decision: cac = spend per
        // acquired customer, ltv_cac = revenue returned per ad dollar. The
        // spend subquery renders before the scope joins, so its binds come
        // first.
        $latest = LatestVisit::isLatest('ck');
        $spendWhere = 'sc.user_id = ? AND '
            . LatestVisit::isLatest('sc');
        $cost = $this->cost = ClickRowCost::forWindow($this->conn, $query->userId, $query->timeFrom, $query->timeTo, 'sc');
        $spendTypes = $cost->types() . 'i';
        $spendBinds = [...$cost->binds(), $query->userId];
        if ($query->timeFrom !== null) {
            $spendWhere .= ' AND sc.click_time >= ?';
            $spendTypes .= 'i';
            $spendBinds[] = $query->timeFrom;
        }
        if ($query->timeTo !== null) {
            $spendWhere .= ' AND sc.click_time <= ?';
            $spendTypes .= 'i';
            $spendBinds[] = $query->timeTo;
        }
        $spendJoin = "LEFT JOIN (
                SELECT sc.{$bd['spend_col']} AS dim_id, SUM({$cost->costSql()}) AS spend
                FROM 202_clicks sc{$cost->join()}
                WHERE {$spendWhere}
                GROUP BY sc.{$bd['spend_col']}
            ) sp ON sp.dim_id = {$bd['id']}";
        $cur = LtvCurrencies::of($this->conn, $query->userId);
        $click = $this->acquisitionClick($query);
        if ($click === null) {
            return [];
        }
        [$clickJoin, $clickTypes, $clickBinds] = $click;
        $others = $cur->byKey(
            $bd['id'],
            "202_customers c {$clickJoin} {$bd['join']} {$joins}",
            "{$where} AND {$latest}",
            $clickTypes . $types,
            [...$clickBinds, ...$binds]
        );

        $sql = "SELECT
                {$bd['id']} AS id,
                {$bd['name']} AS name,
                COUNT(*) AS customers,
                COALESCE(SUM(c.total_revenue), 0) AS total_revenue,
                COALESCE(AVG(c.total_revenue), 0) AS avg_ltv,
                COALESCE(SUM(c.order_count), 0) AS total_orders,
                CASE WHEN SUM(c.order_count) > 0 THEN SUM(c.total_revenue) / SUM(c.order_count) ELSE 0 END AS aov,
                CASE WHEN SUM(CASE WHEN c.order_count >= 1 THEN 1 ELSE 0 END) > 0
                     THEN SUM(CASE WHEN c.order_count >= 2 THEN 1 ELSE 0 END) / SUM(CASE WHEN c.order_count >= 1 THEN 1 ELSE 0 END)
                     ELSE 0 END AS repeat_rate,
                COALESCE(SUM(c.mrr), 0) AS mrr,
                COALESCE(sp.spend, 0) AS spend,
                CASE WHEN COUNT(*) > 0 THEN COALESCE(sp.spend, 0) / COUNT(*) ELSE 0 END AS cac,
                CASE WHEN COALESCE(sp.spend, 0) > 0 THEN SUM(c.total_revenue) / sp.spend ELSE 0 END AS ltv_cac
            FROM {$cur->customers('c')}
            {$clickJoin}
            {$bd['join']}
            {$spendJoin}
            {$joins}
            {$where} AND {$latest}
            GROUP BY {$bd['id']}, {$bd['name']}, sp.spend
            ORDER BY total_revenue DESC, {$bd['id']} ASC
            LIMIT ? OFFSET ?";

        $binds = array_merge($clickBinds, $spendBinds, $binds, [$limit, $offset]);
        $types = $clickTypes . $spendTypes . $types . 'ii';

        $stmt = $this->conn->prepareRead($sql);
        $this->conn->bind($stmt, $types, $binds);

        return array_map(static fn (array $row): array => $cur->stated(LtvNumbers::integers(
            LtvNumbers::decimals($row, ['total_revenue', 'avg_ltv', 'aov', 'repeat_rate', 'mrr', 'spend', 'cac', 'ltv_cac']),
            ['customers', 'total_orders']
        ), $others[(string) $row['id']] ?? [], ['avg_ltv', 'aov', 'ltv_cac']), $this->conn->fetchAll($stmt));
    }

    /**
     * breakdown()'s join of the scope's customers to their first clicks, or
     * null when none of them has one.
     *
     * 202_clicks is partitioned by the week of click_time, so a click looked
     * up by its id is looked for in every week the account has clicks in. The
     * server counts that as one read, and read an account's 800,000 clicks to
     * place the 275 customers of its week. The join starts from the customers
     * while their lookups cost less than those reads would; past that the
     * order is the server's. Every click of the account is inside the bound,
     * with an hour for the ones that land while the report runs.
     *
     * @return array{0: string, 1: string, 2: list<int>}|null join, types, binds
     */
    private function acquisitionClick(LtvQuery $query): ?array
    {
        [$joins, $where, $types, $binds] = $this->buildCustomerScope($query);
        $stmt = $this->conn->prepareRead(
            "SELECT COUNT(*) AS customers FROM 202_customers c {$joins} {$where} AND c.first_click_id IS NOT NULL"
        );
        $this->conn->bind($stmt, $types, $binds);
        $customers = (int) ($this->conn->fetchOne($stmt)['customers'] ?? 0);

        $stmt = $this->conn->prepareRead(
            'SELECT MIN(click_time) AS first_at, MAX(click_time) AS last_at FROM 202_clicks WHERE user_id = ?'
        );
        $this->conn->bind($stmt, 'i', [$query->userId]);
        $span = $this->conn->fetchOne($stmt) ?? [];
        if ($customers === 0 || !isset($span['first_at'], $span['last_at'])) {
            return null;
        }
        [$from, $to] = [(int) $span['first_at'], max((int) $span['last_at'], time()) + 3600];

        $lookups = $customers * (2 + intdiv($to - $from, 7 * 86400));
        if ($lookups > self::FREE_CLICK_LOOKUPS) {
            // Whether the account has that many clicks, counting no further.
            $enough = intdiv($lookups, self::CLICK_LOOKUPS_PER_READ);
            $stmt = $this->conn->prepareRead(
                'SELECT COUNT(*) AS clicks FROM (SELECT 1 FROM 202_clicks WHERE user_id = ? LIMIT ?) AS some'
            );
            $this->conn->bind($stmt, 'ii', [$query->userId, $enough]);
            if ((int) ($this->conn->fetchOne($stmt)['clicks'] ?? 0) < $enough) {
                return [
                    'INNER JOIN 202_clicks ck ON ck.click_id = c.first_click_id AND ck.user_id = c.user_id',
                    '',
                    [],
                ];
            }
        }

        return [
            'STRAIGHT_JOIN 202_clicks ck ON ck.click_id = c.first_click_id AND ck.user_id = c.user_id
                AND ck.click_time BETWEEN ? AND ?',
            'ii',
            [$from, $to],
        ];
    }

    /**
     * LTV maturation by acquisition cohort: customers grouped by the month
     * they were first seen, with their lifetime revenue bucketed by months
     * since acquisition. Shows how fast LTV pays back — the number that
     * decides how aggressively acquisition can be financed.
     *
     * The months are $timezone's calendar months (LocalTime): the window used
     * to start at date()'s first of the month, in whatever zone the PHP
     * process ran, while the rows were grouped by FROM_UNIXTIME() in the
     * database session's zone, so a customer acquired near a month's edge
     * could be counted in the window and grouped into the month before it —
     * an extra, partial cohort the window never asked for.
     *
     * @param string $timezone the account's zone (a name PHP knows)
     * @return list<array<string, mixed>> newest cohort first; keys
     *         cohort_month (Y-m), customers, m0..m4, m5_plus,
     *         total_revenue, ltv_per_customer
     */
    public function cohorts(int $userId, int $months = 6, ?int $now = null, string $timezone = 'UTC'): array
    {
        return $this->conn->atOneMoment(fn (): array => $this->cohortsNow($userId, $months, $now, $timezone));
    }

    /** @return list<array<string, mixed>> cohorts()'s answer */
    private function cohortsNow(int $userId, int $months, ?int $now, string $timezone): array
    {
        $months = max(1, min(24, $months));
        $now = $now ?? time();
        $windowStart = (new \DateTimeImmutable('@' . $now))
            ->setTimezone(new \DateTimeZone($timezone))
            ->modify('first day of this month')
            ->setTime(0, 0, 0)
            ->modify('-' . ($months - 1) . ' months')
            ->getTimestamp();

        // Bucket = whole months between acquisition and the revenue event, on
        // the account's wall clock (clamped at 0: idempotent imports can
        // carry occurred_at slightly before first_seen). LEFT JOIN keeps
        // zero-revenue cohorts visible.
        $firstSeen = LocalTime::datetimeSql('c.first_seen_time', $timezone, $now);
        $occurred = LocalTime::datetimeSql('re.occurred_at', $timezone, $now);
        $cur = LtvCurrencies::of($this->conn, $userId);
        $stmt = $this->conn->prepareRead(
            "SELECT DATE_FORMAT(t.first_seen_local, '%Y-%m') AS cohort_month,
                    COUNT(DISTINCT t.customer_id) AS customers,
                    COALESCE(SUM(CASE WHEN t.bucket = 0 THEN t.amount END), 0) AS m0,
                    COALESCE(SUM(CASE WHEN t.bucket = 1 THEN t.amount END), 0) AS m1,
                    COALESCE(SUM(CASE WHEN t.bucket = 2 THEN t.amount END), 0) AS m2,
                    COALESCE(SUM(CASE WHEN t.bucket = 3 THEN t.amount END), 0) AS m3,
                    COALESCE(SUM(CASE WHEN t.bucket = 4 THEN t.amount END), 0) AS m4,
                    COALESCE(SUM(CASE WHEN t.bucket >= 5 THEN t.amount END), 0) AS m5_plus,
                    COALESCE(SUM(t.amount), 0) AS total_revenue
             FROM (
                 SELECT c.customer_id, {$cur->own('re.amount', 're')} AS amount, {$firstSeen} AS first_seen_local,
                        GREATEST(TIMESTAMPDIFF(MONTH, {$firstSeen}, {$occurred}), 0) AS bucket
                 FROM 202_customers c
                 LEFT JOIN 202_revenue_events re
                        ON re.customer_id = c.customer_id AND re.user_id = c.user_id
                 WHERE c.user_id = ? AND c.merged_into_customer_id IS NULL
                   AND c.first_seen_time >= ?
             ) t
             GROUP BY cohort_month
             ORDER BY cohort_month DESC"
        );
        $this->conn->bind($stmt, 'ii', [$userId, (int) $windowStart]);
        $others = !$cur->mixed() ? [] : $cur->others(
            "SELECT DATE_FORMAT({$firstSeen}, '%Y-%m') AS k, re.currency, SUM(re.amount) AS total_revenue
             FROM 202_customers c
             INNER JOIN 202_revenue_events re ON re.customer_id = c.customer_id AND re.user_id = c.user_id
             WHERE c.user_id = ? AND c.merged_into_customer_id IS NULL
               AND c.first_seen_time >= ?
             GROUP BY k, re.currency",
            'ii',
            [$userId, (int) $windowStart]
        );

        $rows = [];
        foreach ($this->conn->fetchAll($stmt) as $row) {
            // Numbers, not the DECIMAL columns' strings, as ltv_per_customer
            // already was.
            $customers = (int) $row['customers'];
            $row['customers'] = $customers;
            foreach (['m0', 'm1', 'm2', 'm3', 'm4', 'm5_plus', 'total_revenue'] as $money) {
                $row[$money] = (float) $row[$money];
            }
            $row['ltv_per_customer'] = $customers > 0
                ? round($row['total_revenue'] / $customers, 5)
                : 0.0;
            $rows[] = $cur->stated($row, $others[(string) $row['cohort_month']] ?? [], ['ltv_per_customer']);
        }

        return $rows;
    }

    public function mrr(int $userId): array
    {
        return $this->conn->atOneMoment(fn (): array => $this->mrrNow($userId));
    }

    /** @return array<string, mixed> mrr()'s answer */
    private function mrrNow(int $userId): array
    {
        $cur = LtvCurrencies::of($this->conn, $userId);
        $stmt = $this->conn->prepareRead(
            "SELECT
                COALESCE(SUM(CASE WHEN status = 'active' THEN {$cur->own('s.mrr', 's')} ELSE 0 END), 0) AS mrr,
                SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) AS active,
                SUM(CASE WHEN status = 'trialing' THEN 1 ELSE 0 END) AS trialing,
                SUM(CASE WHEN status = 'past_due' THEN 1 ELSE 0 END) AS past_due,
                SUM(CASE WHEN status = 'paused' THEN 1 ELSE 0 END) AS paused,
                SUM(CASE WHEN status = 'canceled' THEN 1 ELSE 0 END) AS canceled_total,
                SUM(CASE WHEN status = 'canceled' AND canceled_at >= ? THEN 1 ELSE 0 END) AS canceled_90d
             FROM 202_subscriptions s
             WHERE user_id = ?"
        );
        $windowStart = time() - 90 * 86400;
        $this->conn->bind($stmt, 'ii', [$windowStart, $userId]);
        $row = $this->conn->fetchOne($stmt) ?? [];

        $active = (int) ($row['active'] ?? 0);
        $canceled90 = (int) ($row['canceled_90d'] ?? 0);
        $mrr = (float) ($row['mrr'] ?? 0);

        // Documented churn definition: subscriptions canceled in the trailing
        // 90 days, divided by the population that was at risk over that window
        // (currently active + those that canceled), normalized to monthly.
        $atRisk = $active + $canceled90;
        $monthlyChurn = $atRisk > 0 ? ($canceled90 / 3) / $atRisk : 0.0;

        $others = !$cur->mixed() ? [] : $cur->others(
            "SELECT '' AS k, s.currency, SUM(s.mrr) AS mrr FROM 202_subscriptions s
             WHERE s.user_id = ? AND s.status = 'active' GROUP BY s.currency",
            'i',
            [$userId]
        );

        return $cur->stated([
            'mrr' => $mrr,
            'arr' => $mrr * 12,
            'active_subscriptions' => $active,
            'trialing' => (int) ($row['trialing'] ?? 0),
            'past_due' => (int) ($row['past_due'] ?? 0),
            'paused' => (int) ($row['paused'] ?? 0),
            'canceled_total' => (int) ($row['canceled_total'] ?? 0),
            'monthly_churn_rate' => round($monthlyChurn, 6),
            'churn_inputs' => [
                'window_days' => 90,
                'canceled_in_window' => $canceled90,
                'at_risk_population' => $atRisk,
            ],
        ], $others[''] ?? []);
    }

    /**
     * Account projection from ALREADY-COMPUTED aggregates — for callers (the
     * dashboard) that just ran summary() and mrr() and must not pay for the
     * same aggregate queries twice in one render.
     *
     * @param array<string, mixed> $summary a summary() result
     * @param array<string, mixed> $mrr an mrr() result
     * @return array<string, mixed>
     */
    public function predictFromComputed(array $summary, array $mrr): array
    {
        // The subscriber pool must use the SUMMARY's scoped MRR (the sum over
        // the queried customers) with account churn — a narrow acquisition
        // window with no subscribers must not display the whole account's
        // pool value just because the churn inputs are account-wide.
        return $this->predictFromAggregates($summary, [
            'mrr' => (float) ($summary['mrr'] ?? 0),
            'monthly_churn_rate' => (float) ($mrr['monthly_churn_rate'] ?? 0),
        ], 'account');
    }

    public function predict(LtvQuery $query, ?string $breakdownType = null): array
    {
        return $this->conn->atOneMoment(fn (): array => $this->predictNow($query, $breakdownType));
    }

    /** @return array<string, mixed> predict()'s answer */
    private function predictNow(LtvQuery $query, ?string $breakdownType): array
    {
        $accountMrr = $this->mrr($query->userId);
        $account = $this->predictFromComputed($this->summary($query), $accountMrr);

        if ($breakdownType === null) {
            return $account;
        }

        $rows = [];
        foreach ($this->breakdown($query, $breakdownType, 100, 0) as $row) {
            $customers = (int) ($row['customers'] ?? 0);
            // Defensive net: every breakdown now supplies aov/repeat_rate/mrr
            // (product included), but a future breakdown that doesn't must fall
            // back to the account projection rather than project a bogus 0.0.
            $hasProjectionInputs = array_key_exists('aov', $row) && array_key_exists('repeat_rate', $row);
            if (!$hasProjectionInputs) {
                $prediction = $account;
                $prediction['basis'] = 'account_fallback';
                $prediction['fallback_reason'] = "'{$breakdownType}' breakdown does not supply per-cohort aov/repeat_rate";
                $rows[] = [
                    'id' => $row['id'] ?? null,
                    'name' => $row['name'] ?? null,
                    'customers' => $customers,
                    'prediction' => $prediction,
                ];
                continue;
            }
            if ($customers >= self::MIN_COHORT_SIZE) {
                // Cohort projection: the COHORT's own MRR (a campaign with no
                // subscribers must not display the account-wide subscriber
                // pool) combined with account churn — per-dimension churn is
                // not tracked.
                $prediction = $this->predictFromAggregates(
                    $row,
                    [
                        'mrr' => (float) ($row['mrr'] ?? 0),
                        'monthly_churn_rate' => (float) ($accountMrr['monthly_churn_rate'] ?? 0),
                    ],
                    'cohort'
                );
            } else {
                $prediction = $account;
                $prediction['basis'] = 'account_fallback';
                $prediction['fallback_reason'] = "cohort has {$customers} customers (< " . self::MIN_COHORT_SIZE . ')';
            }
            $rows[] = [
                'id' => $row['id'] ?? null,
                'name' => $row['name'] ?? null,
                'customers' => $customers,
                'prediction' => $prediction,
            ];
        }

        return ['account' => $account, 'breakdown' => $rows];
    }

    /**
     * Deterministic projection from realized aggregates:
     *   non-subscriber LTV = aov * 1 / (1 - min(repeat_rate, 0.95))
     *   subscriber LTV     = mrr / max(monthly_churn, 1%), capped at 60x MRR
     * Every output carries its inputs and which caps applied.
     *
     * @param array<string, mixed> $aggregates summary()/breakdown() row
     * @param array<string, mixed> $mrrData mrr() result
     * @return array<string, mixed>
     */
    private function predictFromAggregates(array $aggregates, array $mrrData, string $basis): array
    {
        $customers = (int) ($aggregates['customers'] ?? 0);
        $aov = (float) ($aggregates['aov'] ?? 0);
        $repeatRate = (float) ($aggregates['repeat_rate'] ?? 0);
        $mrr = (float) ($mrrData['mrr'] ?? 0);
        $churn = (float) ($mrrData['monthly_churn_rate'] ?? 0);

        $caps = [];
        // What part of the revenue or MRR in another currency would have added is not known.
        $others = $aggregates['other_currencies'] ?? [];
        $knownOrders = !LtvCurrencies::hold($others, 'total_revenue');
        $knownMrr = !LtvCurrencies::hold($others, 'mrr');
        if (!$knownOrders || !$knownMrr) {
            $caps[] = 'not_projected_across_currencies';
        }

        $cappedRepeat = min($repeatRate, self::REPEAT_RATE_CAP);
        if ($repeatRate > self::REPEAT_RATE_CAP) {
            $caps[] = 'repeat_rate_capped_at_0.95';
        }
        // Geometric repeat-purchase projection: expected orders = 1/(1-r).
        $nonSubscriberLtv = $aov > 0 ? $aov / (1 - $cappedRepeat) : 0.0;

        $flooredChurn = max($churn, self::CHURN_FLOOR_MONTHLY);
        if ($churn < self::CHURN_FLOOR_MONTHLY) {
            $caps[] = 'churn_floored_at_1pct_monthly';
        }
        $subscriberLtv = $mrr > 0 ? $mrr / $flooredChurn : 0.0;
        $subscriberCap = $mrr * self::SUBSCRIBER_LTV_CAP_MONTHS;
        if ($subscriberLtv > $subscriberCap) {
            $subscriberLtv = $subscriberCap;
            $caps[] = 'subscriber_ltv_capped_at_60_months_mrr';
        }

        if ($customers > 0 && $customers < self::MIN_COHORT_SIZE) {
            $caps[] = 'low_sample_size';
        }

        return [
            'basis' => $basis,
            'predicted_ltv_per_customer' => $knownOrders ? round($nonSubscriberLtv, 5) : null,
            'predicted_subscriber_pool_value' => $knownMrr ? round($subscriberLtv, 5) : null,
            'inputs' => [
                'customers' => $customers,
                'aov' => $knownOrders ? round($aov, 5) : null,
                'repeat_rate' => round($repeatRate, 6),
                'mrr' => round($mrr, 5),
                'monthly_churn_rate' => round($churn, 6),
            ],
            'caps_applied' => $caps,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function productBreakdown(LtvQuery $query, int $limit, int $offset): array
    {
        // Custom-field filters describe a CUSTOMER cohort; when present the
        // line items must be scoped to that cohort's (not-merged) customers,
        // not summed account-wide. Joins render before the WHERE clause, so
        // their binds come first.
        [$cfJoins, $cfTypes, $cfBinds] = $this->customFieldJoins($query);
        $customerJoin = $cfJoins !== ''
            ? "\n            INNER JOIN 202_customers c ON c.customer_id = re.customer_id AND c.user_id = li.user_id AND c.merged_into_customer_id IS NULL" . $cfJoins
            : '';

        $pcWhere = ['li.user_id = ?', 'li.product_id IS NOT NULL'];
        $pcTypes = $cfTypes . 'i';
        $pcBinds = array_merge($cfBinds, [$query->userId]);
        if ($query->timeFrom !== null) {
            $pcWhere[] = 're.occurred_at >= ?';
            $pcTypes .= 'i';
            $pcBinds[] = $query->timeFrom;
        }
        if ($query->timeTo !== null) {
            $pcWhere[] = 're.occurred_at <= ?';
            $pcTypes .= 'i';
            $pcBinds[] = $query->timeTo;
        }
        $pcWhereClause = 'WHERE ' . implode(' AND ', $pcWhere);
        $cur = LtvCurrencies::of($this->conn, $query->userId);

        // Per-product subscriber MRR. Subscriptions carry no product_id, so a
        // subscription's MRR is attributed to the product(s) it bills for (the
        // products on its events' line items), split EVENLY across the distinct
        // products of a multi-product (bundle) subscription. This is additive —
        // summing product mrr over all products reconciles to total active MRR
        // for subscriptions that have at least one product line item (a
        // subscription with no product line items cannot be attributed and is
        // omitted). Active subscriptions only, current-state (no report-window
        // filter), matching mrr() and the acquisition breakdown's SUM(c.mrr).
        // One placeholder: user_id.
        $productMrr = static fn (string $mrr, string $by): string => "WITH sub_prod AS (
                        SELECT DISTINCT s.subscription_id, {$mrr} AS mrr, li_s.product_id, s.currency
                        FROM 202_subscriptions s
                        INNER JOIN 202_revenue_events re_s
                            ON re_s.subscription_id = s.subscription_id AND re_s.user_id = s.user_id
                        INNER JOIN 202_revenue_line_items li_s
                            ON li_s.event_id = re_s.event_id AND li_s.product_id IS NOT NULL
                        WHERE s.user_id = ? AND s.status = 'active'
                    )
                    SELECT sp.product_id{$by}, SUM(sp.mrr / sp.n) AS mrr
                    FROM (
                        SELECT product_id, mrr, currency, COUNT(*) OVER (PARTITION BY subscription_id) AS n FROM sub_prod
                    ) sp
                    GROUP BY sp.product_id{$by}";
        $mrrSubquery = "LEFT JOIN (
                    {$productMrr($cur->own('s.mrr', 's'), '')}
                ) pm ON pm.product_id = t.product_id";
        $others = !$cur->mixed() ? [] : $cur->others(
            "SELECT li.product_id AS k, re.currency, SUM(li.amount) AS total_revenue, 0 AS mrr
             FROM 202_revenue_line_items li
             INNER JOIN 202_revenue_events re ON re.event_id = li.event_id AND re.user_id = li.user_id{$customerJoin}
             {$pcWhereClause}
             GROUP BY li.product_id, re.currency",
            $pcTypes,
            $pcBinds,
            ["SELECT m.product_id AS k, m.currency, 0 AS total_revenue, m.mrr FROM (
                {$productMrr('s.mrr', ', sp.currency')}
             ) m", 'i', [$query->userId]]
        );

        // pc is one row per (product, customer): grouping the events by
        // re.customer_id yields the per-customer distinct-order count that
        // repeat_rate needs. A merged customer's events were repointed to the
        // survivor at merge time, so the stored customer_id is already correct.
        // t is one row per product, so the name and the MRR are looked up once
        // each, and re's own user_id lets a short window start from its events.
        $sql = "SELECT
                t.product_id AS id,
                COALESCE(p.name, p.sku, p.external_product_id) AS name,
                p.sku,
                t.customers,
                COALESCE(t.orders, 0) AS orders,
                COALESCE(t.units, 0) AS units,
                COALESCE(t.revenue, 0) AS total_revenue,
                t.revenue / t.customers AS avg_revenue_per_customer,
                CASE WHEN t.orders > 0 THEN t.revenue / t.orders ELSE 0 END AS aov,
                CASE WHEN t.buyers > 0 THEN t.repeat_buyers / t.buyers ELSE 0 END AS repeat_rate,
                COALESCE(pm.mrr, 0) AS mrr
            FROM (
                SELECT
                    pc.product_id,
                    COUNT(*) AS customers,
                    SUM(pc.cust_orders) AS orders,
                    SUM(pc.cust_units) AS units,
                    SUM(pc.cust_revenue) AS revenue,
                    SUM(CASE WHEN pc.cust_orders >= 1 THEN 1 ELSE 0 END) AS buyers,
                    SUM(CASE WHEN pc.cust_orders >= 2 THEN 1 ELSE 0 END) AS repeat_buyers
                FROM (
                    SELECT
                        li.product_id,
                        re.customer_id,
                        COUNT(DISTINCT CASE WHEN re.event_type IN ('purchase','renewal','one_time')
                                            THEN re.event_id END) AS cust_orders,
                        SUM(li.quantity) AS cust_units,
                        SUM({$cur->own('li.amount', 're')}) AS cust_revenue
                    FROM 202_revenue_line_items li
                    INNER JOIN 202_revenue_events re
                        ON re.event_id = li.event_id AND re.user_id = li.user_id{$customerJoin}
                    {$pcWhereClause}
                    GROUP BY li.product_id, re.customer_id
                ) pc
                GROUP BY pc.product_id
            ) t
            INNER JOIN 202_products p ON p.product_id = t.product_id
            {$mrrSubquery}
            ORDER BY total_revenue DESC, t.product_id ASC
            LIMIT ? OFFSET ?";

        // Bind order follows SQL text: pc's cf-join + WHERE binds, then the MRR
        // subquery's user_id, then LIMIT/OFFSET.
        $binds = array_merge($pcBinds, [$query->userId, $limit, $offset]);
        $types = $pcTypes . 'iii';

        $stmt = $this->conn->prepareRead($sql);
        $this->conn->bind($stmt, $types, $binds);

        // units is a sum of DECIMAL(12,3) quantities: a measure, 1.5 as well as 2.
        return array_map(static fn (array $row): array => $cur->stated(LtvNumbers::integers(
            LtvNumbers::decimals($row, ['units', 'total_revenue', 'avg_revenue_per_customer', 'aov', 'repeat_rate', 'mrr']),
            ['customers', 'orders']
        ), $others[(string) $row['id']] ?? [], ['avg_revenue_per_customer', 'aov']), $this->conn->fetchAll($stmt));
    }

    /**
     * Shared customer scoping: account + not-merged + acquisition window +
     * up to 3 custom-field filter joins.
     *
     * @return array{0: string, 1: string, 2: string, 3: list<mixed>} joins, where, types, binds
     */
    private function buildCustomerScope(LtvQuery $query): array
    {
        // Placeholders bind in SQL text order: the custom-field JOINs render
        // before the WHERE clause, so their params must come first.
        [$joins, $joinTypes, $joinBinds] = $this->customFieldJoins($query);

        $where = ['c.user_id = ?', 'c.merged_into_customer_id IS NULL'];
        $whereTypes = 'i';
        $whereBinds = [$query->userId];
        if ($query->timeFrom !== null) {
            $where[] = 'c.first_seen_time >= ?';
            $whereTypes .= 'i';
            $whereBinds[] = $query->timeFrom;
        }
        if ($query->timeTo !== null) {
            $where[] = 'c.first_seen_time <= ?';
            $whereTypes .= 'i';
            $whereBinds[] = $query->timeTo;
        }

        return [
            $joins,
            'WHERE ' . implode(' AND ', $where),
            $joinTypes . $whereTypes,
            array_merge($joinBinds, $whereBinds),
        ];
    }

    /**
     * The up-to-3 custom-field filter joins against the `c` customers alias.
     * column/op are validated against allowlists in LtvQuery; only the value
     * is bound.
     *
     * @return array{0: string, 1: string, 2: list<mixed>} join SQL, bind types, binds
     */
    private function customFieldJoins(LtvQuery $query): array
    {
        $joins = '';
        $types = '';
        $binds = [];
        foreach ($query->customFieldFilters as $i => $filter) {
            $alias = 'cfv' . $i;
            $joins .= " INNER JOIN 202_customer_field_values {$alias}
                ON {$alias}.customer_id = c.customer_id AND {$alias}.field_id = ?
                AND {$alias}.{$filter['column']} {$filter['op']} ?";
            $types .= 'i' . ($filter['column'] === 'value_text' ? 's' : 'd');
            $binds[] = (int) $filter['fieldId'];
            $binds[] = $filter['column'] === 'value_text' ? (string) $filter['value'] : (float) $filter['value'];
        }

        return [$joins, $types, $binds];
    }
}
