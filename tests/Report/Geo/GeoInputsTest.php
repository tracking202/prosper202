<?php

declare(strict_types=1);

namespace Tests\Report\Geo;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\Geo\GeoInputs;

final class GeoInputsTest extends TestCase
{
    public function testOldCostCountsWholeAndRecentCostAsItsExposure(): void
    {
        // 100 of cost, 40 of it recent with a quarter of its sales in: 60 + 10.
        self::assertEqualsWithDelta(0.7, GeoInputs::arrivedShare(100.0, ['recent' => 40.0, 'exposure' => 10.0]), 1e-12);
        self::assertSame(1.0, GeoInputs::arrivedShare(100.0, null));
        self::assertSame(1.0, GeoInputs::arrivedShare(0.0, ['recent' => 0.0, 'exposure' => 0.0]));
        // Rounding in the sums never takes the share out of 0 to 1.
        self::assertSame(1.0, GeoInputs::arrivedShare(10.0, ['recent' => 5.0, 'exposure' => 5.000001]));
        self::assertSame(0.0, GeoInputs::arrivedShare(10.0, ['recent' => 10.000001, 'exposure' => 0.0]));
    }

    public function testAShareOfNoCostIsNone(): void
    {
        self::assertSame(0.3333, GeoInputs::share(1.0, 3.0));
        self::assertSame(0.0, GeoInputs::share(5.0, 0.0));
        self::assertSame(1.0, GeoInputs::share(3.0000001, 3.0));
    }
}
