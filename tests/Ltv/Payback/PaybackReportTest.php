<?php

declare(strict_types=1);

namespace Tests\Ltv\Payback;

use PHPUnit\Framework\TestCase;
use Prosper202\Ltv\Payback\PaybackEngine;
use Prosper202\Ltv\Payback\PaybackReport;

final class PaybackReportTest extends TestCase
{
    private const array SETTINGS = ['gross_margin' => 0.8, 'horizon_months' => 60, 'other_spend' => 0.0];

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
            // Each billing the whole window, as when none started or ended in it.
            'exposure_months' => ($active + $canceled) * 90 / 30, 'other_currency_active' => $otherCurrency,
        ];
    }

    /** @return array<string, mixed> */
    private static function move(?int $id, float $starting, float $lost, float $contraction, float $expansion): array
    {
        return ['id' => $id, 'name' => null, 'starting' => $starting, 'lost' => $lost,
            'contraction' => $contraction, 'expansion' => $expansion];
    }

    /** @return array<string, mixed> */
    private static function newRow(?int $id, int $paying, int $trial = 0, ?int $identified = null): array
    {
        return ['id' => $id, 'name' => $id === null ? null : "Source $id", 'new_customers' => $identified ?? $paying,
            'new_paying' => $paying, 'new_on_trial' => $trial];
    }

    /** @return array<string, mixed> */
    private static function refunds(?int $id, float $billed, float $refunded): array
    {
        return ['id' => $id, 'name' => null, 'billed' => $billed, 'refunded' => $refunded];
    }

    /**
     * @param list<array<string, mixed>> $spend
     * @param list<array<string, mixed>> $new
     * @param list<array<string, mixed>> $subs
     * @param list<array<string, mixed>> $move
     * @param list<array<string, mixed>> $refunds
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    private static function report(
        array $spend,
        array $new,
        array $subs,
        array $move = [],
        array $refunds = [],
        array $settings = self::SETTINGS,
        ?float $totalSpend = null
    ): array {
        $totalSpend ??= array_sum(array_column($spend, 'cost'));

        $report = PaybackReport::build($spend, $totalSpend, $new, $subs, $move, $refunds, $settings);

        return $report + ['summary' => PaybackReport::summary($report['rows'])];
    }

    public function testASourceIsJudgedOnItsOwnCustomersBlendedWithTheAccountsHistory(): void
    {
        $report = self::report(
            [['id' => 1, 'name' => 'Search', 'cost' => 6000.0]],
            [self::newRow(1, 30)],
            [self::subs(1, 40, 2000.0, 40, 10, 6)],
            [self::move(1, 10000.0, 300.0, 100.0, 200.0)]
        );
        $row = $report['rows'][0];
        $measured = $row['measured'];
        $account = $report['total']['measured'];

        // The account: its own counts, with a sixth of a cancellation for what
        // a short window has not seen yet.
        $exposure = 46 * 3;
        self::assertEqualsWithDelta((6 + 1 / 6) / $exposure, $account['logo_churn'], 1e-12);
        self::assertEqualsWithDelta((400 + 50 / 6) / 10000, $account['revenue_churn'], 1e-12);
        self::assertEqualsWithDelta(50.0, $account['arpa'], 1e-9, 'MRR over paying customers');

        // The source: its own history plus the account's as 60 subscription-months.
        $ownShare = $exposure / ($exposure + 60);
        self::assertEqualsWithDelta($ownShare, $measured['own_share'], 1e-12);
        self::assertSame('source', $measured['basis'], 'more than half its churn figure is its own');
        self::assertEqualsWithDelta(
            (6 + $account['logo_churn'] * 60) / ($exposure + 60),
            $measured['logo_churn'],
            1e-12
        );
        self::assertEqualsWithDelta(50.0, $measured['arpa'], 1e-9, 'the account is this source');
        self::assertEqualsWithDelta(0.25, $measured['annual_share'], 1e-12);

        $engine = PaybackEngine::calc([
            'paid_spend' => 6000.0, 'paid_customers' => 30.0, 'arpa' => $measured['arpa_kept'], 'gross_margin' => 0.8,
            'logo_churn' => $measured['logo_churn'], 'revenue_churn' => $measured['revenue_churn'],
            'expansion' => $measured['expansion'], 'annual_share' => $measured['annual_share'],
            'annual_discount' => 0.0, 'horizon_months' => 60.0,
        ]);
        self::assertEqualsWithDelta(200.0, $row['cac'], 1e-9);
        self::assertSame($engine['paid']['payback_months'], $row['payback_months']);
        self::assertSame($engine['paid']['ltv_cac'], $row['ltv_cac']);
        self::assertSame($engine['ltv'], $row['ltv']);
        self::assertNull($row['problems']);
        self::assertCount(6, $row['levers']);
    }

    public function testASmallSourceLeansOnTheAccountInProportionToItsHistory(): void
    {
        $report = self::report(
            [['id' => 1, 'name' => 'Search', 'cost' => 6000.0], ['id' => 2, 'name' => 'Social', 'cost' => 900.0],
                ['id' => 3, 'name' => 'Display', 'cost' => 400.0]],
            [self::newRow(1, 30), self::newRow(2, 3), self::newRow(3, 2)],
            [self::subs(1, 40, 2000.0, 40, 0, 6), self::subs(2, 5, 1000.0, 5, 0, 0)],
            [self::move(1, 10000.0, 300.0, 100.0, 200.0), self::move(2, 4000.0, 0.0, 0.0, 0.0)]
        );
        $account = $report['total']['measured'];
        [, $social, $display] = $report['rows'];

        self::assertSame(2, $social['id']);
        self::assertSame('blended', $social['measured']['basis']);
        self::assertEqualsWithDelta(15 / 75, $social['measured']['own_share'], 1e-12);
        self::assertEqualsWithDelta((1000 + $account['arpa'] * 5) / 10, $social['measured']['arpa'], 1e-9);
        self::assertGreaterThan(0.0, $social['measured']['logo_churn'], 'no cancellation of its own is not no churn');
        self::assertStringContainsString('carry 20% of its churn figure', (string) $social['measured']['basis_reason']);
        self::assertEqualsWithDelta(300.0, $social['cac'], 1e-9, 'its own spend over its own customers');

        self::assertSame('account', $display['measured']['basis'], 'no subscriber of its own');
        self::assertSame(0.0, $display['measured']['own_share']);
        self::assertEqualsWithDelta($account['logo_churn'], $display['measured']['logo_churn'], 1e-12);
        self::assertEqualsWithDelta(200.0, $display['cac'], 1e-9);
    }

    public function testTheCostIsPerPayingCustomerAndATrialOnlyWidensTheHopefulEnd(): void
    {
        $base = [
            [['id' => 1, 'name' => 'Search', 'cost' => 3000.0]],
            [self::subs(1, 40, 2000.0, 40, 0, 6)],
            [self::move(1, 10000.0, 300.0, 100.0, 200.0)],
        ];
        $plain = self::report($base[0], [self::newRow(1, 10, 0, 50)], $base[1], $base[2]);
        $trial = self::report($base[0], [self::newRow(1, 10, 20, 50)], $base[1], $base[2]);
        $row = $trial['rows'][0];

        self::assertEqualsWithDelta(300.0, $row['cac'], 1e-9, 'spend over the 10 who paid, not the 50 identified');
        self::assertSame(10, $row['new_customers']);
        self::assertSame(20, $row['new_on_trial']);
        self::assertSame(50, $row['new_identified']);
        self::assertSame($plain['rows'][0]['cac'], $row['cac'], 'a trial is not a paying customer');
        self::assertSame($plain['rows'][0]['cac_high'], $row['cac_high'], 'nor makes the cautious end cheaper');
        self::assertLessThan($plain['rows'][0]['cac_low'], $row['cac_low'], 'it may yet pay: the hopeful end');
        self::assertSame(20, $trial['total']['new_on_trial']);
    }

    public function testRefundsComeOffWhatACustomerIsWorth(): void
    {
        $args = [
            [['id' => 1, 'name' => 'Search', 'cost' => 6000.0]],
            [self::newRow(1, 30)],
            [self::subs(1, 40, 2000.0, 40, 0, 6)],
            [self::move(1, 10000.0, 300.0, 100.0, 200.0)],
        ];
        $kept = self::report(...$args);
        $refunded = self::report(...[...$args, [self::refunds(1, 20000.0, 2000.0)]]);
        $measured = $refunded['total']['measured'];

        self::assertNull($kept['total']['measured']['refund_rate'], 'nothing billed is not no refunds');
        self::assertEqualsWithDelta(0.1, $measured['refund_rate'], 1e-12);
        self::assertEqualsWithDelta(45.0, $measured['arpa_kept'], 1e-9);
        self::assertEqualsWithDelta(50.0, $measured['arpa'], 1e-9, 'what is charged stays as charged');
        self::assertEqualsWithDelta(0.9 * $kept['rows'][0]['ltv'], $refunded['rows'][0]['ltv'], 1e-6);
        self::assertGreaterThan($kept['rows'][0]['payback_months'], $refunded['rows'][0]['payback_months']);

        $all = self::report(...[...$args, [self::refunds(1, 1000.0, 1000.0)]]);
        self::assertStringContainsString('took back everything billed', $all['total']['problems']['arpa']);
    }

    public function testTheModelStartsFromWhatCustomersPaidWhenTheyBeganNotFromYearsOfExpansion(): void
    {
        // Customers who began at 100 and have stayed 0 and 24 months while
        // staying customers' revenue grew 2% a month, over a book large enough
        // ($scale times the starting revenue) for the rate to be believed.
        $book = static function (float $scale, float $contraction, float $expansion, bool $ages = true): array {
            $subs = self::subs(1, 2, 100.0 + 100.0 * 1.02 ** 24, 2, 0, 0);
            if ($ages) {
                $subs['mrr_by_age'] = [0 => 100.0, 24 => 100.0 * 1.02 ** 24];
            }

            return self::report(
                [['id' => 1, 'name' => 'Search', 'cost' => 1000.0]],
                [self::newRow(1, 10)],
                [$subs],
                [self::move(1, 10500.0 * $scale, 500.0 * $scale, $contraction * $scale, $expansion * $scale)]
            )['total']['measured'];
        };
        $arpa = (100.0 + 100.0 * 1.02 ** 24) / 2;
        $weight = static function (float $scale) use ($arpa): float {
            $months = 10000.0 * $scale / $arpa;

            return $months / ($months + PaybackReport::GROWTH_PRIOR_MONTHS);
        };
        $rate = 210.0 / 10500.0;
        foreach ([0.1, 100.0] as $scale) {
            $measured = $book($scale, 0.0, 210.0);
            $taken = $weight($scale) * $rate;
            $case = "a book $scale times as large";
            self::assertEqualsWithDelta(0.021, $measured['survivor_growth'], 1e-12, 'the rate is said as measured');
            self::assertEqualsWithDelta($taken, $measured['survivor_growth_used'], 1e-12, $case);
            $start = (100.0 + 100.0 * 1.02 ** 24 / (1 + $taken) ** 24) / 2;
            self::assertEqualsWithDelta($start, $measured['arpa_start'], 1e-9, $case);
            self::assertEqualsWithDelta($start, $measured['arpa_kept'], 1e-9, 'the model is given the starting figure');
            self::assertEqualsWithDelta($arpa, $measured['arpa'], 1e-9, 'today\'s stays as is');
            // The model grows a new customer by the rate it was taken back by.
            self::assertEqualsWithDelta($taken, $measured['expansion'], 1e-12, $case);
            self::assertEqualsWithDelta($rate, $measured['expansion_measured'], 1e-12, $case);
        }
        // A few customers' history is mostly not believed; hundreds' mostly is.
        self::assertLessThan(0.2, $weight(0.1));
        self::assertGreaterThan(0.9, $weight(100.0));

        // Contraction leaves today's figure and the expansion as measured.
        $shrinking = $book(100.0, 210.0, 0.0);
        self::assertEqualsWithDelta($arpa, $shrinking['arpa_start'], 1e-9);
        self::assertSame(0.0, $shrinking['survivor_growth_used']);
        // No age history leaves today's figure, and expansion is only cut back
        // where it would retain more than a year can.
        $noAges = $book(100.0, 0.0, 210.0, false);
        self::assertEqualsWithDelta($arpa, $noAges['arpa_start'], 1e-9);
        self::assertEqualsWithDelta($rate, $noAges['expansion'], 1e-12);

        // A burst of upgrades is held within MAX_SURVIVOR_GROWTH a month.
        $burst = $book(100.0, 0.0, 9000.0);
        self::assertLessThanOrEqual(
            PaybackReport::MAX_SURVIVOR_GROWTH * $weight(100.0) + 1e-12,
            $burst['survivor_growth_used']
        );
    }

    /**
     * Twenty customers at 50 a month, 0 to 48 months old, one cancellation, a
     * cost of 400 each: the book a single plan change was measured on.
     *
     * @param array<int, float> $extraByAge MRR a plan change added at an age
     * @return array<string, mixed> the source's row
     */
    private static function bookOfTwenty(float $contraction, float $expansion, array $extraByAge = []): array
    {
        $byAge = [];
        for ($i = 0; $i < 20; $i++) {
            $age = (int) round($i * 48 / 19);
            $byAge[$age] = ($byAge[$age] ?? 0.0) + 50.0;
        }
        foreach ($extraByAge as $age => $mrr) {
            $byAge[$age] += $mrr;
        }
        $subs = self::subs(1, 20, array_sum($byAge), 20, 0, 1) + ['mrr_by_age' => $byAge];

        return self::report(
            [['id' => 1, 'name' => 'Search', 'cost' => 8000.0]],
            [self::newRow(1, 20)],
            [$subs],
            [self::move(1, 6000.0 + $contraction, 50.0, $contraction, $expansion)]
        )['rows'][0];
    }

    public function testOneDowngradeNeverMakesASourceLookBetter(): void
    {
        $base = self::bookOfTwenty(0.0, 0.0);
        self::assertEqualsWithDelta(50.0, $base['measured']['arpa_start'], 1e-9);
        self::assertSame('keep', $base['verdict']);
        $rank = array_flip(PaybackReport::VERDICTS);
        // One customer moved from a dearer plan to the same 50: the contraction
        // is measured, and today's revenue stands as the start.
        foreach ([30.0, 60.0, 100.0, 150.0, 200.0, 250.0, 300.0, 350.0, 400.0, 450.0] as $contraction) {
            $row = self::bookOfTwenty($contraction, 0.0);
            self::assertLessThan(0.0, $row['measured']['survivor_growth']);
            $case = "a downgrade of $contraction";
            self::assertEqualsWithDelta(50.0, $row['measured']['arpa_start'], 1e-9, $case);
            self::assertGreaterThanOrEqual($base['payback_months'], $row['payback_months'], $case);
            self::assertLessThanOrEqual($base['ltv_cac'], $row['ltv_cac'], $case);
            self::assertGreaterThanOrEqual($rank[$base['verdict']], $rank[$row['verdict']], $case);
        }
    }

    public function testOneUpgradeInASmallBookIsMostlyNotBelievedEitherWay(): void
    {
        $base = self::bookOfTwenty(0.0, 0.0);
        // The oldest customer moved from 50 to 500.
        $row = self::bookOfTwenty(0.0, 450.0, [48 => 450.0]);
        $arpa = 1450.0 / 20;
        self::assertEqualsWithDelta($arpa, $row['measured']['arpa'], 1e-9);
        self::assertLessThan(0.5, $row['measured']['growth_weight']);
        self::assertLessThan($arpa, $row['measured']['arpa_start']);
        // Taken back from the start and given to new customers by one rate,
        // so the upgrade cannot make the source look worse.
        self::assertEqualsWithDelta($row['measured']['survivor_growth_used'], $row['measured']['expansion'], 1e-12);
        self::assertLessThanOrEqual($base['payback_months'], $row['payback_months'], 'more revenue, no longer payback');
        self::assertGreaterThanOrEqual($base['ltv_cac'], $row['ltv_cac']);
    }

    public function testYearsOfAgeAreNotTakenBackAtAFewMonthsRate(): void
    {
        $old = static function (int $age, float $contraction, float $expansion): array {
            $subs = self::subs(1, 20, 1000.0, 20, 0, 1) + ['mrr_by_age' => [$age => 1000.0]];

            return self::report(
                [['id' => 1, 'name' => 'Search', 'cost' => 8000.0]],
                [self::newRow(1, 20)],
                [$subs],
                [self::move(1, 6000.0 + $contraction, 50.0, $contraction, $expansion)]
            )['total']['measured'];
        };
        // Shrinking at the most a month for 120 months does not make 50 today
        // thousands when they began.
        self::assertEqualsWithDelta(50.0, $old(120, 450.0, 0.0)['arpa_start'], 1e-9);
        // Growing for 240 months is taken back over the model's horizon at
        // most, the months it grows a new customer by the same rate.
        $grown = $old(240, 0.0, 450.0);
        self::assertGreaterThan(0.0, $grown['survivor_growth_used']);
        self::assertEqualsWithDelta(
            50.0 / (1 + $grown['survivor_growth_used']) ** self::SETTINGS['horizon_months'],
            $grown['arpa_start'],
            1e-9
        );
        self::assertEqualsWithDelta($grown['arpa_start'], $old(60, 0.0, 450.0)['arpa_start'], 1e-9);
        // Six months of a book of twenty is believed less than half, and the
        // rate not taken back is not given to new customers either.
        self::assertLessThan(0.5, $grown['growth_weight']);
        self::assertLessThan(0.5 * PaybackReport::MAX_SURVIVOR_GROWTH, $grown['survivor_growth_used']);
        self::assertEqualsWithDelta($grown['survivor_growth_used'], $grown['expansion'], 1e-12);
    }

    public function testEveryJudgedFigureCarriesARangeThatNarrowsWithData(): void
    {
        $few = self::report(
            [['id' => 1, 'name' => 'Search', 'cost' => 1000.0]],
            [self::newRow(1, 5)],
            [self::subs(1, 20, 1000.0, 20, 0, 2)],
            [self::move(1, 1000.0, 40.0, 0.0, 10.0)]
        )['rows'][0];
        $many = self::report(
            [['id' => 1, 'name' => 'Search', 'cost' => 100000.0]],
            [self::newRow(1, 500)],
            [self::subs(1, 2000, 100000.0, 2000, 0, 200)],
            [self::move(1, 100000.0, 4000.0, 0.0, 1000.0)]
        )['rows'][0];

        // The account's paid figure, where every new customer came from paid
        // traffic: the hopeful end counts more of both, never more paid than all.
        $account = self::report(
            [['id' => 1, 'name' => 'Search', 'cost' => 1000.0]],
            [self::newRow(1, 5)],
            [self::subs(1, 20, 1000.0, 20, 0, 2)],
            [self::move(1, 1000.0, 40.0, 0.0, 10.0)]
        )['total']['paid'];

        foreach (['few' => $few, 'many' => $many, 'account' => $account] as $label => $row) {
            foreach (['cac', 'payback', 'ltv_cac'] as $figure) {
                $mid = $row[$figure === 'payback' ? 'payback_months' : $figure];
                self::assertLessThanOrEqual($mid, $row[$figure . '_low'], "$label $figure low");
                self::assertGreaterThanOrEqual($mid, $row[$figure . '_high'], "$label $figure high");
            }
        }
        // The same rates and cost per customer, a hundred times the data.
        self::assertEqualsWithDelta($few['cac'], $many['cac'], 1e-9);
        $spread = static fn (array $row): float => $row['ltv_cac_high'] / $row['ltv_cac_low'];
        self::assertLessThan($spread($few) / 2, $spread($many));
        self::assertSame('low', $few['confidence']);
        self::assertSame('high', $many['confidence']);
    }

    public function testTheVerdictIsReadFromTheRangeNotTheMiddle(): void
    {
        $subs = [self::subs(1, 2000, 100000.0, 2000, 0, 100)];
        $move = [self::move(1, 100000.0, 2000.0, 0.0, 500.0)];
        $judge = static fn (float $cost, int $paying): array => self::report(
            [['id' => 1, 'name' => 'Search', 'cost' => $cost]],
            [self::newRow(1, $paying)],
            $subs,
            $move
        )['rows'][0];

        $cheap = $judge(5000.0, 200);
        self::assertSame('scale', $cheap['verdict']);
        self::assertGreaterThanOrEqual(3.0, $cheap['ltv_cac_low']);
        self::assertLessThanOrEqual(12.0, $cheap['payback_high']);

        $dear = $judge(400000.0, 200);
        self::assertSame('cut', $dear['verdict']);
        self::assertLessThan(1.0, $dear['ltv_cac_high']);

        $near = $judge(1500.0, 2);
        self::assertSame('unsure', $near['verdict'], 'two customers cannot say which side of break-even');
        self::assertIsInt($near['customers_to_settle']);
        self::assertGreaterThan(0, $near['customers_to_settle']);
        self::assertStringContainsString('from it at this cost would settle it', $near['verdict_reason']);
        $settled = $judge(1500.0 / 2 * (2 + $near['customers_to_settle']), 2 + $near['customers_to_settle']);
        self::assertNotSame('unsure', $settled['verdict'], 'that many more at the same cost settles it');
        $short = $judge(1500.0 / 2 * (1 + $near['customers_to_settle']), 1 + $near['customers_to_settle']);
        self::assertSame('unsure', $short['verdict'], 'and one fewer does not');

        $paid = self::report(
            [['id' => 1, 'name' => 'Search', 'cost' => 5000.0], ['id' => 2, 'name' => 'Social', 'cost' => 400000.0]],
            [self::newRow(1, 200), self::newRow(2, 200)],
            [self::subs(1, 2000, 100000.0, 2000, 0, 100), self::subs(2, 2000, 100000.0, 2000, 0, 100)],
            [self::move(1, 100000.0, 2000.0, 0.0, 500.0), self::move(2, 100000.0, 2000.0, 0.0, 500.0)]
        );
        $summary = $paid['summary'];
        self::assertSame(1, $summary['verdicts']['scale']);
        self::assertSame(1, $summary['verdicts']['cut']);
        self::assertEqualsWithDelta(400000 / 405000, $summary['spend_cut_share'], 1e-12);
        self::assertSame(1, $summary['best']['id']);
        self::assertSame(2, $summary['worst']['id']);
        self::assertContains($paid['total']['paid']['verdict'], PaybackReport::VERDICTS);
    }

    public function testTwoPayingCustomersAndNoCancellationAreTooLittleToScale(): void
    {
        $report = self::report(
            [['id' => 1, 'name' => 'Search', 'cost' => 200.0]],
            [self::newRow(1, 2)],
            [self::subs(1, 2, 100.0, 2, 0, 0)],
            [self::move(1, 200.0, 0.0, 0.0, 0.0)]
        );
        $row = $report['rows'][0];
        // The source is the whole account: its range rests on the account's
        // own six months, not on them again as sixty months of the account's.
        self::assertEqualsWithDelta(0.5, $row['measured']['churn_events'], 1e-12);
        self::assertEqualsWithDelta(6.0, $row['measured']['churn_exposure'], 1e-12);
        self::assertSame('low', $row['confidence']);
        self::assertLessThan(1.0, $row['ltv_cac_low'], 'no cancellation in six months leaves a churn that loses money');
        self::assertSame('unsure', $row['verdict'], 'it was scale');
        self::assertSame('unsure', $report['total']['paid']['verdict']);
    }

    public function testASourcesRangeCountsAtMostThePriorMonthsOfTheRestOfTheAccount(): void
    {
        $report = self::report(
            [['id' => 1, 'name' => 'Search', 'cost' => 6000.0], ['id' => 2, 'name' => 'Social', 'cost' => 900.0]],
            [self::newRow(1, 30), self::newRow(2, 3)],
            [self::subs(1, 40, 2000.0, 40, 0, 6), self::subs(2, 5, 1000.0, 5, 0, 0)],
            [self::move(1, 10000.0, 300.0, 100.0, 200.0), self::move(2, 4000.0, 0.0, 0.0, 0.0)]
        );
        [$search, $social] = $report['rows'];
        // Social's 15 months and none cancelled, with 60 of Search's 138 months and their share of its 6.
        $weight = 60 / 138;
        self::assertEqualsWithDelta(0.5 + 6 * $weight, $social['measured']['churn_events'], 1e-12);
        self::assertEqualsWithDelta(15.0 + 60.0, $social['measured']['churn_exposure'], 1e-12);
        // Search's 138 months and 6, with Social's 15 months whole.
        self::assertEqualsWithDelta(6.5, $search['measured']['churn_events'], 1e-12);
        self::assertEqualsWithDelta(153.0, $search['measured']['churn_exposure'], 1e-12);
        self::assertEqualsWithDelta(6.5, $report['total']['measured']['churn_events'], 1e-12);
        self::assertEqualsWithDelta(153.0, $report['total']['measured']['churn_exposure'], 1e-12);
    }

    public function testNoCancellationYetIsAShortHistoryNotALifetimeOfTheWholeHorizon(): void
    {
        $report = self::report(
            [['id' => 1, 'name' => 'Search', 'cost' => 200.0]],
            [self::newRow(1, 1)],
            [self::subs(1, 1, 50.0, 1, 0, 0)],
            [self::move(1, 50.0, 0.0, 0.0, 0.0)]
        );
        $measured = $report['total']['measured'];
        self::assertEqualsWithDelta((1 / 6) / 3, $measured['logo_churn'], 1e-12);
        self::assertEqualsWithDelta(0.5, $measured['churn_events'], 1e-12, 'Jeffreys: half an event');
        $reason = $measured['basis_reason'];
        self::assertIsString($reason);
        self::assertStringContainsString('1 paying customer', $reason);
        self::assertStringContainsString('no cancellation yet', $reason);
        self::assertStringContainsString($reason, $report['rows'][0]['measured']['basis_reason']);

        $many = self::report(
            [['id' => 1, 'name' => 'Search', 'cost' => 6000.0]],
            [self::newRow(1, 30)],
            [self::subs(1, 40, 2000.0, 40, 0, 3)],
            [self::move(1, 10000.0, 200.0, 0.0, 100.0)]
        );
        self::assertNull($many['total']['measured']['basis_reason']);
    }

    public function testRowsComeMostSpendFirstAndAnOrganicSourceIsListedWithWhatStopsIt(): void
    {
        $report = self::report(
            [['id' => 3, 'name' => 'Cheap', 'cost' => 100.0], ['id' => 1, 'name' => 'Dear', 'cost' => 5000.0],
                ['id' => 9, 'name' => 'Idle', 'cost' => 0.0]],
            [self::newRow(1, 10), self::newRow(3, 2), self::newRow(4, 7), self::newRow(null, 5),
                self::newRow(5, 0, 0, 4)],
            [self::subs(null, 30, 1500.0, 30, 0, 3)]
        );
        $why = 'a source with no spend and no customers is left out';
        self::assertSame([1, 3, 4, 5], array_column($report['rows'], 'id'), $why);
        [, , $organic, $unpaid] = $report['rows'];
        self::assertNull($organic['cac']);
        self::assertStringContainsString('Nothing was spent on it', $organic['problems']['spend']);
        self::assertNull($organic['verdict']);
        self::assertStringStartsWith('Not judged: ', $organic['verdict_reason']);
        self::assertStringContainsString('has paid yet', $unpaid['problems']['spend']);

        $total = $report['total'];
        self::assertSame(24, $total['new_customers']);
        self::assertSame(28, $total['new_identified']);
        self::assertSame(12, $total['paid_customers'], 'customers of sources that spent');
        self::assertSame(5, $total['untracked_new_customers']);
        self::assertEqualsWithDelta(5100.0 / 12, $total['paid']['cac'], 1e-9);
        self::assertEqualsWithDelta(5100.0 / 24, $total['blended']['cac'], 1e-9, 'every new customer, tracked or not');
        self::assertSame('blended', $total['main']);
        self::assertSame(1, $report['summary']['verdicts']['not_judged'] - 1, 'organic and unpaid are not judged');
        self::assertNull($total['measured']['revenue_churn'], 'no monthly revenue to compare');
        self::assertNull($total['measured']['expansion']);
    }

    public function testSpendNoSourceCarriesCountsTowardTheAccountOnly(): void
    {
        $report = self::report(
            [['id' => 1, 'name' => 'Search', 'cost' => 1000.0]],
            [self::newRow(1, 10)],
            [self::subs(1, 25, 1250.0, 25, 0, 1)],
            [],
            [],
            ['other_spend' => 750.0] + self::SETTINGS,
            1250.0
        );
        self::assertEqualsWithDelta(250.0, $report['total']['unattributed_spend'], 1e-9);
        self::assertEqualsWithDelta(125.0, $report['total']['paid']['cac'], 1e-9);
        self::assertEqualsWithDelta(200.0, $report['total']['blended']['cac'], 1e-9, 'with other_spend');
        self::assertEqualsWithDelta(100.0, $report['rows'][0]['cac'], 1e-9);
    }

    public function testNoSubscriptionsIsAProblemNotAZero(): void
    {
        $report = self::report([['id' => 1, 'name' => 'Search', 'cost' => 1000.0]], [self::newRow(1, 10)], []);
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
            $report = self::report(
                [['id' => 1, 'name' => 'Search', 'cost' => 6000.0]],
                [self::newRow(1, 30)],
                [self::subs(1, 40, 2000.0, 40, 0, 0)],
                [self::move(1, 200.0, 0.0, 0.0, $added)]
            );
            $row = $report['rows'][0];
            $measured = $row['measured'];
            self::assertTrue($measured['expansion_capped'], "expansion of $added on 200");
            self::assertEqualsWithDelta(1.2, $row['net_revenue_retention_12m'], 1e-9);
            // 40 customers at $50, 80% margin, little churn, at most 120% a
            // year for 60 months: about 19 times a $200 cost, not billions.
            self::assertLessThan(20.0, $row['ltv_cac'], "expansion of $added on 200");
        }

        // An ordinary 1% a month is left as measured.
        $report = self::report(
            [['id' => 1, 'name' => 'Search', 'cost' => 6000.0]],
            [self::newRow(1, 30)],
            [self::subs(1, 40, 2000.0, 40, 0, 3)],
            [self::move(1, 10000.0, 200.0, 0.0, 100.0)]
        );
        self::assertFalse($report['rows'][0]['measured']['expansion_capped']);
        self::assertEqualsWithDelta(0.01, $report['total']['measured']['expansion'], 1e-12);
    }

    public function testSubscriptionsInAnotherCurrencyAreNamedNotSilentlyDropped(): void
    {
        $report = self::report(
            [['id' => 1, 'name' => 'Search', 'cost' => 600.0]],
            [self::newRow(1, 3)],
            [self::subs(1, 0, 0.0, 0, 0, 0, 3)],
            [],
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
        $report = self::report(
            [['id' => 1, 'name' => 'Search', 'cost' => 6000.0]],
            [self::newRow(1, 30)],
            [self::subs(1, 40, 2000.0, 40, 0, 3)],
            [self::move(1, 500.0, 500.0, 0.0, 0.0)]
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
        $refunds = [];
        for ($id = 1; $id <= 30; $id++) {
            if ($id % 3 !== 0) {
                $spend[] = ['id' => $id, 'name' => "Source $id", 'cost' => (float) (($id * 37) % 11) * 100.0];
            }
            $new[] = self::newRow($id, ($id * 7) % 5, $id % 2);
            $subs[] = self::subs($id, $id, 50.0 * $id, $id, 0, $id % 4);
            $move[] = self::move($id, 50.0 * $id, 2.0 * $id, 0.0, 1.0 * $id);
            $refunds[] = self::refunds($id, 150.0 * $id, (float) ($id % 3));
        }
        $whole = PaybackReport::build($spend, 9000.0, $new, $subs, $move, $refunds, self::SETTINGS);
        self::assertCount(30, $whole['rows']);
        foreach ([[0, 7], [7, 7], [25, 7], [30, 7], [40, 1]] as [$offset, $take]) {
            $page = PaybackReport::build($spend, 9000.0, $new, $subs, $move, $refunds, self::SETTINGS, $offset, $take);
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
            $new[] = self::newRow($id, 1 + $id % 3);
            $subs[] = self::subs($id, 25, 1250.0, 25, 0, 1);
            $move[] = self::move($id, 1250.0, 25.0, 0.0, 10.0);
        }
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $page = PaybackReport::build($spend, 1e6, $new, $subs, $move, [], self::SETTINGS, 0, 51);
        $used = memory_get_peak_usage() - $before;
        self::assertCount(51, $page['rows']);
        self::assertSame(10000, $page['rows'][0]['id'], 'the most spend first');
        self::assertSame(array_sum(array_column($new, 'new_paying')), $page['total']['new_customers']);
        self::assertLessThan(48 * 1024 * 1024, $used, 'a page of 51 rows over 40,000 sources');
    }
    public function testDaysWithClicksAndNoCostLeaveACostedSourceWithoutRatios(): void
    {
        $day = static fn (string $d, ?int $id, int $clicks, float $cost): array
            => ['period' => $d, 'group_id' => $id, 'group_name' => null, 'total_clicks' => $clicks, 'total_cost' => $cost];
        $days = PaybackReport::costDays([
            $day('2026-03-02', 1, 40, 120.0),
            $day('2026-03-01', 1, 30, 0.0),
            $day('2026-03-03', 1, 4, 0.0),
            $day('2026-03-04', 1, 20, 0.0),
            $day('2026-03-01', 2, 50, 0.0),
            $day('2026-03-02', 2, 10, 0.0),
            $day('2026-03-01', 3, 25, 75.0),
            $day('2026-03-01', null, 99, 0.0),
        ]);
        self::assertSame(['days' => 4, 'clicks' => 94, 'gap_days' => ['2026-03-01', '2026-03-04'], 'gap_clicks' => 50,
            'costed_days' => 1], $days[1], 'a day under the click floor is no gap; gaps run oldest first');
        self::assertSame([], $days[2]['gap_days'], 'no cost on any day is the spend problem, not a gap');
        self::assertSame([], $days[3]['gap_days']);
        self::assertArrayNotHasKey(0, $days, 'clicks no source carries are no source\'s');

        $report = self::report(
            [['id' => 1, 'name' => 'Search', 'cost' => 120.0], ['id' => 3, 'name' => 'Social', 'cost' => 75.0]],
            [self::newRow(1, 30), self::newRow(3, 30)],
            [self::subs(1, 40, 2000.0, 40, 10, 6), self::subs(3, 40, 2000.0, 40, 10, 6)],
            [self::move(1, 10000.0, 300.0, 100.0, 200.0), self::move(3, 10000.0, 300.0, 100.0, 200.0)]
        );
        self::assertNotNull($report['rows'][0]['ltv_cac']);
        $out = PaybackReport::withCostGaps($report, $days);
        [$gappy, $whole] = $out['rows'];
        self::assertSame(1, $gappy['id']);
        foreach (PaybackReport::COST_FIGURES as $key) {
            self::assertNull($gappy[$key], "$key rests on a cost that misses days");
        }
        self::assertSame($report['rows'][0]['ltv'], $gappy['ltv'], 'the lifetime value needs no cost');
        self::assertSame('2 of the 4 days it had clicks in this range have no cost recorded (the first on 2026-03-01,'
            . ' the last on 2026-03-04), 50 of its 94 clicks: its cost per customer would read as lower than it is.',
            $gappy['problems']['partial_cost']);
        self::assertStringStartsWith('Not judged: ', $gappy['verdict_reason']);
        self::assertSame($report['rows'][1], $whole);
        self::assertSame(PaybackReport::summary($out['rows']), $out['summary']);

        $this->expectException(\UnexpectedValueException::class);
        PaybackReport::costDays([['period' => '2026-03-01', 'group_id' => 1, 'total_clicks' => 3]]);
    }
}
