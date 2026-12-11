<?php

declare(strict_types=1);

namespace Tests\Report\Waste;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\Waste\WasteFixes;
use Prosper202\Report\Waste\WasteModel;
use Prosper202\Report\Waste\WasteScorer;

/**
 * Odds and verdicts. The expected odds are the one-sided Poisson test,
 * 1 - P(X <= conversions | spend / target), summed in closed form here, not
 * by the code under test; the actions and verdicts follow the Wasted Spend
 * Finder's engine, except that a row that converted is never cut.
 */
final class WasteScorerTest extends TestCase
{
    private static function cpa(): WasteScorer
    {
        // Target $50 a conversion; the account converts at $50, so the prior is one conversion for $50.
        return new WasteScorer(WasteModel::settle(50.0, null, null, 1000.0, 20.0, 0.0));
    }

    private static function row(string $name, float $cost, float $leads, float $income = 0.0): array
    {
        return ['id' => crc32($name), 'name' => $name, 'total_clicks' => 10, 'total_cost' => $cost, 'total_leads' => $leads, 'total_income' => $income];
    }

    public function testARowWithNoSalesIsCutWhenSureEnough(): void
    {
        $j = self::cpa()->judge(300.0, 0.0, 0.0);
        self::assertSame('waste', $j['verdict']);
        self::assertSame('cut', $j['action']);
        self::assertSame(-100, $j['bid_adjust']);
        self::assertEqualsWithDelta(1 - exp(-6.0), $j['odds'], 1e-9);
        self::assertSame(99, $j['sure']);
        self::assertSame(300.0, $j['overspend']);
        self::assertSame(50.0, $j['target_cpa']);
        self::assertSame(350.0, $j['est_cpa']);
        self::assertEqualsWithDelta(50.0 * log(10.0), $j['spend_to_be_sure'], 0.01);
    }

    public function testLessSureRowsAreWatchedOrLeftAlone(): void
    {
        $watch = self::cpa()->judge(80.0, 0.0, 0.0);
        self::assertSame('watch', $watch['verdict']);
        self::assertEqualsWithDelta(1 - exp(-1.6), $watch['odds'], 1e-9);
        self::assertSame(79, $watch['sure']);

        $ok = self::cpa()->judge(10.0, 0.0, 0.0);
        self::assertSame('ok', $ok['verdict']);
        self::assertSame(18, $ok['sure']);
    }

    public function testAConvertingRowOverTargetIsBidDownJudgedAgainstTheMargin(): void
    {
        // 10 sales for $1000: $100 each against $50, earning half its spend.
        $j = self::cpa()->judge(1000.0, 10.0, 0.0);
        self::assertSame('bid_down', $j['action']);
        self::assertSame(-50, $j['bid_adjust']);
        self::assertEqualsWithDelta(0.922603984229643, $j['odds'], 1e-9);
        self::assertSame(92, $j['sure']);
        self::assertSame(98, $j['sure_over_target']);
        self::assertSame('waste', $j['verdict']);
        self::assertSame(500.0, $j['overspend']);
    }

    public function testSpendThresholdMatchesTheActionsConfidence(): void
    {
        $scorer = self::cpa();
        foreach ([[0.0, 0.0, 'cut'], [10.0, 0.0, 'bid_down'], [0.0, 1.0, 'bid_down']] as [$leads, $elsewhere, $action]) {
            $beforeSpend = $scorer->judge(0.0, $leads, 0.0, $elsewhere);
            self::assertNull($beforeSpend['action']);
            $threshold = $beforeSpend['spend_to_be_sure'];
            $below = $scorer->judge($threshold - 0.01, $leads, 0.0, $elsewhere);
            $at = $scorer->judge($threshold, $leads, 0.0, $elsewhere);

            self::assertSame($action, $at['action']);
            self::assertLessThan(0.9, $below['odds'], "$action below the threshold");
            self::assertGreaterThanOrEqual(0.9, $at['odds'], "$action at the threshold");
            self::assertSame('waste', $at['verdict']);
            self::assertSame($threshold, $at['spend_to_be_sure']);
        }
    }

