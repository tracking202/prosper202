<?php

declare(strict_types=1);

namespace Prosper202\Report\Daypart;

/**
 * The gamma distribution a rate takes under a gamma-Poisson model: the
 * regularized lower incomplete gamma P(a, x) and its quantile. Spelled as
 * the reference engine spells them
 * (tests/Report/Daypart/hour-by-day-engine.js), so the two answer the same
 * cells the same way.
 */
final class GammaRate
{
    private const array LANCZOS = [
        0.99999999999980993, 676.5203681218851, -1259.1392167224028, 771.32342877765313,
        -176.61502916214059, 12.507343278686905, -0.13857109526572012, 9.9843695780195716e-6,
        1.5056327351493116e-7,
    ];

    public static function lnGamma(float $z): float
    {
        if ($z < 0.5) {
            return log(M_PI / sin(M_PI * $z)) - self::lnGamma(1 - $z);
        }
        $z -= 1;
        $x = self::LANCZOS[0];
        for ($i = 1; $i < 9; $i++) {
            $x += self::LANCZOS[$i] / ($z + $i);
        }
        $t = $z + 7.5;

        return 0.5 * log(2 * M_PI) + ($z + 0.5) * log($t) - $t + log($x);
    }

    /** P(a, x): the chance a Gamma(a, 1) draw is below x. */
    public static function lowerP(float $a, float $x): float
    {
        if (!($x > 0)) {
            return 0.0;
        }
        if (is_infinite($x)) {
            return 1.0;
        }
        if ($x < $a + 1) {
            $sum = 1 / $a;
            $del = $sum;
            $ap = $a;
            for ($n = 0; $n < 1000; $n++) {
                $ap++;
                $del *= $x / $ap;
                $sum += $del;
                if (abs($del) < abs($sum) * 1e-13) {
                    break;
                }
            }

            return min(1.0, $sum * exp(-$x + $a * log($x) - self::lnGamma($a)));
        }
        $b = $x + 1 - $a;
        $c = 1e300;
        $d = 1 / $b;
        $h = $d;
        for ($i = 1; $i < 1000; $i++) {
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
            if (abs($del - 1) < 1e-13) {
                break;
            }
        }

        return max(0.0, 1 - exp(-$x + $a * log($x) - self::lnGamma($a)) * $h);
    }

    /** The p quantile of Gamma(shape a, rate b). */
    public static function quantile(float $p, float $a, float $b): float
    {
        $lo = 0.0;
        $hi = max(1.0, $a + 10 * sqrt($a) + 10) / $b;
        for ($i = 0; $i < 80; $i++) {
            $mid = ($lo + $hi) / 2;
            if (self::lowerP($a, $mid * $b) < $p) {
                $lo = $mid;
            } else {
                $hi = $mid;
            }
        }

        return ($lo + $hi) / 2;
    }

    /**
     * Empirical Bayes prior strength for counts C against expected E
     * (Var C = E + E²/a), by moments less one standard error, so noise alone
     * does not read as a real difference; between $lo and $hi.
     *
     * @param list<array{C: float, E: float}> $items
     */
    public static function priorStrength(array $items, float $lo, float $hi): float
    {
        $num = 0.0;
        $den = 0.0;
        $v = 0.0;
        foreach ($items as $it) {
            if ($it['E'] > 0) {
                $num += $it['E'] * $it['E'];
                $den += ($it['C'] - $it['E']) * ($it['C'] - $it['E']) - $it['E'];
                $v += 2 * $it['E'] * $it['E'] + $it['E'];
            }
        }
        if (!($num > 0)) {
            return $hi;
        }
        $den -= sqrt($v);
        if ($den <= 0) {
            return $hi;
        }

        return min($hi, max($lo, $num / $den));
    }
}
