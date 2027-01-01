<?php

declare(strict_types=1);

namespace Prosper202\Ltv\Payback\Learning;

/**
 * Bühlmann-Straub credibility (Bühlmann and Gisler, "A Course in
 * Credibility Theory", 2005, ch. 4), estimated from the data: how much of
 * a group's own experience to trust over the whole's.
 *
 * Each group (a traffic source, a cohort month of the year) has cells (its
 * cohort months, its subscriptions), each with an observation X and a
 * weight w (a ratio of actual to expected cancellations weighted by the
 * expected count, a starting revenue weighted by one). The expected process
 * variance s² is how much cells move about their own group's mean, per unit
 * of weight; the variance of the hypothetical means a is how much the
 * groups' true means differ, the spread of their observed means less what
 * s² alone puts there. A group with weight w_i gets credibility
 * Z_i = w_i / (w_i + k), k = s² / a. When a is not above 0 the groups'
 * differences are what noise alone makes, and every Z is 0.
 *
 * Where too few cells say how much cells move ($minDegrees), s² is taken
 * from $fallbackProcessVariance, the variance a count model implies (a
 * Poisson count of expected E has variance E, so an A/E ratio has s² equal
 * to its mean).
 */
final class BuhlmannStraub
{
    /** Fewer degrees of freedom than this in the within-group spread and s² is the count model's. */
    public const int MIN_DEGREES = 5;

    /**
     * @param array<int|string, list<array{0: float, 1: float}>> $groups group => list of [X, weight]
     * @return array{mean: float, process_variance: float, process_variance_basis: string,
     *     hypothetical_variance: float, k: ?float, groups: array<int|string, array{mean: ?float, weight: float,
     *     z: float, credibility_mean: float}>, degrees: int}
     */
    public static function estimate(array $groups, ?float $fallbackProcessVariance = null, int $minDegrees = self::MIN_DEGREES): array
    {
        $byGroup = [];
        $total = 0.0;
        $weighted = 0.0;
        $within = 0.0;
        $degrees = 0;
        foreach ($groups as $id => $cells) {
            $w = 0.0;
            $sum = 0.0;
            $n = 0;
            foreach ($cells as [$x, $weight]) {
                if ($weight > 0 && is_finite($x)) {
                    $w += $weight;
                    $sum += $weight * $x;
                    $n++;
                }
            }
            $mean = $w > 0 ? $sum / $w : null;
            if ($mean !== null) {
                foreach ($cells as [$x, $weight]) {
                    if ($weight > 0 && is_finite($x)) {
                        $within += $weight * ($x - $mean) ** 2;
                    }
                }
                $degrees += $n - 1;
            }
            $byGroup[$id] = ['mean' => $mean, 'weight' => $w];
            $total += $w;
            $weighted += $sum;
        }
        if (!($total > 0)) {
            throw new \InvalidArgumentException('Credibility needs some weight');
        }
        $grand = $weighted / $total;
        $basis = 'within_groups';
        if ($degrees >= $minDegrees) {
            $s2 = $within / $degrees;
        } elseif ($fallbackProcessVariance !== null) {
            $s2 = $fallbackProcessVariance;
            $basis = 'count_model';
        } else {
            $s2 = $degrees > 0 ? $within / $degrees : 0.0;
        }
        $between = 0.0;
        $squares = 0.0;
        $groupsWithWeight = 0;
        foreach ($byGroup as $g) {
            if ($g['weight'] > 0) {
                $between += $g['weight'] * ($g['mean'] - $grand) ** 2;
                $squares += $g['weight'] ** 2;
                $groupsWithWeight++;
            }
        }
        $denominator = $total - $squares / $total;
        $a = $groupsWithWeight > 1 && $denominator > 0
            ? max(0.0, ($between - ($groupsWithWeight - 1) * $s2) / $denominator)
            : 0.0;
        $k = $a > 0 ? $s2 / $a : null;
        $out = [];
        foreach ($byGroup as $id => $g) {
            $z = $k === null ? 0.0 : ($k > 0 ? $g['weight'] / ($g['weight'] + $k) : 1.0);
            $out[$id] = [
                'mean' => $g['mean'],
                'weight' => $g['weight'],
                'z' => $z,
                'credibility_mean' => $z * ($g['mean'] ?? $grand) + (1 - $z) * $grand,
            ];
        }

        return [
            'mean' => $grand,
            'process_variance' => $s2,
            'process_variance_basis' => $basis,
            'hypothetical_variance' => $a,
            'k' => $k,
            'groups' => $out,
            'degrees' => $degrees,
        ];
    }

    /** A group's credibility for a weight, given an estimate's k (null: none). */
    public static function z(float $weight, ?float $k): float
    {
        if ($k === null) {
            return 0.0;
        }

        return $k > 0 ? $weight / ($weight + $k) : 1.0;
    }
}
