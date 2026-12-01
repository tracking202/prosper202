<?php

declare(strict_types=1);

namespace Prosper202\Setup;

use Prosper202\Database\Connection;

/**
 * The lock a write takes before it checks that a public id is free and
 * stores it (TrackerPublicId, RotatorPublicId, RecordPublicId). The click endpoints find a
 * tracker or a redirector by its public id alone, and nothing in the schema
 * keeps those ids apart: rows sharing one were made before the check
 * existed and their links are in the wild, so there is no UNIQUE key
 * (documentation/invariants/schema.md, SCHEMA-23). Without the lock, two
 * writes each found the id free and both stored it.
 *
 * The lock is an exclusive lock on the kind's row of 202_public_id_locks,
 * held until the transaction ends: every such write takes it before its
 * check, so the checks run one at a time, and the check is a locking read,
 * so a snapshot taken earlier in a joined transaction cannot hide an id
 * committed since. A row lock rather than GET_LOCK: it ends with the
 * transaction that wrote the id, whoever owns that transaction.
 */
final class PublicIdLock
{
    public const int TRACKER = 1;
    public const int ROTATOR = 2;
    public const int CAMPAIGN = 3;
    public const int LANDING_PAGE = 4;

    /** The lock's name in Connection::holdLock(). */
    public static function name(int $kind): string
    {
        return 'public_id:' . $kind;
    }

    /**
     * Take $kind's lock in the transaction open on $conn. A failed statement
     * throws (QueryException); outside a transaction it is refused, since the
     * lock would end with its own statement.
     */
    public static function take(Connection $conn, int $kind): void
    {
        if (!in_array($kind, [self::TRACKER, self::ROTATOR, self::CAMPAIGN, self::LANDING_PAGE], true)) {
            throw new \InvalidArgumentException("Unknown public id kind $kind");
        }
        if (!$conn->inTransaction()) {
            throw new \LogicException('A public id lock outside a transaction ends with its own statement.');
        }
        if ($conn->holdsLock(self::name($kind))) {
            return;
        }
        // On a duplicate key this takes an exclusive lock on the existing
        // row; a plain INSERT IGNORE would take a shared one, and two of
        // those cannot both be raised.
        $stmt = $conn->prepareWrite('INSERT INTO 202_public_id_locks (lock_id) VALUES (?) ON DUPLICATE KEY UPDATE lock_id = lock_id');
        $conn->bind($stmt, 'i', [$kind]);
        $conn->executeUpdate($stmt);
        $conn->holdLock(self::name($kind));
    }

    /**
     * Run $fn holding $kind's lock: inside the transaction the caller holds
     * on $conn, or in one of its own, committed when $fn returns.
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    public static function run(Connection $conn, int $kind, callable $fn): mixed
    {
        $locked = static function () use ($conn, $kind, $fn): mixed {
            self::take($conn, $kind);

            return $fn();
        };

        return $conn->inTransaction() ? $conn->joinTransaction($locked) : $conn->transaction($locked);
    }
}
