<?php

declare(strict_types=1);

namespace Prosper202\Report\Pacing;

/**
 * The month-end pacing forecast's arithmetic, ported line for line from its
 * JavaScript reference engine (tests/Report/Pacing/pace-engine-reference.js)
 * so the page, the API and the CLI answer what it answers:
 * PaceEngineParityTest runs both on the same days.
 *
 * Days are whole days counted from 1970-01-01, as the reference counts them.
 *
 * One difference from the reference: the month is today's, not the last
 * row's. The reference is handed rows through yesterday and so reads the month off the
 * last one; Prosper202 is asked on the 1st too, when yesterday is last
 * month and today's month has nothing spent yet. Every other day the two
 * readings name the same month and the same days left. Today itself is never
 * a row: its clicks are still coming, so it is the first of the days left.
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

    private const float PHI = 0.92;

    private function __construct()
    {
    }

    /**
     * The forecast for today's month.
     *
     * @param list<array{date: int, spend: float, conv: float, rev: ?float}> $rows one per day, oldest
     *        first, every one before $today
     * @param bool $hasRev whether the history contains recorded revenue
     * @param int $today today, as a day number
     * @param array{budget?: ?float, target?: ?float, dailyBudget?: ?float, platform?: string} $o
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
        $last = $today - 1;
        foreach ($rows as $i => $row) {
            if ($row['date'] > $last || ($i > 0 && $row['date'] <= $rows[$i - 1]['date'])) {
                throw new \InvalidArgumentException('Days must be in order, one each, before today');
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
                $filled[] = $byDate[$d] + ['gap' => false];
            } else {
                $filled[] = ['date' => $d, 'spend' => 0.0, 'conv' => 0.0, 'rev' => $hasRev ? 0.0 : null, 'gap' => true];
                if ($d >= $monthStart) {
                    $gaps++;
                }
            }
        }
        $mtd = array_values(array_filter($filled, static fn (array $r): bool => $r['date'] >= $monthStart));
        $elapsed = $T['day'] - 1;
        $left = $dim - $elapsed;
        $mtdSpend = 0.0;
        $mtdConv = 0.0;
        $mtdRev = 0.0;
        foreach ($mtd as $r) {
            $mtdSpend += $r['spend'];
            $mtdConv += $r['conv'];
            $mtdRev += $r['rev'] ?? 0.0;
        }
        $mtdRev = $hasRev ? $mtdRev : null;

        $pat = self::weekdayPattern($filled);
        $f = $pat['f'];

        $use = array_slice($filled, -21);
        $xs = [];
        $ys = [];
        $ws = [];
        foreach ($use as $r) {
            $x = $r['date'] - $last;
            $xs[] = (float) $x;
            $ys[] = $r['spend'] / $f[self::dow($r['date'])];
            $ws[] = 0.5 ** (-$x / 7);
        }
        $slope = 0.0;
        $seS = 0.0;
        $sigma = 0.3;
        if (count($use) >= 4) {
            $fit = self::wls($xs, $ys, $ws);
            $shrink = count($use) / (count($use) + 7);
            $level = max(0.0, $fit['a']);
            $slope = $fit['b'] * $shrink;
            $seS = $fit['seB'] * $shrink;
            $seL = $fit['seA'];
            $res = [];
            foreach ($use as $i => $r) {
                $fv = $fit['a'] + $fit['b'] * $xs[$i];
                if ($r['spend'] > 0 && $fv > 0) {
                    $res[] = log($ys[$i] / $fv);
                }
            }
            if (count($res) > 2) {
                $m = self::sum($res) / count($res);
                $ss = 0.0;
                foreach ($res as $v) {
                    $ss += ($v - $m) ** 2;
                }
                $sigma = sqrt($ss / (count($res) - 1));
            }
        } else {
            $level = self::sum($ys) / count($ys);
            $seL = $level * 0.3;
        }
        $sigma = min(1.0, max(0.04, $sigma));
        $seL = max(is_nan($seL) ? 0.0 : $seL, $level * $sigma / sqrt(max(1, count($use))));
        // The level is simulated as level * exp(N(0, seL / level)), so its
        // error is held to the level: an intercept just above 0 with an
        // ordinary error would otherwise overflow to INF and NAN.
        $seL = min($seL, $level);
        $last7 = array_slice($filled, -7);
        $pace7 = self::sum(array_column($last7, 'spend')) / count($last7);

        $cw = [];
        foreach (array_slice($filled, -42) as $r) {
            $cw[] = ['r' => $r, 'w' => 0.5 ** (($last - $r['date']) / 14)];
        }
        $A = 0.0;
        $B = 0.0;
        foreach ($cw as $x) {
            $A += $x['w'] * $x['r']['conv'];
        }
        foreach ($cw as $x) {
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
                    $chi += ($x['r']['conv'] - $e) ** 2 / $e;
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
                $earned += $x['w'] * ($x['r']['rev'] ?? 0.0);
            }
            if ($earned > 0) {
                $roas = $earned / $B;
            }
        }

        $fut = [];
        for ($h = 1; $h <= $left; $h++) {
            $fut[] = ['date' => $last + $h, 'dow' => self::dow($last + $h), 'h' => $h];
        }
        $daily = (float) ($o['dailyBudget'] ?? 0.0);
        $cap = $daily > 0 && $rule['day'] !== null ? $rule['day'] * $daily : INF;
        $monthTimes = $rule['month'] === 'days' ? (float) $dim : $rule['month'];
        $mcap = $daily > 0 && $monthTimes !== null ? $monthTimes * $daily : INF;

        $seed = 2166136261 ^ PaceRandom::uint32(PaceRandom::round($mtdSpend * 7)) ^ (($left << 9) & 0xFFFFFFFF);
        $R = new PaceRandom($seed & 0xFFFFFFFF);
        $damp = [];
        foreach ($fut as $i => $day) {
            $damp[$i] = self::PHI * (1 - self::PHI ** $day['h']) / (1 - self::PHI);
        }
        $simS = [];
        $simC = [];
        $cum = array_fill(0, count($fut), []);
        $capped = 0;
        for ($k = 0; $k < self::RUNS; $k++) {
            $lv = $level > 0 ? $level * exp(self::gauss($R) * $seL / $level) : 0.0;
            $sl = $slope + self::gauss($R) * $seS;
            $tot = $mtdSpend;
            $hit = false;
            foreach ($fut as $i => $day) {
                $m = max(0.05 * $level, $lv + $sl * $damp[$i]) * $f[$day['dow']];
                $s = $m * exp(self::gauss($R) * $sigma - $sigma * $sigma / 2);
                if ($s > $cap) {
                    $s = $cap;
                    $hit = true;
                }
                if ($tot + $s > $mcap) {
                    $s = max(0.0, $mcap - $tot);
                    $hit = true;
                }
                $tot += $s;
                $cum[$i][$k] = $tot;
            }
            if ($hit) {
                $capped++;
            }
            $simS[$k] = $tot;
            $r = $rate > 0 ? self::gamma($R, ($A + 0.5) / $disp) / ($B / $disp) : 0.0;
            $simC[$k] = $mtdConv + self::poisson($R, $r * ($tot - $mtdSpend));
        }
        $q = static fn (array $a): array => [
            'lo' => self::quant($a, 0.1),
            'mid' => self::quant($a, 0.5),
            'hi' => self::quant($a, 0.9),
        ];
        $spend = $left > 0 ? $q($simS) : ['lo' => $mtdSpend, 'mid' => $mtdSpend, 'hi' => $mtdSpend];
        $conv = $left > 0 ? $q($simC) : ['lo' => $mtdConv, 'mid' => $mtdConv, 'hi' => $mtdConv];
        $path = [];
        foreach ($fut as $i => $day) {
            $path[] = ['date' => $day['date']] + $q($cum[$i]);
        }
        $budget = ($o['budget'] ?? 0) > 0 ? (float) $o['budget'] : null;
        $target = ($o['target'] ?? 0) > 0 ? (float) $o['target'] : null;
        $pOver = null;
        if ($budget !== null) {
            if ($left === 0) {
                $pOver = $mtdSpend > $budget ? 1.0 : 0.0;
            } else {
                $over = 0;
                foreach ($simS as $v) {
                    if ($v > $budget * 1.0005) {
                        $over++;
                    }
                }
                $pOver = $over / (float) self::RUNS;
            }
        }
        $cpa = $conv['mid'] > 0 ? $spend['mid'] / $conv['mid'] : null;

        $plan = ['left' => $left];
        if ($budget !== null && $left > 0) {
            $plan['remaining'] = $budget - $mtdSpend;
            $plan['perDay'] = $plan['remaining'] / $left;
            $plan['change'] = $pace7 > 0 ? $plan['perDay'] / $pace7 - 1 : null;
            $fm = 0.0;
            foreach ($fut as $day) {
                $fm += $f[$day['dow']];
            }
            $fm /= count($fut);
            $plan['days'] = array_map(
                static fn (array $day): array => [
                    'date' => $day['date'],
                    'dow' => $day['dow'],
                    'spend' => max(0.0, $plan['perDay']) * $f[$day['dow']] / $fm,
                ],
                $fut
            );
            if ($rule['day'] !== null) {
                $plan['dayCap'] = $rule['day'] * max(0.0, $plan['perDay']);
            }
            if ($platform === 'google' || $platform === 'microsoft') {
                $plan['monthCap'] = $mtdSpend + max(0.0, $plan['perDay']) * $left;
            }
        }
        if ($daily > 0) {
            $plan['util'] = $pace7 / $daily;
            $plan['limited'] = $plan['util'] >= 0.85;
        }

        $el = ['b' => 0.7, 'lo' => 0.5, 'hi' => 0.9, 'fromData' => false];
        $pts = array_values(array_filter(array_slice($filled, -42), static fn (array $r): bool => $r['spend'] > 0));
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
                $fit = self::wls($xs2, $ys2, array_fill(0, count($pts), 1.0));
                $pv = 1 / 0.04;
                $dv = $fit['seB'] > 0 ? 1 / $fit['seB'] ** 2 : 0.0;
                $bp = (0.7 * $pv + $fit['b'] * $dv) / ($pv + $dv);
                $sp = sqrt(1 / ($pv + $dv));
                $el = [
                    'b' => min(1.0, max(0.2, $bp)),
                    'lo' => min(1.0, max(0.15, $bp - 1.2816 * $sp)),
                    'hi' => min(1.0, max(0.25, $bp + 1.2816 * $sp)),
                    'fromData' => true,
                    'raw' => $fit['b'],
                ];
            }
        }
        $tgt = [];
        if ($target !== null && $left > 0 && $rate > 0 && $pace7 > 0) {
            $s0 = $pace7;
            $c0 = $pace7 * $rate;
            $perDay = $plan['perDay'] ?? null;
            $monthCpa = static fn (float $s, float $b): float
                => ($mtdSpend + $left * $s) / ($mtdConv + $left * $c0 * ($s / $s0) ** $b);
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
                $tgt['convAtBudget'] = $mtdConv + $left * $c0 * ($perDay / $s0) ** $el['b'];
            }
            if ($tgt['s'] !== null) {
                $tgt['monthCpaAtS'] = $monthCpa($tgt['s'], $el['b']);
                $tgt['convAtS'] = $mtdConv + $left * $c0 * ($tgt['s'] / $s0) ** $el['b'];
                $tgt['spendAtS'] = $mtdSpend + $left * $tgt['s'];
            }
            $tgt['extrap'] = $perDay !== null && ($perDay > 1.5 * $s0 || $perDay < 0.5 * $s0);
            if ($perDay !== null) {
                // The target sets the daily budget only where the budget's
                // pace misses it and a lower spend meets it.
                $tgt['use'] = $perDay > 0 && $tgt['monthCpaAtBudget'] > $target
                    && $tgt['s'] !== null && $tgt['s'] < $perDay ? $tgt['s'] : null;
            }
        }

        return [
            'month' => [
                'y' => $T['y'], 'm' => $T['m'], 'dim' => $dim, 'elapsed' => $elapsed,
                'left' => $left, 'last' => $last, 'start' => $monthStart,
            ],
            'mtd' => ['spend' => $mtdSpend, 'conv' => $mtdConv, 'rev' => $mtdRev],
            'all' => $filled,
            'gaps' => $gaps,
            'pattern' => ['f' => $f, 'n' => $pat['n']],
            'level' => $level, 'slope' => $slope, 'sigma' => $sigma, 'pace7' => $pace7,
            'rate' => $rate, 'disp' => $disp, 'roas' => $roas,
            'spend' => $spend, 'conv' => $conv, 'cpa' => $cpa, 'path' => $path,
            'budget' => $budget, 'target' => $target, 'pOver' => $pOver,
            'capped' => $capped / (float) self::RUNS,
            'cap' => is_infinite($cap) ? null : $cap,
            'mcap' => is_infinite($mcap) ? null : $mcap,
            'plan' => $plan, 'el' => $el, 'tgt' => $tgt, 'rule' => $platform,
            'revenue' => $roas !== null
                ? ['mid' => $mtdRev + ($spend['mid'] - $mtdSpend) * $roas, 'roas' => $roas]
                : null,
        ];
    }

    /**
     * Each weekday's spend against an average day (Sunday first): each day
     * against the 7 days around it, averaged by weekday, pulled toward 1.
     *
     * @param list<array{date: int, spend: float}> $rows
     * @return array{f: list<float>, n: int} n is the fewest days any weekday had
     */
    public static function weekdayPattern(array $rows): array
    {
        $f = [1.0, 1.0, 1.0, 1.0, 1.0, 1.0, 1.0];
        if (count($rows) < 7) {
            return ['f' => $f, 'n' => 0];
        }
        $sum = [0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0];
        $cnt = [0, 0, 0, 0, 0, 0, 0];
        $n = count($rows);
        foreach ($rows as $i => $r) {
            $s = 0.0;
            $k = 0;
            for ($j = max(0, $i - 3); $j <= min($n - 1, $i + 3); $j++) {
                $s += $rows[$j]['spend'];
                $k++;
            }
            $loc = $s / $k;
            if ($loc <= 0) {
                continue;
            }
            $w = self::dow($r['date']);
            $sum[$w] += $r['spend'] / $loc;
            $cnt[$w]++;
        }
        for ($w = 0; $w < 7; $w++) {
            $f[$w] = ($sum[$w] + 2) / ($cnt[$w] + 2);
        }
        $m = self::sum($f) / 7;
        for ($w = 0; $w < 7; $w++) {
            $f[$w] /= $m;
        }

        return ['f' => $f, 'n' => min($cnt)];
    }

    /**
     * The weighted least squares line y = a + b x, with the standard errors
     * of a and b over the effective number of points.
     *
     * @param list<float> $xs
     * @param list<float> $ys
     * @param list<float> $ws
     * @return array{a: float, b: float, seA: float, seB: float}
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
