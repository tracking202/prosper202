<?php

declare(strict_types=1);

namespace Prosper202\Report\ChannelMix;

use Prosper202\Conversion\Ledger\Amount;

/**
 * The channel mix answer from an account's own weeks: what each traffic
 * source's spend adds to total sales, beside the sales its clicks are
 * credited with, what its next dollar returns, and the one budget move the
 * model can stand behind.
 *
 * MixModel does the arithmetic. What follows from it (which sources are
 * modelled, the verdicts, the move, the cautions and how they read) is
 * decided here, so the page, the API and the CLI say the same thing.
 */
final class ChannelMix
{
    public const array MEASURES = ['revenue', 'conversions'];

    /** Weeks read when the caller names none: two years. */
    public const int DEFAULT_WEEKS = 104;

    /** Below this many weeks the ranges are very wide. */
    private const int FEW_WEEKS = 26;

    /** A move by the ranking alone needs this many reruns in 10 to agree... */
    private const float MOVE_AGREEMENT = 0.8;
    /** ...and the better next dollar to return this much more. */
    private const float MOVE_GAP = 1.25;
    /** A move or a cut shifts this share of the source's weekly spend; growth raises it by as much. */
    private const float MOVE_SHARE = 0.15;
    /** A source's week now is the median of its last this many weeks. */
    public const int RECENT_WEEKS = 4;
    /**
     * A source is measured only when it spent in at least this many weeks and
     * at least MIN_SPEND_SHARE of all spend: below either, a few weeks of
     * noise can read as a return of hundreds per $1.
     */
    private const int MIN_SPEND_WEEKS = 8;
    private const float MIN_SPEND_SHARE = 0.02;
    /**
     * A source whose spend next week is predicted by this week's sales with
     * |t| at least this (MixModel::demandChecks()) has a budget that follows
     * sales: about 2% of sources set independently of sales reach it by
     * chance, measured by simulation.
     */
    public const float FOLLOWS_T = 2.5;
    /**
     * ...or at least this when its spend and sales move together (MOVES_R).
     * By simulation: a budget proportional to a demand that runs on for weeks
     * is caught 9 times in 10 at 104 weeks, and a source with independent
     * spend that drives most of the sales is caught 1 time in 15.
     */
    public const float FOLLOWS_T_MOVING = 1.5;
    public const float MOVES_R = 0.6;
    /**
     * Spend and sales this correlated once trend and season are out cannot be
     * told apart: the channel's spend alone matches half the weeks' swings in
     * sales, so a budget that follows demand would read as all of its return.
     * Such a source may lose budget (its return can only be overstated) but
     * not gain it.
     */
    public const float MOVES_WITH_R = 0.7;
    /** A week is modelled once this share of its sales are in (the account's delay from click to sale). */
    public const float MATURE_SHARE = 0.95;

    private function __construct()
    {
    }

