<?php

declare(strict_types=1);

namespace Prosper202\Report\Budget;

/**
 * Budget returns curves: for each source, what a day's spend brings back, and
 * the same total budget moved to where the next dollar earns most.
 *
 * This is a line-for-line port of the JavaScript reference engine
 * (tests/Report/Budget/budget-reference-engine.js), so the two give the same
 * answer on the same days (BudgetPlannerParityTest runs that JS on the same
 * input):
 *
 * - outcome a day = A * spend^b, fitted as a quasi-Poisson regression on the
 *   log of daily spend, with a prior on b that assumes today's split is about
 *   right (every source's next dollar earns the same) until a source's own
 *   days say otherwise;
 * - the budget is split for equal marginal return, the same total, no source
 *   moved by more than the step;
 * - the plan is redone under 400 seeded draws from each fit's error, for the
 *   ranges, the chance it beats today's split, and the winner's-curse bias
 *   taken off every gain.
 *
 * Divisions go through fdiv() and min/max through jsMin()/jsMax(), so an
 * infinity or NaN travels as it does in the reference engine's JavaScript instead of
 * throwing or being dropped by PHP's comparison rules.
 */
final class BudgetPlanner
{
    public const float PRIOR_MEAN = 0.6;
    public const float PRIOR_SD = 0.3;
    public const float BEND_MIN = 0.05;
    public const float BEND_MAX = 0.95;
    public const float DEFAULT_STEP = 0.2;
    public const int RECENT_DAYS = 7;
    public const int DRAWS = 400;
    public const int SEED = 7;
    /** Days with spend a source needs before its curve is fitted. */
    public const int MIN_SPEND_DAYS = 7;
    /** Below this share of what is known about its bend coming from its own days, a curve is "flat". */
    public const float OWN_SHARE_FLAT = 0.35;
    /** z for the 10th and 90th percentiles. */
    public const float Z80 = 1.2816;

    public const string STATE_FIT = 'fit';
    public const string STATE_HELD = 'held';
    public const string STATE_PAUSED = 'paused';
    public const string STATE_NONE = 'none';

    private function __construct()
    {
    }

