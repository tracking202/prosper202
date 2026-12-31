<?php

declare(strict_types=1);

namespace Tests\Report\LateSales;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\LateSales\LagCurve;
use Prosper202\Report\LateSales\LateSalesEstimate;
use Prosper202\Report\LateSales\NegativeBinomial;

final class LateSalesEstimateTest extends TestCase
{
    /** 2026-12-02 12:00 UTC. */
    private const int NOW = 1796212800;

    private const string TODAY = '2026-12-02';
    private const string YESTERDAY = '2026-12-01';

    /**
     * @param array<int, int> $lags
     * @return array<string, mixed>
     */
    private static function source(?int $id, array $lags, int $after = 0, int $todaySales = 1, int $yesterdaySales = 10, int $historyClicks = 0): array
    {
        $todayStart = self::NOW - 12 * 3600;

        return [
            'id' => $id,
            'name' => $id === null ? null : "Source $id",
            'days' => [
                self::YESTERDAY => ['clicks' => 1000, 'cost' => 100.0, 'income' => 40.0 * $yesterdaySales, 'sales' => $yesterdaySales],
                self::TODAY => ['clicks' => 600, 'cost' => 60.0, 'income' => 40.0 * $todaySales, 'sales' => $todaySales],
            ],
            'hours' => [
                self::YESTERDAY => [[$todayStart - 86400, 500], [$todayStart - 3600, 500]],
                self::TODAY => [[$todayStart, 300], [self::NOW - 1800, 300]],
            ],
            'lags' => $lags,
            'after_horizon' => $after,
            'history_clicks' => $historyClicks,
            'history_sales' => $historyClicks > 0 ? array_sum($lags) + $after : 0,
            'history_income' => $historyClicks > 0 ? 7.5 * (array_sum($lags) + $after) : 0.0,
        ];
    }

    /**
     * One source with only today's clicks, each [seconds old, clicks], and
     * a history of $historyClicks clicks whose $historySales sales came on
     * day 3 or later.
     *
     * @param list<array{0: int, 1: int}> $ages
     * @return array<string, mixed>
     */
    private static function today(array $ages, int $sales, int $historyClicks = 0, int $historySales = 0, float $cost = 500.0): array
    {
        $hours = array_map(static fn (array $a): array => [self::NOW - $a[0], $a[1]], $ages);

        return [
            'id' => 1,
            'name' => 'Source 1',
            'days' => [self::TODAY => ['clicks' => array_sum(array_column($ages, 1)), 'cost' => $cost, 'income' => 50.0 * $sales, 'sales' => $sales]],
            'hours' => [self::TODAY => $hours],
            'lags' => $historySales > 0 ? [50 => $historySales] : [],
            'after_horizon' => 0,
            'history_clicks' => $historyClicks,
            'history_sales' => $historySales,
            'history_income' => 50.0 * $historySales,
        ];
    }

    /**
     * Every row an answer serves: the days, each source's days and totals,
     * and the totals.
     *
     * @param array<string, mixed> $answer
     * @return list<array<string, mixed>>
     */
    private static function rows(array $answer): array
    {
        $rows = [...$answer['days'], $answer['totals']];
        foreach ($answer['sources'] as $source) {
            array_push($rows, $source['totals'], ...$source['days']);
        }

        return $rows;
    }

    /** A click is one sale at most, so no row expects more sales than it has clicks. */
    private static function assertBounded(array $answer, string $case): void
    {
        foreach (self::rows($answer) as $row) {
            $label = $case . ' ' . json_encode($row);
            if ($row['sales_expected'] === null) {
                foreach (['sales_to_come', 'sales_low', 'sales_high', 'share_arrived', 'income_expected', 'cpa_expected', 'roi_expected'] as $key) {
                    self::assertNull($row[$key], "$key: $label");
                }
                self::assertFalse($row['estimate_known'], $label);
                continue;
            }
            self::assertTrue($row['estimate_known'], $label);
            self::assertLessThanOrEqual($row['total_clicks'], $row['sales_expected'], $label);
            self::assertLessThanOrEqual($row['total_clicks'], $row['sales_high'], $label);
            self::assertLessThanOrEqual($row['sales_high'], $row['sales_low'], $label);
            self::assertGreaterThanOrEqual($row['sales_seen'], $row['sales_low'], $label);
        }
    }

