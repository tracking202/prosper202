<?php

declare(strict_types=1);

namespace Prosper202\Backup;

final class BackupResult
{
    /** @param list<string> $notes what the operator should know about a backup that was made */
    public function __construct(
        public readonly int $runId,
        public readonly string $location,
        public readonly int $bytes,
        public readonly int $tables,
        public readonly int $rows,
        public readonly string $keyId,
        public readonly array $notes,
    ) {
    }

    public static function size(int $bytes): string
    {
        return $bytes < 1048576 ? number_format($bytes / 1024, 1) . ' KB' : number_format($bytes / 1048576, 1) . ' MB';
    }

    public function line(): string
    {
        return 'Backed up ' . number_format($this->tables) . ' tables (' . number_format($this->rows) . ' rows, '
            . self::size($this->bytes) . ' encrypted) to ' . $this->location . ' with the key '
            . $this->keyId . '.' . ($this->notes === [] ? '' : ' ' . implode(' ', $this->notes));
    }
}
