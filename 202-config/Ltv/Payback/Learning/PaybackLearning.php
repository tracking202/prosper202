<?php

declare(strict_types=1);

namespace Prosper202\Ltv\Payback\Learning;

use Prosper202\Ltv\Payback\PaybackReport;

/**
 * The learned model applied to a payback report (PaybackReport::build()):
 * each source row's LTV, LTV:CAC, payback and their 80% ranges, its
 * confidence and verdict are worked out from the account's fitted model
 * (Projection) in place of one constant churn per source, and the row keeps
 * the report's own figures under `learning.baseline`. Each row also gets
 * the most a new customer from it can cost and still pay back (`cac_ceiling`)
 * and what one is predicted to be worth (`predicted_value`).
 *
 * Ranges come from DRAWS draws of every uncertain input, the cost per
 * customer included (a Gamma of the new paying customers it is spread over,
 * as the report's own range reads it). The verdict rules are the report's.
 */
final class PaybackLearning
{
    public const int DRAWS = 200;

    /** A fit older than this is shown as stale; the hourly maintenance refits it within a day. */
    public const int STALE_AFTER_SECONDS = 2 * 86400;

    public const int DEFAULT_PAYBACK_WINDOW_MONTHS = 12;
    public const float DEFAULT_TARGET_LTV_CAC = 3.0;

    /** A problem whose figures the model may give, for it was only short of history. */
    public const string HISTORY = 'history';

    /** A problem with the inputs: the model's figures would rest on them too. */
    public const string BLOCKS = 'blocks';

    /** No cost to pay back: the model's LTV shows, and no figure that needs a cost. */
    public const string NO_COST = 'no_cost';

    /** A cost that covers only part of the range: the model's LTV shows, and the measured problem stays. */
    public const string RATIOS = 'ratios';

    /**
     * Each cause of a measured problem (PaybackEngine::calc(), worded by
     * PaybackReport::explained()) and what it does to the model's figures.
     * A code or cause not listed blocks.
     */
    public const array PROBLEM_CAUSES = [
        'refunds_took_everything' => self::BLOCKS,
        'other_currency' => self::BLOCKS,
        'no_active_subscription' => self::HISTORY,
        'gross_margin' => self::BLOCKS,
        'no_churn_measured' => self::HISTORY,
        'churn_out_of_range' => self::BLOCKS,
        'everyone_stopped_paying' => self::BLOCKS,
        'no_cost' => self::NO_COST,
        'paid_customers_exceed_all' => self::BLOCKS,
        'partial_costs' => self::RATIOS,
    ];

    /** The report's confidence bands, on the ratio of the range's ends (PaybackReport). */
    private const float HIGH_SPREAD = 1.6;
    private const float MEDIUM_SPREAD = 3.0;

    /**
     * @param array{rows: list<array<string, mixed>>, total: array<string, mixed>, summary: array<string, mixed>} $report
     * @param ?array<string, mixed> $stored PaybackLearningStore::read()
     * @param array{by: string, gross_margin: float, horizon_months: int, payback_window_months: int,
     *     target_ltv_cac: float, currency: string, now: int} $settings
     * @return array{rows: list<array<string, mixed>>, total: array<string, mixed>, summary: array<string, mixed>,
     *     learning: array<string, mixed>}
     */
    public static function apply(array $report, ?array $stored, array $settings): array
    {
        $learning = self::status($stored, $settings);
        if ($learning['status'] === 'none' || $learning['status'] === 'unusable') {
            return $report + ['learning' => $learning];
        }
        $model = $stored['model'];
        $months = max($settings['horizon_months'], $settings['payback_window_months'], 60);
        $rows = [];
        foreach ($report['rows'] as $row) {
            $rows[] = self::row($row, $model, $settings, $months);
        }
        $report['rows'] = $rows;
        $report['summary'] = PaybackReport::summary($rows);
        $account = self::figures($model, Projection::group($model, null, null), $settings, $months, null, 0, 0);
        $report['total']['learning'] = [
            'ltv' => $account['ltv'],
            'ltv_low' => $account['ltv_low'],
            'ltv_high' => $account['ltv_high'],
            'predicted_value' => $account['predicted_value'],
        ];
        $learning += self::described($model);

        return $report + ['learning' => $learning];
    }

