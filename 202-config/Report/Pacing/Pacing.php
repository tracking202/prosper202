<?php

declare(strict_types=1);

namespace Prosper202\Report\Pacing;

/**
 * The month-end pacing answer from an account's own days:
 * where this month's spend is heading, the chance it passes the budget, and
 * the average daily budget for the days left that lands it on budget, or on
 * the target cost per sale where that binds first.
 *
 * PaceEngine does the arithmetic. What follows from it (which daily budget
 * to recommend, what a plan should warn about, how the target reads) is
 * decided here, so the page, the API and the CLI say the same thing.
 */
final class Pacing
{
    public const array PLATFORMS = ['none', 'google', 'microsoft', 'meta'];

    /** Within this share of the budget (or $1) the month is on budget. */
    private const float ON_BUDGET = 0.015;

    private const array WEEKDAYS = ['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'];

    private function __construct()
    {
    }

    /**
     * @param list<array{date: string, cost: float, conversions: float, revenue: float, revenue_recorded?: bool}> $days the
     *        account's days with clicks, oldest first, every one before $today
     * @param string $today the account's today, Y-m-d
     * @param array{budget?: ?float, target_cpa?: ?float, daily_budget?: ?float, platform?: string} $asked
     * @return array<string, mixed>
     */
    public static function answer(array $days, string $today, array $asked): array
    {
        $platform = $asked['platform'] ?? 'none';
        if (!in_array($platform, self::PLATFORMS, true)) {
            throw new \InvalidArgumentException("No platform named $platform");
        }
        $budget = self::positive($asked['budget'] ?? null);
        $target = self::positive($asked['target_cpa'] ?? null);
        $daily = self::positive($asked['daily_budget'] ?? null);
        $todayN = PaceEngine::dayOf($today);
        $T = PaceEngine::ymd($todayN);
        $monthStart = $todayN - $T['day'] + 1;
        $rule = PaceEngine::RULES[$platform];

        $rows = [];
        $hasRev = false;
        $hasMtdRevenue = false;
        foreach ($days as $day) {
            $date = PaceEngine::dayOf($day['date']);
            $observed = $day['revenue'] != 0.0 || ($day['revenue_recorded'] ?? false);
            $rows[] = [
                'date' => $date,
                'spend' => $day['cost'],
                'conv' => $day['conversions'],
                'rev' => $observed ? $day['revenue'] : null,
            ];
            $hasRev = $hasRev || $observed;
            $hasMtdRevenue = $hasMtdRevenue || ($observed && $date >= $monthStart);
        }

        $dim = PaceEngine::daysIn($T['y'], $T['m']);
        $month = [
            'month' => sprintf('%04d-%02d', $T['y'], $T['m'] + 1),
            'start' => PaceEngine::dateOf($todayN - $T['day'] + 1),
            'end' => PaceEngine::dateOf($todayN - $T['day'] + $dim),
            'days' => $dim,
            'days_done' => $T['day'] - 1,
            'days_left' => $dim - $T['day'] + 1,
            'through' => $T['day'] > 1 ? PaceEngine::dateOf($todayN - 1) : null,
        ];
        $asked = [
            'budget' => $budget,
            'target_cpa' => $target,
            'daily_budget' => $daily,
            'platform' => ['id' => $platform, 'label' => $rule['label'], 'note' => $rule['note']],
        ];

        if ($rows === []) {
            return ['month' => $month] + $asked + [
                'tracked' => false,
                'notes' => [
                    'No clicks in the last ' . PaceEngine::HISTORY_DAYS
                        . ' days, so there is nothing to forecast from.',
                ],
            ];
        }

        $r = PaceEngine::forecast($rows, $hasRev, $todayN, [
            'budget' => $budget, 'target' => $target, 'dailyBudget' => $daily, 'platform' => $platform,
        ]);
        $plan = $r['plan'];
        $mtd = $r['mtd'];

        $notes = [];
        if ($r['gaps'] > 0) {
            $notes[] = $r['gaps'] === 1
                ? '1 day this month had no clicks, so it counts as nothing spent.'
                : "{$r['gaps']} days this month had no clicks, so they count as nothing spent.";
        }
        $spent = 0.0;
        foreach ($r['all'] as $day) {
            $spent += $day['spend'];
        }
        if ($spent <= 0) {
            $notes[] = 'No cost was recorded in the last ' . PaceEngine::HISTORY_DAYS . ' days, so the forecast is'
                . ' nothing spent. Record cost on your trackers or import your spend, and it follows that.';
        } elseif ($r['rate'] <= 0) {
            $notes[] = 'No conversions in the last 42 days, so only spend is forecast.';
        }
        if ($spent > 0 && $r['pattern']['n'] < 2) {
            $notes[] = 'Fewer than two weeks of days, so the weekday pattern is mostly flat.';
        }

        return ['month' => $month] + $asked + [
            'tracked' => true,
            'verdict' => self::verdict($r['spend']['mid'], $budget),
            'so_far' => [
                'spend' => $mtd['spend'],
                'conversions' => $mtd['conv'],
                'revenue' => $hasMtdRevenue ? $mtd['rev'] : null,
                'cpa' => $mtd['conv'] > 0 ? $mtd['spend'] / $mtd['conv'] : null,
            ],
            'forecast' => [
                'spend' => self::band($r['spend']),
                'conversions' => self::band($r['conv']),
                'cpa' => $r['cpa'],
                'revenue' => $r['revenue']['mid'] ?? null,
                'roas' => $r['revenue']['roas'] ?? null,
                'chance_over_budget' => $r['pOver'],
                'capped_share' => $r['capped'],
                'day_cap' => $r['cap'],
                'month_cap' => $r['mcap'],
            ],
            'pace' => [
                'last_7_days' => $r['pace7'],
                'level' => $r['level'],
                'trend_per_day' => $r['slope'],
                'day_to_day_spread' => $r['sigma'],
                'conversions_per_dollar' => $r['rate'],
                'cost_per_sale' => $r['rate'] > 0 ? 1 / $r['rate'] : null,
                'overdispersion' => $r['disp'],
            ],
            'share_of_daily_budget' => $plan['util'] ?? null,
            'budget_limited' => $plan['limited'] ?? null,
            'plan' => self::plan($r),
            'target' => self::target($r),
            'elasticity' => [
                'b' => $r['el']['b'],
                'low' => $r['el']['lo'],
                'high' => $r['el']['hi'],
                'from_data' => $r['el']['fromData'],
            ],
            'weekday_pattern' => array_combine(self::WEEKDAYS, $r['pattern']['f']),
            'weeks_seen' => $r['pattern']['n'],
            'path' => array_map(static fn (array $p): array => [
                'date' => PaceEngine::dateOf($p['date']), 'low' => $p['lo'], 'mid' => $p['mid'], 'high' => $p['hi'],
            ], $r['path']),
            'days' => array_values(array_map(static fn (array $d): array => [
                'date' => PaceEngine::dateOf($d['date']),
                'spend' => $d['spend'],
                'conversions' => $d['conv'],
                'revenue' => $d['gap'] && !$hasMtdRevenue ? null : $d['rev'],
            ], array_filter($r['all'], static fn (array $d): bool => $d['date'] >= $r['month']['start']))),
            'notes' => $notes,
        ];
    }