    public function testOneSaleOnYoungClicksNeverExpectsMoreSalesThanClicks(): void
    {
        $cases = [
            'one click an hour old' => [[[3600, 1]], 1],
            '100 clicks a minute old' => [[[60, 100]], 1],
            '20 clicks half an hour old' => [[[1800, 20]], 1],
            '1000 clicks two hours old, 300 sales' => [[[7200, 1000]], 300],
            '1000 clicks within the hour' => [[[3600, 500], [600, 500]], 1],
        ];
        foreach ($cases as $name => [$ages, $sales]) {
            foreach (array_keys(LagCurve::PRESETS) as $preset) {
                foreach ([[0, 0], [4000, 40]] as [$historyClicks, $historySales]) {
                    $answer = LateSalesEstimate::build([self::TODAY], ['1' => self::today($ages, $sales, $historyClicks, $historySales)], self::NOW, 30, $preset);
                    self::assertBounded($answer, "$name, $preset, history $historyClicks/$historySales");
                }
            }
        }
    }

    public function testAYoungRunLeansOnTheHistoryRateEvenWithASaleOfItsOwn(): void
    {
        // 1% of the history's clicks converted, all on day 3 or later. One
        // sale in the first hour of 1000 clicks says little against that:
        // about 10 expected on every curve, not thousands.
        foreach (array_keys(LagCurve::PRESETS) as $preset) {
            $answer = LateSalesEstimate::build([self::TODAY], ['1' => self::today([[3600, 500], [600, 500]], 1, 4000, 40)], self::NOW, 30, $preset);
            self::assertGreaterThan(5.0, $answer['totals']['sales_expected'], $preset);
            self::assertLessThan(20.0, $answer['totals']['sales_expected'], $preset);
            self::assertLessThan(60, $answer['totals']['sales_high'], $preset);
        }
    }

    public function testAHistoryTooThinToBeARateLeavesAYoungRunNotKnown(): void
    {
        // A test click and its test sale a month ago, then 1000 real clicks
        // an hour old: one sale on two clicks is not a rate of one in two.
        $cases = [
            '1 sale on 2 clicks, none seen' => [2, 1, 0, ['days', 'long']],
            '1 sale on 3 clicks, 1 seen' => [3, 1, 1, ['long']],
            '1 sale on 10 clicks, none seen' => [10, 1, 0, ['days']],
            // Enough clicks for the run, too few sales to be a rate.
            '2 sales on 1000 clicks' => [1000, 2, 0, ['days']],
            // Enough sales, far too few clicks for the run.
            '3 sales on 3 clicks' => [3, 3, 0, ['days']],
            '3 sales on 99 clicks' => [99, 3, 0, ['days']],
        ];
        foreach ($cases as $name => [$historyClicks, $historySales, $seen, $presets]) {
            foreach ($presets as $preset) {
                $source = self::today([[3600, 1000]], $seen, $historyClicks, $historySales);
                $answer = LateSalesEstimate::build([self::TODAY], ['1' => $source], self::NOW, 30, $preset);
                $totals = $answer['totals'];
                self::assertFalse($totals['estimate_known'], "$name, $preset: " . json_encode($totals));
                self::assertNull($totals['sales_expected'], "$name, $preset");
                self::assertNull($totals['roi_expected'], "$name, $preset");
                self::assertNull($answer['sources'][0]['curve']['history_sales_per_click'], "$name, $preset");
                self::assertNull($answer['curve']['history_sales_per_click'], "$name, $preset");
            }
        }

        // At the floors the history is a rate: 3 sales, and a tenth of the
        // run's clicks.
        $at = self::today([[3600, 1000]], 0, 100, 3);
        $answer = LateSalesEstimate::build([self::TODAY], ['1' => $at], self::NOW, 30, 'days');
        self::assertTrue($answer['totals']['estimate_known']);
        self::assertSame(0.03, $answer['sources'][0]['curve']['history_sales_per_click']);
        self::assertLessThan(60, $answer['totals']['sales_high']);

        // A thin history on one source lends nothing to another with none.
        $thin = self::today([[3600, 20]], 0, 2, 1);
        $new = self::today([[3600, 1000]], 0);
        $new['id'] = 2;
        $answer = LateSalesEstimate::build([self::TODAY], ['1' => $thin, '2' => $new], self::NOW, 30, 'days');
        foreach ($answer['sources'] as $source) {
            self::assertFalse($source['totals']['estimate_known'], (string) $source['ppc_network_id']);
        }
        self::assertNull($answer['curve']['history_sales_per_click']);
    }

