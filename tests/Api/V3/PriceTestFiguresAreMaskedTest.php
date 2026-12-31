<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\PriceTestsController;
use Api\V3\Support\CampaignFigures;
use PHPUnit\Framework\TestCase;
use Prosper202\Stats\PriceTestAnalysis;

/**
 * A role without campaign data reads a price test as it reads a split test
 * (SplitTestFiguresAreMaskedTest): no count of visitors, buyers or refunds,
 * nothing such a count can be worked back from, and, until the prices have
 * 30 buyers each between them, nothing read from the counts at all
 * (PriceTestAnalysis::masked(), PriceTestsController::asSeenBy()).
 */
final class PriceTestFiguresAreMaskedTest extends TestCase
{
    /** Keys a masked answer may carry at full precision: the settings, which no count is read from. */
    private const EXACT = ['confidence', 'tolerance', 'cost_per_sale', 'draws', 'mde', 'days', 'refund_rate'];

    /**
     * @param list<array{0: string, 1: float, 2: int, 3: int, 4?: int|null, 5?: float|null}> $rows name, price, visitors, buyers, refunds, refund_each
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private static function analysis(array $rows, array $options = []): array
    {
        return PriceTestAnalysis::analyze(array_map(static fn (array $r): array => [
            'name' => $r[0], 'price' => $r[1], 'visitors' => $r[2], 'buyers' => $r[3],
            'refunds' => $r[4] ?? null, 'refund_each' => $r[5] ?? null,
        ], $rows), ['draws' => 10000, ...$options]);
    }

    /** @return list<array<string, mixed>> */
    private static function analyses(): array
    {
        return [
            self::analysis([['A', 29.0, 4123, 151, 7, 25.5], ['B', 39.0, 4077, 98, 3, 39.0]], ['monthly_visitors' => 9000.0, 'visitors_per_day' => 300.0]),
            self::analysis([['A', 29.0, 2000, 41], ['B', 33.333333, 2010, 38], ['C', 39.0, 1990, 31]], ['visitors_per_day' => 1200.0]),
            self::analysis([['A', 19.0, 1200, 40], ['B', 49.0, 1230, 22]], ['cost_per_sale' => 4.5]),
            self::analysis([['A', 29.0, 300, 3, 1, 29.0], ['B', 39.0, 310, 9, 0]]),
        ];
    }

