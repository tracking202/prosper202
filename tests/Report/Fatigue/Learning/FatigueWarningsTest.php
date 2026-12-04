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
        $cal = $fit['calibrated'];
        self::assertNotNull($cal);
        self::assertSame('time', $cal['axis']);
        self::assertEqualsWithDelta(log(2), $cal['bias'], 1e-12);
        self::assertEqualsWithDelta(log(2), $cal['lo'], 1e-12);
        self::assertEqualsWithDelta(log(2), $cal['hi'], 1e-12);
        self::assertSame([10, 10], [$cal['fitted_on'], $cal['held_out']]);
        self::assertSame(10, $cal['held_out_covered']);
        $range = FatigueWarnings::range(10, 1000.0, 1000.0, $cal);
        self::assertSame(20, $range['in']);
        self::assertSame(['in' => 20, 'lo' => 20, 'hi' => 20], $range);
    }

    public function testEachEndIsItsOwnTailsConformalRank(): void
    {
        // n = 18: ranks floor(1.9) = 1 and ceil(17.1) = 18; n = 19: 2 and 18; n = 8: both past the residuals.
        self::assertSame([1.0, 18.0], FatigueWarnings::ends(array_map('floatval', array_reverse(range(1, 18)))));
        self::assertSame([2.0, 18.0], FatigueWarnings::ends(array_map('floatval', range(1, 19))));
        self::assertSame([-INF, INF], FatigueWarnings::ends(array_map('floatval', range(1, 8))));
    }

    public function testTooFewForecastsCalibrateNothing(): void
    {
        [$history, $replay] = self::forecasts(FatigueWarnings::MIN - 1, 2.0);
        $fit = FatigueWarnings::fit($history, $replay, 15.0);
        self::assertSame(FatigueWarnings::MIN - 1, $fit['graded']);
        self::assertNull($fit['calibrated']);
    }

    public function testNoTargetGradesNoForecast(): void
    {
        [$history, $replay] = self::forecasts(20, 2.0);
        self::assertSame(['graded' => 0, 'model_covered' => 0, 'calibrated' => null], FatigueWarnings::fit($history, $replay, null));
    }

    public function testAForecastThatNeverCameTrueOpensTheLaterEnd(): void
    {
        [$history, $replay] = self::forecasts(20, 2.0, never: [15, 17, 19]);
        $cal = FatigueWarnings::fit($history, $replay, 15.0)['calibrated'];
        self::assertSame(INF, $cal['hi']);
        self::assertSame(INF, FatigueWarnings::range(10, 1.0, 1.0, $cal)['hi']);
    }

    public function testTheExposureAxisScalesTheForecastByTheAdsExposuresNow(): void
    {
        $cal = ['axis' => 'exposure', 'bias' => 0.0, 'lo' => -INF, 'hi' => INF];
        self::assertSame(['in' => 20, 'lo' => 1, 'hi' => INF], FatigueWarnings::range(10, 2000.0, 1000.0, $cal));
        self::assertNull(FatigueWarnings::range(null, 1.0, 1.0, $cal));
        self::assertNull(FatigueWarnings::range(0, 1.0, 1.0, $cal));
    }

    /**
     * $n ads, each forecast once to cross in 6 to 15 days, whose 7-day rate
     * then reaches the bar $late times as long after (an ad in $never runs 60
     * days without).
     *
     * @param list<int> $never
     */
    private static function forecasts(int $n, float $late, array $never = []): array
    {
        $ads = [];
        $days = [];
        for ($i = 0; $i < $n; $i++) {
            $d = 100 + $i;
            $cross = 6 + $i % 10;
            // The 7-day rate is at the bar (0.1 * 10 / 15) once 5 of its 7 days are at half the rate.
            $low = $d + (int) round($late * $cross) - 4;
            $rows = [];
            for ($t = $d - 20; $t <= $d + 60; $t++) {
                $rows[] = ['d' => $t, 'impr' => 1000, 'clicks' => in_array($i, $never, true) || $t < $low ? 100 : 50];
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
