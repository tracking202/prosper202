<?php

declare(strict_types=1);

namespace Prosper202\Ltv\Payback\Learning;

/**
 * What a new subscriber's first week says about how long they will stay,
 * learned from the account's own history: a ridge Poisson regression of
 * each monthly subscription's cancellation on what the account's churn
 * curve expected of it (PoissonRidge), on four signals known within seven
 * days of the first payment:
 *
 *  - it began with a trial,
 *  - the customer had a refund or chargeback that week,
 *  - their other payments that week (0 to 3, more counted as 3),
 *  - the first payment against the account's median, as a log, within ±2.
 *
 * The plan's billing interval is the fifth signal and is not in the
 * regression: yearly and monthly plans have curves of their own. The
 * source is not either: a source's own difference is what credibility
 * weighs (SourceCredibility), on what this model leaves unexplained.
 *
 * How hard the signals are shrunk is chosen by five-fold cross-validation
 * on held-out Poisson deviance, a customer's subscriptions kept in one
 * fold; the grid's last λ is so large that the signals are all but off, so
 * an account whose history does not reward them gets a model that ignores
 * them.
 */
final class EarlySignals
{
    /** @var list<float> */
    public const array LAMBDAS = [0.3, 3.0, 30.0, 300.0, 1e6];

    public const int FOLDS = 5;

    /** Fewer cancellations than this and no model is fitted. */
    public const int MIN_EVENTS = 30;

    /** Points a group's spread of multipliers is kept as. */
    public const int MIXTURE_POINTS = 8;

    public const array FEATURES = ['trial', 'refund_first_week', 'payments_first_week', 'first_payment_vs_median'];

    /** @return list<float> */
    public static function features(History $h, int $i, float $median): array
    {
        $ratio = $median > 0 && $h->subFirst[$i] > 0 ? log($h->subFirst[$i] / $median) : 0.0;

        return [
            $h->subTrial[$i] ? 1.0 : 0.0,
            $h->subRefund7[$i] ? 1.0 : 0.0,
            (float) min(3, $h->subOrders7[$i]),
            round(max(-2.0, min(2.0, $ratio)) * 4) / 4,
        ];
    }

    /** The median first payment of monthly subscriptions. */
    public static function median(History $h): float
    {
        $firsts = [];
        foreach ($h->subFirst as $i => $first) {
            if (!$h->subAnnual[$i] && $first > 0) {
                $firsts[] = $first;
            }
        }
        if ($firsts === []) {
            return 0.0;
        }
        sort($firsts);
        $n = count($firsts);

        return $n % 2 === 1 ? $firsts[intdiv($n, 2)] : ($firsts[$n / 2 - 1] + $firsts[$n / 2]) / 2;
    }

    /**
     * The expected cancellations of monthly subscription $i over what was
     * observed of it, under $hazards.
     *
     * @param list<float> $cumulative cumulative hazard: [0, h0, h0 + h1, ...]
     */
    public static function expected(History $h, int $i, array $cumulative): float
    {
        $o = Subscriptions::observe($h, $i);
        $last = $o['churned'] ? $o['payments'] : $o['payments'] - 1;
        $top = count($cumulative) - 1;
        $at = static function (int $n) use ($cumulative, $top): float {
            if ($n <= $top) {
                return $cumulative[$n];
            }

            return $cumulative[$top] + ($n - $top) * ($cumulative[$top] - $cumulative[$top - 1]);
        };

        return $at($last) - $at($o['entered']);
    }

    /** @param list<float> $hazards @return list<float> */
    public static function cumulative(array $hazards): array
    {
        $cum = [0.0];
        foreach ($hazards as $t => $h) {
            $cum[] = $cum[$t] + $h;
        }

        return $cum;
    }