    /**
     * @param list<array{week: string, start: string, revenue: float, conversions: float, arrived?: float}> $weeks
     *        the complete weeks asked for, oldest first: the account's total sales in each, and the share of
     *        the week's sales in by now (1 when not given)
     * @param list<array{id: ?int, name: string, spend: array<int, float>, revenue: array<int, float>,
     *     conversions: array<int, float>}> $sources
     *        each source's spend and last-click sales by week index; missing values are zero
     * @param array{sales?: ?string, margin?: ?float} $asked the measure (null: revenue when there is any)
     *        and the gross margin as a share (0.6 for 60%)
     * @param ?int $reruns the model's reruns, for tests; null sizes them from the data
     * @param bool $sparse whether missing source/week values represent zero
     * @param array{total: float, present: bool, currencyVerified?: bool}|null $trackedRevenue the scoped report window's
     *        decimal sum and whether any underlying click had nonzero revenue before netting
     * @return array<string, mixed>
     */
    public static function answer(
        array $weeks,
        array $sources,
        array $asked,
        ?int $reruns = null,
        bool $sparse = false,
        ?array $trackedRevenue = null,
    ): array {
        $count = count($weeks);
        if (!$sparse) {
            foreach ($sources as $source) {
                foreach (['spend', 'revenue', 'conversions'] as $field) {
                    if (count($source[$field]) !== $count) {
                        throw new \InvalidArgumentException("{$source['name']} has " . count($source[$field])
                            . " weeks of $field, not $count");
                    }
                }
            }
        }
        $notes = [];
        $margin = $asked['margin'] ?? null;
        if ($margin !== null && !($margin > 0 && $margin <= 1)) {
            throw new \InvalidArgumentException("A margin is a share above 0 and at most 1, not $margin");
        }

        $measure = $asked['sales'] ?? null;
        $weeklyRevenue = array_column($weeks, 'revenue');
        $hasRevenue = $trackedRevenue['present'] ?? self::hasNonzeroRevenue($weeklyRevenue, $sources);
        if ($measure === null) {
            $measure = $hasRevenue ? 'revenue' : 'conversions';
            if ($measure === 'conversions' && $count > 0) {
                $notes[] = 'No revenue was tracked in these weeks, so sales are counted as conversions.';
            }
        } elseif (!in_array($measure, self::MEASURES, true)) {
            throw new \InvalidArgumentException("No sales measure named $measure");
        }
        $unverifiedRevenue = $measure === 'revenue' && !($trackedRevenue['currencyVerified'] ?? true);
        $breakEven = null;
        if ($margin !== null) {
            if ($measure === 'revenue') {
                $breakEven = $unverifiedRevenue ? null : 1 / $margin;
            } else {
                $notes[] = 'The margin is not used: sales are counted as conversions, so there is no revenue'
                    . ' to set against spend.';
            }
        }

        // The account's weeks start at its first week with any clicks: the weeks before are not weeks of no sales.
        $first = 0;
        while ($first < $count && !self::active($weeks, $sources, $first)) {
            $first++;
        }
        if ($first > 0 && $first < $count) {
            $notes[] = 'Started at the week of ' . $weeks[$first]['start'] . ', the first with any clicks; the '
                . self::plural($first, 'week') . ' before it had none.';
        }
        $weeks = array_slice($weeks, $first);
        // The last weeks whose sales are still coming in would read as weeks spend did little in: they are
        // left out of the fit. Their spend still says what a source spends a week now (channelsOf()).
        $young = 0;
        while ($young < count($weeks) && ($weeks[count($weeks) - 1 - $young]['arrived'] ?? 1.0) < self::MATURE_SHARE) {
            $young++;
        }
        if ($young > 0 && $young < count($weeks)) {
            $arrived = array_column(array_slice($weeks, -$young), 'arrived');
            $notes[] = 'The last ' . self::plural($young, 'week') . ', starting ' . $weeks[count($weeks) - $young]['start']
                . ', ' . ($young === 1 ? 'is' : 'are') . ' left out: sales still come in for weeks after a click, and only'
                . ' about ' . (int) round(min($arrived) * 100) . '%' . ($young === 1 ? '' : ' to ' . (int) round(max($arrived) * 100) . '%')
                . ' of ' . ($young === 1 ? 'its' : 'their') . ' sales are in yet, so ' . ($young === 1 ? 'it' : 'they')
                . ' would read as weeks spend did little in.';
            $heldRevenue = array_column(array_slice($weeks, -$young), 'revenue');
            $weeks = array_slice($weeks, 0, -$young);
        } else {
            $young = 0;
            $heldRevenue = [];
        }
        $n = count($weeks);
        $sales = array_map(static fn (array $w): float => (float) $w[$measure], $weeks);
        // The held-back weeks' revenue is not part of the weeks modelled.
        $totalSales = $measure === 'revenue'
            ? (isset($trackedRevenue['total'])
                ? (Amount::toUnits($trackedRevenue['total']) - array_sum(array_map(Amount::toUnits(...), $heldRevenue))) / (10 ** Amount::SCALE)
                : array_sum(array_map(Amount::toUnits(...), array_slice($weeklyRevenue, 0, $count - $young))) / (10 ** Amount::SCALE))
            : array_sum($sales);
        $conversions = array_sum(array_column($weeks, 'conversions'));

        $answer = [
            'state' => 'modelled',
            'reason' => null,
            'sales' => [
                'measure' => $measure,
                'total' => $unverifiedRevenue ? null : self::money($totalSales),
                'from_media' => null,
                'base' => null,
                'media_share' => null,
            ],
            'weeks' => [
                'asked' => $count,
                'used' => $n,
                'held_back' => $young,
                'from' => $n > 0 ? $weeks[0]['start'] : null,
                'to' => $n > 0 ? self::lastDay($weeks[$n - 1]['start']) : null,
            ],
            'margin' => $margin,
            'break_even' => $breakEven === null ? null : self::ratio($breakEven),
            'channels' => [],
            'plan' => null,
            'fit' => null,
            'warnings' => [],
            'notes' => [],
            'weekly' => [],
        ];

        if ($unverifiedRevenue) {
            $answer['state'] = 'unfitted';
            $answer['reason'] = 'Tracked revenue could not be verified in the report currency for these clicks. '
                . 'Count sales as conversions to model this report without monetary revenue.';
            $answer['notes'] = $notes;

            return $answer;
        }

        // The channels are the sources with spend; the others' sales are part of the base.
        $spending = [];
        $unspent = 0;
        foreach ($sources as $source) {
            $spend = self::sumIn($source['spend'], $first, $first + $n);
            if ($spend > 0) {
                $spending[] = $source + ['total' => $spend];
            } elseif (self::sumIn($source[$measure], $first, $first + $n) > 0) {
                $unspent++;
            }
        }
        if ($unspent > 0) {
            $notes[] = self::plural($unspent, 'traffic source') . ' had sales but no spend in these weeks;'
                . ' those sales count toward the base.';
        }
        $short = match (true) {
            $n === 0 => ['no_clicks', 'No clicks in these weeks.'],
            $spending === [] => ['no_spend', 'No spend was tracked in these weeks, so there is nothing to split'
                . ' sales across. Add costs to your traffic sources to model them.'],
            $measure === 'revenue' && $hasRevenue && $totalSales <= 0 => ['unfitted',
                'Net tracked revenue is zero or negative in these weeks, so the revenue model cannot estimate a budget plan.'],
            $totalSales <= 0 => ['no_sales', 'No ' . ($measure === 'revenue' ? 'revenue' : 'conversions')
                . ' were tracked in these weeks.'],
            $n < MixModel::MIN_WEEKS => ['too_few_weeks', 'The model needs at least ' . MixModel::MIN_WEEKS
                . ' weeks with clicks, and ' . self::FEW_WEEKS . ' or more to say much; there are ' . $n . '.'],
            // Below one a week, most weeks hold none, and which weeks do is chance, not spend.
            $conversions < $n => ['too_few_sales', 'There were ' . self::plural((int) round($conversions), 'conversion')
                . ' in ' . $n . ' weeks: the model needs at least one a week on average to tell what spend does.'],
            default => null,
        };
        if ($short !== null) {
            [$answer['state'], $answer['reason']] = $short;
            $answer['notes'] = $notes;

            return $answer;
        }

        $channels = self::channelsOf($spending, $notes, $count, $first, $n);
        $model = MixModel::analyse(array_map(static fn (int $i): array => [
            'd' => self::dayOf($weeks[$i]['start']),
            'y' => $sales[$i],
            'x' => array_map(static fn (array $c): float => $c['spend'][$i], $channels),
        ], array_keys($weeks)), count($channels), $reruns);
        if ($model === null) {
            $answer['state'] = 'unfitted';
            $answer['reason'] = 'The model could not be fitted to these weeks.';
            $answer['notes'] = $notes;

            return $answer;
        }
        // Spend cannot have added more than all the sales there were: a fit that says so has not split them.
        if ($model['media'] > $totalSales) {
            $answer['state'] = 'unfitted';
            $answer['reason'] = 'The model credits paid traffic with more sales than there were ('
                . self::money($model['media']) . ' of ' . self::money($totalSales) . '), so it has not split them'
                . ' between spend and base demand. Weeks of refunds, few sales, spend that barely changes, or sales'
                . ' that rise and fall with spend and nothing else do this; read more weeks'
                . ($measure === 'revenue' ? ', or count sales as conversions.' : '.');
            $answer['notes'] = $notes;

            return $answer;
        }
        $notes[] = 'Sales are counted in the week of the click that led to them, and only the sales Prosper202'
            . ' tracked are counted.';

        $now = array_map(static fn (array $c): float => self::weekNow($c['recent']), $channels);
        $measured = self::measured($model, $channels);
        $follows = array_map(static fn (array $m): bool => self::followsSales($m), $model['channels']);
        $moves = array_map(static fn (array $m): bool => $m['moves_r'] >= self::MOVES_WITH_R, $model['channels']);
        [$give, $take] = self::movable($model, $now, $measured, $follows, $moves);
        $ranking = MixModel::ranking($model, $give, $take);
        $plan = self::plan($model, $now, $give, $take, $ranking, $breakEven);
        $notes[] = 'These figures are read from how sales rose and fell with each source\'s spend over the weeks, not'
            . ' from a test that held spend back: where a budget goes up when sales would have risen anyway, the'
            . ' model credits the source with them. Pausing a source in some weeks, or some regions, measures it'
            . ' directly.';
        $out = [];
        foreach ($model['channels'] as $j => $m) {
            $c = $channels[$j];
            $tracked = array_sum($c[$measure]);
            $weekly = $now[$j];
            $suggested = $weekly;
            if ($plan['from'] === $j) {
                $suggested -= $plan['amount'];
            }
            if ($plan['to'] === $j) {
                $suggested += $plan['amount'];
            }
            $range = $m['roi_range'];
            $row = [
                'ppc_network_id' => $c['id'],
                'name' => $c['name'],
                'kind' => $c['kind'],
                'spend' => self::money($m['spend']),
                'weekly_spend' => self::money($weekly),
                'average_weekly_spend' => self::money($c['total'] / $n),
                'share_of_spend' => self::ratio($m['share']),
                'tracked_sales' => self::money($tracked),
                'tracked_share' => self::ratio($tracked / $totalSales),
                'contribution' => self::range($m['contrib_range'], $m['contrib'], 2),
                'estimated_share' => self::ratio($m['contrib'] / $totalSales),
                'return' => self::range($range, $m['roi'], 4),
                'next_return' => self::range($m['mroi_range'], $m['mroi'], 4),
                'cost_per_extra_sale' => null,
                'next_sale_cost' => null,
                'carryover' => $m['theta'],
                'half_life_weeks' => round($m['half_life'], 1),
                'saturation' => match (true) {
                    $m['linear'] => 'none',
                    $m['sat_level'] > 0.55 => 'near_top',
                    $m['sat_level'] > 0.3 => 'some',
                    default => 'little',
                },
                'saturation_level' => self::ratio($m['sat_level']),
                'spend_variation' => self::ratio($m['cv']),
                'weeks_without_spend' => $m['zero_weeks'],
                'effect_found' => !$m['dropped'] && $range['hi'] !== null && $range['hi'] > 1e-9,
                'clear' => $m['clear'],
                'chance_of_no_effect' => self::ratio($m['p_zero']),
                'verdict' => self::verdict($m, $breakEven, $measured[$j], $follows[$j], $moves[$j]),
                'demand' => [
                    'checked' => $m['responds_t'] !== null,
                    'follows_sales' => $follows[$j],
                    'follows_sales_t' => $m['responds_t'] === null ? null : round($m['responds_t'], 2),
                    'moves_with_sales' => round($m['moves_r'], 4),
                ],
                'evidence' => $follows[$j] || $moves[$j] ? 'correlational' : 'observational',
                'may_receive_budget' => $take[$j],
                'suggested_weekly_spend' => self::money(max(0.0, $suggested)),
            ];
            if ($measure === 'conversions') {
                $row['cost_per_extra_sale'] = [
                    'low' => self::inverseOf($range['hi']),
                    'mid' => self::inverseOf($m['roi']),
                    'high' => self::inverseOf($range['lo']),
                ];
                $row['next_sale_cost'] = self::inverseOf($m['mroi']);
            }
            $out[] = $row;
        }

        $ref = static fn (?int $j): ?array => $j === null ? null : [
            'name' => $channels[$j]['name'],
            'ppc_network_id' => $channels[$j]['id'],
            'kind' => $channels[$j]['kind'],
        ];
        $answer['sales']['from_media'] = self::money($model['media']);
        $answer['sales']['base'] = self::money($model['base']);
        $answer['sales']['media_share'] = self::ratio($model['media'] / $totalSales);
        $answer['channels'] = $out;
        $answer['plan'] = [
            'kind' => $plan['kind'],
            'from' => $ref($plan['from']),
            'to' => $ref($plan['to']),
            'weekly_amount' => $plan['amount'] === null ? null : self::money($plan['amount']),
            'ranking' => $ranking === null ? null : [
                'from' => $ref($ranking['from']),
                'to' => $ref($ranking['to']),
                'agreement' => self::ratio($ranking['p']),
            ],
        ];
        $answer['fit'] = [
            'r2' => self::ratio($model['r2']),
            'holdout_error' => $model['mape'] === null ? null : self::ratio($model['mape']),
            'holdout_weeks' => $model['mape'] === null ? null : MixModel::HOLDOUT_WEEKS,
            'seasonal' => $model['seasonal'],
            'reruns' => $model['reruns'],
        ];
        $answer['warnings'] = self::warnings($model, $channels, $n, $measured, $follows);
        $answer['notes'] = $notes;
        foreach ($weeks as $i => $week) {
            $answer['weekly'][] = [
                'week' => $week['week'],
                'start' => $week['start'],
                'sales' => self::money($sales[$i]),
                'fitted' => self::money($model['pred'][$i]),
                'base' => self::money($model['base_series'][$i]),
                'media' => self::money($model['pred'][$i] - $model['base_series'][$i]),
            ];
        }

        return $answer;
    }

