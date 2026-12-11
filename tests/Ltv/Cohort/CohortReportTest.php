<?php

declare(strict_types=1);

namespace Tests\Ltv\Cohort;

use PHPUnit\Framework\TestCase;
use Prosper202\Ltv\Cohort\CohortCurves;
use Prosper202\Ltv\Cohort\CohortReport;

/**
 * CohortReport turns the measured rows into cohorts and answers: a customer
 * counts as active from their first month through their last active month,
 * never past the last complete month; revenue lands in the month it happened;
 * lifetime value is months active times revenue per active customer-month
 * times the margin; and an account with nothing to fit says why.
 */
final class CohortReportTest extends TestCase
{
    private const SETTINGS = ['gross_margin' => 0.5, 'discount_rate' => 0.0];

    private static function key(string $month): int
    {
        [$y, $m] = array_map('intval', explode('-', $month));

        return $y * 12 + $m - 1;
    }

    public function testCohortsCountCustomersThroughTheirLastActiveMonth(): void
    {
        $customers = [
            ['id' => null, 'name' => null, 'cohort' => self::key('2026-01'), 'last' => self::key('2026-02'), 'customers' => 2],
            // Active past the last complete month (a subscription running today).
            ['id' => null, 'name' => null, 'cohort' => self::key('2026-01'), 'last' => self::key('2026-12'), 'customers' => 3],
            ['id' => null, 'name' => null, 'cohort' => self::key('2026-03'), 'last' => self::key('2026-03'), 'customers' => 1],
            // Outside the window.
            ['id' => null, 'name' => null, 'cohort' => self::key('2025-12'), 'last' => self::key('2026-03'), 'customers' => 9],
        ];
        $revenue = [
            ['id' => null, 'name' => null, 'cohort' => self::key('2026-01'), 'month' => self::key('2026-01'), 'revenue' => 100.0, 'other_currency' => 0],
            ['id' => null, 'name' => null, 'cohort' => self::key('2026-01'), 'month' => self::key('2026-03'), 'revenue' => 30.0, 'other_currency' => 2],
            ['id' => null, 'name' => null, 'cohort' => self::key('2025-12'), 'month' => self::key('2026-01'), 'revenue' => 99.0, 'other_currency' => 1],
        ];
        $built = CohortReport::cohorts($customers, $revenue, self::key('2026-01'), self::key('2026-03'));

        self::assertSame([
            ['key' => self::key('2026-01'), 'counts' => [5, 5, 3], 'revenue' => [100.0, 0.0, 30.0]],
            ['key' => self::key('2026-03'), 'counts' => [1], 'revenue' => [0.0]],
        ], $built['cohorts']);
        self::assertSame(3, $built['other_currency']);
        // First months: 100 over the 5 + 1 customers who started; later
        // months: 30 over 5 + 3 customer-months.
        $arpa = CohortReport::arpa($built['cohorts'], self::key('2026-03'));
        self::assertIsArray($arpa);
        self::assertEqualsWithDelta(100 / 6, $arpa['first'], 1e-12);
        self::assertEqualsWithDelta(30 / 8, $arpa['later'], 1e-12);
    }

    public function testRevenuePerActiveMonthReadsOnlyTheLastTwelveMonths(): void
    {
        $cohorts = [['key' => self::key('2025-01'), 'counts' => array_fill(0, 15, 1), 'revenue' => array_fill(0, 15, 10.0)]];
        $cohorts[0]['revenue'][0] = 1000.0;
        // The first month is before the twelve, so no first month is read.
        self::assertSame(['first' => 0.0, 'later' => 10.0], CohortReport::arpa($cohorts, self::key('2026-03')));
        // Nor a month after the last one asked for.
        self::assertSame(['first' => 0.0, 'later' => 10.0], CohortReport::arpa($cohorts, self::key('2026-01')));
        self::assertNull(CohortReport::arpa([['key' => self::key('2026-03'), 'counts' => [1], 'revenue' => [0.0]]], self::key('2026-03')));
    }

