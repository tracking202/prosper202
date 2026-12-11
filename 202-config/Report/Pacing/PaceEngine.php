<?php

declare(strict_types=1);

namespace Prosper202\Report\Pacing;

/**
 * The month-end pacing forecast's arithmetic. Its JavaScript reference engine
 * (tests/Report/Pacing/pace-engine-reference.js) states the same model line
 * for line, and PaceEngineParityTest runs both on the same days, the
 * simulated months included; a change to one is made to both.
 *
 * Days are whole days counted from 1970-01-01, as the reference counts them.
 * The month is today's. Today itself is never a row: its clicks are still
 * coming, so it is the first of the days left.
 */
final class PaceEngine
{
    /**
     * Each platform's budget rules, as the reference states them (checked against
     * each platform's own help pages, Dec 2026). `day` caps one day at that
     * many times the daily budget; `month` caps the month at that many times
     * it, or the days in the month times it (`days`).
     */
    public const array RULES = [
        'google' => [
            'label' => 'Google Ads',
            'day' => 2.0,
            'month' => 30.4,
            'note' => 'A day can spend up to 2 times the average daily budget, and a month up to 30.4 times it.'
                . ' Change the budget mid-month and the rest of the month is capped at the new daily budget'
                . ' times the days left.',
        ],
        'microsoft' => [
            'label' => 'Microsoft Ads',
            'day' => 2.0,
            'month' => 'days',
            'note' => 'A day usually spends less than 2 times the daily budget. A month is capped at the daily'
                . ' budget times the days in the month. Change it mid-month and the cap becomes spend so far'
                . ' plus the new daily budget times the days left.',
        ],
        'meta' => [
            'label' => 'Meta',
            'day' => 1.25,
            'month' => null,
            'note' => 'Meta’s developer docs say an ad set can spend up to 25% more than its daily budget on some'
                . ' days, and less on others. Ads Manager shows the allowance for your account under the budget'
                . ' field. No monthly cap is stated for daily budgets.',
        ],
        'none' => ['label' => 'Other', 'day' => null, 'month' => null, 'note' => 'No platform caps applied.'],
    ];

    /** Simulated rest-of-months. */
    public const int RUNS = 2000;

    /** Days of history the forecast reads, yesterday included. */
    public const int HISTORY_DAYS = 63;

    /** Days of spend the level, trend and day-to-day spread are fitted on. */
    public const int FIT_DAYS = 28;

    /** Days of spend and sales the conversion rate is read from. */
    public const int RATE_DAYS = 42;

    /** A lone day this many robust standard deviations off the fit is left out of it. */
    public const float OUTLIER = 3.5;

    private const float PHI = 0.92;

    /** The smoothing grid: how far a day's error moves the level, and the trend as a share of that. */
    private const array ALPHAS = [0.01, 0.016, 0.025, 0.04, 0.063, 0.1, 0.16, 0.25, 0.4, 0.63, 1.0];
    private const array BETAS = [0.0, 0.05, 0.15, 0.3];

    /** The prior weight of each trend share: no trend is as likely as any trend. */
    private const array BETA_PRIOR = [0.5, 0.5 / 3, 0.5 / 3, 0.5 / 3];

    private function __construct()
    {
    }

