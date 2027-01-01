<?php

declare(strict_types=1);

namespace Prosper202\Attribution;

use Api\V3\Controllers\UsersController;
use Prosper202\Click\LatestVisit;
use Prosper202\Conversion\Ledger\Amount;
use Prosper202\Conversion\Ledger\RowCurrency;
use Prosper202\Database\Connection;
use Prosper202\Report\AccountZone;
use Prosper202\Report\LocalTime;
use Prosper202\Spend\ClickRowCost;

/**
 * The multi-touch reads (plan §6.3 "Reports"): grouped credits joined to
 * the clicks' own dimensions, the model comparison, the journey metrics and
 * one conversion's journey explained.
 *
 * Three independent aggregates meet in a breakdown row, each over its own
 * rows and its own clock, because they answer different questions:
 *
 * - attributed conversions and revenue: Σ credit and Σ revenue of the
 *   touches in the dimension, for conversions whose conv_time is in range;
 * - clicks and cost: the dimension's own clicks whose click_time is in
 *   range, so ROI per source is its revenue against its own spend (the old
 *   engine charged every conversion the converting click's cost). Bots are
 *   left out and repeat-IP ("filtered") clicks are counted, the same clicks
 *   a journey can contain: they were paid for, and they are touches;
 * - assisted conversions: conversions in range whose journey has a touch in
 *   the dimension that is not the converting click. Journey-wide, so the
 *   same under every model.
 *
 * A click's cost is the reports' (ClickRowCost): its CPC, or its share of
 * what the platform billed for its ad that hour where the spend ledger has
 * it. The rollup keeps the CPCs only, since a bill arrives and settles after
 * the hour is summed, so a range the ledger has a part in has its clicks and
 * cost computed in full beside the rollup's credits and assists.
 *
 * A click is read at its latest visit (LatestVisit::isLatest()): a
 * redirector re-click gives it another 202_clicks row, and the click counts
 * once, in the dimension, at the time and for the cost of that row. Its
 * traffic source and cost are that row's too: a re-click copies the first
 * visit's, and a row written before it did carries the redirector link's.
 *
 * That is the conversion cohort, the default: the sales made in the range.
 * The click cohort (COHORT_CLICK) reads credits and assists by the clock of
 * the click each one lands on instead, so a row is the credit its own clicks
 * in range earned (whenever they converted) against those clicks' cost. That
 * is the population the classic reports count, so last-touch credit in the
 * click cohort is the classic row's revenue; `p202 report losers/winners`
 * compare against it. The rollup's credits and assists are bucketed by
 * conversion hour, so a click cohort breakdown computes those in full; its
 * clicks and cost are the conversion cohort's, and read the rollup with it.
 *
 * Every read is bounded by the account (a model id belongs to one account,
 * and each query names the account besides), and every money value is the
 * exact DECIMAL sum MySQL computes, returned as a string.
 *
 * A breakdown reads the report rollup (AttributionRollup) for the whole
 * hours of its range that are summed and clean, and computes the rest — the
 * part-hours at its edges, dirty hours, hours not summed yet — exactly, in
 * the same statement; the answer is the full computation's, byte for byte
 * (tests/Attribution/RollupMatchesFullComputationTest). When the rollup
 * cannot serve any of it, the full computation below runs as it always did.
 * The journey metrics' counts are read the same way, from the rollup's
 * journey part.
 *
 * Revenue is never added across currencies. The full computation groups the
 * credits by the currency their conversion recorded, in the statement that
 * reads the totals too (creditsOf()), and the rollup keeps a sum for each
 * (rolledCredits()). A credit itself, the conversions it adds up to, clicks,
 * cost and assists are counted once, in the row.
 *
 * The reads of one answer are of one moment (Connection::atOneMoment()).
 */
final class AttributionReports
{
    /**
     * Each dimension's group key, name and joins. A campaign, traffic source
     * or landing page is named only from the click's own account
     * (`dn.user_id = c.user_id`): a click names them by id, and nothing
     * stopped a tracker naming another account's before the API checked
     * linked ids (229df10). Such a click is still counted, under its stored
     * id, with no name — as GET /clicks and the classic reports read it.
     *
     * @var array<string, array{key: string, name: string, joins: list<string>}>
     */
    private const DIMENSIONS = [
        'campaign' => [
            'key' => 'c.aff_campaign_id',
            'name' => 'dn.aff_campaign_name',
            'joins' => ['LEFT JOIN 202_aff_campaigns dn ON dn.aff_campaign_id = c.aff_campaign_id AND dn.user_id = c.user_id'],
        ],
        'traffic_source' => [
            'key' => 'c.ppc_account_id',
            'name' => 'dn.ppc_account_name',
            'joins' => ['LEFT JOIN 202_ppc_accounts dn ON dn.ppc_account_id = c.ppc_account_id AND dn.user_id = c.user_id'],
        ],
        'landing_page' => [
            'key' => 'c.landing_page_id',
            'name' => 'dn.landing_page_nickname',
            'joins' => ['LEFT JOIN 202_landing_pages dn ON dn.landing_page_id = c.landing_page_id AND dn.user_id = c.user_id'],
        ],
        'keyword' => [
            'key' => 'ca.keyword_id',
            'name' => 'dn.keyword',
            'joins' => [
                'LEFT JOIN 202_clicks_advance ca ON ca.click_id = c.click_id',
                'LEFT JOIN 202_keywords dn ON dn.keyword_id = ca.keyword_id',
            ],
        ],
        'c1' => ['key' => 'ct.c1_id', 'name' => 'dn.c1', 'joins' => [
            'LEFT JOIN 202_clicks_tracking ct ON ct.click_id = c.click_id',
            'LEFT JOIN 202_tracking_c1 dn ON dn.c1_id = ct.c1_id',
        ]],
        'c2' => ['key' => 'ct.c2_id', 'name' => 'dn.c2', 'joins' => [
            'LEFT JOIN 202_clicks_tracking ct ON ct.click_id = c.click_id',
            'LEFT JOIN 202_tracking_c2 dn ON dn.c2_id = ct.c2_id',
        ]],
        'c3' => ['key' => 'ct.c3_id', 'name' => 'dn.c3', 'joins' => [
            'LEFT JOIN 202_clicks_tracking ct ON ct.click_id = c.click_id',
            'LEFT JOIN 202_tracking_c3 dn ON dn.c3_id = ct.c3_id',
        ]],
        'c4' => ['key' => 'ct.c4_id', 'name' => 'dn.c4', 'joins' => [
            'LEFT JOIN 202_clicks_tracking ct ON ct.click_id = c.click_id',
            'LEFT JOIN 202_tracking_c4 dn ON dn.c4_id = ct.c4_id',
        ]],
        'country' => [
            'key' => 'ca.country_id',
            'name' => 'dn.country_name',
            'joins' => [
                'LEFT JOIN 202_clicks_advance ca ON ca.click_id = c.click_id',
                'LEFT JOIN 202_locations_country dn ON dn.country_id = ca.country_id',
            ],
        ],
        'device' => [
            'key' => 'dm.device_type',
            'name' => 'dn.type_name',
            'joins' => [
                'LEFT JOIN 202_clicks_advance ca ON ca.click_id = c.click_id',
                'LEFT JOIN 202_device_models dm ON dm.device_id = ca.device_id',
                'LEFT JOIN 202_device_types dn ON dn.type_id = dm.device_type',
            ],
        ],
        // Day: the account's calendar date ({date}, which dimensionSql()
        // writes with LocalTime in the account's zone) of the conversion for
        // credits and assists, of the click for clicks and cost. In the click
        // cohort all of a row is the click's day. It was FROM_UNIXTIME() in
        // the connection's zone: the server's for the API, and UTC in the
        // cron once the report engine had set it there.
        'day' => ['key' => '{date}', 'name' => '{date}', 'joins' => []],
    ];

    public const MAX_LIMIT = 1000;

    /** Credits and assists counted by the conversion's time: the sales made in the range. */
    public const COHORT_CONVERSION = 'conversion';
    /** Credits and assists counted by the time of the click they land on: what the clicks made in the range earned. */
    public const COHORT_CLICK = 'click';

    /** A plan whose guard fails (the rollup moved under it) is made again, this often. */
    private const ROLLUP_ATTEMPTS = 3;
    /** More separate runs of servable hours than this and the report is computed in full. */
    private const MAX_RUNS = 2000;

    /**
     * The dimensions whose values are the advertiser's own, a click id in c4
     * for one: an account can have a group for every click, more than a
     * request can hold, so a page of them is chosen in SQL (pageKeys()).
     */
    private const MANY_VALUED = ['keyword', 'c1', 'c2', 'c3', 'c4'];
    /** From this many values on: a dimension with fewer is read whole in less time. */
    private const PAGED_FROM_VALUES = 2000;
    /** And while at most one part in this many of the range is read row by row: those rows are read twice. */
    private const PAGED_EXACT_PART = 20;

    /** How many hours the last breakdown or journey metrics read from the rollup (0: computed in full). */
    private int $servedHours = 0;

    /** How the last breakdown costed its clicks. */
    private ?ClickRowCost $cost = null;

    /**
     * @param bool $useRollup false computes every breakdown in full: the
     *                        reference the rollup is tested against
     * @param int $pagedFrom the values a dimension has when its page is
     *                       chosen in SQL; the tests' accounts have few
     */
    public function __construct(
        private Connection $conn,
        private bool $useRollup = true,
        private int $pagedFrom = self::PAGED_FROM_VALUES
    ) {
    }

    /** How many whole hours the last breakdown or journey metrics read from the rollup; 0 when it was computed in full. */
    public function lastServedHours(): int
    {
        return $this->servedHours;
    }

    /**
     * What the last breakdown's reader is told beside its cost when the
     * spend ledger has a part in its range (LedgerCost::meta()); null when
     * it has none and every cost is the CPC.
     *
     * @return array<string, mixed>|null
     */
    public function spendLedger(string $timezone): ?array
    {
        return $this->cost?->meta($timezone);
    }

    /** @return list<string> */
    public static function dimensions(): array
    {
        return array_keys(self::DIMENSIONS);
    }

    /** @return list<string> */
    public static function cohorts(): array
    {
        return [self::COHORT_CONVERSION, self::COHORT_CLICK];
    }

    /**
     * One row per dimension value.
     *
     * @param int|null $modelId  null: each conversion under its campaign's
     *                           model override when that model is active,
     *                           else the account default ("effective")
     * @param int      $offset   rows to skip in the report's order, to page
     *                           past MAX_LIMIT: a reader looking for the rows
     *                           with spend and little revenue needs the end
     * @param string   $cohort   COHORT_CONVERSION or COHORT_CLICK (see the class doc)
     * @param list<string>|null $keys only these rows (by key), so a reader
     *                           that wants a few rows gets them in one read
     *                           instead of paging through the report, which
     *                           computes every group for each page; groups
     *                           then counts the matching rows
     * @param string|null $timezone the account's zone, whose calendar days
     *                           group_by=day reads; null reads it from the
     *                           account (breakdownAll())
     * @param TouchSource|null $source only this traffic source's clicks, in
     *                           every column and in the totals. The rollup has
     *                           no source, so the report is computed in full
     * @return array{rows: list<array<string, mixed>>, totals: array<string, mixed>, groups: int}
     */
    public function breakdown(int $userId, ?int $modelId, ?int $compareModelId, int $defaultModelId, string $groupBy, int $from, int $to, int $limit, int $offset = 0, string $cohort = self::COHORT_CONVERSION, ?array $keys = null, ?string $timezone = null, ?TouchSource $source = null): array
    {
        $page = $limit >= 1 && $limit <= self::MAX_LIMIT + 1
            ? ['keys' => $keys, 'limit' => $limit, 'offset' => max(0, $offset)]
            : null;
        $models = [$modelId, $compareModelId, $defaultModelId];
        $all = $this->conn->atOneMoment(
            fn (): array => $this->groupsOf($userId, $models, $groupBy, $from, $to, $cohort, $timezone, $source, $page)
        );
        if ($all['groups'] !== null) {
            return $all;
        }
        $rows = $all['rows'];
        if ($keys !== null) {
            $wanted = array_flip($keys);
            $rows = array_values(array_filter($rows, static fn (array $r): bool => isset($wanted[(string) $r['key']])));
        }

        return [
            // One past MAX_LIMIT: the API reads a page with one row after it
            // to say whether rows remain (PageRows).
            'rows' => array_slice($rows, max(0, $offset), max(1, min(self::MAX_LIMIT + 1, $limit))),
            'totals' => $all['totals'],
            'groups' => count($rows),
        ];
    }

