<?php

declare(strict_types=1);

namespace Prosper202\Stats;

/**
 * What a split test's numbers say: for each version, the chance it really
 * converts best and what picking it would cost if it does not (expected
 * loss); each challenger's lift over the control with its interval, the
 * chance it beats the control, a two-proportion z-test against the control
 * corrected for several challengers (Holm); whether traffic split as the
 * test's weights say (a chi-square sample ratio mismatch check); and how many
 * more visitors and days the test needs to confirm the lift it shows, at 80%
 * power.
 *
 * The method is the split test checker's, ported
 * step for step: a beta-binomial model with a flat prior, sampled by a
 * seeded Monte Carlo, so the same numbers give the same answer in the checker
 * and in the app (SplitTestAnalysisParityTest runs both). What the app adds
 * is what the checker cannot know from a paste: revenue per visitor compared
 * the same way when each visitor's revenue is known (its sum and sum of
 * squares), and the days left read from the test's own recent traffic.
 *
 * The app also holds back a call the checker would make. The checker reads
 * one paste; the app reruns on every look, and a fixed-horizon call checked
 * every day is made on luck in about a third of tests where the versions are
 * the same. So a winner, a best control or a challenger beating the control
 * is reported as running (with the call in `verdict.held`) until the
 * versions have 30 conversions each between them, the test has run a week
 * (when its days are known), and each version has the visitors to confirm
 * the difference the call rests on (`plan.more_visitors_to_call`). The
 * parity test compares the call before it is held.
 *
 * A version is {name, visitors, conversions}: conversions count the visitors
 * who converted, so never more than the visitors. Rates are per visitor.
 * The first version is the control.
 *
 * An adaptive test (Maxx, which moves traffic toward the versions that are
 * winning) is read with `adaptive`: its split is uneven on purpose, so there
 * is no sample ratio check, and the z-test and Holm figures, which assume a
 * fixed split, are left out. Its days left come from each contender's own
 * traffic (`visitors_per_day_each`): the slowest contender to reach the
 * visitors it needs decides them. The hold applies as it does to any test,
 * with the visitors still to come split as each version's traffic is now.
 *
 * @phpstan-type Version array{name: string, visitors: int, conversions: int, revenue?: float|null, revenue_squares?: float|null}
 */