    public function testHalfwayAdjustmentsRoundUpAsTheEngineDoes(): void
    {
        // 7 sales for $400: allowed $350, a share of 0.875, so -12.5% rounds to -10 (not -15).
        $j = self::cpa()->judge(400.0, 7.0, 0.0);
        self::assertSame('bid_down', $j['action']);
        self::assertSame(-10, $j['bid_adjust']);
        self::assertEqualsWithDelta(0.3126789490208507, $j['odds'], 1e-9);
        self::assertSame(54, $j['sure_over_target']);
        self::assertSame('ok', $j['verdict']);
    }

    /**
     * A cut goes on a list that stops the row's traffic (an exact negative,
     * an exclusion, a pause), and a row that converted is never put there,
     * however far over its target: it is bid down, at most 90%.
     */
    public function testAConvertingRowFarOverItsTargetIsBidDownNeverCut(): void
    {
        // 1 sale for $400: allowed $50, a share of 0.125, so -87.5% rounds to -85.
        $j = self::cpa()->judge(400.0, 1.0, 0.0);
        self::assertSame('waste', $j['verdict']);
        self::assertSame('bid_down', $j['action']);
        self::assertSame(-85, $j['bid_adjust']);

        // No sale among the clicks judged, but one among those left out (an owner's or a repeat visit's).
        $elsewhere = self::cpa()->judge(400.0, 0.0, 0.0, 1.0);
        self::assertSame('bid_down', $elsewhere['action']);
        self::assertSame(-90, $elsewhere['bid_adjust']);
        $scored = self::cpa()->score([self::row('sold once, unjudged', 400.0, 0.0) + ['converted_elsewhere' => 1]]);
        self::assertSame('bid_down', $scored[0]['action']);
        self::assertSame('cut', self::cpa()->judge(400.0, 0.0, 0.0)['action'], 'the same row with no sale anywhere');
    }

    public function testAWinner(): void
    {
        $j = self::cpa()->judge(300.0, 20.0, 0.0);
        self::assertSame('winner', $j['verdict']);
        self::assertSame(0.0, $j['overspend']);
        self::assertNull($j['action'], 'a row within its target has nothing to fix');
        self::assertNull($j['bid_adjust']);
    }

    public function testOneSaleIsNeverAWinner(): void
    {
        self::assertSame('ok', self::cpa()->judge(1.0, 1.0, 0.0)['verdict']);
    }

    public function testRoasRowsAreJudgedByTheirRevenue(): void
    {
        $s = new WasteScorer(WasteModel::settle(null, null, null, 1000.0, 10.0, 2000.0));
        $j = $s->judge(500.0, 0.0, 0.0);
        // Judged against the row's own $200 target, not the account's $100: 1 - e^-(500 / 200).
        self::assertEqualsWithDelta(1 - exp(-2.5), $j['odds'], 1e-9);
        self::assertSame('waste', $j['verdict']);
        self::assertSame(200.0, $j['target_cpa']);
        // The same spend that earned twice its cost is no waste.
        self::assertSame(0.0, $s->judge(500.0, 4.0, 1000.0)['overspend']);
    }

    public function testRefundsBelowZeroReadAsNothingEarned(): void
    {
        $s = new WasteScorer(WasteModel::settle(null, null, null, 1000.0, 10.0, 2000.0));
        $refunded = $s->score([self::row('refunded', 500.0, 0.0, -30.0)])[0];
        $plain = $s->judge(500.0, 0.0, 0.0);
        self::assertSame($plain['sure'], $refunded['sure']);
        self::assertSame($plain['overspend'], $refunded['overspend']);
    }

