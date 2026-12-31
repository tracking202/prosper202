<?php

declare(strict_types=1);

namespace Prosper202\Report\ClientReport;

use Prosper202\Conversion\Ledger\RevenueCurrencies;
use Prosper202\DataEngine\ClickCurrencies;

/**
 * A report to hand a client: one window's spend, conversions and revenue
 * against the window before it, which changes are bigger than chance, why
 * cost per conversion (or the return on ad spend) moved, anything in the
 * window worth checking, and the three next steps that matter most. Every
 * sentence comes from a fixed rule over the figures; nothing is written by
 * a model. Pure: the caller reads the figures (ReportsController), and
 * ClientReportText and ClientReportHtml write the answer out.
 *
 * Totals are ['cost', 'clicks', 'conv', 'value'] (Prosper202's total_cost,
 * total_clicks, total_leads, total_income). There are no impressions, so a
 * change in cost per conversion is split into conversion rate (conversions
 * per click), cost per click and, judged on return, the value of each sale.
 *
 * A change is "real" when it is 3% or more and, where it rests on counts,
 * its log-ratio z score is 1.96 or more: a two-sided test at the 5% level,
 * one figure at a time. Where the window's late sales are still to come
 * (options.arrived), the figures that rest on conversions are read at what
 * they are expected to reach and none of them is called.
 */
final class ClientReport
{
    public const array GOALS = ['cpa', 'roas'];

    /** Campaign rows the report lists before saying how many more there are. */
    public const int CAMPAIGN_ROWS = 8;

    /** The next steps the report keeps. */
    public const int NEXT_STEPS = 3;

    /**
     * The share of a window's sales that has to have arrived, by the
     * late-sales curve, before the window counts as complete.
     */
    public const float COMPLETE = 0.95;

    /** On return, the sales a campaign needs before its revenue is tested rather than its count of sales. */
    private const int ROAS_MIN_SALES = 5;

    /** The figures that rest on conversions, and so wait for late sales. */
    private const array LATE = ['conv', 'value', 'cpa', 'roas', 'aov', 'cvr'];

    /** Which way is better for each figure: 1 up, -1 down, 0 neither (spend). */
    private const array GOOD = [
        'cost' => 0, 'clicks' => 1, 'conv' => 1, 'value' => 1,
        'cpc' => -1, 'cvr' => 1, 'cpa' => -1, 'roas' => 1, 'aov' => 1,
    ];

    private const array LABELS = [
        'cost' => 'Spend', 'clicks' => 'Clicks', 'value' => 'Revenue',
        'cpc' => 'Cost per click', 'cvr' => 'Conversion rate', 'roas' => 'Return on ad spend',
        'aov' => 'Average order value',
    ];

    private ClientReportFormat $f;
    private string $one;
    private string $many;
    private string $goal;
    private ?float $target;

    /** The window's late sales (or the one before's) are still to come: nothing that rests on conversions is called. */
    private bool $pending = false;

    /** Measured 1 + the squared coefficient of variation of a sale's value (options.sale_value_spread), or null. */
    private ?float $saleSpread;

    /**
     * @param array{cost: float|int, clicks: float|int, conv: float|int, value: float|int} $current
     * @param ?array{cost: float|int, clicks: float|int, conv: float|int, value: float|int} $previous
     * @param list<array{name: string, id?: int|null, c: ?array, p: ?array}> $campaigns each campaign's
     *   totals in the window (c) and in the window before (p); null where it had no traffic
     * @param list<array{date: string, cost: float|int, clicks: float|int, conv: float|int, value: float|int}> $days
     *   every day of the window so far, oldest first, a day with no traffic as zeros
     * @param array{
     *   currency: string, current: array{from: string, to: string}, previous?: ?array{from: string, to: string},
     *   to_date?: bool, goal?: string, target?: ?float, conversion_word?: string,
     *   campaigns_truncated?: array{current: bool, previous: bool},
     *   other_currencies?: list<array{currency: ?string, conversions: int, amount: float|string}>,
     *   previous_other_currencies?: list<array{currency: ?string, conversions: int, amount: float|string}>,
     *   arrived?: array{current?: ?float, previous?: ?float}, clicks_counted?: string, sale_value_spread?: ?float
     * } $options to_date: the window ends after now, so its last day is not over; arrived: the share of
     *   each window's sales that has arrived by the late-sales curve (absent: all of them); a day of $days
     *   may carry its own `arrived`; clicks_counted: 'real' (filtered clicks left out) or 'all';
     *   sale_value_spread: the window's sum of squared sale values times its sales over its revenue squared
     *   (1 + the squared coefficient of variation of a sale's value), which the revenue test's noise rests on
     * @return array<string, mixed>
     */
    public static function build(array $current, ?array $previous, array $campaigns, array $days, array $options): array
    {
        return (new self($options))->report($current, $previous, $campaigns, $days, $options);
    }

    private function __construct(array $options)
    {
        $this->f = new ClientReportFormat($options['currency']);
        $word = strtolower(trim((string) ($options['conversion_word'] ?? '')));
        $this->one = self::singular($word === '' ? 'conversion' : $word);
        $this->many = self::plural($this->one);
        $goal = $options['goal'] ?? '';
        $this->goal = in_array($goal, self::GOALS, true) ? $goal : '';
        $target = $options['target'] ?? null;
        if ($this->goal === 'roas' && ClickCurrencies::hasMoney($options['other_currencies'] ?? [])) {
            $this->goal = '';
            $target = null;
        }
        $this->target = $target !== null && $target > 0 ? (float) $target : null;
        $spread = $options['sale_value_spread'] ?? null;
        $usable = (is_float($spread) || is_int($spread)) && $spread >= 1.0 && !is_infinite((float) $spread);
        if ($spread !== null && !$usable) {
            throw new \InvalidArgumentException('A sale value spread is 1 or more, not ' . var_export($spread, true));
        }
        $this->saleSpread = $spread === null ? null : (float) $spread;
    }

    public static function plural(string $w): string
    {
        if (str_ends_with($w, 's')) {
            return $w;
        }
        if (preg_match('/[^aeiou]y$/', $w) === 1) {
            return substr($w, 0, -1) . 'ies';
        }

        return $w . 's';
    }

    public static function singular(string $w): string
    {
        if (str_ends_with($w, 'ies')) {
            return substr($w, 0, -3) . 'y';
        }
        if (preg_match('/(ss|us)$/', $w) === 1) {
            return $w;
        }

        return str_ends_with($w, 's') ? substr($w, 0, -1) : $w;
    }

    /**
     * Totals with the rates derived from them; a rate over nothing is null,
     * and so is a cost rate where no cost was recorded (not recorded is not free).
     */
    public static function derive(array $t, bool $verifiedRevenue = true): array
    {
        $q = static fn (float $a, float $b): ?float => $b > 0 ? $a / $b : null;
        $costly = static fn (float $a, float $b): ?float => $a > 0 ? $q($a, $b) : null;
        $t = array_map('floatval', array_intersect_key($t, ['cost' => 0, 'clicks' => 0, 'conv' => 0, 'value' => 0]))
            + ['cost' => 0.0, 'clicks' => 0.0, 'conv' => 0.0, 'value' => 0.0];
        $roas = $verifiedRevenue ? $q($t['value'], $t['cost']) : null;
        $aov = $verifiedRevenue ? $q($t['value'], $t['conv']) : null;
        if (!$verifiedRevenue) {
            $t['value'] = null;
        }

        return $t + [
            'cpc' => $costly($t['cost'], $t['clicks']),
            'cvr' => $q($t['conv'], $t['clicks']),
            'cpa' => $costly($t['cost'], $t['conv']),
            'roas' => $roas,
            'aov' => $aov,
        ];
    }

    /**
     * The log-ratio test of two rates whose noise is that of the counts $a
     * and $b behind them; $vf widens it for revenue, which varies sale to
     * sale. Null when either rate is not above 0.
     */
    public static function z(?float $r1, ?float $r0, float $a, float $b, float $vf = 1.0): ?float
    {
        if ($r1 === null || $r0 === null || !($r1 > 0) || !($r0 > 0)) {
            return null;
        }

        return log($r1 / $r0) / sqrt($vf * (1 / ($a + 0.5) + 1 / ($b + 0.5)));
    }

