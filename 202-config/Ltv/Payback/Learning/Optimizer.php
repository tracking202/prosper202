<?php

declare(strict_types=1);

namespace Prosper202\Ltv\Payback\Learning;

/**
 * Minimizing a smooth function of a few parameters (the lifetime models
 * have two to four), and the curvature at the minimum, which is what a
 * maximum likelihood estimate's uncertainty is read from.
 */
final class Optimizer
{
    /**
     * Nelder-Mead from $start, restarted once from the point it stops at
     * (a simplex that collapsed early is rebuilt), to a change in the
     * function of 1e-10 relative. A function value that is not finite is read
     * as +INF, so a step outside where the function is defined is rejected.
     *
     * @param callable(list<float>): float $f
     * @param list<float> $start
     * @return array{x: list<float>, value: float, iterations: int}
     */
    public static function minimize(callable $f, array $start, float $step = 0.5, int $maxIterations = 4000): array
    {
        $safe = static function (array $x) use ($f): float {
            $v = $f($x);

            return is_finite($v) ? $v : INF;
        };
        $best = ['x' => array_values($start), 'value' => $safe(array_values($start)), 'iterations' => 0];
        if (!is_finite($best['value'])) {
            throw new \InvalidArgumentException('The starting point is outside where the function is defined');
        }
        for ($round = 0; $round < 3; $round++) {
            $result = self::nelderMead($safe, $best['x'], $step, $maxIterations);
            $improved = $best['value'] - $result['value'];
            $result['iterations'] += $best['iterations'];
            $best = $result;
            if ($improved <= 1e-10 * max(1.0, abs($best['value'])) && $round > 0) {
                break;
            }
            $step /= 4;
        }

        return $best;
    }

    /**
     * The Hessian of $f at $x by central differences with step $h in every
     * coordinate (the models' parameters are logs, so one step fits all).
     *
     * @param callable(list<float>): float $f
     * @param list<float> $x
     * @return list<list<float>>
     */
    public static function hessian(callable $f, array $x, float $h = 1e-3): array
    {
        $n = count($x);
        $f0 = $f($x);
        $hess = array_fill(0, $n, array_fill(0, $n, 0.0));
        for ($i = 0; $i < $n; $i++) {
            for ($j = $i; $j < $n; $j++) {
                if ($i === $j) {
                    $up = $x;
                    $up[$i] += $h;
                    $down = $x;
                    $down[$i] -= $h;
                    $value = ($f($up) - 2 * $f0 + $f($down)) / ($h * $h);
                } else {
                    $pp = $x;
                    $pp[$i] += $h;
                    $pp[$j] += $h;
                    $pm = $x;
                    $pm[$i] += $h;
                    $pm[$j] -= $h;
                    $mp = $x;
                    $mp[$i] -= $h;
                    $mp[$j] += $h;
                    $mm = $x;
                    $mm[$i] -= $h;
                    $mm[$j] -= $h;
                    $value = ($f($pp) - $f($pm) - $f($mp) + $f($mm)) / (4 * $h * $h);
                }
                $hess[$i][$j] = $value;
                $hess[$j][$i] = $value;
            }
        }

        return $hess;
    }

    /**
     * The inverse of a symmetric positive definite matrix by Cholesky, or
     * null when it is not positive definite (a flat or saddle direction:
     * the data do not pin that parameter down).
     *
     * @param list<list<float>> $m
     * @return ?list<list<float>>
     */
    public static function inverseSpd(array $m): ?array
    {
        $l = self::cholesky($m);
        if ($l === null) {
            return null;
        }
        $n = count($m);
        $inv = array_fill(0, $n, array_fill(0, $n, 0.0));
        for ($col = 0; $col < $n; $col++) {
            $e = array_fill(0, $n, 0.0);
            $e[$col] = 1.0;
            $y = array_fill(0, $n, 0.0);
            for ($i = 0; $i < $n; $i++) {
                $s = $e[$i];
                for ($k = 0; $k < $i; $k++) {
                    $s -= $l[$i][$k] * $y[$k];
                }
                $y[$i] = $s / $l[$i][$i];
            }
            for ($i = $n - 1; $i >= 0; $i--) {
                $s = $y[$i];
                for ($k = $i + 1; $k < $n; $k++) {
                    $s -= $l[$k][$i] * $inv[$k][$col];
                }
                $inv[$i][$col] = $s / $l[$i][$i];
            }
        }

        return $inv;
    }

