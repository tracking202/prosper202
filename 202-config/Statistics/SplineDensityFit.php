<?php

declare(strict_types=1);

namespace Prosper202\Statistics;

/**
 * The penalized maximum likelihood of a spline log-density on a grid, for
 * rows whose likelihood at each grid point is known: ln Σ_k g_k L_ik summed
 * over the rows, less λ/2 cᵀPc and RIDGE/2 |c − reference|², by Newton's
 * method with a halving line search. maximize() also answers Laplace's
 * approximation to the evidence for λ and the Cholesky factor of the
 * negative Hessian, whose inverse is the coefficients' posterior covariance.
 */
final class SplineDensityFit
{
    private readonly int $size;
    private readonly int $points;
    private readonly float $rows;

    /**
     * @param list<list<float>> $penalty
     * @param list<float> $reference
     * @param list<array{0: int, 1: list<float>, 2: float}> $data each row bin's first grid point, its
     *   likelihoods from there on (scaled so the largest is 1), and how many rows it holds
     */
    public function __construct(
        private readonly Spline $basis,
        private readonly array $penalty,
        private readonly array $reference,
        private readonly float $ridge,
        private readonly array $data,
    ) {
        $this->size = $basis->size;
        $this->points = $basis->points();
        $this->rows = array_sum(array_column($data, 2));
    }

    /**
     * @param list<float> $start
     * @return array{0: list<float>, 1: float, 2: list<list<float>>} the coefficients, the log evidence,
     *   and the lower Cholesky factor of the negative Hessian there
     */
    public function maximize(array $start, float $lambda): array
    {
        $c = $start;
        [$value, $grad, $neg] = $this->evaluate($c, $lambda, true);
        for ($iteration = 0; $iteration < 100; $iteration++) {
            $chol = self::positive($neg);
            $step = Dense::solveUpper($chol, Dense::solveLower($chol, $grad));
            $t = 1.0;
            $moved = false;
            while (true) {
                $next = [];
                foreach ($c as $j => $v) {
                    $next[$j] = $v + $t * $step[$j];
                }
                // The full step is nearly always taken, so it is evaluated in full at once.
                $trial = $this->evaluate($next, $lambda, $t === 1.0);
                if ($trial[0] >= $value - 1e-10) {
                    $moved = true;
                    break;
                }
                if ($t < 1e-6) {
                    break;
                }
                $t /= 2.0;
            }
            if (!$moved) {
                break;
            }
            $gain = $trial[0] - $value;
            $c = $next;
            [$value, $grad, $neg] = count($trial) === 3 ? $trial : $this->evaluate($c, $lambda, true);
            if (abs($gain) < 1e-6 * max(1.0, $this->rows)) {
                break;
            }
        }
        $chol = self::positive($neg);
        $prior = [];
        foreach ($this->penalty as $a => $row) {
            foreach ($row as $b => $v) {
                $prior[$a][$b] = $lambda * $v + ($a === $b ? $this->ridge : 0.0);
            }
        }
        $priorChol = Dense::cholesky($prior) ?? throw new \RuntimeException('The penalty is not positive definite');

        return [$c, $value + Dense::halfLogDet($priorChol) - Dense::halfLogDet($chol), $chol];
    }

    /**
     * The Cholesky factor of $a, with as little added to its diagonal as it takes to be positive definite.
     *
     * @param list<list<float>> $a
     * @return list<list<float>>
     */
    private static function positive(array $a): array
    {
        $add = 0.0;
        while (($l = Dense::cholesky($a)) === null) {
            $more = $add > 0.0 ? $add * 9.0 : 1e-6;
            foreach ($a as $i => $unused) {
                $a[$i][$i] += $more;
            }
            $add += $more;
            if ($add > 1e12) {
                throw new \RuntimeException('The rate density fit did not converge');
            }
        }

        return $l;
    }

    /**
     * The penalized log likelihood at $c, and with $full its gradient and negative Hessian.
     *
     * @param list<float> $c
     * @return array{0: float, 1?: list<float>, 2?: list<list<float>>} only the value, −INF, where a row bin has no weight
     */
    private function evaluate(array $c, float $lambda, bool $full): array
    {
        $J = $this->size;
        $K = $this->points;
        $g = $this->basis->density($c);
        $ll = 0.0;
        $sumPi = $full ? array_fill(0, $K, 0.0) : [];
        $neg = $full ? array_fill(0, $J, array_fill(0, $J, 0.0)) : [];
        foreach ($this->data as [$from, $lik, $count]) {
            $s = 0.0;
            $pi = [];
            foreach ($lik as $i => $l) {
                $v = $g[$from + $i] * $l;
                $pi[$i] = $v;
                $s += $v;
            }
            if (!($s > 0.0)) {
                // A trial curve with no weight where these rows could be: as unlikely as can be.
                return [-INF];
            }
            $ll += $count * log($s);
            if (!$full) {
                continue;
            }
            // v = Bᵀπ over the basis indices this bin's grid points touch.
            [$j0] = $this->basis->at($from);
            $v = array_fill(0, $this->basis->at($from + count($lik) - 1)[0] + 4 - $j0, 0.0);
            foreach ($pi as $i => $p) {
                $p /= $s;
                $sumPi[$from + $i] += $count * $p;
                [$j, $bv] = $this->basis->at($from + $i);
                $o = $j - $j0;
                $v[$o] += $bv[0] * $p;
                $v[$o + 1] += $bv[1] * $p;
                $v[$o + 2] += $bv[2] * $p;
                $v[$o + 3] += $bv[3] * $p;
            }
            $m = count($v);
            for ($a = 0; $a < $m; $a++) {
                $x = $count * $v[$a];
                if ($x === 0.0) {
                    continue;
                }
                $row = &$neg[$j0 + $a];
                for ($b = 0; $b <= $a; $b++) {
                    $row[$j0 + $b] += $x * $v[$b];
                }
                unset($row);
            }
        }
        $pc = array_fill(0, $J, 0.0);
        foreach ($this->penalty as $a => $row) {
            foreach ($row as $b => $p) {
                if ($p !== 0.0) {
                    $pc[$a] += $p * $c[$b];
                }
            }
        }
        $value = $ll;
        foreach ($c as $a => $v) {
            $value -= 0.5 * $lambda * $v * $pc[$a] + 0.5 * $this->ridge * ($v - $this->reference[$a]) ** 2;
        }
        if (!$full) {
            return [$value];
        }
        $n = $this->rows;
        $grad = array_fill(0, $J, 0.0);
        $bg = array_fill(0, $J, 0.0);
        for ($k = 0; $k < $K; $k++) {
            [$j, $bv] = $this->basis->at($k);
            $w = $n * $g[$k] - $sumPi[$k];
            for ($p = 0; $p < 4; $p++) {
                $grad[$j + $p] -= $bv[$p] * $w;
                $bg[$j + $p] += $bv[$p] * $g[$k];
                for ($q = 0; $q <= $p; $q++) {
                    $neg[$j + $p][$j + $q] += $w * $bv[$p] * $bv[$q];
                }
            }
        }
        for ($a = 0; $a < $J; $a++) {
            $grad[$a] -= $lambda * $pc[$a] + $this->ridge * ($c[$a] - $this->reference[$a]);
            for ($b = 0; $b <= $a; $b++) {
                $v = $neg[$a][$b] - $n * $bg[$a] * $bg[$b] + $lambda * $this->penalty[$a][$b] + ($a === $b ? $this->ridge : 0.0);
                $neg[$a][$b] = $v;
                $neg[$b][$a] = $v;
            }
        }

        return [$value, $grad, $neg];
    }
}
