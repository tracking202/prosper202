<?php

declare(strict_types=1);

namespace Tests\Report\ChannelMix;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\ChannelMix\ChannelMix;
use Prosper202\Report\ChannelMix\MixModel;

/**
 * The channel mix answer: which sources are channels, what counts as a sale,
 * the move it makes, and why there is no model when there is none.
 */
final class ChannelMixTest extends TestCase
{
    private const RERUNS = 60;

    /** @return array<string, mixed> */
    private static function answer(array $made, array $asked = []): array
    {
        $asked += ['sales' => null, 'margin' => null];

        return ChannelMix::answer($made['weeks'], $made['sources'], $asked, self::RERUNS);
    }

    public function testWithAMarginItMovesBudgetFromTheSourceBelowBreakEvenToTheOneAbove(): void
    {
        $made = SyntheticWeeks::make(SyntheticWeeks::fourSources(), 104, 8);
        $a = self::answer($made, ['margin' => 0.5]);

        self::assertSame('modelled', $a['state']);
        self::assertSame('revenue', $a['sales']['measure']);
        self::assertSame(2.0, $a['break_even']);
        self::assertSame(['Google Ads', 'Bing', 'Meta', 'TikTok'], array_column($a['channels'], 'name'));
        [$google, $bing, $meta, $tiktok] = $a['channels'];
        self::assertSame('pays_back', $google['verdict']);
        self::assertSame('below_break_even', $meta['verdict']);
        foreach ($a['channels'] as $c) {
            self::assertLessThan(ChannelMix::MOVES_WITH_R, $c['demand']['moves_with_sales']);
            self::assertFalse($c['demand']['follows_sales']);
            self::assertSame('observational', $c['evidence']);
        }

        self::assertSame('move', $a['plan']['kind']);
        self::assertSame(['name' => 'Meta', 'ppc_network_id' => 5, 'kind' => 'source'], $a['plan']['from']);
        self::assertSame(['name' => 'Google Ads', 'ppc_network_id' => 3, 'kind' => 'source'], $a['plan']['to']);
        self::assertEqualsWithDelta(0.15 * $meta['weekly_spend'], $a['plan']['weekly_amount'], 0.02);
        $moved = $a['plan']['weekly_amount'];
        self::assertEqualsWithDelta($meta['weekly_spend'] - $moved, $meta['suggested_weekly_spend'], 0.02);
        self::assertEqualsWithDelta($google['weekly_spend'] + $moved, $google['suggested_weekly_spend'], 0.02);
        self::assertSame($bing['weekly_spend'], $bing['suggested_weekly_spend']);
        self::assertSame($tiktok['weekly_spend'], $tiktok['suggested_weekly_spend']);

        // Credited is the clicks' own sales; the model's figure is what the spend added.
        self::assertEqualsWithDelta(array_sum($made['sources'][0]['revenue']), $google['tracked_sales'], 0.01);
        self::assertGreaterThan($google['tracked_sales'], $google['contribution']['mid']);
        self::assertNull($google['cost_per_extra_sale']);
        self::assertEqualsWithDelta($a['sales']['total'], $a['sales']['from_media'] + $a['sales']['base'], 0.05);
        self::assertCount(104, $a['weekly']);
        self::assertSame(8, $a['fit']['holdout_weeks']);
        self::assertStringContainsString('not from a test that held spend back', implode(' ', $a['notes']));
    }