    /**
     * Every row of a breakdown, unsliced, in the report's order (attributed
     * revenue, highest first). The export reads this; a page or an API
     * response reads breakdown(), which says how many groups it left out.
     *
     * @param string|null $timezone the account's zone, whose calendar days
     *                              group_by=day reads; null reads it from the
     *                              account, as the export cron does
     * @return array{rows: list<array<string, mixed>>, totals: array<string, mixed>}
     */
    public function breakdownAll(int $userId, ?int $modelId, ?int $compareModelId, int $defaultModelId, string $groupBy, int $from, int $to, string $cohort = self::COHORT_CONVERSION, ?string $timezone = null, ?TouchSource $source = null): array
    {
        return $this->conn->atOneMoment(fn (): array => $this->breakdownAllNow($userId, $modelId, $compareModelId, $defaultModelId, $groupBy, $from, $to, $cohort, $timezone, $source));
    }

    /** @return array{rows: list<array<string, mixed>>, totals: array<string, mixed>} */
    private function breakdownAllNow(int $userId, ?int $modelId, ?int $compareModelId, int $defaultModelId, string $groupBy, int $from, int $to, string $cohort, ?string $timezone, ?TouchSource $source): array
    {
        $models = [$modelId, $compareModelId, $defaultModelId];
        $all = $this->groupsOf($userId, $models, $groupBy, $from, $to, $cohort, $timezone, $source, null);

        return ['rows' => $all['rows'], 'totals' => $all['totals']];
    }

    /**
     * The rows of a breakdown, in the report's order. When `groups` is a
     * number, `rows` is the page asked for and `groups` how many the report
     * has; when it is null, `rows` holds at least every row the page needs,
     * for the caller to filter and slice.
     *
     * @param array{0: int|null, 1: int|null, 2: int} $models the model, the one compared with, the default
     * @param array{keys: list<string>|null, limit: int, offset: int}|null $page
     * @return array{rows: list<array<string, mixed>>, totals: array<string, mixed>, groups: int|null}
     */
    private function groupsOf(
        int $userId,
        array $models,
        string $groupBy,
        int $from,
        int $to,
        string $cohort,
        ?string $timezone,
        ?TouchSource $source,
        ?array $page
    ): array {
        [$modelId, $compareModelId, $defaultModelId] = $models;
        if (!isset(self::DIMENSIONS[$groupBy])) {
            throw new \InvalidArgumentException('unknown dimension ' . $groupBy);
        }
        if (!in_array($cohort, self::cohorts(), true)) {
            throw new \InvalidArgumentException('unknown cohort ' . $cohort);
        }
        $byClick = $cohort === self::COHORT_CLICK;
        // Only the day reads a clock.
        $zone = $groupBy === 'day' ? ($timezone ?? AccountZone::read($this->conn, $userId)) : null;

        $this->servedHours = 0;
        $own = $this->ownCurrencies($userId);
        $clickCost = $this->cost = ClickRowCost::forWindow($this->conn, $userId, $from, $to);
        $rolled = $this->useRollup && $source === null;
        $withCost = !$clickCost->readsLedger();
        $parts = $rolled && !$byClick
            ? $this->rolledParts($userId, $models, $groupBy, $from, $to, $zone, $own, $withCost, $page)
            : null;
        $cost = $parts['cost']
            ?? ($rolled && $byClick && $withCost ? $this->rolledCostAlone($userId, $groupBy, $from, $to, $zone) : null)
            ?? $this->costBy($userId, $groupBy, $from, $to, $zone, $source, $clickCost);
        $assists = $parts['assists'] ?? $this->assistsBy($userId, $groupBy, $from, $to, $byClick, $zone, $source);
        $credits = fn (?int $model): array => $this->creditsOf($userId, $model, $defaultModelId, $groupBy, $from, $to, $byClick, $zone, $own, $source);
        [$primary, $totals] = $parts['primary'] ?? $credits($modelId);
        [$compare, $compareTotals] = $compareModelId === null ? [null, null] : ($parts['compare'] ?? $credits($compareModelId));

        $keys = array_unique(array_merge(array_keys($primary), array_keys($cost), array_keys($assists), array_keys($compare ?? [])));
        if (isset($parts['only'])) {
            // A page is its keys, whatever more a part was read for.
            $keys = array_intersect($keys, $parts['only']);
        }
        $rows = [];
        foreach ($keys as $k) {
            $k = (string) $k;
            $p = $primary[$k] ?? null;
            $cst = $cost[$k] ?? null;
            $name = $p['name'] ?? $cst['name'] ?? ($assists[$k]['name'] ?? ($compare[$k]['name'] ?? null));
            $costValue = $cst['cost'] ?? '0.00000';
            $row = [
                'key' => $k,
                'name' => $name,
                'clicks' => (int) ($cst['clicks'] ?? 0),
                'cost' => $costValue,
                'attributed_conversions' => $p['conversions'] ?? '0.00000000',
                'attributed_revenue' => $p['revenue'] ?? '0.00000',
                'roi' => self::roi($p, $costValue),
                'assisted_conversions' => (int) ($assists[$k]['assists'] ?? 0),
                'currency' => $own[0],
            ];
            if ($compare !== null) {
                $c = $compare[$k] ?? null;
                $row['compare_attributed_conversions'] = $c['conversions'] ?? '0.00000000';
                $row['compare_attributed_revenue'] = $c['revenue'] ?? '0.00000';
                $row['compare_roi'] = self::roi($c, $costValue);
                $row += self::listed($c, 'compare_');
            }
            $rows[] = $row + self::listed($p);
        }

        usort($rows, static function (array $a, array $b): int {
            $byRevenue = self::compareDecimal((string) $b['attributed_revenue'], (string) $a['attributed_revenue']);
            return $byRevenue !== 0 ? $byRevenue : strcmp((string) $a['key'], (string) $b['key']);
        });

        $sums = ['conversions' => $totals['count'], 'attributed_conversions' => $totals['conversions'], 'attributed_revenue' => $totals['revenue']];
        if ($compareTotals !== null) {
            $sums['compare_attributed_conversions'] = $compareTotals['conversions'];
            $sums['compare_attributed_revenue'] = $compareTotals['revenue'];
            $sums += self::listed($compareTotals, 'compare_');
        }

        return [
            'rows' => $rows,
            'totals' => $sums + self::listed($totals) + ['currency' => $own[0]],
            'groups' => $parts['groups'] ?? null,
        ];
    }

    /**
     * One model's credits by group, and over the whole report, each currency
     * apart. The totals are of the credits themselves and never of the rows
     * the click join makes: a credit whose click is gone is in them and in no
     * group, and one whose click has two latest rows (LatestVisit::isLatest())
     * is in them once.
     *
     * @param list<string> $own ownCurrencies()
     * @return array{0: array<string, array<string, mixed>>, 1: array<string, mixed>} groups by key, and the totals
     */
    private function creditsOf(int $userId, ?int $modelId, int $defaultModelId, string $groupBy, int $from, int $to, bool $byClick, ?string $timezone, array $own, ?TouchSource $touchSource): array
    {
        $time = $byClick ? 'c.click_time' : 'cr.conv_time';
        [$key, $name, $joins] = self::dimensionSql($groupBy, $time, $timezone);
        [$source, $where, $types, $binds] = $this->creditSource($userId, $modelId, $defaultModelId);
        $range = "$time BETWEEN " . $from . ' AND ' . $to;
        // A constant range of click times, so the server opens only the weeks of 202_clicks it covers.
        $span = $byClick ? $range : "$range AND " . AttributionRollup::clickSpanSql($this->conn, 'c', $userId);
        $narrow = self::ofSource($userId, $touchSource);
        // The conversion cohort's totals read no click unless a source narrows them.
        $counted = $byClick || $touchSource !== null
            ? "EXISTS (SELECT 1 FROM 202_clicks c WHERE c.click_id = cr.click_id AND c.user_id = cl.user_id AND $span AND "
                . LatestVisit::isLatest('c') . $narrow . ')'
            : $range;

        $stmt = $this->conn->prepareRead(
            "SELECT COALESCE($key, 0) AS k, " . self::nameColumn($key, $name) . " AS n, cl.currency AS currency,
                    SUM(cr.credit) AS conversions, SUM(cr.revenue) AS revenue, NULL AS cnt
             FROM $source
             JOIN 202_clicks c ON c.click_id = cr.click_id AND c.user_id = cl.user_id
             $joins
             WHERE $where AND $span AND " . LatestVisit::isLatest('c') . "$narrow
             GROUP BY k, cl.currency
             UNION ALL
             SELECT NULL, NULL, cl.currency, SUM(cr.credit), SUM(cr.revenue), COUNT(DISTINCT cr.conv_id)
             FROM $source
             WHERE $where AND $counted
             GROUP BY cl.currency"
        );
        $this->conn->bind($stmt, $types . $types, [...$binds, ...$binds]);

        $groups = [];
        $totals = self::NO_CREDITS + ['count' => 0];
        foreach ($this->conn->fetchAll($stmt) as $r) {
            if ($r['cnt'] !== null) {
                $totals = self::withCredits($totals, $r, $own);
                $totals['count'] += (int) $r['cnt'];
                continue;
            }
            $k = (string) $r['k'];
            $groups[$k] = self::withCredits($groups[$k] ?? ['name' => self::nameOf($key, $name, $r)] + self::NO_CREDITS, $r, $own);
        }

        return [$groups, $totals];
    }

    private const NO_CREDITS = ['conversions' => '0.00000000', 'revenue' => '0.00000', 'others' => []];

    /**
     * $sum with one currency's sum added: to its revenue where the currency
     * is the account's, to that currency's own line where it is another.
     * Conversions are counted over every currency.
     *
     * @param array<string, mixed> $sum
     * @param array<string, mixed> $r conversions, revenue, currency
     * @param list<string> $own
     * @return array<string, mixed>
     */
    private static function withCredits(array $sum, array $r, array $own): array
    {
        $credit = (string) $r['conversions'];
        $units = Amount::toUnits((string) $r['revenue']);
        $sum['conversions'] = self::addCredit((string) $sum['conversions'], $credit);
        // Two stored spellings of one currency are one currency.
        $code = RowCurrency::read($r['currency']);
        if (in_array($code, $own, true)) {
            $sum['revenue'] = Amount::fromUnits(Amount::toUnits((string) $sum['revenue']) + $units);
        } else {
            [$c, $u] = $sum['others'][$code] ?? ['0', 0];
            $sum['others'][$code] = [self::addCredit($c, $credit), $u + $units];
        }

        return $sum;
    }

    /**
     * The currencies whose rows are the account's own: its currency first,
     * and for an account with no preferences row also "not recorded", which
     * is how its rows are stored.
     *
     * @return non-empty-list<string>
     */
    private function ownCurrencies(int $userId): array
    {
        $known = RowCurrency::ofAccount($this->conn, $userId);
        $currency = UsersController::normalizeCurrency($known);

        return $known === $currency ? [$currency] : [$currency, $known];
    }

    /**
     * Whether every ledger row of the account is in its own currency, as
     * SQL: an index range of user_currency_click_time that is empty for
     * nearly every account. Where the account's state does not say what its
     * rolled sums without a currency are in, they are only read where this is
     * true in the same statement.
     *
     * @param list<string> $own ownCurrencies()
     */
    private function oneCurrencySql(int $userId, array $own): string
    {
        $codes = implode(', ', array_map(static fn (string $c): string => "'" . $c . "'", array_map(RowCurrency::read(...), $own)));

        return "NOT EXISTS (SELECT 1 FROM 202_conversion_logs f WHERE f.user_id = $userId AND f.currency NOT IN ($codes))";
    }

    /** @param list<string> $own */
    private function hasOneCurrency(int $userId, array $own): bool
    {
        $stmt = $this->conn->prepareRead('SELECT ' . $this->oneCurrencySql($userId, $own) . ' AS one');

        return (int) ($this->conn->fetchOne($stmt)['one'] ?? 0) === 1;
    }

    /** The sum of two Σ credit values, exact at their eight decimals. */
    private static function addCredit(string $a, string $b): string
    {
        $units = 0;
        foreach ([$a, $b] as $value) {
            [$whole, $part] = explode('.', $value) + [1 => ''];
            $units += (int) $whole * 100000000 + (int) str_pad($part, 8, '0');
        }

        return intdiv($units, 100000000) . '.' . str_pad((string) ($units % 100000000), 8, '0', STR_PAD_LEFT);
    }

