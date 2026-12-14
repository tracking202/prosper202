<?php

declare(strict_types=1);

namespace Prosper202\Stats;

/**
 * What a split test's numbers say: for each version, the chance it really
 * converts best and what picking it would cost if it does not (expected
 * loss); each challenger's lift over the control with its interval and the
 * chance it beats the control; whether traffic split as the test's weights
 * say (a chi-square sample ratio mismatch check); and how many more visitors
 * and days the test needs to find the smallest difference worth finding.
 *
 * Two parts, each sound for a test that is read again on every look:
 *
 *  - The chances are a Bayesian posterior with a sceptical prior. Each
 *    version's log conversion rate is the test's common level plus its own
 *    departure, normal, so that the log of one version's rate over
 *    another's has a standard deviation of PRIOR_SD (10%) before any data
 *    for most versions and WIDE_SD (100%) for a share WIDE_WEIGHT (10%) of
 *    them: most changes to a page move its rate a few percent, a few (a
 *    broken page, another offer) move it a lot, and a flat prior on each
 *    rate reads a lucky stretch as a real difference (a stated 97% was
 *    right 87% of the time when real differences were 5% in size). The
 *    data enter through each version's log rate, normal with its delta
 *    method variance, so the posterior is a mixture of normals and the
 *    chances of beating the control are exact; the chance of being best
 *    and the expected loss are seeded Monte Carlo draws from it, so the
 *    same numbers give the same answer. SplitTestAnalysisTest checks the
 *    chances' calibration by simulation.
 *  - The call is a sequential test (a mixture sequential probability ratio
 *    test over the same prior of the log lift), whose false call rate
 *    stays at most 1 - confidence however often it is read. A challenger is
 *    called better or worse than the control when its test rejects at
 *    (1 - confidence) / (number of challengers) (Bonferroni); `flat` needs
 *    the matching always-valid interval inside the flat band (half the
 *    smallest difference worth finding) and no strong lean either way.
 *    visitorsPerVersion() sizes a test with the same rule, so a plan and the
 *    call agree.
 *
 * No call is made before the test has run a week (when its days are known)
 * and the versions have 30 conversions each between them: the normal
 * approximations need the conversions, and a week covers the weekdays a
 * visitor's intent follows. Until then the call the numbers lean to is held
 * (`verdict.held`), and the summary gives no chance.
 *
 * The fixed-sample z-test against the control and its Holm correction are
 * reported beside the call for readers who want them; they do not decide
 * it, since a fixed-sample p-value read every day is below 0.05 on luck in
 * a large share of tests.
 *
 * A version is {name, visitors, conversions}: conversions count the visitors
 * who converted, so never more than the visitors. Rates are per visitor.
 * The first version is the control.
 *
 * An adaptive test (Maxx, which moves traffic toward the versions that are
 * winning) is read with `adaptive`: its split is uneven on purpose, so there
 * is no sample ratio check, and the z-test and Holm figures, which assume a
 * fixed split, are left out. Its plan waits for the control against each
 * contender (a chance of being best of 1% or more, or one of the top two),
 * with the visitors still to come split as each version's traffic is now
 * (`visitors_per_day_each`), so the slowest contender decides the days
 * left; without those rates there are no days left to give.
 *
 * @phpstan-type Version array{name: string, visitors: int, conversions: int, revenue?: float|null, revenue_squares?: float|null}
 */
final class SplitTestAnalysis
{
    public const DEFAULT_CONFIDENCE = 0.95;
    public const DEFAULT_MDE = 0.1;
    public const DEFAULT_DRAWS = 40000;
    public const MAX_VERSIONS = 10;
    /**
     * The prior of the log of one version's rate over another's: most
     * changes move a page's rate a few percent (PRIOR_SD), and a few move it
     * a lot (WIDE_SD: a broken page, a new offer), with these weights. The
     * sequential test mixes over the same prior.
     */
    public const PRIOR_SD = 0.1;
    public const WIDE_SD = 1.0;
    public const WIDE_WEIGHT = 0.1;
    /** The power a plan is sized at. */
    public const PLAN_POWER = 0.8;
    /** The conversions per version the versions need between them, and the days a test runs, before a call. */
    public const MIN_CONVERSIONS = 30;
    public const MIN_DAYS = 7;
    /**
     * `flat` is called only while no challenger's chance of beating the
     * control is above this or below 1 minus it: a version likely better,
     * even by less than the band, is not one to pick at will.
     */
    private const FLAT_LEAN = 0.8;
    /** The calls held back until the test has the numbers for them. */
    private const HELD_CALLS = ['winner', 'control', 'flat', 'beats_control'];

    /** A challenger's lift figures, rounded and withheld together. */
    private const LIFTS = [
        'lift', 'lift_low', 'lift_high', 'lift_median', 'sequential_lift_low', 'sequential_lift_high',
    ];

    /** Verdict kinds, in the order they are decided. */
    public const VERDICTS = ['srm', 'winner', 'control', 'flat', 'beats_control', 'running'];

    private function __construct()
    {
    }

    /**
     * Whether the versions have fewer conversions between them than the
     * floor a call waits for (30 for each version).
     *
     * @param list<int> $conversions one per tested version
     */
    public static function shortOfConversions(array $conversions): bool
    {
        return array_sum($conversions) < self::MIN_CONVERSIONS * count($conversions);
    }

    /**
     * The |z| the sequential test needs to reject at level $alpha (two-sided)
     * when the estimate's variance is $variance: where the mixture
     * likelihood ratio (likelihoodRatio()) reaches 1 / alpha.
     */
    public static function boundaryZ(float $variance, float $alpha): float
    {
        if (!($variance > 0) || !($alpha > 0 && $alpha < 1)) {
            throw new \InvalidArgumentException('A boundary needs a variance above 0 and 0 < alpha < 1');
        }
        $target = log(1 / $alpha);
        $lo = 0.0;
        $hi = 1.0;
        while (self::logLikelihoodRatio($hi * sqrt($variance), $variance) < $target) {
            $hi *= 2;
        }
        for ($i = 0; $i < 60; $i++) {
            $mid = ($lo + $hi) / 2;
            if (self::logLikelihoodRatio($mid * sqrt($variance), $variance) < $target) {
                $lo = $mid;
            } else {
                $hi = $mid;
            }
        }

        return $hi;
    }

