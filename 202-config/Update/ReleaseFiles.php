<?php

declare(strict_types=1);

namespace Prosper202\Update;

use Prosper202\Lock\FileLock;
use Prosper202\Lock\FileLockFailed;

/**
 * Puts a downloaded, checked release's files in place, for every updater.
 *
 * Nothing is replaced until the whole release is unpacked beside its zip and
 * each of its files has a place PHP may write to, so a file it may not write,
 * or a full disk, leaves the install as it was. Each write is then read back,
 * and the first that fails stops the upgrade: the caller goes on to the
 * database step only when `installed` is true.
 *
 * One upgrade of an install at a time (claim()): the zip and the unpacked files
 * have one place per install, so a second run took the first one's away.
 */
final class ReleaseFiles
{
    /** Goes last: until it is replaced the install still names its old version, and is offered the upgrade again. */
    private const string LAST = '202-config/version.php';

    /** Files in the way that are named; the rest are counted. */
    private const int NAMED = 10;

    /**
     * The right to upgrade the install, taken before its download is saved
     * and held as long as the caller keeps `lock`: through the files and the
     * database step. A double click, or a page sent again after a proxy gave
     * up on it, finds the first run still going. `lock` is null, and
     * `problem` says why, when another run holds it or it cannot be taken.
     *
     * @return array{lock: ?FileLock, problem: ?string}
     */
    public static function claim(string $installDir): array
    {
        try {
            $lock = FileLock::take($installDir . '/202-config/temp/upgrade.lock');
        } catch (FileLockFailed $e) {
            return ['lock' => null, 'problem' => 'The upgrade could not make sure it is the only one running: '
                . $e->getMessage() . '. This run changed nothing. Check that PHP may write to 202-config/temp and that the disk has'
                . ' room, then run the upgrade again, or upgrade by hand with the download from '
                . OneClickReadiness::MANUAL_DOWNLOAD_URL . '.'];
        }

        return ['lock' => $lock, 'problem' => $lock !== null ? null
            : 'Another upgrade of this install is running (its page may have timed out; it carries on). This run changed'
                . ' nothing; reload in a few minutes.'];
    }

    /**
     * For a caller that holds claim()'s lock.
     *
     * @param (callable(string, string): bool)|null $write one file's contents
     *        written to a path, for a test; the default reads them back
     * @return array{installed: bool, changed: bool, problem: ?string, log: string}
     *         problem is null only when every file is in place; changed is false
     *         when the install is as it was
     */
    public static function install(string $zipFile, string $installDir, ?callable $write = null): array
    {
        $write ??= static fn (string $path, string $contents): bool =>
            @file_put_contents($path, $contents) === strlen($contents)
            && @file_get_contents($path) === $contents;
        $base = realpath($installDir);
        $zip = new \ZipArchive();
        if ($base === false || $zip->open($zipFile, \ZipArchive::RDONLY) !== true) {
            return self::untouched('The downloaded release could not be opened. Try again in a few minutes.');
        }
        $unpacked = $zipFile . '.files';
        self::remove($unpacked);
        try {
            return self::replace($zip, $base, $unpacked, $write);
        } finally {
            $zip->close();
            self::remove($unpacked);
        }
    }

    /**
     * @param callable(string, string): bool $write
     * @return array{installed: bool, changed: bool, problem: ?string, log: string}
     */
    private static function replace(\ZipArchive $zip, string $base, string $unpacked, callable $write): array
    {
        $files = [];
        $directories = [];
        $inTheWay = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entry = $zip->getNameIndex($i);
            if ($entry === false) {
                return self::untouched('The downloaded release could not be read. Try again in a few minutes.');
            }
            $obstacle = self::obstacle($base, $entry);
            if ($obstacle !== null) {
                $inTheWay[] = $entry . ': ' . $obstacle;
            }
            if (str_ends_with($entry, '/')) {
                $directories[] = $entry;
            } else {
                $files[$i] = $entry;
            }
        }
        if ($inTheWay !== []) {
            $more = count($inTheWay) - self::NAMED;

            return self::untouched(
                "The release's files cannot all be put in place. " . implode('; ', array_slice($inTheWay, 0, self::NAMED))
                . ($more > 0 ? "; and $more more" : '') . '. Ask your host to let the web server\'s user write to the'
                . " install's files and directories, then run the upgrade again, or upgrade by hand."
            );
        }

