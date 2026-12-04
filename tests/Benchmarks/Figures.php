<?php

declare(strict_types=1);

namespace Tests\Benchmarks;

/** Valid month figures for each definition, as a source answers them. */
final class Figures
{
    /** @return array<string, mixed> */
    public static function fatigue(): array
    {
        return [
            'source_type' => 'social',
            'spend' => 12345.67,
            'ads_with_spend' => 31,
            'wear_by_age' => [
                '0-6' => ['median_weekly_change' => 0.0234, 'iqr' => 0.31],
                '7-13' => ['median_weekly_change' => -0.0712, 'iqr' => 0.4],
                '14-27' => null,
                '28-55' => null,
                '56+' => null,
            ],
            'weekday_ratio' => [1.02, 1.01, 0.98, 0.97, 1.0, 1.03, 0.99],
            'flags_graded' => 12,
            'flag_precision' => 0.6612,
        ];
    }

    /** @return array<string, mixed> */
    public static function payback(): array
    {
        return [
            'source_type' => 'search',
            'monthly_revenue_per_customer' => 49.99,
            'paying_customers' => 240,
            'churn_by_tenure' => ['1' => 0.1234, '2' => 0.08, '3' => 0.0612, '4-6' => 0.05, '7-12' => null, '13-24' => null],
            'kept_ratio' => ['3' => 0.82, '6' => 0.7, '12' => null],
            'annual_share' => 0.13,
            'backtest_bias' => -0.12,
        ];
    }
}
