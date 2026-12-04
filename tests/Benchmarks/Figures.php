<?php

declare(strict_types=1);

namespace Tests\Benchmarks;

/** Valid window figures for each definition, as a source answers them. */
final class Figures
{
    /** @return array<string, mixed> */
    public static function fatigue(): array
    {
        return [
            'source_type' => 'social',
            'wear_by_age' => ['0-13' => 0.0234, '14-41' => -0.0712, '42+' => null],
            'ads_with_spend' => 31,
            'days_of_data' => 365,
        ];
    }

    /** @return array<string, mixed> */
    public static function payback(): array
    {
        return [
            'source_type' => 'search',
            'monthly_revenue_per_customer' => 49.99,
            'churn' => ['1' => 0.1234, '2-3' => 0.0812, '4-12' => null],
            'revenue_kept_12' => 0.62,
            'paying_customers' => 240,
            'days_of_data' => 200,
        ];
    }
}
