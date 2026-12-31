<?php

declare(strict_types=1);

namespace Prosper202\Bids;

/**
 * How much a campaign's own few clicks, sales and cancellations say, for
 * the bids: each measured rate is a posterior, not a ratio.
 *
 *  - A conversion rate is Beta-binomial: the prior is a Beta whose mean is
 *    a broader rate (the account's other campaigns for a campaign, the
 *    campaign for one of its traffic sources) and whose strength, in
 *    clicks, is estimated from how far the sibling rates spread beyond
 *    what their own sampling explains (method of moments, empirical
 *    Bayes, with the spread read at its upper bound so a few siblings that
 *    agree by chance do not make the prior too strong). The bid takes the posterior's RATE_QUANTILE (the 20th
 *    percentile): the rate is at least that with 80% probability, so one
 *    lucky sale in ten clicks does not set a bid at 10%. With no broader
 *    rate to lean on, the prior is Jeffreys' Beta(1/2, 1/2).
 *  - Monthly churn is an exposure hazard: cancellations over the
 *    subscriber-months at risk (a subscription counts from when it started
 *    or the window opened, to when it was cancelled or now), Gamma-Poisson
 *    with a prior worth CHURN_PRIOR_MONTHS subscriber-months at a broader
 *    rate. The bid takes the posterior's CHURN_QUANTILE (80th percentile):
 *    churn is at most that with 80% probability, so 0 cancellations in 20
 *    subscriptions does not read as 0%.
 *
 * Pure functions; the quantiles are bisections on the regularized
 * incomplete beta and gamma functions (Numerical Recipes' continued
 * fraction and series), good to about 1e-10.
 */
final class Evidence
{
    /** The conversion rate a bid takes: its posterior's 20th percentile. */
    public const float RATE_QUANTILE = 0.2;

    /** The monthly churn a bid takes: its posterior's 80th percentile. */
    public const float CHURN_QUANTILE = 0.8;

    /** Sales a rate needs behind it before a cost per click is called under or over its target. */
    public const int MIN_SALES = 10;

    /** Sales the broader rate needs behind it to be the prior's mean. */
    public const int PRIOR_MEAN_MIN_SALES = 10;

    /** The prior's strength in sales when the siblings cannot measure it, and the most and least it is held to. */
    public const float PRIOR_SALES_DEFAULT = 5.0;
    public const float PRIOR_SALES_MIN = 0.5;
    public const float PRIOR_SALES_MAX = 50.0;

    /** A sibling counts toward the prior's strength with this many clicks; three are needed. */
    public const int SIBLING_MIN_CLICKS = 30;
    public const int SIBLINGS_MIN = 3;

    /** The siblings' spread is read at the 80th percentile of its chi-square, so the prior errs weak. */
    public const float SPREAD_QUANTILE = 0.2;

    /** The churn prior's strength, in subscriber-months. */
    public const float CHURN_PRIOR_MONTHS = 24.0;

    /** The broader churn needs this many subscriber-months behind it to be the prior's mean. */
    public const float CHURN_PRIOR_MEAN_MIN_MONTHS = 60.0;

    private function __construct()
    {
    }

    /**
     * The prior's strength in clicks from sibling units' [sales, clicks]:
     * the between-unit variance of their rates, less what binomial sampling
     * alone would give, read as a Beta's. Null when fewer than SIBLINGS_MIN
     * siblings have SIBLING_MIN_CLICKS clicks, or none of them sold.
     *
     * @param list<array{0: int, 1: int}> $units
     */
    public static function priorClicks(array $units): ?float
    {
        $rates = [];
        $inverse = 0.0;
        $sales = 0;
        $clicks = 0;
        foreach ($units as [$x, $n]) {
            if ($n < self::SIBLING_MIN_CLICKS || $x < 0 || $x > $n) {
                continue;
            }
            $rates[] = $x / $n;
            $inverse += 1 / $n;
            $sales += $x;
            $clicks += $n;
        }
        $k = count($rates);
        if ($k < self::SIBLINGS_MIN || $sales === 0 || $sales === $clicks) {
            return null;
        }
        $mu = $sales / $clicks;
        $mean = array_sum($rates) / $k;
        $spread = 0.0;
        foreach ($rates as $p) {
            $spread += ($p - $mean) ** 2;
        }
        // The spread's upper bound, not its estimate: a few siblings that
        // happen to agree would otherwise make the prior too sure of itself
        // (measured: the 20th percentile then covered 71-74% of true rates).
        $chi = 2 * self::gammaQuantile(($k - 1) / 2, 1.0, self::SPREAD_QUANTILE);
        $between = $spread / $chi - $mu * (1 - $mu) * $inverse / $k;
        $most = self::PRIOR_SALES_MAX / $mu;
        $least = self::PRIOR_SALES_MIN / $mu;
        if (!($between > 0)) {
            return $most;
        }

        return max($least, min($most, $mu * (1 - $mu) / $between - 1));
    }

