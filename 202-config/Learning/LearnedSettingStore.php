<?php

declare(strict_types=1);

namespace Prosper202\Learning;

use Prosper202\Database\Connection;
use UnexpectedValueException;

/**
 * 202_learned_settings and its history. Every write runs in a transaction
 * of its own that first locks the setting's row (FOR UPDATE, before any
 * plain read: #36), so a hold made while a learner ran is seen and kept,
 * and each change of status or value appends one history row, of which the
 * newest HISTORY_KEEP per setting and subject are kept.
 */
final class LearnedSettingStore implements LearnedRowWriter
{
    public const int HISTORY_KEEP = 20;

    private const int DEADLOCK_TRIES = 3;

    private const string COLUMNS = 'user_id, setting_key, subject_kind, subject_id, learner_version, status, value_json,'
        . ' default_json, evidence_json, verdict_json, failure_reason, checked_at, fitted_at, failures, next_check_at';

    public function __construct(private readonly Connection $conn)
    {
    }

    public function connection(): Connection
    {
        return $this->conn;
    }

    /** The stored row, or null when none is stored. A row that cannot be read throws, naming the field. */
    public function find(int $userId, string $key, Subject $subject): ?LearnedRow
    {
        $stmt = $this->conn->prepareRead('SELECT ' . self::COLUMNS . ' FROM 202_learned_settings'
            . ' WHERE user_id = ? AND setting_key = ? AND subject_kind = ? AND subject_id = ?');
        $this->conn->bind($stmt, 'issi', [$userId, $key, $subject->kind, $subject->id]);
        $row = $this->conn->fetchOne($stmt);

        return $row === null ? null : LearnedRow::fromDb($row);
    }

    /**
     * Every stored row of the account as the database holds it, for a reader
     * that reports a malformed row on its own line (LearningView) rather than
     * failing the rest.
     *
     * @return list<array<string, mixed>>
     */
    public function rawRows(int $userId): array
    {
        $stmt = $this->conn->prepareRead('SELECT ' . self::COLUMNS . ' FROM 202_learned_settings WHERE user_id = ?'
            . ' ORDER BY setting_key, subject_kind, subject_id');
        $this->conn->bind($stmt, 'i', [$userId]);

        return $this->conn->fetchAll($stmt);
    }

    /**
     * Write what $build answers for the row as it stands under lock (null:
     * none stored, or one that could not be read, which is logged and
     * replaced). A held row is never passed to $build and never changed
     * here: the answer is false. $build answering null writes nothing.
     *
     * @param callable(?LearnedRow): ?LearnedRow $build
     */
    public function recordOutcome(int $userId, string $key, Subject $subject, int $now, callable $build): bool
    {
        return $this->inTransaction(function () use ($userId, $key, $subject, $now, $build): bool {
            [$raw, $prev] = $this->locked($userId, $key, $subject);
            if ($raw !== null && $raw['status'] === LearnedStatus::HELD_DEFAULT) {
                return false;
            }
            $next = $build($prev);
            if ($next === null) {
                return false;
            }
            if ($next->isHeld()) {
                throw new \LogicException('A hold is written by hold(), not by a learning run');
            }
            $this->write($next, $raw, $now);

            return true;
        });
    }

    /**
     * Pin the expert default for this setting and subject: readers get the
     * default and the cron leaves the row until release(). What the last
     * check found (evidence, verdict) is kept for the page; the learned
     * value is not. False when it was already held.
     *
     * @param array<string, mixed> $default
     */
    public function hold(int $userId, string $key, Subject $subject, int $version, array $default, int $now): bool
    {
        return $this->inTransaction(function () use ($userId, $key, $subject, $version, $default, $now): bool {
            [$raw, $prev] = $this->locked($userId, $key, $subject);
            if ($raw !== null && $raw['status'] === LearnedStatus::HELD_DEFAULT) {
                return false;
            }
            $this->write(new LearnedRow(
                $userId,
                $key,
                $subject,
                $version,
                LearnedStatus::HELD_DEFAULT,
                null,
                $default,
                $prev?->evidence,
                $prev?->verdict,
                null,
                $prev?->checkedAt,
                $prev?->fittedAt,
                $prev?->failures ?? 0,
                null,
            ), $raw, $now);

            return true;
        });
    }

