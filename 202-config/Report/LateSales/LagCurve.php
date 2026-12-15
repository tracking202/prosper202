<?php

declare(strict_types=1);

namespace Prosper202\Report\LateSales;

/**
 * How a click's sales arrive over time: at(x) is the share of the sales that
 * arrive within the horizon which have arrived x days after the click. A
 * curve is piecewise linear over one grid, hourly for the first two days and
 * daily after (grid()), so two curves of one horizon blend point by point.
 *
 * "Final" is the sales within the horizon: a sale later than that is not
 * expected by this curve, and the report counts the measured ones apart.
 */
final class LagCurve
{
    /** Hourly knots up to this many days, daily after. */
    public const int HOURLY_DAYS = 2;

    /**
     * Shapes for a business whose own sales are too few to measure: a
     * log-normal by its median days and spread.
     */
    public const array PRESETS = [
        'fast'  => ['label' => 'Mostly the same day', 'median' => 0.15, 'sigma' => 1.7],
        'days'  => ['label' => 'Within a few days', 'median' => 1.2, 'sigma' => 1.5],
        'trial' => ['label' => 'Trial to paid', 'median' => 13.0, 'sigma' => 0.55],
        'long'  => ['label' => 'Long sales cycle', 'median' => 28.0, 'sigma' => 0.9],
    ];

    /** @param list<float> $shares the share arrived at each grid() point */
    private function __construct(private readonly int $horizonDays, private readonly array $shares)
    {
    }

    /**
     * The knots in days: 0, 1/24 … 2, then 3 … the horizon.
     *
     * @return list<float>
     */
    public static function grid(int $horizonDays): array
    {
        self::checkHorizon($horizonDays);
        $grid = [];
        for ($h = 0; $h <= self::HOURLY_DAYS * 24; $h++) {
            $grid[] = $h / 24.0;
        }
        for ($d = self::HOURLY_DAYS + 1; $d <= $horizonDays; $d++) {
            $grid[] = (float) $d;
        }

        return $grid;
    }

    /**
     * The number of grid() intervals: bucket b of a measurement covers
     * [grid[b], grid[b + 1]).
     */
    public static function bucketCount(int $horizonDays): int
    {
        return count(self::grid($horizonDays)) - 1;
    }

    /**
     * The bucket a sale that many seconds after its click falls in, or -1
     * when it came at or after the horizon, which no bucket holds. A
     * negative delay is a sale stamped before its click and counts as 0.
     */
    public static function bucketOf(int $seconds, int $horizonDays): int
    {
        self::checkHorizon($horizonDays);
        $seconds = max(0, $seconds);
        if ($seconds >= $horizonDays * 86400) {
            return -1;
        }
        if ($seconds < self::HOURLY_DAYS * 86400) {
            return intdiv($seconds, 3600);
        }

        return self::HOURLY_DAYS * 24 + intdiv($seconds, 86400) - self::HOURLY_DAYS;
    }

    /**
     * A measured curve from sales counted by bucket (bucket => sales); null
     * when there are none. A bucket outside the grid is refused: the reader
     * counts the sales after the horizon apart.
     *
     * @param array<int, int> $buckets
     */
    public static function measured(array $buckets, int $horizonDays): ?self
    {
        $count = self::bucketCount($horizonDays);
        $mass = array_fill(0, $count, 0);
        $total = 0;
        foreach ($buckets as $bucket => $sales) {
            if (!is_int($bucket) || $bucket < 0 || $bucket >= $count) {
                throw new \InvalidArgumentException("No bucket $bucket under a $horizonDays-day horizon");
            }
            if ($sales < 0) {
                throw new \InvalidArgumentException("Bucket $bucket holds $sales sales");
            }
            $mass[$bucket] += $sales;
            $total += $sales;
        }
        if ($total === 0) {
            return null;
        }
        $shares = [0.0];
        $sum = 0;
        foreach ($mass as $sales) {
            $sum += $sales;
            $shares[] = $sum / $total;
        }
        $shares[$count] = 1.0;

        return new self($horizonDays, $shares);
    }

