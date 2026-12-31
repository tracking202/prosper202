<?php

declare(strict_types=1);

namespace Tests\Report\Budget;

use Api\V3\Controllers\BudgetCurvesController;
use Api\V3\Controllers\ReportsController;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Prosper202\Report\Budget\BreakEven;
use Prosper202\Report\Budget\BudgetPlanner;
use Tests\Support\BeginsASnapshot;

/**
 * GET /reports/budget-curves between the request and the planner: which
 * days it asks the reports for, how it reads their rows, and what it refuses.
 * The reports here are a stand-in answering as ReportsController does
 * (rows keyed by period and group_id); BudgetCurvesIntegrationTest runs the
 * real reports on a real server.
 */
final class BudgetCurvesControllerTest extends TestCase
{
    /** 2025-12-15 12:00 UTC: yesterday is 2025-12-14. */
    private const NOW = 1765800000;

    private const SHOES = [
        ['name' => 'Brand - Exact', 'spend' => 520.0, 'sales' => 34.0, 'bend' => 0.2, 'value' => 96.0],
        ['name' => 'Generic - Running shoes', 'spend' => 380.0, 'sales' => 12.0, 'bend' => 0.85, 'value' => 104.0],
        ['name' => 'Competitor terms', 'spend' => 210.0, 'sales' => 2.2, 'bend' => 0.6, 'value' => 88.0],
        ['name' => 'PMax - All products', 'spend' => 450.0, 'sales' => 11.0, 'bend' => 0.7, 'value' => 92.0],
    ];

    /** @var list<array<string, mixed>> */
    private array $calls = [];

    /**
     * The groups in the order the controller plans them, the costliest
     * first (the seeded draws run in that order).
     *
     * @param list<array{name: string, days: list<array<string, float|int>>}> $groups
     * @return list<array{name: string, days: list<array<string, float|int>>}>
     */
    private static function byCost(array $groups): array
    {
        $spent = static fn (array $g): float => array_sum(array_column($g['days'], 'spend'));
        usort($groups, static fn (array $a, array $b): int => $spent($b) <=> $spent($a));

        return $groups;
    }

    private static function yesterday(): int
    {
        return intdiv(self::NOW, 86400) - 1;
    }

    /**
     * @param list<array{name: string, days: list<array{d: int, spend: float, conv: float, rev: float}>}> $groups
     * @param array<int, float> $extraCost more sources the breakdown lists, id => cost, with no days
     */
    private function reports(array $groups, array $extraCost = [], bool $truncated = false): ReportsController
    {
        $calls = &$this->calls;
        $db = (new \ReflectionClass(\mysqli::class))->newInstanceWithoutConstructor();

        return new class ($db, $groups, $extraCost, $truncated, $calls) extends ReportsController {
            /** @param list<array<string, mixed>> $calls */
            public function __construct(
                \mysqli $db,
                private readonly array $groups,
                private readonly array $extraCost,
                private readonly bool $cut,
                private array &$calls
            ) {
                parent::__construct($db, 1);
            }

            public function accountCurrency(): string
            {
                return 'USD';
            }

            public function breakdown(array $params): array
            {
                $this->calls[] = ['breakdown', $params];
                $rows = [];
                foreach ($this->groups as $i => $g) {
                    $rows[] = [
                        'id' => 100 + $i,
                        'name' => $g['name'],
                        'total_cost' => array_sum(array_column($g['days'], 'spend')),
                    ];
                }
                foreach ($this->extraCost as $id => $cost) {
                    $rows[] = ['id' => $id, 'name' => "Source $id", 'total_cost' => $cost];
                }
                usort($rows, static fn (array $a, array $b): int => $b['total_cost'] <=> $a['total_cost']);
                // One page, as the real breakdown answers: `truncated` when rows remain past it.
                $limit = (int) $params['limit'];

                return [
                    'data' => array_slice($rows, 0, $limit),
                    'truncated' => count($rows) > $limit,
                    'currency' => 'USD',
                    'other_currencies' => [],
                ];
            }

            public function timeseries(array $params): array
            {
                $this->calls[] = ['timeseries', $params];
                $rows = [];
                foreach ($this->groups as $i => $g) {
                    foreach ($g['days'] as $r) {
                        $rows[] = [
                            'period' => gmdate('Y-m-d', $r['d'] * 86400),
                            'group_id' => 100 + $i,
                            'group_name' => $g['name'],
                            'total_cost' => $r['spend'],
                            'total_leads' => (int) $r['conv'],
                            'total_income' => $r['rev'],
                        ] + (isset($r['others']) ? ['other_currencies' => $r['others']] : []);
                    }
                }
                // The no-source group (direct traffic) is never planned.
                $rows[] = [
                    'period' => '2025-12-01',
                    'group_id' => null,
                    'group_name' => null,
                    'total_cost' => 9999.0,
                    'total_leads' => 99,
                    'total_income' => 9999.0,
                ];

                return [
                    'data' => $rows,
                    'truncated' => $this->cut,
                    'timezone' => 'UTC',
                    'currency' => 'USD',
                    'other_currencies' => [],
                ];
            }
        };
    }