    /**
     * The log of the sequential test's likelihood ratio for an estimate of
     * the log lift with this variance: the estimate's likelihood averaged
     * over the prior (a normal mixture of PRIOR_SD and WIDE_SD), over its
     * likelihood at no lift. Its reciprocal is, at any look, an upper bound
     * on the chance of a ratio this large ever being seen when there is no
     * lift (Ville's inequality), so a call made when it reaches 1 / alpha is
     * wrong at most alpha of the time however often the test is read.
     */
    private static function logLikelihoodRatio(float $estimate, float $variance): float
    {
        $parts = [];
        foreach ([[1 - self::WIDE_WEIGHT, self::PRIOR_SD], [self::WIDE_WEIGHT, self::WIDE_SD]] as [$w, $t]) {
            $t2 = $t * $t;
            $parts[] = log($w) + 0.5 * log($variance / ($variance + $t2))
                + $estimate * $estimate * $t2 / (2 * $variance * ($variance + $t2));
        }
        $top = max($parts);

        return $top + log(exp($parts[0] - $top) + exp($parts[1] - $top));
    }

    /**
     * The visitors each version needs for the sequential test to find a
     * relative difference $lift from a control converting at $rate with the
     * power asked, at the confidence the analysis calls with, split over
     * the $versions - 1 challengers as the analysis splits it. Read once at
     * that many visitors, the test's z (on the null's pooled variance) is
     * past its boundary with that power; read every day before, it can only
     * be past it sooner. Null when no number of visitors reaches it (more
     * than a trillion).
     */
    public static function visitorsPerVersion(
        float $rate,
        float $lift,
        int $versions = 2,
        float $confidence = self::DEFAULT_CONFIDENCE,
        float $power = self::PLAN_POWER
    ): ?int {
        if (
            !($rate > 0 && $rate < 1) || !($lift > -1) || $lift == 0.0 || $versions < 2
            || !($confidence > 0.5 && $confidence < 1) || !($power > 0.5 && $power < 1)
        ) {
            throw new \InvalidArgumentException('visitorsPerVersion needs 0 < rate < 1, a lift above -1 and not 0,'
                . ' two versions or more, and confidence and power in (0.5, 1)');
        }
        $p2 = $rate * (1 + $lift);
        if ($p2 >= 1) {
            $p2 = 1 - 1e-9;
        }
        $alpha = (1 - $confidence) / ($versions - 1);
        $zPower = Distributions::inverseNormalCdf($power);
        $delta = abs(log($p2 / $rate));
        $found = static function (float $n) use ($rate, $p2, $alpha, $zPower, $delta): bool {
            $pooled = ($rate + $p2) / 2;
            $v0 = 2 * (1 - $pooled) / ($pooled * $n);
            $v1 = (1 - $rate) / ($rate * $n) + (1 - $p2) / ($p2 * $n);

            return $delta >= self::boundaryZ($v0, $alpha) * sqrt($v0) + $zPower * sqrt($v1);
        };

        return self::smallestCount($found, 2.0);
    }