    /**
     * Google's spend makes most of the weeks' swings in sales (r about 0.9
     * once trend and season are out): the weeks would read the same if its
     * budget followed demand, so its return is not read as an effect, no
     * budget goes to it, and the warning says so at the default 104 weeks,
     * where a yearly season is fitted. Meta below break-even is still cut.
     */
    public function testASourceWhoseSpendMovesWithSalesIsNotGivenBudget(): void
    {
        $made = SyntheticWeeks::make(SyntheticWeeks::threeSources(), 104);
        $a = self::answer($made, ['margin' => 0.5]);

        self::assertSame('modelled', $a['state']);
        self::assertTrue($a['fit']['seasonal']);
        [$google, $meta, $newsletter] = $a['channels'];
        self::assertGreaterThanOrEqual(ChannelMix::MOVES_WITH_R, $google['demand']['moves_with_sales']);
        self::assertSame('moves_with_sales', $google['verdict']);
        self::assertSame('correlational', $google['evidence']);
        self::assertFalse($google['may_receive_budget']);
        self::assertGreaterThan(2.0, $google['return']['low'], 'its figures are still shown');
        self::assertSame('below_break_even', $meta['verdict']);
        self::assertContains($newsletter['verdict'], ['no_effect', 'unclear']);

        self::assertSame('cut', $a['plan']['kind']);
        self::assertSame(['name' => 'Meta', 'ppc_network_id' => 5, 'kind' => 'source'], $a['plan']['from']);
        self::assertNull($a['plan']['to']);
        self::assertSame($google['weekly_spend'], $google['suggested_weekly_spend']);
        $tracks = array_values(array_filter($a['warnings'], static fn (array $w): bool => $w['code'] === 'tracks_sales'));
        self::assertCount(1, $tracks);
        self::assertStringStartsWith('Google Ads', $tracks[0]['title']);
    }

    /**
     * A source whose budget is set from demand and adds nothing to sales.
     * Following last week's demand, the next week's spend is predicted by
     * the sales before it, and every run reads follows_demand with a serious
     * warning; following this week's (as spend bought per search does), it
     * reads follows_demand or moves_with_sales. Either way it is never read
     * as paying back and never given budget. Before these checks, following
     * this week's demand it read pays_back and was grown in all 5 runs it
     * could model, and following last week's it read near_break_even in all
     * 7, for a source that adds nothing.
     */
    public function testASourceWhoseBudgetFollowsDemandIsNotReadAsPayingBack(): void
    {
        foreach (['lag', 'now'] as $follows) {
            $modelled = 0;
            for ($seed = 1000; $seed < 1008; $seed++) {
                $made = MixSimulation::demand($seed, 104, $follows);
                $a = self::answer($made, ['margin' => 0.5]);
                if ($a['state'] !== 'modelled') {
                    continue;
                }
                $modelled++;
                $search = $a['channels'][0];
                $codes = array_column($a['warnings'], 'code');
                $at = "$follows, seed $seed: " . $search['verdict'];
                self::assertTrue($a['fit']['seasonal'], $at);
                if ($follows === 'lag') {
                    self::assertSame('follows_demand', $search['verdict'], $at);
                    self::assertTrue($search['demand']['follows_sales'], $at);
                    self::assertGreaterThanOrEqual(ChannelMix::FOLLOWS_T, $search['demand']['follows_sales_t'], $at);
                    self::assertContains('follows_demand', $codes, $at);
                } else {
                    self::assertContains($search['verdict'], ['follows_demand', 'moves_with_sales'], $at);
                    self::assertNotEmpty(array_intersect(['follows_demand', 'tracks_sales'], $codes), $at);
                }
                self::assertSame('correlational', $search['evidence'], $at);
                self::assertFalse($search['may_receive_budget'], $at);
                self::assertNotSame('Search', $a['plan']['to']['name'] ?? null, $at);
                self::assertNotSame('Search', $a['plan']['from']['name'] ?? null, $at);
            }
            self::assertGreaterThanOrEqual(5, $modelled, $follows);
        }
    }

    /**
     * The checks do not fire on a budget set apart from demand: a steady
     * source that adds nothing is not read as following sales.
     */
    public function testASourceSetApartFromDemandIsNotFlagged(): void
    {
        $modelled = 0;
        for ($seed = 1000; $seed < 1008; $seed++) {
            $a = self::answer(MixSimulation::demand($seed, 104, 'none'), ['margin' => 0.5]);
            if ($a['state'] !== 'modelled') {
                continue;
            }
            $modelled++;
            self::assertFalse($a['channels'][0]['demand']['follows_sales'], "seed $seed");
            self::assertNotContains('follows_demand', array_column($a['warnings'], 'code'), "seed $seed");
            self::assertNotSame('pays_back', $a['channels'][0]['verdict'], "seed $seed");
        }
        self::assertGreaterThanOrEqual(5, $modelled);
    }

