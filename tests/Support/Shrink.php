<?php

declare(strict_types=1);

namespace Tests\Support;

/** Smaller candidates for a failing input, simplest first. */
final class Shrink
{
    /** @return iterable<int> */
    public static function int(int $n): iterable
    {
        if ($n === 0) {
            return;
        }
        yield 0;
        for ($step = intdiv($n, 2); $step !== 0; $step = intdiv($step, 2)) {
            yield $n - $step;
        }
    }

    /**
     * Drops halves, then single items.
     *
     * @template T
     * @param list<T> $items
     * @return iterable<list<T>>
     */
    public static function list(array $items): iterable
    {
        $n = count($items);
        if ($n === 0) {
            return;
        }
        if ($n > 2) {
            $half = intdiv($n, 2);
            yield array_slice($items, 0, $half);
            yield array_slice($items, $half);
        }
        for ($i = 0; $i < $n; $i++) {
            $less = $items;
            array_splice($less, $i, 1);
            yield $less;
        }
    }

    /** @return iterable<string> */
    public static function string(string $s): iterable
    {
        foreach (self::list(mb_str_split($s)) as $chars) {
            yield implode('', $chars);
        }
    }
}
