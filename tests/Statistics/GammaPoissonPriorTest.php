<?php

declare(strict_types=1);

namespace Tests\Statistics;

use PHPUnit\Framework\TestCase;
use Prosper202\Statistics\GammaPoissonPrior;

/**
 * The prior learned from a breakdown's own rows. The mixture's answers are
 * checked against each other by numerical integration (the shortfall is
 * target × ∫ P(rate < r) dr over [0, 1 / target]), and the fit against rows
 * whose rates are known.
 */
final class GammaPoissonPriorTest extends TestCase
{
    /**
     * @return list<array{0: float, 1: float}> rows at these rates, each on $exposure, with their expected conversions
     */
    private static function rowsAt(array $rates, float $exposure): array
    {
        return array_map(static fn (float $r): array => [round($r * $exposure), $exposure], $rates);
    }

    public function testRowsThatAgreeAreReadAsAgreeing(): void
    {
        $p = GammaPoissonPrior::fit(self::rowsAt(array_fill(0, 40, 0.02), 1000.0), 0.05);
        self::assertSame(40, $p->rows);
        self::assertSame(800.0, $p->conversions);
        self::assertEqualsWithDelta(0.02, $p->typicalRate(), 0.001);
        self::assertLessThan(0.15, $p->spread());
        self::assertGreaterThan(0, $p->nodeCount());
    }

    public function testRowsThatDifferAreReadAsDiffering(): void
    {
        $rates = [];
        for ($i = 0; $i < 40; $i++) {
            $rates[] = $i % 2 === 0 ? 0.01 : 0.04;
        }
        $p = GammaPoissonPrior::fit(self::rowsAt($rates, 1000.0), 0.02);
        self::assertGreaterThan(0.45, $p->spread());
        self::assertEqualsWithDelta(0.025, $p->typicalRate(), 0.004);
    }

    public function testTheShortfallIsTheIntegralOfTheChanceBelow(): void
    {
        $p = GammaPoissonPrior::fit(self::rowsAt([0.01, 0.015, 0.02, 0.03, 0.025, 0.04, 0.012, 0.018], 600.0), 0.02);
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
        $p = GammaPoissonPrior::fit(self::rowsAt($rates, 800.0), 0.02);
        [$mean, , $envelope] = $p->overTarget(4.0, 400.0, 50.0);
        self::assertEqualsWithDelta($mean, $envelope, 0.05);

        // Few rows leave the shape and mean uncertain: the envelope sits below the mean.
        $few = GammaPoissonPrior::fit(self::rowsAt(array_slice($rates, 0, 6), 800.0), 0.02);
        [$mean, , $envelope] = $few->overTarget(0.0, 150.0, 50.0);
        self::assertLessThan($mean, $envelope);
    }

    /**
     * Forty rows agreeing on $1 a sale leave no room for one that sold
     * nothing on the price of thirty: only the outlier component can
     * explain it, and it says the row is over a $2 target.
     */
    public function testARowThatPlainlyDiffersIsReadAsAnOutlier(): void
    {
        $p = GammaPoissonPrior::fit(self::rowsAt(array_fill(0, 40, 1.0), 200.0), 1.0);
        self::assertGreaterThan(0.99, $p->outlierChance(0.0, 30.0));
        self::assertLessThan(0.05, $p->outlierChance(30.0, 30.0));
        self::assertLessThan(0.1, $p->outlierChance(1.0, 2.0), 'one sale on $2 is not news');
        [, , $over] = $p->overTarget(0.0, 30.0, 2.0);
        self::assertGreaterThan(0.95, $over);
        self::assertLessThan(0.01, $p->overTarget(30.0, 30.0, 2.0)[2]);
    }

    /**
     * The odds of a row with no sale rise with its spend, a little at a
     * time: the envelope runs over the rows' shape and mean, each with its
     * own chance that the row is an outlier. Taken over the outlier
     * question as if it were one more node, they jumped from 0 to 99% where
     * that chance crossed 80%.
     */
    public function testTheOddsOfARowWithNoSaleRiseSmoothlyWithItsSpend(): void
    {
        $rates = [];
        for ($i = 0; $i < 30; $i++) {
            $rates[] = (1.0 + 0.3 * sin($i)) / 35.0;
        }
        $p = GammaPoissonPrior::fit(self::rowsAt($rates, 1000.0), 1.0 / 35.0);
        $last = 0.0;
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
        $p = GammaPoissonPrior::fit(self::rowsAt($rates, 600.0), 0.02);
        foreach ([[0.0, 50.0], [2.0, 50.0], [12.0, 30.0], [400.0, 50.0]] as [$y, $target]) {
            $e = $p->exposureToBeSure($y, $target, 0.9);
            self::assertGreaterThanOrEqual(0.9, $p->overTarget($y, $e, $target)[2], "$y sales on $e");
            self::assertLessThan(0.9, $p->overTarget($y, $e / 1.003, $target)[2], "$y sales on a little less than $e");
        }
    }

    public function testRateQuantileInvertsTheChanceBelow(): void
    {
        $p = GammaPoissonPrior::fit(self::rowsAt([0.01, 0.015, 0.02, 0.03, 0.025, 0.04], 600.0), 0.02);
        foreach ([0.25, 0.5, 0.75] as $q) {
            $rate = $p->rateQuantile(3.0, 400.0, $q);
            self::assertEqualsWithDelta($q, $p->chanceRateBelow(3.0, 400.0, $rate), 1e-4);
        }
    }

    public function testNoRowsLeaveThePriorOnTheCentreRate(): void
    {
        $p = GammaPoissonPrior::fit([[0.0, 0.0]], 0.02);
        self::assertSame(0, $p->rows);
        self::assertGreaterThan(0.002, $p->typicalRate());
        self::assertLessThan(0.2, $p->typicalRate());
        $chance = $p->chanceRateBelow(0.0, 0.0, 1.0 / 50.0);
        self::assertGreaterThan(0.0, $chance);
        self::assertLessThan(1.0, $chance);
    }

    public function testRefusals(): void
    {
        foreach ([[[[1.0, 10.0]], 0.0], [[[-1.0, 10.0]], 0.02], [[[1.0, INF]], 0.02]] as [$rows, $centre]) {
            try {
                GammaPoissonPrior::fit($rows, $centre);
                self::fail('accepted ' . json_encode([$rows, $centre]));
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }
}
