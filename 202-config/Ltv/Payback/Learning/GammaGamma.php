<?php

declare(strict_types=1);

namespace Prosper202\Ltv\Payback\Learning;

/**
 * What a repeat purchase is worth: the Gamma-Gamma model (Fader, Hardie and
 * Lee, "RFM and CLV", 2005). A customer's purchases vary about their own
 * mean ν as Gamma(p, ν); ν varies across customers as Gamma(q, γ). Fitted
 * on the mean value of each customer's repeat purchases; a new customer's
 * expected purchase value is p γ / (q - 1), held finite by keeping q above
 * 1 (q = 1 + e^θ).
 */
final class GammaGamma
{
    /** @param list<list<float>> $covariance of (ln p, ln (q - 1), ln γ) */
    public function __construct(
        public readonly float $p,
        public readonly float $q,
        public readonly float $gamma,
        public readonly array $covariance,
    ) {
    }

    /**
     * @param list<array{x: int, mean: float, count: float}> $customers x repeat purchases (> 0), their mean value
     * @param array{mean: list<float>, sd: list<float>} $prior on (ln p, ln (q - 1), ln γ)
     */
    public static function fit(array $customers, array $prior): self
    {
        $negLogPost = static function (array $v) use ($customers, $prior): float {
            foreach ($v as $x) {
                if (abs($x) > 15) {
                    return INF;
                }
            }
            $p = exp($v[0]);
            $q = 1 + exp($v[1]);
            $g = exp($v[2]);
            $penalty = 0.0;
            foreach ($v as $i => $x) {
                $penalty += 0.5 * (($x - $prior['mean'][$i]) / $prior['sd'][$i]) ** 2;
            }

            return -self::logLikelihood($customers, $p, $q, $g) + $penalty;
        };
        $best = Optimizer::minimize($negLogPost, $prior['mean'], 0.5, 6000);
        $cov = Optimizer::inverseSpd(Optimizer::hessian($negLogPost, $best['x']))
            ?? [[$prior['sd'][0] ** 2, 0.0, 0.0], [0.0, $prior['sd'][1] ** 2, 0.0], [0.0, 0.0, $prior['sd'][2] ** 2]];

        return new self(exp($best['x'][0]), 1 + exp($best['x'][1]), exp($best['x'][2]), $cov);
    }

    /** @param list<array{x: int, mean: float, count: float}> $customers */
    public static function logLikelihood(array $customers, float $p, float $q, float $g): float
    {
        $ll = 0.0;
        $lgq = Special::logGamma($q);
        $logG = log($g);
        // The gamma functions depend on x alone: once per distinct x.
        $byX = [];
        foreach ($customers as $c) {
            $x = $c['x'];
            $m = $c['mean'];
            if ($x < 1 || !($m > 0)) {
                continue;
            }
            $byX[$x] ??= Special::logGamma($p * $x + $q) - Special::logGamma($p * $x) - $lgq + $q * $logG
                + $p * $x * log($x);
            $ll += $c['count'] * ($byX[$x] + ($p * $x - 1) * log($m) - ($p * $x + $q) * log($g + $m * $x));
        }

        return $ll;
    }

    /** A new customer's expected repeat purchase value. */
    public function expectedValue(): float
    {
        return $this->p * $this->gamma / ($this->q - 1);
    }

    /** @param array{0: float, 1: float, 2: float} $z */
    public function draw(array $z): self
    {
        $l = Optimizer::cholesky($this->covariance);
        $x = [log($this->p), log($this->q - 1), log($this->gamma)];
        if ($l !== null) {
            for ($i = 0; $i < 3; $i++) {
                for ($j = 0; $j <= $i; $j++) {
                    $x[$i] += $l[$i][$j] * $z[$j];
                }
            }
        }

        return new self(exp($x[0]), 1 + exp($x[1]), exp($x[2]), $this->covariance);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['p' => $this->p, 'q' => $this->q, 'gamma' => $this->gamma, 'covariance' => $this->covariance];
    }

    /** @param array<string, mixed> $v */
    public static function fromArray(array $v): self
    {
        return new self((float) $v['p'], (float) $v['q'], (float) $v['gamma'], $v['covariance']);
    }
}
