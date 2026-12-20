<?php

declare(strict_types=1);

namespace Prosper202\Cron;

/**
 * The answer 202-cronjobs/autocron-proof.php gives the AutoCron service: for
 * a challenge of 64 lower-case hex characters and this install's live nonce
 * (AutoCronKeyStore::liveNonce()), HMAC-SHA256 with the nonce as key, as 64
 * lower-case hex. Null when there is no live nonce or the challenge is not
 * one, which the page answers 404.
 */
final class AutoCronProof
{
    public static function answer(?string $nonce, mixed $challenge): ?string
    {
        if ($nonce === null || !MysqlAutoCronKeyStore::isHex64($nonce) || !MysqlAutoCronKeyStore::isHex64($challenge)) {
            return null;
        }

        return hash_hmac('sha256', (string) $challenge, $nonce);
    }
}
