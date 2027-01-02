<?php

declare(strict_types=1);

namespace Prosper202\Database\Migration;

use Prosper202\Database\Connection;
use Prosper202\Database\Exceptions\QueryException;
use Prosper202\Database\Schema\TableRegistry;

/**
 * What a database holds, read once and only read: its tables, the version and
 * the finished repairs it records. It can be saved and planned from elsewhere.
 */
final readonly class LiveSchema
{
    /**
     * @param ?string $version what 202_version stores; null with no such table, '' with no row in it
     * @param array<string> $repairs 202_schema_repairs, name => revision
     * @param array<string, Table> $tables by name
     * @param list<string> $attached views, triggers and foreign keys, each in words
     */
    public function __construct(
        public string $server,
        public ?string $version,
        public array $repairs,
        public array $tables,
        public array $attached = [],
    ) {
    }

    /**
     * @throws UnreadableSchema when any part of it could not be read
     */
    public static function read(\mysqli $db): self
    {
        $mariadb = stripos($db->server_info, 'mariadb') !== false;
        $columns = $indexes = $tables = $attached = [];
        foreach (
            self::rows($db, 'the columns', 'SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT,
                EXTRA, COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
                ORDER BY TABLE_NAME, ORDINAL_POSITION') as $row
        ) {
            $columns[$row['TABLE_NAME']][strtolower((string) $row['COLUMN_NAME'])] = Column::reported($row, $mariadb);
        }
        $parts = [];
        foreach (
            self::rows($db, 'the keys', 'SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, COLUMN_NAME, SUB_PART, INDEX_TYPE
                FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()
                ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX') as $row
        ) {
            $parts[$row['TABLE_NAME']][$row['INDEX_NAME']][] = $row;
        }
        foreach ($parts as $table => $keys) {
            foreach ($keys as $name => $of) {
                $indexes[$table][strtolower((string) $name)] = new Index(
                    (string) $name,
                    (int) $of[0]['NON_UNIQUE'] === 0,
                    array_map(static fn (array $p): string => ($p['COLUMN_NAME'] ?? 'an expression')
                        . ($p['SUB_PART'] === null ? '' : '(' . $p['SUB_PART'] . ')'), $of),
                    in_array(
                        $of[0]['INDEX_TYPE'],
                        ['FULLTEXT', 'SPATIAL'],
                        true
                    ) ? (string) $of[0]['INDEX_TYPE'] : 'BTREE'
                );
            }
        }
        foreach (
            self::rows($db, 'the tables', "SELECT TABLE_NAME, TABLE_TYPE, ENGINE, TABLE_COLLATION, TABLE_ROWS,
                DATA_LENGTH + INDEX_LENGTH AS bytes, CREATE_OPTIONS FROM information_schema.TABLES
                WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME") as $row
        ) {
            $name = (string) $row['TABLE_NAME'];
            if ($row['TABLE_TYPE'] !== 'BASE TABLE') {
                $attached[] = strtolower((string) $row['TABLE_TYPE']) . ' ' . $name;
                continue;
            }
            // A table whose engine will not open it has no engine, no columns, or neither.
            if ($row['ENGINE'] === null || ($columns[$name] ?? []) === []) {
                throw new UnreadableSchema('the table ' . $name . ' could not be read: the server names no '
                    . ($row['ENGINE'] === null ? 'engine' : 'column') . ' for it');
            }
            $tables[$name] = new Table(
                $name,
                strtolower($row['ENGINE']),
                strtolower((string) $row['TABLE_COLLATION']),
                $columns[$name],
                $indexes[$name] ?? [],
                (int) $row['TABLE_ROWS'],
                (int) $row['bytes'],
                str_contains(strtolower((string) $row['CREATE_OPTIONS']), 'partitioned')
            );
        }
        foreach (
            self::rows($db, 'the triggers', 'SELECT TRIGGER_NAME, EVENT_OBJECT_TABLE FROM information_schema.TRIGGERS
                WHERE TRIGGER_SCHEMA = DATABASE() ORDER BY TRIGGER_NAME') as $row
        ) {
            $attached[] = 'trigger ' . $row['TRIGGER_NAME'] . ' on ' . $row['EVENT_OBJECT_TABLE'];
        }
        foreach (
            self::rows($db, 'the foreign keys', 'SELECT CONSTRAINT_NAME, TABLE_NAME, REFERENCED_TABLE_NAME
                FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE()
                ORDER BY CONSTRAINT_NAME') as $row
        ) {
            $attached[] = 'foreign key ' . $row['CONSTRAINT_NAME'] . ' on ' . $row['TABLE_NAME'] . ' to '
                . $row['REFERENCED_TABLE_NAME'];
        }

        return new self(
            $db->server_info,
            self::storedVersion($db, $tables),
            self::storedRepairs($db, $tables),
            $tables,
            $attached
        );
    }

    /** @param array<string, Table> $tables */
    private static function storedVersion(\mysqli $db, array $tables): ?string
    {
        if (!isset($tables[TableRegistry::VERSION])) {
            return null;
        }
        $rows = self::rows($db, 'the stored version', 'SELECT version FROM `' . TableRegistry::VERSION . '`');
        if (count($rows) > 1) {
            throw new UnreadableSchema(TableRegistry::VERSION . ' holds ' . count($rows) . ' versions, not one');
        }

        return (string) ($rows[0]['version'] ?? '');
    }

    /**
     * @param array<string, Table> $tables
     * @return array<string> name => revision; PHP keeps a name of digits as a number
     */
    private static function storedRepairs(\mysqli $db, array $tables): array
    {
        if (!isset($tables[TableRegistry::SCHEMA_REPAIRS])) {
            return [];
        }
        $rows = self::rows(
            $db,
            'the finished repairs',
            'SELECT `repair`, `revision` FROM `' . TableRegistry::SCHEMA_REPAIRS . '` ORDER BY `repair`'
        );

        return array_map('strval', array_column($rows, 'revision', 'repair'));
    }

    /**
     * @return list<array<string, string|null>>
     * @throws UnreadableSchema
     */
    private static function rows(\mysqli $db, string $what, string $sql): array
    {
        try {
            $conn = new Connection($db);

            return array_map(
                static fn (array $row): array => array_map(
                    static fn (mixed $value): ?string => is_scalar($value) ? (string) $value : null,
                    $row
                ),
                $conn->fetchAll($conn->prepareWrite($sql))
            );
        } catch (\mysqli_sql_exception | QueryException $e) {
            throw new UnreadableSchema($what . ' could not be read: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * What a plan was made for. The rows, the sizes and the weekly partitions
     * move while an install runs and change no plan, so they are left out.
     */
    public function fingerprint(): string
    {
        $tables = [];
        foreach ($this->tables as $name => $table) {
            $data = $table->toArray();
            unset($data['rows'], $data['bytes'], $data['partitioned']);
            $tables[$name] = $data;
        }

        return hash('sha256', json_encode(
            [$this->server, $this->version, $this->repairs, $tables, $this->attached],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        ));
    }

    /** @return array<mixed> */
    public function toArray(): array
    {
        return [
            'tables' => array_map(static fn (Table $t): array => $t->toArray(), $this->tables),
        ] + get_object_vars($this);
    }

    /**
     * @param array<mixed> $data
     * @throws UnreadableSchema when it is not one toArray() made
     */
    public static function fromArray(array $data): self
    {
        try {
            $saved = new Saved($data);

            return new self(
                $saved->string('server'),
                $saved->stringOrNull('version'),
                $saved->map('repairs', static fn (Saved $of, string $repair): string => $of->string($repair)),
                $saved->map('tables', static fn (Saved $of, string $name): Table => Table::fromSaved($of->part($name))),
                $saved->strings('attached')
            );
        } catch (\UnexpectedValueException $e) {
            throw new UnreadableSchema('the saved schema could not be read: ' . $e->getMessage(), 0, $e);
        }
    }
}
