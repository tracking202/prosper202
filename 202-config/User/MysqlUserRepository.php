<?php

declare(strict_types=1);

namespace Prosper202\User;

use Prosper202\Database\Connection;
use RuntimeException;

final class MysqlUserRepository implements UserRepositoryInterface
{
    public function __construct(private Connection $conn)
    {
    }

    public function list(int $offset, int $limit): array
    {
        $countStmt = $this->conn->prepareRead(
            'SELECT COUNT(*) AS total FROM 202_users WHERE user_deleted = 0'
        );
        $countRow = $this->conn->fetchOne($countStmt);
        $total = (int) ($countRow['total'] ?? 0);

        $stmt = $this->conn->prepareRead(
            'SELECT user_id, user_fname, user_lname, user_name, user_email, user_timezone,
                    user_active, user_deleted, user_time_register
             FROM 202_users WHERE user_deleted = 0 ORDER BY user_id ASC LIMIT ? OFFSET ?'
        );
        $this->conn->bind($stmt, 'ii', [$limit, $offset]);
        $rows = $this->conn->fetchAll($stmt);

        return ['rows' => $rows, 'total' => $total];
    }

    public function findById(int $id): ?array
    {
        $stmt = $this->conn->prepareRead(
            'SELECT user_id, user_fname, user_lname, user_name, user_email, user_timezone,
                    user_active, user_deleted, user_time_register
             FROM 202_users WHERE user_id = ? AND user_deleted = 0 LIMIT 1'
        );
        $this->conn->bind($stmt, 'i', [$id]);

        return $this->conn->fetchOne($stmt);
    }

