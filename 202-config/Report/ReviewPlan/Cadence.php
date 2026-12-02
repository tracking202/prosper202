<?php

declare(strict_types=1);

namespace Prosper202\Report\ReviewPlan;

/**
 * When a review check runs, and over which days.
 *
 * Runs fall on a Monday at 06:00 in the account's zone, the review
 * calendar's day: weekly every Monday, monthly the first Monday of each
 * month, quarterly the first Monday of January, April, July and October,
 * twice a year the first Monday of March and September. "once" is due at
 * once and then never; "launch" is never scheduled (it is run by hand, when
 * something launches).
 */
final class Cadence
{
    public const ALL = ['once', 'weekly', 'monthly', 'quarterly', 'half', 'launch'];

    /** Days a rows check looks back when the plan does not say. */
    private const LOOKBACK = ['once' => 30, 'weekly' => 14, 'monthly' => 30, 'quarterly' => 90, 'half' => 180, 'launch' => 30];

    private const RUN_HOUR = 6;

    private function __construct()
    {
    }

    public static function isCadence(string $value): bool
    {
        return in_array($value, self::ALL, true);
    }

    public static function defaultLookback(string $cadence, string $checkKey): int
    {
        return $checkKey === 'hours_of_day' ? 90 : self::LOOKBACK[$cadence];
    }

    /**
     * The first scheduled run strictly after $after, as unix seconds, or
     * null when the cadence has none. A check just made "once" is due now
     * (its first run is $after itself); after it has run it has no next.
     */
    public static function nextRunAt(string $cadence, int $after, \DateTimeZone $zone, bool $hasRun = false): ?int
    {
        if ($cadence === 'launch') {
            return null;
        }
        if ($cadence === 'once') {
            return $hasRun ? null : $after;
        }
        $months = match ($cadence) {
            'weekly', 'monthly' => range(1, 12),
            'quarterly' => [1, 4, 7, 10],
            'half' => [3, 9],
            default => throw new \InvalidArgumentException('Unknown cadence ' . $cadence),
        };
        $local = (new \DateTimeImmutable('@' . $after))->setTimezone($zone);
        if ($cadence === 'weekly') {
            $day = $local->setTime(0, 0);
            for ($i = 0; $i <= 7; $i++) {
                $candidate = self::at($day->modify('+' . $i . ' days'), $zone);
                if ((int) $candidate->format('N') === 1 && $candidate->getTimestamp() > $after) {
                    return $candidate->getTimestamp();
                }
            }
        }
        $year = (int) $local->format('Y');
        for ($y = $year; $y <= $year + 1; $y++) {
            foreach ($months as $m) {
                $candidate = self::firstMonday($y, $m, $zone);
                if ($candidate->getTimestamp() > $after) {
                    return $candidate->getTimestamp();
                }
            }
        }
        throw new \LogicException('No run found for cadence ' . $cadence);
    }

    /**
     * The days a rows check reads: $lookback whole days ending $skipRecent
     * days before yesterday (today is never complete), in the account's zone.
     *
     * @return array{0: string, 1: string} first and last day, YYYY-MM-DD, both inclusive
     */
    public static function window(int $now, int $lookback, int $skipRecent, \DateTimeZone $zone): array
    {
        $today = (new \DateTimeImmutable('@' . $now))->setTimezone($zone)->format('Y-m-d');
        $midnight = \DateTimeImmutable::createFromFormat('!Y-m-d', $today, $zone);
        if ($midnight === false) {
            throw new \LogicException('Could not read the day ' . $today);
        }
        $last = $midnight->modify('-' . (1 + $skipRecent) . ' days');
        $first = $last->modify('-' . ($lookback - 1) . ' days');

        return [$first->format('Y-m-d'), $last->format('Y-m-d')];
    }

    private static function firstMonday(int $year, int $month, \DateTimeZone $zone): \DateTimeImmutable
    {
        $first = \DateTimeImmutable::createFromFormat('!Y-m-d', sprintf('%04d-%02d-01', $year, $month), $zone);
        if ($first === false) {
            throw new \LogicException('Could not read the first of ' . $year . '-' . $month);
        }
        $shift = (8 - (int) $first->format('N')) % 7;

        return self::at($first->modify('+' . $shift . ' days'), $zone);
    }

    private static function at(\DateTimeImmutable $day, \DateTimeZone $zone): \DateTimeImmutable
    {
        $at = \DateTimeImmutable::createFromFormat('!Y-m-d H:i', $day->format('Y-m-d') . sprintf(' %02d:00', self::RUN_HOUR), $zone);
        if ($at === false) {
            throw new \LogicException('Could not read the run time on ' . $day->format('Y-m-d'));
        }

        return $at;
    }
}