    public function testAHistoryOfEnoughSalesAndClicksStillStandsIn(): void
    {
        // 11 sales on 12 clicks for a run of 50: a high rate, but measured
        // on more clicks than the run's own would need.
        $at = self::today([[3600, 50]], 0, 12, 11);
        $answer = LateSalesEstimate::build([self::TODAY], ['1' => $at], self::NOW, 30, 'days');
        self::assertTrue($answer['totals']['estimate_known']);
        self::assertSame(round(11 / 12, 6), $answer['sources'][0]['curve']['history_sales_per_click']);
        self::assertGreaterThan(10.0, $answer['totals']['sales_to_come']);
    }

    public function testACostPerSaleIsNotShownOnLessThanOneExpectedSale(): void
    {
        // 50 clicks an hour old at 1%: about half a sale expected, which
        // would read as a cost per sale of twice the spend.
        $at = self::today([[3600, 50]], 0, 4000, 40);
        $answer = LateSalesEstimate::build([self::TODAY], ['1' => $at], self::NOW, 30, 'days');
        $totals = $answer['totals'];
        self::assertTrue($totals['estimate_known']);
        self::assertLessThan(1.0, $totals['sales_expected']);
        self::assertNull($totals['cpa_expected']);
        self::assertNotNull($totals['roi_expected']);
    }

    public function testWithNoHistoryAndTooLittleTimeTheEstimateIsNotKnown(): void
    {
        // A new account's first hour: no older clicks to measure a rate on,
        // and too little of its own clicks' sales can be in to measure one.
        // Neither a sale nor its absence is a projection.
        foreach ([0, 1] as $sales) {
            $answer = LateSalesEstimate::build([self::TODAY], ['1' => self::today([[3600, 500], [600, 500]], $sales)], self::NOW, 30, 'days');
            $totals = $answer['totals'];
            self::assertFalse($totals['estimate_known'], "$sales sales");
            self::assertNull($totals['sales_expected']);
            self::assertNull($totals['share_arrived']);
            self::assertNull($totals['cpa_expected']);
            self::assertSame($sales, $totals['sales_seen']);
            self::assertSame(1000, $totals['total_clicks']);
            self::assertFalse($answer['sources'][0]['totals']['estimate_known']);
            self::assertFalse($answer['days'][0]['estimate_known']);
        }

        // Days whose clicks have had the time measure their own rate.
        $old = self::source(1, [], 0, 2, 30);
        $old['hours'][self::YESTERDAY] = [[self::NOW - 4 * 86400, 1000]];
        $answer = LateSalesEstimate::build([self::YESTERDAY, self::TODAY], ['1' => $old], self::NOW, 30, 'fast');
        self::assertTrue($answer['totals']['estimate_known']);
        self::assertNotNull($answer['totals']['sales_expected']);
    }

    public function testNoRowExpectsMoreThanItsClicksOnAnyInput(): void
    {
        mt_srand(598);
        for ($run = 0; $run < 300; $run++) {
            $preset = array_keys(LagCurve::PRESETS)[mt_rand(0, 3)];
            $sources = [];
            foreach (range(1, mt_rand(1, 3)) as $id) {
                $ages = [];
                foreach (range(1, mt_rand(1, 4)) as $unused) {
                    $ages[] = [mt_rand(30, 12 * 3600), mt_rand(0, 3) === 0 ? mt_rand(1, 3) : mt_rand(1, 2000)];
                }
                $clicks = array_sum(array_column($ages, 1));
                $historyClicks = [0, 0, mt_rand(1, 50), mt_rand(100, 100000)][mt_rand(0, 3)];
                $source = self::today($ages, mt_rand(0, 2) === 0 ? $clicks : mt_rand(0, min($clicks, 5)), $historyClicks, mt_rand(0, intdiv($historyClicks, 20)));
                $source['id'] = $id;
                $sources[(string) $id] = $source;
            }
            self::assertBounded(LateSalesEstimate::build([self::TODAY], $sources, self::NOW, 30, $preset), "run $run, $preset");
        }
    }

