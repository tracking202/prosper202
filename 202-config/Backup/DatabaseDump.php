<?php

declare(strict_types=1);

namespace Prosper202\Backup;

use Prosper202\Database\Connection;

/**
 * A database written out as SQL, one snapshot of every table: what
 * `mysqldump --single-transaction` does, without needing that program or a
 * shell. DatabaseRestore reads it back, and so does the mysql client.
 *
 * Statements end in ";\n", which occurs nowhere else in the text: a string's
 * newlines are escaped. The last line is a comment with every table's row
 * count, so that a restore can count what it wrote.
 */
final class DatabaseDump
{
    public const TRAILER = '-- p202-tables: ';

    private const BATCH_BYTES = 524288;
    private const HEX_TYPES = [
        'binary', 'varbinary', 'tinyblob', 'blob', 'mediumblob', 'longblob', 'geometry', 'point', 'linestring',
        'polygon', 'multipoint', 'multilinestring', 'multipolygon', 'geomcollection', 'geometrycollection', 'vector',
    ];
    private const NUMBER_TYPES = [
        'tinyint', 'smallint', 'mediumint', 'int', 'bigint', 'decimal', 'float', 'double', 'year', 'bit',
    ];

    /** @param \mysqli $db a connection of the dump's own: its session settings are changed */
    public function __construct(private readonly \mysqli $db, private readonly string $version)
    {
    }

