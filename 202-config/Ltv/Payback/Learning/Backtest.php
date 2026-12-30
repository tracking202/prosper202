<?php

declare(strict_types=1);

namespace Prosper202\Ltv\Payback\Learning;

use Prosper202\Ltv\Payback\Learning\Prior\PriorChain;

/**
 * Rolling backtests: as of the start of each of the last BACK_MONTHS
 * months, the model is fitted on the history as it stood then and asked
 * what the month just ended's new paying customers would bring in over
 * their next 3, 6 and 12 months; the answer is scored against what they
 * did bring in, for every horizon that has ended.
 *
 * Both churn curves are scored on the same points, the constant rate the
 * report has always used and the sBG curve, and the one with the smaller
 * mean absolute log error is chosen. With fewer than MIN_POINTS scored the
 * constant rate stays: no curve is preferred on its fit alone.
 *
 * The chosen curve's errors then say two more things. Its mean log error is
 * its bias, corrected by exp(Z x mean) with Z = n / (n + s² / BIAS_PRIOR_SD²),
 * so a few points move it little. And each error over the spread the model
 * gave it (parameter and process) says whether its 80% ranges held: when
 * the 80th percentile of |error| / spread exceeds the normal's 1.2816, the
 * ranges are widened by the ratio (split conformal, MIN_CALIBRATION points
 * or more).
 */
final class Backtest
{
    /** @var list<int> */
    public const array HORIZONS = [3, 6, 12];

    public const int BACK_MONTHS = 18;

    public const int MIN_POINTS = 4;

    public const int MIN_CALIBRATION = 10;

    /** Customers a month's cohort needs to be scored. */
    public const int MIN_COHORT = 5;

    /** Spread, as a log, of a bias the account has not shown. */
    public const float BIAS_PRIOR_SD = 0.15;

    /** Draws each scored forecast's parameter spread is read from. */
    public const int DRAWS = 40;

    public const float Z80 = 1.2815515655446004;

