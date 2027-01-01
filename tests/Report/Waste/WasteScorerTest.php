<?php

declare(strict_types=1);

namespace Tests\Report\Waste;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\Waste\WasteFixes;
use Prosper202\Report\Waste\WasteModel;
use Prosper202\Report\Waste\WasteScorer;

/**
 * Odds, actions and verdicts against a prior fitted to the breakdown's own
 * rows. The odds are checked against the prior's own chances where they
 * are a function of them, and against what the old fixed prior (one
 * conversion at the target) answered where the fit was meant to change
 * them; the calibration itself is WasteCalibrationTest's. The actions
 * follow the Wasted Spend Finder's engine, except that a row that converted
 * is never cut.
 */
final class WasteScorerTest extends TestCase
{
    /**
     * Thirty rows of a healthy account: costs from $300 to $1460, costs per
     * sale around $35 (from $25 to $45) against a $50 target.
     *
     * @return list<array<string, mixed>>
     */
    private static function healthy(): array
    {
        $rows = [];
        for ($i = 0; $i < 30; $i++) {
            $cost = 300.0 + 40.0 * $i;
            $rows[] = self::row("healthy $i", $cost, round($cost / (35.0 * (1.0 + 0.3 * sin($i)))));
        }

        return $rows;
    }

    /** @param list<array<string, mixed>> $rows */
    private static function scorer(array $rows, ?WasteModel $model = null): WasteScorer
    {
        $model ??= WasteModel::settle(
            50.0,
            null,
            null,
            array_sum(array_column($rows, 'total_cost')),
            array_sum(array_column($rows, 'total_leads')),
            0.0
        );

        return WasteScorer::fitted($model, $rows);
    }

    private static function cpa(): WasteScorer
    {
        return self::scorer(self::healthy());
    }

    private static function row(string $name, float $cost, float $leads, float $income = 0.0): array
    {
        return ['id' => crc32($name), 'name' => $name, 'total_clicks' => 10, 'total_cost' => $cost, 'total_leads' => $leads, 'total_income' => $income];
    }

    /**
     * Under the old prior, Gamma(1, target), a row with no clicks was 63%
     * sure to be over target and a row with no sale was 90% sure at 1.3
     * targets of spend. On a healthy account the rows say otherwise: a
     * row starts as a typical row, which is under target.
     */
    public function testARowWithLittleSpendStartsAsATypicalRow(): void
    {
        $s = self::cpa();
        $none = $s->judge(0.01, 0.0, 0.0)['sure_over_target'];
        self::assertLessThan(10, $none, 'no data: the share of rows over target, not 63%');
        foreach ([66.0, 100.0, 150.0] as $cost) {
            $j = $s->judge($cost, 0.0, 0.0);
            self::assertNotSame('waste', $j['verdict'], "\$$cost with no sale, where a sale costs \$35");
            self::assertLessThan(70, $j['sure_over_target'], "\$$cost with no sale");
        }
        $d = $s->describePrior();
        self::assertSame(30, $d['rows']);
        self::assertEqualsWithDelta(35.0, $d['typical_cpa'], 3.0);
    }

    /**
     * A row that sold nothing on the price of a dozen of the others' sales
     * is plainly not like them, however closely they agree.
     */
    public function testARowThatPlainlyDiffersIsCalled(): void
    {
        $s = self::cpa();
        $j = $s->judge(400.0, 0.0, 0.0);
        self::assertSame('waste', $j['verdict']);
        self::assertSame('cut', $j['action']);
        self::assertSame(-100, $j['bid_adjust']);
        self::assertGreaterThanOrEqual(90, $j['sure_over_target']);
        self::assertGreaterThan(0.9, $s->prior()->overTarget(0.0, 400.0, 50.0)[2]);
        self::assertLessThan(400.0, $j['spend_to_be_sure']);
        self::assertGreaterThan(50.0, $j['spend_to_be_sure']);
    }

