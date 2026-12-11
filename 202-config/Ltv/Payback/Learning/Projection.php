<?php

declare(strict_types=1);

namespace Prosper202\Ltv\Payback\Learning;

/**
 * A new paying customer's expected revenue month by month, from a learned
 * model (PaybackLearner) and what is known of the group they come from (a
 * source, or the whole account: group()).
 *
 * A subscriber on a monthly plan pays at tenure month t while they last,
 * S(t) x v(t): S is the account's churn curve (sBG or constant, whichever
 * its backtests chose), moved for the group by the first-week signals of
 * its recent subscribers (the mixture of their multipliers against the
 * account's), by its own credibility-weighted A/E and by the season it
 * acquires in; v is the account's revenue curve (first month, step to the
 * second, growth after) times the group's credibility-weighted starting
 * revenue. A yearly subscriber pays at 0, 12, 24, ... and renews with the
 * yearly retention. A buyer without a subscription pays their first
 * purchase and then the expected repeat purchases of the BG/NBD model (or
 * a constant rate) times the Gamma-Gamma value, less the share refunded.
 * The three are mixed by the group's shares, and the whole is multiplied by
 * the backtests' bias correction.
 *
 * draws() repeats it with every uncertain input drawn from its own
 * uncertainty: the curves' parameters from their fits, the group's
 * relativities from their credibility (variance (1 - Z) a), the first
 * month's revenue from its sampling error and the bias correction from its
 * own; then each draw's distance from the point projection is stretched
 * by the backtests' conformal factor.
 */
final class Projection
{
    /** Months a projection runs, which payback months are looked for within. */
    public const int MONTHS = 240;

    /** A source's relativity is never taken to vary less than this (as a variance on the ratio) for a group not seen. */
    public const float RELATIVITY_FLOOR = 0.01;

    /**
     * @param array<string, mixed> $model
     * @param array{value: float, variance: float} $relative the source's trial conversion against the account's
     * @return array{value: float, variance: float}
     */
    private static function trialConversion(array $model, array $relative): array
    {
        $account = (float) $model['trial_conversion'];

        return ['value' => min(1.0, $account * $relative['value']), 'variance' => $account * $account * $relative['variance']];
    }

    /**
     * What is known of a group: the account's (null $dim) or one source's.
     *
     * @param array<string, mixed> $model
     * @return array<string, mixed>
     */
    public static function group(array $model, ?string $dim, ?int $id): array
    {
        $subs = $model['subscriptions'] ?? null;
        $sources = $dim === null ? null : ($model['sources'][$dim] ?? null);
        $rel = static function (?array $est) use ($dim, $id): array {
            if ($dim === null || $est === null || $est['groups'] === [] && $est['k'] === null) {
                return ['value' => 1.0, 'variance' => 0.0, 'z' => 1.0, 'weight' => 0.0];
            }

            return SourceCredibility::relative($est, $id ?? 0, self::RELATIVITY_FLOOR);
        };
        $share = static function (?array $est, float $account) use ($dim, $id): float {
            if ($dim === null || $est === null || !isset($est['groups'][$id ?? 0])) {
                return $account;
            }

            return (float) $est['groups'][$id ?? 0]['value'];
        };
        $seasonWeights = $dim === null ? ($subs['season_weights'] ?? [])
            : ($sources['season_weights'][$id ?? 0] ?? ($subs['season_weights'] ?? []));
        $season = self::season($model, $seasonWeights);
        $mixture = $subs['mixture_account'] ?? [1.0];
        $window = $subs['mixture_window'] ?? $mixture;
        $churn = $rel($sources['churn'] ?? null);
        $own = ($sources['churn'] ?? null) !== null ? $churn['z'] : $rel($sources['repeats'] ?? null)['z'];

        return [
            'buyer_share' => $share($sources['buyer_share'] ?? null, (float) ($model['shares']['buyer'] ?? 0.0)),
            'annual_share' => $share($sources['annual_share'] ?? null, (float) ($model['shares']['annual'] ?? 0.0)),
            'churn' => $churn,
            'revenue' => $rel($sources['revenue'] ?? null),
            'repeats' => $rel($sources['repeats'] ?? null),
            'buyer_first' => $rel($sources['buyer_first'] ?? null),
            // The share of its trials that pay: the account's, by the source's own
            // ended trials as far as they carry, with the spread between sources.
            'trial_conversion' => self::trialConversion($model, $rel($sources['trial_conversion'] ?? null)),
            // Its trials running now, by days into them.
            'pending_trials' => $dim === null ? $model['pending_trials'] : ($sources['pending_trials'][$id ?? 0] ?? []),
            'mixture' => $dim === null ? $window : ($sources['mixture'][$id ?? 0] ?? $window),
            'mixture_account' => $mixture,
            // Whose first weeks the mixture read: a source's own recent
            // subscribers, or (0) the account's in their place.
            'mixture_subscribers' => $dim === null ? null : (int) ($sources['mixture_subscribers'][$id ?? 0] ?? 0),
            'season' => $season,
            // A source launched into the account, by how much of it its own
            // history does not yet carry (YoungSources).
            'young' => $dim === null || $id === null ? null : YoungSources::correction($model, $dim, $id, $own),
        ];
    }

