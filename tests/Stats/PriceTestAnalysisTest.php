<?php

declare(strict_types=1);

namespace Tests\Stats;

use PHPUnit\Framework\TestCase;
use Prosper202\Stats\PriceTestAnalysis;

/**
 * What the app adds to the price test calculator's engine, and what it refuses
 * (PriceTestAnalysisParityTest holds the rest to the calculator's answers).
 */
final class PriceTestAnalysisTest extends TestCase
{
    /** @return array{name: string, price: float, visitors: int, buyers: int, refunds?: int|null, refund_rate?: float|null, refund_each?: float|null} */
    private static function price(string $name, float $price, int $n, int $c, array $more = []): array
    {
        return ['name' => $name, 'price' => $price, 'visitors' => $n, 'buyers' => $c] + $more;
    }

    public function testNumbersItCannotReadAreProblemsNamingThePrice(): void
    {
        $cases = [
            'A price test needs at least two prices.' => [self::price('A', 29, 100, 5)],
            'A has no price above 0.' => [self::price('A', 0, 100, 5), self::price('B', 39, 100, 4)],
            'B has no visitors yet.' => [self::price('A', 29, 100, 5), self::price('B', 39, 0, 0)],
            'B has more buyers than visitors.' => [self::price('A', 29, 100, 5), self::price('B', 39, 5, 6)],
            'B has more refunds than buyers.' => [self::price('A', 29, 100, 5), self::price('B', 39, 100, 4, ['refunds' => 5])],
            'B\'s refund rate is not a share from 0 to 1.' => [self::price('A', 29, 100, 5), self::price('B', 39, 100, 4, ['refund_rate' => 1.5])],
            'B\'s refund amount is not 0 or more.' => [self::price('A', 29, 100, 5), self::price('B', 39, 100, 4, ['refund_each' => -1.0])],
            'No price has a sale yet, so none can be compared on revenue.' => [self::price('A', 29, 100, 0), self::price('B', 39, 100, 0)],
        ];
        foreach ($cases as $problem => $prices) {
            self::assertSame([$problem], PriceTestAnalysis::analyze($prices)['problems'] ?? null, $problem);
        }
        $same = [self::price('A', 29, 100, 5), self::price('A', 39, 100, 4)];
        self::assertSame(['Two prices are named A.'], PriceTestAnalysis::analyze($same)['problems']);
        self::assertSame(
            ['The cost of a sale is at least every price, so every price loses money.'],
            PriceTestAnalysis::analyze([self::price('A', 29, 100, 5), self::price('B', 39, 100, 4)], ['cost_per_sale' => 39])['problems']
        );
        $eleven = array_map(static fn (int $i): array => self::price("P$i", 10 + $i, 100, 5), range(1, 11));
        self::assertSame(['A price test has at most 10 prices.'], PriceTestAnalysis::analyze($eleven)['problems']);
    }

