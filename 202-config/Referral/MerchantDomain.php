<?php

declare(strict_types=1);

namespace Prosper202\Referral;

/**
 * A merchant's name in a signed document: the lower-case host its keys are
 * published on. Shape only; whether it may be fetched is the outbound URL
 * guard's to say.
 */
final class MerchantDomain
{
    public static function isOne(string $value): bool
    {
        return strlen($value) <= 253
            && preg_match('/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]\z/D', $value) === 1;
    }

    public static function keysUrl(string $domain): string
    {
        if (!self::isOne($domain)) {
            throw new \InvalidArgumentException('"' . $domain . '" is not a merchant domain');
        }

        return 'https://' . $domain . KeyDocument::PATH;
    }
}
