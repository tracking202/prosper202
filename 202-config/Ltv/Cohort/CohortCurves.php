<?php

declare(strict_types=1);

namespace Prosper202\Ltv\Cohort;

/**
 * Retention curves fitted to monthly customer cohorts, extended past what each
 * cohort has seen, with ranges. It is a port of a JavaScript model, and
 * CohortCurvesParityTest holds it to that model's recorded answers, so a
 * change here is a change there; the one deliberate difference is the
 * comparison of newer cohorts with older ones (`trend`, `verdict`), whose
 * test the reference gets wrong (trend()).
 *
 * A cohort is the customers whose first payment fell in one month,
 * counted again in each month after (`counts[t]`, customers still active t
 * months on; counts[0] is the cohort). Retention follows a shifted
 * beta-geometric curve, S(t) = B(a, b + t) / B(a, b): each customer churns
 * with their own monthly chance, the chances spread as a beta distribution,
 * so the survivors are ever more loyal and the curve flattens rather than
 * falling at one rate. One curve is fitted to all cohorts together; each
 * cohort's own curve is pulled toward it (a prior of 0.45 on the log scale),
 * so a cohort with three months of history leans on the others.
 *
 * Months active per starting customer over 12, 24 and 36 months is a cohort's
 * own retention where it has it and its fitted curve after, discounted at the
 * annual rate. Its 10th to 90th percentile range comes from 300 draws of the
 * curve's parameters (the fit's Laplace approximation); the all-cohort range
 * from 120 refits on cohorts drawn with replacement. Both say how far chance
 * in who joined could move the answer; neither covers the curve's shape
 * being wrong past the months observed. The draws use a seeded generator,
 * so the same cohorts give the same answer. CohortReport gives months active
 * and lifetime value from CohortValue instead (these read 3 to 6% off in
 * simulation, and their ranges held the true value far less often than they
 * said); they stay here because the reference model has them.
 */
final class CohortCurves
{
    /** The months over which months active and lifetime value are given. */
    public const array HORIZONS = [12, 24, 36];

    /** How many months the fitted curves are given for, from month 0. */
    public const int CURVE_MONTHS = 36;

    /** The months at which newer cohorts are compared with older ones. */
    public const array TREND_MONTHS = [1, 3, 6, 12];

    /** Cohorts that have reached a month before a trend at it is measured. */
    public const int TREND_MIN_COHORTS = 4;

    /** Cohorts that have reached month 3 before the verdict reads month 3 rather than month 1. */
    public const int VERDICT_MIN_COHORTS = 5;

    /** The verdict's two-sided significance level: identical cohorts are called different at most this often. */
    public const float VERDICT_ALPHA = 0.05;

    /** A cohort counts as seasoned once it has this many months after its first. */
    public const int SEASONED_MONTHS = 3;

    private const float TAU = 0.45;
    private const int DRAWS = 300;
    private const int REFITS = 120;
    private const int SEED = 97531;
    private const float WEIGHT_CAP = 400.0;
    private const array START = [0.0, 0.7];

    private const array LANCZOS = [
        0.99999999999980993, 676.5203681218851, -1259.1392167224028, 771.32342877765313,
        -176.61502916214059, 12.507343278686905, -0.13857109526572012, 9.9843695780195716e-6,
        1.5056327351493116e-7,
    ];

    /** @var int xorshift state */
    private int $state;

    private function __construct()
    {
        $this->state = self::SEED;
    }

    /**
     * Fit the cohorts. Each is ['key' => months since year 0 (year * 12 +
     * month - 1), 'counts' => customers active at month 0, 1, ...], counts[0]
     * above zero; they are read in key order. Null when no cohort has a month
     * after its first, since there is no retention to fit.
     *
     * With $perCohort false only the all-cohort curve and its range are
     * worked out (`cohorts`, `spread` and `recent` are empty), for reading
     * many traffic sources at once.
     *
     * A cohort that started with fewer than $minCustomers customers is fitted
     * and given its curve, and left out of what compares cohorts with each
     * other (`trend`, `verdict`, `spread`, `recent`): a handful of customers
     * says more about the handful than about when they arrived. 0, the
     * reference model's, leaves none out.
     *
     * @param list<array{key: int, counts: list<int|float>}> $cohorts
     * @return ?array<string, mixed>
     */
    public static function analyse(
        array $cohorts,
        float $annualDiscount,
        bool $perCohort = true,
        int $minCustomers = 0
    ): ?array {
        return (new self())->run($cohorts, $annualDiscount, $perCohort, $minCustomers);
    }

