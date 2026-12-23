<?php

declare(strict_types=1);

namespace Prosper202\Consent\Signals;

/** The IAB US Privacy string (`1YNN`): version, notice, opted out of sale, LSPA. */
final class UsPrivacyString
{
    private function __construct()
    {
    }

    /** Null for `1---`, which says the string does not apply to this visitor. */
    public static function answer(string $string): ?SignalAnswer
    {
        if (preg_match('/^1[YN-]([YN-])[YN-]$/D', $string, $m) !== 1) {
            return SignalAnswer::Unreadable;
        }
        if ($m[1] === '-') {
            return $string === '1---' ? null : SignalAnswer::Unreadable;
        }

        return $m[1] === 'Y' ? SignalAnswer::No : SignalAnswer::Yes;
    }
}
