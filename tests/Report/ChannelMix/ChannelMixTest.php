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
        $made = SyntheticWeeks::make(SyntheticWeeks::threeSources(), 104);
        $a = self::answer($made, ['margin' => 0.5]);

        self::assertSame('modelled', $a['state']);
        self::assertSame('revenue', $a['sales']['measure']);
        self::assertSame(2.0, $a['break_even']);
        self::assertSame(['Google Ads', 'Meta', 'Newsletter sponsors'], array_column($a['channels'], 'name'));
        [$google, $meta, $newsletter] = $a['channels'];
        self::assertSame('pays_back', $google['verdict']);
        self::assertSame('below_break_even', $meta['verdict']);
        self::assertContains($newsletter['verdict'], ['no_effect', 'unclear']);

        self::assertSame('move', $a['plan']['kind']);
        self::assertSame(['name' => 'Meta', 'ppc_network_id' => 5, 'kind' => 'source'], $a['plan']['from']);
        self::assertSame(['name' => 'Google Ads', 'ppc_network_id' => 3, 'kind' => 'source'], $a['plan']['to']);
        self::assertEqualsWithDelta(0.15 * $meta['weekly_spend'], $a['plan']['weekly_amount'], 0.02);
        $moved = $a['plan']['weekly_amount'];
        self::assertEqualsWithDelta($meta['weekly_spend'] - $moved, $meta['suggested_weekly_spend'], 0.02);
        self::assertEqualsWithDelta($google['weekly_spend'] + $moved, $google['suggested_weekly_spend'], 0.02);
        self::assertSame($newsletter['weekly_spend'], $newsletter['suggested_weekly_spend']);

        // Credited is the clicks' own sales; the model's figure is what the spend added.
        self::assertEqualsWithDelta(array_sum($made['sources'][0]['revenue']), $google['tracked_sales'], 0.01);
        self::assertGreaterThan($google['tracked_sales'], $google['contribution']['mid']);
        self::assertNull($google['cost_per_extra_sale']);
        self::assertEqualsWithDelta($a['sales']['total'], $a['sales']['from_media'] + $a['sales']['base'], 0.05);
        self::assertCount(104, $a['weekly']);
        self::assertSame(8, $a['fit']['holdout_weeks']);
    }

    public function testWithoutAMarginTheVerdictIsOnlyWhetherThereIsAnEffect(): void
    {
        $a = self::answer(SyntheticWeeks::make(SyntheticWeeks::threeSources(), 104));
        self::assertNull($a['break_even']);
        foreach ($a['channels'] as $c) {
            self::assertContains($c['verdict'], ['no_effect', 'unclear', 'clear']);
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
        $a = self::answer($made);
        self::assertSame('conversions', $a['sales']['measure']);
        self::assertStringContainsString('No revenue was tracked', implode(' ', $a['notes']));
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
        self::assertSame(['asked' => 42, 'used' => 40, 'from' => '2024-12-02', 'to' => '2025-09-07'], $a['weeks']);
        self::assertStringContainsString('the 2 weeks before it had none', implode(' ', $a['notes']));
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
        )] + $made, 'no_sales'];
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

    public function testDayOfCountsDaysFromTheEpoch(): void
    {
        self::assertSame(0, ChannelMix::dayOf('1970-01-01'));
        self::assertSame(20423, ChannelMix::dayOf('2025-12-01'));
    }
}
