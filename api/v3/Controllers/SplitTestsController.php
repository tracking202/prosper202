<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\Exception\DatabaseException;
use Api\V3\Exception\ValidationException;
use Api\V3\Support\CampaignFigures;
use Api\V3\Support\ReportFilter;
use Api\V3\Support\SplitTestCost;
use Api\V3\Support\SplitTestProfit;
use Api\V3\Support\SplitTestVersions;
use Api\V3\Support\SplitTestWinner;
use Api\V3\Support\StatementHelpers;
use Prosper202\Conversion\Ledger\RowCurrency;
use Prosper202\Database\Connection;
use Prosper202\DataEngine\ShowRows;
use Prosper202\Rotator\RuleSplitTime;
use Prosper202\Setup\LandingPageSplitTest;
use Prosper202\Stats\SplitTestAnalysis;

/**
 * What a split test's own clicks say (Prosper202\Stats\SplitTestAnalysis):
 * which version is ahead, how sure that is, whether traffic split as the
 * weights say, and how much longer the test needs. Two kinds of test run in
 * Prosper202, and each is read where its clicks record it:
 *
 *  - a landing page's split test (Setup › Landing Pages): the variant a
 *    visitor was shown is the click's C4, compared case-folded as the C4
 *    lookup compares, on the clicks of that page;
 *  - a redirector rule with more than one destination: rtr.php and
 *    offrtr.php pick one by weight (getSplitTestValue()), and the click
 *    records it as its rule_redirect_id.
 *
 * A version is the clicks that reached it in the window (202_dataengine, one
 * row per click at its latest visit); its conversions are the clicks that
 * converted and kept a sale (SplitTestVersions::keptSale(): one a click,
 * however many it made, and none for a click whose sales were all refunded),
 * or, for a landing page with metric=click_throughs, that clicked through to
 * the offer; its revenue is what those clicks earned net of refunds, and
 * its cost what the reports say they cost (SplitTestProfit has what is left
 * per visitor). `send_to_winner` says whether every visitor can be sent to
 * the version that won (SplitTestWinner). A test counts from when its split
 * was last set (`counted_from`; SplitTestVersions): clicks made under other
 * weights, or sent to a destination that has since been edited, are no sample
 * of this one. For a rule whose split was last set before that was recorded
 * (`split_set_at` null) the window is the one asked for, and a split that
 * does not follow the weights says the weights may have changed in it. Only
 * versions the test sends visitors to (weight above 0) are compared; the
 * rest are listed with their clicks. The window and filters are the
 * reports' (ReportFilter); `show` is `real` unless asked, since a filtered
 * or bot click is no visitor a version won or lost.
 */
final class SplitTestsController
{
    use StatementHelpers;

    /** The test's own parameters, beside the reports' window and filters. */
    public const OWN_PARAMS = ['confidence', 'mde', 'control'];
    public const METRICS = ['conversions', 'click_throughs'];
    private const PROFIT_MASKED = 'Profit per visitor is not shown to your role.';

    public function __construct(
        private readonly \mysqli $db,
        private readonly int $userId
    ) {
    }

    /** @return list<string> */
    public static function params(bool $landingPage): array
    {
        return [...ReportFilter::params(), ...self::OWN_PARAMS, ...($landingPage ? ['metric'] : [])];
    }

    private function versions(): SplitTestVersions
    {
        return new SplitTestVersions($this->db, $this->userId);
    }

    /**
     * The answer as a role reads it: one without campaign data
     * ($figures false) gets the analysis SplitTestAnalysis::masked() leaves
     * (nothing read from the counts while the test is short of the
     * conversions a call waits for), with the counts nulled
     * (CampaignFigures::SPLIT_TEST). The Setup page asks this too.
     *
     * @param array{data: array<string, mixed>} $answer
     * @return array{data: array<string, mixed>}
     */
    public static function asSeenBy(array $answer, bool $figures): array
    {
        if ($figures) {
            return $answer;
        }
        if (is_array($answer['data']['analysis'] ?? null)) {
            $answer['data']['analysis'] = SplitTestAnalysis::masked($answer['data']['analysis']);
        }
        if (array_key_exists('currency', $answer['data']) && !isset($answer['data']['analysis']['revenue_per_visitor'])) {
            $answer['data']['currency'] = null;
        }
        if (is_array($answer['data']['profit'] ?? null)) {
            $answer['data']['profit'] = ['currency' => null, 'leader' => null, 'ahead_by' => null,
                'note' => self::PROFIT_MASKED, 'summary' => self::PROFIT_MASKED];
        }
        if (is_array($answer['data']['send_to_winner'] ?? null)) {
            $answer['data']['send_to_winner'] = SplitTestWinner::masked($answer['data']['send_to_winner']);
        }
        /** @var array{data: array<string, mixed>} */
        return CampaignFigures::mask($answer, [...CampaignFigures::SPLIT_TEST, 'revenue_note']);
    }

