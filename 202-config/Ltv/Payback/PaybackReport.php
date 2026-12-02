<?php

declare(strict_types=1);

namespace Prosper202\Ltv\Payback;

/**
 * Payback months and LTV:CAC per traffic source, from what PaybackMeasures
 * reads and the reports' spend: each source's acquisition cost is its spend
 * in the window over the customers it brought in the window, judged against
 * the revenue per account, churn and expansion of its customers.
 *
 * A source with fewer than MIN_PAYING_CUSTOMERS paying customers is judged on
 * the account's revenue per account, churn and expansion (basis `account`),
 * with its own acquisition cost: twenty is where GET /ltv/predict stops
 * reading a cohort on its own, and a churn rate from a handful of
 * subscriptions says more about the handful than the source.
 *
 * The account's own figure (`total`) takes every new customer and every
 * cost the reports know of: `paid` is the spend over the customers whose
 * source spent, `blended` adds other_spend (what no click carries: salaries,
 * tools) over every new customer, tracked or not.
 */
final class PaybackReport
{
    public const int MIN_PAYING_CUSTOMERS = 20;

    /**
     * @param list<array{id: int, name: string, cost: float}> $spend the reports' cost per source in the window
     * @param float $totalSpend the reports' cost in the window, sources or none
     * @param list<array{id: ?int, name: ?string, new_customers: int}> $newCustomers
     * @param list<array<string, mixed>> $subscriptions PaybackMeasures::subscriptions()
     * @param list<array<string, mixed>> $movement PaybackMeasures::revenueMovement()['rows']
     * @param array{gross_margin: float, annual_discount: float, horizon_months: int, other_spend: float} $settings
     * @return array{rows: list<array<string, mixed>>, total: array<string, mixed>}
     */
    public static function build(
        array $spend,
        float $totalSpend,
        array $newCustomers,
        array $subscriptions,
        array $movement,
        array $settings
    ): array {
        $sources = [];
        $named = static function (array &$sources, ?int $id, ?string $name): void {
            if ($id !== null && !isset($sources[$id])) {
                $sources[$id] = ['id' => $id, 'name' => $name, 'spend' => 0.0, 'new_customers' => 0];
            }
        };
        foreach ($spend as $row) {
            if ($row['cost'] > 0) {
                $named($sources, $row['id'], $row['name']);
                $sources[$row['id']]['spend'] = $row['cost'];
            }
        }
        $untracked = 0;
        $allNew = 0;
        foreach ($newCustomers as $row) {
            $allNew += $row['new_customers'];
            if ($row['id'] === null) {
                $untracked += $row['new_customers'];
                continue;
            }
            $named($sources, $row['id'], $row['name']);
            $sources[$row['id']]['new_customers'] = $row['new_customers'];
        }

        $subsById = self::byId($subscriptions);
        $moveById = self::byId($movement);
        $account = ['basis' => 'account'] + self::measured(self::summed($subscriptions), self::summed($movement));

        $rows = [];
        $paidCustomers = 0;
        $sourcedSpend = 0.0;
        foreach ($sources as $id => $source) {
            $sourcedSpend += $source['spend'];
            if ($source['spend'] > 0) {
                $paidCustomers += $source['new_customers'];
            }
            $own = self::measured($subsById[$id] ?? null, $moveById[$id] ?? null);
            $measured = $own;
            if ($own['paying_customers'] < self::MIN_PAYING_CUSTOMERS) {
                $measured = ['paying_customers' => $own['paying_customers']] + $account;
                $measured['basis'] = 'account';
                $measured['basis_reason'] = $own['paying_customers'] . ' paying customers (fewer than '
                    . self::MIN_PAYING_CUSTOMERS . '), so the account\'s rates stand in for the source\'s';
            }
            $model = PaybackEngine::calc(self::inputs($measured, $settings) + [
                'paid_spend' => $source['spend'],
                'paid_customers' => (float) $source['new_customers'],
            ]);
            $rows[] = [
                'id' => $source['id'],
                'name' => $source['name'],
                'spend' => $source['spend'],
                'new_customers' => $source['new_customers'],
            ] + self::verdict($model, 'paid') + ['measured' => $measured];
        }
        usort($rows, static fn (array $a, array $b): int => [$b['spend'], $b['new_customers'], $a['id']]
            <=> [$a['spend'], $a['new_customers'], $b['id']]);

        $model = PaybackEngine::calc(self::inputs($account, $settings) + [
            'paid_spend' => $totalSpend,
            'paid_customers' => (float) $paidCustomers,
            'all_customers' => (float) $allNew,
            'other_spend' => $settings['other_spend'],
        ]);
        $total = [
            'spend' => $totalSpend,
            'other_spend' => $settings['other_spend'],
            'unattributed_spend' => max(0.0, round($totalSpend - $sourcedSpend, 5)),
            'new_customers' => $allNew,
            'paid_customers' => $paidCustomers,
            'untracked_new_customers' => $untracked,
            'measured' => $account,
        ];
        if (isset($model['problems'])) {
            $total += ['paid' => null, 'blended' => null, 'main' => null, 'problems' => $model['problems']];
        } else {
            $total += array_intersect_key($model, array_flip([
                'paid', 'blended', 'main', 'ltv', 'ltv_formula', 'lifetime_months', 'gross_profit_per_month',
                'gross_revenue_churn', 'revenue_retained_per_month', 'net_revenue_retention_12m',
                'levers', 'curve', 'notes',
            ]));
        }

        return ['rows' => $rows, 'total' => $total];
    }