    public function testEveryCountIsMasked(): void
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
            static fn (string $key): bool => preg_match('/visitors$|^buyers$|^refunds$|^revenue$|^refunded$|_per_month$|more_visitors|visitors_needed/', $key) === 1
        ));
        self::assertContains('more_visitors_per_price', $counts, 'the walk reads what more traffic is needed');
        self::assertContains('visitors_needed_per_price', $counts, 'the walk reads the traffic the plan sizes');
        self::assertSame([], array_values(array_diff($counts, CampaignFigures::PRICE_TEST)));
    }

    /**
     * Every number the masked answer keeps is at the precision masked()
     * gives it, or is a setting: a figure added to the analysis later is
     * refused here until it is masked or listed.
     */
    public function testEveryFigureLeftIsRoundedToWhatTheRoleNeeds(): void
    {
        $rounded = 0;
        foreach (self::analyses() as $i => $analysis) {
            $masked = self::asTheRoleReadsIt($analysis)['data']['analysis'];
            $walk = static function (array $node, string $path) use (&$walk, $i): void {
                foreach ($node as $key => $value) {
                    $at = "case $i: $path.$key";
                    if (is_array($value)) {
                        $walk($value, "$path.$key");
                        continue;
                    }
                    if ((!is_int($value) && !is_float($value)) || in_array($key, self::EXACT, true)) {
                        continue;
                    }
                    $places = match (true) {
                        str_starts_with((string) $key, 'buyer_rate') && $key !== 'buyer_rate_change' => 4,
                        in_array($key, ['price', 'refund_each', 'per_sale', 'refund_share', 'chance_best', 'price_change', 'buyer_rate_change', 'sequential_p'], true) => 2,
                        default => null,
                    };
                    $figures = match (true) {
                        str_starts_with((string) $key, 'revenue_per_visitor'), $key === 'expected_loss' => 2,
                        $key === 'more_days' => 1,
                        default => null,
                    };
                    self::assertTrue($places !== null || $figures !== null, "$at keeps a figure no rule rounds: mask it or list it");
                    $x = (float) $value;
                    $want = $places !== null ? round($x, $places)
                        : ($x == 0.0 ? 0.0 : round($x, $figures - 1 - (int) floor(log10(abs($x)))));
                    self::assertSame($want, $x, "$at is rounded");
                }
            };
            $walk($masked, 'analysis');
            if ($masked['verdict']['sequential_p'] !== null) {
                // A p-value is never rounded down to look surer than it is.
                self::assertGreaterThanOrEqual($analysis['verdict']['sequential_p'], $masked['verdict']['sequential_p'], "case $i");
                $rounded++;
            }
        }
        self::assertGreaterThan(0, $rounded, 'a case reads a p-value');
    }

    /**
     * A buyer rate pins its counts when it is the exact fraction (151 of
     * 4,123); the masked one is no fraction of a count that size, and a
     * price worked out from the revenue (what 3 buyers paid, 33.333333) is
     * kept to the cent.
     */
    public function testNoCountCanBeWorkedBackFromWhatIsLeft(): void
    {
        [$first, $second] = self::analyses();
        self::assertSame(151 / 4123, $first['prices'][0]['buyer_rate']);
        $masked = self::asTheRoleReadsIt($first)['data']['analysis'];
        foreach ($masked['prices'] as $p) {
            self::assertNotNull($p['buyer_rate']);
            self::assertLessThan(10001, self::denominator($p['buyer_rate']));
            self::assertNull($p['visitors']);
            self::assertNull($p['buyers']);
            self::assertNull($p['refunds']);
            self::assertNull($p['loss_per_month']);
        }
        self::assertSame(0.05, $masked['prices'][0]['refund_share']);
        self::assertSame(25.5, $masked['prices'][0]['refund_each']);
        self::assertNull($masked['settings']['monthly_visitors']);
        self::assertNull($masked['settings']['visitors_per_day']);
        self::assertSame(33.33, self::asTheRoleReadsIt($second)['data']['analysis']['prices'][1]['price']);
    }

    public function testAnOpenTestSaysWhatItWaitsForWithoutTheTraffic(): void
    {
        $full = self::analyses()[1];
        self::assertSame('open', $full['verdict']['kind']);
        self::assertIsInt($full['plan']['more_visitors']);
        self::assertIsInt($full['plan']['more_days']);
        $masked = self::asTheRoleReadsIt($full)['data']['analysis'];
        self::assertNull($masked['plan']['visitors_needed_per_price']);
        self::assertNull($masked['plan']['more_visitors']);
        self::assertNull($masked['plan']['more_visitors_per_price']);
        $days = $masked['plan']['more_days'];
        self::assertSame((int) round($full['plan']['more_days'], -(int) floor(log10($full['plan']['more_days']))), $days);
        self::assertStringContainsString(number_format($days) . ' more days', $masked['verdict']['summary']);
        self::assertNotNull($masked['verdict']['pick']);
    }

    public function testTheMaskedAnswerSaysNothingOfPricesShortOfSales(): void
    {
        // At the floor between them, with one price short of 10 of its own.
        $uneven = self::analysis([['A', 29.0, 2000, 52], ['B', 39.0, 2000, 8]]);
        self::assertSame(['B'], $uneven['few_sales']);
        self::assertContains('few_sales', $uneven['warnings']);
        $masked = PriceTestAnalysis::masked($uneven);
        self::assertSame([], $masked['few_sales']);
        self::assertNotContains('few_sales', $masked['warnings']);
        self::assertNotNull($masked['verdict']['pick']);
    }

    /**
     * Short of the floor (30 buyers for each price, between them), a rate or
     * a chance pins a small test's counts, so the role reads nothing taken
     * from them: no number but the prices, what a refund gave back and the
     * settings, no pick, and an answer that is the same for any counts short
     * of the floor.
     */
    public function testBelowTheFloorNothingReadFromTheCountsIsLeft(): void
    {
        $small = self::analyses()[3];
        self::assertSame('B', $small['verdict']['pick']);
        $masked = self::asTheRoleReadsIt($small)['data']['analysis'];

        $numbers = [];
        $walk = static function (array $node, string $path) use (&$walk, &$numbers): void {
            foreach ($node as $key => $value) {
                if (is_array($value)) {
                    $walk($value, "$path.$key");
                } elseif ((is_int($value) || is_float($value)) && !in_array($key, [...self::EXACT, 'price', 'refund_each', 'price_change'], true)) {
                    $numbers[] = "$path.$key";
                }
            }
        };
        $walk($masked, 'analysis');
        self::assertSame([], $numbers);
        foreach ($masked['prices'] as $p) {
            foreach (['buyer_rate', 'refund_share', 'per_sale', 'revenue_per_visitor', 'revenue_per_visitor_seen', 'chance_best', 'expected_loss'] as $key) {
                self::assertNull($p[$key], $key);
            }
        }
        self::assertNull($masked['prices'][1]['vs_previous']['buyer_rate_change']);
        self::assertSame(['kind' => 'open', 'pick' => null, 'price' => null, 'held' => null, 'held_by' => [], 'sequential_p' => null], array_diff_key($masked['verdict'], ['summary' => 1]));
        self::assertNull($masked['plan']);
        self::assertStringStartsWith('Too early to call', $masked['verdict']['summary']);
        foreach (['A', 'B', '%'] as $said) {
            self::assertStringNotContainsString($said, $masked['verdict']['summary']);
        }

        $other = self::asTheRoleReadsIt(self::analysis([['A', 29.0, 5000, 30, 1, 29.0], ['B', 39.0, 4900, 29, 0]]))['data']['analysis'];
        self::assertSame($masked, $other, 'any counts short of the floor read the same');
    }

    /** The floor is 30 buyers for each price, between them, and from it the rounded figures are read. */
    public function testFromTheFloorTheRoundedFiguresAreRead(): void
    {
        foreach ([[[30, 29], [30, 30]], [[30, 30, 29], [30, 30, 30]]] as [$short, $enough]) {
            $read = static fn (array $buyers): array => self::asTheRoleReadsIt(self::analysis(array_map(
                static fn (int $c, int $i): array => ["P$i", 20.0 + 10 * $i, 2000 + 100 * $i, $c],
                $buyers,
                array_keys($buyers)
            )))['data']['analysis'];
            $under = $read($short);
            $at = $read($enough);
            $n = count($enough) . ' prices, ';
            self::assertNull($under['prices'][0]['buyer_rate'], $n . array_sum($short) . ' buyers');
            self::assertNull($under['verdict']['pick'], $n . array_sum($short) . ' buyers');
            foreach ($at['prices'] as $p) {
                self::assertNotNull($p['buyer_rate'], $n . array_sum($enough) . ' buyers');
                self::assertNotNull($p['chance_best']);
                self::assertNotNull($p['revenue_per_visitor']);
            }
            self::assertNotNull($at['verdict']['pick']);
        }
    }

    /**
     * A segment is read as the whole test is: rounded, and nothing read from
     * its counts while it, or the whole test, is short of the floor.
     */
    public function testSegmentsAreMaskedAsTheTestIs(): void
    {
        $full = self::analyses()[0];
        $segment = static function (string $name, int $buyersA, int $buyersB): array {
            $result = self::analysis([['A', 29.0, 2000, $buyersA], ['B', 39.0, 2000, $buyersB]]);

            return [
                'id' => $name, 'name' => $name, 'visitors' => 4000,
                'versions' => [
                    ['name' => 'A', 'visitors' => 2000, 'buyers' => $buyersA, 'refunds' => 0],
                    ['name' => 'B', 'visitors' => 2000, 'buyers' => $buyersB, 'refunds' => 0],
                ],
                'verdict' => $result['verdict'],
                'prices' => array_map(static fn (array $p): array => array_intersect_key($p, array_flip([
                    'name', 'buyer_rate', 'revenue_per_visitor', 'revenue_per_visitor_low', 'revenue_per_visitor_high',
                    'chance_best', 'expected_loss',
                ])), $result['prices']),
                'differs' => true,
                'problems' => [],
                'warnings' => [],
            ];
        };
        $answer = static fn (array $analysis): array => PriceTestsController::asSeenBy(['data' => [
            'versions' => [['name' => 'A', 'visitors' => 4123, 'buyers' => 151, 'revenue' => 4000.0, 'refunds' => 7, 'refunded' => 178.5, 'price' => 33.333333]],
            'analysis' => $analysis,
            'segments' => ['by' => 'country', 'rows' => [$segment('US', 60, 50), $segment('CA', 20, 9)], 'more' => 0],
        ]], false);

        $read = $answer($full);
        self::assertTrue($read['masked']);
        self::assertNull($read['data']['versions'][0]['buyers']);
        self::assertNull($read['data']['versions'][0]['refunded']);
        self::assertSame(33.33, $read['data']['versions'][0]['price'], 'a price worked out from the revenue is kept to the cent');
        [$us, $ca] = $read['data']['segments']['rows'];
        self::assertNull($us['visitors']);
        self::assertNull($us['versions'][0]['buyers']);
        self::assertNotNull($us['verdict']['pick']);
        self::assertTrue($us['differs']);
        foreach ($us['prices'] as $p) {
            self::assertSame(round($p['buyer_rate'], 4), $p['buyer_rate']);
            self::assertLessThanOrEqual(0.99, $p['chance_best']);
        }
        self::assertMatchesRegularExpression('/ \d{1,3}% chance/', $us['verdict']['summary'], 'the sentence names the rounded chance');
        self::assertNull($ca['verdict']['pick']);
        self::assertFalse($ca['differs']);
        self::assertNull($ca['prices'][0]['buyer_rate']);

        // A whole test short of the floor reads no segment either.
        $short = $answer(self::analyses()[3])['data']['segments']['rows'];
        self::assertNull($short[0]['verdict']['pick']);
        self::assertNull($short[0]['prices'][0]['chance_best']);
    }

    /** A role with campaign data reads the answer as it is, short of the floor too. */
    public function testTheFullRoleSeesEverything(): void
    {
        $answer = ['data' => [
            'versions' => [['name' => 'A', 'visitors' => 300, 'buyers' => 3, 'revenue' => 87.0, 'price' => 33.333333]],
            'analysis' => self::analyses()[3],
        ]];
        self::assertSame($answer, PriceTestsController::asSeenBy($answer, true));
    }

    /**
     * @param array<string, mixed> $analysis
     * @return array<string, mixed>
     */
    private static function asTheRoleReadsIt(array $analysis): array
    {
        return CampaignFigures::mask(
            PriceTestsController::asSeenBy(['data' => ['analysis' => $analysis]], false),
            CampaignFigures::PRICE_TEST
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
