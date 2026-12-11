<?php

declare(strict_types=1);

namespace Prosper202\Statistics;

/**
 * How conversions per unit of spend vary across a set of rows, learned from
 * the rows themselves (hierarchical Bayes): each row's rate is drawn from
 * Gamma(shape α, mean m), so its conversions on `exposure` spend are
 * negative binomial, and α and m are themselves uncertain. A row is judged
 * by its posterior, Σ w Gamma(α + conversions, α / m + exposure) over the
 * (α, m) the rows make likely, weighted by how likely: a row with little
 * spend reads as a typical row of its set, and its own traffic moves it.
 *
 * Integrating over α and m rather than plugging in their best values is
 * what keeps the odds honest when the rows are few: a handful of rows that
 * happen to differ is not read as rows that differ wildly, nor a handful
 * that agree as every row converting at one rate.
 *
 * Priors on α and m: σ = 1 / sqrt(α), the rows' coefficient of variation,
 * is half-Cauchy with scale 1 (rows of one breakdown usually differ by tens
 * of percent, sometimes by several times); ln m is normal around
 * $centreRate with sd 2 (a factor of 7 either way), which only matters when
 * the rows hold almost no conversions.
 *
 * The integral is a grid in ln α, laid over where the posterior is (a
 * coarse pass finds it, a finer one covers it), times a 5-point
 * Gauss–Hermite rule in ln m around each α's best m; the lightest nodes,
 * together under a thousandth of the mass, are dropped (no chance moves by
 * more than that). overTarget() also answers the chance at the ENVELOPE
 * quantile over the (α, m) nodes, for decisions that must hold whichever
 * of them the rows really follow.
 *
 * A row may also follow none of the others (OUTLIER_SHARE): a gamma of σ 1
 * around the rows' typical rate. Under each (α, m) the row's chance of
 * being an outlier is updated by how much better that gamma explains its
 * own conversions than Gamma(α, m) does, so the envelope runs over (α, m)
 * with each node's own mixture, never over the outlier question itself.
 * Rows that agree closely then still let one that plainly differs be
 * called, and a row that only had a bad week stays with the rest.
 *
 * Pure arithmetic with no I/O; it remembers the last row's weights.
 */
final class GammaPoissonPrior
{
    public const float MIN_SHAPE = 0.05;
    public const float MAX_SHAPE = 10000.0;
    /** The half-Cauchy scale of σ = 1 / sqrt(α). */
    public const float SIGMA_SCALE = 1.0;
    /** The sd of ln m around the centre rate. */
    public const float LOG_RATE_SD = 2.0;

    private const int COARSE = 40;
    private const int FINE = 12;
    /** The fine pass covers every coarse node within this many log units of the best. */
    private const float SPAN = 10.0;
    private const float PRUNE = 1e-3;
    /**
     * overTarget()'s third answer: the chance that holds for all but this
     * share of the posterior's (α, m), the odds a decision rests on.
     */
    public const float ENVELOPE = 0.2;
    /**
     * The prior share of rows that follow none of the others: a broken page,
     * a bot-ridden placement, a term nothing like the rest. Without it a set
     * of rows that agree closely could never call one that plainly differs
     * (a row with no sale after spending the price of thirty at the others'
     * rate read as a typical row).
     */
    public const float OUTLIER_SHARE = 0.05;
    /** An outlier's rate is Gamma(OUTLIER_SHAPE, mean the typical rate): σ = 1. */
    public const float OUTLIER_SHAPE = 1.0;

    private const array HERMITE = [
        [0.0, 0.9453087204829419],
        [0.9585724646138185, 0.3936193231522412],
        [-0.9585724646138185, 0.3936193231522412],
        [2.0201828704560856, 0.01995324205904591],
        [-2.0201828704560856, 0.01995324205904591],
    ];

    /**
     * @param list<array{0: float, 1: float, 2: float}> $nodes [shape, inverse scale, weight], weights summing to 1
     */
    private float $typical;

    /** @var ?array{0: string, 1: array{0: array{0: float, 1: float}, 1: list<float>, 2: float}} */
    private ?array $lastRow = null;

