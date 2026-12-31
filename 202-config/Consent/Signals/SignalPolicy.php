<?php

declare(strict_types=1);

namespace Prosper202\Consent\Signals;

use Prosper202\Identity\RequestSignals;

/**
 * What the click path does with a visitor's consent cookies, per account
 * (202_users_pref.user_pref_consent_signals):
 *
 * - off: nothing.
 * - restricted: read only for a visitor the consent switch holds back. A
 *   TCF yes is their yes and a no their refusal. Nobody the switch does not
 *   hold back is treated differently.
 * - all: read for everyone, and everyone who may be in Europe is asked first
 *   (an unknown location counts as Europe; PrivacyRules::fromRow()).
 *
 * A stored NULL follows the consent tools switch: off where the account
 * turned those off, restricted otherwise.
 */
final class SignalPolicy
{
    public const COLUMN = 'user_pref_consent_signals';
    public const OFF = 'off';
    public const RESTRICTED = 'restricted';
    public const ALL = 'all';
    public const SETTINGS = [self::OFF, self::RESTRICTED, self::ALL];

    private function __construct()
    {
    }

    /**
     * The setting a 202_users_pref row holds; an unreadable one is 'all',
     * the one that holds the most back.
     *
     * @param array<array-key, mixed> $row
     */
    public static function fromRow(array $row): string
    {
        $stored = $row[self::COLUMN] ?? null;
        if ($stored === null) {
            return (string) ($row['user_pref_consent_tools'] ?? '1') === '0' ? self::OFF : self::RESTRICTED;
        }

        return in_array($stored, self::SETTINGS, true) ? $stored : self::ALL;
    }

    /**
     * The request's parameters with the cookies' answer as its p202_consent,
     * which every consent reader takes. A refusal from either side wins; a
     * yes answers only a request that carries no answer of its own.
     *
     * @param array<array-key, mixed> $get
     * @param \Closure(): bool $held whether the consent switch holds this visitor back
     * @return array<array-key, mixed>
     */
    public static function apply(array $get, ConsentSignals $signals, string $setting, \Closure $held): array
    {
        if (
            $setting === self::OFF || ($signals->optIn === null && $signals->optOut === null)
            || !RequestSignals::consentGiven($get)
        ) {
            return $get;
        }
        $isHeld = $held();
        if ($setting === self::RESTRICTED && !$isHeld) {
            return $get;
        }
        // Someone who is held back needs a yes anyway. Someone who is not is
        // tracked unless they opted out, so an opt-out that cannot be read is one.
        $refused = $signals->optIn === SignalAnswer::No || $signals->optOut === SignalAnswer::No
            || ($signals->optOut === SignalAnswer::Unreadable && !$isHeld);
        if ($refused) {
            $get[RequestSignals::CONSENT_PARAM] = '0';
        } elseif ($signals->optIn === SignalAnswer::Yes && !RequestSignals::consentSaidYes($get)) {
            $get[RequestSignals::CONSENT_PARAM] = '1';
        }

        return $get;
    }
}
