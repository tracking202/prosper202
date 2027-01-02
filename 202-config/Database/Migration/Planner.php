<?php

declare(strict_types=1);

namespace Prosper202\Database\Migration;

use Prosper202\Database\PrereleaseRepair;
use Prosper202\Database\Schema\TableRegistry;
use Prosper202\Database\SchemaReconciler;

/**
 * Says what an upgrade will do to a database, from what was read of it. It asks the database nothing and writes
 * nothing.
 */
final class Planner
{
    private function __construct()
    {
    }

    public static function plan(LiveSchema $live, Target $target): Plan
    {
        [$state, $why, $begun] = self::state($live, $target);
        $forecast = new Forecast($live);
        $operations = $state->mayRun() ? self::operations($live, $forecast) : [];
        $described = array_filter($operations, static fn (Operation $o): bool => !$o->described) === [];
        // What a step that is not described leaves cannot be held against the definitions.
        [$left, $customizations, $otherTables] = $described ? self::differences($forecast->tables()) : [[], [], []];

        return new Plan(
            $state,
            $why . ($begun === [] ? '' : ' Already there: ' . implode(', ', $begun) . '.'),
            $live->version,
            $target,
            $live->fingerprint(),
            $operations,
            $left,
            $customizations,
            $otherTables,
            array_values(array_diff($live->attached, self::ownForeignKeys())),
            self::blockers($operations, $live),
            $described
        );
    }

    /**
     * The tables as the upgrade will leave them.
     *
     * @return array<string, Table>
     */
    public static function outcome(LiveSchema $live, Target $target): array
    {
        $forecast = new Forecast($live);
        if (self::state($live, $target)[0]->mayRun()) {
            self::operations($live, $forecast);
        }

        return $forecast->tables();
    }

    /** @return list<Operation> */
    private static function operations(LiveSchema $live, Forecast $forecast): array
    {
        $from = $live->version === PrereleaseRepair::VERSION ? PrereleaseRepair::REPLAY_FROM : (string) $live->version;
        $operations = [];
        $made = [];
        foreach (Ladder::path($from) as $step) {
            foreach (Ladder::recipes($step) as $recipe) {
                $operation = self::operation($recipe, $forecast, $operations, $made);
                if ($operation !== null) {
                    $operations[] = $operation;
                }
            }
        }

        return $operations;
    }

    /**
     * Where the database stands, as UPGRADE::ladder() and
     * PrereleaseRepair::needed() tell it.
     *
     * @return array{State, string, list<string>} the state, why, and what the next step finds already made
     */
    private static function state(LiveSchema $live, Target $target): array
    {
        if ($live->tables === []) {
            return [State::Unreadable, 'The database is empty: it is installed, not upgraded.', []];
        }
        if ($live->version === null || $live->version === '') {
            return [
                State::Unreadable,
                $live->version === null ? 'There is no ' . TableRegistry::VERSION
                    . ', so nothing says which version made these tables.'
                : TableRegistry::VERSION . ' is empty, so nothing says which version made these tables.', []];
        }
        foreach (array_keys($live->repairs) as $repair) {
            if (
                preg_match('/\Aupgrade-(\d[\d.]*)\z/', (string) $repair, $m) === 1
                && version_compare($m[1], $target->version, '>')
            ) {
                return [
                    State::Newer,
                    'Version ' . $m[1] . ' finished its step here, and this code is ' . $target->version . '.',
                    [],
                ];
            }
        }
        if ($live->version === $target->version) {
            return ($live->repairs[PrereleaseRepair::trigger()] ?? null) === $target->revision
                ? [
                    State::Current,
                    'It is at version ' . $target->version . ', and this build finished its step here.',
                    [],
                ]
                : [
                    State::Partial,
                    'It is at version ' . $target->version
                        . ', but another build of it was the last to finish its step here, or none did.',
                    [],
                ];
        }
        if (
            preg_match('/\A\d+(\.\d+)+\z/', $live->version) === 1
            && version_compare($live->version, $target->version, '>')
        ) {
            return [
                State::Newer,
                'It is at version ' . $live->version . ', and this code is ' . $target->version . '.',
                [],
            ];
        }
        if (Ladder::path($live->version) === []) {
            return [
                State::Unreadable,
                'It says it is at version "' . $live->version . '", which no step of the upgrade starts at.',
                [],
            ];
        }
        $begun = self::begun($live);

        return $begun === []
            ? [State::Behind, 'It is at version ' . $live->version . ', and this code is ' . $target->version . '.', []]
            : [
                State::Partial,
                'It is at version ' . $live->version
                    . ', and a part of a later step is made already: that upgrade did not finish.',
                $begun,
            ];
    }

    /** @return list<string> */
    private static function begun(LiveSchema $live): array
    {
        $found = [];
        foreach (Ladder::firstMarks((string) $live->version) as $mark) {
            $at = strcspn($mark, '.#');
            $table = $live->tables[substr($mark, 0, $at)] ?? null;
            $part = strtolower(substr($mark, $at + 1));
            $there = match ($mark[$at] ?? '') {
                '.' => isset($table?->columns[$part]),
                '#' => isset($table?->indexes[$part]),
                default => $table !== null,
            };
            if ($there) {
                $found[] = $mark;
            }
        }
        foreach ($live->repairs as $repair => $revision) {
            if (str_starts_with((string) $repair, 'part-')) {
                $found[] = substr((string) $repair, 5) . ' (' . $revision . ')';
            }
        }

        return $found;
    }

