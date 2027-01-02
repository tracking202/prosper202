<?php

declare(strict_types=1);

namespace Prosper202\Database\Migration;

use Prosper202\Database\Schema\SchemaDefinition;
use Prosper202\Database\SchemaReconciler;

/**
 * A copy of a schema that the steps are run on in place of the database. Each
 * method does to it what the statements of the same kind do to a server, so
 * what is left at the end is what the upgrade leaves.
 */
final class Forecast
{
    /** @var array<string, Table> */
    private array $tables;

    /** @var list<Change> */
    private array $changes = [];

    private readonly bool $instantColumns;

    public function __construct(LiveSchema $schema)
    {
        $this->tables = $schema->tables;
        $this->instantColumns = self::addsColumnsInstantly($schema->server);
    }

    /** A column anywhere in the table, added or dropped without rebuilding it: MariaDB from 10.4, MySQL from 8.0.29. */
    private static function addsColumnsInstantly(string $server): bool
    {
        $mariadb = stripos($server, 'mariadb') !== false;
        $version = preg_match('/\A(?:5\.5\.5-)?(\d+\.\d+\.\d+)/', $server, $m) === 1 ? $m[1] : '0';

        return version_compare($version, $mariadb ? '10.4.0' : '8.0.29', '>=');
    }

    /** @return array<string, Table> */
    public function tables(): array
    {
        return $this->tables;
    }

    public function has(string $table, ?string $column = null): bool
    {
        return isset($this->tables[$table]) && (
            $column === null || isset($this->tables[$table]->columns[strtolower($column)])
        );
    }

    public function column(string $table, string $column): ?Column
    {
        return $this->tables[$table]->columns[strtolower($column)] ?? null;
    }

    public function index(string $table, string $index): ?Index
    {
        return $this->tables[$table]->indexes[strtolower($index)] ?? null;
    }

    /** @return list<Change> what changed since this was last asked */
    public function taken(): array
    {
        $changes = $this->changes;
        $this->changes = [];

        return $changes;
    }

    /** CREATE TABLE IF NOT EXISTS. */
    public function create(SchemaDefinition $definition): void
    {
        if (!$this->has($definition->tableName)) {
            $table = Table::declared($definition);
            $this->tables[$table->name] = $table;
            $this->changes[] = Change::makeTable($table);
        }
    }

    /** A CREATE, then SchemaReconciler: what is missing by name is added, and a NOT NULL no longer asked for goes. */
    public function converge(SchemaDefinition $definition): void
    {
        $this->create($definition);
        $live = $this->tables[$definition->tableName];
        $wanted = Table::declared($definition);
        foreach ($wanted->columns as $key => $column) {
            $is = $live->columns[$key] ?? null;
            if ($is === null) {
                $this->add($definition, $column->name);
            } elseif (
                !$is->nullable && $column->nullable
                && ColumnType::parse($is->type)->fit(ColumnType::parse($column->type)) === Fit::Same
            ) {
                $this->change($definition->tableName, self::declared($definition, $column->name, $live->collation));
            }
        }
        foreach ($wanted->indexes as $index) {
            if ($index->name !== 'PRIMARY') {
                $this->addIndex($definition, $index->name);
            }
        }
    }

    /** ADD COLUMN, as the definition has it, where there is none of that name. */
    public function add(SchemaDefinition $definition, string $column): void
    {
        $live = $this->tables[$definition->tableName] ?? null;
        if ($live === null || isset($live->columns[strtolower($column)])) {
            return;
        }
        // A column that names no collation takes the one of the table it is added to.
        $new = self::declared($definition, $column, $live->collation);
        $before = null;
        foreach (array_keys(Table::declared($definition)->columns) as $key) {
            if ($key === strtolower($column)) {
                break;
            }
            $before = isset($live->columns[$key]) ? $key : $before;
        }
        $columns = $before === null ? [strtolower($column) => $new] : [];
        foreach ($live->columns as $key => $of) {
            $columns[$key] = $of;
            if ($key === $before) {
                $columns[strtolower($column)] = $new;
            }
        }
        $this->changes[] = Change::addColumn($live, $new, $this->instantColumns);
        $this->put($live, $columns, $live->indexes);
    }

    /** ADD KEY, as the definition has it, where there is none of that name. */
    public function addIndex(SchemaDefinition $definition, string $index): void
    {
        $live = $this->tables[$definition->tableName] ?? null;
        if ($live === null || isset($live->indexes[strtolower($index)])) {
            return;
        }
        $this->putIndex($live, Table::declared($definition)->indexes[strtolower($index)]
            ?? throw new UnreadableDefinition($definition->tableName . ' declares no key ' . $index));
    }

