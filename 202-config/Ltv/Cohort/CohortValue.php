<?php

declare(strict_types=1);

namespace Prosper202\Ltv\Cohort;

/**
 * What a starting customer brings over 12, 24 and 36 months, in months active
 * and in revenue, read from the cohorts month by month of age rather than
 * through a fitted retention curve, with a range.
 *
 * Revenue: what each cohort was paid in each month of its age is known in
 * full once the month is over (a customer's next payment is not missing from
 * a month that has passed), so a cohort's own months are taken as they are.
 * A younger cohort's months still to come are its own revenue so far carried
 * forward by how revenue grew, month of age by month of age, in the cohorts
 * that have reached those months (the chain ladder: the growth from month t
 * to t + 1 is the sum of those cohorts' revenue to t + 1 over the sum to t).
 * Past the oldest cohort's age the monthly revenue follows a decay fitted to
 * the revenue per starting customer at each month of age (k · S(t), S the
 * shifted beta-geometric curve CohortCurves fits to retention).
 *
 * Months active are read the same way from the customers counted active,
 * through a month more settled than retention's
 * (CohortReport::ACTIVE_MATURING_MISS): unlike
 * revenue, a month's count can still rise when a customer between payments
 * pays again, and what it misses is carried forward by every later month.
 *
 * Why not months active times a revenue rate, as before: revenue per active
 * month is higher for customers who leave soon (they pay in more of the few
 * months they stay), so as a cohort ages and its loyal customers are left a
 * single rate read the later months high; and the fitted curve, read through
 * a settled month, ran short at 12 months and long at 36. Simulated with
 * three kinds of buyers, the old figure read 3% low at 12 months and 5.5%
 * high at 36 (12.5% high where customers left faster); this one reads within
 * 2% (CohortValueTest).
 *
 * The range is LEVEL of the value: REPLICATES redraws of each cohort's
 * customers (how many stopped at each month of age, and the revenue with
 * them), each carried forward again, the decay refitted. Where months are
 * past the oldest cohort the range also takes in a curve that stops
 * flattening (each month losing what the fitted curve loses at the oldest
 * cohort's age), since a decay fitted to the months seen can be wrong about
 * the months not seen. Read at its 5th and 95th percentiles the bootstrap
 * held the true value 85 to 90% of the time in simulation, so its
 * percentiles are read at BOOTSTRAP_LEVEL, which held it 89 to 97% of the
 * time at each horizon (100 seeds in each of three worlds; the old range,
 * said to hold it 8 times in 10, held it at 36 months once in 10).
 *
 * What neither the value nor its range sees: newer cohorts that will not go
 * on as older ones did at the same age. Their later months are taken from
 * the older cohorts, so when a third of the customers joined under faster
 * churn the value read 3% high at 12 months and 11% high at 36, and the range
 * missed (CohortValueTest::testNewerCohortsThatChangeAreNotCaughtUp()).
 * Months active for a young account whose customers go months between
 * payments read short: with eight months of cohorts, 10% at 12 months.
 */
final class CohortValue
{
    /** How often the range is meant to hold the true value. */
    public const float LEVEL = 0.9;

    /** The bootstrap percentiles the range is read at (see the class comment). */
    public const float BOOTSTRAP_LEVEL = 0.95;

    public const int REPLICATES = 200;

    private const int SEED = 24681;
    private const array START = [0.0, 0.7];

    private int $state = self::SEED;

    private function __construct()
    {
    }

