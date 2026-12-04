<?php

declare(strict_types=1);

namespace Prosper202\Benchmarks\Definitions;

use Prosper202\Benchmarks\Definition;
use Prosper202\Benchmarks\Field;
use Prosper202\Benchmarks\Rule\Band;
use Prosper202\Benchmarks\Rule\Choice;
use Prosper202\Benchmarks\Rule\Grid;
use Prosper202\Benchmarks\Rule\Keyed;
use Prosper202\Benchmarks\Rule\Nullable;
use Prosper202\Benchmarks\Rule\NullAs;
use Prosper202\Benchmarks\ValueRefused;

/**
 * payback.lifetime v1: how paying customers churn by month of tenure, how
 * much revenue a starting customer still brings after 3, 6 and 12 months,
 * and how far the tool's earlier forecasts were off.
 *
 * Source figures (exact; bucketed here, never sent as they are):
 *   source_type                   string, SourceType::ALL
 *   monthly_revenue_per_customer  revenue per paying customer per month, account currency
 *   paying_customers              paying customers who started in the last 24 months (minimum 20)
 *   churn_by_tenure               {"1"|"2"|"3"|"4-6"|"7-12"|"13-24": null|monthly churn}
 *   kept_ratio                    {"3"|"6"|"12": null|ratio to month-1 revenue per starting customer}
 *   annual_share                  share of customers on yearly plans
 *   backtest_bias                 relative bias of last year's forecast (-0.12 = 12% under); null when not measured
 */
final class PaybackLifetime implements Definition
{
    public const TOOL = 'payback.lifetime';
    public const MINIMUM_CUSTOMERS = 20;
    public const TENURES = ['1', '2', '3', '4-6', '7-12', '13-24'];
    public const KEPT = ['3', '6', '12'];

    public function tool(): string
    {
        return self::TOOL;
    }

    public function version(): int
    {
        return 1;
    }

    public function title(): string
    {
        return 'Customer payback';
    }

    public function explanation(): string
    {
        return 'Sends, once a month, the share of paying customers who leave in each month of their tenure, how'
            . ' much of their first month\'s revenue they still bring after 3, 6 and 12 months, the share on'
            . ' yearly plans and how far earlier forecasts were off, with your price and number of customers only'
            . ' as broad ranges. You get back the same figures for businesses like yours, which the payback tool'
            . ' can use as a starting point while your own customers are few or new.';
    }

    public function fields(): array
    {
        $churn = new Nullable(new Grid(0.005, 0.0, 1.0));
        $kept = new Nullable(new Grid(0.01, 0.0, 5.0));

        return [
            new Field('source_type', 'source_type', new Choice(SourceType::ALL), 'The kind of traffic most customers came from'),
            new Field('price_band', 'monthly_revenue_per_customer', new Band(['<20' => 0, '20-50' => 20, '50-150' => 50, '150-500' => 150, '500+' => 500], Band::MONEY), 'Monthly revenue per paying customer, as a range (your currency, not converted)'),
            new Field('customers_band', 'paying_customers', new Band(['20-49' => 20, '50-199' => 50, '200-999' => 200, '1000+' => 1000], Band::COUNT), 'Paying customers who started in the last 24 months, as a range'),
            new Field('churn_by_tenure', 'churn_by_tenure', new Keyed(array_fill_keys(self::TENURES, $churn), true), 'By month of tenure: the share of customers who leave that month (empty where too few reached it)'),
            new Field('revenue_kept', 'kept_ratio', new Keyed(array_fill_keys(self::KEPT, $kept)), 'Revenue per starting customer after 3, 6 and 12 months, compared with the first month'),
            new Field('annual_share', 'annual_share', new Grid(0.05, 0.0, 1.0), 'The share of customers on yearly plans'),
            new Field('backtest_bias_band', 'backtest_bias', new NullAs('none', new Band(['<-20%' => -INF, '-20..-5%' => -0.20, '-5..5%' => -0.05, '5..20%' => 0.05, '>20%' => 0.20], Band::RATIO)), 'How far last year\'s forecast was off, as a range ("none" when not measured yet)'),
        ];
    }

    public function meetsMinimum(array $figures): bool
    {
        return is_int($figures['paying_customers'] ?? null) && $figures['paying_customers'] >= self::MINIMUM_CUSTOMERS;
    }

    public function minimumSentence(): string
    {
        return 'needs at least ' . self::MINIMUM_CUSTOMERS . ' paying customers who started in the last 24 months';
    }

    public function refuseImpossible(array $values): void
    {
        if ($values['churn_by_tenure']['1'] === 1.0) {
            foreach ($values['revenue_kept'] as $key => $kept) {
                if ($kept !== null) {
                    throw new ValueRefused('revenue_kept.' . $key, 'cannot be given when every customer left in their first month');
                }
            }
        }
    }
}
