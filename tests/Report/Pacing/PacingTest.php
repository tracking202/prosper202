<?php

declare(strict_types=1);

namespace Tests\Report\Pacing;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\Pacing\PaceEngine;
use Prosper202\Report\Pacing\Pacing;

/**
 * The pacing answer the page, the API and the CLI share: the month is the
 * account's current one with today as a day left, and the recommendation is
 * Pacing picks (the budget's pace, or the target's daily spend
 * where the target binds).
 */
final class PacingTest extends TestCase
{
    /**
     * Days from $first through the day before $today, every one with a row:
     * spend around $cost, and sales that grow with spend to the power $b.
     *
     * @return list<array{date: string, cost: float, conversions: float, revenue: float}>
     */
    private static function days(
        string $first,
        string $today,
        float $cost,
        float $cpa,
        float $aov = 0.0,
        float $b = 1.0,
        float $spread = 0.15
    ): array {
        $out = [];
        $n = 0;
        for ($d = PaceEngine::dayOf($first); $d < PaceEngine::dayOf($today); $d++) {
            $spend = $cost * (1 + $spread * sin($n++));
            $conv = round($cost / $cpa * ($spend / $cost) ** $b);
            $out[] = [
                'date' => PaceEngine::dateOf($d),
                'cost' => round($spend, 2),
                'conversions' => $conv,
                'revenue' => $conv * $aov,
            ];
        }

        return $out;
    }

    public function testWithNoDaysThereIsNothingToForecast(): void
    {
        $a = Pacing::answer([], '2026-12-02', ['budget' => 3000.0]);
        self::assertFalse($a['tracked']);
        self::assertSame('2026-12', $a['month']['month']);
        self::assertSame(1, $a['month']['days_done']);
        self::assertSame(30, $a['month']['days_left']);
        self::assertSame('2026-12-01', $a['month']['through']);
        self::assertSame(3000.0, $a['budget']);
        self::assertArrayNotHasKey('forecast', $a);
        self::assertStringContainsString('No clicks in the last 63 days', $a['notes'][0]);
    }

    public function testOnTheFirstTheWholeMonthIsLeft(): void
    {
        $a = Pacing::answer(self::days('2026-10-20', '2026-12-01', 100.0, 25.0), '2026-12-01', ['budget' => 3100.0]);
        self::assertTrue($a['tracked']);
        self::assertSame([
            'month' => '2026-12', 'start' => '2026-12-01', 'end' => '2026-12-31',
            'days' => 31, 'days_done' => 0, 'days_left' => 31, 'through' => null,
        ], $a['month']);
        self::assertSame(0.0, $a['so_far']['spend']);
        self::assertNull($a['so_far']['cpa']);
        self::assertSame([], $a['days']);
        self::assertCount(31, $a['path']);
        self::assertSame('2026-12-31', $a['path'][30]['date']);
        self::assertEqualsWithDelta(100.0, $a['plan']['daily_budget'], 1e-9);
        self::assertCount(31, $a['plan']['schedule']);
        self::assertSame('2026-12-01', $a['plan']['schedule'][0]['date']);
        self::assertSame('tue', $a['plan']['schedule'][0]['weekday']);
    }

    public function testMidMonthTodayIsADayLeft(): void
    {
        $a = Pacing::answer(self::days('2026-10-20', '2026-12-10', 100.0, 25.0), '2026-12-10', []);
        self::assertSame(9, $a['month']['days_done']);
        self::assertSame(22, $a['month']['days_left']);
        self::assertSame('2026-12-09', $a['month']['through']);
        self::assertCount(9, $a['days']);
        self::assertSame('2026-12-01', $a['days'][0]['date']);
        self::assertSame('2026-12-10', $a['path'][0]['date']);
        $spent = array_sum(array_column($a['days'], 'spend'));
        self::assertEqualsWithDelta($spent, $a['so_far']['spend'], 1e-6);
        self::assertNull($a['verdict'], 'no budget, no verdict');
        self::assertNull($a['plan']);
        self::assertNull($a['forecast']['chance_over_budget']);
        self::assertSame(['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'], array_keys($a['weekday_pattern']));
    }

    public function testTheScheduleSpendsWhatIsLeft(): void
    {
        $days = self::days('2026-10-20', '2026-12-10', 100.0, 25.0);
        $a = Pacing::answer($days, '2026-12-10', ['budget' => 4000.0, 'platform' => 'google']);
        $plan = $a['plan'];
        self::assertSame('budget', $plan['set_by']);
        self::assertEqualsWithDelta(4000.0 - $a['so_far']['spend'], $plan['remaining'], 1e-6);
        self::assertEqualsWithDelta($plan['remaining'] / 22, $plan['daily_budget'], 1e-9);
        $last = $plan['schedule'][21]['month_so_far'];
        self::assertEqualsWithDelta(4000.0, $last, 1e-6, 'the last day lands on the budget');
        self::assertEqualsWithDelta(2 * $plan['daily_budget'], $plan['day_cap'], 1e-9);
        self::assertEqualsWithDelta(4000.0, $plan['month_cap'], 1e-6);
        self::assertContains('platform_caps_month', $plan['flags']);
    }

