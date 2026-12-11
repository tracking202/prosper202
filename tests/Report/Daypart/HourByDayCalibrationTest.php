<?php

declare(strict_types=1);

namespace Tests\Report\Daypart;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\Daypart\HourByDayMetric;
use Prosper202\Report\Daypart\HourByDayModel;

/**
 * What the model says, measured against grids whose true rates are known:
 * seeded weeks drawn with an hour pattern, a day pattern and cells that
 * differ beyond both, thin (under a sale an hour) and thick. The 80% range
 * must hold the true figure about 8 times in 10 or more, and a bid must not
 * move on chance: on a grid where every hour sells alike, nothing moves, and
 * where hours differ, a block's bid points the way its hours truly lean.
 */
final class HourByDayCalibrationTest extends TestCase
{
    private const int RUNS = 8;

    private static function uniform(): float
    {
        return mt_rand() / mt_getrandmax();
    }

    private static function normal(): float
    {
        return sqrt(-2 * log(max(1e-12, self::uniform()))) * cos(2 * M_PI * self::uniform());
    }

    /** A Gamma(shape, 1) draw (Marsaglia and Tsang). */
    private static function gamma(float $shape): float
    {
        if ($shape < 1) {
            return self::gamma($shape + 1) * self::uniform() ** (1 / $shape);
        }
        $d = $shape - 1 / 3;
        $c = 1 / sqrt(9 * $d);
        while (true) {
            do {
                $x = self::normal();
                $v = 1 + $c * $x;
            } while ($v <= 0);
            $v **= 3;
            $u = self::uniform();
            if ($u < 1 - 0.0331 * $x ** 4 || log($u) < 0.5 * $x * $x + $d * (1 - $v + log($v))) {
                return $d * $v;
            }
        }
    }

    private static function poisson(float $mean): float
    {
        if ($mean > 60) {
            return max(0.0, round($mean + sqrt($mean) * self::normal()));
        }
        $limit = exp(-$mean);
        $k = 0;
        $p = 1.0;
        do {
            $k++;
            $p *= self::uniform();
        } while ($p > $limit);

        return (float) ($k - 1);
    }

    /**
     * A week of cells and their true rates: spend follows a daily curve,
     * each hour and day has a lognormal effect (sd $hourSd, $daySd) and each
     * cell a gamma one (coefficient of variation $cellCv). Each sale is worth
     * a lognormal amount around 50.
     *
     * @return array{0: list<list<array{x: float, c: float, v: float}>>, 1: list<list<float>>}
     */
    private static function week(int $seed, float $perCell, float $hourSd, float $daySd, float $cellCv): array
    {
        mt_srand($seed);
        $base = 0.02;
        $hours = [];
        $days = [];
        for ($h = 0; $h < 24; $h++) {
            $hours[$h] = exp($hourSd * self::normal() - $hourSd ** 2 / 2);
        }
        for ($d = 0; $d < 7; $d++) {
            $days[$d] = exp($daySd * self::normal() - $daySd ** 2 / 2);
        }
        $rows = [];
        $truth = [];
        for ($d = 0; $d < 7; $d++) {
            for ($h = 0; $h < 24; $h++) {
                $x = $perCell / $base * (0.3 + 1.4 * sin(M_PI * $h / 24) ** 2) * (0.5 + self::uniform());
                $cell = $cellCv > 0 ? self::gamma(1 / $cellCv ** 2) * $cellCv ** 2 : 1.0;
                $rate = $base * $hours[$h] * $days[$d] * $cell;
                $sales = self::poisson($x * $rate);
                $value = 0.0;
                for ($i = 0; $i < $sales; $i++) {
                    $value += 50 * exp(0.7 * self::normal() - 0.245);
                }
                $rows[$d][$h] = ['x' => $x, 'c' => $sales, 'v' => $value];
                $truth[$d][$h] = $rate;
            }
        }

        return [$rows, $truth];
    }

    /** @return array<string, array{0: float, 1: float, 2: float, 3: float}> */
    public static function worlds(): array
    {
        return [
            'thin, hours and days differ' => [0.3, 0.4, 0.2, 0.25],
            'thin, cells differ' => [0.3, 0.0, 0.0, 0.5],
            'thick, hours and days differ' => [10.0, 0.4, 0.2, 0.25],
            'thick, cells differ' => [3.0, 0.0, 0.0, 0.5],
        ];
    }

