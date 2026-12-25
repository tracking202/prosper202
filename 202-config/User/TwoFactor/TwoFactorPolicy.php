<?php

declare(strict_types=1);

namespace Prosper202\User\TwoFactor;

use Prosper202\Database\Connection;
use Prosper202\Database\Schema\TableRegistry;
use Prosper202\User\RememberMeKeys;
use Prosper202\User\SessionGeneration;

/** Whether every user of the install must sign in with two-factor (Account › Settings). */
final readonly class TwoFactorPolicy
{
    private const string TABLE = TableRegistry::TWO_FACTOR_POLICY;

    public function __construct(private Connection $conn)
    {
    }

    /** Before the 1.9.84 upgrade there is no setting: no. */
    public function required(): bool
    {
        try {
            return $this->read('');
        } catch (\Throwable $e) {
            if (Connection::isMysqlError($e, 1146, "doesn't exist")) {
                return false;
            }
            throw $e;
        }
    }

    /** The same, held as it is until the caller's transaction ends. */
    public function lockedRequired(): bool
    {
        return $this->read(' FOR UPDATE');
    }

    /** How many users who can sign in have not set it up. */
    public function usersWithout(): int
    {
        return count($this->idsWithout());
    }

    /**
     * Require it. Everyone without it is signed out, remembered browsers
     * included, and sets it up at their next sign-in. The admin who asks has
     * it on, so the one who can undo this has shown they can sign in.
     *
     * @return int how many were signed out
     * @throws TwoFactorRefused
     */
    public function require(int $adminId, int $now): int
    {
        return $this->conn->transaction(function () use ($adminId, $now): int {
            $this->write(true, $adminId, $now);
            $without = $this->idsWithout();
            if (in_array($adminId, $without, true)) {
                throw new TwoFactorRefused('Turn two-factor sign-in on for yourself first, under Account › Personal settings.');
            }
            foreach ($without as $userId) {
                SessionGeneration::bump($this->conn, $userId);
                RememberMeKeys::revokeAll($this->conn, $userId);
            }

            return count($without);
        });
    }

    /** Leave it to each user. Whoever has it on keeps it on. */
    public function makeOptional(int $adminId, int $now): void
    {
        $this->write(false, $adminId, $now);
    }

    private function read(string $lock): bool
    {
        $stmt = $this->conn->prepareWrite('SELECT required FROM `' . self::TABLE . '` WHERE policy_id = 1' . $lock);
        $row = $this->conn->fetchOne($stmt);

        return $row !== null && (int) $row['required'] === 1;
    }

    private function write(bool $required, int $adminId, int $now): void
    {
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO `' . self::TABLE . '` (policy_id, required, updated_at, updated_by) VALUES (1, ?, ?, ?)'
            . ' ON DUPLICATE KEY UPDATE required = VALUES(required), updated_at = VALUES(updated_at),'
            . ' updated_by = VALUES(updated_by)'
        );
        $this->conn->bind($stmt, 'iii', [$required ? 1 : 0, $now, $adminId]);
        $this->conn->executeUpdate($stmt);
    }

    /** @return list<int> */
    private function idsWithout(): array
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT u.user_id FROM 202_users u LEFT JOIN 202_user_two_factor t ON t.user_id = u.user_id'
            . ' WHERE u.user_active = 1 AND u.user_deleted = 0 AND t.user_id IS NULL ORDER BY u.user_id'
        );

        return array_map(intval(...), array_column($this->conn->fetchAll($stmt), 'user_id'));
    }
}
