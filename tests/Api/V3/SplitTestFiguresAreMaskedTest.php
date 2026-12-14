<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\SplitTestsController;
use Api\V3\Support\CampaignFigures;
use PHPUnit\Framework\TestCase;
use Prosper202\Stats\Distributions;
use Prosper202\Stats\SplitTestAnalysis;

/**
 * A role without campaign data reads a split test with no count of visitors
 * or conversions, and with nothing such a count can be worked back from: the
 * figures that are a count in another form are left out, and the rest are
 * rounded to what the role needs to read the test (SplitTestAnalysis::masked()).
 * Until the versions have 30 conversions each between them, nothing read
 * from the counts is left at all.
 */
final class SplitTestFiguresAreMaskedTest extends TestCase
{
    /** Keys a masked answer may carry at full precision: settings, and shares of the test's own weights. */
    private const EXACT = ['split_share', 'days_run', 'confidence', 'mde', 'flat_band', 'draws'];

    /** @return array<string, mixed> */
    private static function equalTest(): array
    {
        return SplitTestAnalysis::analyze([
            ['name' => 'A', 'visitors' => 12345, 'conversions' => 371],
            ['name' => 'B', 'visitors' => 12345, 'conversions' => 420],
        ], ['days' => 20]);
    }

    /** @return list<array<string, mixed>> */
    private static function analyses(): array
    {
        return [
            self::equalTest(),
            SplitTestAnalysis::analyze([
                ['name' => 'A', 'visitors' => 4000, 'conversions' => 200, 'revenue' => 900.0, 'revenue_squares' => 9000.0],
                ['name' => 'B', 'visitors' => 4100, 'conversions' => 240, 'revenue' => 1100.0, 'revenue_squares' => 11000.0],
            ], ['days' => 10, 'visitors_per_day' => 300]),
            SplitTestAnalysis::analyze([
                ['name' => 'A', 'visitors' => 9000, 'conversions' => 270],
                ['name' => 'B', 'visitors' => 1000, 'conversions' => 41],
                ['name' => 'C', 'visitors' => 1000, 'conversions' => 25],
            ], ['days' => 4, 'weights' => [90, 5, 5]]),
            SplitTestAnalysis::analyze([
                ['name' => 'A', 'visitors' => 300, 'conversions' => 2],
                ['name' => 'B', 'visitors' => 310, 'conversions' => 9],
            ], ['days' => 9]),
            // An adaptive test (Maxx's results): its own split, no sample ratio.
            SplitTestAnalysis::analyze([
                ['name' => 'A', 'visitors' => 2100, 'conversions' => 63],
                ['name' => 'B', 'visitors' => 6900, 'conversions' => 262],
                ['name' => 'C', 'visitors' => 400, 'conversions' => 9],
            ], ['days' => 12.5, 'adaptive' => true, 'visitors_per_day_each' => [150, 520, 12]]),
        ];
    }

    public function testEveryVisitorOrConversionCountIsMasked(): void
    {
        $keys = [];
        $walk = static function (array $node) use (&$walk, &$keys): void {
            foreach ($node as $key => $value) {
                if (is_string($key)) {
                    $keys[$key] = true;
                }
                if (is_array($value)) {
                    $walk($value);
                }
            }
        };
        foreach (self::analyses() as $analysis) {
            self::assertArrayNotHasKey('problems', $analysis);
            $walk($analysis);
        }

        $counts = array_values(array_filter(
            array_keys($keys),
            static fn (string $key): bool => preg_match('/visitors|conversions|revenue$/', $key) === 1
        ));
        self::assertContains('visitors_needed_per_version', $counts, 'the walk reads the plan');
        self::assertSame([], array_values(array_diff($counts, CampaignFigures::SPLIT_TEST)));
    }

