<?php

declare(strict_types=1);

namespace Prosper202\Setup\TrackingCheck;

use Prosper202\Database\Connection;

/** The account's tracking checks and what each found (202_setup_checks), the newest KEEP of them. */
final class CheckStore
{
    public const KEEP = 20;

    public function __construct(private readonly Connection $conn)
    {
    }

    /** @param array<string, mixed> $result what the check answered, without its id */
    public function save(int $userId, array $result): int
    {
        $json = json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return $this->conn->transaction(function () use ($userId, $result, $json): int {
            $stmt = $this->conn->prepareWrite(
                'INSERT INTO 202_setup_checks (user_id, started_at, finished_at, check_status, failed_step, check_result)'
                . ' VALUES (?, ?, ?, ?, ?, ?)'
            );
            $this->conn->bind($stmt, 'iiisss', [
                $userId, (int) $result['started_at'], (int) $result['finished_at'], (string) $result['status'],
                $result['failed_step'], $json,
            ]);
            $id = $this->conn->executeInsert($stmt);

            $stmt = $this->conn->prepareWrite(
                'SELECT check_id FROM 202_setup_checks WHERE user_id = ? ORDER BY check_id DESC LIMIT 1 OFFSET ' . self::KEEP
            );
            $this->conn->bind($stmt, 'i', [$userId]);
            $oldest = $this->conn->fetchOne($stmt);
            if ($oldest !== null) {
                $stmt = $this->conn->prepareWrite('DELETE FROM 202_setup_checks WHERE user_id = ? AND check_id <= ?');
                $this->conn->bind($stmt, 'ii', [$userId, (int) $oldest['check_id']]);
                $this->conn->executeUpdate($stmt);
            }

            return $id;
        });
    }

    /**
     * The account's newest check, or null when it has run none. A stored
     * result that does not read throws: read as none, a failed check would
     * look like one never run.
     *
     * @return array<string, mixed>|null
     */
    public function latest(int $userId): ?array
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT check_id, check_result FROM 202_setup_checks WHERE user_id = ? ORDER BY check_id DESC LIMIT 1'
        );
        $this->conn->bind($stmt, 'i', [$userId]);
        $row = $this->conn->fetchOne($stmt);
        if ($row === null) {
            return null;
        }
        $result = json_decode((string) $row['check_result'], true);
        if (!is_array($result)) {
            throw new \RuntimeException('Tracking check ' . (int) $row['check_id'] . ' holds a result that is not JSON');
        }

        return ['check_id' => (int) $row['check_id']] + $result;
    }
}