    /** @return list<array{name: string, days: list<array{d: int, spend: float, conv: float, rev: float}>}> */
    private static function shoes(int $seed = 6): array
    {
        return (new BudgetDays($seed))->make(self::SHOES, 42, self::yesterday() - 41);
    }

    /** @param list<array<string, mixed>> $groups */
    private function controller(array $groups, array $extraCost = [], bool $truncated = false): BudgetCurvesController
    {
        $db = BeginsASnapshot::on($this->createMock(\mysqli::class));

        return new BudgetCurvesController($db, 1, $this->reports($groups, $extraCost, $truncated), self::NOW, 'UTC');
    }

    public function testItPlansTheReportsDaysAsThePlannerWould(): void
    {
        // seed 9: days whose best split clears the bar for a move by a margin
        $groups = self::shoes(9);
        $answer = $this->controller($groups)->curves([]);

        [$kind, $breakdown] = $this->calls[0];
        self::assertSame('breakdown', $kind);
        self::assertSame([
            'time_from' => '2025-11-03',
            'time_to' => '2025-12-14',
            'breakdown' => 'ppc_account',
            'sort' => 'total_cost',
            'sort_dir' => 'DESC',
            'limit' => '500',
        ], $breakdown);
        [$kind, $series] = $this->calls[1];
        self::assertSame('timeseries', $kind);
        self::assertSame('day', $series['interval']);
        self::assertSame('ppc_account', $series['group_by']);
        self::assertSame(
            '100,103,101,102',
            $series['ppc_account_id'],
            'the sources the breakdown found, costliest first'
        );

        self::assertSame(
            ['from' => '2025-11-03', 'to' => '2025-12-14', 'days' => 42, 'recent_days' => 7],
            $answer['window']
        );
        self::assertSame('revenue', $answer['goal']);

        // The same plan BudgetPlanner makes from those days, source by source,
        // with each source's weekdays fitted.
        $plan = BudgetPlanner::plan(self::byCost($groups), self::yesterday(), true, ['weekdays' => true]);
        $byName = array_column($answer['data'], null, 'name');
        self::assertCount(4, $byName);
        $ids = array_flip(array_column($groups, 'name'));
        $move = BudgetPlanner::worthMoving($plan);
        foreach ($plan['camps'] as $c) {
            $row = $byName[$c['name']];
            self::assertSame(100 + $ids[$c['name']], $row['id']);
            self::assertSame($c['state'], $row['state']);
            self::assertEqualsWithDelta($c['base'], $row['today'], 1e-9);
            self::assertEqualsWithDelta($move ? $c['next'] : $c['base'], $row['new'], 1e-9);
            self::assertCount(count(BudgetCurvesController::RETURNS_AT), $row['returns']);
            self::assertArrayNotHasKey('points', $row, 'the drawing is the page\'s, not the API\'s');
        }
        self::assertEqualsWithDelta($plan['gain'], $answer['gain'], 1e-9);
        self::assertSame(BudgetPlanner::worthMoving($plan) ? 'move' : 'keep', $answer['verdict']);
        self::assertSame('move', $answer['verdict'], 'the shoes case is one worth moving');
        self::assertNotSame([], $answer['move_from']);
        self::assertNotSame([], $answer['move_to']);
        // The rows run from the biggest raise to the biggest cut.
        $changes = array_map(static fn (array $r): float => $r['new'] - $r['today'], $answer['data']);
        $sorted = $changes;
        rsort($sorted);
        self::assertSame($sorted, $changes);
        self::assertSame(['groups' => 0, 'spend' => 0.0, 'more' => false], $answer['left_out']);
        self::assertSame('USD', $answer['currency']);
        json_encode($answer, JSON_THROW_ON_ERROR);
    }

    public function testThePageGetsEachCurveToDraw(): void
    {
        $answer = $this->controller(self::shoes())->curves([], true);
        foreach ($answer['data'] as $row) {
            self::assertCount(42, $row['days']);
            self::assertCount(32, $row['points']);
            $prev = 0.0;
            foreach ($row['points'] as $p) {
                self::assertGreaterThan($prev, $p['expected'], 'more spend brings more, at a falling rate');
                self::assertLessThanOrEqual($p['expected'], $p['low']);
                self::assertGreaterThanOrEqual($p['expected'], $p['high']);
                $prev = $p['expected'];
            }
        }
        json_encode($answer, JSON_THROW_ON_ERROR);
    }