    /**
     * The share of cells whose true cost per conversion falls outside
     * the stated 80% range. Too many misses and the ranges overclaim; on a
     * thick grid a range that never misses would say nothing.
     *
     * @dataProvider worlds
     */
    public function testTheLikelyRangeHoldsTheTrueFigure(
        float $perCell,
        float $hourSd,
        float $daySd,
        float $cellCv
    ): void {
        $miss = 0;
        $cells = 0;
        for ($run = 1; $run <= self::RUNS; $run++) {
            $seed = 1000 * $run + (int) ($perCell * 10) + (int) ($cellCv * 100);
            [$rows, $truth] = self::week($seed, $perCell, $hourSd, $daySd, $cellCv);
            $fit = HourByDayModel::fit($rows, HourByDayMetric::Cpa, null);
            self::assertTrue($fit['fitted']);
            foreach ($fit['grid'] as $d => $row) {
                foreach ($row as $h => $cell) {
                    $cpa = 1 / $truth[$d][$h];
                    $cells++;
                    if ($cpa < $cell['est_lo'] || $cpa > $cell['est_hi']) {
                        $miss++;
                    }
                }
            }
        }
        $share = $miss / $cells;
        $said = sprintf('%.1f%% of true figures fall outside the 80%% ranges', 100 * $share);
        self::assertLessThanOrEqual(0.26, $share, $said);
        if ($perCell >= 3) {
            self::assertGreaterThanOrEqual(0.12, $share, "$said: the ranges are wider than they need be");
        }
    }

    /** @return array<string, array{0: float, 1: HourByDayMetric}> */
    public static function evenWeeks(): array
    {
        return [
            'thin, cpa' => [0.3, HourByDayMetric::Cpa],
            'mid, cpa' => [1.0, HourByDayMetric::Cpa],
            'thick, cpa' => [10.0, HourByDayMetric::Cpa],
            'mid, roas' => [3.0, HourByDayMetric::Roas],
        ];
    }

    /**
     * Every hour sells alike: any bid moved or hour switched off is chance
     * read as a pattern.
     *
     * @dataProvider evenWeeks
     */
    public function testAWeekWhereEveryHourSellsAlikeMovesAlmostNothing(float $perCell, HourByDayMetric $metric): void
    {
        $moved = 0;
        for ($run = 1; $run <= self::RUNS; $run++) {
            [$rows] = self::week(77 * $run + (int) ($perCell * 10), $perCell, 0.0, 0.0, 0.0);
            $fit = HourByDayModel::fit($rows, $metric, null);
            self::assertTrue($fit['fitted']);
            foreach ($fit['grid'] as $row) {
                foreach ($row as $cell) {
                    if ($cell['off'] || ($cell['adj'] ?? 0.0) != 0) {
                        $moved++;
                    }
                }
            }
        }
        $perWeek = $moved / self::RUNS;
        self::assertLessThanOrEqual(1.0, $perWeek, sprintf('%.1f of 168 hours a week moved on chance', $perWeek));
    }

    /**
     * Where hours do differ, the schedule's blocks (hours run together to
     * stay within six a day) lean the way their hours truly do: a lowered
     * block truly converts worse than the average, a raised one better.
     */
    public function testABlocksBidPointsTheWayItsHoursTrulyLean(): void
    {
        $blocks = 0;
        $wrongSpend = 0.0;
        $spend = 0.0;
        foreach ([[3.0, 0.4, 0.2, 0.25], [10.0, 0.0, 0.0, 0.5]] as [$perCell, $hourSd, $daySd, $cellCv]) {
            for ($run = 1; $run <= self::RUNS; $run++) {
                [$rows, $truth] = self::week(31 * $run + (int) $perCell, $perCell, $hourSd, $daySd, $cellCv);
                $fit = HourByDayModel::fit($rows, HourByDayMetric::Cpa, null);
                $sales = 0.0;
                $exposure = 0.0;
                foreach ($rows as $d => $row) {
                    foreach ($row as $h => $cell) {
                        $sales += $cell['x'] * $truth[$d][$h];
                        $exposure += $cell['x'];
                    }
                }
                $average = $sales / $exposure;
                foreach ($fit['schedule'] as $d => $day) {
                    foreach ($day as $block) {
                        if ($block['off'] || $block['idle'] || $block['adj'] == 0) {
                            continue;
                        }
                        $x = 0.0;
                        $expected = 0.0;
                        for ($h = $block['from']; $h < $block['to']; $h++) {
                            $x += $rows[$d][$h]['x'];
                            $expected += $rows[$d][$h]['x'] * $truth[$d][$h];
                        }
                        $lean = $expected / $x / $average;
                        $blocks++;
                        $spend += $x;
                        if ($block['adj'] < 0 ? $lean >= 1 : $lean <= 1) {
                            $wrongSpend += $x;
                        }
                    }
                }
            }
        }
        self::assertGreaterThan(50, $blocks, 'the weeks move bids where hours differ');
        $wrong = $wrongSpend / $spend;
        $said = sprintf('%.1f%% of moved blocks\' spend moved the wrong way', 100 * $wrong);
        self::assertLessThanOrEqual(0.12, $wrong, $said);
    }
}
