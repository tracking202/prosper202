<?php

declare(strict_types=1);

namespace Tests\Report\Daypart;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\Daypart\GammaRate;
use Prosper202\Report\Daypart\HourByDayMetric;
use Prosper202\Report\Daypart\HourByDayModel;
use Prosper202\Report\Daypart\HourByDaySchedule;

/**
 * What the model decides on grids whose answer is known without the
 * engine: the hours it cannot judge, a dead night it switches off, a
 * thin grid it leaves alone, and a schedule Google Ads will take.
 */
final class HourByDayModelTest extends TestCase
{
    /**
     * @param callable(int, int): array{0: float, 1: float, 2?: float} $cell day and hour to exposure, conversions, revenue
     * @return list<list<array{x: float, c: float, v: float}>>
     */
    private static function grid(callable $cell, int $rows = 7): array
    {
        $out = [];
        for ($d = 0; $d < $rows; $d++) {
            for ($h = 0; $h < 24; $h++) {
                $v = $cell($d, $h);
                $out[$d][$h] = ['x' => (float) $v[0], 'c' => (float) $v[1], 'v' => (float) ($v[2] ?? 0)];
            }
        }

        return $out;
    }

    public function testGridsItCannotJudgeSayWhy(): void
    {
        $noCost = HourByDayModel::fit(self::grid(fn () => [0, 2, 50]), HourByDayMetric::Cpa, null);
        self::assertFalse($noCost['fitted']);
        self::assertStringContainsString('conv_rate', $noCost['reason'], 'names the metric that works without cost');

        $noSales = HourByDayModel::fit(self::grid(fn () => [10, 0]), HourByDayMetric::Cpa, null);
        self::assertFalse($noSales['fitted']);
        self::assertStringContainsString('no conversions', $noSales['reason']);

        $noRevenue = HourByDayModel::fit(self::grid(fn () => [10, 1]), HourByDayMetric::Roas, null);
        self::assertFalse($noRevenue['fitted']);
        self::assertStringContainsString('revenue', $noRevenue['reason']);

        $negative = HourByDayModel::fit(self::grid(fn (int $d, int $h) => [$d === 2 && $h === 5 ? -1 : 10, 1]), HourByDayMetric::Cpa, null);
        self::assertFalse($negative['fitted']);
        self::assertStringContainsString('day 2, hour 5', $negative['reason']);
    }

    public function testAWrongShapeIsAnErrorNotAnAnswer(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        HourByDayModel::fit(self::grid(fn () => [10, 1], 3), HourByDayMetric::Cpa, null);
    }

    public function testAnEvenGridMovesNothing(): void
    {
        $fit = HourByDayModel::fit(self::grid(fn () => [100, 5]), HourByDayMetric::Cpa, null);
        self::assertTrue($fit['fitted']);
        self::assertEqualsWithDelta(20.0, $fit['average'], 1e-9);
        self::assertSame(0, $fit['hours_off']);
        foreach ($fit['schedule'] as $blocks) {
            self::assertSame([['from' => 0, 'to' => 24, 'off' => false, 'adj' => 0.0, 'x' => 2400.0]], $blocks);
        }
        self::assertSame(0, $fit['losing_cells']);
    }

    public function testADeadNightIsSwitchedOffAndTheEveningRaised(): void
    {
        // $100 an hour every hour; nights (0-5) sell nothing, evenings (18-21) twice as well
        $grid = self::grid(fn (int $d, int $h) => [100, $h < 6 ? 0 : ($h >= 18 && $h <= 21 ? 10 : 5)]);
        $fit = HourByDayModel::fit($grid, HourByDayMetric::Cpa, null);
        self::assertTrue($fit['fitted']);
        foreach ($fit['grid'] as $d => $row) {
            for ($h = 0; $h < 6; $h++) {
                self::assertTrue($row[$h]['off'], "day $d hour $h is off");
                self::assertGreaterThan(0.9, $row[$h]['p_lose']);
                self::assertGreaterThan(0, $row[$h]['lost']);
            }
            self::assertSame(0.5, $row[19]['adj'], "day $d's evening is raised to the cap");
        }
        self::assertSame(42, $fit['hours_off']);
        self::assertStringContainsString("Monday\t6:00 AM\t", HourByDaySchedule::googleAds($fit['schedule']));
        self::assertStringContainsString("Monday: 6:00 AM to 12:00 AM", HourByDaySchedule::onHours($fit['schedule']));
    }

