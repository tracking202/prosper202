<?php

declare(strict_types=1);

namespace Tests\Report\Budget;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\Budget\BreakEven;
use Prosper202\Report\Budget\BudgetPlanner;
use Prosper202\Report\Budget\WeekdayCurve;

final class WeekdayCurveTest extends TestCase
{
    private const FIRST = 20400;
    private const BEND = 0.8;
    private const FACTORS = [1.3, 1.2, 1.1, 1.0, 0.9, 0.8, 0.7];

    /**
     * Days of one source whose next dollar brings $marginal at $100 a day.
     * Its sales swing by weekday by $swing of FACTORS, and its budget follows
     * that swing to the power $follow (-1: spends most on its weakest days).
     *
     * @return list<array{d: int, spend: float, conv: float, rev: float}>
     */
    private static function days(float $swing, float $follow, float $marginal = 1.3, int $count = 63): array
    {
        $a = $marginal / (self::BEND * 100 ** (self::BEND - 1));
        $out = [];
        for ($i = 0; $i < $count; $i++) {
            $d = self::FIRST + $i;
            $f = 1 + $swing * (self::FACTORS[WeekdayCurve::weekdayOf($d)] - 1);
            $spend = 100 * exp(0.25 * sin($i * 2.3 + 0.7)) * $f ** $follow;
            $rev = $f * $a * $spend ** self::BEND * (1 + 0.05 * sin($i * 1.7));
            $out[] = ['d' => $d, 'spend' => round($spend, 2), 'conv' => round($rev / 40, 2), 'rev' => round($rev, 2)];
        }

        return $out;
    }

    /**
     * @param list<array{d: int, spend: float, conv: float, rev: float}> $days
     * @return list<array{s: float, y: float, w: int}>
     */
    private static function points(array $days): array
    {
        return array_map(
            static fn (array $r): array => [
                's' => $r['spend'],
                'y' => $r['rev'],
                'w' => WeekdayCurve::weekdayOf($r['d']),
            ],
            $days
        );
    }

    /** @return array{0: string, 1: float} the action at today's spend and its chance of paying */
    private static function call(array $days, bool $weekdays): array
    {
        $plan = BudgetPlanner::plan([['name' => 'Search', 'days' => $days]], self::FIRST + count($days) - 1, true, [
            'weekdays' => $weekdays,
        ]);
        $c = $plan['camps'][0];
        self::assertSame(BudgetPlanner::STATE_FIT, $c['state']);
        $chance = BreakEven::chancePays($c['fit'], $c['cur'], 1.0);
        self::assertNotNull($chance);

        return [BreakEven::action($chance), $chance];
    }

    public function testABudgetThatRisesOnWeakWeekdaysIsNotReadAsABend(): void
    {
        $pts = self::points(self::days(1.0, -1.0));
        $plain = BudgetPlanner::fitCurve($pts, 0.6, 0.3, false);
        $fit = WeekdayCurve::fit($pts, 0.6, 0.3, false);
        self::assertNotNull($plain);
        self::assertNotNull($fit);
        self::assertLessThan(0.4, $plain['b'], 'alone, the weekday swing reads as a steep bend');
        self::assertEqualsWithDelta(self::BEND, $fit['b'], 0.03);
        foreach (self::FACTORS as $w => $factor) {
            self::assertEqualsWithDelta($factor, $fit['weekday'][$w], 0.03, "weekday $w");
        }
        self::assertEqualsWithDelta(1.0, array_sum($fit['weekday']) / 7, 1e-9, 'the factors average 1');
    }

    public function testABudgetThatRisesOnStrongWeekdaysIsNotReadAsAStraightLine(): void
    {
        $pts = self::points(self::days(1.0, 1.0));
        $plain = BudgetPlanner::fitCurve($pts, 0.6, 0.3, false);
        $fit = WeekdayCurve::fit($pts, 0.6, 0.3, false);
        self::assertNotNull($plain);
        self::assertNotNull($fit);
        self::assertGreaterThan(1.0, $plain['b']);
        self::assertEqualsWithDelta(self::BEND, $fit['b'], 0.03);
    }

    public function testWithNoWeekdaySwingTheFitIsThePlainOne(): void
    {
        $pts = self::points(self::days(0.0, 0.0));
        $plain = BudgetPlanner::fitCurve($pts, 0.6, 0.3, false);
        $fit = WeekdayCurve::fit($pts, 0.6, 0.3, false);
        self::assertNotNull($plain);
        self::assertNotNull($fit);
        self::assertEqualsWithDelta($plain['b'], $fit['b'], 0.01);
        self::assertEqualsWithDelta(BudgetPlanner::value(
            BudgetPlanner::curveOf($plain['a'], $plain['b'], $plain['m']),
            100.0
        ), BudgetPlanner::value(BudgetPlanner::curveOf($fit['a'], $fit['b'], $fit['m']), 100.0), 1.0);
        foreach ($fit['weekday'] as $factor) {
            self::assertEqualsWithDelta(1.0, $factor, 0.02);
        }
        self::assertGreaterThanOrEqual($plain['cov'][1][1], $fit['cov'][1][1], 'the factors add to b\'s doubt');
    }

    public function testAProfitableSourceWithAWeekdayBudgetIsRaisedNotCut(): void
    {
        $days = self::days(1.0, -1.0);
        self::assertSame(BreakEven::CUT, self::call($days, false)[0], 'the plain fit cuts it');
        self::assertSame(BreakEven::SCALE, self::call($days, true)[0]);
    }

    public function testALosingSourceWithAWeekdayBudgetIsCutNotRaised(): void
    {
        $days = self::days(1.0, 1.0, 0.7);
        self::assertSame(BreakEven::CUT, self::call($days, true)[0]);
    }

    public function testFewDaysOfAWeekdayKeepThePlainFit(): void
    {
        self::assertFalse(WeekdayCurve::enough(self::points(self::days(1.0, -1.0, 1.3, 20))));
        self::assertTrue(WeekdayCurve::enough(self::points(self::days(1.0, -1.0, 1.3, 21))));
        // 25 days, but one weekday seen once
        $gap = array_values(array_filter(
            self::days(1.0, -1.0, 1.3, 28),
            static fn (array $r): bool => !in_array($r['d'] - self::FIRST, [0, 7, 14], true)
        ));
        self::assertCount(25, $gap);
        self::assertFalse(WeekdayCurve::enough(self::points($gap)));
        self::assertNull(WeekdayCurve::fit(self::points($gap)));

        $short = self::days(1.0, -1.0, 1.3, 20);
        $with = BudgetPlanner::plan([['name' => 'S', 'days' => $short]], self::FIRST + 19, true, ['weekdays' => true]);
        $without = BudgetPlanner::plan([['name' => 'S', 'days' => $short]], self::FIRST + 19, true, []);
        self::assertSame($without['camps'][0]['fit'], $with['camps'][0]['fit']);
    }

    public function testWeekdaysAreSevenApartFromAnyDay(): void
    {
        foreach ([-15, -1, 0, 1, 6, 7, 20400, 20407] as $day) {
            self::assertSame(WeekdayCurve::weekdayOf($day), WeekdayCurve::weekdayOf($day + 7));
            self::assertGreaterThanOrEqual(0, WeekdayCurve::weekdayOf($day));
            self::assertLessThan(7, WeekdayCurve::weekdayOf($day));
        }
        self::assertSame(3, WeekdayCurve::weekdayOf(3));
        self::assertNotSame(WeekdayCurve::weekdayOf(0), WeekdayCurve::weekdayOf(1));
    }
}