    /**
     * The season index (SourceCredibility::seasons()) averaged over the
     * calendar months $weights counts new subscribers in; 1 where there is
     * no index.
     *
     * @param array<string, mixed> $model
     * @param array<int, int|float> $weights calendar month => subscribers
     * @return array{value: float, variance: float, mean?: float}
     */
    public static function season(array $model, array $weights): array
    {
        $subs = $model['subscriptions'] ?? null;
        $total = array_sum($weights);
        if ($subs === null || ($subs['seasons']['k'] ?? null) === null || !($total > 0)) {
            return ['value' => 1.0, 'variance' => 0.0];
        }
        $value = 0.0;
        $variance = 0.0;
        foreach ($weights as $month => $w) {
            $r = SourceCredibility::relative($subs['seasons'], $month, 0.0);
            $value += $w / $total * $r['value'];
            $variance += ($w / $total) ** 2 * $r['variance'];
        }

        return ['value' => $value, 'variance' => $variance, 'mean' => (float) $subs['seasons']['mean']];
    }

    /**
     * The point projection: expected revenue in each month 0 .. $months - 1.
     *
     * @param array<string, mixed> $model
     * @param array<string, mixed> $group
     * @return list<float>
     */
    public static function revenue(array $model, array $group, int $months = self::MONTHS, bool $accrual = false): array
    {
        return self::project($model, $group, $months, null, $accrual);
    }

