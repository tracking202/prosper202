<?php

declare(strict_types=1);

namespace Prosper202\User;

use Prosper202\Database\Connection;
use Prosper202\Database\Exceptions\QueryException;

/**
 * When each API key last read, wrote and proposed in each area of API v3
 * (202_api_key_activity), for Account › Key activity.
 *
 * A key working all day would write a row per request, so a row is written
 * once in EVERY seconds: its times are right to within that.
 */
final class ApiKeyActivity
{
    /** Seconds in which one key's further use of one area writes nothing. */
    public const EVERY = 300;

    public const READ = 'read';
    public const WRITE = 'write';
    public const PROPOSE = 'propose';

    /** Seconds a write waits for a row another request holds: where the server cannot end the answer first, the client waits too. */
    private const LOCK_WAIT = 1;

    private const NO_SUCH_TABLE = 1146;

    /**
     * Records what a request did. It never fails the request: a row that
     * cannot be written is logged, and before the upgrade makes the table
     * there is none to write.
     */
    public static function note(\mysqli $db, int $userId, #[\SensitiveParameter] string $key, string $area, string $kind, int $now): void
    {
        if ($userId < 1 || $key === '') {
            return;
        }
        try {
            $conn = new Connection($db);
            $id = [ApiKeyStore::hash($key), $area, $kind];
            $stmt = $conn->prepareWrite('SELECT last_at FROM 202_api_key_activity WHERE key_hash = ? AND area = ? AND kind = ?');
            $conn->bind($stmt, 'sss', $id);
            $row = $conn->fetchOne($stmt);
            // A time to come was stamped before the clock was set back.
            if ($row !== null && (int) $row['last_at'] <= $now && $now - (int) $row['last_at'] < self::EVERY) {
                return;
            }
            self::withShortLockWait($conn, static function () use ($conn, $id, $userId, $now): void {
                $stmt = $conn->prepareWrite(
                    'INSERT INTO 202_api_key_activity (key_hash, area, kind, user_id, first_at, last_at) VALUES (?, ?, ?, ?, ?, ?)'
                    . ' ON DUPLICATE KEY UPDATE first_at = LEAST(first_at, VALUES(first_at)), last_at = VALUES(last_at)'
                );
                $conn->bind($stmt, 'sssiii', [...$id, $userId, $now, $now]);
                $conn->executeUpdate($stmt);
            });
        } catch (\Throwable $e) {
            if (!Connection::isMysqlError($e, self::NO_SUCH_TABLE, "doesn't exist")) {
                error_log('Prosper202: an API key\'s use of ' . $area . ' was not recorded: ' . $e->getMessage());
            }
        }
    }

    /** Runs $write with this session's row lock wait at LOCK_WAIT, then puts the session's own back. */
    private static function withShortLockWait(Connection $conn, callable $write): void
    {
        $wait = $conn->fetchOne($conn->prepareWrite('SELECT @@SESSION.innodb_lock_wait_timeout AS seconds'));
        $set = static function (int $seconds) use ($conn): void {
            $conn->executeUpdate($conn->prepareWrite('SET SESSION innodb_lock_wait_timeout = ' . $seconds));
        };
        $set(self::LOCK_WAIT);
        try {
            $write();
        } finally {
            $set((int) ($wait['seconds'] ?? 50));
        }
    }

    /**
     * @return array<string, array<string, array<string, array{first_at: int, last_at: int}>>>
     *         key hash => area => kind => when
     * @throws QueryException
     */
    public static function ofUser(Connection $conn, int $userId): array
    {
        $stmt = $conn->prepareRead(
            'SELECT key_hash, area, kind, first_at, last_at FROM 202_api_key_activity WHERE user_id = ? ORDER BY area, kind'
        );
        $conn->bind($stmt, 'i', [$userId]);
        $activity = [];
        foreach ($conn->fetchAll($stmt) as $row) {
            $activity[(string) $row['key_hash']][(string) $row['area']][(string) $row['kind']] = [
                'first_at' => (int) $row['first_at'],
                'last_at' => (int) $row['last_at'],
            ];
        }

        return $activity;
    }

    /**
     * Removes the rows of keys that are gone, but for those a revoked key's
     * record (RevokedKeys) still shows; the number removed.
     *
     * @throws QueryException
     */
    public static function removeOrphans(Connection $conn): int
    {
        $users = $conn->fetchAll($conn->prepareWrite('SELECT DISTINCT user_id FROM 202_api_key_activity'));
        $removed = 0;
        foreach (array_column($users, 'user_id') as $userId) {
            $stmt = $conn->prepareWrite(
                'DELETE a FROM 202_api_key_activity a WHERE a.user_id = ? AND NOT EXISTS (SELECT 1 FROM 202_api_keys k WHERE k.user_id = a.user_id'
                . ' AND (k.key_hash = a.key_hash OR (k.key_hash IS NULL AND CONVERT(SHA2(k.api_key, 256) USING ascii) COLLATE ascii_bin = a.key_hash)))'
                . ' AND NOT EXISTS (SELECT 1 FROM 202_api_key_revocations r WHERE r.activity_id = a.key_hash AND r.user_id = a.user_id)'
            );
            $conn->bind($stmt, 'i', [(int) $userId]);
            $removed += $conn->executeUpdate($stmt);
        }

        return $removed;
    }
}