    /**
     * The conversion rate a listed version shows: from its counts, else
     * (a role without campaign data) the analysis's, which is rounded, and
     * null until the test has the conversions a call waits for; null for a
     * version with no visitors or none in the analysis.
     *
     * @param array<string, mixed> $version an entry of the answer's versions
     * @param array<string, mixed>|null $analysed its entry in analysis.versions
     */
    public static function shownRate(array $version, ?array $analysed): ?float
    {
        if (is_int($version['visitors'] ?? null) && is_int($version['conversions'] ?? null)) {
            return $version['visitors'] > 0 ? $version['conversions'] / $version['visitors'] : null;
        }
        $rate = $analysed['conversion_rate'] ?? null;

        return is_int($rate) || is_float($rate) ? (float) $rate : null;
    }

    /**
     * A landing page's split test, read from its clicks.
     *
     * @param array<string, mixed> $params
     * @return array{data: array<string, mixed>}
     */
    public function landingPage(int $landingPageId, array $params): array
    {
        ReportFilter::rejectUnknown($params, self::params(true));
        $settings = self::settings($params);

        // One snapshot, so the winner offered is of the split the versions were read under.
        return (new Connection($this->db))->atOneMoment(function () use ($landingPageId, $params, $settings): array {
            $winner = $this->landingPageWinner($landingPageId);
            $read = $this->landingPageVersions($landingPageId, $params, self::metric($params), true);
            $data = [
                'test' => $read['test'],
                'counted_from' => $read['counted_from'],
                'split_set_at' => $read['split_set_at'],
                'clicks_outside_test' => $read['outside'],
            ] + $this->analysis(
                $read['versions'],
                $params,
                $settings,
                $read['counted_from'],
                $read['weights_known'],
                $read['clicks_of'],
                $read['cost']
            );

            return ['data' => $data + ['send_to_winner' => $winner?->offer($data, $read['versions'], $params, [])]];
        });
    }

    /** The page's split as it is stored; null when the page has none. */
    public function landingPageWinner(int $landingPageId): ?SplitTestWinner
    {
        $store = new LandingPageSplitTest(new Connection($this->db));
        $test = $store->load($this->userId, $landingPageId);

        return $test === null
            ? null
            : SplitTestWinner::ofLandingPage($landingPageId, $test, $store->variantsSetAt($this->userId, $landingPageId));
    }

    /** The rule's split as it is stored; null when the rotator has no such rule. */
    public function rotatorRuleWinner(int $rotatorId, int $ruleId): ?SplitTestWinner
    {
        foreach ((new RotatorsController($this->db, $this->userId))->get($rotatorId)['data']['rules'] as $rule) {
            if ((int) $rule['id'] === $ruleId) {
                return SplitTestWinner::ofRule($rotatorId, $rule, RuleSplitTime::of(new Connection($this->db), $rotatorId, $ruleId));
            }
        }

        return null;
    }

    /** @param array<string, mixed> $params */
    public static function metric(array $params): string
    {
        return self::choice($params, 'metric', self::METRICS, 'conversions');
    }