    /**
     * @param list<array{s: float, y: float}> $points one per day with spend
     * @param bool $counts the outcome is a count (conversions), whose spread is
     *     at least Poisson's; money has no such floor, so its is a share of the
     *     mean a day (a floor of 1 made a few cents' curves unknowable)
     * @return array{
     *     a: float, b: float, m: float,
     *     cov: array{0: array{0: float, 1: float}, 1: array{0: float, 1: float}},
     *     phi: float, n: int, own: float, sdx: float, sMin: float, sMax: float
     * }|null
     */
    public static function fitCurve(
        array $points,
        float $priorMean = self::PRIOR_MEAN,
        float $priorSd = self::PRIOR_SD,
        bool $counts = true
    ): ?array {
        $p = array_values(array_filter($points, static fn (array $q): bool => $q['s'] > 0 && $q['y'] >= 0));
        $n = count($p);
        if ($n < 5) {
            return null;
        }
        $total = 0.0;
        foreach ($p as $q) {
            $total += $q['y'];
        }
        if (!($total > 0)) {
            return null;
        }
        $logSum = 0.0;
        foreach ($p as $q) {
            $logSum += log($q['s']);
        }
        $m = $logSum / $n;
        $x = [];
        foreach ($p as $q) {
            $x[] = log($q['s']) - $m;
        }
        $sq = 0.0;
        foreach ($x as $xi) {
            $sq += $xi * $xi;
        }
        $sdx = sqrt($sq / $n);
        $ip = fdiv(1, $priorSd * $priorSd);
        $a = log($total / $n);
        $b = $priorMean;
        $phiFloor = $counts ? 1.0 : 1e-6 * $total / $n;
        $phi = $counts ? 1.0 : $total / $n;
        $cov = null;
        for ($pass = 0; $pass < 3; $pass++) {
            for ($it = 0; $it < 80; $it++) {
                $s0 = 0.0;
                $s1 = 0.0;
                $s2 = 0.0;
                $g0 = 0.0;
                $g1 = 0.0;
                foreach ($p as $i => $q) {
                    $xi = $x[$i];
                    $mu = exp($a + $b * $xi);
                    $s0 += $mu;
                    $s1 += $mu * $xi;
                    $s2 += $mu * $xi * $xi;
                    $g0 += $q['y'] - $mu;
                    $g1 += ($q['y'] - $mu) * $xi;
                }
                $h00 = fdiv($s0, $phi);
                $h01 = fdiv($s1, $phi);
                $h11 = fdiv($s2, $phi) + $ip;
                $gr0 = fdiv($g0, $phi);
                $gr1 = fdiv($g1, $phi) - ($b - $priorMean) * $ip;
                $det = $h00 * $h11 - $h01 * $h01;
                if (!($det > 0)) {
                    break;
                }
                $da = fdiv($h11 * $gr0 - $h01 * $gr1, $det);
                $db = fdiv($h00 * $gr1 - $h01 * $gr0, $det);
                $big = self::jsMax(abs($da), abs($db));
                $k = $big > 1 ? fdiv(1, $big) : 1.0;
                $a += $da * $k;
                $b += $db * $k;
                if (abs($da) < 1e-10 && abs($db) < 1e-10) {
                    break;
                }
            }
            $chi = 0.0;
            $s0 = 0.0;
            $s1 = 0.0;
            $s2 = 0.0;
            foreach ($p as $i => $q) {
                $xi = $x[$i];
                $mu = exp($a + $b * $xi);
                $chi += fdiv(($q['y'] - $mu) * ($q['y'] - $mu), self::jsMax($mu, 1e-9));
                $s0 += $mu;
                $s1 += $mu * $xi;
                $s2 += $mu * $xi * $xi;
            }
            $phi = self::jsMax($phiFloor, fdiv($chi, self::jsMax(1.0, (float) ($n - 2))));
            $h00 = fdiv($s0, $phi);
            $h01 = fdiv($s1, $phi);
            $h11 = fdiv($s2, $phi) + $ip;
            $det = $h00 * $h11 - $h01 * $h01;
            $cov = $det > 0
                ? [[fdiv($h11, $det), fdiv(-$h01, $det)], [fdiv(-$h01, $det), fdiv($h00, $det)]]
                : null;
        }
        if ($cov === null) {
            return null;
        }
        $own = self::jsMax(0.0, self::jsMin(1.0, 1 - $cov[1][1] * $ip));
        $spends = array_map(static fn (array $q): float => $q['s'], $p);

        return [
            'a' => $a, 'b' => $b, 'm' => $m, 'cov' => $cov, 'phi' => $phi, 'n' => $n, 'own' => $own, 'sdx' => $sdx,
            'sMin' => self::jsMin(...$spends), 'sMax' => self::jsMax(...$spends),
        ];
    }

    /**
     * A source's days fitted on their own, with the prior on the bend given
     * ($priorMean, $priorSd) in place of the account's, so a call can be read
     * under a bend its days cannot rule out. Weekdays are fitted as plan()
     * fits them.
     *
     * @param list<array{d: int, spend: float, conv: float, rev: float}> $days
     * @param 'rev'|'conv' $goal
     * @return array<string, mixed>|null fitCurve()'s record, or WeekdayCurve::fit()'s
     */
    public static function ownFit(array $days, string $goal, float $priorMean, float $priorSd, bool $weekdays): ?array
    {
        $pts = self::points($days, $goal);

        return $weekdays && WeekdayCurve::enough($pts)
            ? WeekdayCurve::fit($pts, $priorMean, $priorSd, $goal !== 'rev')
            : self::fitCurve($pts, $priorMean, $priorSd, $goal !== 'rev');
    }

