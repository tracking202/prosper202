<?php

declare(strict_types=1);

namespace Tests\Statistics;

use PHPUnit\Framework\TestCase;
use Prosper202\Statistics\RatePrior;

/**
 * The rate density learned from a breakdown's own rows. Its answers are
 * checked against each other by numerical integration (the shortfall is
 * target × ∫ P(rate < r) dr over [0, 1 / target]), and the fit against rows
 * whose rates are known.
 */
final class RatePriorTest extends TestCase
{
    /**
     * @param list<float> $rates
     * @return list<array{0: float, 1: float}> rows at these rates, each on $exposure, with their expected conversions
     */
    private static function rowsAt(array $rates, float $exposure): array
    {
        return array_map(static fn (float $r): array => [round($r * $exposure), $exposure], $rates);
    }

    /**
     * Rows that agree are read as close, to the curve's resolution: each
     * grid point is a gamma about 15% wide and the knots a quarter of a
     * log unit apart, so the narrowest curve has a spread near 0.18, and
     * forty rows of twenty sales each (each one's own count off by 22%)
     * cannot show it narrower than about 0.3.
     */
    public function testRowsThatAgreeAreReadAsAgreeing(): void
    {
        $p = RatePrior::fit(self::rowsAt(array_fill(0, 40, 0.02), 1000.0), 0.05);
        self::assertSame(40, $p->rows);
        self::assertSame(800.0, $p->conversions);
        self::assertEqualsWithDelta(0.02, $p->typicalRate(), 0.001);
        self::assertLessThan(0.35, $p->spread());
        self::assertLessThan(0.22, RatePrior::fit(self::rowsAt(array_fill(0, 400, 0.02), 10000.0), 0.05)->spread());
    }

    public function testRowsThatDifferAreReadAsDiffering(): void
    {
        $rates = [];
        for ($i = 0; $i < 40; $i++) {
            $rates[] = $i % 2 === 0 ? 0.01 : 0.04;
        }
        $p = RatePrior::fit(self::rowsAt($rates, 1000.0), 0.02);
        self::assertGreaterThan(0.45, $p->spread());
        self::assertEqualsWithDelta(0.025, $p->typicalRate(), 0.004);
    }

    /**
     * Two groups a factor of eight apart are read as two groups, not as one
     * wide hump: a gamma or log-normal with their mean and spread puts a
     * fifth or more of its weight between them, where no row is.
     */
    public function testTwoGroupsAreReadAsTwo(): void
    {
        $rates = [];
        for ($i = 0; $i < 200; $i++) {
            $rates[] = $i % 5 === 0 ? 0.004 : 0.032;
        }
        $p = RatePrior::fit(self::rowsAt($rates, 3000.0), 0.02);
        $between = $p->shareBelow(0.022) - $p->shareBelow(0.0058);
        self::assertLessThan(0.08, $between);
        self::assertEqualsWithDelta(0.2, $p->shareBelow(0.0058), 0.05);
    }

    public function testTheShortfallIsTheIntegralOfTheChanceBelow(): void
    {
        $p = RatePrior::fit(self::rowsAt([0.01, 0.015, 0.02, 0.03, 0.025, 0.04, 0.012, 0.018], 600.0), 0.02);
        $cases = [[0.0, 0.0, 50.0], [0.0, 300.0, 50.0], [3.0, 400.0, 50.0], [10.0, 1000.0, 50.0], [1.0, 40.0, 25.0]];
        foreach ($cases as [$y, $e, $target]) {
            [$below, $share, $envelope] = $p->overTarget($y, $e, $target);
            $chance = $p->chanceRateBelow($y, $e, 1.0 / $target);
            self::assertEqualsWithDelta($chance, $below, 1e-12, "P(over) of $y on $e");
            $n = 4000;
            $h = 1.0 / $target / $n;
            $sum = $p->chanceRateBelow($y, $e, 0.0) + $p->chanceRateBelow($y, $e, 1.0 / $target);
            for ($i = 1; $i < $n; $i++) {
                $sum += ($i % 2 === 1 ? 4.0 : 2.0) * $p->chanceRateBelow($y, $e, $i * $h);
            }
            self::assertEqualsWithDelta($target * $sum * $h / 3.0, $share, 1e-6, "shortfall of $y on $e");
            self::assertGreaterThanOrEqual(0.0, $envelope);
            self::assertLessThanOrEqual(1.0, $envelope);
        }
    }

    public function testTheEnvelopeMeetsTheMeanWhenTheRowsAreMany(): void
    {
        $rates = [];
        for ($i = 0; $i < 400; $i++) {
            $rates[] = 0.02 * (1.0 + 0.4 * sin($i));
        }
        $p = RatePrior::fit(self::rowsAt($rates, 800.0), 0.02);
        [$mean, , $envelope] = $p->overTarget(4.0, 400.0, 50.0);
        self::assertEqualsWithDelta($mean, $envelope, 0.05);

        // Few rows leave the curve uncertain: the envelope sits below the mean.
        $few = RatePrior::fit(self::rowsAt(array_slice($rates, 0, 6), 800.0), 0.02);
        [$mean, , $envelope] = $few->overTarget(0.0, 150.0, 50.0);
        self::assertLessThan($mean, $envelope);
    }

    /**
     * Forty rows agreeing on $1 a sale leave no room for one that sold
     * nothing on the price of thirty: the curve's tail still holds it, and
     * it is read as over a $2 target. Thirty sales on thirty, or one on
     * two, is read as one of the forty.
     */
    public function testARowThatPlainlyDiffersIsReadAsDiffering(): void
    {
        $p = RatePrior::fit(self::rowsAt(array_fill(0, 40, 1.0), 200.0), 1.0);
        self::assertGreaterThan(0.95, $p->overTarget(0.0, 30.0, 2.0)[2]);
        self::assertLessThan(0.01, $p->overTarget(30.0, 30.0, 2.0)[2]);
        self::assertLessThan(0.05, $p->overTarget(1.0, 2.0, 2.0)[2], 'one sale on $2 is not news');
    }

