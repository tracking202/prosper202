<?php

declare(strict_types=1);

namespace Tests\Report\ReviewPlan;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\ReviewPlan\Cadence;

/**
 * A review check runs on a Monday at 06:00 on the account's own clock, and
 * reads whole days of that clock ending before today.
 */
final class CadenceTest extends TestCase
{
    private static function local(int $at, string $zone): string
    {
        return (new \DateTimeImmutable('@' . $at))->setTimezone(new \DateTimeZone($zone))->format('Y-m-d D H:i');
    }

    private static function instant(string $local, string $zone): int
    {
        return (new \DateTimeImmutable($local, new \DateTimeZone($zone)))->getTimestamp();
    }

    /** @return iterable<string, array{string, string, string, string}> */
    public static function runs(): iterable
    {
        // cadence, now (local), zone, next run (local)
        yield 'weekly from a Wednesday' => ['weekly', '2026-12-02 10:00', 'America/New_York', '2026-12-07 Mon 06:00'];
        yield 'weekly on a Monday before six' => ['weekly', '2026-12-07 05:59', 'America/New_York', '2026-12-07 Mon 06:00'];
        yield 'weekly on a Monday at six' => ['weekly', '2026-12-07 06:00', 'America/New_York', '2026-12-14 Mon 06:00'];
        yield 'monthly past this month\'s' => ['monthly', '2026-12-08 00:00', 'Asia/Kolkata', '2027-01-04 Mon 06:00'];
        yield 'monthly before this month\'s' => ['monthly', '2026-12-01 09:00', 'Asia/Kolkata', '2026-12-07 Mon 06:00'];
        yield 'quarterly' => ['quarterly', '2026-12-02 10:00', 'UTC', '2027-01-04 Mon 06:00'];
        yield 'quarterly in spring' => ['quarterly', '2027-02-10 10:00', 'UTC', '2027-04-05 Mon 06:00'];
        yield 'twice a year' => ['half', '2027-03-02 10:00', 'Europe/London', '2027-09-06 Mon 06:00'];
        // The week New York moves its clocks: still 06:00 local.
        yield 'weekly across a clock change' => ['weekly', '2027-03-09 12:00', 'America/New_York', '2027-03-15 Mon 06:00'];
        yield 'a half-hour zone' => ['weekly', '2026-12-06 23:59', 'Asia/Kolkata', '2026-12-07 Mon 06:00'];
    }

    /** @dataProvider runs */
    public function testTheNextRunIsAMondayAtSixLocal(string $cadence, string $now, string $zone, string $expected): void
    {
        $next = Cadence::nextRunAt($cadence, self::instant($now, $zone), new \DateTimeZone($zone));
        self::assertNotNull($next);
        self::assertSame($expected, self::local($next, $zone));
    }

    public function testOnceRunsNowAndThenNeverAndLaunchNeverRunsByItself(): void
    {
        $zone = new \DateTimeZone('UTC');
        self::assertSame(1_800_000_000, Cadence::nextRunAt('once', 1_800_000_000, $zone));
        self::assertNull(Cadence::nextRunAt('once', 1_800_000_000, $zone, true));
        self::assertNull(Cadence::nextRunAt('launch', 1_800_000_000, $zone));
        $this->expectException(\InvalidArgumentException::class);
        Cadence::nextRunAt('daily', 1_800_000_000, $zone);
    }

    public function testTheWindowEndsBeforeTodayOnTheAccountsClock(): void
    {
        // 2026-12-02 03:00 UTC is still Dec 1 in New York and already Dec 2 in Kolkata.
        $now = self::instant('2026-12-02 03:00', 'UTC');
        self::assertSame(['2026-11-17', '2026-11-30'], Cadence::window($now, 14, 0, new \DateTimeZone('America/New_York')));
        self::assertSame(['2026-11-18', '2026-12-01'], Cadence::window($now, 14, 0, new \DateTimeZone('Asia/Kolkata')));
        self::assertSame(['2026-11-11', '2026-11-24'], Cadence::window($now, 14, 7, new \DateTimeZone('Asia/Kolkata')));
        self::assertSame(['2026-12-01', '2026-12-01'], Cadence::window($now, 1, 0, new \DateTimeZone('Asia/Kolkata')));
    }

    public function testHoursOfTheDayLookBackAQuarter(): void
    {
        self::assertSame(90, Cadence::defaultLookback('weekly', 'hours_of_day'));
        self::assertSame(14, Cadence::defaultLookback('weekly', 'wasted_spend'));
        self::assertSame(180, Cadence::defaultLookback('half', 'countries'));
    }
}