    public function testWithNothingMeasuredTheFallbackCurveIsUsed(): void
    {
        $answer = LateSalesEstimate::build([self::YESTERDAY, self::TODAY], ['7' => self::source(7, [])], self::NOW, 30, 'fast');

        self::assertSame('preset', $answer['curve']['basis']);
        self::assertSame(0, $answer['curve']['sales_measured']);
        self::assertSame('preset', $answer['sources'][0]['curve']['basis']);
        $fast = LagCurve::preset('fast', 30);
        self::assertSame($fast->daysTo(0.5), $answer['curve']['median_days']);
    }

    public function testASourceWithFewSalesLeansOnTheAccountsCurve(): void
    {
        // Source 1: 200 sales, all in the first hour. Source 2: 5 sales,
        // all in day 10. Source 3: none measured.
        $answer = LateSalesEstimate::build([self::YESTERDAY, self::TODAY], [
            '1' => self::source(1, [0 => 200]),
            '2' => self::source(2, [56 => 5], 2),
            '3' => self::source(3, []),
        ], self::NOW, 30, 'days');
        $bySource = array_column($answer['sources'], null, 'ppc_network_id');

        self::assertSame('measured', $bySource[1]['curve']['basis']);
        self::assertSame(0.909, $bySource[1]['curve']['own_weight']);
        self::assertSame('blended', $bySource[2]['curve']['basis']);
        self::assertSame(0.2, $bySource[2]['curve']['own_weight']);
        self::assertSame(2, $bySource[2]['curve']['sales_after_horizon']);
        self::assertSame('account', $bySource[3]['curve']['basis']);
        self::assertSame(0.0, $bySource[3]['curve']['own_weight']);
        self::assertSame(205, $answer['curve']['sales_measured']);
        self::assertSame(2, $answer['curve']['sales_after_horizon']);
        // The account's curve is the account's sales, which mostly arrive
        // within the hour; source 3's is that curve.
        self::assertSame($answer['curve']['median_days'], $bySource[3]['curve']['median_days']);
        // Source 1's sales are in within the hour: next to nothing left for
        // yesterday (what is left is the account's tenth in its curve).
        self::assertLessThan(0.5, $bySource[1]['days'][0]['sales_to_come']);
        // Source 2's arrive at day 10, a fifth of its curve: more to come.
        self::assertGreaterThan(5 * $bySource[1]['days'][0]['sales_to_come'], $bySource[2]['days'][0]['sales_to_come']);
    }

    public function testTheDaysAndTotalsAddTheSources(): void
    {
        $answer = LateSalesEstimate::build([self::YESTERDAY, self::TODAY], [
            '1' => self::source(1, [24 => 30, 60 => 30]),
            'none' => self::source(null, [30 => 10], 0, 2, 4),
        ], self::NOW, 30, 'days');

        $sum = static fn (string $key, int $day): float => array_sum(array_map(
            static fn (array $s): float => (float) $s['days'][$day][$key],
            $answer['sources']
        ));
        foreach ([0, 1] as $day) {
            self::assertSame($day === 0 ? 2000 : 1200, $answer['days'][$day]['total_clicks']);
            self::assertEqualsWithDelta($sum('sales_to_come', $day), $answer['days'][$day]['sales_to_come'], 0.02);
            self::assertEqualsWithDelta($sum('sales_seen', $day), $answer['days'][$day]['sales_seen'], 0);
        }
        $totals = $answer['totals'];
        self::assertSame(3200, $totals['total_clicks']);
        self::assertSame(17, $totals['sales_seen']);
        self::assertEqualsWithDelta($totals['sales_seen'] + $totals['sales_to_come'], $totals['sales_expected'], 0.011);
        self::assertGreaterThanOrEqual($totals['sales_seen'], $totals['sales_low']);
        self::assertGreaterThan($totals['sales_low'], $totals['sales_high']);
        self::assertSame(round(320 / 17, 2), $totals['cpa_seen']);
        self::assertSame(round(320 / $totals['sales_expected'], 2), $totals['cpa_expected']);
        self::assertGreaterThan($totals['roi_seen'], $totals['roi_expected']);
        // No traffic source goes after the sources it ties with, and is null.
        self::assertContains(null, array_column($answer['sources'], 'ppc_network_id'));
    }