    /**
     * The credits a group (or the totals) has in other currencies, as the
     * answer lists them: nothing when it has none.
     *
     * @param array<string, mixed>|null $sum
     * @return array<string, list<array{currency: string|null, attributed_conversions: string, attributed_revenue: string}>>
     */
    private static function listed(?array $sum, string $prefix = ''): array
    {
        $others = $sum['others'] ?? [];
        if ($others === []) {
            return [];
        }
        uksort($others, static fn (string $a, string $b): int => [$a === '', $a] <=> [$b === '', $b]);
        $list = [];
        foreach ($others as $code => [$credit, $units]) {
            $list[] = ['currency' => RowCurrency::forAnswer($code), 'attributed_conversions' => $credit, 'attributed_revenue' => Amount::fromUnits($units)];
        }

        return [$prefix . 'other_currencies' => $list];
    }

    /**
     * A full-computation read's name column: MAX(name) — or, where the name
     * is the key (the day), nothing, so the key's expression (LocalTime's
     * CASE over the zone's offsets) is worked out once a row, not twice.
     * nameOf() then reads the name from the key.
     */
    private static function nameColumn(string $key, string $name): string
    {
        return $name === $key ? 'NULL' : "MAX($name)";
    }

    /** @param array<string, mixed> $row */
    private static function nameOf(string $key, string $name, array $row): ?string
    {
        if ($name === $key) {
            return (string) $row['k'];
        }

        return $row['n'] !== null ? (string) $row['n'] : null;
    }

    /**
     * The credits a report reads, at any time: one model's, or each
     * conversion's effective model's.
     *
     * @return array{0: string, 1: string, 2: string, 3: list<int>}
     */
    private function creditSource(int $userId, ?int $modelId, int $defaultModelId): array
    {
        if ($modelId !== null) {
            // Ownership is part of the query, not only the caller's check: a
            // model id of another account matches no credit row here.
            return [
                // Tied to the account's own conversions, as the rollup's sums are (AttributionRollup::modelSource()).
                '202_attribution_credits cr JOIN 202_conversion_logs cl ON cl.conv_id = cr.conv_id AND cl.user_id = ?',
                'cr.model_id = (SELECT om.model_id FROM 202_attribution_models om WHERE om.model_id = ? AND om.user_id = ?)',
                'iii',
                [$userId, $modelId, $userId],
            ];
        }

        return [
            "202_attribution_credits cr
             JOIN 202_conversion_logs cl ON cl.conv_id = cr.conv_id
             LEFT JOIN 202_aff_campaigns oc ON oc.aff_campaign_id = cl.campaign_id
             LEFT JOIN 202_attribution_models om
                ON om.model_id = oc.attribution_model_id AND om.user_id = cl.user_id AND om.status = 'active'",
            'cl.user_id = ? AND cr.model_id = COALESCE(om.model_id, ?)',
            'ii',
            [$userId, $defaultModelId],
        ];
    }

    /** " AND …" keeping the 202_clicks rows (alias c) of the source asked for; '' for every source. */
    private static function ofSource(int $userId, ?TouchSource $source): string
    {
        return $source !== null ? ' AND ' . $source->sql('c', $userId) : '';
    }

    /** @return array<string, array{name: string|null, clicks: int, cost: string}> */
    private function costBy(int $userId, string $groupBy, int $from, int $to, ?string $timezone, ?TouchSource $touchSource, ClickRowCost $cost): array
    {
        [$key, $name, $joins] = self::dimensionSql($groupBy, 'c.click_time', $timezone);
        $stmt = $this->conn->prepareRead(
            "SELECT COALESCE($key, 0) AS k, " . self::nameColumn($key, $name) . " AS n, COUNT(*) AS clicks, CAST(SUM(" . $cost->costSql() . ") AS DECIMAL(30,5)) AS cost
             FROM 202_clicks c" . $cost->join() . "
             $joins
             WHERE c.user_id = ? AND c.click_time >= ? AND c.click_time <= ? AND c.click_bot = 0
               AND " . LatestVisit::isLatest('c') . self::ofSource($userId, $touchSource) . "
             GROUP BY k"
        );
        $this->conn->bind($stmt, $cost->types() . 'iii', [...$cost->binds(), $userId, $from, $to]);

        $out = [];
        foreach ($this->conn->fetchAll($stmt) as $r) {
            $out[(string) $r['k']] = ['name' => self::nameOf($key, $name, $r), 'clicks' => (int) $r['clicks'], 'cost' => (string) $r['cost']];
        }

        return $out;
    }

    /**
     * In the click cohort an assist is an assisting touch whose click's
     * latest visit is in the range, for a conversion at any time: the clock
     * its credits and cost are read by.
     *
     * @return array<string, array{name: string|null, assists: int}>
     */
    private function assistsBy(int $userId, string $groupBy, int $from, int $to, bool $byClick, ?string $timezone, ?TouchSource $touchSource): array
    {
        $time = $byClick ? 'c.click_time' : 'jm.conv_time';
        [$key, $name, $joins] = self::dimensionSql($groupBy, $time, $timezone);
        $latest = LatestVisit::isLatest('c');
        $ofSource = self::ofSource($userId, $touchSource);
        $stmt = $this->conn->prepareRead(
            "SELECT COALESCE($key, 0) AS k, " . self::nameColumn($key, $name) . " AS n, COUNT(DISTINCT j.conv_id) AS assists
             FROM 202_attribution_journey_meta jm
             JOIN 202_attribution_journeys j ON j.conv_id = jm.conv_id AND j.position + 1 < jm.touches
             JOIN 202_clicks c ON c.click_id = j.click_id
             $joins
             WHERE jm.user_id = ? AND $time >= ? AND $time <= ? AND $latest$ofSource
             GROUP BY k"
        );
        $this->conn->bind($stmt, 'iii', [$userId, $from, $to]);

        $out = [];
        foreach ($this->conn->fetchAll($stmt) as $r) {
            $out[(string) $r['k']] = ['name' => self::nameOf($key, $name, $r), 'assists' => (int) $r['assists']];
        }

        return $out;
    }

    /**
     * Journey metrics over conversions in range: length distribution, time
     * to convert, and the one-touch share by the converting click's browser
     * (plan §6.2: how much journey the browser's storage limits cost).
     *
     * The counts are read through the rollup like a breakdown (its journey
     * part, AttributionRollup::PART_JOURNEYS) and computed in full when it
     * can serve none of the range; the recent conversions are always read
     * from the rows (the newest 25 by an index).
     *
     * @return array<string, mixed>
     */
    public function journeyMetrics(int $userId, int $from, int $to): array
    {
        return $this->conn->atOneMoment(fn (): array => $this->journeyMetricsNow($userId, $from, $to));
    }

    /** @return array<string, mixed> */
    private function journeyMetricsNow(int $userId, int $from, int $to): array
    {
        $this->servedHours = 0;
        $counts = $this->useRollup ? $this->rolledJourneyCounts($userId, $from, $to) : null;
        ['summary' => $s, 'lengths' => $lengths, 'ttc' => $ttc, 'browsers' => $browsers] = $counts ?? $this->journeyCounts($userId, $from, $to);

        $browsers = array_map(static function (array $r): array {
            $n = (int) $r['conversions'];
            $one = (int) $r['one_touch'];
            return ['browser' => (string) $r['browser'], 'conversions' => $n, 'one_touch' => $one, 'one_touch_share' => $n > 0 ? round($one / $n, 4) : 0.0];
        }, $browsers);

        $conversions = (int) ($s['conversions'] ?? 0);

        return [
            'conversions' => $conversions,
            'one_touch' => (int) ($s['one_touch'] ?? 0),
            'one_touch_share' => $conversions > 0 ? round((int) $s['one_touch'] / $conversions, 4) : 0.0,
            'truncated' => (int) ($s['truncated'] ?? 0),
            'unidentified' => (int) ($s['unidentified'] ?? 0),
            'average_touches' => round((float) ($s['avg_touches'] ?? 0), 2),
            'length_distribution' => $lengths,
            'time_to_convert' => $ttc,
            'one_touch_by_browser' => $browsers,
            'recent_conversions' => $this->recentJourneys($userId, $from, $to, self::RECENT_JOURNEYS),
        ];
    }

    /**
     * Time to convert, measured from the journey's first touch: the upper
     * bound (exclusive, in seconds) of each bucket but the last, in order.
     * The difference is signed — a conversion can be dated before its own
     * click, and an unsigned one raised "BIGINT UNSIGNED value is out of
     * range" for the whole report — so such a conversion is under an hour.
     */
    private const TIME_TO_CONVERT = ['under_1h' => 3600, '1h_to_1d' => 86400, '1d_to_7d' => 604800, '7d_to_30d' => 2592000, 'over_30d' => null];

    /**
     * The time-to-convert bucket of a journey as SQL: its name, or (for the
     * rollup) its position in TIME_TO_CONVERT.
     */
    public static function timeToConvertSql(string $convTime, string $firstClickTime, bool $asIndex): string
    {
        $diff = "CAST($convTime AS SIGNED) - CAST($firstClickTime AS SIGNED)";
        $sql = 'CASE';
        $i = 0;
        foreach (self::TIME_TO_CONVERT as $name => $below) {
            $value = $asIndex ? (string) $i : "'$name'";
            $sql .= $below !== null ? " WHEN $diff < $below THEN $value" : " ELSE $value END";
            $i++;
        }

        return $sql;
    }

    /**
     * The journey counts computed in full from the rows.
     *
     * @return array{summary: array<string, mixed>, lengths: list<array{touches: int, conversions: int}>, ttc: array<string, int>, browsers: list<array<string, mixed>>}
     */
    private function journeyCounts(int $userId, int $from, int $to): array
    {
        $stmt = $this->conn->prepareRead(
            'SELECT COUNT(*) AS conversions, COALESCE(SUM(touches = 1), 0) AS one_touch,
                    COALESCE(SUM(truncated), 0) AS truncated, COALESCE(SUM(identified = 0), 0) AS unidentified,
                    COALESCE(AVG(touches), 0) AS avg_touches
             FROM 202_attribution_journey_meta WHERE user_id = ? AND conv_time >= ? AND conv_time <= ?'
        );
        $this->conn->bind($stmt, 'iii', [$userId, $from, $to]);
        $s = $this->conn->fetchOne($stmt) ?? [];

        $stmt = $this->conn->prepareRead(
            'SELECT touches, COUNT(*) AS conversions FROM 202_attribution_journey_meta
             WHERE user_id = ? AND conv_time >= ? AND conv_time <= ? GROUP BY touches ORDER BY touches'
        );
        $this->conn->bind($stmt, 'iii', [$userId, $from, $to]);
        $lengths = array_map(static fn (array $r): array => ['touches' => (int) $r['touches'], 'conversions' => (int) $r['conversions']], $this->conn->fetchAll($stmt));

        $stmt = $this->conn->prepareRead(
            'SELECT ' . self::timeToConvertSql('jm.conv_time', 'j.click_time', false) . ' AS bucket,
                    COUNT(*) AS conversions
             FROM 202_attribution_journey_meta jm
             JOIN 202_attribution_journeys j ON j.conv_id = jm.conv_id AND j.position = 0
             WHERE jm.user_id = ? AND jm.conv_time >= ? AND jm.conv_time <= ?
             GROUP BY bucket'
        );
        $this->conn->bind($stmt, 'iii', [$userId, $from, $to]);
        $ttc = array_map(static fn (): int => 0, self::TIME_TO_CONVERT);
        foreach ($this->conn->fetchAll($stmt) as $r) {
            $ttc[(string) $r['bucket']] = (int) $r['conversions'];
        }

        $stmt = $this->conn->prepareRead(
            "SELECT COALESCE(b.browser_name, 'Unknown') AS browser, COUNT(*) AS conversions, SUM(jm.touches = 1) AS one_touch
             FROM 202_attribution_journey_meta jm
             JOIN 202_attribution_journeys j ON j.conv_id = jm.conv_id AND j.position + 1 = jm.touches
             LEFT JOIN 202_clicks_advance ca ON ca.click_id = j.click_id
             LEFT JOIN 202_browsers b ON b.browser_id = ca.browser_id
             WHERE jm.user_id = ? AND jm.conv_time >= ? AND jm.conv_time <= ?
             GROUP BY browser ORDER BY conversions DESC, browser"
        );
        $this->conn->bind($stmt, 'iii', [$userId, $from, $to]);

        return ['summary' => $s, 'lengths' => $lengths, 'ttc' => $ttc, 'browsers' => $this->conn->fetchAll($stmt)];
    }