    private function __construct(
        private readonly array $nodes,
        /** The rows the fit read: those with exposure above 0. */
        public readonly int $rows,
        /** Their conversions. */
        public readonly float $conversions,
    ) {
        $typical = 0.0;
        foreach ($nodes as [$shape, $scale, $w]) {
            $typical += $w * $shape / $scale;
        }
        $this->typical = $typical;
    }

    /**
     * @param list<array{0: float, 1: float}> $rows each row's [conversions, exposure]
     * @param float $centreRate conversions per unit of spend the prior on m is centred on
     */
    public static function fit(array $rows, float $centreRate): self
    {
        if (!is_finite($centreRate) || $centreRate <= 0.0) {
            throw new \InvalidArgumentException("The centre rate must be a positive number; got $centreRate");
        }
        $ys = [];
        $es = [];
        foreach ($rows as [$y, $e]) {
            if (!is_finite($y) || $y < 0.0 || !is_finite($e) || $e < 0.0) {
                throw new \InvalidArgumentException('Conversions and exposure must be finite and not negative');
            }
            if ($e > 0.0) {
                $ys[] = (float) $y;
                $es[] = (float) $e;
            }
        }
        $u0 = log($centreRate);
        $n = count($ys);
        $sumY = array_sum($ys);
        $counts = [];
        foreach ($ys as $y) {
            if ($y > 0.0) {
                $key = (string) $y;
                $counts[$key] = ($counts[$key] ?? 0) + 1;
            }
        }

        // ln p(rows | α, e^u) + ln p(u), the lnΓ(y + 1) terms left out.
        $logLik = static function (float $shape, float $lnGammaTerms, float $u) use ($ys, $es, $u0): float {
            $m = exp($u);
            $ll = $lnGammaTerms - 0.5 * (($u - $u0) / self::LOG_RATE_SD) ** 2;
            foreach ($ys as $i => $y) {
                $mu = $m * $es[$i];
                $ll += $shape * log($shape / ($shape + $mu));
                if ($y > 0.0) {
                    $ll += $y * log($mu / ($shape + $mu));
                }
            }

            return $ll;
        };
        $lnGammaTerms = static function (float $shape) use ($counts): float {
            $t = 0.0;
            $lnG = GammaPoisson::lnGamma($shape);
            foreach ($counts as $y => $k) {
                $t += $k * (GammaPoisson::lnGamma($shape + (float) $y) - $lnG);
            }

            return $t;
        };
        // Each α's best ln m, its curvature there, and the α's log weight by Laplace.
        $node = static function (float $lnShape) use ($ys, $es, $sumY, $u0, $logLik, $lnGammaTerms): array {
            $shape = exp($lnShape);
            [$u, $info] = self::bestLogRate($shape, $ys, $es, $sumY, $u0);
            $g = $lnGammaTerms($shape);
            $sigma = 1.0 / sqrt($shape);
            // Half-Cauchy on σ, carried to ln α: p(σ) |dσ / d ln α| ∝ σ / (1 + (σ/s)²).
            $hyper = log($sigma / (1.0 + ($sigma / self::SIGMA_SCALE) ** 2));
            $peak = $logLik($shape, $g, $u);

            return ['ln_shape' => $lnShape, 'shape' => $shape, 'u' => $u, 'info' => $info, 'gamma' => $g,
                'laplace' => $hyper + $peak + 0.5 * log(2.0 * M_PI / $info), 'hyper' => $hyper, 'peak' => $peak];
        };

        $lo = log(self::MIN_SHAPE);
        $hi = log(self::MAX_SHAPE);
        $coarse = [];
        for ($i = 0; $i < self::COARSE; $i++) {
            $coarse[] = $node($lo + $i * ($hi - $lo) / (self::COARSE - 1));
        }
        $best = max(array_column($coarse, 'laplace'));
        $first = self::COARSE - 1;
        $last = 0;
        foreach ($coarse as $i => $c) {
            if ($c['laplace'] >= $best - self::SPAN) {
                $first = min($first, $i);
                $last = max($last, $i);
            }
        }
        $step = ($hi - $lo) / (self::COARSE - 1);
        $from = max($lo, $lo + ($first - 1) * $step);
        $to = min($hi, $lo + ($last + 1) * $step);
        $fineStep = ($to - $from) / (self::FINE - 1);

        $weighted = [];
        for ($i = 0; $i < self::FINE; $i++) {
            $c = $node($from + $i * $fineStep);
            $width = sqrt(2.0 / $c['info']);
            foreach (self::HERMITE as [$x, $w]) {
                $u = $c['u'] + $width * $x;
                $weighted[] = [
                    $c['shape'],
                    $c['shape'] / exp($u),
                    $c['hyper'] + log($width * $w) + $logLik($c['shape'], $c['gamma'], $u) + $x * $x,
                ];
            }
        }
        $top = max(array_column($weighted, 2));
        $total = 0.0;
        foreach ($weighted as $k => $w) {
            $weighted[$k][2] = exp($w[2] - $top);
            $total += $weighted[$k][2];
        }
        // The lightest nodes, together under PRUNE of the mass, are dropped.
        usort($weighted, static fn (array $a, array $b): int => $a[2] <=> $b[2]);
        $dropped = 0.0;
        $nodes = [];
        foreach ($weighted as $w) {
            if ($dropped + $w[2] <= self::PRUNE * $total) {
                $dropped += $w[2];
                continue;
            }
            $nodes[] = $w;
        }
        foreach ($nodes as $k => $w) {
            $nodes[$k][2] = $w[2] / ($total - $dropped);
        }
        usort($nodes, static fn (array $a, array $b): int => $b[2] <=> $a[2]);

        return new self($nodes, $n, $sumY);
    }

