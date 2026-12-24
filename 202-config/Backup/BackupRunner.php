<?php

declare(strict_types=1);

namespace Prosper202\Backup;

use Prosper202\Database\Connection;

/**
 * Makes one backup: the database read, compressed, encrypted and sent to the
 * chosen destination in one pass, then recorded. Any failure removes what was
 * written, is recorded, and is thrown.
 *
 * It opens its own connections. The dump's session settings are not the
 * application's, and a connection that sat idle through a long dump may have
 * been closed by the server when the result has to be recorded.
 */
final class BackupRunner
{
    private const RETRY_SECONDS = 3600;

    /**
     * @param \Closure(): \mysqli $connect opens a new connection to the database
     * @param bool $filesAreKept false in a container whose own disk is gone after a deploy
     * @param (\Closure(BackupSettings, BackupStore): Destination)|null $destination a test's
     */
    public function __construct(
        private readonly \Closure $connect,
        private readonly string $version,
        private readonly bool $filesAreKept,
        private readonly ?\Closure $destination = null,
        private readonly ?string $installDir = null,
    ) {
    }

    /** The runner for this install, from what connect.php has loaded. */
    public static function forInstall(): self
    {
        return new self(
            self::connect(...),
            (string) constant('PROSPER202_VERSION'),
            !\auto_upgrade_disabled()
        );
    }

    /**
     * What the cron job runs every time: a requested backup, or the day's
     * when it is due; null when there is nothing to do.
     *
     * @throws BackupFailed
     */
    public function runIfDue(int $now): ?BackupResult
    {
        $store = $this->store();
        $settings = $store->settings();
        if ($settings->requestedAt !== null) {
            return $store->takeRequest($settings->requestedAt) ? $this->run(BackupStore::MANUAL) : null;
        }
        if (
            !self::isDue(
                $settings,
                $store->lastStarted(BackupStore::SCHEDULED, BackupStore::OK),
                $store->lastStarted(BackupStore::SCHEDULED, null),
                $now
            )
        ) {
            return null;
        }

        return $store->isRunning() ? null : $this->run(BackupStore::SCHEDULED);
    }

    /** Due once from each day's hour (UTC) on, and an hour after an attempt that did not succeed. */
    public static function isDue(BackupSettings $settings, ?int $lastOk, ?int $lastAttempt, int $now): bool
    {
        if (!$settings->enabled) {
            return false;
        }
        $slot = intdiv($now, 86400) * 86400 + $settings->hour * 3600;
        if ($slot > $now) {
            $slot -= 86400;
        }

        return ($lastOk === null || $lastOk < $slot)
            && ($lastAttempt === null || $lastAttempt <= $now - self::RETRY_SECONDS);
    }

    /** @throws BackupFailed */
    public function run(string $kind): BackupResult
    {
        // The connection that reads the database holds the lock too: it is
        // busy for as long as the backup runs, and the server frees the lock
        // when it ends, however it ends. The web server and the cron job can
        // be in different containers, which share no lock file.
        $reader = ($this->connect)();
        $lock = new BackupStore(new Connection($reader));
        try {
            if (!$lock->takeLock()) {
                throw new BackupFailed('Another backup of this install is running. Wait for it to finish, then try'
                    . ' again.');
            }
            try {
                return $this->locked($kind, $reader, time());
            } finally {
                try {
                    $lock->letLockGo();
                } catch (\Throwable $e) {
                    error_log('Backups: the lock is let go with the connection instead: ' . $e->getMessage());
                }
            }
        } finally {
            $reader->close();
        }
    }

