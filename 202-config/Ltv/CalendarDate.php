<?php

declare(strict_types=1);

namespace Prosper202\Ltv;

/**
 * A date-typed custom field's value: a calendar date, not an instant, so no
 * zone is in it (documentation/invariants/time.md, TIME-23). It is stored in
 * `value_date` as the unix second of that date's midnight in UTC, compared
 * in that form, and shown back with gmdate(), whatever PHP's zone is.
 */
final class CalendarDate
{
    private const DAY = 86400;

    /** What a refusal says the value must be. */
    public const EXPECTED = 'a date as YYYY-MM-DD (or the unix second of its midnight in UTC)';

    /**
     * The canonical form of what a caller sent, or null when it names no
     * date: digits must already be a UTC midnight (a time of day names no
     * date without a zone); text is read for the date it writes, in its own
     * offset if it states one, and a date the calendar lacks (2026-02-30) is
     * no date.
     */
    public static function fromInput(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value >= 0 && $value % self::DAY === 0 ? $value : null;
        }
        if (!is_string($value)) {
            return null;
        }
        $text = trim($value);
        if ($text === '') {
            return null;
        }
        if (ctype_digit($text)) {
            return strlen($text) <= 18 ? self::fromInput((int) $text) : null;
        }
        if (is_numeric($text)) {
            // -1, 1.5, 1e9: a number, and not a UTC midnight.
            return null;
        }
        try {
            $at = new \DateTimeImmutable($text, new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return null;
        }
        $errors = \DateTimeImmutable::getLastErrors();
        if ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
            return null;
        }

        return self::ofDay($at->format('Y-m-d'));
    }

    /** The canonical form of a Y-m-d date. */
    public static function ofDay(string $ymd): int
    {
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $ymd, new \DateTimeZone('UTC'));
        if ($day === false || $day->format('Y-m-d') !== $ymd) {
            throw new \InvalidArgumentException("Not a date: $ymd");
        }

        return $day->getTimestamp();
    }

    public static function isCanonical(int $stored): bool
    {
        return $stored >= 0 && $stored % self::DAY === 0;
    }

    /** The date a stored value names, as Y-m-d. */
    public static function text(int $stored): string
    {
        return gmdate('Y-m-d', $stored);
    }
}
