<?php

declare(strict_types=1);

namespace Tests\Ltv\Payback;

use PHPUnit\Framework\TestCase;
use Prosper202\Ltv\Payback\PaybackEngine;
use Prosper202\Ltv\Payback\PaybackReport;

final class PaybackReportTest extends TestCase
{
    private const array SETTINGS = ['gross_margin' => 0.8, 'annual_discount' => 0.0, 'horizon_months' => 60,
        'other_spend' => 0.0];

    /** @return array<string, mixed> */
    private static function subs(
        ?int $id,
        int $paying,
        float $mrr,
        int $active,
        int $annual,
        int $canceled,
        int $otherCurrency = 0
    ): array {
        return [
            'id' => $id, 'name' => $id === null ? null : "Source $id", 'paying_customers' => $paying, 'mrr' => $mrr,
            'active' => $active, 'active_annual' => $annual, 'canceled_in_window' => $canceled,
            'other_currency_active' => $otherCurrency,
        ];
    }

    /** @return array<string, mixed> */
    private static function move(?int $id, float $starting, float $lost, float $contraction, float $expansion): array
    {
        return ['id' => $id, 'name' => null, 'starting' => $starting, 'lost' => $lost,
            'contraction' => $contraction, 'expansion' => $expansion];
    }

    public function testASourceIsJudgedOnItsOwnCustomersAndItsOwnSpend(): void
    {
        $report = PaybackReport::build(
            [['id' => 1, 'name' => 'Search', 'cost' => 6000.0]],
            6000.0,
            [['id' => 1, 'name' => 'Search', 'new_customers' => 30]],
            [self::subs(1, 40, 2000.0, 40, 10, 6)],
            [self::move(1, 10000.0, 300.0, 100.0, 200.0)],
            self::SETTINGS
        );
        $row = $report['rows'][0];
        $measured = $row['measured'];
        self::assertSame('source', $measured['basis']);
        self::assertEqualsWithDelta(50.0, $measured['arpa'], 1e-9, 'MRR over paying customers');
        self::assertEqualsWithDelta((6 / 3) / 46, $measured['logo_churn'], 1e-12, 'GET /ltv/mrr\'s churn');
        $why = 'lost and contraction over starting revenue';
        self::assertEqualsWithDelta(0.04, $measured['revenue_churn'], 1e-12, $why);
        self::assertEqualsWithDelta(0.02, $measured['expansion'], 1e-12);
        self::assertEqualsWithDelta(0.25, $measured['annual_share'], 1e-12);

        $engine = PaybackEngine::calc([
            'paid_spend' => 6000.0, 'paid_customers' => 30.0, 'arpa' => 50.0, 'gross_margin' => 0.8,
            'logo_churn' => (6 / 3) / 46, 'revenue_churn' => 0.04, 'expansion' => 0.02, 'annual_share' => 0.25,
            'annual_discount' => 0.0, 'horizon_months' => 60.0,
        ]);
        self::assertEqualsWithDelta(200.0, $row['cac'], 1e-9);
        self::assertSame($engine['paid']['payback_months'], $row['payback_months']);
        self::assertSame($engine['paid']['ltv_cac'], $row['ltv_cac']);
        self::assertSame($engine['ltv'], $row['ltv']);
        self::assertNull($row['problems']);
        self::assertCount(6, $row['levers']);
    }