    /**
     * The forecast for today's month.
     *
     * Spend: the log of each day's spend over its weekday's share follows
     * exponential smoothing with a damped trend (spendFit()). Each simulated
     * month draws the smoothing (from the grid, by likelihood) and the
     * day-to-day spread (from its scaled inverse chi-square), then plays the
     * days out with that model's own errors, so the band is wide where the
     * history is short or the level wanders, and narrow where it is steady.
     * Days after `spendThrough` (spend data not yet complete) are simulated
     * with the days left, not read.
     *
     * Sales: per dollar, over the days whose spend is complete, each day's
     * sales those seen plus those still to come on its clicks (`toCome`), so a
     * recent day's late sales do not read as a lower rate. The month's sales
     * are those seen, those still to come (with their variance) and the
     * simulated ones on the spend still to come. Diminishing returns are read
     * only from `complete` days (most of their sales in).
     *
     * @param list<array{date: int, spend: float, conv: float, rev: ?float, complete?: bool,
     *        toCome?: float, toComeVar?: float, revToCome?: float}> $rows one per day, oldest first,
     *        every one before $today; toCome are the sales expected still to come on the day's clicks
     *        (default 0), complete whether at least 95% of its sales are in (default true)
     * @param bool $hasRev whether the history contains recorded revenue
     * @param int $today today, as a day number
     * @param array{budget?: ?float, target?: ?float, dailyBudget?: ?float, platform?: string,
     *        spendThrough?: ?int, runs?: int} $o spendThrough is the last day the spend is complete
     *        (yesterday when absent)
     * @return array<string, mixed> the reference's answer, its names kept; an uncapped limit is null
     *         where the reference has Infinity
     */
    public static function forecast(array $rows, bool $hasRev, int $today, array $o = []): array
    {
        if ($rows === []) {
            throw new \InvalidArgumentException('The forecast needs at least one day');
        }
        $platform = $o['platform'] ?? 'none';
        $rule = self::RULES[$platform] ?? self::RULES['none'];
        $runs = (int) ($o['runs'] ?? self::RUNS);
        if ($runs < 100) {
            throw new \InvalidArgumentException('The forecast needs at least 100 runs');
        }
        $last = $today - 1;
        foreach ($rows as $i => $row) {
            if ($row['date'] > $last || ($i > 0 && $row['date'] <= $rows[$i - 1]['date'])) {
                throw new \InvalidArgumentException('Days must be in order, one each, before today');
            }
            if (($row['toCome'] ?? 0.0) < 0 || ($row['toComeVar'] ?? 0.0) < 0 || ($row['revToCome'] ?? 0.0) < 0) {
                throw new \InvalidArgumentException('A day\'s sales and revenue still to come are not negative');
            }
        }
        $T = self::ymd($today);
        $dim = self::daysIn($T['y'], $T['m']);
        $monthStart = $today - ($T['day'] - 1);

        $filled = [];
        $byDate = [];
        foreach ($rows as $row) {
            $byDate[$row['date']] = $row;
        }
        $gaps = 0;
        $first = max($rows[0]['date'], $last - (self::HISTORY_DAYS - 1));
        for ($d = $first; $d <= $last; $d++) {
            if (isset($byDate[$d])) {
                $r = $byDate[$d];
                $filled[] = [
                    'date' => $d, 'spend' => (float) $r['spend'], 'conv' => (float) $r['conv'],
                    'rev' => $hasRev && ($r['rev'] ?? null) !== null ? (float) $r['rev'] : null,
                    'complete' => (bool) ($r['complete'] ?? true), 'toCome' => (float) ($r['toCome'] ?? 0.0),
                    'toComeVar' => (float) ($r['toComeVar'] ?? 0.0), 'revToCome' => (float) ($r['revToCome'] ?? 0.0),
                    'gap' => false,
                ];
            } else {
                $filled[] = [
                    'date' => $d, 'spend' => 0.0, 'conv' => 0.0, 'rev' => $hasRev ? 0.0 : null,
                    'complete' => true, 'toCome' => 0.0, 'toComeVar' => 0.0, 'revToCome' => 0.0, 'gap' => true,
                ];
                if ($d >= $monthStart) {
                    $gaps++;
                }
            }
        }
        $elapsed = $T['day'] - 1;
        $left = $dim - $elapsed;

        // The days whose spend is complete. With fewer than 7 of them in the
        // history there is nothing to fit on, so every day is read as it is.
        $through = isset($o['spendThrough']) ? min($last, (int) $o['spendThrough']) : $last;
        $coverageIgnored = false;
        if ($through < $first + 6) {
            $coverageIgnored = $through < $last;
            $through = $last;
        }
        $covered = array_values(array_filter($filled, static fn (array $r): bool => $r['date'] <= $through));
        $estimated = array_values(array_filter($filled, static fn (array $r): bool => $r['date'] > $through));

        $mtdSpend = 0.0;
        $mtdKnown = 0.0;
        $mtdConv = 0.0;
        $mtdToCome = 0.0;
        $mtdToComeVar = 0.0;
        $mtdRev = 0.0;
        $mtdRevToCome = 0.0;
        foreach ($filled as $r) {
            if ($r['date'] < $monthStart) {
                continue;
            }
            $mtdSpend += $r['spend'];
            if ($r['date'] <= $through) {
                $mtdKnown += $r['spend'];
            }
            $mtdConv += $r['conv'];
            $mtdToCome += $r['toCome'];
            $mtdToComeVar += $r['toComeVar'];
            $mtdRev += $r['rev'] ?? 0.0;
            $mtdRevToCome += $r['revToCome'];
        }
        $mtdRev = $hasRev ? $mtdRev : null;

        // Spend: the weekday pattern, then the robust fit, then the pattern
        // again with the days the fit left out put at the fit's value.
        $pat = self::weekdayPattern($covered);
        $fit = self::spendFit($covered, $through, $pat['f'], $pat['k']);
        if ($fit['outliers'] !== []) {
            $mended = $covered;
            foreach ($mended as $i => $r) {
                if (isset($fit['outliers'][$r['date']])) {
                    $mended[$i]['spend'] = $fit['outliers'][$r['date']];
                }
            }
            $pat = self::weekdayPattern($mended);
            $fit = self::spendFit($covered, $through, $pat['f'], $pat['k']);
        }
        $f = $pat['f'];
        $fv = $pat['v'] ?? [0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0];
        $last7 = array_slice($covered, -7);
        $pace7 = self::sum(array_column($last7, 'spend')) / count($last7);

        // Sales per dollar over the days whose spend is complete, each day's
        // sales those seen and those still to come on its clicks.
        $cw = [];
        foreach (array_slice($covered, -self::RATE_DAYS) as $r) {
            $cw[] = ['r' => $r, 'w' => 0.5 ** (($last - $r['date']) / 14)];
        }
        $A = 0.0;
        $B = 0.0;
        foreach ($cw as $x) {
            $A += $x['w'] * ($x['r']['conv'] + $x['r']['toCome']);
            $B += $x['w'] * $x['r']['spend'];
        }
        $rate = $B > 0 ? $A / $B : 0.0;
        $disp = 1.0;
        if ($rate > 0) {
            $chi = 0.0;
            $k = 0;
            foreach ($cw as $x) {
                $e = $x['r']['spend'] * $rate;
                if ($e > 0.5) {
                    $chi += ($x['r']['conv'] + $x['r']['toCome'] - $e) ** 2 / $e;
                    $k++;
                }
            }
            if ($k > 3) {
                $disp = min(10.0, max(1.0, $chi / ($k - 1)));
            }
        }
        $roas = null;
        if ($hasRev && $B > 0) {
            $earned = 0.0;
            foreach ($cw as $x) {
                $earned += $x['w'] * (($x['r']['rev'] ?? 0.0) + $x['r']['revToCome']);
            }
            if ($earned > 0) {
                $roas = $earned / $B;
            }
        }

        // The simulated days: those whose spend is not complete yet, then
        // the days left. Only days of this month add to its spend.
        // A day the spend data has not finished keeps what it recorded as a
        // floor: the hours still missing can only add to it.
        $recorded = [];
        foreach ($estimated as $r) {
            $recorded[$r['date']] = $r['spend'];
        }
        $fut = [];
        for ($d = $through + 1; $d <= $last + $left; $d++) {
            $fut[] = ['date' => $d, 'dow' => self::dow($d), 'h' => $d - $through, 'floor' => $recorded[$d] ?? null];
        }
        $daily = (float) ($o['dailyBudget'] ?? 0.0);
        $cap = $daily > 0 && $rule['day'] !== null ? $rule['day'] * $daily : INF;
        $monthTimes = $rule['month'] === 'days' ? (float) $dim : $rule['month'];
        $mcap = $daily > 0 && $monthTimes !== null ? $monthTimes * $daily : INF;

        $seed = 2166136261 ^ PaceRandom::uint32(PaceRandom::round($mtdKnown * 7)) ^ (($left << 9) & 0xFFFFFFFF);
        $R = new PaceRandom($seed & 0xFFFFFFFF);
        $nu = $fit['nu'];
        $simS = [];
        $simC = [];
        $simF = [];
        $simE = [];
        $cum = [];
        $capped = 0;
        $tcShape = $mtdToComeVar > $mtdToCome * 1.0001 && $mtdToCome > 0
            ? $mtdToCome * $mtdToCome / ($mtdToComeVar - $mtdToCome)
            : null;
        for ($k = 0; $k < $runs; $k++) {
            $one = ['l' => 0.0, 'b' => 0.0, 'alpha' => 0.0, 'beta' => 0.0, 'sigma' => 0.0];
            if ($fit['positive']) {
                $pick = $R->next();
                foreach ($fit['fits'] as $one) {
                    if ($pick <= $one['cum']) {
                        break;
                    }
                }
            }
            $sd = $one['sigma'] * sqrt($nu / (2 * self::gamma($R, $nu / 2)));
            // The weekday pattern is an estimate too: each run draws one.
            $fr = $f;
            $lg = 0.0;
            for ($w = 0; $w < 7; $w++) {
                $fr[$w] = $f[$w] * exp(sqrt($fv[$w]) * self::gauss($R));
                $lg += log($fr[$w]) - log($f[$w]);
            }
            for ($w = 0; $w < 7; $w++) {
                $fr[$w] /= exp($lg / 7);
            }
            $l = $one['l'];
            $b = $one['b'];
            if ($fit['positive']) {
                // The starting level is known only to sd / sqrt(cc): each run draws it.
                $shift = $sd / sqrt($one['cc']) * self::gauss($R);
                $l += $one['dl'] * $shift;
                $b += $one['db'] * $shift;
            }
            $tot = $mtdKnown;
            $est = 0.0;
            $hit = false;
            foreach ($fut as $day) {
                $e = $sd * self::gauss($R);
                $z = $l + self::PHI * $b + $e;
                $l = $l + self::PHI * $b + $one['alpha'] * $e;
                $b = self::PHI * $b + $one['beta'] * $e;
                if (!$fit['positive'] || ($fit['p0'] > 0 && $R->next() < $fit['p0'])) {
                    $s = 0.0;
                } else {
                    $s = exp($z) * $fr[$day['dow']];
                }
                if ($day['floor'] !== null) {
                    // A past day: what happened is not capped by today's budget.
                    $s = max($s, $day['floor']);
                } elseif ($s > $cap) {
                    $s = $cap;
                    $hit = true;
                }
                if ($day['date'] >= $monthStart) {
                    if ($day['floor'] === null && $tot + $s > $mcap) {
                        $s = max(0.0, $mcap - $tot);
                        $hit = true;
                    }
                    $tot += $s;
                    if ($day['date'] <= $last) {
                        $est += $s;
                    }
                }
                if ($day['date'] >= $today) {
                    $cum[$day['date']][$k] = $tot;
                }
            }
            if ($hit) {
                $capped++;
            }
            $simS[$k] = $tot;
            $simE[$k] = $est;
            $simF[$k] = $tot - $mtdKnown - $est;
            $r = $rate > 0 ? self::gamma($R, ($A + 0.5) / $disp) / ($B / $disp) : 0.0;
            $tc = 0.0;
            if ($mtdToCome > 0) {
                $tc = self::poisson($R, $tcShape !== null
                    ? self::gamma($R, $tcShape) * $mtdToCome / $tcShape
                    : $mtdToCome);
            }
            $simC[$k] = $mtdConv + $tc + self::poisson($R, $r * $simF[$k]);
        }
        $q = static fn (array $a): array => [
            'lo' => self::quant($a, 0.1),
            'mid' => self::quant($a, 0.5),
            'hi' => self::quant($a, 0.9),
        ];
        $spend = $q($simS);
        $conv = $q($simC);
        $estSpend = $estimated === [] ? 0.0 : self::sum($simE) / $runs;
        $path = [];
        foreach ($fut as $day) {
            if ($day['date'] >= $today) {
                $path[] = ['date' => $day['date']] + $q($cum[$day['date']]);
            }
        }
        $budget = ($o['budget'] ?? 0) > 0 ? (float) $o['budget'] : null;
        $target = ($o['target'] ?? 0) > 0 ? (float) $o['target'] : null;
        $pOver = null;
        if ($budget !== null) {
            $over = 0;
            foreach ($simS as $v) {
                if ($v > $budget * 1.0005) {
                    $over++;
                }
            }
            $pOver = $over / (float) $runs;
        }
        $cpa = $conv['mid'] > 0 ? $spend['mid'] / $conv['mid'] : null;

        // What the month has spent, the days not yet complete at their
        // expected spend, and the sales it has, those still to come included.
        $spentSoFar = $mtdKnown + $estSpend;
        $convSoFar = $mtdConv + $mtdToCome;
        $plan = ['left' => $left];
        if ($budget !== null) {
            $plan['remaining'] = $budget - $spentSoFar;
            $plan['perDay'] = $plan['remaining'] / $left;
            $plan['change'] = $pace7 > 0 ? $plan['perDay'] / $pace7 - 1 : null;
            $fm = 0.0;
            $days = array_values(array_filter($fut, static fn (array $d): bool => $d['date'] >= $today));
            foreach ($days as $day) {
                $fm += $f[$day['dow']];
            }
            $fm /= count($days);
            $plan['days'] = array_map(
                static fn (array $day): array => [
                    'date' => $day['date'],
                    'dow' => $day['dow'],
                    'spend' => max(0.0, $plan['perDay']) * $f[$day['dow']] / $fm,
                ],
                $days
            );
            if ($rule['day'] !== null) {
                $plan['dayCap'] = $rule['day'] * max(0.0, $plan['perDay']);
            }
            if ($platform === 'google' || $platform === 'microsoft') {
                $plan['monthCap'] = $spentSoFar + max(0.0, $plan['perDay']) * $left;
            }
        }
        if ($daily > 0) {
            $plan['util'] = $pace7 / $daily;
            $plan['limited'] = $plan['util'] >= 0.85;
        }

        // Diminishing returns, from days whose sales are in.
        $el = ['b' => 0.7, 'lo' => 0.5, 'hi' => 0.9, 'fromData' => false];
        $pts = array_values(array_filter(
            array_slice($covered, -self::RATE_DAYS),
            static fn (array $r): bool => $r['spend'] > 0 && $r['complete']
        ));
        if (count($pts) >= 10 && $rate > 0) {
            $xs2 = array_map(static fn (array $r): float => log($r['spend']), $pts);
            $ys2 = array_map(static fn (array $r): float => log($r['conv'] + 0.5), $pts);
            $mx = self::sum($xs2) / count($xs2);
            $ss = 0.0;
            foreach ($xs2 as $v) {
                $ss += ($v - $mx) ** 2;
            }
            $sdx = sqrt($ss / count($xs2));
            if ($sdx > 0.08) {
                $wf = self::wls($xs2, $ys2, array_fill(0, count($pts), 1.0));
                $pv = 1 / 0.04;
                $dv = $wf['seB'] > 0 ? 1 / $wf['seB'] ** 2 : 0.0;
                $bp = (0.7 * $pv + $wf['b'] * $dv) / ($pv + $dv);
                $sp = sqrt(1 / ($pv + $dv));
                $el = [
                    'b' => min(1.0, max(0.2, $bp)),
                    'lo' => min(1.0, max(0.15, $bp - 1.2816 * $sp)),
                    'hi' => min(1.0, max(0.25, $bp + 1.2816 * $sp)),
                    'fromData' => true,
                    'raw' => $wf['b'],
                ];
            }
        }
        $tgt = [];
        if ($target !== null && $rate > 0 && $pace7 > 0) {
            $s0 = $pace7;
            $c0 = $pace7 * $rate;
            $perDay = $plan['perDay'] ?? null;
            $monthCpa = static fn (float $s, float $b): float
                => ($spentSoFar + $left * $s) / ($convSoFar + $left * $c0 * ($s / $s0) ** $b);
            // The month's cost per sale is not monotonic in the daily spend:
            // after a bad start more spend lowers it, so the spends that meet
            // the target are an interval and solve() answers its upper end.
            // The grid reaches the budget's pace when that is above 3x.
            $lo = 0.3 * $s0;
            $hi = max(3 * $s0, $perDay !== null && $perDay > 0 ? $perDay : 0.0);
            $grid = [];
            for ($i = 0; $i <= 270; $i++) {
                $grid[] = $lo + ($hi - $lo) * $i / 270;
            }
            $solve = static function (float $b) use ($grid, $monthCpa, $target): ?float {
                $best = null;
                foreach ($grid as $s) {
                    if ($monthCpa($s, $b) <= $target) {
                        $best = $s;
                    }
                }

                return $best;
            };
            $tgt['s0'] = $s0;
            $tgt['s'] = $solve($el['b']);
            $tgt['sLo'] = $solve($el['lo']);
            $tgt['sHi'] = $solve($el['hi']);
            // The lowest the month can land, within the budget's pace when
            // there is a budget.
            $reach = $perDay !== null && $perDay > 0
                ? array_merge(array_values(array_filter($grid, static fn (float $s): bool => $s <= $perDay)), [$perDay])
                : $grid;
            $tgt['best'] = INF;
            $tgt['bestS'] = null;
            foreach ($reach as $s) {
                $v = $monthCpa($s, $el['b']);
                if ($v < $tgt['best']) {
                    $tgt['best'] = $v;
                    $tgt['bestS'] = $s;
                }
            }
            $tgt['capHit'] = $tgt['s'] !== null && $tgt['s'] >= $hi * 0.999;
            $tgt['monthCpaAtPace'] = $monthCpa($s0, $el['b']);
            $tgt['marginal'] = 1 / ($rate * $el['b']);
            if ($perDay !== null && $perDay > 0) {
                $tgt['monthCpaAtBudget'] = $monthCpa($perDay, $el['b']);
                $tgt['convAtBudget'] = $convSoFar + $left * $c0 * ($perDay / $s0) ** $el['b'];
            }
            if ($tgt['s'] !== null) {
                $tgt['monthCpaAtS'] = $monthCpa($tgt['s'], $el['b']);
                $tgt['convAtS'] = $convSoFar + $left * $c0 * ($tgt['s'] / $s0) ** $el['b'];
                $tgt['spendAtS'] = $spentSoFar + $left * $tgt['s'];
            }
            $tgt['extrap'] = $perDay !== null && ($perDay > 1.5 * $s0 || $perDay < 0.5 * $s0);
            if ($perDay !== null) {
                // The target sets the daily budget only where the budget's
                // pace misses it and a lower spend meets it.
                $tgt['use'] = $perDay > 0 && $tgt['monthCpaAtBudget'] > $target
                    && $tgt['s'] !== null && $tgt['s'] < $perDay ? $tgt['s'] : null;
            }
        }

        $outliers = array_keys($fit['outliers']);
        sort($outliers);

        return [
            'month' => [
                'y' => $T['y'], 'm' => $T['m'], 'dim' => $dim, 'elapsed' => $elapsed,
                'left' => $left, 'last' => $last, 'start' => $monthStart,
            ],
            'mtd' => [
                'spend' => $mtdSpend, 'known' => $mtdKnown, 'estimated' => $estSpend, 'conv' => $mtdConv,
                'toCome' => $mtdToCome, 'rev' => $mtdRev, 'revToCome' => $hasRev ? $mtdRevToCome : null,
            ],
            'all' => $filled,
            'gaps' => $gaps,
            'through' => $through,
            'coverageIgnored' => $coverageIgnored,
            'outliers' => $outliers,
            'pattern' => ['f' => $f, 'n' => $pat['n']],
            'level' => $fit['level'], 'slope' => $fit['b'], 'sigma' => $fit['sigma'],
            'alpha' => $fit['alpha'], 'beta' => $fit['beta'],
            'p0' => $fit['p0'], 'pace7' => $pace7,
            'rate' => $rate, 'disp' => $disp, 'roas' => $roas,
            'spend' => $spend, 'conv' => $conv, 'cpa' => $cpa, 'path' => $path,
            'budget' => $budget, 'target' => $target, 'pOver' => $pOver,
            'capped' => $capped / (float) $runs,
            'cap' => is_infinite($cap) ? null : $cap,
            'mcap' => is_infinite($mcap) ? null : $mcap,
            'plan' => $plan, 'el' => $el, 'tgt' => $tgt, 'rule' => $platform,
            'revenue' => $roas !== null
                ? ['mid' => $mtdRev + $mtdRevToCome + self::quant($simF, 0.5) * $roas, 'roas' => $roas]
                : null,
        ];
    }

