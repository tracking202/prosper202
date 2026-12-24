<?php

declare(strict_types=1);

namespace Prosper202\Backup;

use Prosper202\Database\Connection;
use Prosper202\Security\IntegrationSecretStore;

/**
 * The backup settings (one row), the storage's keys (sealed, in the
 * integration secrets store) and the record of every run. A read or write
 * that fails throws: an unread row is not "no settings", nor a run that never
 * happened.
 */
final class BackupStore
{
    public const RUNNING = 'running';
    public const OK = 'ok';
    public const FAILED = 'failed';

    public const SCHEDULED = 'scheduled';
    public const MANUAL = 'manual';
    public const UPGRADE = 'upgrade';

    public const ACCESS_KEY = 'backup_s3_access_key';
    public const SECRET_KEY = 'backup_s3_secret_key';
    /** The secrets store keeps secrets by account. These are the install's, so no account's deletion takes them. */
    public const INSTALL = 0;

    private const ERROR_CHARACTERS = 1000;

    public function __construct(private readonly Connection $conn)
    {
    }

    public function settings(): BackupSettings
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT enabled, run_hour, destination, local_directory, s3_endpoint, s3_region, s3_bucket, s3_prefix,
                    keep_count, enabled_at, run_requested_at, key_copied_id
             FROM 202_backup_settings WHERE user_id = ? LIMIT 1'
        );
        $this->conn->bind($stmt, 'i', [self::INSTALL]);
        $row = $this->conn->fetchOne($stmt);
        if ($row === null) {
            return new BackupSettings();
        }

        return new BackupSettings(
            (int) $row['enabled'] === 1,
            (int) $row['run_hour'],
            (string) $row['destination'],
            (string) $row['local_directory'],
            (string) $row['s3_endpoint'],
            (string) $row['s3_region'],
            (string) $row['s3_bucket'],
            (string) $row['s3_prefix'],
            (int) $row['keep_count'],
            $row['enabled_at'] === null ? null : (int) $row['enabled_at'],
            $row['run_requested_at'] === null ? null : (int) $row['run_requested_at'],
            (string) $row['key_copied_id'],
        );
    }

    /**
     * Saves the form's settings, and each storage key that is given; a null
     * one is left as it is. One transaction.
     */
    public function save(
        BackupSettings $settings,
        #[\SensitiveParameter] ?string $accessKey,
        #[\SensitiveParameter] ?string $secretKey,
        int $by,
        int $now
    ): void {
        $this->conn->transaction(function () use ($settings, $accessKey, $secretKey, $by, $now): void {
            $was = $this->settings();
            $enabledAt = $settings->enabled ? ($was->enabled ? $was->enabledAt : $now) : null;
            $values = [
                (int) $settings->enabled, $settings->hour, $settings->destination, $settings->directory,
                $settings->endpoint,
                $settings->region, $settings->bucket, $settings->prefix, $settings->keep, $enabledAt, $now, $by,
            ];
            $stmt = $this->conn->prepareWrite(
                'INSERT INTO 202_backup_settings (user_id, enabled, run_hour, destination, local_directory, s3_endpoint,
                     s3_region, s3_bucket, s3_prefix, keep_count, enabled_at, updated_at, updated_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE enabled = ?, run_hour = ?, destination = ?, local_directory = ?,
                     s3_endpoint = ?, s3_region = ?, s3_bucket = ?, s3_prefix = ?, keep_count = ?, enabled_at = ?,
                     updated_at = ?, updated_by = ?'
            );
            $types = 'iissssssiiii';
            $this->conn->bind($stmt, 'i' . $types . $types, [self::INSTALL, ...$values, ...$values]);
            $this->conn->executeUpdate($stmt);
            $secrets = new IntegrationSecretStore($this->conn);
            foreach ([self::ACCESS_KEY => $accessKey, self::SECRET_KEY => $secretKey] as $name => $value) {
                if ($value !== null) {
                    $secrets->put(self::INSTALL, $name, $value, 0, $by, 'page', $now);
                }
            }
        });
    }

    /**
     * Whether each storage key is stored, without opening it.
     *
     * @return array{access: string|null, secret: string|null} its version, or null when there is none
     */
    public function storageKeyVersions(): array
    {
        $secrets = new IntegrationSecretStore($this->conn);

        return [
            'access' => $secrets->version(self::INSTALL, self::ACCESS_KEY),
            'secret' => $secrets->version(self::INSTALL, self::SECRET_KEY),
        ];
    }

    /**
     * @return array{0: string, 1: string}
     * @throws BackupFailed when one is missing or cannot be opened
     */
    public function storageKeys(int $now): array
    {
        $secrets = new IntegrationSecretStore($this->conn);
        $keys = [];
        foreach ([self::ACCESS_KEY, self::SECRET_KEY] as $name) {
            try {
                $secret = $secrets->open(self::INSTALL, $name, $now);
            } catch (\Prosper202\Security\UnreadableSecret $e) {
                error_log('Backups: ' . $e->getMessage());
                throw new BackupFailed('The stored storage keys cannot be opened, so nothing was sent. Enter them'
                    . ' again on Account > Settings > Backups; the server log says why.');
            }
            if ($secret === null) {
                throw new BackupFailed('The storage\'s access key and secret key are not both stored. Enter them on'
                    . ' Account > Settings > Backups.');
            }
            $keys[] = $secret->current;
        }

        return [$keys[0], $keys[1]];
    }

    /** Takes the one lock backups of this database are made under, for as long as this connection lasts. */
    public function takeLock(): bool
    {
        return $this->lock('SELECT GET_LOCK(?, 0) AS answer') === 1;
    }

    /** The server also lets it go when the connection ends, but not before the next statement elsewhere can ask. */
    public function letLockGo(): void
    {
        $this->lock('SELECT RELEASE_LOCK(?) AS answer');
    }

    /** Whether a backup of this database is being made now, by any process of any machine. */
    public function isRunning(): bool
    {
        return $this->lock('SELECT IS_USED_LOCK(?) IS NOT NULL AS answer') === 1;
    }

    private function lock(string $sql): int
    {
        // A lock's name is the server's, not the database's, and 64 characters at most.
        $stmt = $this->conn->prepareWrite('SELECT DATABASE() AS name');
        $name = $this->conn->fetchOne($stmt)['name'] ?? null;
        $stmt = $this->conn->prepareWrite($sql);
        $this->conn->bind($stmt, 's', ['p202_backup_' . substr(hash('sha256', (string) $name), 0, 40)]);
        $answer = $this->conn->fetchOne($stmt)['answer'] ?? null;
        if ($answer === null) {
            throw new BackupFailed('The database could not say whether another backup is running, so none was'
                . ' started.');
        }

        return (int) $answer;
    }

    public function requestRun(int $now): void
    {
        $this->change('INSERT INTO 202_backup_settings (user_id, run_requested_at) VALUES (?, ?)
            ON DUPLICATE KEY UPDATE run_requested_at = ?', 'iii', [self::INSTALL, $now, $now]);
    }

    /** Takes the request to back up now, so that it is answered once. */
    public function takeRequest(int $requestedAt): bool
    {
        return $this->change(
            'UPDATE 202_backup_settings SET run_requested_at = NULL WHERE user_id = ? AND run_requested_at = ?',
            'ii',
            [self::INSTALL, $requestedAt]
        ) === 1;
    }

    public function keyCopied(string $keyId): void
    {
        $this->change('INSERT INTO 202_backup_settings (user_id, key_copied_id) VALUES (?, ?)
            ON DUPLICATE KEY UPDATE key_copied_id = ?', 'iss', [self::INSTALL, $keyId, $keyId]);
    }

    public function begin(string $kind, string $destination, string $keyId, int $now): int
    {
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO 202_backup_runs (kind, status, started_at, destination, key_id) VALUES (?, ?, ?, ?, ?)'
        );
        $this->conn->bind($stmt, 'ssiss', [$kind, self::RUNNING, $now, $destination, $keyId]);

        return $this->conn->executeInsert($stmt);
    }

    public function succeed(
        int $runId,
        string $location,
        int $bytes,
        int $tables,
        int $rows,
        string $note,
        int $now
    ): void {
        $changed = $this->change(
            'UPDATE 202_backup_runs SET status = ?, finished_at = ?, location = ?, bytes = ?, table_count = ?,
                    row_count = ?, note = ?
             WHERE user_id = ? AND run_id = ? AND status = ?',
            'sisiiisiis',
            [self::OK, $now, $location, $bytes, $tables, $rows, $note === '' ? null : self::cut($note),
                self::INSTALL, $runId, self::RUNNING]
        );
        if ($changed !== 1) {
            throw new BackupFailed('The backup\'s record is gone.');
        }
    }

    /** Records a failure: on its run, or as a run of its own when it failed before one was recorded. */
    public function fail(?int $runId, string $kind, string $destination, string $why, int $startedAt, int $now): void
    {
        if ($runId !== null) {
            $this->change(
                'UPDATE 202_backup_runs SET status = ?, finished_at = ?, error = ? WHERE user_id = ? AND run_id = ?'
                    . ' AND status = ?',
                'sisiis',
                [self::FAILED, $now, self::cut($why), self::INSTALL, $runId, self::RUNNING]
            );

            return;
        }
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO 202_backup_runs (kind, status, started_at, finished_at, destination, error) VALUES (?, ?,'
                . ' ?, ?, ?, ?)'
        );
        $this->conn->bind($stmt, 'ssiiss', [$kind, self::FAILED, $startedAt, $now, $destination, self::cut($why)]);
        $this->conn->executeInsert($stmt);
    }

    /** Only while the backup lock is held: a run still marked as running then was stopped. */
    public function failStopped(int $now): void
    {
        $this->change(
            'UPDATE 202_backup_runs SET status = ?, finished_at = ?, error = ? WHERE user_id = ? AND status = ?',
            'sisis',
            [self::FAILED, $now, 'It was stopped before it finished (a time limit, a restart or a full memory).',
                self::INSTALL, self::RUNNING]
        );
    }

    public function removed(int $runId, int $now): void
    {
        $this->change('UPDATE 202_backup_runs SET removed_at = ? WHERE user_id = ? AND run_id ='
            . ' ?', 'iii', [$now, self::INSTALL, $runId]);
    }

    public function note(int $runId, string $note): void
    {
        $this->change('UPDATE 202_backup_runs SET note = ? WHERE user_id = ? AND run_id ='
            . ' ?', 'sii', [self::cut($note), self::INSTALL, $runId]);
    }

    /** @return list<array<string, mixed>> the newest runs first */
    public function runs(int $limit = 10): array
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT run_id, kind, status, started_at, finished_at, destination, location, bytes, table_count, row_count,
                    key_id, error, note, removed_at
             FROM 202_backup_runs ORDER BY run_id DESC LIMIT ?'
        );
        $this->conn->bind($stmt, 'i', [$limit]);

        return $this->conn->fetchAll($stmt);
    }

    /** When the newest run of these kinds and statuses began; null when there is none. */
    public function lastStarted(?string $kind, ?string $status): ?int
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT MAX(started_at) AS at FROM 202_backup_runs WHERE kind = COALESCE(?, kind) AND status ='
                . ' COALESCE(?, status)'
        );
        $this->conn->bind($stmt, 'ss', [$kind, $status]);
        $row = $this->conn->fetchOne($stmt);

        return ($row['at'] ?? null) === null ? null : (int) $row['at'];
    }

    /** @return list<array{run_id: int, location: string}> finished backups still kept, newest first */
    public function kept(string $kind, string $destination): array
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT run_id, location FROM 202_backup_runs
             WHERE kind = ? AND destination = ? AND status = ? AND removed_at IS NULL ORDER BY run_id DESC'
        );
        $this->conn->bind($stmt, 'sss', [$kind, $destination, self::OK]);

        return array_map(
            static fn (array $row): array => [
                'run_id' => (int) $row['run_id'],
                'location' => (string) $row['location'],
            ],
            $this->conn->fetchAll($stmt)
        );
    }

    /** @param list<mixed> $values */
    private function change(string $sql, string $types, array $values): int
    {
        $stmt = $this->conn->prepareWrite($sql);
        $this->conn->bind($stmt, $types, $values);

        return $this->conn->executeUpdate($stmt);
    }

    private static function cut(string $text): string
    {
        return mb_substr($text, 0, self::ERROR_CHARACTERS);
    }
}