    /**
     * @param array{early?: bool, deadline?: FitDeadline, benchmark?: array<string, mixed>} $options
     * @return array{chosen: string, reason: string, scores: array<string, ?float>, bias: ?array<string, float>,
     *     calibration: array<string, mixed>, summary: array<string, mixed>, points: list<array<string, mixed>>}
     */
    public static function run(History $h, PriorChain $priors, array $options = []): array
    {
        $nowBlock = History::block($h->now);
        $points = [];
        $hasMonthly = false;
        foreach ($h->subAnnual as $annual) {
            if (!$annual) {
                $hasMonthly = true;
                break;
            }
        }
        $candidates = $hasMonthly ? ['constant', 'sbg'] : ['constant'];
        // The curves are scored on the account's own history alone: the shared benchmark is no evidence of its fit.
        $ownOptions = $options;
        unset($ownOptions['benchmark']);
        for ($b = $nowBlock - self::BACK_MONTHS; $b <= $nowBlock - 1; $b++) {
            $c = $b - 1;
            $horizons = array_values(array_filter(self::HORIZONS, static fn (int $hz): bool => $c + $hz + 1 <= $nowBlock));
            if ($horizons === []) {
                continue;
            }
            $asOf = History::blockStart($b);
            $past = $h->asOf($asOf);
            $cohort = self::cohort($h, $c);
            $cohortPast = self::cohort($past, $c);
            if ($cohort['count'] < self::MIN_COHORT || $past->subscriptions() + $past->buyers() < 20) {
                continue;
            }
            $forecasts = [];
            foreach ($candidates as $curve) {
                ($options['deadline'] ?? null)?->check();
                $model = PaybackLearner::core($past, $priors, $curve, false, $ownOptions);
                $forecasts[$curve] = self::forecast($model, $past, $cohortPast, max($horizons), $c * 7919 + 17);
            }
            foreach ($horizons as $hz) {
                $actual = self::actual($h, $cohort, $c, $hz);
                $point = ['as_of' => $asOf, 'cohort' => $c, 'horizon' => $hz, 'customers' => $cohort['count'],
                    'actual' => $actual];
                foreach ($forecasts as $curve => $f) {
                    $point[$curve] = ['forecast' => $f['totals'][$hz], 'sd' => $f['sd'][$hz]];
                }
                $points[] = $point;
            }
        }

        $scores = [];
        foreach ($candidates as $curve) {
            $errors = self::errors($points, $curve);
            $scores[$curve] = $errors === [] ? null : array_sum(array_map('abs', $errors)) / count($errors);
        }
        $chosen = 'constant';
        $n = count($points);
        $benchmark = $hasMonthly ? PaybackBenchmarkPrior::of($h, $options) : null;
        if ($n < self::MIN_POINTS && $benchmark !== null) {
            // Too little of its own to choose on: the curve fitted with the shared benchmark as a prior.
            $chosen = 'sbg';
            $reason = ($n === 0 ? 'Not enough history to test a churn curve on' : "Only $n backtest forecasts could be scored, too few to choose a curve on")
                . sprintf(', so churn is fitted with the shared benchmark as a prior, weighing as %s months of your new subscribers.',
                    rtrim(rtrim(number_format($benchmark->months, 1, '.', ''), '0'), '.'));
        } elseif ($n < self::MIN_POINTS) {
            $reason = $n === 0
                ? 'Not enough history to test a churn curve on, so one constant rate, measured on the last six months of renewals, is used.'
                : "Only $n backtest forecasts could be scored, too few to choose a curve on, so one constant rate,"
                . ' measured on the last six months of renewals, is used.';
        } elseif (isset($scores['sbg']) && $scores['sbg'] < $scores['constant']) {
            $chosen = 'sbg';
            $reason = sprintf(
                'Churn that falls as customers stay (sBG) forecast past cohorts better: off by %s on average against'
                . ' %s for one constant rate, over %d backtest forecasts.',
                self::percent($scores['sbg']),
                self::percent($scores['constant']),
                $n
            );
        } else {
            $reason = sprintf(
                'One constant churn rate forecast past cohorts as well as or better than a falling curve (off by %s'
                . ' against %s), over %d backtest forecasts.',
                self::percent((float) $scores['constant']),
                isset($scores['sbg']) ? self::percent($scores['sbg']) : 'n/a',
                $n
            );
        }

        [$bias, $calibration] = self::correction($points, $chosen);

        return [
            'chosen' => $chosen,
            'reason' => $reason,
            'scores' => $scores,
            'bias' => $bias,
            'calibration' => $calibration,
            'summary' => self::summary($points, $chosen, $bias, $calibration),
            'points' => $points,
        ];
    }

