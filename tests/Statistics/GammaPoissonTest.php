<?php

declare(strict_types=1);

namespace Tests\Statistics;

use PHPUnit\Framework\TestCase;
use Prosper202\Statistics\GammaPoisson;

/**
 * The incomplete gamma function the waste odds rest on. References are
 * closed forms (integer and half-integer shapes) or values found by
 * integrating the gamma density numerically, not by the series and continued
 * fraction under test.
 */
final class GammaPoissonTest extends TestCase
{
    public function testLnGammaMatchesKnownValues(): void
    {
        self::assertEqualsWithDelta(0.0, GammaPoisson::lnGamma(1.0), 1e-13);
        self::assertEqualsWithDelta(log(24.0), GammaPoisson::lnGamma(5.0), 1e-12);
        self::assertEqualsWithDelta(0.5723649429247004, GammaPoisson::lnGamma(0.5), 1e-12);
        self::assertEqualsWithDelta(13.940625219403763, GammaPoisson::lnGamma(10.5), 1e-11);
        self::assertEqualsWithDelta(359.1342053695754, GammaPoisson::lnGamma(100.0), 1e-9);
        self::assertEqualsWithDelta(4.599479878042022, GammaPoisson::lnGamma(0.01), 1e-11);
        self::assertEqualsWithDelta(1.265512123484645, GammaPoisson::lnGamma(-0.5), 1e-11);
    }

    public function testLnGammaRefusesItsPoles(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        GammaPoisson::lnGamma(-2.0);
    }

    /** For a whole shape n, P(n, x) = 1 - e^-x (1 + x + ... + x^(n-1)/(n-1)!). */
    public function testIntegerShapesMatchThePoissonSum(): void
    {
        foreach ([1, 2, 3, 5, 10, 25, 60] as $n) {
            foreach ([0.05, 0.7, 1.0, 3.3, 9.0, 24.0, 70.0] as $x) {
                $term = 1.0;
                $sum = 1.0;
                for ($k = 1; $k < $n; $k++) {
                    $term *= $x / $k;
                    $sum += $term;
                }
                $expected = 1.0 - exp(-$x) * $sum;
                self::assertEqualsWithDelta($expected, GammaPoisson::lowerRegularized((float) $n, $x), 1e-10, "P($n, $x)");
            }
        }
    }

    /** P(1/2, x) = erf(sqrt x); P(3/2, x) = P(1/2, x) - 2 sqrt(x/pi) e^-x. */
    public function testHalfShapesMatchTheErrorFunction(): void
    {
        $references = [
            [0.3, 0.5614219739190001, 0.1035676266580885],
            [1.0, 0.8427007929497149, 0.4275932955291202],
            [2.5, 0.9746526813225318, 0.8282028557032669],
            [7.0, 0.9998171893670181, 0.9970948472257325],
        ];
        foreach ($references as [$x, $half, $threeHalves]) {
            self::assertEqualsWithDelta($half, GammaPoisson::lowerRegularized(0.5, $x), 1e-11, "P(0.5, $x)");
            self::assertEqualsWithDelta($threeHalves, GammaPoisson::lowerRegularized(1.5, $x), 1e-11, "P(1.5, $x)");
        }
    }

    public function testOtherShapesMatchNumericalIntegration(): void
    {
        self::assertEqualsWithDelta(0.22976730879644156, GammaPoisson::lowerRegularized(3.7, 2.2), 1e-9);
        self::assertEqualsWithDelta(0.8182400707526662, GammaPoisson::lowerRegularized(25.5, 30.0), 1e-9);
        self::assertEqualsWithDelta(0.6083388457289626, GammaPoisson::lowerRegularized(0.25, 0.1), 1e-9);
    }

    public function testEdges(): void
    {
        self::assertSame(0.0, GammaPoisson::lowerRegularized(2.0, 0.0));
        self::assertSame(0.0, GammaPoisson::lowerRegularized(2.0, -1.0));
        self::assertSame(1.0, GammaPoisson::lowerRegularized(2.0, INF));
        self::assertEqualsWithDelta(1.0, GammaPoisson::lowerRegularized(3.0, 1e6), 1e-12);
    }

    public function testRefusesANonPositiveShape(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        GammaPoisson::lowerRegularized(0.0, 1.0);
    }

    public function testRefusesANanX(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        GammaPoisson::lowerRegularized(1.0, NAN);
    }