    /**
     * @param list<array{d: int, spend: float, conv: float, rev: float}> $days
     * @return list<array{s: float, y: float, w: int}> one per day with spend
     */
    private static function points(array $days, string $goal): array
    {
        $pts = [];
        foreach ($days as $r) {
            if ($r['spend'] > 0) {
                $pts[] = [
                    's' => $r['spend'],
                    'y' => $goal === 'rev' ? $r['rev'] : $r['conv'],
                    'w' => WeekdayCurve::weekdayOf($r['d']),
                ];
            }
        }

        return $pts;
    }

    /**
     * The curve of fitted (a, b, m), b clamped to [BEND_MIN, $bendMax].
     *
     * @return array{A: float, b: float}
     */
    public static function curveOf(float $a, float $b, float $m, float $bendMax = self::BEND_MAX): array
    {
        $bb = self::jsMin($bendMax, self::jsMax(self::BEND_MIN, $b));

        return ['A' => exp($a - $bb * $m), 'b' => $bb];
    }

    /** @param array{A: float, b: float} $c */
    public static function value(array $c, float $spend): float
    {
        return $spend > 0 ? $c['A'] * ($spend ** $c['b']) : 0.0;
    }

    /** @param array{A: float, b: float} $c */
    public static function marginal(array $c, float $spend): float
    {
        return $spend > 0 ? $c['A'] * $c['b'] * ($spend ** ($c['b'] - 1)) : INF;
    }

    /**
     * The 10th to 90th percentile of the curve at a spend, from the fit's
     * error, as the reference engine draws its band.
     *
     * @param array{a: float, m: float, cov: array{0: array{0: float, 1: float}, 1: array{0: float, 1: float}}} $fit
     * @param array{A: float, b: float} $curve
     * @return array{0: float, 1: float}
     */
    public static function band(array $fit, array $curve, float $spend): array
    {
        $lx = log($spend) - $fit['m'];
        [[$v00, $v01], [, $v11]] = $fit['cov'];
        $sd = sqrt(self::jsMax(0.0, $v00 + 2 * $lx * $v01 + $lx * $lx * $v11));
        $mid = $fit['a'] + $curve['b'] * $lx;

        return [exp($mid - self::Z80 * $sd), exp($mid + self::Z80 * $sd)];
    }

    /**
     * Equal marginal return: the most of sum f_i(s_i) with sum s_i = B and
     * lo_i <= s_i <= hi_i, by bisection on the shared marginal return.
     *
     * @param list<array{A: float, b: float}|null> $curves
     * @param list<float> $lo
     * @param list<float> $hi
     * @return list<float>
     */
    public static function allocate(array $curves, array $lo, array $hi, float $budget): array
    {
        $n = count($curves);
        $sLo = self::sum($lo);
        $sHi = self::sum($hi);
        if ($budget <= $sLo) {
            return $lo;
        }
        if ($budget >= $sHi) {
            return $hi;
        }
        $at = static function (float $lam) use ($curves, $lo, $hi): array {
            $out = [];
            foreach ($curves as $i => $c) {
                if ($c === null || $c['A'] <= 0) {
                    $out[] = $lo[$i];
                    continue;
                }
                $s = fdiv($lam, $c['A'] * $c['b']) ** fdiv(1, $c['b'] - 1);
                $out[] = self::jsMin($hi[$i], self::jsMax($lo[$i], $s));
            }

            return $out;
        };
        $low = -60.0;
        $high = 60.0;
        for ($it = 0; $it < 200; $it++) {
            $mid = ($low + $high) / 2;
            if (self::sum($at(exp($mid))) > $budget) {
                $low = $mid;
            } else {
                $high = $mid;
            }
        }
        $s = $at(exp(($low + $high) / 2));
        $gap = $budget - self::sum($s);
        $free = [];
        $nf = 0;
        foreach ($s as $i => $v) {
            $free[$i] = $v > $lo[$i] + 1e-9 && $v < $hi[$i] - 1e-9;
            $nf += $free[$i] ? 1 : 0;
        }
        if ($nf > 0) {
            for ($i = 0; $i < $n; $i++) {
                if ($free[$i]) {
                    $s[$i] += $gap / $nf;
                }
            }
        }

        return $s;
    }

