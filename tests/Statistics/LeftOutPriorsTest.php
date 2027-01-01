<?php

declare(strict_types=1);

namespace Tests\Statistics;

use PHPUnit\Framework\TestCase;
use Prosper202\Statistics\LeftOutPriors;
use Prosper202\Statistics\RatePrior;

final class LeftOutPriorsTest extends TestCase
{
    /** @return array<string, list<array{0: float, 1: float}>> */
    private static function rows(int $count): array
    {
        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $rows["row $i"] = [[(float) ($i % 7), 100.0 + 25.0 * $i]];
        }

        return $rows;
    }

    public function testAFewRowsAreEachJudgedByAllTheOthers(): void
    {
        foreach ([2, 6, LeftOutPriors::ALONE] as $count) {
            $rows = self::rows($count);
            $priors = LeftOutPriors::fit($rows, 0.02);
            foreach ($rows as $key => $own) {
                $others = array_merge(...array_values(array_diff_key($rows, [$key => true])));
                self::assertEquals(RatePrior::fit($others, 0.02, $own), $priors->for($key), "$key of $count");
            }
        }
    }

    public function testManyRowsTakeOneFitAFold(): void
    {
        $rows = self::rows(LeftOutPriors::ALONE + 1);
        $priors = LeftOutPriors::fit($rows, 0.02);
        $fits = [];
        foreach ($rows as $key => $own) {
            $prior = $priors->for($key);
            $fits[spl_object_id($prior)] = $prior;
            self::assertLessThan(count($rows), $prior->rows, "$key is in its own prior");
        }
        self::assertCount(LeftOutPriors::FOLDS, $fits);
        // Each fold's prior read every row but the fold's own.
        $read = array_sum(array_map(static fn (RatePrior $p): int => $p->rows, $fits));
        self::assertSame((LeftOutPriors::FOLDS - 1) * count($rows), $read);
    }

    public function testARowTheFitDidNotReadTakesTheWholePrior(): void
    {
        $few = LeftOutPriors::fit(self::rows(6), 0.02);
        self::assertSame($few->whole, $few->for('no spend'));
        self::assertSame(6, $few->whole->rows);
        $none = LeftOutPriors::fit([], 0.02);
        self::assertSame(0, $none->for('anything')->rows);
        self::assertSame(0, LeftOutPriors::fit(['only' => [[3.0, 100.0]]], 0.02)->for('only')->rows);
    }

    /** Numeric keys become integers in a PHP array, and still name their row. */
    public function testANumericKeyNamesItsRow(): void
    {
        $priors = LeftOutPriors::fit(['7' => [[1.0, 100.0]], '8' => [[0.0, 900.0]]], 0.02);
        self::assertSame(1.0, $priors->for('8')->conversions);
        self::assertSame(0.0, $priors->for('7')->conversions);
    }
}
