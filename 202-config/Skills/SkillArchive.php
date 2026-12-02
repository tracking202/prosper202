<?php

declare(strict_types=1);

namespace Prosper202\Skills;

/**
 * A ZIP of text files, stored without compression, written by hand: the
 * ZipArchive extension is optional on an install (requirements.php), and a
 * few small files need nothing it adds. claude.ai takes one skill per ZIP,
 * with the skill's folder at the top.
 *
 * Every entry carries the same fixed time (1980-01-01), so the same skills
 * always make the same bytes.
 */
final class SkillArchive
{
    private const DOS_TIME = 0;
    private const DOS_DATE = (0 << 9) | (1 << 5) | 1;

    private function __construct()
    {
    }

    /**
     * @param array<string, string> $files path inside the ZIP => content
     */
    public static function zip(array $files): string
    {
        if ($files === []) {
            throw new \InvalidArgumentException('A ZIP needs at least one file.');
        }
        $out = '';
        $central = '';
        foreach ($files as $path => $content) {
            $path = (string) $path;
            if (
                $path === '' || str_starts_with($path, '/') || str_contains($path, '\\')
                || in_array('..', explode('/', $path), true) || strlen($path) > 0xFFFF
            ) {
                throw new \InvalidArgumentException("Not a path inside a ZIP: $path");
            }
            $size = strlen($content);
            if ($size > 0xFFFFFFFE || strlen($out) > 0xFFFFFFFE - $size) {
                throw new \InvalidArgumentException('Too large for a ZIP without its 64-bit extension.');
            }
            $crc = crc32($content);
            // Bit 11: the name is UTF-8.
            $common = pack('vvvvvVVVvv', 20, 0x0800, 0, self::DOS_TIME, self::DOS_DATE, $crc, $size, $size, strlen($path), 0);
            $offset = strlen($out);
            $out .= "PK\x03\x04" . $common . $path . $content;
            $central .= "PK\x01\x02" . pack('v', 20) . $common . pack('vvvVV', 0, 0, 0, 0, $offset) . $path;
        }
        $count = count($files);
        if ($count > 0xFFFF) {
            throw new \InvalidArgumentException('Too many files for a ZIP without its 64-bit extension.');
        }

        return $out . $central . "PK\x05\x06" . pack('vvvvVVv', 0, 0, $count, $count, strlen($central), strlen($out), 0);
    }
}