    /**
     * @param list<array{key: int, counts: list<int|float>}> $input
     * @return ?array<string, mixed>
     */
    private function run(array $input, float $annualDiscount, bool $perCohort, int $minCustomers): ?array
    {
        $cs = self::prepared($input, $minCustomers);
        $usable = array_values(array_filter($cs, static fn (array $c): bool => $c['T'] >= 1));
        if ($usable === []) {
            return null;
        }

        $pooled = self::tally($usable);
        $pooledNll = static fn (array $x): float => self::tallyNll($x, $pooled)
            + 1e-3 * ($x[0] * $x[0] + $x[1] * $x[1]);
        $pool = self::nelder($pooledNll, self::START, 400);

        $dm = static fn (int $t): float => (1 + $annualDiscount) ** (-$t / 12);
        $out = [];
        if ($perCohort) {
            $prior = static fn (array $x): float => (($x[0] - $pool[0]) ** 2 + ($x[1] - $pool[1]) ** 2)
                / (2 * self::TAU * self::TAU);
            foreach ($cs as $j => $c) {
                $fn = static fn (array $x): float => ($c['T'] >= 1 ? self::nll($x, $c['w']) : 0.0) + $prior($x);
                $x = $c['T'] >= 1 ? self::nelder($fn, $pool, 250) : $pool;
                $cs[$j]['x'] = $x;
                $cs[$j]['cov'] = self::laplace($fn, $x);
            }
            $curveVal = static function (array $c, array $x, int $h) use ($dm): float {
                $s = 0.0;
                $st = self::surv($x, $c['T']);
                for ($t = 0; $t < $h; $t++) {
                    $v = $t <= $c['T'] ? $c['r'][$t] : $c['r'][$c['T']] * ($st > 1e-12 ? self::surv($x, $t) / $st : 0.0);
                    $s += $v * $dm($t);
                }

                return $s;
            };
            foreach ($cs as $j => $c) {
                $l = $c['cov'];
                $a = sqrt(max(1e-12, $l[0][0]));
                $b = $l[1][0] / $a;
                $d = sqrt(max(1e-12, $l[1][1] - $b * $b));
                $draws = array_fill(0, count(self::HORIZONS), []);
                for ($k = 0; $k < self::DRAWS; $k++) {
                    $z1 = $this->gauss();
                    $z2 = $this->gauss();
                    $x = [$c['x'][0] + $a * $z1, $c['x'][1] + $b * $z1 + $d * $z2];
                    foreach (self::HORIZONS as $i => $h) {
                        $draws[$i][] = $curveVal($c, $x, $h);
                    }
                }
                $months = [];
                foreach (self::HORIZONS as $i => $h) {
                    $months[] = [
                        'h' => $h,
                        'mid' => $curveVal($c, $c['x'], $h),
                        'lo' => self::quant($draws[$i], 0.1),
                        'hi' => self::quant($draws[$i], 0.9),
                    ];
                }
                $cs[$j]['months'] = $months;
            }
        }

        $refits = count($usable) >= 3 ? self::REFITS : 0;
        $refitValues = array_fill(0, count(self::HORIZONS), []);
        $refitCurves = [];
        $n = count($usable);
        for ($k = 0; $k < $refits; $k++) {
            $pick = [];
            for ($i = 0; $i < $n; $i++) {
                $pick[] = $usable[(int) floor($this->next() * $n)];
            }
            $drawn = self::tally($pick);
            $x = self::nelder(
                static fn (array $x2): float => self::tallyNll($x2, $drawn)
                    + 1e-3 * ($x2[0] * $x2[0] + $x2[1] * $x2[1]),
                $pool,
                200
            );
            $refitCurves[] = $x;
            foreach (self::HORIZONS as $i => $h) {
                $s = 0.0;
                for ($t = 0; $t < $h; $t++) {
                    $s += self::surv($x, $t) * $dm($t);
                }
                $refitValues[$i][] = $s;
            }
        }
        $blend = [];
        foreach (self::HORIZONS as $i => $h) {
            $s = 0.0;
            for ($t = 0; $t < $h; $t++) {
                $s += self::surv($pool, $t) * $dm($t);
            }
            $blend[] = [
                'h' => $h,
                'mid' => $s,
                'lo' => $refits > 0 ? self::quant($refitValues[$i], 0.1) : null,
                'hi' => $refits > 0 ? self::quant($refitValues[$i], 0.9) : null,
            ];
        }
        $curve = [];
        for ($t = 0; $t <= self::CURVE_MONTHS; $t++) {
            $band = $refitCurves === [] ? null : array_map(static fn (array $x): float => self::surv($x, $t), $refitCurves);
            $curve[] = [
                't' => $t,
                's' => self::surv($pool, $t),
                'lo' => $band === null ? null : self::quant($band, 0.1),
                'hi' => $band === null ? null : self::quant($band, 0.9),
            ];
        }

        $compared = array_values(array_filter($cs, static fn (array $c): bool => $c['compared']));
        $trend = self::trend($compared);
        $out['pool'] = $pool;
        $out['curve'] = $curve;
        $out['blend'] = $blend;
        $out['trend'] = $trend;
        $out['verdict'] = self::verdict($trend);
        $out['spread'] = [];
        $out['recent'] = null;
        $out['recentKeys'] = [];
        $out['cohorts'] = [];
        if ($perCohort) {
            $seasoned = array_values(array_filter(
                $compared,
                static fn (array $c): bool => $c['T'] >= self::SEASONED_MONTHS
            ));
            foreach (self::HORIZONS as $i => $h) {
                if (count($seasoned) < 3) {
                    $out['spread'][] = null;
                    continue;
                }
                $v = array_map(static fn (array $c): float => $c['months'][$i]['mid'], $seasoned);
                sort($v);
                $out['spread'][] = ['lo' => $v[0], 'hi' => $v[count($v) - 1]];
            }
            $recent = array_slice($seasoned, -3);
            if ($recent !== []) {
                $out['recent'] = [];
                foreach (self::HORIZONS as $i => $h) {
                    $num = 0.0;
                    $den = 0.0;
                    foreach ($recent as $c) {
                        $num += $c['months'][$i]['mid'] * $c['wt'];
                        $den += $c['wt'];
                    }
                    $out['recent'][] = $num / $den;
                }
                $out['recentKeys'] = array_map(static fn (array $c): int => $c['key'], $recent);
            }
            foreach ($cs as $c) {
                $fit = [];
                $st = max(1e-12, self::surv($c['x'], $c['T']));
                for ($t = 0; $t <= self::CURVE_MONTHS; $t++) {
                    $fit[] = $t <= $c['T'] ? $c['r'][$t] : $c['r'][$c['T']] * self::surv($c['x'], $t) / $st;
                }
                $out['cohorts'][] = ['key' => $c['key'], 'x' => $c['x'], 'months' => $c['months'], 'fit' => $fit];
            }
        }

        return $out;
    }

