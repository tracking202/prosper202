<?php

declare(strict_types=1);

namespace Prosper202\Statistics;

/**
 * How conversions per unit of spend vary across a set of rows, learned from
 * the rows themselves, with no shape assumed: the density of the log rate is
 * a smooth curve over a grid (a penalized spline whose most-penalized-away
 * shape is the log-normal), so a breakdown whose rows are spread like a
 * gamma, a log-normal, a heavy-tailed mix or a healthy bulk with a few
 * broken rows is read as spread that way. A row is judged by its posterior:
 * the curve, times how likely each rate makes the row's own conversions on
 * its spend.
 *
 * Each grid point is a narrow gamma (shape KERNEL, so about STEP wide in the
 * log), which keeps every posterior a mixture of gammas: the chances and
 * shortfalls are the incomplete gamma, never a sum over grid steps.
 *
 * The curve's smoothness is chosen by how well each of LAMBDAS explains the
 * rows (Laplace's approximation to the evidence), and its uncertainty is
 * kept: overTarget() answers the chance for each of DRAWS curves drawn from
 * the fit's Laplace posterior, and its third answer is their ENVELOPE
 * quantile, the odds a decision rests on. Fitted to its own estimate and
 * acted on at the mean, a flexible curve was measured to call 16–21% of
 * healthy rows waste where 10% was meant; at the envelope it holds about
 * 10% on every shape measured (WasteCalibrationTest).
 *
 * The prior on the curve: a third-difference penalty λ (so a log-normal costs
 * nothing), and a weak pull (RIDGE) toward a log-normal around $centreRate
 * with sd LOG_RATE_SD, which only matters when the rows hold almost no
 * conversions.
 *
 * Pure arithmetic with no I/O; it remembers the last row's weights.
 */
final class RatePrior
{
    /** Grid step in the log rate. */
    public const float STEP = 0.15;
    /** The grid runs this far below the rows' pooled log rate... */
    public const float BELOW = 5.0;
    /** ...and this far above, or further for a row whose own rate the top would misread. */
    public const float ABOVE = 2.5;
    /** The top misreads a row it explains worse than the row's own rate by this much in the log likelihood... */
    private const float MISREAD = 2.0;
    /** ...so the grid then runs this far above that rate... */
    private const float HEADROOM = 1.0;
    /** ...but never further than this above the pooled one. */
    private const float ABOVE_MAX = 12.0;
    /** Each grid point's gamma shape: about STEP wide in the log. */
    public const float KERNEL = 44.0;
    /** Cubic B-spline segments across a grid from BELOW to ABOVE; a longer one has as many to its length. */
    public const int SEGMENTS = 30;
    /** The third-difference penalties tried; the evidence picks one. */
    public const array LAMBDAS = [2.0, 20.0, 200.0, 2000.0];
    /** The pull toward the log-normal around the centre rate. */
    public const float RIDGE = 0.01;
    /** That log-normal's sd. */
    public const float LOG_RATE_SD = 2.0;
    /** The weight a kind of row not yet seen keeps: NEW_KIND / (rows + NEW_KIND). */
    public const float NEW_KIND = 1.0;
    /** Curves drawn from the fit's Laplace posterior, in antithetic pairs. */
    public const int DRAWS = 20;
    /** overTarget()'s third answer: the chance at this quantile over the drawn curves. */
    public const float ENVELOPE = 0.1;
    /** Rows are binned for the fit by conversions and by ln exposure, this wide. */
    private const float BIN = 0.02;
    /** A grid point less likely than the row's likeliest by this much in the log is left out. */
    private const float CUTOFF = 35.0;

    /** @var list<float> */
    private array $rates;
    /** @var list<float> */
    private array $inverse;
    /** @var list<float> the fitted curve's weights */
    private array $weights;
    /** @var list<list<float>> each drawn curve's weights */
    private array $draws;
    /** @var list<list<float>> the same in the log, for a row where the weights underflow */
    private array $logDraws;
    private float $typical;
    private float $cv;

    /** @var ?array{0: string, 1: array{0: list<array<int, float>>, 1: array<int, float>}} */
    private ?array $lastRow = null;