    /**
     * Whether a stored fit can be used for this report, and when it was made.
     *
     * @param ?array<string, mixed> $stored
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    public static function status(?array $stored, array $settings): array
    {
        $failure = self::lastFailure($stored);
        if ($stored === null || $stored['status'] === PaybackLearningStore::PENDING) {
            return ['status' => 'none', 'reason' => 'No model has been fitted for this account yet: the figures are'
                . ' the measured ones. The hourly maintenance fits one within a day, or POST /reports/payback/learning now.',
                'fitted_at' => null, 'last_failure' => $failure];
        }
        if ($stored['status'] !== PaybackLearningStore::FITTED || $stored['model'] === null) {
            return ['status' => 'unusable', 'reason' => (string) $stored['message'], 'fitted_at' => $stored['fitted_at'],
                'last_failure' => $failure];
        }
        if ((int) $stored['model']['version'] !== PaybackLearner::MODEL_VERSION) {
            return ['status' => 'unusable', 'reason' => 'The stored model is of an older version; the next refresh'
                . ' replaces it.', 'fitted_at' => $stored['fitted_at'], 'last_failure' => $failure];
        }
        if ($stored['currency'] !== $settings['currency']) {
            return ['status' => 'unusable', 'reason' => 'The stored model is in ' . $stored['currency']
                . ', not the account\'s ' . $settings['currency'] . '; the next refresh replaces it.',
                'fitted_at' => $stored['fitted_at'], 'last_failure' => $failure];
        }
        $age = $settings['now'] - (int) $stored['fitted_at'];

        return [
            'status' => $age > self::STALE_AFTER_SECONDS ? 'stale' : 'fitted',
            'reason' => $age > self::STALE_AFTER_SECONDS
                ? 'The model was fitted ' . (int) floor($age / 86400) . ' days ago and has not been refreshed since.'
                : null,
            'fitted_at' => (int) $stored['fitted_at'],
            'last_failure' => $failure,
        ];
    }

    /**
     * The fits that failed since the last one that worked, when any did: the
     * last one's reason, when it was tried, how many in a row, and when the
     * maintenance tries again (PaybackLearningStore::backoffSeconds()).
     *
     * @param ?array<string, mixed> $stored
     * @return ?array{message: string, reason: string, at: int, failures: int, next_attempt_at: int}
     */
    public static function lastFailure(?array $stored): ?array
    {
        $failures = (int) ($stored['failures'] ?? 0);
        if ($stored === null || $failures <= 0) {
            return null;
        }
        $reason = (string) ($stored['failure'] ?? '');
        $at = (int) $stored['tried_at'];

        return [
            'message' => 'Last fit failed: ' . ($reason === '' ? 'no reason was kept.' : $reason),
            'reason' => $reason,
            'at' => $at,
            'failures' => $failures,
            'next_attempt_at' => $at + PaybackLearningStore::backoffSeconds($failures),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $model
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    private static function row(array $row, array $model, array $settings, int $months): array
    {
        $baseline = array_intersect_key($row, array_flip(['ltv', 'ltv_cac', 'ltv_cac_low', 'ltv_cac_high',
            'payback_months', 'payback_low', 'payback_high', 'confidence', 'verdict', 'verdict_reason', 'problems']));
        $group = Projection::group($model, $settings['by'], (int) $row['id']);
        $credibility = self::credibility($model, $settings['by'], (int) $row['id']);
        $decisions = self::problemDecisions($row);
        $ratiosOnly = in_array(self::RATIOS, array_column($decisions, 'decision'), true);
        $hasCost = $row['spend'] > 0 && $row['new_customers'] > 0 && !$ratiosOnly;
        $f = self::figures(
            $model,
            $group,
            $settings,
            $months,
            $hasCost ? (float) $row['spend'] : null,
            (int) $row['new_customers'],
            (int) $row['new_on_trial'],
            (int) $row['id']
        );
        $blocked = array_keys(array_filter($decisions, static fn (array $d): bool => $d['decision'] === self::BLOCKS));
        $warnings = self::inputWarnings($model, $row);
        $learning = [
            'baseline' => $baseline,
            'credibility' => $credibility,
            'early_signals' => self::earlyOf($model, $group),
            'cac_ceiling' => $blocked === [] ? $f['cac_ceiling'] : null,
            'predicted_value' => $blocked === [] ? $f['predicted_value'] : null,
            'problem_decisions' => $decisions === [] ? null : $decisions,
            'blocked_by' => $blocked === [] ? null : $blocked,
            'input_warnings' => $warnings === [] ? null : $warnings,
            'young' => self::youngOf($group),
        ];
        if ($f['ltv'] === null || $blocked !== []) {
            // A problem with the inputs stops the model's figures as it
            // stops the measured ones: they would rest on the same inputs.
            return $row + ['learning' => $learning];
        }
        $row['ltv'] = $f['ltv'];
        if ($hasCost && $f['ltv_cac'] !== null) {
            // What stopped the measured figures for want of history (no churn
            // measured yet, say) does not stop the model's; it stays under
            // learning.baseline.
            foreach (['cac', 'cac_low', 'cac_high', 'ltv_cac', 'ltv_cac_low', 'ltv_cac_high', 'payback_months',
                'payback_low', 'payback_high', 'cash_payback_months', 'profit_per_customer', 'confidence', 'verdict',
                'verdict_reason'] as $key) {
                $row[$key] = $f[$key];
            }
            $row['problems'] = null;
            $row['customers_to_settle'] = null;
            $row['payback_mark'] = $f['payback_months'] === null
                ? 'bad' : ($f['payback_months'] <= 12 ? 'ok' : ($f['payback_months'] <= 24 ? 'warn' : 'bad'));
            $row['ltv_cac_mark'] = $f['ltv_cac'] >= 3 ? 'ok' : ($f['ltv_cac'] >= 1 ? 'warn' : 'bad');
            $young = $learning['young'];
            if ($young !== null && $young['young'] && $young['basis'] === 'default') {
                // On the account's figures alone, a young source is not judged.
                $row['confidence'] = 'low';
                if ($row['verdict'] !== 'unsure') {
                    $row['verdict'] = 'unsure';
                }
                $row['verdict_reason'] = 'Not settled: ' . $young['label'];
            }
            if ($warnings !== []) {
                // Inputs that look incomplete settle nothing: the figures
                // show, at low confidence, and the verdict waits for them.
                $row['confidence'] = 'low';
                if ($row['verdict'] !== 'unsure') {
                    $row['verdict'] = 'unsure';
                }
                $row['verdict_reason'] = 'Not settled while the inputs look incomplete: '
                    . implode(' ', array_column($warnings, 'message'));
            }
        }

        return $row + ['learning' => $learning];
    }

    /**
     * Why each of a row's measured problems arose, read as
     * PaybackReport::explained() reads it, and its decision.
     *
     * @param array<string, mixed> $row
     * @return array<string, array{cause: string, decision: string}>
     */
    public static function problemDecisions(array $row): array
    {
        $problems = $row['problems'] ?? null;
        if (!is_array($problems) || $problems === []) {
            return [];
        }
        $m = self::measured($row);
        $out = [];
        foreach (array_keys($problems) as $code) {
            $cause = match ((string) $code) {
                'arpa' => $m['arpa'] !== null && (float) $m['refund_rate'] >= 1
                    ? 'refunds_took_everything'
                    : ((int) $m['other_currency_active'] > 0 ? 'other_currency' : 'no_active_subscription'),
                'gross_margin' => 'gross_margin',
                'logo_churn' => $m['logo_churn'] === null ? 'no_churn_measured' : 'churn_out_of_range',
                'revenue_churn' => 'everyone_stopped_paying',
                'spend' => 'no_cost',
                'paid_customers' => 'paid_customers_exceed_all',
                'partial_cost' => 'partial_costs',
                default => 'unknown',
            };
            $out[(string) $code] = ['cause' => $cause, 'decision' => self::PROBLEM_CAUSES[$cause] ?? self::BLOCKS];
        }

        return $out;
    }

    /**
     * The row's measured inputs a decision reads. Every report row carries
     * them; a row without them is refused rather than read as "none", which
     * would let a learned figure through.
     *
     * @param array<string, mixed> $row
     * @return array{arpa: mixed, refund_rate: mixed, logo_churn: mixed, other_currency_active: mixed}
     */
    private static function measured(array $row): array
    {
        $m = $row['measured'] ?? null;
        $keys = ['arpa', 'refund_rate', 'logo_churn', 'other_currency_active'];
        if (!is_array($m) || array_diff($keys, array_keys($m)) !== []) {
            throw new \UnexpectedValueException('A payback row reached the learned figures without its measured '
                . implode(', ', $keys) . '.');
        }

        return $m;
    }

    /**
     * Inputs that look incomplete, for a row: the account's (a month with
     * next to no payments between full ones; no refund at all in a long
     * history) from the fit, and the source's own (subscriptions billing in
     * another currency, which are not counted).
     *
     * @param array<string, mixed> $model
     * @param array<string, mixed> $row
     * @return list<array{code: string, message: string}>
     */
    public static function inputWarnings(array $model, array $row): array
    {
        $out = [];
        foreach ($model['input_checks'] as $code => $check) {
            if (is_array($check)) {
                $out[] = ['code' => (string) $code, 'message' => (string) $check['message']];
            }
        }
        $other = (int) self::measured($row)['other_currency_active'];
        if ($other > 0) {
            $out[] = ['code' => 'other_currency', 'message' => sprintf(
                '%d active %s of its customers %s in another currency and %s not counted.',
                $other,
                $other === 1 ? 'subscription' : 'subscriptions',
                $other === 1 ? 'bills' : 'bill',
                $other === 1 ? 'is' : 'are'
            )];
        }

        return $out;
    }

    /**
     * A group's learned figures: LTV and its range, and with a cost, LTV:CAC,
     * payback, confidence, verdict and the cost ceiling.
     *
     * @param array<string, mixed> $model
     * @param array<string, mixed> $group
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    public static function figures(
        array $model,
        array $group,
        array $settings,
        int $months,
        ?float $spend,
        int $customers,
        int $trial,
        int $seed = 0
    ): array {
        $margin = (float) $settings['gross_margin'];
        $horizon = (int) $settings['horizon_months'];
        $window = (int) $settings['payback_window_months'];
        $target = (float) $settings['target_ltv_cac'];
        $cash = Projection::revenue($model, $group, $months);
        $accrual = Projection::revenue($model, $group, $months, true);
        $ltv = $margin * array_sum(array_slice($cash, 0, $horizon));
        $rng = new Rng(0x5EED ^ $seed);
        $drawsCash = Projection::draws($model, $group, $months, self::DRAWS, $rng);
        $drawsAccrual = Projection::draws($model, $group, $months, self::DRAWS, new Rng(0x5EED ^ $seed), true);
        $ltvDraws = [];
        $windowDraws = [];
        $value12 = [];
        $valueH = [];
        foreach ($drawsCash as $k => $d) {
            $ltvDraws[] = $margin * array_sum(array_slice($d, 0, $horizon));
            $windowDraws[] = $margin * array_sum(array_slice($drawsAccrual[$k], 0, $window));
            $value12[] = array_sum(array_slice($d, 0, 12));
            $valueH[] = array_sum(array_slice($d, 0, $horizon));
        }
        $out = [
            'ltv' => $ltv > 0 ? $ltv : null,
            'ltv_low' => self::quantile($ltvDraws, 0.1),
            'ltv_high' => self::quantile($ltvDraws, 0.9),
            'predicted_value' => [
                'horizon_months' => $horizon,
                'revenue' => round(array_sum(array_slice($cash, 0, $horizon)), 2),
                'revenue_low' => round(self::quantile($valueH, 0.1), 2),
                'revenue_high' => round(self::quantile($valueH, 0.9), 2),
                'revenue_12m' => round(array_sum(array_slice($cash, 0, 12)), 2),
                'revenue_12m_low' => round(self::quantile($value12, 0.1), 2),
                'revenue_12m_high' => round(self::quantile($value12, 0.9), 2),
                'sent' => false,
                'note' => 'What a new paying customer from it is predicted to bring in. Shown only: nothing is sent'
                    . ' anywhere.',
            ],
            'cac_ceiling' => null,
        ];
        $ceilingByLtv = $out['ltv_low'] / $target;
        $ceilingByWindow = self::quantile($windowDraws, 0.1);
        $ceiling = min($ceilingByLtv, $ceilingByWindow);
        $out['cac_ceiling'] = [
            'value' => round($ceiling, 2),
            'by_ltv_cac' => round($ceilingByLtv, 2),
            'by_payback' => round($ceilingByWindow, 2),
            'target_ltv_cac' => $target,
            'payback_window_months' => $window,
            'binding' => $ceilingByWindow < $ceilingByLtv ? 'payback' : 'ltv_cac',
            'cac' => null,
            'headroom' => null,
            'basis' => sprintf(
                'The lower of two, both from the cautious (10%%) end of the range: an LTV of %s divided by the'
                . ' target LTV:CAC of %s, and %s of gross profit within %d months.',
                number_format($out['ltv_low'], 2),
                rtrim(rtrim(number_format($target, 2), '0'), '.'),
                number_format($ceilingByWindow, 2),
                $window
            ),
        ];
        if ($spend === null || $customers <= 0 || $ltv <= 0) {
            return $out + array_fill_keys(['cac', 'cac_low', 'cac_high', 'ltv_cac', 'ltv_cac_low', 'ltv_cac_high',
                'payback_months', 'payback_low',
                'payback_high', 'cash_payback_months', 'profit_per_customer', 'confidence', 'verdict',
                'verdict_reason'], null);
        }
        // Customers on a trial now count at the share of the source's trials
        // that pay: the spend bought them too, and a young source's are most
        // of its own. Each draw takes a share from that share's spread.
        $conversion = $group['trial_conversion'];
        $pendingShare = static fn (float $c): float => self::pendingShare($model['trial_timing'], $group['pending_trials'], $c);
        $bought = $customers + $trial * $pendingShare($conversion['value']);
        $cac = $spend / $bought;
        $out['cac_ceiling']['cac'] = round($cac, 2);
        $out['cac_ceiling']['headroom'] = $ceiling > 0 ? round($ceiling / $cac - 1, 4) : null;
        $ratios = [];
        $paybacks = [];
        $costs = [];
        $costRng = new Rng(0xC0570 ^ $seed);
        $shares = $trial > 0 ? self::shareDraws($conversion['value'], $conversion['variance'], count($drawsAccrual), $costRng)
            : array_fill(0, count($drawsAccrual), 0.0);
        foreach ($drawsAccrual as $k => $d) {
            // The cost per customer: spend over a Gamma of the customers it bought.
            $n = $costRng->gamma($customers + $trial * ($trial > 0 ? $pendingShare($shares[$k]) : 0.0) + 0.5);
            $c = $spend / max($n, 1e-9);
            $costs[] = $c;
            $ratios[] = $ltvDraws[$k] / $c;
            $paybacks[] = self::paybackOf($d, $margin, $c) ?? INF;
        }
        $payback = self::paybackOf($accrual, $margin, $cac);
        $low = self::quantile($ratios, 0.1);
        $high = self::quantile($ratios, 0.9);
        $paybackHigh = self::quantile($paybacks, 0.9);
        $spread = $low > 0 ? $high / $low : null;
        [$verdict, $reason] = self::verdict($low, $high, is_finite($paybackHigh) ? $paybackHigh : null);

        return $out + [
            'cac' => $cac,
            'cac_low' => self::quantile($costs, 0.1),
            'cac_high' => self::quantile($costs, 0.9),
            'ltv_cac' => $ltv / $cac,
            'ltv_cac_low' => $low,
            'ltv_cac_high' => $high,
            'payback_months' => $payback,
            'payback_low' => is_finite(self::quantile($paybacks, 0.1)) ? self::quantile($paybacks, 0.1) : null,
            'payback_high' => is_finite($paybackHigh) ? $paybackHigh : null,
            'cash_payback_months' => self::paybackOf($cash, $margin, $cac),
            'profit_per_customer' => $ltv - $cac,
            'confidence' => $spread === null ? 'low'
                : ($spread <= self::HIGH_SPREAD ? 'high' : ($spread <= self::MEDIUM_SPREAD ? 'medium' : 'low')),
            'verdict' => $verdict,
            'verdict_reason' => $reason,
        ];
    }

    /**
     * The report's verdict rules on the learned range.
     *
     * @return array{0: string, 1: string}
     */
    public static function verdict(float $low, float $high, ?float $paybackHigh): array
    {
        if ($low >= PaybackReport::SCALE_LTV_CAC && $paybackHigh !== null
            && $paybackHigh <= PaybackReport::SCALE_PAYBACK_MONTHS) {
            return ['scale', 'Even at the cautious end it pays back within ' . (int) PaybackReport::SCALE_PAYBACK_MONTHS
                . ' months and returns at least ' . (int) PaybackReport::SCALE_LTV_CAC . ' times its cost.'];
        }
        if ($low >= 1) {
            return ['keep', 'Even at the cautious end a customer is worth more than they cost.'];
        }
        if ($high < 1) {
            return ['cut', 'Even at the hopeful end a customer is worth less than they cost.'];
        }

        return ['unsure', 'It could land either side of break-even. More of its customers\' months of payments,'
            . ' or more customers from it, would settle it.'];
    }

    /**
     * Months until cumulative gross profit reaches $cac, by linear
     * interpolation within the month; null if it never does within the curve.
     *
     * @param list<float> $revenue
     */
    public static function paybackOf(array $revenue, float $margin, float $cac): ?float
    {
        $cum = 0.0;
        foreach ($revenue as $t => $r) {
            $next = $cum + $margin * $r;
            if ($next >= $cac) {
                $part = $margin * $r > 0 ? ($cac - $cum) / ($margin * $r) : 0.0;

                return round($t + $part, 2);
            }
            $cum = $next;
        }

        return null;
    }

    /**
     * The share of trials running now that will pay, when $conversion of
     * all trials pay: a trial $a days in pays with conversion x S_paid(a)
     * over that and (1 - conversion) x S_unpaid(a), each S the share of
     * ended trials of its kind still running $a days in (a half added to
     * each count). A trial running longer than any ended trial of either
     * kind, or a source with none running in the model's history, takes
     * $conversion.
     *
     * @param array{paid: array{n: int, longer: list<int>}, unpaid: array{n: int, longer: list<int>}} $timing
     * @param array<int, int> $ages trials running now by days into them
     */
    public static function pendingShare(array $timing, array $ages, float $conversion): float
    {
        $total = array_sum($ages);
        if ($total === 0) {
            return $conversion;
        }
        $last = count($timing['paid']['longer']) - 1;
        $sum = 0.0;
        foreach ($ages as $age => $count) {
            $day = min($last, (int) $age);
            $paid = $timing['paid']['longer'][$day];
            $unpaid = $timing['unpaid']['longer'][$day];
            if ($paid + $unpaid === 0) {
                $sum += $count * $conversion;
                continue;
            }
            $p = $conversion * ($paid + 0.5) / ($timing['paid']['n'] + 1);
            $u = (1 - $conversion) * ($unpaid + 0.5) / ($timing['unpaid']['n'] + 1);
            $sum += $count * ($p + $u > 0 ? $p / ($p + $u) : $conversion);
        }

        return $sum / $total;
    }

    /**
     * $n draws of a share with mean $mean and variance $variance (a Beta),
     * or $mean each time where it does not vary.
     *
     * @return list<float>
     */
    public static function shareDraws(float $mean, float $variance, int $n, Rng $rng): array
    {
        if (!($variance > 0) || !($mean > 0) || !($mean < 1)) {
            return array_fill(0, $n, $mean);
        }
        // A Beta's variance is below mean (1 - mean); a wider spread is taken as nearly that.
        $concentration = max(0.5, $mean * (1 - $mean) / $variance - 1);
        $out = [];
        for ($k = 0; $k < $n; $k++) {
            $out[] = $rng->beta($mean * $concentration, (1 - $mean) * $concentration);
        }

        return $out;
    }

    /** @param list<float> $xs */
    public static function quantile(array $xs, float $p): float
    {
        sort($xs);
        $n = count($xs);
        if ($n === 0) {
            return 0.0;
        }
        $pos = $p * ($n - 1);
        $lo = (int) floor($pos);
        $hi = min($n - 1, $lo + 1);

        return $xs[$lo] + ($pos - $lo) * ($xs[$hi] - $xs[$lo]);
    }

    /**
     * A source's credibility in each part of the model: its weight, Z, k,
     * where the process variance came from, and its own and credible figures.
     *
     * @param array<string, mixed> $model
     * @return array<string, mixed>
     */
    private static function credibility(array $model, string $dim, int $id): array
    {
        $out = [];
        $labels = [
            'churn' => 'cancellations against expected (A/E), weighted by expected cancellations',
            'revenue' => 'first payment against the account\'s mean, one per subscription',
            'annual_share' => 'share of new subscribers on a yearly plan',
            'buyer_share' => 'share of new paying customers who buy without a subscription',
            'repeats' => 'repeat purchases against expected (A/E)',
            'buyer_first' => 'first purchase against the account\'s mean',
            'trial_conversion' => 'share of trials that paid, of those begun ' . History::TRIAL_RESOLVED_DAYS . ' or more days ago',
        ];
        foreach ($labels as $part => $label) {
            $est = $model['sources'][$dim][$part] ?? null;
            if ($est === null) {
                continue;
            }
            $g = $est['groups'][$id] ?? null;
            $out[$part] = [
                'measure' => $label,
                'own' => $g === null ? null : $g['own'],
                'credible' => $g === null ? $est['mean'] : $g['value'],
                'account' => round((float) $est['mean'], 6),
                'weight' => $g === null ? 0.0 : $g['weight'],
                'z' => $g === null ? 0.0 : $g['z'],
                'k' => $est['k'] === null ? null : round((float) $est['k'], 4),
                'basis' => $est['basis'],
            ];
        }

        return $out;
    }

    /**
     * A source launched into the account: what its figures take from the
     * account's past launches (YoungSources), and while it is young, the
     * label that says its figures are the account's.
     *
     * @param array<string, mixed> $group
     * @return ?array<string, mixed>
     */
    private static function youngOf(array $group): ?array
    {
        $y = $group['young'] ?? null;
        if ($y === null) {
            return null;
        }
        $label = null;
        if ($y['young']) {
            $label = $y['basis'] === 'launches'
                ? sprintf('Based on your account until this source\'s first weeks come in, moved by how your'
                    . ' %d earlier launches turned out against their first weeks.', $y['launches'])
                : 'Based on your account until this source\'s first weeks come in.';
        }

        return [
            'young' => $y['young'],
            'label' => $label,
            'age_days' => $y['age_days'],
            'basis' => $y['basis'],
            'launches' => $y['launches'],
            'shift' => round(exp($y['shift']) - 1, 4),
            'spread' => round($y['spread'], 4),
            'weight' => $y['weight'],
        ];
    }

    /**
     * What the first-week signals of a group's recent subscribers do to its
     * twelve-month survival against the account's.
     *
     * @param array<string, mixed> $model
     * @param array<string, mixed> $group
     * @return ?array<string, mixed>
     */
    private static function earlyOf(array $model, array $group): ?array
    {
        $subs = $model['subscriptions'] ?? null;
        if ($subs === null || $subs['early'] === null || $subs['early']['model'] === null) {
            return null;
        }
        $hazards = Projection::hazards($subs['curve'], 12, null);
        $own = EarlySignals::mixedSurvival($hazards, $group['mixture'], 12)[12];
        $acct = EarlySignals::mixedSurvival($hazards, $group['mixture_account'], 12)[12];

        return [
            'subscribers_read' => $group['mixture_subscribers'],
            'survival_12m_relative' => $acct > 0 ? round($own / $acct, 4) : null,
        ];
    }

    /**
     * The account-level account of what was learned, in plain words.
     *
     * @param array<string, mixed> $model
     * @return array<string, mixed>
     */
    public static function described(array $model): array
    {
        $subs = $model['subscriptions'];
        $curve = $subs['curve'] ?? null;
        $early = $subs['early'] ?? null;
        $credibility = [];
        foreach ($model['sources'] as $dim => $parts) {
            foreach ($parts as $part => $est) {
                if (is_array($est) && array_key_exists('k', $est)) {
                    $credibility[$dim][$part] = [
                        'k' => $est['k'] === null ? null : round((float) $est['k'], 4),
                        'basis' => $est['basis'],
                        'process_variance' => round((float) $est['process_variance'], 6),
                        'between_sources_variance' => round((float) $est['hypothetical_variance'], 6),
                        'sources' => count($est['groups']),
                    ];
                }
            }
        }
        $coefficients = null;
        if ($early !== null && $early['model'] !== null) {
            $coefficients = array_combine(
                EarlySignals::FEATURES,
                array_map(static fn (float $c): float => round($c, 4), array_slice($early['model']['coefficients'], 1))
            );
        }

        return [
            'data_through' => (int) $model['now'],
            'counts' => $model['counts'],
            'churn_model' => $curve === null ? null : [
                'chosen' => $curve['chosen'],
                'reason' => $curve['reason'],
                'scores' => $curve['scores'] ?? null,
                'sbg' => $curve['sbg'] === null ? null : [
                    'alpha' => round((float) $curve['sbg']['alpha'], 4),
                    'beta' => round((float) $curve['sbg']['beta'], 4),
                ],
                'constant_rate' => round((float) $curve['constant']['rate'], 6),
            ],
            'repeat_model' => $model['buyers'] === null ? null : [
                'chosen' => $model['buyers']['chosen'],
                'reason' => $model['buyers']['holdout']['reason'] ?? null,
                'buyers' => $model['buyers']['buyers'],
            ],
            'credibility' => $credibility,
            'early_signals' => $early === null ? null : [
                'signals' => EarlySignals::FEATURES,
                'lambda' => $early['lambda'],
                'coefficients' => $coefficients,
                'reason' => $early['reason'],
                'cancellations' => $early['events'],
            ],
            'backtest' => $model['backtest'],
            'bias_correction' => $model['bias'] === null ? null : [
                'factor' => round((float) $model['bias']['factor'], 4),
                'z' => round((float) $model['bias']['z'], 4),
                'points' => $model['bias']['points'],
            ],
            'range_calibration' => $model['calibration'],
            'prior' => $model['prior'],
            'shared_benchmark' => PaybackBenchmarkPrior::described($model['prior']),
            'input_checks' => $model['input_checks'],
            'caveats' => self::caveats(),
        ];
    }

    /**
     * What the model leaves to the inputs as they are, said once with the
     * model.
     *
     * @return list<array{code: string, label: string, text: string}>
     */
    public static function caveats(): array
    {
        return [
            ['code' => 'plan_mix', 'label' => 'Plan mix', 'text' => sprintf(
                'Each source\'s split between monthly plans, yearly plans and one-time buyers is read from its new'
                . ' customers of the last %d months, and its first weeks from those of the last %d days. A change'
                . ' of plans or prices since shows only as far as those customers carry it, and a source that'
                . ' changes its mix is forecast on the mix it had.',
                PaybackLearner::SHARE_MONTHS,
                PaybackLearner::WINDOW_DAYS
            )],
            ['code' => 'refunds', 'label' => 'Refunds', 'text' => 'A subscription\'s refunds and chargebacks come'
                . ' off its revenue in the month they land, and a refund in the first week is read as a sign the'
                . ' customer will leave sooner; a one-time buyer\'s come off as a share of what they were billed.'
                . ' A subscriber\'s one-time purchases and refunds not tied to a subscription are left out, and'
                . ' refunds that were never imported cannot be seen.'],
        ];
    }
}