    /**
     * The overspend is what the row's sales are expected not to pay for,
     * over its posterior: cost × E[(1 − target × rate)⁺], not its observed
     * cost less its sales at target (which, taken from the rows picked for
     * looking worst, overstated the waste two to four times).
     */
    public function testOverspendIsTheExpectedShortfall(): void
    {
        $s = self::cpa();
        foreach ([[400.0, 0.0], [1000.0, 10.0], [400.0, 1.0], [400.0, 7.0]] as [$cost, $leads]) {
            $j = $s->judge($cost, $leads, 0.0);
            $share = $s->prior()->overTarget($leads, $cost, 50.0)[1];
            self::assertEqualsWithDelta(round($cost * $share, 2), $j['overspend'], 0.005, "$leads sales on \$$cost");
        }
        // Shrunk toward the typical row, the waste of a row with a few sales is below its observed overspend.
        $j = $s->judge(1000.0, 10.0, 0.0);
        self::assertLessThan(500.0, $j['overspend']);
        self::assertGreaterThan(0.0, $j['overspend']);
    }

    /**
     * A bid-down is sized at the 75th percentile of the row's rate (the
     * 25th of its cost per conversion), so it is never deeper than the raw
     * cost per conversion asks, and it is the cut that percentile needs.
     */
    public function testABidDownIsSizedAtTheConservativeQuantile(): void
    {
        $s = self::cpa();
        $j = $s->judge(1000.0, 10.0, 0.0);
        self::assertSame('bid_down', $j['action']);
        $share = 50.0 * $s->prior()->rateQuantile(10.0, 1000.0, WasteModel::BID_QUANTILE);
        $expected = -(int) min(90, 5 * floor((1.0 - $share) * 20.0 + 1e-9));
        self::assertSame($expected, $j['bid_adjust']);
        self::assertGreaterThan(-50, $j['bid_adjust'], 'the raw $100 a sale asks for -50%');
        self::assertLessThan(0, $j['bid_adjust']);
    }

    /**
     * A cut goes on a list that stops the row's traffic (an exact negative,
     * an exclusion, a pause), and a row that converted is never put there,
     * however far over its target: it is bid down, at most 90%.
     */
    public function testAConvertingRowFarOverItsTargetIsBidDownNeverCut(): void
    {
        $s = self::cpa();
        $j = $s->judge(1000.0, 1.0, 0.0);
        self::assertSame('waste', $j['verdict']);
        self::assertSame('bid_down', $j['action']);
        self::assertGreaterThanOrEqual(-90, $j['bid_adjust']);
        self::assertLessThan(-50, $j['bid_adjust']);

        // No sale among the clicks judged, but one among those left out (an owner's or a repeat visit's).
        $elsewhere = $s->judge(400.0, 0.0, 0.0, 1.0);
        self::assertSame('bid_down', $elsewhere['action']);
        self::assertGreaterThanOrEqual(-90, $elsewhere['bid_adjust']);
        $scored = $s->score([self::row('sold once, unjudged', 400.0, 0.0) + ['converted_elsewhere' => 1]]);
        self::assertSame('bid_down', $scored[0]['action']);
        self::assertSame('cut', $s->judge(400.0, 0.0, 0.0)['action'], 'the same row with no sale anywhere');
    }

    /**
     * spend_to_be_sure is rounded up to cents: at it the row is 90% sure,
     * a cent under it is not.
     */
    public function testSpendThresholdMatchesTheActionsConfidence(): void
    {
        $scorer = self::cpa();
        foreach ([[0.0, 0.0, 'cut'], [3.0, 0.0, 'bid_down'], [0.0, 1.0, 'bid_down']] as [$leads, $elsewhere, $action]) {
            $beforeSpend = $scorer->judge(0.0, $leads, 0.0, $elsewhere);
            self::assertNull($beforeSpend['action']);
            $threshold = $beforeSpend['spend_to_be_sure'];
            self::assertSame($threshold, round($threshold, 2));
            $below = $scorer->judge($threshold - 0.01, $leads, 0.0, $elsewhere);
            $at = $scorer->judge($threshold, $leads, 0.0, $elsewhere);

            self::assertSame($action, $at['action'], "$leads sales, $elsewhere elsewhere");
            self::assertLessThan(90, $below['sure_over_target'], "$action below the threshold");
            self::assertGreaterThanOrEqual(90, $at['sure_over_target'], "$action at the threshold");
            self::assertSame('waste', $at['verdict']);
            self::assertSame($threshold, $at['spend_to_be_sure']);
        }
    }

