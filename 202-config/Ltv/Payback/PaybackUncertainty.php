<?php

declare(strict_types=1);

namespace Prosper202\Ltv\Payback;

/**
 * How sure a payback figure is. Two counts carry nearly all of it: the
 * cancellations a churn rate is measured on, and the new customers an
 * acquisition cost is spread over. Each is read as a Poisson count, whose
 * rate has a Gamma distribution given the count, and the likely range is
 * that rate's 10th to 90th percentile (an 80% range). The ranges of churn
 * and cost are combined as independent errors on the log scale, so a figure
 * resting on both is not given the width of the two extremes taken together.
 */
final class PaybackUncertainty
{
    /** The ends of an 80% range: the 10th and 90th percentiles. */
    public const float LOW = 0.1;
    public const float HIGH = 0.9;

    /** The fewest events a range is worked out on: half of one, as a Jeffreys prior gives a count of none. */
    public const float MIN_EVENTS = 0.5;

    /**
     * The $p-th quantile of Gamma(shape $alpha, rate $beta): the x at which
     * the regularized lower incomplete gamma function P($alpha, x $beta)
     * reaches $p, found by Newton steps kept inside a bracket, to about 1e-10
     * of the answer. Exact rather than approximated: the cube-root normal
     * approximation puts the 10th percentile of half an event at a third of
     * its true value, which is the range of every account with no
     * cancellation yet.
     */
    public static function gammaQuantile(float $alpha, float $beta, float $p): float
    {
        if (!($alpha > 0) || !($beta > 0) || !($p > 0) || !($p < 1)) {
            throw new \InvalidArgumentException('A Gamma quantile needs a shape and a rate above 0 and 0 < p < 1');
        }
        $logNorm = self::logGamma($alpha);
        $low = 0.0;
        $high = max(1.0, $alpha);
        while (self::lowerRegularized($alpha, $high, $logNorm) < $p) {
            $low = $high;
            $high *= 2;
        }
        $x = ($low + $high) / 2;
        for ($i = 0; $i < 200; $i++) {
            $diff = self::lowerRegularized($alpha, $x, $logNorm) - $p;
            if ($diff < 0) {
                $low = $x;
            } else {
                $high = $x;
            }
            $density = exp(($alpha - 1) * log($x) - $x - $logNorm);
            $next = $density > 0 ? $x - $diff / $density : ($low + $high) / 2;
            if (!($next > $low && $next < $high)) {
                $next = ($low + $high) / 2;
            }
            if (abs($next - $x) <= 1e-12 * max(1.0, $x)) {
                $x = $next;
                break;
            }
            $x = $next;
        }

        return $x / $beta;
    }

    /**
     * The low and high ends of an 80% range for a rate measured on $events,
     * as multiples of the rate itself: [0.6, 1.5] reads as "between 60% and
     * 150% of the figure". Fewer than MIN_EVENTS are read as MIN_EVENTS, so a
     * count of none still has a range.
     *
     * @return array{0: float, 1: float}
     */
    public static function rateFactors(float $events): array
    {
        $alpha = max(self::MIN_EVENTS, $events);

        return [
            self::gammaQuantile($alpha, $alpha, self::LOW),
            self::gammaQuantile($alpha, $alpha, self::HIGH),
        ];
    }

    /**
     * The 80% range of a rate measured as $events over $exposure, as
     * multiples of $point, the figure the report shows: the 10th and 90th
     * percentiles of Gamma($events, $exposure), $events at least MIN_EVENTS.
     * Unlike rateFactors(), the ends do not assume $point is $events over
     * $exposure: a point that adds a sixth of an event, or borrows another
     * rate, keeps the range its counts give. Each end is kept on its own
     * side of the point.
     *
     * @return array{0: float, 1: float}
     */
    public static function rangeAround(float $point, float $events, float $exposure): array
    {
        if (!($point > 0) || !($exposure > 0)) {
            throw new \InvalidArgumentException('A rate range needs a rate and an exposure above 0');
        }
        $alpha = max(self::MIN_EVENTS, $events);

        return [
            min(1.0, self::gammaQuantile($alpha, $exposure, self::LOW) / $point),
            max(1.0, self::gammaQuantile($alpha, $exposure, self::HIGH) / $point),
        ];
    }

    /**
     * A figure's low and high end from what moving each of two independent
     * inputs to its own end does to it: $towardLow and $towardHigh are the
     * figure with one input moved, each a pair of [first input, second
     * input]. The two log moves on each side are added in quadrature. A null
     * (the figure never comes, as a payback that is not reached) makes that
     * end null; a $base of null is never at the high end and, at the low
     * end, the nearer move that comes at all.
     *
     * @param array{0: ?float, 1: ?float} $towardLow
     * @param array{0: ?float, 1: ?float} $towardHigh
     * @return array{0: ?float, 1: ?float}
     */
    public static function combined(?float $base, array $towardLow, array $towardHigh): array
    {
        $side = static function (array $moved, bool $low) use ($base): ?float {
            $known = array_values(array_filter($moved, static fn (?float $v): bool => $v !== null));
            if ($base === null) {
                // The figure never comes: its high end is never too, its low
                // end whichever move brings it at all.
                return $low && $known !== [] ? min($known) : null;
            }
            if (count($known) < count($moved)) {
                return null;
            }
            if (!($base > 0)) {
                return $low ? min($known) : max($known);
            }
            $sum = 0.0;
            foreach ($moved as $value) {
                if (!($value > 0)) {
                    return $low ? 0.0 : null;
                }
                $sum += log($value / $base) ** 2;
            }

            return $base * exp(($low ? -1 : 1) * sqrt($sum));
        };

        return [$side($towardLow, true), $side($towardHigh, false)];
    }

    /** P(a, x): the series below a + 1, the continued fraction above (Numerical Recipes 6.2). */
    private static function lowerRegularized(float $a, float $x, float $logNorm): float
    {
        if (!($x > 0)) {
            return 0.0;
        }
        $front = $a * log($x) - $x - $logNorm;
        if ($x < $a + 1) {
            $term = 1 / $a;
            $sum = $term;
            for ($n = 1; $n < 1000; $n++) {
                $term *= $x / ($a + $n);
                $sum += $term;
                if (abs($term) < abs($sum) * 1e-15) {
                    break;
                }
            }

            return min(1.0, $sum * exp($front));
        }
        $tiny = 1e-300;
        $b = $x + 1 - $a;
        $c = 1 / $tiny;
        $d = 1 / $b;
        $h = $d;
        for ($i = 1; $i < 1000; $i++) {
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

        return max(0.0, 1 - exp($front) * $h);
    }

    /** ln Γ(x) for x > 0 by Lanczos (g = 7, n = 9), to about 1e-15. */
    private static function logGamma(float $x): float
    {
        if ($x < 0.5) {
            return log(M_PI / sin(M_PI * $x)) - self::logGamma(1 - $x);
        }
        $c = [0.99999999999980993, 676.5203681218851, -1259.1392167224028, 771.32342877765313,
            -176.61502916214059, 12.507343278686905, -0.13857109526572012, 9.9843695780195716e-6,
            1.5056327351493116e-7];
        $x -= 1;
        $sum = $c[0];
        for ($i = 1; $i < 9; $i++) {
            $sum += $c[$i] / ($x + $i);
        }
        $t = $x + 7.5;

        return 0.5 * log(2 * M_PI) + ($x + 0.5) * log($t) - $t + log($sum);
    }
}
