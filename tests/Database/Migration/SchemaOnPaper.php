<?php

declare(strict_types=1);

namespace Tests\Database\Migration;

use Prosper202\Database\Migration\Column;
use Prosper202\Database\Migration\Index;
use Prosper202\Database\Migration\LiveSchema;
use Prosper202\Database\Migration\Table;
use Prosper202\Database\Migration\Target;
use Prosper202\Database\PrereleaseRepair;

/** A whole database without a server: the installer's tables, with what a test changes in them. */
trait SchemaOnPaper
{
    private static function target(): Target
    {
        return new Target(PrereleaseRepair::VERSION, PrereleaseRepair::revision(), 'the files');
    }

    /**
     * @param array<string, string>|null $repairs null for a finished install's
     * @param array<string, Table|null> $changed a table in place of the installer's, or null for none
     * @param list<string> $attached
     */
    private static function database(
        ?string $version = PrereleaseRepair::VERSION,
        ?array $repairs = null,
        array $changed = [],
        array $attached = [],
        string $server = '10.11.14-MariaDB'
    ): LiveSchema {
        static $tables = [];
        foreach ($tables === [] ? PrereleaseRepair::definitions() : [] as $definition) {
            $tables[$definition->tableName] = Table::declared($definition);
        }

        return new LiveSchema(
            $server,
            $version,
            $repairs ?? [PrereleaseRepair::trigger() => PrereleaseRepair::revision()],
            array_filter($changed + $tables, static fn (?Table $t): bool => $t !== null),
            $attached
        );
    }

    /**
     * @param array<string, array<string, mixed>|null> $columns what to set in a column, or null to take it out
     * @param array<string, Index|null> $indexes
     */
    private static function table(string $name, array $columns = [], array $indexes = [], int $rows = 10): Table
    {
        $table = self::database()->tables[$name];
        $now = $table->columns;
        foreach ($columns as $column => $set) {
            if ($set === null) {
                unset($now[$column]);
            } else {
                $now[$column] = Column::fromArray($set + (isset($now[$column]) ? $now[$column]->toArray() : [
                    'name' => $column, 'type' => 'int', 'collation' => null, 'nullable' => true, 'default' => null,
                    'autoIncrement' => false, 'onUpdateNow' => false, 'generated' => false,
                ]));
            }
        }

        return new Table($name, $table->engine, $table->collation, $now, array_filter(
            $indexes + $table->indexes,
            static fn (?Index $i): bool => $i !== null
        ), $rows, $rows * 100, $table->partitioned);
    }
}