    /**
     * The channels the model fits: every source with spend, the largest first
     * when there are more than it can tell apart, the rest as one.
     *
     * @param list<array{id: ?int, name: string, spend: array<int, float>, revenue: array<int, float>,
     *     conversions: array<int, float>, total: float}> $spending
     * @param list<string> $notes
     * @return list<array{id: ?int, name: string, kind: string, spend: list<float>, revenue: list<float>,
     *     conversions: list<float>, total: float, recent: list<float>}> the weeks used, from $first, and
     *     `recent`, the spend of every week from $first, held-back weeks included
     */
    private static function channelsOf(array $spending, array &$notes, int $count, int $first, int $used): array
    {
        $channels = array_map(
            static fn (array $s): array => $s + ['kind' => $s['id'] === null ? 'none' : 'source'],
            $spending
        );
        if (count($channels) > MixModel::MAX_CHANNELS) {
            usort($channels, static fn (array $a, array $b): int => [$b['total'], $a['id'] ?? PHP_INT_MAX]
                <=> [$a['total'], $b['id'] ?? PHP_INT_MAX]);
            $kept = array_slice($channels, 0, MixModel::MAX_CHANNELS - 1);
            $rest = array_slice($channels, MixModel::MAX_CHANNELS - 1);
            $other = ['id' => null, 'name' => 'Other traffic sources', 'kind' => 'other', 'total' => 0.0];
            foreach (['spend', 'revenue', 'conversions'] as $field) {
                $other[$field] = array_fill(0, $count, 0.0);
                foreach ($rest as $source) {
                    foreach ($source[$field] as $i => $v) {
                        $other[$field][$i] += $v;
                    }
                }
            }
            $other['total'] = self::sumIn($other['spend'], $first, $first + $used);
            $notes[] = 'The ' . count($rest) . ' smallest of ' . count($channels) . ' traffic sources by spend are'
                . ' modelled together as Other traffic sources: the model can tell at most '
                . MixModel::MAX_CHANNELS . ' channels apart.';
            $channels = [...$kept, $other];
        }
        // Two sources with one name would read as one: the id tells them apart.
        $names = array_count_values(array_map(static fn (array $c): string => $c['name'], $channels));
        $empty = array_fill(0, $count, 0.0);
        foreach ($channels as $i => $c) {
            $channels[$i]['recent'] = array_slice(array_replace($empty, $c['spend']), $first);
            foreach (['spend', 'revenue', 'conversions'] as $field) {
                $channels[$i][$field] = array_slice(array_replace($empty, $c[$field]), $first, $used);
            }
            if ($names[$c['name']] > 1 && $c['id'] !== null) {
                $channels[$i]['name'] = $c['name'] . ' (#' . $c['id'] . ')';
            }
        }

        return array_values($channels);
    }