    /** A preset's log-normal, cut at the horizon and scaled to reach 1 there. */
    public static function preset(string $name, int $horizonDays): self
    {
        if (!isset(self::PRESETS[$name])) {
            throw new \InvalidArgumentException("No preset curve $name");
        }
        $median = self::PRESETS[$name]['median'];
        $sigma = self::PRESETS[$name]['sigma'];
        $raw = static fn (float $x): float => $x <= 0.0 ? 0.0 : self::normCdf((log($x) - log($median)) / $sigma);
        $atHorizon = $raw((float) $horizonDays);
        $shares = array_map(static fn (float $x): float => $raw($x) / $atHorizon, self::grid($horizonDays));
        $shares[count($shares) - 1] = 1.0;

        return new self($horizonDays, $shares);
    }

    /**
     * Point by point, $weight of this curve and the rest of $other's: a
     * curve measured on few sales leaning on a broader one.
     */
    public function blend(float $weight, self $other): self
    {
        if ($other->horizonDays !== $this->horizonDays) {
            throw new \InvalidArgumentException('Curves of different horizons do not blend');
        }
        if (!($weight >= 0.0 && $weight <= 1.0)) {
            throw new \InvalidArgumentException("Blend weight $weight is not in [0, 1]");
        }
        $shares = [];
        foreach ($this->shares as $i => $share) {
            $shares[] = $weight * $share + (1.0 - $weight) * $other->shares[$i];
        }

        return new self($this->horizonDays, $shares);
    }

    public function horizonDays(): int
    {
        return $this->horizonDays;
    }

    /** The share arrived $days after the click: 0 before it, 1 from the horizon on. */
    public function at(float $days): float
    {
        if ($days <= 0.0) {
            return 0.0;
        }
        if ($days >= $this->horizonDays) {
            return 1.0;
        }
        $grid = self::grid($this->horizonDays);
        $i = $days < self::HOURLY_DAYS ? (int) floor($days * 24) : self::HOURLY_DAYS * 24 + (int) floor($days) - self::HOURLY_DAYS;
        $x0 = $grid[$i];
        $x1 = $grid[$i + 1];

        return $this->shares[$i] + ($this->shares[$i + 1] - $this->shares[$i]) * ($days - $x0) / ($x1 - $x0);
    }

    /**
     * The share arrived at the middle of each bucket of the grid (each hour
     * of the first HOURLY_DAYS, then each day to the horizon), oldest bucket
     * last: what a click whose age falls in that bucket counts for.
     *
     * @return list<float>
     */
    public function atBucketMiddles(): array
    {
        $grid = self::grid($this->horizonDays);
        $shares = [];
        for ($i = 0; $i + 1 < count($grid); $i++) {
            $shares[] = $this->at(($grid[$i] + $grid[$i + 1]) / 2.0);
        }

        return $shares;
    }

    /**
     * The days after the click by which $share has arrived, to the tenth of
     * a day above it (never below, so "90% by day 6" holds).
     */
    public function daysTo(float $share): float
    {
        if (!($share > 0.0 && $share <= 1.0)) {
            throw new \InvalidArgumentException("Share $share is not in (0, 1]");
        }
        $grid = self::grid($this->horizonDays);
        foreach ($this->shares as $i => $at) {
            if ($i > 0 && $at >= $share) {
                $prev = $this->shares[$i - 1];
                $x = $grid[$i - 1] + ($grid[$i] - $grid[$i - 1]) * ($at > $prev ? ($share - $prev) / ($at - $prev) : 1.0);

                return ceil(round($x * 10, 6)) / 10;
            }
        }

        return (float) $this->horizonDays;
    }

    /**
     * Standard normal CDF, Abramowitz and Stegun 26.2.17 (error under
     * 7.5e-8), as the reference implementation computes it.
     */
    public static function normCdf(float $z): float
    {
        $t = 1 / (1 + 0.2316419 * abs($z));
        $d = 0.3989423 * exp(-$z * $z / 2);
        $p = $d * $t * (0.3193815 + $t * (-0.3565638 + $t * (1.781478 + $t * (-1.821256 + $t * 1.330274))));

        return $z > 0 ? 1 - $p : $p;
    }

    private static function checkHorizon(int $horizonDays): void
    {
        if ($horizonDays <= self::HOURLY_DAYS) {
            throw new \InvalidArgumentException('A horizon is more than ' . self::HOURLY_DAYS . " days, not $horizonDays");
        }
    }
}
