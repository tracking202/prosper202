<?php

declare(strict_types=1);

namespace Prosper202\User\TwoFactor;

/**
 * What a browser holds while its user sets two-factor up: the secret the app
 * is given, until a code shows the app has it, and then the recovery codes,
 * until the user says they are saved. Both are kept in the session for a
 * short time only, and are answered only to the user they were made for.
 */
final class SetupSession
{
    private const int SECRET_SECONDS = 1800;
    private const int CODES_SECONDS = 600;

    private function __construct()
    {
    }

    /**
     * The secret being set up, made now unless one was in the last half hour.
     * $replace says it is for a user who has two-factor on and has just shown
     * a code of it: a secret begun without that code never replaces theirs.
     */
    public static function begin(int $userId, bool $replace): string
    {
        $secret = self::secret($userId, $replace);
        if ($secret === null) {
            $secret = Totp::newSecret();
            withWritableSession(static function () use ($userId, $secret, $replace): void {
                $_SESSION['two_factor_setup'] = [
                    'user_id' => $userId,
                    'since' => time(),
                    'replace' => $replace,
                    'secret' => bin2hex($secret),
                ];
            });
        }

        return $secret;
    }

    public static function secret(int $userId, bool $replace): ?string
    {
        $held = self::held($_SESSION['two_factor_setup'] ?? null, $userId, self::SECRET_SECONDS);
        if (($held['replace'] ?? null) !== $replace) {
            return null;
        }
        $secret = is_string($held['secret'] ?? null) && ctype_xdigit($held['secret']) ? hex2bin($held['secret']) : false;

        return is_string($secret) && strlen($secret) === Totp::SECRET_BYTES ? $secret : null;
    }

    /** @param list<string> $codes RecoveryCodes::mint()'s; the secret is forgotten with them, being stored */
    public static function finish(int $userId, #[\SensitiveParameter] array $codes): void
    {
        withWritableSession(static function () use ($userId, $codes): void {
            unset($_SESSION['two_factor_setup']);
            $_SESSION['two_factor_codes'] = ['user_id' => $userId, 'since' => time(), 'codes' => $codes];
        });
    }

    /** @return list<string> the codes still to be saved, none once they were or after ten minutes */
    public static function codes(int $userId): array
    {
        $held = self::held($_SESSION['two_factor_codes'] ?? null, $userId, self::CODES_SECONDS);

        return is_array($held['codes'] ?? null) ? array_values(array_filter($held['codes'], is_string(...))) : [];
    }

    public static function clear(): void
    {
        withWritableSession(static function (): void {
            unset($_SESSION['two_factor_setup'], $_SESSION['two_factor_codes']);
        });
    }

    /** @return array<mixed> */
    private static function held(mixed $held, int $userId, int $seconds): array
    {
        if (!is_array($held) || ($held['user_id'] ?? null) !== $userId || !is_int($held['since'] ?? null)) {
            return [];
        }
        $age = time() - $held['since'];

        return $age >= 0 && $age <= $seconds ? $held : [];
    }
}