    /**
     * Spend from clicks whose sales are not in yet is not spend without
     * sales: a row whose spend is mostly from today reads by its matured
     * spend, and one with under a target of it is never waste.
     */
    public function testSpendStillCollectingSalesIsNotReadAsWaste(): void
    {
        $s = self::cpa();
        $grown = $s->judge(400.0, 0.0, 0.0);
        $young = $s->judge(400.0, 0.0, 0.0, maturedCost: 40.0);
        self::assertSame('waste', $grown['verdict']);
        self::assertNotSame('waste', $young['verdict']);
        self::assertSame(40.0, $young['matured_cost']);
        self::assertLessThan($grown['sure_over_target'], $young['sure_over_target']);

        $scored = $s->score([
            self::row('today', 400.0, 0.0) + ['matured_cost' => 40.0],
            self::row('last month', 400.0, 0.0),
        ]);
        $byName = array_column($scored, null, 'name');
        self::assertSame('waste', $byName['last month']['verdict']);
        self::assertNotSame('waste', $byName['today']['verdict']);
    }

    public function testAWinner(): void
    {
        $j = self::cpa()->judge(300.0, 20.0, 0.0);
        self::assertSame('winner', $j['verdict']);
        self::assertSame(0.0, round($j['overspend'], 2));
        self::assertNull($j['action'], 'a row within its target has nothing to fix');
        self::assertNull($j['bid_adjust']);
        self::assertGreaterThanOrEqual(90, $j['sure']);
    }

    public function testOneSaleIsNeverAWinner(): void
    {
        self::assertSame('ok', self::cpa()->judge(1.0, 1.0, 0.0)['verdict']);
    }

    public function testRoasRowsAreJudgedByTheirRevenue(): void
    {
        $rows = [];
        foreach (self::healthy() as $row) {
            $rows[] = ['total_income' => $row['total_leads'] * 200.0] + $row;
        }
        $model = WasteModel::settle(
            null,
            null,
            null,
            array_sum(array_column($rows, 'total_cost')),
            array_sum(array_column($rows, 'total_leads')),
            array_sum(array_column($rows, 'total_income'))
        );
        $s = self::scorer($rows, $model);
        $j = $s->judge(500.0, 0.0, 0.0);
        // No sale of its own: worth one account-average sale, $200.
        self::assertSame(200.0, $j['target_cpa']);
        // The same spend that earned twice its cost is no waste.
        $earner = $s->judge(500.0, 4.0, 1000.0);
        self::assertNotSame('waste', $earner['verdict']);
        $why = '$125 a sale against $240: only the slim chance it is worse';
        self::assertLessThan(0.05 * 500.0, $earner['overspend'], $why);
    }

    public function testRefundsBelowZeroReadAsNothingEarned(): void
    {
        $rows = self::healthy();
        $model = WasteModel::settle(null, null, null, 1000.0, 10.0, 2000.0);
        $s = self::scorer($rows, $model);
        $refunded = $s->score([...$rows, self::row('refunded', 500.0, 0.0, -30.0)]);
        $plain = $s->score([...$rows, self::row('refunded', 500.0, 0.0, 0.0)]);
        $find = static fn (array $scored): array
            => array_values(array_filter($scored, static fn (array $r): bool => $r['name'] === 'refunded'))[0];
        self::assertSame($find($plain)['sure'], $find($refunded)['sure']);
        self::assertSame($find($plain)['overspend'], $find($refunded)['overspend']);
    }