    /**
     * @param list<Version> $versions the control first
     * @param array{confidence?: float, mde?: float, draws?: int, weights?: list<int|float>|null, weights_known?: bool, days?: float|null, visitors_per_day?: float|null, adaptive?: bool, visitors_per_day_each?: list<float|int>|null} $options
     *   confidence: how sure a verdict must be (0.95); mde: the smallest
     *   relative lift worth finding (0.10 is 10%); weights: the split the
     *   test means to send, one per version (equal when absent);
     *   weights_known: whether the counts are only of clicks made under
     *   those weights (false: they may have changed in the window); days: how
     *   long the numbers took; visitors_per_day: the test's traffic now,
     *   when it is known better than the average over days; adaptive: the
     *   split follows the results (no weights then); visitors_per_day_each:
     *   with adaptive, each version's traffic now, in the versions' order
     * @return array<string, mixed> `problems` (a list) when the numbers cannot be read; else the analysis
     */
    public static function analyze(array $versions, array $options = []): array
    {
        $conf = (float) ($options['confidence'] ?? self::DEFAULT_CONFIDENCE);
        $mde = (float) ($options['mde'] ?? self::DEFAULT_MDE);
        $draws = (int) ($options['draws'] ?? self::DEFAULT_DRAWS);
        if (!($conf > 0.5 && $conf < 1)) {
            throw new \InvalidArgumentException('confidence must be above 0.5 and below 1');
        }
        if (!($mde > 0 && $mde <= 10)) {
            throw new \InvalidArgumentException('mde must be above 0 and at most 10');
        }
        if ($draws < 1000 || $draws > 200000) {
            throw new \InvalidArgumentException('draws must be from 1000 to 200000');
        }
        $adaptive = ($options['adaptive'] ?? false) === true;
        $ratesEach = $options['visitors_per_day_each'] ?? null;
        if ($adaptive && isset($options['weights'])) {
            throw new \InvalidArgumentException('an adaptive test has no weights: its split follows the results');
        }
        if ($ratesEach !== null) {
            if (!$adaptive) {
                throw new \InvalidArgumentException('visitors_per_day_each is read only for an adaptive test');
            }
            if (!is_array($ratesEach) || count($ratesEach) !== count($versions)) {
                throw new \InvalidArgumentException('visitors_per_day_each needs one rate per version');
            }
            foreach ($ratesEach as $rate) {
                if (!(is_int($rate) || is_float($rate)) || !is_finite((float) $rate) || $rate < 0) {
                    throw new \InvalidArgumentException('visitors_per_day_each holds rates of 0 or more');
                }
            }
            $ratesEach = array_map('floatval', array_values($ratesEach));
        }

        $problems = [];
        if (count($versions) < 2) {
            $problems[] = 'A test needs at least two versions.';
        }
        if (count($versions) > self::MAX_VERSIONS) {
            $problems[] = 'A test has at most ' . self::MAX_VERSIONS . ' versions.';
        }
        $V = [];
        $names = [];
        foreach (array_values($versions) as $i => $v) {
            if (isset($names[$v['name']])) {
                $problems[] = 'Two versions are named ' . $v['name'] . '.';
            }
            $names[$v['name']] = true;
            $n = $v['visitors'];
            $c = $v['conversions'];
            if ($n < 0 || $c < 0) {
                throw new \InvalidArgumentException('Visitors and conversions are counts, never below 0');
            }
            if ($c > $n) {
                $problems[] = $v['name'] . ' has more conversions than visitors.';
            }
            if ($n === 0) {
                $problems[] = $v['name'] . ' has no visitors yet.';
            }
            $V[] = [
                'i' => $i, 'name' => $v['name'], 'n' => $n, 'c' => $c,
                'rev' => isset($v['revenue']) ? (float) $v['revenue'] : null,
                'rev2' => isset($v['revenue_squares']) ? (float) $v['revenue_squares'] : null,
            ];
        }
        if ($problems !== []) {
            return ['problems' => $problems];
        }

        $k = count($V);
        $totalN = 0;
        $totalC = 0;
        foreach ($V as &$v) {
            $v['cr'] = $v['c'] / $v['n'];
            // Each version's log rate, with half a conversion added so a
            // version that has not converted still has one, and its delta
            // method variance. A version every visitor of which converted
            // has a variance of 0 by that formula, so its count is taken as
            // half a conversion short of them all.
            $v['y'] = log(($v['c'] + 0.5) / ($v['n'] + 0.5));
            $v['s2'] = 1 / (min($v['c'], $v['n'] - 0.5) + 0.5) - 1 / ($v['n'] + 0.5);
            $totalN += $v['n'];
            $totalC += $v['c'];
        }
        unset($v);
        $ctrl = $V[0];
        // Below 1 when every visitor converted, so the null variance is not 0.
        $pooled = ($totalC + 0.5) / ($totalN + 1);
        $base = $ctrl['cr'] > 0 ? $ctrl['cr'] : max(1e-6, $totalC / $totalN);
        $alpha = (1 - $conf) / ($k - 1);
        $tail = (1 - $conf) / 2;

        $post = self::posterior(
            array_column($V, 'y'),
            array_column($V, 's2'),
            self::PRIOR_SD / M_SQRT2,
            self::WIDE_SD / M_SQRT2
        );

        // The Monte Carlo: in each draw, every version's rate from the
        // posterior; the best of the draw wins it, and every other loses the
        // gap to it.
        $rng = new SeededRandom(SeededRandom::seedFrom(array_map(
            static fn (array $v): int => $v['n'] * 7 + $v['c'],
            $V
        )));
        $wins = array_fill(0, $k, 0);
        $loss = array_fill(0, $k, 0.0);
        $sample = array_fill(0, $k, 0.0);
        for ($d = 0; $d < $draws; $d++) {
            self::draw($post, $rng, $sample);
            $best = -1.0;
            $bi = 0;
            for ($j = 0; $j < $k; $j++) {
                $sample[$j] = exp($sample[$j]);
                if ($sample[$j] > $best) {
                    $best = $sample[$j];
                    $bi = $j;
                }
            }
            $wins[$bi]++;
            for ($j = 0; $j < $k; $j++) {
                $loss[$j] += ($best - $sample[$j]) / $base;
            }
        }
        $ropeLow = $mde < 1 ? log(1 - $mde) : -INF;
        $ropeHigh = log(1 + $mde);
        for ($j = 0; $j < $k; $j++) {
            $V[$j]['p_best'] = $wins[$j] / $draws;
            // With nothing converted there is no rate to measure a loss against.
            $V[$j]['exp_loss'] = $totalC > 0 ? $loss[$j] / $draws : null;
            if ($j === 0) {
                continue;
            }
            // The posterior of the log lift over the control.
            $diff = self::difference($post, $j);
            $V[$j]['lift'] = $ctrl['c'] > 0 ? $V[$j]['cr'] / $ctrl['cr'] - 1 : null;
            $V[$j]['lift_lo'] = exp(self::differenceQuantile($diff, $tail)) - 1;
            $V[$j]['lift_hi'] = exp(self::differenceQuantile($diff, 1 - $tail)) - 1;
            $V[$j]['lift_med'] = exp(self::differenceQuantile($diff, 0.5)) - 1;
            $V[$j]['p_beat_ctrl'] = 1 - self::differenceCdf($diff, 0.0);
            $V[$j]['p_in_rope'] = self::differenceCdf($diff, $ropeHigh)
                - ($ropeLow === -INF ? 0.0 : self::differenceCdf($diff, $ropeLow));

            // The sequential test: the estimate as the data give it, tested on
            // the variance the null (one common rate) gives it, and the
            // always-valid interval on the estimate's own variance.
            $est = $V[$j]['y'] - $ctrl['y'];
            $v0 = (1 - $pooled) / $pooled * (1 / $V[$j]['n'] + 1 / $ctrl['n']);
            $v1 = $V[$j]['s2'] + $ctrl['s2'];
            $V[$j]['seq_p'] = self::sequentialP($est, $v0);
            $V[$j]['seq_reject'] = abs($est) / sqrt($v0) >= self::boundaryZ($v0, $alpha);
            $radius = self::boundaryZ($v1, $alpha) * sqrt($v1);
            $V[$j]['seq_lo'] = exp($est - $radius) - 1;
            $V[$j]['seq_hi'] = exp($est + $radius) - 1;
            $V[$j]['est'] = $est;

            // The fixed-sample two-proportion z-test against the control.
            $p = ($V[$j]['c'] + $ctrl['c']) / ($V[$j]['n'] + $ctrl['n']);
            $se = sqrt($p * (1 - $p) * (1 / $V[$j]['n'] + 1 / $ctrl['n']));
            $V[$j]['z'] = $se > 0 ? ($V[$j]['cr'] - $ctrl['cr']) / $se : 0.0;
            $V[$j]['p_value'] = 2 * (1 - Distributions::normalCdf(abs($V[$j]['z'])));
        }

        // Holm's step-down correction over the challengers' fixed-sample p-values.
        $order = range(1, $k - 1);
        usort($order, static fn (int $x, int $y): int => $V[$x]['p_value'] <=> $V[$y]['p_value']);
        $running = 0.0;
        foreach ($order as $r => $j) {
            $running = max($running, min(1.0, $V[$j]['p_value'] * (count($order) - $r)));
            $V[$j]['p_holm'] = $running;
        }

        // The sample ratio mismatch: did the visitors split as the weights say?
        $weights = $options['weights'] ?? null;
        $usable = is_array($weights) && count($weights) === $k
            && array_reduce($weights, static fn (bool $ok, mixed $w): bool => $ok && (is_int($w) || is_float($w)) && $w > 0, true);
        $wts = $usable ? array_map('floatval', array_values($weights)) : array_fill(0, $k, 1.0);
        $W = array_sum($wts);
        $chi = 0.0;
        foreach ($V as $j => &$v) {
            $e = $totalN * $wts[$j] / $W;
            $v['expected'] = $e;
            $chi += ($v['n'] - $e) * ($v['n'] - $e) / $e;
        }
        unset($v);
        $srmP = Distributions::chiSquareSurvival($chi, $k - 1);
        $byGap = $V;
        usort($byGap, static fn (array $x, array $y): int => abs($y['n'] / $y['expected'] - 1) <=> abs($x['n'] / $x['expected'] - 1));
        $srmFlagged = !$adaptive && $srmP < 0.001 && $totalN > 200;

        // The verdict.
        $challengers = array_slice($V, 1);
        $ranked = $V;
        usort($ranked, static fn (array $x, array $y): int => $y['p_best'] <=> $x['p_best']);
        $best = $ranked[0];
        $all = static function (callable $test) use ($challengers): bool {
            foreach ($challengers as $v) {
                if (!$test($v)) {
                    return false;
                }
            }

            return true;
        };
        $flatBand = $mde / 2;
        if ($srmFlagged) {
            $kind = 'srm';
        } elseif ($best['i'] > 0 && $best['seq_reject'] && $best['est'] > 0 && ($k === 2 || $best['p_best'] >= $conf)) {
            $kind = 'winner';
        } elseif ($all(static fn (array $v): bool => $v['seq_reject'] && $v['est'] < 0)) {
            $kind = 'control';
            $best = $V[0];
        } elseif (
            $all(static fn (array $v): bool => $v['seq_lo'] > -$flatBand && $v['seq_hi'] < $flatBand
                && $v['p_beat_ctrl'] <= self::FLAT_LEAN && $v['p_beat_ctrl'] >= 1 - self::FLAT_LEAN)
        ) {
            $kind = 'flat';
        } elseif ($k > 2 && $best['i'] > 0 && $best['seq_reject'] && $best['est'] > 0) {
            $kind = 'beats_control';
        } else {
            $kind = 'running';
        }

        $days = isset($options['days']) && $options['days'] > 0 ? (float) $options['days'] : null;
        $warnings = [];
        if ($days !== null && $days < self::MIN_DAYS) {
            $warnings[] = 'short_run';
        }
        foreach ($V as $v) {
            if ($v['c'] < self::MIN_CONVERSIONS) {
                $warnings[] = 'few_conversions';
                break;
            }
        }
        if ($adaptive) {
            // Each version's counts pool days the optimizer sent it different
            // shares of traffic; a day-to-day swing in who visits leans on them.
            $warnings[] = 'adaptive_split';
        }

        $held = null;
        $heldBy = [];
        $short = self::shortOfConversions(array_column($V, 'c'));
        $shortRun = $days !== null && $days < self::MIN_DAYS;
        if (in_array($kind, self::HELD_CALLS, true)) {
            if ($shortRun) {
                $heldBy[] = 'short_run';
            }
            // Conversions between them, so a version that converts poorly or
            // not at all holds nothing the others can settle.
            if ($short) {
                $heldBy[] = 'few_conversions';
            }
            if ($heldBy !== []) {
                $held = $kind;
                $kind = 'running';
            }
        }

        if ($adaptive) {
            // The control, and every version still in the running: a chance of
            // being best of 1% or more, or one of the top two. A version the
            // optimizer has starved decides nothing, so the plan waits for the
            // control against each of the others, at the traffic each gets now.
            $byChance = $V;
            usort($byChance, static fn (array $x, array $y): int => $y['p_best'] <=> $x['p_best']);
            $checked = [];
            foreach ($byChance as $r => $v) {
                if ($v['i'] > 0 && ($r < 2 || $v['p_best'] >= 0.01)) {
                    $checked[] = $v['i'];
                }
            }
            sort($checked);
            $rateSum = $ratesEach === null ? 0.0 : array_sum($ratesEach);
            $plan = self::plan(
                $V,
                $mde,
                $conf,
                $rateSum > 0 ? array_map(static fn (float $r): float => $r / $rateSum, $ratesEach ?? []) : null,
                $days,
                // Rates of nothing say no traffic comes now, not the average over days.
                $ratesEach !== null ? $rateSum : ($options['visitors_per_day'] ?? null),
                $pooled,
                $checked,
                $ratesEach === null
            );
            if ($ratesEach === null) {
                // The days left need each version's traffic now, not the split so far.
                $plan['more_days'] = null;
            }
        } else {
            $plan = self::plan(
                $V,
                $mde,
                $conf,
                $usable ? array_map(static fn (float $w): float => $w / $W, $wts) : null,
                $days,
                $options['visitors_per_day'] ?? null,
                $pooled
            );
        }

        $out = [
            'versions' => array_map(static function (array $v) use ($wts, $W, $adaptive): array {
                $row = [
                    'name' => $v['name'],
                    'control' => $v['i'] === 0,
                    'visitors' => $v['n'],
                    'conversions' => $v['c'],
                    'conversion_rate' => $v['cr'],
                    'chance_best' => $v['p_best'],
                    'expected_loss' => $v['exp_loss'],
                ];
                if (!$adaptive) {
                    $row += [
                        'expected_visitors' => $v['expected'],
                        'split_share' => $wts[$v['i']] / $W,
                    ];
                }
                if ($v['i'] > 0) {
                    $row += [
                        'lift' => $v['lift'],
                        'lift_low' => $v['lift_lo'],
                        'lift_high' => $v['lift_hi'],
                        'lift_median' => $v['lift_med'],
                        'chance_beats_control' => $v['p_beat_ctrl'],
                        'chance_within_mde' => $v['p_in_rope'],
                        'sequential_p_value' => $v['seq_p'],
                        'sequential_lift_low' => $v['seq_lo'],
                        'sequential_lift_high' => $v['seq_hi'],
                    ];
                    if (!$adaptive) {
                        $row += [
                            'z' => $v['z'],
                            'p_value' => $v['p_value'],
                            'p_value_holm' => $v['p_holm'],
                        ];
                    }
                }

                return $row;
            }, $V),
            'sample_ratio' => [
                'chi_square' => $chi,
                'p_value' => $srmP,
                'mismatch' => $srmFlagged,
                'weights' => $usable ? 'test' : 'equal',
                'furthest_off' => $byGap[0]['name'],
            ],
            'plan' => $plan,
            'verdict' => [
                'kind' => $kind,
                'best' => $best['name'],
                'held' => $held,
                'held_by' => $heldBy,
                'summary' => '',
            ],
            'settings' => [
                'confidence' => $conf, 'mde' => $mde, 'flat_band' => $flatBand, 'draws' => $draws,
                'weights_known' => ($options['weights_known'] ?? false) === true,
            ],
            'warnings' => $warnings,
        ];
        if ($adaptive) {
            unset($out['sample_ratio']);
            $out['settings']['adaptive'] = true;
        }
        $revenue = self::revenuePerVisitor($V, $draws, $conf, $shortRun || $short);
        if ($revenue !== null) {
            $out['revenue_per_visitor'] = $revenue;
        }
        $out['verdict']['summary'] = self::summary($out);

        return $out;
    }

