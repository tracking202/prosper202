<?php

declare(strict_types=1);

namespace Tests\Report\ReviewPlan;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\ReviewPlan\Evidence;

/**
 * The Poisson tails and the Benjamini-Hochberg cut, against exact sums.
 */
final class EvidenceTest extends TestCase
{
    private static function exactAtMost(int $k, float $mu): float
    {
        $term = exp(-$mu);
        $sum = $term;
        for ($i = 1; $i <= $k; $i++) {
            $term *= $mu / $i;
            $sum += $term;
        }

        return $sum;
    }

    /** @return iterable<string, array{int, float}> */
    public static function counts(): iterable
    {
        yield 'none of 1.5' => [0, 1.5];
        yield '2 of 12.5' => [2, 12.5];
        yield '19 of 10' => [19, 10.0];
        yield '5 of 22.5' => [5, 22.5];
        yield '40 of 60' => [40, 60.0];
        yield '150 of 120' => [150, 120.0];
        yield '1 of 0.01' => [1, 0.01];
    }

    /** @dataProvider counts */
    public function testTailsMatchTheExactSums(int $k, float $mu): void
    {
        $exact = self::exactAtMost($k, $mu);
        self::assertEqualsWithDelta($exact, Evidence::atMost($k, $mu), 1e-12 + 1e-9 * $exact);
        // P(X ≥ k + 1) = 1 − P(X ≤ k)
        self::assertEqualsWithDelta(1.0 - $exact, Evidence::atLeast($k + 1, $mu), 1e-12 + 1e-9 * (1 - $exact));
    }

    public function testEdges(): void
    {
        self::assertSame(0.0, Evidence::atMost(-1, 3.0));
        self::assertSame(1.0, Evidence::atMost(0, 0.0));
        self::assertSame(1.0, Evidence::atLeast(0, 3.0));
        self::assertSame(0.0, Evidence::atLeast(1, 0.0));
    }

    public function testAFractionalCountSitsBetweenItsNeighbours(): void
    {
        $low = Evidence::atMost(4, 10.0);
        $mid = Evidence::atMost(4.5, 10.0);
        $high = Evidence::atMost(5, 10.0);
        self::assertGreaterThan($low, $mid);
        self::assertLessThan($high, $mid);
    }

    public function testLogGamma(): void
    {
        self::assertEqualsWithDelta(log(24.0), Evidence::lnGamma(5.0), 1e-12);
        self::assertEqualsWithDelta(0.5 * log(M_PI), Evidence::lnGamma(0.5), 1e-12);
        self::assertEqualsWithDelta(log(3628800.0), Evidence::lnGamma(11.0), 1e-10);
    }

    public function testBenjaminiHochberg(): void
    {
        // 10 tests at q = 0.1: thresholds 0.01, 0.02, …; 0.025 at rank 3 passes 0.03, so ranks 1-3 pass.
        $p = ['a' => 0.001, 'b' => 0.015, 'c' => 0.025, 'd' => 0.2, 'e' => 0.5];
        self::assertSame(['a' => true, 'b' => true, 'c' => true, 'd' => false, 'e' => false], Evidence::discoveries($p, 10, 0.1));
        // The same p-values among 100 tests: only 0.001 is under 0.001.
        self::assertSame(['a' => true, 'b' => false, 'c' => false, 'd' => false, 'e' => false], Evidence::discoveries($p, 100, 0.1));
        // A later rank that passes carries the ranks above it, whatever their own threshold.
        self::assertSame([true, true], Evidence::discoveries([0.06, 0.04], 2, 0.1));
        self::assertSame([], Evidence::discoveries([], 0, 0.1));
    }

    public function testFewerTestsThanPValuesIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Evidence::discoveries([0.01, 0.02], 1, 0.1);
    }
}