    /**
     * One figure now and before: the change, its direction (0 under 3%),
     * whether it is bigger than chance, and whether it is the good way.
     *
     * @return array{metric: string, value: ?float, previous: ?float, change_pct: ?float, new: bool,
     *     direction: int, real: bool, better: int}
     */
    public static function compare(string $k, array $c, array $p): array
    {
        $v1 = $c[$k];
        $v0 = $p[$k];
        // A change across zero (refunds above charges) has no percent.
        if ($v1 === null || $v0 === null || $v1 < 0 || $v0 < 0) {
            return ['metric' => $k, 'value' => $v1, 'previous' => $v0, 'change_pct' => null, 'new' => false,
                'direction' => 0, 'real' => false, 'better' => 0];
        }
        $new = $v0 == 0 && $v1 > 0;
        $pct = $v0 != 0 ? $v1 / $v0 - 1 : ($new ? null : 0.0);
        $inv = static fn (?float $x): ?float => $x !== null && $x > 0 ? 1 / $x : null;
        $z = match ($k) {
            'conv' => self::z($c['conv'], $p['conv'], $c['conv'], $p['conv']),
            'value' => self::z($c['value'], $p['value'], $c['conv'], $p['conv'], 2),
            'cpa' => self::z($inv($c['cpa']), $inv($p['cpa']), $c['conv'], $p['conv']),
            'roas' => self::z($c['roas'], $p['roas'], $c['conv'], $p['conv'], 2),
            'aov' => self::z($c['aov'], $p['aov'], $c['conv'], $p['conv']),
            'cvr' => self::z($c['cvr'], $p['cvr'], $c['conv'], $p['conv']),
            'cpc' => self::z($inv($c['cpc']), $inv($p['cpc']), $c['clicks'], $p['clicks']),
            'clicks' => self::z($c['clicks'], $p['clicks'], $c['clicks'], $p['clicks']),
            default => null,
        };
        $big = $new || abs((float) $pct) >= 0.03;
        $real = $big && ($z === null || abs($z) >= 1.96);
        $dir = !$big ? 0 : ($new || $pct > 0 ? 1 : -1);

        return ['metric' => $k, 'value' => $v1, 'previous' => $v0, 'change_pct' => $pct, 'new' => $new,
            'direction' => $dir, 'real' => $real, 'better' => self::GOOD[$k] === 0 ? 0 : $dir * self::GOOD[$k]];
    }

    private function label(string $k): string
    {
        return match ($k) {
            'conv' => ucfirst($this->many),
            'cpa' => 'Cost per ' . $this->one,
            default => self::LABELS[$k],
        };
    }

    private function value(string $k, ?float $v): string
    {
        return match ($k) {
            'cost', 'value', 'cpc', 'cpa', 'aov' => $this->f->money($v),
            'cvr' => ClientReportFormat::percent($v),
            'roas' => ClientReportFormat::times($v),
            default => ClientReportFormat::count($v),
        };
    }

    /**
     * value() of a figure now and before, said side by side: two different
     * values never read the same.
     *
     * @return array{0: string, 1: string}
     */
    private function valuePair(string $k, ?float $now, ?float $before): array
    {
        return match ($k) {
            'cost', 'value', 'cpc', 'cpa', 'aov' => $this->f->moneyPair($now, $before),
            'cvr' => ClientReportFormat::percentPair($now, $before),
            'roas' => ClientReportFormat::timesPair($now, $before),
            default => [$this->value($k, $now), $this->value($k, $before)],
        };
    }

    private function counted(float $n): string
    {
        return ClientReportFormat::count($n) . ' ' . (round($n) == 1 ? $this->one : $this->many);
    }

    /** A share of sales arrived, as given: absent is all of them. */
    private static function share(mixed $share): float
    {
        if ($share === null) {
            return 1.0;
        }
        if (!is_float($share) && !is_int($share) || !($share >= 0.0 && $share <= 1.0)) {
            throw new \InvalidArgumentException(
                'A share of sales arrived is in [0, 1], not ' . var_export($share, true)
            );
        }

        return (float) $share;
    }

    /**
     * Totals as they are expected to end once the late sales are in: the
     * conversions and revenue recorded over the share arrived, no more than
     * one sale per click. A window at COMPLETE or above is taken as it is.
     *
     * @param array{cost?: float|int, clicks?: float|int, conv?: float|int, value?: float|int} $t
     * @return array{cost: float, clicks: float, conv: float, value: float}
     */
    public static function expected(array $t, float $share): array
    {
        $t = ['cost' => (float) ($t['cost'] ?? 0), 'clicks' => (float) ($t['clicks'] ?? 0),
            'conv' => (float) ($t['conv'] ?? 0), 'value' => (float) ($t['value'] ?? 0)];
        if ($share >= self::COMPLETE || !($share > 0.0)) {
            return $t;
        }
        $scale = 1.0 / $share;
        if ($t['conv'] > 0 && $t['conv'] * $scale > $t['clicks']) {
            $scale = max(1.0, $t['clicks'] / $t['conv']);
        }
        // Rounded so an expected count reads as one (200, not 199.99999999999997).
        $t['conv'] = round($t['conv'] * $scale, 6);
        $t['value'] = round($t['value'] * $scale, 6);

        return $t;
    }

    /** What a change that is not called is, said after a comma. */
    private static function doubtful(array $m): string
    {
        return !empty($m['pending']) ? 'not final' : 'a change that could be chance';
    }