    /**
     * The plan: the visitors each version needs to find the smallest
     * difference worth finding ($mde) from the control's rate with the
     * analysis's own sequential rule, at PLAN_POWER, the visitors still to
     * come at the test's split, the days they take at its traffic (never
     * before a week has run), and the smallest difference the visitors so
     * far would find with that power. Sized on $mde, never on the
     * difference seen: a lucky early lift sized a wait too short to confirm
     * anything.
     *
     * @param list<array<string, mixed>> $V
     * @param list<float>|null $shares the test's split, null for the visitors' own
     * @param list<int>|null $checked the challengers the plan waits for (all when null)
     * @param bool $perDayFromDays whether the visitors over the days run stand in for an unknown traffic
     * @return array<string, mixed>
     */
    private static function plan(
        array $V,
        float $mde,
        float $conf,
        ?array $shares,
        ?float $days,
        mixed $perDayGiven,
        float $pooled,
        ?array $checked = null,
        bool $perDayFromDays = true
    ): array {
        $k = count($V);
        $checked ??= range(1, $k - 1);
        $totalN = array_sum(array_column($V, 'n'));
        $shares ??= array_map(static fn (array $v): float => $v['n'] / $totalN, $V);
        // The control's rate, with a conversion and a non-conversion added
        // so one that has not converted is still sized; the pooled rate
        // while the control has fewer than 10 conversions.
        $rate = $V[0]['c'] >= 10 ? ($V[0]['c'] + 1) / ($V[0]['n'] + 2) : $pooled;
        $rate = min(max($rate, 1e-6), 0.999);
        $alpha = (1 - $conf) / ($k - 1);
        $zPower = Distributions::inverseNormalCdf(self::PLAN_POWER);
        $finds = static function (float $lift, float $more) use ($V, $shares, $rate, $alpha, $zPower, $checked): bool {
            $p2 = min($rate * (1 + $lift), 1 - 1e-9);
            $delta = abs(log($p2 / $rate));
            $pooled = ($rate + $p2) / 2;
            $n0 = $V[0]['n'] + $more * $shares[0];
            foreach ($checked as $j) {
                $nj = $V[$j]['n'] + $more * $shares[$j];
                $v0 = (1 - $pooled) / $pooled * (1 / $n0 + 1 / $nj);
                $v1 = (1 - $rate) / ($rate * $n0) + (1 - $p2) / ($p2 * $nj);
                if ($delta < self::boundaryZ($v0, $alpha) * sqrt($v0) + $zPower * sqrt($v1)) {
                    return false;
                }
            }

            return true;
        };
        $needEach = self::visitorsPerVersion($rate, $mde, $k, $conf);
        $more = self::smallestCount(static fn (float $m): bool => $finds($mde, $m), 0.0);
        // The smallest lift found now, by bisection on the lift.
        $lo = 0.0;
        $hi = 20.0;
        if (!$finds($hi, 0.0)) {
            $detectable = null;
        } else {
            for ($i = 0; $i < 60; $i++) {
                $mid = ($lo + $hi) / 2;
                if ($finds($mid, 0.0)) {
                    $hi = $mid;
                } else {
                    $lo = $mid;
                }
            }
            $detectable = $hi;
        }
        $perDay = (is_int($perDayGiven) || is_float($perDayGiven)) && $perDayGiven > 0 ? (float) $perDayGiven : null;
        if ($perDayFromDays) {
            $perDay ??= $days !== null ? $totalN / $days : null;
        }
        $moreDays = null;
        if ($perDay !== null && $more !== null) {
            $moreDays = (int) ceil($more / $perDay);
            if ($days !== null && $days < self::MIN_DAYS) {
                $moreDays = max($moreDays, (int) ceil(self::MIN_DAYS - $days));
            }
        }

        return [
            'mde' => $mde,
            'visitors_needed_per_version' => $needEach,
            'more_visitors' => $more,
            'more_days' => $moreDays,
            'detectable_lift_now' => $detectable,
            'days_run' => $days,
            'visitors_per_day' => $perDay,
        ];
    }

