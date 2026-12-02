<?php

declare(strict_types=1);

namespace Prosper202\Report\LateSales;

/**
 * The sales still to come for a run of recent days of one traffic source,
 * a gamma-Poisson projection with clicks as the exposure.
 *
 * A day's seen sales are Poisson(clicks × rate × arrived), arrived being
 * the share of its clicks' sales the lag curve says are in by now. The rate
 * of sales per click is pooled over the run, so a young day leans on it
 * rather than on its own few sales: each day's rate is gamma with shape
 * PRIOR_STRENGTH + its seen sales and rate PRIOR_STRENGTH / pooled rate +
 * its clicks × arrived, and its unseen sales, Poisson(clicks × (1 − arrived)
 * × rate), are then negative binomial.
 *
 * Where the caller knows a rate for these clicks (the source's sales per
 * click over the history window), the pooled rate leans on it by
 * PRIOR_STRENGTH sales' worth, sales or none: one sale on clicks whose
 * curve says almost nothing can be in yet is not a rate of thousands. The
 * caller passes only a rate measured on at least that many sales
 * (LateSalesEstimate::isARate()), or the weight outruns the evidence. With
 * no such rate the run's own is used only once a tenth of its clicks'
 * sales can be in (MIN_OWN_ARRIVED) and it is at most one sale per click;
 * otherwise the projection is not known, which is not 0 to come. A run of
 * its own with no sale reads its rate as half a sale over what is in (the
 * mean of Gamma(0.5, clicks arrived)), not as 0 with nothing to come.
 *
 * A click is one sale at most, so no day expects more than its clicks less
 * its sales, its range included.
 */
final class Projector
{
    /** How many sales' worth of weight the pooled rate carries on each day, and the history rate on the run. */
    public const float PRIOR_STRENGTH = 3.0;

    /** No day is counted as having less than this share in: a click a minute old. */
    public const float MIN_ARRIVED = 1e-4;

    /** With no history rate, the share of the run's sales that must be in before its own rate is one. */
    public const float MIN_OWN_ARRIVED = 0.1;

    private function __construct()
    {
    }

    /**
     * @param list<array{units: float|int, arrived: float, seen: int}> $days
     * @param ?float $historyRate sales per click these clicks are expected to convert at, if known
     * @return array{rate: ?float, known: bool, to_come: float, variance: float,
     *   days: list<array{to_come: float, variance: float, low: int, high: int}>}
     */
    public static function project(array $days, float $low, float $high, ?float $historyRate = null): array
    {
        $seenAll = 0;
        $units = 0.0;
        $exposure = 0.0;
        $stillToArrive = 0.0;
        $prepared = [];
        foreach ($days as $day) {
            if ($day['units'] < 0 || $day['seen'] < 0) {
                throw new \InvalidArgumentException('A day has negative clicks or sales');
            }
            $arrived = min(1.0, max(self::MIN_ARRIVED, $day['arrived']));
            $prepared[] = ['units' => (float) $day['units'], 'arrived' => $arrived, 'seen' => $day['seen'],
                'ceiling' => max(0.0, (float) $day['units'] - $day['seen'])];
            $seenAll += $day['seen'];
            $units += $day['units'];
            $exposure += $day['units'] * $arrived;
            $stillToArrive += $day['units'] * (1 - $arrived);
        }
        if ($historyRate !== null && !($historyRate >= 0.0 && is_finite($historyRate))) {
            throw new \InvalidArgumentException('A history rate is a sales per click of 0 or more, not ' . var_export($historyRate, true));
        }

        // The rate and how sure of it the run is: Gamma(shape, inverse scale).
        if ($historyRate !== null && $historyRate > 0.0) {
            $shape = self::PRIOR_STRENGTH + $seenAll;
            $scale = self::PRIOR_STRENGTH / $historyRate + $exposure;
            $rate = min(1.0, $shape / $scale);
            $known = true;
        } elseif ($units <= 0.0) {
            [$shape, $scale, $rate, $known] = [0.0, 0.0, 0.0, true];
        } else {
            $shape = $seenAll + 0.5;
            $scale = $exposure;
            $rate = ($seenAll > 0 ? $seenAll : 0.5) / $exposure;
            $known = $exposure >= self::MIN_OWN_ARRIVED * $units && $rate <= 1.0;
        }
        $leansOnHistory = $historyRate !== null && $historyRate > 0.0;
        if (!$known) {
            $out = array_map(static fn (): array => ['to_come' => 0.0, 'variance' => 0.0, 'low' => 0, 'high' => 0], $prepared);

            return ['rate' => null, 'known' => false, 'to_come' => 0.0, 'variance' => 0.0, 'days' => $out];
        }

        $out = [];
        $toCome = 0.0;
        $variance = 0.0;
        $ceilingAll = 0.0;
        foreach ($prepared as $day) {
            $ceilingAll += $day['ceiling'];
            if ($rate <= 0.0 || $day['units'] <= 0.0) {
                $out[] = ['to_come' => 0.0, 'variance' => 0.0, 'low' => 0, 'high' => 0];
                continue;
            }
            $a = self::PRIOR_STRENGTH + $day['seen'];
            $b = self::PRIOR_STRENGTH / $rate + $day['units'] * $day['arrived'];
            $c = $day['units'] * (1 - $day['arrived']);
            $p = $b / ($b + $c);
            $mean = min($day['ceiling'], $a * (1 - $p) / $p);
            $var = min($a * (1 - $p) / ($p * $p), $day['ceiling'] ** 2 / 4);
            [$lo, $hi] = $c <= 0.0 ? [0, 0] : NegativeBinomial::quantiles($a, $p, [$low, $high]);
            $cap = (int) floor($day['ceiling']);
            $out[] = ['to_come' => $mean, 'variance' => $var, 'low' => min($lo, $cap), 'high' => min($hi, $cap)];
            $toCome += $mean;
            $variance += $var;
        }

        // The run's spread also covers not knowing the pooled rate itself:
        // unseen ~ Poisson(rate × clicks still to arrive), rate ~
        // Gamma(shape, scale). A run with no sale of its own that leans on
        // the history rate takes the days' spread alone: a run barely begun
        // would otherwise read as knowing nothing.
        if ($rate > 0.0 && ($seenAll > 0 || !$leansOnHistory)) {
            $p = $scale / ($scale + $stillToArrive);
            if ($p < 1.0) {
                $variance = max($variance, min($shape * (1 - $p) / ($p * $p), $ceilingAll ** 2 / 4));
            }
        }

        return ['rate' => $rate, 'known' => true, 'to_come' => $toCome, 'variance' => $variance, 'days' => $out];
    }
}
