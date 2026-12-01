<?php

declare(strict_types=1);

namespace Prosper202\User;

use Prosper202\Database\Connection;

/**
 * Every write of an account's email (user_email) runs here. 202_users has
 * no UNIQUE key on the email: installs may already hold one email on
 * several accounts, and which of them owns it is not ours to pick. So no
 * new duplicate is made by serialising the writes instead: each runs under
 * one GET_LOCK named by the database and the email as the column compares
 * it (its collation's weight, so `A@x.com` and `a@x.com` are one lock), and
 * asks, under that lock, whether another account holds it. The lock is let
 * go only after the write's transaction ended, and the question is asked
 * outside any transaction, so it reads every commit: the next writer of
 * that email reads the row this one wrote. (A locking read would add
 * nothing under the lock, and with no index on user_email it would
 * share-lock every row of 202_users it scans.)
 */
final class EmailClaim
{
    /** Seconds a writer waits for another writer of the same email. */
    public const WAIT = 10;

    /**
     * Run $write holding the email's lock. $taken is asked first, under the
     * lock: when it answers true, $write does not run and EmailTaken is
     * thrown. Called outside a transaction: the write's own commits before
     * the lock is let go.
     *
     * @template T
     * @param callable(): T $write
     * @return T
     * @throws EmailTaken
     */
    public static function run(Connection $conn, string $email, ?int $selfId, callable $write, bool $countDeleted = true): mixed
    {
        if ($conn->inTransaction()) {
            throw new \LogicException('An email write was asked to be serialised inside a transaction; the lock would be let go before it commits.');
        }
        $name = self::lockName($conn, $email);
        $stmt = $conn->prepareWrite('SELECT GET_LOCK(?, ?) AS got');
        $conn->bind($stmt, 'si', [$name, self::WAIT]);
        $got = $conn->fetchOne($stmt);
        if ($got === null || (int) ($got['got'] ?? 0) !== 1) {
            throw new \RuntimeException('Another change of this email is still being saved; nothing was written. Try again.');
        }
        try {
            if (self::heldByAnother($conn, $email, $selfId, $countDeleted)) {
                throw new EmailTaken();
            }

            return $write();
        } finally {
            try {
                $release = $conn->prepareWrite('SELECT RELEASE_LOCK(?) AS released');
                $conn->bind($release, 's', [$name]);
                $conn->fetchOne($release);
            } catch (\Throwable $e) {
                // The lock goes with the connection.
                error_log('Prosper202 accounts: an email lock could not be let go: ' . $e->getMessage());
            }
        }
    }

    /**
     * Whether an account other than $selfId holds $email, as the column
     * compares it: on the write connection, outside a transaction, so every
     * commit is read.
     */
    private static function heldByAnother(Connection $conn, string $email, ?int $selfId, bool $countDeleted): bool
    {
        $stmt = $conn->prepareWrite(
            'SELECT user_id FROM 202_users WHERE user_email = ? AND user_id <> ?'
            . ($countDeleted ? '' : ' AND user_deleted != 1')
            . ' LIMIT 1'
        );
        $conn->bind($stmt, 'si', [$email, $selfId ?? 0]);

        return $conn->fetchOne($stmt) !== null;
    }

    /**
     * The lock's name: the database and the email's weight under the
     * column's own collation (trailing spaces dropped where it pads), hashed
     * to fit GET_LOCK's 64 characters.
     */
    public static function lockName(Connection $conn, string $email): string
    {
        $stmt = $conn->prepareWrite(
            "SELECT COLLATION_NAME AS c FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '202_users' AND COLUMN_NAME = 'user_email'"
        );
        $row = $conn->fetchOne($stmt);
        $collation = (string) ($row['c'] ?? '');
        if (preg_match('/^[A-Za-z0-9_]+$/D', $collation) !== 1) {
            throw new \RuntimeException('The collation of 202_users.user_email could not be read, so no email is written');
        }
        $value = "CONVERT(? USING utf8mb4) COLLATE $collation";
        $pads = "CONVERT('a ' USING utf8mb4) COLLATE $collation = CONVERT('a' USING utf8mb4) COLLATE $collation";
        $stmt = $conn->prepareWrite(
            "SELECT DATABASE() AS db, HEX(WEIGHT_STRING(IF($pads, TRIM(TRAILING ' ' FROM $value), $value))) AS w"
        );
        $conn->bind($stmt, 'ss', [$email, $email]);
        $key = $conn->fetchOne($stmt);
        if ($key === null || !isset($key['db'], $key['w'])) {
            throw new \RuntimeException('The email lock could not be named, so no email is written');
        }

        return 'p202email:' . md5((string) $key['db'] . "\0" . (string) $key['w']);
    }
}