    /**
     * The posterior of each version's level when the data give it as
     * normal (y_j, s2_j), each version departs from the common level by a
     * normal amount with a standard deviation of $narrow, or (a share
     * WIDE_WEIGHT of versions) of $wide, and the common level is unknown
     * (flat). It is a mixture over which versions depart widely: a component
     * for each such choice, weighted by its prior and by how well it explains
     * the data, and within each, given the level mu, each version's level is
     * normal about a_j + b_j mu with sd_j while mu is normal about `mu` with
     * `mu_sd`; `mean`, `var` and `cov` (with the control's) are the
     * component's joint posterior. Components whose weight is below 1e-12
     * of the largest are dropped.
     *
     * @param list<float> $y
     * @param list<float> $s2
     * @return list<array{w: float, mu: float, mu_sd: float, a: list<float>, b: list<float>, sd: list<float>, mean: list<float>, var: list<float>, cov: list<float>}>
     */
    private static function posterior(array $y, array $s2, float $narrow, float $wide): array
    {
        $k = count($y);
        $components = [];
        $logs = [];
        for ($mask = 0; $mask < (1 << $k); $mask++) {
            $t2 = [];
            $logPrior = 0.0;
            for ($j = 0; $j < $k; $j++) {
                $isWide = (($mask >> $j) & 1) === 1;
                $t2[$j] = ($isWide ? $wide : $narrow) ** 2;
                $logPrior += log($isWide ? self::WIDE_WEIGHT : 1 - self::WIDE_WEIGHT);
            }
            $w = [];
            $sumW = 0.0;
            $mu = 0.0;
            for ($j = 0; $j < $k; $j++) {
                $w[$j] = 1 / ($s2[$j] + $t2[$j]);
                $sumW += $w[$j];
                $mu += $w[$j] * $y[$j];
            }
            $mu /= $sumW;
            $muVar = 1 / $sumW;
            // The data's likelihood under this component, the level integrated out.
            $logLik = 0.5 * log($muVar);
            for ($j = 0; $j < $k; $j++) {
                $logLik += 0.5 * log($w[$j]) - 0.5 * $w[$j] * ($y[$j] - $mu) ** 2;
            }
            $a = [];
            $b = [];
            $sd = [];
            $mean = [];
            $var = [];
            $cov = [];
            for ($j = 0; $j < $k; $j++) {
                $prec = 1 / $s2[$j] + 1 / $t2[$j];
                $a[$j] = ($y[$j] / $s2[$j]) / $prec;
                $b[$j] = (1 / $t2[$j]) / $prec;
                $sd[$j] = sqrt(1 / $prec);
                $mean[$j] = $a[$j] + $b[$j] * $mu;
                $var[$j] = 1 / $prec + $b[$j] * $b[$j] * $muVar;
            }
            for ($j = 0; $j < $k; $j++) {
                $cov[$j] = $b[$j] * $b[0] * $muVar + ($j === 0 ? $sd[0] * $sd[0] : 0.0);
            }
            $logs[] = $logPrior + $logLik;
            $components[] = [
                'w' => 0.0, 'mu' => $mu, 'mu_sd' => sqrt($muVar),
                'a' => $a, 'b' => $b, 'sd' => $sd, 'mean' => $mean, 'var' => $var, 'cov' => $cov,
            ];
        }
        $top = max($logs);
        $total = 0.0;
        $kept = [];
        foreach ($components as $i => $c) {
            $c['w'] = exp($logs[$i] - $top);
            if ($c['w'] >= 1e-12) {
                $kept[] = $c;
                $total += $c['w'];
            }
        }
        foreach ($kept as &$c) {
            $c['w'] /= $total;
        }
        unset($c);

        return $kept;
    }