    /**
     * Undo hold(): the row reads as the expert default and is due at once, so
     * the next run (or the caller's) learns it again. False when it was not
     * held.
     *
     * @param array<string, mixed> $default
     */
    public function release(int $userId, string $key, Subject $subject, int $version, array $default, int $now): bool
    {
        return $this->inTransaction(function () use ($userId, $key, $subject, $version, $default, $now): bool {
            [$raw, $prev] = $this->locked($userId, $key, $subject);
            if ($raw === null || $raw['status'] !== LearnedStatus::HELD_DEFAULT) {
                return false;
            }
            $this->write(new LearnedRow(
                $userId,
                $key,
                $subject,
                $version,
                LearnedStatus::DEFAULT,
                null,
                $default,
                $prev?->evidence,
                null,
                null,
                $prev?->checkedAt,
                $prev?->fittedAt,
                0,
                $now,
            ), $raw, $now);

            return true;
        });
    }

    /**
     * The newest history rows of a setting and subject, newest first.
     *
     * @return list<array{changed_at: int, learner_version: int, status: string, value_json: ?string, verdict_json: ?string}>
     */
    public function history(int $userId, string $key, Subject $subject, int $limit): array
    {
        $stmt = $this->conn->prepareRead('SELECT changed_at, learner_version, status, value_json, verdict_json'
            . ' FROM 202_learned_setting_history WHERE user_id = ? AND setting_key = ? AND subject_kind = ? AND subject_id = ?'
            . ' ORDER BY history_id DESC LIMIT ?');
        $this->conn->bind($stmt, 'issii', [$userId, $key, $subject->kind, $subject->id, $limit]);
        $out = [];
        foreach ($this->conn->fetchAll($stmt) as $r) {
            $out[] = [
                'changed_at' => (int) $r['changed_at'],
                'learner_version' => (int) $r['learner_version'],
                'status' => (string) $r['status'],
                'value_json' => $r['value_json'] === null ? null : (string) $r['value_json'],
                'verdict_json' => $r['verdict_json'] === null ? null : (string) $r['verdict_json'],
            ];
        }

        return $out;
    }

    /**
     * $fn in a transaction of its own, run again after a deadlock: two first
     * writes of one absent row (a hold and a run) take the same gap lock and
     * one is rolled back whole (#34). A lock wait timeout is not retried.
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    private function inTransaction(callable $fn): mixed
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $this->conn->transaction($fn);
            } catch (\Throwable $e) {
                if ($attempt >= self::DEADLOCK_TRIES || !Connection::isMysqlError($e, 1213, 'Deadlock found')) {
                    throw $e;
                }
            }
        }
    }

    /**
     * The row locked for this transaction: as stored, and as read (null when
     * it cannot be read, which is logged by account, setting and field).
     *
     * @return array{0: ?array<string, mixed>, 1: ?LearnedRow}
     */
    private function locked(int $userId, string $key, Subject $subject): array
    {
        $stmt = $this->conn->prepareWrite('SELECT ' . self::COLUMNS . ' FROM 202_learned_settings'
            . ' WHERE user_id = ? AND setting_key = ? AND subject_kind = ? AND subject_id = ? FOR UPDATE');
        $this->conn->bind($stmt, 'issi', [$userId, $key, $subject->kind, $subject->id]);
        $raw = $this->conn->fetchOne($stmt);
        if ($raw === null) {
            return [null, null];
        }
        if (!is_string($raw['status'] ?? null)) {
            throw new UnexpectedValueException("The learned setting {$key} of account {$userId} has no status");
        }
        try {
            return [$raw, LearnedRow::fromDb($raw)];
        } catch (UnexpectedValueException $e) {
            error_log("p202 learning: the stored {$key} for {$subject->kind} {$subject->id} of account {$userId} could not be read"
                . ' and is replaced: ' . $e->getMessage());

            return [$raw, null];
        }
    }