    public function testOnlyTheCostliestSourcesArePlannedAndTheRestCounted(): void
    {
        $extra = [];
        for ($id = 1; $id <= 18; $id++) {
            $extra[$id] = 10.0 * $id;
        }
        $extra[50] = 0.0;
        $answer = $this->controller(self::shoes(), $extra)->curves([]);
        $ids = explode(',', $this->calls[1][1]['ppc_account_id']);
        self::assertCount(BudgetCurvesController::MAX_GROUPS, $ids);
        self::assertNotContains('50', $ids, 'a source with no cost has nothing to plan');
        self::assertNotContains('1', $ids);
        self::assertNotContains('2', $ids);
        self::assertSame(['groups' => 2, 'spend' => 30.0, 'more' => false], $answer['left_out']);
        // The sources the breakdown named with no days in the series are planned as paused.
        $row = array_column($answer['data'], null, 'name')['Source 3'];
        self::assertSame('paused', $row['state']);
        self::assertSame('no_recent_spend', $row['note']);
    }

    public function testMoreSourcesThanOnePageReadSaysTheCountIsALowerBound(): void
    {
        // 1,100 more sources than the breakdown's 500 a page: only the first page is read.
        $extra = [];
        for ($id = 1; $id <= 1100; $id++) {
            $extra[1000 + $id] = 1.0;
        }
        $answer = $this->controller(self::shoes(), $extra)->curves([]);
        // The four shoes sources and 16 of the extras are planned; 480 more were read, and more remain.
        self::assertSame(['groups' => 480, 'spend' => 480.0, 'more' => true], $answer['left_out']);
    }

    public function testASourceWithNothingBackGivesBudgetAndTakesNone(): void
    {
        $groups = (new BudgetDays(6))->make(
            [
                ...self::SHOES,
                ['name' => 'Nothing back', 'spend' => 100.0, 'sales' => 0.0, 'bend' => 0.5, 'value' => 0.0],
            ],
            42,
            self::yesterday() - 41
        );
        $answer = $this->controller($groups)->curves([]);
        $row = array_column($answer['data'], null, 'name')['Nothing back'];
        self::assertSame('no_outcome', $row['state']);
        self::assertLessThan($row['today'], $row['new'], 'it gives up one step of its budget');
        self::assertLessThanOrEqual($row['new'], $row['best_split']);
        self::assertContains('Nothing back', $answer['move_from']);
        self::assertNotContains('Nothing back', $answer['move_to']);
    }

    public function testARequestedFilterForTheDimensionIsReplacedByThePicks(): void
    {
        $this->controller(self::shoes())->curves(['ppc_account_id' => '100,101,102,103,7,8']);
        $asked = $this->calls[0][1]['ppc_account_id'];
        self::assertSame('100,101,102,103,7,8', $asked, 'the breakdown reads the request\'s sources');
        $read = $this->calls[1][1]['ppc_account_id'];
        self::assertSame('100,103,101,102', $read, 'the series reads the ones picked from it');
    }

    public function testWithNoRevenueTheGoalIsConversions(): void
    {
        $groups = (new BudgetDays(3))->make([
            ['name' => 'Demo - IT directors', 'spend' => 300.0, 'sales' => 2.6, 'bend' => 0.55, 'value' => 0.0],
            ['name' => 'Demo - Ops managers', 'spend' => 220.0, 'sales' => 3.1, 'bend' => 0.75, 'value' => 0.0],
        ], 42, self::yesterday() - 41);
        $answer = $this->controller($groups)->curves(['group_by' => 'campaign']);
        self::assertSame('conversions', $answer['goal']);
        self::assertSame('revenue', $answer['goal_asked']);
        self::assertSame('campaign', $this->calls[0][1]['breakdown']);
        self::assertArrayHasKey('aff_campaign_id', $this->calls[1][1]);
    }

    /** Revenue in another currency makes a return unknown; a sale in one refunded in full does not. */
    public function testOnlyRevenueInAnotherCurrencySwitchesTheGoal(): void
    {
        foreach (['0' => 'revenue', '8' => 'conversions'] as $amount => $goal) {
            $groups = self::shoes();
            $groups[0]['days'][3]['others'] = [['currency' => 'GBP', 'conversions' => 1, 'amount' => (float) $amount]];
            $answer = $this->controller($groups)->curves([]);
            self::assertSame(['revenue', $goal], [$answer['goal_asked'], $answer['goal']], "GBP $amount");
        }
    }

    public function testATruncatedSeriesIsRefusedNotPlanned(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->controller(self::shoes(), [], true)->curves([]);
    }

    public function testNoSpendIsSaidAsSuch(): void
    {
        $answer = $this->controller([])->curves([]);
        self::assertSame('no_spend', $answer['verdict']);
        self::assertSame([], $answer['data']);
        self::assertCount(1, $this->calls, 'no series to ask for');
        json_encode($answer, JSON_THROW_ON_ERROR);
    }