    public function testWithoutAMarginTheVerdictIsOnlyWhetherThereIsAnEffect(): void
    {
        $a = self::answer(SyntheticWeeks::make(SyntheticWeeks::threeSources(), 104));
        self::assertNull($a['break_even']);
        foreach ($a['channels'] as $c) {
            self::assertContains($c['verdict'], ['no_effect', 'unclear', 'clear', 'moves_with_sales', 'follows_demand']);
        }
        self::assertContains($a['plan']['kind'], ['move', 'none']);
    }

    public function testConversionsCostPerSaleAndTheMarginIsNotUsed(): void
    {
        $made = SyntheticWeeks::make(SyntheticWeeks::threeSources(), 60);
        $a = self::answer($made, ['sales' => 'conversions', 'margin' => 0.4]);
        self::assertSame('conversions', $a['sales']['measure']);
        self::assertNull($a['break_even']);
        self::assertSame(0.4, $a['margin']);
        self::assertStringContainsString('The margin is not used', implode(' ', $a['notes']));
        $google = $a['channels'][0];
        self::assertNotNull($google['cost_per_extra_sale']);
        $cost = $google['cost_per_extra_sale']['mid'];
        self::assertEqualsWithDelta(1 / $google['return']['mid'], $cost, 0.01 * $cost);
    }

    public function testNoRevenueCountsConversionsAndSaysSo(): void
    {
        $made = SyntheticWeeks::make(SyntheticWeeks::threeSources(), 40);
        foreach ($made['weeks'] as $i => $w) {
            $made['weeks'][$i]['revenue'] = 0.0;
        }
        foreach ($made['sources'] as $i => $source) {
            $made['sources'][$i]['revenue'] = array_fill(0, count($source['revenue']), 0.0);
        }
        $a = self::answer($made);
        self::assertSame('conversions', $a['sales']['measure']);
        self::assertStringContainsString('No revenue was tracked', implode(' ', $a['notes']));
    }

    /** @dataProvider nonPositiveRevenue */
    public function testObservedRevenueWithNoPositiveNetTotalLeavesTheRevenueModelUnfitted(float $secondWeek): void
    {
        $made = SyntheticWeeks::make(SyntheticWeeks::threeSources(), 40);
        foreach ($made['weeks'] as $i => $week) {
            $made['weeks'][$i]['revenue'] = match ($i) {
                0 => -100.0,
                1 => $secondWeek,
                default => 0.0,
            };
        }

        foreach ([[], ['sales' => 'revenue']] as $asked) {
            $answer = self::answer($made, $asked);
            self::assertSame('revenue', $answer['sales']['measure']);
            self::assertSame($secondWeek - 100.0, $answer['sales']['total']);
            self::assertSame('unfitted', $answer['state']);
            self::assertStringContainsString('Net tracked revenue is zero or negative', $answer['reason']);
            self::assertNull($answer['fit']);
            self::assertNull($answer['plan']);
            self::assertStringNotContainsString('No revenue was tracked', implode(' ', $answer['notes']));
        }
        self::assertSame('conversions', self::answer($made, ['sales' => 'conversions'])['sales']['measure']);
    }

    /** @return array<string, array{float}> */
    public static function nonPositiveRevenue(): array
    {
        return [
            'refunds exceed sales' => [60.0],
            'refunds offset sales' => [100.0],
        ];
    }