    /**
     * The spend model: exponential smoothing with a damped trend (Holt,
     * damped, additive errors) on z = log(spend / weekday share) of the days
     * through $through. The level and the trend move by alpha and beta
     * times each day's error. Every pair on the grid is kept, weighted by its
     * likelihood with the starting level integrated out and by the trend
     * prior, so a level that wanders is followed and its wandering carried
     * into the simulated days, a steady one is averaged over many days, and
     * the band carries how unsure the history leaves the choice. The spread
     * counts the starting level and the $pk values the weekday pattern
     * fitted against the days. Each fit also says how its level and trend after the
     * last day move with the starting level (dl, db) and how well the days
     * pin that level (cc), so a simulated month can draw it. A day far off
     * its neighbours (OUTLIER robust standard deviations from the median of
     * the 3 days either side) is left out, read as a day with no figure, when
     * it is alone or one of two in a row the days after went back from; a
     * longer run off the same way, or two still going at the end, is a
     * change and kept. Days with no spend are a share p0 of the last
     * FIT_DAYS days, recent ones weighing more, and are left out of z.
     *
     * @param list<array{date: int, spend: float}> $covered
     * @param list<float> $f
     * @return array{l: float, b: float, alpha: float, beta: float, sigma: float, nu: float, p0: float,
     *     positive: bool, level: float, outliers: array<int, float>,
     *     fits: list<array{l: float, b: float, alpha: float, beta: float, sigma: float, cum: float,
     *     dl: float, db: float, cc: float}>}
     */
    public static function spendFit(array $covered, int $through, array $f, float $pk = 6.0): array
    {
        $zeroW = 0.0;
        $allW = 0.0;
        foreach (array_slice($covered, -self::FIT_DAYS) as $r) {
            $w = 0.5 ** (($through - $r['date']) / 7);
            $allW += $w;
            if (!($r['spend'] > 0)) {
                $zeroW += $w;
            }
        }
        $p0 = $allW > 0 ? $zeroW / $allW : 0.0;
        $zs = [];
        $dates = [];
        foreach ($covered as $r) {
            if ($r['spend'] > 0) {
                $zs[] = log($r['spend'] / $f[self::dow($r['date'])]);
                $dates[] = $r['date'];
            }
        }
        $n = count($zs);
        if ($n === 0) {
            return [
                'l' => 0.0, 'b' => 0.0, 'alpha' => 0.0, 'beta' => 0.0, 'sigma' => 0.3, 'nu' => 2.0,
                'p0' => 1.0, 'positive' => false, 'level' => 0.0, 'outliers' => [], 'fits' => [],
            ];
        }

        // Lone odd days: each day against the median of its neighbours.
        $keep = array_fill(0, $n, true);
        $outliers = [];
        if ($n >= 7) {
            $dev = [];
            foreach ($zs as $i => $z) {
                $near = [];
                for ($j = max(0, $i - 3); $j <= min($n - 1, $i + 3); $j++) {
                    if ($j !== $i && abs($dates[$j] - $dates[$i]) <= 3) {
                        $near[] = $zs[$j];
                    }
                }
                $dev[$i] = $near === [] ? 0.0 : $z - self::median($near);
            }
            // At least a 5% spread: steadier days than that make every ordinary swing look odd.
            $scale = max(0.05, 1.4826 * self::median(array_map('abs', $dev)));
            $off = [];
            foreach ($dev as $i => $d) {
                $off[$i] = abs($d) > self::OUTLIER * $scale ? ($d > 0 ? 1 : -1) : 0;
            }
            // A run of days off the same way: one day, or two the days
            // after went back from, is odd; a longer run, or two still
            // going at the end, is a change.
            $i = 0;
            while ($i < $n) {
                $j = $i;
                if ($off[$i] !== 0) {
                    while ($j + 1 < $n && $off[$j + 1] === $off[$i] && $dates[$j + 1] === $dates[$j] + 1) {
                        $j++;
                    }
                    if ($j === $i || ($j === $i + 1 && $j < $n - 1)) {
                        for ($k = $i; $k <= $j; $k++) {
                            $keep[$k] = false;
                        }
                    }
                }
                $i = $j + 1;
            }
        }
        $kz = [];
        $kd = [];
        foreach ($zs as $i => $z) {
            if ($keep[$i]) {
                $kz[] = $z;
                $kd[] = $dates[$i];
            }
        }
        $m = count($kz);

        // Every pair on the grid, weighted by its likelihood and the trend prior:
        // each simulated month draws one, so the band carries how unsure the
        // history leaves the smoothing, not only its best fit.
        $errs = $m;
        $fits = [];
        if ($m >= 10) {
            foreach (self::ALPHAS as $alpha) {
                foreach (self::BETAS as $bi => $share) {
                    $fits[] = self::smooth($kz, $kd, $alpha, $alpha * $share)
                        + ['alpha' => $alpha, 'beta' => $alpha * $share, 'prior' => self::BETA_PRIOR[$bi]];
                }
            }
        } else {
            // Too few days to choose: a level that moves a fair amount, no trend.
            $fits[] = self::smooth($kz, $kd, 0.3, 0.0) + ['alpha' => 0.3, 'beta' => 0.0, 'prior' => 1.0];
        }
        $best = 0;
        $logL = [];
        foreach ($fits as $j => $fit) {
            $logL[$j] = -($errs - 1) / 2 * log(max($fit['sse'], 1e-12)) - 0.5 * log(max($fit['cc'], 1e-12)) + log($fit['prior']);
            if ($logL[$j] > $logL[$best]) {
                $best = $j;
            }
        }
        $total = 0.0;
        foreach ($fits as $j => $fit) {
            $sigma = $m >= 10 ? max(0.02, sqrt($fit['sse'] / ($m - 1 - $pk))) : 0.3;
            // The days from the last one kept to $through: the level moves on
            // with the trend, as the smoothing would have moved it.
            $l = $fit['l'];
            $b = $fit['b'];
            $dl = $fit['dl'];
            $db = $fit['db'];
            for ($d = $kd[$m - 1] + 1; $d <= $through; $d++) {
                $l += self::PHI * $b;
                $b *= self::PHI;
                $dl += self::PHI * $db;
                $db *= self::PHI;
            }
            $total += exp($logL[$j] - $logL[$best]);
            $fits[$j] = ['l' => $l, 'b' => $b, 'alpha' => $fit['alpha'], 'beta' => $fit['beta'],
                'sigma' => $sigma, 'cum' => $total, 'dl' => $dl, 'db' => $db, 'cc' => max($fit['cc'], 1e-12)];
        }
        foreach ($fits as $j => $fit) {
            $fits[$j]['cum'] /= $total;
        }
        $top = $fits[$best];
        foreach ($keep as $i => $k) {
            if (!$k) {
                $outliers[$dates[$i]] = exp($top['l']) * $f[self::dow($dates[$i])];
            }
        }

        return [
            'l' => $top['l'],
            'b' => $top['b'],
            'alpha' => $top['alpha'],
            'beta' => $top['beta'],
            'sigma' => $top['sigma'],
            'nu' => max(2.0, $m - 1 - $pk),
            'p0' => $p0,
            'positive' => true,
            'level' => (1 - $p0) * exp($top['l'] + $top['sigma'] ** 2 / 2),
            'outliers' => $outliers,
            'fits' => $fits,
        ];
    }