    public function testAWindowEndingTodayEndsYesterday(): void
    {
        $answer = $this->controller(self::shoes())->curves(['time_from' => '2025-11-15', 'time_to' => '2025-12-20']);
        self::assertSame(
            ['from' => '2025-11-15', 'to' => '2025-12-14', 'days' => 30, 'recent_days' => 7],
            $answer['window']
        );
        self::assertSame('2025-12-14', $this->calls[0][1]['time_to']);
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function refusals(): iterable
    {
        yield 'unknown parameter' => [['days' => '30'], 'days'];
        yield 'group not offered' => [['group_by' => 'keyword'], 'group_by'];
        yield 'goal not offered' => [['goal' => 'profit'], 'goal'];
        yield 'step with junk' => [['step' => '0.2abc'], 'step'];
        yield 'step as exponent' => [['step' => '2e-1'], 'step'];
        yield 'step too big' => [['step' => '1.5'], 'step'];
        yield 'step too small' => [['step' => '0.01'], 'step'];
        yield 'negative budget' => [['budget' => '-5'], 'budget'];
        yield 'budget with comma' => [['budget' => '1,000'], 'budget'];
        yield 'zero budget' => [['budget' => '0'], 'budget'];
        yield 'too short' => [['time_from' => '2025-12-08', 'time_to' => '2025-12-14'], 'time_from'];
        yield 'too long' => [['time_from' => '2025-06-01', 'time_to' => '2025-12-14'], 'time_from'];
        yield 'only today' => [['time_from' => '2025-12-15'], 'time_from'];
        yield 'end with no start' => [['time_to' => '2025-12-01'], 'time_to'];
    }

    /**
     * @dataProvider refusals
     * @param array<string, string> $params
     */
    public function testMalformedRequestsAreRefusedByName(array $params, string $field): void
    {
        try {
            $this->controller(self::shoes())->curves($params);
            self::fail('accepted ' . json_encode($params));
        } catch (ValidationException $e) {
            self::assertArrayHasKey($field, $e->getFieldErrors(), $e->getMessage());
        }
        self::assertSame([], $this->calls, 'refused before any report was read');
    }

    public function testAStepAndBudgetReachThePlanner(): void
    {
        $answer = $this->controller(self::shoes())->curves(['step' => '0.5', 'budget' => '2000']);
        self::assertSame(0.5, $answer['step']);
        self::assertSame(2000.0, $answer['budget']);
        $options = ['step' => 0.5, 'budget' => 2000.0, 'weekdays' => true];
        $plan = BudgetPlanner::plan(self::byCost(self::shoes()), self::yesterday(), true, $options);
        self::assertEqualsWithDelta($plan['gain'], $answer['gain'], 1e-9);
    }

    private const EVEN = [
        ['name' => 'A', 'spend' => 100.0, 'sales' => 2.0, 'bend' => 0.6, 'value' => 69.0],
        ['name' => 'B', 'spend' => 95.0, 'sales' => 2.0, 'bend' => 0.6, 'value' => 52.5],
    ];

    private const APART = [
        ['name' => 'A', 'spend' => 70.0, 'sales' => 3.0, 'bend' => 0.8, 'value' => 60.0],
        ['name' => 'B', 'spend' => 70.0, 'sales' => 3.0, 'bend' => 0.3, 'value' => 40.0],
    ];

    public function testUnderKeepNoRowSuggestsAMove(): void
    {
        $groups = (new BudgetDays(1))->make(self::EVEN, 42, self::yesterday() - 41);
        $plan = BudgetPlanner::plan(self::byCost($groups), self::yesterday(), true, []);
        $moving = array_filter($plan['camps'], static fn (array $c): bool => abs($c['next'] - $c['base']) > 1);
        self::assertNotEmpty($moving, 'the planner moves money here, which the answer must not pass on under keep');

        $answer = $this->controller($groups)->curves([]);
        self::assertSame('keep', $answer['verdict']);
        self::assertSame(0.0, $answer['moved']);
        self::assertSame([], $answer['move_from']);
        foreach ($answer['data'] as $row) {
            self::assertSame($row['today'], $row['new'], $row['name']);
            self::assertEqualsWithDelta(0.0, $row['change'], 1e-12, $row['name']);
        }
    }

    public function testABudgetIsMeasuredFromWhatEachSourceSpendsNow(): void
    {
        $groups = (new BudgetDays(4))->make(self::APART, 42, self::yesterday() - 41);
        $now = BudgetPlanner::plan(self::byCost($groups), self::yesterday(), true, []);
        $budget = round($now['curTotal'] * 2, 2);
        $answer = $this->controller($groups)->curves(['budget' => (string) $budget]);
        self::assertSame('move', $answer['verdict']);
        self::assertSame($budget, $answer['budget_asked']);
        $cur = [];
        foreach ($now['camps'] as $c) {
            $cur[$c['name']] = $c['cur'];
        }
        foreach ($answer['data'] as $row) {
            self::assertEqualsWithDelta($cur[$row['name']], $row['today'], 1e-9, $row['name']);
            self::assertEqualsWithDelta($row['today'] * $budget / $now['curTotal'], $row['at_budget'], 1e-6);
            self::assertEqualsWithDelta($row['new'] / $row['today'] - 1, $row['change'], 1e-12);
        }
    }

    /**
     * The curve is a guess past the spend a source's days have shown, so no
     * step (the first included) goes further than the best split may:
     * within half its lowest and 1.5 times its highest day, or today's share
     * where that is already outside.
     */
    public function testNoStepGoesPastTheSpendASourceHasShown(): void
    {
        foreach ([1, 2, 3, 4, 5] as $seed) {
            $groups = self::byCost((new BudgetDays($seed))->make(self::APART, 42, self::yesterday() - 41));
            $total = BudgetPlanner::plan($groups, self::yesterday(), true, [])['curTotal'];
            foreach ([null, 0.5, 1.5, 2.0, 1e6] as $times) {
                foreach ([0.2, 0.5, 1.0] as $step) {
                    $options = ['step' => $step] + ($times === null ? [] : ['budget' => $total * $times]);
                    $plan = BudgetPlanner::plan($groups, self::yesterday(), true, $options);
                    foreach ($plan['camps'] as $c) {
                        if ($c['state'] !== BudgetPlanner::STATE_FIT) {
                            continue;
                        }
                        $at = "seed $seed, budget x" . ($times ?? 1) . ", step $step, {$c['name']}";
                        $high = max($c['base'], min($c['base'] * 3, $c['fit']['sMax'] * 1.5));
                        $low = min($c['base'], max($c['base'] * 0.2, $c['fit']['sMin'] * 0.5));
                        self::assertLessThanOrEqual($high * (1 + 1e-9), $c['next'], $at);
                        self::assertGreaterThanOrEqual($low * (1 - 1e-9), $c['next'], $at);
                        if ($c['next'] > $c['fit']['sMax'] * 1.15 || $c['base'] > $c['fit']['sMax'] * 1.15) {
                            self::assertTrue($c['outside'], "$at: says it is outside the spend seen");
                        }
                    }
                }
            }
        }
    }

    /** Revenue in cents or in thousands is the same plan: money has no Poisson floor. */
    public function testThePlanDoesNotDependOnTheUnitOfMoney(): void
    {
        foreach ([1, 2, 3] as $seed) {
            $plans = [];
            foreach ([0.04, 40.0] as $value) {
                $sources = [];
                foreach (self::APART as $src) {
                    $sources[] = ['value' => $value, 'sales' => 3.0] + $src;
                }
                $groups = (new BudgetDays($seed))->make($sources, 42, self::yesterday() - 41);
                $plans[] = BudgetPlanner::plan(self::byCost($groups), self::yesterday(), true, []);
            }
            [$cents, $whole] = $plans;
            self::assertEqualsWithDelta($whole['pBetter'], $cents['pBetter'], 0.03, "seed $seed");
            self::assertEqualsWithDelta($whole['gain'] / 1000, $cents['gain'], abs($whole['gain'] / 1000) * 0.1 + 1e-4);
            self::assertEqualsWithDelta(
                $whole['gainLo'] / 1000,
                $cents['gainLo'],
                abs($whole['gainLo'] / 1000) * 0.1 + 1e-4
            );
            self::assertEqualsWithDelta(
                $whole['gainHi'] / 1000,
                $cents['gainHi'],
                abs($whole['gainHi'] / 1000) * 0.1 + 1e-4
            );
        }
    }

    /**
     * Steady budgets: each day within a percent of the source's usual spend,
     * and sales that wobble on their own, so its own days cannot show a bend.
     *
     * @return list<array{name: string, days: list<array{d: int, spend: float, conv: float, rev: float}>}>
     */
    private static function steady(): array
    {
        $groups = [];
        foreach ([['Steady brand', 450.0, 30.0], ['Steady search', 380.0, 12.0]] as $i => [$name, $spend, $sales]) {
            $days = [];
            for ($j = 0; $j < 42; $j++) {
                $s = round($spend * (1 + 0.01 * sin($j * 1.3 + $i)), 2);
                $conv = (float) max(0, round($sales + 3 * sin($j * 1.7)));
                $days[] = ['d' => self::yesterday() - 41 + $j, 'spend' => $s, 'conv' => $conv, 'rev' => $conv * 95.0];
            }
            $groups[] = ['name' => $name, 'days' => $days];
        }

        return $groups;
    }

    /** Where the next dollar is above the break-even, today is below the break-even spend, and the action agrees with how sure that is. */
    public function testEachSourceIsHeldToTheBreakEven(): void
    {
        foreach ([[[], 1.0], [['break_even' => '2.5'], 2.5], [['break_even' => '0.4'], 0.4]] as [$params, $threshold]) {
            $answer = $this->controller(self::shoes())->curves($params);
            $days = array_column(self::shoes(), 'days', 'name');
            self::assertSame(
                ['basis' => 'return', 'value' => $threshold, 'source' => $params === [] ? 'default' : 'asked'],
                $answer['break_even']
            );
            foreach ($answer['data'] as $row) {
                $at = "{$row['name']} at $threshold";
                if ($row['state'] !== 'fit' || $row['note'] === 'spend_barely_moved') {
                    continue;
                }
                self::assertNotNull($row['break_even_spend'], $at);
                self::assertSame($row['marginal'] >= $threshold, $row['today'] <= $row['break_even_spend'], $at);
                self::assertNotNull($row['chance_pays'], $at);
                self::assertSame(
                    BreakEven::call($days[$row['name']], 'rev', $row['today'], $threshold, true)['action'],
                    $row['action'],
                    $at
                );
                self::assertEqualsWithDelta(
                    BreakEven::target($row['action'], $row['today'], $row['break_even_spend']),
                    $row['action_to'],
                    1e-9,
                    $at
                );
                $lessThanAverage = $row['marginal'] - $row['average'];
                self::assertLessThan(0, $lessThanAverage, "$at: the next dollar brings less than the average one");
            }
        }
    }

    public function testAHigherBreakEvenNeverRaisesASourceItCutsAtALowerOne(): void
    {
        $rank = [BreakEven::CUT => 0, BreakEven::HOLD => 1, BreakEven::SCALE => 2];
        $low = array_column($this->controller(self::shoes())->curves(['break_even' => '0.8'])['data'], null, 'name');
        $high = array_column($this->controller(self::shoes())->curves(['break_even' => '3'])['data'], null, 'name');
        foreach ($high as $name => $row) {
            if ($row['action'] === null) {
                continue;
            }
            self::assertLessThanOrEqual($rank[$low[$name]['action']], $rank[$row['action']], $name);
            self::assertLessThan($low[$name]['break_even_spend'], $row['break_even_spend'], $name);
        }
    }

    public function testWhenNoSourcePaysForItselfTheAdviceIsToSpendLess(): void
    {
        $answer = $this->controller(self::shoes())->curves(['break_even' => '1000']);
        self::assertSame('spend_less', $answer['advice']);
        foreach ($answer['data'] as $row) {
            if ($row['today'] > 0) {
                self::assertSame(BreakEven::CUT, $row['action'], $row['name']);
                self::assertEqualsWithDelta($row['today'] * 0.5, $row['action_to'], 1e-9, 'one step cuts at most half');
            }
        }
    }

    public function testConversionsHaveNoBreakEvenUntilOneIsGiven(): void
    {
        $answer = $this->controller(self::shoes())->curves(['goal' => 'conversions']);
        $none = ['basis' => 'cost_per_conversion', 'value' => null, 'source' => 'none'];
        self::assertSame($none, $answer['break_even']);
        foreach ($answer['data'] as $row) {
            self::assertNull($row['action'], $row['name']);
            self::assertNull($row['break_even_spend'], $row['name']);
        }
        self::assertContains($answer['advice'], ['move', 'needs_max_cpa'], 'never a cut it cannot know');

        $limited = $this->controller(self::shoes())->curves(['goal' => 'conversions', 'max_cpa' => '40']);
        $asked = ['basis' => 'cost_per_conversion', 'value' => 40.0, 'source' => 'asked'];
        self::assertSame($asked, $limited['break_even']);
        foreach ($limited['data'] as $row) {
            if ($row['state'] === 'fit' && $row['note'] !== 'spend_barely_moved') {
                self::assertSame($row['marginal'] >= 1 / 40, $row['today'] <= $row['break_even_spend'], $row['name']);
            }
        }
    }

    public function testWithoutAMoveOrABreakEvenTheAdviceAsksForTheMostAConversionMayCost(): void
    {
        $groups = (new BudgetDays(1))->make(self::EVEN, 42, self::yesterday() - 41);
        $answer = $this->controller($groups)->curves(['goal' => 'conversions']);
        self::assertSame('keep', $answer['verdict']);
        self::assertSame('needs_max_cpa', $answer['advice']);
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function breakEvenRefusals(): iterable
    {
        yield 'break_even with conversions' => [['goal' => 'conversions', 'break_even' => '2'], 'break_even'];
        yield 'max_cpa with the default goal' => [['max_cpa' => '40'], 'max_cpa'];
        yield 'max_cpa with revenue' => [['goal' => 'revenue', 'max_cpa' => '40'], 'max_cpa'];
        yield 'break_even with a unit' => [['break_even' => '2x'], 'break_even'];
        yield 'break_even zero' => [['break_even' => '0'], 'break_even'];
        yield 'break_even past 1000' => [['break_even' => '1000.5'], 'break_even'];
        yield 'max_cpa with a sign' => [['goal' => 'conversions', 'max_cpa' => '$40'], 'max_cpa'];
        yield 'max_cpa negative' => [['goal' => 'conversions', 'max_cpa' => '-40'], 'max_cpa'];
    }

    /**
     * @dataProvider breakEvenRefusals
     * @param array<string, string> $params
     */
    public function testABreakEvenForTheOtherGoalOrUnreadableIsRefusedByName(array $params, string $field): void
    {
        $this->testMalformedRequestsAreRefusedByName($params, $field);
    }

    public function testANewAccountSaysHowManyMoreDaysItNeeds(): void
    {
        $sources = [];
        foreach (self::SHOES as $i => $src) {
            $sources[] = ['from' => 42 - 4 - $i % 2] + $src;
        }
        $groups = (new BudgetDays(6))->make($sources, 42, self::yesterday() - 41);
        $answer = $this->controller($groups)->curves([]);
        self::assertSame('wait', $answer['advice']);
        self::assertSame(2, $answer['ready_in_days'], 'the nearest source: 5 days of spend, 2 to go');
        foreach ($answer['data'] as $row) {
            self::assertSame('few_spend_days', $row['note']);
            self::assertSame(7 - $row['spend_days'], $row['ready_in_days'], $row['name']);
            self::assertNull($row['action'], 'nothing to judge it by');
        }
    }

    public function testSteadyBudgetsAskForAChangeInSpend(): void
    {
        $answer = $this->controller(self::steady())->curves([]);
        self::assertSame('vary_spend', $answer['advice'], json_encode(array_column($answer['data'], 'note', 'name')));
        self::assertSame('Steady brand', $answer['vary_spend_of'], 'the costliest one');
        foreach ($answer['data'] as $row) {
            self::assertSame('spend_barely_moved', $row['note']);
            self::assertNull($row['break_even_spend'], 'no break-even off a curve its days cannot show');
            self::assertNull($row['action'], 'its average is above break-even, so it waits for a change');
        }
        $cut = $this->controller(self::steady())->curves(['break_even' => '1000']);
        self::assertSame('spend_less', $cut['advice'], 'an average below break-even is cut even without a curve');
    }

    public function testOneSourceStillGetsABreakEvenAndAnAction(): void
    {
        $groups = (new BudgetDays(6))->make([self::SHOES[0]], 42, self::yesterday() - 41);
        $answer = $this->controller($groups)->curves([]);
        self::assertSame('not_enough', $answer['verdict'], 'nothing to move between');
        $row = $answer['data'][0];
        self::assertNotNull($row['break_even_spend']);
        self::assertNotNull($row['action']);
        self::assertNotSame('not_enough', $answer['advice']);
    }

    /**
     * Constant returns, $1.20 back per dollar and about one sale a day: its
     * curve takes its bend mostly from the prior, whose chance alone would
     * cut it; its own days do not show the falloff, so it holds.
     */
    public function testASourceThatPaysOnAverageIsNotCutOnThePriorsBendAlone(): void
    {
        $flat = ['name' => 'Flat', 'spend' => 100.0, 'sales' => 1.2, 'bend' => 1.0, 'value' => 100.0];
        $row = $this->controller((new BudgetDays(5))->make([$flat], 42, self::yesterday() - 41))->curves([])['data'][0];
        self::assertSame('few_sales', $row['note']);
        self::assertGreaterThan(1.0, $row['average']);
        self::assertLessThanOrEqual(BreakEven::CUT_CHANCE, $row['chance_pays']);
        self::assertSame(BreakEven::HOLD, $row['action']);
        self::assertEqualsWithDelta($row['today'], $row['action_to'], 1e-9);

        $high = $this->controller((new BudgetDays(5))->make([$flat], 42, self::yesterday() - 41))
            ->curves(['break_even' => '1.5'])['data'][0];
        self::assertSame(BreakEven::CUT, $high['action'], 'below a break-even its average misses, it is cut');
    }

    public function testNoSpendKeepsTheGoalAsked(): void
    {
        $answer = $this->controller([])->curves([]);
        self::assertSame('no_spend', $answer['advice']);
        self::assertSame('revenue', $answer['goal']);
    }

    /** A move is never the advice when it gives budget to a source the break-even cuts, or takes it from one it raises. */
    public function testAMoveNeverFeedsASourceTheBreakEvenCuts(): void
    {
        $seen = [];
        foreach ([1, 2, 3, 4, 5, 6] as $seed) {
            foreach ([self::SHOES, self::APART] as $set) {
                $groups = (new BudgetDays($seed))->make($set, 42, self::yesterday() - 41);
                foreach (['0.5', '1', '2', '4'] as $even) {
                    $answer = $this->controller($groups)->curves(['break_even' => $even]);
                    $seen[$answer['verdict'] . '/' . $answer['advice']] = true;
                    if ($answer['advice'] !== 'move') {
                        continue;
                    }
                    foreach ($answer['data'] as $row) {
                        $at = "seed $seed, break-even $even, {$row['name']}";
                        $feedsCut = $row['action'] === BreakEven::CUT && $row['new'] > $row['today'] * 1.005;
                        $starvesRaise = $row['action'] === BreakEven::SCALE && $row['new'] < $row['today'] * 0.995;
                        self::assertFalse($feedsCut, $at);
                        self::assertFalse($starvesRaise, $at);
                    }
                }
            }
        }
        $cases = implode(', ', array_keys($seen));
        self::assertArrayHasKey('move/adjust', $seen, 'a move the actions disagree with is among the cases: ' . $cases);
        self::assertArrayHasKey('move/move', $seen);
    }

    /** @return list<array<string, mixed>> */
    private static function rows(array ...$rows): array
    {
        $out = [];
        foreach ($rows as $i => $r) {
            $out[] = $r + ['name' => "S$i", 'state' => 'fit', 'note' => null, 'today' => 100.0, 'new' => 100.0,
                'action' => null, 'chance_pays' => null, 'ready_in_days' => null];
        }

        return $out;
    }

    private static function advice(string $verdict, array $rows, bool $judged = true): array
    {
        $advice = new \ReflectionMethod(BudgetCurvesController::class, 'advice');

        return $advice->invoke(null, $verdict, $rows, $judged);
    }

    /**
     * @return array<string, array{
     *     0: array{0: string, 1: ?int, 2: ?string}, 1: string, 2: list<array<string, mixed>>, 3?: bool
     * }>
     */
    public static function adviceCases(): array
    {
        $cut = ['action' => 'cut'];
        $hold = ['action' => 'hold'];
        $flat = ['note' => 'spend_barely_moved'];

        return [
            'no spend first' => [['no_spend', null, null], 'no_spend', [$cut]],
            'every spending source cut' => [['spend_less', null, null], 'move', [$cut, $cut, ['today' => 0.0]]],
            'a move the actions agree with' => [
                ['move', null, null], 'move',
                [['action' => 'cut', 'new' => 80.0], ['action' => 'scale', 'new' => 120.0]],
            ],
            'a move among holds' => [
                ['move', null, null], 'move',
                [['action' => 'hold', 'new' => 80.0], ['action' => 'hold', 'new' => 120.0]],
            ],
            'a move feeding a cut' => [
                ['adjust', null, null], 'move',
                [['action' => 'hold', 'new' => 80.0], ['action' => 'cut', 'new' => 120.0]],
            ],
            'a move starving a raise' => [
                ['adjust', null, null], 'move',
                [['action' => 'scale', 'new' => 80.0], ['action' => 'hold', 'new' => 120.0]],
            ],
            'a raise with nothing to move' => [['adjust', null, null], 'keep', [$hold, ['action' => 'scale']]],
            'the costliest flat source' => [
                ['vary_spend', null, 'S1'], 'keep',
                [$hold, $flat + ['today' => 300.0], $flat + ['today' => 200.0]],
            ],
            'the costliest hold that leans to a cut' => [
                ['vary_spend', null, 'S2'], 'keep',
                [$hold + ['chance_pays' => 0.5, 'today' => 900.0], $hold + ['chance_pays' => 0.2, 'today' => 100.0],
                    $hold + ['chance_pays' => 0.05, 'today' => 400.0]],
            ],
            'curves but no limit' => [['needs_max_cpa', null, null], 'keep', [[], []], false],
            'the nearest wait' => [
                ['wait', 2, null], 'not_enough',
                [['state' => 'held', 'ready_in_days' => 5], ['state' => 'held', 'ready_in_days' => 2]], false,
            ],
            'nothing to wait for' => [['not_enough', null, null], 'not_enough', [['state' => 'held']]],
            'all holds' => [['keep', null, null], 'keep', [$hold, $hold]],
        ];
    }

    /**
     * @dataProvider adviceCases
     * @param array{0: string, 1: ?int, 2: ?string} $expected
     * @param list<array<string, mixed>> $rows
     */
    public function testTheAdviceIsTheOneThingToDoFirst(
        array $expected,
        string $verdict,
        array $rows,
        bool $judged = true
    ): void {
        self::assertSame($expected, self::advice($verdict, self::rows(...$rows), $judged));
    }
}
