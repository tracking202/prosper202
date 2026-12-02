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
                self::YESTERDAY => ['clicks' => 1000, 'cost' => 100.0, 'income' => 400.0, 'sales' => $yesterdaySales],
                self::TODAY => ['clicks' => 600, 'cost' => 60.0, 'income' => 40.0, 'sales' => $todaySales],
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
        self::assertNull($answer['days'][1]['cpa_expected']);
        self::assertSame(0.0, $answer['days'][1]['sales_to_come']);
        self::assertSame(1.0, $answer['days'][1]['share_arrived']);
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

        // With no history at all there is no rate to stand in.
        $answer = LateSalesEstimate::build([self::YESTERDAY, self::TODAY], ['4' => self::source(4, [], 0, 0, 0)], self::NOW, 30, 'days');
        self::assertNull($answer['sources'][0]['curve']['history_sales_per_click']);
        self::assertSame(0.0, $answer['sources'][0]['totals']['sales_to_come']);
    }

    public function testAHistoryRateLeansOnTheAccountsByFewSales(): void
    {
        // No clicks of its own in the window: the account's rate.
        self::assertSame(0.02, LateSalesEstimate::historyRate(0, 0, 0.02));
        // 2 sales from 100 clicks (2%) against an account at 1%: SHRINK
        // sales' worth of the account's, (2 + 20) / (100 + 2000).
        self::assertEqualsWithDelta(22 / 2100, LateSalesEstimate::historyRate(2, 100, 0.01), 1e-12);
        // Many sales: its own.
        self::assertEqualsWithDelta(0.05, LateSalesEstimate::historyRate(50000, 1000000, 0.01), 0.0003);
        // No account rate: its own, or none.
        self::assertSame(0.5, LateSalesEstimate::historyRate(1, 2, null));
        self::assertNull(LateSalesEstimate::historyRate(0, 0, null));
        $this->expectException(\InvalidArgumentException::class);
        LateSalesEstimate::historyRate(-1, 10, 0.01);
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