    /**
     * A row is judged by a prior fitted without it: what its own figures put
     * into the fit cannot vouch for it. Fitted once with the row selling
     * nothing and once with it selling like the rest, it is judged the same.
     */
    public function testARowIsJudgedByAPriorFittedWithoutIt(): void
    {
        $lost = self::row('probe', 3000.0, 0.0);
        $model = WasteModel::settle(50.0, null, null, 1000.0, 10.0, 0.0);
        $judged = [];
        foreach ([$lost, self::row('probe', 3000.0, 86.0)] as $inFit) {
            $judged[] = array_intersect_key(
                self::scorer([...self::healthy(), $inFit], $model)->score([$lost])[0],
                array_flip(['sure', 'sure_over_target', 'overspend', 'verdict'])
            );
        }
        self::assertSame($judged[0], $judged[1]);
        self::assertSame('waste', $judged[0]['verdict']);
    }

    /**
     * The rows a row is judged by may all be poor ones: three countries that
     * earn and one that sells almost nothing, whichever of them share a
     * fold. A country's 32 sales or more say what it costs a sale.
     */
    public function testARowThatEarnsIsReadByItsOwnSalesBesideAPoorOne(): void
    {
        $countries = ['Canada' => [1069.4, 86], 'Australia' => [837.87, 59], 'Germany' => [681.96, 32], 'Brazil' => [859.49, 1]];
        for ($try = 0; $try < 80; $try++) {
            $rows = [];
            foreach ($countries as $name => [$cost, $sales]) {
                $rows[] = ['id' => 1000 * $try + count($rows)] + self::row($name, $cost, $sales, 40.0 * $sales);
            }
            foreach (self::scorer($rows, WasteModel::settle(null, null, null, 3448.72, 178, 7120.0))->score($rows) as $row) {
                [$cost, $sales] = $countries[$row['name']];
                if ($row['name'] === 'Brazil') {
                    self::assertSame('waste', $row['verdict'], "Brazil in try $try");
                    continue;
                }
                self::assertSame('winner', $row['verdict'], "{$row['name']} in try $try");
                self::assertEqualsWithDelta($cost / $sales, $row['est_cpa'], 0.06 * $cost / $sales, "{$row['name']} in try $try");
            }
        }
    }

    /** Two sources that lose and four that do not, under every numbering: the figures are the same, so the odds are. */
    public function testAFewRowsOddsDoNotHangOnTheirIds(): void
    {
        $sources = [
            'Chat' => [671.1, 1], 'Brand' => [5.3, 14], 'Display' => [447.4, 0],
            'Social' => [90.4, 2], 'Small' => [1.9, 1], 'Lone' => [1.9, 0],
        ];
        $model = WasteModel::settle(null, null, 160.0, 1218.0, 18, 2880.0);
        $first = null;
        for ($try = 0; $try < 40; $try++) {
            $rows = [];
            foreach ($sources as $name => [$cost, $sales]) {
                $rows[] = ['id' => $try + count($rows)] + self::row($name, $cost, $sales);
            }
            $odds = array_column(self::scorer($rows, $model)->score($rows), 'sure_over_target', 'name');
            $first ??= $odds;
            self::assertSame($first, $odds, "numbered from $try");
        }
        self::assertGreaterThanOrEqual(90, min($first['Chat'], $first['Display']));
    }

