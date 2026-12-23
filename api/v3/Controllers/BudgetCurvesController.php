<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\Exception\ValidationException;
use Api\V3\Support\AccountTimezone;
use Api\V3\Support\ReportFilter;
use Api\V3\Support\StatementHelpers;
use Prosper202\DataEngine\ClickCurrencies;
use Prosper202\Database\Connection;
use Prosper202\Report\Budget\BreakEven;
use Prosper202\Report\Budget\BudgetPlanner;

/**
 * GET /reports/budget-curves: for each traffic source account (or campaign,
 * or traffic source), what a day's spend brings back, and today's total
 * budget moved to where the next dollar earns most (BudgetPlanner, on this
 * install's own numbers).
 *
 * The days are the reports' own: GET /reports/breakdown picks the sources
 * that spent most in the window, and GET /reports/timeseries gives each its
 * cost, conversions and revenue a day. Cost is what the reports count
 * (each click's cost, or imported spend where the spend ledger has it);
 * conversions and revenue are by click date, so a sale that came in late
 * counts on the day its click was bought, and a click converts once.
 *
 * The window is whole days in the account's timezone, ending yesterday at
 * the latest (today is not over, so its spend would read as a cut): 42 days
 * by default, 14 to 90 when asked.
 *
 * Each source with a curve is also held to a break-even (BreakEven): the
 * spend a day where its next dollar stops paying, and scale, hold or cut.
 * The break-even is revenue back per dollar (break_even, 1 by default) or
 * the most a conversion may cost (max_cpa; none by default, since the next
 * conversion always costs more than the average one). advice is the one
 * thing to do first.
 */
final class BudgetCurvesController
{
    use StatementHelpers;
    use AccountTimezone;

    /** Sources planned, the costliest first; the rest are counted in left_out. */
    public const int MAX_GROUPS = 20;
    public const int DEFAULT_DAYS = 42;
    public const int MIN_DAYS = 14;
    public const int MAX_DAYS = 90;
    public const float MIN_STEP = 0.05;
    /** The changes from today's budget the returns table reads the curve at. */
    public const array RETURNS_AT = [-0.5, -0.2, 0.0, 0.2, 0.5, 1.0];
    /** Points the page draws each curve through. */
    private const int CURVE_POINTS = 32;

    /** group_by => the id filter that names its rows. */
    public const array GROUPS = [
        'ppc_account' => 'ppc_account_id',
        'campaign' => 'aff_campaign_id',
        'ppc_network' => 'ppc_network_id',
    ];
    public const array GOALS = ['revenue' => 'rev', 'conversions' => 'conv'];
    private const array OWN_PARAMS = ['group_by', 'goal', 'step', 'budget', 'break_even', 'max_cpa'];
    /** Revenue back per dollar at which the next dollar pays for itself when none is asked: revenue all profit. */
    public const float DEFAULT_BREAK_EVEN = 1.0;
    /** advice, in the order they are tried. */
    public const array ADVICE = [
        'no_spend', 'wait', 'not_enough', 'spend_less', 'move', 'adjust', 'vary_spend', 'needs_max_cpa', 'keep',
    ];

    public function __construct(
        private readonly \mysqli $db,
        private readonly int $userId,
        private readonly ?ReportsController $reports = null,
        private readonly ?int $now = null,
        private readonly ?string $timezone = null
    ) {
    }

    /** @return list<string> */
    public static function params(): array
    {
        return [...ReportFilter::params(), ...self::OWN_PARAMS];
    }

