<?php

declare(strict_types=1);

namespace Prosper202\Destinations\OpenAiStrategy;

use Prosper202\Ltv\Payback\Learning\Rng;
use Prosper202\Statistics\GammaPoisson;

/**
 * The ranges the optimization strategy's reads show: an average over
 * customers by the bootstrap (customers drawn again with replacement, so a
 * customer with several sales moves together), and a rate from a count by
 * the exact Poisson interval. Seeded, so the same data gives the same range.
 */
final class Ranges
{
    public const int DRAWS = 2000;
    /** The range shown runs from the 10th to the 90th percentile: 80% of the plausible values. */
    public const float LOW = 0.10;
    public const float HIGH = 0.90;

    private function __construct()
    {
    }

    /**
     * The average value per event and its 80% range, from the events'
     * values grouped by customer (each group's values move together).
     *
     * @param list<list<float>> $groups
     * @return array{mean: float, low: float, high: float, events: int, groups: int}
     */
    public static function mean(array $groups, int $seed): array
    {
        $groups = array_values(array_filter($groups, static fn (array $g): bool => $g !== []));
        $n = count($groups);
        if ($n === 0) {
            return ['mean' => 0.0, 'low' => 0.0, 'high' => 0.0, 'events' => 0, 'groups' => 0];
        }
        $sums = [];
        $counts = [];
        foreach ($groups as $i => $g) {
            $sums[$i] = self::sum($g);
            $counts[$i] = count($g);
        }
        $events = array_sum($counts);
        $mean = self::sum($sums) / $events;
        $rng = new Rng($seed);
        $draws = [];
        for ($d = 0; $d < self::DRAWS; $d++) {
            $s = $carry = 0.0;
            $c = 0;
            for ($k = 0; $k < $n; $k++) {
                $pick = min($n - 1, (int) floor($rng->uniform() * $n));
                // Compensate each draw before flooring a target in minor units.
                $term = $sums[$pick] - $carry;
                $next = $s + $term;
                $carry = ($next - $s) - $term;
                $s = $next;
                $c += $counts[$pick];
            }
            $draws[] = $s / $c;
        }
        sort($draws);

        return [
            'mean' => $mean,
            'low' => self::quantile($draws, self::LOW),
            'high' => self::quantile($draws, self::HIGH),
            'events' => $events,
            'groups' => $n,
        ];
    }

    /** @param list<float> $values */
    private static function sum(array $values): float
    {
        $sum = $carry = 0.0;
        foreach ($values as $value) {
            $term = $value - $carry;
            $next = $sum + $term;
            $carry = ($next - $sum) - $term;
            $sum = $next;
        }
        return $sum;
    }

    /**
     * The exact 80% interval for a Poisson mean having seen $k events: the
     * rate per unit of exposure is this over the exposure.
     *
     * @return array{0: float, 1: float}
     */
    public static function poisson(int $k): array
    {
        $low = $k === 0 ? 0.0 : self::solve(static fn (float $m): float => 1.0 - GammaPoisson::lowerRegularized((float) $k, $m), 1 - self::LOW, $k);
        // P(X <= k | m) = 1 - P(k + 1, m), which falls as m grows.
        $high = self::solve(static fn (float $m): float => 1.0 - GammaPoisson::lowerRegularized((float) ($k + 1), $m), self::LOW, $k);

        return [$low, $high];
    }

    /**
     * The m where the falling function $f reaches $target, by bisection.
     *
     * @param \Closure(float): float $f decreasing in m
     */
    private static function solve(\Closure $f, float $target, int $k): float
    {
        $lo = 0.0;
        $hi = max(10.0, 4.0 * ($k + 5));
        while ($f($hi) > $target) {
            $hi *= 2;
        }
        for ($i = 0; $i < 100; $i++) {
            $mid = ($lo + $hi) / 2;
            if ($f($mid) > $target) {
                $lo = $mid;
            } else {
                $hi = $mid;
            }
        }

        return ($lo + $hi) / 2;
    }

    /** @param list<float> $sorted */
    private static function quantile(array $sorted, float $q): float
    {
        $n = count($sorted);
        $pos = $q * ($n - 1);
        $i = (int) floor($pos);
        $j = min($n - 1, $i + 1);

        return $sorted[$i] + ($sorted[$j] - $sorted[$i]) * ($pos - $i);
    }
}
