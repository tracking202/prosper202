<?php

declare(strict_types=1);

namespace Prosper202\Http;

/**
 * What a privacy switch governs. Each is a 202_users_pref column of its own
 * from 1.9.83 (PrivacySwitches); until then one value, user_pref_privacy,
 * decided all three.
 */
enum PrivacyPurpose: string
{
    /** The visitor's address (and, on a conversion, their browser) is kept shortened. */
    case Masking = 'masking';
    /** No click cookie, and no recognising the visitor from one request to the next. */
    case Cookies = 'cookies';
    /** The visitor is asked, and is not recognised or shared until they say yes. */
    case Consent = 'consent';

    public function column(): string
    {
        return 'user_pref_privacy_' . $this->value;
    }

    /** @return list<string> */
    public static function columns(): array
    {
        return array_map(static fn (self $purpose): string => $purpose->column(), self::cases());
    }
}
