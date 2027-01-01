<?php

declare(strict_types=1);

namespace Prosper202\Statistics;

/**
 * Cubic B-splines with equally spaced knots, evaluated on a grid: each grid
 * point has four nonzero basis values, from its first index on. A curve on
 * the grid is the basis times a coefficient vector.
 */
final class Spline
{
    /**
     * @param list<int> $first each grid point's first nonzero basis index
     * @param list<array{0: float, 1: float, 2: float, 3: float}> $values its four basis values
     */
    private function __construct(public readonly int $size, private readonly array $first, private readonly array $values)
    {
    }

    /** @param list<float> $grid increasing points; the knots span them in $segments equal steps */
    public static function basis(array $grid, int $segments): self
    {
        $lo = $grid[0];
        $width = ($grid[count($grid) - 1] - $lo) / $segments;
        $first = [];
        $values = [];
        foreach ($grid as $x) {
            $u = ($x - $lo) / $width;
            $seg = min($segments - 1, max(0, (int) floor($u)));
            $t = $u - $seg;
            // The four cubic B-splines that are nonzero on segment $seg, indices $seg .. $seg + 3.
            $first[] = $seg;
            $values[] = [
                (1.0 - $t) ** 3 / 6.0,
                (3.0 * $t ** 3 - 6.0 * $t ** 2 + 4.0) / 6.0,
                (-3.0 * $t ** 3 + 3.0 * $t ** 2 + 3.0 * $t + 1.0) / 6.0,
                $t ** 3 / 6.0,
            ];
        }

        return new self($segments + 3, $first, $values);
    }

    public function points(): int
    {
        return count($this->first);
    }

    /** @return array{0: int, 1: array{0: float, 1: float, 2: float, 3: float}} */
    public function at(int $k): array
    {
        return [$this->first[$k], $this->values[$k]];
    }

    /**
     * @param list<float> $c
     * @return list<float> the curve on the grid
     */
    public function curve(array $c): array
    {
        $out = [];
        foreach ($this->first as $k => $j) {
            $v = $this->values[$k];
            $out[] = $v[0] * $c[$j] + $v[1] * $c[$j + 1] + $v[2] * $c[$j + 2] + $v[3] * $c[$j + 3];
        }

        return $out;
    }

    /**
     * @param list<float> $c
     * @return list<float> the curve as log weights summing to 1 over the grid
     */
    public function logDensity(array $c): array
    {
        $eta = $this->curve($c);
        $top = max($eta);
        $total = 0.0;
        foreach ($eta as $v) {
            $total += exp($v - $top);
        }
        $norm = $top + log($total);

        return array_map(static fn (float $v): float => $v - $norm, $eta);
    }

    /**
     * @param list<float> $c
     * @return list<float> the curve as weights summing to 1 over the grid
     */
    public function density(array $c): array
    {
        return array_map('exp', $this->logDensity($c));
    }

    /**
     * The coefficients whose curve is nearest $f on the grid, by least squares.
     *
     * @param list<float> $f
     * @return list<float>
     */
    public function fit(array $f): array
    {
        $J = $this->size;
        $a = array_fill(0, $J, array_fill(0, $J, 0.0));
        $b = array_fill(0, $J, 0.0);
        foreach ($this->first as $k => $j) {
            $v = $this->values[$k];
            for ($p = 0; $p < 4; $p++) {
                $b[$j + $p] += $v[$p] * $f[$k];
                for ($q = 0; $q < 4; $q++) {
                    $a[$j + $p][$j + $q] += $v[$p] * $v[$q];
                }
            }
        }
        for ($p = 0; $p < $J; $p++) {
            $a[$p][$p] += 1e-10;
        }
        $l = Dense::cholesky($a) ?? throw new \RuntimeException('The spline basis does not cover the grid');

        return Dense::solveUpper($l, Dense::solveLower($l, $b));
    }

    /**
     * DᵀD for the $order-th differences of $size coefficients.
     *
     * @return list<list<float>>
     */
    public static function differencePenalty(int $size, int $order): array
    {
        $d = [1.0];
        for ($i = 0; $i < $order; $i++) {
            $next = array_fill(0, count($d) + 1, 0.0);
            foreach ($d as $k => $v) {
                $next[$k] -= $v;
                $next[$k + 1] += $v;
            }
            $d = $next;
        }
        $p = array_fill(0, $size, array_fill(0, $size, 0.0));
        for ($r = 0; $r + $order < $size; $r++) {
            foreach ($d as $a => $va) {
                foreach ($d as $b => $vb) {
                    $p[$r + $a][$r + $b] += $va * $vb;
                }
            }
        }

        return $p;
    }
}
