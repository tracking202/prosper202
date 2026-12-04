<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Support\PreviousWindow;
use PHPUnit\Framework\TestCase;

/** The window compare=previous reads, on the account's wall clock. */
final class PreviousWindowTest extends TestCase
{
    private const ZONE = 'America/New_York';

    private static function local(string $local): int
    {
        return (new \DateTimeImmutable($local, new \DateTimeZone(self::ZONE)))->getTimestamp();
    }

    /** @return array{0: string, 1: string, 2: string, 3: string} */
    private static function windows(array $params, string $now): array
    {
        $w = PreviousWindow::of($params, static fn (): string => self::ZONE, self::local($now));
        $show = static fn (int $t): string => (new \DateTimeImmutable('@' . $t))
            ->setTimezone(new \DateTimeZone(self::ZONE))->format('Y-m-d H:i:s');

        return [
            $show($w['window']['time_from']), $show($w['window']['time_to']),
            $show($w['previous_window']['time_from']), $show($w['previous_window']['time_to']),
        ];
    }

    /** @return array<string, array{0: array<string, string>, 1: string, 2: list<string>}> */
    public static function periods(): array
    {
        $seconds = [
            'time_from' => (string) self::local('2026-03-09 10:00:00'),
            'time_to' => (string) self::local('2026-03-09 11:29:59'),
        ];

        return [
            'today, against yesterday to the same time' => [
                ['period' => 'today'], '2026-03-09 14:00:00',
                ['2026-03-09 00:00:00', '2026-03-09 14:00:00', '2026-03-08 00:00:00', '2026-03-08 14:00:00'],
            ],
            'yesterday, a 23-hour day, against the whole day before' => [
                ['period' => 'yesterday'], '2026-03-09 14:00:00',
                ['2026-03-08 00:00:00', '2026-03-08 23:59:59', '2026-03-07 00:00:00', '2026-03-07 23:59:59'],
            ],
            'last7, against the same span eight days earlier, to the same time' => [
                ['period' => 'last7'], '2026-03-20 09:15:00',
                ['2026-03-13 00:00:00', '2026-03-20 09:15:00', '2026-03-05 00:00:00', '2026-03-12 09:15:00'],
            ],
            'last30 late in the day, against an equally long span' => [
                ['period' => 'last30'], '2026-06-30 21:00:00',
                ['2026-05-31 00:00:00', '2026-06-30 21:00:00', '2026-04-30 00:00:00', '2026-05-30 21:00:00'],
            ],
            'this month on the 31st, against all of a shorter month' => [
                ['period' => 'thismonth'], '2026-03-31 17:00:00',
                ['2026-03-01 00:00:00', '2026-03-31 17:00:00', '2026-02-01 00:00:00', '2026-02-28 17:00:00'],
            ],
            'this month on the 10th, against last month to the 10th' => [
                ['period' => 'thismonth'], '2026-01-10 08:00:00',
                ['2026-01-01 00:00:00', '2026-01-10 08:00:00', '2025-12-01 00:00:00', '2025-12-10 08:00:00'],
            ],
            'last month, against the whole month before' => [
                ['period' => 'lastmonth'], '2026-03-31 17:00:00',
                ['2026-02-01 00:00:00', '2026-02-28 23:59:59', '2026-01-01 00:00:00', '2026-01-31 23:59:59'],
            ],
            'this year on a leap day, against last year to the 28th' => [
                ['period' => 'thisyear'], '2028-02-29 12:00:00',
                ['2028-01-01 00:00:00', '2028-02-29 12:00:00', '2027-01-01 00:00:00', '2027-02-28 12:00:00'],
            ],
            'last year, against the whole year before' => [
                ['period' => 'lastyear'], '2026-06-01 12:00:00',
                ['2025-01-01 00:00:00', '2025-12-31 23:59:59', '2024-01-01 00:00:00', '2024-12-31 23:59:59'],
            ],
            'dates, as whole days across a clock change' => [
                ['time_from' => '2026-03-07', 'time_to' => '2026-03-11'], '2026-06-01 12:00:00',
                ['2026-03-07 00:00:00', '2026-03-11 23:59:59', '2026-03-02 00:00:00', '2026-03-06 23:59:59'],
            ],
            'seconds, as the same number of seconds' => [
                $seconds, '2026-06-01 12:00:00',
                ['2026-03-09 10:00:00', '2026-03-09 11:29:59', '2026-03-09 08:30:00', '2026-03-09 09:59:59'],
            ],
        ];
    }

