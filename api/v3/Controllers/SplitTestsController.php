<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\Exception\DatabaseException;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\ValidationException;
use Api\V3\Support\AccountTimezone;
use Api\V3\Support\CampaignFigures;
use Api\V3\Support\ReportFilter;
use Api\V3\Support\StatementHelpers;
use Prosper202\Conversion\Ledger\LedgerReportSql;
use Prosper202\Conversion\Ledger\RowCurrency;
use Prosper202\Database\Connection;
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
 * converted (or, for a landing page with metric=click_throughs, that clicked
 * through to the offer), and its revenue what those clicks earned. Only
 * versions the test sends visitors to (weight above 0) are compared; the
 * rest are listed with their clicks. The window and filters are the
 * reports' (ReportFilter); `show` is `real` unless asked, since a filtered
 * or bot click is no visitor a version won or lost.
 */
final class SplitTestsController
{
    use StatementHelpers;
    use AccountTimezone;

    /** The test's own parameters, beside the reports' window and filters. */
    public const OWN_PARAMS = ['confidence', 'mde', 'control'];
    public const METRICS = ['conversions', 'click_throughs'];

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
        $metric = self::metric($params);
        $settings = self::settings($params);
        $read = $this->landingPageVersions($landingPageId, $params, $metric);

        return ['data' => [
            'test' => $read['test'],
            'clicks_outside_test' => $read['outside'],
        ] + $this->analysis($read['versions'], $params, $settings, $read['clicks_of'])];
    }

    /**
     * Choose which click event counts toward a landing page test.
     *
     * @param array<string, mixed> $params
     */
    public static function metric(array $params): string
    {
        return self::choice($params, 'metric', self::METRICS, 'conversions');
    }

    /**
     * Read a page's test and variant counts with the scope for its tested clicks.
     *
     * @param array<string, mixed> $params
     * @return array{test: array<string, mixed>, versions: list<array<string, mixed>>, outside: int, clicks_of: callable}
     */
    public function landingPageVersions(int $landingPageId, array $params, string $metric): array
    {
        $stmt = $this->prepare(
            'SELECT landing_page_id, landing_page_nickname FROM 202_landing_pages
              WHERE landing_page_id = ? AND user_id = ? AND landing_page_deleted = 0 LIMIT 1'
        );
        $this->bind($stmt, 'ii', $landingPageId, $this->userId);
        $this->execute($stmt, 'Landing page lookup failed');
        $page = $this->resultOf($stmt, 'Landing page lookup failed')->fetch_assoc();
        $stmt->close();
        if (!is_array($page)) {
            throw new NotFoundException('Landing page not found');
        }
        $test = (new LandingPageSplitTest(new Connection($this->db)))->load($this->userId, $landingPageId);
        if ($test === null || $test['variants'] === []) {
            throw new NotFoundException(
                "Landing page $landingPageId has no split test. Set one up under Setup › Landing Pages (Split test)."
            );
        }

        $names = array_map(static fn (array $v): string => strtolower($v['name']), $test['variants']);
        [$where, $binds, $types] = $this->filtered($params);
        $where[] = 'de.landing_page_id = ?';
        $binds[] = $landingPageId;
        $types .= 'i';
        $converted = $metric === 'conversions' ? 'de.leads > 0' : 'de.click_out > 0';
        // 202_tracking_c4 is shared by every account; its rows are names,
        // and the click (de.user_id above) is what is the account's.
        $rows = $this->versionRows(
            'LOWER(c4.c4)',
            '202_dataengine de JOIN 202_tracking_c4 c4 ON c4.c4_id = de.c4_id',
            [...$where, 'LOWER(c4.c4) IN (' . implode(', ', array_fill(0, count($names), '?')) . ')'],
            [...$binds, ...$names],
            $types . str_repeat('s', count($names)),
            $converted
        );
        $outside = $this->count('202_dataengine de', $where, $binds, $types) - array_sum(array_column($rows, 'visitors'));

        $versions = [];
        foreach ($test['variants'] as $variant) {
            $versions[] = ['name' => $variant['name'], 'weight' => $variant['weight']]
                + ($rows[strtolower($variant['name'])] ?? self::noClicks());
        }

        return [
            'test' => [
                'kind' => 'landing_page',
                'landing_page_id' => $landingPageId,
                'name' => (string) $page['landing_page_nickname'],
                'running' => $test['status'] === 1,
                'metric' => $metric,
            ],
            'versions' => $versions,
            'outside' => $outside,
            'clicks_of' => static fn (array $tested): array => [
                '202_dataengine de JOIN 202_tracking_c4 c4 ON c4.c4_id = de.c4_id',
                [...$where, 'LOWER(c4.c4) IN (' . implode(', ', array_fill(0, count($tested), '?')) . ')'],
                [...$binds, ...array_map(static fn (array $v): string => strtolower($v['name']), $tested)],
                $types . str_repeat('s', count($tested)),
            ],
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
        $read = $this->rotatorRuleVersions($rotatorId, $ruleId, $params);

        return ['data' => ['test' => $read['test']]
            + $this->analysis($read['versions'], $params, $settings, $read['clicks_of'])];
    }

    /**
     * Read a rule's test and destination counts with the scope for its tested clicks.
     *
     * @param array<string, mixed> $params
     * @return array{test: array<string, mixed>, versions: list<array<string, mixed>>, clicks_of: callable}
     */
    public function rotatorRuleVersions(int $rotatorId, int $ruleId, array $params): array
    {
        $stmt = $this->prepare(
            'SELECT ro.id, ro.name, ru.rule_name FROM 202_rotators AS ro
               JOIN 202_rotator_rules AS ru ON ru.rotator_id = ro.id
              WHERE ro.id = ? AND ro.user_id = ? AND ru.id = ? LIMIT 1'
        );
        $this->bind($stmt, 'iii', $rotatorId, $this->userId, $ruleId);
        $this->execute($stmt, 'Rotator rule lookup failed');
        $rule = $this->resultOf($stmt, 'Rotator rule lookup failed')->fetch_assoc();
        $stmt->close();
        if (!is_array($rule)) {
            throw new NotFoundException('Rotator rule not found');
        }

        // The destinations, named as Setup › Redirector names them: the
        // destination's own name, else its campaign's or page's (the
        // account's only), else its URL.
        $stmt = $this->prepare(
            'SELECT rr.id, rr.weight, rr.name, rr.redirect_url, rr.auto_monetizer,
                    ca.aff_campaign_name, lp.landing_page_nickname
               FROM 202_rotator_rules_redirects AS rr
               LEFT JOIN 202_aff_campaigns AS ca ON ca.aff_campaign_id = rr.redirect_campaign AND ca.user_id = ?
               LEFT JOIN 202_landing_pages AS lp ON lp.landing_page_id = rr.redirect_lp AND lp.user_id = ?
              WHERE rr.rule_id = ?
              ORDER BY rr.id'
        );
        $this->bind($stmt, 'iii', $this->userId, $this->userId, $ruleId);
        $this->execute($stmt, 'Rotator rule destinations lookup failed');
        $result = $this->resultOf($stmt, 'Rotator rule destinations lookup failed');
        $destinations = [];
        while ($row = $result->fetch_assoc()) {
            $destinations[] = $row;
        }
        $stmt->close();
        if (count($destinations) < 2) {
            throw new NotFoundException(
                "Rule $ruleId sends every visitor to " . ($destinations === [] ? 'no destination' : 'one destination')
                . ': a rule split-tests when it has two destinations or more.'
            );
        }

        [$where, $binds, $types] = $this->filtered($params);
        $where[] = 'de.rotator_id = ?';
        $where[] = 'de.rule_id = ?';
        $binds[] = $rotatorId;
        $binds[] = $ruleId;
        $types .= 'ii';
        $rows = $this->versionRows('de.rule_redirect_id', '202_dataengine de', $where, $binds, $types, 'de.leads > 0');

        $versions = [];
        $taken = [];
        foreach ($destinations as $d) {
            $id = (int) $d['id'];
            $name = '';
            foreach (['name', 'aff_campaign_name', 'landing_page_nickname', 'redirect_url'] as $field) {
                $name = trim((string) ($d[$field] ?? ''));
                if ($name !== '') {
                    break;
                }
            }
            if ($name === '' && $d['auto_monetizer'] !== null) {
                $name = 'Auto monetizer';
            }
            $name = $name === '' ? "Destination $id" : mb_substr($name, 0, 80);
            if (isset($taken[$name])) {
                $name .= " (#$id)";
            }
            $taken[$name] = true;
            // A weight is read as getSplitTestValue() reads it: a number, else 0.
            $weight = is_numeric($d['weight']) ? (int) $d['weight'] : 0;
            $versions[] = ['id' => $id, 'name' => $name, 'weight' => max(0, $weight)] + ($rows[(string) $id] ?? self::noClicks());
        }

        return [
            'test' => [
                'kind' => 'rotator_rule',
                'rotator_id' => $rotatorId,
                'rule_id' => $ruleId,
                'name' => (string) $rule['name'] . ' › ' . (string) $rule['rule_name'],
                'metric' => 'conversions',
            ],
            'versions' => $versions,
            'clicks_of' => static fn (array $tested): array => [
                '202_dataengine de',
                [...$where, 'de.rule_redirect_id IN (' . implode(', ', array_fill(0, count($tested), '?')) . ')'],
                [...$binds, ...array_map(static fn (array $v): int => $v['id'], $tested)],
                $types . str_repeat('i', count($tested)),
            ],
        ];
    }

    /**
     * Each version's clicks, the clicks that converted, and their revenue
     * with its sum of squares, keyed by the version's key as a string.
     *
     * @param list<string> $where
     * @param list<int|string> $binds
     * @return array<string, array{visitors: int, conversions: int, revenue: float, revenue_squares: float,
     *     currency_min: ?string, currency_max: ?string}>
     */
    private function versionRows(string $key, string $from, array $where, array $binds, string $types, string $converted): array
    {
        // Keep the per-click rollup grain. A nonzero amount without matching
        // ledger evidence, or a click combining currencies, has no usable unit.
        $counted = LedgerReportSql::countedPredicate('cl');
        $stmt = $this->prepare(
            "SELECT version_key, COUNT(*) AS visitors, SUM(converted) AS conversions,
                    SUM(income) AS revenue, SUM(income * income) AS revenue_squares,
                    MIN(income_currency) AS currency_min, MAX(income_currency) AS currency_max
               FROM (
                    SELECT $key AS version_key, $converted AS converted, COALESCE(de.income, 0) AS income,
                           (SELECT CASE
                               WHEN COUNT(*) = 0 THEN IF(COALESCE(de.income, 0) = 0, NULL, '')
                               WHEN SUM(cl.click_payout) <> COALESCE(de.income, 0)
                                 OR MIN(COALESCE(cl.currency, '')) <> MAX(COALESCE(cl.currency, '')) THEN ''
                               ELSE MIN(COALESCE(cl.currency, ''))
                           END
                           FROM 202_conversion_logs cl
                           WHERE cl.user_id = de.user_id AND cl.click_id = de.click_id
                             AND cl.click_payout <> 0 AND $counted) AS income_currency
                    FROM $from WHERE " . implode(' AND ', $where) . "
               ) click_figures GROUP BY version_key"
        );
        $this->bind($stmt, $types, ...$binds);
        $this->execute($stmt, 'Split test query failed');
        $result = $this->resultOf($stmt, 'Split test query failed');
        $rows = [];
        while ($row = $result->fetch_assoc()) {
            foreach (['visitors', 'conversions', 'revenue', 'revenue_squares'] as $field) {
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
     * @param callable(list<array<string, mixed>>): array{0: string, 1: list<string>, 2: list<int|string>, 3: string} $clicksOf
     *        the FROM, WHERE, binds and types of the clicks on the versions given, which are never none
     * @return array<string, mixed>
     */
    private function analysis(array $versions, array $params, array $settings, callable $clicksOf): array
    {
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
        [$first, $end, $recent] = $this->span($tested === [] ? null : $clicksOf($tested), $params);
        $days = $first === null ? null : max(1.0, ($end - $first) / 86400);
        $perDay = $days === null ? null : ($days >= 7 ? $recent / 7 : null);

        $currencies = array_unique(array_filter(
            [...array_column($versions, 'currency_min'), ...array_column($versions, 'currency_max')],
            static fn (?string $code): bool => $code !== null,
        ));
        $currency = count($currencies) === 1 ? RowCurrency::forAnswer(reset($currencies)) : null;
        $withholdRevenue = $currency === null && $currencies !== [];

        $answer = [
            'versions' => array_map(static fn (array $v): array => [
                ...array_intersect_key($v, ['id' => 1]),
                'name' => $v['name'],
                'weight' => $v['weight'],
                'tested' => $v['weight'] > 0,
                'visitors' => $v['visitors'],
                'conversions' => $v['conversions'],
                'revenue' => $withholdRevenue ? null : $v['revenue'],
            ], $versions),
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

    /**
     * When the tested versions' first click in the window came, when the
     * window ends (now, at the latest), and how many of their clicks came in
     * its last 7 days.
     *
     * @param array{0: string, 1: list<string>, 2: list<int|string>, 3: string}|null $clicks none when no version is tested
     * @param array<string, mixed> $params
     * @return array{0: ?int, 1: int, 2: int}
     */
    public function span(?array $clicks, array $params): array
    {
        [, $to] = ReportFilter::bounds($params, fn (): string => $this->accountTimezone());
        $end = min(time(), $to ?? PHP_INT_MAX);
        if ($clicks === null) {
            return [null, $end, 0];
        }
        [$from, $where, $binds, $types] = $clicks;
        $stmt = $this->prepare(
            "SELECT MIN(de.click_time) AS first_click, COALESCE(SUM(de.click_time >= ?), 0) AS recent
               FROM $from WHERE " . implode(' AND ', $where)
        );
        $this->bind($stmt, 'i' . $types, $end - 7 * 86400, ...$binds);
        $this->execute($stmt, 'Split test query failed');
        $row = $this->resultOf($stmt, 'Split test query failed')->fetch_assoc();
        $stmt->close();
        if (!is_array($row) || !is_numeric($row['recent'])) {
            throw new DatabaseException('Split test query failed');
        }

        return [$row['first_click'] === null ? null : (int) $row['first_click'], $end, (int) $row['recent']];
    }

    /**
     * The account's clicks, narrowed by the window and the filters, `show`
     * being `real` unless asked.
     *
     * @param array<string, mixed> $params
     * @return array{0: list<string>, 1: list<int|string>, 2: string}
     */
    private function filtered(array $params): array
    {
        $params = array_diff_key($params, array_flip([...self::OWN_PARAMS, 'metric']));
        if (!array_key_exists('show', $params)) {
            $params['show'] = 'real';
        }
        $where = ['de.user_id = ?'];
        $binds = [$this->userId];
        $types = 'i';
        ReportFilter::apply($params, fn (): string => $this->accountTimezone(), $where, $binds, $types);

        return [$where, $binds, $types];
    }

    /** @return array{visitors: int, conversions: int, revenue: float, revenue_squares: float,
     *      currency_min: null, currency_max: null} */
    private static function noClicks(): array
    {
        return ['visitors' => 0, 'conversions' => 0, 'revenue' => 0.0, 'revenue_squares' => 0.0,
            'currency_min' => null, 'currency_max' => null];
    }

    /**
     * confidence (a percent above 50 and below 100; 95 when absent) and mde,
     * the smallest relative difference worth finding (a percent above 0, up
     * to 1000; 10 when absent).
     *
     * @param array<string, mixed> $params
     * @return array{confidence: float, mde: float}
     */
    private static function settings(array $params): array
    {
        $confidence = self::percent($params, 'confidence', 95.0, 'a percent above 50 and below 100, such as 90, 95 or 99');
        if (!($confidence > 50 && $confidence < 100)) {
            throw new ValidationException('Invalid confidence', ['confidence' => 'A percent above 50 and below 100, such as 90, 95 or 99']);
        }
        $mde = self::percent($params, 'mde', 10.0, 'a percent above 0 and at most 1000, such as 5 for a 5% difference');
        if (!($mde > 0 && $mde <= 1000)) {
            throw new ValidationException('Invalid mde', ['mde' => 'A percent above 0 and at most 1000, such as 5 for a 5% difference']);
        }

        return ['confidence' => $confidence / 100, 'mde' => $mde / 100];
    }

    /** @param array<string, mixed> $params */
    private static function percent(array $params, string $name, float $default, string $what): float
    {
        if (!array_key_exists($name, $params) || $params[$name] === '') {
            return $default;
        }
        $value = $params[$name];
        $text = is_int($value) || is_float($value) ? (string) $value : (is_string($value) ? $value : '');
        if (preg_match('/^[0-9]{1,4}(\.[0-9]{1,2})?$/D', $text) !== 1) {
            throw new ValidationException("Invalid $name", [$name => ucfirst($what)]);
        }

        return (float) $text;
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