    /**
     * The journey counts through the rollup, or null when it can serve none
     * of the range. Two statements, each the rollup's journey rows of the
     * planned hours unioned with the exact rows of the rest and carrying the
     * plan's guard (rolledParts() for a breakdown): the length, flag and
     * time-to-convert counts, and the converting clicks' browsers — grouped
     * by name when the report runs, as the full computation groups them.
     *
     * @return array{summary: array<string, mixed>, lengths: list<array{touches: int, conversions: int}>, ttc: array<string, int>, browsers: list<array<string, mixed>>}|null
     */
    private function rolledJourneyCounts(int $userId, int $from, int $to): ?array
    {
        for ($attempt = 0; $attempt < self::ROLLUP_ATTEMPTS; $attempt++) {
            $plan = $this->rollupPlan($userId, false, [AttributionRollup::EFFECTIVE], 0, 'journeys', $from, $to);
            if ($plan === null) {
                return null;
            }
            $counts = $this->rolledJourneyTallies($plan);
            $browsers = $counts !== null ? $this->rolledJourneyBrowsers($plan) : null;
            if ($counts === null || $browsers === null) {
                continue;
            }
            $this->servedHours = self::plannedHours($plan);

            $byTouches = $counts[AttributionRollup::JOURNEY_LENGTH] ?? [];
            ksort($byTouches);
            $conversions = array_sum($byTouches);
            $touches = 0;
            $lengths = [];
            foreach ($byTouches as $k => $n) {
                $touches += $k * $n;
                $lengths[] = ['touches' => $k, 'conversions' => $n];
            }
            $ttc = [];
            $i = 0;
            foreach (array_keys(self::TIME_TO_CONVERT) as $name) {
                $ttc[$name] = $counts[AttributionRollup::JOURNEY_TIME_TO_CONVERT][$i++] ?? 0;
            }

            return [
                'summary' => [
                    'conversions' => $conversions,
                    'one_touch' => $byTouches[1] ?? 0,
                    'truncated' => array_sum($counts[AttributionRollup::JOURNEY_TRUNCATED] ?? []),
                    'unidentified' => array_sum($counts[AttributionRollup::JOURNEY_UNIDENTIFIED] ?? []),
                    'avg_touches' => $conversions > 0 ? $this->averageTouches($touches, $conversions) : 0,
                ],
                'lengths' => $lengths,
                'ttc' => $ttc,
                'browsers' => $browsers,
            ];
        }

        return null;
    }

    /**
     * AVG(touches) as the full computation's statement returns it: MySQL's
     * own decimal division of the same two integers (AVG over integers is
     * that division, at the same div_precision_increment).
     */
    private function averageTouches(int $touches, int $conversions): string
    {
        $stmt = $this->conn->prepareRead('SELECT ? / ? AS a');
        $this->conn->bind($stmt, 'ii', [$touches, $conversions]);
        $r = $this->conn->fetchOne($stmt);
        if ($r === null || $r['a'] === null) {
            throw new \RuntimeException('the average journey length could not be computed');
        }

        return (string) $r['a'];
    }

    /**
     * The length, flag and time-to-convert counts: dimension code => key =>
     * count, or null when the guard failed.
     *
     * @param array<string, mixed> $plan
     * @return array<int, array<int, int>>|null
     */
    private function rolledJourneyTallies(array $plan): ?array
    {
        $u = (int) $plan['user'];
        $exact = self::rangesSql('jm.conv_time', $plan['exact']);
        $branches = [];
        foreach ([AttributionRollup::JOURNEY_LENGTH, AttributionRollup::JOURNEY_TRUNCATED, AttributionRollup::JOURNEY_UNIDENTIFIED, AttributionRollup::JOURNEY_TIME_TO_CONVERT] as $dim) {
            array_push($branches, ...self::rollupBranches($plan, AttributionRollup::PART_JOURNEYS, $dim, AttributionRollup::EFFECTIVE,
                ['r.dim AS dim', 'r.dim_key AS k', 'r.n AS n', 'NULL AS guard']));
        }
        $meta = "FROM 202_attribution_journey_meta jm WHERE jm.user_id = $u AND $exact";
        $branches[] = 'SELECT ' . AttributionRollup::JOURNEY_LENGTH . ", jm.touches, 1, NULL $meta";
        $branches[] = 'SELECT ' . AttributionRollup::JOURNEY_TRUNCATED . ", jm.touches, jm.truncated, NULL $meta";
        $branches[] = 'SELECT ' . AttributionRollup::JOURNEY_UNIDENTIFIED . ", jm.touches, jm.identified = 0, NULL $meta";
        $branches[] = 'SELECT ' . AttributionRollup::JOURNEY_TIME_TO_CONVERT . ', ' . self::timeToConvertSql('jm.conv_time', 'j.click_time', true) . ", 1, NULL
                       FROM 202_attribution_journey_meta jm
                       JOIN 202_attribution_journeys j ON j.conv_id = jm.conv_id AND j.position = 0
                       WHERE jm.user_id = $u AND $exact";
        $branches[] = 'SELECT NULL, NULL, NULL, ' . self::guardSql($plan, false);

        $stmt = $this->conn->prepareRead(
            'SELECT u.dim AS dim, u.k AS k, SUM(u.n) AS n, MAX(u.guard) AS guard
             FROM (' . implode("\n UNION ALL ", $branches) . ') u GROUP BY u.dim, u.k'
        );
        $out = [];
        $guard = null;
        foreach ($this->conn->fetchAll($stmt) as $r) {
            if ($r['dim'] === null) {
                $guard = (int) $r['guard'];
                continue;
            }
            $out[(int) $r['dim']][(int) $r['k']] = (int) $r['n'];
        }

        return $guard === 1 ? $out : null;
    }