    public function testLifetimeValueIsRevenueByMonthOfAgeTimesMargin(): void
    {
        $cohorts = [];
        foreach (range(0, 5) as $i) {
            $counts = [];
            for ($k = 0; $k <= 5 - $i; $k++) {
                $counts[] = (int) round(100 * 0.8 ** $k);
            }
            $cohorts[] = ['key' => self::key('2026-01') + $i, 'counts' => $counts,
                'revenue' => array_map(static fn (int $n): float => $n * 20.0, $counts)];
        }
        $answer = CohortReport::account($cohorts, self::key('2026-06'), 0, self::SETTINGS);
        $total = $answer['total'];

        self::assertSame(20.0, $total['revenue_per_active_month']);
        self::assertArrayNotHasKey('problems', $total);
        self::assertSame(0.9, $total['range_level']);
        // Every active customer pays 20 a month here, so revenue by month of
        // age is 20 times the customers counted, and the value is months
        // active times 20 times the margin, range and all.
        foreach ($total['ltv'] as $i => $ltv) {
            $months = $total['months_active'][$i];
            self::assertSame($months['months'], $ltv['months']);
            foreach (['expected', 'low', 'high'] as $at) {
                self::assertEqualsWithDelta($months[$at] * 20 * 0.5, $ltv[$at], 0.06, "$at over {$ltv['months']}");
            }
            self::assertLessThan($ltv['expected'], $ltv['low']);
            self::assertGreaterThan($ltv['expected'], $ltv['high']);
        }
        self::assertSame('2026-01', $answer['rows'][0]['cohort']);
        self::assertSame([1.0, 0.8, 0.64, 0.51, 0.41, 0.33], $answer['rows'][0]['retention']);
        self::assertSame([1, 3, 6, 12, 24, 36], array_column($answer['rows'][0]['projected_retention'], 'month'));
        // A cohort with only its first month is projected from the others'.
        self::assertCount(6, $answer['rows'][5]['projected_retention']);
        self::assertSame(1.0, $total['curve'][0]['fitted']);
        self::assertSame(6, $total['curve'][0]['cohorts']);
        self::assertSame(1, $total['curve'][5]['cohorts']);
        self::assertNull($total['curve'][6]['observed']);
    }

    public function testAnAccountWithNothingToFitSaysWhy(): void
    {
        $none = CohortReport::account([], self::key('2026-06'), 0, self::SETTINGS)['total'];
        self::assertSame(['No customer made a first payment in these months.'], $none['problems']);
        self::assertSame([], $none['curve']);
        self::assertNull($none['ltv']);

        $first = CohortReport::account([['key' => self::key('2026-06'), 'counts' => [4], 'revenue' => [80.0]]],
            self::key('2026-06'), 0, self::SETTINGS)['total'];
        self::assertSame(['Every cohort has only its first month, so there is no retention to measure yet.'], $first['problems']);

        $unpaid = CohortReport::account([['key' => self::key('2026-05'), 'counts' => [4, 2], 'revenue' => [0.0, 0.0]]],
            self::key('2026-06'), 0, self::SETTINGS);
        self::assertStringStartsWith('No revenue in the account\'s currency', $unpaid['total']['problems'][0]);
        self::assertNull($unpaid['total']['ltv']);
        self::assertNotNull($unpaid['total']['months_active']);
        self::assertNull($unpaid['rows'][0]['ltv']);
    }

    public function testASourceWithFewCustomersIsMarked(): void
    {
        $cohorts = [['key' => self::key('2026-04'), 'counts' => [10, 8, 6], 'revenue' => [100.0, 80.0, 60.0]]];
        $row = CohortReport::source(4, 'Search', $cohorts, self::key('2026-06'), self::SETTINGS);
        self::assertSame(['id' => 4, 'name' => 'Search', 'customers' => 10, 'cohorts' => 1, 'few_customers' => true,
            'revenue_first_month' => 10.0, 'revenue_per_active_month' => 10.0], array_slice($row, 0, 7));
        self::assertCount(3, $row['ltv']);
        self::assertSame('2026-01', CohortReport::label(self::key('2026-01')));
        self::assertSame('2025-12', CohortReport::label(self::key('2025-12')));
    }

    public function testTheTrendNamesEveryCohortItCompares(): void
    {
        // Twelve monthly cohorts, newer ones keeping more.
        $cohorts = [];
        foreach (range(0, 11) as $i) {
            $counts = [100];
            for ($k = 1; $k <= 11 - $i; $k++) {
                $counts[] = (int) round(100 * (0.5 + 0.04 * $i) ** $k);
            }
            $cohorts[] = ['key' => self::key('2026-01') + $i, 'counts' => $counts,
                'revenue' => array_fill(0, count($counts), 10.0)];
        }
        $trend = CohortReport::account($cohorts, self::key('2026-12'), 0, self::SETTINGS)['total']['trend'];

        self::assertIsArray($trend);
        // The cohorts that reached the trend's month, oldest first; a third of them each side.
        $reached = [];
        foreach ($cohorts as $c) {
            if (count($c['counts']) - 1 >= $trend['month']) {
                $reached[] = CohortReport::label($c['key']);
            }
        }
        self::assertCount($trend['cohorts'], $reached);
        $third = intdiv(count($reached), 3);
        self::assertGreaterThanOrEqual(3, $third, 'a third with a middle cohort');
        self::assertSame(array_slice($reached, 0, $third), $trend['older_cohorts']);
        self::assertSame(array_slice($reached, -$third), $trend['newer_cohorts']);
    }

