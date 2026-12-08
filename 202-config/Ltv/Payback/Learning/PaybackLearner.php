<?php

declare(strict_types=1);

namespace Prosper202\Ltv\Payback\Learning;

use Prosper202\Ltv\Payback\Learning\Prior\PriorChain;

/**
 * Fits an account's lifetime model from its own History, the model
 * Projection reads: the churn curve its backtests chose (Backtest), the
 * first-week signals (EarlySignals), the revenue curves, the yearly plans'
 * renewal, the repeat buyers' BG/NBD and Gamma-Gamma models, every source's
 * credibility-weighted difference (SourceCredibility) in each dimension,
 * and the backtests' bias correction and range calibration.
 *
 * The answer is plain arrays and numbers, so PaybackLearningStore keeps it
 * as JSON and a report reads it without fitting anything.
 */
final class PaybackLearner
{
    /** Bumped when the model's shape or meaning changes: a stored fit of another version is refitted. */
    public const int MODEL_VERSION = 3;

    /** A new subscriber's first week is read from those who began within this many days. */
    public const int WINDOW_DAYS = 90;

    /** Days into a trial its chance of paying is read for; a trial running longer is read at this day. */
    public const int TRIAL_TIMING_DAYS = 60;

    /** Shares of plan and kind are read from new customers of this many months. */
    public const int SHARE_MONTHS = 12;

    /** A yearly plan's renewal is pulled toward the monthly plans' twelve-month survival by this many renewals. */
    public const float ANNUAL_PRIOR_RENEWALS = 10.0;

    /** Repeat buyers needed before a BG/NBD model is fitted; fewer use a constant rate. */
    public const int MIN_BUYERS = 30;

    /** Repeat purchases needed before a BG/NBD model is fitted. */
    public const int MIN_REPEATS = 10;

    /** Repeat buyers with repeat purchases needed before a Gamma-Gamma model is fitted. */
    public const int MIN_SPENDERS = 20;

    /** Months a buyer's expected repeat purchases are tabulated over. */
    public const int BUYER_MONTHS = 240;

    /** The constant and sBG candidates' months of hazard. */
    public const int CURVE_MONTHS = 240;

    /**
     * The model as of the history's now, its curve chosen by backtest.
     * $options['early'] false leaves the first-week signals out (to measure
     * what they add); $options['deadline'] stops the fit (FitTimedOut) once
     * passed, checked between its steps.
     *
     * $options['benchmark'] is the shared benchmark to fit the churn curve
     * with as a prior (PaybackBenchmarkPrior), absent for none.
     *
     * @param array{early?: bool, deadline?: FitDeadline, benchmark?: array<string, mixed>} $options
     * @return array<string, mixed>
     */
    public static function fit(History $h, PriorChain $priors, int $fittedAt, array $options = []): array
    {
        $deadline = $options['deadline'] ?? null;
        $backtest = Backtest::run($h, $priors, $options);
        $deadline?->check();
        $given = $options['benchmark'] ?? null;
        $scored = count($backtest['points']);
        if ($scored >= Backtest::MIN_POINTS) {
            // Enough backtests to choose a curve on: the account's own history decides, the benchmark is left out.
            unset($options['benchmark']);
        }
        $model = self::core($h, $priors, $backtest['chosen'], true, $options);
        $deadline?->check();
        $model['young_sources'] = YoungSources::fit($h, $model, $deadline);
        $deadline?->check();
        if ($model['subscriptions'] !== null) {
            $model['subscriptions']['curve']['reason'] = $backtest['reason'];
            $model['subscriptions']['curve']['scores'] = $backtest['scores'];
        }
        if ($model['buyers'] !== null) {
            $holdout = self::buyerHoldout($h, $priors);
            $deadline?->check();
            $model['buyers']['holdout'] = $holdout;
            if ($holdout['chosen'] === 'constant' || $model['buyers']['bgnbd'] === null) {
                $model['buyers']['chosen'] = 'constant';
                $model['buyers']['expected_by_month'] = Buyers::expectedByMonth(
                    null,
                    (float) $model['buyers']['constant_rate'],
                    self::BUYER_MONTHS
                );
            }
        }
        $model['backtest'] = $backtest['summary'];
        $model['bias'] = $backtest['bias'];
        $model['calibration'] = $backtest['calibration'];
        $model['input_checks'] = InputChecks::run($h);
        $model['version'] = self::MODEL_VERSION;
        $model['fitted_at'] = $fittedAt;
        $model['prior'] = ['chain' => $priors->names(), 'churn' => $priors->churnCurve()['source'],
            'repeats' => $priors->repeatPurchases()['source'], 'spend' => $priors->spend()['source'],
            'benchmark' => self::benchmarkUse($model), 'benchmark_unused' => $given === null || $scored < Backtest::MIN_POINTS
                ? PaybackBenchmarkPrior::whyNot($h, $options)
                : sprintf('%d backtests of your own history choose the churn curve', $scored)];

        return $model;
    }