final class SplitTestAnalysis
{
    public const DEFAULT_CONFIDENCE = 0.95;
    public const DEFAULT_MDE = 0.1;
    public const DEFAULT_DRAWS = 40000;
    public const MAX_VERSIONS = 10;
    /** The smallest observed lift the plan sizes a test for. */
    private const SEEN_FLOOR = 0.005;
    /** The conversions per version the versions need between them, and the days a test runs, before a call. */
    private const MIN_CONVERSIONS = 30;
    private const MIN_DAYS = 7;
    /**
     * The power the visitors a call waits for are sized at. The checker's
     * plan uses 80%; read every day, a hold at 80% still called a difference
     * that is not there in 5 to 6% of tests over 90 days.
     */
    private const HOLD_POWER = 0.9;
    /** The calls held back until the test has the numbers for them. */
    private const HELD_CALLS = ['winner', 'control', 'beats_control'];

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
     * @param list<Version> $versions the control first
     * @param array{confidence?: float, mde?: float, draws?: int, weights?: list<int|float>|null, days?: float|null, visitors_per_day?: float|null, adaptive?: bool, visitors_per_day_each?: list<float|int>|null} $options
     *   confidence: how sure a verdict must be (0.95); mde: the smallest
     *   relative lift worth finding (0.10 is 10%); weights: the split the
     *   test means to send, one per version (equal when absent); days: how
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
            $v['a'] = 1 + $v['c'];
            $v['b'] = 1 + $v['n'] - $v['c'];
            $totalN += $v['n'];
            $totalC += $v['c'];
        }
        unset($v);
        $ctrl = $V[0];
        $base = $ctrl['cr'] > 0 ? $ctrl['cr'] : max(1e-6, $totalC / $totalN);

        // The Monte Carlo: in each draw, every version's rate from its
        // posterior; the best of the draw wins it, and every other loses
        // the gap to it.
        $rng = new SeededRandom(SeededRandom::seedFrom(array_map(
            static fn (array $v): int => $v['n'] * 7 + $v['c'],
            $V
        )));
        $wins = array_fill(0, $k, 0);
        $loss = array_fill(0, $k, 0.0);
        $lifts = array_fill(0, $k, []);
        $sample = array_fill(0, $k, 0.0);
        for ($d = 0; $d < $draws; $d++) {
            $best = -1.0;
            $bi = 0;
            for ($j = 0; $j < $k; $j++) {
                $sample[$j] = $rng->beta($V[$j]['a'], $V[$j]['b']);
                if ($sample[$j] > $best) {
                    $best = $sample[$j];
                    $bi = $j;
                }
            }
            $wins[$bi]++;
            for ($j = 0; $j < $k; $j++) {
                $loss[$j] += ($best - $sample[$j]) / $base;
                if ($j > 0) {
                    $lifts[$j][] = $sample[$j] / $sample[0] - 1;
                }
            }
        }
        $tail = (1 - $conf) / 2;
        for ($j = 0; $j < $k; $j++) {
            $V[$j]['p_best'] = $wins[$j] / $draws;
            // With nothing converted there is no rate to measure a loss against.
            $V[$j]['exp_loss'] = $totalC > 0 ? $loss[$j] / $draws : null;
            if ($j === 0) {
                continue;
            }
            $L = $lifts[$j];
            sort($L);
            $above = 0;
            $inRope = 0;
            foreach ($L as $x) {
                if ($x > 0) {
                    $above++;
                }
                if (abs($x) < $mde) {
                    $inRope++;
                }
            }
            $V[$j]['lift'] = $ctrl['c'] > 0 ? $V[$j]['cr'] / $ctrl['cr'] - 1 : null;
            $V[$j]['lift_lo'] = Distributions::quantile($L, $tail);
            $V[$j]['lift_hi'] = Distributions::quantile($L, 1 - $tail);
            $V[$j]['lift_med'] = Distributions::quantile($L, 0.5);
            $V[$j]['p_beat_ctrl'] = $above / $draws;
            $V[$j]['p_in_rope'] = $inRope / $draws;
            // The two-proportion z-test against the control.
            $p = ($V[$j]['c'] + $ctrl['c']) / ($V[$j]['n'] + $ctrl['n']);
            $se = sqrt($p * (1 - $p) * (1 / $V[$j]['n'] + 1 / $ctrl['n']));
            $V[$j]['z'] = $se > 0 ? ($V[$j]['cr'] - $ctrl['cr']) / $se : 0.0;
            $V[$j]['p_value'] = 2 * (1 - Distributions::normalCdf(abs($V[$j]['z'])));
        }
        unset($lifts);

        // Holm's step-down correction over the challengers' p-values.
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

        // The plan: visitors per version to find a relative lift at 80% power,
        // two-sided 5% split over the k - 1 comparisons (Bonferroni).
        $alpha = 0.05 / max(1, $k - 1);
        $zA = Distributions::inverseNormalCdf(1 - $alpha / 2);
        $zB = Distributions::inverseNormalCdf(0.8);
        $p1 = $ctrl['cr'] > 0 ? $ctrl['cr'] : 1 / ($ctrl['n'] + 2);
        $nFor = static function (float $rel) use ($p1, $zA, $zB): int {
            $p2 = min($p1 * (1 + $rel), 1 - 1e-9);

            return (int) ceil(($zA + $zB) * ($zA + $zB) * ($p1 * (1 - $p1) + $p2 * (1 - $p2)) / (($p2 - $p1) * ($p2 - $p1)));
        };
        $needMde = $nFor($mde);
        $visitorsEach = $totalN / $k;
        $days = isset($options['days']) && $options['days'] > 0 ? (float) $options['days'] : null;
        $rateSum = $ratesEach === null ? 0.0 : array_sum($ratesEach);
        $perDay = isset($options['visitors_per_day']) && $options['visitors_per_day'] > 0
            ? (float) $options['visitors_per_day']
            // Rates of nothing say no traffic comes now, not the average over days.
            : ($ratesEach !== null ? ($rateSum > 0 ? $rateSum : null) : ($days !== null ? $totalN / $days : null));
        $daysLeft = static fn (int $need): ?int => $perDay === null
            ? null
            : (int) max(0, ceil(($need - $visitorsEach) * $k / $perDay));
        $moreVisitors = static fn (int $need): int => (int) max(0, ceil(($need - $visitorsEach) * $k));
        if ($adaptive) {
            // The control, and every version still in the running: a chance of
            // being best of 1% or more, or one of the top two. A version the
            // optimizer has starved decides nothing.
            $byChance = $V;
            usort($byChance, static fn (array $x, array $y): int => $y['p_best'] <=> $x['p_best']);
            $contenders = [0 => true];
            foreach ($byChance as $r => $v) {
                if ($r < 2 || $v['p_best'] >= 0.01) {
                    $contenders[$v['i']] = true;
                }
            }
            $contenders = array_keys($contenders);
            sort($contenders);
            $visitorsEach = (float) min(array_map(static fn (int $j): int => $V[$j]['n'], $contenders));
            $moreVisitors = static function (int $need) use ($contenders, $V): int {
                $more = 0;
                foreach ($contenders as $j) {
                    $more += max(0, $need - $V[$j]['n']);
                }

                return $more;
            };
            $daysLeft = static function (int $need) use ($contenders, $V, $ratesEach): ?int {
                $most = 0;
                foreach ($contenders as $j) {
                    $short = $need - $V[$j]['n'];
                    if ($short <= 0) {
                        continue;
                    }
                    if ($ratesEach === null || $ratesEach[$j] <= 0) {
                        return null;
                    }
                    $most = max($most, (int) ceil($short / $ratesEach[$j]));
                }

                return $most;
            };
        }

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
        if ($srmFlagged) {
            $kind = 'srm';
        } elseif ($best['i'] > 0 && $best['p_best'] >= $conf && $best['p_beat_ctrl'] >= $conf && $best['lift_lo'] > 0) {
            $kind = 'winner';
        } elseif ($best['i'] === 0 && $best['p_best'] >= $conf && $all(static fn (array $v): bool => $v['p_beat_ctrl'] <= 1 - $conf)) {
            $kind = 'control';
        } elseif ($all(static fn (array $v): bool => $v['p_in_rope'] >= $conf)) {
            $kind = 'flat';
        } elseif ($k > 2 && $best['i'] > 0 && $best['p_beat_ctrl'] >= $conf && $best['p_best'] < $conf) {
            $kind = 'beats_control';
        } else {
            $kind = 'running';
        }
        $seen = 0.0;
        if ($best['i'] > 0 && $best['lift'] !== null) {
            $seen = abs($best['lift']);
        } else {
            foreach ($challengers as $v) {
                $seen = max($seen, $v['lift'] !== null ? abs($v['lift']) : 0.0);
            }
        }
        $needSeen = $nFor(min(max($seen, self::SEEN_FLOOR), 1.0));
        $lo = 0.001;
        $hi = 20.0;
        for ($i = 0; $i < 60; $i++) {
            $mid = ($lo + $hi) / 2;
            if ($nFor($mid) > $visitorsEach) {
                $lo = $mid;
            } else {
                $hi = $mid;
            }
        }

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

        // The visitors the call waits for: each comparison it rests on (the
        // leader against the control, or the leading control against every
        // challenger) confirmed at HOLD_POWER with the visitors each side
        // really has, and the rest coming at the test's split. The checker's
        // plan above assumes equal sides, so a small side was read as the
        // average one; and it sizes a control without conversions at a lift
        // of nothing, a wait that never ends.
        if ($adaptive && $rateSum > 0) {
            // The optimizer's split is the traffic each version gets now.
            $shares = array_map(static fn (float $r): float => $r / $rateSum, $ratesEach ?? []);
        } elseif ($usable) {
            $shares = array_map(static fn (float $w): float => $w / $W, $wts);
        } else {
            $shares = array_map(static fn (array $v): float => $v['n'] / $totalN, $V);
        }
        $zHold = Distributions::inverseNormalCdf(self::HOLD_POWER);
        $toCall = 0;
        $liftToCall = null;
        $never = false;
        foreach ($best['i'] > 0 ? [$best['i']] : range(1, $k - 1) as $j) {
            $m = self::visitorsToConfirm($V[0], $V[$j], $shares[0], $shares[$j], ($zA + $zHold) * ($zA + $zHold));
            if ($m === null) {
                $never = true;
            } elseif ($m >= $toCall) {
                $toCall = $m;
                $liftToCall = $V[$j]['lift'] === null ? null : abs($V[$j]['lift']);
            }
        }

        $held = null;
        $heldBy = [];
        if (in_array($kind, self::HELD_CALLS, true)) {
            if ($days !== null && $days < self::MIN_DAYS) {
                $heldBy[] = 'short_run';
            }
            // Conversions between them, so a version that converts poorly or
            // not at all holds nothing the others can settle.
            if (self::shortOfConversions(array_column($V, 'c'))) {
                $heldBy[] = 'few_conversions';
            }
            if ($never || $toCall > 0) {
                $heldBy[] = 'sample_size';
            }
            if ($heldBy !== []) {
                $held = $kind;
                $kind = 'running';
            }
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
            'plan' => [
                'observed_lift' => $seen,
                'visitors_needed_per_version' => $needSeen,
                'more_visitors' => $moreVisitors($needSeen),
                'more_days' => $daysLeft($needSeen),
                'visitors_needed_per_version_for_mde' => $needMde,
                'more_visitors_for_mde' => $moreVisitors($needMde),
                'more_days_for_mde' => $daysLeft($needMde),
                'detectable_lift_now' => $hi,
                'more_visitors_to_call' => $never ? null : $toCall,
                'more_days_to_call' => $never || $perDay === null ? null : (int) ceil($toCall / $perDay),
                'observed_lift_to_call' => $never ? null : $liftToCall,
                'days_run' => $days,
                'visitors_per_day' => $perDay,
            ],
            'verdict' => [
                'kind' => $kind,
                'best' => $best['name'],
                'held' => $held,
                'held_by' => $heldBy,
                'summary' => '',
            ],
            'settings' => ['confidence' => $conf, 'mde' => $mde, 'draws' => $draws],
            'warnings' => $warnings,
        ];
        if ($adaptive) {
            unset($out['sample_ratio']);
            $out['settings']['adaptive'] = true;
        }
        $revenue = self::revenuePerVisitor($V, $draws);
        if ($revenue !== null) {
            $out['revenue_per_visitor'] = $revenue;
        }
        $out['verdict']['summary'] = self::summary($out);

        return $out;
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
                foreach (['lift', 'lift_low', 'lift_high', 'lift_median'] as $key) {
                    $v[$key] = $places($v[$key], 2);
                }
                $v['chance_beats_control'] = $chance($v['chance_beats_control']);
                $v['chance_within_mde'] = $chance($v['chance_within_mde']);
                foreach (['z', 'p_value', 'p_value_holm'] as $key) {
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
        foreach (['visitors_needed_per_version', 'more_visitors', 'visitors_needed_per_version_for_mde', 'more_visitors_for_mde',
            'more_visitors_to_call', 'visitors_per_day', 'detectable_lift_now'] as $key) {
            $a['plan'][$key] = null;
        }
        foreach (['more_days', 'more_days_for_mde', 'more_days_to_call'] as $key) {
            $a['plan'][$key] = $days($a['plan'][$key]);
        }
        $a['plan']['observed_lift'] = $places($a['plan']['observed_lift'], 2);
        $a['plan']['observed_lift_to_call'] = $places($a['plan']['observed_lift_to_call'], 2);
        if (isset($a['revenue_per_visitor'])) {
            foreach ($a['revenue_per_visitor']['versions'] as &$r) {
                $r['revenue'] = null;
                $r['revenue_per_visitor'] = $figures($r['revenue_per_visitor'], 2);
                $r['standard_error'] = null;
                $r['chance_best'] = $chance($r['chance_best']);
                $r['expected_loss_per_visitor'] = $figures($r['expected_loss_per_visitor'], 2);
                if (isset($r['chance_beats_control'])) {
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
            // No wait left in visitors would say the conversions are what it waits for.
            if ($a['plan']['more_days_to_call'] === 0) {
                $a['plan']['more_days_to_call'] = null;
            }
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
                foreach (['lift', 'lift_low', 'lift_high', 'lift_median'] as $key) {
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
        $plan = ['observed_lift', 'observed_lift_to_call', 'more_days', 'more_days_for_mde', 'more_days_to_call'];
        foreach ($plan as $key) {
            $a['plan'][$key] = null;
        }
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
                    . 'find what sends visitors unevenly before reading them.'
                : 'Too early to call: the test needs more visitors before it can say which version converts best.'
                    . ($shortRun ? ' It also calls nothing before it has run a week.' : ''),
        ];

        return $a;
    }

    /**
     * How many more of the test's visitors, coming at its split, until the
     * difference between the control and version $v is one a two-sided test
     * finds at the hold's power with the visitors each side then has:
     * zz * (p1(1-p1)/n1 + p2(1-p2)/n2) <= (p2 - p1)^2. Rates are taken with
     * one conversion and one non-conversion added, so a side that has not
     * converted still varies. Null when the two convert at the same rate:
     * no number of visitors confirms a difference that is not there (nor one
     * so small that it would take more than a trillion).
     *
     * @param array<string, mixed> $ctrl
     * @param array<string, mixed> $v
     */
    private static function visitorsToConfirm(array $ctrl, array $v, float $ctrlShare, float $share, float $zz): ?int
    {
        if ($ctrl['c'] * $v['n'] === $v['c'] * $ctrl['n']) {
            return null;
        }
        $p1 = ($ctrl['c'] + 1) / ($ctrl['n'] + 2);
        $p2 = ($v['c'] + 1) / ($v['n'] + 2);
        $gap = ($p2 - $p1) * ($p2 - $p1);
        if ($gap <= 0.0) {
            return null;
        }
        $short = static fn (float $more): bool => $zz * ($p1 * (1 - $p1) / ($ctrl['n'] + $more * $ctrlShare)
            + $p2 * (1 - $p2) / ($v['n'] + $more * $share)) > $gap;
        if (!$short(0.0)) {
            return 0;
        }
        $hi = 1.0;
        while ($short($hi)) {
            $hi *= 2;
            if ($hi > 1e12) {
                return null;
            }
        }
        $lo = $hi / 2;
        while ($hi - $lo > 1) {
            $mid = floor(($lo + $hi) / 2);
            if ($short($mid)) {
                $lo = $mid;
            } else {
                $hi = $mid;
            }
        }

        return (int) $hi;
    }

    /**
     * Revenue per visitor, compared as the rates are: each version's mean
     * revenue per visitor is normal about the observed mean with its standard
     * error (the central limit theorem, from each visitor's revenue: the sum
     * and the sum of squares), drawn with its own seeded stream. Null unless
     * every version has both sums.
     *
     * @param list<array<string, mixed>> $V
     * @return array<string, mixed>|null
     */
    private static function revenuePerVisitor(array $V, int $draws): ?array
    {
        foreach ($V as $v) {
            if ($v['rev'] === null || $v['rev2'] === null) {
                return null;
            }
        }
        $k = count($V);
        $stats = [];
        foreach ($V as $v) {
            $n = $v['n'];
            $mean = $v['rev'] / $n;
            $var = $n > 1 ? max(0.0, ($v['rev2'] - $n * $mean * $mean) / ($n - 1)) : 0.0;
            $stats[] = ['mean' => $mean, 'se' => sqrt($var / $n)];
        }
        $rng = new SeededRandom(SeededRandom::seedFrom(array_map(
            static fn (array $v): int => (int) round($v['rev'] * 100) & 0xFFFFFFFF,
            $V
        )));
        $wins = array_fill(0, $k, 0);
        $loss = array_fill(0, $k, 0.0);
        $beat = array_fill(0, $k, 0);
        $sample = array_fill(0, $k, 0.0);
        for ($d = 0; $d < $draws; $d++) {
            $best = -INF;
            $bi = 0;
            for ($j = 0; $j < $k; $j++) {
                $sample[$j] = $stats[$j]['mean'] + $stats[$j]['se'] * $rng->normal();
                if ($sample[$j] > $best) {
                    $best = $sample[$j];
                    $bi = $j;
                }
            }
            $wins[$bi]++;
            for ($j = 0; $j < $k; $j++) {
                $loss[$j] += $best - $sample[$j];
                if ($j > 0 && $sample[$j] > $sample[0]) {
                    $beat[$j]++;
                }
            }
        }
        $rows = [];
        foreach ($V as $j => $v) {
            $row = [
                'name' => $v['name'],
                'revenue' => $v['rev'],
                'revenue_per_visitor' => $stats[$j]['mean'],
                'standard_error' => $stats[$j]['se'],
                'chance_best' => $wins[$j] / $draws,
                'expected_loss_per_visitor' => $loss[$j] / $draws,
            ];
            if ($j > 0) {
                $row['chance_beats_control'] = $beat[$j] / $draws;
            }
            $rows[] = $row;
        }
        $ranked = $rows;
        usort($ranked, static fn (array $x, array $y): int => $y['chance_best'] <=> $x['chance_best']);

        return ['versions' => $rows, 'best' => $ranked[0]['name'], 'chance_best' => $ranked[0]['chance_best']];
    }

    /**
     * One plain sentence that says what the numbers say and what to do, for
     * every surface to show as it is.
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
        // The sentence names no count of visitors: a role that may not see a
        // test's figures still reads it (CampaignFigures::SPLIT_TEST, masked()).
        $seen = array_sum(array_map(static fn (array $v): int => (int) ($v['visitors'] ?? 0), $a['versions']));
        $more = static function () use ($plan, $seen): string {
            // No wait is promised for a difference that is not there, or one
            // under the floor the checker's plan is sized at.
            $wait = $plan['more_visitors_to_call'];
            $days = $plan['more_days_to_call'];
            $lift = $plan['observed_lift_to_call'];
            if ($lift !== null && $lift < self::SEEN_FLOOR) {
                return '';
            }
            if ($days !== null && $days > 0) {
                $text = ' About ' . ($days === 1 ? '1 more day' : number_format($days) . ' more days') . ' at the current traffic';
            } elseif ($days === null && $wait !== null && $wait > 0 && $seen > 0) {
                $text = ' About ' . rtrim(rtrim(number_format(($seen + $wait) / $seen, 1), '0'), '.') . ' times the visitors so far';
            } else {
                return '';
            }

            return $text . ' would confirm the ' . ($lift === null ? '' : rtrim(rtrim(number_format($lift * 100, 1), '0'), '.') . '% ')
                . 'difference it shows now, if it is real.';
        };
        // Why the call the numbers lean to waits: a test read every day
        // before it has these calls a winner on luck.
        $waits = static function () use ($a, $more): string {
            $parts = [];
            $heldBy = $a['verdict']['held_by'];
            if (in_array('few_conversions', $heldBy, true)) {
                $parts[] = 'the versions have ' . (self::MIN_CONVERSIONS * count($a['versions'])) . ' conversions between them';
            }
            if (in_array('short_run', $heldBy, true)) {
                $parts[] = 'the test has run a week';
            }
            $confirm = in_array('sample_size', $heldBy, true) ? $more() : '';
            if (in_array('sample_size', $heldBy, true) && $confirm === '') {
                $parts[] = 'it has the visitors to confirm the difference';
            }
            $last = array_pop($parts);
            $list = $parts === [] ? $last : implode(', ', $parts) . ' and ' . $last;

            return ($last === null ? '' : ' It calls a result once ' . $list . '.') . $confirm;
        };
        // A version leads only when it converts at a higher rate than every other.
        $leads = true;
        foreach ($a['versions'] as $v) {
            if ($v['name'] !== $best['name'] && $v['conversion_rate'] >= $best['conversion_rate']) {
                $leads = false;
            }
        }

        return match ($a['verdict']['kind']) {
            'srm' => 'The traffic did not split as the test\'s weights say (' . $a['sample_ratio']['furthest_off']
                . ' is furthest off, p = ' . sprintf('%.2g', $a['sample_ratio']['p_value'])
                . '), so these results cannot be trusted: find what sends visitors unevenly before reading them.',
            'winner' => $best['name'] . ' wins: ' . $aPct($best['chance_best']) . ' chance it converts best, and '
                . ($best['lift'] !== null ? 'at least ' . $pct($best['lift_low']) . ' better than ' . $control : $control . ' has not converted') . '.',
            'control' => $control . ' (the control) is best: ' . $aPct($best['chance_best'])
                . ' chance it converts best, and no challenger is likely to beat it.',
            'flat' => 'No version is more than ' . $pct($a['settings']['mde']) . ' apart from ' . $control
                . ': pick whichever is easier to keep.',
            'beats_control' => $best['name'] . ' beats ' . $control . ' (' . $aPct($best['chance_beats_control'])
                . ' chance), but it is not yet clear which challenger is best.' . $more(),
            default => 'Too early to call: ' . ($leads
                ? $best['name'] . ' leads with ' . $aPct($best['chance_best']) . ' chance of being best.'
                : 'no version converts better than the others yet.')
                . ($a['verdict']['held'] !== null ? $waits() : $more()),
        };
    }
}