    /**
     * Version $j's level over the control's in the posterior: for each
     * component, its weight and the mean and standard deviation of the
     * difference.
     *
     * @param list<array<string, mixed>> $post
     * @return list<array{0: float, 1: float, 2: float}>
     */
    private static function difference(array $post, int $j): array
    {
        return array_map(static fn (array $c): array => [
            $c['w'],
            $c['mean'][$j] - $c['mean'][0],
            sqrt(max(1e-300, $c['var'][$j] + $c['var'][0] - 2 * $c['cov'][$j])),
        ], $post);
    }

    /**
     * The chance the difference is below $x.
     *
     * @param list<array{0: float, 1: float, 2: float}> $diff
     */
    private static function differenceCdf(array $diff, float $x): float
    {
        $p = 0.0;
        foreach ($diff as [$w, $m, $sd]) {
            $p += $w * Distributions::normalCdf(($x - $m) / $sd);
        }

        return $p;
    }

    /**
     * The difference's quantile $q, by bisection on its distribution.
     *
     * @param list<array{0: float, 1: float, 2: float}> $diff
     */
    private static function differenceQuantile(array $diff, float $q): float
    {
        $lo = INF;
        $hi = -INF;
        foreach ($diff as [, $m, $sd]) {
            $lo = min($lo, $m - 10 * $sd);
            $hi = max($hi, $m + 10 * $sd);
        }
        for ($i = 0; $i < 80; $i++) {
            $mid = ($lo + $hi) / 2;
            if (self::differenceCdf($diff, $mid) < $q) {
                $lo = $mid;
            } else {
                $hi = $mid;
            }
        }

        return ($lo + $hi) / 2;
    }

    /**
     * One draw of every version's level from the posterior into $sample.
     *
     * @param list<array<string, mixed>> $post
     * @param list<float> $sample
     */
    private static function draw(array $post, SeededRandom $rng, array &$sample): void
    {
        $c = $post[0];
        if (count($post) > 1) {
            $u = $rng->uniform();
            foreach ($post as $c) {
                $u -= $c['w'];
                if ($u < 0) {
                    break;
                }
            }
        }
        $mu = $c['mu'] + $c['mu_sd'] * $rng->normal();
        foreach ($c['a'] as $j => $a) {
            $sample[$j] = $a + $c['b'][$j] * $mu + $c['sd'][$j] * $rng->normal();
        }
    }

    /**
     * What an operator can do about a split that did not follow the
     * weights when the counts may straddle a change of the weights: read
     * only the days since.
     *
     * @param array<string, mixed> $a
     */
    private static function srmAdvice(array $a): string
    {
        return ($a['settings']['weights_known'] ?? false) === true
            ? ''
            : ' If the weights changed during these dates, read only the days since the change.';
    }

    /**
     * The sequential test's p-value now: 1 over its likelihood ratio, at
     * most 1, for an estimate of a log lift with this variance. Valid however
     * often it is read (Ville's inequality).
     */
    public static function sequentialP(float $estimate, float $variance): float
    {
        $logLr = self::logLikelihoodRatio($estimate, $variance);

        return $logLr <= 0 ? 1.0 : exp(-$logLr);
    }

    /**
     * The smallest whole count, from $from, that $enough accepts, $enough
     * being false below it and true from it; null past a trillion.
     *
     * @param callable(float): bool $enough
     */
    private static function smallestCount(callable $enough, float $from): ?int
    {
        if ($enough($from)) {
            return (int) $from;
        }
        $hi = max(1.0, $from * 2);
        while (!$enough($hi)) {
            $hi *= 2;
            if ($hi > 1e12) {
                return null;
            }
        }
        $lo = max($from, $hi / 2);
        while ($hi - $lo > 1) {
            $mid = floor(($lo + $hi) / 2);
            if ($enough($mid)) {
                $hi = $mid;
            } else {
                $lo = $mid;
            }
        }

        return (int) $hi;
    }

    /**
     * The analysis as a role that may not see a campaign's figures reads it
     * (CampaignFigures::SPLIT_TEST): no visitors, conversions or revenue, and
     * nothing they can be worked back from. The statistics that are a count
     * in another form (z, the p-values, chi-square, standard errors, the
     * lift detectable now) are left out; rates keep the two decimals of a
     * percent the reports show, chances and lifts whole percents (a chance
     * never rounded up to a certainty), losses and revenue per visitor
     * two significant figures, and days one. What is left says how sure the
     * test is, which tells its size only roughly. Whether a version is short
     * of conversions is not said either: it is a visitor count's question.
     *
     * Until the versions have the conversions a call waits for between them
     * (shortOfConversions()), a rate or a chance of a test that small pins
     * its counts closely (two conversions at 0.67% are 300 visitors), so
     * nothing read from the counts is kept: no rate, lift, chance, loss,
     * days, revenue per visitor or leader, and the verdict is running (or
     * srm) with a sentence that says only that it is too early.
     *
     * @param array<string, mixed> $a analyze()'s answer
     * @return array<string, mixed>
     */
    public static function masked(array $a): array
    {
        if (isset($a['problems'])) {
            return $a;
        }
        $short = self::shortOfConversions(
            array_map(static fn (array $v): int => (int) $v['conversions'], $a['versions'])
        );
        // A chance short of certain is never rounded up to it.
        $chance = static fn (?float $x): ?float => $x === null ? null : ($x < 1 ? min(0.99, round($x, 2)) : 1.0);
        $places = static fn (?float $x, int $p): ?float => $x === null ? null : round($x, $p);
        $figures = static function (?float $x, int $sig): ?float {
            if ($x === null || $x == 0.0) {
                return $x;
            }

            return round($x, $sig - 1 - (int) floor(log10(abs($x))));
        };
        $days = static fn (?int $d): ?int => $d === null ? null : (int) $figures((float) $d, 1);
        foreach ($a['versions'] as &$v) {
            $v['visitors'] = null;
            $v['conversions'] = null;
            if (array_key_exists('expected_visitors', $v)) {
                $v['expected_visitors'] = null;
            }
            $v['conversion_rate'] = $places($v['conversion_rate'], 4);
            $v['chance_best'] = $chance($v['chance_best']);
            $v['expected_loss'] = $figures($v['expected_loss'], 2);
            if (!$v['control']) {
                foreach (self::LIFTS as $key) {
                    $v[$key] = $places($v[$key], 2);
                }
                $v['chance_beats_control'] = $chance($v['chance_beats_control']);
                $v['chance_within_mde'] = $chance($v['chance_within_mde']);
                foreach (['z', 'p_value', 'p_value_holm', 'sequential_p_value'] as $key) {
                    if (array_key_exists($key, $v)) {
                        $v[$key] = null;
                    }
                }
            }
        }
        unset($v);
        if (isset($a['sample_ratio'])) {
            $a['sample_ratio']['chi_square'] = null;
            $a['sample_ratio']['p_value'] = $figures($a['sample_ratio']['p_value'], 2);
        }
        foreach (['visitors_needed_per_version', 'more_visitors', 'visitors_per_day', 'detectable_lift_now'] as $key) {
            $a['plan'][$key] = null;
        }
        $a['plan']['more_days'] = $days($a['plan']['more_days']);
        if (isset($a['revenue_per_visitor'])) {
            foreach ($a['revenue_per_visitor']['versions'] as &$r) {
                $r['revenue'] = null;
                $r['revenue_per_visitor'] = $figures($r['revenue_per_visitor'], 2);
                $r['standard_error'] = null;
                $r['chance_best'] = $chance($r['chance_best']);
                $r['expected_loss_per_visitor'] = $figures($r['expected_loss_per_visitor'], 2);
                if (array_key_exists('chance_beats_control', $r)) {
                    $r['chance_beats_control'] = $chance($r['chance_beats_control']);
                }
            }
            unset($r);
            $a['revenue_per_visitor']['chance_best'] = $chance($a['revenue_per_visitor']['chance_best']);
        }
        $a['warnings'] = array_values(array_diff($a['warnings'], ['few_conversions']));
        $heldBy = $a['verdict']['held_by'];
        if (in_array('few_conversions', $heldBy, true)) {
            $heldBy = array_values(array_unique([...array_diff($heldBy, ['few_conversions']), 'sample_size']));
        }
        $a['verdict']['held_by'] = $heldBy;
        if ($short) {
            return self::tooEarly($a);
        }
        $a['verdict']['summary'] = self::summary($a);

        return $a;
    }