    /**
     * The converting clicks' browsers, grouped and ordered by name exactly
     * as the full computation's statement does, or null when the guard
     * failed. A NULL browser (no clicks_advance row) and a browser id with
     * no name both read 'Unknown' there, so the rollup keeps NULL apart
     * from any id (key_null) and the name is joined here.
     *
     * @param array<string, mixed> $plan
     * @return list<array<string, mixed>>|null
     */
    private function rolledJourneyBrowsers(array $plan): ?array
    {
        $u = (int) $plan['user'];
        $columns = static fn (string $conversions, string $oneTouch): array => [
            '0 AS is_guard', 'IF(r.key_null = 1, NULL, r.dim_key) AS browser_id', "$conversions AS conv_n", "$oneTouch AS one_n", 'NULL AS guard',
        ];
        $branches = array_merge(
            self::rollupBranches($plan, AttributionRollup::PART_JOURNEYS, AttributionRollup::JOURNEY_BROWSER, AttributionRollup::EFFECTIVE, $columns('r.n', '0')),
            self::rollupBranches($plan, AttributionRollup::PART_JOURNEYS, AttributionRollup::JOURNEY_BROWSER_ONE_TOUCH, AttributionRollup::EFFECTIVE, $columns('0', 'r.n')),
        );
        $branches[] = "SELECT 0, ca.browser_id, 1, jm.touches = 1, NULL
                       FROM 202_attribution_journey_meta jm
                       JOIN 202_attribution_journeys j ON j.conv_id = jm.conv_id AND j.position + 1 = jm.touches
                       LEFT JOIN 202_clicks_advance ca ON ca.click_id = j.click_id
                       WHERE jm.user_id = $u AND " . self::rangesSql('jm.conv_time', $plan['exact']);
        $branches[] = 'SELECT 1, NULL, 0, 0, ' . self::guardSql($plan, false);

        $stmt = $this->conn->prepareRead(
            "SELECT u.is_guard, COALESCE(b.browser_name, 'Unknown') AS browser, SUM(u.conv_n) AS conversions,
                    SUM(u.one_n) AS one_touch, MAX(u.guard) AS guard
             FROM (" . implode("\n UNION ALL ", $branches) . ') u
             LEFT JOIN 202_browsers b ON b.browser_id = u.browser_id
             GROUP BY u.is_guard, browser
             HAVING u.is_guard = 1 OR SUM(u.conv_n) > 0
             ORDER BY u.is_guard, conversions DESC, browser'
        );
        $out = [];
        $guard = null;
        foreach ($this->conn->fetchAll($stmt) as $r) {
            if ((int) $r['is_guard'] === 1) {
                $guard = (int) $r['guard'];
                continue;
            }
            $out[] = ['browser' => $r['browser'], 'conversions' => $r['conversions'], 'one_touch' => $r['one_touch']];
        }

        return $guard === 1 ? $out : null;
    }

    /** How many of the newest journeys journeyMetrics() lists for a drill-down. */
    public const RECENT_JOURNEYS = 25;

    /**
     * The newest attributed conversions in range, each with the shape of its
     * journey — the entry points of the journey drill-down. `amount` is what
     * the conversion counts for (CountedAmount: net of its reversals), the
     * amount its credits sum to; `recorded_amount` is the row's own.
     *
     * @return list<array{conv_id: int, conv_time: int, touches: int, identified: bool, truncated: bool, amount: string, recorded_amount: string, counted: bool, currency: string|null, campaign_name: string|null}>
     */
    public function recentJourneys(int $userId, int $from, int $to, int $limit): array
    {
        return $this->conn->atOneMoment(fn (): array => $this->recentJourneysNow($userId, $from, $to, $limit));
    }

    /** @return list<array<string, mixed>> */
    private function recentJourneysNow(int $userId, int $from, int $to, int $limit): array
    {
        $stmt = $this->conn->prepareRead(
            'SELECT jm.conv_id, jm.conv_time, jm.touches, jm.identified, jm.truncated, cl.click_payout, cl.currency,
                    cl.payable, cl.deleted, cl.superseded_reason, cl.reverses_conv_id, ac.aff_campaign_name
             FROM 202_attribution_journey_meta jm
             JOIN 202_conversion_logs cl ON cl.conv_id = jm.conv_id AND cl.user_id = jm.user_id
             LEFT JOIN 202_aff_campaigns ac ON ac.aff_campaign_id = cl.campaign_id AND ac.user_id = cl.user_id
             WHERE jm.user_id = ? AND jm.conv_time >= ? AND jm.conv_time <= ?
             ORDER BY jm.conv_time DESC, jm.conv_id DESC LIMIT ?'
        );
        $this->conn->bind($stmt, 'iiii', [$userId, $from, $to, max(1, min(500, $limit))]);

        return array_map(fn (array $r): array => [
            'conv_id' => (int) $r['conv_id'],
            'conv_time' => (int) $r['conv_time'],
            'touches' => (int) $r['touches'],
            'identified' => (int) $r['identified'] === 1,
            'truncated' => (int) $r['truncated'] === 1,
            ...CountedAmount::fields($this->conn, $r),
            'currency' => RowCurrency::forAnswer($r['currency']),
            'campaign_name' => $r['aff_campaign_name'] !== null ? (string) $r['aff_campaign_name'] : null,
        ], $this->conn->fetchAll($stmt));
    }

    /**
     * The conversions in range, newest first, with their journeys' shape;
     * with a source, those with a click from it anywhere in the journey, and
     * of each how many clicks were its and whether the converting one was.
     *
     * @return list<array<string, mixed>>
     */
    public function journeysTouchedBy(int $userId, ?TouchSource $source, int $from, int $to, int $limit, int $offset = 0): array
    {
        return $this->conn->atOneMoment(fn (): array => $this->journeysTouchedByNow($userId, $source, $from, $to, $limit, $offset));
    }

    /** @return list<array<string, mixed>> */
    private function journeysTouchedByNow(int $userId, ?TouchSource $source, int $from, int $to, int $limit, int $offset): array
    {
        $touch = '';
        $columns = '';
        if ($source !== null) {
            // DISTINCT: two visits in one second are both the latest, and the touch is one.
            $touched = 'FROM 202_attribution_journeys j JOIN 202_clicks c ON c.click_id = j.click_id AND c.user_id = jm.user_id
                WHERE j.conv_id = jm.conv_id AND ' . LatestVisit::isLatest('c') . self::ofSource($userId, $source);
            $touch = "AND EXISTS (SELECT 1 $touched)";
            $columns = ", (SELECT COUNT(DISTINCT j.position) $touched) AS source_touches,
                EXISTS (SELECT 1 $touched AND j.position + 1 = jm.touches) AS source_converted";
        }
        $stmt = $this->conn->prepareRead(
            "SELECT jm.conv_id, jm.conv_time, jm.touches, jm.identified, jm.truncated, cl.click_payout, cl.currency,
                    cl.payable, cl.deleted, cl.superseded_reason, cl.reverses_conv_id,
                    ac.aff_campaign_id, ac.aff_campaign_name$columns
             FROM 202_attribution_journey_meta jm
             JOIN 202_conversion_logs cl ON cl.conv_id = jm.conv_id AND cl.user_id = jm.user_id
             LEFT JOIN 202_aff_campaigns ac ON ac.aff_campaign_id = cl.campaign_id AND ac.user_id = cl.user_id
             WHERE jm.user_id = ? AND jm.conv_time >= ? AND jm.conv_time <= ? $touch
             ORDER BY jm.conv_time DESC, jm.conv_id DESC LIMIT ? OFFSET ?"
        );
        $this->conn->bind($stmt, 'iiiii', [$userId, $from, $to, $limit, $offset]);

        return array_map(fn (array $r): array => [
            'conv_id' => (int) $r['conv_id'],
            'conv_time' => (int) $r['conv_time'],
            'touches' => (int) $r['touches'],
            ...($source !== null ? ['source_touches' => (int) $r['source_touches'], 'source_converted' => (int) $r['source_converted'] === 1] : []),
            'identified' => (int) $r['identified'] === 1,
            'truncated' => (int) $r['truncated'] === 1,
            ...CountedAmount::fields($this->conn, $r),
            'currency' => RowCurrency::forAnswer($r['currency']),
            'campaign_id' => $r['aff_campaign_id'] !== null ? (int) $r['aff_campaign_id'] : null,
            'campaign_name' => $r['aff_campaign_name'] !== null ? (string) $r['aff_campaign_name'] : null,
        ], $this->conn->fetchAll($stmt));
    }

    /**
     * One conversion's journey, each touch's evidence (the identity signals
     * its click carried) and every model's credit — or null when the
     * conversion is not the account's.
     *
     * @return array<string, mixed>|null
     */
    public function journey(int $userId, int $convId): ?array
    {
        return $this->conn->atOneMoment(fn (): ?array => $this->journeyNow($userId, $convId));
    }

    /** @return array<string, mixed>|null */
    private function journeyNow(int $userId, int $convId): ?array
    {
        $stmt = $this->conn->prepareRead(
            'SELECT conv_id, click_id, click_payout, currency, payable, deleted, superseded_reason, reverses_conv_id, conv_time
             FROM 202_conversion_logs WHERE conv_id = ? AND user_id = ? LIMIT 1'
        );
        $this->conn->bind($stmt, 'ii', [$convId, $userId]);
        $conv = $this->conn->fetchOne($stmt);
        if ($conv === null) {
            return null;
        }

        $stmt = $this->conn->prepareRead(
            'SELECT touches, built_lookback_days, built_at, truncated, identified FROM 202_attribution_journey_meta WHERE conv_id = ?'
        );
        $this->conn->bind($stmt, 'i', [$convId]);
        $meta = $this->conn->fetchOne($stmt);

        // Each touch's click at its latest visit, as the breakdowns count it.
        // Two rows in one second (written before 1.9.79) are both latest,
        // and the touch is listed once, with whichever the server returns first.
        $stmt = $this->conn->prepareRead(
            "SELECT j.position, j.click_id, j.click_time, c.aff_campaign_id, ac.aff_campaign_name,
                    c.ppc_account_id, pa.ppc_account_name,
                    (SELECT GROUP_CONCAT(DISTINCT o.signal_type ORDER BY o.signal_type SEPARATOR ',')
                       FROM 202_identity_observations o WHERE o.click_id = j.click_id) AS signals
             FROM 202_attribution_journeys j
             LEFT JOIN 202_clicks c ON c.click_id = j.click_id
             LEFT JOIN 202_aff_campaigns ac ON ac.aff_campaign_id = c.aff_campaign_id AND ac.user_id = c.user_id
             LEFT JOIN 202_ppc_accounts pa ON pa.ppc_account_id = c.ppc_account_id AND pa.user_id = c.user_id
             WHERE j.conv_id = ? AND " . LatestVisit::isLatest('c') . " ORDER BY j.position"
        );
        $this->conn->bind($stmt, 'i', [$convId]);
        $touches = [];
        foreach ($this->conn->fetchAll($stmt) as $r) {
            $touches[(int) $r['position']] ??= [
                'position' => (int) $r['position'],
                'click_id' => (int) $r['click_id'],
                'click_time' => (int) $r['click_time'],
                'campaign_id' => $r['aff_campaign_id'] !== null ? (int) $r['aff_campaign_id'] : null,
                'campaign_name' => $r['aff_campaign_name'],
                'ppc_account_id' => $r['ppc_account_id'] !== null ? (int) $r['ppc_account_id'] : null,
                'ppc_account_name' => $r['ppc_account_name'],
                'signals' => $r['signals'] !== null && $r['signals'] !== '' ? explode(',', (string) $r['signals']) : [],
            ];
        }
        $touches = array_values($touches);

        $stmt = $this->conn->prepareRead(
            'SELECT cr.model_id, m.model_name, m.model_type, cr.position, cr.click_id, cr.credit, cr.revenue
             FROM 202_attribution_credits cr
             JOIN 202_attribution_models m ON m.model_id = cr.model_id AND m.user_id = ?
             WHERE cr.conv_id = ? ORDER BY cr.model_id, cr.position'
        );
        $this->conn->bind($stmt, 'ii', [$userId, $convId]);
        $credits = [];
        foreach ($this->conn->fetchAll($stmt) as $r) {
            $mid = (int) $r['model_id'];
            $credits[$mid] ??= ['model_id' => $mid, 'model_name' => (string) $r['model_name'], 'model_type' => (string) $r['model_type'], 'touches' => []];
            $credits[$mid]['touches'][] = [
                'position' => (int) $r['position'],
                'click_id' => (int) $r['click_id'],
                'credit' => (string) $r['credit'],
                'revenue' => (string) $r['revenue'],
            ];
        }

        $stmt = $this->conn->prepareRead(
            'SELECT reason, enqueued_at, attempts, last_error, retry_at FROM 202_attribution_pending WHERE conv_id = ?'
        );
        $this->conn->bind($stmt, 'i', [$convId]);
        $pending = $this->conn->fetchOne($stmt);

        return [
            'conv_id' => (int) $conv['conv_id'],
            'click_id' => (int) $conv['click_id'],
            // What the credits below sum to: the amount net of the
            // reversals naming it, the worker's own rule (CountedAmount).
            ...CountedAmount::fields($this->conn, $conv),
            // The one currency of the amount and of every credit's revenue.
            'currency' => RowCurrency::forAnswer($conv['currency']),
            'conv_time' => (int) $conv['conv_time'],
            'journey' => $meta === null ? null : [
                'touches' => (int) $meta['touches'],
                'built_lookback_days' => (int) $meta['built_lookback_days'],
                'built_at' => (int) $meta['built_at'],
                'truncated' => (int) $meta['truncated'] === 1,
                'identified' => (int) $meta['identified'] === 1,
            ],
            'touches' => $touches,
            'credits' => array_values($credits),
            'pending' => $pending === null ? null : [
                'reason' => (string) $pending['reason'],
                'enqueued_at' => (int) $pending['enqueued_at'],
                'attempts' => (int) $pending['attempts'],
                'last_error' => $pending['last_error'],
                'retry_at' => (int) $pending['retry_at'],
            ],
        ];
    }

    /**
     * The worker's backlog for one account: what is waiting, what is failing
     * and why, and the merges and model changes not yet fanned out, with the
     * merges that failed or were retired and the model recomputes that
     * failed, and why.
     *
     * @return array<string, mixed>
     */
    public function queue(int $userId, int $limit = 50): array
    {
        return $this->conn->atOneMoment(fn (): array => $this->queueNow($userId, $limit));
    }

    /** @return array<string, mixed> */
    private function queueNow(int $userId, int $limit): array
    {
        $stmt = $this->conn->prepareRead(
            'SELECT COUNT(*) AS pending, MIN(p.enqueued_at) AS oldest, COALESCE(SUM(p.attempts > 0), 0) AS failing
             FROM 202_attribution_pending p JOIN 202_conversion_logs cl ON cl.conv_id = p.conv_id
             WHERE cl.user_id = ?'
        );
        $this->conn->bind($stmt, 'i', [$userId]);
        $s = $this->conn->fetchOne($stmt) ?? [];

        $stmt = $this->conn->prepareRead(
            'SELECT p.conv_id, p.reason, p.enqueued_at, p.attempts, p.last_error, p.retry_at
             FROM 202_attribution_pending p JOIN 202_conversion_logs cl ON cl.conv_id = p.conv_id
             WHERE cl.user_id = ? ORDER BY p.attempts DESC, p.enqueued_at, p.conv_id LIMIT ?'
        );
        $this->conn->bind($stmt, 'ii', [$userId, $limit]);
        $rows = array_map(static fn (array $r): array => [
            'conv_id' => (int) $r['conv_id'],
            'reason' => (string) $r['reason'],
            'enqueued_at' => (int) $r['enqueued_at'],
            'attempts' => (int) $r['attempts'],
            'last_error' => $r['last_error'],
            'retry_at' => (int) $r['retry_at'],
        ], $this->conn->fetchAll($stmt));

        // A merge 1.9.79 retired (requeue_retired_at) awaits its re-queue like
        // any other: the worker takes it again (AttributionWorker::requeueMerges()).
        $stmt = $this->conn->prepareRead(
            'SELECT COUNT(*) AS awaiting,
                    COALESCE(SUM(requeue_failures > 0), 0) AS failing,
                    COALESCE(SUM(requeue_retired_at IS NOT NULL), 0) AS retired
             FROM 202_identity_merges WHERE user_id = ? AND requeued_at IS NULL'
        );
        $this->conn->bind($stmt, 'i', [$userId]);
        $m = $this->conn->fetchOne($stmt) ?? [];

        $stmt = $this->conn->prepareRead(
            'SELECT merge_id, merged_at, requeue_failures, requeue_error, requeue_retry_at, requeue_retired_at
             FROM 202_identity_merges
             WHERE user_id = ? AND requeued_at IS NULL AND (requeue_failures > 0 OR requeue_retired_at IS NOT NULL)
             ORDER BY requeue_retired_at IS NULL, requeue_failures DESC, merge_id LIMIT ?'
        );
        $this->conn->bind($stmt, 'ii', [$userId, $limit]);
        $mergeRows = array_map(static fn (array $r): array => [
            'merge_id' => (int) $r['merge_id'],
            'merged_at' => (int) $r['merged_at'],
            'failures' => (int) $r['requeue_failures'],
            'last_error' => $r['requeue_error'],
            'retry_at' => (int) $r['requeue_retry_at'],
            'retired_at' => $r['requeue_retired_at'] === null ? null : (int) $r['requeue_retired_at'],
        ], $this->conn->fetchAll($stmt));

        $stmt = $this->conn->prepareRead(
            'SELECT COUNT(*) AS c, COALESCE(SUM(recompute_failures > 0), 0) AS failing
             FROM 202_attribution_models WHERE user_id = ? AND recompute_requested_at IS NOT NULL'
        );
        $this->conn->bind($stmt, 'i', [$userId]);
        $mc = $this->conn->fetchOne($stmt) ?? [];

        $stmt = $this->conn->prepareRead(
            'SELECT model_id, model_name, recompute_requested_at, recompute_failures, recompute_error, recompute_retry_at
             FROM 202_attribution_models
             WHERE user_id = ? AND recompute_requested_at IS NOT NULL AND recompute_failures > 0
             ORDER BY recompute_failures DESC, model_id LIMIT ?'
        );
        $this->conn->bind($stmt, 'ii', [$userId, $limit]);
        $modelRows = array_map(static fn (array $r): array => [
            'model_id' => (int) $r['model_id'],
            'model_name' => (string) $r['model_name'],
            'requested_at' => (int) $r['recompute_requested_at'],
            'failures' => (int) $r['recompute_failures'],
            'last_error' => $r['recompute_error'],
            'retry_at' => (int) $r['recompute_retry_at'],
        ], $this->conn->fetchAll($stmt));

        return [
            'pending' => (int) ($s['pending'] ?? 0),
            'oldest_enqueued_at' => isset($s['oldest']) ? (int) $s['oldest'] : null,
            'failing' => (int) ($s['failing'] ?? 0),
            'merges_awaiting_requeue' => (int) ($m['awaiting'] ?? 0),
            'merges_failing' => (int) ($m['failing'] ?? 0),
            'merges_retired' => (int) ($m['retired'] ?? 0),
            'models_awaiting_recompute' => (int) ($mc['c'] ?? 0),
            'models_failing' => (int) ($mc['failing'] ?? 0),
            // The pre-upgrade backfill while it runs (ConversionBackfill), null after.
            'backfill' => (new ConversionBackfill($this->conn))->progress(),
            'rows' => $rows,
            'merge_rows' => $mergeRows,
            'model_rows' => $modelRows,
        ];
    }

    /**
     * The breakdown's reads through the rollup, or null when the rollup can
     * serve none of the range (the caller then computes it in full). Each
     * read is one statement that unions the rollup rows of the planned hours
     * with the exact rows of everything else and carries the plan's guard; a
     * guard that fails means the rollup moved between the plan and the read,
     * and the whole breakdown is planned again.
     *
     * The credits are left out (`primary` and `compare` null) while the
     * rolled sums may hold several currencies in one (unlabelledCurrency()).
     *
     * With a page, the parts hold only the rows it needs: those of the keys
     * in `only`, and `groups` is how many the report has (pageKeys()).
     *
     * @param array{0: int|null, 1: int|null, 2: int} $models the model, the one compared with, the default
     * @param list<string> $own ownCurrencies()
     * @param bool $withCost false leaves the cost out (null): the spend ledger has a part in it
     * @param array{keys: list<string>|null, limit: int, offset: int}|null $page
     * @return array{primary: array{0: array<string, array<string, mixed>>, 1: array<string, mixed>}|null,
     *               compare: array{0: array<string, array<string, mixed>>, 1: array<string, mixed>}|null,
     *               cost: array<string, array{name: string|null, clicks: int, cost: string}>|null,
     *               assists: array<string, array{name: string|null, assists: int}>,
     *               only: list<int>|null, groups: int|null}|null
     */
    private function rolledParts(int $userId, array $models, string $groupBy, int $from, int $to, ?string $timezone, array $own, bool $withCost, ?array $page): ?array
    {
        [$modelId, $compareModelId, $defaultModelId] = $models;
        for ($attempt = 0; $attempt < self::ROLLUP_ATTEMPTS; $attempt++) {
            $unlabelled = $this->unlabelledCurrency($userId, $own);
            $told = $unlabelled !== null;
            $models = [AttributionRollup::EFFECTIVE];
            foreach ($told ? [$modelId, $compareModelId] : [] as $m) {
                if ($m !== null) {
                    $models[] = $m;
                }
            }
            $plan = $this->rollupPlan($userId, $told && $modelId === null, $models, $defaultModelId, $groupBy, $from, $to, $timezone);
            if ($plan === null) {
                return null;
            }
            // A page is chosen by the sums of every part, so each must be the rollup's.
            $byRevenue = $told && $withCost ? $unlabelled : null;
            $chosen = $this->pageKeys($plan, $modelId, $compareModelId, $page, $own, $byRevenue);
            if ($chosen === null) {
                continue;
            }
            $plan['only'] = $chosen['keys'];
            $primary = $told ? $this->rolledCredits($plan, $modelId, $own, $unlabelled) : null;
            $compare = $told && $compareModelId !== null ? $this->rolledCredits($plan, $compareModelId, $own, $unlabelled) : null;
            $cost = $withCost ? $this->rolledCost($plan) : null;
            $assists = $this->rolledAssists($plan);
            if (($withCost && $cost === null) || $assists === null
                || ($told && ($primary === null || ($compareModelId !== null && $compare === null)))) {
                continue;
            }
            $this->servedHours = self::plannedHours($plan);

            return [
                'primary' => $primary,
                'compare' => $compare,
                'cost' => $cost,
                'assists' => $assists,
                'only' => $chosen['keys'],
                'groups' => $chosen['groups'],
            ];
        }

        return null;
    }

    /**
     * Which keys' rows a page needs (null: every group's), and how many
     * groups the report has when this chose the page among them. Null when
     * the guard fails.
     *
     * @param array<string, mixed> $plan
     * @param array{keys: list<string>|null, limit: int, offset: int}|null $page
     * @param list<string> $own ownCurrencies()
     * @param array{0: string, 1: string}|null $unlabelled unlabelledCurrency(), or null when the rollup cannot order the groups
     * @return array{keys: list<int>|null, groups: int|null}|null
     */
    private function pageKeys(array $plan, ?int $modelId, ?int $compareModelId, ?array $page, array $own, ?array $unlabelled): ?array
    {
        if ($page === null || $plan['groupBy'] === 'day') {
            return ['keys' => null, 'groups' => null];
        }
        if ($page['keys'] !== null) {
            // A key not spelled as the report spells an id is no row's.
            $isId = static fn (string $k): bool => preg_match('/^(0|[1-9]\d{0,17})$/D', $k) === 1;
            $ids = array_map('intval', array_filter($page['keys'], $isId));

            return ['keys' => array_values(array_unique($ids)), 'groups' => null];
        }
        $exact = array_sum(array_map(static fn (array $r): int => $r[1] - $r[0] + 1, $plan['exact']));
        if (
            $unlabelled === null
            || !in_array($plan['groupBy'], self::MANY_VALUED, true)
            || $exact * self::PAGED_EXACT_PART > self::plannedHours($plan) * 3600
            || !$this->hasManyValues($plan)
        ) {
            return ['keys' => null, 'groups' => null];
        }

        return $this->pageByRevenue($plan, $modelId, $compareModelId, $own, $unlabelled, $page['limit'], $page['offset']);
    }

    /**
     * Whether the dimension has many values, by the first of the range's
     * clicks: enough of them to tell, and few enough to cost nothing.
     *
     * @param array<string, mixed> $plan
     */
    private function hasManyValues(array $plan): bool
    {
        $dim = AttributionRollup::DIMENSION_CODES[(string) $plan['groupBy']];
        $branches = self::rollupBranches($plan, AttributionRollup::PART_COST, $dim, AttributionRollup::EFFECTIVE, ['r.dim_key']);
        $stmt = $this->conn->prepareRead("SELECT COUNT(DISTINCT x.dim_key) AS n FROM ({$branches[0]} LIMIT 20000) x");
        $row = $this->conn->fetchOne($stmt);

        return $row !== null && (int) $row['n'] >= $this->pagedFrom;
    }

    /**
     * The keys of one page of every group any part has, in groupsOf()'s
     * order (attributed revenue in the account's currency, highest first,
     * then the key as text), and how many groups there are. Null when the
     * guard fails.
     *
     * @param array<string, mixed> $plan
     * @param list<string> $own ownCurrencies()
     * @param array{0: string, 1: string} $unlabelled unlabelledCurrency()
     * @return array{keys: list<int>, groups: int}|null
     */
    private function pageByRevenue(array $plan, ?int $modelId, ?int $compareModelId, array $own, array $unlabelled, int $limit, int $offset): ?array
    {
        // Every stored spelling of the account's currencies, as withCredits() reads them.
        $spelled = array_values(array_unique([...$own, ...array_filter(
            RowCurrency::recorded($this->conn, (int) $plan['user']),
            static fn (string $stored): bool => in_array(RowCurrency::read($stored), $own, true)
        )]));
        $revenue = 'IF(b.currency IN (' . implode(', ', array_fill(0, count($spelled), '?')) . '), b.revenue, 0)';
        $select = static fn (array $branches, string $revenue): array => array_map(
            static fn (string $branch): string => "SELECT b.k AS k, $revenue AS revenue FROM ($branch) b",
            $branches
        );
        $credits = $select($this->creditBranches($plan, $modelId, $unlabelled), $revenue);
        $branches = [
            ...$credits,
            ...($compareModelId !== null ? $select($this->creditBranches($plan, $compareModelId, $unlabelled), 'NULL') : []),
            ...$select($this->costBranches($plan), 'NULL'),
            ...$select($this->assistBranches($plan), 'NULL'),
        ];
        $guard = '(' . self::guardSql($plan, $modelId === null) . ' AND ' . $unlabelled[1] . ')';
        $union = implode("\n UNION ALL ", $branches);
        $stmt = $this->conn->prepareRead(
            "SELECT g.guard, p.k, p.report_groups FROM (SELECT $guard AS guard) g
             LEFT JOIN (
                SELECT t.k AS k, COUNT(*) OVER () AS report_groups
                FROM (SELECT u.k AS k, SUM(u.revenue) AS revenue FROM ($union) u GROUP BY u.k) t
                ORDER BY COALESCE(t.revenue, 0) DESC, CAST(t.k AS CHAR) LIMIT ? OFFSET ?
             ) p ON 1 = 1"
        );
        $binds = array_merge(...array_fill(0, count($credits), $spelled));
        $this->conn->bind($stmt, str_repeat('s', count($binds)) . 'ii', [...$binds, $limit, $offset]);
        $rows = $this->conn->fetchAll($stmt);
        if ((int) $rows[0]['guard'] !== 1) {
            return null;
        }
        if ($rows[0]['k'] !== null) {
            $chosen = array_map(static fn (array $r): int => (int) $r['k'], $rows);

            return ['keys' => $chosen, 'groups' => (int) $rows[0]['report_groups']];
        }
        if ($offset === 0) {
            return ['keys' => [], 'groups' => 0];
        }
        // Past the last group: the count is still the report's.
        $first = $this->pageByRevenue($plan, $modelId, $compareModelId, $own, $unlabelled, 1, 0);

        return $first === null ? null : ['keys' => [], 'groups' => $first['groups']];
    }

    /**
     * The condition that keeps a part to the page's keys, if it is one.
     *
     * @param array<string, mixed> $plan
     */
    private static function onlySql(array $plan, string $key): string
    {
        return match ($plan['only']) {
            null => '',
            [] => ' AND 1 = 0',
            default => " AND $key IN (" . AttributionRollup::intList($plan['only']) . ')',
        };
    }

    /**
     * The currency of the account's rolled sums that do not say theirs
     * (AttributionRollup::UNLABELLED) and the condition under which that
     * holds, which the statement reading them asks again: what the account's
     * state says, or, before the worker has said it, the account's own while
     * its whole ledger is in it. Null when neither is known.
     *
     * @param list<string> $own ownCurrencies()
     * @return array{0: string, 1: string}|null
     */
    private function unlabelledCurrency(int $userId, array $own): ?array
    {
        $stmt = $this->conn->prepareRead('SELECT unlabelled_currency AS currency FROM 202_attribution_rollup_state WHERE user_id = ?');
        $this->conn->bind($stmt, 'i', [$userId]);
        $said = $this->conn->fetchOne($stmt)['currency'] ?? null;
        if ($said !== null) {
            $said = RowCurrency::read($said);

            return [$said, "EXISTS (SELECT 1 FROM 202_attribution_rollup_state us WHERE us.user_id = $userId AND us.unlabelled_currency = '$said')"];
        }

        return $this->hasOneCurrency($userId, $own) ? [$own[0], $this->oneCurrencySql($userId, $own)] : null;
    }

    /**
     * Which whole hours of [$from, $to] the rollup serves, as runs of
     * hours, the UTC days among them (not for the day dimension, which is
     * grouped by each hour's date in the account's zone), and the second
     * ranges left to compute exactly. An hour is served when it is summed
     * (below the account's built_through_hour), not dirty, no changed click
     * of the account is unresolved, and — for the effective model — the rows
     * were summed under the live overrides and the default asked for; for
     * the day dimension, also when every second of it falls on one date of
     * the account's (AttributionRollup::hoursAcrossLocalDates()); for the
     * journey counts ($groupBy 'journeys'), only while the account's rollup
     * carries the journey part (AttributionRollup::journeysMarkerSql()).
     *
     * @param bool $effective the effective rows are read ($defaultModelId is the default asked for)
     * @param list<int> $models the model ids whose rows are read (EFFECTIVE for the parts no model shapes)
     * @param string|null $timezone the account's zone; the day dimension needs it
     * @return array<string, mixed>|null
     */
    private function rollupPlan(int $userId, bool $effective, array $models, int $defaultModelId, string $groupBy, int $from, int $to, ?string $timezone = null): ?array
    {
        $dayDimension = $groupBy === 'day';
        if ($dayDimension && $timezone === null) {
            throw new \LogicException('The day dimension is read in the account\'s zone; none was given.');
        }
        $journeys = $groupBy === 'journeys';
        $stmt = $this->conn->prepareRead(
            'SELECT s.built_through_hour AS built, s.default_model_id AS dm,
                    EXISTS (SELECT 1 FROM 202_attribution_rollup_dirty_clicks x WHERE x.user_id = s.user_id) AS dc,
                    ' . AttributionRollup::overridesMatchSql($userId) . ' AS map_ok,
                    ' . AttributionRollup::journeysMarkerSql($userId) . ' AS jm_ok
             FROM 202_attribution_rollup_state s WHERE s.user_id = ' . $userId
        );
        $state = $this->conn->fetchOne($stmt);
        if ($state === null || (int) $state['dc'] !== 0 || ($journeys && (int) $state['jm_ok'] !== 1)) {
            return null;
        }
        if ($effective && ((int) $state['map_ok'] !== 1 || $state['dm'] === null || (int) $state['dm'] !== $defaultModelId)) {
            return null;
        }

        $first = intdiv($from + 3599, 3600);
        $last = min(intdiv($to + 1, 3600) - 1, (int) $state['built'] - 1);
        if ($from < 0 || $first > $last) {
            return null;
        }

        $excluded = [];
        $stmt = $this->conn->prepareRead(
            "SELECT hour_from, MAX(hour_to) AS hour_to FROM 202_attribution_rollup_dirty
             WHERE user_id = $userId AND hour_from <= $last AND hour_to >= $first GROUP BY hour_from"
        );
        foreach ($this->conn->fetchAll($stmt) as $r) {
            $excluded[] = [max($first, (int) $r['hour_from']), min($last, (int) $r['hour_to'])];
        }

        if ($dayDimension) {
            // The rollup's hours are UTC hours. One in which the account's
            // date changes — at a midnight that is not on the hour (India's
            // +05:30, Nepal's +05:45), or at a change of offset inside it
            // (Lord Howe's half-hour DST) — has no one date, so it is
            // computed exactly. Which hours those are depends on the zone
            // alone, not on the rows, so nothing the guard reads can change
            // it between the plan and the read.
            foreach (AttributionRollup::hoursAcrossLocalDates((string) $timezone, $first, $last) as $hour) {
                $excluded[] = [$hour, $hour];
            }
        }

        $runs = self::subtract([[$first, $last]], $excluded);
        if ($runs === [] || count($runs) > self::MAX_RUNS) {
            return null;
        }

        $modelIds = [];
        if ($effective) {
            $stmt = $this->conn->prepareRead('SELECT model_id FROM 202_attribution_models WHERE user_id = ' . $userId);
            $modelIds = array_map(static fn (array $r): int => (int) $r['model_id'], $this->conn->fetchAll($stmt));
            $modelIds[] = $defaultModelId;
        }

        // Whole UTC days inside the served hours read the day rows.
        $days = [];
        $hourRuns = $runs;
        if (!$dayDimension) {
            $dayHours = [];
            foreach ($runs as [$a, $b]) {
                for ($d = intdiv($a + 23, 24); ($d + 1) * 24 - 1 <= $b; $d++) {
                    $days[] = $d;
                    $dayHours[] = [$d * 24, $d * 24 + 23];
                }
            }
            $hourRuns = self::subtract($runs, $dayHours);
        }

        $served = array_map(static fn (array $r): array => [$r[0] * 3600, $r[1] * 3600 + 3599], $runs);

        return [
            'user' => $userId,
            'groupBy' => $groupBy,
            'zone' => $timezone,
            'effective' => $effective,
            'default' => $defaultModelId,
            'modelIds' => $modelIds,
            'models' => $models,
            'runs' => $runs,
            'days' => $days,
            'hourRuns' => $hourRuns,
            'exact' => self::subtract([[$from, $to]], $served),
            'maxHour' => $runs[count($runs) - 1][1],
            'only' => null,
        ];
    }

    /** @param array<string, mixed> $plan */
    private static function plannedHours(array $plan): int
    {
        return array_sum(array_map(static fn (array $r): int => $r[1] - $r[0] + 1, $plan['runs']));
    }

    /**
     * 1 when, in the reading statement's own snapshot, every planned hour is
     * still summed and clean, the effective rows still answer for the
     * overrides and default they were planned under, and the journey rows
     * are still kept for the account.
     *
     * @param array<string, mixed> $plan
     */
    private static function guardSql(array $plan, bool $effective): string
    {
        $u = (int) $plan['user'];
        $sql = "(SELECT COUNT(*) FROM 202_attribution_rollup_state s WHERE s.user_id = $u AND s.built_through_hour > " . (int) $plan['maxHour']
            . ($effective ? ' AND s.default_model_id = ' . (int) $plan['default'] : '') . ') = 1'
            . " AND NOT EXISTS (SELECT 1 FROM 202_attribution_rollup_dirty d WHERE d.user_id = $u AND ("
            . implode(' OR ', array_map(static fn (array $r): string => '(d.hour_from <= ' . (int) $r[1] . ' AND d.hour_to >= ' . (int) $r[0] . ')', $plan['runs']))
            . '))'
            . " AND NOT EXISTS (SELECT 1 FROM 202_attribution_rollup_dirty_clicks x WHERE x.user_id = $u)";
        if ($effective) {
            $sql .= ' AND ' . AttributionRollup::overridesMatchSql($u)
                . " AND NOT EXISTS (SELECT 1 FROM 202_attribution_models m WHERE m.user_id = $u AND m.model_id NOT IN (" . AttributionRollup::intList($plan['modelIds']) . '))';
        }
        if ($plan['groupBy'] === 'journeys') {
            $sql .= ' AND ' . AttributionRollup::journeysMarkerSql($u);
        }
        // The day dimension's planned hours were chosen from the zone alone
        // (rollupPlan()), so it adds nothing here: the hours that carry no
        // one date are never among them, whatever rows they come to hold.

        return '(' . $sql . ')';
    }

    /**
     * The rollup rows of the plan for one part, as UNION ALL branches with
     * the given column list (each item a column of `r`, or an expression).
     *
     * @param array<string, mixed> $plan
     * @param list<string> $columns
     * @return list<string>
     */
    private static function rollupBranches(array $plan, int $part, int $dim, int $model, array $columns): array
    {
        $u = (int) $plan['user'];
        $base = "FROM 202_attribution_rollup r WHERE r.user_id = $u AND r.part = $part"
            . " AND r.dim = $dim AND r.model_id = $model" . self::onlySql($plan, 'r.dim_key');
        $select = 'SELECT ' . implode(', ', $columns);
        $branches = [];
        if ($plan['days'] !== []) {
            $branches[] = "$select $base AND r.grain = " . AttributionRollup::GRAIN_DAY . ' AND r.bucket IN (' . AttributionRollup::intList($plan['days']) . ')';
        }
        if ($plan['hourRuns'] !== []) {
            $branches[] = "$select $base AND r.grain = " . AttributionRollup::GRAIN_HOUR . ' AND ' . self::rangesSql('r.bucket', $plan['hourRuns']);
        }

        return $branches;
    }

    /**
     * The group key and whether it had a value, for rollup rows. A day row
     * is an hour, and its key is the account's date at the hour's first
     * second, which is the date of all of it (rollupPlan() serves no hour
     * that has two).
     *
     * @param array<string, mixed> $plan
     * @return array{0: string, 1: string}
     */
    private static function rolledKey(array $plan): array
    {
        if ($plan['groupBy'] === 'day') {
            return ["DATE_FORMAT(" . LocalTime::datetimeSql('r.bucket * 3600', (string) $plan['zone']) . ", '%Y-%m-%d')", '1'];
        }

        return ['r.dim_key', '1 - r.key_null'];
    }

    /**
     * Whether an exact row's key had a value. A day always has one (as its
     * rollup rows say, rolledKey()), and testing it would work the key's
     * expression out a second time for every row.
     *
     * @param array<string, mixed> $plan
     */
    private static function exactNamed(array $plan, string $key): string
    {
        return $plan['groupBy'] === 'day' ? '1' : "($key) IS NOT NULL";
    }

    /**
     * The name of each group, looked up now: what MAX(name) over the group's
     * rows is in the full computation, since every name table is joined on
     * its primary key and a row without a value has no name. A name its join
     * reads only from the click's account is read only from the report's
     * account here (every click a report sums is that account's), so a key
     * naming another account's record has no name on either path.
     */
    public static function nameSql(string $groupBy, int $userId): string
    {
        if ($groupBy === 'day') {
            return 'g.k';
        }
        [$table, $id, $name, $owned] = self::nameLookup($groupBy);

        return "IF(g.named = 1, (SELECT dn.`$name` FROM `$table` dn WHERE dn.`$id` = g.k"
            . ($owned ? ' AND dn.user_id = ' . $userId : '') . '), NULL)';
    }

    /**
     * The table, key column and name column a dimension's names come from,
     * and whether the name is read only from the click's account, read
     * from its own join so the two cannot disagree. A join of any other
     * shape throws: the lookup would not read what the join reads.
     *
     * @return array{0: string, 1: string, 2: string, 3: bool}
     */
    public static function nameLookup(string $groupBy): array
    {
        $d = self::DIMENSIONS[$groupBy] ?? throw new \InvalidArgumentException('unknown dimension ' . $groupBy);
        if (preg_match('/^dn\.(\w+)$/D', $d['name'], $n) !== 1) {
            throw new \LogicException('dimension ' . $groupBy . ' has no name column');
        }
        foreach ($d['joins'] as $join) {
            if (preg_match('/^LEFT JOIN (\w+) dn ON dn\.(\w+) = [\w.]+( AND dn\.user_id = c\.user_id)?$/D', $join, $m) === 1) {
                return [$m[1], $m[2], $n[1], ($m[3] ?? '') !== ''];
            }
        }
        throw new \LogicException('dimension ' . $groupBy . ' has no name join');
    }

    /**
     * The credits' rows by currency: the rollup's for the planned hours, the
     * exact ones for the rest. Each branch names its columns, since
     * pageByRevenue() reads from each.
     *
     * @param array<string, mixed> $plan
     * @param array{0: string, 1: string} $unlabelled unlabelledCurrency()
     * @return list<string>
     */
    private function creditBranches(array $plan, ?int $modelId, array $unlabelled): array
    {
        $groupBy = (string) $plan['groupBy'];
        [$rk, $rnamed] = self::rolledKey($plan);
        [$key, , $joins] = AttributionRollup::keySqlWithTime($groupBy, 'cr.conv_time', $plan['zone']);
        [$source, $where] = $this->exactCreditSource($plan, $modelId, self::rangesSql('cr.conv_time', $plan['exact']));
        $branches = self::rollupBranches($plan, AttributionRollup::PART_CREDITS, AttributionRollup::DIMENSION_CODES[$groupBy],
            $modelId ?? AttributionRollup::EFFECTIVE,
            ["$rk AS k", "$rnamed AS named", self::rolledCurrency($unlabelled), 'r.credit AS credit', 'r.revenue AS revenue']);
        $whereOnly = self::onlySql($plan, "COALESCE($key, 0)");
        $named = self::exactNamed($plan, $key);
        $branches[] = "SELECT COALESCE($key, 0) AS k, $named AS named, cl.currency AS currency, cr.credit AS credit, cr.revenue AS revenue
                       FROM $source
                       JOIN 202_clicks c ON c.click_id = cr.click_id AND c.user_id = cl.user_id $joins
                       WHERE $where$whereOnly AND " . AttributionRollup::clickSpanSql($this->conn, 'c', (int) $plan['user'])
            . ' AND ' . LatestVisit::isLatest('c');

        return $branches;
    }

    /** @param array{0: string, 1: string} $unlabelled unlabelledCurrency() */
    private static function rolledCurrency(array $unlabelled): string
    {
        return "IF(r.currency = '" . AttributionRollup::UNLABELLED . "', '" . $unlabelled[0] . "', r.currency) AS currency";
    }

    /**
     * creditsOf() through the rollup, in one statement too: the groups and
     * the totals by currency, and whether the plan still holds.
     *
     * @param array<string, mixed> $plan
     * @param list<string> $own ownCurrencies()
     * @param array{0: string, 1: string} $unlabelled unlabelledCurrency()
     * @return array{0: array<string, array<string, mixed>>, 1: array<string, mixed>}|null null: guard failed
     */
    private function rolledCredits(array $plan, ?int $modelId, array $own, array $unlabelled): ?array
    {
        $groupBy = (string) $plan['groupBy'];
        $model = $modelId ?? AttributionRollup::EFFECTIVE;
        [$source, $where] = $this->exactCreditSource($plan, $modelId, self::rangesSql('cr.conv_time', $plan['exact']));
        $branches = $this->creditBranches($plan, $modelId, $unlabelled);
        // The totals are the whole report's, whatever page is shown.
        $all = self::rollupBranches(['only' => null] + $plan, AttributionRollup::PART_TOTALS, 0, $model,
            ['r.n AS n', 'NULL AS conv_id', self::rolledCurrency($unlabelled), 'r.credit AS credit', 'r.revenue AS revenue', 'NULL AS guard']);
        $all[] = "SELECT NULL, cr.conv_id, cl.currency, cr.credit, cr.revenue, NULL FROM $source WHERE $where";
        // The one row with no currency.
        $all[] = 'SELECT NULL, NULL, NULL, NULL, NULL, (' . self::guardSql($plan, $modelId === null) . ' AND ' . $unlabelled[1] . ')';

        $stmt = $this->conn->prepareRead(
            'SELECT 0 AS is_total, g.k AS k, ' . self::nameSql($groupBy, (int) $plan['user']) . ' AS n, g.currency, g.conversions, g.revenue, NULL AS cnt, NULL AS guard FROM (
                SELECT u.k, u.currency, MAX(u.named) AS named, SUM(u.credit) AS conversions, SUM(u.revenue) AS revenue
                FROM (' . implode("\n UNION ALL ", $branches) . ') u GROUP BY u.k, u.currency) g
             UNION ALL
             SELECT 1, NULL, NULL, t.currency, SUM(t.credit), SUM(t.revenue),
                    COUNT(DISTINCT t.conv_id) + COALESCE(SUM(t.n), 0), MAX(t.guard)
             FROM (' . implode("\n UNION ALL ", $all) . ') t GROUP BY t.currency'
        );
        $groups = [];
        $totals = self::NO_CREDITS + ['count' => 0];
        $held = false;
        foreach ($this->conn->fetchAll($stmt) as $r) {
            if ((int) $r['is_total'] === 0) {
                $k = (string) $r['k'];
                $groups[$k] = self::withCredits($groups[$k] ?? ['name' => $r['n'] !== null ? (string) $r['n'] : null] + self::NO_CREDITS, $r, $own);
            } elseif ($r['currency'] === null) {
                $held = (int) $r['guard'] === 1;
            } else {
                $totals = self::withCredits($totals, $r, $own);
                $totals['count'] += (int) $r['cnt'];
            }
        }

        return $held ? [$groups, $totals] : null;
    }

