<?php

declare(strict_types=1);

namespace Tracking202\Report;

use DateTimeZone;
use Prosper202\Report\LocalDay;

/**
 * The report pages' named windows (today, yesterday, last7 ... alltime) as
 * unix bounds, both inclusive, computed in a named time zone.
 *
 * grab_timeframe() used to compute them from date() and mktime() in the
 * process's default zone, which every page set from the zone the session
 * captured at sign-in, and stepped back across days in 86400-second strides:
 *
 *  - the zone was the session's, not the account's: after the account's
 *    zone changed (Personal Settings in another session, `p202 user
 *    update`), every page went on counting days from the old midnight
 *    until the user signed in again, while GET /reports/* counted from the
 *    new one;
 *  - a day is not 86400 seconds across a DST change, so "yesterday" just
 *    after a spring-forward midnight resolved to the day before yesterday,
 *    and "last 7 days" started a day early.
 *
 * The starts are api/v3 TimeBound::period()'s, calendar days in the zone
 * (Prosper202\Report\LocalDay; tests/Report/ReportWindowTest holds the two
 * to each other). The ends
 * are the pages' own: the end of the last whole day of a past period, and of
 * today for one that runs to now, where TimeBound stops at the second asked
 * — no click is later than now, so they count the same clicks. lastN is the
 * pages' meaning, N whole days before today plus today, not TimeBound's N
 * times 24 hours to the second.
 */
final class ReportWindow
{
    /** The calendar's presets, in its order. */
    public const PRESETS = ['today', 'yesterday', 'last7', 'last14', 'last30', 'thismonth', 'lastmonth', 'thisyear', 'lastyear', 'alltime'];

    private const ROLLING_DAYS = ['last7' => 7, 'last14' => 14, 'last30' => 30];

    private function __construct()
    {
    }

    /**
     * @param string $zone a time zone PHP knows (the account's)
     * @param int $now the clock
     * @param ?int $registeredAt when the account was created, for alltime
     * @return array{from: int, to: int}
     */
    public static function preset(string $preset, string $zone, int $now, ?int $registeredAt = null): array
    {
        if (!in_array($preset, self::PRESETS, true)) {
            throw new \InvalidArgumentException("ReportWindow: '$preset' is not a date range the calendar offers");
        }
        $tz = new DateTimeZone($zone);
        [$y, $m, $d] = LocalDay::of($now, $tz);
        $start = static fn (int $year, int $month, int $day): int => LocalDay::start($year, $month, $day, $tz);
        $endOfToday = $start($y, $m, $d + 1) - 1;

        if (isset(self::ROLLING_DAYS[$preset])) {
            return ['from' => $start($y, $m, $d - self::ROLLING_DAYS[$preset]), 'to' => $endOfToday];
        }

        [$from, $to] = match ($preset) {
            'today' => [$start($y, $m, $d), $endOfToday],
            'yesterday' => [$start($y, $m, $d - 1), $start($y, $m, $d) - 1],
            'thismonth' => [$start($y, $m, 1), $endOfToday],
            'lastmonth' => [$start($y, $m - 1, 1), $start($y, $m, 1) - 1],
            'thisyear' => [$start($y, 1, 1), $endOfToday],
            'lastyear' => [$start($y - 1, 1, 1), $start($y, 1, 1) - 1],
            'alltime' => [LocalDay::startOf($registeredAt ?? $now, $tz), $endOfToday],
        };

        return ['from' => $from, 'to' => $to];
    }
}