    /**
     * @dataProvider periods
     * @param array<string, string> $params
     * @param list<string> $expected
     */
    public function testThePreviousWindowIsTheOneBeforeOnTheAccountsClock(
        array $params,
        string $now,
        array $expected
    ): void {
        self::assertSame($expected, self::windows($params, $now));
    }

    /** A period added to TimeBound without a step back would answer compare=previous with a 500. */
    public function testEveryPeriodButAllTimeHasAWindowBeforeIt(): void
    {
        $now = self::local('2026-03-09 14:00:00');
        foreach (\Api\V3\Support\TimeBound::PERIODS as $period) {
            if ($period === 'alltime') {
                continue;
            }
            $w = PreviousWindow::of(['period' => $period], static fn (): string => self::ZONE, $now);
            self::assertLessThan($w['window']['time_from'], $w['previous_window']['time_to'], $period);
            self::assertLessThan($w['previous_window']['time_to'], $w['previous_window']['time_from'], $period);
        }
    }

    /**
     * Flat traffic compared over unequal windows reads as growth: last7 at 21:00 against
     * the seven whole days before was 7.875 days against 7, +12.5% from nothing.
     */
    public function testLastNWindowsAreEquallyLongAndSayHowLong(): void
    {
        foreach (['last7' => 7, 'last14' => 14, 'last30' => 30, 'last90' => 90] as $period => $n) {
            foreach (['2026-03-20 00:30:00', '2026-03-20 21:00:00', '2026-11-02 12:00:00'] as $now) {
                $w = PreviousWindow::of(['period' => $period], static fn (): string => 'UTC', self::local($now));
                $len = static fn (array $b): int => $b['time_to'] - $b['time_from'];
                self::assertSame($len($w['window']), $len($w['previous_window']), "$period at $now");
                self::assertLessThan($w['window']['time_from'], $w['previous_window']['time_to'], "$period at $now");
                self::assertSame($w['window']['days'], $w['previous_window']['days'], "$period at $now");
                self::assertGreaterThan($n, $w['window']['days']);
            }
        }
    }

    public function testACalendarUnitAgainstAShorterOneSaysEachLength(): void
    {
        $w = PreviousWindow::of(['period' => 'thismonth'], static fn (): string => self::ZONE, self::local('2026-03-31 17:00:00'));
        self::assertSame(30.6667, $w['window']['days']); // 30 days and 17 hours, less the hour the clocks went forward
        self::assertSame(27.7083, $w['previous_window']['days']);
    }

    public function testBothWindowsAreAnsweredAsExplicitBoundsAndKeepTheFilters(): void
    {
        $w = PreviousWindow::of(
            ['period' => 'yesterday', 'aff_campaign_id' => '4,5'],
            static fn (): string => self::ZONE,
            self::local('2026-03-09 14:00:00')
        );
        self::assertSame([
            'time_from' => (string) self::local('2026-03-08 00:00:00'),
            'time_to' => (string) self::local('2026-03-08 23:59:59'),
            'aff_campaign_id' => '4,5',
        ], $w['current']);
        self::assertSame([
            'time_from' => (string) self::local('2026-03-07 00:00:00'),
            'time_to' => (string) self::local('2026-03-07 23:59:59'),
            'aff_campaign_id' => '4,5',
        ], $w['previous']);
    }

