<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\Exception\DatabaseException;
use Api\V3\Exception\ValidationException;
use Api\V3\Support\CampaignFigures;
use Api\V3\Support\QueryInt;
use Api\V3\Support\ReportFilter;
use Api\V3\Support\SplitTestVersions;
use Api\V3\Support\StatementHelpers;
use Prosper202\Database\Connection;
use Prosper202\DataEngine\ShowRows;
use Prosper202\Stats\PriceTestAnalysis;
use Prosper202\Stats\SplitTestAnalysis;

/**
 * Which price wins a price test on revenue per visitor
 * (Prosper202\Stats\PriceTestAnalysis), read from the test's own clicks and
 * conversions. A price test is a split test whose versions sell at
 * different prices: a landing page's variants, or a redirector rule's
 * destinations (SplitTestVersions reads which version each click got).
 *
 * For each version the test sends visitors to (weight above 0), from
 * 202_dataengine (one row per click at its latest visit) and the
 * conversion ledger's counted rows (LedgerReportSql):
 *  - visitors: its clicks in the window;
 *  - buyers: the clicks with a counted sale (`de.leads > 0`), a refunded one
 *    included, as the reports count leads;
 *  - revenue: what those clicks earned, net of refunds (`de.income`);
 *  - refunds: the buyers with a counted refund, and `refunded` what those
 *    refunds gave back;
 *  - price: the one stated with `prices`, else what a buyer paid on
 *    average before refunds ((revenue + refunded) / buyers).
 *
 * The model uses refunds only when a tested version has one. With none,
 * it uses a refund share of 0 and sets `refunds_tracked` to false.
 *
 * With `segment`, the same verdict for each of the biggest groups of the
 * test's clicks by that breakdown (ReportsController::breakdownSql(), the
 * breakdown report's join), at each version's overall price, and whether
 * its pick differs from the test's.
 */
final class PriceTestsController
{
    use StatementHelpers;

    /** The test's own parameters, beside the reports' window and filters. */
    private const OBSERVED_PRICES = 'State the fixed price for each version with prices before comparing winners. Observed average sale values are descriptive and can vary between orders.';

    private const UNVERIFIED_MONEY = 'Sale or refund amounts could not be verified in the account currency for the tested clicks.';

    public const OWN_PARAMS = ['confidence', 'mde', 'cost_per_sale', 'prices', 'segment', 'segment_limit'];

    /** The breakdowns a price test can be read by. */
    public const SEGMENTS = ['country', 'region', 'device_type', 'platform', 'browser', 'ppc_network', 'ppc_account'];

    public const DEFAULT_SEGMENT_LIMIT = 10;
    public const MAX_SEGMENT_LIMIT = 25;
    /** Draws per segment: a quarter of the test's, so 25 segments cost little more than 6 tests. */
    public const SEGMENT_DRAWS = 10000;

    public function __construct(
        private readonly \mysqli $db,
        private readonly int $userId
    ) {
    }

    /**
     * The answer as a role reads it: one without campaign data ($figures
     * false) gets the analysis and its segments PriceTestAnalysis::masked()
     * leaves (nothing read from the counts while the prices are short of the
     * buyers a call waits for), each version's price to the cent, and the
     * counts nulled (CampaignFigures::PRICE_TEST). The Setup page asks this
     * too.
     *
     * @param array{data: array<string, mixed>} $answer
     * @return array{data: array<string, mixed>}
     */
    public static function asSeenBy(array $answer, bool $figures): array
    {
        if ($figures) {
            return $answer;
        }
        $data = $answer['data'];
        foreach ($data['versions'] ?? [] as $i => $v) {
            if (isset($v['price'])) {
                $data['versions'][$i]['price'] = round((float) $v['price'], 2);
            }
        }
        $analysis = $data['analysis'] ?? null;
        $testShort = true;
        $priceOf = [];
        $tolerance = PriceTestAnalysis::DEFAULT_TOLERANCE;
        if (is_array($analysis) && !isset($analysis['problems'])) {
            $testShort = PriceTestAnalysis::shortOfBuyers(array_map(static fn (array $p): int => (int) $p['buyers'], $analysis['prices']));
            foreach ($analysis['prices'] as $p) {
                $priceOf[$p['name']] = round((float) $p['price'], 2);
            }
            $tolerance = (float) $analysis['settings']['tolerance'];
            $data['analysis'] = PriceTestAnalysis::masked($analysis);
        }
        if (is_array($data['segments']['rows'] ?? null)) {
            foreach ($data['segments']['rows'] as $i => $row) {
                $data['segments']['rows'][$i] = PriceTestAnalysis::maskedSegment($row, $priceOf, $testShort, $tolerance);
            }
        }
        $answer['data'] = $data;

        /** @var array{data: array<string, mixed>} */
        return CampaignFigures::mask($answer, CampaignFigures::PRICE_TEST);
    }

