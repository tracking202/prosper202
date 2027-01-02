<?php

declare(strict_types=1);

namespace Tests\Upgrade;

use Prosper202\Database\Migration\ColumnType;
use Prosper202\Database\Migration\Table;

/** The tables a plan said an upgrade would leave against the ones it left: names, columns in order, keys. */
final class PlanDiff
{
    /**
     * @param array<string, Table> $planned
     * @param array<string, Table> $left
     * @return list<string> each difference in words
     */
    public static function of(array $planned, array $left): array
    {
        $found = [];
        foreach (self::parts($planned) + self::parts($left) as $part => $_) {
            $said = self::parts($planned)[$part] ?? 'nothing';
            $is = self::parts($left)[$part] ?? 'nothing';
            if ($said !== $is) {
                $found[] = $part . ': the plan said ' . $said . ', and the upgrade left ' . $is;
            }
        }
        sort($found);

        return $found;
    }

    /**
     * In the one form a definition and every server give.
     *
     * @param array<string, Table> $tables
     * @return array<string, string>
     */
    private static function parts(array $tables): array
    {
        $parts = [];
        foreach ($tables as $name => $table) {
            $parts[$name] = $table->engine . ' (' . implode(', ', array_keys($table->columns)) . ')';
            foreach ($table->columns as $key => $column) {
                // MariaDB keeps JSON in a longtext, and a definition may leave the collation to the server.
                $json = in_array($column->type, ['json', 'longtext'], true);
                $parts[$name . '.' . $key] = json_encode([
                    'type' => $json ? 'json' : ColumnType::parse($column->type)->normal(),
                    'collation' => $json || $column->collation === null ? null
                        : strtok($column->collation, '_') . (str_ends_with($column->collation, '_bin') ? '_bin' : ''),
                ] + $column->toArray(), JSON_THROW_ON_ERROR);
            }
            foreach ($table->indexes as $key => $index) {
                $parts[$name . ' key ' . $key] = $index->shape();
            }
        }

        return $parts;
    }
}
