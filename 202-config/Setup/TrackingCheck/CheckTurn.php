<?php

declare(strict_types=1);

namespace Prosper202\Setup\TrackingCheck;

use Prosper202\Database\Connection;

/**
 * One tracking check at a time on an install. A check holds a web worker
 * while it waits for another to answer its click and its postback, so on a
 * small server several at once take every worker, time out, and each reports
 * that tracking is broken. The lock (GET_LOCK) goes with the database
 * session, so a check that dies frees it.
 */
final class CheckTurn
{
    private function __construct()
    {
    }

    /**
     * What $work answers, or null when another check holds the turn; it does not wait.
     *
     * @param callable(): array<string, mixed> $work
     * @return array<string, mixed>|null
     */
    public static function take(Connection $conn, callable $work): ?array
    {
        $name = self::name($conn);
        $got = self::ask($conn, 'SELECT GET_LOCK(?, 0) AS answer', $name);
        if ($got === null) {
            throw new \RuntimeException('GET_LOCK failed for ' . $name);
        }
        if ($got !== 1) {
            return null;
        }
        try {
            return $work();
        } finally {
            try {
                self::ask($conn, 'SELECT RELEASE_LOCK(?) AS answer', $name);
            } catch (\Throwable $e) {
                // The check is done and stored; the lock goes when this request's connection closes.
                error_log('Tracking check: the turn was not released: ' . $e->getMessage());
            }
        }
    }

    /** GET_LOCK names are server-wide and at most 64 characters. */
    public static function name(Connection $conn): string
    {
        $db = $conn->fetchOne($conn->prepareWrite('SELECT DATABASE() AS db'))['db'] ?? null;
        if (!is_string($db) || $db === '') {
            throw new \RuntimeException('A tracking check needs a selected database to name its lock.');
        }

        return 'p202tc_' . sha1($db);
    }

    private static function ask(Connection $conn, string $sql, string $name): ?int
    {
        $stmt = $conn->prepareWrite($sql);
        $conn->bind($stmt, 's', [$name]);
        $answer = $conn->fetchOne($stmt)['answer'] ?? null;

        return $answer === null ? null : (int) $answer;
    }
}