    /**
     * The shared benchmark the churn curve was fitted with, and whether the
     * chosen curve is that one; null when none was blended in.
     *
     * @param array<string, mixed> $model
     * @return ?array<string, mixed>
     */
    private static function benchmarkUse(array $model): ?array
    {
        $curve = $model['subscriptions']['curve'] ?? null;
        if (!is_array($curve) || ($curve['benchmark'] ?? null) === null) {
            return null;
        }

        return $curve['benchmark'] + ['in_chosen_curve' => $curve['chosen'] === 'sbg'];
    }

    /**
     * Everything but the backtests: with $curve the churn curve to use
     * ('constant' or 'sbg'), and the sources' differences only when $sources.
     *
     * @param array{early?: bool, deadline?: FitDeadline} $options
     * @return array<string, mixed>
     */
    public static function core(History $h, PriorChain $priors, string $curve, bool $sources, array $options = []): array
    {
        $window = $h->now - self::WINDOW_DAYS * 86400;
        $shareFrom = $h->now - (int) round(self::SHARE_MONTHS * History::MONTH_SECONDS);
        $model = [
            'now' => $h->now,
            'currency' => $h->currency,
            'counts' => [
                'subscriptions' => $h->subscriptions(),
                'monthly' => 0,
                'annual' => 0,
                'buyers' => $h->buyers(),
                'other_intervals' => $h->otherIntervals,
            ],
            'subscriptions' => null,
            'buyers' => null,
            'shares' => ['annual' => 0.0, 'buyer' => 0.0],
            // The share of trials that go on to pay, for the customers a source's spend has on trial now,
            // how long trials ran before they paid or ended, and how far into theirs the ones running now are.
            'trial_conversion' => round($h->trialConversion(), 6),
            'trial_timing' => self::trialTiming($h),
            'pending_trials' => self::pendingAges($h, null),
            'sources' => [],
        ];
        foreach ($h->subAnnual as $annual) {
            $model['counts'][$annual ? 'annual' : 'monthly']++;
        }

        $multipliers = [];
        $expected = [];
        $ridge = null;
        $median = 0.0;
        $windowMembers = [];
        if ($model['counts']['monthly'] > 0) {
            $table = Subscriptions::lifeTable($h, false);
            $benchmark = PaybackBenchmarkPrior::of($h, $options);
            $sbg = ShiftedBetaGeometric::fit($benchmark === null ? $table : $benchmark->blended($table), $priors->churnCurve());
            $recent = Subscriptions::recentRenewals($h);
            $constant = $recent['rate'] !== null
                ? ['rate' => $recent['rate'], 'events' => $recent['events'], 'exposure' => $recent['exposure'],
                    'basis' => 'recent_renewals']
                : ['rate' => min(0.99, ($table->churned() + Subscriptions::UNSEEN_EVENTS) / max(1.0, $table->opportunities())),
                    'events' => $table->churned(), 'exposure' => $table->opportunities(), 'basis' => 'lifetime'];
            $curveModel = ['chosen' => $curve, 'sbg' => $sbg->toArray(), 'constant' => $constant, 'reason' => null,
                'subscriptions' => $table->count(), 'cancellations' => $table->churned(),
                'benchmark' => $benchmark?->describe()];
            $hazards = Projection::hazards($curveModel, self::CURVE_MONTHS, null);
            $early = ($options['early'] ?? true) ? EarlySignals::fit($h, $hazards) : EarlySignals::off($h);
            $ridge = $early['model'] === null ? null : PoissonRidge::fromArray($early['model']);
            $median = $early['median_first'];
            $cum = EarlySignals::cumulative($hazards);
            $all = [];
            foreach ($h->subStart as $i => $start) {
                if ($h->subAnnual[$i]) {
                    $expected[$i] = 0.0;
                    continue;
                }
                $m = $ridge === null ? 1.0 : $ridge->multiplier(EarlySignals::features($h, $i, $median));
                $multipliers[$i] = $m;
                $expected[$i] = EarlySignals::expected($h, $i, $cum) * $m;
                $all[] = $i;
                if ($start >= $window && $h->subFrom[$i] === $start) {
                    $windowMembers[] = $i;
                }
            }
            $revenue = Subscriptions::revenueCurve($h, false);
            if ($revenue['first'] === null) {
                $revenue['first'] = self::meanFirst($h, false);
            }
            $benchmarkStep = $benchmark !== null && ($options['benchmark']['revenue'] ?? true) !== false
                ? $benchmark->revenueStep($h, $options['benchmark']['stats']) : null;
            if ($benchmarkStep !== null) {
                $revenue['step'] = $benchmarkStep;
                $revenue['step_basis'] = 'benchmark';
            }
            $mixtureAccount = EarlySignals::mixture($h, $ridge, $median, $all);
            $model['subscriptions'] = [
                'curve' => $curveModel,
                'early' => $early,
                'revenue_monthly' => $revenue,
                'revenue_annual' => null,
                'annual' => null,
                'mixture_account' => $mixtureAccount,
                'mixture_window' => $windowMembers === [] ? $mixtureAccount
                    : EarlySignals::mixture($h, $ridge, $median, $windowMembers, self::pending($h, null, null)),
                'seasons' => SourceCredibility::seasons($h, $multipliers, $cum),
                'season_weights' => self::seasonWeights($h, $windowMembers),
            ];
            if ($model['counts']['annual'] > 0) {
                $model['subscriptions']['annual'] = self::annual($h, $hazards, $mixtureAccount);
                $annualRevenue = Subscriptions::revenueCurve($h, true);
                if ($annualRevenue['first'] === null) {
                    $annualRevenue['first'] = self::meanFirst($h, true);
                }
                $model['subscriptions']['revenue_annual'] = $annualRevenue;
            }
        } elseif ($model['counts']['annual'] > 0) {
            // Only yearly plans: their own renewals, with nothing monthly to lean on.
            $curveModel = ['chosen' => 'constant', 'sbg' => null, 'constant' => ['rate' => 0.0, 'events' => 0.0,
                'exposure' => 0.0, 'basis' => 'none'], 'reason' => null, 'subscriptions' => 0, 'cancellations' => 0.0];
            $annualRevenue = Subscriptions::revenueCurve($h, true);
            if ($annualRevenue['first'] === null) {
                $annualRevenue['first'] = self::meanFirst($h, true);
            }
            $model['subscriptions'] = [
                'curve' => $curveModel,
                'early' => null,
                'revenue_monthly' => ['first' => 0.0, 'step' => 1.0, 'growth' => 0.0, 'first_count' => 0, 'first_sd' => 0.0],
                'revenue_annual' => $annualRevenue,
                'annual' => self::annual($h, null, [1.0]),
                'mixture_account' => [1.0],
                'mixture_window' => [1.0],
                'seasons' => SourceCredibility::seasons($h, [], [0.0]),
                'season_weights' => [],
            ];
        }

        $buyerExpected = [];
        if ($h->buyers() > 0) {
            $model['buyers'] = self::buyers($h, $priors);
            $byMonth = $model['buyers']['expected_by_month'];
            foreach ($h->buyerFirst as $j => $first) {
                $buyerExpected[$j] = Buyers::at($byMonth, max(0.0, ($h->now - $first) / History::MONTH_SECONDS));
            }
        }

        // Shares of the recent new paying customers.
        $subsRecent = 0;
        $annualRecent = 0;
        $subCustomers = [];
        foreach ($h->subStart as $i => $start) {
            if ($start >= $shareFrom && $h->subFrom[$i] === $start) {
                $subsRecent++;
                $annualRecent += $h->subAnnual[$i] ? 1 : 0;
                $subCustomers[$h->subCustomer[$i]] = true;
            }
        }
        $buyersRecent = 0;
        foreach ($h->buyerFirst as $first) {
            $buyersRecent += $first >= $shareFrom ? 1 : 0;
        }
        if ($subsRecent === 0) {
            $subsRecent = $h->subscriptions();
            $annualRecent = $model['counts']['annual'];
            $subCustomers = array_fill_keys($h->subCustomer, true);
        }
        if ($buyersRecent === 0) {
            $buyersRecent = $h->buyers();
        }
        $model['shares'] = [
            'annual' => $subsRecent > 0 ? $annualRecent / $subsRecent : 0.0,
            'buyer' => ($buyersRecent + count($subCustomers)) > 0
                ? $buyersRecent / ($buyersRecent + count($subCustomers)) : 0.0,
        ];

        if ($sources) {
            foreach (History::DIMENSIONS as $dim) {
                $model['sources'][$dim] = self::sources($h, $dim, $expected, $ridge, $median, $windowMembers,
                    $buyerExpected, $shareFrom, $model['subscriptions'] !== null);
            }
        }

        return $model;
    }