    /** @return list<string> */
    public static function params(): array
    {
        return [...ReportFilter::params(), ...self::OWN_PARAMS];
    }

    /**
     * A landing page's split test read as a price test.
     *
     * @param array<string, mixed> $params
     * @return array{data: array<string, mixed>}
     */
    public function landingPage(int $landingPageId, array $params): array
    {
        ReportFilter::rejectUnknown($params, self::params());
        $settings = self::settings($params);

        return ['data' => (new Connection($this->db))->atOneMoment(
            fn (): array => $this->answer($this->versions()->landingPage($landingPageId), $params, $settings)
        )];
    }

    /**
     * A redirector rule's destinations read as a price test.
     *
     * @param array<string, mixed> $params
     * @return array{data: array<string, mixed>}
     */
    public function rotatorRule(int $rotatorId, int $ruleId, array $params): array
    {
        ReportFilter::rejectUnknown($params, self::params());
        $settings = self::settings($params);

        return ['data' => (new Connection($this->db))->atOneMoment(
            fn (): array => $this->answer($this->versions()->rotatorRule($rotatorId, $ruleId), $params, $settings)
        )];
    }

    private function versions(): SplitTestVersions
    {
        return new SplitTestVersions($this->db, $this->userId);
    }

    /**
     * @param array<string, mixed> $t SplitTestVersions' test
     * @param array<string, mixed> $params
     * @param array{confidence: float, mde: float, cost: float, prices: list<float>|null, segment: string|null, segment_limit: int} $settings
     * @return array<string, mixed>
     */
    private function answer(array $t, array $params, array $settings): array
    {
        [$where, $binds, $types, $countedFrom, $in, $shown] = $this->scope($t, $params);

        $tested = array_values(array_filter($t['versions'], static fn (array $v): bool => $v['weight'] > 0));
        if ($settings['prices'] !== null && count($settings['prices']) !== count($tested)) {
            throw new ValidationException('Invalid prices', ['prices' =>
                'One price per version the test sends visitors to, in this order: '
                . implode(', ', array_column($tested, 'name')) . ' (' . count($tested) . ' prices, comma-separated)']);
        }
        $reports = new ReportsController($this->db, $this->userId);
        $currency = $reports->accountCurrency();
        $figures = $this->figures($t, $in, $shown, null, $currency);
        $moneyNote = null;
        foreach ($tested as $v) {
            if (!empty($figures[$v['key']]['money_unverified'])) {
                $moneyNote = self::UNVERIFIED_MONEY;
                break;
            }
        }
        // Historical refunds on disabled versions are descriptive.
        $refundsTracked = false;
        foreach ($tested as $v) {
            if (($figures[$v['key']]['refunds'] ?? 0) > 0) {
                $refundsTracked = true;
            }
        }

        $spread = self::saleSpread($t['versions'], $figures);
        $versions = [];
        $at = 0;
        foreach ($t['versions'] as $v) {
            $f = $figures[$v['key']] ?? self::none();
            $price = null;
            $source = null;
            $sd = null;
            if ($v['weight'] > 0 && $settings['prices'] !== null) {
                $price = $settings['prices'][$at];
                $source = 'stated';
            } elseif ($f['buyers'] > 0 && !$f['money_unverified']) {
                $price = round(($f['revenue'] + $f['refunded']) / $f['buyers'], 4);
                $source = 'average_sale';
                $sd = $spread !== null ? $price * sqrt($spread / $f['buyers']) : null;
            }
            if ($v['weight'] > 0) {
                $at++;
            }
            $versions[] = [
                ...array_intersect_key($v, ['id' => 1]),
                'name' => $v['name'],
                'weight' => $v['weight'],
                'tested' => $v['weight'] > 0,
                'visitors' => $f['visitors'],
                'buyers' => $f['buyers'],
                'revenue' => $f['money_unverified'] ? null : $f['revenue'],
                'refunds' => $f['refunds'],
                'refunded' => $f['money_unverified'] ? null : $f['refunded'],
                'price' => $price,
                'price_from' => $source,
            ] + ['key' => $v['key'], 'price_sd' => $sd];
        }

        // The pace is the tested versions' own, as the split test's is.
        $testedKeys = array_column(array_filter($versions, static fn (array $v): bool => $v['tested']), 'key');
        [$first, $end, $recent] = $this->versions()->span(
            $testedKeys === [] ? null : $this->versions()->testedClicks($t, $shown, $where, $binds, $types, array_values($testedKeys)),
            $params,
            $countedFrom
        );
        $days = $first === null ? null : max(1.0, ($end - $first) / 86400);
        $perDay = $days !== null && $days >= 7 ? $recent / 7 : null;
        $undated = SplitTestVersions::undated($t['weights_known'], $params);
        $options = [
            'split_time_unknown' => $undated,
            'confidence' => $settings['confidence'],
            'mde' => $settings['mde'],
            'cost_per_sale' => $settings['cost'],
            'visitors_per_day' => $perDay,
            'monthly_visitors' => $perDay !== null ? $perDay * 30 : null,
            'days' => $days,
        ];
        $testedRows = array_values(array_filter($versions, static fn (array $v): bool => $v['tested']));

        $answer = [
            'test' => $t['test'],
            'versions' => array_map(static fn (array $v): array => array_diff_key($v, ['key' => 1, 'price_sd' => 1]), $versions),
            'first_click_at' => $first,
            'counted_from' => $countedFrom,
            'split_set_at' => $t['split_set_at'],
            ...$reports->money(array_diff_key($params, array_flip(self::OWN_PARAMS)), $currency),
            'money_note' => $moneyNote,
            'refunds_tracked' => $refundsTracked,
            'prices_differ' => self::pricesDiffer($testedRows),
        ];
        $problems = $moneyNote === null ? self::unpriced($testedRows) : [$moneyNote];
        if ($problems === [] && $settings['prices'] === null) {
            $problems[] = self::OBSERVED_PRICES;
        }
        $result = $problems === []
            ? PriceTestAnalysis::analyze(self::prices($testedRows, $figures, $figures, $refundsTracked), $options)
            : ['problems' => $problems];
        if (isset($result['problems'])) {
            $answer += ['analysis' => null, 'problems' => [...$result['problems'], ...($undated ? [SplitTestAnalysis::SPLIT_TIME_UNKNOWN] : [])]];
        } else {
            $answer += ['analysis' => $result, 'problems' => []];
        }
        if ($settings['segment'] !== null) {
            $answer['segments'] = $this->segments(
                $t,
                $in,
                $shown,
                $testedRows,
                $figures,
                $currency,
                $refundsTracked,
                $settings,
                $days,
                $result['verdict'] ?? null,
                $undated
            );
        }

        return $answer;
    }

