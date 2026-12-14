<?php

declare(strict_types=1);

namespace Prosper202\Stats;

/**
 * How big a split test has to be before it starts: the visitors each version
 * needs to catch a given lift, the days that takes at the traffic it gets
 * (rounded up to whole weeks, so every weekday counts the same), the date it
 * can stop, what it can catch if it stops sooner, and whether a test already
 * running has the power to answer.
 *
 * Two decision rules can be planned for (`rule`):
 *
 *  - `sequential`, the app's default: the rule the split test results call
 *    with (SplitTestAnalysis): a mixture sequential test on the log of the
 *    rates' ratio, read as often as anyone likes, two-sided, Bonferroni over
 *    the challengers, and no call before a week and 30 conversions a
 *    version. A plan's visitors are the fewest at which a test read once
 *    there calls the lift with the power asked (SplitTestAnalysis::
 *    visitorsPerVersion(), which TestSizingTest holds this to); read every
 *    day before, it can only call sooner.
 *  - `fixed`: the published test duration planner's method
 *    (tests/Stats/test-duration-engine.js), ported step for step so the same
 *    numbers give the same plan in the browser and in the app
 *    (TestSizingParityTest runs both): a two-proportion z-test read once at
 *    the end, pooled under the null and unpooled under the alternative
 *    (Fleiss, no continuity correction), Bonferroni across the challengers'
 *    comparisons with the control, one- or two-sided. A test read before its
 *    end under this rule calls wrongly far more often than it says.
 *
 * What the app adds to either is outside the planner's plan(): uneven
 * weights (the slowest version sets the pace), dates, a power check at a
 * chosen end date, a running test's progress, and a refusal of a plan
 * longer than MAX_WEEKS.
 */
final class TestSizing
{
    public const WARN_WEEKS = 4;
    public const BAD_WEEKS = 8;

    /**
     * The longest plan made: ten years. Past it a test cannot finish at its
     * traffic, and its counts and dates would pass what an int and a date
     * hold; it is refused before either is made.
     */
    public const MAX_WEEKS = 520;

    public const TOO_LONG = 'At this traffic the test needs more than 10 years to finish.'
        . ' Look for a larger lift, or send it more visitors a day.';

    public const RULES = ['sequential', 'fixed'];

    /** The most visitors a version a sequential plan searches to: past it, INF. */
    private const MAX_COUNT = 1e12;

    /**
     * @param array{k?: int, alpha?: float, power?: float, sides?: int, correction?: string, rule?: string} $o
     * @return array{k: int, m: int, alpha: float, alphaEach: float, sides: int, power: float, zA: float, zB: float, sequential: bool}
     */
    private static function z(array $o): array
    {
        $k = max(2, (int) round($o['k'] ?? 2));
        $sequential = ($o['rule'] ?? 'fixed') === 'sequential';
        // The sequential rule is the analysis's: two-sided, Bonferroni.
        $m = !$sequential && ($o['correction'] ?? 'bonferroni') === 'none' ? 1 : $k - 1;
        $alpha = min(0.5, max(1e-6, ($o['alpha'] ?? 0.0) > 0 ? (float) $o['alpha'] : 0.05));
        $sides = !$sequential && ($o['sides'] ?? 2) === 1 ? 1 : 2;
        $power = min(0.999, max(0.5, ($o['power'] ?? 0.0) > 0 ? (float) $o['power'] : 0.8));

        return [
            'sequential' => $sequential,
            'k' => $k, 'm' => $m, 'alpha' => $alpha, 'alphaEach' => $alpha / $m, 'sides' => $sides, 'power' => $power,
            'zA' => Distributions::inverseNormalCdf(1 - $alpha / $m / $sides),
            'zB' => Distributions::inverseNormalCdf($power),
        ];
    }

