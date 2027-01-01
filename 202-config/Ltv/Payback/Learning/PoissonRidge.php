<?php

declare(strict_types=1);

namespace Prosper202\Ltv\Payback\Learning;

/**
 * A Poisson regression of actual on expected events with a log link and
 * the expected count as offset, ln E[A] = ln E + x·b: each coefficient is
 * how much a signal multiplies the events expected without it (an
 * actuary's A/E model). The coefficients but the intercept are shrunk
 * toward 0 by a ridge penalty λ‖b‖²/2 (a normal prior of variance 1/λ on
 * each, the features standardized first), so a signal the history barely
 * supports moves the answer barely. Fitted by Newton steps (IRLS); the
 * covariance is the inverse of the penalized information.
 */
final class PoissonRidge
{
    /**
     * @param list<float> $coefficients intercept first, on the standardized features
     * @param list<float> $means the features' means
     * @param list<float> $scales the features' standard deviations (1 where a feature does not vary)
     * @param list<list<float>> $covariance of the coefficients
     */
    public function __construct(
        public readonly array $coefficients,
        public readonly array $means,
        public readonly array $scales,
        public readonly array $covariance,
        public readonly float $lambda,
    ) {
    }

    /**
     * @param list<array{x: list<float>, actual: float, expected: float}> $rows
     */
    public static function fit(array $rows, float $lambda): self
    {
        if ($rows === []) {
            throw new \InvalidArgumentException('A regression needs rows');
        }
        $p = count($rows[0]['x']);
        [$means, $scales] = self::standardization($rows, $p);
        $design = [];
        $totalE = 0.0;
        $totalA = 0.0;
        foreach ($rows as $row) {
            $z = [1.0];
            for ($j = 0; $j < $p; $j++) {
                $z[] = ($row['x'][$j] - $means[$j]) / $scales[$j];
            }
            $design[] = [$z, $row['actual'], $row['expected']];
            $totalE += $row['expected'];
            $totalA += $row['actual'];
        }
        if (!($totalE > 0)) {
            throw new \InvalidArgumentException('A regression needs some expected events');
        }
        $q = $p + 1;
        $b = array_fill(0, $q, 0.0);
        $b[0] = log(max($totalA, 0.5) / $totalE);
        $info = [];
        for ($iteration = 0; $iteration < 50; $iteration++) {
            $grad = array_fill(0, $q, 0.0);
            $info = array_fill(0, $q, array_fill(0, $q, 0.0));
            foreach ($design as [$z, $a, $e]) {
                if (!($e > 0)) {
                    continue;
                }
                $eta = 0.0;
                for ($j = 0; $j < $q; $j++) {
                    $eta += $z[$j] * $b[$j];
                }
                $mu = $e * exp(max(-30.0, min(30.0, $eta)));
                $r = $a - $mu;
                for ($j = 0; $j < $q; $j++) {
                    $grad[$j] += $z[$j] * $r;
                    $wz = $mu * $z[$j];
                    for ($k = $j; $k < $q; $k++) {
                        $info[$j][$k] += $wz * $z[$k];
                    }
                }
            }
            for ($j = 1; $j < $q; $j++) {
                $grad[$j] -= $lambda * $b[$j];
                $info[$j][$j] += $lambda;
            }
            for ($j = 0; $j < $q; $j++) {
                for ($k = 0; $k < $j; $k++) {
                    $info[$j][$k] = $info[$k][$j];
                }
            }
            $inverse = Optimizer::inverseSpd($info);
            if ($inverse === null) {
                throw new \RuntimeException('The regression\'s information is singular: a feature with no events');
            }
            $move = 0.0;
            for ($j = 0; $j < $q; $j++) {
                $step = 0.0;
                for ($k = 0; $k < $q; $k++) {
                    $step += $inverse[$j][$k] * $grad[$k];
                }
                $step = max(-3.0, min(3.0, $step));
                $b[$j] += $step;
                $move = max($move, abs($step));
            }
            if ($move < 1e-9) {
                break;
            }
        }

        return new self($b, $means, $scales, Optimizer::inverseSpd($info) ?? [], $lambda);
    }

