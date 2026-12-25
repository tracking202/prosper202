<?php

declare(strict_types=1);

namespace Prosper202\User\TwoFactor;

/**
 * The single-use codes that sign a user in without their phone. Each holds
 * 80 random bits, so an unsalted fast hash of one cannot be searched, and no
 * number of guesses at the sign-in page finds one.
 */
final class RecoveryCodes
{
    public const int COUNT = 10;
    private const int BYTES = 10;
    private const int LENGTH = 16;

    private function __construct()
    {
    }

    /** @return list<string> as they are shown: XXXX-XXXX-XXXX-XXXX */
    public static function mint(): array
    {
        $codes = [];
        for ($i = 0; $i < self::COUNT; $i++) {
            $codes[] = implode('-', str_split(Base32::encode(random_bytes(self::BYTES)), 4));
        }

        return $codes;
    }

    /** A typed code without its dashes, spaces and case, or null for what is not one. */
    public static function read(#[\SensitiveParameter] string $typed): ?string
    {
        $code = strtoupper((string) preg_replace('/[\s-]+/', '', $typed));

        return strlen($code) === self::LENGTH && strspn($code, Base32::ALPHABET) === self::LENGTH ? $code : null;
    }

    /** What 202_user_recovery_codes holds for a code read() answered. */
    public static function hash(int $userId, #[\SensitiveParameter] string $code): string
    {
        return hash('sha256', 'p202-recovery-code-v1|' . $userId . '|' . $code);
    }
}