    public function testScoreSortsWasteFirstAndSkipsEmptyRows(): void
    {
        $rows = [
            ...self::healthy(),
            self::row('nothing', 0.0, 0.0),
            self::row('cut', 400.0, 0.0),
            self::row('bid', 1000.0, 10.0),
            self::row('win', 300.0, 20.0),
        ];
        $scored = self::cpa()->score($rows);
        self::assertCount(33, $scored, 'the row with no spend and no sale is left out');
        // Nothing on eleven typical sales' spend is read as a row of another kind, all but lost.
        self::assertSame(['cut', 'bid'], array_column(array_slice($scored, 0, 2), 'name'));
        self::assertGreaterThan($scored[1]['overspend'], $scored[0]['overspend']);
        self::assertSame(['waste', 'waste'], array_column(array_slice($scored, 0, 2), 'verdict'));
        self::assertArrayNotHasKey('spend_to_be_sure', $scored[0], 'a search per row, asked only of the rows listed');
        self::assertSame(10, $scored[0]['total_clicks']);

        $t = WasteScorer::totals($scored);
        $waste = array_values(array_filter($scored, static fn (array $r): bool => $r['verdict'] === 'waste'));
        self::assertSame(round(array_sum(array_column($waste, 'overspend')), 2), $t['wasted']);
        self::assertSame(count($waste), $t['wasted_rows']);
        self::assertSame(round($t['cut'] + $t['bid_down'], 2), $t['wasted']);
        self::assertSame(round(array_sum(array_column($scored, 'total_cost')), 2), $t['spend']);
        self::assertSame(33, $t['rows']);
        self::assertLessThanOrEqual(WasteModel::FALSE_SHARE_MAX + 0.01, $t['false_share']);
    }

    /**
     * The waste rows are chosen together: surest first, as many as keep the
     * expected share within target among them at 10% or under.
     */
    public function testTheWasteRowsKeepTheirExpectedFalseShare(): void
    {
        $rows = self::healthy();
        // Rows with no sale, from plainly wasting to borderline.
        foreach ([500, 400, 300, 250, 225, 200, 175, 150, 125, 100] as $i => $cost) {
            $rows[] = self::row("doubtful $i", (float) $cost, 0.0);
        }
        $scored = self::cpa()->score($rows);
        $waste = array_values(array_filter($scored, static fn (array $r): bool => $r['verdict'] === 'waste'));
        self::assertNotEmpty($waste);
        $wrong = array_sum(array_map(static fn (array $r): float => (100 - $r['sure_over_target']) / 100.0, $waste));
        self::assertLessThanOrEqual(WasteModel::FALSE_SHARE_MAX + 0.01, $wrong / count($waste));
        // Surer rows make room for one a row-by-row 90% rule would leave out.
        self::assertLessThan(90, min(array_column($waste, 'sure_over_target')), json_encode($waste));
        $watched = array_filter($scored, static fn (array $r): bool => $r['verdict'] === 'watch');
        foreach ($watched as $r) {
            self::assertGreaterThanOrEqual(70, $r['sure_over_target']);
        }
        foreach ($waste as $r) {
            self::assertGreaterThanOrEqual(70, $r['sure_over_target']);
            self::assertNotNull($r['action']);
        }
    }