    /**
     * @param array<string, mixed> $params
     * @param bool $withDrawing each source's days and its curve as points to draw, for the page
     * @return array<string, mixed>
     */
    public function curves(array $params, bool $withDrawing = false): array
    {
        ReportFilter::rejectUnknown($params, self::params());
        $groupBy = self::choice($params, 'group_by', 'ppc_account', array_keys(self::GROUPS));
        $goalAsked = self::choice($params, 'goal', 'revenue', array_keys(self::GOALS));
        $step = self::decimal(
            $params,
            'step',
            BudgetPlanner::DEFAULT_STEP,
            self::MIN_STEP,
            1.0,
            'the most one source changes in one step, as a share: 0.2 is 20%'
        );
        $budget = self::decimal(
            $params,
            'budget',
            null,
            0.01,
            1e9,
            'the total to spend a day across the sources planned; today\'s total when absent'
        );
        $breakEven = self::decimal(
            $params,
            'break_even',
            null,
            0.01,
            1000.0,
            'the revenue a dollar of spend has to bring back to pay for itself: 1 when revenue is all profit,'
                . ' 2.5 at a 40% margin'
        );
        $maxCpa = self::decimal(
            $params,
            'max_cpa',
            null,
            0.01,
            1e9,
            'the most a conversion may cost, for goal conversions; without it no source is scaled or cut'
        );
        if ($breakEven !== null && $goalAsked !== 'revenue') {
            throw new ValidationException('Invalid break_even', [
                'break_even' => 'break_even is for goal revenue; with goal conversions give max_cpa,'
                    . ' the most a conversion may cost',
            ]);
        }
        if ($maxCpa !== null && $goalAsked !== 'conversions') {
            throw new ValidationException('Invalid max_cpa', [
                'max_cpa' => 'max_cpa is for goal conversions; with goal revenue give break_even,'
                    . ' the revenue a dollar has to bring back',
            ]);
        }

        $timezone = $this->timezone ?? $this->accountTimezone();
        [$first, $last] = $this->window($params, $timezone);
        $days = (int) $first->diff($last)->days + 1;

        $filters = array_diff_key($params, array_flip([...self::OWN_PARAMS, ...ReportFilter::WINDOW]));
        $filters['time_from'] = $first->format('Y-m-d');
        $filters['time_to'] = $last->format('Y-m-d');
        $reports = $this->reports ?? new ReportsController($this->db, $this->userId);

        [$picked, $leftOut, $series, $meta] = (new Connection($this->db))->atOneMoment(function () use ($reports, $filters, $groupBy, $timezone): array {
            [$picked, $leftOut] = $this->costliest($reports, $filters, $groupBy);
            $series = [];
            $meta = ['timezone' => $timezone, 'currency' => $reports->accountCurrency(), 'other_currencies' => []];
            if ($picked !== []) {
                // The picked ids replace an id filter the request gave for this
                // dimension: they came from the breakdown under that filter.
                $answer = $reports->timeseries([
                    self::GROUPS[$groupBy] => implode(',', array_keys($picked)),
                    'interval' => 'day',
                    'group_by' => $groupBy,
                ] + $filters);
                if ($answer['truncated'] === true) {
                    // MAX_GROUPS sources over MAX_DAYS days fit in one answer, so
                    // a cut means the rows are not what this assumed: refuse
                    // rather than plan on a window missing its last days.
                    throw new \RuntimeException('Budget curves: the daily series came back truncated');
                }
                $series = $answer['data'];
                $meta = array_intersect_key(
                    $answer,
                    array_flip(['timezone', 'currency', 'other_currencies', 'spend_ledger'])
                );
            }

            return [$picked, $leftOut, $series, $meta];
        });

        $dayOf = static fn (string $date): int => intdiv(
            \DateTimeImmutable::createFromFormat('!Y-m-d', $date, new \DateTimeZone('UTC'))->getTimestamp(),
            86400
        );
        $byId = [];
        $otherCurrency = false;
        foreach ($series as $row) {
            $id = $row['group_id'];
            if ($id === null || !isset($picked[$id])) {
                continue;
            }
            $otherCurrency = $otherCurrency || ClickCurrencies::hasMoney($row['other_currencies'] ?? []);
            $byId[$id][] = [
                'd' => $dayOf((string) $row['period']),
                'spend' => (float) $row['total_cost'],
                'conv' => (float) $row['total_leads'],
                'rev' => (float) $row['total_income'],
            ];
        }
        $groups = [];
        $hasRevenue = false;
        foreach ($picked as $id => $name) {
            $rows = $byId[$id] ?? [];
            foreach ($rows as $r) {
                $hasRevenue = $hasRevenue || $r['rev'] > 0;
            }
            $groups[] = ['id' => $id, 'name' => $name, 'days' => $rows];
        }

        // A day's revenue in another currency is no part of `rev`, so a source
        // that earns in one would look like it returns less than it does.
        $hasRevenue = $hasRevenue && !$otherCurrency;

        $plan = BudgetPlanner::plan(
            array_map(static fn (array $g): array => ['name' => $g['name'], 'days' => $g['days']], $groups),
            $dayOf($last->format('Y-m-d')),
            $hasRevenue,
            ['goal' => self::GOALS[$goalAsked], 'step' => $step, 'budget' => $budget, 'weekdays' => true]
        );

        return $this->answer($plan, $groups, [
            'group_by' => $groupBy,
            'goal_asked' => $goalAsked,
            'first' => $first,
            'last' => $last,
            'days' => $days,
            'left_out' => $leftOut,
            'with_drawing' => $withDrawing,
            'budget_asked' => $budget,
            'break_even_asked' => $breakEven,
            'max_cpa_asked' => $maxCpa,
            'any_source' => $picked !== [],
        ]) + $meta;
    }

