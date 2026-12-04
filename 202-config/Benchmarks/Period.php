<?php

declare(strict_types=1);

namespace Prosper202\Benchmarks;

/**
 * A half-year period as the contract writes it, YYYY-H1 (January to June)
 * or YYYY-H2 (July to December), in UTC: one contribution per tool per
 * period, and one release.
 */
final class Period
{
    private function __construct()
    {
    }

    public static function isPeriod(mixed $period): bool
    {
        return is_string($period) && preg_match('/^[0-9]{4}-H[12]$/D', $period) === 1;
    }

    /** The open period at $now. */
    public static function current(int $now): string
    {
        $date = (new \DateTimeImmutable('@' . $now))->setTimezone(new \DateTimeZone('UTC'));

        return $date->format('Y') . '-H' . ((int) $date->format('n') <= 6 ? '1' : '2');
    }

    public static function previous(string $period): string
    {
        [$year, $half] = self::parts($period);

        return $half === 2 ? $year . '-H1' : ($year - 1) . '-H2';
    }

    public static function next(string $period): string
    {
        [$year, $half] = self::parts($period);

        return $half === 1 ? $year . '-H2' : ($year + 1) . '-H1';
    }

    public static function year(string $period): int
    {
        return self::parts($period)[0];
    }

    /** The first second of $period, UTC. */
    public static function startsAt(string $period): int
    {
        [$year, $half] = self::parts($period);
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d', sprintf('%04d-%02d-01', $year, $half === 1 ? 1 : 7), new \DateTimeZone('UTC'));
        if ($start === false) {
            throw new \RuntimeException('The start of ' . $period . ' could not be read.');
        }

        return $start->getTimestamp();
    }

    /** Whether $period has ended at $now. */
    public static function isClosed(string $period, int $now): bool
    {
        return self::startsAt(self::next($period)) <= $now;
    }

    /** "July to December 2026" for 2026-H2. */
    public static function words(string $period): string
    {
        [$year, $half] = self::parts($period);

        return ($half === 1 ? 'January to June ' : 'July to December ') . $year;
    }

    /** @return array{int, int} year and half */
    private static function parts(string $period): array
    {
        if (!self::isPeriod($period)) {
            throw new \InvalidArgumentException('Not a period (YYYY-H1 or YYYY-H2): ' . $period);
        }

        return [(int) substr($period, 0, 4), (int) substr($period, 6, 1)];
    }
}