    /**
     * The plan. $groups are the sources in a fixed order, each with its days
     * (any order of days, no day twice; days with no row are days with
     * nothing). $last is the last day of the window: the current budget is
     * the average spend of the RECENT_DAYS ending there.
     *
     * @param list<array{name: string, days: list<array{d: int, spend: float, conv: float, rev: float}>}> $groups
     * @param array{
     *     goal?: string, step?: float, budget?: ?float, recent?: int, draws?: int, seed?: int, weekdays?: bool
     * } $options weekdays: fit each source with a factor per weekday (WeekdayCurve) once it has
     *     enough days; the reference engine has no such option, so parity runs without it
     * @return array<string, mixed>
     */
    public static function plan(array $groups, int $last, bool $hasRevenue, array $options = []): array
    {
        $goal = ($options['goal'] ?? 'rev') === 'conv' || !$hasRevenue ? 'conv' : 'rev';
        $stepIn = $options['step'] ?? null;
        $step = is_float($stepIn) && is_finite($stepIn) && $stepIn > 0 ? self::jsMin(1.0, $stepIn) : self::DEFAULT_STEP;
        $recent = ($options['recent'] ?? 0) ?: self::RECENT_DAYS;
        $draws = ($options['draws'] ?? 0) ?: self::DRAWS;
        $weekdays = ($options['weekdays'] ?? false) === true;
        $outcome = static fn (array $r): float => $goal === 'rev' ? $r['rev'] : $r['conv'];

        $pre = [];
        foreach ($groups as $g) {
            $cur = 0.0;
            foreach ($g['days'] as $r) {
                if ($r['d'] > $last - $recent) {
                    $cur += $r['spend'];
                }
            }
            $cur = $cur / $recent;
            $sp = 0.0;
            $y = 0.0;
            foreach ($g['days'] as $r) {
                $sp += $r['spend'];
            }
            foreach ($g['days'] as $r) {
                $y += $outcome($r);
            }
            $pre[] = ['cur' => $cur, 'avg' => $sp > 0 && $y > 0 ? $y / $sp : null];
        }
        $wsum = 0.0;
        foreach ($pre as $x) {
            $wsum += $x['avg'] !== null ? $x['cur'] : 0;
        }
        $inv = 0.0;
        if ($wsum > 0) {
            foreach ($pre as $x) {
                $inv += $x['avg'] !== null ? $x['cur'] / $wsum / $x['avg'] : 0;
            }
        }
        $mbar = $inv > 0 ? self::PRIOR_MEAN / $inv : null;

        $camps = [];
        foreach ($groups as $ci => $g) {
            $cur = $pre[$ci]['cur'];
            $o = ['name' => $g['name'], 'days' => $g['days'], 'cur' => $cur];
            foreach (['spend' => 'spend', 'conv' => 'conv', 'rev' => 'rev'] as $key => $field) {
                $sum = 0.0;
                foreach ($g['days'] as $r) {
                    $sum += $r[$field];
                }
                $o[$key] = $sum;
            }
            $sum = 0.0;
            foreach ($g['days'] as $r) {
                $sum += $outcome($r);
            }
            $o['y'] = $sum;
            if ($cur <= 0) {
                $camps[] = ['state' => self::STATE_PAUSED, 'why' => 'no_recent_spend'] + $o;
                continue;
            }
            $pts = self::points($g['days'], $goal);
            if (count($pts) < self::MIN_SPEND_DAYS) {
                $camps[] = ['state' => self::STATE_HELD, 'why' => 'few_spend_days', 'spend_days' => count($pts)] + $o;
                continue;
            }
            if (!($o['y'] > 0)) {
                $camps[] = ['state' => self::STATE_NONE, 'why' => 'no_outcome'] + $o;
                continue;
            }
            $avg = $pre[$ci]['avg'];
            $priorMean = $mbar !== null && $avg !== null
                ? self::jsMin(0.95, self::jsMax(0.1, $mbar / $avg))
                : self::PRIOR_MEAN;
            $fit = $weekdays && WeekdayCurve::enough($pts)
                ? WeekdayCurve::fit($pts, $priorMean, self::PRIOR_SD, $goal !== 'rev')
                : self::fitCurve($pts, $priorMean, self::PRIOR_SD, $goal !== 'rev');
            if ($fit === null) {
                $camps[] = ['state' => self::STATE_HELD, 'why' => 'no_fit'] + $o;
                continue;
            }
            $curve = self::curveOf($fit['a'], $fit['b'], $fit['m']);
            $camps[] = [
                'state' => self::STATE_FIT,
                'why' => null,
                'prior' => $priorMean,
                'fit' => $fit,
                'curve' => $curve,
                'avgNow' => self::value($curve, $cur) / $cur,
                'flat' => $fit['own'] < self::OWN_SHARE_FLAT,
                'outside' => $cur > $fit['sMax'] * 1.15 || $cur < $fit['sMin'] * 0.85,
            ] + $o;
        }

        $curTotal = 0.0;
        foreach ($camps as $c) {
            $curTotal += $c['cur'];
        }
        $budgetIn = $options['budget'] ?? null;
        $b0 = is_float($budgetIn) && is_finite($budgetIn) && $budgetIn > 0 ? $budgetIn : $curTotal;
        $liveIdx = [];
        foreach ($camps as $i => $c) {
            if ($c['cur'] > 0) {
                $liveIdx[] = $i;
            }
        }
        $flex = static fn (array $c): bool => $c['state'] === self::STATE_FIT || $c['state'] === self::STATE_NONE;
        $fixed = 0.0;
        foreach ($liveIdx as $i) {
            $fixed += $flex($camps[$i]) ? 0 : $camps[$i]['cur'];
        }
        $curFlex = $curTotal - $fixed;
        $budget = self::jsMax($fixed, $b0);
        $scale = $curFlex > 0 ? ($budget - $fixed) / $curFlex : 1.0;
        $base = [];
        $lo = [];
        $hi = [];
        $curves = [];
        $nFit = 0;
        foreach ($liveIdx as $k => $i) {
            $c = $camps[$i];
            $base[$k] = $flex($c) ? $c['cur'] * $scale : $c['cur'];
        }
        // The curve is known only near the spend its days have shown, so no
        // step, the first included, goes past what the best split may reach.
        $endLo = [];
        $endHi = [];
        foreach ($liveIdx as $k => $i) {
            $c = $camps[$i];
            if ($c['state'] === self::STATE_FIT) {
                $endLo[$k] = self::jsMin($base[$k], self::jsMax($base[$k] * 0.2, $c['fit']['sMin'] * 0.5));
                $endHi[$k] = self::jsMax($base[$k], self::jsMin($base[$k] * 3, $c['fit']['sMax'] * 1.5));
            } else {
                $endLo[$k] = $c['state'] === self::STATE_NONE ? 0.0 : $base[$k];
                $endHi[$k] = $base[$k];
            }
        }
        foreach ($liveIdx as $k => $i) {
            $c = $camps[$i];
            $lo[$k] = $flex($c) ? self::jsMax($endLo[$k], $base[$k] * (1 - $step)) : $base[$k];
            $hi[$k] = $c['state'] === self::STATE_FIT ? self::jsMin($endHi[$k], $base[$k] * (1 + $step)) : $base[$k];
            $curves[$k] = $c['curve'] ?? null;
            $nFit += $c['state'] === self::STATE_FIT ? 1 : 0;
        }
        $s = $nFit >= 2 ? self::allocate($curves, $lo, $hi, $budget) : $base;
        foreach ($camps as $i => $c) {
            $camps[$i]['base'] = 0.0;
            $camps[$i]['next'] = 0.0;
        }
        foreach ($liveIdx as $k => $i) {
            $camps[$i]['base'] = $base[$k];
            $camps[$i]['next'] = $s[$k];
            if ($camps[$i]['state'] === self::STATE_FIT) {
                $fit = $camps[$i]['fit'];
                foreach ([$camps[$i]['cur'], $base[$k], $s[$k]] as $spend) {
                    $camps[$i]['outside'] = $camps[$i]['outside']
                        || $spend > $fit['sMax'] * 1.15
                        || $spend < $fit['sMin'] * 0.85;
                }
            }
        }
        $end = $nFit >= 2 ? self::allocate($curves, $endLo, $endHi, $budget) : $base;
        foreach ($liveIdx as $k => $i) {
            $camps[$i]['end'] = $end[$k];
        }

        $random = self::random($options['seed'] ?? self::SEED);
        $drawn = array_fill(0, count($liveIdx), []);
        $planGains = [];
        $optim = [];
        $baseValue = self::total($curves, $base);
        for ($k = 0; $k < $draws; $k++) {
            $cv = [];
            foreach ($liveIdx as $j => $i) {
                $fit = $camps[$i]['fit'] ?? null;
                if ($fit === null) {
                    $cv[$j] = null;
                    continue;
                }
                [[$v00, $v01], [, $v11]] = $fit['cov'];
                $l00 = sqrt($v00);
                $l10 = fdiv($v01, $l00);
                $l11 = sqrt(self::jsMax(0.0, $v11 - $l10 * $l10));
                $z0 = self::gauss($random);
                $z1 = self::gauss($random);
                $cv[$j] = self::curveOf($fit['a'] + $l00 * $z0, $fit['b'] + $l10 * $z0 + $l11 * $z1, $fit['m']);
            }
            $sk = $nFit >= 2 ? self::allocate($cv, $lo, $hi, $budget) : $base;
            foreach ($sk as $j => $v) {
                $drawn[$j][] = $v;
            }
            $planGains[] = self::total($cv, $s) - self::total($cv, $base);
            $optim[] = (self::total($cv, $sk) - self::total($cv, $base)) - (self::total($curves, $sk) - $baseValue);
        }
        foreach ($liveIdx as $j => $i) {
            $camps[$i]['lo'] = self::quantile($drawn[$j], 0.1);
            $camps[$i]['hi'] = self::quantile($drawn[$j], 0.9);
        }
        $sameY = $baseValue;
        $nextY = self::total($curves, $s);
        $endY = self::total($curves, $end);
        $margs = [];
        foreach ($liveIdx as $i) {
            $c = $camps[$i];
            if (isset($c['curve'])) {
                $camps[$i]['margNow'] = self::marginal($c['curve'], $c['base']);
                $camps[$i]['margNext'] = self::marginal($c['curve'], $c['next']);
                $camps[$i]['margEnd'] = self::marginal($c['curve'], $c['end']);
                $margs[] = $camps[$i]['margNow'];
            }
        }
        $fits = count($margs);
        $spread = $fits >= 2 ? fdiv(self::jsMax(...$margs), self::jsMin(...$margs)) : 1.0;
        $bias = self::jsMax(0.0, self::sum($optim) / $draws);
        foreach ($planGains as $k => $g) {
            $planGains[$k] = $g - $bias;
        }
        $better = 0;
        foreach ($planGains as $g) {
            $better += $g > 0 ? 1 : 0;
        }
        $pBetter = $better / $draws;
        $moved = 0.0;
        foreach ($liveIdx as $i) {
            $moved += abs($camps[$i]['next'] - $camps[$i]['base']);
        }
        $moved = $moved / 2;

        $steps = 0;
        if ($nFit >= 2 && $endY - $sameY > $sameY * 0.002) {
            $cur = $base;
            for (; $steps < 12; $steps++) {
                $stepLo = [];
                $stepHi = [];
                foreach ($liveIdx as $j => $i) {
                    $stepLo[$j] = $flex($camps[$i]) ? self::jsMax($endLo[$j], $cur[$j] * (1 - $step)) : $cur[$j];
                    $stepHi[$j] = $camps[$i]['state'] === self::STATE_FIT
                        ? self::jsMin($endHi[$j], $cur[$j] * (1 + $step))
                        : $cur[$j];
                }
                $nx = self::allocate($curves, $stepLo, $stepHi, $budget);
                $d = 0.0;
                foreach ($nx as $j => $v) {
                    $d += abs($v - $cur[$j]);
                }
                $cur = $nx;
                if ($d < $budget * 0.01) {
                    break;
                }
            }
        }

        return [
            'camps' => $camps,
            'goal' => $goal,
            'step' => $step,
            'budget' => $budget,
            'curTotal' => $curTotal,
            'fixed' => $fixed,
            'sameY' => $sameY,
            'nextY' => $nextY,
            'endY' => $endY,
            'gain' => $nextY - $sameY - $bias,
            'gainRaw' => $nextY - $sameY,
            'bias' => $bias,
            'gainEnd' => self::jsMax(0.0, $endY - $sameY - $bias),
            'gainLo' => self::quantile($planGains, 0.1),
            'gainHi' => self::quantile($planGains, 0.9),
            'pBetter' => $pBetter,
            'spread' => $spread,
            'moved' => $moved,
            'steps' => $steps,
            'fits' => $fits,
        ];
    }