    private function report(array $current, ?array $previous, array $campaigns, array $days, array $o): array
    {
        $f = $this->f;
        $one = $this->one;
        $many = $this->many;
        $Many = ucfirst($many);
        $counted = $o['clicks_counted'] ?? 'all';
        if (!in_array($counted, ['all', 'real'], true)) {
            throw new \InvalidArgumentException("clicks_counted is all or real, not $counted");
        }
        $money = static fn (?float $x): string => $f->money($x);
        $x = static fn (?float $v): string => ClientReportFormat::times($v);
        $whole = static fn (float $fraction): string => ClientReportFormat::wholePercent($fraction);
        // Two figures said side by side: two different values never read the same.
        $moneys = static fn (?float $a, ?float $b): array => $f->moneyPair($a, $b);
        $xs = static fn (?float $a, ?float $b): array => ClientReportFormat::timesPair($a, $b);
        $pcts = static fn (?float $a, ?float $b): array => ClientReportFormat::percentPair($a, $b);

        $currentRevenueVerified = !ClickCurrencies::hasMoney($o['other_currencies'] ?? []);
        $previousRevenueVerified = !ClickCurrencies::hasMoney($o['previous_other_currencies'] ?? []);
        // A window whose clicks' late sales are still to come (less than
        // COMPLETE of them in, by the late-sales curve) is read at what it is
        // expected to reach (expected()); `$seen` keeps what was recorded.
        $shareNow = self::share($o['arrived']['current'] ?? null);
        $shareBefore = self::share($o['arrived']['previous'] ?? null);
        $seen = self::derive($current, $currentRevenueVerified);
        $curT = self::derive(self::expected($current, $shareNow), $currentRevenueVerified);
        $prevSeen = $previous === null ? null : self::derive($previous, $previousRevenueVerified);
        $prevT = $previous === null ? null : self::derive(self::expected($previous, $shareBefore), $previousRevenueVerified);
        $hasClicks = $curT['clicks'] > 0;
        $hasValue = $curT['value'] > 0;
        $goal = $this->goal !== '' ? $this->goal : ($hasValue && $curT['value'] > $curT['cost'] * 0.2 ? 'roas' : 'cpa');
        $roasGoal = $goal === 'roas';
        $E = $roasGoal ? 'roas' : 'cpa';
        $c = $curT;
        $p = $prevT;
        $ok = $p !== null && ($p['cost'] > 0 || $p['conv'] > 0);
        $this->pending = $shareNow < self::COMPLETE || ($ok && $shareBefore < self::COMPLETE);

        $keys = ['cost', 'conv'];
        if ($hasValue) {
            $keys[] = 'value';
        }
        $keys[] = $E;
        if ($roasGoal) {
            $keys[] = 'cpa';
        } elseif ($hasValue) {
            $keys[] = 'roas';
        }
        if ($hasClicks) {
            array_push($keys, 'clicks', 'cpc', 'cvr');
        }
        if ($hasValue) {
            $keys[] = 'aov';
        }
        $M = [];
        foreach ($keys as $k) {
            $M[$k] = $ok ? self::compare($k, $c, $p) : ['metric' => $k, 'value' => $c[$k], 'previous' => $p[$k] ?? null,
                'change_pct' => null, 'new' => false, 'direction' => 0, 'real' => false, 'better' => 0];
            // Before its late sales are in, a figure that rests on conversions
            // is compared at what it is expected to reach and never called.
            $held = $this->pending && in_array($k, self::LATE, true);
            $M[$k]['pending'] = $held;
            $M[$k]['real'] = $M[$k]['real'] && !$held;
            $M[$k]['doubt'] = $held ? 'not final' : 'could be chance';
        }

        // The windows' names.
        $cur = $o['current'];
        $prevW = $o['previous'] ?? null;
        $curLabel = ClientReportFormat::range($cur['from'], $cur['to']) . (!empty($o['to_date']) ? ' (so far)' : '');
        $prevLabel = $prevW === null ? null : ClientReportFormat::range($prevW['from'], $prevW['to']);
        $vsShort = 'the period before';
        if ($prevW !== null) {
            $curDays = ClientReportFormat::days($cur['from'], $cur['to']);
            $prevDays = ClientReportFormat::days($prevW['from'], $prevW['to']);
            if (ClientReportFormat::isWholeYear($prevW['from'], $prevW['to'])) {
                $vsShort = substr($prevW['from'], 0, 4);
            } elseif (ClientReportFormat::isWholeMonth($prevW['from'], $prevW['to'])) {
                $vsShort = ClientReportFormat::monthName($prevW['from']);
            } elseif ($curDays === $prevDays && ClientReportFormat::days($prevW['to'], $cur['from']) === 2) {
                $vsShort = 'the ' . ($curDays === 1 ? 'day' : $curDays . ' days') . ' before';
            } else {
                $vsShort = (string) preg_replace('/, \d{4}$/', '', (string) $prevLabel);
            }
        }

        // Campaigns, biggest spend first.
        $camps = [];
        foreach ($campaigns as $row) {
            $cc = self::derive($row['c'] ?? [], $currentRevenueVerified);
            $pp = isset($row['p']) ? self::derive($row['p'], $previousRevenueVerified) : null;
            $camps[] = ['name' => (string) $row['name'], 'id' => $row['id'] ?? null, 'c' => $cc, 'p' => $pp];
        }
        usort($camps, static fn (array $a, array $b): int => [$b['c']['cost'], $b['p']['cost'] ?? 0.0, $a['name']]
            <=> [$a['c']['cost'], $a['p']['cost'] ?? 0.0, $b['name']]);

        $happened = [];
        $why = [];
        $warn = [];
        $conv = $M['conv'];
        $eff = $M[$E];

        // The headline. A change is called only when it is real; one that
        // could be chance is given with its size and said so, never "steady".
        $mv = $roasGoal && $hasValue ? $M['value'] : $conv;
        $subj = $roasGoal && $hasValue ? 'Revenue' : $Many;
        $v = $ok && $mv['real'] ? $mv['direction'] : 0;
        $vp = $mv['new'] ? 'from none' : ($mv['change_pct'] !== null ? $whole($mv['change_pct']) . '%' : '');
        $chance = static fn (array $m): bool => $m['direction'] !== 0 && !$m['real'];
        $plainNow = $roasGoal && $hasValue ? $money($c['value']) . ' in revenue' : ucfirst($this->counted($c['conv']));
        $lead = !$ok || ($mv['change_pct'] === null && !$mv['new'])
            ? $plainNow
            : ($mv['direction'] === 0 ? 'Steady ' . strtolower($subj)
                : $subj . ($mv['direction'] > 0 ? ' up ' : ' down ') . $vp
                    . ($chance($mv) ? ' (' . $mv['doubt'] . ')' : ''));
        $belowZero = $c['cost'] < 0 ? 'the spend recorded was ' . $money($c['cost']) . ', below zero' : '';
        if (!($c['cost'] > 0)) {
            $headline = $c['conv'] <= 0 && !$hasValue
                ? ($belowZero !== '' ? 'The spend recorded in this period was ' . $money($c['cost']) . ', below zero.' : 'No ad spend was recorded in this period.')
                : $lead . '; ' . ($belowZero !== '' ? $belowZero : 'no ad spend was recorded') . '.';
        } elseif ($c['conv'] <= 0 && !$hasValue) {
            $headline = $ok && $p['conv'] > 0
                ? 'No ' . $many . ' recorded this period, after ' . ClientReportFormat::count($p['conv']) . ' the period before.'
                : 'No ' . $many . ' recorded in this period.';
        } elseif (!$ok) {
            $headline = $roasGoal
                ? $money($c['value']) . ' in revenue at a ' . $x($c['roas']) . ' return on ad spend.'
                : $this->counted($c['conv']) . ' at ' . $money($c['cpa']) . ' each.';
        } else {
            // An efficiency with no earlier value to compare (nothing recorded
            // before) is stated, never called steady, better or worse.
            $effKnown = $eff['change_pct'] !== null;
            $ef = $effKnown && $eff['real'] ? $eff['better'] : 0;
            $ep = $effKnown ? $whole($eff['change_pct']) . '%' : '';
            $steadyEff = $roasGoal ? 'return on ad spend' : 'cost per ' . $one;
            $effNow = $roasGoal ? 'at a ' . $x($c['roas']) . ' return on ad spend' : 'at ' . $money($c['cpa']) . ' each';
            $headline = match (true) {
                !$effKnown => $lead . ($eff['value'] !== null ? ', ' . $effNow : '') . '.',
                $mv['change_pct'] === null && !$mv['new'] => $lead . ', ' . $effNow . '.',
                $chance($mv) || $chance($eff) => $lead . '; ' . $steadyEff
                    . ($eff['direction'] === 0
                        ? ' steady'
                        : ($eff['direction'] > 0 ? ' up ' : ' down ') . $ep . ($chance($eff) ? ' (' . $eff['doubt'] . ')' : ''))
                    . '.',
                $v > 0 && $ef > 0 => $subj . ' up ' . $vp . ', ' . ($roasGoal ? 'at a better return on ad spend.' : 'and each one cheaper.'),
                $v > 0 && $ef < 0 => $subj . ' up ' . $vp . ', but ' . ($roasGoal ? 'at a lower return on ad spend.' : 'each one cost more.'),
                $v < 0 && $ef > 0 => $roasGoal ? 'Less revenue, but a better return on ad spend.' : 'Fewer ' . $many . ', but each one cheaper.',
                $v < 0 && $ef < 0 => $subj . ' down ' . $vp . ', and ' . ($roasGoal ? 'a lower return on ad spend.' : 'each one cost more.'),
                $v === 0 && $ef > 0 => $roasGoal ? 'Steady revenue at a ' . $ep . ' better return.' : 'Steady ' . $many . ', each one ' . $ep . ' cheaper.',
                $v === 0 && $ef < 0 => $roasGoal ? 'Steady revenue, but the return on ad spend fell ' . $ep . '.' : 'Steady ' . $many . ', but each one cost ' . $ep . ' more.',
                $v > 0 => $subj . ' up ' . $vp . ' at a steady ' . $steadyEff . '.',
                $v < 0 => $subj . ' down ' . $vp . ' at a steady ' . $steadyEff . '.',
                default => 'A steady period: ' . strtolower($subj) . ' and ' . $steadyEff . ' held.',
            };
        }

        // A window still waiting for its late sales leads with what is in and
        // what it is expected to reach, and calls nothing.
        if ($this->pending && ($seen['conv'] > 0 || $hasValue)) {
            $soFar = $roasGoal && $hasValue
                ? $money($seen['value']) . ' in revenue so far, about ' . $money($c['value'])
                : ucfirst($this->counted($seen['conv'])) . ' so far, about ' . ClientReportFormat::count($c['conv']);
            $headline = $soFar . ' once late sales are in'
                . ($ok && ($mv['change_pct'] !== null || $mv['new'])
                    ? ' (' . ($mv['direction'] === 0 ? 'about the same as ' : ($mv['direction'] > 0 ? 'up ' : 'down ') . $vp . ' on ')
                        . $vsShort . ', not final).'
                    : '; not final.');
        }

        // What happened.
        $late = $this->pending ? ' once late sales are in' : '';
        if ($c['cost'] > 0) {
            $spendNote = $ok
                ? ' (' . ($M['cost']['new'] ? 'none was recorded in'
                    : ($M['cost']['change_pct'] === null ? $money($p['cost']) . ' in'
                        : ($M['cost']['direction'] === 0 ? 'about the same as' : ClientReportFormat::change($M['cost']['change_pct'], false) . ' on'))) . ' ' . $vsShort . ')'
                : '';
            $convNote = $ok && ($conv['change_pct'] !== null || $conv['new'])
                ? ' (' . ($conv['direction'] === 0
                    ? 'flat' . ($conv['pending'] ? ', not final' : '')
                    : ClientReportFormat::change($conv['change_pct'], $conv['new'])
                        . ($chance($conv) ? ', ' . $conv['doubt'] : '')) . ')'
                : '';
            $opening = !empty($o['to_date']) || !preg_match('/^([A-Z][a-z]+ )?\d{4}$/', ClientReportFormat::range($cur['from'], $cur['to'])) ? 'From ' : 'In ';
            if ($cur['from'] === $cur['to']) {
                $opening = 'On ';
            }
            $happened[] = $opening . $curLabel . ', the ads spent ' . $money($c['cost']) . $spendNote
                . ' and brought ' . ($this->pending
                    ? $this->counted($seen['conv']) . ' so far, about ' . ClientReportFormat::count($c['conv'])
                        . ' expected once late sales are in'
                    : $this->counted($c['conv'])) . $convNote . '.';
            $before = static fn (array $m, string $was): string => $m['change_pct'] === null && !$m['new']
                ? ', against ' . $was . ' before.'
                : ($m['direction'] === 0
                ? ', about the same as before.'
                : ', ' . ($m['direction'] > 0 ? 'up' : 'down') . ' from ' . $was . '.');
            if ($roasGoal && $hasValue) {
                [$roasNow, $roasBefore] = $xs($c['roas'], $ok ? $p['roas'] : null);
                $happened[] = ($this->pending
                    ? 'Revenue so far is ' . $money($seen['value']) . ', about ' . $money($c['value']) . $late
                        . ', a return of about '
                    : 'Revenue was ' . $money($c['value']) . ', a return of ') . $roasNow . ' on ad spend'
                    . ($ok && $p['roas'] !== null ? $before($M['roas'], $roasBefore) : '.');
                if ($this->target !== null && $c['roas'] !== null) {
                    $happened[] = 'The target is ' . $x($this->target) . ($c['roas'] >= $this->target ? ', so this is on target.' : ', so this is short of it.');
                }
            } elseif ($c['conv'] > 0) {
                [$cpaNow, $cpaBefore] = $moneys($c['cpa'], $ok ? $p['cpa'] : null);
                $s = 'Each ' . $one . ($this->pending ? ' is on course to cost about ' : ' cost ')
                    . $cpaNow . $late
                    . ($ok && $p['cpa'] !== null ? $before($M['cpa'], $cpaBefore) : '.');
                if ($this->target !== null && $goal === 'cpa') {
                    $s .= ' The target is ' . $money($this->target) . ($c['cpa'] <= $this->target
                        ? ', so this is on target.'
                        : ', so this is ' . $whole($c['cpa'] / $this->target - 1) . '% over it.');
                }
                $happened[] = $s;
            }
            if ($ok && !$eff['real'] && !$eff['pending'] && $eff['direction'] !== 0 && $eff['change_pct'] !== null) {
                $happened[] = 'With ' . $this->counted(min($c['conv'], $p['conv'])) . ' in the smaller period, '
                    . ClientReportFormat::aPercent((int) $whole($eff['change_pct'])) . ' move in '
                    . ($roasGoal ? 'return on ad spend' : 'cost per ' . $one) . ' can happen by chance.';
            }
        }

        if (!($c['cost'] > 0) && ($c['conv'] > 0 || $hasValue)) {
            $convNote = $ok && ($conv['change_pct'] !== null || $conv['new'])
                ? ' (' . ($conv['direction'] === 0
                    ? 'flat' . ($conv['pending'] ? ', not final' : '')
                    : ClientReportFormat::change($conv['change_pct'], $conv['new'])
                        . ($chance($conv) ? ', ' . $conv['doubt'] : '')) . ')'
                : '';
            $opening = $cur['from'] === $cur['to'] ? 'On ' : (!empty($o['to_date']) || !preg_match('/^([A-Z][a-z]+ )?\d{4}$/', ClientReportFormat::range($cur['from'], $cur['to'])) ? 'From ' : 'In ');
            $happened[] = $opening . $curLabel . ', Prosper202 recorded '
                . ($this->pending
                    ? $this->counted($seen['conv']) . ' so far, about ' . ClientReportFormat::count($c['conv']) . ' expected' . $late
                    : $this->counted($c['conv'])) . $convNote
                . ($c['cost'] < 0 ? ' and a recorded spend of ' . $money($c['cost']) . ', below zero.' : ' and no ad spend.');
            if ($hasValue) {
                $rv = $M['value'];
                [$valueNow, $valueBefore] = $moneys($c['value'], $ok ? $p['value'] : null);
                $happened[] = ($this->pending
                    ? 'Revenue so far is ' . $money($seen['value']) . ', about ' . $valueNow . $late
                    : 'Revenue was ' . $valueNow) . (!$ok || $rv['change_pct'] === null ? '.'
                    : ($rv['direction'] === 0 ? ', about the same as before.'
                        : ', ' . ($rv['direction'] > 0 ? 'up' : 'down') . ' from ' . $valueBefore
                            . ($rv['real'] ? '.' : ', ' . self::doubtful($rv) . '.')));
            }
        }

        // Why: the change in efficiency split into its parts. Only where both
        // periods recorded spend: with none there is no cost to explain.
        if ($ok && $c['cost'] > 0 && $p['cost'] > 0 && $hasClicks && $p['clicks'] > 0 && $c['conv'] > 0 && $p['conv'] > 0) {
            $L = static fn (?float $a, ?float $b): float => $a !== null && $b !== null && $a > 0 && $b > 0 ? log($a / $b) : 0.0;
            $parts = [['k' => 'cvr', 'g' => $L($c['cvr'], $p['cvr'])], ['k' => 'cpc', 'g' => -$L($c['cpc'], $p['cpc'])]];
            if ($roasGoal && $hasValue && $p['value'] > 0) {
                $parts[] = ['k' => 'aov', 'g' => $L($c['aov'], $p['aov'])];
            }
            $gTot = array_sum(array_column($parts, 'g'));
            $say = function (array $part) use ($c, $p, $moneys, $pcts, $many): string {
                $up = $part['g'] > 0;
                [$now, $was] = $part['k'] === 'cvr' ? $pcts($c['cvr'], $p['cvr']) : $moneys($c[$part['k']], $p[$part['k']]);

                return match ($part['k']) {
                    'cvr' => ($up ? 'more of the clicks turned into ' : 'fewer of the clicks turned into ') . $many
                        . ' (' . $now . ' of clicks, against ' . $was . ' before)',
                    'cpc' => ($up ? 'clicks got cheaper' : 'clicks cost more') . ' (' . $now . ' each, against ' . $was . ' before)',
                    default => ($up ? 'each sale was worth more' : 'each sale was worth less') . ' (' . $now . ' on average, against ' . $was . ' before)',
                };
            };
            $sorted = $parts;
            usort($sorted, static fn (array $a, array $b): int => abs($b['g']) <=> abs($a['g']));
            $effName = $roasGoal ? 'Return on ad spend' : 'Cost per ' . $one;
            $sign = static fn (float $v): int => $v <=> 0.0;
            if ($eff['real'] && abs($gTot) >= 0.03) {
                $main = $sorted[0];
                foreach ($sorted as $part) {
                    if ($sign($part['g']) === $sign($gTot) && abs($part['g']) >= 0.02) {
                        $main = $part;
                        break;
                    }
                }
                $moved = $roasGoal ? ($gTot > 0 ? 'rose' : 'fell') : ($gTot > 0 ? 'fell' : 'rose');
                $s = $effName . ' ' . $moved . ' mainly because ' . $say($main) . '.';
                foreach ($sorted as $part) {
                    if ($part !== $main && $sign($part['g']) === $sign($gTot) && abs($part['g']) >= 0.04) {
                        $s .= ($gTot > 0 ? ' It also helped that ' : ' On top of that, ') . $say($part) . '.';
                        break;
                    }
                }
                foreach ($sorted as $part) {
                    if ($part !== $main && $sign($part['g']) !== $sign($gTot) && abs($part['g']) >= 0.04) {
                        $s .= ' That ' . ($gTot > 0 ? 'outweighed the fact that ' : 'more than undid the fact that ') . $say($part) . '.';
                        break;
                    }
                }
                $why[] = $s;
            } elseif (!$roasGoal || $previousRevenueVerified) {
                // Every part that moved 6% or more is named, each marked when
                // its own test could not tell it from chance; "stayed close"
                // only when none did.
                $big = array_values(array_filter($sorted, static fn (array $part): bool => abs($part['g']) >= 0.06));
                $named = fn (array $part): string => $say($part)
                    . ($M[$part['k']]['real'] ? '' : ', ' . self::doubtful($M[$part['k']]));
                $ups = array_values(array_filter($big, static fn (array $part): bool => $part['g'] > 0));
                $downs = array_values(array_filter($big, static fn (array $part): bool => $part['g'] < 0));
                if ($big === []) {
                    $why[] = 'Click prices and conversion rates stayed close to ' . $vsShort
                        . ($this->pending ? ', going by the ' . $many . ' expected' : '') . '.';
                } elseif ($eff['direction'] === 0 && $ups !== [] && $downs !== []) {
                    $why[] = $effName . ' held because two changes cancelled out: ' . $named($ups[0]) . ', while ' . $named($downs[0]) . '.';
                } else {
                    $effPct = $eff['change_pct'];
                    $why[] = $effName . ($eff['direction'] === 0 || $effPct === null ? ' held'
                        : ' ' . ($effPct > 0 ? 'rose ' : 'fell ') . $whole($effPct) . '%'
                            . ($chance($eff) ? ', ' . self::doubtful($eff) : ''))
                        . ': ' . implode('; ', array_map($named, $big)) . '.';
                }
            }
            if ($conv['real'] && $M['cost']['change_pct'] !== null) {
                // Spend is a cause only when it moved the same way as conversions;
                // otherwise the cost of each conversion is what moved them.
                $cpaP = $M['cpa']['change_pct'] ?? 0.0;
                $costDir = $M['cost']['direction'];
                $costPct = $M['cost']['change_pct'];
                $s = $Many . ' ' . ($conv['direction'] > 0 ? 'rose' : 'fell') . ' ' . $whole((float) $conv['change_pct']) . '%';
                $each = 'each ' . $one . ' cost ' . $whole($cpaP) . '% ' . ($cpaP < 0 ? 'less' : 'more');
                if ($costDir === $conv['direction']) {
                    $s .= ' because spend ' . ($costDir > 0 ? 'rose ' : 'fell ') . $whole($costPct) . '%';
                    if (abs($cpaP) >= 0.03) {
                        $s .= ($sign(-$cpaP) === $conv['direction'] ? ' and ' : ', while ') . $each;
                    }
                } else {
                    $s .= (abs($cpaP) >= 0.03 ? ' as ' . $each . ',' : '')
                        . ($costDir === 0 ? ' with spend steady' : ' despite a ' . $whole($costPct) . '% ' . ($costDir > 0 ? 'rise' : 'fall') . ' in spend');
                }
                $why[] = $s . '.';
            }
        }

        // An absent row is only zero when its window's breakdown is complete.
        $previousCampaignsCut = $o['campaigns_truncated']['previous'] ?? false;
        $campaignsCut = $previousCampaignsCut || ($o['campaigns_truncated']['current'] ?? false);
        $withBefore = array_filter($camps, static fn (array $cp): bool => $cp['p'] !== null);
        if ($ok && !$campaignsCut && count($camps) >= 2 && $withBefore !== []) {
            $dConv = $c['conv'] - $p['conv'];
            if ($conv['real'] && abs($dConv) >= 2) {
                $top = null;
                foreach ($camps as $cp) {
                    $d = $cp['c']['conv'] - ($cp['p']['conv'] ?? 0.0);
                    if (($d <=> 0) === ($dConv <=> 0) && ($top === null || abs($d) > abs($top['d']))) {
                        $top = ['cp' => $cp, 'd' => $d];
                    }
                }
                if ($top !== null && abs($top['d']) >= abs($dConv) * 0.4) {
                    $all = abs($top['d']) >= abs($dConv);
                    $why[] = $top['cp']['name'] . ' accounts for '
                        . ($all ? 'all' : ClientReportFormat::count(abs($top['d'])) . ' of the ' . ClientReportFormat::count(abs($dConv)))
                        . ' ' . ($dConv > 0 ? 'extra' : 'missing') . ' ' . $many
                        . ($all ? ' (' . ($top['d'] > 0 ? '+' : '-') . ClientReportFormat::count(abs($top['d'])) . ')' : '') . '.';
                }
            }
            $shift = null;
            foreach ($camps as $cp) {
                $s1 = $c['cost'] > 0 ? $cp['c']['cost'] / $c['cost'] : 0.0;
                $s0 = $p['cost'] > 0 && $cp['p'] !== null ? $cp['p']['cost'] / $p['cost'] : 0.0;
                if ($shift === null || abs($s1 - $s0) > abs($shift['d'])) {
                    $shift = ['cp' => $cp, 's1' => $s1, 's0' => $s0, 'd' => $s1 - $s0];
                }
            }
            // Campaign rows are what was recorded, so they are set against the
            // account's recorded cost per conversion, not the expected one.
            $acctCpa = $seen['cpa'];
            $shiftReadable = $shift !== null && $shift['d'] >= 0.08 && $shift['cp']['c']['cpa'] !== null;
            if ($shiftReadable && $acctCpa !== null && $seen['conv'] >= 5) {
                $its = $shift['cp']['c']['cpa'];
                $cheaper = $its < $acctCpa * 0.9;
                $dearer = $its > $acctCpa * 1.1;
                if ($cheaper || $dearer) {
                    [$itsText, $averageText] = $moneys($its, $acctCpa);
                    $why[] = 'Spend moved toward ' . $shift['cp']['name'] . ' (' . $whole($shift['s1']) . '% of spend, against ' . $whole($shift['s0']) . '% before), which '
                        . ($cheaper ? 'brings ' . $many . ' at ' . $itsText . ', below' : 'costs ' . $itsText . ' per ' . $one . ', above')
                        . ' the ' . $averageText . ' average' . ($this->pending ? ' so far' : '') . '.';
                }
            }
            $fresh = array_values(array_filter($camps, static fn (array $cp): bool => $cp['p'] === null && $cp['c']['cost'] > 0 && $cp['c']['cost'] >= $c['cost'] * 0.03));
            if ($fresh !== []) {
                $why[] = 'New this period: ' . implode('; ', array_map(
                    fn (array $cp): string => $cp['name'] . ' (' . $money($cp['c']['cost']) . ', ' . $this->counted($cp['c']['conv']) . ')',
                    array_slice($fresh, 0, 3)
                )) . '.';
            }
            $gone = array_values(array_filter($camps, static fn (array $cp): bool => $cp['p'] !== null && $cp['c']['cost'] <= 0 && $cp['c']['clicks'] <= 0 && $cp['c']['conv'] <= 0 && $p['cost'] > 0 && $cp['p']['cost'] >= $p['cost'] * 0.03));
            if ($gone !== []) {
                $why[] = 'No longer running: ' . implode(', ', array_column(array_slice($gone, 0, 3), 'name')) . '.';
            }
        }

        // Checks inside the window: a run of days with spend and nothing recorded, and a trend between its halves.
        $gap = null;
        $trend = null;
        // Only days whose sales are in (COMPLETE or more arrived): a recent day
        // with spend and no sales yet is late sales, not a tracking gap.
        $isSettled = static fn (array $d): bool => self::share($d['arrived'] ?? null) >= self::COMPLETE;
        $settled = array_values(array_filter($days, $isSettled));
        $series = array_map(static fn (array $d): array => ['date' => (string) $d['date']]
            + self::derive($d, $currentRevenueVerified), $settled);
        if (count($series) >= 7 && $c['conv'] > 0) {
            $runs = [];
            $run = [];
            // The last day of a window so far is not over: its conversions may still come.
            $unfinishedLast = !empty($o['to_date']) && count($settled) === count($days);
            foreach ($unfinishedLast ? array_slice($series, 0, -1) : $series as $d) {
                if ($d['conv'] <= 0 && $d['cost'] > 0) {
                    $run[] = $d;
                } else {
                    if ($run !== []) {
                        $runs[] = $run;
                    }
                    $run = [];
                }
            }
            if ($run !== []) {
                $runs[] = $run;
            }
            $allSettled = count($settled) === count($days);
            $settledCost = $allSettled ? $c['cost'] : array_sum(array_column($series, 'cost'));
            $settledConv = $allSettled ? $c['conv'] : array_sum(array_column($series, 'conv'));
            foreach ($runs as $r) {
                $rc = array_sum(array_column($r, 'cost'));
                $perUnit = $settledCost - $rc > 0 ? $settledConv / ($settledCost - $rc) : 0.0;
                $expected = $rc * $perUnit;
                if (count($r) >= 2 && $expected >= 4.6 && ($gap === null || $expected > $gap['expected'])) {
                    $gap = ['from' => $r[0]['date'], 'to' => $r[count($r) - 1]['date'], 'days' => count($r), 'cost' => $rc, 'expected' => $expected];
                }
            }
            $n = count($series);
            if ($n >= 10 && $gap === null) {
                $h = intdiv($n, 2);
                $sum = static function (array $part): array {
                    $t = ['cost' => 0.0, 'clicks' => 0.0, 'conv' => 0.0, 'value' => 0.0];
                    foreach ($part as $d) {
                        foreach ($t as $k => $_) {
                            $t[$k] += $d[$k];
                        }
                    }

                    return $t;
                };
                $A = $sum(array_slice($series, 0, $h));
                $B = $sum(array_slice($series, $n - $h));
                if ($A['conv'] >= 5 && $B['conv'] >= 5 && $A['cost'] > 0 && $B['cost'] > 0) {
                    $mid = $series[$h]['date'];
                    if ($roasGoal && $A['value'] > 0 && $B['value'] > 0) {
                        $ra = $A['value'] / $A['cost'];
                        $rb = $B['value'] / $B['cost'];
                        $z2 = self::z($rb, $ra, $B['conv'], $A['conv'], 2);
                        if (abs($rb / $ra - 1) >= 0.15 && $z2 !== null && abs($z2) >= 1.96) {
                            $trend = ['metric' => 'roas', 'first' => $ra, 'second' => $rb, 'worse' => $rb < $ra, 'from' => $mid];
                        }
                    } elseif (!$roasGoal) {
                        $ca = $A['cost'] / $A['conv'];
                        $cb = $B['cost'] / $B['conv'];
                        $z = self::z($B['conv'] / $B['cost'], $A['conv'] / $A['cost'], $B['conv'], $A['conv']);
                        if (abs($cb / $ca - 1) >= 0.15 && $z !== null && abs($z) >= 1.96) {
                            $trend = ['metric' => 'cpa', 'first' => $ca, 'second' => $cb, 'worse' => $cb > $ca, 'from' => $mid];
                        }
                    }
                }
            }
        }
        if ($gap !== null) {
            $exCost = $c['cost'] - $gap['cost'];
            $s = 'Over ' . ClientReportFormat::span($gap['from'], $gap['to']) . ', ' . $money($gap['cost']) . ' was spent with no ' . $many
                . ' recorded, when the rest of the period points to about ' . ClientReportFormat::count($gap['expected'])
                . '. A run like that is more likely a tracking problem than bad luck.';
            if ($goal === 'cpa' && $c['conv'] > 0) {
                [$without, $was] = $moneys($exCost / $c['conv'], $ok ? $p['cpa'] : null);
                $s .= ' Leave those days out and each ' . $one . ' cost ' . $without
                    . ($ok && $p['cpa'] !== null ? ', against ' . $was . ' before.' : '.');
            } elseif ($roasGoal && $exCost > 0) {
                [$without, $was] = $xs($c['value'] / $exCost, $ok ? $p['roas'] : null);
                $s .= ' Leave those days out and the return was ' . $without
                    . ($ok && $p['roas'] !== null ? ', against ' . $was . ' before.' : '.');
            }
            $warn[] = $s;
            $convLead = !$ok || ($conv['change_pct'] === null && !$conv['new']) ? ucfirst($this->counted($c['conv']))
                : ($conv['direction'] === 0 ? 'Steady ' . $many
                    : $Many . ($conv['direction'] > 0 ? ' up ' : ' down ') . ($conv['new'] ? 'from none' : $whole((float) $conv['change_pct']) . '%')
                        . ($chance($conv) ? ' (' . $conv['doubt'] . ')' : ''));
            $headline = $convLead . ', but ' . $gap['days'] . ' days recorded none.';
            array_unshift($why, 'Part of any change comes from the ' . $gap['days'] . ' days with no ' . $many . ' recorded, set out below.');
        }
        if ($trend !== null) {
            $isRoas = $trend['metric'] === 'roas';
            [$first, $second] = $isRoas ? $xs($trend['first'], $trend['second']) : $moneys($trend['first'], $trend['second']);
            $warn[] = ($isRoas ? 'Return on ad spend ' : 'Cost per ' . $one . ' ') . ($trend['worse'] ? 'got worse' : 'improved')
                . ' through the period: ' . $first . ' in the first half, ' . $second . ' in the second.';
        }

        if ($this->pending) {
            $notIn = [];
            if ($shareNow < self::COMPLETE) {
                $notIn[] = 'about ' . $whole($shareNow) . '% of the sales expected from clicks in ' . $curLabel
                    . ' have arrived';
            }
            if ($ok && $prevLabel !== null && $shareBefore < self::COMPLETE) {
                $notIn[] = 'about ' . $whole($shareBefore) . '% of those from ' . $prevLabel;
            }
            array_unshift($warn, 'Sales still come in after the click: going by how this account\'s sales have arrived before, '
                . implode(', and ', $notIn) . '. The figures for ' . $many . ($hasValue ? ' and revenue' : '')
                . ' are read at what they are expected to reach, and no change in them, and no campaign,'
                . ' is called better or worse until '
                . $whole(self::COMPLETE) . '% are in.');
        }

        foreach (['other_currencies' => 'Current period', 'previous_other_currencies' => 'Comparison period'] as $key => $label) {
            $others = array_map(static fn (array $row): array => ['currency' => $row['currency'],
                'conversions' => (int) $row['conversions'], 'amount' => (string) $row['amount']], $o[$key] ?? []);
            if (ClickCurrencies::hasMoney($others)) {
                $warn[] = $label . ': Not all revenue is in ' . $f->currency() . '. The selected traffic also recorded '
                    . RevenueCurrencies::list($others) . '. Revenue figures for this period are unavailable.';
            }
        }

        if ($campaignsCut) {
            $warn[] = 'The totals include all campaigns. The campaign breakdown is incomplete, so changes are compared across the account only.';
        }

        $next = $this->nextSteps($c, $p, $ok, $M, $camps, $gap, $trend, $goal, $cur);

        $figures = [];
        foreach ($keys as $k) {
            $m = $M[$k];
            $held = $m['pending'];
            // A figure called steady may read the same as before; one called a change may not.
            [$valueText, $previousText] = !$ok ? [$this->value($k, $m['value']), null]
                : ($m['direction'] !== 0 ? $this->valuePair($k, $m['value'], $m['previous']) : [$this->value($k, $m['value']), $this->value($k, $m['previous'])]);
            $recordedText = $this->value($k, $seen[$k]);
            $figures[] = [
                'metric' => $k,
                'label' => $this->label($k),
                'value' => $m['value'],
                'not_final' => $held,
                'recorded' => $held ? $seen[$k] : $m['value'],
                'previous' => $ok ? $m['previous'] : null,
                'change_pct' => $m['change_pct'] === null ? null : round($m['change_pct'] * 100, 1),
                'change' => $ok ? ($m['change_pct'] === null && !$m['new'] ? null : ($m['direction'] === 0 ? 'steady' : ClientReportFormat::change($m['change_pct'], $m['new']))) : null,
                'could_be_chance' => $ok && $m['direction'] !== 0 && !$m['real'] && !$held,
                'better' => $ok && $m['real'] && $m['better'] !== 0 ? $m['better'] > 0 : null,
                'value_text' => $held
                    ? ($recordedText === $valueText ? '' : 'about ' . $valueText . ' expected, ') . $recordedText . ' so far'
                    : $valueText,
                'previous_text' => $previousText,
            ];
        }

        $listed = array_values(array_filter($camps, static fn (array $cp): bool => $cp['c']['cost'] > 0 || $cp['c']['conv'] > 0 || $cp['c']['clicks'] > 0));
        $rows = array_map(fn (array $cp): array => [
            'aff_campaign_id' => $cp['id'],
            'name' => $cp['name'],
            'total_cost' => $cp['c']['cost'],
            'total_clicks' => (int) round($cp['c']['clicks']),
            'total_leads' => (int) round($cp['c']['conv']),
            'total_income' => $cp['c']['value'],
            'cpa' => $cp['c']['cpa'],
            'roas' => $cp['c']['roas'],
            'previous_cost' => !$ok ? null : ($cp['p']['cost'] ?? ($previousCampaignsCut ? null : 0.0)),
            'previous_leads' => !$ok ? null : (isset($cp['p']) ? (int) round($cp['p']['conv']) : ($previousCampaignsCut ? null : 0)),
            'text' => $cp['name'] . ': ' . $money($cp['c']['cost']) . ' spent, ' . $this->counted($cp['c']['conv'])
                . ($roasGoal ? ', ' . $x($cp['c']['roas']) . ' return' : ($cp['c']['cpa'] !== null ? ', ' . $money($cp['c']['cpa']) . ' each' : '')),
        ], array_slice($listed, 0, self::CAMPAIGN_ROWS));

        return [
            'headline' => $headline,
            'what_happened' => $happened,
            'why' => $why,
            'worth_knowing' => $warn,
            'next_steps' => $next,
            'figures' => $figures,
            'campaigns' => $rows,
            'more_campaigns' => max(0, count($listed) - self::CAMPAIGN_ROWS),
            'compared' => $ok,
            'recorded' => $seen['cost'] != 0 || $seen['clicks'] > 0 || $seen['conv'] != 0 || $seen['value'] != 0,
            'currency' => $f->currency(),
            'goal' => $goal,
            'goal_set' => $this->goal !== '',
            'target' => $this->target,
            'conversion_word' => $one,
            'period_label' => $curLabel,
            'previous_label' => $ok ? $prevLabel : null,
            'clicks_counted' => $counted,
            'basis' => $counted === 'real'
                ? 'Counts real clicks only, as your other reports do: clicks Prosper202 filtered out'
                    . ' (bots, repeats, your own) and their cost are left out.'
                : 'Counts every click recorded, filtered ones and their cost included.',
            'late_sales' => [
                'share_arrived' => round($shareNow, 3),
                'previous_share_arrived' => $ok ? round($shareBefore, 3) : null,
                'complete' => !$this->pending,
                'threshold' => self::COMPLETE,
            ],
            'tracking_gap' => $gap === null ? null : [
                'from' => $gap['from'], 'to' => $gap['to'], 'days' => $gap['days'],
                'cost' => round($gap['cost'], 2), 'expected_conversions' => round($gap['expected'], 1),
            ],
            'trend' => $trend === null ? null : [
                'metric' => $trend['metric'], 'first_half' => round($trend['first'], 4), 'second_half' => round($trend['second'], 4),
                'worse' => $trend['worse'], 'second_half_from' => $trend['from'],
            ],
        ];
    }