    /**
     * The sources that spent most in the window, id => name, and what the
     * rest spent.
     *
     * @param array<string, mixed> $filters
     * @return array{0: array<int, string>, 1: array{groups: int, spend: float, more: bool}}
     */
    private function costliest(ReportsController $reports, array $filters, string $groupBy): array
    {
        $answer = $reports->breakdown($filters + [
            'breakdown' => $groupBy,
            'sort' => 'total_cost',
            'sort_dir' => 'DESC',
            'limit' => '500',
        ]);
        $picked = [];
        $leftOut = ['groups' => 0, 'spend' => 0.0, 'more' => $answer['truncated'] === true];
        foreach ($answer['data'] as $row) {
            $cost = (float) $row['total_cost'];
            if (!($cost > 0)) {
                continue;
            }
            if (count($picked) < self::MAX_GROUPS) {
                $picked[(int) $row['id']] = (string) $row['name'];
                continue;
            }
            $leftOut['groups']++;
            $leftOut['spend'] += $cost;
        }

        return [$picked, $leftOut];
    }

    /**
     * Whole days in the account's zone, first and last both included: 42
     * ending yesterday when no window is given; else the asked window with
     * today cut off.
     *
     * @param array<string, mixed> $params
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable}
     */
    private function window(array $params, string $timezone): array
    {
        $zone = new \DateTimeZone($timezone);
        $now = $this->now ?? time();
        $today = (new \DateTimeImmutable('@' . $now))->setTimezone($zone)->setTime(0, 0, 0);
        $yesterday = $today->modify('-1 day');
        $given = array_values(array_filter(
            ReportFilter::WINDOW,
            static fn (string $p): bool => isset($params[$p]) && $params[$p] !== ''
        ));
        if ($given === []) {
            return [$yesterday->modify('-' . (self::DEFAULT_DAYS - 1) . ' days'), $yesterday];
        }
        $field = $given[0];
        [$from, $to] = ReportFilter::bounds($params, static fn (): string => $timezone);
        $range = 'Whole days, ' . self::MIN_DAYS . ' to ' . self::MAX_DAYS . ', ending yesterday at the latest';
        if ($from === null) {
            throw new ValidationException(
                'Invalid window',
                [$field => "$range: give a start (time_from, or a period such as last30)"]
            );
        }
        if ($to === null || $to >= $today->getTimestamp()) {
            $to = $today->getTimestamp() - 1;
        }
        if ($from > $to) {
            throw new ValidationException(
                'Invalid window',
                [$field => "$range: today is not over, so its spend cannot be read yet"]
            );
        }
        $first = (new \DateTimeImmutable('@' . $from))->setTimezone($zone)->setTime(0, 0, 0);
        $last = (new \DateTimeImmutable('@' . $to))->setTimezone($zone)->setTime(0, 0, 0);
        $days = (int) $first->diff($last)->days + 1;
        if ($days < self::MIN_DAYS || $days > self::MAX_DAYS) {
            throw new ValidationException('Invalid window', [$field => "$range; this window has $days"]);
        }

        return [$first, $last];
    }

