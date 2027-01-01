<?php

declare(strict_types=1);

namespace Tests\Stats;

use PHPUnit\Framework\TestCase;
use Prosper202\Stats\PriceTestAnalysis;
use Prosper202\Stats\SplitTestAnalysis;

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

    public function testThePlanSizesTheTestOnTheDifferenceWorthFinding(): void
    {
        // Two prices that sell alike: revenue per visitor is a buyer rate p
        // times 30, so one visitor's revenue varies by p x 30^2 - (p x 30)^2,
        // and the log of a price's revenue per visitor over n visitors by
        // that over (p x 30)^2 n. A ratio of 1.1 is found by the sequential
        // test at 5% with 80% power at the first n where log 1.1 reaches its
        // boundary plus z80 standard errors of the difference.
        $prices = [self::price('A', 30, 1000, 40), self::price('B', 30, 1000, 40)];
        $a = PriceTestAnalysis::analyze($prices, ['visitors_per_day' => 100, 'draws' => 5000]);
        $p = 0.04;
        $relative = ($p * 900 - ($p * 30) ** 2) / ($p * 30) ** 2;
        $need = $a['plan']['visitors_needed_per_price'];
        self::assertTrue(self::found($relative, log(1.1), 0.05, $need));
        self::assertFalse(self::found($relative, log(1.1), 0.05, $need - 1));
        // The fixed-sample size (2 (z95 + z80)^2 relative / log(1.1)^2) is
        // what a test read once needs; read every day it needs more.
        $fixed = 2 * (1.6448536269514722 + 0.8416212335729143) ** 2 * $relative / log(1.1) ** 2;
        self::assertGreaterThan(1.5 * $fixed, $need);
        self::assertLessThan(4 * $fixed, $need);
        self::assertSame(2 * ($need - 1000), $a['plan']['more_visitors']);
        self::assertSame($need - 1000, $a['plan']['more_visitors_per_price']);
        // Each price gets half the 100 a day.
        self::assertSame((int) ceil(($need - 1000) / 50), $a['plan']['more_days']);
        self::assertFalse($a['plan']['out_of_reach']);
        self::assertSame(0.1, $a['plan']['mde']);
        self::assertStringContainsString(
            'Finding a 10% difference in revenue per visitor takes about ' . number_format($a['plan']['more_days']) . ' more days at the current traffic.',
            $a['verdict']['summary']
        );

        // Half the difference takes about four times the visitors.
        $half = PriceTestAnalysis::analyze($prices, ['mde' => 0.05, 'draws' => 5000]);
        self::assertTrue(self::found($relative, log(1.05), 0.05, $half['plan']['visitors_needed_per_price']));
        self::assertFalse(self::found($relative, log(1.05), 0.05, $half['plan']['visitors_needed_per_price'] - 1));
        self::assertGreaterThan(3.5 * $need, $half['plan']['visitors_needed_per_price']);
        self::assertLessThan(4.5 * $need, $half['plan']['visitors_needed_per_price']);
        // Three prices split the confidence over the two comparisons with the best.
        $three = PriceTestAnalysis::analyze([...$prices, self::price('C', 30, 1000, 40)], ['draws' => 5000]);
        self::assertTrue(self::found($relative, log(1.1), 0.025, $three['plan']['visitors_needed_per_price']));
        self::assertFalse(self::found($relative, log(1.1), 0.025, $three['plan']['visitors_needed_per_price'] - 1));
        self::assertNull($half['plan']['more_days']);
        self::assertStringContainsString('Finding a 5% difference in revenue per visitor takes more visitors than it has so far.', $half['verdict']['summary']);

        // Past what any traffic finds, no count is given.
        $far = PriceTestAnalysis::analyze($prices, ['mde' => 0.000001, 'visitors_per_day' => 100, 'draws' => 5000]);
        self::assertTrue($far['plan']['out_of_reach']);
        self::assertNull($far['plan']['visitors_needed_per_price']);
        self::assertNull($far['plan']['more_days']);
        self::assertStringContainsString('Finding a 0.0001% difference in revenue per visitor is out of reach at this traffic', $far['verdict']['summary']);
        $slow = PriceTestAnalysis::analyze($prices, ['mde' => 0.01, 'visitors_per_day' => 1, 'draws' => 5000]);
        self::assertTrue($slow['plan']['out_of_reach']);
        self::assertNull($slow['plan']['more_days']);
        self::assertNotNull($slow['plan']['visitors_needed_per_price']);

        // A test that has had the visitors and found nothing says so.
        $done = PriceTestAnalysis::analyze([self::price('A', 30, 90000, 3600), self::price('B', 30, 90000, 3600)], ['draws' => 5000, 'tolerance' => 0.001]);
        self::assertSame('open', $done['verdict']['kind']);
        self::assertSame(0, $done['plan']['more_visitors']);
        self::assertStringContainsString('so the prices most likely earn closer to each other than that: pick on other grounds.', $done['verdict']['summary']);

        foreach ([0.0, -0.1, 10.01, NAN, INF] as $mde) {
            try {
                PriceTestAnalysis::analyze($prices, ['mde' => $mde]);
                self::fail('took mde ' . $mde);
            } catch (\InvalidArgumentException $e) {
                self::assertSame('mde must be above 0 and at most 10', $e->getMessage());
            }
        }
    }

    public function testThePlanCountsWhatASaleVariesBy(): void
    {
        // An average sale's own spread and refunds each add to what revenue
        // per visitor varies by, so each takes more visitors.
        $flat = PriceTestAnalysis::analyze([self::price('A', 30, 1000, 40), self::price('B', 30, 1000, 40)], ['draws' => 5000]);
        $spread = PriceTestAnalysis::analyze([
            self::price('A', 30, 1000, 40, ['price_sd' => 3.0]),
            self::price('B', 30, 1000, 40, ['price_sd' => 3.0]),
        ], ['draws' => 5000]);
        $refunded = PriceTestAnalysis::analyze([
            self::price('A', 30, 1000, 40, ['refunds' => 4]),
            self::price('B', 30, 1000, 40, ['refunds' => 4]),
        ], ['draws' => 5000]);
        self::assertGreaterThan($flat['plan']['visitors_needed_per_price'], $spread['plan']['visitors_needed_per_price']);
        self::assertGreaterThan($flat['plan']['visitors_needed_per_price'], $refunded['plan']['visitors_needed_per_price']);
        // sd 3 on 40 buyers is a sale spread of 3^2 x 40 = 360.
        $p = 0.04;
        $relative = ($p * (360 + 900) - ($p * 30) ** 2) / ($p * 30) ** 2;
        $need = $spread['plan']['visitors_needed_per_price'];
        self::assertTrue(self::found($relative, log(1.1), 0.05, $need));
        self::assertFalse(self::found($relative, log(1.1), 0.05, $need - 1));
    }

    /** Whether n visitors a price find a log difference $delta at level $alpha with 80% power. */
    private static function found(float $relative, float $delta, float $alpha, int $n): bool
    {
        $v = 2 * $relative / $n;

        return $delta >= (SplitTestAnalysis::boundaryZ($v, $alpha) + 0.8416212335729143) * sqrt($v);
    }

    public function testACallWaitsForAWeekAndThirtyBuyersAPrice(): void
    {
        $prices = [self::price('A', 19, 8000, 400), self::price('B', 29, 8000, 390)];
        $early = PriceTestAnalysis::analyze($prices, ['days' => 3.5, 'draws' => 5000]);
        self::assertSame('open', $early['verdict']['kind']);
        self::assertSame('clear', $early['verdict']['held']);
        self::assertSame(['short_run'], $early['verdict']['held_by']);
        self::assertSame('B', $early['verdict']['pick']);
        self::assertStringStartsWith('Too early to call: B (29) is ahead so far. It calls a price once the test has run a week.', $early['verdict']['summary']);
        self::assertStringNotContainsString('%', explode(' Finding', $early['verdict']['summary'])[0]);

        $week = PriceTestAnalysis::analyze($prices, ['days' => 7.0, 'draws' => 5000]);
        self::assertSame('clear', $week['verdict']['kind']);
        self::assertNull($week['verdict']['held']);
        self::assertSame([], $week['verdict']['held_by']);

        // 59 buyers between two prices is one short of 30 each.
        $few = PriceTestAnalysis::analyze([self::price('A', 19, 300, 45), self::price('B', 99, 300, 14)], ['days' => 3.0, 'draws' => 5000]);
        self::assertSame('open', $few['verdict']['kind']);
        self::assertNotNull($few['verdict']['held']);
        self::assertSame(['short_run', 'few_buyers'], $few['verdict']['held_by']);
        self::assertStringStartsWith(
            'Too early to call: ' . $few['verdict']['pick'],
            $few['verdict']['summary']
        );
        self::assertStringContainsString('once the test has run a week and the prices have 60 buyers between them.', $few['verdict']['summary']);
        $sixty = PriceTestAnalysis::analyze([self::price('A', 19, 300, 46), self::price('B', 99, 300, 14)], ['draws' => 5000]);
        self::assertSame([], $sixty['verdict']['held_by']);

        // An open call holds nothing.
        $open = PriceTestAnalysis::analyze([self::price('A', 30, 1000, 40), self::price('B', 30, 1000, 40)], ['days' => 1.0, 'draws' => 5000]);
        self::assertSame('open', $open['verdict']['kind']);
        self::assertNull($open['verdict']['held']);
        self::assertSame([], $open['verdict']['held_by']);
        self::assertStringContainsString(' leads with ', $open['verdict']['summary']);
    }

    public function testAGroupsCallThatDoesNotStandAmongTheGroupsIsHeld(): void
    {
        $clear = PriceTestAnalysis::analyze([self::price('A', 19, 8000, 400), self::price('B', 29, 8000, 390)], ['draws' => 5000]);
        $held = PriceTestAnalysis::heldAmongGroups($clear['verdict'], []);
        self::assertSame('open', $held['kind']);
        self::assertSame('clear', $held['held']);
        self::assertSame(['many_segments'], $held['held_by']);
        self::assertSame('B', $held['pick']);
        self::assertSame(
            'Too early to call in this group: B (29) is ahead, but not by more than chance gives one of the groups read together. Go by the whole test.',
            $held['summary']
        );
    }

    /** The verdict of a test whose split has no time recorded, in every shape its sentence is made in: the call itself is qualified. */
    public function testACallOfATestWithNoSplitTimeSaysItIsNotCertain(): void
    {
        $said = SplitTestAnalysis::SPLIT_TIME_UNKNOWN;
        $rows = [
            'clear' => [self::price('A', 19, 8000, 400), self::price('B', 29, 8000, 390)],
            'safe' => [self::price('A', 19, 200000, 10000), self::price('B', 19.01, 200000, 10010)],
            'open' => [self::price('A', 19, 800, 40), self::price('B', 29, 800, 26)],
            'short' => [self::price('A', 19, 300, 3), self::price('B', 29, 300, 2)],
        ];
        foreach ($rows as $kind => $prices) {
            $known = PriceTestAnalysis::analyze($prices, ['draws' => 5000]);
            $unknown = PriceTestAnalysis::analyze($prices, ['draws' => 5000, 'split_time_unknown' => true]);
            self::assertSame($kind === 'short' ? 'open' : $kind, $known['verdict']['kind']);
            $words = static fn (string $summary): string => in_array($kind, ['clear', 'safe'], true) ? "Not certain: $said If they do not, $summary" : "$summary $said";
            self::assertSame($words($known['verdict']['summary']), $unknown['verdict']['summary']);
            self::assertSame($words(PriceTestAnalysis::masked($known)['verdict']['summary']), PriceTestAnalysis::masked($unknown)['verdict']['summary'], "$kind, masked");
            self::assertSame([...$known['warnings'], 'split_time_unknown'], $unknown['warnings']);
            unset($known['verdict']['summary'], $unknown['verdict']['summary'], $known['warnings'], $unknown['warnings']);
            self::assertSame($known, $unknown);

            $row = static fn (array $warnings): array => ['problems' => [], 'verdict' => ['summary' => ''] + PriceTestAnalysis::analyze($prices, ['draws' => 5000])['verdict'],
                'versions' => array_map(static fn (array $p): array => ['buyers' => $p['buyers']], $prices), 'warnings' => $warnings,
                'prices' => array_map(static fn (array $p): array => array_intersect_key($p, ['name' => 1, 'chance_best' => 1]), $known['prices'])];
            $of = static fn (array $warnings): string => PriceTestAnalysis::maskedSegment($row($warnings), ['A' => 19.0, 'B' => 29.0], false, 0.01)['verdict']['summary'];
            self::assertSame($words($of([])), $of(['split_time_unknown']), "$kind, a group's, masked");
        }
        $clear = PriceTestAnalysis::analyze($rows['clear'], ['draws' => 5000])['verdict'];
        self::assertStringEndsWith("Go by the whole test. $said", PriceTestAnalysis::heldAmongGroups($clear, ['split_time_unknown'])['summary']);
    }

    public function testARefundShareStartsFromEveryPricesShare(): void
    {
        // B's 20 buyers have no refund yet while A's 400 refund 1 in 20: B
        // is read near 1 in 20, not near Beta(1, 1)'s 1 in 22.
        $prices = [
            self::price('A', 30, 10000, 400, ['refunds' => 20]),
            self::price('B', 30, 500, 20, ['refunds' => 0]),
        ];
        $a = PriceTestAnalysis::analyze($prices, ['draws' => 20000]);
        $share = 20.5 / 421;
        // The mean of B's draws: its buyer rate's mean (21 / 502) times 30
        // times one less its refund share's mean (10 x share / (10 + 20)).
        self::assertEqualsWithDelta(21 / 502 * 30 * (1 - 10 * $share / 30), $a['prices'][1]['revenue_per_visitor'], 0.01);
    }

    public function testAnAverageSaleIsDrawnWithItsStandardError(): void
    {
        // Two versions selling the same thing whose average sales differ by
        // less than their spread: with each one's standard error drawn, the
        // gap is not read as a price difference.
        $stated = [self::price('A', 30.0, 5000, 300), self::price('B', 31.5, 5000, 300)];
        $averaged = [
            self::price('A', 30.0, 5000, 300, ['price_sd' => 1.5]),
            self::price('B', 31.5, 5000, 300, ['price_sd' => 1.5]),
        ];
        $s = PriceTestAnalysis::analyze($stated, ['draws' => 20000]);
        $v = PriceTestAnalysis::analyze($averaged, ['draws' => 20000]);
        self::assertLessThan($s['prices'][1]['chance_best'], $v['prices'][1]['chance_best']);
        self::assertGreaterThan(
            $s['prices'][1]['revenue_per_visitor_high'] - $s['prices'][1]['revenue_per_visitor_low'],
            $v['prices'][1]['revenue_per_visitor_high'] - $v['prices'][1]['revenue_per_visitor_low']
        );
        try {
            PriceTestAnalysis::analyze([self::price('A', 30, 100, 5, ['price_sd' => -1.0]), self::price('B', 31, 100, 5)]);
            self::fail('took a negative standard error');
        } catch (\InvalidArgumentException) {
            self::assertTrue(true);
        }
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
        self::assertNull($clear['verdict']['held']);
        self::assertMatchesRegularExpression('/^B \(29\) wins on revenue per visitor: an? (more than 99\.9|[0-9.]+)% chance it earns the most per visitor\.$/', $clear['verdict']['summary']);
        self::assertSame([], $clear['warnings']);
        // The sequential test agrees: B's revenue per visitor over A's.
        $logA = log(400.5 / 8000 * 19);
        $logB = log(390.5 / 8000 * 29);
        $variance = (1 / 400.5 - 1 / 8000) + (1 / 390.5 - 1 / 8000);
        self::assertEqualsWithDelta(SplitTestAnalysis::sequentialP($logB - $logA, $variance), $clear['verdict']['sequential_p'], 1e-12);
        self::assertLessThanOrEqual(0.05, $clear['verdict']['sequential_p']);
    }

    /**
     * A posterior chance read every day crosses 95% on luck: in tests where
     * two prices earn the same, read daily for two months, it named a
     * winner in over half of them. A clear call also needs the sequential
     * test, whose false calls stay within 5% however often it is read.
     */
    public function testAClearCallNeedsTheSequentialTest(): void
    {
        $a = PriceTestAnalysis::analyze([self::price('A', 29, 3000, 150), self::price('B', 29, 3000, 190)], ['draws' => 5000]);
        self::assertGreaterThan(0.95, $a['prices'][1]['chance_best']);
        self::assertSame('B', $a['verdict']['pick']);
        self::assertSame('safe', $a['verdict']['kind']);
        $variance = (1 / 190.5 - 1 / 3000) + (1 / 150.5 - 1 / 3000);
        $p = SplitTestAnalysis::sequentialP(log(190.5 / 150.5), $variance);
        self::assertEqualsWithDelta($p, $a['verdict']['sequential_p'], 1e-12);
        self::assertGreaterThan(0.05, $p);
        self::assertStringNotContainsString('wins on revenue per visitor', $a['verdict']['summary']);

        // With three prices each comparison is read at 0.05 / 2.
        $three = PriceTestAnalysis::analyze([
            self::price('A', 19, 8000, 400), self::price('B', 29, 8000, 390), self::price('C', 29, 8000, 300),
        ], ['draws' => 5000]);
        $logB = log(390.5 / 8000 * 29);
        $pA = SplitTestAnalysis::sequentialP($logB - log(400.5 / 8000 * 19), (1 / 400.5 - 1 / 8000) + (1 / 390.5 - 1 / 8000));
        $pC = SplitTestAnalysis::sequentialP($logB - log(300.5 / 8000 * 29), (1 / 300.5 - 1 / 8000) + (1 / 390.5 - 1 / 8000));
        self::assertEqualsWithDelta(min(1.0, 2 * max($pA, $pC)), $three['verdict']['sequential_p'], 1e-12);

        // A refund and an average sale's spread add to what a sale varies by.
        $spread = PriceTestAnalysis::analyze([
            self::price('A', 19, 8000, 400, ['price_sd' => 0.5]), self::price('B', 29, 8000, 390, ['price_sd' => 0.5]),
        ], ['draws' => 5000]);
        $saleVar = 0.5 ** 2 * 400;
        $vA = (1 + $saleVar / 19 ** 2) / 400.5 - 1 / 8000;
        $vB = (1 + 0.5 ** 2 * 390 / 29 ** 2) / 390.5 - 1 / 8000;
        self::assertEqualsWithDelta(SplitTestAnalysis::sequentialP($logB - log(400.5 / 8000 * 19), $vA + $vB), $spread['verdict']['sequential_p'], 1e-12);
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
