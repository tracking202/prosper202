<?php

declare(strict_types=1);

namespace Prosper202\Ltv\Payback\Learning;

/**
 * Repeat purchases without a subscription: the BG/NBD model (Fader, Hardie
 * and Lee, "Counting your customers the easy way", 2005). While active a
 * customer buys at their own rate λ ~ Gamma(r, α) a month; after each
 * purchase they become inactive for good with their own chance p ~
 * Beta(a, b). A customer is summarised by x repeat purchases, the month of
 * the last one t_x and their age T, all counted from the first purchase.
 *
 * Fitted by maximum a posteriori with a weak normal prior on the logs of
 * (r, α, a, b). Expected repeat purchases of a new customer within t months
 * are E_p[(1 - (α / (α + p t))^r) / p] over p ~ Beta(a, b), integrated by
 * tanh-sinh quadrature, which takes the Beta density's ends as they come
 * and so holds for every a (the closed form through 2F1 needs a > 1).
 */
final class BgNbd
{
    /** @param list<list<float>> $covariance of (ln r, ln α, ln a, ln b) */
    public function __construct(
        public readonly float $r,
        public readonly float $alpha,
        public readonly float $a,
        public readonly float $b,
        public readonly array $covariance,
    ) {
    }

    /**
     * @param list<array{x: int, tx: float, t: float, count: float}> $customers in months
     * @param array{mean: list<float>, sd: list<float>} $prior on (ln r, ln α, ln a, ln b)
     */
    public static function fit(array $customers, array $prior): self
    {
        $negLogPost = static function (array $p) use ($customers, $prior): float {
            foreach ($p as $v) {
                if (abs($v) > 12) {
                    return INF;
                }
            }
            [$r, $alpha, $a, $b] = array_map('exp', $p);
            $penalty = 0.0;
            foreach ($p as $i => $v) {
                $penalty += 0.5 * (($v - $prior['mean'][$i]) / $prior['sd'][$i]) ** 2;
            }

            return -self::logLikelihood($customers, $r, $alpha, $a, $b) + $penalty;
        };
        $best = Optimizer::minimize($negLogPost, $prior['mean'], 0.5, 6000);
        $cov = Optimizer::inverseSpd(Optimizer::hessian($negLogPost, $best['x']));
        if ($cov === null) {
            $cov = [];
            foreach ($prior['sd'] as $i => $sd) {
                $row = array_fill(0, 4, 0.0);
                $row[$i] = $sd ** 2;
                $cov[] = $row;
            }
        }
        [$r, $alpha, $a, $b] = array_map('exp', $best['x']);

        return new self($r, $alpha, $a, $b, $cov);
    }

    /** @param list<array{x: int, tx: float, t: float, count: float}> $customers */
    public static function logLikelihood(array $customers, float $r, float $alpha, float $a, float $b): float
    {
        $lbab = Special::logBeta($a, $b);
        $lgr = Special::logGamma($r);
        $logAlpha = log($alpha);
        // The special functions depend on x alone: once per distinct x.
        $byX = [];
        $ll = 0.0;
        foreach ($customers as $c) {
            $x = $c['x'];
            if (!isset($byX[$x])) {
                $common = Special::logGamma($r + $x) - $lgr + $r * $logAlpha;
                $byX[$x] = [
                    Special::logBeta($a, $b + $x) - $lbab + $common,
                    $x > 0 ? Special::logBeta($a + 1, $b + $x - 1) - $lbab + $common : 0.0,
                ];
            }
            [$firstConst, $secondConst] = $byX[$x];
            $first = $firstConst - ($r + $x) * log($alpha + $c['t']);
            if ($x > 0) {
                $second = $secondConst - ($r + $x) * log($alpha + $c['tx']);
                $hi = max($first, $second);
                $term = $hi + log(exp($first - $hi) + exp($second - $hi));
            } else {
                $term = $first;
            }
            $ll += $c['count'] * $term;
        }

        return $ll;
    }

    /** Expected repeat purchases of a new customer within $months of the first. */
    public function expectedRepeats(float $months): float
    {
        if (!($months > 0)) {
            return 0.0;
        }
        $r = $this->r;
        $alpha = $this->alpha;
        $f = static fn (float $p): float => $p < 1e-12
            ? $r * $months / $alpha
            : (1 - ($alpha / ($alpha + $p * $months)) ** $r) / $p;

        return Quadrature::betaExpectation($f, $this->a, $this->b);
    }

    /** The closed form, for a > 1 only: what expectedRepeats() is held to in its test. */
    public function expectedRepeatsClosedForm(float $months): float
    {
        if (!($this->a > 1)) {
            throw new \LogicException('The closed form needs a > 1');
        }
        $z = $months / ($this->alpha + $months);
        $h = Special::hyp2f1($this->r, $this->b, $this->a + $this->b - 1, $z);

        return ($this->a + $this->b - 1) / ($this->a - 1)
            * (1 - ($this->alpha / ($this->alpha + $months)) ** $this->r * $h);
    }

    /** @param array{0: float, 1: float, 2: float, 3: float} $z standard normals */
    public function draw(array $z): self
    {
        $l = Optimizer::cholesky($this->covariance);
        $mean = [log($this->r), log($this->alpha), log($this->a), log($this->b)];
        $x = $mean;
        if ($l !== null) {
            for ($i = 0; $i < 4; $i++) {
                for ($j = 0; $j <= $i; $j++) {
                    $x[$i] += $l[$i][$j] * $z[$j];
                }
            }
        }

        return new self(exp($x[0]), exp($x[1]), exp($x[2]), exp($x[3]), $this->covariance);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['r' => $this->r, 'alpha' => $this->alpha, 'a' => $this->a, 'b' => $this->b,
            'covariance' => $this->covariance];
    }

    /** @param array<string, mixed> $v */
    public static function fromArray(array $v): self
    {
        return new self((float) $v['r'], (float) $v['alpha'], (float) $v['a'], (float) $v['b'], $v['covariance']);
    }
}