    public function testTheWeeksStartAtTheFirstWithClicks(): void
    {
        $made = SyntheticWeeks::make(SyntheticWeeks::threeSources(), 40);
        $empty = static fn (string $start): array => [
            'week' => (new \DateTimeImmutable($start))->format('o-\WW'),
            'start' => $start,
            'revenue' => 0.0,
            'conversions' => 0.0,
        ];
        array_unshift($made['weeks'], $empty('2024-11-18'), $empty('2024-11-25'));
        foreach ($made['sources'] as $j => $s) {
            foreach (['spend', 'revenue', 'conversions'] as $f) {
                array_unshift($made['sources'][$j][$f], 0.0, 0.0);
            }
        }
        $a = self::answer($made);
        self::assertSame(['asked' => 42, 'used' => 40, 'held_back' => 0, 'from' => '2024-12-02', 'to' => '2025-09-07'],
            $a['weeks']);
        self::assertStringContainsString('the 2 weeks before it had none', implode(' ', $a['notes']));
    }

    /**
     * The last weeks still collecting sales are not weeks spend did little
     * in: under 95% in, they are left out of the fit and the answer says so,
     * while a source's spend a week now is still read from them.
     */
    public function testWeeksWhoseSalesAreStillComingInAreHeldBack(): void
    {
        $made = SyntheticWeeks::make(SyntheticWeeks::threeSources(), 60);
        $full = self::answer($made, ['margin' => 0.5]);
        $young = $made;
        $young['weeks'][59]['arrived'] = 0.62;
        $young['weeks'][58]['arrived'] = 0.9;
        $young['weeks'][57]['arrived'] = 0.96;
        // What the young weeks would show had the model read them: their sales so far.
        $young['weeks'][59]['revenue'] *= 0.62;
        $young['weeks'][58]['revenue'] *= 0.9;
        $a = self::answer($young, ['margin' => 0.5]);

        $to = (new \DateTimeImmutable($made['weeks'][57]['start']))->modify('+6 days')->format('Y-m-d');
        self::assertSame(['asked' => 60, 'used' => 58, 'held_back' => 2, 'from' => '2024-12-02', 'to' => $to],
            $a['weeks']);
        self::assertCount(58, $a['weekly']);
        self::assertStringContainsString('The last 2 weeks, starting ' . $made['weeks'][58]['start'] . ', are left out',
            implode(' ', $a['notes']));
        self::assertStringContainsString('only about 62% to 90%', implode(' ', $a['notes']));
        self::assertSame($full['channels'][0]['weekly_spend'], $a['channels'][0]['weekly_spend'],
            'the spend a week now still reads the last weeks');
        self::assertEqualsWithDelta(
            array_sum(array_column(array_slice($made['weeks'], 0, 58), 'revenue')),
            $a['sales']['total'],
            0.05
        );
    }

    public function testMoreSourcesThanItCanTellApartAreMergedIntoOther(): void
    {
        $sources = [];
        for ($j = 0; $j < 14; $j++) {
            $sources[] = [
                'id' => 100 + $j, 'name' => 'Source ' . $j, 'spend' => 400 + 100 * $j,
                'roi' => 0.5, 'k' => 5000, 'theta' => 0.15,
            ];
        }
        $a = self::answer(SyntheticWeeks::make($sources, 104));
        self::assertSame('modelled', $a['state']);
        self::assertCount(MixModel::MAX_CHANNELS, $a['channels']);
        $other = $a['channels'][MixModel::MAX_CHANNELS - 1];
        self::assertSame(
            ['Other traffic sources', null, 'other'],
            [$other['name'], $other['ppc_network_id'], $other['kind']]
        );
        // The three smallest by spend (ids 100 to 102) are the ones merged.
        $kept = array_column(array_slice($a['channels'], 0, MixModel::MAX_CHANNELS - 1), 'ppc_network_id');
        self::assertSame([], array_intersect([100, 101, 102], $kept));
        self::assertStringContainsString('The 3 smallest of 14 traffic sources', implode(' ', $a['notes']));
        self::assertContains('many_channels', array_column($a['warnings'], 'code'));
    }

    public function testTwoSourcesWithOneNameAreToldApartByTheirIds(): void
    {
        $sources = SyntheticWeeks::threeSources();
        $sources[1]['name'] = 'Google Ads';
        $a = self::answer(SyntheticWeeks::make($sources, 60));
        self::assertSame(
            ['Google Ads (#3)', 'Google Ads (#5)', 'Newsletter sponsors'],
            array_column($a['channels'], 'name')
        );
    }

