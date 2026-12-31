<?php

declare(strict_types=1);

namespace Tests\Brief;

use PHPUnit\Framework\TestCase;
use Prosper202\Brief\BriefWeek;

final class BriefWeekTest extends TestCase
{
    /** @return iterable<string, array{string, string, string, string, int}> now, zone, first day, last day, hours in the week */
    public static function weeks(): iterable
    {
        yield 'Monday at six is the week that just ended' => ['2026-12-07 06:00', 'America/New_York', '2026-11-30', '2026-12-06', 168];
        yield 'the first second of Monday' => ['2026-12-07 00:00:00', 'UTC', '2026-11-30', '2026-12-06', 168];
        yield 'Sunday night is still the week before' => ['2026-12-06 23:59:59', 'UTC', '2026-11-23', '2026-11-29', 168];
        yield 'over the year' => ['2027-01-06 12:00', 'Asia/Kolkata', '2026-12-28', '2027-01-03', 168];
        yield 'the week the clocks go back' => ['2026-11-02 06:00', 'America/New_York', '2026-10-26', '2026-11-01', 169];
        yield 'the week the clocks go forward' => ['2026-03-09 06:00', 'America/New_York', '2026-03-02', '2026-03-08', 167];
        yield 'a zone whose clocks change at midnight' => ['2026-09-07 06:00', 'America/Santiago', '2026-08-31', '2026-09-06', 167];
    }

    /** @dataProvider weeks */
    public function testTheLastWholeWeekInTheAccountsZone(string $now, string $zone, string $first, string $last, int $hours): void
    {
        $tz = new \DateTimeZone($zone);
        $at = (new \DateTimeImmutable($now, $tz))->getTimestamp();
        $week = BriefWeek::before($at, $tz);

        self::assertSame([$first, $last], [$week->firstDay, $week->lastDay]);
        self::assertSame($hours * 3600 - 1, $week->to - $week->from);
        self::assertSame($first, self::day($week->from, $tz));
        self::assertNotSame($first, self::day($week->from - 1, $tz));
        self::assertSame($last, self::day($week->to, $tz));
        self::assertNotSame($last, self::day($week->to + 1, $tz));
        self::assertLessThan($at, $week->to);
    }

    private static function day(int $at, \DateTimeZone $zone): string
    {
        return (new \DateTimeImmutable('@' . $at))->setTimezone($zone)->format('Y-m-d');
    }
}