    /**
     * A version priced for every tested version, else the problem naming
     * each one with no price: no sale yet and none stated.
     *
     * @param list<array<string, mixed>> $tested
     * @return list<string>
     */
    private static function unpriced(array $tested): array
    {
        $missing = array_column(array_filter($tested, static fn (array $v): bool => $v['price'] === null), 'name');
        if ($missing === []) {
            return [];
        }

        return [implode(', ', $missing) . (count($missing) === 1 ? ' has' : ' have')
            . ' no sale yet, so its price is unknown: state each version\'s price with prices.'];
    }

    /**
     * The tested versions as PriceTestAnalysis reads them. $figures are the
     * counts to judge (the test's, or one segment's); the price, its
     * standard error and what a refund gives back are each version's
     * overall ones.
     *
     * @param list<array<string, mixed>> $tested
     * @param array<string, array<string, mixed>> $figures
     * @param array<string, array<string, mixed>> $overallFigures
     * @return list<array<string, mixed>>
     */
    private static function prices(array $tested, array $figures, array $overallFigures, bool $refundsTracked): array
    {
        return array_map(static function (array $v) use ($figures, $overallFigures, $refundsTracked): array {
            $f = $figures[$v['key']] ?? self::none();
            $overall = $overallFigures[$v['key']] ?? self::none();

            return [
                'name' => $v['name'],
                'price' => (float) $v['price'],
                'price_sd' => $v['price_sd'],
                'visitors' => (int) $f['visitors'],
                'buyers' => (int) $f['buyers'],
                'refunds' => $refundsTracked ? (int) $f['refunds'] : null,
                'refund_each' => $overall['refunds'] > 0 ? $overall['refunded'] / $overall['refunds'] : null,
            ];
        }, $tested);
    }