    public function testADayWithNoSalesHasNoCostPerSale(): void
    {
        $answer = LateSalesEstimate::build([self::YESTERDAY, self::TODAY], ['5' => self::source(5, [], 0, 0, 0)], self::NOW, 30, 'days');

        self::assertNull($answer['days'][1]['cpa_seen']);
        // No sale and no history is not nothing to come: the clicks that are
        // in say the rate is under about half a sale over them.
        self::assertTrue($answer['days'][1]['estimate_known']);
        self::assertGreaterThan(0.0, $answer['days'][1]['sales_to_come']);
        self::assertSame(0.0, $answer['days'][1]['share_arrived']);
        // Under one sale expected: no cost per sale either way.
        self::assertLessThan(1.0, $answer['days'][1]['sales_expected']);
        self::assertNull($answer['days'][1]['cpa_expected']);
    }

    public function testASourceWithNoRecentSaleIsProjectedAtItsHistoryRate(): void
    {
        // A slow source: 20 sales on day 10 from 2000 history clicks, and
        // nothing yet from its 1600 recent ones. Without its history it
        // would read as final.
        $slow = self::source(4, [56 => 20], 0, 0, 0, 2000);
        $answer = LateSalesEstimate::build([self::YESTERDAY, self::TODAY], ['4' => $slow], self::NOW, 30, 'days');
        $row = $answer['sources'][0];

        self::assertSame(2000, $row['curve']['history_clicks']);
        self::assertSame(0.01, $row['curve']['history_sales_per_click']);
        self::assertSame(0, $row['totals']['sales_seen']);
        // Its curve is half day 10 and half the days preset, so well under
        // half is in after a day: most of the 1600 clicks × 1% is to come.
        self::assertGreaterThan(8.0, $row['totals']['sales_to_come']);
        self::assertLessThan(16.0, $row['totals']['sales_to_come']);
        self::assertGreaterThan(0, $row['totals']['sales_high']);
        self::assertLessThan(1.0, $row['totals']['share_arrived']);
        // Worth its income per sale over the history, $7.50.
        self::assertEqualsWithDelta(7.5 * $row['totals']['sales_to_come'], $row['totals']['income_expected'] - $row['totals']['total_income'], 0.06);
        self::assertGreaterThan($row['totals']['roi_seen'], $row['totals']['roi_expected']);

        // With no history at all there is no rate to stand in: the run's own
        // clicks that are in, with no sale, put it under half a sale over them.
        $answer = LateSalesEstimate::build([self::YESTERDAY, self::TODAY], ['4' => self::source(4, [], 0, 0, 0)], self::NOW, 30, 'days');
        self::assertNull($answer['sources'][0]['curve']['history_sales_per_click']);
        self::assertGreaterThan(0.0, $answer['sources'][0]['totals']['sales_to_come']);
        self::assertLessThan(2.0, $answer['sources'][0]['totals']['sales_to_come']);
    }

    public function testASaleStillToComeIsWorthTheIncomePerSaleOfEverySaleMeasured(): void
    {
        // One recent sale at $500 against 200 earlier sales at $50: the
        // sales still to come are priced at all 201, about $52.24 each, not
        // at the one sale's $500.
        $source = self::today([[3600, 1000]], 1, 20000, 200);
        $source['days'][self::TODAY]['income'] = 500.0;
        $row = LateSalesEstimate::build([self::TODAY], ['1' => $source], self::NOW, 30, 'days')['sources'][0];

        self::assertGreaterThan(1.0, $row['totals']['sales_to_come']);
        $perSale = ($row['totals']['income_expected'] - $row['totals']['total_income']) / $row['totals']['sales_to_come'];
        self::assertEqualsWithDelta(10500 / 201, $perSale, 0.05);
    }

