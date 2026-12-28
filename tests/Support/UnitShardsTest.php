<?php

declare(strict_types=1);

namespace Tests\Support;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/** Exercise the same class and data-set names that PHPUnit gives --filter. */
final class UnitShardsTest extends TestCase
{
    /** Nested names, similar prefixes and unfamiliar namespaces each run exactly once. */
    public function testEveryCaseRunsOnExactlyOneWorker(): void
    {
        $cases = [
            'Tests\\Click\\Filter\\VisitTest::testClick with data set #2' => 0,
            'Tests\\Auth\\SessionTest::testLogin' => 0,
            'Tests\\Report\\Json\\TotalsTest::testReport' => 1,
            'Tests\\Http\\ClientTest::testRequest' => 1,
            'Tests\\Database\\ConnectionTest::testQuery' => 2,
            'Tests\\Api\\V3\\ReadTest::testRead' => 2,
            'Tests\\Api2\\NewTest::testRead' => 3,
            'NewTest::testRead with data set "Tests\\Click\\Example"' => 3,
        ];
        foreach ($cases as $name => $expected) {
            $workers = array_filter(
                range(0, 3),
                static fn (int $index): bool => preg_match(UnitShards::filter($index), $name) === 1
            );
            self::assertSame([$expected], array_values($workers), $name);
        }
    }

    /** An extra matrix entry must fail instead of repeating the last shard. */
    public function testUnknownWorkerIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        UnitShards::filter(4);
    }
}
