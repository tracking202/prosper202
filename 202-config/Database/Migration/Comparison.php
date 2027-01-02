<?php

declare(strict_types=1);

namespace Prosper202\Database\Migration;

/**
 * A table that is there against its definition: by what each column holds and
 * what each key covers, not by how a server spells them.
 */
final class Comparison
{
    private function __construct()
    {
    }

    /** @return list<Difference> */
    public static function of(Table $live, Table $wanted): array
    {
        $found = [];
        $add = static function (
            string $part,
            string $name,
            ?string $is,
            ?string $asks,
            bool $works,
            string $why
        ) use (
            &$found,
            $wanted
        ): void {
            $found[] = new Difference($wanted->name, $part, $name, $is, $asks, $works, $why);
        };
        if ($live->engine !== $wanted->engine) {
            $add(
                Difference::TABLE,
                'engine',
                $live->engine,
                $wanted->engine,
                false,
                'A transaction does not cover a table of this engine.'
            );
        }
        foreach ($wanted->columns as $key => $column) {
            $is = $live->columns[$key] ?? null;
            if ($is === null) {
                $add(Difference::COLUMN, $column->name, null, self::describe($column), false, 'The column is missing.');
                continue;
            }
            $why = self::column($is, $column);
            if ($why !== null) {
                $add(Difference::COLUMN, $column->name, self::describe($is), self::describe($column), $why[0], $why[1]);
            }
        }
        foreach ($live->columns as $key => $column) {
            if (!isset($wanted->columns[$key])) {
                $fills = $column->nullable || $column->default !== null || $column->autoIncrement || $column->generated;
                $add(Difference::COLUMN, $column->name, self::describe($column), null, $fills, $fills
                    ? 'This code does not use it, and a new row leaves it at its default.'
                    : 'It has no default, so a server in strict mode refuses every new row of this code.');
            }
        }
        self::keys($live, $wanted, $add);
        $order = array_keys(array_intersect_key($live->columns, $wanted->columns));
        if ($order !== array_keys(array_intersect_key($wanted->columns, $live->columns))) {
            $add(
                Difference::ORDER,
                'columns',
                implode(', ', $order),
                implode(', ', array_keys($wanted->columns)),
                true,
                'Every statement of this code names its columns.'
            );
        }

        return $found;
    }

    /** @param callable(string, string, ?string, ?string, bool, string): void $add */
    private static function keys(Table $live, Table $wanted, callable $add): void
    {
        $shapes = array_map(static fn (Index $i): string => $i->shape(), $live->indexes);
        foreach ($wanted->indexes as $key => $index) {
            $is = $live->indexes[$key] ?? null;
            if ($is === null) {
                $elsewhere = array_search($index->shape(), $shapes, true);
                $add(Difference::INDEX, $index->name, null, $index->shape(), $elsewhere !== false, $elsewhere === false
                    ? (
                        $index->unique ? 'Nothing keeps two equal rows out.'
                            : 'What is read by it reads the whole table.'
                    )
                    : 'The key ' . $elsewhere . ' does the same.');
            } elseif ($is->shape() !== $index->shape()) {
                $covers = self::covers($is, $index);
                $add(Difference::INDEX, $index->name, $is->shape(), $index->shape(), $covers, $covers
                    ? 'It covers everything the definition\'s key does.'
                    : 'A key of this name is there and does something else, so the one this code relies on is not'
                        . ' made.');
            }
        }
        foreach ($live->indexes as $key => $index) {
            if (!isset($wanted->indexes[$key])) {
                $add(Difference::INDEX, $index->name, $index->shape(), null, !$index->unique, $index->unique
                    ? 'It can refuse a row this code writes.'
                    : 'This code does not need it; each new row keeps it up to date.');
            }
        }
    }

    /** Whether $live does all of $wanted: the same columns first, none cut shorter, and as unique. */
    private static function covers(Index $live, Index $wanted): bool
    {
        if (
            $live->unique !== $wanted->unique || $live->kind !== $wanted->kind
            || ($wanted->unique && count($live->columns) !== count($wanted->columns))
        ) {
            return false;
        }
        foreach ($wanted->columns as $at => $part) {
            [$name, $length] = self::part($part);
            [$is, $has] = self::part($live->columns[$at] ?? '');
            // A unique key on a longer part lets through rows that one on a shorter part refuses.
            if ($is !== $name || ($wanted->unique ? $has !== $length : $has < $length)) {
                return false;
            }
        }

        return true;
    }

    /** @return array{string, int} the column and how much of it, all of it being the most there is */
    private static function part(string $part): array
    {
        return preg_match('/\A(.+)\((\d+)\)\z/', $part, $m) === 1 ? [strtolower($m[1]), (int) $m[2]]
            : [strtolower($part), PHP_INT_MAX];
    }

    /** @return ?array{bool, string} whether this code works with it, and why; null when there is no difference */
    private static function column(Column $live, Column $wanted): ?array
    {
        $fit = ColumnType::parse($live->type)->fit(ColumnType::parse($wanted->type));
        $broken = $kept = [];
        if (!$fit->holds()) {
            $broken[] = $fit === Fit::Narrower ? 'It cannot hold every value this code stores.'
                : 'It is another kind of column.';
        } elseif ($fit === Fit::Wider) {
            $kept[] = 'It holds more than this code stores.';
        }
        if (!$live->nullable && $wanted->nullable) {
            $broken[] = 'It refuses a row without a value, which this code writes.';
        } elseif ($live->nullable && !$wanted->nullable) {
            $kept[] = 'It allows no value, which this code never writes.';
        }
        if ($live->default !== $wanted->default && !($wanted->default === null && !$wanted->nullable)) {
            $broken[] = 'A new row that does not name it takes another value.';
        } elseif ($live->default !== $wanted->default) {
            $kept[] = 'It has a default, where this code always names a value.';
        }
        if (
            $live->autoIncrement !== $wanted->autoIncrement
            || $live->generated !== $wanted->generated
            || $live->onUpdateNow !== $wanted->onUpdateNow
        ) {
            $broken[] = 'The server fills it in another way.';
        }
        // JSON has no collation to ask for, and MariaDB reports that of the longtext it keeps it in.
        if ($fit->holds() && $wanted->type !== 'json' && !Column::sameCollation($live->collation, $wanted->collation)) {
            $exact = static fn (?string $collation): bool => $collation !== null && str_ends_with($collation, '_bin');
            if (
                $exact($live->collation) !== $exact($wanted->collation)
                || $live->collation === null
                || $wanted->collation === null
            ) {
                $broken[] = 'Capitals compare differently in it.';
            } else {
                $kept[] = 'Its collation is another.';
            }
        }

        return $broken !== [] ? [false, implode(' ', $broken)] : ($kept !== [] ? [true, implode(' ', $kept)] : null);
    }

    public static function describe(Column $column): string
    {
        return $column->type
            . ($column->collation === null ? '' : ' ' . $column->collation)
            . ($column->nullable ? '' : ' not null')
            . ($column->default === null ? '' : ' default ' . ltrim($column->default, '='))
            . ($column->onUpdateNow ? ' on update now' : '')
            . ($column->autoIncrement ? ' auto_increment' : '')
            . ($column->generated ? ' generated' : '');
    }
}