    /**
     * A source's figures from its subscriptions and revenue movement (null:
     * none), each rate null when there is nothing to measure it on.
     *
     * @param ?array<string, mixed> $subs
     * @param ?array<string, mixed> $move
     * @return array{paying_customers: int, arpa: ?float, logo_churn: ?float, revenue_churn: ?float,
     *     expansion: ?float, annual_share: ?float, basis: string, basis_reason: ?string}
     */
    public static function measured(?array $subs, ?array $move): array
    {
        $paying = (int) ($subs['paying_customers'] ?? 0);
        $active = (int) ($subs['active'] ?? 0);
        $canceled = (int) ($subs['canceled_in_window'] ?? 0);
        $atRisk = $active + $canceled;
        $starting = (float) ($move['starting'] ?? 0.0);
        $months = PaybackMeasures::CHURN_WINDOW_DAYS / 30;

        return [
            'paying_customers' => $paying,
            'arpa' => $paying > 0 ? (float) $subs['mrr'] / $paying : null,
            // GET /ltv/mrr's churn: cancellations in the window, a month's
            // worth, over those who were subscribed at some point in it.
            'logo_churn' => $atRisk > 0 ? ($canceled / $months) / $atRisk : null,
            'revenue_churn' => $starting > 0
                ? ((float) $move['lost'] + (float) $move['contraction']) / $starting : null,
            'expansion' => $starting > 0 ? (float) $move['expansion'] / $starting : null,
            'annual_share' => $active > 0 ? (int) $subs['active_annual'] / $active : null,
            'basis' => 'source',
            'basis_reason' => null,
        ];
    }

    /**
     * @param array<string, mixed> $measured
     * @param array{gross_margin: float, annual_discount: float, horizon_months: int, other_spend: float} $settings
     * @return array<string, ?float>
     */
    private static function inputs(array $measured, array $settings): array
    {
        return [
            'arpa' => $measured['arpa'],
            'gross_margin' => $settings['gross_margin'],
            'logo_churn' => $measured['logo_churn'],
            'revenue_churn' => $measured['revenue_churn'],
            'expansion' => $measured['expansion'],
            'annual_share' => $measured['annual_share'],
            'annual_discount' => $settings['annual_discount'],
            'horizon_months' => (float) $settings['horizon_months'],
        ];
    }

    /**
     * A source row's verdict: the paid figures, or nulls and what stopped them.
     *
     * @param array<string, mixed> $model
     * @return array<string, mixed>
     */
    private static function verdict(array $model, string $view): array
    {
        $keys = ['cac', 'payback_months', 'cash_payback_months', 'simple_payback_months', 'ltv', 'ltv_cac',
            'profit_per_customer', 'payback_mark', 'ltv_cac_mark', 'net_revenue_retention_12m'];
        if (isset($model['problems'])) {
            return array_fill_keys($keys, null) + ['levers' => null, 'problems' => $model['problems']];
        }
        $judged = $model[$view];

        return [
            'cac' => $judged['cac'],
            'payback_months' => $judged['payback_months'],
            'cash_payback_months' => $judged['cash_payback_months'],
            'simple_payback_months' => $judged['simple_payback_months'],
            'ltv' => $model['ltv'],
            'ltv_cac' => $judged['ltv_cac'],
            'profit_per_customer' => $judged['profit_per_customer'],
            'payback_mark' => $judged['payback_mark'],
            'ltv_cac_mark' => $judged['ltv_cac_mark'],
            'net_revenue_retention_12m' => $model['net_revenue_retention_12m'],
            'levers' => $model['levers'],
            'problems' => null,
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private static function byId(array $rows): array
    {
        $byId = [];
        foreach ($rows as $row) {
            if ($row['id'] !== null) {
                $byId[$row['id']] = $row;
            }
        }

        return $byId;
    }

    /**
     * Every row's counts and sums added: the account's, since every customer
     * is in one row (the null-id row holds those with no source).
     *
     * @param list<array<string, mixed>> $rows
     * @return array<string, int|float>
     */
    private static function summed(array $rows): array
    {
        $sum = [];
        foreach ($rows as $row) {
            foreach ($row as $key => $value) {
                if ($key !== 'id' && (is_int($value) || is_float($value))) {
                    $sum[$key] = ($sum[$key] ?? 0) + $value;
                }
            }
        }

        return $sum;
    }
}