    /**
     * The λ, of $grid, whose fits predict held-out rows best by Poisson
     * deviance, over $folds folds: a row's fold is given ($fold[i]), so the
     * caller keeps one customer's rows together.
     *
     * @param list<list<array{x: list<float>, actual: float, expected: float}>> $folds
     * @param list<float> $grid
     * @return array{lambda: float, deviance: array<string, float>}
     */
    public static function crossValidate(array $folds, array $grid): array
    {
        $scores = [];
        foreach ($grid as $lambda) {
            $deviance = 0.0;
            foreach ($folds as $i => $held) {
                $train = [];
                foreach ($folds as $j => $rows) {
                    if ($j !== $i) {
                        array_push($train, ...$rows);
                    }
                }
                if ($train === [] || $held === []) {
                    continue;
                }
                $model = self::fit($train, $lambda);
                foreach ($held as $row) {
                    $deviance += self::deviance($row['actual'], $row['expected'] * $model->multiplier($row['x']));
                }
            }
            $scores[(string) $lambda] = $deviance;
        }
        // The heaviest penalty among those that do as well: where the
        // signals carry nothing every λ ties, and none of them is kept.
        $best = min($scores);
        $chosen = null;
        foreach ($scores as $lambda => $deviance) {
            if ($deviance <= $best + 1e-9 * max(1.0, abs($best))) {
                $chosen = max($chosen ?? (float) $lambda, (float) $lambda);
            }
        }

        return ['lambda' => (float) $chosen, 'deviance' => $scores];
    }

    /** exp(x·b): how much these signals multiply the expected events. */
    public function multiplier(array $x): float
    {
        return exp($this->linear($x));
    }

    /** x·b, the log of multiplier(). */
    public function linear(array $x): float
    {
        $eta = $this->coefficients[0];
        foreach ($x as $j => $value) {
            $eta += $this->coefficients[$j + 1] * ($value - $this->means[$j]) / $this->scales[$j];
        }

        return max(-30.0, min(30.0, $eta));
    }

    /**
     * The variance of x·b from the coefficients' uncertainty, for the mean
     * of several customers' standardized features $z (intercept included).
     *
     * @param list<float> $x raw features, as multiplier() takes
     */
    public function linearVariance(array $x): float
    {
        if ($this->covariance === []) {
            return 0.0;
        }
        $z = [1.0];
        foreach ($x as $j => $value) {
            $z[] = ($value - $this->means[$j]) / $this->scales[$j];
        }
        $v = 0.0;
        foreach ($z as $j => $zj) {
            foreach ($z as $k => $zk) {
                $v += $zj * $this->covariance[$j][$k] * $zk;
            }
        }

        return max(0.0, $v);
    }

    public static function deviance(float $actual, float $mean): float
    {
        $mean = max($mean, 1e-12);

        return 2 * (($actual > 0 ? $actual * log($actual / $mean) : 0.0) - ($actual - $mean));
    }

    /**
     * @param list<array{x: list<float>, actual: float, expected: float}> $rows
     * @return array{0: list<float>, 1: list<float>}
     */
    private static function standardization(array $rows, int $p): array
    {
        $w = 0.0;
        $sum = array_fill(0, $p, 0.0);
        $sq = array_fill(0, $p, 0.0);
        foreach ($rows as $row) {
            $weight = $row['weight'] ?? 1.0;
            $w += $weight;
            for ($j = 0; $j < $p; $j++) {
                $sum[$j] += $weight * $row['x'][$j];
                $sq[$j] += $weight * $row['x'][$j] ** 2;
            }
        }
        $means = [];
        $scales = [];
        for ($j = 0; $j < $p; $j++) {
            $m = $sum[$j] / $w;
            $var = $sq[$j] / $w - $m * $m;
            $means[] = $m;
            $scales[] = $var > 1e-12 ? sqrt($var) : 1.0;
        }

        return [$means, $scales];
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['coefficients' => $this->coefficients, 'means' => $this->means, 'scales' => $this->scales,
            'covariance' => $this->covariance, 'lambda' => $this->lambda];
    }

    /** @param array<string, mixed> $a */
    public static function fromArray(array $a): self
    {
        return new self($a['coefficients'], $a['means'], $a['scales'], $a['covariance'], (float) $a['lambda']);
    }
}
