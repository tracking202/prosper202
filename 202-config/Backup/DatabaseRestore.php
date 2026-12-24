<?php

declare(strict_types=1);

namespace Prosper202\Backup;

/**
 * Puts a backup into an empty database. The whole file is authenticated and
 * read through once before the first statement runs, a database with a table
 * in it is refused, and every table's rows are counted afterwards.
 */
final class DatabaseRestore
{
    private string $buffer = '';

    public function __construct(private readonly BackupKey $key)
    {
    }

    /**
     * Reads the whole backup and changes nothing.
     *
     * @return array<string, int> the rows of each table it holds
     */
    public function verify(string $path): array
    {
        $this->buffer = '';
        SealedReader::read($path, $this->key, function (string $text): void {
            $this->buffer .= $text;
            // Only the last line is wanted, and no statement ends without this.
            $end = strrpos($this->buffer, ";\n");
            if ($end !== false) {
                $this->buffer = substr($this->buffer, $end + 2);
            }
        });

        return $this->trailer($path);
    }

    /**
     * @param \mysqli $db a connection of the restore's own, on the database to fill
     * @return array<string, int> the rows of each table, as counted in the database
     */
    public function restore(string $path, \mysqli $db): array
    {
        $expected = $this->verify($path);
        $there = $this->run($db, "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()");
        $tables = $there instanceof \mysqli_result ? $there->fetch_row() : null;
        if (!is_array($tables)) {
            throw new BackupFailed('The database to restore into could not be read, so nothing was written.');
        }
        if ((int) $tables[0] !== 0) {
            throw new BackupFailed('The database to restore into has ' . (int) $tables[0] . ' tables or views. A'
                . ' backup is restored only into an empty database: make a new one, restore into it, and then point'
                . ' 202-config.php at it. Nothing was written.');
        }
        $this->buffer = '';
        if (!$db->set_charset('utf8mb4')) {
            throw new BackupFailed('The restore could not set its character set, so nothing was written.');
        }
        SealedReader::read($path, $this->key, function (string $text) use ($db): void {
            $this->buffer .= $text;
            $from = 0;
            while (($end = strpos($this->buffer, ";\n", $from)) !== false) {
                $this->run($db, substr($this->buffer, $from, $end - $from));
                $from = $end + 2;
            }
            $this->buffer = substr($this->buffer, $from);
        });

        $counted = [];
        foreach ($expected as $table => $rows) {
            $result = $this->run($db, 'SELECT COUNT(*) FROM `' . str_replace('`', '``', $table) . '`');
            $row = $result instanceof \mysqli_result ? $result->fetch_row() : null;
            if (!is_array($row) || (int) $row[0] !== $rows) {
                throw new BackupFailed('The restore is not complete: ' . $table . ' has ' . (int) ($row[0] ?? 0)
                    . ' rows and the backup has ' . $rows . '. Do not use this database.');
            }
            $counted[$table] = (int) $row[0];
        }

        return $counted;
    }

    /**
     * Writes the backup's SQL to a new file, for the mysql client. It is the
     * whole database in the clear; a file that could not be completed is removed.
     */
    public function decrypt(string $path, string $to): int
    {
        $this->verify($path);
        $mask = umask(0077);
        $file = @fopen($to, 'xb');
        umask($mask);
        if ($file === false) {
            throw new BackupFailed($to . ' could not be made; it must be a new file in a directory you can write to.');
        }
        $bytes = 0;
        $done = false;
        try {
            SealedReader::read($path, $this->key, static function (string $text) use ($file, $to, &$bytes): void {
                if (fwrite($file, $text) !== strlen($text)) {
                    throw new BackupFailed($to . ' could not be written (is the disk full?).');
                }
                $bytes += strlen($text);
            });
            if (!fflush($file)) {
                throw new BackupFailed($to . ' could not be written (is the disk full?).');
            }
            $done = true;
        } finally {
            fclose($file);
            if (!$done && !unlink($to)) {
                error_log('Backups: ' . $to . ' holds part of the database in the clear and could not be removed.');
            }
        }

        return $bytes;
    }

    private function run(\mysqli $db, string $sql): \mysqli_result|bool
    {
        // The errno alone: MySQL's own words can quote a row's values.
        $what = 'The restore stopped: the database refused a statement';
        try {
            $result = $db->query($sql);
        } catch (\mysqli_sql_exception $e) {
            throw new BackupFailed($what . ' [errno ' . $e->getCode() . ']. ' . self::LEFT, 0, $e);
        }
        if ($result === false) {
            throw new BackupFailed($what . ' [errno ' . $db->errno . ']. ' . self::LEFT);
        }

        return $result;
    }

    private const LEFT = 'If any tables were written, drop that database and start again with an empty one.';

    /** @return array<string, int> */
    private function trailer(string $path): array
    {
        $line = $this->buffer;
        $this->buffer = '';
        $rows = str_starts_with($line, DatabaseDump::TRAILER)
            ? json_decode(substr($line, strlen(DatabaseDump::TRAILER)), true) : null;
        if (!is_array($rows) || $rows === [] || array_filter($rows, 'is_int') !== $rows) {
            throw new BackupFailed('The backup ' . $path . ' does not end as a whole backup does.');
        }

        return $rows;
    }
}