    /**
     * Read the page's variants and provide the query scope for their clicks,
     * from when its variants or weights were last set (counted_from). With
     * $costed, each version has its cost and `cost` says how to read it.
     *
     * @param array<string, mixed> $params
     * @return array{test: array<string, mixed>, versions: list<array<string, mixed>>, outside: int, counted_from: ?int, split_set_at: ?int, weights_known: bool, clicks_of: callable, cost: ?SplitTestCost}
     */
    public function landingPageVersions(int $landingPageId, array $params, string $metric, bool $costed = false): array
    {
        $t = $this->versions()->landingPage($landingPageId);
        [$where, $binds, $types, $shown] = $this->versions()->clicks($params, [...self::OWN_PARAMS, 'metric']);
        $where = [...$where, ...$t['where']];
        $binds = [...$binds, ...$t['binds']];
        $types .= $t['types'];
        // Clicks made before the variants or weights were last set were split another way.
        $countedFrom = $this->versions()->countedFrom($t, $params);
        if ($countedFrom !== null) {
            $where[] = 'de.click_time >= ?';
            $binds[] = $countedFrom;
            $types .= 'i';
        }
        $cost = $costed ? $this->versions()->cost($params, $countedFrom) : null;
        $converted = $metric === 'conversions' ? SplitTestVersions::keptSale($shown) : 'de.click_out > 0';
        $rows = $this->versionRows(
            $t['group'],
            $t['join'],
            $shown,
            [...$where, ...$t['in']['where']],
            [...$binds, ...$t['in']['binds']],
            $types . $t['in']['types'],
            $converted,
            $cost
        );
        $outside = $this->count($shown->table() . ' de', $where, $binds, $types) - array_sum(array_column($rows, 'visitors'));

        $versions = [];
        foreach ($t['versions'] as $variant) {
            $versions[] = ['name' => $variant['name'], 'weight' => $variant['weight'], 'key' => $variant['key']]
                + ($rows[$variant['key']] ?? self::noClicks());
        }

        return [
            'test' => $t['test'] + ['metric' => $metric],
            'versions' => $versions,
            'outside' => $outside,
            'counted_from' => $countedFrom,
            'split_set_at' => $t['split_set_at'],
            'cost' => $cost,
            'weights_known' => $t['weights_known'],
            'clicks_of' => fn (array $tested): array => $this->versions()->testedClicks(
                $t, $shown, $where, $binds, $types, array_column($tested, 'key')
            ),
        ];
    }

    /**
     * A redirector rule's split between its destinations, read from its
     * clicks.
     *
     * @param array<string, mixed> $params
     * @return array{data: array<string, mixed>}
     */
    public function rotatorRule(int $rotatorId, int $ruleId, array $params): array
    {
        ReportFilter::rejectUnknown($params, self::params(false));
        $settings = self::settings($params);

        return (new Connection($this->db))->atOneMoment(function () use ($rotatorId, $ruleId, $params, $settings): array {
            $winner = $this->rotatorRuleWinner($rotatorId, $ruleId);
            $read = $this->rotatorRuleVersions($rotatorId, $ruleId, $params, true);
            $data = ['test' => $read['test'], 'counted_from' => $read['counted_from'], 'split_set_at' => $read['split_set_at']] + $this->analysis(
                $read['versions'],
                $params,
                $settings,
                $read['counted_from'],
                $read['weights_known'],
                $read['clicks_of'],
                $read['cost']
            );

            // A reader may say the day a rule's split was set, for one that has none recorded.
            return ['data' => $data + ['send_to_winner' => $winner?->offer($data, $read['versions'], $params, ['time_from'], $read['by_day'])]];
        });
    }

    /**
     * Read the rule's destinations and provide the query scope for their
     * clicks, from when its split was last set (counted_from), where that is
     * known. $costed as landingPageVersions() takes it.
     *
     * @param array<string, mixed> $params
     * @return array{test: array<string, mixed>, versions: list<array<string, mixed>>, counted_from: ?int, split_set_at: ?int, weights_known: bool, clicks_of: callable, by_day: callable, cost: ?SplitTestCost}
     */
    public function rotatorRuleVersions(int $rotatorId, int $ruleId, array $params, bool $costed = false): array
    {
        $t = $this->versions()->rotatorRule($rotatorId, $ruleId);
        [$where, $binds, $types, $shown] = $this->versions()->clicks($params, [...self::OWN_PARAMS, 'metric']);
        $where = [...$where, ...$t['where']];
        $binds = [...$binds, ...$t['binds']];
        $types .= $t['types'];
        $countedFrom = $this->versions()->countedFrom($t, $params);
        if ($countedFrom !== null) {
            $where[] = 'de.click_time >= ?';
            $binds[] = $countedFrom;
            $types .= 'i';
        }
        $cost = $costed ? $this->versions()->cost($params, $countedFrom) : null;
        $rows = $this->versionRows($t['group'], $t['join'], $shown, $where, $binds, $types, SplitTestVersions::keptSale($shown), $cost);

        $versions = [];
        foreach ($t['versions'] as $d) {
            $versions[] = [...array_intersect_key($d, ['id' => 1]), 'name' => $d['name'], 'weight' => $d['weight'], 'key' => $d['key'],
                'gone' => $d['gone'] ?? null, 'usable' => $d['usable'] ?? true]
                + ($rows[$d['key']] ?? self::noClicks());
        }

        return [
            'test' => $t['test'] + ['metric' => 'conversions'],
            'versions' => $versions,
            'counted_from' => $countedFrom,
            'split_set_at' => $t['split_set_at'],
            'cost' => $cost,
            'weights_known' => $t['weights_known'],
            'clicks_of' => fn (array $tested): array => $this->versions()->testedClicks(
                $t, $shown, $where, $binds, $types, array_column($tested, 'key')
            ),
            'by_day' => fn (): array => $this->versions()->byDay($t, $shown, $where, $binds, $types),
        ];
    }