    /**
     * The chance that a row's rate is below $rate after $conversions on
     * $exposure: Σ w P(α + y, (α / m + exposure) × rate) over the nodes and
     * the outlier component, each weighted for this row (rowNodes()).
     */
    public function chanceRateBelow(float $conversions, float $exposure, float $rate): float
    {
        if ($rate <= 0.0) {
            return 0.0;
        }
        $p = 0.0;
        foreach ($this->rowNodes($conversions, $exposure) as [$shape, $scale, $w]) {
            $p += $w * GammaPoisson::lowerRegularized($shape + $conversions, ($scale + $exposure) * $rate);
        }

        return min(1.0, max(0.0, $p));
    }

    /**
     * The chance the row follows none of the other rows: OUTLIER_SHARE
     * updated by how much likelier its conversions on its spend are under
     * the outlier component than under the rows' own.
     */
    public function outlierChance(float $conversions, float $exposure): float
    {
        return $this->rowWeights($conversions, $exposure)[2];
    }

    /**
     * The nodes as this row's posterior weighs them: each of the rows' own
     * nodes less its chance the row is an outlier, and the outlier
     * component with the rest.
     *
     * @return list<array{0: float, 1: float, 2: float}>
     */
    private function rowNodes(float $conversions, float $exposure): array
    {
        [$outlier, $chances, $chance] = $this->rowWeights($conversions, $exposure);
        $nodes = [];
        foreach ($this->nodes as $k => [$shape, $scale, $w]) {
            $nodes[] = [$shape, $scale, $w * (1.0 - $chances[$k])];
        }
        $nodes[] = [$outlier[0], $outlier[1], $chance];

        return $nodes;
    }

    /**
     * The outlier component [shape, inverse scale], the chance the row
     * follows it under each node, and that chance over all of them,
     * remembered for the last row asked about.
     *
     * @return array{0: array{0: float, 1: float}, 1: list<float>, 2: float}
     */
    private function rowWeights(float $conversions, float $exposure): array
    {
        $key = $conversions . ':' . $exposure;
        if ($this->lastRow !== null && $this->lastRow[0] === $key) {
            return $this->lastRow[1];
        }
        $outlier = [self::OUTLIER_SHAPE, self::OUTLIER_SHAPE / $this->typical];
        // ln NB(y | α, α / β, E) less the lnΓ(y + 1) every component shares.
        $logLik = static function (float $shape, float $inverseScale) use ($conversions, $exposure): float {
            $ll = GammaPoisson::lnGamma($shape + $conversions) - GammaPoisson::lnGamma($shape)
                + $shape * log($inverseScale / ($inverseScale + $exposure));
            if ($conversions > 0.0) {
                $ll += $conversions * log($exposure / ($inverseScale + $exposure));
            }

            return $ll;
        };
        $lnOut = log(self::OUTLIER_SHARE) + $logLik($outlier[0], $outlier[1]);
        $lnStay = log(1.0 - self::OUTLIER_SHARE);
        $chances = [];
        $chance = 0.0;
        foreach ($this->nodes as [$shape, $scale, $w]) {
            $c = 1.0 / (1.0 + exp($lnStay + $logLik($shape, $scale) - $lnOut));
            $chances[] = $c;
            $chance += $w * $c;
        }
        $this->lastRow = [$key, [$outlier, $chances, $chance]];

        return $this->lastRow[1];
    }