    /**
     * $cohorts run to the last complete month, counts not cut; months active
     * are read through $activeEdge, a month key.
     *
     * @param list<array{key: int, counts: list<int>, revenue: list<float>}> $cohorts
     * Months active are null when no cohort has a month after its first
     * through $activeEdge: there is nothing to carry them forward by.
     *
     * @return array{
     *     months: ?list<array{h: int, mid: float, lo: float, hi: float}>,
     *     revenue: list<array{h: int, mid: float, lo: float, hi: float}>,
     *     cohorts: list<array{months: ?list<array{h: int, mid: float, lo: float, hi: float}>,
     *         revenue: list<array{h: int, mid: float, lo: float, hi: float}>}>
     * }
     */
    public static function estimate(array $cohorts, int $activeEdge, float $annualDiscount): array
    {
        foreach ($cohorts as $c) {
            if (!(($c['counts'][0] ?? 0) > 0)) {
                throw new \InvalidArgumentException('A cohort needs customers in its first month');
            }
            if (count($c['revenue']) !== count($c['counts'])) {
                throw new \InvalidArgumentException('A cohort has revenue for each month it has counts for');
            }
        }
        $active = false;
        foreach ($cohorts as $c) {
            $active = $active || min(count($c['counts']), $activeEdge - $c['key'] + 1) > 1;
        }
        $dm = [];
        for ($t = 0; $t < max(CohortCurves::HORIZONS); $t++) {
            $dm[] = (1 + $annualDiscount) ** (-$t / 12);
        }
        $self = new self();
        $point = $self->both($cohorts, $activeEdge, $dm, null);
        $draws = [];
        for ($b = 0; $b < self::REPLICATES; $b++) {
            $drawn = array_map(fn (array $c): array => $self->redraw($c), $cohorts);
            $draws[] = $self->both($drawn, $activeEdge, $dm, $point);
        }

        $ranges = static function (callable $pick) use ($point, $draws): array {
            $out = [];
            foreach (CohortCurves::HORIZONS as $i => $h) {
                [$mid] = $pick($point)[$i];
                $flattening = [];
                $falling = [];
                foreach ($draws as $d) {
                    [$f, $g] = $pick($d)[$i];
                    $flattening[] = $f;
                    $falling[] = $g;
                }
                $q = (1 - self::BOOTSTRAP_LEVEL) / 2;
                $out[] = [
                    'h' => $h,
                    'mid' => $mid,
                    'lo' => min(self::quant($flattening, $q), self::quant($falling, $q)),
                    'hi' => max(self::quant($flattening, 1 - $q), self::quant($falling, 1 - $q)),
                ];
            }

            return $out;
        };

        $answer = [
            'months' => $active ? $ranges(static fn (array $d): array => $d['months']['all']) : null,
            'revenue' => $ranges(static fn (array $d): array => $d['revenue']['all']),
            'cohorts' => [],
        ];
        foreach (array_keys($cohorts) as $j) {
            $answer['cohorts'][] = [
                'months' => $active ? $ranges(static fn (array $d): array => $d['months']['each'][$j]) : null,
                'revenue' => $ranges(static fn (array $d): array => $d['revenue']['each'][$j]),
            ];
        }

        return $answer;
    }

    /**
     * Months active and revenue for one set of cohorts.
     *
     * @param list<array{key: int, counts: list<int>, revenue: list<float>}> $cohorts
     * @param list<float> $dm
     * @param ?array<string, mixed> $from the point estimate, whose decay starts each refit
     * @return array<string, mixed>
     */
    private function both(array $cohorts, int $activeEdge, array $dm, ?array $from): array
    {
        $counts = [];
        $revenue = [];
        foreach ($cohorts as $c) {
            $n = (float) $c['counts'][0];
            $counts[] = ['n' => $n, 's' => array_map('floatval', array_slice($c['counts'], 0, max(1, $activeEdge - $c['key'] + 1)))];
            $revenue[] = ['n' => $n, 's' => $c['revenue']];
        }

        return [
            'months' => self::project($counts, $dm, $from['months']['x'] ?? self::START),
            'revenue' => self::project($revenue, $dm, $from['revenue']['x'] ?? self::START),
        ];
    }