    /**
     * @param list<float> $rates
     * @param list<float> $weights the curve with the share kept for a kind not seen
     * @param list<list<float>> $draws
     * @param list<float> $curve the curve the rows show, which typicalRate() and spread() describe
     */
    private function __construct(
        array $rates,
        array $weights,
        array $draws,
        array $curve,
        /** The penalty the evidence chose. */
        public readonly float $smoothing,
        /** The rows the fit read: those with exposure above 0. */
        public readonly int $rows,
        /** Their conversions. */
        public readonly float $conversions,
    ) {
        $this->rates = $rates;
        $this->inverse = array_map(static fn (float $r): float => self::KERNEL / $r, $rates);
        $this->weights = $weights;
        $this->logDraws = $draws;
        $this->draws = array_map(static fn (array $lg): array => array_map('exp', $lg), $draws);
        $m = 0.0;
        $m2 = 0.0;
        foreach ($curve as $k => $w) {
            $m += $w * $rates[$k];
            $m2 += $w * $rates[$k] ** 2 * (1.0 + 1.0 / self::KERNEL);
        }
        $this->typical = $m;
        $this->cv = sqrt(max(0.0, $m2 - $m * $m)) / $m;
    }

    /**
     * @param list<array{0: float, 1: float}> $rows each row's [conversions, exposure]
     * @param float $centreRate conversions per unit of spend the weak pull is centred on
     * @param list<array{0: float, 1: float}> $judged other rows this prior will judge: their rates are kept on the grid
     */
    public static function fit(array $rows, float $centreRate, array $judged = []): self
    {
        if (!is_finite($centreRate) || $centreRate <= 0.0) {
            throw new \InvalidArgumentException("The centre rate must be a positive number; got $centreRate");
        }
        $bins = [];
        $n = 0;
        $sumY = 0.0;
        $sumE = 0.0;
        foreach ($rows as [$y, $e]) {
            if (!is_finite($y) || $y < 0.0 || !is_finite($e) || $e < 0.0) {
                throw new \InvalidArgumentException('Conversions and exposure must be finite and not negative');
            }
            if ($e <= 0.0) {
                continue;
            }
            $n++;
            $sumY += $y;
            $sumE += $e;
            $key = $y . ':' . (int) round(log($e) / self::BIN);
            $bins[$key] ??= [(float) $y, 0.0, 0];
            $bins[$key][1] += log($e);
            $bins[$key][2]++;
        }
        $u0 = log($centreRate);
        $c0 = $sumY > 0.0 ? log($sumY / $sumE) : $u0;
        $above = self::ABOVE;
        foreach ([...$rows, ...$judged] as [$y, $e]) {
            $above = max($above, self::reach($y, $e, $c0));
        }
        $K = (int) round((self::BELOW + $above) / self::STEP) + 1;
        $segments = (int) round(self::SEGMENTS * (self::BELOW + $above) / (self::BELOW + self::ABOVE));
        $theta = [];
        $rates = [];
        for ($k = 0; $k < $K; $k++) {
            $theta[$k] = $c0 - self::BELOW + $k * self::STEP;
            $rates[$k] = exp($theta[$k]);
        }
        $basis = Spline::basis($theta, $segments);
        $J = $segments + 3;
        $penalty = Spline::differencePenalty($J, 3);
        $reference = $basis->fit(array_map(static fn (float $t): float => -0.5 * (($t - $u0) / self::LOG_RATE_SD) ** 2, $theta));

        // Each bin's likelihood at each grid point, over the points within CUTOFF of its likeliest.
        $data = [];
        foreach ($bins as [$y, $sumLn, $count]) {
            $e = exp($sumLn / $count);
            $ll = [];
            foreach ($rates as $k => $r) {
                $b = self::KERNEL / $r;
                $ll[$k] = self::KERNEL * log($b / ($b + $e)) + ($y > 0.0 ? $y * log($e / ($b + $e)) : 0.0);
            }
            $top = max($ll);
            $from = 0;
            while ($ll[$from] < $top - self::CUTOFF) {
                $from++;
            }
            $to = $K - 1;
            while ($ll[$to] < $top - self::CUTOFF) {
                $to--;
            }
            $values = [];
            for ($k = $from; $k <= $to; $k++) {
                $values[] = exp($ll[$k] - $top);
            }
            $data[] = [$from, $values, (float) $count];
        }

        $fitter = new SplineDensityFit($basis, $penalty, $reference, self::RIDGE, $data);
        $best = null;
        $c = $reference;
        foreach (array_reverse(self::LAMBDAS) as $lambda) {
            [$c, $evidence, $chol] = $fitter->maximize($c, $lambda);
            if ($best === null || $evidence > $best[0]) {
                $best = [$evidence, $lambda, $c, $chol];
            }
        }
        [, $lambda, $c, $chol] = $best;
        // A kind of row none of the rows read shows (a broken one, say) keeps
        // NEW_KIND / (n + NEW_KIND) of the weight, spread as the reference.
        $eps = self::NEW_KIND / ($n + self::NEW_KIND);
        $refLog = $basis->logDensity($reference);
        $mix = static function (array $lg) use ($eps, $refLog): array {
            $out = [];
            foreach ($lg as $k => $v) {
                $a = log(1.0 - $eps) + $v;
                $b = log($eps) + $refLog[$k];
                $m = max($a, $b);
                $out[$k] = $m + log(exp($a - $m) + exp($b - $m));
            }

            return $out;
        };
        $weights = array_map('exp', $mix($basis->logDensity($c)));

        $random = new \Random\Randomizer(new \Random\Engine\Mt19937(595));
        $draws = [];
        for ($s = 0; $s < intdiv(self::DRAWS, 2); $s++) {
            $z = [];
            for ($j = 0; $j < $J; $j++) {
                $z[$j] = sqrt(-2.0 * log(1.0 - $random->nextFloat())) * cos(2.0 * M_PI * $random->nextFloat());
            }
            $x = Dense::solveUpper($chol, $z);
            foreach ([1.0, -1.0] as $sign) {
                $cs = [];
                for ($j = 0; $j < $J; $j++) {
                    $cs[$j] = $c[$j] + $sign * $x[$j];
                }
                $draws[] = $mix($basis->logDensity($cs));
            }
        }

        return new self($rates, $weights, $draws, array_map('exp', $basis->logDensity($c)), $lambda, $n, $sumY);
    }