    /**
     * The newer-against-older comparison alone (`trend` and `verdict` of
     * analyse()), without fitting any curve.
     *
     * @param list<array{key: int, counts: list<int|float>}> $cohorts
     * @return array{trend: list<array<string, mixed>>, verdict: ?array<string, mixed>}
     */
    public static function comparison(array $cohorts, int $minCustomers = 0): array
    {
        $compared = array_values(array_filter(
            self::prepared($cohorts, $minCustomers),
            static fn (array $c): bool => $c['compared']
        ));
        $trend = self::trend($compared);

        return ['trend' => $trend, 'verdict' => self::verdict($trend)];
    }

    /**
     * The cohorts in key order, each with its months observed (T), counts
     * held to never rise (w), shares of its first month (r), weight and size.
     *
     * @param list<array{key: int, counts: list<int|float>}> $input
     * @return list<array<string, mixed>>
     */
    private static function prepared(array $input, int $minCustomers): array
    {
        usort($input, static fn (array $x, array $y): int => $x['key'] <=> $y['key']);
        $cs = [];
        foreach ($input as $i => $cohort) {
            $vals = array_map('floatval', array_values($cohort['counts']));
            if ($vals === [] || !($vals[0] > 0)) {
                throw new \InvalidArgumentException('A cohort needs customers in its first month');
            }
            $w = $vals;
            for ($t = 1, $n = count($w); $t < $n; $t++) {
                if ($w[$t] > $w[$t - 1] + 1e-9) {
                    $w[$t] = $w[$t - 1];
                }
            }
            $base = $vals[0];
            $cs[] = [
                'key' => (int) $cohort['key'],
                'i' => $i,
                'T' => count($vals) - 1,
                'w' => $w,
                'r' => array_map(static fn (float $v): float => $v / $base, $vals),
                'wt' => min(self::WEIGHT_CAP, $base),
                'n' => $base,
                'compared' => $base >= $minCustomers,
            ];
        }

        return $cs;
    }

