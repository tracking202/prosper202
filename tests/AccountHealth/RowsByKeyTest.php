<?php

declare(strict_types=1);

namespace Tests\AccountHealth;

use PHPUnit\Framework\TestCase;
use Prosper202\AccountHealth\RowsByKey;

/** Each key's rows, in the order the rows were given: sums over them add floats in that order. */
final class RowsByKeyTest extends TestCase
{
    public function testEachKeyGivesItsOwnRowsInOrder(): void
    {
        $rows = array_map(
            static fn (array $r): object => (object) ['key' => $r[0], 'n' => $r[1]],
            [['b', 1], ['a', 2], [null, 3], ['b', 4], ['', 5], ['a', 6], ['b', 7], ['7', 8]]
        );
        $by = new RowsByKey($rows, static fn (object $r): ?string => $r->key);
        $numbers = static fn (int|string $key): array => array_map(static fn (object $r): int => $r->n, $by->of($key));

        self::assertSame([1, 4, 7], $numbers('b'));
        self::assertSame([2, 6], $numbers('a'));
        self::assertSame([5], $numbers(''), 'an empty key is a key; null is not');
        self::assertSame([8], $numbers('7'));
        self::assertSame([], $numbers('c'));
        self::assertSame($rows[0], $by->of('b')[0], 'the rows themselves, not copies');
    }

    public function testNoRowsGiveNoGroups(): void
    {
        self::assertSame([], (new RowsByKey([], static fn (object $r): string => 'a'))->of('a'));
    }
}