    public function testTotalsAndFixListsKeepSubCentSpendUntilAfterSumming(): void
    {
        $model = WasteModel::settle(0.0001, null, null, 0.4, 0, 0);
        $rows = [];
        for ($i = 0; $i < 100; $i++) {
            $rows[] = self::row('free ' . $i, 0.004, 0.0);
        }
        $scorer = WasteScorer::fitted($model, $rows);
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
            ...self::healthy(),
            self::row('flowers for delivery', 400.0, 0.0),
            self::row('flowers and delivery', 400.0, 0.0),
            self::row('flowers with delivery', 400.0, 0.0),
            self::row('flowers roses', 5.0, 2.0),
            self::row('local delivery', 5.0, 2.0),
        ];
        self::assertSame([], self::scorer($rows)->wordDrains($rows));
        foreach (['flowers delivery east', 'flowers delivery west', 'flowers delivery north'] as $query) {
            $rows[] = self::row($query, 400.0, 0.0);
        }
        $drains = self::scorer($rows)->wordDrains($rows);
        self::assertSame(['flowers delivery'], array_column($drains, 'phrase'));
        self::assertSame(3, $drains[0]['rows']);
        self::assertGreaterThan(0.0, $drains[0]['overspend']);
        self::assertLessThanOrEqual(1200.0, $drains[0]['overspend']);
    }

    public function testPhraseNegativesCannotSpanMatchingSignificantSymbols(): void
    {
        $rows = [
            ...self::healthy(),
            self::row('socks & shoes', 400.0, 0.0),
            self::row('socks&shoes', 400.0, 0.0),
            self::row('socks * shoes', 400.0, 0.0),
            self::row('socks for snow', 5.0, 2.0),
            self::row('shoes for snow', 5.0, 2.0),
        ];
        self::assertSame([], self::scorer($rows)->wordDrains($rows));
    }

    public function testAFigureThatIsNotANumberIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        self::cpa()->score([['name' => 'x', 'total_cost' => 'lots', 'total_leads' => 0]]);
    }

    public function testWordDrainsFindTheWordsThatLoseMoney(): void
    {
        $rows = [
            ...self::healthy(),
            self::row('free shoes', 400.0, 0.0),
            self::row('free shoes online', 420.0, 0.0),
            self::row('shoes free download', 390.0, 0.0),
            self::row('the free stuff', 380.0, 0.0),
            self::row('the best running shoes', 60.0, 3.0),
            self::row('the best running shoes', 60.0, 3.0),
        ];
        $drains = self::scorer($rows)->wordDrains($rows);
        self::assertSame(['free'], array_column($drains, 'phrase'));
        self::assertSame(4, $drains[0]['rows']);
        self::assertSame(1590.0, $drains[0]['total_cost']);
        self::assertGreaterThan(1000.0, $drains[0]['overspend']);
        self::assertLessThanOrEqual(1590.0, $drains[0]['overspend']);
        self::assertGreaterThanOrEqual(90, $drains[0]['sure']);
        self::assertSame(['free shoes', 'free shoes online', 'shoes free download'], $drains[0]['examples']);
    }

    public function testAPairCoveredByOneOfItsWordsIsLeftOut(): void
    {
        $rows = [
            ...self::healthy(),
            self::row('cheap tickets a', 400.0, 0.0),
            self::row('cheap tickets b', 400.0, 0.0),
            self::row('cheap tickets c', 400.0, 0.0),
        ];
        self::assertSame(['cheap', 'tickets'], array_column(self::scorer($rows)->wordDrains($rows), 'phrase'));
    }

    /**
     * The account is far over target ($1504 for 2 conversions against $20).
     * Its rows make a new row likely over target too, which the odds may
     * say; but a row that has not spent one target's worth has not shown
     * anything of its own and is never called waste.
     */
    public function testARowWithAlmostNoDataIsNotSureFromTheAccountAlone(): void
    {
        $rows = [self::row('a', 1000.0, 1.0, 150.0), self::row('b', 504.0, 1.0, 150.0)];
        $models = [
            'cpa' => WasteModel::settle(20.0, null, null, 1504.0, 2.0, 300.0),
            'roas' => WasteModel::settle(null, null, null, 1504.0, 2.0, 300.0),
        ];
        foreach ($models as $mode => $model) {
            $s = self::scorer($rows, $model);
            foreach ([0.50, 0.01] as $cost) {
                $j = $s->judge($cost, 0.0, 0.0);
                self::assertNotSame('waste', $j['verdict'], "$mode: a \$$cost row with no sale");
                self::assertGreaterThanOrEqual(0.0, $j['spend_to_be_sure'], "$mode: a \$$cost row with no sale");
            }
        }
    }

    /**
     * A phrase negative blocks every search containing it, so a word that
     * also appears in a row the model does not call waste would block that
     * row too, a converting one included.
     */
    public function testAWordInARowThatIsNotWasteIsNoPhraseNegative(): void
    {
        $rows = [
            ...self::healthy(),
            self::row('free shoes', 500.0, 0.0),
            self::row('free boots', 500.0, 0.0),
            self::row('free sandals', 500.0, 0.0),
            self::row('cheap tickets a', 400.0, 0.0),
            self::row('cheap tickets b', 400.0, 0.0),
            self::row('cheap tickets c', 400.0, 0.0),
        ];
        $drains = static fn (array $rows): array => array_column(self::scorer($rows)->wordDrains($rows), 'phrase');
        $before = $drains($rows);
        self::assertContains('free', $before);
        self::assertContains('cheap', $before);

        $phrases = $drains([...$rows, self::row('Free running-shoes, sale!', 4.0, 2.0, 300.0)]);
        self::assertNotContains('free', $phrases, 'blocks the converting search');
        self::assertContains('cheap', $phrases, 'a word no other row holds is still a drain');

        // A pair is held to the same rule as its words: the selling row holds all three.
        $phrases = $drains([...$rows, self::row('cheap tickets now', 30.0, 1.0)]);
        self::assertNotContains('cheap', $phrases);
        self::assertNotContains('tickets', $phrases);
        self::assertNotContains('cheap tickets', $phrases);
        self::assertContains('free', $phrases);

        // A row with no spend and no sale was never judged: its words are not ours to block either.
        self::assertNotContains('free', $drains([...$rows, self::row('free trial', 0.0, 0.0)]));

        // A row that is waste but sold is bid down, not cut: a phrase negative would block it as well.
        $phrases = $drains([...$rows, self::row('free gift', 1000.0, 1.0)]);
        self::assertNotContains('free', $phrases, 'blocks the search that sold, at a loss');
        self::assertContains('cheap', $phrases);

        // So is a row whose sale was among the clicks the report leaves out, read or not.
        self::assertNotContains('free', $drains([...$rows, self::row('free socks', 600.0, 0.0) + ['converted_elsewhere' => 1]]));
        $vetoed = array_column(self::scorer($rows)->wordDrains($rows, false, WasteScorer::gramsOf('Free delivery')), 'phrase');
        self::assertNotContains('free', $vetoed, 'a converting row only the left-out clicks hold');
        self::assertContains('cheap', $vetoed);
    }

    public function testNoPhraseNegativesFromATruncatedBreakdown(): void
    {
        $rows = [
            ...self::healthy(),
            self::row('free shoes', 500.0, 0.0),
            self::row('free boots', 500.0, 0.0),
            self::row('free sandals', 500.0, 0.0),
        ];
        $s = self::scorer($rows);
        self::assertSame(['free'], array_column($s->wordDrains($rows, false), 'phrase'));
        self::assertSame([], $s->wordDrains($rows, true), 'the rows past the cut were never read');
    }

    public function testAReportWithTooManyDistinctTermsDoesNotSuggestPartialPhrases(): void
    {
        $rows = [
            ...self::healthy(),
            self::row('free shoes', 500.0, 0.0),
            self::row('free boots', 500.0, 0.0),
            self::row('free sandals', 500.0, 0.0),
        ];
        self::assertSame(['free'], array_column(self::scorer($rows)->wordDrains($rows), 'phrase'));

        for ($row = 0; $row < 1500; $row++) {
            $terms = [];
            for ($term = 0; $term < 20; $term++) {
                $terms[] = "term-{$row}-{$term}";
            }
            $rows[] = self::row(implode(' ', $terms), 500.0, 0.0);
        }
        self::assertNull(WasteScorer::wordDrainCandidates($rows));
        $s = self::scorer($rows);
        self::assertSame([], $s->wordDrains($rows));
        self::assertCount(count($rows), $s->score($rows));
    }

    public function testWordDrainsSkipNamesThatAreNotText(): void
    {
        $rows = [
            ...self::healthy(),
            ['name' => null, 'total_cost' => 500.0, 'total_leads' => 0],
            ['name' => "\xff\xfe", 'total_cost' => 500.0, 'total_leads' => 0],
        ];
        $phrases = array_column(self::scorer($rows)->wordDrains($rows), 'phrase');
        $others = array_filter($phrases, static fn (string $p): bool => !str_starts_with($p, 'healthy'));
        self::assertSame([], array_values($others));
    }
}