    /**
     * Every number the masked answer keeps is at the precision masked()
     * gives it, or is one of the settings: a figure added to the analysis
     * later is refused here until it is masked or listed.
     */
    public function testEveryFigureLeftIsRoundedToWhatTheRoleNeeds(): void
    {
        foreach (self::analyses() as $i => $analysis) {
            $masked = self::asTheRoleReadsIt($analysis);
            $walk = static function (array $node, string $path) use (&$walk, $i): void {
                foreach ($node as $key => $value) {
                    $at = "case $i: $path.$key";
                    if (is_array($value)) {
                        $walk($value, "$path.$key");
                        continue;
                    }
                    if (!is_int($value) && !is_float($value)) {
                        continue;
                    }
                    if (in_array($key, self::EXACT, true)) {
                        continue;
                    }
                    $places = match (true) {
                        $key === 'conversion_rate' => 4,
                        str_starts_with((string) $key, 'chance'),
                        str_starts_with((string) $key, 'lift'),
                        $key === 'observed_lift',
                        $key === 'observed_lift_to_call',
                        str_starts_with((string) $key, 'sequential_lift') => 2,
                        default => null,
                    };
                    $figures = match (true) {
                        str_starts_with((string) $key, 'expected_loss'), $key === 'revenue_per_visitor', $key === 'p_value' => 2,
                        str_starts_with((string) $key, 'more_days') => 1,
                        default => null,
                    };
                    self::assertTrue($places !== null || $figures !== null, "$at keeps a figure no rule rounds: mask it or list it");
                    $x = (float) $value;
                    $want = $places !== null ? round($x, $places)
                        : ($x == 0.0 ? 0.0 : round($x, $figures - 1 - (int) floor(log10(abs($x)))));
                    self::assertSame($want, $x, "$at is rounded");
                }
            };
            $walk($masked['data']['analysis'], 'analysis');
        }
    }