    public function testASmallSourceBorrowsTheAccountsRatesButKeepsItsOwnCost(): void
    {
        $report = PaybackReport::build(
            [['id' => 1, 'name' => 'Search', 'cost' => 6000.0], ['id' => 2, 'name' => 'Social', 'cost' => 900.0]],
            6900.0,
            [
                ['id' => 1, 'name' => 'Search', 'new_customers' => 30],
                ['id' => 2, 'name' => 'Social', 'new_customers' => 3],
            ],
            [self::subs(1, 40, 2000.0, 40, 0, 6), self::subs(2, 5, 1000.0, 5, 0, 0)],
            [self::move(1, 10000.0, 300.0, 100.0, 200.0), self::move(2, 4000.0, 0.0, 0.0, 0.0)],
            self::SETTINGS
        );
        $social = $report['rows'][1];
        self::assertSame(2, $social['id']);
        self::assertSame('account', $social['measured']['basis']);
        self::assertSame(5, $social['measured']['paying_customers'], 'its own count, to say why');
        self::assertStringContainsString('fewer than 20', (string) $social['measured']['basis_reason']);
        self::assertEqualsWithDelta(3000.0 / 45, $social['measured']['arpa'], 1e-9, 'the account\'s ARPA');
        self::assertEqualsWithDelta(300.0, $social['cac'], 1e-9, 'its own spend over its own customers');
    }

    public function testRowsComeMostSpendFirstAndAnOrganicSourceIsListedWithWhatStopsIt(): void
    {
        $report = PaybackReport::build(
            [['id' => 3, 'name' => 'Cheap', 'cost' => 100.0], ['id' => 1, 'name' => 'Dear', 'cost' => 5000.0],
                ['id' => 9, 'name' => 'Idle', 'cost' => 0.0]],
            5100.0,
            [
                ['id' => 1, 'name' => 'Dear', 'new_customers' => 10],
                ['id' => 3, 'name' => 'Cheap', 'new_customers' => 2],
                ['id' => 4, 'name' => 'Organic', 'new_customers' => 7],
                ['id' => null, 'name' => null, 'new_customers' => 5],
            ],
            [self::subs(null, 30, 1500.0, 30, 0, 3)],
            [],
            self::SETTINGS
        );
        $why = 'a source with no spend and no customers is left out';
        self::assertSame([1, 3, 4], array_column($report['rows'], 'id'), $why);
        $organic = $report['rows'][2];
        self::assertNull($organic['cac']);
        self::assertArrayHasKey('spend', $organic['problems']);

        $total = $report['total'];
        self::assertSame(24, $total['new_customers']);
        self::assertSame(12, $total['paid_customers'], 'customers of sources that spent');
        self::assertSame(5, $total['untracked_new_customers']);
        self::assertEqualsWithDelta(5100.0 / 12, $total['paid']['cac'], 1e-9);
        self::assertEqualsWithDelta(5100.0 / 24, $total['blended']['cac'], 1e-9, 'every new customer, tracked or not');
        self::assertSame('blended', $total['main']);
        self::assertNull($total['measured']['revenue_churn'], 'no monthly revenue to compare');
        self::assertNull($total['measured']['expansion']);
        self::assertSame([], $total['notes'], 'revenue churn read from customer churn, and no expansion to note');
    }

    public function testSpendNoSourceCarriesCountsTowardTheAccountOnly(): void
    {
        $report = PaybackReport::build(
            [['id' => 1, 'name' => 'Search', 'cost' => 1000.0]],
            1250.0,
            [['id' => 1, 'name' => 'Search', 'new_customers' => 10]],
            [self::subs(1, 25, 1250.0, 25, 0, 1)],
            [],
            ['other_spend' => 750.0] + self::SETTINGS
        );
        self::assertEqualsWithDelta(250.0, $report['total']['unattributed_spend'], 1e-9);
        self::assertEqualsWithDelta(125.0, $report['total']['paid']['cac'], 1e-9);
        self::assertEqualsWithDelta(200.0, $report['total']['blended']['cac'], 1e-9, 'with other_spend');
        self::assertEqualsWithDelta(100.0, $report['rows'][0]['cac'], 1e-9);
    }

    public function testNoSubscriptionsIsAProblemNotAZero(): void
    {
        $report = PaybackReport::build(
            [['id' => 1, 'name' => 'Search', 'cost' => 1000.0]],
            1000.0,
            [['id' => 1, 'name' => 'Search', 'new_customers' => 10]],
            [],
            [],
            self::SETTINGS
        );
        self::assertNull($report['total']['measured']['arpa']);
        self::assertNull($report['total']['measured']['logo_churn']);
        self::assertArrayHasKey('arpa', $report['total']['problems']);
        self::assertArrayHasKey('logo_churn', $report['total']['problems']);
        self::assertNull($report['total']['paid']);
        self::assertArrayHasKey('arpa', $report['rows'][0]['problems']);
    }