    /**
     * The damped-trend smoothing over the days kept, from the starting level
     * that gives the least squared one-day-ahead error (the errors are affine
     * in it, so two passes find it): the level and trend after the last day,
     * and that squared error. cc is the errors' squared slope in the starting
     * level, so sigma / sqrt(cc) is how far the days leave it unsure; dl and
     * db are how the level and trend after the last day move with it. A day
     * with no figure moves the level by the trend.
     *
     * @param list<float> $zs
     * @param list<int> $dates
     * @return array{l: float, b: float, sse: float, cc: float, dl: float, db: float}
     */
    private static function smooth(array $zs, array $dates, float $alpha, float $beta): array
    {
        $at0 = self::pass($zs, $dates, 0.0, $alpha, $beta);
        $at1 = self::pass($zs, $dates, 1.0, $alpha, $beta);
        $ec = 0.0;
        $cc = 0.0;
        foreach ($at0['e'] as $i => $e) {
            $c = $at1['e'][$i] - $e;
            $ec += $e * $c;
            $cc += $c * $c;
        }
        $run = self::pass($zs, $dates, $cc > 0 ? -$ec / $cc : $zs[0], $alpha, $beta);
        $sse = 0.0;
        foreach ($run['e'] as $e) {
            $sse += $e * $e;
        }

        // How the level and trend after the last day move with the starting level.
        return ['l' => $run['l'], 'b' => $run['b'], 'sse' => $sse, 'cc' => $cc,
            'dl' => $at1['l'] - $at0['l'], 'db' => $at1['b'] - $at0['b']];
    }