    /**
     * Visitors each version needs to detect a relative lift $rel on the rate
     * $p1; INF when no number of visitors can.
     *
     * @param array{k?: int, alpha?: float, power?: float, sides?: int, correction?: string} $o
     */
    public static function perVariant(float $p1, float $rel, array $o = []): float
    {
        $z = self::z($o);
        $p2 = $p1 * (1 + $rel);
        if (!($p1 > 0 && $p1 < 1) || !($p2 > 0 && $p2 < 1) || $rel == 0) {
            return INF;
        }
        if ($z['sequential']) {
            return self::sequentialVisitors($p1, $p2, $z);
        }
        $pb = ($p1 + $p2) / 2;
        $n = (($z['zA'] * sqrt(2 * $pb * (1 - $pb)) + $z['zB'] * sqrt($p1 * (1 - $p1) + $p2 * (1 - $p2))) ** 2)
            / (($p2 - $p1) * ($p2 - $p1));

        return ceil($n);
    }

    /**
     * The chance of detecting a relative lift $rel on $p1 with $n visitors per version.
     *
     * @param array{k?: int, alpha?: float, power?: float, sides?: int, correction?: string} $o
     */
    public static function powerAt(float $p1, float $rel, float $n, array $o = []): float
    {
        $z = self::z($o);
        $p2 = $p1 * (1 + $rel);
        if (!($p2 > 0 && $p2 < 1) || !($n > 0)) {
            return 0.0;
        }
        if ($z['sequential']) {
            if ($n * $p1 < SplitTestAnalysis::MIN_CONVERSIONS) {
                return 0.0;
            }
            [$gap, $sdAlt] = self::sequentialGap($p1, $p2, $n, $z);

            return Distributions::normalCdf($gap / $sdAlt);
        }
        $pb = ($p1 + $p2) / 2;

        return Distributions::normalCdf(
            (abs($p2 - $p1) * sqrt($n) - $z['zA'] * sqrt(2 * $pb * (1 - $pb))) / sqrt($p1 * (1 - $p1) + $p2 * (1 - $p2))
        );
    }

    /**
     * The smallest upward relative lift detectable with $n visitors per
     * version; null when even the largest possible lift is not.
     *
     * @param array{k?: int, alpha?: float, power?: float, sides?: int, correction?: string} $o
     */
    public static function detectable(float $p1, float $n, array $o = []): ?float
    {
        if (!($n > 0) || !($p1 > 0 && $p1 < 1)) {
            return null;
        }
        $hiMax = (1 / $p1 - 1) * 0.999;
        $z = self::z($o);
        $short = $z['sequential']
            ? static fn (float $rel): bool => !self::sequentialFinds($p1, $p1 * (1 + $rel), $n, $z)
            : static fn (float $rel): bool => self::perVariant($p1, $rel, $o) > $n;
        if ($short($hiMax)) {
            return null;
        }
        $lo = 1e-5;
        $hi = $hiMax;
        for ($i = 0; $i < 70; $i++) {
            $mid = ($lo + $hi) / 2;
            if ($short($mid)) {
                $lo = $mid;
            } else {
                $hi = $mid;
            }
        }

        return $hi;
    }

    /**
     * How far past the sequential test's boundary the log ratio's expected
     * estimate is with $n visitors a version, and the estimate's spread under
     * the alternative: the test calls with the chance Phi(gap / sd).
     *
     * @param array{alphaEach: float} $z
     * @return array{0: float, 1: float}
     */
    private static function sequentialGap(float $p1, float $p2, float $n, array $z): array
    {
        $pooled = ($p1 + $p2) / 2;
        $v0 = 2 * (1 - $pooled) / ($pooled * $n);
        $v1 = (1 - $p1) / ($p1 * $n) + (1 - $p2) / ($p2 * $n);

        return [abs(log($p2 / $p1)) - self::boundaryAt($p1, $p2, $n, $z) * sqrt($v0), sqrt($v1)];
    }

    /** @param array{alphaEach: float} $z */
    private static function boundaryAt(float $p1, float $p2, float $n, array $z): float
    {
        $pooled = ($p1 + $p2) / 2;

        return SplitTestAnalysis::boundaryZ(2 * (1 - $pooled) / ($pooled * $n), $z['alphaEach']);
    }

    /**
     * Whether $n visitors a version are enough for the sequential test, read
     * once there, to call $p2 against $p1 with the power asked, and for the
     * conversions a call waits for.
     *
     * @param array{alphaEach: float, zB: float} $z
     */
    private static function sequentialFinds(float $p1, float $p2, float $n, array $z): bool
    {
        if (!($p2 > 0 && $p2 < 1) || $n * $p1 < SplitTestAnalysis::MIN_CONVERSIONS) {
            return false;
        }
        [$gap, $sdAlt] = self::sequentialGap($p1, $p2, $n, $z);

        return $gap >= $z['zB'] * $sdAlt;
    }