    public function testTheTargetSetsTheDailyBudgetWhereItBindsFirst(): void
    {
        // Sales cost $25 each at $1,000 a day and more each as spend rises
        // (b = 0.6): the budget's pace, about double, would take the month
        // past a $27 target first.
        $days = self::days('2026-10-20', '2026-12-10', 1000.0, 25.0, 0.0, 0.6, 0.4);
        $a = Pacing::answer($days, '2026-12-10', ['budget' => 60000.0, 'target_cpa' => 27.0, 'platform' => 'meta']);
        self::assertTrue($a['elasticity']['from_data']);
        self::assertLessThan(0.8, $a['elasticity']['b']);
        $plan = $a['plan'];
        self::assertSame('binds', $a['target']['state']);
        self::assertSame('target', $plan['set_by']);
        self::assertEqualsWithDelta($a['target']['daily_spend'], $plan['daily_budget'], 1e-9);
        self::assertLessThan($plan['even_pace'] - 0.5, $plan['daily_budget']);
        self::assertGreaterThan(27.0, $a['target']['month_cpa_at_budget']);
        self::assertLessThanOrEqual(27.0, $a['target']['month_cpa_at_daily_spend']);
        $last = $plan['schedule'][21]['month_so_far'];
        $expected = $a['so_far']['spend'] + 22 * $plan['daily_budget'];
        self::assertEqualsWithDelta($expected, $last, 1e-6, 'the schedule follows the daily budget set');
        self::assertContains('day_can_run_over', $plan['flags']);
        self::assertEqualsWithDelta(1.25 * $plan['daily_budget'], $plan['day_cap'], 1e-9);
        self::assertNull($plan['month_cap']);
    }

    /**
     * The solver stops at three times the recent pace, and that ceiling is
     * not a target that binds: a generous target leaves the budget's pace to
     * set the daily budget, and says it is not what limits spend.
     */
    public function testAGenerousTargetDoesNotSetTheDailyBudget(): void
    {
        $days = self::days('2026-10-14', '2026-12-16', 100.0, 25.0);
        $a = Pacing::answer($days, '2026-12-16', ['budget' => 20000.0, 'target_cpa' => 100.0]);
        self::assertSame('budget', $a['plan']['set_by']);
        self::assertEqualsWithDelta($a['plan']['even_pace'], $a['plan']['daily_budget'], 1e-9);
        self::assertContains($a['target']['state'], ['on_target', 'not_limiting']);
        self::assertLessThanOrEqual(100.0, $a['target']['month_cpa_at_budget']);
    }

    /**
     * After a costly start more spend lowers the month's cost per sale, so the
     * spends that meet the target can all lie above the budget's pace: the
     * target is then out of reach within the budget, never "on target".
     */
    public function testOnTargetMeansTheBudgetsPaceMeetsIt(): void
    {
        $days = [];
        $n = 0;
        for ($d = PaceEngine::dayOf('2026-10-01'); $d < PaceEngine::dayOf('2026-12-20'); $d++, $n++) {
            $date = PaceEngine::dateOf($d);
            $days[] = ['date' => $date, 'cost' => 100.0, 'conversions' => $date < '2026-12-01' ? 4.0 : ($n % 3 === 0 ? 1.0 : 0.0), 'revenue' => 0.0];
        }
        $a = Pacing::answer($days, '2026-12-20', ['budget' => 2900.0, 'target_cpa' => 130.0]);
        self::assertGreaterThan(130.0, $a['target']['month_cpa_at_budget']);
        self::assertSame('out_of_reach', $a['target']['state']);
        self::assertSame('budget', $a['plan']['set_by']);
        self::assertEqualsWithDelta($a['target']['month_cpa_at_budget'], $a['target']['best_month_cpa'], 1e-9);
    }

