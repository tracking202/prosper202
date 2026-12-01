<?php

declare(strict_types=1);

namespace Tests\Support;

use Prosper202\Report\AccountZone;

/**
 * Every zone an account can hold, with the instants its UTC offset changes:
 * the domain the time invariants are exhausted over.
 */
final class ZoneDatabase
{
    /** The clock the suites use, so a run is reproducible: 2026-11-29. */
    public const NOW = 1_796_000_000;

    /** As far as LocalTime lists changes past NOW. */
    public const HORIZON = self::NOW + \Prosper202\Report\LocalTime::HORIZON_SECONDS;

    /** @return list<string> every name AccountZone::isZone() accepts */
    public static function zones(): array
    {
        return array_values(array_filter(
            \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC),
            AccountZone::isZone(...)
        ));
    }

    /**
     * The instants from $from to the horizon at which the zone's offset or
     * abbreviation changes, as PHP lists them.
     *
     * @return list<int>
     */
    public static function changes(\DateTimeZone $zone, int $from = 0): array
    {
        $transitions = $zone->getTransitions($from, self::HORIZON);
        if ($transitions === false) {
            return [];
        }

        return array_map(static fn (array $t): int => (int) $t['ts'], array_slice($transitions, 1));
    }

    public static function date(int $time, \DateTimeZone $zone): string
    {
        return (new \DateTimeImmutable('@' . $time))->setTimezone($zone)->format('Y-m-d');
    }

    /** $date moved by a calendar step ('-1 day', 'first day of last month'), without any zone. */
    public static function step(string $date, string $step): string
    {
        return (new \DateTimeImmutable($date . ' 12:00:00', new \DateTimeZone('UTC')))->modify($step)->format('Y-m-d');
    }
}