    public function testAWindowEndingAfterNowIsComparedWithAsMuchOfTheOneBefore(): void
    {
        $zone = new \DateTimeZone(self::ZONE);
        $show = static fn (int $t): string => (new \DateTimeImmutable('@' . $t))->setTimezone($zone)->format('Y-m-d H:i:s');
        $of = static fn (string $now): array => PreviousWindow::soFar(PreviousWindow::of(
            ['time_from' => '2026-03-01', 'time_to' => '2026-03-31'],
            static fn (): string => self::ZONE,
            self::local($now)
        ), self::local($now), $zone);

        // March 1 to 10 at 14:00 crosses the clocks going forward on the 8th;
        // the stretch before is as long on the wall clock: Jan 29 to Feb 7, 14:00.
        $w = $of('2026-03-10 14:00:00');
        self::assertSame(
            ['2026-01-29 00:00:00', '2026-02-07 14:00:00'],
            [$show($w['previous_window']['time_from']), $show($w['previous_window']['time_to'])]
        );
        self::assertSame((string) $w['previous_window']['time_to'], $w['previous']['time_to']);
        self::assertSame(9.5833, $w['previous_window']['days'], 'the stretch before says its own length once cut');
        self::assertSame('2026-03-31 23:59:59', $show($w['window']['time_to']), 'the window keeps its own end');

        $ended = $of('2026-04-02 09:00:00');
        self::assertSame('2026-02-28 23:59:59', $show($ended['previous_window']['time_to']), 'a window that has ended is not cut');
    }

    public function testTheStretchBeforeIsAsManyDaysWhateverTheMonthsBetween(): void
    {
        $utc = new \DateTimeZone('UTC');
        $at = static fn (string $local): int => (new \DateTimeImmutable($local, $utc))->getTimestamp();
        $show = static fn (int $t): string => (new \DateTimeImmutable('@' . $t))->format('Y-m-d H:i:s');
        $cut = static fn (string $from, string $to, string $now): array => PreviousWindow::soFar(PreviousWindow::of(
            ['time_from' => $from, 'time_to' => $to],
            static fn (): string => 'UTC',
            $at($now)
        ), $at($now), $utc)['previous_window'];

        // February 1 to March 1 is 29 days; the 34 days before start on Dec 29,
        // and 29 days on is Jan 27, not Jan 30 (Dec 29 plus "a month and a day").
        $w = $cut('2026-02-01', '2026-03-06', '2026-03-02 00:00:00');
        self::assertSame(['2025-12-29 00:00:00', '2026-01-27 00:00:00'], [$show($w['time_from']), $show($w['time_to'])]);

        // Elapsed time with a month in it, carried onto a start in a month of
        // another length: 36 days and 9 hours on is 36 days and 9 hours on.
        $w = $cut('2026-01-15', '2026-03-20', '2026-02-20 09:30:00');
        self::assertSame(['2025-11-11 00:00:00', '2025-12-17 09:30:00'], [$show($w['time_from']), $show($w['time_to'])]);

        // Every custom range ending after now, over a year of starts: the
        // stretch before is exactly as long as the stretch so far.
        $checked = 0;
        for ($start = $at('2025-12-01 00:00:00'); $start < $at('2027-01-01 00:00:00'); $start += 5 * 86400) {
            foreach ([3, 17, 30, 45, 61, 92] as $span) {
                foreach ([0.2, 0.5, 0.97] as $part) {
                    $from = gmdate('Y-m-d', $start);
                    $to = gmdate('Y-m-d', $start + ($span - 1) * 86400);
                    $now = $start + (int) round($span * 86400 * $part);
                    $w = PreviousWindow::soFar(PreviousWindow::of(
                        ['time_from' => $from, 'time_to' => $to],
                        static fn (): string => 'UTC',
                        $now
                    ), $now, $utc);
                    self::assertSame(
                        $now - $w['window']['time_from'],
                        $w['previous_window']['time_to'] - $w['previous_window']['time_from'],
                        "$from to $to at " . gmdate('Y-m-d H:i:s', $now)
                    );
                    $checked++;
                }
            }
        }
        self::assertSame(1440, $checked);
    }
}
