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
        self::assertSame(FatigueOutcomes::FELL, FatigueOutcomes::test(300, 2000, 225, 2000, 1.0, 1.0));
        self::assertSame(FatigueOutcomes::UNCLEAR, FatigueOutcomes::test(300, 2000, 225, 2000, 1.0, 6.0));
    }

    public function testAFallNeedsMoreConfidenceThanASteadyDay(): void
    {
        self::assertSame(0.975, FatigueOutcomes::CONFIDENCE_FELL);
        self::assertSame(0.95, FatigueOutcomes::CONFIDENCE_STEADY);
        // 200 events falling to 150 is sure at 95% but not at 97.5%.
        self::assertSame(FatigueOutcomes::UNCLEAR, FatigueOutcomes::test(200, 2000, 150, 2000, 1.0, 1.0));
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

    public function testWearEveryAdSharesIsStillWear(): void
    {
        // Both ads lose 2% a day: against each other neither moved, against its own earlier level each fell.
        $wear = static fn (int $d): array => [10000, (int) round(1000 * exp(-0.02 * $d))];
        $out = FatigueOutcomes::label(self::history([['a', $wear], ['b', $wear]], 1, 60), 1, 60);
        foreach ([20, 30, 40] as $d) {
            self::assertSame(FatigueOutcomes::FELL, $out['labels'][$d]['a'], "day $d");
            self::assertSame(FatigueOutcomes::FELL, $out['labels'][$d]['b'], "day $d");
        }
    }

    public function testAFewDaysEveryAdSharedAreTakenOut(): void
    {
        // Days 31 to 37 every ad ran at 60%: read alone the two weeks after day 30 fell by a fifth, and the
        // part of the dip its own 15-day level does not absorb is read from the other ads, so it is no fall.
        $dip = static fn (int $d): array => [10000, $d >= 31 && $d <= 37 ? 600 : 1000];
        $out = FatigueOutcomes::label(self::history([['a', $dip], ['b', $dip], ['c', $dip]], 1, 60), 1, 60);
        foreach (['a', 'b', 'c'] as $name) {
            self::assertNotSame(FatigueOutcomes::FELL, $out['labels'][30][$name]);
            self::assertSame(FatigueOutcomes::STEADY, $out['labels'][45][$name], 'past the dip');
        }
        $lone = static fn (int $d): array => [10000, 1000];
        $alone = FatigueOutcomes::label(self::history([['a', $dip], ['b', $lone], ['c', $lone]], 1, 60), 1, 60);
        self::assertSame(FatigueOutcomes::FELL, $alone['labels'][30]['a'], 'the same dip in one ad alone is its own');
        $offsets = FatigueOutcomes::seasonOffsets(
            ['a' => self::rows($dip, 1, 60), 'b' => self::rows($dip, 1, 60)],
            0.0
        );
        self::assertLessThan(-0.2, $offsets['a'][34], 'the dip is read from the other ad');
        self::assertEqualsWithDelta(0.0, $offsets['a'][50], 0.05);
    }

    public function testAnAdMovedToHoursThatClickLessIsNotFellWhereItsHoursAreKnown(): void
    {
        // From day 31 ad a shows at hours that click 30% less, its rate at those hours unchanged.
        $moved = static fn (int $d): array => [10000, $d > 30 ? 700 : 1000];
        $steady = static fn (int $d): array => [10000, 1000];
        $history = self::history([['a', $moved], ['b', $steady], ['c', $steady]], 1, 60);
        self::assertSame(FatigueOutcomes::FELL, FatigueOutcomes::label($history, 1, 60)['labels'][30]['a'], 'read by its days');
        foreach ($history['ads'] as $k => $ad) {
            foreach ($ad['days'] as $j => $r) {
                $history['ads'][$k]['days'][$j]['mix'] = $ad['name'] === 'a' && $r['d'] > 30 ? 0.07 : 0.1;
            }
        }
        $out = FatigueOutcomes::label($history, 1, 60);
        self::assertSame(FatigueOutcomes::STEADY, $out['labels'][30]['a'], 'read by its hours');
        self::assertSame(0.0, $out['extra_variation'], 'the move is no noise');
        // Nor is it a swing the other ads shared: their offsets read it only by its days.
        $series = [];
        foreach ([false, true] as $byHours) {
            foreach (['a', 'b', 'c'] as $name) {
                for ($d = 1; $d <= 60; $d++) {
                    $later = $name === 'a' && $d > 30;
                    $series[$name][$d] = ['d' => $d, 'impr' => 1000000, 'clicks' => $later ? 70000 : 100000]
                        + ($byHours ? ['mix' => $later ? 0.07 : 0.1] : []);
                }
            }
            $offsets = FatigueOutcomes::seasonOffsets($series, 0.0);
            if ($byHours) {
                self::assertEqualsWithDelta(0.0, $offsets['b'][31], 1e-9);
            } else {
                self::assertLessThan(-0.05, $offsets['b'][31]);
            }
        }
        // Hours that change every other day, the clicks with them, are no extra variation read by the hours.
        $swinging = static fn (int $d): array => [100000, $d % 2 === 0 ? 7000 : 10000];
        $alternating = self::history([['a', $swinging], ['b', $steady], ['c', $steady]], 1, 60);
        self::assertGreaterThan(0.001, FatigueOutcomes::extraVariation($alternating));
        foreach ($alternating['ads'] as $k => $ad) {
            foreach ($ad['days'] as $j => $r) {
                $alternating['ads'][$k]['days'][$j]['mix'] = $ad['name'] === 'a' && $r['d'] % 2 === 0 ? 0.07 : 0.1;
            }
        }
        self::assertSame(0.0, FatigueOutcomes::extraVariation($alternating));
        // With the other ads read by their days, the two are added in one unit.
        foreach ([1, 2] as $k) {
            foreach (array_keys($alternating['ads'][$k]['days']) as $j) {
                unset($alternating['ads'][$k]['days'][$j]['mix']);
            }
        }
        self::assertEqualsWithDelta(0.0, FatigueOutcomes::extraVariation($alternating), 1e-6);
        // Every ad's hours swinging, out of step with the others': each ad's own weeks read by its hours.
        $own = static fn (int $shift): callable => static fn (int $d): array => [100000, ($d + $shift) % 3 === 0 ? 7000 : 10000];
        $each = self::history([['a', $own(0)], ['b', $own(1)], ['c', $own(2)]], 1, 60);
        self::assertGreaterThan(0.001, FatigueOutcomes::extraVariation($each));
        foreach ($each['ads'] as $k => $ad) {
            foreach ($ad['days'] as $j => $r) {
                $each['ads'][$k]['days'][$j]['mix'] = ($r['d'] + $k) % 3 === 0 ? 0.07 : 0.1;
            }
        }
        self::assertEqualsWithDelta(0.0, FatigueOutcomes::extraVariation($each), 1e-6);
        // One day without its hours: the ad is read by its days, as the model reads it.
        $history['ads'][0]['days'][5]['mix'] = null;
        self::assertFalse(FatigueOutcomes::hourly(array_column($history['ads'][0]['days'], null, 'd')));
        self::assertSame(FatigueOutcomes::FELL, FatigueOutcomes::label($history, 1, 60)['labels'][30]['a']);
    }

    public function testAnAdWithNoOtherToReadTheSharedSwingsFromIsUnclear(): void
    {
        $out = FatigueOutcomes::label(self::history([['a', static fn (int $d): array => [10000, $d > 30 ? 500 : 1000]]], 1, 60), 1, 60);
        self::assertNotSame([], $out['labels']);
        foreach ($out['labels'] as $d => $byAd) {
            self::assertSame(FatigueOutcomes::UNCLEAR, $byAd['a'], "day $d");
        }
    }

    /**
     * @param callable(int): array{0: int, 1: int} $day
     * @return array<int, array<string, int>>
     */
    private static function rows(callable $day, int $first, int $last): array
    {
        $rows = [];
        for ($d = $first; $d <= $last; $d++) {
            [$impr, $clicks] = $day($d);
            $rows[$d] = ['d' => $d, 'impr' => $impr, 'clicks' => $clicks];
        }

        return $rows;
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
