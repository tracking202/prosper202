<?php

declare(strict_types=1);

namespace Prosper202\Cron;

use Prosper202\Database\Connection;
use Prosper202\Database\Schema\TableRegistry;
use Prosper202\Security\MalformedSecretKey;

/**
 * AutoCronKeyStore in 202_deployment_secrets: the install's, not a user's
 * (one address registers, whoever switched it). The token is replaced by
 * every one the service issues; the nonce row is overwritten by each mint
 * and spent by setting its time to 0, so nothing here deletes.
 */
final class MysqlAutoCronKeyStore implements AutoCronKeyStore
{
    public const TOKEN_NAME = 'autocron_deregister';
    public const NONCE_NAME = 'autocron_proof';
    public const NONCE_TTL_SECONDS = 60;

    public function __construct(private readonly \mysqli $db)
    {
    }

    public static function isHex64(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[0-9a-f]{64}\z/D', $value) === 1;
    }

    public function token(): ?string
    {
        $row = $this->read(self::TOKEN_NAME);
        if ($row === null) {
            return null;
        }
        if (!self::isHex64($row['secret_value'] ?? null)) {
            throw new MalformedSecretKey('The stored AutoCron deregister token is not 64 lower-case hex characters');
        }

        return (string) $row['secret_value'];
    }

    public function storeToken(string $token): void
    {
        if (!self::isHex64($token)) {
            throw new \RuntimeException('An AutoCron deregister token is 64 lower-case hex characters; not stored');
        }
        $this->upsert(self::TOKEN_NAME, $token, time());
    }

    public function mintNonce(int $now): string
    {
        $nonce = bin2hex(random_bytes(32));
        $this->upsert(self::NONCE_NAME, $nonce, $now);

        return $nonce;
    }

    public function liveNonce(int $now): ?string
    {
        $row = $this->read(self::NONCE_NAME);
        if ($row === null) {
            return null;
        }
        if (!self::isHex64($row['secret_value'] ?? null)) {
            throw new MalformedSecretKey('The stored AutoCron proof nonce is not 64 lower-case hex characters');
        }
        $at = (int) ($row['created_at'] ?? 0);
        if ($at <= 0 || $now - $at > self::NONCE_TTL_SECONDS || $at - $now > self::NONCE_TTL_SECONDS) {
            return null;
        }

        return (string) $row['secret_value'];
    }

    public function spendNonce(string $nonce): void
    {
        try {
            $conn = new Connection($this->db);
            $stmt = $conn->prepareWrite(
                'INSERT INTO `' . TableRegistry::DEPLOYMENT_SECRETS . '` (secret_name, secret_value, created_at)'
                . ' VALUES (?, ?, 0)'
                . ' ON DUPLICATE KEY UPDATE created_at = IF(secret_value = VALUES(secret_value), 0, created_at)'
            );
            $conn->bind($stmt, 'ss', [self::NONCE_NAME, $nonce]);
            $conn->executeUpdate($stmt);
        } catch (\Throwable $e) {
            throw new \RuntimeException('The AutoCron proof nonce could not be spent: ' . $e->getMessage(), 0, $e);
        }
    }

    /** @return array<string, mixed>|null */
    private function read(string $name): ?array
    {
        try {
            $conn = new Connection($this->db);
            $stmt = $conn->prepareWrite(
                'SELECT secret_value, created_at FROM `' . TableRegistry::DEPLOYMENT_SECRETS . '`'
                . ' WHERE secret_name = ? LIMIT 1'
            );
            $conn->bind($stmt, 's', [$name]);

            return $conn->fetchOne($stmt);
        } catch (\Throwable $e) {
            throw new \RuntimeException('The AutoCron ' . $name . ' value could not be read: ' . $e->getMessage(), 0, $e);
        }
    }

    private function upsert(string $name, string $value, int $at): void
    {
        try {
            $conn = new Connection($this->db);
            $stmt = $conn->prepareWrite(
                'INSERT INTO `' . TableRegistry::DEPLOYMENT_SECRETS . '` (secret_name, secret_value, created_at)'
                . ' VALUES (?, ?, ?)'
                . ' ON DUPLICATE KEY UPDATE secret_value = VALUES(secret_value), created_at = VALUES(created_at)'
            );
            $conn->bind($stmt, 'ssi', [$name, $value, $at]);
            $conn->executeUpdate($stmt);
        } catch (\Throwable $e) {
            throw new \RuntimeException('The AutoCron ' . $name . ' value could not be stored: ' . $e->getMessage(), 0, $e);
        }
    }
}