    /**
     * The reference engine's test for a move worth making: two curves or more, 75%
     * sure it beats today's split, a gain over 1%, and at least 2% of the
     * budget moved.
     *
     * @param array<string, mixed> $plan
     */
    public static function worthMoving(array $plan): bool
    {
        return $plan['fits'] >= 2
            && $plan['pBetter'] >= 0.75
            && $plan['gain'] > $plan['sameY'] * 0.01
            && $plan['moved'] >= $plan['budget'] * 0.02;
    }

    /** How fast returns fall off, in the reference engine's words. */
    public static function bendLabel(float $b): string
    {
        return $b < 0.45 ? 'fast' : ($b < 0.7 ? 'steadily' : 'slowly');
    }

    /** @return \Closure(): float the reference engine's LCG, the same numbers for the same seed */
    private static function random(int $seed): \Closure
    {
        $x = $seed & 0xFFFFFFFF;
        if ($x === 0) {
            $x = 1;
        }

        return static function () use (&$x): float {
            $x = ($x * 1664525 + 1013904223) & 0xFFFFFFFF;

            return $x / 4294967296;
        };
    }

    /** @param \Closure(): float $random */
    private static function gauss(\Closure $random): float
    {
        $u = $random();

        return sqrt(-2 * log($u === 0.0 ? 1e-12 : $u)) * cos(2 * M_PI * $random());
    }