    /**
     * @param list<float> $hazards the account's curve, a hazard per renewal
     * @return array{model: ?array<string, mixed>, median_first: float, lambda: ?float,
     *     cv_deviance: array<string, float>, null_deviance: ?float, events: float, subscriptions: int,
     *     reason: string}
     */
    public static function fit(History $h, array $hazards): array
    {
        $median = self::median($h);
        $cum = self::cumulative($hazards);
        $folds = array_fill(0, self::FOLDS, []);
        $events = 0.0;
        $n = 0;
        foreach ($h->subStart as $i => $_) {
            if ($h->subAnnual[$i]) {
                continue;
            }
            $x = self::features($h, $i, $median);
            $expected = self::expected($h, $i, $cum);
            if (!($expected > 0)) {
                continue;
            }
            $actual = Subscriptions::churned($h, $i) ? 1.0 : 0.0;
            $fold = $h->subCustomer[$i] % self::FOLDS;
            $key = implode(',', $x);
            if (isset($folds[$fold][$key])) {
                $folds[$fold][$key]['actual'] += $actual;
                $folds[$fold][$key]['expected'] += $expected;
                $folds[$fold][$key]['weight'] += 1.0;
            } else {
                $folds[$fold][$key] = ['x' => $x, 'actual' => $actual, 'expected' => $expected, 'weight' => 1.0];
            }
            $events += $actual;
            $n++;
        }
        $base = ['model' => null, 'median_first' => $median, 'lambda' => null, 'cv_deviance' => [],
            'null_deviance' => null, 'events' => $events, 'subscriptions' => $n];
        if ($events < self::MIN_EVENTS) {
            return $base + ['reason' => 'Fewer than ' . self::MIN_EVENTS . ' cancellations to learn from.'];
        }
        $folds = array_map('array_values', $folds);
        $cv = PoissonRidge::crossValidate($folds, self::LAMBDAS);
        $all = array_merge(...$folds);
        $model = PoissonRidge::fit($all, $cv['lambda']);

        return [
            'model' => $model->toArray(),
            'median_first' => $median,
            'lambda' => $cv['lambda'],
            'cv_deviance' => $cv['deviance'],
            'null_deviance' => $cv['deviance'][(string) self::LAMBDAS[count(self::LAMBDAS) - 1]] ?? null,
            'events' => $events,
            'subscriptions' => $n,
            'reason' => $cv['lambda'] >= self::LAMBDAS[count(self::LAMBDAS) - 1]
                ? 'The first-week signals did not predict cancellations out of sample, so they are left out.'
                : 'Chosen by held-out deviance over ' . self::FOLDS . ' folds.',
        ];
    }

    /**
     * No model: what fit() answers with the signals turned off.
     *
     * @return array<string, mixed>
     */
    public static function off(History $h): array
    {
        return ['model' => null, 'median_first' => self::median($h), 'lambda' => null, 'cv_deviance' => [],
            'null_deviance' => null, 'events' => 0.0, 'subscriptions' => 0, 'reason' => 'First-week signals are off.'];
    }

    /**
     * A group's spread of first-week multipliers, as MIXTURE_POINTS
     * mid-quantiles of the multipliers of the subscriptions $members names.
     *
     * @param list<int> $members
     * @return list<float>
     */
    public static function mixture(History $h, ?PoissonRidge $model, float $median, array $members): array
    {
        if ($model === null || $members === []) {
            return [1.0];
        }
        $m = [];
        foreach ($members as $i) {
            $m[] = $model->multiplier(self::features($h, $i, $median));
        }
        sort($m);
        $n = count($m);
        $points = [];
        $k = min(self::MIXTURE_POINTS, $n);
        for ($j = 0; $j < $k; $j++) {
            $points[] = round($m[(int) floor(($j + 0.5) * $n / $k)], 6);
        }

        return $points;
    }

    /**
     * Survival after 0 .. $n renewals of a group whose subscribers each
     * leave at $relative x $mixture[j] x the account's hazard, averaged.
     *
     * @param list<float> $hazards
     * @param list<float> $mixture
     * @return list<float>
     */
    public static function mixedSurvival(array $hazards, array $mixture, int $n, float $relative = 1.0): array
    {
        $sum = array_fill(0, $n + 1, 0.0);
        foreach ($mixture as $m) {
            foreach (Subscriptions::survival($hazards, $n, $relative * $m) as $t => $s) {
                $sum[$t] += $s;
            }
        }
        $k = count($mixture);

        return array_map(static fn (float $s): float => $s / $k, $sum);
    }
}