    public function testSettingsOutsideTheirRangeAreRefused(): void
    {
        $two = [self::price('A', 29, 1000, 50), self::price('B', 39, 1000, 40)];
        $bad = [['confidence' => 0.5], ['confidence' => 1.0], ['tolerance' => 0.0], ['tolerance' => 1.0],
            ['draws' => 999], ['draws' => 200001], ['cost_per_sale' => -1.0], ['cost_per_sale' => INF]];
        foreach ($bad as $options) {
            try {
                PriceTestAnalysis::analyze($two, $options);
                self::fail('took ' . json_encode($options));
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
        foreach ([['refunds' => -1], ['refunds' => 1, 'refund_rate' => 0.1]] as $refund) {
            try {
                PriceTestAnalysis::analyze([self::price('A', 29, 1000, 50), self::price('B', 39, 1000, 40, $refund)]);
                self::fail('took ' . json_encode($refund));
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function testTheSameNumbersGiveTheSameAnswer(): void
    {
        $prices = [self::price('A', 29, 4100, 164, ['refunds' => 8]), self::price('B', 39, 4000, 130, ['refunds' => 5])];
        self::assertSame(
            PriceTestAnalysis::analyze($prices, ['draws' => 5000]),
            PriceTestAnalysis::analyze($prices, ['draws' => 5000])
        );
    }

    public function testAKnownRefundAmountCostsWhatItGaveBack(): void
    {
        // A refunded buyer of B got back 10 of 49: B earns 49 - 0.2 x 10 per
        // sale, not the calculator's 49 x (1 - 0.2).
        $prices = [
            self::price('A', 29, 2000, 100, ['refunds' => 0, 'refund_each' => 0.0]),
            self::price('B', 49, 2000, 90, ['refunds' => 18, 'refund_each' => 10.0]),
        ];
        $partial = PriceTestAnalysis::analyze($prices, ['draws' => 5000]);
        self::assertEqualsWithDelta(49 - 0.2 * 10, $partial['prices'][1]['per_sale'], 1e-9);
        self::assertEqualsWithDelta(0.045 * 47, $partial['prices'][1]['revenue_per_visitor_seen'], 1e-9);

        $whole = PriceTestAnalysis::analyze([
            self::price('A', 29, 2000, 100, ['refunds' => 0]),
            self::price('B', 49, 2000, 90, ['refunds' => 18]),
        ], ['draws' => 5000]);
        self::assertEqualsWithDelta(49 * 0.8, $whole['prices'][1]['per_sale'], 1e-9);
        self::assertGreaterThan($whole['prices'][1]['revenue_per_visitor'], $partial['prices'][1]['revenue_per_visitor']);
        self::assertGreaterThan($whole['prices'][1]['chance_best'], $partial['prices'][1]['chance_best']);
    }

    public function testTheCostOfASaleComesOffEverySale(): void
    {
        $prices = [self::price('A', 29, 3000, 180), self::price('B', 39, 3000, 120)];
        $without = PriceTestAnalysis::analyze($prices, ['draws' => 5000]);
        $with = PriceTestAnalysis::analyze($prices, ['draws' => 5000, 'cost_per_sale' => 20]);
        self::assertEqualsWithDelta(9.0, $with['prices'][0]['per_sale'], 1e-9);
        self::assertEqualsWithDelta(19.0, $with['prices'][1]['per_sale'], 1e-9);
        // Without the cost A's extra buyers carry it; with it, B's margin does.
        self::assertSame('A', $without['verdict']['pick']);
        self::assertSame('B', $with['verdict']['pick']);
    }

    public function testAnOpenTestSaysHowMuchMoreTrafficSettlesIt(): void
    {
        $prices = [
            self::price('A', 29, 4100, 164, ['refunds' => 8]),
            self::price('B', 39, 4000, 130, ['refunds' => 5]),
            self::price('C', 49, 4050, 101, ['refunds' => 4]),
        ];
        $open = PriceTestAnalysis::analyze($prices, ['cost_per_sale' => 5, 'visitors_per_day' => 1000, 'monthly_visitors' => 30000]);
        self::assertSame('open', $open['verdict']['kind']);
        $more = $open['more'];
        self::assertNotNull($more['factor'] ?? null, 'this test settles within the factors tried');
        self::assertContains($more['factor'], PriceTestAnalysis::MORE_FACTORS);
        self::assertSame((int) ceil(($more['factor'] - 1) * 12150), $more['more_visitors']);
        self::assertSame((int) ceil(($more['factor'] - 1) * 12150 / 3), $more['more_visitors_per_price']);
        self::assertSame((int) ceil(($more['factor'] - 1) * 12150 / 1000), $more['more_days']);
        self::assertStringContainsString('About ' . $more['more_days'] . ' more days at the current traffic should settle it', $open['verdict']['summary']);
        foreach ($open['prices'] as $p) {
            self::assertEqualsWithDelta($p['expected_loss'] * 30000, $p['loss_per_month'], 1e-9);
        }

        // With no daily traffic it says the multiple instead.
        $noDays = PriceTestAnalysis::analyze($prices, ['cost_per_sale' => 5]);
        self::assertNull($noDays['more']['more_days']);
        self::assertStringContainsString(' times the visitors so far should settle it', $noDays['verdict']['summary']);

        // Prices that earn the same are never settled, and it says so.
        $same = PriceTestAnalysis::analyze([self::price('A', 25, 500, 20), self::price('B', 30, 500, 18), self::price('C', 35, 500, 15)]);
        self::assertSame(['factor' => null], $same['more']);
        self::assertStringContainsString('even 32 times the visitors so far may not settle it', $same['verdict']['summary']);

        $quiet = PriceTestAnalysis::analyze($prices, ['cost_per_sale' => 5, 'search_more' => false]);
        self::assertSame('open', $quiet['verdict']['kind']);
        self::assertNull($quiet['more']);
        self::assertNull($quiet['prices'][0]['loss_per_month']);
        $pick = $quiet['verdict']['pick'];
        $chance = $quiet['prices'][array_search($pick, array_column($quiet['prices'], 'name'), true)]['chance_best'];
        self::assertSame(
            'Too early to call: ' . $pick . ' (' . (int) $quiet['verdict']['price'] . ') leads with ' . self::chance($chance) . ' chance of earning the most per visitor.',
            $quiet['verdict']['summary']
        );
    }

    private static function chance(float $x): string
    {
        $text = number_format($x * 100, $x < 0.1 ? 1 : 0);
        $text = str_contains($text, '.') ? rtrim(rtrim($text, '0'), '.') : $text;

        return (preg_match('/^(8|1[18](?![0-9]))/', $text) === 1 ? 'an ' : 'a ') . $text . '%';
    }

    public function testAClearWinnerIsCalledWithItsChance(): void
    {
        $clear = PriceTestAnalysis::analyze([self::price('A', 19, 8000, 400), self::price('B', 29, 8000, 390)]);
        self::assertSame('clear', $clear['verdict']['kind']);
        self::assertSame('B', $clear['verdict']['pick']);
        self::assertSame(29.0, $clear['verdict']['price']);
        self::assertNull($clear['more']);
        self::assertMatchesRegularExpression('/^B \(29\) wins on revenue per visitor: an? (more than 99\.9|[0-9.]+)% chance it earns the most per visitor\.$/', $clear['verdict']['summary']);
        self::assertSame([], $clear['warnings']);
    }

    public function testTheSummaryNamesNoCountOfVisitorsOrBuyers(): void
    {
        $cases = [
            [self::price('A', 19, 8123, 401), self::price('B', 29, 8077, 389)],
            [self::price('A', 25, 517, 21), self::price('B', 30, 533, 19), self::price('C', 35, 509, 14)],
        ];
        foreach ($cases as $prices) {
            $summary = PriceTestAnalysis::analyze($prices, ['visitors_per_day' => 97])['verdict']['summary'];
            foreach ($prices as $p) {
                self::assertStringNotContainsString((string) $p['visitors'], $summary);
                self::assertStringNotContainsString((string) $p['buyers'], $summary);
            }
        }
    }

    public function testANameThatIsThePriceIsNotSaidTwice(): void
    {
        $a = PriceTestAnalysis::analyze([self::price('$19', 19, 8000, 400), self::price('$29.50', 29.5, 8000, 390)]);
        self::assertStringStartsWith('$29.50 wins', $a['verdict']['summary']);
    }

    public function testFewSalesAndUnevenTrafficAreWarned(): void
    {
        $a = PriceTestAnalysis::analyze([self::price('A', 79, 2000, 9), self::price('B', 99, 900, 6)], ['draws' => 5000]);
        self::assertSame(['A', 'B'], $a['few_sales']);
        self::assertSame(['few_sales', 'uneven_traffic'], $a['warnings']);
    }

    public function testChancesAndIntervalsStayInsideTheirBounds(): void
    {
        // Large counts take the normal approximation, which the engine keeps inside [0, 1].
        $a = PriceTestAnalysis::analyze([self::price('A', 5, 400000, 24000), self::price('B', 6, 400000, 21000), self::price('C', 7, 10, 10)], ['draws' => 3000]);
        foreach ($a['prices'] as $p) {
            self::assertGreaterThanOrEqual(0.0, $p['buyer_rate_low']);
            self::assertLessThanOrEqual(1.0, $p['buyer_rate_high']);
            self::assertLessThanOrEqual($p['buyer_rate_high'], $p['buyer_rate_low']);
            self::assertLessThanOrEqual($p['revenue_per_visitor_high'], $p['revenue_per_visitor_low']);
            self::assertGreaterThanOrEqual(0.0, $p['expected_loss']);
        }
        self::assertEqualsWithDelta(1.0, array_sum(array_column($a['prices'], 'chance_best')), 1e-9);
    }
}
