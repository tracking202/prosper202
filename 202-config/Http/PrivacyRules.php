<?php

declare(strict_types=1);

namespace Prosper202\Http;

use Prosper202\Consent\Signals\SignalPolicy;
use Prosper202\Identity\VisitorCookieLifetime;

/**
 * Everything a 202_users_pref row says about how its account's visitors are
 * treated: the privacy switches, what their consent cookies decide
 * (SignalPolicy) and how long the p202vid cookie lasts.
 */
final class PrivacyRules
{
    private function __construct(
        public readonly PrivacySwitches $switches,
        public readonly string $signals,
        public readonly int $cookieDays
    ) {
    }

    /** What applies when an account's rules cannot be read: everyone is held back. */
    public static function unreadable(): self
    {
        return new self(PrivacySwitches::uniform('all'), SignalPolicy::ALL, VisitorCookieLifetime::DEFAULT_DAYS);
    }

    /** No preferences row: nothing was set. */
    public static function unset(): self
    {
        return new self(
            PrivacySwitches::uniform('disabled'),
            SignalPolicy::fromRow([]),
            VisitorCookieLifetime::DEFAULT_DAYS
        );
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $switches = PrivacySwitches::fromRow($row);
        $signals = SignalPolicy::fromRow($row);

        return new self(
            $signals === SignalPolicy::ALL ? $switches->askingEurope() : $switches,
            $signals,
            VisitorCookieLifetime::fromStored($row[VisitorCookieLifetime::COLUMN] ?? null)
        );
    }

    /**
     * An account's rules under the install's: the stricter switches and the
     * shorter cookie. The cookies' reading is the account's own, except that
     * an install set to read them for everyone does.
     */
    public function under(self $install): self
    {
        return new self(
            $this->switches->with($install->switches),
            $install->signals === SignalPolicy::ALL ? SignalPolicy::ALL : $this->signals,
            min($this->cookieDays, $install->cookieDays)
        );
    }

    /**
     * A row's columns as they are in force, never NULL.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed> the row
     */
    public static function effective(array $row): array
    {
        $row = PrivacySwitches::effective($row);

        return array_key_exists(SignalPolicy::COLUMN, $row)
            ? [SignalPolicy::COLUMN => SignalPolicy::fromRow($row)] + $row
            : $row;
    }
}