    /**
     * on_budget, over or under at the middle of the forecast; null with no budget.
     */
    public static function verdict(float $mid, ?float $budget): ?string
    {
        if ($budget === null) {
            return null;
        }
        $d = $mid - $budget;
        if (abs($d) <= max($budget * self::ON_BUDGET, 1.0)) {
            return 'on_budget';
        }

        return $d > 0 ? 'over' : 'under';
    }

    /**
     * The plan for the days left, from a monthly budget: null with none.
     * `daily_budget` is the one to set, picked here: the
     * budget's even pace, or the target's daily spend where the target binds
     * (the budget's pace misses it and a lower spend meets it).
     *
     * @param array<string, mixed> $r
     * @return ?array<string, mixed>
     */
    private static function plan(array $r): ?array
    {
        $plan = $r['plan'];
        if (!isset($plan['perDay'])) {
            return null;
        }
        $perDay = $plan['perDay'];
        $pace7 = $r['pace7'];
        $tgtUse = $r['tgt']['use'] ?? null;
        $byTarget = $perDay > 0 && $tgtUse !== null;
        $use = $perDay <= 0 ? 0.0 : ($byTarget ? $tgtUse : $perDay);
        $scale = $byTarget ? $use / $perDay : 1.0;
        $rule = PaceEngine::RULES[$r['rule']];

        $schedule = [];
        $flags = [];
        $dayCap = null;
        $monthCap = null;
        if ($perDay <= 0) {
            $flags[] = 'budget_spent';
        } else {
            $cumulative = $r['mtd']['spend'];
            foreach ($plan['days'] as $day) {
                $spend = $day['spend'] * $scale;
                $cumulative += $spend;
                $schedule[] = [
                    'date' => PaceEngine::dateOf($day['date']),
                    'weekday' => self::WEEKDAYS[$day['dow']],
                    'spend' => $spend,
                    'month_so_far' => $cumulative,
                ];
            }
            if ($rule['day'] !== null) {
                $dayCap = $rule['day'] * $use;
            }
            if ($r['rule'] === 'google' || $r['rule'] === 'microsoft') {
                $monthCap = $r['mtd']['spend'] + $use * $plan['left'];
                $flags[] = 'platform_caps_month';
            } elseif ($r['rule'] === 'meta') {
                $flags[] = 'day_can_run_over';
            }
            if (isset($plan['util']) && !$plan['limited'] && $use > $pace7 * 1.05) {
                $flags[] = 'not_budget_limited';
            }
            if ($pace7 > 0 && $use > $pace7 * 2) {
                $flags[] = 'big_jump';
            }
        }
        if ($r['capped'] > 0.2 && $r['cap'] !== null) {
            $flags[] = 'daily_budget_holds_forecast';
        }

        return [
            'remaining' => $plan['remaining'],
            'days_left' => $plan['left'],
            'even_pace' => $perDay,
            'daily_budget' => $use,
            'set_by' => $perDay <= 0 ? 'budget_spent' : ($byTarget ? 'target' : 'budget'),
            'change_vs_last_7_days' => $perDay > 0 && $pace7 > 0 ? $use / $pace7 - 1 : null,
            'day_cap' => $dayCap,
            'month_cap' => $monthCap,
            'flags' => $flags,
            'schedule' => $schedule,
        ];
    }