    /** The odds of a row with no sale rise with its spend, a little at a time. */
    public function testTheOddsOfARowWithNoSaleRiseSmoothlyWithItsSpend(): void
    {
        $rates = [];
        for ($i = 0; $i < 30; $i++) {
            $rates[] = (1.0 + 0.3 * sin($i)) / 35.0;
        }
        $p = RatePrior::fit(self::rowsAt($rates, 1000.0), 1.0 / 35.0);
        $last = $p->overTarget(0.0, 25.0, 50.0)[2];
        for ($spend = 50.0; $spend <= 500.0; $spend += 25.0) {
            $odds = $p->overTarget(0.0, $spend, 50.0)[2];
            self::assertGreaterThanOrEqual($last, $odds, "odds at $spend");
            self::assertLessThan(0.15, $odds - $last, "odds at $spend jumped from $last to $odds");
            $last = $odds;
        }
        self::assertGreaterThan(0.95, $last);
    }

    public function testExposureToBeSureLandsOnTheSureness(): void
    {
        $rates = [0.01, 0.015, 0.02, 0.03, 0.025, 0.04, 0.012, 0.018, 0.022, 0.02];
        $p = RatePrior::fit(self::rowsAt($rates, 600.0), 0.02);
        foreach ([[0.0, 50.0], [2.0, 50.0], [12.0, 30.0], [400.0, 50.0]] as [$y, $target]) {
            $e = $p->exposureToBeSure($y, $target, 0.9);
            self::assertGreaterThanOrEqual(0.9, $p->overTarget($y, $e, $target)[2], "$y sales on $e");
            self::assertLessThan(0.9, $p->overTarget($y, $e / 1.003, $target)[2], "$y sales on a little less than $e");
        }
    }

    public function testRateQuantileInvertsTheChanceBelow(): void
    {
        $p = RatePrior::fit(self::rowsAt([0.01, 0.015, 0.02, 0.03, 0.025, 0.04], 600.0), 0.02);
        foreach ([0.25, 0.5, 0.75] as $q) {
            $rate = $p->rateQuantile(3.0, 400.0, $q);
            self::assertEqualsWithDelta($q, $p->chanceRateBelow(3.0, 400.0, $rate), 1e-4);
        }
    }

    public function testTheMeanRateIsThePosteriorMean(): void
    {
        $p = RatePrior::fit(self::rowsAt([0.01, 0.015, 0.02, 0.03, 0.025, 0.04], 600.0), 0.02);
        // E[rate] = ∫ P(rate > r) dr, by Simpson's rule to well past the posterior.
        $top = 0.2;
        $n = 4000;
        $h = $top / $n;
        $sum = (1.0 - $p->chanceRateBelow(3.0, 400.0, 0.0)) + (1.0 - $p->chanceRateBelow(3.0, 400.0, $top));
        for ($i = 1; $i < $n; $i++) {
            $sum += ($i % 2 === 1 ? 4.0 : 2.0) * (1.0 - $p->chanceRateBelow(3.0, 400.0, $i * $h));
        }
        self::assertEqualsWithDelta($sum * $h / 3.0, $p->meanRate(3.0, 400.0), 1e-6);
    }

    /**
     * A row whose rate is far above the fitted rows' is read by its own
     * sales, once the prior is told it will judge it; a row with one sale on
     * next to nothing moves no one's grid.
     */
    public function testAJudgedRowFarAboveTheFittedOnesIsOnTheGrid(): void
    {
        $poor = [[1.0, 5000.0], [0.0, 4000.0]];
        foreach ([[32.0, 682.0], [200.0, 100.0], [60.0, 3.0]] as [$sales, $spend]) {
            $told = RatePrior::fit($poor, 1 / 30, [[$sales, $spend]]);
            self::assertEqualsWithDelta($sales / $spend, $told->meanRate($sales, $spend), 0.12 * $sales / $spend, "$sales sales on $spend");
        }
        self::assertEquals(RatePrior::fit($poor, 1 / 30), RatePrior::fit($poor, 1 / 30, [[1.0, 200.0], [0.0, 10.0]]));
    }

    public function testNoRowsLeaveThePriorOnTheCentreRate(): void
    {
        $p = RatePrior::fit([[0.0, 0.0]], 0.02);
        self::assertSame(0, $p->rows);
        self::assertGreaterThan(0.002, $p->typicalRate());
        self::assertLessThan(0.2, $p->typicalRate());
        $chance = $p->chanceRateBelow(0.0, 0.0, 1.0 / 50.0);
        self::assertGreaterThan(0.0, $chance);
        self::assertLessThan(1.0, $chance);
    }

    /** A fit is the same fit however often it is made: the drawn curves come from a fixed seed. */
    public function testTheFitIsRepeatable(): void
    {
        $rows = self::rowsAt([0.01, 0.015, 0.02, 0.03, 0.025, 0.04, 0.012, 0.018], 600.0);
        self::assertSame(RatePrior::fit($rows, 0.02)->overTarget(1.0, 300.0, 50.0), RatePrior::fit($rows, 0.02)->overTarget(1.0, 300.0, 50.0));
    }

    public function testRefusals(): void
    {
        foreach ([[[[1.0, 10.0]], 0.0], [[[-1.0, 10.0]], 0.02], [[[1.0, INF]], 0.02]] as [$rows, $centre]) {
            try {
                RatePrior::fit($rows, $centre);
                self::fail('accepted ' . json_encode([$rows, $centre]));
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }
}