    /**
     * The chosen curve's bias correction, shrunk by its evidence, and the
     * widening its 80% ranges need (split conformal) from its scored points.
     *
     * @param list<array<string, mixed>> $points
     * @return array{0: ?array<string, float>, 1: array<string, mixed>}
     */
    public static function correction(array $points, string $chosen): array
    {
        $errors = self::errors($points, $chosen);
        $bias = null;
        $calibration = ['factor' => 1.0, 'points' => 0, 'coverage_before' => null, 'basis' => 'none'];
        if (count($errors) >= self::MIN_POINTS) {
            $mean = array_sum($errors) / count($errors);
            $var = 0.0;
            foreach ($errors as $e) {
                $var += ($e - $mean) ** 2;
            }
            $var = count($errors) > 1 ? $var / (count($errors) - 1) : self::BIAS_PRIOR_SD ** 2;
            // The points overlap (one cohort scored at three horizons, months
            // sharing customers), so they count as a third as many.
            $effective = count($errors) / 3;
            $z = $effective / ($effective + max($var, 1e-6) / self::BIAS_PRIOR_SD ** 2);
            $bias = [
                'factor' => exp($z * $mean),
                'variance' => exp(2 * $z * $mean) * $z * $z * $var / max(1.0, $effective),
                'mean_log_error' => $mean,
                'z' => $z,
                'points' => count($errors),
            ];
        }
        $standardized = [];
        foreach ($points as $p) {
            $sd = $p[$chosen]['sd'];
            if ($sd > 0 && $p[$chosen]['forecast'] > 0) {
                $standardized[] = abs(self::logError($p['actual'], $p[$chosen]['forecast'])
                    - ($bias !== null ? log($bias['factor']) : 0.0)) / $sd;
            }
        }
        if (count($standardized) >= self::MIN_CALIBRATION) {
            sort($standardized);
            $q80 = $standardized[(int) min(count($standardized) - 1, ceil(0.8 * (count($standardized) + 1)) - 1)];
            $inside = count(array_filter($standardized, static fn (float $s): bool => $s <= self::Z80));
            $calibration = [
                'factor' => max(1.0, $q80 / self::Z80),
                'points' => count($standardized),
                'coverage_before' => (float) $inside / count($standardized),
                'basis' => 'conformal',
            ];
        } elseif ($standardized !== []) {
            $inside = count(array_filter($standardized, static fn (float $s): bool => $s <= self::Z80));
            $calibration = ['factor' => 1.0, 'points' => count($standardized),
                'coverage_before' => (float) $inside / count($standardized), 'basis' => 'too_few'];
        }


        return [$bias, $calibration];
    }

    /**
     * The new paying customers of block $c: monthly and yearly subscriptions
     * that began to bill in it (not imported part-way) and buyers whose first
     * purchase fell in it.
     *
     * @return array{count: int, monthly: list<int>, annual: list<int>, buyers: list<int>}
     */
    public static function cohort(History $h, int $c): array
    {
        $out = ['monthly' => [], 'annual' => [], 'buyers' => []];
        foreach ($h->subStart as $i => $start) {
            if (History::block($start) === $c && $h->subFrom[$i] === $start) {
                $out[$h->subAnnual[$i] ? 'annual' : 'monthly'][] = $i;
            }
        }
        foreach ($h->buyerFirst as $j => $first) {
            if (History::block($first) === $c) {
                $out['buyers'][] = $j;
            }
        }

        return $out + ['count' => count($out['monthly']) + count($out['annual']) + count($out['buyers'])];
    }

    /**
     * What a cohort brought in over its first $hz months.
     *
     * @param array{monthly: list<int>, annual: list<int>, buyers: list<int>} $cohort
     */
    public static function actual(History $h, array $cohort, int $c, int $hz): float
    {
        $total = 0.0;
        foreach ([0, 1] as $annual) {
            for ($t = 0; $t < $hz; $t++) {
                $total += $h->revenue[$annual][$c][$t] ?? 0.0;
            }
        }
        $limit = $hz * History::MONTH_SECONDS / 86400;
        foreach ($cohort['buyers'] as $j) {
            $values = $h->buyerValues($j);
            $in = $values[0];
            foreach ($h->buyerDays($j) as $k => $day) {
                if ($day < $limit) {
                    $in += $values[$k + 1];
                }
            }
            $total += $in;
            // Refunds are known as a sum, not by date: the share of the
            // buyer's purchases that fell in the horizon carries its share.
            $all = array_sum($values);
            if ($all > 0) {
                $total -= $h->buyerRefunded[$j] * $in / $all;
            }
        }

        return $total;
    }