    /**
     * @param list<float> $zs
     * @param list<int> $dates
     * @return array{l: float, b: float, e: list<float>}
     */
    private static function pass(array $zs, array $dates, float $l, float $alpha, float $beta): array
    {
        $b = 0.0;
        $errors = [];
        foreach ($zs as $i => $z) {
            if ($i > 0) {
                for ($d = $dates[$i - 1] + 1; $d < $dates[$i]; $d++) {
                    $l += self::PHI * $b;
                    $b *= self::PHI;
                }
            }
            $e = $z - ($l + self::PHI * $b);
            $errors[] = $e;
            $l = $l + self::PHI * $b + $alpha * $e;
            $b = self::PHI * $b + $beta * $e;
        }

        return ['l' => $l, 'b' => $b, 'e' => $errors];
    }

    /**
     * Each weekday's spend against an average day (Sunday first): each day
     * with 3 days either side against the 7 days around it, averaged by
     * weekday, and each weekday's average pulled toward the others' by
     * empirical Bayes, as far as its own noise is of the spread between
     * weekdays. v is each factor's remaining variance in log terms, which
     * each simulated month draws from, and k how many values the pattern
     * fitted: none when it fell back to an even week.
     *
     * @param list<array{date: int, spend: float}> $rows
     * @return array{f: list<float>, n: int, v: list<float>, k: float} n is the fewest days any weekday had
     */
    public static function weekdayPattern(array $rows): array
    {
        $f = [1.0, 1.0, 1.0, 1.0, 1.0, 1.0, 1.0];
        $v = [0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0];
        $n = count($rows);
        if ($n < 7) {
            return ['f' => $f, 'n' => 0, 'v' => $v, 'k' => 0.0];
        }
        // Each day against the 7 around it, which hold every weekday once.
        $ratios = [[], [], [], [], [], [], []];
        for ($i = 3; $i <= $n - 4; $i++) {
            $loc = 0.0;
            for ($j = $i - 3; $j <= $i + 3; $j++) {
                $loc += $rows[$j]['spend'] / 7;
            }
            if ($loc > 0) {
                $ratios[self::dow($rows[$i]['date'])][] = $rows[$i]['spend'] / $loc;
            }
        }
        $cnt = array_map('count', $ratios);
        $mean = [];
        $ss = 0.0;
        $df = 0;
        foreach ($ratios as $w => $rs) {
            $mean[$w] = $rs === [] ? 1.0 : self::sum($rs) / count($rs);
            foreach ($rs as $x) {
                $ss += ($x - $mean[$w]) ** 2;
            }
            $df += max(0, count($rs) - 1);
        }
        if ($df === 0 || min($cnt) === 0) {
            return ['f' => $f, 'n' => min($cnt), 'v' => $v, 'k' => 0.0];
        }
        // Empirical Bayes: each weekday's mean is pulled toward the others'
        // by as much as its own noise is of the spread between weekdays.
        $s2 = $ss / $df;
        $grand = self::sum($mean) / 7;
        $between = 0.0;
        $noise = 0.0;
        for ($w = 0; $w < 7; $w++) {
            $between += ($mean[$w] - $grand) ** 2 / 6;
            $noise += $s2 / $cnt[$w] / 7;
        }
        $tau2 = max(0.0, $between - $noise);
        $k = 0.0;
        for ($w = 0; $w < 7; $w++) {
            $vw = $s2 / $cnt[$w];
            $keep = $tau2 + $vw > 0 ? $tau2 / ($tau2 + $vw) : 1.0;
            $f[$w] = $grand + $keep * ($mean[$w] - $grand);
            $v[$w] = $keep * $vw;
            // The 6 free factors, each counted by how much of its own mean it kept.
            $k += $keep * 6 / 7;
        }
        $m = self::sum($f) / 7;
        for ($w = 0; $w < 7; $w++) {
            $f[$w] /= $m;
            // As a share of the factor: its spread in log terms.
            $v[$w] = $v[$w] / ($m * $m) / max(1e-6, $f[$w] * $f[$w]);
        }

        return ['f' => $f, 'n' => min($cnt), 'v' => $v, 'k' => $k];
    }