    /**
     * The fewest visitors a version for sequentialFinds(); INF past MAX_COUNT.
     *
     * @param array{alphaEach: float, zB: float} $z
     */
    private static function sequentialVisitors(float $p1, float $p2, array $z): float
    {
        $hi = 2.0;
        while (!self::sequentialFinds($p1, $p2, $hi, $z)) {
            $hi *= 2;
            if ($hi > self::MAX_COUNT) {
                return INF;
            }
        }
        $lo = $hi / 2;
        while ($hi - $lo > 1) {
            $mid = floor(($lo + $hi) / 2);
            if (self::sequentialFinds($p1, $p2, $mid, $z)) {
                $hi = $mid;
            } else {
                $lo = $mid;
            }
        }

        return $hi;
    }

    private static function weeks(float $n, float $perDay): int
    {
        return (int) self::wholeWeeks($n, $perDay);
    }

    private static function wholeWeeks(float $n, float $perDay): float
    {
        return max(1, ceil($n / $perDay / 7 - 1e-9));
    }

    /**
     * The plan. Rates and lifts are fractions (0.032 for 3.2%); dates are
     * Y-m-d days in the account's zone.
     *
     * @param array{
     *     base?: mixed, mde?: mixed, daily?: mixed, variants?: mixed, per_variant?: bool,
     *     alpha?: float, power?: float, sides?: int, correction?: string, rule?: string, cost?: mixed, upstream?: mixed,
     *     weights?: list<float|int>, start?: string, end?: string, today?: string, visitors_so_far?: list<int>
     * } $in
     * @return array<string, mixed> a plan, or ['problems' => list<string>]
     */
    public static function plan(array $in): array
    {
        $problems = [];
        $k = (int) round(is_numeric($in['variants'] ?? null) ? (float) $in['variants'] : 2);
        $base = is_numeric($in['base'] ?? null) ? (float) $in['base'] : NAN;
        $mde = is_numeric($in['mde'] ?? null) ? (float) $in['mde'] : NAN;
        $daily = is_numeric($in['daily'] ?? null) ? (float) $in['daily'] : NAN;
        $cost = is_numeric($in['cost'] ?? null) && is_finite((float) $in['cost']) && (float) $in['cost'] > 0 ? (float) $in['cost'] : 0.0;
        if (!($daily > 0) || !is_finite($daily)) {
            $problems[] = 'Enter how many visitors a day reach the test, for example 4,000.';
        }
        if (!($base > 0 && $base < 1)) {
            $problems[] = 'Enter the baseline conversion rate as a percentage between 0 and 100, for example 3.2.';
        }
        if (!($mde > 0) || !is_finite($mde)) {
            $problems[] = 'Enter the smallest lift worth finding, as a percentage, for example 10.';
        }
        if (!($k >= 2 && $k <= 10)) {
            $problems[] = 'Use between 2 and 10 variants, counting the control.';
        }
        $rule = $in['rule'] ?? 'fixed';
        if (!in_array($rule, self::RULES, true)) {
            $problems[] = 'Plan for the sequential rule or the fixed one.';
        } elseif ($rule === 'sequential' && ($in['sides'] ?? 2) === 1) {
            $problems[] = 'The split test results test both directions, so a plan for them is two-sided.';
        } elseif ($rule === 'sequential' && ($in['correction'] ?? 'bonferroni') === 'none') {
            $problems[] = 'The split test results split the confidence over the challengers, so a plan for them does too.';
        }
        if ($problems === [] && $base * (1 + $mde) >= 1) {
            $problems[] = sprintf(
                'A %d%% lift on a %s%% rate would pass 100%%. Use a smaller lift.',
                (int) round($mde * 100),
                self::trim($base * 100, 2)
            );
        }
        $weights = $in['weights'] ?? null;
        $weightSum = 0;
        $minShare = null;
        if ($problems === [] && $weights !== null) {
            $weightSum = array_sum($weights);
            if (count($weights) !== $k || $weightSum <= 0 || min($weights) < 0) {
                $problems[] = 'Give one weight per variant, none below 0 and not all 0.';
            } elseif (($in['per_variant'] ?? false) === true) {
                $problems[] = 'Give the visitors a day for the whole test when the variants have weights.';
            } elseif (min($weights) == 0) {
                $problems[] = 'A variant with weight 0 gets no visitors, so the test never finishes. Give it a weight or leave it out.';
            } else {
                $minShare = min($weights) / $weightSum;
            }
        }
        $dates = [];
        foreach (['start', 'end', 'today'] as $key) {
            if (isset($in[$key])) {
                $day = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $in[$key], new \DateTimeZone('UTC'));
                if ($day === false || $day->format('Y-m-d') !== $in[$key]) {
                    $problems[] = "The $key date must be a day written YYYY-MM-DD.";
                } else {
                    $dates[$key] = $day;
                }
            }
        }
        if (isset($dates['end']) && !isset($dates['start'])) {
            $problems[] = 'A power check at an end date needs the date the test starts.';
        }
        if (isset($dates['end'], $dates['start']) && $dates['end'] <= $dates['start']) {
            $problems[] = 'The end date must come after the start date.';
        }
        if ($problems !== []) {
            return ['problems' => $problems];
        }