    /**
     * For each day 0 to TRIAL_TIMING_DAYS into a trial, how many of the
     * ended trials (History::trialDurations()) that paid, and that did not,
     * were still running then.
     *
     * @return array{paid: array{n: int, longer: list<int>}, unpaid: array{n: int, longer: list<int>}}
     */
    public static function trialTiming(History $h): array
    {
        $out = [];
        foreach ($h->trialDurations() as $kind => $durations) {
            sort($durations);
            $n = count($durations);
            $longer = [];
            $j = 0;
            for ($day = 0; $day <= self::TRIAL_TIMING_DAYS; $day++) {
                while ($j < $n && $durations[$j] <= $day * 86400) {
                    $j++;
                }
                $longer[] = $n - $j;
            }
            $out[$kind] = ['n' => $n, 'longer' => $longer];
        }

        return $out;
    }

    /**
     * Trials running now by how many days in (TRIAL_TIMING_DAYS at most),
     * each source's in $dim (by id) or the account's (null $dim).
     *
     * @return array<int, int>|array<int, array<int, int>>
     */
    private static function pendingAges(History $h, ?string $dim): array
    {
        $out = [];
        foreach ($h->pendingTrials as $p) {
            $age = min(self::TRIAL_TIMING_DAYS, intdiv(max(0, $h->now - $p['start']), 86400));
            if ($dim === null) {
                $out[$age] = ($out[$age] ?? 0) + 1;
            } else {
                $id = $p['sources'][$dim];
                $out[$id][$age] = ($out[$id][$age] ?? 0) + 1;
            }
        }

        return $out;
    }

