<?php

declare(strict_types=1);

namespace Tests\Report\Fatigue\Learning;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\Fatigue\Learning\FatigueWarnings;

final class FatigueWarningsTest extends TestCase
{
    public function testForecastsThatComeTrueTwiceAsLateMoveTheEstimateAndTheRange(): void
    {
        [$history, $replay] = self::forecasts(20, 2.0);
        $fit = FatigueWarnings::fit($history, $replay, 15.0);
        self::assertSame(20, $fit['graded']);
        // Each of the 11 after the first 9 tested against the range made from those before it: all inside.
        self::assertSame([11, 11], [$fit['checked'], $fit['checked_covered']]);
        self::assertNull($fit['calibrated'], 'every tested forecast inside is 100%, not within 5 points of 80%');
    }

    public function testARangeIsShownOnlyWhenTheTestedForecastsHoldItsCoverage(): void
    {
        self::assertSame(30, FatigueWarnings::CHECK_MIN);
        self::assertTrue(FatigueWarnings::holds(32, 40));
        self::assertTrue(FatigueWarnings::holds(34, 40), '85% is on the edge');
        self::assertTrue(FatigueWarnings::holds(30, 40), '75% is on the edge');
        self::assertFalse(FatigueWarnings::holds(35, 40));
        self::assertFalse(FatigueWarnings::holds(29, 40));
        self::assertFalse(FatigueWarnings::holds(23, 29), 'too few tested');
        self::assertFalse(FatigueWarnings::holds(8, 10), 'too few tested');
        self::assertFalse(FatigueWarnings::holds(0, 0));
    }

    public function testAnAccountWhoseForecastsSpreadAsItsRangeSaysIsShownOne(): void
    {
        // Outcomes at 1.0 to 3.0 times the forecast in a repeating order: tested against the range made from
        // those before each, 32 of the 39 tested come true inside it.
        $late = [1.6, 2.0, 2.6, 1.2, 1.8, 1.4, 2.8, 1.9, 1.0, 3.0, 2.2, 2.4];
        [$history, $replay] = self::forecasts(48, $late);
        $fit = FatigueWarnings::fit($history, $replay, 15.0);
        self::assertSame(48, $fit['graded']);
        self::assertSame(39, $fit['checked']);
        self::assertSame(32, $fit['checked_covered']);
        $cal = $fit['calibrated'];
        self::assertNotNull($cal);
        self::assertSame('time', $cal['axis']);
        self::assertSame(48, $cal['fitted_on']);
        self::assertLessThan($cal['hi'], $cal['lo']);
    }

    public function testEachEndIsItsOwnTailsConformalRank(): void
    {
        // n = 18: ranks floor(1.9) = 1 and ceil(17.1) = 18; n = 19: 2 and 18; n = 8: the later past the
        // residuals (open), so the earlier is floor(9 * 0.2) = 1; n = 3: both open.
        self::assertSame([1.0, 18.0], FatigueWarnings::ends(array_map('floatval', array_reverse(range(1, 18)))));
        self::assertSame([2.0, 18.0], FatigueWarnings::ends(array_map('floatval', range(1, 19))));
        self::assertSame([1.0, INF], FatigueWarnings::ends(array_map('floatval', range(1, 8))));
        self::assertSame([-INF, INF], FatigueWarnings::ends([1.0, 2.0, 3.0]));
    }

    public function testAnOpenLaterEndGivesTheEarlierEndTheWholeTwentyPercent(): void
    {
        // 19 outcomes, the last two never: the later end is open, so the earlier is the floor(20 * 0.2) = 4th.
        $scores = [...array_map('floatval', range(1, 17)), INF, INF];
        self::assertSame([4.0, INF], FatigueWarnings::ends($scores));
    }

    public function testTooFewForecastsCalibrateNothing(): void
    {
        [$history, $replay] = self::forecasts(FatigueWarnings::FIRST + FatigueWarnings::CHECK_MIN - 1, 2.0);
        $fit = FatigueWarnings::fit($history, $replay, 15.0);
        self::assertSame(FatigueWarnings::CHECK_MIN - 1, $fit['checked']);
        self::assertNull($fit['calibrated']);
    }

