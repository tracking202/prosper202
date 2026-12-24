<?php

declare(strict_types=1);

namespace Prosper202\Backup;

/**
 * The backup the 1-click upgrade makes before it changes anything. The
 * upgrade goes on only when it was made, or when the person upgrading said to
 * go on without one.
 */
final class UpgradeBackup
{
    public const WITHOUT = 'upgrade_without_backup';

    /** @param BackupResult|null $made null when there is no backup */
    private function __construct(
        public readonly bool $goOn,
        public readonly ?BackupResult $made,
        public readonly string $log,
    ) {
    }

    /**
     * @param \mysqli $db the upgrade's own connection, which waits while the backup is made
     * @param bool $without whether the person upgrading chose to go on without a backup
     */
    public static function take(\mysqli $db, bool $without, ?BackupRunner $runner = null): self
    {
        if ($without) {
            return new self(true, null, "No backup was made: you chose to upgrade without one.\n");
        }
        try {
            // A shared host can close a connection that is idle for a minute, and the upgrade still needs this one.
            $held = $db->query('SET SESSION wait_timeout = 28800');
            if ($held === false) {
                throw new BackupFailed('The upgrade could not keep its database connection open for the backup.');
            }
            $made = ($runner ?? BackupRunner::forInstall())->run(BackupStore::UPGRADE);
        } catch (\Throwable $e) {
            if (!$e instanceof BackupFailed) {
                error_log('Backups: the backup before the upgrade failed: ' . $e->getMessage());
            }

            return new self(false, null, 'The backup before the upgrade failed, so nothing was changed. '
                . ($e instanceof BackupFailed ? $e->getMessage() : 'The server log says why.') . "\n");
        }

        return new self(true, $made, $made->line() . "\nIt opens only with the backup key: keep a copy of that key away"
            . " from this server (Account > Settings > Backups).\n");
    }
}