    /**
     * Newer cohorts against older ones at each of TREND_MONTHS, over the
     * cohorts that have reached it: the change in retention at that month
     * per month of cohort, and whether it is more than chance.
     *
     * A cohort's retention at month k is a share of its customers, so even
     * identical cohorts differ by binomial chance, more for small ones; and
     * real cohorts differ by more than that (a season, a promotion). The
     * test is a meta-regression of each cohort's share on its month with
     * both: each cohort weighed by 1 / (p(1 - p) / n + tau^2), p the pooled
     * share (what every cohort would keep if none differed), tau^2 the
     * spread beyond chance (DerSimonian-Laird), and the slope's standard
     * error by Knapp-Hartung, never below what binomial chance alone gives,
     * read against Student's t with cohorts - 2 degrees of freedom. A |t| of
     * 2 read as significant on three or four cohorts called one comparison
     * in four "better" or "worse" between identical cohorts; this test calls
     * at most one in twenty (CohortTrendTest).
     *
     * The average of the oldest and newest thirds is given beside it, to read.
     *
     * @param list<array<string, mixed>> $cs
     * @return list<array<string, mixed>>
     */
    private static function trend(array $cs): array
    {
        $trend = [];
        foreach (self::TREND_MONTHS as $k) {
            $pts = array_values(array_filter($cs, static fn (array $c): bool => $c['T'] >= $k));
            $m = count($pts);
            if ($m < self::TREND_MIN_COHORTS) {
                continue;
            }
            $test = self::slopeTest(
                array_map(static fn (array $c): float => (float) $c['key'], $pts),
                array_map(static fn (array $c): float => max(0.0, min(1.0, $c['r'][$k])), $pts),
                array_map(static fn (array $c): float => $c['n'], $pts)
            );
            $third = max(1, intdiv($m, 3));
            $old = array_slice($pts, 0, $third);
            $new = array_slice($pts, -$third);
            $avg = static function (array $g) use ($k): float {
                $num = 0.0;
                $den = 0.0;
                foreach ($g as $c) {
                    $num += $c['r'][$k] * $c['wt'];
                    $den += $c['wt'];
                }

                return $num / $den;
            };
            $trend[] = [
                'k' => $k,
                'n' => $m,
                'slope' => $test['slope'],
                'se' => $test['se'],
                't' => $test['t'],
                'df' => $m - 2,
                'p' => $test['p'],
                'oldAvg' => $avg($old),
                'newAvg' => $avg($new),
                'oldKeys' => [$old[0]['key'], $old[count($old) - 1]['key']],
                'newKeys' => [$new[0]['key'], $new[count($new) - 1]['key']],
            ];
        }

        return $trend;
    }

