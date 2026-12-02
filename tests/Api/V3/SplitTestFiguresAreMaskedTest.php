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
 */
final class SplitTestFiguresAreMaskedTest extends TestCase
{
    /** Keys a masked answer may carry at full precision: settings, and shares of the test's own weights. */
    private const EXACT = ['split_share', 'days_run', 'confidence', 'mde', 'draws'];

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
                        str_starts_with((string) $key, 'chance'), str_starts_with((string) $key, 'lift'), str_starts_with((string) $key, 'observed_lift') => 2,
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
     * longer the exact fraction, and for a test of some size the chance that
     * stands in for the statistic leaves a range wider than 5% either side.
     * (The rates and chances left say a small test's size more closely: two
     * conversions at 0.67% are about 300 visitors, as the rate alone says in
     * the reports the role reads.)
     */
    public function testNoCountCanBeWorkedBackFromWhatIsLeft(): void
    {
        $fromZ = static function (float $z, float $rateA, float $rateB, float $shareA): float {
            $pooled = $shareA * $rateA + (1 - $shareA) * $rateB;

            return $pooled * (1 - $pooled) * (1 / $shareA + 1 / (1 - $shareA)) * $z * $z / (($rateB - $rateA) * ($rateB - $rateA));
        };
        foreach (self::analyses() as $i => $full) {
            $masked = self::asTheRoleReadsIt($full)['data']['analysis'];
            [$a, $b] = $full['versions'];
            $total = $a['visitors'] + $b['visitors'];
            $shareA = $a['visitors'] / $total;
            self::assertEqualsWithDelta($total, $fromZ($b['z'], $a['conversion_rate'], $b['conversion_rate'], $shareA), 0.5, "case $i");
            self::assertSame($a['visitors'], self::denominator($a['conversion_rate']) * intdiv($a['visitors'], self::denominator($a['conversion_rate'])), "case $i");

            [$ma, $mb] = $masked['versions'];
            foreach (['z', 'p_value', 'p_value_holm'] as $key) {
                self::assertNull($mb[$key], "case $i: $key");
            }
            self::assertNull($masked['sample_ratio']['chi_square'], "case $i");
            self::assertNull($masked['plan']['detectable_lift_now'], "case $i");
            self::assertNull($masked['plan']['visitors_per_day'], "case $i");
            foreach ($masked['versions'] as $v) {
                self::assertLessThan(10001, self::denominator($v['conversion_rate']), "case $i: the rate is no exact fraction of the count");
            }
        }

        $full = self::equalTest();
        $masked = self::asTheRoleReadsIt($full)['data']['analysis'];
        [$ma, $mb] = $masked['versions'];
        $estimates = [];
        foreach ([-0.005, 0.005] as $dc) {
            foreach ([-0.00005, 0.00005] as $dr) {
                $z = Distributions::inverseNormalCdf($mb['chance_beats_control'] + $dc);
                $estimates[] = $fromZ($z, $ma['conversion_rate'] - $dr, $mb['conversion_rate'] + $dr, 0.5);
            }
        }
        self::assertLessThan(0.95 * 24690, min($estimates));
        self::assertGreaterThan(1.05 * 24690, max($estimates));
        // The lift's interval narrows as one over the square root of the count.
        $width = $mb['lift_high'] - $mb['lift_low'];
        self::assertGreaterThan(1.1, (($width + 0.01) / ($width - 0.01)) ** 2);
        // Days left with the days run give the pace, so they keep one figure.
        self::assertSame(50, $masked['plan']['more_days_to_call']);
        self::assertNotSame($full['plan']['more_days_to_call'], $masked['plan']['more_days_to_call']);
    }

    public function testTheMaskedSentenceSaysNothingOfConversionsShort(): void
    {
        $held = SplitTestAnalysis::analyze([
            ['name' => 'A', 'visitors' => 2000, 'conversions' => 25],
            ['name' => 'B', 'visitors' => 2000, 'conversions' => 31],
        ], ['days' => 10]);
        $heldMasked = SplitTestAnalysis::masked(SplitTestAnalysis::analyze([
            ['name' => 'A', 'visitors' => 1000, 'conversions' => 0],
            ['name' => 'B', 'visitors' => 1000, 'conversions' => 25],
        ], ['days' => 10]));
        self::assertContains('few_conversions', $held['warnings']);
        foreach ([SplitTestAnalysis::masked($held), $heldMasked] as $masked) {
            self::assertNotContains('few_conversions', $masked['warnings']);
            self::assertNotContains('few_conversions', $masked['verdict']['held_by']);
            self::assertStringNotContainsString('conversions', $masked['verdict']['summary']);
        }
        self::assertSame('winner', $heldMasked['verdict']['held']);
        self::assertSame(['sample_size'], $heldMasked['verdict']['held_by']);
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
