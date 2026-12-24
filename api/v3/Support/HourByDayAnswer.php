<?php

declare(strict_types=1);

namespace Api\V3\Support;

use Api\V3\Exception\ValidationException;
use Prosper202\Report\Daypart\HourByDayCoverage;
use Prosper202\Report\Daypart\HourByDayMetric;
use Prosper202\Report\Daypart\HourByDayModel;
use Prosper202\Report\Daypart\HourByDaySchedule;

/**
 * GET /reports/hour-by-day's own parameters and its answer, around the
 * cells ReportsController::hourByDay() reads: each cell's figures as every
 * report serves them, then the model's verdict on it.
 */
final class HourByDayAnswer
{
    public const array PARAMS = ['metric', 'target', 'max_increase', 'same_every_day'];
    /** The whole days read when no window is given: four of each weekday. */
    public const int DEFAULT_DAYS = 28;
    /** GET /reports/late-sales's defaults, for the share of an hour's sales already in. */
    public const int LATE_SALES_HORIZON = 30;
    public const int LATE_SALES_HISTORY = 90;
    public const string LATE_SALES_FALLBACK = 'days';
    private const array SHORT_DAYS = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];

    /**
     * @param array<string, mixed> $params
     * @return array{metric: ?HourByDayMetric, target: ?float, cap: float, same_every_day: bool}
     */
    public static function options(array $params): array
    {
        $metric = null;
        if (array_key_exists('metric', $params) && $params['metric'] !== '' && $params['metric'] !== null) {
            $metric = is_string($params['metric']) ? HourByDayMetric::tryFrom($params['metric']) : null;
            if ($metric === null) {
                throw new ValidationException('Invalid metric', ['metric' => 'One of ' . implode(', ', HourByDayMetric::names())]);
            }
        }
        $target = null;
        if (array_key_exists('target', $params) && $params['target'] !== '' && $params['target'] !== null) {
            $value = $params['target'];
            $text = is_string($value) ? trim($value) : (is_int($value) || is_float($value) ? (string) $value : '');
            if (preg_match('/^[0-9]{1,12}(\.[0-9]{1,6})?$/D', $text) !== 1 || (float) $text <= 0.0) {
                throw new ValidationException('Invalid target', ['target' => 'A number above 0, like 25 or 1.5, in the metric\'s unit']);
            }
            if ($metric === null) {
                // A bare 25 is a cost per conversion, a 25% conversion rate
                // or a 25x ROAS: the metric says which.
                throw new ValidationException('target needs a metric', ['target' => 'Name the metric it is in too (metric '
                    . implode(', ', HourByDayMetric::names()) . '): cpa is money per conversion, conv_rate a percent, roas a multiple, epc money per click']);
            }
            $target = (float) $text;
        }
        $cap = QueryInt::param($params, 'max_increase', (int) (HourByDayModel::DEFAULT_CAP * 100), 0, 900, 'the largest bid increase, in percent') / 100;

        return [
            'metric' => $metric,
            'target' => $target,
            'cap' => $cap,
            'same_every_day' => RequestFlag::param($params, 'same_every_day', false),
        ];
    }

    /**
     * The last DEFAULT_DAYS whole days before today in $timezone, as
     * inclusive bounds: today's part-day left out, so each weekday counts
     * four times. Counted on the calendar and each midnight taken in the
     * zone, so a daylight-saving change moves no bound by an hour.
     *
     * @return array{0: int, 1: int}
     */
    public static function defaultWindow(string $timezone, int $now): array
    {
        $zone = new \DateTimeZone($timezone);
        $today = (new \DateTimeImmutable('@' . $now))->setTimezone($zone)->format('Y-m-d');
        $first = (new \DateTimeImmutable($today, new \DateTimeZone('UTC')))
            ->modify('-' . self::DEFAULT_DAYS . ' days')
            ->format('Y-m-d');
        $from = \DateTimeImmutable::createFromFormat('!Y-m-d', $first, $zone);
        $to = \DateTimeImmutable::createFromFormat('!Y-m-d', $today, $zone);
        if ($from === false || $to === false) {
            throw new \RuntimeException("Hour by day could not read the days before $today in $timezone");
        }

        return [$from->getTimestamp(), $to->getTimestamp() - 1];
    }

    /**
     * @param array<int, array<int, array<string, int|float>>> $cells the
     *   report's metric columns by day (0 Monday, or 0 alone for every day)
     *   and hour
     * @param array{metric: ?HourByDayMetric, target: ?float, cap: float, same_every_day: bool} $options
     * @param array{start: array<string, ?int>, began: array<string, bool>, end: array<string, int>, stopped: array<string, bool>, timezone: string, gaps?: array<string, list<array{int, int}>>} $reach
     *   for each exposure field (total_cost, total_click_throughs,
     *   total_clicks): where the window's reach of the week starts (null
     *   where no click has it) and ends, and whether those are the first and
     *   last clicks with it (the campaign began, or stopped, inside the
     *   window) rather than the window's own bounds
     * @param ?array<int, array<int, float>> $arrived each cell's share of its
     *   sales already in (1 where left out)
     * @return array<string, mixed>
     */
    public static function answer(array $cells, array $options, array $reach, ?array $arrived = null): array
    {
        $metric = $options['metric'];
        $metricSet = $metric !== null;
        if ($metric === null) {
            $cost = 0.0;
            foreach ($cells as $row) {
                foreach ($row as $cell) {
                    $cost += (float) $cell['total_cost'];
                }
            }
            $metric = $cost > 0 ? HourByDayMetric::Cpa : HourByDayMetric::ConvRate;
        }
        $field = $metric->exposureField();
        $others = [];
        $rows = [];
        foreach ($cells as $d => $row) {
            foreach ($row as $h => $cell) {
                foreach ($cell['other_currencies'] ?? [] as $other) {
                    if ((float) $other['amount'] !== 0.0) {
                        $others[$other['currency'] ?? 'no recorded currency'] = true;
                    }
                }
                $rows[$d][$h] = [
                    'x' => (float) $cell[$field], 'c' => (float) $cell['total_leads'], 'v' => (float) $cell['total_income'],
                    'arrived' => $arrived[$d][$h] ?? 1.0,
                ];
            }
        }
        // Part of the revenue is no amount in the account's currency, so an
        // hour that earned it would read as one that earned nothing.
        $fit = $metric->onValue() && $others !== []
            ? ['fitted' => false, 'reason' => 'Part of this window\'s revenue is in another currency (' . implode(', ', array_keys($others))
                . '), which nothing converts, so ' . $metric->value . ' cannot be judged; metric '
                . ($metric->onCost() ? 'cpa' : 'conv_rate') . ' judges the hours on conversions']
            : HourByDayModel::fit(array_values(array_map('array_values', $rows)), $metric, $options['target'], $options['cap']);
        $fitted = $fit['fitted'] === true;
        $every = count($cells) === 1;

        $data = [];
        foreach ($cells as $d => $row) {
            foreach ($row as $h => $cell) {
                $data[] = [
                    'day_of_week' => $every ? null : $d,
                    'day_name' => $every ? 'Every day' : self::SHORT_DAYS[$d],
                    'hour_of_day' => $h,
                ] + $cell + ['share_arrived' => round($arrived[$d][$h] ?? 1.0, 4)]
                    + ($fitted ? self::verdict($fit['grid'][$d][$h], (float) $cell['total_clicks']) : self::noVerdict());
            }
        }

        // A schedule is the whole week; one written from part of it would
        // switch off every hour the window never reached.
        $notScheduled = null;
        if ($fitted) {
            $start = $reach['start'][$field] ?? null;
            if ($start === null) {
                throw new \UnexpectedValueException("Hour-by-day: the window has $field but no first click with it");
            }
            $missing = HourByDayCoverage::missing($start, $reach['end'][$field], $reach['timezone'], $every);
            if ($missing !== []) {
                $exposure = str_replace('_', ' ', $metric->exposureName());
                $local = static fn (int $t): string => (new \DateTimeImmutable('@' . $t))->setTimezone(new \DateTimeZone($reach['timezone']))->format('D j M Y g:i A');
                $unreached = sprintf('%d of its %d hours (%s)', count($missing), $every ? 24 : 168, HourByDayCoverage::describe($missing, $every));
                $causes = [];
                if ($reach['began'][$field] ?? false) {
                    $causes[] = sprintf('the first %s in this window, %s, had none in the 7 days before it', $exposure, $local($start));
                }
                if ($reach['stopped'][$field] ?? false) {
                    $causes[] = sprintf('the campaign stopped inside the window: its last %s, %s, had none after it', $exposure, $local($reach['end'][$field]));
                }
                $notScheduled = $causes !== []
                    ? sprintf(
                        'No schedule to paste: a schedule covers every hour of the week, and %s, so the window does not reach %s while it ran, and the schedule would switch them off; a schedule needs a week in which it ran throughout',
                        implode(', and ', $causes),
                        $unreached
                    )
                    : sprintf(
                        'No schedule to paste: a schedule covers every hour of the week, and this window does not reach %s, so the schedule would switch them off; pick a longer window (a week reaches every hour, two weeks across a spring-forward change)',
                        $unreached
                    );
            }
            if ($notScheduled === null && ($reach['gaps'][$field] ?? []) !== []) {
                $gaps = $reach['gaps'][$field];
                sort($gaps);
                $notScheduled = 'No schedule to paste: some hours had activity in the preceding week but none in this window ('
                    . HourByDayCoverage::describe($gaps, $every) . '). Use a window in which the campaign ran throughout.';
            }
        }

        $schedule = null;
        $paste = null;
        if ($fitted && $notScheduled === null) {
            $schedule = [];
            foreach ($fit['schedule'] as $d => $blocks) {
                $schedule[] = [
                    'day_of_week' => $every ? null : $d,
                    'day_name' => HourByDaySchedule::dayName(count($fit['schedule']), $d),
                    'blocks' => array_map(static fn (array $b): array => [
                        'from_hour' => $b['from'],
                        'to_hour' => $b['to'],
                        'off' => $b['off'],
                        'not_judged' => $b['idle'],
                        'bid_adjust' => self::bid($b['adj']),
                    ], $blocks),
                ];
            }
            $paste = [
                'google_ads' => HourByDaySchedule::googleAds($fit['schedule']),
                'microsoft_ads' => HourByDaySchedule::microsoftAds($fit['schedule']),
                'meta_tiktok' => HourByDaySchedule::onHours($fit['schedule']),
            ];
        }

        return [
            'data' => $data,
            'metric' => $metric->value,
            'metric_set' => $metricSet,
            'exposure' => $metric->exposureName(),
            'same_every_day' => $every,
            'max_increase' => (int) round($options['cap'] * 100),
            'fitted' => $fitted,
            'not_fitted_reason' => $fitted ? null : $fit['reason'],
            'not_scheduled_reason' => $notScheduled,
            'target' => $fitted ? self::figure($fit['target']) : $options['target'],
            'target_set' => $options['target'] !== null,
            'average' => $fitted ? self::figure($fit['average']) : null,
            'summary' => $fitted ? [
                'losing_hours' => $fit['losing_cells'],
                'losing_exposure' => self::figure($fit['losing_exposure']),
                'lost' => $fit['losing_lost'] === null ? null : self::figure($fit['losing_lost']),
                'winning_hours' => $fit['winning_cells'],
                'thin_hours' => $fit['thin_cells'],
                'hours_off' => $fit['hours_off'],
                'hours_not_judged' => $fit['hours_not_judged'],
                'exposure_off' => self::figure($fit['exposure_off']),
            ] : null,
            'prior_strength' => $fitted
                ? array_map(
                    static fn (?float $a): ?float => $a === null ? null : self::figure($a),
                    $fit['prior_strength']
                )
                : null,
            'schedule' => $schedule,
            'paste' => $paste,
        ];
    }

    /**
     * An hour with no exposure is not judged: no_traffic when it had no
     * clicks either, not_judged when it had clicks but no cost (or no click
     * throughs), and no odds either way.
     *
     * @param array<string, mixed> $g
     * @return array<string, mixed>
     */
    private static function verdict(array $g, float $clicks): array
    {
        $verdict = match (true) {
            $g['idle'] => $clicks > 0 ? 'not_judged' : 'no_traffic',
            $g['p_lose'] >= 0.8 => 'losing',
            $g['p_lose'] <= 0.2 => 'winning',
            default => 'unsure',
        };

        return [
            'raw' => $g['raw'] === null ? null : self::figure($g['raw']),
            'estimate' => self::figure($g['est']),
            'estimate_low' => self::figure($g['est_lo']),
            'estimate_high' => self::figure($g['est_hi']),
            'chance_worse' => $g['idle'] ? null : self::chance($g['p_lose']),
            'chance_better' => $g['idle'] ? null : self::chance($g['p_win']),
            'verdict' => $verdict,
            'lost' => $g['lost'] === null ? null : self::figure($g['lost']),
            'bid_adjust' => $g['off'] ? null : self::bid($g['adj']),
            'off' => $g['off'],
        ];
    }

    /** A bid adjustment in whole percent; null where the hour has none. */
    private static function bid(?float $adj): ?int
    {
        return $adj === null ? null : (int) HourByDayModel::jsRound($adj * 100);
    }

    /** @return array<string, null> */
    private static function noVerdict(): array
    {
        return array_fill_keys(['raw', 'estimate', 'estimate_low', 'estimate_high', 'chance_worse', 'chance_better', 'verdict', 'lost', 'bid_adjust', 'off'], null);
    }

    /** A chance in percent, 1 to 99: the model is never certain. */
    private static function chance(float $p): int
    {
        return max(1, min(99, (int) round($p * 100)));
    }

    private static function figure(float $x): float
    {
        return round($x, 4);
    }
}
