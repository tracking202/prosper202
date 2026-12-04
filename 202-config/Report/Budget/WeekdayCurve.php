<?php

declare(strict_types=1);

namespace Prosper202\Report\Budget;

/**
 * BudgetPlanner::fitCurve()'s curve with a factor for each day of the week:
 * outcome a day = f(weekday) * A * spend^b, fitted jointly, so a source that
 * spends more on its strong (or weak) days does not read that as the curve's
 * bend. Fitted alone, a budget that rises on weak weekdays makes the next
 * dollar look worse than it is, and one that rises on strong days better.
 *
 * The weekday factors carry a prior centred on no difference (log factor
 * N(0, WEEKDAY_SD^2)), so a few days per weekday move them little. The
 * returned a and cov describe the weekday-average curve: a is shifted by the
 * log of the mean factor and cov is carried to it through the shift's
 * gradient, so the uncertainty in the weekday factors widens b's.
 *
 * The record has fitCurve()'s keys, sdx read within each weekday (the spread
 * that can show the bend), plus the seven factors, mean 1, keyed 0-6 by
 * WeekdayCurve::weekdayOf().
 */
final class WeekdayCurve
{
    public const float WEEKDAY_SD = 0.5;
    /** Spend days needed, with at least MIN_PER_WEEKDAY of each weekday, before the weekdays are fitted. */
    public const int MIN_DAYS = 21;
    public const int MIN_PER_WEEKDAY = 2;

    private function __construct()
    {
    }

    /** 0 to 6 for a day numbered from 1970-01-01. */
    public static function weekdayOf(int $day): int
    {
        return (($day % 7) + 7) % 7;
    }

    /** Whether points (s, y, w) have enough days of every weekday to fit the factors. */
    public static function enough(array $points): bool
    {
        if (count($points) < self::MIN_DAYS) {
            return false;
        }
        $per = array_fill(0, 7, 0);
        foreach ($points as $q) {
            $per[$q['w']]++;
        }

        return min($per) >= self::MIN_PER_WEEKDAY;
    }

    /**
     * @param list<array{s: float, y: float, w: int}> $points one per day with spend
     * @return array{
     *     a: float, b: float, m: float,
     *     cov: array{0: array{0: float, 1: float}, 1: array{0: float, 1: float}},
     *     phi: float, n: int, own: float, sdx: float, sMin: float, sMax: float,
     *     weekday: list<float>
     * }|null
     */
    public static function fit(
        array $points,
        float $priorMean = BudgetPlanner::PRIOR_MEAN,
        float $priorSd = BudgetPlanner::PRIOR_SD,
        bool $counts = true
    ): ?array {
        $p = array_values(array_filter($points, static fn (array $q): bool => $q['s'] > 0 && $q['y'] >= 0));
        $n = count($p);
        if (!self::enough($p)) {
            return null;
        }
        $total = 0.0;
        $logSum = 0.0;
        foreach ($p as $q) {
            $total += $q['y'];
            $logSum += log($q['s']);
        }
        if (!($total > 0)) {
            return null;
        }
        $m = $logSum / $n;
        $x = [];
        foreach ($p as $q) {
            $x[] = log($q['s']) - $m;
        }

        // theta: a, b, then one log factor per weekday.
        $k = 9;
        $ib = 1 / ($priorSd * $priorSd);
        $iw = 1 / (self::WEEKDAY_SD * self::WEEKDAY_SD);
        $prec = [0.0, $ib, $iw, $iw, $iw, $iw, $iw, $iw, $iw];
        $mean0 = [0.0, $priorMean, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0];
        $theta = [log($total / $n), $priorMean, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0];
        $phiFloor = $counts ? 1.0 : 1e-6 * $total / $n;
        $phi = $counts ? 1.0 : $total / $n;
        $hessian = static function (array $theta, float $phi) use ($p, $x, $prec, $k): array {
            $h = array_fill(0, $k, array_fill(0, $k, 0.0));
            foreach ($p as $i => $q) {
                $mu = exp($theta[0] + $theta[1] * $x[$i] + $theta[2 + $q['w']]);
                $z = [0 => 1.0, 1 => $x[$i], 2 + $q['w'] => 1.0];
                foreach ($z as $r => $zr) {
                    foreach ($z as $c => $zc) {
                        $h[$r][$c] += $mu * $zr * $zc / $phi;
                    }
                }
            }
            for ($r = 0; $r < $k; $r++) {
                $h[$r][$r] += $prec[$r];
            }

            return $h;
        };
        $cov = null;
        for ($pass = 0; $pass < 3; $pass++) {
            for ($it = 0; $it < 80; $it++) {
                $g = array_fill(0, $k, 0.0);
                foreach ($p as $i => $q) {
                    $res = ($q['y'] - exp($theta[0] + $theta[1] * $x[$i] + $theta[2 + $q['w']])) / $phi;
                    $g[0] += $res;
                    $g[1] += $res * $x[$i];
                    $g[2 + $q['w']] += $res;
                }
                for ($r = 0; $r < $k; $r++) {
                    $g[$r] -= ($theta[$r] - $mean0[$r]) * $prec[$r];
                }
                $step = self::solve($hessian($theta, $phi), $g);
                if ($step === null) {
                    break;
                }
                $big = max(array_map('abs', $step));
                $scale = $big > 1 ? 1 / $big : 1.0;
                for ($r = 0; $r < $k; $r++) {
                    $theta[$r] += $step[$r] * $scale;
                }
                if ($big < 1e-10) {
                    break;
                }
            }
            $chi = 0.0;
            foreach ($p as $i => $q) {
                $fitted = exp($theta[0] + $theta[1] * $x[$i] + $theta[2 + $q['w']]);
                $chi += ($q['y'] - $fitted) ** 2 / max($fitted, 1e-9);
            }
            $phi = max($phiFloor, $chi / max(1.0, (float) ($n - 8)));
            $cov = self::invert($hessian($theta, $phi));
        }
        if ($cov === null || !is_finite($theta[0]) || !is_finite($theta[1])) {
            return null;
        }

        // The weekday-average curve: a + log(mean factor), with the shift's
        // gradient (1 for a, each weekday's share of the factors for its own).
        $exp = array_map(static fn (int $w): float => exp($theta[2 + $w]), range(0, 6));
        $sumExp = array_sum($exp);
        $grad = [1.0, 0.0];
        foreach ($exp as $e) {
            $grad[] = $e / $sumExp;
        }
        $vaa = 0.0;
        $vab = 0.0;
        for ($r = 0; $r < $k; $r++) {
            $vab += $grad[$r] * $cov[$r][1];
            for ($c = 0; $c < $k; $c++) {
                $vaa += $grad[$r] * $grad[$c] * $cov[$r][$c];
            }
        }
        $vbb = $cov[1][1];
        if (!($vaa > 0) || !($vbb > 0)) {
            return null;
        }

        $byDay = array_fill(0, 7, []);
        foreach ($p as $i => $q) {
            $byDay[$q['w']][] = $x[$i];
        }
        $sq = 0.0;
        foreach ($byDay as $xs) {
            $avg = array_sum($xs) / count($xs);
            foreach ($xs as $xi) {
                $sq += ($xi - $avg) ** 2;
            }
        }
        $spends = array_map(static fn (array $q): float => $q['s'], $p);

        return [
            'a' => $theta[0] + log($sumExp / 7),
            'b' => $theta[1],
            'm' => $m,
            'cov' => [[$vaa, $vab], [$vab, $vbb]],
            'phi' => $phi,
            'n' => $n,
            'own' => max(0.0, min(1.0, 1 - $vbb * $ib)),
            'sdx' => sqrt($sq / $n),
            'sMin' => min($spends),
            'sMax' => max($spends),
            'weekday' => array_map(static fn (float $e): float => $e * 7 / $sumExp, $exp),
        ];
    }