    /**
     * The slope of shares $y on $x, cohorts of $n customers, as trend()
     * describes: slope, its standard error (null when there is no spread to
     * read), t and the two-sided p-value on count($x) - 2 degrees of freedom.
     *
     * @param list<float> $x
     * @param list<float> $y
     * @param list<float> $n
     * @return array{slope: float, se: ?float, t: float, p: float}
     */
    public static function slopeTest(array $x, array $y, array $n): array
    {
        $m = count($x);
        if ($m < 3 || count($y) !== $m || count($n) !== $m) {
            throw new \InvalidArgumentException('A slope test needs three or more cohorts, each with a share and a size');
        }
        $sumN = array_sum($n);
        $pooled = 0.0;
        foreach ($y as $i => $v) {
            $pooled += $v * $n[$i];
        }
        $pooled /= $sumN;
        $flat = ['slope' => 0.0, 'se' => null, 't' => 0.0, 'p' => 1.0];
        if ($pooled <= 0.0 || $pooled >= 1.0) {
            return $flat;
        }
        $v = array_map(static fn (float $size): float => $pooled * (1 - $pooled) / $size, $n);
        $fit = static function (array $w) use ($x, $y): array {
            $sw = array_sum($w);
            $mx = 0.0;
            $my = 0.0;
            foreach ($w as $i => $wi) {
                $mx += $wi * $x[$i];
                $my += $wi * $y[$i];
            }
            $mx /= $sw;
            $my /= $sw;
            $sxx = 0.0;
            $sxy = 0.0;
            foreach ($w as $i => $wi) {
                $sxx += $wi * ($x[$i] - $mx) ** 2;
                $sxy += $wi * ($x[$i] - $mx) * ($y[$i] - $my);
            }
            $slope = $sxx > 0 ? $sxy / $sxx : 0.0;
            $q = 0.0;
            foreach ($w as $i => $wi) {
                $q += $wi * ($y[$i] - $my - $slope * ($x[$i] - $mx)) ** 2;
            }

            return ['sw' => $sw, 'mx' => $mx, 'sxx' => $sxx, 'slope' => $slope, 'q' => $q];
        };
        $w = array_map(static fn (float $vi): float => 1 / $vi, $v);
        $fixed = $fit($w);
        if (!($fixed['sxx'] > 0)) {
            return $flat;
        }
        $sw2 = 0.0;
        $sw2x2 = 0.0;
        foreach ($w as $i => $wi) {
            $sw2 += $wi * $wi;
            $sw2x2 += $wi * $wi * ($x[$i] - $fixed['mx']) ** 2;
        }
        $c = $fixed['sw'] - $sw2 / $fixed['sw'] - $sw2x2 / $fixed['sxx'];
        $tau2 = $c > 0 ? max(0.0, ($fixed['q'] - ($m - 2)) / $c) : 0.0;
        $re = $fit(array_map(static fn (float $vi): float => 1 / ($vi + $tau2), $v));
        $se = sqrt(max(1.0, $re['q'] / ($m - 2)) / $re['sxx']);
        $t = $re['slope'] / $se;

        return ['slope' => $re['slope'], 'se' => $se, 't' => $t, 'p' => self::tTwoSided($t, $m - 2)];
    }

    /** P(|T| >= |t|) for Student's t with $df degrees of freedom. */
    public static function tTwoSided(float $t, int $df): float
    {
        if ($df < 1) {
            throw new \InvalidArgumentException('Student\'s t needs a degree of freedom');
        }

        return self::betaRegularized($df / ($df + $t * $t), $df / 2, 0.5);
    }

    /** The regularized incomplete beta function I_x(a, b), by its continued fraction. */
    private static function betaRegularized(float $x, float $a, float $b): float
    {
        if ($x <= 0.0) {
            return 0.0;
        }
        if ($x >= 1.0) {
            return 1.0;
        }
        $front = exp(self::lgamma($a + $b) - self::lgamma($a) - self::lgamma($b) + $a * log($x) + $b * log(1 - $x));
        if ($x > ($a + 1) / ($a + $b + 2)) {
            return 1 - $front * self::betaFraction(1 - $x, $b, $a) / $b;
        }

        return $front * self::betaFraction($x, $a, $b) / $a;
    }