    /**
     * @param array{0: string, 1: list<string>, 2: list<int|string>, 3: string}|null $clicks
     * @param array<string, mixed> $params
     * @return array{0: ?int, 1: int, 2: int, 3: ?int}
     */
    public function span(?array $clicks, array $params, ?int $countedFrom): array
    {
        return $this->versions()->span($clicks, $params, $countedFrom);
    }

    /**
     * Each version's clicks, the clicks that converted, and their revenue
     * with its sum of squares, keyed by the version's key as a string; and
     * with $cost, what they cost and how many have no cost recorded.
     *
     * @param list<string> $where
     * @param list<int|string> $binds
     * @return array<string, array{visitors: int, conversions: int, revenue: float, revenue_squares: float,
     *     currency_min: ?string, currency_max: ?string, cost: float, cost_missing: int}>
     */
    private function versionRows(
        string $key,
        string $join,
        ShowRows $shown,
        array $where,
        array $binds,
        string $types,
        string $converted,
        ?SplitTestCost $cost
    ): array {
        [$costSql, $recordedSql] = $cost === null ? ['0', '1'] : [$cost->costSql(), $cost->recordedSql()];
        $join .= $cost?->join() ?? '';
        $binds = [...($cost?->binds() ?? []), ...$binds];
        $types = ($cost?->types() ?? '') . $types;
        // Keep the per-click rollup grain. A nonzero amount without matching
        // ledger evidence, or a click combining currencies, has no usable unit.
        $counted = $shown->counted('cl');
        $stmt = $this->prepare(
            "SELECT version_key, COUNT(*) AS visitors, SUM(converted) AS conversions,
                    SUM(income) AS revenue, SUM(income * income) AS revenue_squares,
                    MIN(income_currency) AS currency_min, MAX(income_currency) AS currency_max,
                    SUM(cost) AS cost, SUM(cost_recorded = 0) AS cost_missing
               FROM (
                    SELECT $key AS version_key, $converted AS converted, COALESCE(de.income, 0) AS income,
                           $costSql AS cost, $recordedSql AS cost_recorded,
                           (SELECT CASE
                               WHEN COUNT(*) = 0 THEN IF(COALESCE(de.income, 0) = 0, NULL, '')
                               WHEN SUM(cl.click_payout) <> COALESCE(de.income, 0)
                                 OR MIN(COALESCE(cl.currency, '')) <> MAX(COALESCE(cl.currency, '')) THEN ''
                               ELSE MIN(COALESCE(cl.currency, ''))
                           END
                           {$shown->logsOf('cl')}
                             AND cl.click_payout <> 0 AND $counted) AS income_currency
                    FROM {$shown->table()} de$join WHERE " . implode(' AND ', $where) . "
               ) click_figures GROUP BY version_key"
        );
        $this->bind($stmt, $types, ...$binds);
        $this->execute($stmt, 'Split test query failed');
        $result = $this->resultOf($stmt, 'Split test query failed');
        $rows = [];
        while ($row = $result->fetch_assoc()) {
            foreach (['visitors', 'conversions', 'revenue', 'revenue_squares', 'cost', 'cost_missing'] as $field) {
                if (!is_numeric($row[$field])) {
                    $stmt->close();
                    throw new DatabaseException("Split test figure $field is not a number");
                }
            }
            $rows[(string) $row['version_key']] = [
                'visitors' => (int) $row['visitors'],
                'conversions' => (int) $row['conversions'],
                'revenue' => round((float) $row['revenue'], 5),
                'revenue_squares' => (float) $row['revenue_squares'],
                'currency_min' => $row['currency_min'],
                'currency_max' => $row['currency_max'],
                'cost' => (float) $row['cost'],
                'cost_missing' => (int) $row['cost_missing'],
            ];
        }
        $stmt->close();

        return $rows;
    }

