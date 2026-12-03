<?php

declare(strict_types=1);

namespace Tests\Report\Budget;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\Budget\BreakEven;
use Prosper202\Report\Budget\BudgetPlanner;

/**
 * Where a curve's next dollar stops paying for itself, how sure that is, and
 * how far one suggestion moves a budget.
 */
final class BreakEvenTest extends TestCase
{
    public function testTheNextDollarAtTheBreakEvenSpendBringsTheThreshold(): void
    {
        foreach ([[40.0, 0.6], [3.5, 0.2], [0.8, 0.85], [120.0, 0.05], [2.0, 0.95]] as [$a, $b]) {
            $curve = ['A' => $a, 'b' => $b];
            foreach ([0.4, 1.0, 2.5, 1 / 40] as $threshold) {
                $spend = BreakEven::spend($curve, $threshold);
                self::assertNotNull($spend, "A $a, b $b, t $threshold");
                self::assertEqualsWithDelta($threshold, BudgetPlanner::marginal($curve, $spend), $threshold * 1e-9);
                $below = BudgetPlanner::marginal($curve, $spend * 0.9);
                self::assertGreaterThan($threshold, $below, 'below it the next dollar pays');
                self::assertLessThan($threshold, BudgetPlanner::marginal($curve, $spend * 1.1), 'past it, it does not');
            }
        }
    }

    public function testNoBreakEvenWithoutACurveOrAThreshold(): void
    {
        self::assertNull(BreakEven::spend(['A' => 10.0, 'b' => 0.5], 0.0));
        self::assertNull(BreakEven::spend(['A' => 10.0, 'b' => 0.5], -1.0));
        self::assertNull(BreakEven::spend(['A' => 0.0, 'b' => 0.5], 1.0));
        self::assertNull(BreakEven::spend(['A' => 10.0, 'b' => 1.0], 1.0), 'a straight line never stops paying');
        self::assertNull(BreakEven::spend(['A' => 10.0, 'b' => 0.0], 1.0));
        self::assertNull(BreakEven::spend(['A' => 1e300, 'b' => 0.95], 1e-6), 'past a float is none');
    }

    public function testTheActionFollowsTheChance(): void
    {
        self::assertSame(BreakEven::SCALE, BreakEven::action(0.8));
        self::assertSame(BreakEven::SCALE, BreakEven::action(1.0));
        self::assertSame(BreakEven::HOLD, BreakEven::action(0.79));
        self::assertSame(BreakEven::HOLD, BreakEven::action(0.21));
        self::assertSame(BreakEven::CUT, BreakEven::action(0.2));
        self::assertSame(BreakEven::CUT, BreakEven::action(0.0));
    }

    public function testOneSuggestionMovesABudgetAtMostHalfOfToday(): void
    {
        self::assertSame(150.0, BreakEven::target(BreakEven::SCALE, 100.0, 400.0), 'capped at half again');
        self::assertSame(120.0, BreakEven::target(BreakEven::SCALE, 100.0, 120.0), 'to the break-even when nearer');
        self::assertSame(100.0, BreakEven::target(BreakEven::SCALE, 100.0, 80.0), 'a raise never lowers');
        self::assertSame(150.0, BreakEven::target(BreakEven::SCALE, 100.0, null));
        self::assertSame(50.0, BreakEven::target(BreakEven::CUT, 100.0, 10.0), 'capped at half');
        self::assertSame(70.0, BreakEven::target(BreakEven::CUT, 100.0, 70.0));
        self::assertSame(100.0, BreakEven::target(BreakEven::CUT, 100.0, 130.0), 'a cut never raises');
        self::assertSame(50.0, BreakEven::target(BreakEven::CUT, 100.0, null));
        self::assertSame(100.0, BreakEven::target(BreakEven::HOLD, 100.0, 400.0));
    }

    public function testTheChanceIsSeededAndFallsAsTheThresholdRises(): void
    {
        $fit = ['a' => log(500.0), 'b' => 0.6, 'm' => log(300.0), 'cov' => [[0.01, 0.002], [0.002, 0.02]]];
        $curve = BudgetPlanner::curveOf($fit['a'], $fit['b'], $fit['m']);
        $margin = BudgetPlanner::marginal($curve, 300.0);
        self::assertSame(BreakEven::chancePays($fit, 300.0, $margin), BreakEven::chancePays($fit, 300.0, $margin));
        $last = 1.0;
        foreach ([0.25, 0.5, 0.9, 1.0, 1.1, 2.0, 4.0] as $times) {
            $chance = BreakEven::chancePays($fit, 300.0, $margin * $times);
            self::assertNotNull($chance);
            self::assertLessThanOrEqual($last, $chance, "x$times");
            $last = $chance;
        }
        self::assertGreaterThanOrEqual(BreakEven::SCALE_CHANCE, BreakEven::chancePays($fit, 300.0, $margin * 0.5));
        self::assertLessThanOrEqual(BreakEven::CUT_CHANCE, BreakEven::chancePays($fit, 300.0, $margin * 2.0));
        $atFit = BreakEven::chancePays($fit, 300.0, $margin);
        self::assertEqualsWithDelta(0.5, $atFit, 0.1, 'at the fitted next dollar, about even');
        self::assertNull(BreakEven::chancePays($fit, 0.0, 1.0), 'no spend, no next dollar');
        self::assertNull(BreakEven::chancePays($fit, 300.0, 0.0));
        $noError = ['cov' => [[0.0, 0.0], [0.0, 0.0]]] + $fit;
        self::assertNull(BreakEven::chancePays($noError, 300.0, 1.0), 'no error, no draws');
    }
}
