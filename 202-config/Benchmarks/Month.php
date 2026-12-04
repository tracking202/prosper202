<?php

declare(strict_types=1);

namespace Prosper202\Benchmarks;

/** A calendar month as the contract writes it, YYYY-MM: never anything finer. */
final class Month
{
    private function __construct()
    {
    }

    public static function isMonth(mixed $month): bool
    {
        return is_string($month) && preg_match('/^[0-9]{4}-(0[1-9]|1[0-2])$/D', $month) === 1;
    }

    /**
     * The latest month that has ended in the account's zone at $now: a month
     * is complete once its last day is over where the account keeps time.
     */
    public static function lastCompleted(string $zone, int $now): string
    {
        $local = (new \DateTimeImmutable('@' . $now))->setTimezone(new \DateTimeZone($zone));
        $first = \DateTimeImmutable::createFromFormat('!Y-m-d', $local->format('Y-m-01'), new \DateTimeZone($zone));
        if ($first === false) {
            throw new \RuntimeException('The first of the month could not be read in ' . $zone);
        }

        return $first->modify('-1 month')->format('Y-m');
    }

    /** The month after $month. */
    public static function next(string $month): string
    {
        if (!self::isMonth($month)) {
            throw new \InvalidArgumentException('Not a month: ' . $month);
        }
        [$y, $m] = array_map('intval', explode('-', $month));

        return $m === 12 ? sprintf('%04d-01', $y + 1) : sprintf('%04d-%02d', $y, $m + 1);
    }

    /** "November 2026" for 2026-11. */
    public static function words(string $month): string
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $month . '-01', new \DateTimeZone('UTC'));

        return $date === false ? $month : $date->format('F Y');
    }
}
