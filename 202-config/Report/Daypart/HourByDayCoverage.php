<?php

declare(strict_types=1);

namespace Prosper202\Report\Daypart;

/**
 * Which hours of the week a stretch of time reaches, on the account's clock.
 * A pasted schedule is the whole week: an hour it leaves out does not run.
 * An hour with no spend inside the stretch is evidence the campaign does not
 * run then; an hour the stretch never reached is no evidence at all (Monday
 * and Tuesday say nothing about Wednesday), so a schedule is only written
 * when every hour of the week was reached.
 *
 * An hour is reached when a real instant of it lies in the stretch, so the
 * hour a spring-forward change skips is reached only by another week's.
 */
final class HourByDayCoverage
{
    /**
     * Two weeks and a day: every weekday-hour has at least two instants,
     * and clock changes are months apart, so one is real.
     */
    private const int SURELY_WHOLE = 15 * 86400;
    /** Every clock hour lasts at least this long, half-hour DST shifts included. */
    private const int STEP = 900;

    /**
     * @return list<array{0: int, 1: int}> the (day, hour) pairs not reached,
     *   day 0 Monday, or 0 alone when the days go together; in week order
     */
    public static function missing(int $from, int $to, string $timezone, bool $sameEveryDay): array
    {
        $days = $sameEveryDay ? 1 : 7;
        $reached = [];
        if ($to >= $from && $to - $from >= self::SURELY_WHOLE) {
            return [];
        }
        if ($to >= $from) {
            $zone = new \DateTimeZone($timezone);
            $at = static function (int $t) use ($zone, $sameEveryDay, &$reached): void {
                $local = (new \DateTimeImmutable('@' . $t))->setTimezone($zone);
                $d = $sameEveryDay ? 0 : (int) $local->format('N') - 1;
                $reached[$d][(int) $local->format('G')] = true;
            };
            for ($t = $from; $t < $to; $t += self::STEP) {
                $at($t);
            }
            $at($to);
        }
        $missing = [];
        for ($d = 0; $d < $days; $d++) {
            for ($h = 0; $h < 24; $h++) {
                if (!isset($reached[$d][$h])) {
                    $missing[] = [$d, $h];
                }
            }
        }

        return $missing;
    }

    /**
     * The hours not reached in words, a day at a time: "Tuesday 3:00 PM to
     * 12:00 AM; Wednesday, Thursday, Friday, Saturday and Sunday all day".
     *
     * @param list<array{0: int, 1: int}> $missing as missing() gives them
     */
    public static function describe(array $missing, bool $sameEveryDay): string
    {
        $byDay = [];
        foreach ($missing as [$d, $h]) {
            $byDay[$d][] = $h;
        }
        // Each entry a group of whole days, or one day's hours in words.
        $parts = [];
        foreach ($byDay as $d => $hours) {
            $name = HourByDaySchedule::dayName($sameEveryDay ? 1 : 7, $d);
            if (count($hours) === 24) {
                $l = count($parts) - 1;
                if ($l >= 0 && is_array($parts[$l])) {
                    $parts[$l][] = $name;
                } else {
                    $parts[] = [$name];
                }
                continue;
            }
            $runs = [];
            foreach ($hours as $h) {
                $l = count($runs) - 1;
                if ($l >= 0 && $runs[$l][1] === $h) {
                    $runs[$l][1] = $h + 1;
                } else {
                    $runs[] = [$h, $h + 1];
                }
            }
            $parts[] = $name . ' ' . implode(', ', array_map(
                static fn (array $r): string => HourByDaySchedule::clock($r[0]) . ' to ' . HourByDaySchedule::clock($r[1]),
                $runs
            ));
        }
        $parts = array_map(static function (string|array $part): string {
            if (is_string($part)) {
                return $part;
            }
            $last = array_pop($part);

            return ($part === [] ? $last : implode(', ', $part) . ' and ' . $last) . ' all day';
        }, $parts);

        return implode('; ', $parts);
    }
}