    /**
     * @param list<string> $where
     * @param list<int|string> $binds
     */
    private function count(string $from, array $where, array $binds, string $types): int
    {
        $stmt = $this->prepare("SELECT COUNT(*) AS n FROM $from WHERE " . implode(' AND ', $where));
        $this->bind($stmt, $types, ...$binds);
        $this->execute($stmt, 'Split test query failed');
        $row = $this->resultOf($stmt, 'Split test query failed')->fetch_assoc();
        $stmt->close();
        if (!is_array($row) || !is_numeric($row['n'])) {
            throw new DatabaseException('Split test query failed');
        }

        return (int) $row['n'];
    }

    /**
     * The versions listed and the analysis of those the test sends visitors
     * to: null with `problems` when their numbers cannot be read yet.
     *
     * @param list<array<string, mixed>> $versions
     * @param array<string, mixed> $params
     * @param array{confidence: float, mde: float} $settings
     * @param int|null $countedFrom when the window was moved to the time the weights were set
     * @param bool $weightsKnown whether every click counted was split by the weights listed
     * @param callable(list<array<string, mixed>>): array{0: string, 1: list<string>, 2: list<int|string>, 3: string} $clicksOf
     *        the FROM, WHERE, binds and types of the clicks on the versions given, which are never none
     * @param SplitTestCost $cost what the versions' cost was read with
     * @return array<string, mixed>
     */
    private function analysis(
        array $versions,
        array $params,
        array $settings,
        ?int $countedFrom,
        bool $weightsKnown,
        callable $clicksOf,
        SplitTestCost $cost
    ): array {
        $tested = array_values(array_filter($versions, static fn (array $v): bool => $v['weight'] > 0));
        $control = $params['control'] ?? '';
        if ($control !== '') {
            $at = null;
            $names = [];
            if (is_string($control)) {
                foreach ($tested as $i => $v) {
                    if (isset($v['id']) && (string) $v['id'] === $control) {
                        $at = $i;
                        break;
                    }
                    if (strcasecmp($v['name'], $control) === 0) {
                        $names[] = $i;
                    }
                }
            }
            if ($at === null && count($names) > 1) {
                throw new ValidationException('Ambiguous control', [
                    'control' => 'More than one active version has that name. Use the destination ID.',
                ]);
            }
            $at ??= $names[0] ?? null;
            if ($at === null) {
                throw new ValidationException('Unknown control', [
                    'control' => 'Name a version the test sends visitors to: ' . implode(', ', array_map(
                        static fn (array $v): string => isset($v['id']) ? $v['id'] . ' (' . $v['name'] . ')' : $v['name'],
                        $tested
                    )),
                ]);
            }
            array_unshift($tested, ...array_splice($tested, $at, 1));
        }

        // The pace is the tested versions' own: clicks outside the test or on a
        // version at weight 0 are no visitors the test still needs.
        [$first, $end, $recent] = $this->versions()->span($tested === [] ? null : $clicksOf($tested), $params, $countedFrom);
        $days = $first === null ? null : max(1.0, ($end - $first) / 86400);
        $perDay = $days === null ? null : ($days >= 7 ? $recent / 7 : null);

        $currencies = array_unique(array_filter(
            [...array_column($versions, 'currency_min'), ...array_column($versions, 'currency_max')],
            static fn (?string $code): bool => $code !== null,
        ));
        $currency = count($currencies) === 1 ? RowCurrency::forAnswer(reset($currencies)) : null;
        $withholdRevenue = $currency === null && $currencies !== [];

        $money = SplitTestProfit::of(array_map(static fn (array $v): array => [
            'name' => $v['name'],
            'tested' => $v['weight'] > 0,
            'visitors' => $v['visitors'],
            'revenue' => $withholdRevenue ? null : $v['revenue'],
            'cost' => $v['cost'],
            'cost_missing' => $v['cost_missing'],
        ], $versions), $currency, $cost->currency($first));
        // A version at weight 0 can have clicks from before the test's first.
        $older = $tested !== $versions && $cost->currency($countedFrom ?? 0)[0] === null;
        foreach ($versions as $i => $v) {
            if ($older && $v['weight'] < 1) {
                $money['versions'][$i] = ['cost' => null, 'profit_per_visitor' => null];
            }
        }
        $answer = [
            'versions' => array_map(static fn (array $v, array $m): array => [
                ...array_intersect_key($v, ['id' => 1]),
                'name' => $v['name'],
                'weight' => $v['weight'],
                'tested' => $v['weight'] > 0,
                'visitors' => $v['visitors'],
                'conversions' => $v['conversions'],
                'revenue' => $withholdRevenue ? null : $v['revenue'],
                ...$m,
            ], $versions, $money['versions']),
            'profit' => $money['profit'],
            'first_click_at' => $first,
            'currency' => $currency,
            'revenue_note' => $withholdRevenue
                ? 'Revenue cannot be compared because a single recorded currency could not be verified for these clicks.'
                : null,
        ];
        $result = SplitTestAnalysis::analyze(
            array_map(static fn (array $v): array => [
                'name' => $v['name'],
                'visitors' => $v['visitors'],
                'conversions' => $v['conversions'],
                'revenue' => $withholdRevenue ? null : $v['revenue'],
                'revenue_squares' => $withholdRevenue ? null : $v['revenue_squares'],
            ], $tested),
            [
                'confidence' => $settings['confidence'],
                'mde' => $settings['mde'],
                'weights' => array_map(static fn (array $v): int => $v['weight'], $tested),
                'weights_known' => $weightsKnown,
                'split_time_unknown' => SplitTestVersions::undated($weightsKnown, $params),
                'days' => $days,
                'visitors_per_day' => $perDay,
            ]
        );
        if (isset($result['problems'])) {
            return $answer + ['analysis' => null, 'problems' => $result['problems']];
        }
        // Revenue per visitor only when some version earned: with none, it says nothing the rates do not.
        if (isset($result['revenue_per_visitor']) && array_sum(array_column($tested, 'revenue')) <= 0) {
            unset($result['revenue_per_visitor']);
        }

        return $answer + ['analysis' => $result, 'problems' => []];
    }