    /**
     * The verdict for each of the biggest groups of the test's clicks by the
     * segment asked: `rows` biggest first, `more` how many groups were left
     * out. A click with no value for the breakdown is in no group.
     *
     * @param array<string, mixed> $t
     * @param array{where: list<string>, binds: list<int|string>, types: string} $in
     * @param list<array<string, mixed>> $tested
     * @param array<string, array<string, mixed>> $overallFigures
     * @param array{confidence: float, mde: float, cost: float, prices: list<float>|null, segment: string|null, segment_limit: int} $settings
     * @param float|null $days how long the test has run, which holds a group's call as it holds the test's
     * @param array<string, mixed>|null $overall the test's verdict
     * @param bool $undated whether nobody has said when the split was last set (SplitTestVersions::undated())
     * @return array<string, mixed>
     */
    private function segments(
        array $t,
        array $in,
        ShowRows $shown,
        array $tested,
        array $overallFigures,
        string $currency,
        bool $refundsTracked,
        array $settings,
        ?float $days,
        ?array $overall,
        bool $undated
    ): array {
        $segment = (string) $settings['segment'];
        $sql = ReportsController::breakdownSql($segment);
        if ($sql === null) {
            throw new \LogicException("No breakdown $segment");
        }
        $figures = $this->figures($t, $in, $shown, $sql, $currency);
        // A group is the tested versions' clicks in it: a version sent no
        // visitors (weight 0) is in no verdict, so it sizes no group.
        $testedKeys = array_flip(array_column($tested, 'key'));
        $groups = [];
        foreach ($figures as $f) {
            if (!isset($testedKeys[(string) $f['version_key']])) {
                continue;
            }
            $id = (string) $f['segment_id'];
            $groups[$id] ??= ['id' => $f['segment_id'], 'name' => $f['segment_name'], 'visitors' => 0, 'figures' => []];
            $groups[$id]['visitors'] += $f['visitors'];
            $groups[$id]['figures'][(string) $f['version_key']] = $f;
        }
        uasort($groups, static fn (array $a, array $b): int
            => [$b['visitors'], (string) $a['name']] <=> [$a['visitors'], (string) $b['name']]);
        $shown = array_slice($groups, 0, $settings['segment_limit']);
        $rows = [];
        foreach ($shown as $g) {
            $judged = array_values(array_filter(
                $tested,
                static fn (array $v): bool => ($g['figures'][$v['key']]['visitors'] ?? 0) > 0
            ));
            $row = [
                'id' => $g['id'],
                'name' => $g['name'],
                'visitors' => $g['visitors'],
                'versions' => array_map(static fn (array $v): array => [
                    'name' => $v['name'],
                    'visitors' => (int) ($g['figures'][$v['key']]['visitors'] ?? 0),
                    'buyers' => (int) ($g['figures'][$v['key']]['buyers'] ?? 0),
                    'refunds' => (int) ($g['figures'][$v['key']]['refunds'] ?? 0),
                ], $tested),
                'verdict' => null,
                'prices' => [],
                'differs' => false,
                'problems' => [],
                'warnings' => $undated ? ['split_time_unknown'] : [],
            ];
            foreach ($judged as $v) {
                $key = $v['key'];
                // The model borrows the arm's overall average refund, even for a group with no refunds.
                if ($g['figures'][$key]['money_unverified'] || !empty($overallFigures[$key]['refund_unverified'])) {
                    $row['problems'][] = self::UNVERIFIED_MONEY;
                    break;
                }
            }
            if ($row['problems'] === [] && $settings['prices'] === null) {
                $row['problems'][] = self::OBSERVED_PRICES;
            }
            if ($row['problems'] !== []) {
                $rows[] = $row;
                continue;
            }
            $result = PriceTestAnalysis::analyze(self::prices($judged, $g['figures'], $overallFigures, $refundsTracked), [
                'confidence' => $settings['confidence'],
                'mde' => $settings['mde'],
                'cost_per_sale' => $settings['cost'],
                'draws' => self::SEGMENT_DRAWS,
                'days' => $days,
                'split_time_unknown' => $undated,
            ]);
            if (isset($result['problems'])) {
                $row['problems'] = $result['problems'];
            } else {
                $row['verdict'] = $result['verdict'];
                $row['prices'] = array_map(static fn (array $p): array => array_intersect_key($p, array_flip([
                    'name', 'buyer_rate', 'revenue_per_visitor', 'revenue_per_visitor_low', 'revenue_per_visitor_high',
                    'chance_best', 'expected_loss',
                ])), $result['prices']);
                $row['differs'] = $overall !== null && $result['verdict']['kind'] !== 'open'
                    && $result['verdict']['pick'] !== $overall['pick'];
            }
            $rows[] = $row;
        }
        $rows = self::holm($rows, $settings['confidence']);

        return [
            'by' => $segment,
            'limit' => $settings['segment_limit'],
            'draws' => self::SEGMENT_DRAWS,
            'rows' => $rows,
            'more' => max(0, count($groups) - count($shown)),
        ];
    }