    /** The continued fraction of I_x(a, b) (modified Lentz). */
    private static function betaFraction(float $x, float $a, float $b): float
    {
        $tiny = 1e-300;
        $c = 1.0;
        $d = 1 - ($a + $b) * $x / ($a + 1);
        $d = 1 / (abs($d) < $tiny ? $tiny : $d);
        $h = $d;
        for ($m = 1; $m <= 300; $m++) {
            $m2 = 2 * $m;
            $num = $m * ($b - $m) * $x / (($a + $m2 - 1) * ($a + $m2));
            $d = 1 + $num * $d;
            $d = 1 / (abs($d) < $tiny ? $tiny : $d);
            $c = 1 + $num / $c;
            $c = abs($c) < $tiny ? $tiny : $c;
            $h *= $d * $c;
            $num = -($a + $m) * ($a + $b + $m) * $x / (($a + $m2) * ($a + $m2 + 1));
            $d = 1 + $num * $d;
            $d = 1 / (abs($d) < $tiny ? $tiny : $d);
            $c = 1 + $num / $c;
            $c = abs($c) < $tiny ? $tiny : $c;
            $delta = $d * $c;
            $h *= $delta;
            if (abs($delta - 1) < 3e-14) {
                break;
            }
        }

        return $h;
    }

    /**
     * The one comparison that speaks for the account, chosen before its
     * result is seen: month 3 when VERDICT_MIN_COHORTS or more cohorts have
     * reached it, else month 1. It is better or worse when the slope's
     * p-value is below VERDICT_ALPHA, and flat otherwise; no other month is
     * tried after a flat answer, since trying several and keeping the
     * clearest finds a difference between identical cohorts far more often.
     *
     * @param list<array<string, mixed>> $trend
     * @return ?array{k: int, n: int, t: float, p: float, dir: string}
     */
    private static function verdict(array $trend): ?array
    {
        $main = null;
        foreach ($trend as $t) {
            if ($t['k'] === 3 && $t['n'] >= self::VERDICT_MIN_COHORTS) {
                $main = $t;
                break;
            }
        }
        if ($main === null) {
            foreach ($trend as $t) {
                if ($t['k'] === 1) {
                    $main = $t;
                    break;
                }
            }
        }
        if ($main === null) {
            return null;
        }
        $dir = $main['p'] < self::VERDICT_ALPHA ? ($main['slope'] > 0 ? 'better' : 'worse') : 'flat';

        return ['k' => $main['k'], 'n' => $main['n'], 't' => $main['t'], 'p' => $main['p'], 'dir' => $dir];
    }

    /**
     * The inverse of the negative log-likelihood's Hessian at its minimum,
     * by central differences; a prior-sized spread when it is not positive
     * definite.
     *
     * @param callable(list<float>): float $fn
     * @param list<float> $x
     * @return array{0: array{0: float, 1: float}, 1: array{0: float, 1: float}}
     */
    private static function laplace(callable $fn, array $x): array
    {
        $h = 1e-3;
        $f0 = $fn($x);
        $at = static function (int $i, int $j, float $di, float $dj) use ($fn, $x): float {
            $y = $x;
            $y[$i] += $di;
            $y[$j] += $dj;

            return $fn($y);
        };
        $hess = [[0.0, 0.0], [0.0, 0.0]];
        for ($i = 0; $i < 2; $i++) {
            for ($j = 0; $j < 2; $j++) {
                $hess[$i][$j] = $i === $j
                    ? ($at($i, $j, $h, 0) - 2 * $f0 + $at($i, $j, -$h, 0)) / ($h * $h)
                    : ($at($i, $j, $h, $h) - $at($i, $j, $h, -$h) - $at($i, $j, -$h, $h) + $at($i, $j, -$h, -$h))
                        / (4 * $h * $h);
            }
        }
        $det = $hess[0][0] * $hess[1][1] - $hess[0][1] * $hess[1][0];
        if ($det > 1e-12 && $hess[0][0] > 0) {
            return [
                [$hess[1][1] / $det, -$hess[0][1] / $det],
                [-$hess[1][0] / $det, $hess[0][0] / $det],
            ];
        }
        $v = self::TAU * self::TAU;

        return [[$v, 0.0], [0.0, $v]];
    }

