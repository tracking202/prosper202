<?php

declare(strict_types=1);

namespace Api\V3\Support;

use Api\V3\Exception\ConflictException;
use Prosper202\Database\Connection;

/** One approval at a time in an install (an admin's may write another account): what it compared stays what it writes over. */
final class StagedApplyLock
{
    private const WAIT_SECONDS = 10;

    /**
     * @template T
     * @param callable(): T $apply
     * @return T
     */
    public static function run(Connection $conn, callable $apply): mixed
    {
        // GET_LOCK names are server-wide and at most 64 characters.
        $name = "CONCAT('p202_apply_', MD5(DATABASE()))";
        $got = $conn->fetchOne($conn->prepareWrite("SELECT GET_LOCK($name, " . self::WAIT_SECONDS . ') AS got'));
        if ($got === null || $got['got'] === null) {
            throw new \RuntimeException('GET_LOCK failed for an apply');
        }
        if ((int) $got['got'] !== 1) {
            throw new ConflictException('Another change is being applied. Nothing was applied: try again in a moment.');
        }
        try {
            return $apply();
        } finally {
            try {
                $conn->fetchOne($conn->prepareWrite("SELECT RELEASE_LOCK($name) AS released"));
            } catch (\Throwable $e) {
                // The lock ends with the connection; what was applied stands.
                error_log('p202: RELEASE_LOCK failed after an apply: ' . $e->getMessage());
            }
        }
    }
}