    public function testASourceWithSalesButNoSpendIsPartOfTheBase(): void
    {
        $made = SyntheticWeeks::make(SyntheticWeeks::threeSources(), 60);
        $n = count($made['weeks']);
        $made['sources'][] = ['id' => null, 'name' => 'No traffic source', 'spend' => array_fill(0, $n, 0.0),
            'revenue' => array_fill(0, $n, 25.0), 'conversions' => array_fill(0, $n, 1.0)];
        $a = self::answer($made);
        self::assertCount(3, $a['channels']);
        self::assertStringContainsString('1 traffic source had sales but no spend', implode(' ', $a['notes']));
    }

    /** @return iterable<string, array{callable(array): array, string}> */
    public static function shortAnswers(): iterable
    {
        $zero = static function (array $made, array $fields): array {
            foreach ($made['sources'] as $j => $s) {
                foreach ($fields as $f) {
                    $made['sources'][$j][$f] = array_fill(0, count($s[$f]), 0.0);
                }
            }

            return $made;
        };
        yield 'no clicks' => [static fn (array $made): array => ['weeks' => array_map(
            static fn (array $w): array => ['revenue' => 0.0, 'conversions' => 0.0] + $w,
            $made['weeks']
        ), 'sources' => $zero($made, ['spend', 'revenue', 'conversions'])['sources']], 'no_clicks'];
        yield 'no spend' => [static fn (array $made): array => $zero($made, ['spend']), 'no_spend'];
        yield 'no sales' => [static fn (array $made): array => ['weeks' => array_map(
            static fn (array $w): array => ['revenue' => 0.0, 'conversions' => 0.0] + $w,
            $made['weeks']
        )] + $zero($made, ['revenue', 'conversions']), 'no_sales'];
        yield 'too few weeks' => [static fn (array $made): array => [
            'weeks' => array_slice($made['weeks'], 0, 12),
            'sources' => array_map(static fn (array $s): array => [
                'spend' => array_slice($s['spend'], 0, 12),
                'revenue' => array_slice($s['revenue'], 0, 12),
                'conversions' => array_slice($s['conversions'], 0, 12),
            ] + $s, $made['sources']),
        ], 'too_few_weeks'];
    }

    /**
     * @dataProvider shortAnswers
     * @param callable(array): array $change
     */
    public function testWithoutEnoughToModelItSaysWhy(callable $change, string $state): void
    {
        $a = self::answer($change(SyntheticWeeks::make(SyntheticWeeks::threeSources(), 40)));
        self::assertSame($state, $a['state']);
        self::assertIsString($a['reason']);
        self::assertNotSame('', $a['reason']);
        self::assertSame([], $a['channels']);
        self::assertNull($a['plan']);
        self::assertNull($a['fit']);
    }

    public function testAFewWeeksIsASeriousWarning(): void
    {
        $a = self::answer(SyntheticWeeks::make(SyntheticWeeks::threeSources(), 22));
        self::assertSame('modelled', $a['state']);
        $serious = array_filter($a['warnings'], static fn (array $w): bool => $w['level'] === 'serious');
        self::assertContains('few_weeks', array_column($serious, 'code'));
        self::assertNull($a['fit']['holdout_error'], 'under 40 weeks nothing is held out');
        self::assertFalse($a['fit']['seasonal']);
    }

    public function testRefusesSeriesOfDifferentLengthsAndAMarginOutsideItsRange(): void
    {
        $made = SyntheticWeeks::make(SyntheticWeeks::threeSources(), 30);
        array_pop($made['sources'][0]['spend']);
        try {
            self::answer($made);
            self::fail('a short series was accepted');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('Google Ads has 29 weeks of spend, not 30', $e->getMessage());
        }
        $this->expectException(\InvalidArgumentException::class);
        self::answer(SyntheticWeeks::make(SyntheticWeeks::threeSources(), 30), ['margin' => 1.5]);
    }

