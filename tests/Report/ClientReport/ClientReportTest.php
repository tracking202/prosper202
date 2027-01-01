<?php

declare(strict_types=1);

namespace Tests\Report\ClientReport;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\ClientReport\ClientReport;
use Prosper202\Report\ClientReport\ClientReportText;

/**
 * ClientReport::build() writes a window up from its totals: which changes are
 * bigger than chance, the headline those changes earn, why the cost per
 * conversion moved, a run of days that recorded nothing, and the next steps.
 */
final class ClientReportTest extends TestCase
{
    private const NOVEMBER = ['current' => ['from' => '2026-11-01', 'to' => '2026-11-30'],
        'previous' => ['from' => '2026-10-01', 'to' => '2026-10-31'], 'currency' => 'USD'];

    /** @param array<string, mixed> $options */
    private static function build(array $current, ?array $previous, array $options = [], array $campaigns = [], array $days = []): array
    {
        return ClientReport::build($current, $previous, $campaigns, $days, $options + self::NOVEMBER);
    }

    private static function t(float $cost, float $clicks, float $conv, float $value = 0.0): array
    {
        return ['cost' => $cost, 'clicks' => $clicks, 'conv' => $conv, 'value' => $value];
    }

    /** @return array<string, array<string, mixed>> */
    private static function figures(array $report): array
    {
        return array_column($report['figures'], null, 'metric');
    }

    public function testTwiceTheConversionsAtTheSameSpendIsARealGainEachOneCheaper(): void
    {
        $r = self::build(self::t(1000, 5000, 200), self::t(1000, 5000, 100));

        self::assertTrue($r['compared']);
        self::assertSame('cpa', $r['goal'], 'no revenue: judged on cost per conversion');
        self::assertSame('Conversions up 100%, and each one cheaper.', $r['headline']);
        self::assertSame('November 2026', $r['period_label']);
        self::assertSame('October 2026', $r['previous_label']);
        $f = self::figures($r);
        self::assertSame(['cost', 'conv', 'cpa', 'clicks', 'cpc', 'cvr'], array_keys($f));
        self::assertTrue($f['cpa']['better']);
        self::assertFalse($f['cpa']['could_be_chance']);
        self::assertSame(-50.0, $f['cpa']['change_pct']);
        self::assertSame('$5.00', $f['cpa']['value_text']);
        self::assertSame('$10.00', $f['cpa']['previous_text']);
        self::assertSame('steady', $f['cost']['change'], 'spend did not move');
        self::assertNull($f['cost']['better'], 'spend is neither better nor worse');
        self::assertStringContainsString('In November 2026, the ads spent $1,000 (about the same as October) and brought 200 conversions (up 100%).',
            implode(' ', $r['what_happened']));
        self::assertStringContainsString('Cost per conversion fell mainly because more of the clicks turned into conversions (4% of clicks, against 2% before).',
            implode(' ', $r['why']));
    }

    public function testASmallMoveOnFewConversionsIsMarkedAsOneThatCouldBeChance(): void
    {
        $r = self::build(self::t(110, 500, 10), self::t(100, 500, 10));

        $cpa = self::figures($r)['cpa'];
        self::assertGreaterThan(0, $cpa['change_pct']);
        self::assertTrue($cpa['could_be_chance'], '10% on 10 conversions is inside chance');
        self::assertNull($cpa['better']);
        self::assertSame(
            'Steady conversions; cost per conversion up 10% (could be chance).',
            $r['headline'],
            'a move that could be chance is said with its size, never as "held"'
        );
        self::assertStringContainsString('With 10 conversions in the smaller period, a 10% move in cost per conversion can happen by chance',
            implode(' ', $r['what_happened']));
    }

    public function testTheZScoreIsTheLogRatioOverTheCountsNoise(): void
    {
        self::assertNull(ClientReport::z(null, 1.0, 1, 1));
        self::assertNull(ClientReport::z(1.0, 0.0, 1, 1));
        $z = ClientReport::z(0.04, 0.02, 200, 100);
        self::assertEqualsWithDelta(log(2) / sqrt(1 / 200.5 + 1 / 100.5), $z, 1e-12);
        self::assertEqualsWithDelta($z / sqrt(2), ClientReport::z(0.04, 0.02, 200, 100, 2.0), 1e-12, 'revenue widens the noise');
    }

