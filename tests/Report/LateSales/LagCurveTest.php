<?php

declare(strict_types=1);

namespace Tests\Report\LateSales;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\LateSales\LagCurve;

final class LagCurveTest extends TestCase
{
    public function testTheGridIsHourlyForTwoDaysThenDaily(): void
    {
        $grid = LagCurve::grid(5);

        self::assertCount(49 + 3, $grid);
        self::assertSame(0.0, $grid[0]);
        self::assertEqualsWithDelta(1 / 24, $grid[1], 1e-12);
        self::assertSame(2.0, $grid[48]);
        self::assertSame([3.0, 4.0, 5.0], array_slice($grid, 49));
        self::assertSame(51, LagCurve::bucketCount(5));
    }

    public function testADelayFallsInTheBucketWhoseIntervalHoldsIt(): void
    {
        $grid = LagCurve::grid(5);
        $edges = [0, 1, 3599, 3600, 2 * 86400 - 1, 2 * 86400, 3 * 86400 - 1, 3 * 86400, 5 * 86400 - 1];
        foreach ($edges as $seconds) {
            $b = LagCurve::bucketOf($seconds, 5);
            self::assertLessThanOrEqual($seconds, (int) round($grid[$b] * 86400), "$seconds s");
            self::assertGreaterThan($seconds, (int) round($grid[$b + 1] * 86400), "$seconds s");
        }
        self::assertSame(0, LagCurve::bucketOf(-7200, 5));
        self::assertSame(-1, LagCurve::bucketOf(5 * 86400, 5));
        self::assertSame(-1, LagCurve::bucketOf(40 * 86400, 5));
    }

    public function testAMeasuredCurveIsTheShareOfSalesByThen(): void
    {
        // Half the sales within the first hour, a quarter in day 2-3, a quarter in day 4-5.
        $curve = LagCurve::measured([0 => 2, 48 => 1, 50 => 1], 5);
        self::assertNotNull($curve);

        self::assertSame(0.0, $curve->at(0.0));
        self::assertEqualsWithDelta(0.25, $curve->at(0.5 / 24), 1e-12);
        self::assertEqualsWithDelta(0.5, $curve->at(1.0), 1e-12);
        self::assertEqualsWithDelta(0.625, $curve->at(2.5), 1e-12);
        self::assertEqualsWithDelta(0.75, $curve->at(3.5), 1e-12);
        self::assertSame(1.0, $curve->at(5.0));
        self::assertSame(1.0, $curve->at(40.0));
        // 0.5 is reached at the first hour's end; 0.75 at day 3.
        self::assertSame(0.1, $curve->daysTo(0.5));
        self::assertSame(3.0, $curve->daysTo(0.75));
    }

    public function testNoSalesIsNoCurve(): void
    {
        self::assertNull(LagCurve::measured([], 30));
        self::assertNull(LagCurve::measured([3 => 0], 30));
    }

    public function testABucketPastTheHorizonIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        LagCurve::measured([51 => 1], 5);
    }

    public function testAPresetIsItsLogNormalCutAtTheHorizon(): void
    {
        $curve = LagCurve::preset('trial', 30);
        // The log-normal F for trial (median 13, sigma 0.55) at 13 days is 0.5;
        // cut at 30 days it is 0.5 / F(30).
        $atHorizon = LagCurve::normCdf((log(30) - log(13)) / 0.55);
        self::assertEqualsWithDelta(LagCurve::normCdf(0.0) / $atHorizon, $curve->at(13.0), 1e-12);
        self::assertSame(1.0, $curve->at(30.0));
        self::assertLessThan(0.01, $curve->at(3.0));
        foreach (array_keys(LagCurve::PRESETS) as $name) {
            $previous = 0.0;
            foreach (LagCurve::grid(30) as $x) {
                $at = LagCurve::preset($name, 30)->at($x);
                self::assertGreaterThanOrEqual($previous, $at, "$name falls at $x");
                $previous = $at;
            }
        }
    }

    public function testBlendingIsPointByPoint(): void
    {
        $own = LagCurve::measured([0 => 1], 10);
        self::assertNotNull($own);
        $broad = LagCurve::preset('long', 10);
        $blend = $own->blend(0.25, $broad);

        foreach ([0.02, 0.5, 3.0, 7.5] as $x) {
            self::assertEqualsWithDelta(0.25 * $own->at($x) + 0.75 * $broad->at($x), $blend->at($x), 1e-12);
        }
    }

    public function testCurvesOfTwoHorizonsDoNotBlend(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        LagCurve::preset('days', 10)->blend(0.5, LagCurve::preset('days', 11));
    }

    /** A click counts for the share at the middle of its hour (first two days) or day. */
    public function testBucketMiddlesAreReadAtTheMiddleOfEachHourThenDay(): void
    {
        $curve = LagCurve::preset('days', 30);
        $middles = $curve->atBucketMiddles();
        self::assertCount(LagCurve::bucketCount(30), $middles);
        self::assertSame(48 + 28, count($middles));
        self::assertEqualsWithDelta($curve->at(0.5 / 24), $middles[0], 1e-12);
        self::assertEqualsWithDelta($curve->at(47.5 / 24), $middles[47], 1e-12);
        self::assertEqualsWithDelta($curve->at(2.5), $middles[48], 1e-12);
        self::assertEqualsWithDelta($curve->at(29.5), $middles[75], 1e-12);
    }
}
