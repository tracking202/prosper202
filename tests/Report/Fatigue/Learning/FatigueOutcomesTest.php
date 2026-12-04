<?php

declare(strict_types=1);

namespace Tests\Report\Fatigue\Learning;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\Fatigue\Learning\BinomialBound;
use Prosper202\Report\Fatigue\Learning\FatigueOutcomes;

final class FatigueOutcomesTest extends TestCase
{
    public function testAClearFallIsFellAnUnchangedRateSteadyAndTooFewEventsUnclear(): void
    {
        self::assertSame(FatigueOutcomes::FELL, FatigueOutcomes::test(1000, 10000, 700, 10000, 1.0, 1.0));
        self::assertSame(FatigueOutcomes::STEADY, FatigueOutcomes::test(5000, 50000, 5000, 50000, 1.0, 1.0));
        self::assertSame(FatigueOutcomes::UNCLEAR, FatigueOutcomes::test(10, 1000, 7, 1000, 1.0, 1.0));
        self::assertSame(FatigueOutcomes::UNCLEAR, FatigueOutcomes::test(0, 1000, 0, 1000, 1.0, 1.0), 'no events at all');
        self::assertSame(FatigueOutcomes::UNCLEAR, FatigueOutcomes::test(10, 1000, 7, 0, 1.0, 1.0), 'no exposures after');
    }

    public function testAFallEveryAdSharedIsNotTheAdsOwn(): void
    {
        // A 30% fall is the ad's own against a flat account, and none of its own when the account fell as much.
        self::assertSame(FatigueOutcomes::FELL, FatigueOutcomes::test(5000, 50000, 3500, 50000, 1.0, 1.0));
        self::assertSame(FatigueOutcomes::STEADY, FatigueOutcomes::test(5000, 50000, 3500, 50000, 0.7, 1.0));
    }

    public function testDispersionScalesTheEventsDownSoANoisyAccountNeedsMoreToBeSure(): void
    {
        self::assertSame(FatigueOutcomes::FELL, FatigueOutcomes::test(200, 2000, 150, 2000, 1.0, 1.0));
        self::assertSame(FatigueOutcomes::UNCLEAR, FatigueOutcomes::test(200, 2000, 150, 2000, 1.0, 6.0));
    }

    public function testTheBarIsTheRatioNotAnyFall(): void
    {
        // A 4% fall over the two weeks is less than the bar's 7%: with this many events it is sure to be steady.
        self::assertSame(FatigueOutcomes::STEADY, FatigueOutcomes::test(100000, 1e6, 96000, 1e6, 1.0, 1.0));
        self::assertSame(FatigueOutcomes::FELL, FatigueOutcomes::test(100000, 1e6, 90000, 1e6, 1.0, 1.0));
    }

    public function testTheNormalStandInAgreesWithTheExactSumWhereItTakesOver(): void
    {
        // n p (1 - p) just past 25: the continuity-corrected normal within a hundredth of the exact sum.
        $n = 101;
        $p = 0.5;
        for ($k = 40; $k <= 60; $k += 5) {
            $z = ($k + 0.5 - $n * $p) / sqrt($n * $p * (1 - $p));
            self::assertEqualsWithDelta(BinomialBound::cdf($k, $n, $p), FatigueOutcomes::normalCdf($z), 0.01);
        }
        self::assertEqualsWithDelta(0.975, FatigueOutcomes::normalCdf(1.959964), 1e-6);
        self::assertEqualsWithDelta(0.5, FatigueOutcomes::normalCdf(0.0), 1e-9);
    }

    public function testCountedNoiseIsNoExtraVariationAndADayEveryAdSharedIsNone(): void
    {
        // Every day at the week's rate: nothing beyond counting.
        $flat = self::history([['a', static fn (int $d): array => [1000, 50]], ['b', static fn (int $d): array => [1000, 50]]], 1, 28);
        self::assertSame(0.0, FatigueOutcomes::extraVariation($flat));
        // Both ads double on even days: the other ad moved the same, so it is no noise.
        $shared = static fn (int $d): array => [1000, $d % 2 === 0 ? 100 : 50];
        self::assertSame(0.0, FatigueOutcomes::extraVariation(self::history([['a', $shared], ['b', $shared]], 1, 28)));
        // One ad alone doubling on even days: its own days vary far beyond counting.
        $own = self::history([['a', $shared], ['b', static fn (int $d): array => [1000, 50]]], 1, 28);
        self::assertGreaterThan(0.05, FatigueOutcomes::extraVariation($own));
    }

    public function testOneWeekAnAdSteppedDownInIsNotReadAsNoise(): void
    {
        // Ad a halves from day 31 (inside its fifth week); every other week is exact: the median week has none.
        $history = self::history([
            ['a', static fn (int $d): array => [10000, $d > 30 ? 500 : 1000]],
            ['b', static fn (int $d): array => [10000, 1000]],
        ], 1, 56);
        self::assertSame(0.0, FatigueOutcomes::extraVariation($history));
    }

    public function testABusierDayVariesMoreBeyondCounting(): void
    {
        self::assertSame(1.0, FatigueOutcomes::dispersion(0.0, 500.0));
        self::assertEqualsWithDelta(6.0, FatigueOutcomes::dispersion(0.01, 500.0), 1e-12);
        self::assertEqualsWithDelta(1.5, FatigueOutcomes::dispersion(0.01, 50.0), 1e-12);
    }

    public function testEachDayIsLabelledFromTheFourteenDaysEitherSideAndOnlyWhereBothHaveSevenDays(): void
    {
        // Ad a falls by half from day 31; ad b holds. Days 1-60, so the last labelled day is 46.
        $history = self::history([
            ['a', static fn (int $d): array => [10000, $d > 30 ? 500 : 1000]],
            ['b', static fn (int $d): array => [10000, 1000]],
        ], 1, 60);
        $out = FatigueOutcomes::label($history, 1, 60);
        self::assertSame(0.0, $out['extra_variation']);
        $days = array_keys($out['labels']);
        self::assertArrayNotHasKey('b', $out['labels'][6] ?? [], 'day 6 has 6 days before it');
        self::assertSame(7, $days[0], 'day 7 is the first with 7 days before it');
        self::assertSame(46, end($days));
        self::assertSame(FatigueOutcomes::STEADY, $out['labels'][10]['a']);
        self::assertSame(FatigueOutcomes::FELL, $out['labels'][30]['a']);
        self::assertSame(FatigueOutcomes::STEADY, $out['labels'][30]['b']);
        self::assertSame(FatigueOutcomes::STEADY, $out['labels'][46]['a'], 'both windows past the fall');
    }

    /**
     * @param list<array{0: string, 1: callable(int): array{0: int, 1: int}}> $ads name, each day's [exposures, events]
     */
    private static function history(array $ads, int $first, int $last): array
    {
        $out = [];
        foreach ($ads as [$name, $day]) {
            $rows = [];
            for ($d = $first; $d <= $last; $d++) {
                [$impr, $clicks] = $day($d);
                $rows[] = ['d' => $d, 'impr' => $impr, 'clicks' => $clicks];
            }
            $out[] = ['name' => $name, 'days' => $rows];
        }

        return ['ads' => $out, 'has_spend' => false, 'has_conv' => false, 'first' => $first, 'last' => $last];
    }
}