    /**
     * A conversion rate from $sales in $clicks, shrunk toward $priorMean with
     * the weight of $priorClicks clicks (Jeffreys' prior when $priorMean is
     * null), and the rate a bid takes.
     *
     * @return array{observed: ?float, prior_mean: ?float, prior_clicks: float, mean: float, lower: float,
     *     quantile: float, sales: int, clicks: int}
     */
    public static function conversionRate(int $sales, int $clicks, ?float $priorMean, ?float $priorClicks): array
    {
        if ($clicks < 0 || $sales < 0 || $sales > $clicks) {
            throw new \InvalidArgumentException("No rate of $sales sales in $clicks clicks");
        }
        if ($priorMean !== null && $priorMean > 0 && $priorMean < 1) {
            $strength = $priorClicks ?? self::PRIOR_SALES_DEFAULT / $priorMean;
            $a = $priorMean * $strength;
            $b = (1 - $priorMean) * $strength;
        } else {
            $priorMean = null;
            $strength = 1.0;
            $a = 0.5;
            $b = 0.5;
        }
        $a += $sales;
        $b += $clicks - $sales;

        return [
            'observed' => $clicks > 0 ? $sales / $clicks : null,
            'prior_mean' => $priorMean,
            'prior_clicks' => $strength,
            'mean' => $a / ($a + $b),
            'lower' => self::betaQuantile($a, $b, self::RATE_QUANTILE),
            'quantile' => self::RATE_QUANTILE,
            'sales' => $sales,
            'clicks' => $clicks,
        ];
    }

    /**
     * Monthly churn from $cancels over $months subscriber-months at risk,
     * with a prior worth CHURN_PRIOR_MONTHS at $priorChurn (a monthly churn,
     * 0 to 1): the hazard's posterior mean and CHURN_QUANTILE, each as the
     * share of subscribers who cancel in a month (1 - e^-hazard).
     *
     * @return array{observed: ?float, prior: float, prior_months: float, mean: float, upper: float,
     *     quantile: float, cancels: int, months: float}
     */
    public static function churn(int $cancels, float $months, float $priorChurn): array
    {
        if ($cancels < 0 || !($months >= 0) || !($priorChurn > 0 && $priorChurn < 1)) {
            throw new \InvalidArgumentException("No churn of $cancels in $months months at $priorChurn");
        }
        $priorHazard = -log(1 - $priorChurn);
        $shape = $priorHazard * self::CHURN_PRIOR_MONTHS + $cancels;
        $rate = self::CHURN_PRIOR_MONTHS + $months;
        $toChurn = static fn (float $hazard): float => 1 - exp(-$hazard);

        return [
            'observed' => $months > 0 ? $toChurn($cancels / $months) : null,
            'prior' => $priorChurn,
            'prior_months' => self::CHURN_PRIOR_MONTHS,
            'mean' => $toChurn($shape / $rate),
            'upper' => $toChurn(self::gammaQuantile($shape, $rate, self::CHURN_QUANTILE)),
            'quantile' => self::CHURN_QUANTILE,
            'cancels' => $cancels,
            'months' => $months,
        ];
    }

    /** The $q quantile of Beta($a, $b). */
    public static function betaQuantile(float $a, float $b, float $q): float
    {
        if (!($a > 0 && $b > 0 && $q > 0 && $q < 1)) {
            throw new \InvalidArgumentException("No quantile $q of Beta($a, $b)");
        }
        $lo = 0.0;
        $hi = 1.0;
        for ($i = 0; $i < 100 && $hi - $lo > 1e-13; $i++) {
            $mid = ($lo + $hi) / 2;
            if (self::betaCdf($a, $b, $mid) < $q) {
                $lo = $mid;
            } else {
                $hi = $mid;
            }
        }

        return ($lo + $hi) / 2;
    }

