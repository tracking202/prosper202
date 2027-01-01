<?php

declare(strict_types=1);

namespace Prosper202\Report\ReviewPlan;

/**
 * How unlikely a row's conversions are if the row is on target, and which
 * of many rows to act on so that few of the actions are chance.
 *
 * Conversions are a Poisson count: a row on target that spent C at target
 * cost per conversion T expects C ÷ T of them. The tails are the
 * regularized incomplete gamma function (P(X ≤ k) = Q(k + 1, μ)), which
 * also reads a fractional k, as a count measured in order values is.
 */
final class Evidence
{
    private function __construct()
    {
    }

    /** P(X ≤ k) for X ~ Poisson(μ); k may be fractional. */
    public static function atMost(float $k, float $mu): float
    {
        if ($k < 0) {
            return 0.0;
        }
        if ($mu <= 0) {
            return 1.0;
        }

        return self::gammaQ($k + 1.0, $mu);
    }

    /** P(X ≥ k) for X ~ Poisson(μ); k may be fractional. */
    public static function atLeast(float $k, float $mu): float
    {
        if ($k <= 0) {
            return 1.0;
        }
        if ($mu <= 0) {
            return 0.0;
        }

        return self::gammaP($k, $mu);
    }

    /**
     * Benjamini-Hochberg at level $q: which of $p are discoveries when
     * $tests hypotheses were tested in all ($tests ≥ count($p); the rows
     * judged but not candidates count, with p-values that never reject).
     *
     * @param array<array-key, float> $p
     * @return array<array-key, bool> keyed as $p
     */
    public static function discoveries(array $p, int $tests, float $q): array
    {
        $out = array_map(static fn (): bool => false, $p);
        if ($p === []) {
            return $out;
        }
        if ($tests < count($p)) {
            throw new \InvalidArgumentException('Fewer tests than p-values');
        }
        asort($p);
        $keys = array_keys($p);
        $cut = -1;
        foreach ($keys as $rank => $key) {
            if ($p[$key] <= ($rank + 1) / $tests * $q) {
                $cut = $rank;
            }
        }
        for ($i = 0; $i <= $cut; $i++) {
            $out[$keys[$i]] = true;
        }

        return $out;
    }

    /** ln Γ(x) for x > 0 (Lanczos, g = 7, n = 9). */
    public static function lnGamma(float $x): float
    {
        if ($x < 0.5) {
            return log(M_PI / abs(sin(M_PI * $x))) - self::lnGamma(1.0 - $x);
        }
        static $c = [
            0.99999999999980993, 676.5203681218851, -1259.1392167224028, 771.32342877765313,
            -176.61502916214059, 12.507343278686905, -0.13857109526572012,
            9.9843695780195716e-6, 1.5056327351493116e-7,
        ];
        $x -= 1.0;
        $a = $c[0];
        $t = $x + 7.5;
        for ($i = 1; $i < 9; $i++) {
            $a += $c[$i] / ($x + $i);
        }

        return 0.5 * log(2 * M_PI) + ($x + 0.5) * log($t) - $t + log($a);
    }

    /** The lower regularized incomplete gamma P(a, x). */
    public static function gammaP(float $a, float $x): float
    {
        if (!($a > 0) || $x < 0) {
            throw new \InvalidArgumentException('gammaP needs a > 0 and x ≥ 0');
        }
        if ($x === 0.0) {
            return 0.0;
        }

        return $x < $a + 1.0 ? self::series($a, $x) : 1.0 - self::fraction($a, $x);
    }

    /** The upper regularized incomplete gamma Q(a, x) = 1 − P(a, x). */
    public static function gammaQ(float $a, float $x): float
    {
        if (!($a > 0) || $x < 0) {
            throw new \InvalidArgumentException('gammaQ needs a > 0 and x ≥ 0');
        }
        if ($x === 0.0) {
            return 1.0;
        }

        return $x < $a + 1.0 ? 1.0 - self::series($a, $x) : self::fraction($a, $x);
    }

    private static function series(float $a, float $x): float
    {
        $ap = $a;
        $sum = $del = 1.0 / $a;
        for ($n = 0; $n < 1000; $n++) {
            $ap += 1.0;
            $del *= $x / $ap;
            $sum += $del;
            if (abs($del) < abs($sum) * 1e-15) {
                break;
            }
        }

        return $sum * exp(-$x + $a * log($x) - self::lnGamma($a));
    }

    private static function fraction(float $a, float $x): float
    {
        $tiny = 1e-300;
        $b = $x + 1.0 - $a;
        $c = 1.0 / $tiny;
        $d = 1.0 / $b;
        $h = $d;
        for ($i = 1; $i < 1000; $i++) {
            $an = -$i * ($i - $a);
            $b += 2.0;
            $d = $an * $d + $b;
            if (abs($d) < $tiny) {
                $d = $tiny;
            }
            $c = $b + $an / $c;
            if (abs($c) < $tiny) {
                $c = $tiny;
            }
            $d = 1.0 / $d;
            $del = $d * $c;
            $h *= $del;
            if (abs($del - 1.0) < 1e-15) {
                break;
            }
        }

        return exp(-$x + $a * log($x) - self::lnGamma($a)) * $h;
    }
}