    /** @param list<float> $values */
    private static function quantile(array $values, float $q): float
    {
        sort($values);
        $i = (count($values) - 1) * $q;
        $j = (int) floor($i);

        return $values[$j] + ($values[min(count($values) - 1, $j + 1)] - $values[$j]) * ($i - $j);
    }

    /**
     * @param list<array{A: float, b: float}|null> $curves
     * @param list<float> $spends
     */
    private static function total(array $curves, array $spends): float
    {
        $sum = 0.0;
        foreach ($curves as $i => $c) {
            $sum += $c !== null ? self::value($c, $spends[$i]) : 0;
        }

        return $sum;
    }

    /** @param list<float> $values */
    private static function sum(array $values): float
    {
        $sum = 0.0;
        foreach ($values as $v) {
            $sum += $v;
        }

        return $sum;
    }

    /** JavaScript's Math.max: NaN wins, no arguments is -Infinity. */
    private static function jsMax(float ...$values): float
    {
        $out = -INF;
        foreach ($values as $v) {
            if (is_nan($v)) {
                return NAN;
            }
            if ($v > $out) {
                $out = $v;
            }
        }

        return $out;
    }

    /** JavaScript's Math.min: NaN wins, no arguments is Infinity. */
    private static function jsMin(float ...$values): float
    {
        $out = INF;
        foreach ($values as $v) {
            if (is_nan($v)) {
                return NAN;
            }
            if ($v < $out) {
                $out = $v;
            }
        }

        return $out;
    }
}
