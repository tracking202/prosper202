<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Prosper202\Report\Fatigue\Learning\BinomialBound;
use Prosper202\Report\Fatigue\Learning\FatigueGrader;
use Prosper202\Report\Fatigue\Learning\FatigueLearningStore;
use Prosper202\Report\Fatigue\Learning\FatigueWarnings;

/**
 * The `learning` block of GET /reports/fatigue: what the account's own
 * history and the install's pool taught the report (FatigueLearner's answer,
 * as stored), in the API's names, with each rate's 90% range (exact
 * binomial).
 */
final class FatigueLearningView
{
    /** Each rate's range: 90%, 5% missed at each end. */
    private const float RANGE_CONFIDENCE = 0.95;

    private function __construct()
    {
    }

    /**
     * @param ?array{learned_at: int, history_from: int, history_to: int, learned: array<string, mixed>} $stored
     * @return array<string, mixed>
     */
    public static function block(bool $applies, ?array $stored): array
    {
        $none = [
            'applies' => $applies,
            'status' => $applies ? 'not_learned' : 'not_applicable',
            'basis' => 'default',
            'learned_at' => null,
            'history' => null,
            'record' => null,
            'default_record' => null,
            'bar' => null,
            'prior' => null,
            'warnings' => null,
        ];
        if (!$applies || $stored === null) {
            return $none;
        }
        $l = $stored['learned'];
        $rec = $l['record'];
        $default = $l['default_record'];
        $warn = $l['warnings'];
        $cal = $warn['calibrated'];
        $pool = $warn['pool'] ?? null;

        return [
            'applies' => true,
            'status' => 'learned',
            'basis' => $l['basis'],
            'learned_at' => gmdate('Y-m-d\TH:i:s\Z', $stored['learned_at']),
            'history' => [
                'first_day' => gmdate('Y-m-d', $stored['history_from'] * 86400),
                'last_day' => gmdate('Y-m-d', $stored['history_to'] * 86400),
                'days_replayed' => (int) $l['replay']['days'],
                'ads' => (int) $l['replay']['ads'],
                'replay_cut' => (bool) $l['replay']['cut'],
                'ad_days_graded' => (int) $rec['graded_days'],
                'ad_days_unclear' => (int) $rec['unclear_days'],
            ],
            'record' => self::record($rec),
            'default_record' => self::record($default),
            'bar' => [
                'chance_falling' => (float) $l['fall']['chance'],
                'change_per_week' => (float) $l['fall']['week'],
                'is_default' => $l['fall']['step'] === FatigueGrader::DEFAULT_STEP,
                'held' => (bool) $l['fall']['held'],
                'false_alarm_target' => (float) $l['false_alarm_target'],
                'confidence' => (float) $l['confidence'],
                'false_alarm_upper' => $rec['false_alarm_upper'] === null ? null : (float) $rec['false_alarm_upper'],
            ],
            'prior' => [
                'used' => (bool) $l['prior']['used'],
                'samples' => (int) $l['prior']['samples'],
                'starts_from' => (string) $l['prior']['from'],
                'accounts_pooled' => (int) $l['prior']['accounts'],
            ],
            'warnings' => [
                'graded' => (int) $warn['graded'],
                'model_range_covered' => (int) $warn['model_covered'],
                'calibrated' => $cal !== null,
                'coverage_target' => FatigueWarnings::COVERAGE,
                'checked' => (int) $warn['checked'],
                'checked_covered' => (int) $warn['checked_covered'],
                'by' => $cal === null ? null : ($cal['axis'] === 'exposure' ? 'impressions' : 'days'),
                'range_from' => $cal !== null ? 'account' : ($warn['pooled'] !== null ? 'install' : null),
                'install' => $pool === null ? null : [
                    'accounts' => (int) $pool['accounts'],
                    'checked' => (int) $pool['checked'],
                    'checked_covered' => (int) $pool['checked_covered'],
                ],
            ],
        ];
    }