    /**
     * The formulas a count was worked back by, run on the full answer and on
     * the masked one, for each test: from the full answer each gives the
     * count; from the masked one the figures they need are gone, a rate is no
     * longer the exact fraction, and for a test of some size the chance read
     * back through the model itself leaves a range more than 10% wide.
     * A test short of the floor keeps no rate or chance at all
     * (testBelowTheFloorNothingReadFromTheCountsIsLeft).
     */
    public function testNoCountCanBeWorkedBackFromWhatIsLeft(): void
    {
        $fromZ = static function (float $z, float $rateA, float $rateB, float $shareA): float {
            $pooled = $shareA * $rateA + (1 - $shareA) * $rateB;

            return $pooled * (1 - $pooled) * (1 / $shareA + 1 / (1 - $shareA)) * $z * $z / (($rateB - $rateA) * ($rateB - $rateA));
        };
        $read = 0;
        foreach (self::analyses() as $i => $full) {
            if (SplitTestAnalysis::shortOfConversions(array_column($full['versions'], 'conversions'))) {
                continue;
            }
            $read++;
            $masked = self::asTheRoleReadsIt($full)['data']['analysis'];
            [$a, $b] = $full['versions'];
            $total = $a['visitors'] + $b['visitors'];
            $shareA = $a['visitors'] / $total;
            self::assertSame($a['visitors'], self::denominator($a['conversion_rate']) * intdiv($a['visitors'], self::denominator($a['conversion_rate'])), "case $i");

            [$ma, $mb] = $masked['versions'];
            if (($full['settings']['adaptive'] ?? false) === true) {
                // An adaptive test has no z, p-values or chi-square to begin with, and masking adds none.
                foreach (['z', 'p_value', 'p_value_holm', 'expected_visitors'] as $key) {
                    self::assertArrayNotHasKey($key, $mb, "case $i: $key");
                }
                self::assertArrayNotHasKey('sample_ratio', $masked, "case $i");
            } else {
                self::assertEqualsWithDelta($total, $fromZ($b['z'], $a['conversion_rate'], $b['conversion_rate'], $shareA), 0.5, "case $i");
                foreach (['z', 'p_value', 'p_value_holm'] as $key) {
                    self::assertNull($mb[$key], "case $i: $key");
                }
                self::assertNull($masked['sample_ratio']['chi_square'], "case $i");
            }
            self::assertNull($masked['plan']['detectable_lift_now'], "case $i");
            self::assertNull($masked['plan']['visitors_per_day'], "case $i");
            foreach ($masked['versions'] as $v) {
                self::assertLessThan(10001, self::denominator($v['conversion_rate']), "case $i: the rate is no exact fraction of the count");
            }
        }
        self::assertSame(4, $read, 'the tests at or above the floor are read');

        // The model itself, run on every count the masked rates allow (the
        // conversions each rate rounds from): the masked chance it gives
        // back fits a range of counts more than 10% wide around the real one.
        $full = self::equalTest();
        $masked = self::asTheRoleReadsIt($full)['data']['analysis'];
        [$ma, $mb] = $masked['versions'];
        $chance = static fn (int $n, int $a, int $b): float => SplitTestAnalysis::analyze([
            ['name' => 'A', 'visitors' => $n, 'conversions' => $a],
            ['name' => 'B', 'visitors' => $n, 'conversions' => $b],
        ], ['days' => 20, 'draws' => 1000])['versions'][1]['chance_beats_control'];
        $fits = [];
        for ($n = 8000; $n <= 25000; $n += 50) {
            $a = [
                (int) ceil(($ma['conversion_rate'] - 0.00005) * $n),
                (int) floor(($ma['conversion_rate'] + 0.00005) * $n - 1e-9),
            ];
            $b = [
                (int) ceil(($mb['conversion_rate'] - 0.00005) * $n),
                (int) floor(($mb['conversion_rate'] + 0.00005) * $n - 1e-9),
            ];
            if ($a[0] > $a[1] || $b[0] > $b[1]) {
                continue;
            }
            // The chance grows with B's conversions over A's, so the extremes bound it.
            $shown = $mb['chance_beats_control'];
            if ($chance($n, $a[1], $b[0]) < $shown + 0.005 && $chance($n, $a[0], $b[1]) >= $shown - 0.005) {
                $fits[] = $n;
            }
        }
        self::assertNotSame([], $fits);
        self::assertLessThanOrEqual(12345, min($fits));
        self::assertGreaterThanOrEqual(12345, max($fits));
        self::assertGreaterThan(1.1, max($fits) / min($fits));
        // The lift's interval narrows as one over the square root of the count.
        $width = $mb['lift_high'] - $mb['lift_low'];
        self::assertGreaterThan(1.1, (($width + 0.01) / ($width - 0.01)) ** 2);
        // Days left with the days run give the pace, so they keep one figure.
        $days = $full['plan']['more_days'];
        self::assertSame((int) round($days, -((int) floor(log10($days)))), $masked['plan']['more_days']);
        self::assertNotSame($full['plan']['more_days'], $masked['plan']['more_days']);
    }

    public function testTheMaskedSentenceSaysNothingOfConversionsShort(): void
    {
        // At the floor between them, with one version short of 30 of its own.
        $uneven = SplitTestAnalysis::analyze([
            ['name' => 'A', 'visitors' => 2000, 'conversions' => 25],
            ['name' => 'B', 'visitors' => 2000, 'conversions' => 40],
        ], ['days' => 10]);
        $below = SplitTestAnalysis::analyze([
            ['name' => 'A', 'visitors' => 1000, 'conversions' => 0],
            ['name' => 'B', 'visitors' => 1000, 'conversions' => 25],
        ], ['days' => 10]);
        self::assertContains('few_conversions', $uneven['warnings']);
        self::assertContains('few_conversions', $below['verdict']['held_by']);
        foreach ([SplitTestAnalysis::masked($uneven), SplitTestAnalysis::masked($below)] as $masked) {
            self::assertNotContains('few_conversions', $masked['warnings']);
            self::assertNotContains('few_conversions', $masked['verdict']['held_by']);
            self::assertStringNotContainsString('conversions', $masked['verdict']['summary']);
        }
        $masked = SplitTestAnalysis::masked($below);
        self::assertNull($masked['verdict']['held'], 'the call the numbers lean to names the leader');
        self::assertSame(['sample_size'], $masked['verdict']['held_by']);
    }

