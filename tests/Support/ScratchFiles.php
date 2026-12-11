<?php

declare(strict_types=1);

namespace Tests\Support;

use LogicException;

/**
 * The one way a test deletes what a glob() matched.
 *
 * A teardown runs after a skipped setUp too, when the property naming its
 * directory still holds its '' default, and `glob('' . '/*')` is the
 * filesystem root: run as root, three V3 teardowns emptied it. Here '' is
 * a directory never made, and nothing is deleted; any other directory must
 * be absolute and strictly inside the system temp directory, or nothing is
 * deleted and the call throws.
 * ScratchFilesOnlyDeleteInsideTheTempDirTest holds tests/ to it.
 */
final class ScratchFiles
{
    /**
     * Deletes the entries of $dir that $pattern matches (empty directories
     * with rmdir), then $dir itself. A $dir that is '' or does not exist is a
     * no-op.
     */
    public static function removeDirectory(string $dir, string $pattern = '*', int $globFlags = 0): void
    {
        $real = self::removeMatching($dir, $pattern, $globFlags);
        if ($real !== null) {
            @rmdir($real);
        }
    }

    /**
     * Deletes the entries of $dir that $pattern matches and keeps $dir.
     * Answers the directory's real path, or null when it does not exist.
     */
    public static function removeMatching(string $dir, string $pattern = '*', int $globFlags = 0): ?string
    {
        $real = self::inside($dir);
        if ($real === null) {
            return null;
        }
        if ($pattern === '' || $pattern[0] === '/' || str_contains($pattern, '..')) {
            throw new LogicException(sprintf('Refusing to delete %s/%s: the pattern must name entries of the directory.', $dir, $pattern));
        }
        foreach (glob($real . '/' . $pattern, $globFlags) ?: [] as $entry) {
            if (is_dir($entry) && !is_link($entry)) {
                @rmdir($entry);
            } else {
                @unlink($entry);
            }
        }

        return $real;
    }

    /**
     * The real path of $dir when it is strictly inside the temp directory,
     * null when it is '' or does not exist; throws otherwise.
     */
    public static function inside(string $dir): ?string
    {
        if ($dir === '') {
            return null;
        }
        if ($dir[0] !== '/') {
            throw new LogicException(sprintf('Refusing to delete under "%s": a scratch directory is an absolute path.', $dir));
        }
        if (!file_exists($dir) && !is_link($dir)) {
            return null;
        }
        $temp = realpath(sys_get_temp_dir());
        $real = realpath($dir);
        if ($temp === false || $temp === '/' || $real === false || !str_starts_with($real, $temp . '/')) {
            throw new LogicException(sprintf(
                'Refusing to delete under %s: it is not inside the temp directory %s.',
                $real === false ? $dir : $real,
                $temp === false ? sys_get_temp_dir() : $temp
            ));
        }

        return $real;
    }
}
