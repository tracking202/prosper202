<?php

declare(strict_types=1);

namespace Prosper202\Backup;

/** A backup's file name: when it was made, and 128 random bits, so an address cannot be guessed from the time. */
final class BackupName
{
    private const PATTERN = '/^prosper202-[0-9]{8}T[0-9]{6}Z-[0-9a-f]{32}\.p202backup$/D';

    public static function make(int $now): string
    {
        return 'prosper202-' . gmdate('Ymd\THis\Z', $now) . '-' . bin2hex(random_bytes(16)) . '.p202backup';
    }

    public static function is(string $name): bool
    {
        return preg_match(self::PATTERN, $name) === 1;
    }
}