    /**
     * Monthly trials not yet paid, of one source ($dim, $id) or the
     * account's (null).
     */
    private static function pending(History $h, ?string $dim, ?int $id): int
    {
        $n = 0;
        foreach ($h->pendingTrials as $p) {
            if (!$p['annual'] && ($dim === null || $p['sources'][$dim] === $id)) {
                $n++;
            }
        }

        return $n;
    }

    /**
     * Each source's differences in one dimension.
     *
     * @param array<int, float> $expected
     * @param list<int> $windowMembers
     * @param array<int, float> $buyerExpected
     * @return array<string, mixed>
     */
    private static function sources(
        History $h,
        string $dim,
        array $expected,
        ?PoissonRidge $ridge,
        float $median,
        array $windowMembers,
        array $buyerExpected,
        int $shareFrom,
        bool $hasSubscriptions
    ): array {
        $out = [
            'churn' => null,
            'revenue' => null,
            'annual_share' => null,
            'buyer_share' => null,
            'repeats' => null,
            'buyer_first' => null,
            'trial_conversion' => null,
            'pending_trials' => self::pendingAges($h, $dim),
            'mixture' => [],
            'mixture_subscribers' => [],
            'season_weights' => [],
        ];
        if ($hasSubscriptions && $expected !== []) {
            $full = $expected + array_fill(0, $h->subscriptions(), 0.0);
            ksort($full);
            $out['churn'] = SourceCredibility::churn($h, $dim, $full);
            $out['revenue'] = SourceCredibility::revenue($h, $dim, false);
            $bySource = [];
            foreach ($windowMembers as $i) {
                $bySource[$h->subSource[$dim][$i]][] = $i;
            }
            foreach ($bySource as $id => $members) {
                $out['mixture'][$id] = EarlySignals::mixture($h, $ridge, $median, $members, self::pending($h, $dim, $id));
                $out['mixture_subscribers'][$id] = count($members);
                $out['season_weights'][$id] = self::seasonWeights($h, $members);
            }
        }
        $sources = [];
        $flags = [];
        $kinds = [];
        $kindFlags = [];
        $seen = [];
        foreach ($h->subStart as $i => $start) {
            if ($start >= $shareFrom && $h->subFrom[$i] === $start) {
                $sources[] = $h->subSource[$dim][$i];
                $flags[] = $h->subAnnual[$i];
                if (!isset($seen[$h->subCustomer[$i]])) {
                    $seen[$h->subCustomer[$i]] = true;
                    $kinds[] = $h->subSource[$dim][$i];
                    $kindFlags[] = false;
                }
            }
        }
        if ($sources !== [] && in_array(true, $flags, true)) {
            $out['annual_share'] = SourceCredibility::share($sources, $flags);
        }
        $buyerSources = [];
        $actual = [];
        $exp = [];
        $quarters = [];
        $firstGroups = [];
        $firstSum = 0.0;
        foreach ($h->buyerFirst as $j => $first) {
            $id = $h->buyerSource[$dim][$j];
            if ($first >= $shareFrom) {
                $kinds[] = $id;
                $kindFlags[] = true;
            }
            $buyerSources[] = $id;
            $actual[] = (float) count($h->buyerDays($j));
            $exp[] = $buyerExpected[$j] ?? 0.0;
            $quarters[] = intdiv(History::block($first), 3);
            $firstSum += $h->buyerValues($j)[0];
        }
        if ($kinds !== [] && in_array(true, $kindFlags, true)) {
            $out['buyer_share'] = SourceCredibility::share($kinds, $kindFlags);
        }
        $trials = $h->trialOutcomes($dim);
        if ($trials !== []) {
            $p = $h->trialConversion();
            $out['trial_conversion'] = SourceCredibility::estimate($trials, $p * (1 - $p));
        }
        if ($buyerSources !== []) {
            $out['repeats'] = SourceCredibility::repeats($buyerSources, $actual, $exp, $quarters);
            $mean = $firstSum / count($buyerSources);
            if ($mean > 0) {
                foreach ($h->buyerFirst as $j => $_) {
                    $firstGroups[$h->buyerSource[$dim][$j]][] = [$h->buyerValues($j)[0] / $mean, 1.0];
                }
                $out['buyer_first'] = SourceCredibility::estimate($firstGroups, null);
            }
        }

        return $out;
    }

