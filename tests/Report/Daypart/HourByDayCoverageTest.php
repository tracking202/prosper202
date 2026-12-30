<?php

declare(strict_types=1);

namespace Tests\Report\Daypart;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\Daypart\HourByDayCoverage;

/**
 * Which hours of the week a stretch of time reaches, on the account's clock:
 * an hour counts when a real instant of it lies in the stretch.
 */
final class HourByDayCoverageTest extends TestCase
{
    private static function localTime(string $local, string $zone): int
    {
        return (new \DateTimeImmutable($local, new \DateTimeZone($zone)))->getTimestamp();
    }

    public function testAWeekReachesEveryHour(): void
    {
        $monday = self::localTime('2026-06-01 00:00', 'America/New_York');
        self::assertSame([], HourByDayCoverage::missing($monday, $monday + 7 * 86400 - 1, 'America/New_York', false));
        self::assertCount(1, HourByDayCoverage::missing($monday, $monday + 7 * 86400 - 3601, 'America/New_York', false), 'Sunday 11pm not reached');
        self::assertSame([[6, 23]], HourByDayCoverage::missing($monday, $monday + 7 * 86400 - 3601, 'America/New_York', false));
    }

    public function testMondayAndTuesdayAfternoon(): void
    {
        $monday = self::localTime('2026-06-01 00:00', 'America/New_York');
        $missing = HourByDayCoverage::missing($monday + 1800, $monday + (24 + 15) * 3600 - 1, 'America/New_York', false);
        self::assertCount(129, $missing);
        self::assertSame([1, 15], $missing[0]);
        self::assertSame(
            'Tuesday 3:00 PM to 12:00 AM; Wednesday, Thursday, Friday, Saturday and Sunday all day',
            HourByDayCoverage::describe($missing, false)
        );
        self::assertSame([], HourByDayCoverage::missing($monday + 1800, $monday + (24 + 15) * 3600 - 1, 'America/New_York', true), 'every hour of the day was reached');
    }

    public function testAnHourCountsWhenAnyInstantOfItIsReached(): void
    {
        // 10:59:59 to 12:00:00 reaches 10, 11 and 12 o'clock
        $start = self::localTime('2026-06-03 10:59:59', 'UTC');
        $missing = HourByDayCoverage::missing($start, $start + 3601, 'UTC', true);
        self::assertSame(21, count($missing));
        self::assertNotContains([0, 10], $missing);
        self::assertNotContains([0, 11], $missing);
        self::assertNotContains([0, 12], $missing);
        self::assertSame('Every day 12:00 AM to 10:00 AM, 1:00 PM to 12:00 AM', HourByDayCoverage::describe($missing, true));
    }

    public function testTheClockOfAHalfHourZone(): void
    {
        // Kolkata is UTC+5:30: 18:30 UTC Sunday is Monday 00:00 there.
        $start = (new \DateTimeImmutable('2026-05-31T18:30:00Z'))->getTimestamp();
        $missing = HourByDayCoverage::missing($start, $start + 86400 - 1, 'Asia/Kolkata', false);
        self::assertCount(144, $missing);
        self::assertSame([1, 0], $missing[0], 'Monday reached whole, nothing of Tuesday');
    }

    public function testTheHourASpringForwardSkipsNeedsAnotherWeek(): void
    {
        // New York skips 2:00 to 3:00 on Sunday 8 March 2026.
        $from = self::localTime('2026-03-02 00:00', 'America/New_York');
        $to = self::localTime('2026-03-08 23:59:59', 'America/New_York');
        self::assertSame([[6, 2]], HourByDayCoverage::missing($from, $to, 'America/New_York', false));
        self::assertSame('Sunday 2:00 AM to 3:00 AM', HourByDayCoverage::describe([[6, 2]], false));
        $to = self::localTime('2026-03-15 23:59:59', 'America/New_York');
        self::assertSame([], HourByDayCoverage::missing($from, $to, 'America/New_York', false), 'the next Sunday has one');
        // A fall-back hour is reached twice, and once is enough.
        $from = self::localTime('2026-10-26 00:00', 'America/New_York');
        $to = self::localTime('2026-11-01 23:59:59', 'America/New_York');
        self::assertSame([], HourByDayCoverage::missing($from, $to, 'America/New_York', false));
    }

    public function testAStretchThatEndsBeforeItStartsReachesNothing(): void
    {
        self::assertCount(168, HourByDayCoverage::missing(2000000000, 1999999999, 'UTC', false));
        self::assertCount(24, HourByDayCoverage::missing(2000000000, 1999999999, 'UTC', true));
        self::assertSame('Every day all day', HourByDayCoverage::describe(HourByDayCoverage::missing(2, 1, 'UTC', true), true));
    }

    public function testDaysOutOfOrderAreDescribedInWeekOrder(): void
    {
        self::assertSame(
            'Monday and Tuesday all day; Wednesday 12:00 AM to 1:00 AM; Saturday all day',
            HourByDayCoverage::describe([
                ...array_map(static fn (int $h): array => [0, $h], range(0, 23)),
                ...array_map(static fn (int $h): array => [1, $h], range(0, 23)),
                [2, 0],
                ...array_map(static fn (int $h): array => [5, $h], range(0, 23)),
            ], false)
        );
    }
}