        $o = [
            'k' => $k,
            'alpha' => (float) ($in['alpha'] ?? 0.05),
            'power' => (float) ($in['power'] ?? 0.8),
            'sides' => ($in['sides'] ?? 2) === 1 ? 1 : 2,
            'correction' => ($in['correction'] ?? 'bonferroni') === 'none' ? 'none' : 'bonferroni',
            'rule' => $rule,
        ];
        $z = self::z($o);
        if (($in['per_variant'] ?? false) === true) {
            $perDay = $daily;
            $totalDay = $daily * $k;
        } else {
            $totalDay = $daily;
            $perDay = $minShare === null ? $daily / $k : $daily * $minShare;
        }
        $n = self::perVariant($base, $mde, $o);
        $rawDays = $n / $perDay;
        if (!is_finite($rawDays) || self::wholeWeeks($n, $perDay) > self::MAX_WEEKS) {
            return ['problems' => [self::TOO_LONG]];
        }
        $weeks = self::weeks($n, $perDay);
        $days = $weeks * 7;
        $needed = $minShare === null ? $n * $k : ceil($n / $minShare);
        $planned = round($totalDay * $days);

        $dMax = min(364, max(56, (int) ceil(min($days, 364) * 1.5 / 7) * 7));
        $curve = [];
        for ($d = 1; $d <= $dMax; $d++) {
            $curve[] = ['day' => $d, 'detectable_lift' => self::detectable($base, $perDay * $d, $o)];
        }

        $faster = [
            'detectable_lift_in_2_weeks' => self::detectable($base, $perDay * 14, $o),
            'detectable_lift_in_4_weeks' => self::detectable($base, $perDay * 28, $o),
            'visitors_per_day_for_4_weeks' => (int) ceil($needed / 28),
        ];
        if ($k > 2) {
            $n2 = self::perVariant($base, $mde, array_merge($o, ['k' => 2]));
            $pd2 = $totalDay / 2;
            $faster['two_variants'] = self::option($n2, $pd2);
        }
        $up = is_numeric($in['upstream'] ?? null) ? (float) $in['upstream'] : NAN;
        if ($up > $base && $up < 1 && $up * (1 + $mde) < 1) {
            $faster['upstream'] = ['rate' => $up] + self::option(self::perVariant($up, $mde, $o), $perDay);
        }
        $looser = $o['sides'] === 2 && !$z['sequential'] ? ['sides' => 1] : ($o['alpha'] < 0.1 ? ['alpha' => 0.1] : null);
        if ($looser !== null) {
            $faster['looser'] = self::option(self::perVariant($base, $mde, array_merge($o, $looser)), $perDay)
                + ['one_sided' => isset($looser['sides'])];
        }

