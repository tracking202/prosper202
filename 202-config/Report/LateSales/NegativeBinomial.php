<?php

declare(strict_types=1);

namespace Prosper202\Report\LateSales;

/**
 * Quantiles of a negative binomial count, P(U = u) = Γ(u + r) / (Γ(r) u!)
 * p^r (1 − p)^u: the number of sales still to come when the rate of sales
 * is itself uncertain (a gamma rate, Poisson arrivals).
 */
final class NegativeBinomial
{
    /**
     * Terms summed before the walk stops. A quantile the walk has not
     * reached by then is the approximation's, never less than where the walk
     * got to: the count it stopped at is known to be below that quantile.
     */
    private const int MAX_STEPS = 200000;

    private function __construct()
    {
    }

    /**
     * The smallest u whose cumulative probability reaches each of $quantiles,
     * in the order given. Where p^r underflows, or the walk stops before a
     * quantile (a large count), the gamma with the same mean and variance
     * answers instead, by the Wilson–Hilferty cube root, which keeps the
     * right skew of a small r that the normal would cut short.
     *
     * @param list<float> $quantiles each in (0, 1)
     * @return list<int>
     */
    public static function quantiles(float $r, float $p, array $quantiles): array
    {
        if (!($r > 0.0) || !($p > 0.0 && $p <= 1.0)) {
            throw new \InvalidArgumentException("No negative binomial with r = $r, p = $p");
        }
        foreach ($quantiles as $q) {
            if (!($q > 0.0 && $q < 1.0)) {
                throw new \InvalidArgumentException("Quantile $q is not in (0, 1)");
            }
        }
        if ($p === 1.0) {
            return array_fill(0, count($quantiles), 0);
        }
        $want = $quantiles;
        sort($want);
        $found = [];
        $u = 0;
        $mean = $r * (1 - $p) / $p;
        $shape = $r * (1 - $p);
        $approx = static function (float $q) use ($mean, $shape): int {
            $cube = 1 - 1 / (9 * $shape) + self::normalQuantile($q) / (3 * sqrt($shape));

            return $cube > 0 ? (int) round($mean * $cube ** 3) : 0;
        };
        $prob = exp($r * log($p));
        if (!($prob > 0.0)) {
            return array_map($approx, $quantiles);
        }
        $cdf = $prob;
        $k = 0;
        $n = count($want);
        while ($k < $n && $u < self::MAX_STEPS) {
            while ($k < $n && $cdf >= $want[$k]) {
                $found[(string) $want[$k]] = $u;
                $k++;
            }
            $prob *= ($u + $r) / ($u + 1) * (1 - $p);
            $u++;
            $cdf += $prob;
        }
        for (; $k < $n; $k++) {
            $found[(string) $want[$k]] = max($u, $approx($want[$k]));
        }

        return array_map(static fn (float $q): int => $found[(string) $q], $quantiles);
    }

    /**
     * A range [low, high] for a count with this mean and variance: the
     * negative binomial with those moments, or, with no spread beyond a
     * Poisson's, the normal around the mean. Nothing to come is [0, 0].
     *
     * @return array{0: int, 1: int}
     */
    public static function range(float $mean, float $variance, float $low, float $high): array
    {
        if ($mean <= 0.01) {
            return [0, 0];
        }
        if ($variance > $mean * 1.0001) {
            $p = $mean / $variance;
            $r = $mean * $p / (1 - $p);
            [$lo, $hi] = self::quantiles($r, $p, [$low, $high]);

            return [$lo, $hi];
        }
        $sd = sqrt($mean);

        return [
            max(0, (int) floor($mean + self::normalQuantile($low) * $sd)),
            (int) ceil($mean + self::normalQuantile($high) * $sd),
        ];
    }

    /** The standard normal's quantile (Acklam's rational approximation, error under 1.2e-9). */
    public static function normalQuantile(float $q): float
    {
        if (!($q > 0.0 && $q < 1.0)) {
            throw new \InvalidArgumentException("Quantile $q is not in (0, 1)");
        }
        $a = [-39.69683028665376, 220.9460984245205, -275.9285104469687, 138.3577518672690, -30.66479806614716, 2.506628277459239];
        $b = [-54.47609879822406, 161.5858368580409, -155.6989798598866, 66.80131188771972, -13.28068155288572];
        $c = [-0.007784894002430293, -0.3223964580411365, -2.400758277161838, -2.549732539343734, 4.374664141464968, 2.938163982698783];
        $d = [0.007784695709041462, 0.3224671290700398, 2.445134137142996, 3.754408661907416];
        $tail = 0.02425;
        if ($q < $tail || $q > 1 - $tail) {
            $s = sqrt(-2 * log($q < $tail ? $q : 1 - $q));
            $x = ((((($c[0] * $s + $c[1]) * $s + $c[2]) * $s + $c[3]) * $s + $c[4]) * $s + $c[5])
                / (((($d[0] * $s + $d[1]) * $s + $d[2]) * $s + $d[3]) * $s + 1);

            return $q < $tail ? $x : -$x;
        }
        $s = $q - 0.5;
        $t = $s * $s;

        return ((((($a[0] * $t + $a[1]) * $t + $a[2]) * $t + $a[3]) * $t + $a[4]) * $t + $a[5]) * $s
            / ((((($b[0] * $t + $b[1]) * $t + $b[2]) * $t + $b[3]) * $t + $b[4]) * $t + 1);
    }
}