    /** How far above the pooled log rate the grid has to run for this row to be read. */
    private static function reach(float $conversions, float $exposure, float $pooled): float
    {
        if ($conversions <= 0.0 || $exposure <= 0.0) {
            return self::ABOVE;
        }
        $over = log($conversions / $exposure) - $pooled - self::ABOVE;
        if ($over <= 0.0 || $conversions * ($over - 1.0 + exp(-$over)) <= self::MISREAD) {
            return self::ABOVE;
        }

        return min(self::ABOVE_MAX, self::ABOVE + $over + self::HEADROOM);
    }

    /**
     * Each drawn curve's posterior weights for this row, and their mean, over
     * the grid points that matter; remembered for the last row asked about.
     *
     * @return array{0: list<array<int, float>>, 1: array<int, float>}
     */
    private function rowWeights(float $conversions, float $exposure): array
    {
        $key = $conversions . ':' . $exposure;
        if ($this->lastRow !== null && $this->lastRow[0] === $key) {
            return $this->lastRow[1];
        }
        $ll = [];
        $top = -INF;
        foreach ($this->inverse as $k => $b) {
            $v = $exposure > 0.0
                ? self::KERNEL * log($b / ($b + $exposure)) + ($conversions > 0.0 ? $conversions * log($exposure / ($b + $exposure)) : 0.0)
                : 0.0;
            $ll[$k] = $v;
            $top = max($top, $v);
        }
        $lik = [];
        foreach ($ll as $k => $v) {
            if ($v >= $top - self::CUTOFF) {
                $lik[$k] = exp($v - $top);
            }
        }
        $each = [];
        $mean = [];
        $share = 1.0 / count($this->draws);
        foreach ($this->draws as $d => $g) {
            $w = [];
            $total = 0.0;
            foreach ($lik as $k => $l) {
                $w[$k] = $g[$k] * $l;
                $total += $w[$k];
            }
            if (!($total > 0.0)) {
                // The curve is below a float's range wherever this row could be: weigh it in the log.
                $lg = $this->logDraws[$d];
                $max = -INF;
                foreach ($lik as $k => $unused) {
                    $max = max($max, $lg[$k] + $ll[$k]);
                }
                $total = 0.0;
                foreach ($lik as $k => $unused) {
                    $w[$k] = exp($lg[$k] + $ll[$k] - $max);
                    $total += $w[$k];
                }
            }
            foreach ($w as $k => $u) {
                $w[$k] = $u / $total;
                $mean[$k] = ($mean[$k] ?? 0.0) + $share * $w[$k];
            }
            $each[] = $w;
        }
        $mean = array_filter($mean, static fn (float $w): bool => $w > 1e-12);
        $this->lastRow = [$key, [$each, $mean]];

        return $this->lastRow[1];
    }

