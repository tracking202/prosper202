<?php

declare(strict_types=1);

namespace Prosper202\AccountHealth;

/**
 * Rows grouped by a key, each group read in the rows' own order. The groups
 * are chains of row numbers: an export can hold tens of thousands of groups
 * of one row, and an array for each takes over 200 bytes.
 *
 * @template T of object
 */
final class RowsByKey
{
    /** @var array<int|string, int> the first row of each key */
    private array $first = [];

    /** @var list<int> the next row of the same key, by row; -1 after the last */
    private array $next;

    /**
     * @param list<T> $rows
     * @param callable(T): (int|string|null) $keyOf null for a row in no group
     */
    public function __construct(private readonly array $rows, callable $keyOf)
    {
        $this->next = array_fill(0, count($rows), -1);
        for ($i = count($rows) - 1; $i >= 0; $i--) {
            $key = $keyOf($rows[$i]);
            if ($key !== null) {
                $this->next[$i] = $this->first[$key] ?? -1;
                $this->first[$key] = $i;
            }
        }
    }

    /** @return list<T> */
    public function of(int|string $key): array
    {
        $out = [];
        for ($i = $this->first[$key] ?? -1; $i >= 0; $i = $this->next[$i]) {
            $out[] = $this->rows[$i];
        }

        return $out;
    }
}