    /**
     * @param list<Operation> $before
     * @param array<string, true> $made the tables this upgrade made itself: nothing of before is in them
     */
    private static function operation(Recipe $recipe, Forecast $forecast, array $before, array &$made): ?Operation
    {
        if ($recipe->applies !== null && !($recipe->applies)($forecast)) {
            return null;
        }
        $described = true;
        try {
            if ($recipe->changes !== null) {
                ($recipe->changes)($forecast);
            } elseif ($recipe->frozen) {
                $described = false;
            }
        } catch (UnreadableDefinition $e) {
            throw new \LogicException($recipe->id . ' names what no table declares: ' . $e->getMessage(), 0, $e);
        }
        $changes = $forecast->taken();
        $tables = $forecast->tables();
        $rows = static fn (string $table): int => $tables[$table]->rows ?? 0;
        $rewrites = [];
        foreach ($recipe->rewrites as $table => $what) {
            $rewrites[$table] = ['what' => $what, 'rows' => $rows($table)];
        }
        $stops = $recipe->stopsOldVersion;
        $cuts = $recipe->loses;
        foreach ($changes as $change) {
            $stops ??= $change->breaksOldWriters();
            $cuts = $cuts || ($change->cuts && !isset($made[$change->table]));
            if ($change->what === Change::MAKE_TABLE) {
                $made[$change->table] = true;
            }
        }

        return new Operation(
            $recipe->id,
            $recipe->revision,
            $recipe->title,
            $recipe->frozen,
            $described,
            $before === [] ? [] : [$before[count($before) - 1]->id],
            $changes,
            $rewrites,
            array_combine($recipe->reads, array_map($rows, $recipe->reads)),
            Change::mostWork($changes),
            match (true) {
                $recipe->frozen => Operation::BY_VERSION,
                $recipe->once => Operation::BY_RECORD,
                $recipe->rewrites === [] => Operation::BY_SCHEMA,
                default => Operation::BY_REPEAT,
            },
            $stops,
            $cuts,
            $recipe->remaining
        );
    }

    /**
     * @param array<string, Table> $tables
     * @return array{list<Difference>, list<Difference>, list<string>} what will be missing, what is kept, and the
     *        tables this code does not know
     */
    private static function differences(array $tables): array
    {
        $left = $kept = [];
        $known = [];
        foreach (PrereleaseRepair::definitions() as $definition) {
            $wanted = Table::declared($definition);
            $known[$wanted->name] = true;
            if (!isset($tables[$wanted->name])) {
                $left[] = new Difference(
                    $wanted->name,
                    Difference::TABLE,
                    $wanted->name,
                    null,
                    'the table',
                    false,
                    'The table is missing.'
                );
                continue;
            }
            foreach (Comparison::of($tables[$wanted->name], $wanted) as $difference) {
                if ($difference->works) {
                    $kept[] = $difference;
                } else {
                    $left[] = $difference;
                }
            }
        }

        return [$left, $kept, array_map('strval', array_keys(array_diff_key($tables, $known)))];
    }

    /** @return list<string> the definitions' foreign keys, as LiveSchema::$attached says them */
    private static function ownForeignKeys(): array
    {
        $keys = [];
        foreach (PrereleaseRepair::definitions() as $definition) {
            foreach (SchemaReconciler::items($definition) as $item) {
                if (
                    preg_match(
                        '/\ACONSTRAINT\s+`([^`]+)`\s+FOREIGN\s+KEY\b.*\bREFERENCES\s+`([^`]+)`/is',
                        $item,
                        $m
                    ) === 1
                ) {
                    $keys[] = 'foreign key ' . $m[1] . ' on ' . $definition->tableName . ' to ' . $m[2];
                }
            }
        }

        return $keys;
    }

    /**
     * @param list<Operation> $operations
     * @return list<string>
     */
    private static function blockers(array $operations, LiveSchema $live): array
    {
        $blockers = [];
        foreach ($operations as $operation) {
            foreach ($operation->changes as $change) {
                if ($change->cuts && $change->from instanceof Column && $change->to instanceof Column) {
                    $blockers[] = $operation->id . ' would make ' . $change->table . '.' . $change->name . ' '
                        . $change->to->type . ', and it is ' . $change->from->type
                        . ': a value only the wider column holds would be cut or stop the step.'
                        . ' Check that none is stored, and make the column ' . $change->to->type . ' first.';
                }
                if ($change->what === Change::MAKE_TABLE && in_array('view ' . $change->table, $live->attached, true)) {
                    $blockers[] = 'There is a view named ' . $change->table . ', where ' . $operation->id
                        . ' makes a table. Rename the view first.';
                }
            }
        }

        return $blockers;
    }
}