    public function testEachGradedForecastIsGivenWithTheModelsOwnRangeForThePool(): void
    {
        [$history, $replay] = self::forecasts(20, 2.0, never: [15]);
        $forecasts = FatigueWarnings::forecasts($history, $replay, 15.0);
        self::assertCount(20, $forecasts);
        foreach ($forecasts as $i => [$lo, $hi, $at]) {
            self::assertLessThanOrEqual($hi, $lo);
            self::assertSame($i === 15 ? INF : true, $i === 15 ? $at : is_finite($at));
        }
        self::assertSame([], FatigueWarnings::forecasts($history, $replay, null));
    }

    public function testNoTargetGradesNoForecast(): void
    {
        [$history, $replay] = self::forecasts(20, 2.0);
        self::assertSame(
            ['graded' => 0, 'model_covered' => 0, 'checked' => 0, 'checked_covered' => 0, 'calibrated' => null],
            FatigueWarnings::fit($history, $replay, null)
        );
    }

    public function testAForecastThatNeverCameTrueIsGradedBeyondAnyRange(): void
    {
        [$history, $replay] = self::forecasts(20, 2.0, never: [15, 17, 19]);
        $fit = FatigueWarnings::fit($history, $replay, 15.0);
        self::assertSame(20, $fit['graded'], 'each ran on twice its forecast and more without crossing');
        $cal = ['axis' => 'time', 'bias' => 0.0, 'lo' => 0.0, 'hi' => INF];
        self::assertSame(INF, FatigueWarnings::range(10, 1.0, 1.0, $cal)['hi']);
    }

    public function testACrossingIsReadOnlyFromAWindowWithEnoughEvents(): void
    {
        // The same fall at a hundredth of the volume: no window expects 20 events at the bar, so nothing is graded.
        [$history, $replay] = self::forecasts(20, 2.0, scale: 0.01);
        self::assertSame(0, FatigueWarnings::fit($history, $replay, 15.0)['graded']);
    }

    public function testTheExposureAxisScalesTheForecastByTheAdsExposuresNow(): void
    {
        $cal = ['axis' => 'exposure', 'bias' => 0.0, 'lo' => -INF, 'hi' => INF];
        self::assertSame(['in' => 20, 'lo' => 1, 'hi' => INF], FatigueWarnings::range(10, 2000.0, 1000.0, $cal));
        self::assertNull(FatigueWarnings::range(null, 1.0, 1.0, $cal));
        self::assertNull(FatigueWarnings::range(0, 1.0, 1.0, $cal));
    }

    /**
     * $n ads, each forecast once to cross in 6 to 15 days, whose rate halves
     * $late times as long after ($late a list: the i-th ad's is the
     * (i mod its length)-th), so the rate over the 14 days around a day
     * reaches the bar (0.1 * 10 / 15) about then. An ad in $never runs 60
     * days without; $scale multiplies every count.
     *
     * @param float|list<float> $late
     * @param list<int> $never
     */
    private static function forecasts(int $n, float|array $late, array $never = [], float $scale = 1.0): array
    {
        $ads = [];
        $days = [];
        for ($i = 0; $i < $n; $i++) {
            $d = 100 + $i;
            $cross = 6 + $i % 10;
            $l = is_array($late) ? $late[$i % count($late)] : $late;
            // The rate over the 14 days around t (t - 7 to t + 6) is at the bar once 10 are at half: t = low + 3.
            $low = $d + (int) round($l * $cross) - 3;
            $rows = [];
            for ($t = $d - 20; $t <= $d + 60; $t++) {
                $clicks = in_array($i, $never, true) || $t < $low ? 100 : 50;
                $rows[] = ['d' => $t, 'impr' => 1000 * $scale, 'clicks' => $clicks * $scale];
            }
            $ads[] = ['name' => "ad$i", 'days' => $rows];
            $days[$d]["ad$i"] = [0.5, -0.05, -0.02, 0.01, 10.0, (float) $cross, 1000.0, 1000.0, 0.1, 1.0, 20.0, 0.01];
        }
        ksort($days);

        return [
            ['ads' => $ads, 'has_spend' => true, 'has_conv' => true, 'first' => 80, 'last' => 100 + $n + 60],
            ['days' => $days, 'from' => 100, 'to' => 100 + $n - 1],
        ];
    }
}
