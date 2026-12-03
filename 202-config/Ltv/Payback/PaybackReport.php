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
     * The most a year of revenue retention the model is given: 120%, what
     * the best subscription businesses keep up year after year. A month-on-month figure is
     * compounded over the whole horizon, so one large upgrade in a short
     * history (a $10 plan moved to $5,000) would otherwise make a lifetime
     * value of billions; expansion past it is cut back, and said so.
     */
    public const float MAX_NET_RETENTION_12M = 1.2;

    /**
     * @param list<array{id: int, name: string, cost: float}> $spend the reports' cost per source in the window
     * @param float $totalSpend the reports' cost in the window, sources or none
     * @param list<array{id: ?int, name: ?string, new_customers: int}> $newCustomers
     * @param list<array<string, mixed>> $subscriptions PaybackMeasures::subscriptions()
     * @param list<array<string, mixed>> $movement PaybackMeasures::revenueMovement()['rows']
     * @param array{gross_margin: float, annual_discount: float, horizon_months: int, other_spend: float,
     *     currency?: string} $settings
     * @param int $offset the first row to work out, in the rows' order (spend, then new customers)
     * @param ?int $take how many rows to work out from $offset (null: every one). Only these get a
     *     model: the total needs every source's spend and customers, not every source's model, and an
     *     account with tens of thousands of sources would not fit a request's memory otherwise.
     * @return array{rows: list<array<string, mixed>>, total: array<string, mixed>}
     */
    public static function build(
        array $spend,
        float $totalSpend,
        array $newCustomers,
        array $subscriptions,
        array $movement,
        array $settings,
        int $offset = 0,
        ?int $take = null
    ): array {
        if ($offset < 0 || ($take !== null && $take < 0)) {
            throw new \LogicException('PaybackReport: offset and take are counts');
        }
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
        if ($account['paying_customers'] < self::MIN_PAYING_CUSTOMERS) {
            $account['basis_reason'] = 'The account has ' . self::customers($account['paying_customers'])
                . ' (fewer than ' . self::MIN_PAYING_CUSTOMERS . '), so its churn and expansion are measured on'
                . ' too few to rely on' . ($account['canceled_in_window'] === 0 ? ', and no cancellation yet' : '')
                . ': lifetime value and LTV:CAC are estimates until more customers have paid for longer.';
        }
        $currency = $settings['currency'] ?? null;

        $paidCustomers = 0;
        $sourcedSpend = 0.0;
        foreach ($sources as $source) {
            $sourcedSpend += $source['spend'];
            if ($source['spend'] > 0) {
                $paidCustomers += $source['new_customers'];
            }
        }
        $sources = array_values($sources);
        usort($sources, static fn (array $a, array $b): int => [$b['spend'], $b['new_customers'], $a['id']]
            <=> [$a['spend'], $a['new_customers'], $b['id']]);

        $rows = [];
        foreach (array_slice($sources, $offset, $take) as $source) {
            $id = $source['id'];
            $own = self::measured($subsById[$id] ?? null, $moveById[$id] ?? null);
            $measured = $own;
            if ($own['paying_customers'] < self::MIN_PAYING_CUSTOMERS) {
                $measured = [
                    'paying_customers' => $own['paying_customers'],
                    'other_currency_active' => $own['other_currency_active'],
                ] + $account;
                $measured['basis'] = 'account';
                $measured['basis_reason'] = self::customers($own['paying_customers']) . ' (fewer than '
                    . self::MIN_PAYING_CUSTOMERS . '), so the account\'s rates stand in for the source\'s'
                    . ($account['basis_reason'] === null ? '' : '. ' . $account['basis_reason']);
            }
            $model = self::explained(PaybackEngine::calc(self::inputs($measured, $settings) + [
                'paid_spend' => $source['spend'],
                'paid_customers' => (float) $source['new_customers'],
            ]), $measured, $currency);
            $rows[] = [
                'id' => $source['id'],
                'name' => $source['name'],
                'spend' => $source['spend'],
                'new_customers' => $source['new_customers'],
            ] + self::verdict($model, 'paid') + ['measured' => $measured];
        }

        $model = self::explained(PaybackEngine::calc(self::inputs($account, $settings) + [
            'paid_spend' => $totalSpend,
            'paid_customers' => (float) $paidCustomers,
            'all_customers' => (float) $allNew,
            'other_spend' => $settings['other_spend'],
        ]), $account, $currency);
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
     * `expansion` is what the model is given: the measured figure
     * (`expansion_measured`), cut back where it would retain more than
     * MAX_NET_RETENTION_12M of a year's revenue (`expansion_capped`).
     *
     * @return array{paying_customers: int, arpa: ?float, logo_churn: ?float, revenue_churn: ?float,
     *     expansion: ?float, expansion_measured: ?float, expansion_capped: bool, annual_share: ?float,
     *     canceled_in_window: int, other_currency_active: int, basis: string, basis_reason: ?string}
     */
    public static function measured(?array $subs, ?array $move): array
    {
        $paying = (int) ($subs['paying_customers'] ?? 0);
        $active = (int) ($subs['active'] ?? 0);
        $canceled = (int) ($subs['canceled_in_window'] ?? 0);
        $atRisk = $active + $canceled;
        $starting = (float) ($move['starting'] ?? 0.0);
        $months = PaybackMeasures::CHURN_WINDOW_DAYS / 30;
        // GET /ltv/mrr's churn: cancellations in the window, a month's
        // worth, over those who were subscribed at some point in it.
        $logo = $atRisk > 0 ? ($canceled / $months) / $atRisk : null;
        $revenueChurn = $starting > 0 ? ((float) $move['lost'] + (float) $move['contraction']) / $starting : null;
        $expansion = $starting > 0 ? (float) $move['expansion'] / $starting : null;
        $used = $expansion;
        $gross = $revenueChurn ?? $logo;
        if ($expansion !== null && $gross !== null) {
            $most = max(0.0, self::MAX_NET_RETENTION_12M ** (1 / 12) - 1 + $gross);
            $used = min($expansion, $most);
        }

        return [
            'paying_customers' => $paying,
            'arpa' => $paying > 0 ? (float) $subs['mrr'] / $paying : null,
            'logo_churn' => $logo,
            'revenue_churn' => $revenueChurn,
            'expansion' => $used,
            'expansion_measured' => $expansion,
            'expansion_capped' => $used !== $expansion,
            'annual_share' => $active > 0 ? (int) $subs['active_annual'] / $active : null,
            'canceled_in_window' => $canceled,
            'other_currency_active' => (int) ($subs['other_currency_active'] ?? 0),
            'basis' => 'source',
            'basis_reason' => null,
        ];
    }

    private static function customers(int $n): string
    {
        return $n . ($n === 1 ? ' paying customer' : ' paying customers');
    }

    /**
     * The engine's problems are worded for a form someone fills in; where a
     * measured figure caused one, say what in the data did.
     *
     * @param array<string, mixed> $model
     * @param array<string, mixed> $measured
     * @return array<string, mixed>
     */
    private static function explained(array $model, array $measured, ?string $currency): array
    {
        if (!isset($model['problems'])) {
            return $model;
        }
        $other = (int) $measured['other_currency_active'];
        if (isset($model['problems']['arpa']) && $measured['paying_customers'] === 0) {
            $in = $currency === null ? 'the account\'s currency' : $currency;
            $model['problems']['arpa'] = $other > 0
                ? "No active subscription bills in $in, the account's currency; $other bill in another currency"
                    . ' and are not counted, since their revenue cannot be added to it.'
                : "No subscription in $in is active, so there is no revenue per account to measure.";
        }
        if (isset($model['problems']['revenue_churn']) && $measured['revenue_churn'] !== null) {
            $model['problems']['revenue_churn'] = 'In the last ' . PaybackMeasures::REVENUE_MONTHS
                . ' complete months every customer who paid in one month paid nothing the next, so there'
                . ' is no lifetime to measure.';
        }
        if (isset($model['problems']['logo_churn']) && $measured['logo_churn'] === null) {
            $model['problems']['logo_churn'] = 'No subscription was active or canceled in the last '
                . PaybackMeasures::CHURN_WINDOW_DAYS . ' days, so there is no churn to measure.';
        }

        return $model;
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