    /**
     * [the chance the row's rate is below 1 / $targetCost, E[(1 − target ×
     * rate)⁺], that chance at its ENVELOPE quantile over (α, m)]: the chance
     * it is over target, the share of its spend its sales are expected not
     * to pay for at the target, and the chance that holds unless the rows
     * are among the least likely fifth of what they allow (the posterior
     * over α and m spreads widest when the rows are few, and a decision
     * taken at its mean was measured to call 17–20% of healthy rows waste
     * on 20 to 60 rows where 10% was meant; at the envelope, about 10%).
     *
     * @return array{0: float, 1: float, 2: float}
     */
    public function overTarget(float $conversions, float $exposure, float $targetCost): array
    {
        [$outlier, $chances] = $this->rowWeights($conversions, $exposure);
        [$bo, $so] = GammaPoisson::belowAndShortfall($outlier[0] + $conversions, $outlier[1] + $exposure, $targetCost);
        $below = 0.0;
        $share = 0.0;
        $each = [];
        foreach ($this->nodes as $k => [$shape, $scale, $w]) {
            [$b, $sh] = GammaPoisson::belowAndShortfall($shape + $conversions, $scale + $exposure, $targetCost);
            $c = $chances[$k];
            $b = (1.0 - $c) * $b + $c * $bo;
            $below += $w * $b;
            $share += $w * ((1.0 - $c) * $sh + $c * $so);
            $each[] = [$b, $w];
        }
        usort($each, static fn (array $x, array $y): int => $x[0] <=> $y[0]);
        $low = $each[0][0];
        $mass = 0.0;
        foreach ($each as [$b, $w]) {
            $mass += $w;
            $low = $b;
            if ($mass >= self::ENVELOPE) {
                break;
            }
        }

        return [min(1.0, max(0.0, $below)), min(1.0, max(0.0, $share)), min(1.0, max(0.0, $low))];
    }

    /**
     * The exposure at which a row with $conversions would first reach
     * $sureness by overTarget()'s third answer (the odds decisions rest on):
     * the bound doubles from 50 targets until it does, then a bisection in
     * the log of the exposure to two parts in a thousand and on to half a
     * cent, so an answer rounded up to cents is sure and a cent under it is
     * not. Every component's
     * chance rises to 1 as exposure grows, so a bound is found.
     */
    public function exposureToBeSure(float $conversions, float $targetCost, float $sureness): float
    {
        if (!($sureness > 0.0 && $sureness < 1.0)) {
            throw new \InvalidArgumentException("Sureness must be between 0 and 1; got $sureness");
        }
        if (!is_finite($targetCost) || $targetCost <= 0.0) {
            throw new \InvalidArgumentException("The target cost must be a positive number; got $targetCost");
        }
        $sure = fn (float $e): bool => $this->overTarget($conversions, $e, $targetCost)[2] >= $sureness;
        $hi = $targetCost * 50.0;
        $lo = 0.0;
        if ($sure($hi)) {
            $lo = $hi;
            while ($lo > $targetCost * 1e-6 && $sure($lo)) {
                $hi = $lo;
                $lo /= 2.0;
            }
            if ($sure($lo)) {
                return $lo;
            }
        } else {
            while (!$sure($hi)) {
                $lo = $hi;
                $hi *= 2.0;
                if (!is_finite($hi)) {
                    throw new \RuntimeException(
                        "No exposure makes $conversions conversions $sureness sure to cost above $targetCost"
                    );
                }
            }
        }
        while ($hi / max($lo, 1e-300) > 1.002 || ($hi - $lo > 0.005 && $hi / max($lo, 1e-300) > 1.0 + 1e-12)) {
            $mid = $hi / max($lo, 1e-300) > 1.002 ? sqrt($lo * $hi) : ($lo + $hi) / 2.0;
            if ($sure($mid)) {
                $hi = $mid;
            } else {
                $lo = $mid;
            }
        }

        return $hi;
    }