    /**
     * How the target cost per sale reads: null with no target. `state` is
     * no_conversions or no_recent_spend (nothing to judge it by), budget_spent
     * (no budget is left for it to limit), on_target (the budget's pace meets
     * it), not_limiting (the most the solver tries, `daily_spend`, still meets
     * it), binds (hold `daily_spend`, below the budget's pace, to meet it) or
     * out_of_reach (no spend within the budget's pace, or none tried without
     * a budget, meets it; `best_month_cpa` is the lowest the month can land,
     * at `best_daily_spend`). With a budget the state is decided by
     * `month_cpa_at_budget` first: the month's cost per sale is not monotonic
     * in the spend, so where the solver stops says nothing about the budget.
     *
     * @param array<string, mixed> $r
     * @return ?array<string, mixed>
     */
    private static function target(array $r): ?array
    {
        if ($r['target'] === null || $r['month']['left'] === 0) {
            return null;
        }
        $tgt = $r['tgt'];
        if ($tgt === []) {
            return ['state' => $r['rate'] > 0 ? 'no_recent_spend' : 'no_conversions'];
        }
        $perDay = $r['plan']['perDay'] ?? null;
        $target = (float) $r['target'];
        $state = match (true) {
            $perDay !== null && $perDay <= 0 => 'budget_spent',
            $perDay !== null && $tgt['monthCpaAtBudget'] <= $target
                => $tgt['capHit'] ? 'not_limiting' : 'on_target',
            $perDay !== null => $tgt['use'] !== null ? 'binds' : 'out_of_reach',
            $tgt['s'] === null => 'out_of_reach',
            $tgt['capHit'] => 'not_limiting',
            default => 'binds',
        };

        return [
            'state' => $state,
            'daily_spend' => $tgt['s'],
            'daily_spend_low' => $tgt['sLo'],
            'daily_spend_high' => $tgt['sHi'],
            'month_cpa_at_last_7_days' => $tgt['monthCpaAtPace'],
            'month_cpa_at_budget' => $tgt['monthCpaAtBudget'] ?? null,
            'conversions_at_budget' => $tgt['convAtBudget'] ?? null,
            'month_cpa_at_daily_spend' => $tgt['monthCpaAtS'] ?? null,
            'conversions_at_daily_spend' => $tgt['convAtS'] ?? null,
            'spend_at_daily_spend' => $tgt['spendAtS'] ?? null,
            'best_month_cpa' => $tgt['best'],
            'best_daily_spend' => $tgt['bestS'],
            'next_sale_cost' => $tgt['marginal'],
            'rough' => $tgt['extrap'],
        ];
    }

    /**
     * @param array{lo: float, mid: float, hi: float} $q
     * @return array{low: float, mid: float, high: float}
     */
    private static function band(array $q): array
    {
        return ['low' => $q['lo'], 'mid' => $q['mid'], 'high' => $q['hi']];
    }

    private static function positive(?float $value): ?float
    {
        return $value !== null && $value > 0 ? $value : null;
    }
}
