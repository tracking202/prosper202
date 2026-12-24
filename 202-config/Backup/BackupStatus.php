<?php

declare(strict_types=1);

namespace Prosper202\Backup;

/** How the backups are doing, for Settings, Home and the command line. */
final class BackupStatus
{
    /** A day's backup, a few failed tries and the time one takes. */
    private const OVERDUE_SECONDS = 129600;

    /**
     * What is wrong with the backups, or null. A failure stands until a later backup succeeds.
     *
     * @param array<string, mixed>|null $last the newest run
     */
    public static function problem(
        BackupSettings $settings,
        ?array $last,
        ?int $lastOk,
        bool $running,
        int $now
    ): ?string {
        $when = static fn (int $at): string => gmdate('M j, Y H:i', $at) . ' UTC';
        if ($last !== null && $last['status'] === BackupStore::FAILED) {
            return 'The last database backup (' . $when((int) $last['started_at']) . ') failed: ' . $last['error'];
        }
        if ($last !== null && $last['status'] === BackupStore::RUNNING && !$running) {
            return 'The database backup that began ' . $when((int) $last['started_at']) . ' was stopped before it'
                . ' finished.';
        }
        $since = max($settings->enabledAt ?? 0, $lastOk ?? 0);
        if ($settings->enabled && !$running && $since < $now - self::OVERDUE_SECONDS) {
            return 'The daily database backup has not run since ' . ($lastOk === null
                    ? 'it was switched on' : $when($lastOk))
                . '. Check that the cron job runs.';
        }

        return null;
    }

    /** The problem as stored now. */
    public static function read(BackupStore $store, int $now): ?string
    {
        return self::problem(
            $store->settings(),
            $store->runs(1)[0] ?? null,
            $store->lastStarted(null, BackupStore::OK),
            $store->isRunning(),
            $now
        );
    }
}
