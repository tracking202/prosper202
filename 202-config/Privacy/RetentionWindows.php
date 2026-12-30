<?php

declare(strict_types=1);

namespace Prosper202\Privacy;

/**
 * How long an account keeps each kind of record, in days, on its own row of
 * 202_users_pref (1.9.83). 0 keeps them, which is what every account starts
 * with: an upgrade deletes nothing. AccountRetention carries them out hourly.
 *
 * The install's own click retention (user 1's, ClickRetention) applies to
 * every account besides; the shorter of the two decides.
 */
final class RetentionWindows
{
    public const CLICKS = 'user_retention_clicks_days';
    public const CONVERSIONS = 'user_retention_conversions_days';
    public const IPS = 'user_retention_ips_days';
    public const IDENTITY = 'user_retention_identity_days';
    public const WEBHOOKS = 'user_retention_deliveries_days';

    /** column => the shortest window it takes: money and its clicks are kept a month at least. */
    public const SHORTEST = [
        self::CLICKS => 30,
        self::CONVERSIONS => 30,
        self::IPS => 1,
        self::IDENTITY => 7,
        self::WEBHOOKS => 7,
    ];

    /** Ten years. */
    public const MAX_DAYS = 3650;

    private function __construct()
    {
    }

    /**
     * A posted or sent value: 0, or a whole number of days the column takes.
     *
     * @throws \InvalidArgumentException
     */
    public static function accepted(string $column, mixed $value): int
    {
        $days = self::read($column, $value);
        if ($days === null) {
            throw new \InvalidArgumentException('Must be 0 (keep) or a whole number of days, '
                . self::SHORTEST[$column] . ' to ' . self::MAX_DAYS);
        }

        return $days;
    }

    /**
     * The stored window. A value nothing here writes deletes nothing and says
     * so: never read as some other number.
     *
     * @throws \UnexpectedValueException
     */
    public static function fromStored(string $column, mixed $stored): int
    {
        return self::read($column, $stored)
            ?? throw new \UnexpectedValueException($column . ' is ' . var_export($stored, true) . ', not a window; nothing was deleted by it');
    }

    private static function read(string $column, mixed $value): ?int
    {
        $text = is_int($value) ? (string) $value : $value;
        if (!is_string($text) || preg_match('/^(?:0|[1-9]\d{0,3})$/D', $text) !== 1) {
            return null;
        }
        $days = (int) $text;

        return $days === 0 || ($days >= self::SHORTEST[$column] && $days <= self::MAX_DAYS) ? $days : null;
    }
}