        $plan = [
            'variants' => $k,
            'baseline_rate' => $base,
            'mde' => $mde,
            'absolute_lift' => $base * $mde,
            'visitors_per_day' => $totalDay,
            'visitors_per_variant_per_day' => $perDay,
            'visitors_needed_per_variant' => (int) $n,
            'exact_days' => $rawDays,
            'weeks' => $weeks,
            'days' => $days,
            'visitors_needed' => (int) $needed,
            'visitors_planned' => (int) $planned,
            'cost_per_visitor' => $cost,
            'cost_needed' => $needed * $cost,
            'cost_planned' => $planned * $cost,
            'at_planned_end' => [
                'detectable_lift' => self::detectable($base, $perDay * $days, $o),
                'power' => self::powerAt($base, $mde, $perDay * $days, $o),
            ],
            'status' => $weeks <= self::WARN_WEEKS ? 'ok' : ($weeks <= self::BAD_WEEKS ? 'warn' : 'bad'),
            'shorter_than_a_week' => $rawDays < 7,
            'curve' => $curve,
            'faster' => $faster,
            'settings' => [
                'rule' => $rule,
                'alpha' => $z['alpha'],
                'alpha_each' => $z['alphaEach'],
                'comparisons' => $z['m'],
                'sides' => $z['sides'],
                'power' => $z['power'],
                'correction' => $o['correction'],
                // Sequential: the |z| a call needs at the planned visitors.
                'z_alpha' => $z['sequential'] ? self::boundaryAt($base, $base * (1 + $mde), $n, $z) : $z['zA'],
                'z_beta' => $z['zB'],
            ],
        ];
        if (isset($dates['start'])) {
            $plan['start'] = $dates['start']->format('Y-m-d');
            $plan['planned_end'] = $dates['start']->modify("+$days days")->format('Y-m-d');
        }
        if (isset($dates['end'], $dates['start'])) {
            $runDays = (int) $dates['start']->diff($dates['end'])->days;
            // The results make no call before a week.
            $power = $z['sequential'] && $runDays < SplitTestAnalysis::MIN_DAYS ? 0.0 : self::powerAt($base, $mde, $perDay * $runDays, $o);
            $plan['power_check'] = [
                'end' => $dates['end']->format('Y-m-d'),
                'days' => $runDays,
                'visitors_per_variant' => (int) floor($perDay * $runDays),
                'power' => $power,
                'detectable_lift' => self::detectable($base, $perDay * $runDays, $o),
                'enough' => $power >= $z['power'],
                'whole_weeks' => $runDays % 7 === 0,
            ];
        }
        if (isset($in['visitors_so_far']) && $in['visitors_so_far'] !== []) {
            $least = (int) min($in['visitors_so_far']);
            $more = (int) max(0, $n - $least);
            $moreDays = 0;
            foreach ($in['visitors_so_far'] as $i => $seen) {
                $deficit = $n - $seen;
                if ($deficit <= 0) {
                    continue;
                }
                $daysForArm = isset($weights[$i])
                    ? ($deficit * $weightSum) / ($totalDay * $weights[$i])
                    : $deficit / $perDay;

                // Round up partial days, allowing for floating-point error at whole days.
                $tolerance = 4 * PHP_FLOAT_EPSILON * max(1.0, $daysForArm);
                $moreDays = max($moreDays, 1, (int) ceil($daysForArm - $tolerance));
            }
            $progress = [
                'visitors_per_variant' => $least,
                'share_of_needed' => min(1.0, $least / $n),
                'power_now' => self::powerAt($base, $mde, (float) $least, $o),
                'detectable_lift_now' => self::detectable($base, (float) $least, $o),
                'more_visitors_per_variant' => $more,
                'more_days' => $moreDays,
            ];
            if (isset($dates['today'])) {
                $progress['enough_visitors_on'] = $dates['today']->modify("+$moreDays days")->format('Y-m-d');
            }
            $plan['progress'] = $progress;
        }

        return $plan;
    }

    /** @return array{visitors_needed_per_variant: int, exact_days: float, weeks: int} */
    private static function option(float $n, float $perDay): array
    {
        return ['visitors_needed_per_variant' => (int) $n, 'exact_days' => $n / $perDay, 'weeks' => self::weeks($n, $perDay)];
    }

    /** A number as JavaScript's +x.toFixed(d) writes it. */
    private static function trim(float $x, int $decimals): string
    {
        $s = number_format($x, $decimals, '.', '');

        return str_contains($s, '.') ? rtrim(rtrim($s, '0'), '.') : $s;
    }
}
