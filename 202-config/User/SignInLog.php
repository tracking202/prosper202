<?php

declare(strict_types=1);

namespace Prosper202\User;

use Prosper202\Database\Connection;
use Prosper202\Repository\LookupRepositoryFactory;

/**
 * The sign-in audit log (202_users_log): one row per attempt whose
 * credentials were checked, which Account › Settings and GET
 * /system/login-log list and AUTH::is_rate_limited() counts the failures of.
 * Neither the password typed nor the session is stored.
 */
final readonly class SignInLog
{
    public function __construct(private Connection $conn)
    {
    }

    public static function on(\mysqli $db): self
    {
        return new self(LookupRepositoryFactory::connection($db));
    }

    /**
     * @param array<string, string> $errors what the form answered the attempt
     * @param string $requestSnapshot AUTH::login_audit_snapshot()
     * @return int the row's login_id
     * @throws \RuntimeException when the row is not written
     */
    public function append(
        string $userName,
        string $address,
        SignInOutcome $outcome,
        array $errors,
        string $requestSnapshot,
    ): int {
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO 202_users_log (user_name, user_pass, ip_address, login_time, login_success, login_error,'
                . ' login_server, login_session) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $this->conn->bind($stmt, 'sssiisss', [
            $userName, '[filtered]', $address, time(), $outcome->value, serialize($errors), $requestSnapshot, '',
        ]);

        return $this->conn->executeInsert($stmt);
    }

    /**
     * The attempt logged as NotCompleted while it waited for a two-factor
     * code has passed. One that was not logged, or whose row is gone, is
     * logged now. The row must be one of $userId's own user name.
     *
     * @throws \RuntimeException when neither is written
     */
    public function passed(?int $loginId, int $userId, string $address, string $requestSnapshot): void
    {
        $userName = $this->requireNameOf($userId);
        if ($loginId !== null) {
            $stmt = $this->conn->prepareWrite(
                'UPDATE 202_users_log SET login_success = ?, login_error = ? WHERE login_id = ? AND user_name = ? AND '
                    . SignInOutcome::NotCompleted->sqlCondition()
            );
            $this->conn->bind($stmt, 'isis', [SignInOutcome::Passed->value, serialize([]), $loginId, $userName]);
            if ($this->conn->executeUpdate($stmt) === 1) {
                return;
            }
        }
        $this->append($userName, $address, SignInOutcome::Passed, [], $requestSnapshot);
    }

    private function requireNameOf(int $userId): string
    {
        $stmt = $this->conn->prepareWrite('SELECT user_name FROM 202_users WHERE user_id = ?');
        $this->conn->bind($stmt, 'i', [$userId]);
        $row = $this->conn->fetchOne($stmt);
        if ($row === null) {
            throw new \RuntimeException('User ' . $userId . ', who signed in, has no row');
        }

        return (string) $row['user_name'];
    }
}