        if (!@mkdir($unpacked, 0755)) {
            return self::untouched('The release could not be unpacked in 202-config/temp. Check that PHP may write'
                . ' there and the free disk space (or your hosting account\'s quota), then run the upgrade again.');
        }
        foreach ($files as $i => $entry) {
            $contents = $zip->getFromIndex($i);
            $size = $zip->statIndex($i)['size'] ?? null;
            if ($contents === false || strlen($contents) !== $size || !$write("$unpacked/$i", $contents)) {
                return self::untouched("$entry could not be unpacked in 202-config/temp. Check the free disk space (or"
                    . " your hosting account's quota), then run the upgrade again.");
            }
        }

        $log = '';
        foreach ($directories as $entry) {
            $existed = is_dir($base . '/' . $entry);
            if (resolve_update_target_path($base, $entry, true) === false) {
                return self::stopped($log, $entry, 0, count($files));
            }
            $log .= 'Directory: /' . $entry . '......' . ($existed ? 'updated' : 'created') . "\n";
        }
        $last = array_search(self::LAST, $files, true);
        if ($last !== false) {
            unset($files[$last]);
            $files[$last] = self::LAST;
        }
        $done = 0;
        foreach ($files as $i => $entry) {
            $target = resolve_update_write_path($base, $entry);
            $existed = $target !== false && file_exists($target);
            $contents = @file_get_contents("$unpacked/$i");
            if ($target === false || $contents === false || !$write($target, $contents)) {
                return self::stopped($log, $entry, $done, count($files));
            }
            // Its room goes to the files still to come.
            @unlink("$unpacked/$i");
            $log .= 'File: ' . $entry . '......' . ($existed ? 'updated' : 'created') . "\n";
            $done++;
        }

        return ['installed' => true, 'changed' => true, 'problem' => null, 'log' => $log];
    }

    /** Why $entry cannot be put in place, or null when it can. Changes nothing. */
    private static function obstacle(string $base, string $entry): ?string
    {
        $isDirectory = str_ends_with($entry, '/');
        $target = $isDirectory
            ? resolve_update_target_path($base, $entry, true, false)
            : resolve_update_write_path($base, $entry, false);
        if ($target === false) {
            return 'it is a symbolic link or leads out of the install directory';
        }
        if (file_exists($target)) {
            return match (true) {
                $isDirectory !== is_dir($target) => $isDirectory
                    ? 'a file is where the release has a directory'
                    : 'a directory is where the release has a file',
                $isDirectory || is_writable($target) => null,
                default => 'PHP may not write to it',
            };
        }
        $parent = dirname($target);
        while (!file_exists($parent)) {
            $parent = dirname($parent);
        }

        return match (true) {
            !is_dir($parent) => 'a file is where the release has a directory',
            is_writable($parent) => null,
            default => 'PHP may not add files to its directory',
        };
    }

    /** @return array{installed: false, changed: false, problem: string, log: string} */
    private static function untouched(string $why): array
    {
        $problem = $why . ' Nothing on this install was changed.';

        return ['installed' => false, 'changed' => false, 'problem' => $problem, 'log' => $problem . "\nOperation aborted.\n"];
    }

    /** @return array{installed: false, changed: true, problem: string, log: string} */
    private static function stopped(string $log, string $entry, int $done, int $all): array
    {
        $problem = "$entry could not be written and may be damaged, so the upgrade stopped there. $done of $all files were replaced before"
            . ' it, and the database was not changed. Check the free disk space and that PHP may write to the install\'s'
            . ' files, then run the upgrade again: it replaces every file. If Prosper202 does not open, replace the files'
            . ' by hand with the download from ' . OneClickReadiness::MANUAL_DOWNLOAD_URL . '.';

        return ['installed' => false, 'changed' => true, 'problem' => $problem, 'log' => $log . $problem . "\nOperation aborted.\n"];
    }

    /** The unpacked files, all in the one directory. */
    private static function remove(string $directory): void
    {
        foreach (glob($directory . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($directory);
    }
}
