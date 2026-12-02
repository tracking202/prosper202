<?php

declare(strict_types=1);

namespace Tests\Report\Waste;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\Waste\WasteModel;
use Prosper202\Report\Waste\WasteScorer;

/**
 * Odds and verdicts. The expected odds were found by integrating the gamma
 * density numerically, not by the code under test; the actions and verdicts
 * follow the Wasted Spend Finder's engine.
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
        self::assertEqualsWithDelta(0.9990881180344492, $j['odds'], 1e-9);
        self::assertSame(99, $j['sure']);
        self::assertSame(300.0, $j['overspend']);
        self::assertSame(50.0, $j['target_cpa']);
        self::assertSame(350.0, $j['est_cpa']);
        self::assertEqualsWithDelta(50.0 * log(10.0) - 50.0, $j['spend_to_be_sure'], 0.01);
    }

    public function testLessSureRowsAreWatchedOrLeftAlone(): void
    {
        $watch = self::cpa()->judge(40.0, 0.0, 0.0);
        self::assertSame('watch', $watch['verdict']);
        self::assertEqualsWithDelta(0.8347011117784152, $watch['odds'], 1e-9);
        self::assertSame(83, $watch['sure']);

        $ok = self::cpa()->judge(10.0, 0.0, 0.0);
        self::assertSame('ok', $ok['verdict']);
        self::assertSame(69, $ok['sure']);
    }

    public function testAConvertingRowOverTargetIsBidDownJudgedAgainstTheMargin(): void
    {
        // 10 sales for $1000: $100 each against $50, earning half its spend.
        $j = self::cpa()->judge(1000.0, 10.0, 0.0);
        self::assertSame('bid_down', $j['action']);
        self::assertSame(-50, $j['bid_adjust']);
        self::assertEqualsWithDelta(0.9460822306216924, $j['odds'], 1e-9);
        self::assertSame(94, $j['sure']);
        self::assertSame(99, $j['sure_over_target']);
        self::assertSame('waste', $j['verdict']);
        self::assertSame(500.0, $j['overspend']);
    }

    public function testHalfwayAdjustmentsRoundUpAsTheEngineDoes(): void
    {
        // 7 sales for $400: allowed $350, a share of 0.875, so -12.5% rounds to -10 (not -15).
        $j = self::cpa()->judge(400.0, 7.0, 0.0);
        self::assertSame('bid_down', $j['action']);
        self::assertSame(-10, $j['bid_adjust']);
        self::assertEqualsWithDelta(0.43105876111784186, $j['odds'], 1e-9);
        self::assertSame(67, $j['sure_over_target']);
        self::assertSame('ok', $j['verdict']);
    }

    public function testAConvertingRowFarUnderItsShareIsCut(): void
    {
        // 1 sale for $400: allowed $50, a share of 0.125, under 0.3.
        $j = self::cpa()->judge(400.0, 1.0, 0.0);
        self::assertSame('cut', $j['action']);
        self::assertSame(-100, $j['bid_adjust']);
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
        self::assertEqualsWithDelta(0.9502129316321485, $j['odds'], 1e-9);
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
            self::row('watch', 40.0, 0.0),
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
        self::assertSame(40.0, $t['watch']);
        self::assertSame(1, $t['watch_rows']);
        self::assertSame(1650.0, $t['spend']);
        self::assertSame(5, $t['rows']);
    }

    public function testAFigureThatIsNotANumberIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        self::cpa()->score([['name' => 'x', 'total_cost' => 'lots', 'total_leads' => 0]]);
    }

    public function testWordDrainsFindTheWordsThatLoseMoney(): void
    {
        $drains = self::cpa()->wordDrains([
            self::row('free shoes', 100.0, 0.0),
            self::row('free shoes online', 120.0, 0.0),
            self::row('shoes free download', 90.0, 0.0),
            self::row('the free stuff', 80.0, 0.0),
            self::row('the best running shoes', 60.0, 3.0),
            self::row('the best running shoes', 60.0, 3.0),
        ]);
        self::assertSame(['free'], array_column($drains, 'phrase'));
        self::assertSame(4, $drains[0]['rows']);
        self::assertSame(390.0, $drains[0]['total_cost']);
        self::assertSame(390.0, $drains[0]['overspend']);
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

    public function testWordDrainsSkipNamesThatAreNotText(): void
    {
        self::assertSame([], self::cpa()->wordDrains([
            ['name' => null, 'total_cost' => 500.0, 'total_leads' => 0],
            ['name' => "\xff\xfe", 'total_cost' => 500.0, 'total_leads' => 0],
        ]));
    }
}
