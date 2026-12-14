<?php

declare(strict_types=1);

namespace Prosper202\Report\ClientReport;

use Prosper202\Report\LateSales\LagCurve;
use Prosper202\Report\LateSales\LateSalesEstimate;

/**
 * How much of a client report window's sales has arrived: the account's
 * delay curve, and a window's share from its clicks' ages. The reads are
 * ReportsController::clientReportArrived()'s; the arithmetic is here.
 */
final class WindowArrival
{
    private function __construct()
    {
    }

    /**
     * The account's curve: measured on its converted clicks by bucket,
     * leaning on the preset by LateSalesEstimate::SHRINK sales' worth.
     *
     * @param array<int, int> $buckets LagCurve bucket => sales
     * @return array{curve: LagCurve, measured: int, weight: float}
     */
    public static function curve(array $buckets, int $horizonDays, string $fallback): array
    {
        $preset = LagCurve::preset($fallback, $horizonDays);
        $measured = array_sum($buckets);
        $own = LagCurve::measured($buckets, $horizonDays);
        if ($own === null) {
            return ['curve' => $preset, 'measured' => 0, 'weight' => 0.0];
        }
        $weight = $measured / ($measured + LateSalesEstimate::SHRINK);

        return ['curve' => $own->blend($weight, $preset), 'measured' => $measured, 'weight' => $weight];
    }

    /**
     * A window's share arrived: its clicks older than the horizon have had
     * every sale, its recent ones the curve at their age ($recentArrived is
     * their clicks times their share). A count that disagrees (a rollup
     * between the reads) never takes it above 1 or below what is recent.
     */
    public static function windowShare(int $windowClicks, int $recentClicks, float $recentArrived): float
    {
        $older = max(0, $windowClicks - $recentClicks);
        $total = $older + $recentClicks;

        return $total > 0 ? min(1.0, ($older + $recentArrived) / $total) : 1.0;
    }

    /**
     * 1 + the squared coefficient of variation of a sale's value, from the
     * window's sales, their total value and the sum of its squares:
     * n·Σv² / (Σv)². Null when the sales had no value.
     */
    public static function saleValueSpread(int $sales, float $total, float $squares): ?float
    {
        if (!($total > 0) || $sales <= 0) {
            return null;
        }

        return max(1.0, $sales * $squares / ($total * $total));
    }
}