    /**
     * The block in plain words, for the Analyze page.
     *
     * @param array<string, mixed> $block self::block()'s answer
     */
    public static function sentence(array $block): string
    {
        if ($block['status'] === 'not_applicable') {
            return '';
        }
        if ($block['status'] !== 'learned') {
            return 'The model has not yet been checked against this account\'s own past days: that runs once a'
                . ' week for accounts with impressions in the last ' . FatigueLearningStore::ACTIVE_DAYS . ' days.';
        }
        $r = $block['record'];
        $bar = $block['bar'];
        $warn = $block['warnings'];
        $count = static fn (int $k, int $n): string => number_format($k) . ' of ' . number_format($n);
        $out = 'Replayed on this account\'s last ' . number_format((int) $block['history']['days_replayed'])
            . ' days and graded by what each ad\'s own clicks did over the next two weeks: ' . $count((int) $r['flags_right'], (int) $r['flags'])
            . ' ads flagged as wearing were, ' . $count((int) $r['false_alarms'], (int) $r['steady_units'])
            . ' steady ads were flagged, and ' . $count((int) $r['caught'], (int) $r['wearing_units'])
            . ' ads that wore out were flagged within a week.';
        if ($bar['held']) {
            $out .= ' Its record holds false alarms to at most '
                . number_format(100 * (float) $bar['false_alarm_upper'], 0) . '% ('
                . number_format(100 * (float) $bar['confidence'], 0) . '% sure), so '
                . ($bar['is_default'] ? 'the usual bar is kept.' : 'the bar for flagging is set from it.');
        } else {
            $out .= ' That is too few to change when an ad is flagged, so the usual bar is kept.';
        }
        if ($block['prior']['used']) {
            $pooled = (int) $block['prior']['accounts_pooled'];
            $out .= ' How much this account\'s ads vary day to day and by weekday is learned from its own history'
                . ($pooled > 1 ? ', drawn toward the install\'s other ' . number_format($pooled - 1)
                    . ' accounts as far as its own history is thin' : '') . '.';
        }
        if ($warn['calibrated']) {
            $out .= ' The range beside each crossing date is where ' . number_format(100 * (float) $warn['coverage_target'], 0)
                . '% of this account\'s past forecasts came true (' . $count((int) $warn['checked_covered'], (int) $warn['checked'])
                . ' did, each against the range its earlier forecasts gave).';
        } elseif ($warn['range_from'] === 'install') {
            $install = $warn['install'];
            $out .= ' The range beside each crossing date is the model\'s own, widened to where '
                . number_format(100 * (float) $warn['coverage_target'], 0) . '% of the past forecasts of this install\'s '
                . number_format((int) $install['accounts']) . ' accounts came true ('
                . $count((int) $install['checked_covered'], (int) $install['checked'])
                . ' did, each account\'s against the range the others gave).';
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $r FatigueGrader::at()'s record
     * @return array<string, mixed>
     */
    private static function record(array $r): array
    {
        return [
            'flags' => (int) $r['flags'],
            'flags_right' => (int) $r['flags_right'],
            'hit_rate' => self::rate((int) $r['flags_right'], (int) $r['flags']),
            'steady_units' => (int) $r['steady_units'],
            'false_alarms' => (int) $r['false_alarms'],
            'false_alarm_rate' => self::rate((int) $r['false_alarms'], (int) $r['steady_units']),
            'wearing_units' => (int) $r['fell_units'],
            'caught' => (int) $r['caught'],
            'catch_rate' => self::rate((int) $r['caught'], (int) $r['fell_units']),
        ];
    }

    /** @return ?array{rate: float, low: float, high: float} */
    private static function rate(int $k, int $n): ?array
    {
        if ($n < 1) {
            return null;
        }

        return [
            'rate' => $k / $n,
            'low' => BinomialBound::lower($k, $n, self::RANGE_CONFIDENCE),
            'high' => BinomialBound::upper($k, $n, self::RANGE_CONFIDENCE),
        ];
    }
}