    /**
     * [the chance the row's rate is below 1 / $targetCost, E[(1 − target ×
     * rate)⁺], that chance at its ENVELOPE quantile over the drawn curves]:
     * the chance it is over target, the share of its spend its sales are
     * expected not to pay for at the target, and the chance that holds
     * unless the rows' true spread is among the least favourable tenth of
     * what they allow.
     *
     * @return array{0: float, 1: float, 2: float}
     */
    public function overTarget(float $conversions, float $exposure, float $targetCost): array
    {
        [$each, $mean] = $this->rowWeights($conversions, $exposure);
        $below = [];
        $short = [];
        foreach ($mean as $k => $unused) {
            [$below[$k], $short[$k]] = GammaPoisson::belowAndShortfall(
                self::KERNEL + $conversions,
                $this->inverse[$k] + $exposure,
                $targetCost
            );
        }
        $chances = [];
        foreach ($each as $w) {
            $p = 0.0;
            foreach ($below as $k => $b) {
                $p += ($w[$k] ?? 0.0) * $b;
            }
            $chances[] = $p;
        }
        sort($chances);
        $mid = 0.0;
        $shortfall = 0.0;
        foreach ($mean as $k => $w) {
            $mid += $w * $below[$k];
            $shortfall += $w * $short[$k];
        }
        $low = $chances[max(0, (int) ceil(self::ENVELOPE * count($chances)) - 1)];

        return [min(1.0, max(0.0, $mid)), min(1.0, max(0.0, $shortfall)), min(1.0, max(0.0, $low))];
    }

    /**
     * The chance that a row's rate is below $rate after $conversions on
     * $exposure, over the mean of the drawn curves.
     */
    public function chanceRateBelow(float $conversions, float $exposure, float $rate): float
    {
        if ($rate <= 0.0) {
            return 0.0;
        }
        $p = 0.0;
        foreach ($this->rowWeights($conversions, $exposure)[1] as $k => $w) {
            $p += $w * GammaPoisson::lowerRegularized(self::KERNEL + $conversions, ($this->inverse[$k] + $exposure) * $rate);
        }

        return min(1.0, max(0.0, $p));
    }

    /**
     * The exposure at which a row with $conversions would first reach
     * $sureness by overTarget()'s third answer (the odds decisions rest on):
     * the bound doubles from 50 targets until it does, then a bisection in
     * the log of the exposure to two parts in a thousand and on to half a
     * cent, so an answer rounded up to cents is sure and a cent under it is
     * not.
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
        foreach ($this->rowWeights($conversions, $exposure)[1] as $k => $w) {
            $mean += $w * (self::KERNEL + $conversions) / ($this->inverse[$k] + $exposure);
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
     * The gamma with the curve's mean and spread, as [shape, inverse scale]:
     * what a row starts from, in conversions and in spend.
     *
     * @return array{0: float, 1: float}
     */
    public function central(): array
    {
        $shape = 1.0 / max(1e-9, $this->cv ** 2);

        return [$shape, $shape / $this->typical];
    }

    /** The curve's mean rate: a typical row's. */
    public function typicalRate(): float
    {
        return $this->typical;
    }

    /** The curve's coefficient of variation: how much the rows' rates differ, as a share of their mean. */
    public function spread(): float
    {
        return $this->cv;
    }

    /** The curve's weight below $rate: the share of rows expected to convert slower. */
    public function shareBelow(float $rate): float
    {
        $p = 0.0;
        foreach ($this->weights as $k => $w) {
            $p += $w * GammaPoisson::lowerRegularized(self::KERNEL, $this->inverse[$k] * $rate);
        }

        return $p;
    }

    public function gridPoints(): int
    {
        return count($this->rates);
    }
}