    /**
     * With no sale yet this month the month's cost per sale falls as spend
     * rises, so 30% of the pace is the worst spend, not the best: the lowest
     * the month can land is the minimum over every spend tried.
     */
    public function testBestMonthCpaIsTheLowestTheMonthCanLand(): void
    {
        $days = [];
        for ($d = PaceEngine::dayOf('2026-10-01'); $d < PaceEngine::dayOf('2026-12-20'); $d++) {
            $date = PaceEngine::dateOf($d);
            $days[] = ['date' => $date, 'cost' => 100.0, 'conversions' => $date < '2026-12-01' ? 1.0 : 0.0, 'revenue' => 0.0];
        }
        $a = Pacing::answer($days, '2026-12-20', ['target_cpa' => 5.0]);
        self::assertNull($a['so_far']['cpa']);
        self::assertSame('out_of_reach', $a['target']['state']);
        self::assertLessThanOrEqual($a['target']['month_cpa_at_last_7_days'], $a['target']['best_month_cpa']);
        self::assertGreaterThan($a['pace']['last_7_days'], $a['target']['best_daily_spend']);
    }

    /**
     * Where the budget's pace is past three times the recent pace, the target
     * is looked for up to the budget's pace: a target that binds between the
     * two holds the day to the spend that lands on it, not to the old ceiling.
     */
    public function testATargetBindingAboveThreeTimesThePaceIsFound(): void
    {
        $days = self::days('2026-10-01', '2026-12-05', 100.0, 25.0);
        $a = Pacing::answer($days, '2026-12-05', ['budget' => 15000.0, 'target_cpa' => 25.8]);
        self::assertSame('binds', $a['target']['state']);
        self::assertSame('target', $a['plan']['set_by']);
        self::assertGreaterThan(3 * $a['pace']['last_7_days'], $a['plan']['daily_budget']);
        self::assertLessThan($a['plan']['even_pace'], $a['plan']['daily_budget']);
        self::assertEqualsWithDelta(25.8, $a['target']['month_cpa_at_daily_spend'], 0.05);
    }

    public function testASpentBudgetPlansNothing(): void
    {
        $days = self::days('2026-10-20', '2026-12-10', 100.0, 25.0);
        $a = Pacing::answer($days, '2026-12-10', ['budget' => 500.0, 'target_cpa' => 30.0]);
        self::assertSame('over', $a['verdict']);
        self::assertSame(1.0, $a['forecast']['chance_over_budget']);
        self::assertSame('budget_spent', $a['plan']['set_by']);
        self::assertSame(0.0, $a['plan']['daily_budget']);
        self::assertSame(['budget_spent'], $a['plan']['flags']);
        self::assertSame([], $a['plan']['schedule']);
        self::assertNull($a['plan']['day_cap']);
    }

    public function testASpentBudgetLeavesTheTargetNothingToLimit(): void
    {
        $days = self::days('2026-10-20', '2026-12-10', 100.0, 25.0);
        foreach ([24.5, 30.0] as $cpa) {
            $a = Pacing::answer($days, '2026-12-10', ['budget' => 500.0, 'target_cpa' => $cpa]);
            self::assertLessThan(0.0, $a['plan']['even_pace']);
            self::assertSame('budget_spent', $a['target']['state'], "target {$cpa}");
        }
    }

    public function testNoConversionsMeansNothingToJudgeTheTargetBy(): void
    {
        $days = array_map(
            static fn (array $d): array => ['conversions' => 0.0] + $d,
            self::days('2026-10-20', '2026-12-10', 100.0, 25.0)
        );
        $a = Pacing::answer($days, '2026-12-10', ['budget' => 3000.0, 'target_cpa' => 30.0]);
        self::assertSame(['state' => 'no_conversions'], $a['target']);
        self::assertSame('budget', $a['plan']['set_by']);
        self::assertNull($a['pace']['cost_per_sale']);
        self::assertContains('No conversions in the last 42 days, so only spend is forecast.', $a['notes']);
    }

    public function testNoCostIsSaid(): void
    {
        $days = array_map(
            static fn (array $d): array => ['cost' => 0.0] + $d,
            self::days('2026-10-08', '2026-12-10', 100.0, 25.0)
        );
        $a = Pacing::answer($days, '2026-12-10', []);
        self::assertSame(0.0, $a['forecast']['spend']['mid']);
        self::assertStringContainsString('No cost was recorded', implode(' ', $a['notes']));
        // 63 days of rows are not "fewer than two weeks": the note above says why the pattern is flat.
        self::assertStringNotContainsString('Fewer than two weeks', implode(' ', $a['notes']));
    }

    public function testDaysWithNoClicksCountAsNothingSpent(): void
    {
        $days = array_values(array_filter(
            self::days('2026-11-01', '2026-12-10', 100.0, 25.0),
            static fn (array $d): bool => !in_array($d['date'], ['2026-12-03', '2026-12-04'], true)
        ));
        $a = Pacing::answer($days, '2026-12-10', []);
        self::assertContains('2 days this month had no clicks, so they count as nothing spent.', $a['notes']);
        self::assertCount(9, $a['days']);
        self::assertSame(0.0, $a['days'][2]['spend']);
    }

