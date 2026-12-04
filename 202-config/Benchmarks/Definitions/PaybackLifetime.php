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
use Prosper202\Benchmarks\ValueRefused;

/**
 * payback.lifetime v1: how paying customers churn by month of tenure and how
 * much revenue a starting customer still brings in month 12, over the
 * trailing 12 months.
 *
 * Source figures (exact; bucketed here, never sent as they are):
 *   source_type                   string, SourceType::ALL: the largest by new customers
 *   monthly_revenue_per_customer  revenue per paying customer per month, account currency
 *   churn                         {"1"|"2-3"|"4-12": null | monthly churn rate at that month of tenure}
 *   revenue_kept_12               null | month-12 revenue per starting customer over month-1's
 *   paying_customers              gate, never sent: paying customers who started in the window (minimum 20)
 *   days_of_data                  gate, never sent (ContributionSource::MINIMUM_DAYS)
 */
final class PaybackLifetime implements Definition
{
    public const TOOL = 'payback.lifetime';
    public const MINIMUM_CUSTOMERS = 20;
    public const TENURES = ['1', '2-3', '4-12'];
    public const CHURN_MAX = 0.60;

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
        return 'Sends, once each half-year, the share of paying customers who leave in their first month, in'
            . ' months 2 and 3, and in months 4 to 12, rounded to whole points, and how much a starting'
            . ' customer still brings in month 12 compared with month 1, rounded to steps of 5 points, over your'
            . ' last 12 months, with the kind of traffic most new customers came from and your monthly price as'
            . ' a broad range. Your revenue, your customers and their details are not sent. You get back the same'
            . ' figures for businesses like yours, which the payback tool can use as a starting point while your'
            . ' own customers are few or new.';
    }

    public function groupFields(): array
    {
        return [
            new Field('source_type', 'source_type', new Choice(SourceType::ALL), 'The kind of traffic most new customers came from'),
            new Field('price_band', 'monthly_revenue_per_customer', new Band(['<50' => 0, '50-200' => 50, '200+' => 200], Band::PRICE),
                'Monthly revenue per paying customer, as a range (in your own currency, not converted)'),
        ];
    }

    public function fields(): array
    {
        return [
            new Field('churn', 'churn', new Keyed(array_fill_keys(self::TENURES, new Nullable(new Grid(0.01, 0.0, self::CHURN_MAX)))),
                'By month of tenure: the share of paying customers who leave in a month (0.08 is 8%; empty where too few customers reached it)'),
            new Field('revenue_kept_12', 'revenue_kept_12', new Nullable(new Grid(0.05, 0.0, 3.0)),
                'Revenue per starting customer in month 12, compared with month 1 (0.60 is 60%; empty where not measured)'),
        ];
    }

    public function gates(): array
    {
        return ['paying_customers'];
    }

    public function meetsMinimum(array $figures): bool
    {
        return is_int($figures['paying_customers'] ?? null) && $figures['paying_customers'] >= self::MINIMUM_CUSTOMERS;
    }

    public function minimumSentence(): string
    {
        return 'needs at least ' . self::MINIMUM_CUSTOMERS . ' paying customers who started in the last 12 months';
    }

    public function refuseImpossible(array $values): void
    {
        if ($values['revenue_kept_12'] === null && array_filter($values['churn'], static fn ($c): bool => $c !== null) === []) {
            throw new ValueRefused('revenue_kept_12', 'and every churn value are empty, so there is nothing to send');
        }
        if ($values['churn']['1'] !== null && $values['churn']['1'] >= self::CHURN_MAX && $values['revenue_kept_12'] !== null && $values['revenue_kept_12'] > 1.0) {
            throw new ValueRefused('revenue_kept_12', 'cannot be above 1 when ' . self::CHURN_MAX . ' or more of customers leave in their first month');
        }
    }
}
