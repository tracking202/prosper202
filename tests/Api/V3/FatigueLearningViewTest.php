<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\FatigueLearningView;
use PHPUnit\Framework\TestCase;

final class FatigueLearningViewTest extends TestCase
{
    /** @return array{learned_at: int, history_from: int, history_to: int, learned: array<string, mixed>} */
    private function stored(bool $held, bool $calibrated, bool $priorUsed, bool $pooledRange = false): array
    {
        $record = static fn (int $flags, int $right, int $steady, int $false, int $fell, int $caught, ?float $upper): array => [
            'flags' => $flags, 'flags_right' => $right, 'steady_units' => $steady, 'false_alarms' => $false,
            'fell_units' => $fell, 'caught' => $caught, 'false_alarm_upper' => $upper,
        ];

        return [
            'learned_at' => 1_796_000_000,
            'history_from' => 20_600,
            'history_to' => 20_780,
            'learned' => [
                'version' => 4,
                'basis' => $held || $priorUsed ? 'account' : 'default',
                'fall' => ['chance' => $held ? 0.9 : 0.93, 'week' => -0.07, 'held' => $held, 'step' => $held ? 2 : 3,
                    'default_step' => 3],
                'prior' => ['used' => $priorUsed, 'from' => 'default', 'samples' => 40, 'accounts' => 6, 'credibility' => 0.4,
                    'estimate' => null, 'record' => null, 'gate' => null],
                'false_alarm_target' => 0.05,
                'confidence' => 0.9,
                'record' => $record(40, 36, 52, 0, 30, 21, $held ? 0.043 : 0.39) + ['graded_days' => 1500, 'unclear_days' => 700],
                'default_record' => $record(35, 32, 52, 1, 30, 19, null),
                'warnings' => [
                    'graded' => 24,
                    'model_covered' => 7,
                    'checked' => 15,
                    'checked_covered' => $calibrated ? 12 : 15,
                    'calibrated' => $calibrated ? ['axis' => 'exposure', 'bias' => 0.1, 'lo' => -INF, 'hi' => 0.5,
                        'coverage' => 0.8, 'fitted_on' => 24] : null,
                    'pooled' => $pooledRange ? ['q' => 0.4, 'open' => false, 'coverage' => 0.8] : null,
                    'pool' => $calibrated || $priorUsed ? null
                        : ['q' => 0.4, 'open' => false, 'checked' => 140, 'checked_covered' => $pooledRange ? 113 : 140, 'accounts' => 6,
                            'holds' => $pooledRange],
                ],
                'replay' => ['from' => 20_600, 'to' => 20_780, 'ad_reads' => 900, 'cut' => false, 'days' => 180, 'ads' => 14],
            ],
        ];
    }

    public function testAnAccountNeverLearnedSaysSoAndAClickDimensionSaysNothing(): void
    {
        $none = FatigueLearningView::block(true, null);
        self::assertSame(['applies' => true, 'status' => 'not_learned', 'basis' => 'default'],
            array_slice($none, 0, 3));
        self::assertStringContainsString('has not yet been checked', FatigueLearningView::sentence($none));

        $other = FatigueLearningView::block(false, $this->stored(true, true, true));
        self::assertSame('not_applicable', $other['status'], 'a stored learning is the ledger\'s, not a click dimension\'s');
        self::assertNull($other['record']);
        self::assertSame('', FatigueLearningView::sentence($other));
    }

    public function testTheBlockCarriesTheRecordWithItsRangesAndTheWarningsAxis(): void
    {
        $b = FatigueLearningView::block(true, $this->stored(true, true, false));
        self::assertSame('learned', $b['status']);
        self::assertSame('2026-11-30T00:53:20Z', $b['learned_at']);
        self::assertSame(['first_day' => '2026-05-27', 'last_day' => '2026-11-23', 'days_replayed' => 180, 'ads' => 14,
            'replay_cut' => false, 'ad_days_graded' => 1500, 'ad_days_unclear' => 700], $b['history']);
        self::assertSame(36 / 40, $b['record']['hit_rate']['rate']);
        self::assertLessThan(0.9, $b['record']['hit_rate']['low']);
        self::assertGreaterThan(0.9, $b['record']['hit_rate']['high']);
        self::assertSame(0.0, $b['record']['false_alarm_rate']['low']);
        self::assertSame(30, $b['record']['wearing_units']);
        self::assertSame(19, $b['default_record']['caught']);
        self::assertFalse($b['bar']['is_default']);
        self::assertSame(0.043, $b['bar']['false_alarm_upper']);
        self::assertSame(['graded' => 24, 'model_range_covered' => 7, 'calibrated' => true, 'coverage_target' => 0.8,
            'checked' => 15, 'checked_covered' => 12, 'by' => 'impressions', 'range_from' => 'account', 'install' => null],
            $b['warnings']);
        self::assertSame(['used' => false, 'samples' => 40, 'starts_from' => 'default', 'accounts_pooled' => 6], $b['prior']);
        self::assertNotFalse(json_encode($b), 'the block is JSON: no infinity of the stored range reaches it');
    }

    public function testTheSentenceSaysOnlyWhatTheRecordSupports(): void
    {
        $held = FatigueLearningView::sentence(FatigueLearningView::block(true, $this->stored(true, true, true)));
        self::assertStringContainsString('36 of 40 ads flagged as wearing were, 0 of 52 steady ads were flagged, and'
            . ' 21 of 30 ads that wore out were flagged within a week.', $held);
        self::assertStringContainsString('at most 4% (90% sure), so the bar for flagging is set from it.', $held);
        self::assertStringContainsString('learned from its own history, drawn toward the install\'s other 5 accounts', $held);
        self::assertStringContainsString('80% of this account\'s past forecasts came true (12 of 15 did, each against', $held);

        $thin = FatigueLearningView::sentence(FatigueLearningView::block(true, $this->stored(false, false, false)));
        self::assertStringContainsString('too few to change when an ad is flagged, so the usual bar is kept', $thin);
        self::assertStringNotContainsString('learned from its own history', $thin);
        self::assertStringNotContainsString('forecasts came true', $thin, '15 of 15 inside is no 80% range: none shown');
        self::assertNull(FatigueLearningView::block(true, $this->stored(false, false, false))['warnings']['range_from']);

        $pooled = FatigueLearningView::block(true, $this->stored(false, false, false, true));
        self::assertSame('install', $pooled['warnings']['range_from']);
        self::assertSame(['accounts' => 6, 'checked' => 140, 'checked_covered' => 113], $pooled['warnings']['install']);
        self::assertStringContainsString('the model\'s own, widened to where 80% of the past forecasts of this install\'s 6'
            . ' accounts came true (113 of 140 did, each account\'s against the range the others gave).',
            FatigueLearningView::sentence($pooled));
    }
}
