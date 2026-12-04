<?php

declare(strict_types=1);

namespace Tests\Report\Fatigue\Learning;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\Fatigue\Learning\BinomialBound;

final class BinomialBoundTest extends TestCase
{
    public function testNoneOfNHasTheClosedFormUpperBound(): void
    {
        // P(X = 0) = (1 - p)^n = 0.1 at the bound.
        self::assertEqualsWithDelta(1 - 0.1 ** (1 / 45), BinomialBound::upper(0, 45, 0.9), 1e-9);
        self::assertLessThanOrEqual(0.05, BinomialBound::upper(0, 45, 0.9));
        self::assertGreaterThan(0.05, BinomialBound::upper(0, 44, 0.9));
    }

    public function testTheBoundIsTheRateAtWhichKOrFewerIsTheMissedShare(): void
    {
        foreach ([[1, 77], [3, 120], [10, 40]] as [$k, $n]) {
            $p = BinomialBound::upper($k, $n, 0.9);
            self::assertEqualsWithDelta(0.1, BinomialBound::cdf($k, $n, $p), 1e-9, "$k of $n");
            self::assertGreaterThan($k / $n, $p);
        }
    }

    public function testMoreFalseAlarmsNeverLowerTheBound(): void
    {
        $last = 0.0;
        for ($k = 0; $k <= 30; $k++) {
            $p = BinomialBound::upper($k, 30, 0.9);
            self::assertGreaterThan($last, $p);
            $last = $p;
        }
        self::assertSame(1.0, BinomialBound::upper(30, 30, 0.9));
    }

    public function testTheLowerBoundMirrorsTheUpper(): void
    {
        self::assertSame(0.0, BinomialBound::lower(0, 20, 0.9));
        self::assertEqualsWithDelta(1 - BinomialBound::upper(5, 20, 0.9), BinomialBound::lower(15, 20, 0.9), 1e-12);
    }

    public function testAnImpossibleCountIsRefused(): void
    {
        foreach ([[1, 0, 0.9], [-1, 5, 0.9], [6, 5, 0.9], [1, 5, 1.0], [1, 5, 0.0]] as [$k, $n, $c]) {
            try {
                BinomialBound::upper($k, $n, $c);
                self::fail("$k of $n at $c was answered");
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString("$k of $n", $e->getMessage());
            }
        }
    }
}
