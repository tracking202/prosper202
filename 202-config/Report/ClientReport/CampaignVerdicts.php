<?php

declare(strict_types=1);

namespace Prosper202\Report\ClientReport;

use Prosper202\Report\LateSales\LagCurve;

/**
 * The tests behind a client report's campaign verdicts ("cut this one",
 * "grow that one"). Each campaign is compared with the rest of the account,
 * so a report over twenty campaigns makes twenty comparisons, and at 5% each
 * one of them would be called on chance alone most of the time. So:
 *
 *  - each comparison has a two-sided p-value: an exact conditional binomial
 *    test on conversions per unit of spend (given the conversions of both,
 *    the campaign's share of them is Binomial(n, its share of the spend)
 *    when they convert alike), or, judged on revenue with five sales or
 *    more, a log-ratio z test whose noise is the sales' count times the
 *    measured spread of a sale's value (n·Σv²/(Σv)²), bias-corrected, with
 *    each side's sales taken as the fewer of those seen and those expected;
 *  - Holm's step-down procedure over every campaign compared keeps the chance
 *    of calling any campaign that is in truth like the rest under ALPHA,
 *    whatever the dependence between the comparisons.
 *
 * Shrinking each gap toward the others' (DerSimonian–Laird) before reading
 * its size was tried and left out: with one campaign far from nineteen alike,
 * the normal prior pulled it most of the way back and halved the chance of
 * naming it (measured: 40% to 23% at 0.4 times the rest's rate), while the
 * false calls Holm leaves were already under 5%.
 *
 * Measured (tests/Report/ClientReport/CampaignVerdictsTest): twenty campaigns
 * alike, a campaign called in about 4% of reports judged on cost per
 * conversion and under 4% judged on return, sale values exponential or
 * log-normal (spread 4.2).
 */
final class CampaignVerdicts
{
    /** The chance, over all the campaigns compared, of calling one that is like the rest. */
    public const float ALPHA = 0.05;

    private function __construct()
    {
    }

    /** ln Γ(x) for x > 0 (Lanczos, g = 7, nine terms; relative error under 1e-14). */
    public static function lnGamma(float $x): float
    {
        if (!($x > 0.0)) {
            throw new \InvalidArgumentException("lnGamma of $x");
        }
        if ($x < 0.5) {
            return log(M_PI / sin(M_PI * $x)) - self::lnGamma(1.0 - $x);
        }
        $c = [0.99999999999980993, 676.5203681218851, -1259.1392167224028, 771.32342877765313, -176.61502916214059,
            12.507343278686905, -0.13857109526572012, 9.9843695780195716e-6, 1.5056327351493116e-7];
        $x -= 1.0;
        $a = $c[0];
        $t = $x + 7.5;
        for ($i = 1; $i < 9; $i++) {
            $a += $c[$i] / ($x + $i);
        }

        return 0.5 * log(2 * M_PI) + ($x + 0.5) * log($t) - $t + log($a);
    }

    /** P(X = k), X ~ Binomial(n, q). */
    public static function binomialPmf(int $k, int $n, float $q): float
    {
        if ($k < 0 || $k > $n) {
            return 0.0;
        }
        if ($q <= 0.0) {
            return $k === 0 ? 1.0 : 0.0;
        }
        if ($q >= 1.0) {
            return $k === $n ? 1.0 : 0.0;
        }

        return exp(self::lnGamma($n + 1.0) - self::lnGamma($k + 1.0) - self::lnGamma($n - $k + 1.0)
            + $k * log($q) + ($n - $k) * log(1.0 - $q));
    }

    /**
     * P(X <= k) (lower) or P(X >= k) (upper), X ~ Binomial(n, q). A tail on
     * the far side of the mode is summed term by term from k outward, where
     * the terms only shrink; the near side is 1 less the far one.
     */
    public static function binomialTail(int $k, int $n, float $q, bool $upper): float
    {
        if ($n < 0 || !($q >= 0.0 && $q <= 1.0)) {
            throw new \InvalidArgumentException("No binomial with n = $n, q = $q");
        }
        if ($upper) {
            if ($k <= 0) {
                return 1.0;
            }
            if ($k > $n) {
                return 0.0;
            }
            if ($k <= (int) floor(($n + 1) * $q)) {
                return max(0.0, 1.0 - self::binomialTail($k - 1, $n, $q, false));
            }
            $term = self::binomialPmf($k, $n, $q);
            $sum = 0.0;
            for ($j = $k; $j <= $n && $term > 0.0; $j++) {
                $sum += $term;
                if ($term < $sum * 1e-17) {
                    break;
                }
                $term *= ($n - $j) / ($j + 1) * $q / (1.0 - $q);
            }

            return min(1.0, $sum);
        }
        if ($k >= $n) {
            return 1.0;
        }
        if ($k < 0) {
            return 0.0;
        }
        if ($k >= (int) floor(($n + 1) * $q)) {
            return max(0.0, 1.0 - self::binomialTail($k + 1, $n, $q, true));
        }
        $term = self::binomialPmf($k, $n, $q);
        $sum = 0.0;
        for ($j = $k; $j >= 0 && $term > 0.0; $j--) {
            $sum += $term;
            if ($term < $sum * 1e-17) {
                break;
            }
            $term *= $j / ($n - $j + 1) * (1.0 - $q) / $q;
        }

        return min(1.0, $sum);
    }

    /** The exact two-sided p-value of k in Binomial(n, q): twice the smaller tail, at most 1. */
    public static function binomialTwoSided(int $k, int $n, float $q): float
    {
        return min(1.0, 2.0 * min(self::binomialTail($k, $n, $q, false), self::binomialTail($k, $n, $q, true)));
    }

    /** The two-sided p-value of a standard normal z. */
    public static function normalTwoSided(float $z): float
    {
        return min(1.0, 2.0 * LagCurve::normCdf(-abs($z)));
    }

    /**
     * Holm's step-down at $alpha: which of the p-values are called, keys kept.
     *
     * @param array<array-key, float> $p
     * @return array<array-key, bool>
     */
    public static function holm(array $p, float $alpha = self::ALPHA): array
    {
        $called = array_map(static fn (): bool => false, $p);
        asort($p);
        $m = count($p);
        $i = 0;
        foreach ($p as $key => $value) {
            if ($value > $alpha / ($m - $i)) {
                break;
            }
            $called[$key] = true;
            $i++;
        }

        return $called;
    }
}