    /** @return array{visitors: int, conversions: int, revenue: float, revenue_squares: float,
     *      currency_min: null, currency_max: null, cost: float, cost_missing: int} */
    private static function noClicks(): array
    {
        return ['visitors' => 0, 'conversions' => 0, 'revenue' => 0.0, 'revenue_squares' => 0.0,
            'currency_min' => null, 'currency_max' => null, 'cost' => 0.0, 'cost_missing' => 0];
    }

    /**
     * confidence (a percent above 50 and below 100; 95 when absent) and mde,
     * the smallest relative difference worth finding (a percent above 0, up
     * to 1000; 10 when absent).
     *
     * @param array<string, mixed> $params
     * @return array{confidence: float, mde: float}
     */
    public static function settings(array $params): array
    {
        $confidence = SplitTestVersions::percent($params, 'confidence', 95.0, 'a percent above 50 and below 100, such as 90, 95 or 99');
        if (!($confidence > 50 && $confidence < 100)) {
            throw new ValidationException('Invalid confidence', ['confidence' => 'A percent above 50 and below 100, such as 90, 95 or 99']);
        }
        $mde = SplitTestVersions::percent($params, 'mde', 10.0, 'a percent above 0 and at most 1000, such as 5 for a 5% difference');
        if (!($mde > 0 && $mde <= 1000)) {
            throw new ValidationException('Invalid mde', ['mde' => 'A percent above 0 and at most 1000, such as 5 for a 5% difference']);
        }

        return ['confidence' => $confidence / 100, 'mde' => $mde / 100];
    }

    /**
     * @param array<string, mixed> $params
     * @param list<string> $allowed
     */
    private static function choice(array $params, string $name, array $allowed, string $default): string
    {
        if (!array_key_exists($name, $params) || $params[$name] === '') {
            return $default;
        }
        if (!is_string($params[$name]) || !in_array($params[$name], $allowed, true)) {
            throw new ValidationException("Invalid $name", [$name => 'Valid values: ' . implode(', ', $allowed)]);
        }

        return $params[$name];
    }
}