    /**
     * Holm's step-down across the segments' clear calls: read together, each
     * group's call at the confidence asked would name a winner in some group
     * by chance alone far more often than 1 in 20. The calls are ranked by
     * their pick's sequential p-value (`verdict.sequential_p`), and the r-th
     * of m judged groups stands only if it is within
     * (1 - confidence) / (m - r + 1) and every call ranked before it stood.
     * A call that does not stand is held (`held_by` many_segments), as a
     * call is held for a short run. Safe calls rest on what keeping the pick
     * risks, not on a test of a difference, and stand as they are.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private static function holm(array $rows, float $confidence): array
    {
        $judged = array_keys(array_filter($rows, static fn (array $r): bool => is_array($r['verdict'])));
        $m = count($judged);
        $clear = [];
        foreach ($judged as $i) {
            if ($rows[$i]['verdict']['kind'] !== 'clear') {
                continue;
            }
            $clear[$i] = (float) $rows[$i]['verdict']['sequential_p'];
        }
        asort($clear);
        $rank = 0;
        $standing = true;
        foreach ($clear as $i => $error) {
            $rank++;
            $standing = $standing && $error <= (1 - $confidence) / ($m - $rank + 1);
            if ($standing) {
                continue;
            }
            $rows[$i]['verdict'] = PriceTestAnalysis::heldAmongGroups($rows[$i]['verdict'], $rows[$i]['warnings']);
            $rows[$i]['differs'] = false;
        }

        return $rows;
    }

    /**
     * The test's clicks in the window: the filters, the test's own clicks,
     * and, as the split test does, only those made since the variants or
     * weights were last set (they were split another way before). `$in`
     * adds the test's versions.
     *
     * @param array<string, mixed> $t
     * @param array<string, mixed> $params
     * @return array{0: list<string>, 1: list<int|string>, 2: string, 3: int|null, 4: array{where: list<string>, binds: list<int|string>, types: string}, 5: ShowRows}
     */
    private function scope(array $t, array $params): array
    {
        [$where, $binds, $types, $shown] = $this->versions()->clicks($params, self::OWN_PARAMS);
        $where = [...$where, ...$t['where']];
        $binds = [...$binds, ...$t['binds']];
        $types .= $t['types'];
        $countedFrom = $this->versions()->countedFrom($t, $params);
        if ($countedFrom !== null) {
            $where[] = 'de.click_time >= ?';
            $binds[] = $countedFrom;
            $types .= 'i';
        }
        $in = [
            'where' => [...$where, ...$t['in']['where']],
            'binds' => [...$binds, ...$t['in']['binds']],
            'types' => $types . $t['in']['types'],
        ];

        return [$where, $binds, $types, $countedFrom, $in, $shown];
    }