    /**
     * masked()'s answer for a test short of the conversions a call waits
     * for: every figure read from the counts null, no leader, and a verdict
     * that is running unless the traffic split unevenly.
     *
     * @param array<string, mixed> $a
     * @return array<string, mixed>
     */
    private static function tooEarly(array $a): array
    {
        foreach ($a['versions'] as &$v) {
            foreach (['conversion_rate', 'chance_best', 'expected_loss'] as $key) {
                $v[$key] = null;
            }
            if (!$v['control']) {
                foreach (self::LIFTS as $key) {
                    $v[$key] = null;
                }
                foreach (['chance_beats_control', 'chance_within_mde'] as $key) {
                    $v[$key] = null;
                }
            }
        }
        unset($v);
        if (isset($a['sample_ratio'])) {
            $a['sample_ratio']['p_value'] = null;
            $a['sample_ratio']['furthest_off'] = null;
        }
        $a['plan']['more_days'] = null;
        unset($a['revenue_per_visitor']);
        $srm = $a['verdict']['kind'] === 'srm';
        $shortRun = $a['plan']['days_run'] !== null && $a['plan']['days_run'] < self::MIN_DAYS;
        $a['verdict'] = [
            'kind' => $srm ? 'srm' : 'running',
            'best' => null,
            'held' => null,
            'held_by' => $srm ? [] : [...($shortRun ? ['short_run'] : []), 'sample_size'],
            'summary' => $srm
                ? 'The traffic did not split as the test\'s weights say, so these results cannot be trusted: '
                    . 'find what sends visitors unevenly before reading them.' . self::srmAdvice($a)
                : 'Too early to call: the test needs more visitors before it can say which version converts best.'
                    . ($shortRun ? ' It also calls nothing before it has run a week.' : ''),
        ];

        return $a;
    }

    /**
     * Revenue per visitor, compared as the rates are: each version's mean
     * revenue per visitor is normal about the observed mean with its
     * standard error (the central limit theorem, from each visitor's
     * revenue: the sum and the sum of squares), and each version's departure
     * from the common level has the same sceptical prior as the rates
     * (PRIOR_SD of that level between two versions). A version with fewer
     * than two sales has no spread of its own to read (none at all with no
     * sale, which would make its mean certain), so it takes the versions'
     * pooled variance per visitor, and the comparison is held: its chances
     * are null (`held`) then, and while the call is held, as the rates' are.
     * Null unless every version has both sums.
     *
     * @param list<array<string, mixed>> $V
     * @return array<string, mixed>|null
     */
    private static function revenuePerVisitor(array $V, int $draws, float $conf, bool $held): ?array
    {
        foreach ($V as $v) {
            if ($v['rev'] === null || $v['rev2'] === null) {
                return null;
            }
        }
        $k = count($V);
        $ss = [];
        $pooledSs = 0.0;
        $pooledDf = 0;
        $totalRev = 0.0;
        $totalN = 0;
        foreach ($V as $j => $v) {
            $mean = $v['rev'] / $v['n'];
            $ss[$j] = max(0.0, $v['rev2'] - $v['n'] * $mean * $mean);
            $pooledSs += $ss[$j];
            $pooledDf += $v['n'] - 1;
            $totalRev += $v['rev'];
            $totalN += $v['n'];
        }
        $pooledVar = $pooledDf > 0 ? $pooledSs / $pooledDf : 0.0;
        $held = $held || min(array_column($V, 'c')) < 2;
        $stats = [];
        foreach ($V as $j => $v) {
            $var = $v['c'] >= 2 && $v['n'] > 1 && $ss[$j] > 0 ? $ss[$j] / ($v['n'] - 1) : $pooledVar;
            $stats[] = ['mean' => $v['rev'] / $v['n'], 'se' => sqrt($var / $v['n'])];
        }
        $level = $totalRev / $totalN;
        $rows = [];
        $chanceBest = null;
        $bestName = null;
        $usable = !$held && $level > 0
            && array_reduce($stats, static fn (bool $ok, array $s): bool => $ok && $s['se'] > 0, true);
        if ($usable) {
            $post = self::posterior(
                array_column($stats, 'mean'),
                array_map(static fn (array $s): float => $s['se'] * $s['se'], $stats),
                self::PRIOR_SD / M_SQRT2 * $level,
                self::WIDE_SD / M_SQRT2 * $level
            );
            $rng = new SeededRandom(SeededRandom::seedFrom(array_map(
                static fn (array $v): int => (int) round($v['rev'] * 100) & 0xFFFFFFFF,
                $V
            )));
            $wins = array_fill(0, $k, 0);
            $loss = array_fill(0, $k, 0.0);
            $sample = array_fill(0, $k, 0.0);
            for ($d = 0; $d < $draws; $d++) {
                self::draw($post, $rng, $sample);
                $best = -INF;
                $bi = 0;
                for ($j = 0; $j < $k; $j++) {
                    if ($sample[$j] > $best) {
                        $best = $sample[$j];
                        $bi = $j;
                    }
                }
                $wins[$bi]++;
                for ($j = 0; $j < $k; $j++) {
                    $loss[$j] += $best - $sample[$j];
                }
            }
        }
        foreach ($V as $j => $v) {
            $row = [
                'name' => $v['name'],
                'revenue' => $v['rev'],
                'revenue_per_visitor' => $stats[$j]['mean'],
                'standard_error' => $stats[$j]['se'],
                'chance_best' => $usable ? $wins[$j] / $draws : null,
                'expected_loss_per_visitor' => $usable ? $loss[$j] / $draws : null,
            ];
            if ($j > 0) {
                $row['chance_beats_control'] = null;
                if ($usable) {
                    $row['chance_beats_control'] = 1 - self::differenceCdf(self::difference($post, $j), 0.0);
                }
            }
            $rows[] = $row;
        }
        if ($usable) {
            $ranked = $rows;
            usort($ranked, static fn (array $x, array $y): int => $y['chance_best'] <=> $x['chance_best']);
            $bestName = $ranked[0]['name'];
            $chanceBest = $ranked[0]['chance_best'];
        }

        return ['versions' => $rows, 'best' => $bestName, 'chance_best' => $chanceBest, 'held' => $held];
    }