    /**
     * Each cohort's amount per month of age carried forward (see the class
     * comment), per starting customer at each horizon: for the cohorts
     * together ('all') and each one ('each'), as [flattening decay, decay
     * held at its last rate].
     *
     * @param list<array{n: float, s: list<float>}> $cs
     * @param list<float> $dm
     * @param list<float> $x0
     * @return array{all: list<array{0: float, 1: float}>, each: list<list<array{0: float, 1: float}>>, x: list<float>}
     */
    public static function project(array $cs, array $dm, array $x0 = self::START): array
    {
        $months = count($dm);
        $top = 0;
        $customers = 0.0;
        $cum = [];
        foreach ($cs as $j => $c) {
            $top = max($top, count($c['s']) - 1);
            $customers += $c['n'];
            $run = 0.0;
            foreach ($c['s'] as $t => $v) {
                $run += $v;
                $cum[$j][$t] = $run;
            }
        }
        // Growth from each month of age to the next, over the cohorts that
        // reached it, and the amount per starting customer at each month.
        $growth = [];
        $perCustomer = [];
        $reached = [];
        for ($t = 1; $t <= $top; $t++) {
            $to = 0.0;
            $from = 0.0;
            $amount = 0.0;
            $n = 0.0;
            foreach ($cs as $j => $c) {
                if (count($c['s']) - 1 >= $t) {
                    $to += $cum[$j][$t];
                    $from += $cum[$j][$t - 1];
                    $amount += $c['s'][$t];
                    $n += $c['n'];
                }
            }
            $growth[$t] = $from > 0 ? $to / $from : 1.0;
            $perCustomer[$t] = $n > 0 ? max(0.0, $amount / $n) : 0.0;
            $reached[$t] = $n;
        }

        // Each cohort's months through the oldest cohort's age.
        $each = [];
        foreach ($cs as $j => $c) {
            $own = count($c['s']) - 1;
            $prev = 0.0;
            $inc = array_fill(0, max($months, $top + 1), 0.0);
            for ($t = 0; $t <= $top; $t++) {
                $v = $t <= $own ? $cum[$j][$t] : $prev * $growth[$t];
                $inc[$t] = $v - $prev;
                $prev = $v;
            }
            $each[$j] = ['inc' => $inc, 'top' => $prev];
        }

        // Past it: the fitted decay, at the level the cohorts reached.
        $x = $x0;
        $flat = array_fill(0, $months, 0.0);
        $held = array_fill(0, $months, 0.0);
        if ($months > $top + 1 && $top >= 1) {
            [$k, $x] = self::decay($perCustomer, $reached, $x0);
            $s = self::curve($x, $months);
            $pattern = 0.0;
            $reachedTop = 0.0;
            foreach ($cs as $j => $c) {
                $pattern += $cum[$j][0];
                $reachedTop += $each[$j]['top'];
            }
            for ($t = 1; $t <= $top; $t++) {
                $pattern *= $growth[$t];
            }
            $level = $pattern > 0 ? $reachedTop / $pattern : 1.0;
            $rate = $s[$top] > 0 ? $s[$top + 1] / $s[$top] : 0.0;
            for ($t = $top + 1; $t < $months; $t++) {
                $flat[$t] = $level * $k * $s[$t];
                $held[$t] = $level * $k * $s[$top] * $rate ** ($t - $top);
            }
        }

        $at = static function (array $inc, float $tailShare, int $h) use ($dm, $top, $flat, $held): array {
            $a = 0.0;
            $b = 0.0;
            for ($t = 0; $t < $h; $t++) {
                if ($t <= $top) {
                    $a += $inc[$t] * $dm[$t];
                    $b += $inc[$t] * $dm[$t];
                } else {
                    $a += $tailShare * $flat[$t] * $dm[$t];
                    $b += $tailShare * $held[$t] * $dm[$t];
                }
            }

            return [$a, $b];
        };
        $all = [];
        $perCohort = [];
        $sumTop = array_sum(array_column($each, 'top'));
        foreach (CohortCurves::HORIZONS as $h) {
            $a = 0.0;
            $b = 0.0;
            foreach ($cs as $j => $c) {
                // A cohort's share of the decay is its share of what the
                // cohorts reached by the oldest one's age.
                $share = $sumTop > 0 ? $customers * $each[$j]['top'] / $sumTop : 0.0;
                [$ca, $cb] = $at($each[$j]['inc'], $share, $h);
                $perCohort[$j][] = [$ca / $c['n'], $cb / $c['n']];
                $a += $ca;
                $b += $cb;
            }
            $all[] = $customers > 0 ? [$a / $customers, $b / $customers] : [0.0, 0.0];
        }

        return ['all' => $all, 'each' => $perCohort, 'x' => $x];
    }