    public function testARateOverNothingIsNullNotZero(): void
    {
        $d = ClientReport::derive(['cost' => 50, 'clicks' => 0, 'conv' => 0, 'value' => 0]);
        self::assertSame(50.0, $d['cost']);
        self::assertNull($d['cpc']);
        self::assertNull($d['cpa']);
        self::assertSame(0.0, ClientReport::derive(['cost' => 50, 'clicks' => 0, 'conv' => 0, 'value' => 0])['roas']);
    }

    public function testNoSpendAndNoConversionsEachSaySo(): void
    {
        self::assertSame('No ad spend was recorded in this period.', self::build(self::t(0, 0, 0), self::t(10, 10, 1))['headline']);
        $none = self::build(self::t(500, 1000, 0), self::t(500, 1000, 20));
        self::assertSame('No conversions recorded this period, after 20 the period before.', $none['headline']);
        self::assertSame('none_recorded', $none['next_steps'][0]['id']);
    }

    public function testWithNothingBeforeItSaysWhatTheWindowDidAndComparesNothing(): void
    {
        $r = self::build(self::t(1200, 3000, 48), null, ['previous' => null]);

        self::assertFalse($r['compared']);
        self::assertNull($r['previous_label']);
        self::assertSame('48 conversions at $25.00 each.', $r['headline']);
        foreach ($r['figures'] as $figure) {
            self::assertNull($figure['change'], $figure['metric']);
            self::assertNull($figure['previous_text'], $figure['metric']);
            self::assertFalse($figure['could_be_chance'], $figure['metric']);
        }
        self::assertSame([], $r['why']);
    }

    public function testRevenueOverAFifthOfSpendIsJudgedOnReturnUnlessAGoalIsGiven(): void
    {
        $current = self::t(1000, 4000, 40, 3000);
        $r = self::build($current, self::t(1000, 4000, 40, 2000));
        self::assertSame('roas', $r['goal']);
        self::assertFalse($r['goal_set']);
        self::assertSame('Return on ad spend', self::figures($r)['roas']['label']);
        self::assertStringContainsString('a return of 3.00x on ad spend, up from 2.00x', implode(' ', $r['what_happened']));

        $asked = self::build($current, self::t(1000, 4000, 40, 2000), ['goal' => 'cpa']);
        self::assertSame('cpa', $asked['goal']);
        self::assertTrue($asked['goal_set']);
    }

    public function testATargetSaysHowFarOffItIs(): void
    {
        $over = self::build(self::t(1500, 3000, 50), self::t(1500, 3000, 50), ['goal' => 'cpa', 'target' => 25.0]);
        self::assertStringContainsString('Each conversion cost $30.00, about the same as before. The target is $25.00, so this is 20% over it.',
            implode(' ', $over['what_happened']));
        $on = self::build(self::t(1000, 3000, 50), null, ['previous' => null, 'goal' => 'cpa', 'target' => 25.0]);
        self::assertStringContainsString('The target is $25.00, so this is on target.', implode(' ', $on['what_happened']));
    }

    public function testTheConversionWordIsUsedInEveryForm(): void
    {
        $r = self::build(self::t(1000, 5000, 1), null, ['previous' => null, 'conversion_word' => 'Leads']);
        self::assertSame('lead', $r['conversion_word']);
        self::assertSame('1 lead at $1,000 each.', $r['headline']);
        self::assertSame('Leads', self::figures($r)['conv']['label']);
        self::assertSame('Cost per lead', self::figures($r)['cpa']['label']);

        self::assertSame('entries', ClientReport::plural('entry'));
        self::assertSame('days', ClientReport::plural('day'));
        self::assertSame('entry', ClientReport::singular('entries'));
        self::assertSame('sale', ClientReport::singular('sales'));
        self::assertSame('bonus', ClientReport::singular('bonus'));
    }