    /** The $q quantile of Gamma(shape $shape, rate $rate). */
    public static function gammaQuantile(float $shape, float $rate, float $q): float
    {
        if (!($shape > 0 && $rate > 0 && $q > 0 && $q < 1)) {
            throw new \InvalidArgumentException("No quantile $q of Gamma($shape, $rate)");
        }
        $hi = max(1.0, $shape) * 2;
        while (self::gammaCdf($shape, $hi) < $q) {
            $hi *= 2;
        }
        $lo = 0.0;
        for ($i = 0; $i < 200 && $hi - $lo > 1e-13 * max(1.0, $hi); $i++) {
            $mid = ($lo + $hi) / 2;
            if (self::gammaCdf($shape, $mid) < $q) {
                $lo = $mid;
            } else {
                $hi = $mid;
            }
        }

        return ($lo + $hi) / 2 / $rate;
    }

    /** I_x(a, b), the regularized incomplete beta function. */
    public static function betaCdf(float $a, float $b, float $x): float
    {
        if ($x <= 0) {
            return 0.0;
        }
        if ($x >= 1) {
            return 1.0;
        }
        $front = exp(self::lnGamma($a + $b) - self::lnGamma($a) - self::lnGamma($b)
            + $a * log($x) + $b * log(1 - $x));
        if ($x < ($a + 1) / ($a + $b + 2)) {
            return $front * self::betaFraction($a, $b, $x) / $a;
        }

        return 1 - $front * self::betaFraction($b, $a, 1 - $x) / $b;
    }

    /** P(a, x), the regularized lower incomplete gamma function. */
    public static function gammaCdf(float $a, float $x): float
    {
        if ($x <= 0) {
            return 0.0;
        }
        $front = -$x + $a * log($x) - self::lnGamma($a);
        if ($x < $a + 1) {
            $term = 1 / $a;
            $sum = $term;
            for ($n = 1; $n < 10000; $n++) {
                $term *= $x / ($a + $n);
                $sum += $term;
                if (abs($term) < abs($sum) * 1e-15) {
                    break;
                }
            }

            return $sum * exp($front);
        }
        // Lentz's continued fraction for Q(a, x).
        $tiny = 1e-300;
        $b = $x + 1 - $a;
        $c = 1 / $tiny;
        $d = 1 / $b;
        $h = $d;
        for ($i = 1; $i < 10000; $i++) {
            $an = -$i * ($i - $a);
            $b += 2;
            $d = $an * $d + $b;
            $d = abs($d) < $tiny ? $tiny : $d;
            $c = $b + $an / $c;
            $c = abs($c) < $tiny ? $tiny : $c;
            $d = 1 / $d;
            $delta = $d * $c;
            $h *= $delta;
            if (abs($delta - 1) < 1e-15) {
                break;
            }
        }

        return 1 - exp($front) * $h;
    }

    /** ln Γ(x) for x > 0 (Lanczos, g = 7). */
    public static function lnGamma(float $x): float
    {
        static $c = [
            0.99999999999980993, 676.5203681218851, -1259.1392167224028, 771.32342877765313,
            -176.61502916214059, 12.507343278686905, -0.13857109526572012, 9.9843695780195716e-6,
            1.5056327351493116e-7,
        ];
        if ($x < 0.5) {
            return log(M_PI / abs(sin(M_PI * $x))) - self::lnGamma(1 - $x);
        }
        $x -= 1;
        $sum = $c[0];
        for ($i = 1; $i < 9; $i++) {
            $sum += $c[$i] / ($x + $i);
        }
        $t = $x + 7.5;

        return 0.5 * log(2 * M_PI) + ($x + 0.5) * log($t) - $t + log($sum);
    }

    private static function betaFraction(float $a, float $b, float $x): float
    {
        $tiny = 1e-300;
        $qab = $a + $b;
        $qap = $a + 1;
        $qam = $a - 1;
        $c = 1.0;
        $d = 1 - $qab * $x / $qap;
        $d = abs($d) < $tiny ? $tiny : $d;
        $d = 1 / $d;
        $h = $d;
        for ($m = 1; $m < 10000; $m++) {
            $m2 = 2 * $m;
            $aa = $m * ($b - $m) * $x / (($qam + $m2) * ($a + $m2));
            $d = 1 + $aa * $d;
            $d = abs($d) < $tiny ? $tiny : $d;
            $c = 1 + $aa / $c;
            $c = abs($c) < $tiny ? $tiny : $c;
            $d = 1 / $d;
            $h *= $d * $c;
            $aa = -($a + $m) * ($qab + $m) * $x / (($a + $m2) * ($qap + $m2));
            $d = 1 + $aa * $d;
            $d = abs($d) < $tiny ? $tiny : $d;
            $c = 1 + $aa / $c;
            $c = abs($c) < $tiny ? $tiny : $c;
            $d = 1 / $d;
            $delta = $d * $c;
            $h *= $delta;
            if (abs($delta - 1) < 1e-15) {
                break;
            }
        }

        return $h;
    }
}
