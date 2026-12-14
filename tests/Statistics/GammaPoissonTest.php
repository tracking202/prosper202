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

    /**
     * The chance below 1 / target is P(a, b / target), and the shortfall
     * E[(1 − target × rate)⁺] is checked against the gamma density
     * integrated numerically (Simpson's rule on [0, 1 / target]).
     */
    public function testBelowAndShortfallMatchNumericalIntegration(): void
    {
        $cases = [[1.0, 50.0, 50.0], [3.0, 400.0, 50.0], [11.0, 1050.0, 50.0], [0.6, 20.0, 40.0], [250.0, 9000.0, 35.0]];
        foreach ($cases as [$a, $b, $target]) {
            [$below, $share] = GammaPoisson::belowAndShortfall($a, $b, $target);
            $p = GammaPoisson::lowerRegularized($a, $b / $target);
            self::assertEqualsWithDelta($p, $below, 1e-15, "P($a, $b / $target)");
            $c = 1.0 / $target;
            $n = 20000;
            $h = $c / $n;
            $lnNorm = $a * log($b) - GammaPoisson::lnGamma($a);
            // At 0 the density is b for a shape of 1, 0 above it, and
            // unbounded below it (counted as 0, read with the looser check).
            $f = static fn (float $r): float => $r <= 0.0
                ? ($a === 1.0 ? $b : 0.0)
                : exp($lnNorm + ($a - 1.0) * log($r) - $b * $r) * (1.0 - $target * $r);
            $sum = $f(0.0) + $f($c);
            for ($i = 1; $i < $n; $i++) {
                $sum += ($i % 2 === 1 ? 4.0 : 2.0) * $f($i * $h);
            }
            // A shape under 1 has an integrable spike at 0 that Simpson's rule
            // reads coarsely: a looser check there.
            $tolerance = $a < 1.0 ? 2e-3 : 1e-7;
            self::assertEqualsWithDelta($sum * $h / 3.0, $share, $tolerance, "shortfall of Gamma($a, $b) at $target");
        }
        // One prior conversion at $50 and $300 spent with no sale, target $50:
        // P(1, 7) = 1 − e^−7, and the shortfall 1 − e^−7 − 1/7 (1 − 8 e^−7).
        [$below, $share] = GammaPoisson::belowAndShortfall(1.0, 350.0, 50.0);
        self::assertEqualsWithDelta(1.0 - exp(-7.0), $below, 1e-12);
        self::assertEqualsWithDelta(1.0 - exp(-7.0) - (1.0 - 8.0 * exp(-7.0)) / 7.0, $share, 1e-12);
    }

    public function testBelowAndShortfallRefuseWhatIsNotAGamma(): void
    {
        foreach ([[0.0, 1.0, 50.0], [1.0, 0.0, 50.0], [1.0, 1.0, 0.0], [NAN, 1.0, 50.0]] as $args) {
            try {
                GammaPoisson::belowAndShortfall(...$args);
                self::fail('accepted ' . json_encode($args));
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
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
}
