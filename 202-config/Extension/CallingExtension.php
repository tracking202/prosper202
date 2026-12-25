<?php

declare(strict_types=1);

namespace Prosper202\Extension;

use Prosper202\Database\Connection;

/** The active extension whose API key authenticated a request. */
final readonly class CallingExtension
{
    private function __construct(public int $installationId, public string $id, public int $requestsPerMinute)
    {
    }

    /**
     * Null unless the extension is the account's, active, and works with this
     * core: the first request after an upgrade checks that, and quarantines
     * one that does not.
     */
    public static function of(\mysqli $db, int $userId, int $installationId): ?self
    {
        $conn = new Connection($db);
        $row = self::row($conn, $userId, $installationId);
        if ($row !== null && $row['checked_for'] !== ExtensionLifecycle::coreIdentity()) {
            CompatibilitySweep::forInstall($conn)->check($userId, $installationId, time());
            $row = self::row($conn, $userId, $installationId);
        }
        if ($row === null || $row['status'] !== ExtensionStore::ACTIVE) {
            return null;
        }

        return new self($installationId, (string) $row['extension_key'], (int) $row['requests_per_minute']);
    }

    /** @return array<string, mixed>|null */
    private static function row(Connection $conn, int $userId, int $installationId): ?array
    {
        // The write connection: a replica that lags would keep a key working after it was turned off.
        $stmt = $conn->prepareWrite(
            'SELECT extension_key, status, checked_for, requests_per_minute FROM 202_extensions
             WHERE installation_id = ? AND user_id = ? LIMIT 1'
        );
        $conn->bind($stmt, 'ii', [$installationId, $userId]);

        return $conn->fetchOne($stmt);
    }
}