    /**
     * Yearly plans' renewal: renewals over the chances to renew, pulled toward
     * the monthly plans' twelve-month survival by ANNUAL_PRIOR_RENEWALS.
     *
     * @param ?list<float> $hazards the monthly curve, or null with no monthly plans
     * @param list<float> $mixture
     * @return array<string, float>
     */
    private static function annual(History $h, ?array $hazards, array $mixture): array
    {
        $table = Subscriptions::lifeTable($h, true);
        $opportunities = $table->opportunities();
        $renewals = $opportunities - $table->churned();
        $prior = $hazards === null ? 0.8 : EarlySignals::mixedSurvival($hazards, $mixture, 12)[12];
        $weight = self::ANNUAL_PRIOR_RENEWALS;

        return [
            'retention' => ($renewals + $weight * $prior) / ($opportunities + $weight),
            'renewals' => $renewals,
            'opportunities' => $opportunities,
            'prior' => $prior,
            'prior_weight' => $weight,
            'subscriptions' => $table->count(),
        ];
    }

    /** @return array<string, mixed> */
    private static function buyers(History $h, PriorChain $priors): array
    {
        $cells = Buyers::cells($h);
        $rate = $cells['months'] > 0 ? ($cells['repeats'] + Subscriptions::UNSEEN_EVENTS) / $cells['months'] : 0.0;
        $bg = null;
        if ($cells['buyers'] >= self::MIN_BUYERS && $cells['repeats'] >= self::MIN_REPEATS) {
            $bg = BgNbd::fit($cells['frequency'], $priors->repeatPurchases());
        }
        $gg = null;
        $spenders = array_sum(array_column($cells['spend'], 'count'));
        if ($spenders >= self::MIN_SPENDERS) {
            $gg = GammaGamma::fit($cells['spend'], $priors->spend());
        }
        $value = $gg !== null ? $gg->expectedValue() * $cells['repeat_mean'] : $cells['repeat_mean'];
        if (!($value > 0)) {
            $value = $cells['first_mean'];
        }

        return [
            'chosen' => $bg !== null ? 'bgnbd' : 'constant',
            'bgnbd' => $bg?->toArray(),
            'gamma_gamma' => $gg?->toArray(),
            'constant_rate' => $rate,
            'repeats' => $cells['repeats'],
            'months' => $cells['months'],
            'buyers' => $cells['buyers'],
            'first_mean' => $cells['first_mean'],
            'repeat_mean' => $cells['repeat_mean'],
            'repeat_value' => $value,
            'refund_rate' => $cells['refund_rate'],
            'expected_by_month' => Buyers::expectedByMonth($bg, $rate, self::BUYER_MONTHS),
            'repeat_spread' => $bg === null ? null : Buyers::spread($bg),
            'holdout' => null,
        ];
    }