    /**
     * The sum of $values (by week index, missing values zero) over the weeks [$from, $to).
     *
     * @param array<int, float> $values
     */
    private static function sumIn(array $values, int $from, int $to): float
    {
        $sum = 0.0;
        foreach ($values as $i => $v) {
            if ($i >= $from && $i < $to) {
                $sum += $v;
            }
        }

        return $sum;
    }

    /**
     * A source's spend a week now: the median of its last RECENT_WEEKS weeks,
     * so one large week is not its usual one, and 0 when it spent nothing
     * last week (it has stopped, or its costs are not in yet).
     *
     * @param list<float> $spend
     */
    private static function weekNow(array $spend): float
    {
        $last = array_slice($spend, -self::RECENT_WEEKS);
        if ($last === [] || !($last[count($last) - 1] > 0)) {
            return 0.0;
        }

        return max(0.0, (float) MixModel::quantile($last, 0.5));
    }

    /**
     * Whether each channel spent enough to be measured: in at least
     * MIN_SPEND_WEEKS weeks and at least MIN_SPEND_SHARE of all spend.
     *
     * @param array<string, mixed> $model
     * @param list<array<string, mixed>> $channels
     * @return list<bool>
     */
    private static function measured(array $model, array $channels): array
    {
        $out = [];
        foreach ($model['channels'] as $j => $c) {
            $spent = count(array_filter($channels[$j]['spend'], static fn (float $v): bool => $v > 0));
            $out[] = $spent >= self::MIN_SPEND_WEEKS && $c['share'] >= self::MIN_SPEND_SHARE;
        }

        return $out;
    }