    /**
     * Weeks the model can over-credit: sales that are a straight line in
     * spend below zero, weeks of refunds, and a short noisy run.
     *
     * @return iterable<string, array{array}>
     */
    public static function overCredited(): iterable
    {
        $n = 60;
        $made = ['weeks' => [], 'sources' => [
            ['id' => 1, 'name' => 'S0', 'spend' => [], 'revenue' => [], 'conversions' => []],
            ['id' => 2, 'name' => 'S1', 'spend' => [], 'revenue' => [], 'conversions' => []],
        ]];
        $random = new \Prosper202\Report\ChannelMix\MixRandom(3);
        for ($i = 0; $i < $n; $i++) {
            $a = 300 + 400 * $random->next();
            $b = 200 + 300 * $random->next();
            $sales = 3 * ($a + $b) - 1000;
            $day = (new \DateTimeImmutable('2024-12-02'))->modify("+$i weeks");
            $made['weeks'][] = ['week' => $day->format('o-\WW'), 'start' => $day->format('Y-m-d'),
                'revenue' => $sales, 'conversions' => round($sales / 50)];
            foreach ([$a, $b] as $j => $spend) {
                $made['sources'][$j]['spend'][] = $spend;
                $made['sources'][$j]['revenue'][] = 0.0;
                $made['sources'][$j]['conversions'][] = 0.0;
            }
        }
        yield 'three times spend less 1000' => [$made];
        $two = array_slice(SyntheticWeeks::threeSources(), 0, 2);
        foreach ([1, 7] as $seed) {
            $refunds = SyntheticWeeks::make($two, 40, $seed);
            foreach ($refunds['weeks'] as $i => $w) {
                if ($i % 3 === 0) {
                    $refunds['weeks'][$i]['revenue'] = -$w['revenue'];
                }
            }
            yield "refund weeks, seed $seed" => [$refunds];
        }
        yield '20 noisy weeks' => [SyntheticWeeks::make($two, 20, 3, '2024-12-02', 0.6)];
    }

    /** @dataProvider overCredited */
    public function testPaidTrafficIsNeverCreditedWithMoreSalesThanThereWere(array $made): void
    {
        $a = self::answer($made);
        if ($a['state'] === 'modelled') {
            self::assertLessThanOrEqual($a['sales']['total'], $a['sales']['from_media']);
            self::assertGreaterThanOrEqual(0.0, $a['sales']['base']);
            self::assertLessThanOrEqual(1.0, $a['sales']['media_share']);

            return;
        }
        self::assertSame('unfitted', $a['state']);
        self::assertStringContainsString('more sales than there were', (string) $a['reason']);
        self::assertSame([], $a['channels']);
        self::assertNull($a['plan']);
        self::assertNull($a['sales']['media_share']);
    }

    public function testFewerConversionsThanWeeksAreTooFewToModel(): void
    {
        $made = SyntheticWeeks::make(array_slice(SyntheticWeeks::threeSources(), 0, 2), 60);
        foreach ($made['weeks'] as $i => $w) {
            $sale = $i % 17 === 0;
            $made['weeks'][$i]['revenue'] = $sale ? 500.0 : 0.0;
            $made['weeks'][$i]['conversions'] = $sale ? 1.0 : 0.0;
        }
        $a = self::answer($made);
        self::assertSame('too_few_sales', $a['state']);
        self::assertStringContainsString('4 conversions in 60 weeks', (string) $a['reason']);
        self::assertNull($a['plan']);
    }

    /** @return iterable<string, array{?float, int}> */
    public static function stopped(): iterable
    {
        foreach (['margin 40%' => 0.4, 'margin 50%' => 0.5, 'no margin' => null] as $label => $margin) {
            yield "$label, stopped 12 weeks ago" => [$margin, 12];
            yield "$label, stopped last week" => [$margin, 1];
        }
    }

