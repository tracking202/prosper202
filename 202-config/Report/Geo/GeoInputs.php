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

    /** Whole days the page reads when the saved range is shorter than WIDEN_BELOW_DAYS. */
    public const int DEFAULT_DAYS = 30;

    /** A saved range shorter than this many days is too short to call a location on. */
    public const int WIDEN_BELOW_DAYS = 6;

    /**
     * The window the Analyze page reads. The saved range is the one every
     * report shares, often today, and a day calls almost no location; so
     * unless the request named a window, a saved range shorter than
     * WIDEN_BELOW_DAYS reads the last DEFAULT_DAYS whole days (today's part
     * day left out, each midnight in $timezone). The saved range is not
     * changed.
     *
     * @return array{from: int, to: int, widened: bool}
     */
    public static function pageWindow(bool $requestNamedWindow, int $savedFrom, int $savedTo, string $timezone, int $now): array
    {
        if ($requestNamedWindow || $savedTo - $savedFrom >= self::WIDEN_BELOW_DAYS * 86400) {
            return ['from' => $savedFrom, 'to' => $savedTo, 'widened' => false];
        }
        $zone = new \DateTimeZone($timezone);
        $today = (new \DateTimeImmutable('@' . $now))->setTimezone($zone)->format('Y-m-d');
        $first = (new \DateTimeImmutable($today, new \DateTimeZone('UTC')))
            ->modify('-' . self::DEFAULT_DAYS . ' days')
            ->format('Y-m-d');
        $from = \DateTimeImmutable::createFromFormat('!Y-m-d', $first, $zone);
        $to = \DateTimeImmutable::createFromFormat('!Y-m-d', $today, $zone);
        if ($from === false || $to === false) {
            throw new \RuntimeException("Geo Confidence could not read the days before $today in $timezone");
        }

        return ['from' => $from->getTimestamp(), 'to' => $to->getTimestamp() - 1, 'widened' => true];
    }

    /** Days are summed into blocks expected to hold at least this many sales before they are compared. */
    public const float BLOCK_SALES = 5.0;

    /** Blocks' worth of Poisson (a dispersion of 1) the measured dispersion is pooled with. */
    public const float PRIOR_BLOCKS = 10.0;

    /**
     * How much more the locations' sales vary from day to day than
     * Poisson would have them (quasi-Poisson's dispersion, GeoConfidence's
     * `$dispersion`): each location's days, oldest first, summed into
     * blocks expected to hold BLOCK_SALES sales at its own rate, compared
     * with that rate (Pearson's statistic over its degrees of freedom, a
     * block less a location), pooled with PRIOR_BLOCKS blocks' worth of 1
     * and never under 1. Sales that come in clumps, or days that sell
     * unlike each other, raise it; a location with fewer than two blocks
     * says nothing.
     *
     * @param array<string, list<array{exposure: float, sales: float}>> $days by location, oldest first;
     *   exposure is the day's cost whose sales have had time to arrive
     * @return array{dispersion: float, blocks: int} blocks: how many it was read from
     */
    public static function dispersion(array $days): array
    {
        $chi = 0.0;
        $df = $counted = 0;
        foreach ($days as $cells) {
            $exposure = array_sum(array_column($cells, 'exposure'));
            $sales = array_sum(array_column($cells, 'sales'));
            if (!($exposure > 0.0) || !($sales > 0.0)) {
                continue;
            }
            $rate = $sales / $exposure;
            $blocks = [];
            $e = $c = 0.0;
            foreach ($cells as $cell) {
                $e += max(0.0, $cell['exposure']);
                $c += max(0.0, $cell['sales']);
                if ($e * $rate >= self::BLOCK_SALES) {
                    $blocks[] = [$e, $c];
                    $e = $c = 0.0;
                }
            }
            if ($blocks !== [] && ($e > 0.0 || $c > 0.0)) {
                $blocks[count($blocks) - 1][0] += $e;
                $blocks[count($blocks) - 1][1] += $c;
            }
            if (count($blocks) < 2) {
                continue;
            }
            foreach ($blocks as [$be, $bc]) {
                $mean = $be * $rate;
                $chi += ($bc - $mean) ** 2 / $mean;
            }
            $df += count($blocks) - 1;
            $counted += count($blocks);
        }

        return [
            'dispersion' => max(1.0, ($chi + self::PRIOR_BLOCKS) / ($df + self::PRIOR_BLOCKS)),
            'blocks' => $counted,
        ];
    }

    /** A part of the window's cost as a share of it, to 4 places; 0 when there is no cost. */
    public static function share(float $part, float $total): float
    {
        return $total > 0.0 ? round(max(0.0, min(1.0, $part / $total)), 4) : 0.0;
    }
}
