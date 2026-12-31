<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\Exception\ConflictException;
use Api\V3\Exception\ValidationException;
use Api\V3\Support\AccountTimezone;
use Api\V3\Support\ReportFilter;
use Api\V3\Support\StatementHelpers;
use Api\V3\Support\TestPlanParams;
use Prosper202\Database\Connection;
use Prosper202\Database\Schema\TableRegistry;
use Prosper202\Rotator\RuleSplitTime;

/**
 * How big a split test has to be (Prosper202\Stats\TestSizing): the visitors
 * each version needs to catch the smallest lift worth finding, the days that
 * takes rounded up to whole weeks, the day it can stop, what it can catch if
 * it stops sooner, and whether it has the power to answer by a given end.
 *
 *  - GET /reports/test-plan sizes a test that does not exist yet from the
 *    figures given (a calculator: it reads nothing of the account's but its
 *    zone, for today's date);
 *  - GET /landing-pages/{id}/test-plan and
 *    /rotators/{id}/rules/{ruleId}/test-plan size a split test from its own
 *    clicks (SplitTestsController reads them, with the reports' window and
 *    filters, real clicks unless asked): the baseline is the rate of all its
 *    tested versions' clicks, the traffic their clicks of the last 7 days of
 *    the window (of every day, when it has run less than a week), the
 *    versions and weights its own, the start its first click; and its
 *    progress is the version furthest behind. Any of them can be given
 *    instead.
 */
final class TestPlansController
{
    use StatementHelpers;
    use AccountTimezone;

    public function __construct(
        private readonly \mysqli $db,
        private readonly int $userId
    ) {
    }

    /** @return list<string> */
    public static function params(string $kind): array
    {
        return match ($kind) {
            'calculator' => [...TestPlanParams::PARAMS, ...TestPlanParams::CALCULATOR_ONLY],
            'landing_page' => [...ReportFilter::params(), ...TestPlanParams::PARAMS, 'metric'],
            default => [...ReportFilter::params(), ...TestPlanParams::PARAMS],
        };
    }

    /**
     * @param array<string, mixed> $params
     * @return array{data: array<string, mixed>}
     */
    public function calculator(array $params): array
    {
        ReportFilter::rejectUnknown($params, self::params('calculator'));
        $in = TestPlanParams::read($params) + TestPlanParams::shape($params);
        $missing = [];
        if (!isset($in['base'])) {
            $missing['baseline'] = 'Required: the conversion rate the test starts from, a percent such as 3.2';
        }
        if (!isset($in['daily'])) {
            $missing['visitors_per_day'] = 'Required: the visitors a day the test will get, all variants together (or each, with per_variant)';
        }
        if ($missing !== []) {
            throw new ValidationException('Missing figures', $missing);
        }
        $in['today'] = $this->today();
        $in['start'] ??= $in['today'];

        return ['data' => ['plan' => TestPlanParams::plan($in)]];
    }

    /**
     * @param array<string, mixed> $params
     * @return array{data: array<string, mixed>}
     */
    public function landingPage(int $landingPageId, array $params): array
    {
        ReportFilter::rejectUnknown($params, self::params('landing_page'));
        $in = TestPlanParams::read($params);
        $tests = new SplitTestsController($this->db, $this->userId);
        $read = $tests->landingPageVersions($landingPageId, $params, SplitTestsController::metric($params));

        return ['data' => $this->forTest($read, $tests, $in, $params)];
    }

    /**
     * @param array<string, mixed> $params
     * @return array{data: array<string, mixed>}
     */
    public function rotatorRule(int $rotatorId, int $ruleId, array $params): array
    {
        ReportFilter::rejectUnknown($params, self::params('rotator_rule'));
        $in = TestPlanParams::read($params);
        $tests = new SplitTestsController($this->db, $this->userId);
        $read = $tests->rotatorRuleVersions($rotatorId, $ruleId, $params);

        return ['data' => $this->forTest($read, $tests, $in, $params)];
    }