    /**
     * Every NOT NULL column of 202_users without a DEFAULT is named, so the
     * row is valid under a strict sql_mode (NewUserInsertsNameEveryRequiredColumnTest),
     * with the values POST /users gives them: the dash email is the account
     * email, install_hash the install's (user 1's, as Settings › Users copies
     * it), user_hash empty, and a publisher id for t202pubid links.
     */
    public function create(array $data): int
    {
        $hashedPass = hash_user_pass($data['password']);
        $now = time();
        $publisherId = bin2hex(random_bytes(5));

        // No second account takes the email (EmailClaim); EmailTaken when one has it.
        return EmailClaim::run($this->conn, (string) $data['email'], null, fn (): int => $this->conn->transaction(function () use ($data, $hashedPass, $now, $publisherId): int {
            $stmt = $this->conn->prepareWrite('SELECT install_hash FROM 202_users WHERE user_id = 1 LIMIT 1');
            $installHash = (string) (($this->conn->fetchOne($stmt) ?? [])['install_hash'] ?? '');

            $stmt = $this->conn->prepareWrite(
                'INSERT INTO 202_users
                    (user_fname, user_lname, user_name, user_pass, user_email, user_dash_email, user_timezone,
                     user_time_register, user_active, install_hash, user_hash, user_public_publisher_id, user_deleted)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0)'
            );
            $this->conn->bind($stmt, 'sssssssiisss', [
                $data['fname'], $data['lname'], $data['name'],
                $hashedPass, $data['email'], $data['email'], $data['timezone'] ?? 'UTC',
                $now, $data['active'] ?? 1, $installHash, '', $publisherId,
            ]);
            $userId = $this->conn->executeInsert($stmt);

            $stmt = $this->conn->prepareWrite(
                'INSERT INTO 202_users_pref (user_id) VALUES (?)'
            );
            $this->conn->bind($stmt, 'i', [$userId]);
            $this->conn->execute($stmt);
            $stmt->close();

            // Every account starts with its default attribution model (plan §6.4).
            \Prosper202\Attribution\DefaultModel::ensureFor($this->conn, $userId);

            return $userId;
        }));
    }

    public function update(int $id, array $data): void
    {
        $allowedFields = ['user_fname' => 's', 'user_lname' => 's', 'user_email' => 's', 'user_timezone' => 's', 'user_active' => 'i'];

        $sets = [];
        $values = [];
        $types = '';

        foreach ($allowedFields as $field => $type) {
            if (array_key_exists($field, $data)) {
                $sets[] = "$field = ?";
                $values[] = $data[$field];
                $types .= $type;
            }
        }

        $changesPassword = false;
        if (array_key_exists('user_pass', $data) && $data['user_pass'] !== '') {
            $sets[] = 'user_pass = ?';
            $values[] = hash_user_pass((string) $data['user_pass']);
            $types .= 's';
            $changesPassword = true;
        }

        if (empty($sets)) {
            throw new RuntimeException('No fields to update');
        }

        $values[] = $id;
        $types .= 'i';
        $revokes = $changesPassword
            || (array_key_exists('user_active', $data) && !UserStanding::isActive($data['user_active']));

        // Switched off, or given a new password, the user's remember-me keys
        // and open sessions end in the same transaction (RememberMeKeys,
        // SessionGeneration).
        $write = fn () => $this->conn->transaction(function () use ($sets, $types, $values, $id, $revokes): void {
            $stmt = $this->conn->prepareWrite(
                'UPDATE 202_users SET ' . implode(', ', $sets) . ' WHERE user_id = ?'
            );
            $this->conn->bind($stmt, $types, $values);
            $this->conn->execute($stmt);
            $stmt->close();
            if ($revokes) {
                RememberMeKeys::revokeAll($this->conn, $id);
                SessionGeneration::bump($this->conn, $id);
            }
        });
        if (array_key_exists('user_email', $data)) {
            // No second account takes the email (EmailClaim); EmailTaken when one has it.
            EmailClaim::run($this->conn, (string) $data['user_email'], $id, $write);
        } else {
            $write();
        }
    }

    public function softDelete(int $id): void
    {
        // Every user delete purges what must not outlive the user, in the
        // same transaction as the soft delete (UserDataPurge).
        //
        // deleteUser() runs in a transaction of its own, which
        // Connection::transaction() refuses to begin inside another (a nested
        // begin commits the outer one, CLAUDE.md #13).
        (new UserDataPurge($this->conn->writeConnection()))->deleteUser($id);
    }

    public function listRoles(): array
    {
        $stmt = $this->conn->prepareRead(
            'SELECT role_id, role_name FROM 202_roles ORDER BY role_id'
        );

        return $this->conn->fetchAll($stmt);
    }

    public function assignRole(int $userId, int $roleId): void
    {
        $stmt = $this->conn->prepareWrite(
            'INSERT IGNORE INTO 202_user_role (user_id, role_id) VALUES (?, ?)'
        );
        $this->conn->bind($stmt, 'ii', [$userId, $roleId]);
        $this->conn->execute($stmt);
        $stmt->close();
    }

    public function removeRole(int $userId, int $roleId): void
    {
        $stmt = $this->conn->prepareWrite(
            'DELETE FROM 202_user_role WHERE user_id = ? AND role_id = ?'
        );
        $this->conn->bind($stmt, 'ii', [$userId, $roleId]);
        $this->conn->execute($stmt);
        $stmt->close();
    }

    public function getPreferences(int $userId): ?array
    {
        $stmt = $this->conn->prepareRead(
            'SELECT * FROM 202_users_pref WHERE user_id = ? LIMIT 1'
        );
        $this->conn->bind($stmt, 'i', [$userId]);

        return $this->conn->fetchOne($stmt);
    }

    public function updatePreferences(int $userId, array $data): void
    {
        $allowedFields = [
            'user_pref_limit' => 'i', 'user_pref_time_predefined' => 's',
            'user_tracking_domain' => 's', 'user_cpc_or_cpv' => 's',
            'user_account_currency' => 's', 'user_slack_incoming_webhook' => 's',
            'user_pref_cloak_referer' => 's', 'user_daily_email' => 's',
            'ipqs_api_key' => 's', 'chart_time_range' => 's',
        ];

        $sets = [];
        $values = [];
        $types = '';

        foreach ($allowedFields as $field => $type) {
            if (array_key_exists($field, $data)) {
                $sets[] = "$field = ?";
                $values[] = $data[$field];
                $types .= $type;
            }
        }

        if (empty($sets)) {
            throw new RuntimeException('No valid fields to update');
        }

        $values[] = $userId;
        $types .= 'i';

        $stmt = $this->conn->prepareWrite(
            'UPDATE 202_users_pref SET ' . implode(', ', $sets) . ' WHERE user_id = ?'
        );
        $this->conn->bind($stmt, $types, $values);
        $this->conn->execute($stmt);
        $stmt->close();
    }
}
