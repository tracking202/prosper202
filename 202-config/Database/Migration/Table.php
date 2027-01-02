<?php

declare(strict_types=1);

namespace Prosper202\Database\Migration;

use Prosper202\Database\Schema\SchemaDefinition;
use Prosper202\Database\SchemaReconciler;

/** One table, from a definition or from a server, in one form. */
final readonly class Table
{
    /**
     * @param array<string, Column> $columns in order, by lower-case name
     * @param array<string, Index> $indexes by lower-case name
     * @param int $rows the server's estimate, 0 for a definition
     */
    public function __construct(
        public string $name,
        public string $engine,
        public string $collation,
        public array $columns,
        public array $indexes,
        public int $rows = 0,
        public int $bytes = 0,
        public bool $partitioned = false,
    ) {
    }

    /** @throws UnreadableDefinition */
    public static function declared(SchemaDefinition $definition): self
    {
        $sql = $definition->createStatement;
        if (preg_match('/\)\s*ENGINE\s*=\s*(\w+)(.*)\z/is', $sql, $options) !== 1) {
            throw new UnreadableDefinition('could not read the options of ' . $definition->tableName);
        }
        $collation = preg_match('/\bCOLLATE\s*=\s*(\w+)/i', $options[2], $m) === 1 ? strtolower($m[1])
            : (preg_match('/\bCHARSET\s*=\s*(\w+)/i', $options[2], $m) === 1 ? strtolower($m[1]) . '_*'
                : throw new UnreadableDefinition('no character set in the options of ' . $definition->tableName));
        $columns = $indexes = [];
        foreach (SchemaReconciler::items($definition) as $item) {
            if ($item[0] === '`') {
                $column = Column::declared($item, $collation);
                $columns[strtolower($column->name)] = $column;
            } elseif (preg_match('/\ACONSTRAINT\s+`[^`]+`\s+FOREIGN\s+KEY\b/i', $item) !== 1) {
                $index = self::declaredIndex($item, $columns, $indexes, $definition->tableName);
                $indexes[strtolower($index->name)] = $index;
                if ($index->name === 'PRIMARY') {
                    foreach ($index->columns as $part) {
                        $part = strtolower((string) preg_replace('/\(\d+\)\z/', '', $part));
                        $columns[$part] = self::notNull($columns[$part]);
                    }
                }
            }
        }

        return new self($definition->tableName, strtolower($options[1]), $collation, $columns, $indexes);
    }

    /**
     * As the server makes it: a prefix as long as its column is the whole
     * column, and a key without a name takes its first column's, numbered
     * from 2 where that is taken.
     *
     * @param array<string, Column> $of
     * @param array<string, Index> $before
     * @throws UnreadableDefinition
     */
    private static function declaredIndex(string $item, array $of, array $before, string $table): Index
    {
        $pattern = '/\A(?:(PRIMARY)\s+KEY|(?:(UNIQUE|FULLTEXT|SPATIAL)\s+)?(?:KEY|INDEX)(?:\s+`([^`]+)`)?)'
            . '\s*\((.+)\)(?:\s+KEY_BLOCK_SIZE\s*=\s*\d+)?\z/is';
        if (preg_match($pattern, $item, $m) !== 1) {
            throw new UnreadableDefinition('could not read a key of ' . $table . ': ' . $item);
        }
        $columns = [];
        foreach (preg_split('/,(?![^(]*\))/', $m[4]) ?: [] as $part) {
            if (preg_match('/\A\s*`?(\w+)`?\s*(\(\d+\))?(?:\s+ASC)?\s*\z/i', $part, $column) !== 1) {
                throw new UnreadableDefinition('could not read a key of ' . $table . ': ' . $item);
            }
            $type = (
                $of[strtolower($column[1])] ?? throw new UnreadableDefinition(
                    'a key of ' . $table . ' names no column of it: ' . $item
                )
            )->type;
            $whole = isset($column[2]) && preg_match('/\A(?:var)?(?:char|binary)\((\d+)\)\z/', $type, $length) === 1
                && (int) trim($column[2], '()') >= (int) $length[1];
            $columns[] = $column[1] . ($whole ? '' : $column[2] ?? '');
        }
        $kind = strtoupper($m[2]);
        $name = $m[1] !== '' ? 'PRIMARY' : $m[3];
        for ($number = 1; $name === '' || ($m[3] === '' && isset($before[strtolower($name)])); $number++) {
            $name = (string) preg_replace('/\(\d+\)\z/', '', $columns[0]) . ($number === 1 ? '' : '_' . $number);
        }

        return new Index(
            $name,
            $m[1] !== '' || $kind === 'UNIQUE',
            $columns,
            $kind === 'FULLTEXT' || $kind === 'SPATIAL' ? $kind : 'BTREE'
        );
    }

    /** A primary key's columns hold no NULL, whether or not the definition says so. */
    private static function notNull(Column $column): Column
    {
        return Column::fromArray(['nullable' => false] + $column->toArray());
    }

    /** @return array<mixed> */
    public function toArray(): array
    {
        return [
            'columns' => array_map(static fn (Column $c): array => $c->toArray(), $this->columns),
            'indexes' => array_map(static fn (Index $i): array => $i->toArray(), $this->indexes),
        ] + get_object_vars($this);
    }

    /**
     * @param array<mixed> $data
     * @throws \UnexpectedValueException
     */
    public static function fromArray(array $data): self
    {
        return self::fromSaved(new Saved($data));
    }

    /** @throws \UnexpectedValueException */
    public static function fromSaved(Saved $data): self
    {
        return new self(
            $data->string('name'),
            $data->string('engine'),
            $data->string('collation'),
            $data->map('columns', static fn (Saved $of, string $key): Column => Column::fromSaved($of->part($key))),
            $data->map('indexes', static fn (Saved $of, string $key): Index => Index::fromSaved($of->part($key))),
            $data->int('rows'),
            $data->int('bytes'),
            $data->bool('partitioned')
        );
    }
}