    /**
     * A model's forecast of a cohort over each horizon, and its spread as a
     * log: parameter uncertainty from draws, process from the cohort's size.
     *
     * @param array<string, mixed> $model
     * @param array{count: int, monthly: list<int>, annual: list<int>, buyers: list<int>} $cohort
     * @return array{totals: array<int, float>, sd: array<int, float>}
     */
    public static function forecast(array $model, History $past, array $cohort, int $months, int $seed): array
    {
        $group = self::cohortGroup($model, $past, $cohort);
        $point = Projection::revenue($model, $group, $months);
        $draws = Projection::draws($model, $group, $months, self::DRAWS, new Rng($seed));
        $n = $cohort['count'];
        $totals = [];
        $sd = [];
        foreach (self::HORIZONS as $hz) {
            if ($hz > $months) {
                continue;
            }
            $mean = array_sum(array_slice($point, 0, $hz));
            $totals[$hz] = $n * $mean;
            $logs = [];
            foreach ($draws as $d) {
                $s = array_sum(array_slice($d, 0, $hz));
                if ($s > 0 && $mean > 0) {
                    $logs[] = log($s / $mean);
                }
            }
            $param = self::variance($logs);
            $process = $mean > 0 ? self::processVariance($model, $group, $hz) / ($n * $mean * $mean) : 0.0;
            $sd[$hz] = sqrt($param + log(1 + $process));
        }

        return ['totals' => $totals, 'sd' => $sd];
    }

    /**
     * The cohort as a group of the model: the account's curves at the
     * cohort's own mix of plans, kinds and first-week signals.
     *
     * @param array<string, mixed> $model
     * @param array{count: int, monthly: list<int>, annual: list<int>, buyers: list<int>} $cohort
     * @return array<string, mixed>
     */
    private static function cohortGroup(array $model, History $past, array $cohort): array
    {
        $group = Projection::group($model, null, null);
        $subs = count($cohort['monthly']) + count($cohort['annual']);
        $group['buyer_share'] = $cohort['count'] > 0 ? count($cohort['buyers']) / $cohort['count'] : 0.0;
        $group['annual_share'] = $subs > 0 ? count($cohort['annual']) / $subs : 0.0;
        // The cohort's own months, as a row's forecast takes its new subscribers'.
        $group['season'] = Projection::season($model, PaybackLearner::seasonWeights($past, $cohort['monthly']));
        $early = $model['subscriptions']['early'] ?? null;
        if ($early !== null && $early['model'] !== null && $cohort['monthly'] !== []) {
            $group['mixture'] = EarlySignals::mixture(
                $past,
                PoissonRidge::fromArray($early['model']),
                (float) $early['median_first'],
                $cohort['monthly']
            );
        }

        return $group;
    }

    /**
     * Variance of one new customer's revenue over $hz months: a subscriber
     * pays v at each month they stay (lasting T months, E[T] = Σ S(t),
     * E[T²] = Σ (2t + 1) S(t)), a buyer their first purchase and Poisson-like
     * repeats.
     *
     * @param array<string, mixed> $model
     * @param array<string, mixed> $group
     */
    private static function processVariance(array $model, array $group, int $hz): float
    {
        $var = 0.0;
        $subs = $model['subscriptions'] ?? null;
        $buyerShare = (float) ($group['buyer_share'] ?? 0.0);
        if ($subs !== null && $buyerShare < 1) {
            $hazards = Projection::hazards($subs['curve'], $hz, null);
            $s = EarlySignals::mixedSurvival($hazards, $group['mixture'], $hz);
            $et = 0.0;
            $et2 = 0.0;
            for ($t = 0; $t < $hz; $t++) {
                $et += $s[$t];
                $et2 += (2 * $t + 1) * $s[$t];
            }
            $v = (float) $subs['revenue_monthly']['first'];
            $sdFirst = (float) $subs['revenue_monthly']['first_sd'];
            $var += (1 - $buyerShare) * (($v * $v + $sdFirst * $sdFirst) * $et2 - $v * $v * $et * $et);
        }
        $buyers = $model['buyers'] ?? null;
        if ($buyers !== null && $buyerShare > 0) {
            $x = Buyers::at($buyers['expected_by_month'], (float) $hz);
            $value = (float) $buyers['repeat_value'];
            $first = (float) $buyers['first_mean'];
            $var += $buyerShare * ($first * $first + $value * $value * ($x + $x * $x));
        }

        return max(0.0, $var);
    }