    public function testARunOfDaysWithSpendAndNothingRecordedLeadsTheReport(): void
    {
        $days = [];
        $total = self::t(0, 0, 0);
        for ($d = 1; $d <= 14; ++$d) {
            $quiet = $d >= 6 && $d <= 8;
            $day = ['date' => sprintf('2026-11-%02d', $d)] + self::t(100, 200, $quiet ? 0 : 4);
            $days[] = $day;
            foreach (['cost', 'clicks', 'conv'] as $k) {
                $total[$k] += $day[$k];
            }
        }
        $r = self::build($total, null, ['current' => ['from' => '2026-11-01', 'to' => '2026-11-14'], 'previous' => null], [], $days);

        self::assertSame(['from' => '2026-11-06', 'to' => '2026-11-08', 'days' => 3, 'cost' => 300.0, 'expected_conversions' => 12.0],
            $r['tracking_gap']);
        self::assertSame('44 conversions, but 3 days recorded none.', $r['headline']);
        self::assertStringStartsWith('Over Nov 6 to 8, $300 was spent with no conversions recorded, when the rest of the period points to about 12.',
            $r['worth_knowing'][0]);
        self::assertSame('tracking_gap', $r['next_steps'][0]['id']);
        self::assertNull($r['trend'], 'a gap and a trend are not both told');
    }

    public function testACampaignFarBehindTheRestIsTheStepToCut(): void
    {
        $campaigns = [
            ['name' => 'Search brand', 'id' => 1, 'c' => self::t(2000, 8000, 200), 'p' => self::t(2000, 8000, 200)],
            ['name' => 'Display', 'id' => 2, 'c' => self::t(1000, 4000, 10), 'p' => self::t(1000, 4000, 10)],
        ];
        $r = self::build(self::t(3000, 12000, 210), self::t(3000, 12000, 210), [], $campaigns);

        self::assertSame('cut_campaign', $r['next_steps'][0]['id']);
        self::assertSame('Cut the budget for Display by about a third', $r['next_steps'][0]['title']);
        self::assertStringContainsString('at $100 each, against $10.00 for the rest of the account', $r['next_steps'][0]['why']);
        self::assertCount(ClientReport::NEXT_STEPS, $r['next_steps']);
        self::assertSame(['Search brand', 'Display'], array_column($r['campaigns'], 'name'), 'biggest spend first');
    }

    public function testCampaignRowsStopAtTheLimitAndCountTheRest(): void
    {
        $campaigns = [];
        for ($i = 1; $i <= ClientReport::CAMPAIGN_ROWS + 3; ++$i) {
            $campaigns[] = ['name' => "Campaign $i", 'id' => $i, 'c' => self::t(100 + $i, 100, 5), 'p' => null];
        }
        $campaigns[] = ['name' => 'Idle', 'id' => 99, 'c' => null, 'p' => self::t(50, 50, 1)];
        $r = self::build(self::t(1200, 1100, 55), null, ['previous' => null], $campaigns);

        self::assertCount(ClientReport::CAMPAIGN_ROWS, $r['campaigns']);
        self::assertSame(3, $r['more_campaigns'], 'a campaign with no traffic in the window is not listed or counted');
        self::assertSame('Campaign 11', $r['campaigns'][0]['name']);
        self::assertSame('Campaign 11: $111 spent, 5 conversions, $22.20 each', $r['campaigns'][0]['text']);
    }

    public function testEveryReportCarriesTheStandingSteps(): void
    {
        $r = self::build(self::t(1000, 5000, 100), self::t(1000, 5000, 100));

        self::assertSame(['test_page', 'review_placements', 'review_date'], array_column($r['next_steps'], 'id'));
        foreach ($r['next_steps'] as $step) {
            self::assertNotSame('', $step['title']);
            self::assertStringEndsWith('.', $step['why']);
        }
    }

