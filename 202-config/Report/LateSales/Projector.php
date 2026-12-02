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
 * A run with no sale yet has no pooled rate of its own, and the projection
 * then gives nothing: a slow source's first days would read as final. Where
 * the caller knows a rate for these clicks (the source's sales per click
 * over the history window), that rate stands in for the pooled one.
 */
final class Projector
{
    /** How many sales' worth of weight the pooled rate carries on each day. */
    public const float PRIOR_STRENGTH = 3.0;

    /** No day is counted as having less than this share in: a click a minute old. */
    public const float MIN_ARRIVED = 1e-4;

    /** A day this complete has nothing to come. */
    private const float COMPLETE = 0.999;

    private function __construct()
    {
    }

    /**
     * @param list<array{units: float|int, arrived: float, seen: int}> $days
     * @param ?float $fallbackRate sales per click to use when the run saw no sale
     * @return array{rate: ?float, to_come: float, variance: float,
     *   days: list<array{to_come: float, variance: float, low: int, high: int}>}
     */
    public static function project(array $days, float $low, float $high, ?float $fallbackRate = null): array
    {
        $seenAll = 0;
        $exposure = 0.0;
        $prepared = [];
        foreach ($days as $day) {
            if ($day['units'] < 0 || $day['seen'] < 0) {
                throw new \InvalidArgumentException('A day has negative clicks or sales');
            }
            $arrived = min(1.0, max(self::MIN_ARRIVED, $day['arrived']));
            $prepared[] = ['units' => (float) $day['units'], 'arrived' => $arrived, 'seen' => $day['seen']];
            $seenAll += $day['seen'];
            $exposure += $day['units'] * $arrived;
        }
        if ($fallbackRate !== null && !($fallbackRate >= 0.0 && is_finite($fallbackRate))) {
            throw new \InvalidArgumentException("A fallback rate is a sales per click of 0 or more, not $fallbackRate");
        }
        $own = $seenAll > 0 && $exposure > 0.0;
        $rate = $own ? $seenAll / $exposure : ($fallbackRate !== null && $fallbackRate > 0.0 ? $fallbackRate : null);

        $out = [];
        $toCome = 0.0;
        $variance = 0.0;
        $stillToArrive = 0.0;
        foreach ($prepared as $day) {
            $stillToArrive += $day['units'] * (1 - $day['arrived']);
            if ($rate === null || $day['units'] <= 0.0) {
                $out[] = ['to_come' => 0.0, 'variance' => 0.0, 'low' => 0, 'high' => 0];
                continue;
            }
            $a = self::PRIOR_STRENGTH + $day['seen'];
            $b = self::PRIOR_STRENGTH / $rate + $day['units'] * $day['arrived'];
            $c = $day['units'] * (1 - $day['arrived']);
            $p = $b / ($b + $c);
            $mean = $a * (1 - $p) / $p;
            $var = $a * (1 - $p) / ($p * $p);
            [$lo, $hi] = $day['arrived'] > self::COMPLETE ? [0, 0] : NegativeBinomial::quantiles($a, $p, [$low, $high]);
            $out[] = ['to_come' => $mean, 'variance' => $var, 'low' => $lo, 'high' => $hi];
            $toCome += $mean;
            $variance += $var;
        }

        // The run's spread also covers not knowing the pooled rate itself:
        // unseen ~ Poisson(rate × clicks still to arrive), rate ~
        // Gamma(seen + 0.5, clicks arrived). A rate from elsewhere was not
        // measured on these clicks.
        if ($own) {
            $r = $seenAll + 0.5;
            $p = $exposure / ($exposure + $stillToArrive);
            if ($p < 1.0) {
                $variance = max($variance, $r * (1 - $p) / ($p * $p));
            }
        }

        return ['rate' => $rate, 'to_come' => $toCome, 'variance' => $variance, 'days' => $out];
    }
}