    /** The row's posterior mean rate. */
    public function meanRate(float $conversions, float $exposure): float
    {
        $mean = 0.0;
        foreach ($this->rowNodes($conversions, $exposure) as [$shape, $scale, $w]) {
            $mean += $w * ($shape + $conversions) / ($scale + $exposure);
        }

        return $mean;
    }

    /** The $p quantile of the row's rate, by bisection on the log scale to a part in 1e4. */
    public function rateQuantile(float $conversions, float $exposure, float $p): float
    {
        if (!($p > 0.0 && $p < 1.0)) {
            throw new \InvalidArgumentException("A quantile is between 0 and 1; got $p");
        }
        $lo = $hi = $this->meanRate($conversions, $exposure);
        while ($this->chanceRateBelow($conversions, $exposure, $lo) > $p) {
            $lo /= 2.0;
            if ($lo < 1e-300) {
                return 0.0;
            }
        }
        while ($this->chanceRateBelow($conversions, $exposure, $hi) < $p) {
            $hi *= 2.0;
        }
        while ($hi / $lo > 1.0 + 1e-4) {
            $mid = sqrt($lo * $hi);
            if ($this->chanceRateBelow($conversions, $exposure, $mid) < $p) {
                $lo = $mid;
            } else {
                $hi = $mid;
            }
        }

        return sqrt($lo * $hi);
    }

    /**
     * The likeliest (α, α / m): what a row starts from, in conversions and
     * in spend, under the single most likely shape and mean.
     *
     * @return array{0: float, 1: float}
     */
    public function central(): array
    {
        return [$this->nodes[0][0], $this->nodes[0][1]];
    }

    /** The rows' mean rate, Σ w m over the nodes: a typical row's, and an outlier's centre. */
    public function typicalRate(): float
    {
        return $this->typical;
    }

    /**
     * The posterior mean of σ = 1 / sqrt(α): how much the rows' rates differ,
     * as a share of their mean.
     */
    public function spread(): float
    {
        $s = 0.0;
        foreach ($this->nodes as [$shape, , $w]) {
            $s += $w / sqrt($shape);
        }

        return $s;
    }

    public function nodeCount(): int
    {
        return count($this->nodes);
    }

    /**
     * The ln m that makes the rows likeliest for this shape, its normal
     * prior included: the root of Σy − Σ(α + y) m e / (α + m e) − (u − u0) /
     * sd², which strictly decreases in u = ln m, by Newton's method inside a
     * bracket. The second element is the curvature there (the information
     * about u).
     *
     * @param list<float> $ys
     * @param list<float> $es
     * @return array{0: float, 1: float}
     */
    private static function bestLogRate(float $shape, array $ys, array $es, float $sumY, float $u0): array
    {
        $precision = 1.0 / (self::LOG_RATE_SD ** 2);
        $h = static function (float $u) use ($shape, $ys, $es, $sumY, $u0, $precision): array {
            $m = exp($u);
            $f = $sumY - ($u - $u0) * $precision;
            $info = $precision;
            foreach ($ys as $i => $y) {
                $me = $m * $es[$i];
                $den = $shape + $me;
                $f -= ($shape + $y) * $me / $den;
                $info += ($shape + $y) * $shape * $me / ($den * $den);
            }

            return [$f, $info];
        };
        $sumE = array_sum($es);
        $u = $sumY > 0.0 && $sumE > 0.0 ? log($sumY / $sumE) : $u0;
        $uLo = min($u, $u0) - 60.0;
        $uHi = max($u, $u0) + 60.0;
        for ($i = 0; $i < 300; $i++) {
            [$f, $info] = $h($u);
            if ($f > 0.0) {
                $uLo = $u;
            } else {
                $uHi = $u;
            }
            if (abs($f) <= 1e-9 * max(1.0, $sumY) || $uHi - $uLo < 1e-12) {
                return [$u, $info];
            }
            $next = $u + $f / $info;
            $u = ($next > $uLo && $next < $uHi) ? $next : ($uLo + $uHi) / 2.0;
        }

        throw new \RuntimeException("The mean rate did not converge for shape $shape");
    }
}