    /** S(t) for parameters on the log scale. */
    public static function surv(array $x, int $t): float
    {
        $a = exp($x[0]);
        $b = exp($x[1]);

        return exp(self::lbeta($a, $b + $t) - self::lbeta($a, $b));
    }

    /**
     * The negative log-likelihood of a cohort's counts under the curve: each
     * customer lost at month t had the chance P(t) of leaving then, each one
     * still there at the end the chance S(T) of staying.
     *
     * @param list<float> $x
     * @param list<float> $vals
     */
    private static function nll(array $x, array $vals): float
    {
        $a = exp($x[0]);
        $b = exp($x[1]);
        $ll = 0.0;
        $p = $a / ($a + $b);
        $s = 1 - $p;
        $prev = $vals[0];
        $n = count($vals);
        for ($t = 1; $t < $n; $t++) {
            if ($t > 1) {
                $p = $p * ($b + $t - 2) / ($a + $b + $t - 1);
                $s -= $p;
            }
            $cur = min($prev, $vals[$t]);
            $lost = $prev - $cur;
            if ($lost > 0) {
                $ll += $lost * log(max(1e-300, $p));
            }
            $prev = $cur;
        }
        if ($n > 1) {
            $ll += $prev * log(max(1e-300, $s));
        }

        return -$ll;
    }

    /**
     * What nll() reads from a set of cohorts, summed over them: the
     * customers lost at each month and those still there at each last
     * month. nll() is a sum over months, so the set's likelihood is
     * tallyNll() of this, one pass over the months rather than one per
     * cohort.
     *
     * @param list<array{w: list<float>}> $cohorts
     * @return array{lost: array<int, float>, kept: array<int, float>, months: int}
     */
    private static function tally(array $cohorts): array
    {
        $lost = [];
        $kept = [];
        $months = 0;
        foreach ($cohorts as $c) {
            $vals = $c['w'];
            $n = count($vals);
            $prev = $vals[0];
            for ($t = 1; $t < $n; $t++) {
                $cur = min($prev, $vals[$t]);
                if ($prev - $cur > 0) {
                    $lost[$t] = ($lost[$t] ?? 0.0) + ($prev - $cur);
                }
                $prev = $cur;
            }
            if ($n > 1) {
                $kept[$n - 1] = ($kept[$n - 1] ?? 0.0) + $prev;
                $months = max($months, $n - 1);
            }
        }

        return ['lost' => $lost, 'kept' => $kept, 'months' => $months];
    }

    /**
     * nll() of every cohort tally() read, summed.
     *
     * @param list<float> $x
     * @param array{lost: array<int, float>, kept: array<int, float>, months: int} $tally
     */
    private static function tallyNll(array $x, array $tally): float
    {
        $a = exp($x[0]);
        $b = exp($x[1]);
        $ll = 0.0;
        $p = $a / ($a + $b);
        $s = 1 - $p;
        for ($t = 1; $t <= $tally['months']; $t++) {
            if ($t > 1) {
                $p = $p * ($b + $t - 2) / ($a + $b + $t - 1);
                $s -= $p;
            }
            if (isset($tally['lost'][$t])) {
                $ll += $tally['lost'][$t] * log(max(1e-300, $p));
            }
            if (isset($tally['kept'][$t])) {
                $ll += $tally['kept'][$t] * log(max(1e-300, $s));
            }
        }

        return -$ll;
    }

    private static function lbeta(float $a, float $b): float
    {
        return self::lgamma($a) + self::lgamma($b) - self::lgamma($a + $b);
    }

    /** log Γ(x), Lanczos (g = 7). */
    private static function lgamma(float $x): float
    {
        if ($x < 0.5) {
            return log(M_PI / sin(M_PI * $x)) - self::lgamma(1 - $x);
        }
        $x -= 1;
        $c = self::LANCZOS;
        $a = $c[0];
        $t = $x + 7 + 0.5;
        for ($i = 1; $i < 9; $i++) {
            $a += $c[$i] / ($x + $i);
        }

        return 0.5 * log(2 * M_PI) + ($x + 0.5) * log($t) - $t + log($a);
    }