    /**
     * The click cohort's clicks and cost, which are the conversion cohort's:
     * both are the clicks made in the range. Null when the rollup can serve
     * none of it.
     *
     * @return array<string, array{name: string|null, clicks: int, cost: string}>|null
     */
    private function rolledCostAlone(int $userId, string $groupBy, int $from, int $to, ?string $timezone): ?array
    {
        for ($attempt = 0; $attempt < self::ROLLUP_ATTEMPTS; $attempt++) {
            $models = [AttributionRollup::EFFECTIVE];
            $plan = $this->rollupPlan($userId, false, $models, 0, $groupBy, $from, $to, $timezone);
            if ($plan === null) {
                return null;
            }
            $cost = $this->rolledCost($plan);
            if ($cost !== null) {
                $this->servedHours = self::plannedHours($plan);

                return $cost;
            }
        }

        return null;
    }

    /**
     * The clicks' rows, as creditBranches().
     *
     * @param array<string, mixed> $plan
     * @return list<string>
     */
    private function costBranches(array $plan): array
    {
        $groupBy = (string) $plan['groupBy'];
        $u = (int) $plan['user'];
        [$rk, $rnamed] = self::rolledKey($plan);
        [$key, , $joins] = AttributionRollup::keySqlWithTime($groupBy, 'c.click_time', $plan['zone']);
        $latest = LatestVisit::isLatest('c');
        $branches = self::rollupBranches($plan, AttributionRollup::PART_COST, AttributionRollup::DIMENSION_CODES[$groupBy],
            AttributionRollup::EFFECTIVE, ["$rk AS k", "$rnamed AS named", 'r.n AS n', 'r.cost AS cost', 'NULL AS guard']);
        $whereOnly = self::onlySql($plan, "COALESCE($key, 0)");
        $named = self::exactNamed($plan, $key);
        $branches[] = "SELECT COALESCE($key, 0) AS k, $named AS named, 1 AS n, c.click_cpc AS cost, NULL AS guard
                       FROM 202_clicks c $joins
                       WHERE c.user_id = $u AND " . self::rangesSql('c.click_time', $plan['exact'])
            . " AND c.click_bot = 0$whereOnly AND $latest";

        return $branches;
    }