    public function testSpendIsGivenAsTheCauseOnlyWhenItMovedTheSameWayAsConversions(): void
    {
        $fell = implode(' ', self::build(self::t(1100, 50000, 700), self::t(1000, 50000, 1000))['why']);
        self::assertStringNotContainsString('because spend', $fell);
        self::assertStringContainsString('Conversions fell 30% as each conversion cost 57% more, despite a 10% rise in spend.', $fell);

        $rose = implode(' ', self::build(self::t(900, 50000, 1300), self::t(1000, 50000, 1000))['why']);
        self::assertStringNotContainsString('because spend', $rose);
        self::assertStringContainsString('Conversions rose 30% as each conversion cost 31% less, despite a 10% fall in spend.', $rose);

        $steady = implode(' ', self::build(self::t(1000, 50000, 1300), self::t(1000, 50000, 1000))['why']);
        self::assertStringNotContainsString('because spend', $steady);
        self::assertStringContainsString('Conversions rose 30% as each conversion cost 23% less, with spend steady.', $steady);

        $both = implode(' ', self::build(self::t(1300, 50000, 1300), self::t(1000, 50000, 1000))['why']);
        self::assertStringContainsString('Conversions rose 30% because spend rose 30%.', $both);
    }

    public function testConversionsFromNoneMakeNoClaimAboutTheCostOfEach(): void
    {
        $r = self::build(self::t(1000, 5000, 50), self::t(1000, 5000, 0));

        self::assertSame('Conversions up from none, at $20.00 each.', $r['headline']);
    }

    public function testAPeriodWithNoRecordedSpendHasNoCostPerConversionToCompareWith(): void
    {
        $r = self::build(self::t(1000, 5000, 100), self::t(0, 5000, 100));

        self::assertNull(ClientReport::derive(self::t(0, 5000, 100))['cpa'], 'nothing recorded is not free');
        self::assertNull(ClientReport::derive(self::t(0, 5000, 100))['cpc']);
        self::assertSame('Steady conversions, at $10.00 each.', $r['headline']);
        self::assertStringNotContainsString('$0.00', implode(' ', $r['what_happened']));
        self::assertStringContainsString('the ads spent $1,000 (none was recorded in October)', implode(' ', $r['what_happened']));
        self::assertNull(self::figures($r)['cpa']['better']);
    }

    public function testAnAccountThatRecordsNoCostIsToldAboutItsConversionsAndRevenue(): void
    {
        $r = self::build(self::t(0, 3000, 150, 4500), self::t(0, 3000, 100, 3000), ['goal' => 'cpa']);

        self::assertSame('Conversions up 50%; no ad spend was recorded.', $r['headline']);
        $happened = implode(' ', $r['what_happened']);
        self::assertStringContainsString('Prosper202 recorded 150 conversions (up 50%) and no ad spend.', $happened);
        self::assertStringContainsString('Revenue was $4,500, up from $3,000.', $happened);
        self::assertSame([], $r['why'], 'with no spend there is no cost to explain');

        $campaigns = [['name' => 'Search', 'id' => 1, 'c' => self::t(0, 1500, 80), 'p' => self::t(500, 1500, 50)],
            ['name' => 'Social', 'id' => 2, 'c' => self::t(0, 1500, 70), 'p' => self::t(500, 1500, 50)]];
        $stillRunning = self::build(self::t(0, 3000, 150), self::t(1000, 3000, 100), [], $campaigns);
        self::assertStringNotContainsString('No longer running', implode(' ', $stillRunning['why']),
            'a campaign still bringing clicks and conversions is running, whatever its recorded spend');

        $none = self::build(self::t(0, 0, 0), self::t(0, 0, 0));
        self::assertSame('No ad spend was recorded in this period.', $none['headline']);
    }

    public function testASteadyHeadlineNamesOnlyTheFiguresItTested(): void
    {
        $r = self::build(self::t(1000, 5000, 0, 3000), self::t(1000, 5000, 5, 3000), ['goal' => 'roas']);

        self::assertSame('A steady period: revenue and return on ad spend held.', $r['headline']);
    }

    /** @return list<string> */
    private static function stepIds(array $report): array
    {
        return array_column($report['next_steps'], 'id');
    }

