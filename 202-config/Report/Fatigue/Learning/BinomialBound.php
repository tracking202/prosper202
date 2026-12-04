<?php

declare(strict_types=1);

namespace Prosper202\Report\Fatigue\Learning;

/**
 * Exact (Clopper and Pearson) one-sided bounds on a rate from k of n: the
 * rate a binomial count would fall at or below k (above it, for the lower
 * bound) only 1 - $confidence of the time. Found by bisection on the
 * binomial distribution itself, summed in logs, so no table or
 * incomplete-beta inverse is needed.
 */
final class BinomialBound
{
    private function __construct()
    {
    }

    /** The highest rate k of n is still consistent with: P(X <= k | rate) = 1 - $confidence. */
    public static function upper(int $k, int $n, float $confidence): float
    {
        self::check($k, $n, $confidence);
        if ($k >= $n) {
            return 1.0;
        }
        $alpha = 1 - $confidence;
        $lo = $k / $n;
        $hi = 1.0;
        for ($i = 0; $i < 60; $i++) {
            $mid = ($lo + $hi) / 2;
            if (self::cdf($k, $n, $mid) > $alpha) {
                $lo = $mid;
            } else {
                $hi = $mid;
            }
        }

        return $hi;
    }

    /** The lowest rate k of n is still consistent with: P(X >= k | rate) = 1 - $confidence. */
    public static function lower(int $k, int $n, float $confidence): float
    {
        self::check($k, $n, $confidence);
        if ($k <= 0) {
            return 0.0;
        }

        return 1 - self::upper($n - $k, $n, $confidence);
    }

    /** P(X <= k) for X binomial(n, p). */
    public static function cdf(int $k, int $n, float $p): float
    {
        if ($p <= 0) {
            return 1.0;
        }
        if ($p >= 1) {
            return $k >= $n ? 1.0 : 0.0;
        }
        $lp = log($p);
        $lq = log(1 - $p);
        $lc = 0.0; // log C(n, 0)
        $s = 0.0;
        for ($i = 0; $i <= $k; $i++) {
            if ($i > 0) {
                $lc += log(($n - $i + 1) / $i);
            }
            $s += exp($lc + $i * $lp + ($n - $i) * $lq);
        }

        return min(1.0, $s);
    }

    private static function check(int $k, int $n, float $confidence): void
    {
        if ($n < 1 || $k < 0 || $k > $n || !($confidence > 0 && $confidence < 1)) {
            throw new \InvalidArgumentException("No binomial bound for $k of $n at $confidence");
        }
    }
}