    /**
     * @param array<string, mixed> $plan
     * @return array<string, array{name: string|null, clicks: int, cost: string}>|null
     */
    private function rolledCost(array $plan): ?array
    {
        $groupBy = (string) $plan['groupBy'];
        $branches = $this->costBranches($plan);
        $branches[] = 'SELECT NULL, 0, NULL, NULL, ' . self::guardSql($plan, false);

        $stmt = $this->conn->prepareRead(
            'SELECT g.k AS k, ' . self::nameSql($groupBy, (int) $plan['user']) . ' AS n, g.clicks, g.cost, g.guard FROM (
                SELECT u.k, MAX(u.named) AS named, SUM(u.n) AS clicks, SUM(u.cost) AS cost, MAX(u.guard) AS guard
                FROM (' . implode("\n UNION ALL ", $branches) . ') u GROUP BY u.k) g'
        );
        $out = [];
        $guard = null;
        foreach ($this->conn->fetchAll($stmt) as $r) {
            if ($r['k'] === null) {
                $guard = (int) $r['guard'];
                continue;
            }
            $out[(string) $r['k']] = ['name' => $r['n'] !== null ? (string) $r['n'] : null, 'clicks' => (int) $r['clicks'], 'cost' => (string) $r['cost']];
        }

        return $guard === 1 ? $out : null;
    }

    /**
     * The assists' rows, as creditBranches().
     *
     * @param array<string, mixed> $plan
     * @return list<string>
     */
    private function assistBranches(array $plan): array
    {
        $groupBy = (string) $plan['groupBy'];
        $u = (int) $plan['user'];
        [$rk, $rnamed] = self::rolledKey($plan);
        [$key, , $joins] = AttributionRollup::keySqlWithTime($groupBy, 'jm.conv_time', $plan['zone']);
        $branches = self::rollupBranches($plan, AttributionRollup::PART_ASSISTS, AttributionRollup::DIMENSION_CODES[$groupBy],
            AttributionRollup::EFFECTIVE, ["$rk AS k", "$rnamed AS named", 'r.n AS n', 'NULL AS conv_id', 'NULL AS guard']);
        $whereOnly = self::onlySql($plan, "COALESCE($key, 0)");
        $named = self::exactNamed($plan, $key);
        $branches[] = "SELECT COALESCE($key, 0) AS k, $named AS named, NULL AS n, j.conv_id AS conv_id, NULL AS guard
                       FROM 202_attribution_journey_meta jm
                       JOIN 202_attribution_journeys j ON j.conv_id = jm.conv_id AND j.position + 1 < jm.touches
                       JOIN 202_clicks c ON c.click_id = j.click_id
                       $joins
                       WHERE jm.user_id = $u AND " . self::rangesSql('jm.conv_time', $plan['exact'])
            . "$whereOnly AND " . LatestVisit::isLatest('c');

        return $branches;
    }

    /**
     * @param array<string, mixed> $plan
     * @return array<string, array{name: string|null, assists: int}>|null
     */
    private function rolledAssists(array $plan): ?array
    {
        $groupBy = (string) $plan['groupBy'];
        $branches = $this->assistBranches($plan);
        $branches[] = 'SELECT NULL, 0, NULL, NULL, ' . self::guardSql($plan, false);

        $stmt = $this->conn->prepareRead(
            'SELECT g.k AS k, ' . self::nameSql($groupBy, (int) $plan['user']) . ' AS n, g.assists, g.guard FROM (
                SELECT u.k, MAX(u.named) AS named, COALESCE(SUM(u.n), 0) + COUNT(DISTINCT u.conv_id) AS assists, MAX(u.guard) AS guard
                FROM (' . implode("\n UNION ALL ", $branches) . ') u GROUP BY u.k) g'
        );
        $out = [];
        $guard = null;
        foreach ($this->conn->fetchAll($stmt) as $r) {
            if ($r['k'] === null) {
                $guard = (int) $r['guard'];
                continue;
            }
            $out[(string) $r['k']] = ['name' => $r['n'] !== null ? (string) $r['n'] : null, 'assists' => (int) $r['assists']];
        }

        return $guard === 1 ? $out : null;
    }

    /**
     * The credit rows of the exact ranges: one model's, or the effective
     * ones (the account's models and the default, the set the guard holds
     * fixed).
     *
     * @param array<string, mixed> $plan
     * @return array{0: string, 1: string}
     */
    private function exactCreditSource(array $plan, ?int $modelId, string $timePredicate): array
    {
        if ($modelId !== null) {
            return AttributionRollup::modelSource((int) $plan['user'], [$modelId], $timePredicate);
        }

        return AttributionRollup::effectiveSource((int) $plan['user'], (int) $plan['default'], $plan['modelIds'], $timePredicate);
    }

    /** @param list<array{0: int, 1: int}> $ranges */
    private static function rangesSql(string $column, array $ranges): string
    {
        if ($ranges === []) {
            return '0';
        }

        return '(' . implode(' OR ', array_map(static fn (array $r): string => $column . ' BETWEEN ' . (int) $r[0] . ' AND ' . (int) $r[1], $ranges)) . ')';
    }

    /**
     * Closed integer ranges minus closed integer ranges, merged and sorted.
     *
     * @param list<array{0: int, 1: int}> $ranges
     * @param list<array{0: int, 1: int}> $minus
     * @return list<array{0: int, 1: int}>
     */
    public static function subtract(array $ranges, array $minus): array
    {
        usort($minus, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $out = [];
        foreach ($ranges as [$a, $b]) {
            $cur = $a;
            foreach ($minus as [$x, $y]) {
                if ($y < $cur || $x > $b) {
                    continue;
                }
                if ($x > $cur) {
                    $out[] = [$cur, $x - 1];
                }
                $cur = max($cur, $y + 1);
                if ($cur > $b) {
                    break;
                }
            }
            if ($cur <= $b) {
                $out[] = [$cur, $b];
            }
        }
        usort($out, static fn (array $p, array $q): int => $p[0] <=> $q[0]);
        $merged = [];
        foreach ($out as $r) {
            $n = count($merged);
            if ($n > 0 && $r[0] <= $merged[$n - 1][1] + 1) {
                $merged[$n - 1][1] = max($merged[$n - 1][1], $r[1]);
            } else {
                $merged[] = $r;
            }
        }

        return $merged;
    }

    /**
     * A dimension's key expression, name expression and joins, over the
     * clicks aliased `c`. The day is $timeColumn's date in $timezone, the
     * account's: a day asked for without a zone throws rather than reading
     * one (UTC, or the connection's) the account does not live in.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    public static function dimensionSql(string $groupBy, string $timeColumn, ?string $timezone = null): array
    {
        if (!isset(self::DIMENSIONS[$groupBy])) {
            throw new \InvalidArgumentException('unknown dimension ' . $groupBy);
        }
        $d = self::DIMENSIONS[$groupBy];
        $date = '';
        if (str_contains($d['key'] . $d['name'], '{date}')) {
            if ($timezone === null) {
                throw new \LogicException("The $groupBy dimension is read in the account's zone; none was given.");
            }
            $date = 'DATE_FORMAT(' . LocalTime::datetimeSql($timeColumn, $timezone) . ", '%Y-%m-%d')";
        }

        return [
            str_replace('{date}', $date, $d['key']),
            str_replace('{date}', $date, $d['name']),
            implode("\n", $d['joins']),
        ];
    }

    /**
     * Null without cost, and where part of the revenue is an amount in
     * another currency, since nothing converts it.
     *
     * @param array<string, mixed>|null $sum
     */
    private static function roi(?array $sum, string $cost): ?float
    {
        $c = (float) $cost;
        if ($c <= 0.0 || array_filter($sum['others'] ?? [], static fn (array $other): bool => $other[1] !== 0) !== []) {
            return null;
        }

        return round(((float) ($sum['revenue'] ?? '0') - $c) / $c * 100, 2);
    }

    /**
     * Compare two decimal strings exactly, by their 1e-8 integer value (no
     * bcmath dependency). The values are MySQL DECIMAL sums, which always
     * match the pattern; anything else is a bug and throws.
     */
    private static function compareDecimal(string $a, string $b): int
    {
        return self::decimalUnits($a) <=> self::decimalUnits($b);
    }

    private static function decimalUnits(string $v): int
    {
        if (preg_match('/^(-)?(\d+)(?:\.(\d{1,8}))?$/D', trim($v), $m) !== 1) {
            throw new \UnexpectedValueException('"' . $v . '" is not a decimal amount');
        }
        $units = (int) $m[2] * 100_000_000 + (int) str_pad($m[3] ?? '', 8, '0');

        return ($m[1] ?? '') === '-' ? -$units : $units;
    }
}