    /**
     * A source that has stopped spending is neither cut nor moved: its week
     * now is the last weeks', not the window's average.
     *
     * @dataProvider stopped
     */
    public function testASourceThatStoppedSpendingIsNotCutOrMoved(?float $margin, int $weeks): void
    {
        $made = SyntheticWeeks::make(SyntheticWeeks::threeSources(), 104);
        for ($i = 104 - $weeks; $i < 104; $i++) {
            $made['sources'][1]['spend'][$i] = 0.0;
        }
        $a = self::answer($made, ['margin' => $margin]);
        $meta = self::named($a, 'Meta');
        self::assertSame(0.0, $meta['weekly_spend'], 'Meta spends nothing a week now');
        self::assertSame(0.0, $meta['suggested_weekly_spend']);
        self::assertGreaterThan(0.0, $meta['average_weekly_spend']);
        self::assertNotSame('Meta', $a['plan']['from']['name'] ?? null);
        self::assertNotSame('Meta', $a['plan']['to']['name'] ?? null);
        self::assertNotSame('Meta', $a['plan']['ranking']['from']['name'] ?? null);
        self::assertFalse($meta['may_receive_budget']);
    }

    /** One week's spike, long ago or last week, is not a source's week now. */
    public function testOneLargeWeekIsNotTheWeekNow(): void
    {
        foreach ([30, 103] as $at) {
            $made = SyntheticWeeks::make(SyntheticWeeks::threeSources(), 104);
            $made['sources'][1]['spend'][$at] = 100000.0;
            $a = self::answer($made, ['margin' => 0.4]);
            $meta = self::named($a, 'Meta');
            $last = array_slice($made['sources'][1]['spend'], -4);
            $usual = max(array_diff($last, [100000.0]) ?: [0.0]);
            self::assertLessThanOrEqual($usual + 0.01, $meta['weekly_spend'], "spike at week $at");
            if ($a['plan']['weekly_amount'] !== null) {
                self::assertLessThan(1000, $a['plan']['weekly_amount'], "spike at week $at");
            }
        }
    }

    /**
     * A source that barely spent can look like the best next dollar by
     * chance; no money is moved to a source that spent in fewer than 8 weeks,
     * and a move is bounded by what the receiving source spends.
     */
    public function testASourceThatBarelySpentIsNotWhereMoneyGoes(): void
    {
        $made = SyntheticWeeks::make(SyntheticWeeks::threeSources(), 104);
        $made['sources'][] = ['id' => 9, 'name' => 'Tiny test', 'spend' => array_fill(0, 104, 0.0),
            'revenue' => array_fill(0, 104, 0.0), 'conversions' => array_fill(0, 104, 0.0)];
        // $1 in 7 weeks, the last 4 among them: it spends a week now, and its return reads as clear.
        foreach ([20, 50, 80, 100, 101, 102, 103] as $week) {
            $made['sources'][3]['spend'][$week] = 1.0;
        }
        foreach ([null, 0.4] as $margin) {
            $a = ChannelMix::answer($made['weeks'], $made['sources'], ['sales' => null, 'margin' => $margin], 120);
            self::assertNotSame('Tiny test', $a['plan']['to']['name'] ?? null);
            self::assertNotSame('Tiny test', $a['plan']['ranking']['to']['name'] ?? null);
            self::assertFalse(self::named($a, 'Tiny test')['may_receive_budget']);
            if ($a['plan']['kind'] === 'move') {
                $to = self::named($a, $a['plan']['to']['name']);
                $from = self::named($a, $a['plan']['from']['name']);
                self::assertLessThanOrEqual(
                    0.15 * min($to['weekly_spend'], $from['weekly_spend']) + 0.01,
                    $a['plan']['weekly_amount']
                );
            }
        }
    }

