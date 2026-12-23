<?php

declare(strict_types=1);

namespace Prosper202\License\Entitlement;

/** The rules the claims of every signed document share. */
final class Claim
{
    private const string ISSUER =
        '~^https://(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?::(?!443$)[1-9][0-9]{0,4})?$~D';
    private const string HOST =
        '/^(?=.{4,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])$/D';

    /** A whole number of seconds: a JSON integer, never text that holds one. */
    public static function isTime(mixed $value): bool
    {
        return is_int($value) && $value > 0;
    }

    /** An https origin and nothing more. */
    public static function isIssuer(mixed $value): bool
    {
        return is_string($value) && preg_match(self::ISSUER, $value) === 1;
    }

    /** A lower-case domain name: no scheme, port, path, trailing dot or address. */
    public static function isDomain(mixed $value): bool
    {
        return is_string($value) && preg_match(self::HOST, $value) === 1;
    }

    /** An id of the kind $prefix names: the prefix, then 32 lower-case hex. */
    public static function isId(mixed $value, string $prefix): bool
    {
        return is_string($value) && preg_match('/^' . $prefix . '_[0-9a-f]{32}$/D', $value) === 1;
    }

    /** @throws TokenRefused */
    public static function refuse(string $field, string $why): never
    {
        throw new TokenRefused(TokenRefused::BAD_CLAIM, 'It is signed, but its ' . $field . ' ' . $why . '.');
    }
}