    /**
     * Every rule that applies, scored, and the best three: a tracking gap
     * first, then a campaign losing money against the rest, a fall in
     * conversion rate, a trend, held budgets, a campaign to grow, prices,
     * the sale's value, room under target, and three standing habits.
     *
     * @return list<array{id: string, title: string, why: string}>
     */
    private function nextSteps(array $c, ?array $p, bool $ok, array $M, array $camps, ?array $gap, ?array $trend, string $goal, array $cur): array
    {
        $f = $this->f;
        $one = $this->one;
        $many = $this->many;
        $money = static fn (?float $x): string => $f->money($x);
        $x = static fn (?float $v): string => ClientReportFormat::times($v);
        $whole = static fn (float $fraction): string => ClientReportFormat::wholePercent($fraction);
        // Two figures said side by side: "A, against B" with A and B as pairs.
        $moneys = static fn (?float $a, ?float $b, string $between): string => implode($between, $f->moneyPair($a, $b));
        $xs = static fn (?float $a, ?float $b, string $between): string => implode($between, ClientReportFormat::timesPair($a, $b));
        $pcts = static fn (?float $a, ?float $b, string $between): string => implode($between, ClientReportFormat::percentPair($a, $b));
        $roasGoal = $goal === 'roas';
        $acts = [];
        $push = static function (float $score, string $id, string $title, string $why) use (&$acts): void {
            $acts[] = ['score' => $score, 'id' => $id, 'title' => $title, 'why' => $why];
        };

        if ($gap !== null) {
            $push(100, 'tracking_gap', 'Check conversion tracking for ' . ClientReportFormat::span($gap['from'], $gap['to']),
                $gap['days'] . ' days in a row spent ' . $money($gap['cost']) . ' with no ' . $many . '. Send a test conversion through the pixel or postback, and compare with the '
                . $many . ' your own system recorded on those days.');
        }
        if ($c['cost'] > 0 && $c['conv'] <= 0) {
            $push(95, 'none_recorded', 'Check that ' . $many . ' are being recorded',
                $money($c['cost']) . ' was spent with none recorded. Before changing anything else, send a test ' . $one . ' and confirm it reaches Prosper202.');
        }

        // Each campaign against the rest of the account (CampaignVerdicts):
        // a verdict needs the gap called after allowing for every campaign
        // compared, and its shrunk size past the threshold. Not on a window
        // whose late sales are still to come, where a campaign that sells
        // slowly reads worse than it is.
        [$loser, $winner, $compared] = $this->pending ? [null, null, 0] : $this->campaignVerdicts($c, $camps, $roasGoal);
        $chanceLine = ' A gap this wide would turn up by chance less than 1 time in 20'
            . ($compared > 1 ? ', allowing for the ' . $compared . ' campaigns compared.' : '.');
        if ($loser !== null) {
            $cp = $loser['cp'];
            $t = $cp['c'];
            $move = round($t['cost'] / 3 / 10) * 10;
            $days = ClientReportFormat::days($cur['from'], $cur['to']);
            $per = $days >= 28 && $days <= 31 ? 'a month' : ($days === 7 ? 'a week' : ($days === 1 ? 'a day' : 'every ' . $days . ' days'));
            $why = $t['conv'] <= 0
                ? 'It spent ' . $money($t['cost']) . ' with no ' . $many . ', when the rest of the account would have brought about '
                    . ClientReportFormat::count($t['cost'] * ($c['conv'] - $t['conv']) / ($c['cost'] - $t['cost'])) . ' for that money.'
                : ($roasGoal
                    ? 'It returned ' . implode(' on ' . $money($t['cost']) . ', against ', ClientReportFormat::timesPair($t['roas'], $loser['r0'])) . ' for the rest of the account.'
                    : 'It brought ' . $this->counted($t['conv']) . ' at ' . $moneys($t['cpa'], 1 / $loser['r0'], ' each, against ') . ' for the rest of the account.')
                . $chanceLine
                . ($move > 0
                    ? ' Moving ' . $money($move) . ' ' . $per . ' to stronger campaigns should lift results at the same spend.'
                    : '');
            $push(70 + min(20, $loser['excess'] / max(1, $c['cost']) * 100), 'cut_campaign',
                $t['conv'] <= 0 ? 'Pause or rebuild ' . $cp['name'] : 'Cut the budget for ' . $cp['name'] . ' by about a third', $why);
        }
        if ($winner !== null && ($loser === null || $winner['cp']['name'] !== $loser['cp']['name'])) {
            $t = $winner['cp']['c'];
            $push(60, 'grow_campaign', 'Give ' . $winner['cp']['name'] . ' more budget',
                ($roasGoal
                    ? 'It returned ' . $xs($t['roas'], $winner['r0'], ', against ') . ' for the rest.'
                    : 'It brought ' . $many . ' at ' . $moneys($t['cpa'], 1 / $winner['r0'], ', against ') . ' for the rest.')
                . $chanceLine . ' Raise its budget 15 to 20% if budget is what holds it back, then check its '
                . ($roasGoal ? 'return' : 'cost per ' . $one)
                . ' after a week. Results usually ease a little as a campaign grows.');
        }
        if ($ok && $gap === null && isset($M['cvr']) && $M['cvr']['real'] && $M['cvr']['change_pct'] !== null && $M['cvr']['change_pct'] <= -0.1) {
            $push(65, 'landing_page', 'Check the landing page and the offer',
                'Conversion rate fell from ' . $pcts($p['cvr'], $c['cvr'], ' to ') . '. Look for page changes, slow loading, a broken form or a changed offer around the start of the period.');
        }
        if ($ok && isset($M['cpc']) && $M['cpc']['real'] && $M['cpc']['change_pct'] !== null && $M['cpc']['change_pct'] >= 0.12) {
            $push(42, 'click_prices', 'Review bids and click prices',
                'Clicks cost ' . $whole($M['cpc']['change_pct']) . '% more. Check bid targets, lost impression share and new competitors; seasonal peaks raise prices for everyone.');
        }
        $costPct = $M['cost']['change_pct'];
        $conv = $M['conv'];
        // Only when conversions rose by under half as much as spend, as
        // measured: a rise too small to call is still a rise.
        if ($ok && $costPct !== null && $costPct >= 0.15 && !$conv['new'] && $conv['change_pct'] !== null && $conv['change_pct'] < $costPct * 0.5) {
            $convPct = $conv['change_pct'];
            $push(55, 'hold_budgets', 'Hold budgets until the extra spend proves itself',
                'Spend rose ' . $whole($costPct) . '% but ' . $many . ' '
                . ($conv['direction'] === 0 ? 'were about the same'
                    : ($conv['direction'] > 0 ? 'rose only ' : 'fell ') . $whole($convPct) . '%'
                        . ($conv['real'] ? '' : ', ' . self::doubtful($conv)))
                . '. Keep budgets where they are for two weeks and move money only to campaigns that beat the average.');
        }
        if ($trend !== null && $trend['worse']) {
            $isRoas = $trend['metric'] === 'roas';
            $push(58, 'find_change', 'Find what changed around ' . ClientReportFormat::day($trend['from']),
                ($isRoas ? 'Return on ad spend went from ' . $xs($trend['first'], $trend['second'], ' to ')
                    : 'Cost per ' . $one . ' went from ' . $moneys($trend['first'], $trend['second'], ' to '))
                . ' between the two halves of the period. Look for budget, bid, targeting or landing page changes made that week.');
        }
        if ($winner === null && $this->target !== null) {
            if (!$roasGoal && $c['cpa'] !== null && $c['cpa'] <= $this->target * 0.85) {
                $push(35, 'room_to_grow', 'Spend a little more while cost per ' . $one . ' is under target',
                    'At ' . $moneys($c['cpa'], $this->target, ' against a ') . ' target there is room to grow. Raise budgets 10 to 20% on the campaigns under target and watch the next two weeks.');
            }
            if ($roasGoal && $c['roas'] !== null && $c['roas'] >= $this->target * 1.15) {
                $push(35, 'room_to_grow', 'Spend a little more while the return is above target',
                    'At ' . $xs($c['roas'], $this->target, ' against a ') . ' target there is room to grow. Raise budgets 10 to 20% on the best campaigns and watch the next two weeks.');
            }
        }
        if ($ok && isset($M['aov']) && $M['aov']['real'] && $M['aov']['change_pct'] !== null && $M['aov']['change_pct'] <= -0.1) {
            $push(38, 'order_value', 'Look at what people are buying',
                'The average order fell from ' . $moneys($p['aov'], $c['aov'], ' to ') . '. Check discount codes, the product mix and which products the ads promote.');
        }
        $push(8, 'test_page', 'Test one new landing page or offer',
            'Run it against the current page for at least two weeks, with half the traffic each, and keep whichever brings '
            . ($roasGoal ? 'more revenue per click.' : 'more ' . $many . ' per click.'));
        $push(6, 'review_placements', 'Review where the ads ran',
            'Go through the keywords, placements and audiences from this period and exclude the ones that spent without results.');
        $push(4, 'review_date', 'Agree the next review date',
            'Same report, same measures, at the end of the next period, so the trend is easy to read.');

        usort($acts, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);

        return array_map(
            static fn (array $a): array => ['id' => $a['id'], 'title' => $a['title'], 'why' => $a['why']],
            array_slice($acts, 0, self::NEXT_STEPS)
        );
    }