    /**
     * The lower Cholesky factor, or null when the matrix is not positive definite.
     *
     * @param list<list<float>> $m
     * @return ?list<list<float>>
     */
    public static function cholesky(array $m): ?array
    {
        $n = count($m);
        $l = array_fill(0, $n, array_fill(0, $n, 0.0));
        for ($i = 0; $i < $n; $i++) {
            for ($j = 0; $j <= $i; $j++) {
                $s = $m[$i][$j];
                for ($k = 0; $k < $j; $k++) {
                    $s -= $l[$i][$k] * $l[$j][$k];
                }
                if ($i === $j) {
                    if (!($s > 1e-300) || !is_finite($s)) {
                        return null;
                    }
                    $l[$i][$i] = sqrt($s);
                } else {
                    $l[$i][$j] = $s / $l[$j][$j];
                }
            }
        }

        return $l;
    }

    /**
     * @param callable(list<float>): float $f
     * @param list<float> $start
     * @return array{x: list<float>, value: float, iterations: int}
     */
    private static function nelderMead(callable $f, array $start, float $step, int $maxIterations): array
    {
        $n = count($start);
        $points = [$start];
        for ($i = 0; $i < $n; $i++) {
            $p = $start;
            $p[$i] += $step;
            $points[] = $p;
        }
        $values = array_map($f, $points);
        $iterations = 0;
        while ($iterations < $maxIterations) {
            $iterations++;
            array_multisort($values, SORT_ASC, SORT_NUMERIC, $points);
            $spread = abs($values[$n] - $values[0]);
            if ($spread <= 1e-12 * max(1.0, abs($values[0])) && self::span($points) < 1e-9) {
                break;
            }
            $centroid = array_fill(0, $n, 0.0);
            for ($i = 0; $i < $n; $i++) {
                for ($d = 0; $d < $n; $d++) {
                    $centroid[$d] += $points[$i][$d] / $n;
                }
            }
            $toward = static fn (float $t): array => array_map(
                static fn (float $c, float $w): float => $c + $t * ($w - $c),
                $centroid,
                $points[$n]
            );
            $reflected = $toward(-1.0);
            $fr = $f($reflected);
            if ($fr < $values[0]) {
                $expanded = $toward(-2.0);
                $fe = $f($expanded);
                [$points[$n], $values[$n]] = $fe < $fr ? [$expanded, $fe] : [$reflected, $fr];
                continue;
            }
            if ($fr < $values[$n - 1]) {
                [$points[$n], $values[$n]] = [$reflected, $fr];
                continue;
            }
            $contracted = $fr < $values[$n] ? $toward(-0.5) : $toward(0.5);
            $fc = $f($contracted);
            if ($fc < min($fr, $values[$n])) {
                [$points[$n], $values[$n]] = [$contracted, $fc];
                continue;
            }
            for ($i = 1; $i <= $n; $i++) {
                for ($d = 0; $d < $n; $d++) {
                    $points[$i][$d] = $points[0][$d] + 0.5 * ($points[$i][$d] - $points[0][$d]);
                }
                $values[$i] = $f($points[$i]);
            }
        }
        array_multisort($values, SORT_ASC, SORT_NUMERIC, $points);

        return ['x' => $points[0], 'value' => $values[0], 'iterations' => $iterations];
    }

    /** @param list<list<float>> $points */
    private static function span(array $points): float
    {
        $most = 0.0;
        foreach ($points as $p) {
            foreach ($p as $d => $v) {
                $most = max($most, abs($v - $points[0][$d]));
            }
        }

        return $most;
    }
}