    public function testChanceCostAboveIsTheGammaOfPriorPlusRow(): void
    {
        // One prior conversion at $50, no conversions, $300 spent, target $50.
        self::assertEqualsWithDelta(1.0 - exp(-7.0), GammaPoisson::chanceCostAbove(0.0, 300.0, 50.0, 1.0, 50.0), 1e-12);
        self::assertEqualsWithDelta(
            GammaPoisson::lowerRegularized(11.0, 21.0),
            GammaPoisson::chanceCostAbove(10.0, 1000.0, 50.0, 1.0, 50.0),
            1e-15
        );
        // More spend for the same conversions only makes it surer.
        $last = 0.0;
        foreach ([0.0, 50.0, 200.0, 800.0, 3200.0] as $spend) {
            $p = GammaPoisson::chanceCostAbove(2.0, $spend, 40.0, 1.0, 40.0);
            self::assertGreaterThan($last, $p);
            $last = $p;
        }
    }

    public function testChanceRefusesANonPositiveTarget(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        GammaPoisson::chanceCostAbove(1.0, 10.0, 0.0, 1.0, 50.0);
    }

    public function testCountsMustBeFiniteAndNotNegative(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        GammaPoisson::chanceCostAbove(-1.0, 10.0, 5.0, 1.0, 50.0);
    }

    public function testShrunkCostPullsTowardThePrior(): void
    {
        // (prior spend + spend) / (prior conversions + conversions)
        self::assertEqualsWithDelta(350.0, GammaPoisson::shrunkCost(0.0, 300.0, 1.0, 50.0), 1e-12);
        self::assertEqualsWithDelta(1050.0 / 11.0, GammaPoisson::shrunkCost(10.0, 1000.0, 1.0, 50.0), 1e-12);
    }

    public function testSpendToBeSureLandsOnTheSureness(): void
    {
        foreach ([[0.0, 50.0], [3.0, 50.0], [12.0, 20.0]] as [$conversions, $target]) {
            $spend = GammaPoisson::spendToBeSure($conversions, $target, 1.0, 45.0, 0.9);
            self::assertGreaterThan(0.0, $spend);
            self::assertEqualsWithDelta(0.9, GammaPoisson::chanceCostAbove($conversions, $spend, $target, 1.0, 45.0), 1e-6);
        }
        // Zero conversions, prior $50 at target $50: P(1, (50+s)/50) = 0.9 at s = 50 ln 10 - 50.
        self::assertEqualsWithDelta(50.0 * log(10.0) - 50.0, GammaPoisson::spendToBeSure(0.0, 50.0, 1.0, 50.0, 0.9), 1e-4);
    }

    /**
     * A busy row's shape runs to thousands: the series needs about
     * 9 sqrt(a) terms near the mean, past any fixed cap.
     */
    public function testLargeShapesMatchThePoissonSum(): void
    {
        $a = 10000;
        foreach ([9800.0, 10000.0, 10200.0] as $x) {
            $below = 0.0;
            for ($k = 0; $k < $a; $k++) {
                $below += exp(-$x + $k * log($x) - GammaPoisson::lnGamma($k + 1.0));
            }
            self::assertEqualsWithDelta(1.0 - $below, GammaPoisson::lowerRegularized((float) $a, $x), 1e-9, "P($a, $x)");
        }
    }

    public function testLargeShapesAtTheMeanAreJustOverAHalf(): void
    {
        // The median is about a - 1/3, so P(a, a) = 1/2 + 1/(3 sqrt(2 pi a)) + O(a^-1.5).
        foreach ([1e4, 1e5, 1e6] as $a) {
            self::assertEqualsWithDelta(0.5 + 1.0 / (3.0 * sqrt(2.0 * M_PI * $a)), GammaPoisson::lowerRegularized($a, $a), 1e-5, "P($a, $a)");
        }
    }

    public function testSpendToBeSureReachesTheSurenessPastFiftyTargets(): void
    {
        $spend = GammaPoisson::spendToBeSure(10000.0, 50.0, 1.0, 50.0, 0.9);
        self::assertGreaterThan(50.0 * 50.0, $spend);
        self::assertEqualsWithDelta(0.9, GammaPoisson::chanceCostAbove(10000.0, $spend, 50.0, 1.0, 50.0), 1e-6);
    }

    public function testSpendToBeSureRefusesASurenessOutsideZeroToOne(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        GammaPoisson::spendToBeSure(1.0, 50.0, 1.0, 50.0, 1.0);
    }
}
