<?php

declare(strict_types=1);

namespace Prosper202\Consent\Signals;

/**
 * What a site's consent tool left in cookies the tracking domain can read
 * (it shares a parent domain with the site): TCF v2, GPP and the US Privacy
 * string. Global Privacy Control is a header and is not here
 * (RequestSignals::withGlobalPrivacyControl()).
 */
final class ConsentSignals
{
    public function __construct(
        /** Whether the visitor consented, asked under European rules. */
        public readonly ?SignalAnswer $optIn,
        /** Whether the visitor opted out, under a US state's rules: No is opted out. */
        public readonly ?SignalAnswer $optOut
    ) {
    }

    /** @param array<array-key, mixed> $cookies */
    public static function fromCookies(array $cookies): self
    {
        $tcf = self::text($cookies['euconsent-v2'] ?? null);
        $gpp = self::text($cookies['__gpp'] ?? null);
        $sections = $gpp === null
            ? ['tcf' => null, 'us' => null]
            : GppString::answers($gpp, self::text($cookies['__gpp_sid'] ?? null));
        $us = [$sections['us']];
        // The name the specification gives, and the one some tools write.
        foreach ([$cookies['usprivacy'] ?? null, $cookies['us_privacy'] ?? null] as $cookie) {
            $value = self::text($cookie);
            $us[] = $value === null ? null : UsPrivacyString::answer($value);
        }

        return new self(
            SignalAnswer::strictest($tcf === null ? null : TcfString::answer($tcf), $sections['tcf']),
            SignalAnswer::strictest(...$us)
        );
    }

    private static function text(mixed $value): ?string
    {
        if (is_array($value)) {
            return '?'; // reads as no string any of these knows
        }

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
