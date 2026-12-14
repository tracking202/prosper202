<?php

declare(strict_types=1);

namespace Prosper202\Statistics;

/**
 * The gamma arithmetic behind conversions per unit of spend as a Poisson
 * rate with a gamma prior (each of RatePrior's grid points): ln Γ, the regularized lower
 * incomplete gamma, and from it the chance a gamma rate is below 1 / target
 * and its expected shortfall.
 *
 * Pure arithmetic with no I/O.
 */
final class GammaPoisson
{
    private const array LANCZOS = [
        0.99999999999980993, 676.5203681218851, -1259.1392167224028, 771.32342877765313,
        -176.61502916214059, 12.507343278686905, -0.13857109526572012, 9.9843695780195716e-6,
        1.5056327351493116e-7,
    ];

    // Both methods need terms in proportion to sqrt(shape) near the mean
    // (about 9 sqrt(a) for the series, measured to a = 1e6); the cap is past
    // that, and a loop that reaches it throws rather than answer.
    private const int MIN_ITERATIONS = 500;
    private const float ITERATIONS_PER_ROOT = 20.0;
    private const float EPSILON = 1e-12;
    private const float TINY = 1e-300;

    private function __construct()
    {
    }

    /** ln Γ(z) by the Lanczos approximation (g = 7), reflected below 0.5. */
    public static function lnGamma(float $z): float
    {
        if (!is_finite($z) || ($z <= 0.0 && floor($z) === $z)) {
            throw new \InvalidArgumentException("lnGamma is undefined at $z");
        }
        if ($z < 0.5) {
            return log(M_PI / abs(sin(M_PI * $z))) - self::lnGamma(1.0 - $z);
        }
        $z -= 1.0;
        $x = self::LANCZOS[0];
        for ($i = 1; $i < 9; $i++) {
            $x += self::LANCZOS[$i] / ($z + $i);
        }
        $t = $z + 7.5;

        return 0.5 * log(2 * M_PI) + ($z + 0.5) * log($t) - $t + log($x);
    }

    /**
     * The regularized lower incomplete gamma P(a, x), in [0, 1]: a series
     * below x = a + 1, Lentz's continued fraction above it, each run to
     * convergence.
     *
     * @throws \RuntimeException when a method does not converge within its cap
     */
    public static function lowerRegularized(float $a, float $x): float
    {
        if (!is_finite($a) || $a <= 0.0) {
            throw new \InvalidArgumentException("The shape must be a positive number; got $a");
        }
        if (is_nan($x)) {
            throw new \InvalidArgumentException('x is not a number');
        }
        if ($x <= 0.0) {
            return 0.0;
        }
        if (is_infinite($x)) {
            return 1.0;
        }
        $front = -$x + $a * log($x) - self::lnGamma($a);
        $cap = self::MIN_ITERATIONS + (int) ceil(self::ITERATIONS_PER_ROOT * sqrt($a));
        if ($x < $a + 1.0) {
            $sum = 1.0 / $a;
            $del = $sum;
            $ap = $a;
            for ($n = 0; $n < $cap; $n++) {
                $ap += 1.0;
                $del *= $x / $ap;
                $sum += $del;
                if (abs($del) < abs($sum) * self::EPSILON) {
                    return min(1.0, $sum * exp($front));
                }
            }

            throw new \RuntimeException("The incomplete gamma series did not converge for P($a, $x)");
        }
        $b = $x + 1.0 - $a;
        $c = 1.0 / self::TINY;
        $d = 1.0 / $b;
        $h = $d;
        for ($i = 1; $i < $cap; $i++) {
            $an = -$i * ($i - $a);
            $b += 2.0;
            $d = $an * $d + $b;
            if (abs($d) < self::TINY) {
                $d = self::TINY;
            }
            $c = $b + $an / $c;
            if (abs($c) < self::TINY) {
                $c = self::TINY;
            }
            $d = 1.0 / $d;
            $del = $d * $c;
            $h *= $del;
            if (abs($del - 1.0) < self::EPSILON) {
                return max(0.0, 1.0 - exp($front) * $h);
            }
        }

        throw new \RuntimeException("The incomplete gamma continued fraction did not converge for P($a, $x)");
    }

    /**
     * [P(rate < 1 / target), E[(1 − target × rate)⁺]] for a rate ~
     * Gamma(shape a, rate = $inverseScale b): the chance the true cost per
     * conversion is above $targetCost, and the share of the spend its sales
     * are expected not to pay for at it. With c = 1 / target, E[rate; rate <
     * c] = a / b × P(a + 1, b c), so the share is P(a, b c) − target × a / b
     * × P(a + 1, b c), from one incomplete gamma: P(a + 1, x) = P(a, x) −
     * x^a e^(−x) / Γ(a + 1).
     *
     * @return array{0: float, 1: float}
     */
    public static function belowAndShortfall(float $shape, float $inverseScale, float $targetCost): array
    {
        if (!is_finite($shape) || $shape <= 0.0 || !is_finite($inverseScale) || $inverseScale <= 0.0) {
            throw new \InvalidArgumentException("A gamma needs a positive shape and inverse scale; got $shape, $inverseScale");
        }
        if (!is_finite($targetCost) || $targetCost <= 0.0) {
            throw new \InvalidArgumentException("The target cost must be a positive number; got $targetCost");
        }
        $x = $inverseScale / $targetCost;
        $below = self::lowerRegularized($shape, $x);
        $next = is_finite($x) ? max(0.0, $below - exp($shape * log($x) - $x - self::lnGamma($shape + 1.0))) : 1.0;
        $share = $below - $targetCost * $shape / $inverseScale * $next;

        return [$below, min(1.0, max(0.0, $share))];
    }
}
