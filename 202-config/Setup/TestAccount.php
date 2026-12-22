<?php

declare(strict_types=1);

namespace Prosper202\Setup;

use Prosper202\Database\Connection;

/**
 * The reserved account a tracking check records under: one per operator, at
 * BASE + the operator's user id, with no 202_users row.
 *
 * Every report, export, destination, webhook, alert and learning job reads
 * one account's rows, so a test click and conversion owned by an account
 * nobody has stay out of all of them. With no user row it has no sign-in, API
 * key, traffic source, destination or webhook to send through, and the
 * attribution worker treats its conversions as a deleted account's. The
 * statements that read records without naming an account are listed in
 * RecordReadsWithoutAnAccountTest.
 *
 * user_id columns are MEDIUMINT, signed in two tables, so the ids stop at
 * 8,388,607.
 */
final class TestAccount
{
    public const BASE = 8000000;
    public const MAX_OPERATOR = 388607;

    private function __construct()
    {
    }

    /**
     * The test account of operator $userId.
     *
     * @throws \RangeException when the id is outside what the columns can hold beside BASE
     */
    public static function idFor(int $userId): int
    {
        if ($userId < 1 || $userId > self::MAX_OPERATOR) {
            throw new \RangeException('Account ' . $userId . ' has no test account: only accounts 1 to ' . self::MAX_OPERATOR . ' do.');
        }

        return self::BASE + $userId;
    }

    /** The operator whose test account $userId is, by the number alone; null for any other id. */
    public static function operatorOf(int $userId): ?int
    {
        $operator = $userId - self::BASE;

        return $operator >= 1 && $operator <= self::MAX_OPERATOR ? $operator : null;
    }

    /**
     * The account whose postback credentials a request for $userId is held
     * to: the operator's for a test account, the account's own otherwise. An
     * id in the reserved range that a user row holds is that user.
     */
    public static function credentialOwner(Connection $conn, int $userId): int
    {
        $operator = self::operatorOf($userId);

        return $operator === null || self::isRealUser($conn, $userId) ? $userId : $operator;
    }

    /** Whether a user row holds $userId, which a test account's id must not be. */
    public static function isRealUser(Connection $conn, int $userId): bool
    {
        $stmt = $conn->prepareWrite('SELECT user_id FROM 202_users WHERE user_id = ? LIMIT 1');
        $conn->bind($stmt, 'i', [$userId]);

        return $conn->fetchOne($stmt) !== null;
    }
}
