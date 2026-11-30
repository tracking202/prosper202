<?php

declare(strict_types=1);

namespace Tests\Report;

use Api\V3\Support\PreviousWindow;
use Api\V3\Support\TimeBound;
use PHPUnit\Framework\TestCase;
use Prosper202\Click\ClickRetention;
use Prosper202\Report\LocalDay;
use Tests\Support\Property;
use Tests\Support\ZoneDatabase;
use Tracking202\Report\ReportWindow;

/**
 * Every named window starts at the first second of the day it names and
 * ends at the last second of one, in every zone, on the days around every
 * change of the zone's offset since 2010 (documentation/invariants/time.md,
 * TIME-07 to TIME-11). LocalDayTest holds what a day's first second is.
 *
 * On the day a zone skips midnight (Santiago, Cairo, Beirut, Havana, the
 * Azores) "today" starts at 01:00:00, and every window was stepped back from
 * that: yesterday, the last N days, this month and last month all started
 * and ended an hour late, in the API and on the pages.
 */
final class NamedWindowsInEveryZoneTest extends TestCase
{
    private const SINCE = 1_262_304_000; // 2010-01-01

    /** @return \Generator<array{0: string, 1: int}> zone, clock */
    private static function clocks(): \Generator
    {
        foreach (ZoneDatabase::zones() as $name) {
            $zone = new \DateTimeZone($name);
            yield [$name, ZoneDatabase::NOW];
            foreach (ZoneDatabase::changes($zone, self::SINCE) as $ts) {
                foreach ([$ts - 1, $ts + 18_000, $ts + 86_400 + 7_200] as $now) {
                    yield [$name, $now];
                }
            }
        }
    }

    /** @return array<string, string> period => the day it starts on */
    private static function startDays(string $today): array
    {
        $month = substr($today, 0, 7) . '-01';
        $year = substr($today, 0, 4) . '-01-01';

        return [
            'today' => $today,
            'yesterday' => ZoneDatabase::step($today, '-1 day'),
            'last7' => ZoneDatabase::step($today, '-7 days'),
            'last14' => ZoneDatabase::step($today, '-14 days'),
            'last30' => ZoneDatabase::step($today, '-30 days'),
            'last90' => ZoneDatabase::step($today, '-90 days'),
            'thismonth' => $month,
            'lastmonth' => ZoneDatabase::step($month, '-1 month'),
            'thisyear' => $year,
            'lastyear' => ZoneDatabase::step($year, '-1 year'),
        ];
    }

    private static function start(string $day, \DateTimeZone $zone): int
    {
        [$y, $m, $d] = array_map(intval(...), explode('-', $day));

        return LocalDay::start($y, $m, $d, $zone);
    }

    public function testEveryPeriodStartsAndEndsOnADayInTheApiAndOnThePages(): void
    {
        $checked = Property::exhaust(
            'a named period is whole days of the zone',
            self::clocks(),
            static function (array $case): void {
                [$name, $now] = $case;
                $zone = new \DateTimeZone($name);
                $today = ZoneDatabase::date($now, $zone);
                $days = self::startDays($today);
                $endOfToday = self::start(ZoneDatabase::step($today, '+1 day'), $zone) - 1;
                $whole = [
                    'yesterday' => self::start($today, $zone) - 1,
                    'lastmonth' => self::start($days['thismonth'], $zone) - 1,
                    'lastyear' => self::start($days['thisyear'], $zone) - 1,
                ];
                foreach ($days as $period => $day) {
                    $from = self::start($day, $zone);
                    self::assertSame(
                        [$from, $whole[$period] ?? $now],
                        TimeBound::period($period, static fn (): string => $name, $now),
                        "the API's $period"
                    );
                    if (in_array($period, ReportWindow::PRESETS, true)) {
                        self::assertSame(
                            ['from' => $from, 'to' => $whole[$period] ?? $endOfToday],
                            ReportWindow::preset($period, $name, $now),
                            "the pages' $period"
                        );
                    }
                }
                self::assertSame(
                    ['from' => self::start(ZoneDatabase::date($now - 400 * 86400, $zone), $zone), 'to' => $endOfToday],
                    ReportWindow::preset('alltime', $name, $now, $now - 400 * 86400)
                );
            }
        );
        self::assertGreaterThan(15_000, $checked);
    }