    /**
     * @param \Closure(string): void $write
     * @param \Closure(): void $onSnapshot called once the snapshot is taken: what it writes is not in the dump
     * @return array{tables: array<string, int>, left_out: list<string>} rows by table, and what the dump does not hold
     */
    public function run(\Closure $write, \Closure $onSnapshot): array
    {
        $this->prepareSession();

        return (new Connection($this->db))->readSnapshot(function (callable $step) use ($write, $onSnapshot): array {
            $onSnapshot();
            $write('-- Prosper202 ' . $this->version . ' database backup, ' . gmdate('Y-m-d H:i:s') . " UTC\n"
                . '-- From ' . preg_replace('/[^\x20-\x7e]/', '?', $this->db->server_info) . "\n");
            foreach (self::sessionSettings() as $statement) {
                $write($statement . ";\n");
            }
            $rows = [];
            $tables = $this->rows("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()"
                . " AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME");
            foreach ($tables as [$table]) {
                $step(function () use ($write, &$rows, $table): void {
                    $rows[(string) $table] = $this->table((string) $table, $write);
                });
            }
            if ($rows === []) {
                throw new BackupFailed('The database has no tables, so there is nothing to back up.');
            }
            $write(self::TRAILER . json_encode($rows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n");

            return ['tables' => $rows, 'left_out' => $this->leftOut()];
        });
    }

    /**
     * What both the dump and a restore run under: the text means the same
     * whatever either server's own settings are.
     *
     * @return list<string>
     */
    public static function sessionSettings(): array
    {
        return [
            'SET NAMES utf8mb4',
            "SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO'",
            "SET SESSION time_zone = '+00:00'",
            'SET SESSION foreign_key_checks = 0',
            'SET SESSION unique_checks = 0',
        ];
    }

    private function prepareSession(): void
    {
        if (!$this->db->set_charset('utf8mb4')) {
            throw $this->failed('The backup could not set its character set');
        }
        $statements = self::sessionSettings();
        // The reader may wait on an upload for minutes, and one table's read on a big install takes longer.
        $statements[] = 'SET SESSION net_write_timeout = 3600, SESSION wait_timeout = 28800';
        $statements[] = stripos($this->db->server_info, 'mariadb') !== false
            ? 'SET SESSION max_statement_time = 0' : 'SET SESSION max_execution_time = 0';
        foreach ($statements as $statement) {
            if ($this->query($statement) !== true) {
                throw new BackupFailed('The backup could not prepare its connection.');
            }
        }
    }

    /** @param \Closure(string): void $write */
    private function table(string $table, \Closure $write): int
    {
        $name = self::quoted($table);
        $create = $this->rows('SHOW CREATE TABLE ' . $name)[0][1] ?? null;
        if (!is_string($create)) {
            throw new BackupFailed('The definition of ' . $table . ' could not be read.');
        }
        $write("\n" . $create . ";\n");

        $columns = $hex = $numbers = $select = [];
        $described = $this->rows("SELECT COLUMN_NAME, LOWER(DATA_TYPE), UPPER(EXTRA) FROM information_schema.COLUMNS"
            . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" . $this->db->real_escape_string($table)
            . "' ORDER BY ORDINAL_POSITION");
        foreach ($described as [$column, $type, $extra]) {
            // A generated column's value is not given: the server works it out again.
            if (preg_match('/\b(VIRTUAL|STORED|PERSISTENT) GENERATED\b/', (string) $extra) === 1) {
                continue;
            }
            $quoted = self::quoted((string) $column);
            $hex[] = in_array($type, self::HEX_TYPES, true);
            $numbers[] = in_array($type, self::NUMBER_TYPES, true);
            $columns[] = $quoted;
            $select[] = match (true) {
                in_array($type, self::HEX_TYPES, true) => 'HEX(' . $quoted . ')',
                // A FLOAT is printed to six digits; as a DOUBLE it is printed whole.
                $type === 'float' => $quoted . ' + 0E0',
                $type === 'bit' => $quoted . ' + 0',
                default => $quoted,
            };
        }
        if ($columns === []) {
            throw new BackupFailed('The columns of ' . $table . ' could not be read.');
        }

        $insert = 'INSERT INTO ' . $name . ' (' . implode(', ', $columns) . ") VALUES\n";
        $result = $this->query('SELECT ' . implode(', ', $select) . ' FROM ' . $name, MYSQLI_USE_RESULT);
        if (!$result instanceof \mysqli_result) {
            throw $this->failed('The rows of ' . $table . ' could not be read');
        }
        $count = 0;
        $batch = '';
        try {
            while (is_array($row = $result->fetch_row())) {
                $values = [];
                foreach ($row as $i => $value) {
                    $values[] = match (true) {
                        $value === null => 'NULL',
                        $hex[$i] => "X'" . $value . "'",
                        $numbers[$i] => (string) $value,
                        default => "'" . $this->db->real_escape_string((string) $value) . "'",
                    };
                }
                $batch .= ($batch === '' ? $insert : ",\n") . '(' . implode(',', $values) . ')';
                $count++;
                if (strlen($batch) >= self::BATCH_BYTES) {
                    $write($batch . ";\n");
                    $batch = '';
                }
            }
            // The rows ending and the read failing part-way look the same but for this.
            if ($this->db->errno !== 0) {
                throw $this->failed('The rows of ' . $table . ' could not all be read');
            }
        } catch (\mysqli_sql_exception $e) {
            throw new BackupFailed('The rows of ' . $table . ' could not all be read [errno '
                . $e->getCode() . '].', 0, $e);
        } finally {
            $result->free();
        }
        if ($batch !== '') {
            $write($batch . ";\n");
        }

        return $count;
    }

    /** @return list<string> the views, sequences, triggers and routines the dump leaves out: Prosper202 has none */
    private function leftOut(): array
    {
        $found = $this->rows("SELECT CONCAT(LOWER(TABLE_TYPE), ' ', TABLE_NAME) FROM information_schema.TABLES"
            . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE <> 'BASE TABLE'"
            . " UNION ALL SELECT CONCAT('trigger ', TRIGGER_NAME) FROM information_schema.TRIGGERS WHERE"
            . " TRIGGER_SCHEMA = DATABASE()"
            . " UNION ALL SELECT CONCAT(LOWER(ROUTINE_TYPE), ' ', ROUTINE_NAME) FROM information_schema.ROUTINES"
            . ' WHERE ROUTINE_SCHEMA = DATABASE()');

        return array_map(static fn (array $row): string => (string) $row[0], $found);
    }

    /** @return list<list<mixed>> */
    private function rows(string $sql): array
    {
        $result = $this->query($sql);
        if (!$result instanceof \mysqli_result) {
            throw $this->failed('The database\'s tables could not be read');
        }
        $rows = $result->fetch_all(MYSQLI_NUM);
        $result->free();

        return array_values($rows);
    }

    private function query(string $sql, int $mode = MYSQLI_STORE_RESULT): \mysqli_result|bool
    {
        try {
            $result = $this->db->query($sql, $mode);
        } catch (\mysqli_sql_exception $e) {
            throw new BackupFailed('The backup could not read the database [errno ' . $e->getCode() . '].', 0, $e);
        }
        if ($result === false) {
            throw $this->failed('The backup could not read the database');
        }

        return $result;
    }

    private function failed(string $what): BackupFailed
    {
        return new BackupFailed($what . ' [errno ' . $this->db->errno . '].');
    }

    private static function quoted(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }
}