    public function testCohortsOfAFewCustomersGiveNoTrendAndNoProjection(): void
    {
        // One customer a month for six months; the first three paid again a month on.
        $cohorts = [];
        foreach (range(0, 5) as $i) {
            $counts = array_fill(0, 6 - $i, 0);
            $counts[0] = 1;
            if ($i < 3) {
                $counts[1] = 1;
            }
            $cohorts[] = ['key' => self::key('2026-06') + $i, 'counts' => $counts,
                'revenue' => array_map(static fn (int $n): float => $n * 50.0, $counts)];
        }
        $answer = CohortReport::account($cohorts, self::key('2026-11'), 0, self::SETTINGS);
        $total = $answer['total'];

        self::assertNull($total['trend'], 'six customers say nothing about newer cohorts against older');
        self::assertContains(
            'Too few customers to compare newer cohorts with older ones: a comparison needs '
                . CohortReport::MIN_CUSTOMERS . ' or more customers in each of at least '
                . CohortCurves::TREND_MIN_COHORTS . ' cohorts.',
            $total['problems']
        );
        self::assertNull($total['spread']);
        self::assertNull($total['recent']);
        foreach ($answer['rows'] as $row) {
            self::assertTrue($row['few_customers'], $row['cohort']);
            self::assertNull($row['projected_retention'], $row['cohort']);
            self::assertNull($row['months_active'], $row['cohort']);
            self::assertNull($row['ltv'], $row['cohort']);
            // What the cohort did is still shown.
            self::assertSame(1, $row['active'][0]);
        }
    }

    /**
     * Twelve cohorts of 50 to 200 customers, each newer one keeping fewer: a
     * real decline, which the customer floor must still report.
     *
     * @return list<array{key: int, counts: list<int>, revenue: list<float>}>
     */
    private static function decliningCohorts(): array
    {
        $sizes = [180, 64, 132, 97, 155, 71, 200, 118, 86, 143, 59, 166];
        $cohorts = [];
        foreach ($sizes as $m => $n) {
            $keep = 0.75 - 0.035 * $m;
            $counts = [$n];
            for ($k = 1; $k <= 11 - $m; $k++) {
                $counts[] = (int) round($n * $keep ** $k);
            }
            $cohorts[] = ['key' => self::key('2025-12') + $m, 'counts' => $counts,
                'revenue' => array_map(static fn (int $c): float => $c * 50.0, $counts)];
        }

        return $cohorts;
    }

    public function testARealDeclineIsStillReported(): void
    {
        $answer = CohortReport::account(self::decliningCohorts(), self::key('2026-11'), 0, self::SETTINGS);
        $trend = $answer['total']['trend'];

        self::assertIsArray($trend);
        self::assertSame('worse', $trend['direction']);
        self::assertSame(3, $trend['month']);
        self::assertLessThan(-2, $trend['t_stat']);
        self::assertArrayNotHasKey('problems', $answer['total']);
        self::assertNotNull($answer['total']['spread']);
        foreach ($answer['rows'] as $row) {
            self::assertFalse($row['few_customers'], $row['cohort']);
            self::assertNotNull($row['months_active'], $row['cohort']);
        }
    }

    public function testASmallCohortIsLeftOutOfTheComparisonNotTheOthers(): void
    {
        $cohorts = self::decliningCohorts();
        // The oldest cohort has only five customers.
        $cohorts[0]['counts'] = array_map(static fn (int $c): int => (int) round($c * 5 / 180), $cohorts[0]['counts']);
        $answer = CohortReport::account($cohorts, self::key('2026-11'), 0, self::SETTINGS);
        $trend = $answer['total']['trend'];

        self::assertIsArray($trend);
        self::assertSame('worse', $trend['direction']);
        self::assertNotContains('2025-12', $trend['older_cohorts'], 'a cohort left out is not named as compared');
        self::assertSame('2026-01', $trend['older_cohorts'][0]);
        $reached = array_filter($cohorts, static fn (array $c): bool => count($c['counts']) - 1 >= $trend['month']);
        self::assertSame(count($reached) - 1, $trend['cohorts']);
        self::assertTrue($answer['rows'][0]['few_customers']);
        self::assertNull($answer['rows'][0]['months_active']);
        self::assertFalse($answer['rows'][1]['few_customers']);
    }
}
