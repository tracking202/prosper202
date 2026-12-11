<?php

declare(strict_types=1);

namespace Prosper202\Report\Geo;

/**
 * The shares GET /reports/geo works out from its sums before GeoConfidence
 * reads them. They are not report metrics (ReportMetricsAreOneFormulaTest
 * keeps those in SQL), and each is a share from 0 to 1.
 */
final class GeoInputs
{
    private function __construct()
    {
    }

    /**
     * The share of a location's cost whose sales have had time to arrive:
     * its cost older than the horizon counts whole, its recent cost as its
     * exposure. 1 when it has no cost or no recent cost.
     *
     * @param ?array{recent: float, exposure: float} $recent
     */
    public static function arrivedShare(float $cost, ?array $recent): float
    {
        if ($recent === null || !($cost > 0.0)) {
            return 1.0;
        }

        return max(0.0, min(1.0, ($cost - $recent['recent'] + $recent['exposure']) / $cost));
    }

    /** A part of the window's cost as a share of it, to 4 places; 0 when there is no cost. */
    public static function share(float $part, float $total): float
    {
        return $total > 0.0 ? round(max(0.0, min(1.0, $part / $total)), 4) : 0.0;
    }
}