    /**
     * @param array<string, mixed> $plan
     * @param list<array{
     *     id: int,
     *     name: string,
     *     days: list<array{d: int, spend: float, conv: float, rev: float}>
     * }> $groups
     * @param array{
     *     group_by: string,
     *     goal_asked: string,
     *     first: \DateTimeImmutable,
     *     last: \DateTimeImmutable,
     *     days: int,
     *     left_out: array{groups: int, spend: float, more: bool},
     *     with_drawing: bool,
     *     budget_asked: ?float,
     *     break_even_asked: ?float,
     *     max_cpa_asked: ?float,
     *     any_source: bool
     * } $ctx
     * @return array<string, mixed>
     */
    private function answer(array $plan, array $groups, array $ctx): array
    {
        // With no source at all there was nothing to read revenue from, so
        // the goal asked stands.
        $goal = !$ctx['any_source'] ? $ctx['goal_asked'] : ($plan['goal'] === 'rev' ? 'revenue' : 'conversions');
        $breakEven = $this->breakEven($goal, $ctx);
        // The curve's unit per dollar: revenue back, or conversions (1 / cost).
        $threshold = match (true) {
            $breakEven['value'] === null => null,
            $goal === 'revenue' => $breakEven['value'],
            default => 1 / $breakEven['value'],
        };
        $live = array_values(array_filter($plan['camps'], static fn (array $c): bool => $c['cur'] > 0));
        $worth = BudgetPlanner::worthMoving($plan);
        $up = array_values(array_filter($live, static fn (array $c): bool => $c['next'] > $c['base'] * 1.005));
        usort($up, static fn (array $a, array $b): int => ($b['next'] - $b['base']) <=> ($a['next'] - $a['base']));
        $down = array_values(array_filter($live, static fn (array $c): bool => $c['next'] < $c['base'] * 0.995));
        usort($down, static fn (array $a, array $b): int => ($a['next'] - $a['base']) <=> ($b['next'] - $b['base']));
        $verdict = match (true) {
            $plan['curTotal'] <= 0 => 'no_spend',
            $plan['fits'] < 2 => 'not_enough',
            $worth => 'move',
            default => 'keep',
        };

        // Only a move changes a source's budget: under any other verdict each
        // row's new is today's share of the budget, so no row suggests a move
        // the headline does not make.
        $rows = [];
        foreach ($plan['camps'] as $i => $c) {
            $rows[] = $this->row($c, $groups[$i], $plan['goal'], $ctx['with_drawing'], $verdict === 'move', $threshold);
        }
        usort($rows, static fn (array $a, array $b): int => ($b['new'] - $b['today']) <=> ($a['new'] - $a['today']));

        $names = static fn (array $list): array => array_map(static fn (array $c): string => $c['name'], $list);
        [$advice, $readyIn, $varyOf] = self::advice($verdict, $rows, $threshold !== null);

        return [
            'advice' => $advice,
            'ready_in_days' => $readyIn,
            'vary_spend_of' => $varyOf,
            'break_even' => $breakEven,
            'verdict' => $verdict,
            'goal' => $goal,
            'goal_asked' => $ctx['goal_asked'],
            'group_by' => $ctx['group_by'],
            'window' => [
                'from' => $ctx['first']->format('Y-m-d'),
                'to' => $ctx['last']->format('Y-m-d'),
                'days' => $ctx['days'],
                'recent_days' => BudgetPlanner::RECENT_DAYS,
            ],
            'step' => $plan['step'],
            'budget' => self::finite($plan['budget']),
            'budget_asked' => $ctx['budget_asked'],
            'current_budget' => self::finite($plan['curTotal']),
            'held_budget' => self::finite($plan['fixed']),
            'moved' => $verdict === 'move' ? self::finite($plan['moved']) : 0.0,
            'move_from' => $verdict === 'move' ? $names($down) : [],
            'move_to' => $verdict === 'move' ? $names($up) : [],
            'outcome_now' => self::finite($plan['sameY']),
            'gain' => self::finite($plan['gain']),
            'gain_low' => self::finite($plan['gainLo']),
            'gain_high' => self::finite($plan['gainHi']),
            'gain_at_best_split' => self::finite($plan['gainEnd']),
            'chance_better' => self::finite($plan['pBetter']),
            'steps_to_best_split' => $plan['steps'],
            'marginal_spread' => self::finite($plan['spread']),
            'curves_fitted' => $plan['fits'],
            'data' => $rows,
            'left_out' => [
                'groups' => $ctx['left_out']['groups'],
                'spend' => round($ctx['left_out']['spend'], 2),
                'more' => $ctx['left_out']['more'],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $c the planner's source
     * @param array{id: int, name: string, days: list<array{d: int, spend: float, conv: float, rev: float}>} $group
     * @return array<string, mixed>
     */
    private function row(array $c, array $group, string $goal, bool $withDrawing, bool $move, ?float $threshold): array
    {
        $note = $c['why'];
        if ($c['state'] === BudgetPlanner::STATE_FIT) {
            $note = match (true) {
                $c['flat'] && $c['fit']['sdx'] < 0.12 => 'spend_barely_moved',
                $c['flat'] => 'few_sales',
                $c['outside'] => 'outside_seen',
                default => null,
            };
        }
        $new = $move ? $c['next'] : $c['base'];
        $spendDays = count(array_filter($group['days'], static fn (array $r): bool => $r['spend'] > 0));
        $row = [
            'id' => $group['id'],
            'name' => $group['name'],
            'state' => $c['state'] === BudgetPlanner::STATE_NONE ? 'no_outcome' : $c['state'],
            'note' => $note,
            'spend' => round($c['spend'], 2),
            'outcome' => round($c['y'], 2),
            'spend_days' => $spendDays,
            // today is what it spends now; at_budget is its share of the
            // budget asked in today's shares (today's when none was asked).
            'today' => self::finite($c['cur']),
            'at_budget' => self::finite($c['base']),
            'new' => self::finite($new),
            'change' => $c['cur'] > 0 ? self::finite($new / $c['cur'] - 1) : null,
            'range_low' => isset($c['fit']) ? self::finite($c['lo']) : null,
            'range_high' => isset($c['fit']) ? self::finite($c['hi']) : null,
            'best_split' => isset($c['end']) ? self::finite($c['end']) : null,
            // What each dollar brought over the window, in the curve's unit.
            'average' => $c['spend'] > 0 ? self::finite($c['y'] / $c['spend']) : null,
            'ready_in_days' => $c['state'] === BudgetPlanner::STATE_HELD && $c['why'] === 'few_spend_days'
                ? BudgetPlanner::MIN_SPEND_DAYS - $spendDays
                : null,
        ];
        if (!isset($c['curve'])) {
            // Spend on 7 days or more and nothing back: no dollar of it paid.
            $nothingBack = $c['state'] === BudgetPlanner::STATE_NONE && $threshold !== null && $c['cur'] > 0;
            return $row
                + [
                    'action' => $nothingBack ? BreakEven::CUT : null,
                    'action_to' => $nothingBack
                        ? self::finite(BreakEven::target(BreakEven::CUT, $c['cur'], null))
                        : null,
                    'break_even_spend' => null,
                    'break_even_seen' => null,
                    'chance_pays' => $nothingBack ? 0.0 : null,
                ]
                + ['marginal' => null, 'bend' => null, 'falls_off' => null, 'own_data_share' => null, 'returns' => []]
                + ($withDrawing ? ['days' => self::days($group['days'], $goal), 'points' => []] : []);
        }
        $curve = $c['curve'];
        $evenAt = $threshold === null || $note === 'spend_barely_moved' ? null : BreakEven::spend($curve, $threshold);
        $call = $threshold === null ? null : BreakEven::call($group['days'], $goal, $c['cur'], $threshold, true);
        if ($note === 'spend_barely_moved') {
            // Its own days cannot show how returns change with spend, so its
            // break-even is not read off the curve. Read flat, its next dollar
            // brings what its average one does, so it is cut when that is
            // surely below break-even; any other waits for a change.
            $chance = null;
            $action = $call !== null && $call['action'] === BreakEven::CUT ? BreakEven::CUT : null;
        } else {
            $chance = $threshold === null ? null : BreakEven::chancePays($c['fit'], $c['cur'], $threshold);
            $action = $call === null ? null : $call['action'];
        }
        $row += [
            'action' => $action,
            'action_to' => $action === null ? null : self::finite(BreakEven::target($action, $c['cur'], $evenAt)),
            'break_even_spend' => $evenAt === null ? null : self::finite($evenAt),
            'break_even_seen' => $evenAt === null ? null : match (true) {
                $evenAt > $c['fit']['sMax'] * 1.15 => 'above',
                $evenAt < $c['fit']['sMin'] * 0.85 => 'below',
                default => 'within',
            },
            'chance_pays' => $chance,
        ];
        $returns = [];
        if ($c['cur'] > 0) {
            foreach (self::RETURNS_AT as $change) {
                $spend = $c['cur'] * (1 + $change);
                [$low, $high] = BudgetPlanner::band($c['fit'], $curve, $spend);
                $returns[] = [
                    'change' => $change,
                    'spend' => self::finite($spend),
                    'expected' => self::finite(BudgetPlanner::value($curve, $spend)),
                    'low' => self::finite($low),
                    'high' => self::finite($high),
                ];
            }
        }
        $row += [
            'marginal' => self::finite($c['margNow']),
            'bend' => $curve['b'],
            'falls_off' => BudgetPlanner::bendLabel($curve['b']),
            'own_data_share' => self::finite($c['fit']['own']),
            'returns' => $returns,
        ];
        if (!$withDrawing) {
            return $row;
        }
        $top = max($new, $c['cur'], $c['base'], $c['fit']['sMax']) * 1.1;
        $points = [];
        for ($k = 1; $k <= self::CURVE_POINTS; $k++) {
            $spend = $top * $k / self::CURVE_POINTS;
            [$low, $high] = BudgetPlanner::band($c['fit'], $curve, $spend);
            $points[] = [
                'spend' => $spend,
                'expected' => BudgetPlanner::value($curve, $spend),
                'low' => self::finite($low),
                'high' => self::finite($high),
            ];
        }

        return $row + ['days' => self::days($group['days'], $goal), 'points' => $points];
    }

    /**
     * The break-even every source is held to: the one asked for, or 1 back
     * per dollar for revenue. Conversions have none unless max_cpa is given.
     *
     * @param array{break_even_asked: ?float, max_cpa_asked: ?float} $ctx
     * @return array{basis: string, value: ?float, source: string}
     */
    private function breakEven(string $goal, array $ctx): array
    {
        if ($goal === 'revenue') {
            return $ctx['break_even_asked'] !== null
                ? ['basis' => 'return', 'value' => $ctx['break_even_asked'], 'source' => 'asked']
                : ['basis' => 'return', 'value' => self::DEFAULT_BREAK_EVEN, 'source' => 'default'];
        }

        // No default: the next conversion always costs more than the average
        // one, so holding sources to their own average would cut every one.
        return [
            'basis' => 'cost_per_conversion',
            'value' => $ctx['max_cpa_asked'],
            'source' => $ctx['max_cpa_asked'] !== null ? 'asked' : 'none',
        ];
    }

    /**
     * The one thing to do first, from the verdict and each source's action;
     * with when a source waiting for days will be ready, and which source to
     * vary when no curve can be read for lack of changes in spend.
     *
     * @param list<array<string, mixed>> $rows
     * @return array{0: string, 1: ?int, 2: ?string}
     */
    private static function advice(string $verdict, array $rows, bool $judged): array
    {
        if ($verdict === 'no_spend') {
            return ['no_spend', null, null];
        }
        $actions = array_values(array_filter(array_column($rows, 'action'), static fn ($a): bool => $a !== null));
        $spending = array_values(array_filter($rows, static fn (array $r): bool => $r['today'] > 0));
        $notCut = array_filter($spending, static fn (array $r): bool => $r['action'] !== BreakEven::CUT);
        $allCut = $spending !== [] && $notCut === [];
        if ($allCut) {
            return ['spend_less', null, null];
        }
        // A move that would give budget to a source the break-even cuts, or
        // take it from one it raises, gives way to the actions.
        $against = array_filter(
            $rows,
            static fn (array $r): bool => ($r['action'] === BreakEven::CUT && $r['new'] > $r['today'] * 1.005)
                || ($r['action'] === BreakEven::SCALE && $r['new'] < $r['today'] * 0.995)
        );
        if ($verdict === 'move' && $against === []) {
            return ['move', null, null];
        }
        if (array_filter($actions, static fn (string $a): bool => $a !== BreakEven::HOLD) !== []) {
            return ['adjust', null, null];
        }
        // A source whose spend barely moved, or one held because its days
        // cannot yet show whether its returns fall off though its curve leans
        // to a cut, is read once its budget changes.
        $flat = array_values(array_filter(
            $rows,
            static fn (array $r): bool => ($r['note'] === 'spend_barely_moved' && $r['action'] === null)
                || ($r['action'] === BreakEven::HOLD && $r['chance_pays'] !== null
                    && $r['chance_pays'] <= BreakEven::CUT_CHANCE)
        ));
        if ($flat !== []) {
            usort($flat, static fn (array $a, array $b): int => $b['today'] <=> $a['today']);
            return ['vary_spend', null, (string) $flat[0]['name']];
        }
        $fit = array_filter($rows, static fn (array $r): bool => $r['state'] === BudgetPlanner::STATE_FIT);
        if (!$judged && $fit !== []) {
            return ['needs_max_cpa', null, null];
        }
        if ($actions === []) {
            $waits = array_values(array_filter(
                array_column($rows, 'ready_in_days'),
                static fn ($d): bool => $d !== null
            ));
            return $waits !== [] ? ['wait', max(1, min($waits)), null] : ['not_enough', null, null];
        }

        return ['keep', null, null];
    }

    /**
     * @param list<array{d: int, spend: float, conv: float, rev: float}> $days
     * @return list<array{date: string, spend: float, outcome: float}>
     */
    private static function days(array $days, string $goal): array
    {
        return array_map(static fn (array $r): array => [
            'date' => gmdate('Y-m-d', $r['d'] * 86400),
            'spend' => $r['spend'],
            'outcome' => $goal === 'rev' ? $r['rev'] : $r['conv'],
        ], $days);
    }

    /** A number JSON can carry: an infinity or NaN (a source with no budget left) is null. */
    private static function finite(float $value): ?float
    {
        return is_finite($value) ? $value : null;
    }

    /**
     * @param array<string, mixed> $params
     * @param list<string> $allowed
     */
    private static function choice(array $params, string $name, string $default, array $allowed): string
    {
        $value = $params[$name] ?? '';
        if ($value === '') {
            return $default;
        }
        if (!is_string($value) || !in_array($value, $allowed, true)) {
            throw new ValidationException('Invalid ' . $name, [$name => 'Valid values: ' . implode(', ', $allowed)]);
        }

        return $value;
    }

    /**
     * A plain decimal in [$min, $max]; '' or absent is the default. Anything
     * else (a comma, a sign, an exponent, 12abc) is a 422 naming it.
     *
     * @param array<string, mixed> $params
     */
    private static function decimal(
        array $params,
        string $name,
        ?float $default,
        float $min,
        float $max,
        string $what
    ): ?float {
        $value = $params[$name] ?? '';
        if ($value === '') {
            return $default;
        }
        $text = is_int($value) ? (string) $value : (is_string($value) ? trim($value) : '');
        if (preg_match('/^[0-9]{1,10}(?:\.[0-9]{1,6})?$/D', $text) !== 1) {
            throw new ValidationException('Invalid ' . $name, [$name => "A plain number: $what"]);
        }
        $number = (float) $text;
        if ($number < $min || $number > $max) {
            $range = "$min to " . number_format($max, $max >= 1000 ? 0 : 2, '.', '');
            throw new ValidationException('Invalid ' . $name, [$name => "$range: $what"]);
        }

        return $number;
    }
}