    public function testRevenueIsForecastOnlyWhenThereIsSome(): void
    {
        $without = Pacing::answer(self::days('2026-11-01', '2026-12-10', 100.0, 25.0), '2026-12-10', []);
        self::assertNull($without['forecast']['revenue']);
        self::assertNull($without['so_far']['revenue']);
        $with = Pacing::answer(self::days('2026-11-01', '2026-12-10', 100.0, 25.0, 60.0), '2026-12-10', []);
        self::assertGreaterThan($with['so_far']['revenue'], $with['forecast']['revenue']);
        self::assertEqualsWithDelta(2.4, $with['forecast']['roas'], 0.3);
    }

    public function testTheVerdictAllowsOneAndAHalfPercent(): void
    {
        self::assertNull(Pacing::verdict(1000.0, null));
        self::assertSame('on_budget', Pacing::verdict(10150.0, 10000.0));
        self::assertSame('over', Pacing::verdict(10151.0, 10000.0));
        self::assertSame('under', Pacing::verdict(9849.0, 10000.0));
        self::assertSame('on_budget', Pacing::verdict(51.0, 50.0), 'at least $1');
    }

    /**
     * 42 days at $300, then spend winding down to nearly nothing: the
     * level's fit lands just above 0 with an ordinary error.
     *
     * @return list<array{date: string, cost: float, conversions: float, revenue: float}>
     */
    private static function windDown(
        string $today,
        float $step,
        float $off,
        float $noise,
        float $conv = 5.0,
        float $base = 300.0,
        int $over = 21
    ): array {
        $t = PaceEngine::dayOf($today);
        $out = [];
        for ($i = 63; $i >= 1; $i--) {
            $cost = $i > $over ? $base : max(0.0, $step * ($i - 1) + $off + (($i % 3) - 1) * $noise);
            $out[] = [
                'date' => PaceEngine::dateOf($t - $i),
                'cost' => round($cost, 2),
                'conversions' => $conv,
                'revenue' => 0.0,
            ];
        }

        return $out;
    }

    /** @return list<string> where the answer holds INF or NAN */
    private static function nonFinite(mixed $v, string $at = ''): array
    {
        if (is_float($v)) {
            return is_finite($v) ? [] : [$at];
        }
        $out = [];
        if (is_array($v)) {
            foreach ($v as $k => $x) {
                $out = array_merge($out, self::nonFinite($x, "$at.$k"));
            }
        }

        return $out;
    }

    public function testSpendWindingDownToNearlyNothingForecastsFiniteFigures(): void
    {
        $a = Pacing::answer(
            self::windDown('2026-12-10', 10.0, -0.675, 4.0),
            '2026-12-10',
            ['budget' => 9000.0, 'target_cpa' => 40.0]
        );
        self::assertSame([], self::nonFinite($a));
        json_encode($a, JSON_THROW_ON_ERROR);
        $spend = $a['forecast']['spend'];
        // 22 days left at no more than the $300 a day it once spent.
        self::assertLessThan($a['so_far']['spend'] + 22 * 300.0, $spend['high']);
        self::assertLessThan(0.05, $a['forecast']['chance_over_budget']);
    }

    public function testNoWindDownShapeForecastsAnInfiniteFigure(): void
    {
        mt_srand(607);
        $wild = [];
        for ($n = 0; $n < 300; $n++) {
            $today = ['2026-12-10', '2026-11-15', '2026-02-20', '2026-12-02', '2026-10-30'][$n % 5];
            $base = mt_rand(20, 2000);
            $over = mt_rand(5, 21);
            $step = $base / $over * mt_rand(50, 150) / 100;
            $off = mt_rand(-1000, 1000) / 1000 * $step;
            $noise = mt_rand(0, 100) / 100 * $step;
            $a = Pacing::answer(
                self::windDown($today, $step, $off, $noise, (float) mt_rand(0, 8), (float) $base, $over),
                $today,
                ['budget' => (float) mt_rand(100, 90000), 'target_cpa' => (float) mt_rand(1, 300)]
                    + ($n % 3 === 0 ? ['daily_budget' => (float) mt_rand(10, 3000), 'platform' => 'google'] : [])
            );
            self::assertSame([], self::nonFinite($a), "shape $n");
            json_encode($a, JSON_THROW_ON_ERROR);
            $spend = $a['forecast']['spend'];
            if ($spend['mid'] > 0 && $spend['high'] > 100 * $spend['mid']) {
                $wild[] = $n;
            }
        }
        self::assertSame([], $wild, 'an 8-in-10 high over 100 times the likely spend');
    }

    public function testAnUnknownPlatformIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Pacing::answer([], '2026-12-10', ['platform' => 'tiktok']);
    }
}