    /**
     * Whether a channel's budget follows sales: next week's spend predicted
     * by this week's sales with |t| ≥ FOLLOWS_T, or with t ≥ FOLLOWS_T_MOVING
     * when its spend and sales move together (r ≥ MOVES_R): the closer the
     * two move, the more of the channel's return rests on that, and the less
     * evidence it takes that the spend is the one following.
     *
     * @param array<string, mixed> $m a channel of MixModel's answer
     */
    private static function followsSales(array $m): bool
    {
        $t = $m['responds_t'];

        return $t !== null && (abs($t) >= self::FOLLOWS_T || ($t >= self::FOLLOWS_T_MOVING && $m['moves_r'] >= self::MOVES_R));
    }

    /**
     * Which channels money may leave (any spending a week now) and which it
     * may go to: spending a week now, measured(), and with a return clearly
     * above zero. A source tried briefly can read as the best next dollar by
     * chance. A source whose budget follows sales is neither: its return
     * holds demand it did not make, so neither a cut nor a raise rests on it.
     * One whose spend moves with sales may give but not take.
     *
     * @param array<string, mixed> $model
     * @param list<float> $now
     * @param list<bool> $measured
     * @param list<bool> $follows
     * @param list<bool> $moves whose spend moves with sales (MOVES_WITH_R): they may lose budget, not gain it
     * @return array{list<bool>, list<bool>}
     */
    private static function movable(array $model, array $now, array $measured, array $follows, array $moves): array
    {
        $give = [];
        $take = [];
        foreach ($model['channels'] as $j => $c) {
            $give[] = $now[$j] > 0 && !$follows[$j];
            $take[] = $now[$j] > 0 && $measured[$j] && $c['clear'] && !$follows[$j] && !$moves[$j];
        }

        return [$give, $take];
    }

