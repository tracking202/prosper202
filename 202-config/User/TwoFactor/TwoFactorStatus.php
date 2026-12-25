<?php

declare(strict_types=1);

namespace Prosper202\User\TwoFactor;

/** A user's two-factor sign-in, as it may be shown. */
final readonly class TwoFactorStatus
{
    public function __construct(
        public int $enabledAt,
        public int $recoveryCodesLeft,
        public ?int $lockedUntil,
    ) {
    }
}
