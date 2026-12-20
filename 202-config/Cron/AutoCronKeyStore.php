<?php

declare(strict_types=1);

namespace Prosper202\Cron;

/**
 * The two values this install keeps for the AutoCron service
 * (AutoCronClient): the deregister token the service issued, which switches
 * AutoCron off, and the one-time nonce a register or deregister proves this
 * server with (202-cronjobs/autocron-proof.php answers the service's
 * challenge with it).
 *
 * Both are credentials: never logged, never shown. Reads are tri-state
 * (CLAUDE.md #11): a value, null for none, a throw for a failed read or a
 * stored value that is not 64 lower-case hex characters.
 */
interface AutoCronKeyStore
{
    /**
     * @throws \Prosper202\Security\MalformedSecretKey when the stored token is not 64 lower-case hex characters
     * @throws \RuntimeException when it cannot be read
     */
    public function token(): ?string;

    /** @throws \RuntimeException when it cannot be stored (or is not 64 lower-case hex characters) */
    public function storeToken(string $token): void;

    /**
     * A fresh nonce, live for MysqlAutoCronKeyStore::NONCE_TTL_SECONDS from $now.
     *
     * @throws \RuntimeException when it cannot be stored
     */
    public function mintNonce(int $now): string;

    /**
     * The nonce minted at most NONCE_TTL_SECONDS before $now and not spent,
     * or null.
     *
     * @throws \RuntimeException when it cannot be read or is malformed
     */
    public function liveNonce(int $now): ?string;

    /** Spends $nonce if it is still the stored one. @throws \RuntimeException when that write fails */
    public function spendNonce(string $nonce): void;
}