    /**
     * Short of the floor (30 conversions for each version, between them), a
     * rate or a chance pins a small test's counts (two conversions at 0.67%
     * are 300 visitors), so the role reads nothing taken from the counts:
     * no number but the settings and the weights' shares, no leader, and an
     * answer that is the same for any counts short of the floor and any
     * setting a search could sweep.
     */
    public function testBelowTheFloorNothingReadFromTheCountsIsLeft(): void
    {
        $small = static fn (array $options = []): array => SplitTestAnalysis::analyze([
            ['name' => 'A', 'visitors' => 300, 'conversions' => 2],
            ['name' => 'B', 'visitors' => 310, 'conversions' => 9],
        ], ['days' => 9, ...$options]);
        $full = $small();
        self::assertSame('B', $full['verdict']['best']);
        self::assertNotNull($full['versions'][1]['conversion_rate']);
        $masked = self::asTheRoleReadsIt($full)['data']['analysis'];

        $numbers = [];
        $walk = static function (array $node, string $path) use (&$walk, &$numbers): void {
            foreach ($node as $key => $value) {
                if (is_array($value)) {
                    $walk($value, "$path.$key");
                } elseif ((is_int($value) || is_float($value)) && !in_array($key, self::EXACT, true)) {
                    $numbers[] = "$path.$key";
                }
            }
        };
        $walk($masked, 'analysis');
        self::assertSame([], $numbers);
        foreach ($masked['versions'] as $v) {
            self::assertNull($v['conversion_rate']);
            self::assertNull($v['chance_best']);
            self::assertNull($v['expected_loss']);
        }
        self::assertNull($masked['versions'][1]['lift']);
        self::assertNull($masked['versions'][1]['chance_beats_control']);
        self::assertSame('running', $masked['verdict']['kind']);
        self::assertNull($masked['verdict']['best']);
        self::assertNull($masked['verdict']['held']);
        self::assertNull($masked['sample_ratio']['furthest_off']);
        self::assertArrayNotHasKey('revenue_per_visitor', $masked);
        self::assertStringStartsWith('Too early to call', $masked['verdict']['summary']);
        foreach (['A', 'B', '%'] as $said) {
            self::assertStringNotContainsString($said, $masked['verdict']['summary']);
        }

        $without = static function (array $a): array {
            unset($a['settings'], $a['plan']['mde']);

            return $a;
        };
        $other = self::asTheRoleReadsIt(SplitTestAnalysis::analyze([
            ['name' => 'A', 'visitors' => 5000, 'conversions' => 30],
            ['name' => 'B', 'visitors' => 4900, 'conversions' => 29],
        ], ['days' => 9]))['data']['analysis'];
        self::assertSame($without($masked), $without($other), 'any counts short of the floor read the same');
        foreach ([['mde' => 0.01], ['mde' => 5.0], ['confidence' => 0.6], ['confidence' => 0.99]] as $setting) {
            $swept = self::asTheRoleReadsIt($small($setting))['data']['analysis'];
            self::assertSame($without($masked), $without($swept), json_encode($setting) ?: '');
        }
        // With revenue the same holds, and the whole answer the route sends carries no count.
        $answer = SplitTestsController::asSeenBy(['data' => [
            'versions' => [['name' => 'A', 'visitors' => 300, 'conversions' => 2, 'revenue' => 40.0]],
            'clicks_outside_test' => 7,
            'analysis' => SplitTestAnalysis::analyze([
                ['name' => 'A', 'visitors' => 300, 'conversions' => 2, 'revenue' => 40.0, 'revenue_squares' => 800.0],
                ['name' => 'B', 'visitors' => 310, 'conversions' => 9, 'revenue' => 180.0, 'revenue_squares' => 3600.0],
            ], ['days' => 9]),
        ]], false);
        self::assertSame($without($masked), $without($answer['data']['analysis']));
        self::assertNull($answer['data']['versions'][0]['visitors']);
        self::assertNull($answer['data']['versions'][0]['conversions']);
        self::assertNull($answer['data']['versions'][0]['revenue']);
        self::assertNull($answer['data']['clicks_outside_test']);
        self::assertTrue($answer['masked']);

        $srm = SplitTestAnalysis::masked(SplitTestAnalysis::analyze([
            ['name' => 'Alpha', 'visitors' => 1000, 'conversions' => 10],
            ['name' => 'Beta', 'visitors' => 500, 'conversions' => 10],
        ], ['days' => 9]));
        self::assertSame('srm', $srm['verdict']['kind']);
        self::assertTrue($srm['sample_ratio']['mismatch']);
        self::assertNull($srm['sample_ratio']['p_value']);
        self::assertNull($srm['sample_ratio']['furthest_off']);
        foreach (['Alpha', 'Beta', 'p ='] as $said) {
            self::assertStringNotContainsString($said, $srm['verdict']['summary']);
        }
    }