    /**
     * The one move to make, among the sources movable() allows. With a
     * break-even return, by it: cut a source whose next dollar is clearly
     * below it, grow one clearly above. Without, by the reruns' ranking of
     * next-dollar returns, when they mostly agree and the gap is wide. A
     * move is MOVE_SHARE of the smaller of the two sources' weeks now, so
     * neither changes by more than that share.
     *
     * @param array<string, mixed> $model
     * @param list<float> $now
     * @param list<bool> $give
     * @param list<bool> $take
     * @param ?array{from: int, to: int, p: float} $ranking
     * @return array{kind: string, from: ?int, to: ?int, amount: ?float}
     */
    private static function plan(
        array $model,
        array $now,
        array $give,
        array $take,
        ?array $ranking,
        ?float $breakEven
    ): array {
        $ch = $model['channels'];
        $move = static fn (int $from, int $to): array => [
            'kind' => 'move', 'from' => $from, 'to' => $to,
            'amount' => self::MOVE_SHARE * min($now[$from], $now[$to]),
        ];
        if ($breakEven !== null) {
            $cut = [];
            $grow = [];
            foreach ($ch as $j => $c) {
                if (
                    $give[$j] && $c['clear'] && $c['mroi_range']['hi'] !== null
                    && $c['mroi_range']['hi'] < $breakEven
                ) {
                    $cut[] = $j;
                }
                if ($take[$j] && $c['mroi_range']['lo'] !== null && $c['mroi_range']['lo'] > $breakEven) {
                    $grow[] = $j;
                }
            }
            usort($cut, static fn (int $a, int $b): int => $ch[$a]['mroi'] <=> $ch[$b]['mroi']);
            usort($grow, static fn (int $a, int $b): int => $ch[$b]['mroi'] <=> $ch[$a]['mroi']);
            if ($cut !== [] && $grow !== []) {
                return $move($cut[0], $grow[0]);
            }
            if ($cut !== []) {
                return [
                    'kind' => 'cut', 'from' => $cut[0], 'to' => null,
                    'amount' => self::MOVE_SHARE * $now[$cut[0]],
                ];
            }
            if ($grow !== []) {
                return [
                    'kind' => 'grow', 'from' => null, 'to' => $grow[0],
                    'amount' => self::MOVE_SHARE * $now[$grow[0]],
                ];
            }

            return ['kind' => 'none', 'from' => null, 'to' => null, 'amount' => null];
        }
        if (
            $ranking !== null && $ranking['p'] >= self::MOVE_AGREEMENT
            && $ch[$ranking['to']]['mroi'] > $ch[$ranking['from']]['mroi'] * self::MOVE_GAP
        ) {
            return $move($ranking['from'], $ranking['to']);
        }

        return ['kind' => 'none', 'from' => null, 'to' => null, 'amount' => null];
    }