    public function testScoreSortsWasteFirstAndSkipsEmptyRows(): void
    {
        $scored = self::cpa()->score([
            self::row('ok', 10.0, 0.0),
            self::row('nothing', 0.0, 0.0),
            self::row('cut', 300.0, 0.0),
            self::row('watch', 80.0, 0.0),
            self::row('bid', 1000.0, 10.0),
            self::row('win', 300.0, 20.0),
        ]);
        self::assertSame(['bid', 'cut', 'watch', 'ok', 'win'], array_column($scored, 'name'));
        self::assertArrayNotHasKey('odds', $scored[0]);
        self::assertSame(10, $scored[0]['total_clicks']);

        $t = WasteScorer::totals($scored);
        self::assertSame(800.0, $t['wasted']);
        self::assertSame(2, $t['wasted_rows']);
        self::assertSame(300.0, $t['cut']);
        self::assertSame(500.0, $t['bid_down']);
        self::assertSame(80.0, $t['watch']);
        self::assertSame(1, $t['watch_rows']);
        self::assertSame(1690.0, $t['spend']);
        self::assertSame(5, $t['rows']);
    }

    public function testTotalsAndFixListsKeepSubCentSpendUntilAfterSumming(): void
    {
        $scorer = new WasteScorer(WasteModel::settle(0.0001, null, null, 0.4, 0, 0));
        $rows = [];
        for ($i = 0; $i < 100; $i++) {
            $rows[] = self::row('free ' . $i, 0.004, 0.0);
        }
        $scored = $scorer->score($rows);
        $totals = WasteScorer::totals($scored);
        self::assertSame([0.4, 0.4, 100], [$totals['spend'], $totals['wasted'], $totals['wasted_rows']]);
        $lists = WasteFixes::forPlatforms('keyword', $scored, $scorer->wordDrains($rows), ['google'])['google']['lists'];
        self::assertSame(0.4, $lists[0]['saves']);
        self::assertSame(0.4, $lists[1]['saves']);
    }

    public function testPhraseNegativesUseConsecutiveWords(): void
    {
        $rows = [
            self::row('flowers for delivery', 300.0, 0.0),
            self::row('flowers and delivery', 300.0, 0.0),
            self::row('flowers with delivery', 300.0, 0.0),
            self::row('flowers roses', 5.0, 2.0),
            self::row('local delivery', 5.0, 2.0),
        ];
        self::assertSame([], self::cpa()->wordDrains($rows));
        $adjacent = ['flowers delivery east', 'flowers delivery west', 'flowers delivery north'];
        foreach ($adjacent as $query) {
            $rows[] = self::row($query, 300.0, 0.0);
        }
        $drains = self::cpa()->wordDrains($rows);
        self::assertSame(['flowers delivery'], array_column($drains, 'phrase'));
        self::assertSame([3, 900.0], [$drains[0]['rows'], $drains[0]['overspend']]);
    }

    public function testPhraseNegativesCannotSpanMatchingSignificantSymbols(): void
    {
        $rows = [
            self::row('socks & shoes', 300.0, 0.0),
            self::row('socks&shoes', 300.0, 0.0),
            self::row('socks * shoes', 300.0, 0.0),
            self::row('socks for snow', 5.0, 2.0),
            self::row('shoes for snow', 5.0, 2.0),
        ];
        self::assertSame([], self::cpa()->wordDrains($rows));
    }

    public function testAFigureThatIsNotANumberIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        self::cpa()->score([['name' => 'x', 'total_cost' => 'lots', 'total_leads' => 0]]);
    }

    public function testWordDrainsFindTheWordsThatLoseMoney(): void
    {
        $drains = self::cpa()->wordDrains([
            self::row('free shoes', 150.0, 0.0),
            self::row('free shoes online', 170.0, 0.0),
            self::row('shoes free download', 140.0, 0.0),
            self::row('the free stuff', 130.0, 0.0),
            self::row('the best running shoes', 60.0, 3.0),
            self::row('the best running shoes', 60.0, 3.0),
        ]);
        self::assertSame(['free'], array_column($drains, 'phrase'));
        self::assertSame(4, $drains[0]['rows']);
        self::assertSame(590.0, $drains[0]['total_cost']);
        self::assertSame(590.0, $drains[0]['overspend']);
        self::assertSame(99, $drains[0]['sure']);
        self::assertSame(['free shoes', 'free shoes online', 'shoes free download'], $drains[0]['examples']);
    }

    public function testAPairCoveredByOneOfItsWordsIsLeftOut(): void
    {
        $drains = self::cpa()->wordDrains([
            self::row('cheap tickets a', 200.0, 0.0),
            self::row('cheap tickets b', 200.0, 0.0),
            self::row('cheap tickets c', 200.0, 0.0),
        ]);
        self::assertSame(['cheap', 'tickets'], array_column($drains, 'phrase'));
    }

    /**
     * The account is far over target ($1504 for 2 conversions against $20),
     * and a row's odds used to start from one conversion at that cost: a
     * row with one $0.50 click was 99% sure, and a row at $2 a conversion
     * 99% sure to cost more than $20. The odds rest on the row's own
     * figures alone; only est_cpa still starts from the account.
     */
    public function testARowWithAlmostNoDataIsNotSureFromTheAccountAlone(): void
    {
        $models = [
            'cpa' => WasteModel::settle(20.0, null, null, 1504.0, 2.0, 300.0),
            'roas' => WasteModel::settle(null, null, null, 1504.0, 2.0, 300.0),
        ];
        foreach ($models as $mode => $model) {
            $s = new WasteScorer($model);
            foreach ([0.50, 0.01] as $cost) {
                $j = $s->judge($cost, 0.0, 0.0);
                self::assertNotSame('waste', $j['verdict'], "$mode: a \$$cost row with no sale");
                self::assertLessThan(90, $j['sure'], "$mode: a \$$cost row with no sale");
                self::assertLessThan(90, $j['sure_over_target'], "$mode: a \$$cost row with no sale");
                self::assertGreaterThan(0.0, $j['spend_to_be_sure'], "$mode: it still has to spend to be sure");
            }
            $estimate = $s->judge(0.50, 0.0, 0.0)['est_cpa'];
            self::assertSame(752.5, $estimate, "$mode: the estimate still starts from the account");
        }

        $s = new WasteScorer(WasteModel::settle(20.0, null, null, 1504.0, 2.0, 300.0));
        $cheap = $s->judge(4.0, 2.0, 0.0);
        self::assertLessThan(90, $cheap['sure_over_target'], '2 conversions on $4 against a $20 target');
        self::assertSame('ok', $cheap['verdict']);
        // 1 - P(X <= 2 | 4 / 20) = 1 - e^-0.2 (1 + 0.2 + 0.02)
        self::assertSame((int) floor(100 * (1 - exp(-0.2) * (1 + 0.2 + 0.02))), $cheap['sure_over_target']);

        // Its own traffic still decides: $60 with no sale is 1 - e^-3 sure against $20.
        $loser = $s->judge(60.0, 0.0, 0.0);
        self::assertSame('waste', $loser['verdict']);
        self::assertEqualsWithDelta(1 - exp(-3.0), $loser['odds'], 1e-9);
    }

    /**
     * A phrase negative blocks every search containing it, so a word that
     * also appears in a row the model does not call waste would block that
     * row too, a converting one included.
     */
    public function testAWordInARowThatIsNotWasteIsNoPhraseNegative(): void
    {
        $rows = [
            self::row('free shoes', 500.0, 0.0),
            self::row('free boots', 500.0, 0.0),
            self::row('free sandals', 500.0, 0.0),
            self::row('cheap tickets a', 300.0, 0.0),
            self::row('cheap tickets b', 300.0, 0.0),
            self::row('cheap tickets c', 300.0, 0.0),
        ];
        $before = array_column(self::cpa()->wordDrains($rows), 'phrase');
        self::assertContains('free', $before);
        self::assertContains('cheap', $before);

        $converter = array_merge($rows, [self::row('Free running-shoes, sale!', 4.0, 2.0, 300.0)]);
        $phrases = array_column(self::cpa()->wordDrains($converter), 'phrase');
        self::assertNotContains('free', $phrases, 'blocks the converting search');
        self::assertContains('cheap', $phrases, 'a word no other row holds is still a drain');

        // A pair is held to the same rule as its words: the selling row holds all three.
        $pair = array_merge($rows, [self::row('cheap tickets now', 30.0, 1.0)]);
        $phrases = array_column(self::cpa()->wordDrains($pair), 'phrase');
        self::assertNotContains('cheap', $phrases);
        self::assertNotContains('tickets', $phrases);
        self::assertNotContains('cheap tickets', $phrases);
        self::assertContains('free', $phrases);

        // A row with no spend and no sale was never judged: its words are not ours to block either.
        $unjudged = array_merge($rows, [self::row('free trial', 0.0, 0.0)]);
        self::assertNotContains('free', array_column(self::cpa()->wordDrains($unjudged), 'phrase'));

        // A row that is waste but sold is bid down, not cut: a phrase negative would block it as well.
        $soldAtALoss = array_merge($rows, [self::row('free gift', 1000.0, 1.0)]);
        $phrases = array_column(self::cpa()->wordDrains($soldAtALoss), 'phrase');
        self::assertNotContains('free', $phrases, 'blocks the search that sold, at a loss');
        self::assertContains('cheap', $phrases);

        // So is a row whose sale was among the clicks the report leaves out, read or not.
        $elsewhere = array_merge($rows, [self::row('free socks', 600.0, 0.0) + ['converted_elsewhere' => 1]]);
        self::assertNotContains('free', array_column(self::cpa()->wordDrains($elsewhere), 'phrase'));
        $vetoed = self::cpa()->wordDrains($rows, false, WasteScorer::gramsOf('Free delivery'));
        self::assertNotContains('free', array_column($vetoed, 'phrase'), 'a converting row only the left-out clicks hold');
        self::assertContains('cheap', array_column($vetoed, 'phrase'));
    }

    public function testNoPhraseNegativesFromATruncatedBreakdown(): void
    {
        $rows = [
            self::row('free shoes', 500.0, 0.0),
            self::row('free boots', 500.0, 0.0),
            self::row('free sandals', 500.0, 0.0),
        ];
        self::assertSame(['free'], array_column(self::cpa()->wordDrains($rows, false), 'phrase'));
        self::assertSame([], self::cpa()->wordDrains($rows, true), 'the rows past the cut were never read');
    }

    public function testAReportWithTooManyDistinctTermsDoesNotSuggestPartialPhrases(): void
    {
        $rows = [
            self::row('free shoes', 500.0, 0.0),
            self::row('free boots', 500.0, 0.0),
            self::row('free sandals', 500.0, 0.0),
        ];
        self::assertSame(['free'], array_column(self::cpa()->wordDrains($rows), 'phrase'));

        for ($row = 0; $row < 1500; $row++) {
            $terms = [];
            for ($term = 0; $term < 20; $term++) {
                $terms[] = "term-{$row}-{$term}";
            }
            $rows[] = self::row(implode(' ', $terms), 500.0, 0.0);
        }
        self::assertNull(WasteScorer::wordDrainCandidates($rows));
        self::assertSame([], self::cpa()->wordDrains($rows));
        self::assertCount(count($rows), self::cpa()->score($rows));
    }

    public function testWordDrainsSkipNamesThatAreNotText(): void
    {
        self::assertSame([], self::cpa()->wordDrains([
            ['name' => null, 'total_cost' => 500.0, 'total_leads' => 0],
            ['name' => "\xff\xfe", 'total_cost' => 500.0, 'total_leads' => 0],
        ]));
    }
}
