<?php

declare(strict_types=1);

namespace Prosper202\Report\Fatigue\Learning;

use Prosper202\Database\Connection;

/**
 * One fatigue learning per account at a time: the API's and the cron job's
 * hold the account's named lock (GET_LOCK) while they learn, so a second
 * waits for nothing and is told which session holds it.
 *
 * The lock goes with the session, so a process that dies frees it. When
 * the learning throws, that exception is what the caller sees: a release
 * that fails too (the usual case when the connection died under it) is
 * dropped, since it would only hide the cause.
 */
final class FatigueLearningLock
{
    private const string PREFIX = 'p202fl_';

    private function __construct()
    {
    }

    /**
     * Run $work under the account's lock.
     *
     * @template T
     * @param callable(): T $work
     * @return array{ran: true, result: T}|array{ran: false, lock: string, holder: ?int} holder: the
     *   connection id holding it, null when it was let go before it could be read
     */
    public static function run(Connection $conn, int $userId, callable $work): array
    {
        $name = self::name($conn, $userId);
        $got = $conn->fetchOne(self::statement($conn, 'SELECT GET_LOCK(?, 0) AS got', $name));
        if ($got === null || $got['got'] === null) {
            throw new \RuntimeException('GET_LOCK failed for ' . $name);
        }
        if ((int) $got['got'] !== 1) {
            $held = $conn->fetchOne(self::statement($conn, 'SELECT IS_USED_LOCK(?) AS holder', $name));
            if ($held === null) {
                throw new \RuntimeException('IS_USED_LOCK failed for ' . $name);
            }

            return ['ran' => false, 'lock' => $name, 'holder' => $held['holder'] === null ? null : (int) $held['holder']];
        }
        $failure = null;
        try {
            return ['ran' => true, 'result' => $work()];
        } catch (\Throwable $e) {
            $failure = $e;
            throw $e;
        } finally {
            try {
                $conn->fetchOne(self::statement($conn, 'SELECT RELEASE_LOCK(?) AS released', $name));
            } catch (\Throwable $releaseError) {
                if ($failure === null) {
                    throw $releaseError;
                }
            }
        }
    }

    /**
     * The account's lock name. GET_LOCK names are server-wide and at most 64
     * characters, so the database and the account are hashed together (a
     * length-prefix-free join is safe here: the account id is a number and
     * the separator is a NUL no database name holds). No database selected
     * is an error, not a shared lock.
     */
    public static function name(Connection $conn, int $userId): string
    {
        $row = $conn->fetchOne($conn->prepareWrite('SELECT DATABASE() AS db'));
        $db = $row['db'] ?? null;
        if (!is_string($db) || $db === '') {
            throw new \RuntimeException('The fatigue learning needs a selected database to name its lock.');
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