    /** The floor is 30 conversions for each tested version, between them, and from it the rounded figures are read. */
    public function testFromTheFloorTheRoundedFiguresAreRead(): void
    {
        foreach ([[[30, 29], [30, 30]], [[30, 30, 29], [30, 30, 30]]] as [$short, $enough]) {
            $read = static fn (array $conversions): array => self::asTheRoleReadsIt(SplitTestAnalysis::analyze(
                array_map(
                    static fn (int $c, int $i): array => ['name' => "V$i", 'visitors' => 2000 + 100 * $i,
                        'conversions' => $c],
                    $conversions,
                    array_keys($conversions)
                ),
                ['days' => 9]
            ))['data']['analysis'];
            $under = $read($short);
            $at = $read($enough);
            $n = count($enough) . ' versions, ';
            self::assertNull($under['versions'][0]['conversion_rate'], $n . array_sum($short) . ' conversions');
            self::assertNull($under['verdict']['best'], $n . array_sum($short) . ' conversions');
            foreach ($at['versions'] as $v) {
                self::assertNotNull($v['conversion_rate'], $n . array_sum($enough) . ' conversions');
                self::assertSame(round($v['conversion_rate'], 4), $v['conversion_rate']);
                self::assertNotNull($v['chance_best']);
                self::assertSame(round($v['chance_best'], 2), $v['chance_best']);
            }
            self::assertNotNull($at['versions'][1]['lift']);
            self::assertNotNull($at['verdict']['best']);
        }
    }

    /** A role with campaign data reads the answer as it is, short of the floor too. */
    public function testTheFullRoleSeesEverything(): void
    {
        $analysis = SplitTestAnalysis::analyze([
            ['name' => 'A', 'visitors' => 3000, 'conversions' => 5],
            ['name' => 'B', 'visitors' => 3000, 'conversions' => 40],
        ], ['days' => 9]);
        $answer = ['data' => [
            'versions' => [['name' => 'A', 'visitors' => 3000, 'conversions' => 5, 'revenue' => 0.0]],
            'analysis' => $analysis,
        ]];
        self::assertSame($answer, SplitTestsController::asSeenBy($answer, true));
        self::assertSame(5 / 3000, $analysis['versions'][0]['conversion_rate']);
        self::assertSame('winner', $analysis['verdict']['held']);
    }

    /**
     * @param array<string, mixed> $analysis
     * @return array<string, mixed>
     */
    private static function asTheRoleReadsIt(array $analysis): array
    {
        return CampaignFigures::mask(
            SplitTestsController::asSeenBy(['data' => ['analysis' => $analysis]], false),
            CampaignFigures::SPLIT_TEST
        );
    }

    /** The smallest denominator of a fraction equal to $x to 12 places (continued fractions). */
    private static function denominator(float $x): int
    {
        [$h0, $h1, $k0, $k1] = [0, 1, 1, 0];
        $r = $x;
        for ($i = 0; $i < 40; $i++) {
            $a = (int) floor($r);
            [$h0, $h1] = [$h1, $a * $h1 + $h0];
            [$k0, $k1] = [$k1, $a * $k1 + $k0];
            if (abs($x - $h1 / $k1) < 1e-12 || $r == $a) {
                return $k1;
            }
            $r = 1 / ($r - $a);
        }

        return $k1;
    }
}
