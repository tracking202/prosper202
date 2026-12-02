<?php

declare(strict_types=1);

namespace Prosper202\Stats;

/**
 * The distribution functions a test's statistics need, with no state: the
 * log of the gamma function, the regularized lower incomplete gamma P(a, x)
 * (so the chi-square survival function), the standard normal CDF and its
 * inverse. Each is the advent calendar door 2 engine's own formula
 * (02a-split-engine.js), so the app and the door give one answer.
 */
final class Distributions
{
    private function __construct()
    {
    }

    /** ln Γ(z), Lanczos (g = 7, n = 9). */
    public static function lnGamma(float $z): float
    {
        static $g = [
            676.5203681218851, -1259.1392167224028, 771.32342877765313, -176.61502916214059,
            12.507343278686905, -0.13857109526572012, 9.9843695780195716e-6, 1.5056327351493116e-7,
        ];
        if ($z < 0.5) {
            return log(M_PI / sin(M_PI * $z)) - self::lnGamma(1 - $z);
        }
        $z -= 1;
        $x = 0.99999999999980993;
        for ($i = 0; $i < 8; $i++) {
            $x += $g[$i] / ($z + $i + 1);
        }
        $t = $z + 7.5;

        return 0.5 * log(2 * M_PI) + ($z + 0.5) * log($t) - $t + log($x);
    }

    /** The regularized lower incomplete gamma function P(a, x): a series below a + 1, a continued fraction above. */
    public static function gammaP(float $a, float $x): float
    {
        if ($x <= 0) {
            return 0.0;
        }
        if ($x < $a + 1) {
            $s = 1 / $a;
            $t = $s;
            for ($n = 1; $n < 500; $n++) {
                $t *= $x / ($a + $n);
                $s += $t;
                if (abs($t) < abs($s) * 1e-14) {
                    break;
                }
            }

            return min(1.0, $s * exp(-$x + $a * log($x) - self::lnGamma($a)));
        }
        $b = $x + 1 - $a;
        $c = 1e300;
        $d = 1 / $b;
        $h = $d;
        for ($i = 1; $i < 500; $i++) {
            $an = -$i * ($i - $a);
            $b += 2;
            $d = $an * $d + $b;
            if (abs($d) < 1e-300) {
                $d = 1e-300;
            }
            $c = $b + $an / $c;
            if (abs($c) < 1e-300) {
                $c = 1e-300;
            }
            $d = 1 / $d;
            $del = $d * $c;
            $h *= $del;
            if (abs($del - 1) < 1e-14) {
                break;
            }
        }

        return max(0.0, 1 - exp(-$x + $a * log($x) - self::lnGamma($a)) * $h);
    }

    /** P(X > x) for X chi-square with $degrees degrees of freedom. */
    public static function chiSquareSurvival(float $x, int $degrees): float
    {
        return 1 - self::gammaP($degrees / 2, $x / 2);
    }

    /** The standard normal CDF (Abramowitz and Stegun 26.2.17; absolute error below 7.5e-8). */
    public static function normalCdf(float $z): float
    {
        $t = 1 / (1 + 0.2316419 * abs($z));
        $d = 0.3989422804014327 * exp(-$z * $z / 2);
        $p = $d * $t * (0.319381530 + $t * (-0.356563782 + $t * (1.781477937 + $t * (-1.821255978 + $t * 1.330274429))));

        return $z > 0 ? 1 - $p : $p;
    }

    /** The standard normal quantile (Acklam), for 0 < p < 1. */
    public static function inverseNormalCdf(float $p): float
    {
        if (!($p > 0 && $p < 1)) {
            throw new \InvalidArgumentException('A normal quantile needs 0 < p < 1');
        }
        static $a = [-39.69683028665376, 220.9460984245205, -275.9285104469687, 138.357751867269, -30.66479806614716, 2.506628277459239];
        static $b = [-54.47609879822406, 161.5858368580409, -155.6989798598866, 66.80131188771972, -13.28068155288572];
        static $c = [-0.007784894002430293, -0.3223964580411365, -2.400758277161838, -2.549732539343734, 4.374664141464968, 2.938163982698783];
        static $d = [0.007784695709041462, 0.3224671290700398, 2.445134137142996, 3.754408661907416];
        $pl = 0.02425;
        if ($p < $pl) {
            $q = sqrt(-2 * log($p));

            return ((((($c[0] * $q + $c[1]) * $q + $c[2]) * $q + $c[3]) * $q + $c[4]) * $q + $c[5])
                / (((($d[0] * $q + $d[1]) * $q + $d[2]) * $q + $d[3]) * $q + 1);
        }
        if ($p > 1 - $pl) {
            $q = sqrt(-2 * log(1 - $p));

            return -((((($c[0] * $q + $c[1]) * $q + $c[2]) * $q + $c[3]) * $q + $c[4]) * $q + $c[5])
                / (((($d[0] * $q + $d[1]) * $q + $d[2]) * $q + $d[3]) * $q + 1);
        }
        $q = $p - 0.5;
        $r = $q * $q;

        return ((((($a[0] * $r + $a[1]) * $r + $a[2]) * $r + $a[3]) * $r + $a[4]) * $r + $a[5]) * $q
            / ((((($b[0] * $r + $b[1]) * $r + $b[2]) * $r + $b[3]) * $r + $b[4]) * $r + 1);
    }

    /**
     * The value below which a share $q of the sorted list lies, interpolated
     * linearly between neighbours.
     *
     * @param list<float> $sorted ascending, not empty
     */
    public static function quantile(array $sorted, float $q): float
    {
        $i = (count($sorted) - 1) * $q;
        $lo = (int) floor($i);
        $hi = (int) ceil($i);

        return $sorted[$lo] + ($sorted[$hi] - $sorted[$lo]) * ($i - $lo);
    }
}