    public function testAThinGridLeansOnTheAverage(): void
    {
        // three sales in the week, in three different hours: nothing to
        // tell one hour from another, so the priors take their full weight
        $sold = [[0, 9], [3, 14], [5, 20]];
        $fit = HourByDayModel::fit(self::grid(fn (int $d, int $h) => [2, in_array([$d, $h], $sold, true) ? 1 : 0]), HourByDayMetric::Cpa, null);
        self::assertSame(['cells' => 200.0, 'hours' => 200.0, 'days' => 200.0], $fit['prior_strength']);
        self::assertTrue($fit['fitted']);
        self::assertSame(0, $fit['hours_off']);
        self::assertGreaterThanOrEqual(166, $fit['thin_cells']);
        foreach ($fit['grid'] as $row) {
            foreach ($row as $cell) {
                self::assertSame(0.0, $cell['adj']);
            }
        }
    }

    public function testNoDayHasMoreThanSixRunningBlocks(): void
    {
        mt_srand(11);
        $grid = self::grid(fn () => [mt_rand(50, 400), mt_rand(0, 30)]);
        $fit = HourByDayModel::fit($grid, HourByDayMetric::Cpa, null, 3.0);
        foreach ($fit['schedule'] as $d => $blocks) {
            $running = array_filter($blocks, static fn (array $b): bool => !$b['off']);
            self::assertLessThanOrEqual(6, count($running), "day $d");
            self::assertSame(0, $blocks[0]['from']);
            self::assertSame(24, $blocks[count($blocks) - 1]['to']);
            for ($i = 1; $i < count($blocks); $i++) {
                self::assertSame($blocks[$i - 1]['to'], $blocks[$i]['from'], "day $d's blocks meet");
                self::assertNotSame($blocks[$i - 1]['off'] ? 'off' : $blocks[$i - 1]['adj'], $blocks[$i]['off'] ? 'off' : $blocks[$i]['adj'], 'neighbours differ');
            }
            foreach ($fit['grid'][$d] as $h => $cell) {
                foreach ($blocks as $b) {
                    if ($h >= $b['from'] && $h < $b['to']) {
                        self::assertSame($b['off'], $cell['off'], "day $d hour $h takes its block's setting");
                        self::assertSame($b['off'] ? null : $b['adj'], $cell['adj']);
                    }
                }
            }
        }
    }

    public function testConversionRateIsReadOnClicksInPercent(): void
    {
        $fit = HourByDayModel::fit(self::grid(fn () => [200, 4]), HourByDayMetric::ConvRate, null);
        self::assertTrue($fit['fitted']);
        self::assertEqualsWithDelta(2.0, $fit['average'], 1e-9);
        self::assertEqualsWithDelta(2.0, $fit['grid'][3][12]['est'], 0.01);
        self::assertNull($fit['grid'][3][12]['lost'], 'a shortfall in clicks is not money');
        self::assertNull($fit['losing_lost']);
        $raised = HourByDayModel::fit(self::grid(fn () => [200, 4]), HourByDayMetric::ConvRate, 4.0);
        self::assertGreaterThan(0.9, $raised['grid'][3][12]['p_lose'], 'a 2% hour against a 4% target');
    }

    public function testGoogleAndMicrosoftTextAndClock(): void
    {
        $schedule = [[
            ['from' => 0, 'to' => 6, 'off' => true, 'adj' => null],
            ['from' => 6, 'to' => 12, 'off' => false, 'adj' => -0.2],
            ['from' => 12, 'to' => 24, 'off' => false, 'adj' => 0.15],
        ]];
        $google = explode("\n", HourByDaySchedule::googleAds($schedule));
        self::assertSame("Day\tFrom\tTo\tBid adjustment", $google[0]);
        self::assertCount(15, $google, 'one row for every day is written for each of the seven');
        self::assertSame("Monday\t6:00 AM\t12:00 PM\t-20%", $google[1]);
        self::assertSame("Sunday\t12:00 PM\t12:00 AM\t+15%", $google[14]);
        $microsoft = explode("\n", HourByDaySchedule::microsoftAds($schedule));
        self::assertSame("Tuesday\t6\t0\t12\t0\t-20", $microsoft[3]);
        self::assertSame('Every day: 6:00 AM to 12:00 AM', HourByDaySchedule::onHours($schedule));
        self::assertSame('Every day: off all day', HourByDaySchedule::onHours([[['from' => 0, 'to' => 24, 'off' => true, 'adj' => null]]]));
        self::assertSame('0%', HourByDaySchedule::percent(0.0));
    }

    public function testGammaQuantileInvertsP(): void
    {
        foreach ([[0.5, 1.0], [3.0, 2.0], [40.0, 0.01], [500.0, 7.0]] as [$a, $b]) {
            foreach ([0.1, 0.5, 0.9] as $p) {
                $q = GammaRate::quantile($p, $a, $b);
                self::assertEqualsWithDelta($p, GammaRate::lowerP($a, $q * $b), 1e-9, "a $a b $b p $p");
            }
        }
        self::assertEqualsWithDelta(1 - exp(-2.0), GammaRate::lowerP(1.0, 2.0), 1e-12, 'shape 1 is the exponential');
    }
}
