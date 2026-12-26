<?php

declare(strict_types=1);

namespace Prosper202\Skills;

use Prosper202\Database\Connection;
use Prosper202\Database\Schema\TableRegistry;

/**
 * Per skill that takes updates: whether they are fetched (auto), kept as
 * they are (pinned) or not used (off), the verified envelope in use, and
 * the last check. Install-wide, like the skills themselves; only an admin
 * changes it (SkillsController).
 */
final class SkillUpdateStore
{
    public const array MODES = ['auto', 'pinned', 'off'];

    public function __construct(private readonly Connection $conn)
    {
    }

    /**
     * Every skill's row, by skill id. A skill with no row is in auto mode
     * with no update.
     *
     * @return array<string, array{mode: string, version: string|null, envelope: string|null, installed_at: int|null, checked_at: int|null, last_problem: string|null}>
     */
    public function rows(): array
    {
        $stmt = $this->conn->prepareWrite('SELECT skill_id, mode, version, envelope, installed_at, checked_at, last_problem FROM `'
            . TableRegistry::SKILL_UPDATES . '`');
        $out = [];
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $out[(string) $row['skill_id']] = [
                // A mode this release does not know is read as off: nothing it cannot account for is served.
                'mode' => in_array($row['mode'], self::MODES, true) ? (string) $row['mode'] : 'off',
                'version' => $row['version'] === null ? null : (string) $row['version'],
                'envelope' => $row['envelope'] === null ? null : (string) $row['envelope'],
                'installed_at' => $row['installed_at'] === null ? null : (int) $row['installed_at'],
                'checked_at' => $row['checked_at'] === null ? null : (int) $row['checked_at'],
                'last_problem' => $row['last_problem'] === null ? null : (string) $row['last_problem'],
            ];
        }
        return $out;
    }

    public function setMode(string $skillId, string $mode): void
    {
        if (!in_array($mode, self::MODES, true)) {
            throw new \InvalidArgumentException('mode is one of ' . implode(', ', self::MODES) . '.');
        }
        $stmt = $this->conn->prepareWrite('INSERT INTO `' . TableRegistry::SKILL_UPDATES . '` (skill_id, mode) VALUES (?, ?)'
            . ' ON DUPLICATE KEY UPDATE mode = VALUES(mode)');
        $this->conn->bind($stmt, 'ss', [$skillId, $mode]);
        $this->conn->executeUpdate($stmt);
    }

    /**
     * Save a completed check only if the skill still has the state we checked.
     * The network request and verification finish before we take the row lock.
     *
     * @param array{envelope: ?string, checked_at: ?int, last_problem: ?string}|null $before
     * @param array{version: string, envelope: string}|null $update A verified newer version.
     */
    public function finishCheck(
        string $id,
        ?array $before,
        int $now,
        ?string $problem,
        ?array $update
    ): bool {
        return $this->conn->transaction(function () use ($id, $before, $now, $problem, $update): bool {
            // A first check has no row yet. This also locks an existing row
            // against other checks and the admin's mode change until commit.
            $lock = $this->conn->prepareWrite(
                'INSERT INTO `' . TableRegistry::SKILL_UPDATES . '` (skill_id) VALUES (?)'
                . ' ON DUPLICATE KEY UPDATE skill_id = skill_id'
            );
            $this->conn->bind($lock, 's', [$id]);
            $this->conn->executeUpdate($lock);
            $read = $this->conn->prepareWrite(
                'SELECT mode, envelope, checked_at, last_problem FROM `' . TableRegistry::SKILL_UPDATES . '`'
                . ' WHERE skill_id = ? FOR UPDATE'
            );
            $this->conn->bind($read, 's', [$id]);
            $row = $this->conn->fetchOne($read);
            if (
                $row === null || $row['mode'] !== 'auto'
                || $row['envelope'] !== ($before['envelope'] ?? null)
                || ($row['checked_at'] === null ? null : (int) $row['checked_at']) !== ($before['checked_at'] ?? null)
                || $row['last_problem'] !== ($before['last_problem'] ?? null)
            ) {
                return false;
            }
            if ($update !== null) {
                $stmt = $this->conn->prepareWrite(
                    'UPDATE `' . TableRegistry::SKILL_UPDATES . '`'
                    . ' SET version = ?, envelope = ?, installed_at = ?, checked_at = ?, last_problem = NULL WHERE skill_id = ?'
                );
                $this->conn->bind($stmt, 'ssiis', [$update['version'], $update['envelope'], $now, $now, $id]);
            } else {
                $stmt = $this->conn->prepareWrite(
                    'UPDATE `' . TableRegistry::SKILL_UPDATES . '` SET checked_at = ?, last_problem = ? WHERE skill_id = ?'
                );
                $this->conn->bind($stmt, 'iss', [$now, $problem === null ? null : mb_substr($problem, 0, 255), $id]);
            }
            $this->conn->executeUpdate($stmt);
            return true;
        });
    }
}