    /**
     * nelder(), for the other cohort readers.
     *
     * @param callable(list<float>): float $fn
     * @param list<float> $x0
     * @return list<float>
     */
    public static function minimise(callable $fn, array $x0, int $iterations): array
    {
        return self::nelder($fn, $x0, $iterations);
    }

    /**
     * Nelder-Mead from $x0 with a first step of 0.5 on each axis.
     *
     * @param callable(list<float>): float $fn
     * @param list<float> $x0
     * @return list<float>
     */
    private static function nelder(callable $fn, array $x0, int $iterations): array
    {
        $n = count($x0);
        $p = [$x0];
        for ($i = 0; $i < $n; $i++) {
            $x = $x0;
            $x[$i] += 0.5;
            $p[] = $x;
        }
        $f = array_map($fn, $p);
        for ($it = 0; $it < $iterations; $it++) {
            $idx = array_keys($f);
            usort($idx, static fn (int $a, int $b): int => $f[$a] <=> $f[$b]);
            $p = array_map(static fn (int $i): array => $p[$i], $idx);
            $f = array_map(static fn (int $i): float => $f[$i], $idx);
            if (abs($f[$n] - $f[0]) < 1e-9 * (1 + abs($f[0]))) {
                break;
            }
            $c = array_fill(0, $n, 0.0);
            for ($i = 0; $i < $n; $i++) {
                for ($j = 0; $j < $n; $j++) {
                    $c[$j] += $p[$i][$j] / $n;
                }
            }
            $worst = $p[$n];
            $xr = [];
            $xe = [];
            $xc = [];
            foreach ($c as $j => $v) {
                $xr[] = $v + ($v - $worst[$j]);
                $xe[] = $v + 2 * ($v - $worst[$j]);
                $xc[] = $v + 0.5 * ($worst[$j] - $v);
            }
            $fr = $fn($xr);
            if ($fr < $f[0]) {
                $fe = $fn($xe);
                if ($fe < $fr) {
                    $p[$n] = $xe;
                    $f[$n] = $fe;
                } else {
                    $p[$n] = $xr;
                    $f[$n] = $fr;
                }
            } elseif ($fr < $f[$n - 1]) {
                $p[$n] = $xr;
                $f[$n] = $fr;
            } else {
                $fc = $fn($xc);
                if ($fc < $f[$n]) {
                    $p[$n] = $xc;
                    $f[$n] = $fc;
                } else {
                    for ($i = 1; $i <= $n; $i++) {
                        foreach ($p[$i] as $j => $v) {
                            $p[$i][$j] = $p[0][$j] + 0.5 * ($v - $p[0][$j]);
                        }
                        $f[$i] = $fn($p[$i]);
                    }
                }
            }
        }
        $best = 0;
        for ($i = 1; $i <= $n; $i++) {
            if ($f[$i] < $f[$best]) {
                $best = $i;
            }
        }

        return $p[$best];
    }

    /** @param list<float> $values */
    private static function quant(array $values, float $q): float
    {
        sort($values);
        $i = (count($values) - 1) * $q;
        $lo = (int) floor($i);
        $hi = min(count($values) - 1, $lo + 1);

        return $values[$lo] + ($values[$hi] - $values[$lo]) * ($i - $lo);
    }

    /** A uniform draw in (0, 1): xorshift32 as the JavaScript model runs it on 32-bit integers. */
    private function next(): float
    {
        $x = $this->state;
        $x = ($x ^ ($x << 13)) & 0xFFFFFFFF;
        $signed = $x >= 0x80000000 ? $x - 0x100000000 : $x;
        $x = ($x ^ ($signed >> 17)) & 0xFFFFFFFF;
        $x = ($x ^ ($x << 5)) & 0xFFFFFFFF;
        $this->state = $x;

        return ($x + 0.5) / 4294967296;
    }

    private function gauss(): float
    {
        return sqrt(-2 * log($this->next())) * cos(2 * M_PI * $this->next());
    }
}