    /**
     * One $10 plan moved to $5,000 among forty customers measured expansion
     * at 25 times the starting revenue a month, and compounded over 60 months
     * that was a lifetime value of 1e43. It is cut back to what retains 120%
     * of a year's revenue, and said so.
     */
    public function testExpansionIsCutBackToWhatAYearCanPlausiblyRetain(): void
    {
        foreach ([4990.0, 40.0] as $added) {
            $report = PaybackReport::build(
                [['id' => 1, 'name' => 'Search', 'cost' => 6000.0]],
                6000.0,
                [['id' => 1, 'name' => 'Search', 'new_customers' => 30]],
                [self::subs(1, 40, 2000.0, 40, 0, 0)],
                [self::move(1, 200.0, 0.0, 0.0, $added)],
                self::SETTINGS
            );
            $row = $report['rows'][0];
            $measured = $row['measured'];
            self::assertTrue($measured['expansion_capped'], "expansion of $added on 200");
            self::assertEqualsWithDelta($added / 200, $measured['expansion_measured'], 1e-12);
            self::assertEqualsWithDelta(1.2, $row['net_revenue_retention_12m'], 1e-9);
            // 40 customers at $50, 80% margin, no churn, at most 120% a year
            // for 60 months: about 19 times a $200 cost, not billions.
            self::assertLessThan(20.0, $row['ltv_cac'], "expansion of $added on 200");
            self::assertSame($report['total']['measured']['expansion'], $measured['expansion']);
        }

        // An ordinary 1% a month is left as measured.
        $report = PaybackReport::build(
            [['id' => 1, 'name' => 'Search', 'cost' => 6000.0]],
            6000.0,
            [['id' => 1, 'name' => 'Search', 'new_customers' => 30]],
            [self::subs(1, 40, 2000.0, 40, 0, 3)],
            [self::move(1, 10000.0, 200.0, 0.0, 100.0)],
            self::SETTINGS
        );
        self::assertFalse($report['rows'][0]['measured']['expansion_capped']);
        self::assertEqualsWithDelta(0.01, $report['rows'][0]['measured']['expansion'], 1e-12);
    }

    public function testAnAccountWithFewPayingCustomersSaysItsRatesAreEstimates(): void
    {
        $report = PaybackReport::build(
            [['id' => 1, 'name' => 'Search', 'cost' => 200.0]],
            200.0,
            [['id' => 1, 'name' => 'Search', 'new_customers' => 1]],
            [self::subs(1, 1, 50.0, 1, 0, 0)],
            [self::move(1, 50.0, 0.0, 0.0, 0.0)],
            self::SETTINGS
        );
        $reason = $report['total']['measured']['basis_reason'];
        self::assertIsString($reason);
        self::assertStringContainsString('1 paying customer (fewer than 20)', $reason);
        self::assertStringContainsString('no cancellation yet', $reason);
        self::assertStringContainsString($reason, $report['rows'][0]['measured']['basis_reason']);

        $many = PaybackReport::build(
            [['id' => 1, 'name' => 'Search', 'cost' => 6000.0]],
            6000.0,
            [['id' => 1, 'name' => 'Search', 'new_customers' => 30]],
            [self::subs(1, 40, 2000.0, 40, 0, 3)],
            [self::move(1, 10000.0, 200.0, 0.0, 100.0)],
            self::SETTINGS
        );
        self::assertNull($many['total']['measured']['basis_reason']);
    }

