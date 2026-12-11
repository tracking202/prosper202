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

    /**
     * Each location's days are summed oldest first into blocks of about 5
     * expected sales, the last short block joining the one before, and the
     * blocks' Pearson spread about the location's own rate is pooled, with
     * 10 blocks' worth of Poisson as a floor's prior.
     */
    public function testDispersionIsThePooledSpreadOfEachLocationsBlocks(): void
    {
        // Rate 1 a unit: blocks of 5 expected, then the 2 left join the second.
        $days = ['A' => [
            ['exposure' => 5.0, 'sales' => 1.0],
            ['exposure' => 5.0, 'sales' => 9.0],
            ['exposure' => 2.0, 'sales' => 2.0],
        ], 'B' => [['exposure' => 100.0, 'sales' => 3.0]]];
        // Blocks 1 and 11 against means 5 and 7: (16 + 16) / 5 + ... over 1 df.
        $chi = (1.0 - 5.0) ** 2 / 5.0 + (11.0 - 7.0) ** 2 / 7.0;
        $got = GeoInputs::dispersion($days);
        self::assertSame(2, $got['blocks'], 'one block of B is no spread');
        self::assertEqualsWithDelta(($chi + 10.0) / (1.0 + 10.0), $got['dispersion'], 1e-12);
        self::assertSame(['dispersion' => 1.0, 'blocks' => 0], GeoInputs::dispersion([]));
        $even = ['A' => [['exposure' => 5.0, 'sales' => 5.0], ['exposure' => 5.0, 'sales' => 5.0]]];
        self::assertSame(1.0, GeoInputs::dispersion($even)['dispersion'], 'never below Poisson');
    }

    /**
     * A saved range of today reads the last 30 whole days in the account's
     * zone, across a daylight-saving change; a window the request names, or
     * a saved range of a week, is read as it is.
     */
    public function testAPageWithASavedRangeOfADayReadsThirtyWholeDays(): void
    {
        $zone = new \DateTimeZone('America/New_York');
        $now = (new \DateTimeImmutable('2026-11-20 15:00', $zone))->getTimestamp();
        $midnight = (new \DateTimeImmutable('2026-11-20 00:00', $zone))->getTimestamp();
        $today = [$midnight, $now];
        $got = GeoInputs::pageWindow(false, $today[0], $today[1], 'America/New_York', $now);
        self::assertTrue($got['widened']);
        self::assertSame((new \DateTimeImmutable('2026-10-21 00:00', $zone))->getTimestamp(), $got['from']);
        self::assertSame($midnight - 1, $got['to'], "today's part day is left out");
        self::assertSame(['from' => $today[0], 'to' => $today[1], 'widened' => false],
            GeoInputs::pageWindow(true, $today[0], $today[1], 'America/New_York', $now), 'a window the request named');
        $week = [$midnight - 7 * 86400, $now];
        self::assertSame(['from' => $week[0], 'to' => $week[1], 'widened' => false],
            GeoInputs::pageWindow(false, $week[0], $week[1], 'America/New_York', $now));
    }
}