    /**
     * One plain sentence that says what the numbers say and what to do, for
     * every surface to show as it is. It gives a chance only with a call: a
     * leader's chance read every day before the call reaches a high one on
     * luck in many tests where the versions are the same.
     *
     * @param array<string, mixed> $a
     */
    private static function summary(array $a): string
    {
        $pct = static function (float $x): string {
            $p = $x * 100;
            // Never round a chance up to a certainty, nor call a sampled one certain.
            if ($p > 99.9 && $p <= 100) {
                return 'more than 99.9%';
            }
            $text = $p > 99 && $p < 100 ? number_format(floor($p * 10) / 10, 1) : number_format($p, abs($p) < 10 ? 1 : 0);

            return (str_contains($text, '.') ? rtrim(rtrim($text, '0'), '.') : $text) . '%';
        };
        // "a 95% chance", "an 80% chance".
        $aPct = static fn (float $x): string => (preg_match('/^(8|1[18](?![0-9]))/', $pct($x)) === 1 ? 'an ' : 'a ') . $pct($x);
        $by = [];
        foreach ($a['versions'] as $v) {
            $by[$v['name']] = $v;
        }
        $control = $a['versions'][0]['name'];
        $best = $by[$a['verdict']['best']];
        $plan = $a['plan'];
        $sure = $pct($a['settings']['confidence']) . ' sure, however often the test is read';
        // The sentence names no count of visitors: a role that may not see a
        // test's figures still reads it (CampaignFigures::SPLIT_TEST, masked()).
        $seen = array_sum(array_map(static fn (array $v): int => (int) ($v['visitors'] ?? 0), $a['versions']));
        $more = static function () use ($plan, $seen): string {
            $days = $plan['more_days'];
            $wait = $plan['more_visitors'];
            $mde = rtrim(rtrim(number_format($plan['mde'] * 100, 1), '0'), '.') . '%';
            if ($days !== null && $days > 0) {
                $text = ' About ' . ($days === 1 ? '1 more day' : number_format($days) . ' more days') . ' at the current traffic';
            } elseif ($days === null && $wait !== null && $wait > 0 && $seen > 0) {
                $text = ' About ' . rtrim(rtrim(number_format(($seen + $wait) / $seen, 1), '0'), '.') . ' times the visitors so far';
            } else {
                return '';
            }

            return $text . ' would find a ' . $mde . ' difference, if there is one.';
        };
        // Why the call the numbers lean to waits.
        $waits = static function () use ($a): string {
            $parts = [];
            $heldBy = $a['verdict']['held_by'];
            if (in_array('few_conversions', $heldBy, true)) {
                $parts[] = 'the versions have ' . (self::MIN_CONVERSIONS * count($a['versions'])) . ' conversions between them';
            }
            if (in_array('short_run', $heldBy, true)) {
                $parts[] = 'the test has run a week';
            }
            if (in_array('sample_size', $heldBy, true)) {
                $parts[] = 'it has more visitors';
            }
            $last = array_pop($parts);
            $list = $parts === [] ? $last : implode(', ', $parts) . ' and ' . $last;

            return $last === null ? '' : ' It calls a result once ' . $list . '.';
        };
        // A version leads only when it converts at a higher rate than every other.
        $leads = true;
        foreach ($a['versions'] as $v) {
            if ($v['name'] !== $best['name'] && $v['conversion_rate'] >= $best['conversion_rate']) {
                $leads = false;
            }
        }
        $band = rtrim(rtrim(number_format($a['settings']['flat_band'] * 100, 1), '0'), '.') . '%';
        $mdeText = rtrim(rtrim(number_format($plan['mde'] * 100, 1), '0'), '.') . '%';
        $atLeast = static function (array $v) use ($pct): string {
            $low = $v['sequential_lift_low'] ?? null;

            return $low !== null && $low > 0 ? 'by at least ' . $pct($low) : 'by some margin';
        };

        return match ($a['verdict']['kind']) {
            'srm' => 'The traffic did not split as the test\'s weights say (' . $a['sample_ratio']['furthest_off']
                . ' is furthest off, p = ' . sprintf('%.2g', $a['sample_ratio']['p_value'])
                . '), so these results cannot be trusted: find what sends visitors unevenly before reading them.'
                . self::srmAdvice($a),
            'winner' => $best['name'] . ' wins: it converts better than ' . $control . ' ' . $atLeast($best)
                . ' (' . $sure
                . '), with ' . $aPct($best['chance_best']) . ' chance it converts best.',
            'control' => $control . ' (the control) is best: every other version converts worse than it ('
                . $sure . ').',
            'flat' => 'No version is more than ' . $band . ' apart from ' . $control . ' (' . $sure
                . '): pick whichever is easier to keep.',
            'beats_control' => $best['name'] . ' beats ' . $control . ' (' . $sure
                . '), but it is not yet clear which challenger is best.' . $more(),
            // A held call waits for the week and the conversions, not for the visitors a smaller difference needs.
            default => $a['verdict']['held'] !== null
                ? 'Too early to call: ' . ($a['verdict']['held'] === 'flat'
                    ? 'the versions look alike so far.'
                    : ($leads
                        ? $best['name'] . ' is ahead so far.'
                        : 'no version converts better than the others yet.'))
                    . $waits()
                : ($plan['more_visitors'] === 0
                    // The test has what it was sized for and found nothing that size.
                    ? 'No call: the test has the visitors to find a ' . $mdeText
                        . ' difference and has found none, so any difference is likely smaller'
                        . ($leads ? ' (' . $best['name'] . ' is ahead so far, not by enough to rule out chance)' : '')
                        . '. Keep it running to settle a smaller one, or pick whichever is easier to keep.'
                    : 'Too early to call: ' . ($leads
                        ? $best['name'] . ' is ahead so far, but not by enough to rule out chance.'
                        : 'no version converts better than the others yet.'))
                    . $more(),
        };
    }
}
