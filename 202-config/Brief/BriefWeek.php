<?php

declare(strict_types=1);

namespace Prosper202\Brief;

/** The last whole week before a moment, Monday to Sunday in the account's zone, and the week before it. */
final class BriefWeek
{
    private function __construct(
        public readonly int $from,
        public readonly int $to,
        public readonly string $firstDay,
        public readonly string $lastDay,
    ) {
    }

    public static function before(int $now, \DateTimeZone $zone): self
    {
        $today = (new \DateTimeImmutable('@' . $now))->setTimezone($zone);
        $monday = self::midnight($today->format('Y-m-d'), (int) $today->format('N') - 1, $zone);

        $first = self::midnight($monday->format('Y-m-d'), 7, $zone);
        $last = self::midnight($monday->format('Y-m-d'), 1, $zone);

        return new self(
            $first->getTimestamp(),
            $monday->getTimestamp() - 1,
            $first->format('Y-m-d'),
            $last->format('Y-m-d'),
        );
    }

    /** The first moment of the day $daysBack before $day. */
    private static function midnight(string $day, int $daysBack, \DateTimeZone $zone): \DateTimeImmutable
    {
        $named = \DateTimeImmutable::createFromFormat('!Y-m-d', $day, new \DateTimeZone('UTC'));
        if ($named === false) {
            throw new \LogicException('Not a day: ' . $day);
        }
        $midnight = \DateTimeImmutable::createFromFormat(
            '!Y-m-d',
            $named->modify('-' . $daysBack . ' days')->format('Y-m-d'),
            $zone
        );
        if ($midnight === false) {
            throw new \LogicException('No midnight ' . $daysBack . ' days before ' . $day);
        }

        return $midnight;
    }
}