    public function testSubscriptionsInAnotherCurrencyAreNamedNotSilentlyDropped(): void
    {
        $report = PaybackReport::build(
            [['id' => 1, 'name' => 'Search', 'cost' => 600.0]],
            600.0,
            [['id' => 1, 'name' => 'Search', 'new_customers' => 3]],
            [self::subs(1, 0, 0.0, 0, 0, 0, 3)],
            [],
            self::SETTINGS + ['currency' => 'USD']
        );
        self::assertSame(3, $report['total']['measured']['other_currency_active']);
        $problem = $report['total']['problems']['arpa'];
        self::assertStringContainsString('No active subscription bills in USD', $problem);
        self::assertStringContainsString('3 bill in another currency', $problem);
        self::assertSame($problem, $report['rows'][0]['problems']['arpa']);
    }

    public function testEveryCustomerLeavingIsSaidAsDataNotAsAFormField(): void
    {
        $report = PaybackReport::build(
            [['id' => 1, 'name' => 'Search', 'cost' => 6000.0]],
            6000.0,
            [['id' => 1, 'name' => 'Search', 'new_customers' => 30]],
            [self::subs(1, 40, 2000.0, 40, 0, 3)],
            [self::move(1, 500.0, 500.0, 0.0, 0.0)],
            self::SETTINGS
        );
        $problem = $report['total']['problems']['revenue_churn'];
        self::assertStringContainsString('paid nothing the next', $problem);
        self::assertStringNotContainsString('has to be', $problem);
    }

    public function testAPageIsTheSameRowsAsTheWholeReportsSlice(): void
    {
        $spend = [];
        $new = [];
        $subs = [];
        $move = [];
        for ($id = 1; $id <= 30; $id++) {
            if ($id % 3 !== 0) {
                $spend[] = ['id' => $id, 'name' => "Source $id", 'cost' => (float) (($id * 37) % 11) * 100.0];
            }
            $new[] = ['id' => $id, 'name' => "Source $id", 'new_customers' => ($id * 7) % 5];
            $subs[] = self::subs($id, $id, 50.0 * $id, $id, 0, $id % 4);
            $move[] = self::move($id, 50.0 * $id, 2.0 * $id, 0.0, 1.0 * $id);
        }
        $whole = PaybackReport::build($spend, 9000.0, $new, $subs, $move, self::SETTINGS);
        self::assertCount(30, $whole['rows']);
        foreach ([[0, 7], [7, 7], [25, 7], [30, 7], [40, 1]] as [$offset, $take]) {
            $page = PaybackReport::build($spend, 9000.0, $new, $subs, $move, self::SETTINGS, $offset, $take);
            self::assertSame(array_slice($whole['rows'], $offset, $take), $page['rows'], "offset $offset");
            self::assertSame($whole['total'], $page['total'], 'the total does not depend on the page');
        }
    }

    /**
     * An account with 10,000 paid and 30,000 free sources (by=campaign): a
     * model per source did not fit 128M (PaybackReport ran out of memory),
     * a page's models do.
     */
    public function testAPageOfManySourcesFitsARequestsMemory(): void
    {
        $spend = [];
        $new = [];
        $subs = [];
        $move = [];
        for ($id = 1; $id <= 40000; $id++) {
            if ($id <= 10000) {
                $spend[] = ['id' => $id, 'name' => "Source $id", 'cost' => 100.0 + $id];
            }
            $new[] = ['id' => $id, 'name' => "Source $id", 'new_customers' => 1 + $id % 3];
            $subs[] = self::subs($id, 25, 1250.0, 25, 0, 1);
            $move[] = self::move($id, 1250.0, 25.0, 0.0, 10.0);
        }
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $page = PaybackReport::build($spend, 1e6, $new, $subs, $move, self::SETTINGS, 0, 51);
        $used = memory_get_peak_usage() - $before;
        self::assertCount(51, $page['rows']);
        self::assertSame(10000, $page['rows'][0]['id'], 'the most spend first');
        self::assertSame(array_sum(array_column($new, 'new_customers')), $page['total']['new_customers']);
        self::assertLessThan(48 * 1024 * 1024, $used, 'a page of 51 rows over 40,000 sources');
    }
}
