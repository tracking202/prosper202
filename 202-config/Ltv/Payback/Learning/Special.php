<?php

declare(strict_types=1);

namespace Prosper202\Ltv\Payback\Learning;

/**
 * The special functions the lifetime models need: ln Γ, ln B, the
 * digamma function and Gauss's hypergeometric 2F1 for |z| < 1.
 */
final class Special
{
    /** ln Γ(x) for x > 0 by Lanczos (g = 7, n = 9), to about 1e-15. */
    public static function logGamma(float $x): float
    {
        if (!($x > 0)) {
            throw new \InvalidArgumentException('ln Γ needs x > 0');
        }
        if ($x < 0.5) {
            return log(M_PI / sin(M_PI * $x)) - self::logGamma(1 - $x);
        }
        static $c = [0.99999999999980993, 676.5203681218851, -1259.1392167224028, 771.32342877765313,
            -176.61502916214059, 12.507343278686905, -0.13857109526572012, 9.9843695780195716e-6,
            1.5056327351493116e-7];
        $x -= 1;
        $sum = $c[0];
        for ($i = 1; $i < 9; $i++) {
            $sum += $c[$i] / ($x + $i);
        }
        $t = $x + 7.5;

        return 0.5 * log(2 * M_PI) + ($x + 0.5) * log($t) - $t + log($sum);
    }

    /** ln B(a, b). */
    public static function logBeta(float $a, float $b): float
    {
        return self::logGamma($a) + self::logGamma($b) - self::logGamma($a + $b);
    }

    /** ψ(x) for x > 0: the recurrence up to 6, then the asymptotic series. */
    public static function digamma(float $x): float
    {
        if (!($x > 0)) {
            throw new \InvalidArgumentException('ψ needs x > 0');
        }
        $result = 0.0;
        while ($x < 6) {
            $result -= 1 / $x;
            $x += 1;
        }
        $f = 1 / ($x * $x);

        return $result + log($x) - 0.5 / $x
            - $f * (1 / 12 - $f * (1 / 120 - $f * (1 / 252 - $f * (1 / 240 - $f / 132))));
    }

    /**
     * Gauss's 2F1(a, b; c; z) for 0 <= z < 1, by its power series: its
     * terms fall as n^(a + b - c - 1) z^n, so a z of 0.999 takes some
     * thousands of terms and the lifetime models never ask for more.
     */
    public static function hyp2f1(float $a, float $b, float $c, float $z): float
    {
        if (!($z >= 0 && $z < 0.9999)) {
            throw new \InvalidArgumentException('2F1 is evaluated here for 0 <= z < 0.9999 only');
        }
        if (!($c > 0)) {
            throw new \InvalidArgumentException('2F1 needs c > 0');
        }

        return self::series($a, $b, $c, $z);
    }

    private static function series(float $a, float $b, float $c, float $z): float
    {
        $term = 1.0;
        $sum = 1.0;
        for ($n = 0; $n < 1000000; $n++) {
            $term *= ($a + $n) * ($b + $n) / (($c + $n) * ($n + 1)) * $z;
            $sum += $term;
            if (abs($term) <= 1e-15 * abs($sum)) {
                return $sum;
            }
        }
        throw new \RuntimeException('2F1 series did not converge');
    }
}