    /** ADD KEY on an operator's words: the key a shipped step made and a later one took away again. */
    public function putIndex(Table $live, Index $index): void
    {
        $is = $live->indexes[strtolower($index->name)] ?? null;
        $this->changes[] = $is === null ? Change::addIndex($live, $index) : Change::changeIndex($live, $is, $index);
        $this->put($live, $live->columns, [strtolower($index->name) => $index] + $live->indexes);
    }

    /** The key of that name made the definition's, whatever it is now. */
    public function makeIndex(SchemaDefinition $definition, string $index): void
    {
        $wanted = Table::declared($definition)->indexes[strtolower($index)];
        $live = $this->tables[$definition->tableName] ?? null;
        if ($live !== null && $this->index($live->name, $index)?->shape() !== $wanted->shape()) {
            $this->putIndex($live, $wanted);
        }
    }

    public function dropIndex(string $table, string $index): void
    {
        $live = $this->tables[$table] ?? null;
        $is = $this->index($table, $index);
        if ($live !== null && $is !== null) {
            $this->changes[] = Change::dropIndex($live, $is);
            $this->put($live, $live->columns, array_diff_key($live->indexes, [strtolower($index) => true]));
        }
    }

    public function dropColumn(string $table, string $column): void
    {
        $live = $this->tables[$table] ?? null;
        $is = $this->column($table, $column);
        if ($live !== null && $is !== null) {
            $this->changes[] = Change::dropColumn($live, $is, $this->instantColumns);
            $this->put($live, array_diff_key($live->columns, [strtolower($column) => true]), $live->indexes);
        }
    }

    public function dropTable(string $table): void
    {
        if (isset($this->tables[$table])) {
            $this->changes[] = Change::dropTable($this->tables[$table]);
            unset($this->tables[$table]);
        }
    }

    /**
     * MODIFY COLUMN, to $to; nothing where it is that already, or is not there.
     *
     * @param bool $neverNegative as ColumnType::fit() takes it
     */
    public function change(string $table, Column $to, bool $neverNegative = false): void
    {
        $live = $this->tables[$table] ?? null;
        $is = $this->column($table, $to->name);
        if ($live === null || $is === null || $is->toArray() === $to->toArray()) {
            return;
        }
        $this->changes[] = Change::changeColumn($live, $is, $to, $neverNegative);
        $this->put($live, [strtolower($to->name) => $to] + $live->columns, $live->indexes);
        // The array keeps each column's place only if the key is set in place.
        $this->tables[$table] = self::inOrder($this->tables[$table], array_keys($live->columns));
    }

    /** MODIFY COLUMN to what the definition has. */
    public function changeToDeclared(SchemaDefinition $definition, string $column, bool $neverNegative = false): void
    {
        $live = $this->tables[$definition->tableName] ?? null;
        if ($live !== null) {
            $this->change($live->name, self::declared($definition, $column, $live->collation), $neverNegative);
        }
    }

    /** ALTER COLUMN … SET DEFAULT to the definition's. */
    public function setDefault(SchemaDefinition $definition, string $column): void
    {
        $is = $this->column($definition->tableName, $column);
        if ($is !== null) {
            $default = self::declared($definition, $column, 'utf8mb4_general_ci')->default;
            $this->change($definition->tableName, Column::fromArray(['default' => $default] + $is->toArray()));
        }
    }

    public static function declared(SchemaDefinition $definition, string $column, string $tableCollation): Column
    {
        $sql = SchemaReconciler::columnSql($definition, $column);

        return Column::declared($sql, $tableCollation);
    }

    /**
     * @param array<string, Column> $columns
     * @param array<string, Index> $indexes
     */
    private function put(Table $table, array $columns, array $indexes): void
    {
        $this->tables[$table->name] = new Table(
            $table->name,
            $table->engine,
            $table->collation,
            $columns,
            $indexes,
            $table->rows,
            $table->bytes,
            $table->partitioned
        );
    }

    /** @param list<string> $order */
    private static function inOrder(Table $table, array $order): Table
    {
        return new Table(
            $table->name,
            $table->engine,
            $table->collation,
            array_combine($order, array_map(static fn (string $name): Column => $table->columns[$name], $order)),
            $table->indexes,
            $table->rows,
            $table->bytes,
            $table->partitioned
        );
    }
}