    /**
     * k and the curve's parameters of k · S(t) fitted to $y (t from 1),
     * each month weighed by the customers it was read from (Poisson
     * deviance); k is the weighed mean ratio, so only the shape is searched.
     *
     * @param array<int, float> $y
     * @param array<int, float> $w
     * @param list<float> $x0
     * @return array{0: float, 1: list<float>}
     */
    private static function decay(array $y, array $w, array $x0): array
    {
        // In units of the weighed mean, so the fit's shape does not depend on
        // the currency or on months against money.
        $sum = 0.0;
        $weight = 0.0;
        foreach ($y as $t => $v) {
            $sum += $w[$t] * $v;
            $weight += $w[$t];
        }
        $unit = $weight > 0 && $sum > 0 ? $sum / $weight : 1.0;
        $y = array_map(static fn (float $v): float => $v / $unit, $y);
        $last = max(array_keys($y));
        $level = static function (array $s) use ($y, $w): float {
            $num = 0.0;
            $den = 0.0;
            foreach ($y as $t => $v) {
                $num += $w[$t] * $v;
                $den += $w[$t] * $s[$t];
            }

            return $den > 0 ? $num / $den : 0.0;
        };
        $deviance = static function (array $x) use ($y, $w, $last, $level): float {
            $s = self::curve($x, $last + 1);
            $k = $level($s);
            $d = 1e-3 * ($x[0] * $x[0] + $x[1] * $x[1]);
            foreach ($y as $t => $v) {
                $mu = max(1e-300, $k * $s[$t]);
                $d += $w[$t] * ($mu - $v * log($mu));
            }

            return $d;
        };
        $x = CohortCurves::minimise($deviance, $x0, 300);

        return [$unit * $level(self::curve($x, $last + 1)), $x];
    }

    /**
     * S(0..$months - 1) for parameters on the log scale, by the curve's
     * recurrence S(t) = S(t - 1) (b + t - 1) / (a + b + t - 1).
     *
     * @param list<float> $x
     * @return list<float>
     */
    public static function curve(array $x, int $months): array
    {
        $a = exp($x[0]);
        $b = exp($x[1]);
        $s = [1.0];
        for ($t = 1; $t < $months; $t++) {
            $s[] = $s[$t - 1] * ($b + $t - 1) / ($a + $b + $t - 1);
        }

        return $s;
    }

    /**
     * One cohort with its customers drawn again: how many stopped paying at
     * each month of age (Poisson around how many did), the customers counted
     * at each month following, and each month's revenue scaled with them.
     *
     * @param array{key: int, counts: list<int>, revenue: list<float>} $c
     * @return array{key: int, counts: list<int>, revenue: list<float>}
     */
    private function redraw(array $c): array
    {
        $counts = $c['counts'];
        $top = count($counts) - 1;
        $drawn = array_fill(0, $top + 1, 0);
        for ($t = $top; $t >= 0; $t--) {
            $stopped = max(0, $counts[$t] - ($t < $top ? $counts[$t + 1] : 0));
            $drawn[$t] = ($t < $top ? $drawn[$t + 1] : 0) + $this->poisson((float) $stopped);
        }
        $drawn[0] = max(1, $drawn[0]);
        $revenue = [];
        foreach ($c['revenue'] as $t => $v) {
            $revenue[] = $counts[$t] > 0 ? $v * $drawn[$t] / $counts[$t] : $v;
        }

        return ['key' => $c['key'], 'counts' => $drawn, 'revenue' => $revenue];
    }

    private function poisson(float $mean): int
    {
        if ($mean <= 0) {
            return 0;
        }
        if ($mean > 40) {
            return max(0, (int) round($mean + sqrt($mean) * $this->gauss()));
        }
        $limit = exp(-$mean);
        $k = -1;
        $p = 1.0;
        do {
            $k++;
            $p *= $this->next();
        } while ($p > $limit);

        return $k;
    }

    /** A uniform draw in (0, 1), xorshift32. */
    private function next(): float
    {
        $x = $this->state;
        $x = ($x ^ ($x << 13)) & 0xFFFFFFFF;
        $x = ($x ^ ($x >> 17)) & 0xFFFFFFFF;
        $x = ($x ^ ($x << 5)) & 0xFFFFFFFF;
        $this->state = $x;

        return ($x + 0.5) / 4294967296;
    }

    private function gauss(): float
    {
        return sqrt(-2 * log($this->next())) * cos(2 * M_PI * $this->next());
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
}