    public function testAHistoryRateLeansOnTheAccountsByFewSales(): void
    {
        // No clicks of its own in the window: the account's rate.
        self::assertSame(0.02, LateSalesEstimate::historyRate(0, 0, 0.02, 1000));
        // 2 sales from 100 clicks (2%) against an account at 1%: SHRINK
        // sales' worth of the account's, (2 + 20) / (100 + 2000).
        self::assertEqualsWithDelta(22 / 2100, LateSalesEstimate::historyRate(2, 100, 0.01, 1000), 1e-12);
        // Many sales: its own.
        self::assertEqualsWithDelta(0.05, LateSalesEstimate::historyRate(50000, 1000000, 0.01, 1000), 0.0003);
        // No account rate: its own where it is a rate, or none. One sale on
        // two clicks is not one.
        self::assertSame(0.03, LateSalesEstimate::historyRate(3, 100, null, 1000));
        self::assertNull(LateSalesEstimate::historyRate(1, 2, null, 1000));
        self::assertNull(LateSalesEstimate::historyRate(2, 1000, null, 1000));
        self::assertNull(LateSalesEstimate::historyRate(3, 99, null, 1000));
        self::assertNull(LateSalesEstimate::historyRate(0, 0, null, 1000));
        $this->expectException(\InvalidArgumentException::class);
        LateSalesEstimate::historyRate(-1, 10, 0.01, 1000);
    }

    public function testASourceMeasuredOnlyInTheHistoryShapesTheCurveButIsNotListed(): void
    {
        $old = ['id' => 9, 'name' => 'Old', 'days' => [], 'hours' => [], 'lags' => [0 => 50], 'after_horizon' => 0,
            'history_clicks' => 0, 'history_sales' => 0, 'history_income' => 0.0];
        $answer = LateSalesEstimate::build([self::TODAY], ['9' => $old, '1' => self::source(1, [])], self::NOW, 30, 'days');

        self::assertSame([1], array_column($answer['sources'], 'ppc_network_id'));
        self::assertSame(50, $answer['curve']['sales_measured']);
        self::assertSame('account', $answer['sources'][0]['curve']['basis']);
    }

    public function testArrivedWeighsEachHoursClicksByTheirAge(): void
    {
        $curve = LagCurve::measured([0 => 1, 24 => 1], 5); // half in the first hour, half in hour 25
        self::assertNotNull($curve);
        $now = 100 * 3600;
        // An hour that ended 10 hours ago (its clicks 10.5 hours old) and the
        // hour now running (started 20 minutes ago, its clicks 10 minutes old).
        $arrived = LateSalesEstimate::arrived($curve, [[$now - 11 * 3600, 100], [$now - 1200, 300]], $now);

        $expected = (100 * $curve->at(10.5 / 24) + 300 * $curve->at(600 / 86400)) / 400;
        self::assertEqualsWithDelta($expected, $arrived, 1e-12);
        self::assertSame(1.0, LateSalesEstimate::arrived($curve, [], $now));
    }

