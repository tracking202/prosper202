<?php

declare(strict_types=1);

namespace Prosper202\Cron;

use Prosper202\Lock\FileLock;
use Prosper202\Lock\FileLockFailed;

/**
 * One run at a time of a cron job's work: a FileLock on a file in
 * 202-cronjobs/, held until the run ends, however it ends. FILE is
 * 202-cronjobs/index.php's, for the whole run; ANALYTICS_DELIVERY_FILE is the
 * analytics delivery's, which index.php's hourly tier and
 * 202-cronjobs/sync-messaging.php both make
 * (MessagingService::deliverPendingExclusive()). It is released when this
 * object goes, so a run that takes an hour keeps the next ones out for the
 * hour; FileLock says what else holds.
 *
 * Every way the cron is run reaches index.php: a signed-in page's ping, a
 * scheduler's curl or `php` line, the Docker cron services, AutoCron. They
 * can be different users, which FileLock's file allows.
 */
final class CronLock
{
    public const FILE = 'cron-run.lock';

    public const ANALYTICS_DELIVERY_FILE = 'analytics-delivery.lock';

    /**
     * A page's analytics delivery (202-account/ajax/messaging/track.php,
     * MessagingService::syncExclusive()): one page at a time, and the cron's
     * delivery waits for it rather than sending the same rows beside it.
     */
    public const ANALYTICS_PAGE_FILE = 'analytics-page.lock';

    private function __construct(private readonly FileLock $lock)
    {
    }

    public function __destruct()
    {
        $this->lock->release();
    }

    /** @param self::FILE|self::ANALYTICS_DELIVERY_FILE|self::ANALYTICS_PAGE_FILE $file */
    public static function path(string $file = self::FILE): string
    {
        return dirname(__DIR__, 2) . '/202-cronjobs/' . $file;
    }

    /**
     * The lock, held while the object is, or null while another run holds it.
     *
     * @throws CronLockFailed when the file cannot be opened or locked: read
     *         as "another run holds it", every run would skip with nothing
     *         recorded.
     */
    public static function take(string $path): ?self
    {
        try {
            $lock = FileLock::take($path);
        } catch (FileLockFailed $e) {
            throw new CronLockFailed(match ($e->step) {
                FileLockFailed::MAKE => 'the cron job could not make its lock file ' . $path . ', so it ran nothing:'
                    . ' make ' . dirname($path) . ' writable by the user the web server runs as, or make the file'
                    . ' there, readable by every user that runs the cron job.',
                FileLockFailed::OPEN => 'the cron job could not open its lock file ' . $path . ', so it ran nothing:'
                    . ' make it readable by every user that runs the cron job (chmod 644).',
                default => 'the cron job could not lock ' . $path . ', so it ran nothing: the filesystem'
                    . ' it is on may not support locks (flock).',
            }, 0, $e);
        }

        return $lock === null ? null : new self($lock);
    }

    /**
     * The lock, waited for up to $seconds while another holder has it; null
     * when it is still held then. For a holder whose hold is short and
     * bounded (a page's delivery), never for another cron run.
     *
     * @throws CronLockFailed as take()
     */
    public static function takeWithin(string $path, float $seconds): ?self
    {
        $deadline = microtime(true) + max(0.0, $seconds);
        while (true) {
            $lock = self::take($path);
            if ($lock !== null || microtime(true) >= $deadline) {
                return $lock;
            }
            usleep(100000);
        }
    }

    /**
     * Whether a run holds the lock now, or null when that cannot be read. A
     * run starting in the instant it is read finds the lock held and skips,
     * which the next minute's run makes good.
     */
    public static function isHeld(string $path): ?bool
    {
        return FileLock::isHeld($path);
    }
}
