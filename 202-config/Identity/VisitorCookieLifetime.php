<?php

declare(strict_types=1);

namespace Prosper202\Identity;

/**
 * How long the p202vid cookie lasts, in days, per account
 * (202_users_pref.user_pref_visitor_cookie_days). Each visit that may still
 * set the cookie starts it again; a visitor who refuses, or is held back, is
 * sent none, so it runs out.
 */
final class VisitorCookieLifetime
{
    public const COLUMN = 'user_pref_visitor_cookie_days';
    public const DEFAULT_DAYS = 180;
    /** 13 months. */
    public const MAX_DAYS = 395;

    private function __construct()
    {
    }

    /** A stored value outside 1 to MAX_DAYS was not written here: the default. */
    public static function fromStored(mixed $stored): int
    {
        $days = is_int($stored) || (is_string($stored) && ctype_digit($stored)) ? (int) $stored : 0;

        return $days >= 1 && $days <= self::MAX_DAYS ? $days : self::DEFAULT_DAYS;
    }

    /**
     * A posted or sent value, exactly a whole number of days in range.
     *
     * @throws \InvalidArgumentException
     */
    public static function accepted(mixed $value): int
    {
        $text = is_int($value) ? (string) $value : $value;
        if (!is_string($text) || preg_match('/^[1-9]\d{0,2}$/D', $text) !== 1 || (int) $text > self::MAX_DAYS) {
            throw new \InvalidArgumentException('Must be a whole number of days, 1 to ' . self::MAX_DAYS);
        }

        return (int) $text;
    }
}
