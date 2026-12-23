<?php

declare(strict_types=1);

namespace Prosper202\Referral;

use Prosper202\Database\Connection;

/** An account's token switch, and the install's witness and registry. */
final class ReferralSettings
{
    private const INSTALL = 1;

    public function __construct(private readonly Connection $conn)
    {
    }

    public function emitsToken(int $userId): bool
    {
        $stmt = $this->conn->prepareWrite('SELECT emit_token FROM 202_referral_settings WHERE user_id = ?');
        $this->conn->bind($stmt, 'i', [$userId]);

        return (int) ($this->conn->fetchOne($stmt)['emit_token'] ?? 0) === 1;
    }

    public function setEmitsToken(int $userId, bool $emit, int $now): void
    {
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO 202_referral_settings (user_id, emit_token, updated_at) VALUES (?, ?, ?)'
            . ' ON DUPLICATE KEY UPDATE emit_token = VALUES(emit_token), updated_at = VALUES(updated_at)'
        );
        $this->conn->bind($stmt, 'iii', [$userId, $emit ? 1 : 0, $now]);
        $this->conn->executeUpdate($stmt);
    }

    /** @return array{witness_url: string|null, witness_public_key: string|null, registry_open: bool, registry_url: string|null} */
    public function install(): array
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT witness_url, witness_key, registry_open, registry_url FROM 202_referral_install WHERE install_id = ?'
        );
        $this->conn->bind($stmt, 'i', [self::INSTALL]);
        $row = $this->conn->fetchOne($stmt) ?? ['witness_url' => null, 'witness_key' => null, 'registry_open' => 0, 'registry_url' => null];

        return [
            'witness_url' => $row['witness_url'] === null ? null : (string) $row['witness_url'],
            'witness_public_key' => $row['witness_key'] === null ? null : base64_encode((string) $row['witness_key']),
            'registry_open' => (int) $row['registry_open'] === 1,
            'registry_url' => $row['registry_url'] === null ? null : (string) $row['registry_url'],
        ];
    }

    /**
     * @param array{witness_url: string|null, witness_public_key: string|null, registry_open: bool, registry_url: string|null} $install
     */
    public function setInstall(array $install, int $now): void
    {
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO 202_referral_install (install_id, witness_url, witness_key, registry_open, registry_url, updated_at)'
            . ' VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE witness_url = VALUES(witness_url), witness_key = VALUES(witness_key),'
            . ' registry_open = VALUES(registry_open), registry_url = VALUES(registry_url), updated_at = VALUES(updated_at)'
        );
        $this->conn->bind($stmt, 'issisi', [
            self::INSTALL, $install['witness_url'],
            $install['witness_public_key'] === null ? null : base64_decode($install['witness_public_key'], true),
            $install['registry_open'] ? 1 : 0, $install['registry_url'], $now,
        ]);
        $this->conn->executeUpdate($stmt);
    }
}
