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

    public function testACutNeedsTheFlatReadAndARaiseTheSteepOne(): void
    {
        self::assertSame(BreakEven::CUT, BreakEven::decide(0.1, 0.0));
        self::assertSame(BreakEven::CUT, BreakEven::decide(0.0, null));
        self::assertSame(BreakEven::HOLD, BreakEven::decide(0.11, 0.0), 'flat read not sure enough');
        self::assertSame(BreakEven::SCALE, BreakEven::decide(0.9, 0.8));
        self::assertSame(BreakEven::SCALE, BreakEven::decide(null, 1.0));
        self::assertSame(BreakEven::HOLD, BreakEven::decide(0.9, 0.79), 'steep read not sure enough');
        self::assertSame(BreakEven::HOLD, BreakEven::decide(0.05, 0.9), 'both fire: the reads disagree');
        self::assertSame(BreakEven::HOLD, BreakEven::decide(null, null), 'no fit, no call');
    }

    /** @return array{0: list<array{d: int, spend: float, conv: float, rev: float}>, 1: float, 2: float, 3: array<string, mixed>} days, today's spend, average, plan fit */
    private static function source(int $seed, float $sales, float $bend, float $value): array
    {
        $groups = (new BudgetDays($seed))->make(
            [['name' => 'S', 'spend' => 100.0, 'sales' => $sales, 'bend' => $bend, 'value' => $value]],
            42
        );
        $c = BudgetPlanner::plan($groups, 20441, true, ['weekdays' => true])['camps'][0];
        self::assertSame(BudgetPlanner::STATE_FIT, $c['state']);

        return [$groups[0]['days'], $c['cur'], $c['y'] / $c['spend'], $c['fit']];
    }

    /**
     * Constant returns (bend 1, $1.20 back per dollar) and few sales: the
     * plan's prior bend alone says its next dollar loses, but its own days
     * cannot rule out that it keeps paying, so it is left as it is.
     */
    public function testAFewSalesSourceThatPaysIsHeldNotCutOnThePriorAlone(): void
    {
        [$days, $cur, $average, $fit] = self::source(5, 1.2, 1.0, 100.0);
        self::assertGreaterThan(1.0, $average);
        $chance = BreakEven::chancePays($fit, $cur, 1.0);
        self::assertNotNull($chance);
        self::assertSame(BreakEven::CUT, BreakEven::action($chance), 'the plan curve alone cuts it');
        $call = BreakEven::call($days, 'rev', $cur, 1.0, true);
        self::assertGreaterThan(BreakEven::SURE_CUT_CHANCE, $call['flat']);
        self::assertSame(BreakEven::HOLD, $call['action']);
    }

    /** Bend 0.4 and many sales: the next dollar brings about $0.53 though the average brings $1.30. */
    public function testASourceWhoseOwnDaysShowTheFalloffIsCut(): void
    {
        [$days, $cur, $average] = self::source(1, 40.0, 0.4, 3.5);
        self::assertGreaterThan(1.0, $average);
        $call = BreakEven::call($days, 'rev', $cur, 1.0, true);
        self::assertLessThanOrEqual(BreakEven::SURE_CUT_CHANCE, $call['flat'], 'losing even read flat');
        self::assertSame(BreakEven::CUT, $call['action']);
    }

    public function testASourceLosingOnAverageIsCut(): void
    {
        [$days, $cur, $average] = self::source(2, 30.0, 1.0, 2.5);
        self::assertLessThan(0.8, $average);
        self::assertSame(BreakEven::CUT, BreakEven::call($days, 'rev', $cur, 1.0, true)['action']);
    }

    /** Bend 0.9, $1.99 back per dollar on average: paying even read steep. */
    public function testASourceThatPaysEvenIfReturnsFallOffFastIsRaised(): void
    {
        [$days, $cur, $average] = self::source(3, 40.0, 0.9, 5.0);
        self::assertGreaterThan(1.5, $average);
        $call = BreakEven::call($days, 'rev', $cur, 1.0, true);
        self::assertGreaterThanOrEqual(BreakEven::SCALE_CHANCE, $call['steep']);
        self::assertSame(BreakEven::SCALE, $call['action']);
        self::assertSame(BreakEven::SCALE, BreakEven::call($days, 'rev', $cur, 1.0, false)['action']);
    }

    public function testNoDaysNoCall(): void
    {
        self::assertSame(
            ['action' => BreakEven::HOLD, 'flat' => null, 'steep' => null],
            BreakEven::call([], 'rev', 100.0, 1.0, true)
        );
    }

    public function testTheReadsAreFittedFromTheSourcesOwnDaysAndFollowTheWeekdays(): void
    {
        $days = (new BudgetDays(3))->make(
            [['name' => 'S', 'spend' => 100.0, 'sales' => 1.2, 'bend' => 1.0, 'value' => 100.0]],
            42
        )[0]['days'];
        $pts = array_map(static fn (array $r): array => ['s' => $r['spend'], 'y' => $r['rev']], $days);
        self::assertSame(
            BudgetPlanner::fitCurve($pts, 1.3, 0.5, false),
            BudgetPlanner::ownFit($days, 'rev', 1.3, 0.5, false)
        );
        $withDays = BudgetPlanner::ownFit($days, 'rev', 1.3, 0.5, true);
        self::assertNotNull($withDays);
        self::assertArrayHasKey('weekday', $withDays);
        $convPts = array_map(static fn (array $r): array => ['s' => $r['spend'], 'y' => $r['conv']], $days);
        self::assertSame(
            BudgetPlanner::fitCurve($convPts, 0.4, 0.4, true),
            BudgetPlanner::ownFit($days, 'conv', 0.4, 0.4, false)
        );
    }

    public function testTheFlatReadLetsTheBendReachAStraightLine(): void
    {
        $fit = ['a' => log(500.0), 'b' => 1.3, 'm' => log(300.0), 'cov' => [[0.01, 0.002], [0.002, 0.02]]];
        $capped = BreakEven::chancePays($fit, 300.0, 2.0);
        $straight = BreakEven::chancePays($fit, 300.0, 2.0, 1.0);
        self::assertNotNull($capped);
        self::assertNotNull($straight);
        self::assertGreaterThan($capped, $straight);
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