    /**
     * The weighted least squares line y = a + b x, with the standard errors
     * of a and b over the effective number of points.
     *
     * @param list<float> $xs
     * @param list<float> $ys
     * @param list<float> $ws
     * @return array{a: float, b: float, s: float, seA: float, seB: float}
     */
    public static function wls(array $xs, array $ys, array $ws): array
    {
        $W = 0.0;
        $mx = 0.0;
        $my = 0.0;
        foreach ($xs as $i => $x) {
            $W += $ws[$i];
            $mx += $ws[$i] * $x;
            $my += $ws[$i] * $ys[$i];
        }
        $mx /= $W;
        $my /= $W;
        $sxx = 0.0;
        $sxy = 0.0;
        foreach ($xs as $i => $x) {
            $sxx += $ws[$i] * ($x - $mx) ** 2;
            $sxy += $ws[$i] * ($x - $mx) * ($ys[$i] - $my);
        }
        $b = $sxx > 0 ? $sxy / $sxx : 0.0;
        $a = $my - $b * $mx;
        $rss = 0.0;
        foreach ($xs as $i => $x) {
            $rss += $ws[$i] * ($ys[$i] - $a - $b * $x) ** 2;
        }
        $W2 = 0.0;
        foreach ($ws as $w) {
            $W2 += $w * $w;
        }
        $neff = $W * $W / $W2;
        $s2 = $rss / $W * $neff / max(1, $neff - 2);
        $sxxN = $sxx / $W * $neff;

        return [
            'a' => $a,
            'b' => $b,
            's' => sqrt($s2),
            'seB' => $sxxN > 0 ? sqrt($s2 / $sxxN) : 0.0,
            'seA' => sqrt($s2 * (1 / $neff + ($mx * $mx) / ($sxxN != 0.0 ? $sxxN : 1e9))),
        ];
    }

