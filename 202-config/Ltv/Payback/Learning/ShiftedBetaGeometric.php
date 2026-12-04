<?php

declare(strict_types=1);

namespace Prosper202\Ltv\Payback\Learning;

/**
 * The shifted-beta-geometric lifetime model (Fader and Hardie, "How to
 * project customer retention", 2007): each subscriber leaves at each
 * renewal with their own chance θ, and θ varies across subscribers as
 * Beta(α, β). The riskiest leave first, so the share of survivors who
 * leave at the next renewal falls with tenure, h(t) = α / (α + β + t),
 * where a constant churn rate would read today's survivors' churn as every
 * new subscriber's. S(t) = B(α, β + t) / B(α, β).
 *
 * Fitted by maximum a posteriori on a LifeTable: the likelihood times a
 * normal prior on (ln α, ln β) from PriorChain, which keeps a small book's
 * fit from running off to a degenerate curve and is outweighed by any book
 * with a few dozen lifetimes. The covariance of (ln α, ln β) is the inverse
 * of the curvature of the negative log posterior at its minimum.
 */
final class ShiftedBetaGeometric
{
    /**
     * @param list<list<float>> $covariance of (ln α, ln β); null-free, positive definite
     */
    public function __construct(
        public readonly float $alpha,
        public readonly float $beta,
        public readonly array $covariance,
    ) {
        if (!($alpha > 0) || !($beta > 0)) {
            throw new \InvalidArgumentException('sBG needs α > 0 and β > 0');
        }
    }

    /**
     * @param array{mean: list<float>, sd: list<float>} $prior normal on (ln α, ln β)
     */
    public static function fit(LifeTable $table, array $prior): self
    {
        $cells = $table->cells();
        $negLogPost = static function (array $p) use ($cells, $prior): float {
            [$la, $lb] = $p;
            if (abs($la) > 15 || abs($lb) > 15) {
                return INF;
            }
            $a = exp($la);
            $b = exp($lb);

            return -self::logLikelihood($cells, $a, $b)
                + 0.5 * (($la - $prior['mean'][0]) / $prior['sd'][0]) ** 2
                + 0.5 * (($lb - $prior['mean'][1]) / $prior['sd'][1]) ** 2;
        };
        $start = $prior['mean'];
        $churned = $table->churned();
        $opportunities = $table->opportunities();
        if ($opportunities > 0 && $churned > 0) {
            // Start at the prior's spread with the data's mean churn.
            $mean = min(0.9, $churned / $opportunities);
            $a = exp($prior['mean'][0]);
            $start = [log($a), log(max(1e-3, $a * (1 - $mean) / $mean))];
        }
        $best = Optimizer::minimize($negLogPost, $start);
        $hessian = Optimizer::hessian($negLogPost, $best['x']);
        $cov = Optimizer::inverseSpd($hessian);
        if ($cov === null) {
            // A flat direction: the prior's own spread is all that pins it.
            $cov = [[$prior['sd'][0] ** 2, 0.0], [0.0, $prior['sd'][1] ** 2]];
        }

        return new self(exp($best['x'][0]), exp($best['x'][1]), $cov);
    }

    /**
     * @param list<array{payments: int, churned: bool, entered: int, count: float}> $cells
     */
    public static function logLikelihood(array $cells, float $a, float $b): float
    {
        $lbab = Special::logBeta($a, $b);
        $logS = static fn (int $t): float => Special::logBeta($a, $b + $t) - $lbab;
        $ll = 0.0;
        foreach ($cells as $cell) {
            $n = $cell['payments'];
            $term = $cell['churned']
                // P(T = n) = B(α + 1, β + n - 1) / B(α, β)
                ? Special::logBeta($a + 1, $b + $n - 1) - $lbab
                : $logS($n - 1);
            if ($cell['entered'] > 0) {
                $term -= $logS($cell['entered']);
            }
            $ll += $cell['count'] * $term;
        }

        return $ll;
    }

    /** The chance of leaving at renewal t + 1 having survived t. */
    public function hazard(int $t): float
    {
        return $this->alpha / ($this->alpha + $this->beta + $t);
    }

    /** @return list<float> hazard(0 .. $n - 1) */
    public function hazards(int $n): array
    {
        $out = [];
        for ($t = 0; $t < $n; $t++) {
            $out[] = $this->hazard($t);
        }

        return $out;
    }

    /** The mean churn across new subscribers, α / (α + β). */
    public function meanChurn(): float
    {
        return $this->alpha / ($this->alpha + $this->beta);
    }

    /**
     * A draw of (α, β) from the fit's uncertainty, with standard normals $z.
     *
     * @param array{0: float, 1: float} $z
     */
    public function draw(array $z): self
    {
        $l = Optimizer::cholesky($this->covariance)
            ?? [[sqrt(max(0.0, $this->covariance[0][0])), 0.0], [0.0, sqrt(max(0.0, $this->covariance[1][1]))]];
        $la = log($this->alpha) + $l[0][0] * $z[0];
        $lb = log($this->beta) + $l[1][0] * $z[0] + $l[1][1] * $z[1];

        return new self(exp($la), exp($lb), $this->covariance);
    }

    /** @return array{alpha: float, beta: float, covariance: list<list<float>>} */
    public function toArray(): array
    {
        return ['alpha' => $this->alpha, 'beta' => $this->beta, 'covariance' => $this->covariance];
    }

    /** @param array<string, mixed> $a */
    public static function fromArray(array $a): self
    {
        return new self((float) $a['alpha'], (float) $a['beta'], $a['covariance']);
    }
}
