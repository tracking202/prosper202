<?php

declare(strict_types=1);

namespace Prosper202\Install;

/**
 * Proof that the crontab line this install added runs: the line carries a
 * random mark in its environment, 202-cronjobs/index.php writes the mark
 * down each time it starts under it, and the installer waits to read it. It
 * is written before there is an account, when the job itself does nothing.
 */
final class CronSighting
{
    public const string VARIABLE = 'P202_CRON_MARK';
    private const string FILE = '202-config/temp/cron-seen.json';

    public static function isMark(mixed $mark): bool
    {
        return is_string($mark) && preg_match('/\A[0-9a-f]{32}\z/', $mark) === 1;
    }

    /** Called by the cron job. A failure is logged: the job goes on. */
    public static function record(string $root, mixed $mark, int $now): void
    {
        if (!self::isMark($mark)) {
            return;
        }
        $path = rtrim($root, '/') . '/' . self::FILE;
        $temp = $path . '.' . getmypid();
        $content = json_encode(['mark' => $mark, 'at' => $now], JSON_THROW_ON_ERROR);
        $directory = dirname($path);
        if (
            (!is_dir($directory) && !@mkdir($directory, 0755))
            || @file_put_contents($temp, $content) !== strlen($content)
            || !@rename($temp, $path)
        ) {
            @unlink($temp);
            error_log('Prosper202: the cron job ran, but could not write ' . self::FILE . ' to say so');
        }
    }

    /** When the line with $mark last ran, or null when it has not been seen to. */
    public static function lastRun(string $root, string $mark): ?int
    {
        $path = rtrim($root, '/') . '/' . self::FILE;
        $source = is_file($path) ? @file_get_contents($path) : false;
        $seen = is_string($source) ? json_decode($source, true) : null;
        if (!is_array($seen) || ($seen['mark'] ?? null) !== $mark || !is_int($seen['at'] ?? null)) {
            return null;
        }

        return $seen['at'];
    }
}