    /**
     * Each version's visitors, buyers and net revenue, and its refunded
     * buyers and what they got back, keyed by the version's key (and, by a
     * segment, by the version and the group: `segment_id`, `segment_name`).
     *
     * @param array<string, mixed> $t
     * @param array{where: list<string>, binds: list<int|string>, types: string} $in
     * @param array{join: string, id: string, name: string}|null $segment
     * @return array<string, array<string, mixed>>
     */
    private function figures(array $t, array $in, ShowRows $shown, ?array $segment, string $currency): array
    {
        $group = $t['group'];
        $select = "$group AS version_key";
        $groupBy = $group;
        $rollup = 'version_key';
        $join = '';
        if ($segment !== null) {
            $select .= ", {$segment['id']} AS segment_id, {$segment['name']} AS segment_name";
            $groupBy .= ", {$segment['id']}, {$segment['name']}";
            $rollup .= ', segment_id, segment_name';
            $join = ' ' . $segment['join'];
        }
        $where = implode(' AND ', $in['where']);
        $counted = $shown->counted('l');
        // Keep one row per click observation. Verify its income and refund amounts
        // alongside the totals so a concurrent ledger update cannot mix snapshots.
        // gross_squares: each buyer's sale before refunds (its net income
        // and what its refunds gave back), squared, for how much a sale's
        // amount varies.
        $stmt = $this->prepare(
            "SELECT $rollup, COUNT(*) AS visitors, COALESCE(SUM(buyer), 0) AS buyers,
                    SUM(income) AS revenue, COUNT(DISTINCT IF(has_refund, click_id, NULL)) AS refunds,
                    SUM(refunded) AS refunded, COALESCE(SUM(IF(buyer, POW(income + refunded, 2), 0)), 0) AS gross_squares,
                    MAX(money_unverified) AS money_unverified, MAX(refund_unverified) AS refund_unverified
               FROM (
                    SELECT $select, de.click_id, de.leads > 0 AS buyer, COALESCE(de.income, 0) AS income,
                           MAX(l.reverses_conv_id IS NOT NULL) AS has_refund,
                           -SUM(IF(l.reverses_conv_id IS NOT NULL, l.click_payout, 0)) AS refunded,
                           (COALESCE(SUM(l.click_payout), 0) <> COALESCE(de.income, 0)
                            OR MAX(IF(l.click_payout <> 0 AND COALESCE(l.currency, '') <> ?, 1, 0))) AS money_unverified,
                           MAX(IF(l.reverses_conv_id IS NOT NULL AND l.click_payout <> 0
                                  AND COALESCE(l.currency, '') <> ?, 1, 0)) AS refund_unverified
                      FROM {$shown->table()} de{$t['join']}$join
                      {$shown->logs('LEFT', 'l')} AND $counted
                     WHERE $where
                     GROUP BY $groupBy, de.click_id, de.click_time, de.leads, de.income
               ) click_figures GROUP BY $rollup"
        );
        $this->bind($stmt, 'ss' . $in['types'], $currency, $currency, ...$in['binds']);
        $this->execute($stmt, 'Price test query failed');
        $result = $this->resultOf($stmt, 'Price test query failed');
        $out = [];
        while ($row = $result->fetch_assoc()) {
            self::numbers($stmt, $row, ['visitors', 'buyers', 'revenue', 'refunds', 'refunded', 'gross_squares']);
            $out[self::key($row, $segment !== null)] = [
                'version_key' => (string) $row['version_key'],
                'segment_id' => $row['segment_id'] ?? null,
                'segment_name' => $row['segment_name'] ?? null,
                'visitors' => (int) $row['visitors'],
                'buyers' => (int) $row['buyers'],
                'revenue' => round((float) $row['revenue'], 5),
                'gross_squares' => (float) $row['gross_squares'],
                'refunds' => (int) $row['refunds'],
                'refunded' => round((float) $row['refunded'], 5),
                'money_unverified' => (bool) $row['money_unverified'],
                'refund_unverified' => (bool) $row['refund_unverified'],
            ];
        }
        $stmt->close();

        return $out;
    }