    public function testHoldBudgetsIsAdvisedOnlyWhenConversionsLaggedWellBehindSpend(): void
    {
        $sameRate = self::build(self::t(130, 1300, 13), self::t(100, 1000, 10));
        self::assertNotContains('hold_budgets', self::stepIds($sameRate), 'spend and conversions both rose 30%');
        self::assertStringNotContainsString('did not rise', json_encode($sameRate, JSON_THROW_ON_ERROR));

        $nearly = self::build(self::t(1200, 12000, 118), self::t(1000, 10000, 100));
        self::assertNotContains('hold_budgets', self::stepIds($nearly), 'conversions rose 18% with spend up 20%');

        $flat = self::build(self::t(1300, 13000, 100), self::t(1000, 10000, 100));
        $hold = array_column($flat['next_steps'], 'why', 'id')['hold_budgets'] ?? '';
        self::assertStringStartsWith('Spend rose 30% but conversions were about the same.', $hold);

        $little = self::build(self::t(1300, 13000, 105), self::t(1000, 10000, 100));
        $hold = array_column($little['next_steps'], 'why', 'id')['hold_budgets'] ?? '';
        self::assertStringStartsWith('Spend rose 30% but conversions rose only 5%, a change that could be chance.', $hold);
    }

    public function testWhyNamesEachPartThatMovedAndNeverSaysItStayedClose(): void
    {
        foreach ([[2000, 100, 85, '4.25% of clicks, against 5% before'], [1000, 100, 80, '8% of clicks, against 10% before']] as [$clicks, $before, $now, $rates]) {
            $r = self::build(self::t(1000, $clicks, $now), self::t(1000, $clicks, $before));
            $why = implode(' ', $r['why']);
            self::assertTrue(self::figures($r)['cvr']['could_be_chance']);
            self::assertStringNotContainsString('stayed close', $why);
            self::assertStringContainsString('fewer of the clicks turned into conversions (' . $rates . '), a change that could be chance', $why);
        }

        $quiet = implode(' ', self::build(self::t(1000, 10000, 202), self::t(1000, 10000, 200))['why']);
        self::assertStringContainsString('Click prices and conversion rates stayed close to October.', $quiet, 'every part under 6%');

        // A conversion rate down a third and clicks 8% cheaper did not cancel out:
        // cost per conversion rose 38%, on too few conversions to call.
        $lopsided = implode(' ', self::build(self::t(92, 100, 4), self::t(100, 100, 6))['why']);
        self::assertStringNotContainsString('held', $lopsided);
        self::assertStringContainsString('Cost per conversion rose 38%, a change that could be chance:', $lopsided);
    }

    public function testAHeadlineNeverCallsAMoveThatCouldBeChanceSteady(): void
    {
        $r = self::build(self::t(1000, 10000, 80), self::t(1000, 10000, 100));
        self::assertSame('Conversions down 20% (could be chance); cost per conversion up 25% (could be chance).', $r['headline']);
        self::assertStringContainsString('brought 80 conversions (down 20%, could be chance)', implode(' ', $r['what_happened']));
    }

    public function testTheLastDayOfAWindowSoFarIsLeftOutOfTheGapCheck(): void
    {
        $days = [];
        $total = self::t(0, 0, 0);
        for ($d = 1; $d <= 14; ++$d) {
            $day = ['date' => sprintf('2026-11-%02d', $d)] + self::t(100, 200, $d >= 13 ? 0 : 4);
            $days[] = $day;
            foreach (['cost', 'clicks', 'conv'] as $k) {
                $total[$k] += $day[$k];
            }
        }
        $window = ['current' => ['from' => '2026-11-01', 'to' => '2026-11-30'], 'previous' => null];
        self::assertNotNull(self::build($total, null, $window, [], $days)['tracking_gap'], 'two whole days with nothing');
        $soFar = self::build($total, null, $window + ['to_date' => true], [], $days);
        self::assertNull($soFar['tracking_gap'], 'today is not over: its conversions may still come');
        self::assertSame('November 2026 (so far)', $soFar['period_label']);
    }