    /**
     * The window before a named one ends the second before it starts, starts
     * on a day's first second, and for a whole period is the whole period
     * before.
     */
    public function testThePreviousWindowIsTheDaysBefore(): void
    {
        $previousStart = [
            'today' => '-1 day', 'yesterday' => '-1 day', 'last7' => '-7 days', 'last14' => '-14 days',
            'last30' => '-30 days', 'last90' => '-90 days', 'thismonth' => '-1 month', 'lastmonth' => '-1 month',
            'thisyear' => '-1 year', 'lastyear' => '-1 year',
        ];
        Property::exhaust(
            'compare=previous reads the days before the window',
            self::clocks(),
            static function (array $case) use ($previousStart): void {
                [$name, $now] = $case;
                $zone = new \DateTimeZone($name);
                $days = self::startDays(ZoneDatabase::date($now, $zone));
                foreach ($days as $period => $day) {
                    $w = PreviousWindow::of(['period' => $period], static fn (): string => $name, $now);
                    $from = $w['window']['time_from'];
                    $previous = $w['previous_window'];
                    if ($w['window']['time_to'] < $from) {
                        // Yesterday in Samoa and Tokelau on 2011-12-31:
                        // the zone skipped the 30th, the window holds no
                        // instant, and which day "the one before" steps
                        // back from is not said.
                        self::assertSame(['yesterday', '2011-12-30'], [$period, $day], $name);

                        continue;
                    }
                    self::assertSame(self::start(ZoneDatabase::step($day, $previousStart[$period]), $zone), $previous['time_from'], "$period: where the window before starts");
                    self::assertLessThanOrEqual($from - 1, $previous['time_to'], "$period: the windows do not overlap");
                    self::assertGreaterThanOrEqual($previous['time_from'] - 1, $previous['time_to'], "$period: the window before is not inside out");
                    if (in_array($period, ['yesterday', 'lastmonth', 'lastyear', 'last7', 'last14', 'last30', 'last90'], true)) {
                        self::assertSame($from - 1, $previous['time_to'], "$period: the window before runs up to this one");
                    }
                }
                // Dates: the same number of days, ending the day before.
                $first = $days['last7'];
                $last = $days['yesterday'];
                $w = PreviousWindow::of(['time_from' => $first, 'time_to' => $last], static fn (): string => $name, $now);
                self::assertSame(self::start($first, $zone), $w['window']['time_from']);
                self::assertSame(self::start(ZoneDatabase::step($last, '+1 day'), $zone) - 1, $w['window']['time_to']);
                self::assertSame(self::start($days['last14'], $zone), $w['previous_window']['time_from']);
                self::assertSame(self::start($first, $zone) - 1, $w['previous_window']['time_to']);
            }
        );
    }

    /** Automatic deletion keeps N whole days and today: its cutoff is a day's first second. */
    public function testTheRetentionCutoffIsADaysFirstSecond(): void
    {
        $default = date_default_timezone_get();
        try {
            Property::exhaust(
                'ClickRetention::cutoff() is the first second of the day N days back',
                self::clocks(),
                static function (array $case): void {
                    [$name, $now] = $case;
                    date_default_timezone_set($name);
                    $zone = new \DateTimeZone($name);
                    foreach ([1, 30, 365] as $days) {
                        self::assertSame(
                            self::start(ZoneDatabase::step(ZoneDatabase::date($now, $zone), "-$days days"), $zone),
                            ClickRetention::cutoff($days, $now),
                            "$days days"
                        );
                    }
                }
            );
        } finally {
            date_default_timezone_set($default);
        }
    }

    /**
     * The reported cases: the instant, the period, and where it started
     * before LocalDay (01:00:00 of each of these days).
     */
    public function testTheDayAZoneSkipsMidnight(): void
    {
        $zone = new \DateTimeZone('America/Santiago');
        $now = (new \DateTimeImmutable('2026-09-06 15:00:00', $zone))->getTimestamp();
        $show = static fn (int $t): string => (new \DateTimeImmutable('@' . $t))->setTimezone($zone)->format('Y-m-d H:i:s');
        $api = static fn (string $period): array => array_map($show, TimeBound::period($period, static fn (): string => 'America/Santiago', $now));
        self::assertSame(['2026-09-05 00:00:00', '2026-09-05 23:59:59'], $api('yesterday'));
        self::assertSame(['2026-08-01 00:00:00', '2026-08-31 23:59:59'], $api('lastmonth'));
        self::assertSame('2026-09-01 00:00:00', $api('thismonth')[0]);
        self::assertSame('2026-08-30 00:00:00', $api('last7')[0]);
        self::assertSame('2026-01-01 00:00:00', $api('thisyear')[0]);
        self::assertSame(
            ['2026-08-01 00:00:00', '2026-08-31 23:59:59'],
            array_map($show, array_values(ReportWindow::preset('lastmonth', 'America/Santiago', $now)))
        );
        self::assertSame('2026-09-06 23:59:59', $show(ReportWindow::preset('today', 'America/Santiago', $now)['to']));
    }

    /**
     * time_to=YYYY-MM-DD is the day's last second and the next day's
     * time_from the second after it, on every day LocalDayTest runs: the
     * two are LocalDay's. The reported case: Santiago's 25-hour day, whose
     * last hour (the second 23:00 to 23:59:59) no date bound held.
     */
    public function testADateBoundIsTheWholeDay(): void
    {
        $zone = static fn (): string => 'America/Santiago';
        $to = TimeBound::parse(['time_to' => '2026-04-04'], 'time_to', $zone);
        $from = TimeBound::parse(['time_from' => '2026-04-04'], 'time_from', $zone);
        $next = TimeBound::parse(['time_from' => '2026-04-05'], 'time_from', $zone);
        self::assertSame($next, $to + 1, 'the next day starts the second after');
        self::assertSame(25 * 3600, $to - $from + 1);

        Property::forAll(
            'a date is LocalDay::start() as time_from and LocalDay::end() as time_to',
            static function (\Random\Randomizer $r): array {
                $zones = ZoneDatabase::zones();

                return [$zones[$r->getInt(0, count($zones) - 1)], gmdate('Y-m-d', $r->getInt(86400 * 5, ZoneDatabase::HORIZON))];
            },
            static function (array $case): void {
                [$name, $day] = $case;
                [$y, $m, $d] = array_map(intval(...), explode('-', $day));
                $tz = static fn (): string => $name;
                self::assertSame(LocalDay::start($y, $m, $d, $name), TimeBound::parse(['time_from' => $day], 'time_from', $tz));
                self::assertSame(LocalDay::end($y, $m, $d, $name), TimeBound::parse(['time_to' => $day], 'time_to', $tz));
            },
            300
        );
    }
}