    /**
     * The account's split tests a plan can be read from, for the planner
     * page's menu: landing pages with a split test, and rotator rules with
     * two destinations or more (what landingPage() and rotatorRule() accept;
     * a test whose weights leave one version is refused when planned).
     * weights_set_at is when a test's split was last set (the planner opens
     * on the latest), left out for a rule that has none recorded.
     *
     * @return list<array{kind: 'landing_page'|'rotator_rule', id: int, rule_id?: int, name: string, weights_set_at?: int}>
     */
    public function tests(): array
    {
        $tests = [];
        $stmt = $this->prepare(
            'SELECT lp.landing_page_id, lp.landing_page_nickname, st.split_updated_at
               FROM ' . TableRegistry::LANDING_PAGE_SPLIT_TESTS . ' AS st
               JOIN 202_landing_pages AS lp ON lp.landing_page_id = st.landing_page_id AND lp.user_id = st.user_id
              WHERE st.user_id = ? AND lp.landing_page_deleted = 0
              ORDER BY lp.landing_page_nickname, lp.landing_page_id'
        );
        $this->bind($stmt, 'i', $this->userId);
        $this->execute($stmt, 'Split test list failed');
        $result = $this->resultOf($stmt, 'Split test list failed');
        while ($row = $result->fetch_assoc()) {
            $tests[] = [
                'kind' => 'landing_page', 'id' => (int) $row['landing_page_id'], 'name' => (string) $row['landing_page_nickname'],
                'weights_set_at' => (int) $row['split_updated_at'],
            ];
        }
        $stmt->close();

        $stmt = $this->prepare(
            'SELECT ro.id, ro.name, ru.id AS rule_id, ru.rule_name
               FROM 202_rotators AS ro
               JOIN 202_rotator_rules AS ru ON ru.rotator_id = ro.id
               JOIN 202_rotator_rules_redirects AS rr ON rr.rule_id = ru.id
              WHERE ro.user_id = ?
              GROUP BY ro.id, ro.name, ru.id, ru.rule_name, ru.position
             HAVING COUNT(rr.id) >= 2
              ORDER BY ro.name, ro.id, ru.position, ru.id'
        );
        $setAt = RuleSplitTime::ofAccount(new Connection($this->db), $this->userId);
        $this->bind($stmt, 'i', $this->userId);
        $this->execute($stmt, 'Rotator rule list failed');
        $result = $this->resultOf($stmt, 'Rotator rule list failed');
        while ($row = $result->fetch_assoc()) {
            $rule = trim((string) $row['rule_name']);
            $tests[] = [
                'kind' => 'rotator_rule',
                'id' => (int) $row['id'],
                'rule_id' => (int) $row['rule_id'],
                'name' => (string) $row['name'] . ' › ' . ($rule === '' ? 'rule ' . (int) $row['rule_id'] : $rule),
            ] + (isset($setAt[(int) $row['rule_id']]) ? ['weights_set_at' => $setAt[(int) $row['rule_id']]] : []);
        }
        $stmt->close();

        return $tests;
    }

    /**
     * @param array{test: array<string, mixed>, versions: list<array<string, mixed>>, clicks_of: callable} $read
     * @param array<string, mixed> $in
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function forTest(array $read, SplitTestsController $tests, array $in, array $params): array
    {
        $tested = array_values(array_filter($read['versions'], static fn (array $v): bool => $v['weight'] > 0));
        if (count($tested) < 2) {
            throw new ConflictException(
                'The test sends visitors to ' . (count($tested) === 1 ? 'one version' : 'no version')
                . ': give a second version a weight above 0 to plan it.'
            );
        }
        if (count($tested) > 10) {
            throw new ConflictException('The test sends visitors to ' . count($tested) . ' versions: a plan covers 2 to 10.');
        }
        [$first, $end, $recent] = $tests->span($read['clicks_of']($tested), $params, $read['counted_from']);
        $visitors = array_sum(array_column($tested, 'visitors'));
        $conversions = array_sum(array_column($tested, 'conversions'));
        $days = $first === null ? null : max(1.0, ($end - $first) / 86400);
        $measuredDaily = $days === null ? null : ($days >= 7 ? $recent / 7 : $visitors / $days);
        $measuredRate = $visitors > 0 && $conversions > 0 ? $conversions / $visitors : null;

        $missing = [];
        $source = ['baseline' => isset($in['base']) ? 'given' : 'measured', 'visitors_per_day' => isset($in['daily']) ? 'given' : 'measured'];
        if (!isset($in['base'])) {
            if ($measuredRate === null) {
                $missing['baseline'] = ($visitors === 0 ? 'The test has no clicks in this window' : 'The test has no conversions in this window')
                    . ' to read a baseline from: give the conversion rate it starts from, a percent such as 3.2';
            } elseif ($measuredRate >= 1) {
                // Not a lift's fault: no lift on a rate of 100% or more is a rate.
                $missing['baseline'] = sprintf('The test converts at %s%% in this window, which no lift can be planned on', number_format($measuredRate * 100, 1))
                    . ': give the conversion rate it starts from, a percent below 100 such as 3.2';
            } else {
                $in['base'] = $measuredRate;
            }
        }
        if (!isset($in['daily'])) {
            if ($measuredDaily === null || $measuredDaily <= 0) {
                $missing['visitors_per_day'] = 'The test has had no clicks ' . ($first === null ? 'in this window' : 'in the last 7 days of the window')
                    . ' to measure its traffic: give the visitors a day it will get';
            } else {
                $in['daily'] = $measuredDaily;
            }
        }
        if ($missing !== []) {
            throw new ValidationException('Missing figures', $missing);
        }

        $zone = new \DateTimeZone($this->accountTimezone());
        $in['today'] = $this->today();
        $in['start'] ??= $first === null ? $in['today'] : (new \DateTimeImmutable('@' . $first))->setTimezone($zone)->format('Y-m-d');
        $in['variants'] = count($tested);
        $in['weights'] = array_map(static fn (array $v): int => (int) $v['weight'], $tested);
        if ($visitors > 0) {
            $in['visitors_so_far'] = array_map(static fn (array $v): int => (int) $v['visitors'], $tested);
        }

        return [
            'test' => $read['test'],
            'versions' => array_map(static fn (array $v): array => [
                ...array_intersect_key($v, ['id' => 1]),
                'name' => $v['name'],
                'weight' => $v['weight'],
                'tested' => $v['weight'] > 0,
                'visitors' => $v['visitors'],
                'conversions' => $v['conversions'],
            ], $read['versions']),
            'measured' => [
                'counted_from' => $read['counted_from'],
                'first_click_at' => $first,
                'days' => $days,
                'baseline_rate' => $measuredRate,
                'visitors_per_day' => $measuredDaily,
            ],
            'source' => $source,
            'plan' => TestPlanParams::plan($in),
        ];
    }

    private function today(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone($this->accountTimezone())))->format('Y-m-d');
    }
}