    /** @param list<float> $xs */
    private static function variance(array $xs): float
    {
        $n = count($xs);
        if ($n < 2) {
            return 0.0;
        }
        $m = array_sum($xs) / $n;
        $v = 0.0;
        foreach ($xs as $x) {
            $v += ($x - $m) ** 2;
        }

        return $v / ($n - 1);
    }

    public static function logError(float $actual, float $forecast): float
    {
        return log(max($actual, 1e-9) / max($forecast, 1e-9));
    }

    /**
     * @param list<array<string, mixed>> $points
     * @return list<float>
     */
    private static function errors(array $points, string $curve): array
    {
        $out = [];
        foreach ($points as $p) {
            if (isset($p[$curve]) && $p[$curve]['forecast'] > 0 && $p['actual'] > 0) {
                $out[] = self::logError($p['actual'], $p[$curve]['forecast']);
            }
        }

        return $out;
    }

    /**
     * The track record in plain figures: per horizon, how many forecasts
     * were scored, their median absolute error and mean signed error before
     * the bias correction, and how many of the actuals fell inside the 80%
     * ranges as the model gave them and as calibrated.
     *
     * @param list<array<string, mixed>> $points
     * @param ?array<string, float> $bias
     * @param array<string, mixed> $calibration
     * @return array<string, mixed>
     */
    private static function summary(array $points, string $chosen, ?array $bias, array $calibration): array
    {
        $byHorizon = [];
        foreach (self::HORIZONS as $hz) {
            $abs = [];
            $signed = [];
            $inside = 0;
            $insideCalibrated = 0;
            $n = 0;
            foreach ($points as $p) {
                if ($p['horizon'] !== $hz || !($p[$chosen]['forecast'] > 0) || !($p['actual'] > 0)) {
                    continue;
                }
                $e = self::logError($p['actual'], $p[$chosen]['forecast']);
                $corrected = $e - ($bias !== null ? log($bias['factor']) : 0.0);
                $abs[] = abs(exp($e) - 1);
                $signed[] = exp($e) - 1;
                $sd = $p[$chosen]['sd'];
                $inside += abs($e) <= self::Z80 * $sd ? 1 : 0;
                $insideCalibrated += abs($corrected) <= self::Z80 * $sd * $calibration['factor'] ? 1 : 0;
                $n++;
            }
            if ($n === 0) {
                continue;
            }
            sort($abs);
            $byHorizon[(string) $hz] = [
                'forecasts' => $n,
                'median_abs_error' => round($abs[intdiv($n, 2)], 4),
                'mean_error' => round(array_sum($signed) / $n, 4),
                'coverage_80' => round($inside / $n, 4),
                'coverage_80_calibrated' => round($insideCalibrated / $n, 4),
            ];
        }
        $headline = null;
        foreach ([6, 12, 3] as $hz) {
            if (isset($byHorizon[(string) $hz])) {
                $r = $byHorizon[(string) $hz];
                $headline = sprintf(
                    'Made as of each past month end, forecasts of what the month\'s new customers would bring in over'
                    . ' %d months were within %s (median) of what they did, %s on average, and %s of them fell inside'
                    . ' the 80%% range, over %d %s.',
                    $hz,
                    self::percent($r['median_abs_error']),
                    ($r['mean_error'] >= 0 ? 'under by ' : 'over by ') . self::percent(abs($r['mean_error'])),
                    self::percent($r['coverage_80']),
                    $r['forecasts'],
                    $r['forecasts'] === 1 ? 'forecast' : 'forecasts'
                );
                break;
            }
        }

        return [
            'months_back' => self::BACK_MONTHS,
            'forecasts' => count($points),
            'curve' => $chosen,
            'horizons' => $byHorizon,
            'track_record' => $headline ?? 'No past forecast can be scored yet: it takes a month of new customers and'
                . ' three more months of their payments.',
        ];
    }

    private static function percent(float $x): string
    {
        return round($x * 100) . '%';
    }
}
