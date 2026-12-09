<?php

declare(strict_types=1);

namespace Prosper202\Learning;

use Prosper202\Database\Connection;

/**
 * One learning run per account at a time: the cron's and the API's hold the
 * account's named lock (GET_LOCK) while they learn, and a second is told it
 * is held rather than waiting. The lock goes with the session, so a process
 * that dies frees it. When the work throws, that is what the caller sees:
 * a release that fails as well is dropped, since it would hide the cause.
 */
final class LearningLock
{
    private const string PREFIX = 'p202ls_';

    private function __construct()
    {
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return array{ran: true, result: T}|array{ran: false}
     */
    public static function run(Connection $conn, int $userId, callable $work): array
    {
        $name = self::name($conn, $userId);
        $got = $conn->fetchOne(self::statement($conn, 'SELECT GET_LOCK(?, 0) AS got', $name));
        if ($got === null || $got['got'] === null) {
            throw new \RuntimeException('GET_LOCK failed for ' . $name);
        }
        if ((int) $got['got'] !== 1) {
            return ['ran' => false];
        }
        $failure = null;
        try {
            return ['ran' => true, 'result' => $work()];
        } catch (\Throwable $e) {
            $failure = $e;
            throw $e;
        } finally {
            try {
                $released = $conn->fetchOne(self::statement($conn, 'SELECT RELEASE_LOCK(?) AS released', $name));
                if ($released === null || (int) $released['released'] !== 1) {
                    throw new \RuntimeException('RELEASE_LOCK did not release ' . $name);
                }
            } catch (\Throwable $releaseError) {
                if ($failure === null) {
                    throw $releaseError;
                }
            }
        }
    }

    /**
     * GET_LOCK names are server-wide and at most 64 characters, so the
     * database and the account are hashed together; the account id is a
     * number and the separator a NUL no database name holds (#17). No
     * database selected is an error, not a shared lock.
     */
    public static function name(Connection $conn, int $userId): string
    {
        $row = $conn->fetchOne($conn->prepareWrite('SELECT DATABASE() AS db'));
        $db = $row['db'] ?? null;
        if (!is_string($db) || $db === '') {
            throw new \RuntimeException('Learning needs a selected database to name its lock.');
        }

        return self::PREFIX . sha1($db . "\0" . $userId);
    }

    /** @return \mysqli_stmt */
    private static function statement(Connection $conn, string $sql, string $name)
    {
        $stmt = $conn->prepareWrite($sql);
        $conn->bind($stmt, 's', [$name]);

        return $stmt;
    }
}