    /**
     * curveFor() answers a source's curve as build() leans it: on nothing
     * measured the preset, on a few of its own sales a blend with every
     * source's, on many its own; and Account Health's share of a window's
     * sales in counts the clicks before the recent hours as complete.
     */
    public function testCurveForLeansAsBuildDoesAndAWindowCountsItsOlderClicksAsIn(): void
    {
        [, $basis] = LateSalesEstimate::curveFor([], [], 30, 'days');
        self::assertSame('preset', $basis);
        [, $basis] = LateSalesEstimate::curveFor([], [0 => 40, 24 => 40], 30, 'days');
        self::assertSame('account', $basis);
        [, $basis] = LateSalesEstimate::curveFor([0 => 2, 24 => 1], [0 => 40, 24 => 40], 30, 'days');
        self::assertSame('blended', $basis);
        [, $basis] = LateSalesEstimate::curveFor([0 => 400, 24 => 400], [0 => 400, 24 => 400], 30, 'days');
        self::assertSame('measured', $basis);

        $curve = LagCurve::measured([0 => 1, 24 => 1], 5);
        self::assertNotNull($curve);
        $now = 100 * 3600;
        $hours = [[$now - 11 * 3600, 100], [$now - 1200, 300]];
        $recent = LateSalesEstimate::arrived($curve, $hours, $now);
        self::assertEqualsWithDelta((600 + 400 * $recent) / 1000, LateSalesEstimate::windowArrived($curve, 600, $hours, $now), 1e-12);
        self::assertSame(1.0, LateSalesEstimate::windowArrived($curve, 0, [], $now));
        self::assertSame(1.0, LateSalesEstimate::windowArrived($curve, 50, [], $now));
    }

    /**
     * The curve's share of a day's eventual sales already in, weighted by
     * spend: what a reader that judges a window on sales seen so far
     * divides by. It is served even where the sales still to come are not.
     */
    public function testTheCurvesShareArrivedIsWeightedBySpend(): void
    {
        $slow = self::source(1, [24 => 30, 60 => 30]);
        $fast = self::source(2, [0 => 60]);
        $fast['days'][self::YESTERDAY]['cost'] = 300.0;
        $answer = LateSalesEstimate::build([self::YESTERDAY, self::TODAY], ['1' => $slow, '2' => $fast], self::NOW, 30, 'days');

        foreach ([0, 1] as $i) {
            $a = $answer['sources'][0]['days'][$i];
            $b = $answer['sources'][1]['days'][$i];
            $day = $answer['days'][$i];
            self::assertGreaterThan(0.0, $a['curve_share_arrived']);
            self::assertLessThanOrEqual(1.0, $b['curve_share_arrived']);
            $weighted = ($a['curve_share_arrived'] * $a['total_cost'] + $b['curve_share_arrived'] * $b['total_cost'])
                / ($a['total_cost'] + $b['total_cost']);
            self::assertEqualsWithDelta($weighted, $day['curve_share_arrived'], 1e-4);
        }
        self::assertLessThan($answer['days'][0]['curve_share_arrived'], $answer['days'][1]['curve_share_arrived'], 'today has less in than yesterday');

        $unknown = LateSalesEstimate::build([self::TODAY], ['1' => self::today([[3600, 500], [600, 500]], 0)], self::NOW, 30, 'days');
        self::assertFalse($unknown['totals']['estimate_known']);
        self::assertNotNull($unknown['totals']['curve_share_arrived']);
        self::assertLessThan(1.0, $unknown['totals']['curve_share_arrived']);

        $free = self::source(1, [0 => 60]);
        $free['days'][self::TODAY]['cost'] = 0.0;
        $noCost = LateSalesEstimate::build([self::TODAY], ['1' => $free], self::NOW, 30, 'days');
        self::assertNull($noCost['days'][0]['curve_share_arrived'], 'no spend to weigh');
    }

    public function testRangesComeFromTheSummedMoments(): void
    {
        $answer = LateSalesEstimate::build([self::YESTERDAY, self::TODAY], [
            '1' => self::source(1, [24 => 30, 60 => 30]),
            '2' => self::source(2, [24 => 30, 60 => 30]),
        ], self::NOW, 30, 'days');
        $one = $answer['sources'][0]['days'][1];

        // Two identical sources: today's mean doubles; its range is the
        // negative binomial of twice the mean and twice the variance, which
        // is narrower relative to the mean than one source's.
        self::assertEqualsWithDelta(2 * $one['sales_to_come'], $answer['days'][1]['sales_to_come'], 0.011);
        self::assertLessThanOrEqual(
            2 * ($one['sales_high'] - $one['sales_low']),
            $answer['days'][1]['sales_high'] - $answer['days'][1]['sales_low']
        );
        self::assertIsInt(NegativeBinomial::range(1.0, 2.0, 0.1, 0.9)[1]);
    }
}