    public function testRevenueInOtherCurrenciesIsSaidWhereTheReportIsRead(): void
    {
        $others = [['currency' => 'EUR', 'conversions' => 3, 'amount' => 120.5]];
        $r = self::build(self::t(1000, 4000, 40, 3000), self::t(1000, 4000, 40, 3000), ['other_currencies' => $others]);

        self::assertStringStartsWith(
            'Current period: Not all revenue is in USD. The selected traffic also recorded EUR 120.50 (3 conversions).',
            implode(' ', $r['worth_knowing'])
        );
        self::assertSame('cpa', $r['goal']);
        self::assertArrayNotHasKey('value', array_column($r['figures'], null, 'metric'));
        self::assertSame([], self::build(self::t(1000, 4000, 40, 3000), null, ['previous' => null])['worth_knowing']);

        // A sale in euros refunded in full: the revenue is all in dollars.
        $refunded = [['currency' => 'EUR', 'conversions' => 1, 'amount' => 0.0]];
        $period = [self::t(1000, 4000, 40, 3000), self::t(1000, 4000, 40, 3000)];
        self::assertSame(self::build(...$period), self::build(...[...$period, ['other_currencies' => $refunded, 'previous_other_currencies' => $refunded]]));
    }

    public function testACostPerClickUnderACentIsWrittenWithTheDigitsThatTellTheTwoApart(): void
    {
        // $300 and $250 on 100,000 clicks each: $0.003 against $0.0025, up 20%.
        $r = self::build(self::t(300, 100000, 1000), self::t(250, 100000, 1000));
        $cpc = self::figures($r)['cpc'];
        self::assertSame(['$0.003', '$0.0025', 'up 20%'], [$cpc['value_text'], $cpc['previous_text'], $cpc['change']]);
        self::assertStringContainsString('clicks cost more ($0.003 each, against $0.0025 before)', implode(' ', $r['why']));
        self::assertSame(['$0.30', '$0.25'], [self::figures($r)['cpa']['value_text'], self::figures($r)['cpa']['previous_text']]);

        // $0.045 against $0.05 is cheaper, and reads so.
        $r = self::build(self::t(4500, 100000, 1000), self::t(5000, 100000, 1000));
        $cpc = self::figures($r)['cpc'];
        self::assertSame(['$0.045', '$0.05'], [$cpc['value_text'], $cpc['previous_text']]);
        self::assertStringContainsString('clicks got cheaper ($0.045 each, against $0.05 before)', implode(' ', $r['why']));
        self::assertStringContainsString('Cost per click: $0.045', ClientReportText::render($r));
    }

    public function testNoFigureIsCalledAChangeFromAValueItWritesTheSame(): void
    {
        mt_srand(6080);
        for ($i = 0; $i < 400; $i++) {
            $clicks = (float) mt_rand(1000, 2000000);
            $t = static fn (float $scale): array => self::t(
                round($clicks * mt_rand(1, 4000) / 100000 * $scale, 2),
                round($clicks * mt_rand(80, 120) / 100),
                (float) mt_rand(1, 3000),
                round(mt_rand(0, 1) * mt_rand(1, 500000) / 100, 2)
            );
            $r = self::build($t(1.0), $t(mt_rand(90, 110) / 100));
            foreach ($r['figures'] as $figure) {
                if ($figure['change'] !== null && $figure['change'] !== 'steady' && $figure['change'] !== 'new') {
                    self::assertNotSame($figure['value_text'], $figure['previous_text'], json_encode($figure));
                }
            }
            foreach ($r['why'] as $line) {
                self::assertDoesNotMatchRegularExpression('/\((\S+) (each|of clicks|on average), against \1 before\)/', $line);
            }
        }
    }

    public function testSpendBelowZeroIsNeverCalledNoSpend(): void
    {
        $r = self::build(self::t(-50, 1000, 20), self::t(100, 1000, 20));
        $all = json_encode($r, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('no ad spend', strtolower($all));
        self::assertStringContainsString('-$50.00', $r['headline']);
        self::assertStringContainsString('a recorded spend of -$50.00', implode(' ', $r['what_happened']));
        self::assertNull(self::figures($r)['cost']['change'], 'no percent across zero');
        self::assertStringNotContainsString('150%', $all);

        $none = self::build(self::t(-50, 0, 0), null, ['previous' => null]);
        self::assertSame('The spend recorded in this period was -$50.00, below zero.', $none['headline']);
    }
}