    /**
     * The campaign to cut and the one to grow, each against the rest of the
     * account, and how many campaigns were compared. Every campaign with 5%
     * or more of the spend is compared, and a gap is called by Holm's
     * procedure over all of them (CampaignVerdicts), so a report calls a
     * campaign that converts like the rest less than 1 time in 20 however
     * many it compares. A called gap is a verdict when it is wide enough to
     * act on: a return or conversions per unit of spend under 77% of the
     * rest's to cut, over 125% (on 5 conversions or more) to grow. A
     * campaign on target is never cut.
     *
     * @return array{0: ?array, 1: ?array, 2: int}
     */
    private function campaignVerdicts(array $c, array $camps, bool $roasGoal): array
    {
        if (count($camps) < 2 || !($c['cost'] > 0) || !($roasGoal ? $c['value'] > 0 : $c['conv'] > 0)) {
            return [null, null, 0];
        }
        $rate = static fn (array $t): ?float => $t['cost'] > 0 ? ($roasGoal ? $t['value'] : $t['conv']) / $t['cost'] : null;
        $eligible = [];
        foreach ($camps as $i => $cp) {
            if ($cp['c']['cost'] > 0 && $cp['c']['cost'] >= $c['cost'] * 0.05) {
                $eligible[$i] = $cp['c'];
            }
        }
        $byPosition = array_values($eligible);
        $position = array_flip(array_keys($eligible));
        $tested = [];
        foreach ($eligible as $i => $t) {
            $cp = $camps[$i];
            $rest = ['cost' => $c['cost'] - $t['cost'], 'conv' => $c['conv'] - $t['conv'], 'value' => $c['value'] - $t['value']];
            if (!($rest['cost'] > 0) || !($rest['conv'] > 0) || ($roasGoal && !($rest['value'] > 0))) {
                continue;
            }
            $a = (int) round(max(0.0, $t['conv']));
            $b = (int) round($rest['conv']);
            if ($roasGoal && $t['value'] > 0 && $a >= self::ROAS_MIN_SALES) {
                $spread = $this->saleSpread ?? self::revenueSpread($byPosition, $position[$i]);
                // Revenue: the log ratio of the returns, its noise that of the
                // sales behind each times the spread of a sale's value
                // ($spread, 1 + its squared coefficient of variation), and the
                // log's second-order bias ($spread / 2 per sale) taken back out.
                // Each side's sales are the fewer of those seen and those its
                // share of spend would bring: a count high by chance does not
                // narrow its own test.
                $share = $t['cost'] / ($t['cost'] + $rest['cost']);
                $a0 = min($a, ($a + $b) * $share);
                $b0 = min($b, ($a + $b) * (1 - $share));
                $theta = log($rate($t) / $rate($rest)) + $spread / 2 * (1 / $a0 - 1 / $b0);
                $p = CampaignVerdicts::normalTwoSided($theta / sqrt($spread * (1 / $a0 + 1 / $b0)));
            } elseif (!$roasGoal || $a < self::ROAS_MIN_SALES) {
                // (On return, a campaign with fewer than ROAS_MIN_SALES sales is
                // judged on its count of them: the log of a sum of one or two
                // sale values has a tail no normal test covers.)
                // Conversions per unit of spend: given both sides' conversions,
                // the campaign's share of them is binomial in its share of spend.
                $theta = log((($a + 0.5) / $t['cost']) / (($b + 0.5) / $rest['cost']));
                $p = CampaignVerdicts::binomialTwoSided($a, $a + $b, $t['cost'] / ($t['cost'] + $rest['cost']));
            } else {
                continue; // sales with no revenue: a return of 0 that no count explains
            }
            $tested[$i] = ['cp' => $cp, 'rest' => $rest, 'theta' => $theta, 'p' => $p,
                'r1' => $rate($t), 'r0' => $rate($rest)];
        }
        if ($tested === []) {
            return [null, null, 0];
        }
        $called = CampaignVerdicts::holm(array_map(static fn (array $x): float => $x['p'], $tested));

        $loser = null;
        $winner = null;
        foreach ($tested as $i => $x) {
            if (!$called[$i]) {
                continue;
            }
            $t = $x['cp']['c'];
            $rest = $x['rest'];
            $ratio = exp($x['theta']);
            $onTarget = $this->target !== null && ($roasGoal ? $x['r1'] >= $this->target : $t['conv'] > 0 && $t['cost'] / $t['conv'] <= $this->target);
            if (!$onTarget && $ratio < 0.77 && $x['theta'] < 0) {
                $excess = $roasGoal ? $t['cost'] - $t['value'] / ($c['value'] / $c['cost']) : $t['cost'] - $t['conv'] * ($rest['cost'] / $rest['conv']);
                if ($loser === null || $excess > $loser['excess']) {
                    $loser = ['cp' => $x['cp'], 'excess' => $excess, 'r0' => $x['r0']];
                }
            }
            if ($t['conv'] >= 5 && $ratio > 1.25 && $x['theta'] > 0 && ($winner === null || $t['conv'] > $winner['cp']['c']['conv'])) {
                $winner = ['cp' => $x['cp'], 'r0' => $x['r0']];
            }
        }

        return [$loser, $winner, count($tested)];
    }

