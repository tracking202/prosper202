<?php

declare(strict_types=1);

namespace Prosper202\Destinations;

/**
 * Whether a value a link carried (c1-c4, keyword, utm_*) looks like an email
 * address or a phone number, which Google Analytics may not be sent
 * unhashed. Asked of the whole value, before any cut, and of what each round
 * of URL and HTML-entity decoding turns it into.
 *
 * Email: name@domain.tld anywhere in the value. One a stored column's width
 * cut short (the value is long and ends in name@part) counts too.
 *
 * Phone, only in a form a campaign or ad id does not take:
 * - international: `+` or `tel:` and 8 to 15 digits, separators allowed,
 *   anywhere in the value;
 * - a value that is a space and 10 to 15 digits: `+` in a link arrives as a
 *   space;
 * - a North American number with its area code in parentheses anywhere, or
 *   as the whole value in 3-3-4 groups (212-555-0143). A Google Ads
 *   customer ID written with its dashes can read as one.
 *
 * Not caught, on purpose: a phone number written as digits alone
 * (15551234567), which nothing tells from an ad id; a national number of
 * another country (020 7946 0958); an email spelled out ("jane at example
 * dot com") or in base64; a name or a postal address.
 */
final class PersonalValue
{
    public const EMAIL = 'email';
    public const PHONE = 'phone';
    /** How the log says each. */
    public const LABELS = [self::EMAIL => 'an email address', self::PHONE => 'a phone number'];

    /** The narrowest column a mapped field is stored in (202_keywords.keyword): a value this long may have been cut. */
    private const MAY_BE_CUT = 150;
    private const LOCAL = '[\p{L}\p{M}\p{N}\x{FFFD}._+\-\'"?!#$%*^`{|}~]';
    private const SEPARATORS = '[\s\p{Zs}\p{Pd}.()\/]';

    private function __construct()
    {
    }

    /** self::EMAIL, self::PHONE, or null when the value looks like neither. */
    public static function kind(string $value): ?string
    {
        $now = self::plain($value);
        do {
            if (self::isEmail($now)) {
                return self::EMAIL;
            }
            if (self::isPhone($now)) {
                return self::PHONE;
            }
            $before = $now;
            $now = self::plain(html_entity_decode(rawurldecode($now), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        } while ($now !== $before);

        return null;
    }

    private static function isEmail(string $value): bool
    {
        return self::matches('/' . self::LOCAL . '@(?:[\p{L}\p{M}\p{N}\-]+\.)+(?:xn--[a-z0-9\-]+|[\p{L}\p{M}]{2,})/iu', $value)
            || (mb_strlen($value) >= self::MAY_BE_CUT && self::matches('/' . self::LOCAL . '@[^\s@]*\z/u', $value));
    }

    private static function isPhone(string $value): bool
    {
        $s = self::SEPARATORS;

        return self::matches("/(?<![\\p{L}\\p{N}])(?:\\+|tel:\\+?)[1-9](?:$s{0,2}[0-9]){7,14}(?![0-9])/iu", $value)
            || self::matches('/\A +[1-9][0-9]{9,14}\s*\z/', $value)
            || self::matches('/(?<![\p{L}\p{N}])\([2-9][0-9]{2}\)[\s\p{Zs}]?[2-9][0-9]{2}[\s\p{Zs}\p{Pd}.][0-9]{4}(?![0-9])/u', $value)
            || self::matches('/\A\s*(?:1([\s\p{Zs}\p{Pd}.]))?[2-9][0-9]{2}([\s\p{Zs}\p{Pd}.])[2-9][0-9]{2}\2[0-9]{4}\s*\z/u', $value);
    }

    /** A pattern PCRE could not run says yes: what was not checked is not sent (CLAUDE.md #11). */
    private static function matches(string $pattern, string $value): bool
    {
        return preg_match($pattern, $value) !== 0;
    }

    /** Valid UTF-8, with full-width forms (＠, ＋, １) as the characters they stand for. */
    private static function plain(string $value): string
    {
        return mb_convert_kana(mb_scrub($value, 'UTF-8'), 'as', 'UTF-8');
    }
}
