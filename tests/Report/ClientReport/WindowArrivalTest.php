<?php

declare(strict_types=1);

namespace Tests\Report\ClientReport;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\ClientReport\WindowArrival;
use Prosper202\Report\LateSales\LagCurve;
use Prosper202\Report\LateSales\LateSalesEstimate;

final class WindowArrivalTest extends TestCase
{
    public function testAWindowsShareCountsItsOlderClicksAsComplete(): void
    {
        // 900 clicks past the horizon, 100 recent with 40 sales' worth in: 94%.
        self::assertEqualsWithDelta(0.94, WindowArrival::windowShare(1000, 100, 40.0), 1e-12);
        self::assertSame(1.0, WindowArrival::windowShare(0, 0, 0.0));
        $below = WindowArrival::windowShare(50, 100, 40.0);
        self::assertEqualsWithDelta(0.4, $below, 1e-12, 'a total below the recent count is the recent count');
        self::assertSame(1.0, WindowArrival::windowShare(10, 10, 12.0));
    }

    public function testTheCurveLeansOnThePresetUntilSalesAreMeasured(): void
    {
        $none = WindowArrival::curve([], 30, 'days');
        self::assertSame(0, $none['measured']);
        self::assertSame(0.0, $none['weight']);
        self::assertSame(LagCurve::preset('days', 30)->at(1.0), $none['curve']->at(1.0));

        // Twenty sales all in the first hour: half their own curve, half the preset's.
        $own = WindowArrival::curve([0 => LateSalesEstimate::SHRINK], 30, 'days');
        self::assertSame(0.5, $own['weight']);
        $halfway = 0.5 + 0.5 * LagCurve::preset('days', 30)->at(1.0);
        self::assertEqualsWithDelta($halfway, $own['curve']->at(1.0), 1e-12);
    }

    public function testTheSpreadOfASalesValue(): void
    {
        self::assertSame(1.0, WindowArrival::saleValueSpread(4, 40.0, 400.0), 'four sales of 10');
        $nineAndOne = WindowArrival::saleValueSpread(2, 10.0, 9.0 ** 2 + 1.0 ** 2);
        self::assertEqualsWithDelta(1.64, $nineAndOne, 1e-12, 'sales of 9 and 1');
        self::assertNull(WindowArrival::saleValueSpread(3, 0.0, 0.0));
    }
}