    /**
     * How much more a campaign's revenue varies than its count of sales,
     * per sale: 1 + the squared coefficient of variation of a sale's value,
     * which the totals cannot show. Read, for the campaign at $skip, from the
     * other campaigns compared, as a quasi-Poisson dispersion (Pearson's
     * statistic over its degrees of freedom: each one's revenue against its
     * spend at their return), so a campaign far from the rest does not widen
     * its own test; never under 2, a sale's value as varied as its mean.
     * Other campaigns that truly differ raise it, which only makes the test
     * more careful.
     *
     * @param list<array{cost: float, value: float, conv: float}> $tested
     */
    private static function revenueSpread(array $tested, int $skip): float
    {
        $cost = 0.0;
        $value = 0.0;
        $conv = 0.0;
        foreach ($tested as $i => $t) {
            if ($i !== $skip) {
                $cost += $t['cost'];
                $value += $t['value'];
                $conv += $t['conv'];
            }
        }
        $k = count($tested) - 1;
        if ($k < 2 || !($value > 0) || !($conv > 0)) {
            return 2.0;
        }
        $ret = $value / $cost;
        $perSale = $value / $conv;
        $x2 = 0.0;
        foreach ($tested as $i => $t) {
            if ($i !== $skip) {
                $expected = $t['cost'] * $ret;
                $x2 += ($t['value'] - $expected) ** 2 / ($expected * $perSale);
            }
        }

        return max(2.0, $x2 / ($k - 1));
    }
}
