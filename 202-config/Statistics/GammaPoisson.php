<?php

declare(strict_types=1);

namespace Prosper202\Statistics;

/**
 * Conversions per unit of spend as a Poisson rate with a Gamma prior: after
 * `conversions` sales on `spend`, with a prior worth `priorConversions` sales
 * on `priorSpend`, the rate is Gamma(shape = priorConversions + conversions,
 * rate = priorSpend + spend). The chance that the true cost per conversion is
 * above a target is the chance that the rate is below 1/target, which is the
 * regularized lower incomplete gamma P(shape, rate / target).
 *
 * Pure arithmetic with no I/O, shared by every report that scores rows by
 * the odds they are losing money (Report\Waste).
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
     * The chance that the true cost per conversion is above $targetCost,
     * after $conversions on $spend, with a prior of $priorConversions
     * conversions on $priorSpend.
     */
    public static function chanceCostAbove(
        float $conversions,
        float $spend,
        float $targetCost,
        float $priorConversions,
        float $priorSpend
    ): float {
        self::requireCounts($conversions, $spend, $priorConversions, $priorSpend);
        if (!is_finite($targetCost) || $targetCost <= 0.0) {
            throw new \InvalidArgumentException("The target cost must be a positive number; got $targetCost");
        }

        return self::lowerRegularized($priorConversions + $conversions, ($priorSpend + $spend) / $targetCost);
    }

    /** The posterior mean cost per conversion: (prior spend + spend) / (prior conversions + conversions). */
    public static function shrunkCost(float $conversions, float $spend, float $priorConversions, float $priorSpend): float
    {
        self::requireCounts($conversions, $spend, $priorConversions, $priorSpend);

        return ($priorSpend + $spend) / ($priorConversions + $conversions);
    }

    /**
     * The spend at which a row with $conversions would first be $sureness
     * sure its cost per conversion is above $targetCost: the bound doubles
     * from 50 targets until it is that sure, then a bisection to a part in
     * 2^40 of the bound. The chance rises to 1 as spend grows, so a bound
     * is always found.
     */
    public static function spendToBeSure(
        float $conversions,
        float $targetCost,
        float $priorConversions,
        float $priorSpend,
        float $sureness
    ): float {
        if (!($sureness > 0.0 && $sureness < 1.0)) {
            throw new \InvalidArgumentException("Sureness must be between 0 and 1; got $sureness");
        }
        $lo = 0.0;
        $hi = $targetCost * 50.0;
        while (self::chanceCostAbove($conversions, $hi, $targetCost, $priorConversions, $priorSpend) < $sureness) {
            $lo = $hi;
            $hi *= 2.0;
            if (!is_finite($hi)) {
                throw new \RuntimeException("No spend makes $conversions conversions $sureness sure to cost above $targetCost");
            }
        }
        for ($i = 0; $i < 40; $i++) {
            $mid = ($lo + $hi) / 2.0;
            if (self::chanceCostAbove($conversions, $mid, $targetCost, $priorConversions, $priorSpend) >= $sureness) {
                $hi = $mid;
            } else {
                $lo = $mid;
            }
        }

        return $hi;
    }

    private static function requireCounts(float ...$values): void
    {
        foreach ($values as $value) {
            if (!is_finite($value) || $value < 0.0) {
                throw new \InvalidArgumentException("Counts and spend must be finite and not negative; got $value");
            }
        }
        if ($values[2] + $values[0] <= 0.0) {
            throw new \InvalidArgumentException('The prior must hold some conversions, or the row must have some');
        }
    }
}