    /**
     * The q-quantile of a sample, interpolated between order statistics.
     *
     * @param array<int, float> $values
     */
    public static function quant(array $values, float $q): float
    {
        if ($values === []) {
            return NAN;
        }
        $a = array_values($values);
        sort($a, SORT_NUMERIC);
        $i = (count($a) - 1) * $q;
        $lo = (int) floor($i);

        return $a[$lo] + ($a[min(count($a) - 1, $lo + 1)] - $a[$lo]) * ($i - $lo);
    }

    /**
     * The median of a sample.
     *
     * @param list<float> $values
     */
    public static function median(array $values): float
    {
        return self::quant($values, 0.5);
    }

    /** Sunday 0 to Saturday 6. */
    public static function dow(int $day): int
    {
        return (($day % 7) + 11) % 7;
    }

    /** @return array{y: int, m: int, day: int} m counts from 0, as the reference's does */
    public static function ymd(int $day): array
    {
        [$y, $m, $d] = array_map('intval', explode('-', gmdate('Y-n-j', $day * 86400)));

        return ['y' => $y, 'm' => $m - 1, 'day' => $d];
    }

    public static function dayOf(string $ymd): int
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $ymd, new \DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d') !== $ymd) {
            throw new \InvalidArgumentException("Not a date: $ymd");
        }

        return intdiv($date->getTimestamp(), 86400);
    }

    public static function dateOf(int $day): string
    {
        return gmdate('Y-m-d', $day * 86400);
    }

    public static function daysIn(int $y, int $m): int
    {
        return (int) gmdate('t', gmmktime(0, 0, 0, $m + 1, 1, $y));
    }

    private static function gauss(PaceRandom $r): float
    {
        $u = $r->next();
        $v = $r->next();

        return sqrt(-2 * log($u)) * cos(2 * M_PI * $v);
    }

    /** Marsaglia-Tsang, rate 1. */
    private static function gamma(PaceRandom $r, float $k): float
    {
        if ($k < 1) {
            $g = self::gamma($r, $k + 1);

            return $g * $r->next() ** (1 / $k);
        }
        $d = $k - 1 / 3;
        $c = 1 / sqrt(9 * $d);
        for (;;) {
            do {
                $x = self::gauss($r);
                $v = 1 + $c * $x;
            } while ($v <= 0);
            $v = $v * $v * $v;
            $u = $r->next();
            if ($u < 1 - 0.0331 * $x ** 4 || log($u) < 0.5 * $x * $x + $d * (1 - $v + log($v))) {
                return $d * $v;
            }
        }
    }

    private static function poisson(PaceRandom $r, float $l): float
    {
        if (!($l > 0)) {
            return 0.0;
        }
        if ($l > 40) {
            return max(0.0, PaceRandom::round($l + sqrt($l) * self::gauss($r)));
        }
        $L = exp(-$l);
        $k = 0;
        $p = 1.0;
        do {
            $k++;
            $p *= $r->next();
        } while ($p > $L);

        return (float) ($k - 1);
    }

    /** @param list<float> $values */
    private static function sum(array $values): float
    {
        $s = 0.0;
        foreach ($values as $v) {
            $s += $v;
        }

        return $s;
    }
}