    /**
     * Spend in enough weeks is not enough: a source with under 2% of all
     * spend is not measured, whatever its return reads as.
     */
    public function testASourceWithLittleOfTheSpendIsNotMeasured(): void
    {
        $made = SyntheticWeeks::make(SyntheticWeeks::threeSources(), 104);
        $made['sources'][] = ['id' => 9, 'name' => 'Tiny test', 'spend' => array_fill(0, 104, 0.0),
            'revenue' => array_fill(0, 104, 0.0), 'conversions' => array_fill(0, 104, 0.0)];
        // $1 in 10 weeks, the last 4 among them: enough weeks, almost none of the spend.
        foreach ([100, 101, 102, 103, 8, 17, 26, 35, 44, 53] as $week) {
            $made['sources'][3]['spend'][$week] = 1.0;
        }
        foreach ([null, 0.4] as $margin) {
            $a = ChannelMix::answer($made['weeks'], $made['sources'], ['sales' => null, 'margin' => $margin], 120);
            $tiny = self::named($a, 'Tiny test');
            self::assertNotSame('Tiny test', $a['plan']['to']['name'] ?? null);
            self::assertNotSame('Tiny test', $a['plan']['ranking']['to']['name'] ?? null);
            self::assertFalse($tiny['may_receive_budget']);
            self::assertSame('unclear', $tiny['verdict'], 'a return read from almost no spend is not a verdict');
            self::assertContains('Tiny test spent too little to measure', array_column($a['warnings'], 'title'));
        }
    }

    /** Over 2% of the spend in under 8 weeks is a burst, not a measure: no budget goes to it. */
    public function testASourceRunInAFewWeeksIsNotMeasured(): void
    {
        $made = SyntheticWeeks::make(SyntheticWeeks::threeSources(), 104);
        $made['sources'][] = ['id' => 9, 'name' => 'Burst', 'spend' => array_fill(0, 104, 0.0),
            'revenue' => array_fill(0, 104, 0.0), 'conversions' => array_fill(0, 104, 0.0)];
        foreach ([40 => 3000, 60 => 2500, 80 => 3500, 100 => 3000, 101 => 2000, 102 => 3500, 103 => 2500] as $w => $x) {
            $made['sources'][3]['spend'][$w] = (float) $x;
            $made['weeks'][$w]['revenue'] += 5 * $x;
            $made['weeks'][$w]['conversions'] += round(5 * $x / 50);
        }
        foreach ([null, 0.4] as $margin) {
            $a = ChannelMix::answer($made['weeks'], $made['sources'], ['sales' => null, 'margin' => $margin], 120);
            $burst = self::named($a, 'Burst');
            self::assertGreaterThan(0.02, $burst['share_of_spend'], 'the case is over the share floor');
            self::assertNotSame('Burst', $a['plan']['to']['name'] ?? null);
            self::assertFalse($burst['may_receive_budget']);
            self::assertSame('unclear', $burst['verdict']);
        }
    }

    /** A move changes neither source by more than 15% of its week now. */
    public function testAMoveIsBoundedByTheSmallerSourcesWeek(): void
    {
        $sources = SyntheticWeeks::threeSources();
        $sources[0]['spend'] = 300;
        $sources[0]['k'] = 900;
        $sources[1]['spend'] = 4000;
        $a = self::answer(SyntheticWeeks::make($sources, 104));
        self::assertSame('move', $a['plan']['kind']);
        $to = self::named($a, $a['plan']['to']['name']);
        $from = self::named($a, $a['plan']['from']['name']);
        self::assertLessThan($from['weekly_spend'], $to['weekly_spend'], 'money goes to the smaller source here');
        self::assertEqualsWithDelta(0.15 * $to['weekly_spend'], $a['plan']['weekly_amount'], 0.02);
        $raised = $to['weekly_spend'] + $a['plan']['weekly_amount'];
        self::assertEqualsWithDelta($raised, $to['suggested_weekly_spend'], 0.02);
    }

    /** @return array<string, mixed> */
    private static function named(array $a, string $name): array
    {
        foreach ($a['channels'] as $c) {
            if ($c['name'] === $name) {
                return $c;
            }
        }
        self::fail("no channel named $name");
    }

    public function testDayOfCountsDaysFromTheEpoch(): void
    {
        self::assertSame(0, ChannelMix::dayOf('1970-01-01'));
        self::assertSame(20423, ChannelMix::dayOf('2025-12-01'));
    }
}
