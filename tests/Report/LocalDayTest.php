<?php

declare(strict_types=1);

namespace Tests\Report;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\LocalDay;
use Tests\Support\Property;
use Tests\Support\ZoneDatabase;

/**
 * A day is the instants whose date in the zone is that day: LocalDay's
 * start() is the first of them and end() the last, in every zone PHP lists,
 * on every day within a day of every change of the zone's offset since 1970
 * (documentation/invariants/time.md, TIME-05 and TIME-06).
 *
 * A day more than a day from any change has one offset from two days before
 * its midnight to two days after, so start() is midnight minus that offset
 * and the claim is arithmetic; the days near a change are the whole of what
 * can go wrong, and they are all run here.
 */
final class LocalDayTest extends TestCase
{
    /**
     * @return \Generator<array{0: string, 1: string}> zone, day
     */
    private static function daysNearAChange(): \Generator
    {
        foreach (ZoneDatabase::zones() as $name) {
            $zone = new \DateTimeZone($name);
            $days = ['2026-11-29' => true];
            foreach (ZoneDatabase::changes($zone) as $ts) {
                foreach ([$ts - 86400, $ts - 1, $ts, $ts + 86400] as $near) {
                    $days[ZoneDatabase::date($near, $zone)] = true;
                }
                // A day the zone skips whole is on neither side of the change.
                $days[ZoneDatabase::step(ZoneDatabase::date($ts - 1, $zone), '+1 day')] = true;
            }
            foreach (array_keys($days) as $day) {
                if ($day >= '1970-01-04') {
                    yield [$name, (string) $day];
                }
            }
        }
    }

    public function testADayIsTheInstantsOnItsDateInEveryZone(): void
    {
        $empty = [];
        $backwards = [];
        $checked = Property::exhaust(
            'LocalDay::start() is the first instant on the date and end() the last',
            self::daysNearAChange(),
            static function (array $case) use (&$empty, &$backwards): void {
                [$name, $day] = $case;
                $zone = new \DateTimeZone($name);
                [$y, $m, $d] = array_map(intval(...), explode('-', $day));
                $start = LocalDay::start($y, $m, $d, $zone);
                $end = LocalDay::end($y, $m, $d, $zone);
                $next = ZoneDatabase::step($day, '+1 day');
                [$ny, $nm, $nd] = array_map(intval(...), explode('-', $next));
                self::assertSame($end + 1, LocalDay::start($ny, $nm, $nd, $zone), 'the next day starts the second after');

                $changes = ZoneDatabase::changes($zone, $start - 3 * 86400);
                // No instant before the start is on the day or after it.
                self::assertLessThan($day, ZoneDatabase::date($start - 1, $zone), 'the second before the start');
                foreach ($changes as $ts) {
                    if ($ts < $start) {
                        self::assertLessThan($day, ZoneDatabase::date($ts - 1, $zone), "before the start, at $ts - 1");
                        self::assertLessThan($day, ZoneDatabase::date($ts, $zone), "before the start, at $ts");
                    }
                }
                if ($end < $start) {
                    // The zone has no such day: nothing is on it.
                    self::assertGreaterThan($day, ZoneDatabase::date($start, $zone));
                    $empty[] = "$name $day";

                    return;
                }
                self::assertSame($day, ZoneDatabase::date($start, $zone), 'the start');
                self::assertGreaterThan($day, ZoneDatabase::date($end + 1, $zone), 'the second after the end');
                // Inside, the date changes only where the offset does.
                foreach ($changes as $ts) {
                    if ($ts > $start && $ts <= $end + 1) {
                        $before = ZoneDatabase::date($ts - 1, $zone);
                        $after = ZoneDatabase::date($ts, $zone);
                        if ($after < $before) {
                            // The clock went back across midnight: the day
                            // before happens again, inside this one.
                            $backwards["$name $ts"] = $ts;

                            continue;
                        }
                        self::assertSame($day, $before, "inside, at $ts - 1");
                        if ($ts <= $end) {
                            self::assertSame($day, $after, "inside, at $ts");
                        }
                    }
                }
                if (array_filter($backwards, static fn (int $ts): bool => $ts > $start && $ts <= $end + 1) === []) {
                    self::assertSame($day, ZoneDatabase::date($end, $zone), 'the end');
                }
            }
        );
        self::assertGreaterThan(40_000, $checked, 'the zone database was read');
        // Where a date happens twice a day is not an interval, and no rule
        // for its bounds agrees with the date of every instant. PHP lists no
        // such change after 2010 (Goose Bay and St John's changed at 00:01).
        self::assertNotSame([], $backwards, 'the zone database lists the 00:01 changes this test steps over');
        self::assertLessThan(1_293_840_000, max($backwards), 'a date happens twice only before 2011');
        // Samoa skipped 2011-12-30 and Kwajalein 1993-08-21 (Kiritimati and
        // Enderbury 1994-12-31): a skipped day is empty, and nothing else is.
        self::assertContains('Pacific/Apia 2011-12-30', $empty);
        foreach ($empty as $case) {
            self::assertMatchesRegularExpression('/ (2011-12-30|1993-08-21|1994-12-31)$/D', $case);
        }
    }

