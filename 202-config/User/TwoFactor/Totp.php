<?php

declare(strict_types=1);

namespace Prosper202\User\TwoFactor;

/**
 * The time-based one-time code an authenticator app shows (RFC 6238), with
 * the settings every app supports: HMAC-SHA1, 30-second steps, 6 digits.
 */
final class Totp
{
    public const int STEP_SECONDS = 30;
    public const int DIGITS = 6;
    public const int SECRET_BYTES = 20;

    /** Steps either side of the server's own that still count: a phone's clock is rarely exact. */
    public const int WINDOW = 1;

    private function __construct()
    {
    }

    public static function newSecret(): string
    {
        return random_bytes(self::SECRET_BYTES);
    }

    public static function codeAt(#[\SensitiveParameter] string $secret, int $step): string
    {
        $mac = hash_hmac('sha1', pack('J', $step), $secret, true);
        $offset = ord($mac[19]) & 0x0f;
        $number = ((ord($mac[$offset]) & 0x7f) << 24)
            | (ord($mac[$offset + 1]) << 16)
            | (ord($mac[$offset + 2]) << 8)
            | ord($mac[$offset + 3]);

        return str_pad((string) ($number % 10 ** self::DIGITS), self::DIGITS, '0', STR_PAD_LEFT);
    }

    /** The newest step near $now that $code is right for, or null when it is right for none. */
    public static function matchingStep(
        #[\SensitiveParameter] string $secret,
        #[\SensitiveParameter] string $code,
        int $now
    ): ?int {
        $current = intdiv($now, self::STEP_SECONDS);
        $found = null;
        for ($step = $current - self::WINDOW; $step <= $current + self::WINDOW; $step++) {
            if ($step >= 0 && hash_equals(self::codeAt($secret, $step), $code)) {
                $found = $step;
            }
        }

        return $found;
    }

    /** The otpauth:// address an app reads from the QR code. */
    public static function uri(#[\SensitiveParameter] string $secret, string $issuer, string $account): string
    {
        return 'otpauth://totp/' . rawurlencode($issuer) . ':' . rawurlencode($account)
            . '?secret=' . Base32::encode($secret) . '&issuer=' . rawurlencode($issuer)
            . '&algorithm=SHA1&digits=' . self::DIGITS . '&period=' . self::STEP_SECONDS;
    }
}