    private function locked(string $kind, \mysqli $reader, int $started): BackupResult
    {
        $runId = null;
        $destination = null;
        $chosen = '';
        try {
            $store = $this->store();
            $store->failStopped($started);
            $settings = $store->settings();
            $chosen = $settings->destination;
            $destination = $this->destination === null
                ? $this->destinationOf($settings, $store) : ($this->destination)($settings, $store);
            $key = BackupKey::ensure($this->filesAreKept, $this->installDir);
            $destination->begin(BackupName::make($started));
            $bytes = 0;
            $writer = new SealedWriter(
                $key,
                static function (string $sealed) use ($destination, &$bytes): void {
                    $bytes += strlen($sealed);
                    $destination->put($sealed);
                },
                ['prosper202' => $this->version, 'made_at' => $started]
            );
            $dump = (new DatabaseDump($reader, $this->version))->run(
                $writer->write(...),
                // Recorded after the snapshot, so a restored database does not hold a backup that never ends.
                static function () use ($store, $kind, $destination, $key, $started, &$runId): void {
                    $runId = $store->begin($kind, $destination->kind(), $key->id(), $started);
                }
            );
            $writer->finish();
            $location = $destination->finish($key);
        } catch (\Throwable $e) {
            $destination?->abort();
            $why = $e instanceof BackupFailed ? $e->getMessage()
                : 'The backup stopped on an unexpected error; the server log says which.';
            error_log('Backups: ' . $kind . ' backup failed: ' . $e->getMessage()
                . ' in ' . $e->getFile() . ':' . $e->getLine());
            try {
                $this->store()->fail($runId, $kind, $chosen, $why, $started, time());
            } catch (\Throwable $unrecorded) {
                error_log('Backups: that failure could not be recorded: ' . $unrecorded->getMessage());
            }
            throw $e instanceof BackupFailed ? $e : new BackupFailed($why, 0, $e);
        }

        $notes = $dump['left_out'] === [] ? [] : ['Not in it, since Prosper202 has none of its own: '
            . implode(', ', array_slice($dump['left_out'], 0, 5))
            . (count($dump['left_out']) > 5 ? ' and ' . (count($dump['left_out']) - 5) . ' more' : '') . '.'];
        $rows = array_sum($dump['tables']);
        try {
            $store = $this->store();
            $made = count($dump['tables']);
            $store->succeed((int) $runId, $location, $bytes, $made, $rows, implode(' ', $notes), time());
        } catch (\Throwable $e) {
            error_log('Backups: ' . $e->getMessage());
            throw new BackupFailed('The backup was made at ' . $location . ', but that could not be recorded; the'
                . ' server log says why.', 0, $e);
        }
        $kept = $this->prune($store, $destination, $kind, $settings->keep);
        if ($kept !== null) {
            $notes[] = $kept;
            try {
                $store->note((int) $runId, implode(' ', $notes));
            } catch (\Throwable $e) {
                error_log('Backups: ' . $e->getMessage());
            }
        }

        return new BackupResult((int) $runId, $location, $bytes, count($dump['tables']), $rows, $key->id(), $notes);
    }

    /** Deletes this kind's backups past the number to keep; what stopped it, or null. The backup just made stands. */
    private function prune(BackupStore $store, Destination $destination, string $kind, int $keep): ?string
    {
        try {
            $here = array_values(array_filter(
                $store->kept($kind, $destination->kind()),
                static fn (array $run): bool => $destination->holds($run['location'])
            ));
            foreach (array_slice($here, $keep) as $run) {
                $destination->remove($run['location']);
                $store->removed($run['run_id'], time());
            }
        } catch (\Throwable $e) {
            error_log('Backups: old backups could not be deleted: ' . $e->getMessage());

            return 'Old backups were not deleted: ' . ($e instanceof BackupFailed ? $e->getMessage()
                : 'the server log says why.');
        }

        return null;
    }

    private function destinationOf(BackupSettings $settings, BackupStore $store): Destination
    {
        if ($settings->destination === Destination::S3) {
            [$access, $secret] = $store->storageKeys(time());

            return new S3Destination(
                new S3Client($settings->endpoint, $settings->region, $settings->bucket, $access, $secret),
                $settings->prefix
            );
        }
        if ($settings->destination !== Destination::LOCAL) {
            throw new BackupFailed('The stored backup destination is not one this version knows. Save it again on'
                . ' Account > Settings > Backups.');
        }
        if ($settings->directory === '' && !$this->filesAreKept) {
            throw new BackupFailed('This install runs in a container, whose own disk is gone after the next deploy.'
                . ' Choose S3-compatible storage, or a directory on a mounted volume, on Account > Settings >'
                . ' Backups.');
        }

        $directory = $settings->directory;

        return new LocalDestination($directory !== '' ? $directory : LocalDestination::defaultDirectory());
    }

    private function store(): BackupStore
    {
        return new BackupStore(new Connection(($this->connect)()));
    }

    private static function connect(): \mysqli
    {
        global $dbhost, $dbuser, $dbpass, $dbname;
        try {
            $db = @new \mysqli((string) $dbhost, (string) $dbuser, (string) $dbpass, (string) $dbname);
        } catch (\mysqli_sql_exception $e) {
            throw new BackupFailed('The backup could not connect to the database'
                . ' [errno ' . $e->getCode() . '].', 0, $e);
        }
        if ($db->connect_errno !== 0) {
            throw new BackupFailed('The backup could not connect to the database [errno ' . $db->connect_errno . '].');
        }

        return $db;
    }
}
