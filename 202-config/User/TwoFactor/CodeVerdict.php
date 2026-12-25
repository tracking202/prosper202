<?php

declare(strict_types=1);

namespace Prosper202\User\TwoFactor;

/** What TwoFactorStore::check() found about a typed code. Only the first two let anybody in. */
enum CodeVerdict
{
    case Accepted;
    case RecoveryCodeAccepted;
    case Wrong;
    /** Right, but it has signed somebody in already: a code is good once. */
    case AlreadyUsed;
    /** Not looked at: too many wrong codes in a row. A recovery code is still taken. */
    case Locked;
    /** The stored secret cannot be opened, so no code can be checked. A recovery code is still taken. */
    case Unreadable;
    /** Neither six digits nor the shape of a recovery code. */
    case NotACode;
    /** The user has no two-factor sign-in to check a code for. */
    case NotSetUp;

    public function passed(): bool
    {
        return $this === self::Accepted || $this === self::RecoveryCodeAccepted;
    }

    /** Whether a code was looked at and refused: logged as a failed sign-in, which the throttle counts. */
    public function isGuess(): bool
    {
        return $this === self::Wrong || $this === self::AlreadyUsed;
    }

    /** The sentence for the person who typed it. */
    public function sentence(): string
    {
        return match ($this) {
            self::Accepted, self::RecoveryCodeAccepted => '',
            self::Wrong => 'That code is not right. Enter the one your app shows now.',
            self::AlreadyUsed => 'That code was already used. Wait for your app to show the next one.',
            self::Locked => 'Too many wrong codes. Use a recovery code, or wait and try again.',
            self::Unreadable => 'Codes cannot be checked: this server cannot open its saved secret. Use a recovery code.',
            self::NotACode => 'Enter the 6 digits your app shows, or one of your recovery codes.',
            self::NotSetUp => 'Two-factor sign-in is not on for this account.',
        };
    }
}