    /** @param array<string, mixed> $row */
    private static function key(array $row, bool $segmented): string
    {
        $version = (string) $row['version_key'];

        return $segmented ? strlen($version) . ':' . $version . '|' . (string) $row['segment_id'] : $version;
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string> $fields
     */
    private static function numbers(\mysqli_stmt $stmt, array $row, array $fields): void
    {
        foreach ($fields as $field) {
            if (!is_numeric($row[$field] ?? null)) {
                $stmt->close();
                throw new DatabaseException("Price test figure $field is not a number");
            }
        }
    }

    /** @return array{visitors: int, buyers: int, revenue: float, gross_squares: float, refunds: int, refunded: float, money_unverified: bool} */
    private static function none(): array
    {
        return [
            'visitors' => 0, 'buyers' => 0, 'revenue' => 0.0, 'gross_squares' => 0.0, 'refunds' => 0, 'refunded' => 0.0,
            'money_unverified' => false,
        ];
    }

    /**
     * How much a sale's amount varies, relative to its version's average
     * sale: the variance of a buyer's sale before refunds over the square
     * of its version's average, pooled across the versions with two buyers
     * or more (weighted by buyers less one). Null while none has two. A
     * version's average sale then has a standard error of its average times
     * the square root of this over its buyers: pooling lets a version with
     * one or two sales borrow the others' spread.
     *
     * @param list<array<string, mixed>> $versions
     * @param array<string, array<string, int|float>> $figures
     */
    private static function saleSpread(array $versions, array $figures): ?float
    {
        $sum = 0.0;
        $weight = 0;
        foreach ($versions as $v) {
            $f = $figures[$v['key']] ?? self::none();
            $b = (int) $f['buyers'];
            $mean = $b > 0 ? ($f['revenue'] + $f['refunded']) / $b : 0.0;
            if ($b < 2 || !($mean > 0)) {
                continue;
            }
            $variance = max(0.0, ($f['gross_squares'] - $b * $mean ** 2) / ($b - 1));
            $sum += ($b - 1) * $variance / $mean ** 2;
            $weight += $b - 1;
        }

        return $weight > 0 ? $sum / $weight : null;
    }

    /**
     * Whether the tested versions sell at different prices: stated prices
     * that differ to the cent, or average sales whose highest and lowest are
     * further apart than chance makes likely (1.96 times their combined
     * standard error; to the cent while no spread is known). A test whose
     * versions sell the same thing at the same price is a split test, not a
     * price test, though its revenue per visitor still compares.
     *
     * @param list<array<string, mixed>> $tested
     */
    private static function pricesDiffer(array $tested): bool
    {
        $priced = array_values(array_filter($tested, static fn (array $v): bool => $v['price'] !== null));
        if (count($priced) < 2) {
            return false;
        }
        usort($priced, static fn (array $a, array $b): int => $a['price'] <=> $b['price']);
        $low = $priced[0];
        $high = $priced[count($priced) - 1];
        if ($low['price_sd'] === null && $high['price_sd'] === null) {
            return round($high['price'] - $low['price'], 2) > 0;
        }

        return $high['price'] - $low['price'] > 1.96 * sqrt(($low['price_sd'] ?? 0.0) ** 2 + ($high['price_sd'] ?? 0.0) ** 2);
    }

    /**
     * confidence (a percent above 50 and below 100; 95 when absent); mde
     * (the smallest difference in revenue per visitor worth finding, a
     * percent above 0 and at most 1000; 10 when absent); cost_per_sale (what each sale costs to make, 0 or more, in the
     * account's currency); prices (one per tested version, comma-separated,
     * above 0); segment (one of SEGMENTS); segment_limit (1 to 25, 10).
     *
     * @param array<string, mixed> $params
     * @return array{confidence: float, mde: float, cost: float, prices: list<float>|null, segment: string|null, segment_limit: int}
     */
    private static function settings(array $params): array
    {
        $percent = 'a percent above 50 and below 100, such as 90, 95 or 99';
        $confidence = SplitTestVersions::percent($params, 'confidence', 95.0, $percent);
        if (!($confidence > 50 && $confidence < 100)) {
            throw new ValidationException('Invalid confidence', ['confidence' => ucfirst($percent)]);
        }
        $mdeText = 'a percent above 0 and at most 1000, such as 5 for a 5% difference in revenue per visitor';
        $mde = SplitTestVersions::percent($params, 'mde', PriceTestAnalysis::DEFAULT_MDE * 100, $mdeText);
        if (!($mde > 0 && $mde <= 1000)) {
            throw new ValidationException('Invalid mde', ['mde' => ucfirst($mdeText)]);
        }
        $cost = 0.0;
        if (array_key_exists('cost_per_sale', $params) && $params['cost_per_sale'] !== '') {
            $cost = self::amount($params['cost_per_sale']);
            if ($cost === null) {
                throw new ValidationException('Invalid cost_per_sale', [
                    'cost_per_sale' => 'An amount of 0 or more, such as 4.50, in the account\'s currency',
                ]);
            }
        }
        $prices = null;
        if (array_key_exists('prices', $params) && $params['prices'] !== '') {
            $text = is_string($params['prices']) ? $params['prices'] : '';
            $prices = [];
            foreach (explode(',', $text) as $part) {
                $price = self::amount(trim($part));
                if ($price === null || $price <= 0) {
                    throw new ValidationException('Invalid prices', [
                        'prices' => 'Prices above 0, comma-separated, one per version the test sends visitors to,'
                            . ' such as 29,39,49',
                    ]);
                }
                $prices[] = $price;
            }
        }
        $segment = null;
        if (array_key_exists('segment', $params) && $params['segment'] !== '') {
            if (!is_string($params['segment']) || !in_array($params['segment'], self::SEGMENTS, true)) {
                throw new ValidationException('Invalid segment', [
                    'segment' => 'Valid values: ' . implode(', ', self::SEGMENTS),
                ]);
            }
            $segment = $params['segment'];
        }
        $limit = QueryInt::param(
            $params,
            'segment_limit',
            self::DEFAULT_SEGMENT_LIMIT,
            1,
            self::MAX_SEGMENT_LIMIT,
            'how many segments to judge, biggest first'
        );
        if ($segment === null && array_key_exists('segment_limit', $params) && $params['segment_limit'] !== '') {
            throw new ValidationException('Invalid segment_limit', [
                'segment_limit' => 'segment_limit needs segment, the breakdown to judge by',
            ]);
        }

        return [
            'confidence' => $confidence / 100,
            'mde' => $mde / 100,
            'cost' => $cost,
            'prices' => $prices,
            'segment' => $segment,
            'segment_limit' => $limit,
        ];
    }

    /** An amount written as digits with at most four decimals, else null. */
    private static function amount(mixed $value): ?float
    {
        $text = is_string($value) ? $value : (is_int($value) ? (string) $value : '');
        if (preg_match('/^[0-9]{1,9}(\.[0-9]{1,4})?$/D', $text) !== 1) {
            return null;
        }

        return (float) $text;
    }
}
