<?php

declare(strict_types=1);

namespace Prosper202\Update;

/**
 * The files a release was made of, with their SHA-256, as `sha256sum -c` reads
 * them. build/scripts/release-tree.php writes it when the release is packaged;
 * a checkout has none.
 */
final class ReleaseFileList
{
    public const string PATH = '202-config/release-files.sha256';

    /** Shipped, but not what runs, or replaced by the install itself (the GeoIP database): no change to the core. */
    private const array NOT_CORE = [
        '.claude/', '202-config/geo/', 'docs/', 'documentation/', 'go-cli/', 'schemas/', 'sdk/', 'tests/',
    ];

    /**
     * Files of the core that are not as they were released, or not there; null
     * when this install does not say what was released.
     *
     * @return list<string>|null
     */
    public static function changed(string $root): ?array
    {
        $list = @file_get_contents($root . '/' . self::PATH);
        if ($list === false || $list === '') {
            return null;
        }
        $changed = [];
        foreach (explode("\n", rtrim($list, "\n")) as $line) {
            if (preg_match('/\A([0-9a-f]{64})  (.+)\z/', $line, $m) !== 1) {
                return null;
            }
            if (self::isCore($m[2]) && @hash_file('sha256', $root . '/' . $m[2]) !== $m[1]) {
                $changed[] = $m[2];
            }
        }

        return $changed;
    }

    /**
     * A few of them by name, for a sentence.
     *
     * @param list<string> $files
     */
    public static function named(array $files): string
    {
        $more = count($files) - 5;

        return implode(', ', array_slice($files, 0, 5)) . ($more > 0 ? " and {$more} more" : '');
    }

    /** @param list<string> $files every file under $root, without it */
    public static function of(string $root, array $files): string
    {
        sort($files, SORT_STRING);
        $list = '';
        foreach ($files as $file) {
            $hash = $file === self::PATH ? null : hash_file('sha256', $root . '/' . $file);
            if ($hash === false || str_contains($file, "\n")) {
                throw new \RuntimeException("cannot list {$file}");
            }
            $list .= $hash === null ? '' : "{$hash}  {$file}\n";
        }

        return $list;
    }

    private static function isCore(string $file): bool
    {
        foreach (self::NOT_CORE as $directory) {
            if (str_starts_with($file, $directory)) {
                return false;
            }
        }

        // The web server's settings are the host's to change, as are robots.txt, the icons and the notes beside them.
        return !str_ends_with($file, '.htaccess')
            && (str_contains($file, '/') || preg_match('/\.(md|txt|ico|gif)\z/', $file) !== 1);
    }
}