    public function testMonthAndDayOverflowAsMktimeDoes(): void
    {
        $zone = new \DateTimeZone('America/New_York');
        self::assertSame(LocalDay::start(2026, 12, 31, $zone), LocalDay::start(2027, 1, 0, $zone));
        self::assertSame(LocalDay::start(2027, 1, 1, $zone), LocalDay::start(2026, 13, 1, $zone));
        self::assertSame(LocalDay::start(2025, 12, 1, $zone), LocalDay::start(2026, 0, 1, $zone));
        self::assertSame(LocalDay::start(2026, 3, 1, $zone), LocalDay::start(2026, 2, 29, $zone));
        self::assertSame(LocalDay::start(2027, 1, 1, $zone) - 1, LocalDay::end(2026, 12, 31, $zone));
        self::assertSame(LocalDay::start(2026, 3, 8, $zone), LocalDay::startOf(LocalDay::start(2026, 3, 9, $zone) + 40_000, $zone, -1));
        self::assertSame([2026, 3, 8], LocalDay::of(LocalDay::start(2026, 3, 8, $zone) + 82799, $zone));
    }

    /** A zone PHP holds at one offset, and one it reads as an abbreviation. */
    public function testAZoneWithoutHistoryIsItsOffset(): void
    {
        $midnight = (int) gmmktime(0, 0, 0, 11, 29, 2026);
        self::assertSame($midnight, LocalDay::start(2026, 11, 29, 'UTC'));
        self::assertSame($midnight, LocalDay::start(2026, 11, 29, 'GMT'));
        self::assertSame($midnight + 18000, LocalDay::start(2026, 11, 29, 'EST'));
        self::assertSame($midnight - 19800, LocalDay::start(2026, 11, 29, 'Asia/Kolkata'));
        self::assertSame($midnight - 19800, LocalDay::start(2026, 11, 29, '+05:30'));
    }

    /** The cases the wall clock's 00:00:00 and 23:59:59 got wrong. */
    public function testTheHoursTheWallClockRepeatsOrSkips(): void
    {
        // Santiago, 2026-04-04: at 24:00 clocks go back to 23:00, so
        // 23:59:59 happens twice and the day is 25 hours long.
        $santiago = new \DateTimeZone('America/Santiago');
        self::assertSame(25 * 3600, LocalDay::end(2026, 4, 4, $santiago) - LocalDay::start(2026, 4, 4, $santiago) + 1);
        self::assertSame('2026-04-04T23:59:59-04:00', date_create('@' . LocalDay::end(2026, 4, 4, $santiago))->setTimezone($santiago)->format('c'));
        // Santiago, 2026-09-06: 00:00 does not happen; the day starts at
        // 01:00 and is 23 hours long, and the day before it is whole.
        self::assertSame('2026-09-06T01:00:00-03:00', date_create('@' . LocalDay::start(2026, 9, 6, $santiago))->setTimezone($santiago)->format('c'));
        self::assertSame(23 * 3600, LocalDay::end(2026, 9, 6, $santiago) - LocalDay::start(2026, 9, 6, $santiago) + 1);
        self::assertSame('2026-09-05T00:00:00-04:00', date_create('@' . LocalDay::startOf(LocalDay::start(2026, 9, 6, $santiago) + 50_000, $santiago, -1))->setTimezone($santiago)->format('c'));
        // Havana, 2026-11-01: at 01:00 clocks go back to 00:00, so 00:00:00
        // happens twice; the day starts at the first.
        $havana = new \DateTimeZone('America/Havana');
        self::assertSame('2026-11-01T00:00:00-04:00', date_create('@' . LocalDay::start(2026, 11, 1, $havana))->setTimezone($havana)->format('c'));
        self::assertSame(25 * 3600, LocalDay::end(2026, 11, 1, $havana) - LocalDay::start(2026, 11, 1, $havana) + 1);
    }

    /**
     * Where the clocks go back across midnight a date happens twice, and no
     * interval is that day: LocalDay::end() is the second before the next
     * date's first, so the repeated stretch is counted on the later date.
     * Accepted (documentation/invariants/time.md, TIME-05): PHP lists it only
     * in these zones and only before 2011. This fails if any zone gains such
     * a change, in its history or in the rule it follows to 2100, so the
     * decision is made again then.
     */
    public function testTheDatesThatHappenTwiceAreTheListedOnesAndAllBefore2011(): void
    {
        $listed = ['America/Goose_Bay', 'America/Moncton', 'America/St_Johns', 'Antarctica/Casey'];
        // The names of the same zones a PHP built on its own zone list carries.
        $aliases = ['Canada/Newfoundland' => 'America/St_Johns'];
        $found = [];
        $latest = '';
        foreach (ZoneDatabase::zones() as $name) {
            $zone = new \DateTimeZone($name);
            foreach (array_slice($zone->getTransitions(0, 4_102_444_800) ?: [], 1) as $transition) {
                $ts = (int) $transition['ts'];
                $after = ZoneDatabase::date($ts, $zone);
                if ($after < ZoneDatabase::date($ts - 1, $zone)) {
                    $found[$aliases[$name] ?? $name] = true;
                    $latest = max($latest, $after);
                }
            }
        }
        $found = array_keys($found);
        sort($found);
        self::assertSame($listed, $found, 'the zones where a date happens twice');
        self::assertLessThan('2011-01-01', $latest, 'and none after 2010');
    }
}