    /**
     * A source whose budget follows last week's sales reads follows_demand.
     * One whose spend moves with sales week by week reads moves_with_sales
     * where it would otherwise read as an effect: the weeks cannot tell its
     * return from demand's. Below break-even stands for it, since demand can
     * only have made its return look larger.
     *
     * @param array<string, mixed> $c a channel of MixModel's answer
     */
    private static function verdict(array $c, ?float $breakEven, bool $measured, bool $follows, bool $moves): string
    {
        $range = $c['roi_range'];
        if ($follows) {
            return 'follows_demand';
        }
        if ($c['dropped'] || ($range['hi'] !== null && $range['hi'] <= 1e-9)) {
            return 'no_effect';
        }
        if (!$c['clear'] || !$measured) {
            return 'unclear';
        }
        $verdict = match (true) {
            $breakEven === null => 'clear',
            $range['lo'] >= $breakEven => 'pays_back',
            $range['hi'] < $breakEven => 'below_break_even',
            default => 'near_break_even',
        };

        return $moves && $verdict !== 'below_break_even' ? 'moves_with_sales' : $verdict;
    }

    /**
     * What to read before trusting the figures.
     *
     * @param array<string, mixed> $model
     * @param list<array<string, mixed>> $channels
     * @param list<bool> $measured
     * @param list<bool> $follows
     * @return list<array{level: string, code: string, title: string, detail: string}>
     */
    private static function warnings(array $model, array $channels, int $n, array $measured, array $follows): array
    {
        $C = count($channels);
        $out = [];
        $add = static function (string $level, string $code, string $title, string $detail) use (&$out): void {
            $out[] = ['level' => $level, 'code' => $code, 'title' => $title, 'detail' => $detail];
        };
        if ($n < self::FEW_WEEKS) {
            $add('serious', 'few_weeks', "Only $n weeks", 'Below ' . self::FEW_WEEKS . ' weeks the ranges are very'
                . ' wide and one odd week can swing the answer. Treat this as a first look.');
        } elseif ($n < 52) {
            $add('caution', 'under_a_year', "Under a year of weeks ($n)", 'Seasonality cannot be told apart from'
                . ' channel effects. A source that spends more in your busy season will look stronger than it is.');
        }
        if ($C > $n / 10) {
            $add('caution', 'many_channels', "$C channels for $n weeks", 'Aim for at least 10 weeks per channel.'
                . ' Read more weeks, or narrow the report with a filter, for steadier answers.');
        }
        foreach ($model['together'] as $t) {
            $add($t['r'] > 0.85 ? 'serious' : 'caution', 'move_together', $channels[$t['a']]['name'] . ' and '
                . $channels[$t['b']]['name'] . ' move together (r = ' . number_format($t['r'], 2) . ')', 'When two'
                . ' sources rise and fall in the same weeks, the model cannot tell which did the work and may give'
                . ' one the credit for both. Their combined effect is more reliable than the split.');
        }
        foreach ($model['channels'] as $j => $c) {
            if (!$measured[$j]) {
                $add('caution', 'little_spend', $channels[$j]['name'] . ' spent too little to measure', 'It spent in '
                    . self::plural($c['weeks_with_spend'], 'week') . ', ' . number_format($c['share'] * 100, 1)
                    . '% of all spend: under ' . self::MIN_SPEND_WEEKS . ' weeks or '
                    . (int) round(self::MIN_SPEND_SHARE * 100) . '%, a few weeks of chance can read as a large return.'
                    . ' Its figures are not a verdict, and no budget is moved to it.');
            }
            if ($c['cv'] < 0.15) {
                $add('caution', 'steady_spend', $channels[$j]['name'] . ' spend barely changes', 'Its weekly spend'
                    . ' varies by only ' . (int) round($c['cv'] * 100) . '%, so there is little to learn from. Vary'
                    . ' it on purpose (cut it for two weeks, then raise it) to measure it.');
            }
        }
        if ($model['r2'] < 0.3) {
            $add('caution', 'low_fit', 'The model explains little of your sales (R² ' . number_format($model['r2'], 2)
                . ')', 'Something else drives most week-to-week changes, such as promotions, pricing, stock or'
                . ' press, and the model cannot see those.');
        }
        foreach ($model['channels'] as $j => $c) {
            if ($follows[$j]) {
                $add('serious', 'follows_demand', $channels[$j]['name'] . '\'s spend follows your sales', 'Its spend'
                    . ' in a week is predicted by the sales of the week before (t = ' . number_format($c['responds_t'], 1)
                    . '), as when a budget is raised after good weeks. The model then credits it with sales that'
                    . ' would have come anyway, so its return is not read as an effect and no budget is moved to or'
                    . ' from it. Hold its spend steady for a few weeks, or pause it in some weeks, to measure it.');
            } elseif ($c['moves_r'] >= self::MOVES_WITH_R) {
                $add('caution', 'tracks_sales', $channels[$j]['name'] . ' spend moves with sales week by week'
                    . ' (r = ' . number_format($c['moves_r'], 2) . ')', 'Once trend and season are taken out, its'
                    . ' spend and your sales still rise and fall together, so the weeks cannot say whether the spend'
                    . ' moved the sales or a budget set by demand moved with them. If its budget goes up when demand'
                    . ' is high (branded search often does), the model credits it with demand it did not create. No'
                    . ' budget is moved to it on these figures; pause it in some weeks, or some regions, to measure it.');
            }
        }

        return $out;
    }