    /**
     * Which repeat model forecast the last six months better: both fitted as
     * they stood six months ago, each one's forecast of the repeat purchases
     * its buyers then made since, against the count.
     *
     * @return array{chosen: string, months: int, actual: ?float, bgnbd: ?float, constant: ?float, reason: string}
     */
    public static function buyerHoldout(History $h, PriorChain $priors): array
    {
        $months = 6;
        $asOf = History::blockStart(History::block($h->now) - $months);
        $past = $h->asOf($asOf);
        $none = ['chosen' => 'bgnbd', 'months' => $months, 'actual' => null, 'bgnbd' => null, 'constant' => null];
        if ($past->buyers() < self::MIN_BUYERS) {
            return $none + ['reason' => 'Too few buyers six months ago to test the repeat model; BG/NBD is used.'];
        }
        $cells = Buyers::cells($past);
        if ($cells['repeats'] < self::MIN_REPEATS || !($cells['months'] > 0)) {
            return $none + ['reason' => 'Too few repeat purchases six months ago to test; BG/NBD is used.'];
        }
        $bg = BgNbd::fit($cells['frequency'], $priors->repeatPurchases());
        $rate = ($cells['repeats'] + Subscriptions::UNSEEN_EVENTS) / $cells['months'];
        $forecastBg = 0.0;
        $forecastConstant = 0.0;
        $actual = 0.0;
        $span = ($h->now - $asOf) / History::MONTH_SECONDS;
        $curve = Buyers::expectedByMonth($bg, null, self::BUYER_MONTHS);
        foreach ($past->buyerFirst as $j => $first) {
            $t = max(0.0, ($asOf - $first) / History::MONTH_SECONDS);
            $forecastBg += Buyers::at($curve, $t + $span) - Buyers::at($curve, $t);
            $forecastConstant += $rate * $span;
        }
        $index = array_flip($h->buyerCustomer);
        foreach ($past->buyerCustomer as $j => $customer) {
            $before = count($past->buyerDays($j));
            $after = isset($index[$customer]) ? count($h->buyerDays($index[$customer])) : $before;
            $actual += $after - $before;
        }
        $error = static fn (float $f): float => abs(log(($actual + 0.5) / ($f + 0.5)));
        $chosen = $error($forecastConstant) < $error($forecastBg) ? 'constant' : 'bgnbd';

        return [
            'chosen' => $chosen,
            'months' => $months,
            'actual' => $actual,
            'bgnbd' => round($forecastBg, 2),
            'constant' => round($forecastConstant, 2),
            'reason' => sprintf(
                'Fitted as of six months ago, BG/NBD forecast %s repeat purchases and a constant rate %s; %s came.',
                number_format($forecastBg, 0),
                number_format($forecastConstant, 0),
                number_format($actual, 0)
            ),
        ];
    }

    /**
     * Calendar months the subscriptions $members names began in, counted.
     *
     * @param list<int> $members
     * @return array<int, int>
     */
    public static function seasonWeights(History $h, array $members): array
    {
        $out = [];
        foreach ($members as $i) {
            $out[$h->subSeason[$i]] = ($out[$h->subSeason[$i]] ?? 0) + 1;
        }
        ksort($out);

        return $out;
    }

    private static function meanFirst(History $h, bool $annual): float
    {
        $sum = 0.0;
        $n = 0;
        foreach ($h->subFirst as $i => $first) {
            if ($h->subAnnual[$i] === $annual) {
                $sum += $first;
                $n++;
            }
        }

        return $n > 0 ? $sum / $n : 0.0;
    }
}
