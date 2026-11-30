<?php

declare(strict_types=1);

namespace Prosper202\Report;

/**
 * A calendar day in a zone as the instants it holds: from start() to end(),
 * both inclusive, each day beginning the second after the one before ends.
 *
 * A day is not "00:00:00 to 23:59:59" on the wall clock. Where clocks go
 * back across midnight (Santiago, Nuuk) 23:59:59 happens twice, and the
 * first one is an hour before the day ends; where they go forward at
 * midnight (Cairo, Beirut, Havana, Santiago) 00:00:00 does not happen and
 * the day starts at 01:00:00, which stepped back a day is 01:00:00 of a day
 * that did start at midnight. PHP resolves a repeated or missing wall time
 * by rules of its own (mktime() and DateTime disagree with each other), so
 * the start is computed from the zone's offsets instead: the first instant
 * whose wall clock is at or past the day's midnight.
 */
final class LocalDay
{
    private function __construct()
    {
    }

    /**
     * The first second of the day. Month and day may overflow as mktime()'s
     * do (day 0 is the last of the month before, month 13 is January).
     */
    public static function start(int $year, int $month, int $day, \DateTimeZone|string $zone): int
    {
        $zone = is_string($zone) ? new \DateTimeZone($zone) : $zone;
        $midnight = gmmktime(0, 0, 0, $month, $day, $year);
        if ($midnight === false) {
            throw new \InvalidArgumentException("Not a day: $year-$month-$day");
        }
        // No zone is two days from UTC, so the search begins before the day does.
        $transitions = $zone->getTransitions($midnight - 2 * 86400, $midnight + 2 * 86400);
        if ($transitions === false || $transitions === []) {
            if ($zone->getLocation() !== false) {
                throw new \RuntimeException('PHP lists no UTC offset for the time zone ' . $zone->getName());
            }

            return $midnight - $zone->getOffset(new \DateTimeImmutable('@' . $midnight));
        }
        foreach ($transitions as $i => $transition) {
            $offset = (int) $transition['offset'];
            $until = isset($transitions[$i + 1]) ? (int) $transitions[$i + 1]['ts'] : PHP_INT_MAX - 86400;
            // This offset holds up to $until - 1; does its wall clock reach midnight?
            if ($until - 1 + $offset >= $midnight) {
                return max((int) $transition['ts'], $midnight - $offset);
            }
        }

        throw new \LogicException("No start found for $year-$month-$day in " . $zone->getName());
    }

    /** The last second of the day: the one before the next day starts. */
    public static function end(int $year, int $month, int $day, \DateTimeZone|string $zone): int
    {
        return self::start($year, $month, $day + 1, $zone) - 1;
    }

    /**
     * The calendar day $time falls on.
     *
     * @return array{0: int, 1: int, 2: int} year, month, day
     */
    public static function of(int $time, \DateTimeZone|string $zone): array
    {
        $zone = is_string($zone) ? new \DateTimeZone($zone) : $zone;
        $at = (new \DateTimeImmutable('@' . $time))->setTimezone($zone);

        return [(int) $at->format('Y'), (int) $at->format('n'), (int) $at->format('j')];
    }

    /** The first second of the day $time falls on, moved by $days calendar days. */
    public static function startOf(int $time, \DateTimeZone|string $zone, int $days = 0): int
    {
        [$year, $month, $day] = self::of($time, $zone);

        return self::start($year, $month, $day + $days, $zone);
    }
}