    /**
     * $n draws of the projection, each a list of monthly revenue, stretched
     * about the point by the model's conformal factor.
     *
     * @param array<string, mixed> $model
     * @param array<string, mixed> $group
     * @return list<list<float>>
     */
    public static function draws(array $model, array $group, int $months, int $n, Rng $rng, bool $accrual = false): array
    {
        $point = self::project($model, $group, $months, null, $accrual);
        $q = (float) ($model['calibration']['factor'] ?? 1.0);
        $pointTotal = array_sum($point);
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $draw = self::project($model, $group, $months, $rng, $accrual);
            if ($q !== 1.0 && $pointTotal > 0) {
                $total = array_sum($draw);
                if ($total > 0) {
                    $scale = ($pointTotal / $total) * ($total / $pointTotal) ** $q;
                    $draw = array_map(static fn (float $v): float => $v * $scale, $draw);
                }
            }
            $out[] = $draw;
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $model
     * @param array<string, mixed> $group
     * @return list<float>
     */
    private static function project(array $model, array $group, int $months, ?Rng $rng, bool $accrual = false): array
    {
        $logNormal = static function (array $r) use ($rng): float {
            $v = (float) $r['value'];
            if ($rng === null || !($r['variance'] > 0) || !($v > 0)) {
                return $v;
            }
            $s2 = log(1 + $r['variance'] / ($v * $v));

            return $v * exp(sqrt($s2) * $rng->normal() - $s2 / 2);
        };
        $revenue = array_fill(0, $months, 0.0);
        $subs = $model['subscriptions'] ?? null;
        $buyers = $model['buyers'] ?? null;
        $buyerShare = $buyers === null ? 0.0 : ($subs === null ? 1.0 : (float) $group['buyer_share']);
        $subShare = 1 - $buyerShare;

        if ($subs !== null && $subShare > 0) {
            $annualShare = $subs['annual'] === null ? 0.0 : (float) $group['annual_share'];
            $churnRel = $logNormal($group['churn']) * $logNormal($group['season']);
            $revRel = $logNormal($group['revenue']);
            $hazards = self::hazards($subs['curve'], $months, $rng);
            if ($annualShare < 1) {
                $curve = $subs['revenue_monthly'];
                if ($rng !== null && $curve['first_count'] > 1 && $curve['first'] > 0) {
                    $se = $curve['first_sd'] / sqrt($curve['first_count']);
                    $curve['first'] = max(0.0, $curve['first'] + $se * $rng->normal());
                }
                $own = EarlySignals::mixedSurvival($hazards, $group['mixture'], $months);
                $acct = EarlySignals::mixedSurvival($hazards, $group['mixture_account'], $months);
                $base = Subscriptions::survival($hazards, $months);
                $s = 1.0;
                for ($t = 0; $t < $months; $t++) {
                    $revenue[$t] += $subShare * (1 - $annualShare) * $s * Subscriptions::revenueAt($curve, $t) * $revRel;
                    // The group's hazard: the account's curve moved by its
                    // first-week mixture, then by its own A/E and season.
                    $sNext = $base[$t + 1] * ($acct[$t + 1] > 0 ? $own[$t + 1] / $acct[$t + 1] : 0.0);
                    $sNow = $base[$t] * ($acct[$t] > 0 ? $own[$t] / $acct[$t] : 0.0);
                    $h = $sNow > 0 ? 1 - $sNext / $sNow : 1.0;
                    $s *= 1 - min(0.999, max(0.0, $churnRel * $h));
                }
            }
            if ($annualShare > 0) {
                $annual = $subs['annual'];
                $retention = (float) $annual['retention'];
                if ($rng !== null) {
                    $retention = $rng->beta(
                        max(0.5, $annual['renewals'] + $annual['prior_weight'] * $retention),
                        max(0.5, ($annual['opportunities'] - $annual['renewals']) + $annual['prior_weight'] * (1 - $retention))
                    );
                }
                $yearly = 1 - min(0.999, $churnRel * (1 - $retention));
                $curve = $subs['revenue_annual'];
                for ($t = 0; $t < $months; $t += 12) {
                    $paid = $subShare * $annualShare * $yearly ** intdiv($t, 12)
                        * Subscriptions::revenueAt($curve, $t, true) * $revRel;
                    if (!$accrual) {
                        $revenue[$t] += $paid;
                        continue;
                    }
                    // Earned a twelfth a month over the year it pays for.
                    for ($m = $t; $m < min($months, $t + 12); $m++) {
                        $revenue[$m] += $paid / 12;
                    }
                }
            }
        }

        if ($buyers !== null && $buyerShare > 0) {
            $repeatRel = $logNormal($group['repeats']);
            $firstRel = $logNormal($group['buyer_first']);
            $value = (float) $buyers['repeat_value'];
            $byMonth = $buyers['expected_by_month'];
            if ($rng !== null && $buyers['chosen'] === 'bgnbd') {
                $byMonth = Buyers::scaled($byMonth, $buyers['repeat_spread'], $rng->normal());
            } elseif ($rng !== null) {
                $rate = (float) $buyers['constant_rate'];
                $events = max(0.5, (float) $buyers['repeats']);
                $byMonth = Buyers::expectedByMonth(null, $rate * $rng->gamma($events) / $events, count($byMonth) - 1);
            }
            if ($rng !== null && isset($buyers['gamma_gamma'])) {
                $gg = GammaGamma::fromArray($buyers['gamma_gamma'])->draw([$rng->normal(), $rng->normal(), $rng->normal()]);
                $value = $gg->expectedValue() * (float) $buyers['repeat_mean'];
            }
            $kept = 1 - (float) $buyers['refund_rate'];
            $revenue[0] += $buyerShare * $kept * (float) $buyers['first_mean'] * $firstRel;
            for ($t = 0; $t < $months; $t++) {
                $repeats = Buyers::at($byMonth, $t + 1) - Buyers::at($byMonth, $t);
                $revenue[$t] += $buyerShare * $kept * $repeats * $repeatRel * $value;
            }
        }

        $young = $group['young'] ?? null;
        if ($young !== null) {
            $factor = $logNormal($young);
            $revenue = array_map(static fn (float $v): float => $v * $factor, $revenue);
        }
        $bias = $model['bias'] ?? null;
        if ($bias !== null) {
            $factor = $logNormal(['value' => $bias['factor'], 'variance' => $bias['variance']]);
            $revenue = array_map(static fn (float $v): float => $v * $factor, $revenue);
        }

        return $revenue;
    }

    /**
     * The account's hazard per renewal 0 .. $months - 1 under its chosen
     * curve, or a draw from it.
     *
     * @param array<string, mixed> $curve
     * @return list<float>
     */
    public static function hazards(array $curve, int $months, ?Rng $rng): array
    {
        if ($curve['chosen'] === 'sbg') {
            $m = ShiftedBetaGeometric::fromArray($curve['sbg']);
            if ($rng !== null) {
                $m = $m->draw([$rng->normal(), $rng->normal()]);
            }

            return $m->hazards($months);
        }
        $rate = (float) $curve['constant']['rate'];
        if ($rng !== null) {
            $events = (float) $curve['constant']['events'] + 0.5;
            $rate = min(0.99, $rate * $rng->gamma($events) / $events);
        }

        return array_fill(0, $months, $rate);
    }
}