    /** @param array<string, mixed>|null $raw the row as stored before, for the history's comparison */
    private function write(LearnedRow $row, ?array $raw, int $now): void
    {
        $value = $row->value === null ? null : LearnedRow::encode($row->value);
        $verdict = $row->verdict === null ? null : LearnedRow::encode($row->verdict);
        $stmt = $this->conn->prepareWrite('INSERT INTO 202_learned_settings (' . self::COLUMNS . ')'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            . ' ON DUPLICATE KEY UPDATE learner_version = VALUES(learner_version), status = VALUES(status),'
            . ' value_json = VALUES(value_json), default_json = VALUES(default_json), evidence_json = VALUES(evidence_json),'
            . ' verdict_json = VALUES(verdict_json), failure_reason = VALUES(failure_reason), checked_at = VALUES(checked_at),'
            . ' fitted_at = VALUES(fitted_at), failures = VALUES(failures), next_check_at = VALUES(next_check_at)');
        $this->conn->bind($stmt, 'issiissssssiiii', [
            $row->userId,
            $row->settingKey,
            $row->subject->kind,
            $row->subject->id,
            $row->learnerVersion,
            $row->status,
            $value,
            LearnedRow::encode($row->default),
            $row->evidence === null ? null : LearnedRow::encode($row->evidence),
            $verdict,
            $row->failureReason === null ? null : mb_substr($row->failureReason, 0, 255),
            $row->checkedAt,
            $row->fittedAt,
            min($row->failures, 65535),
            $row->nextCheckAt,
        ]);
        $this->conn->executeUpdate($stmt);

        $changed = $raw === null || $raw['status'] !== $row->status || !self::sameJson($raw['value_json'] ?? null, $value);
        if (!$changed) {
            return;
        }
        $stmt = $this->conn->prepareWrite('INSERT INTO 202_learned_setting_history'
            . ' (user_id, setting_key, subject_kind, subject_id, changed_at, learner_version, status, value_json, verdict_json)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $this->conn->bind($stmt, 'issiiisss', [
            $row->userId, $row->settingKey, $row->subject->kind, $row->subject->id, $now, $row->learnerVersion, $row->status,
            $value, $verdict,
        ]);
        $this->conn->executeInsert($stmt);

        $stmt = $this->conn->prepareWrite('SELECT history_id FROM 202_learned_setting_history'
            . ' WHERE user_id = ? AND setting_key = ? AND subject_kind = ? AND subject_id = ?'
            . ' ORDER BY history_id DESC LIMIT 1 OFFSET ?');
        $this->conn->bind($stmt, 'issii', [$row->userId, $row->settingKey, $row->subject->kind, $row->subject->id, self::HISTORY_KEEP - 1]);
        $oldestKept = $this->conn->fetchOne($stmt);
        if ($oldestKept !== null) {
            $stmt = $this->conn->prepareWrite('DELETE FROM 202_learned_setting_history'
                . ' WHERE user_id = ? AND setting_key = ? AND subject_kind = ? AND subject_id = ? AND history_id < ?');
            $this->conn->bind($stmt, 'issii', [
                $row->userId, $row->settingKey, $row->subject->kind, $row->subject->id, (int) $oldestKept['history_id'],
            ]);
            $this->conn->executeUpdate($stmt);
        }
    }

    private static function sameJson(mixed $stored, ?string $new): bool
    {
        if ($stored === null || $new === null) {
            return $stored === null && $new === null;
        }
        if (!is_string($stored)) {
            return false;
        }
        try {
            return json_decode($stored, true, 64, JSON_THROW_ON_ERROR) == json_decode($new, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return false;
        }
    }
}
