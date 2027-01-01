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
    /** The median spread (1/a) the strengths' prior expects. */
    public const float SPREAD_PRIOR = 0.25;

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

    /** ψ(x), the digamma function, for x > 0. */
    public static function digamma(float $x): float
    {
        $r = 0.0;
        while ($x < 6) {
            $r -= 1 / $x;
            $x += 1;
        }
        $f = 1 / ($x * $x);

        return $r + log($x) - 0.5 / $x - $f * (1 / 12 - $f * (1 / 120 - $f * (1 / 252 - $f * (1 / 240 - $f / 132))));
    }

    /** ψ'(x), the trigamma function, for x > 0: the variance of log of a Gamma(x, 1) draw. */
    public static function trigamma(float $x): float
    {
        $r = 0.0;
        while ($x < 6) {
            $r += 1 / ($x * $x);
            $x += 1;
        }
        $f = 1 / ($x * $x);

        return $r + 1 / $x + $f / 2 + ($f / $x) * (1 / 6 - $f * (1 / 30 - $f * (1 / 42 - $f / 30)));
    }

    /**
     * log P(C) for a negative binomial count with mean $mean and shape $w
     * (a Poisson count whose rate is gamma with shape $w), less log C!,
     * which no strength changes.
     */
    public static function lnNegBin(float $c, float $mean, float $w): float
    {
        return self::lnGamma($c + $w) - self::lnGamma($w) + $w * log($w / ($w + $mean))
            + ($c > 0 ? $c * log($mean / ($w + $mean)) : 0.0);
    }

    /**
     * The prior strengths an effect's spread is weighed over: a, where a
     * group's rate is its pattern's times a Gamma(a, a) draw (squared
     * coefficient of variation 1/a), from 1/a = 4 down to 1/a = 4e-6.
     *
     * @return list<float>
     */
    public static function strengths(): array
    {
        $grid = [];
        for ($j = 0; $j <= 30; $j++) {
            $grid[] = 0.25 * 10 ** ($j * 0.2);
        }

        return $grid;
    }

    /**
     * How likely each of strengths() is, given groups' counts C against
     * their expected E: the negative binomial likelihood of every group,
     * times a weakly informative prior on the spread v = 1/a (log-logistic,
     * median SPREAD_PRIOR, so a coefficient of variation of about 0.5, with
     * no hard floor or cap). A group may carry V, a log-variance its
     * expected count has on top of its own spread, and S, which scales its
     * spread (1 + S)/a. Weighing every strength rather than taking the best
     * one is what keeps a thin grid's ranges honest: a handful of sales
     * cannot tell a uniform week from an uneven one, so both stay in.
     *
     * @param list<array{C: float, E: float, V?: float, S?: float}> $items
     * @return list<float> weights summing to 1, one per strengths()
     */
    public static function strengthWeights(array $items): array
    {
        $log = [];
        foreach (self::strengths() as $j => $a) {
            $v = 1 / $a;
            $ll = log($v) - 2 * log(1 + $v / self::SPREAD_PRIOR);
            foreach ($items as $it) {
                if ($it['E'] > 0) {
                    $w = 1 / ((1 + ($it['S'] ?? 0.0)) * $v + ($it['V'] ?? 0.0));
                    $ll += self::lnNegBin($it['C'], $it['E'], $w);
                }
            }
            $log[$j] = $ll;
        }
        $top = max($log);
        $weights = array_map(static fn (float $l): float => exp($l - $top), $log);
        $sum = array_sum($weights);

        return array_map(static fn (float $w): float => $w / $sum, $weights);
    }

    /**
     * The mean and variance of log of a group's effect, its rate over the
     * expected, after C counts against E expected: Gamma(C + a, E + a) for
     * each strength a, mixed by $weights.
     *
     * @param list<float> $weights from strengthWeights()
     * @return array{0: float, 1: float}
     */
    public static function logEffect(float $c, float $e, array $weights): array
    {
        $e = max(0.0, $e);
        $c = max(0.0, $c);
        $means = [];
        $mean = 0.0;
        $var = 0.0;
        foreach (self::strengths() as $j => $a) {
            if ($weights[$j] < 1e-9) {
                continue;
            }
            $means[$j] = self::digamma($c + $a) - log($e + $a);
            $mean += $weights[$j] * $means[$j];
            $var += $weights[$j] * self::trigamma($c + $a);
        }
        foreach ($means as $j => $m) {
            $var += $weights[$j] * ($m - $mean) ** 2;
        }

        return [$mean, $var];
    }
}