    /**
     * @param list<float> $weeklyRevenue
     * @param list<array<string, mixed>> $sources
     */
    private static function hasNonzeroRevenue(array $weeklyRevenue, array $sources): bool
    {
        if (array_filter($weeklyRevenue) !== []) {
            return true;
        }
        foreach ($sources as $source) {
            if (array_filter($source['revenue']) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<array{revenue: float, conversions: float}> $weeks
     * @param list<array{spend: list<float>}> $sources
     */
    private static function active(array $weeks, array $sources, int $i): bool
    {
        if ($weeks[$i]['revenue'] != 0.0 || $weeks[$i]['conversions'] != 0.0) {
            return true;
        }
        foreach ($sources as $source) {
            if (($source['spend'][$i] ?? 0.0) != 0.0 || ($source['revenue'][$i] ?? 0.0) != 0.0
                || ($source['conversions'][$i] ?? 0.0) != 0.0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array{lo: ?float, mid: ?float, hi: ?float} $range
     * @return array{low: ?float, mid: ?float, high: ?float}
     */
    private static function range(array $range, ?float $mid, int $places): array
    {
        $r = static fn (?float $v): ?float => $v === null || !is_finite($v) ? null : round($v, $places);

        return ['low' => $r($range['lo']), 'mid' => $r($mid), 'high' => $r($range['hi'])];
    }

    private static function inverseOf(?float $v): ?float
    {
        return $v === null || !($v > 1e-9) ? null : round(1 / $v, 2);
    }

    private static function money(float $v): float
    {
        return is_finite($v) ? round($v, 2) : 0.0;
    }

    private static function ratio(float $v): float
    {
        return is_finite($v) ? round($v, 4) : 0.0;
    }

    private static function plural(int $n, string $word): string
    {
        return $n . ' ' . $word . ($n === 1 ? '' : 's');
    }

    /** Days since 1970-01-01 of a Y-m-d date. */
    public static function dayOf(string $ymd): int
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $ymd, new \DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d') !== $ymd) {
            throw new \InvalidArgumentException("Not a date: $ymd");
        }

        return intdiv($date->getTimestamp(), 86400);
    }

    private static function lastDay(string $monday): string
    {
        return gmdate('Y-m-d', (self::dayOf($monday) + 6) * 86400);
    }
}