    /**
     * H·v = g by Gaussian elimination with partial pivoting; null when H is singular.
     *
     * @param list<list<float>> $h
     * @param list<float> $g
     * @return list<float>|null
     */
    private static function solve(array $h, array $g): ?array
    {
        $k = count($g);
        for ($r = 0; $r < $k; $r++) {
            $h[$r][] = $g[$r];
        }
        $reduced = self::eliminate($h, $k);
        if ($reduced === null) {
            return null;
        }

        return array_map(static fn (array $row): float => $row[$k], $reduced);
    }

    /**
     * @param list<list<float>> $h
     * @return list<list<float>>|null
     */
    private static function invert(array $h): ?array
    {
        $k = count($h);
        for ($r = 0; $r < $k; $r++) {
            for ($c = 0; $c < $k; $c++) {
                $h[$r][] = $r === $c ? 1.0 : 0.0;
            }
        }
        $reduced = self::eliminate($h, $k);
        if ($reduced === null) {
            return null;
        }

        return array_map(static fn (array $row): array => array_slice($row, $k), $reduced);
    }

    /**
     * Gauss-Jordan on the first $k columns of an augmented matrix.
     *
     * @param list<list<float>> $a
     * @return list<list<float>>|null
     */
    private static function eliminate(array $a, int $k): ?array
    {
        $width = count($a[0]);
        for ($col = 0; $col < $k; $col++) {
            $pivot = $col;
            for ($r = $col + 1; $r < $k; $r++) {
                if (abs($a[$r][$col]) > abs($a[$pivot][$col])) {
                    $pivot = $r;
                }
            }
            if (!(abs($a[$pivot][$col]) > 1e-300) || !is_finite($a[$pivot][$col])) {
                return null;
            }
            [$a[$col], $a[$pivot]] = [$a[$pivot], $a[$col]];
            $lead = $a[$col][$col];
            for ($c = 0; $c < $width; $c++) {
                $a[$col][$c] /= $lead;
            }
            for ($r = 0; $r < $k; $r++) {
                if ($r === $col || $a[$r][$col] == 0.0) {
                    continue;
                }
                $f = $a[$r][$col];
                for ($c = 0; $c < $width; $c++) {
                    $a[$r][$c] -= $f * $a[$col][$c];
                }
            }
        }

        return $a;
    }
}
