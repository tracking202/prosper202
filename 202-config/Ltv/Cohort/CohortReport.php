<?php

declare(strict_types=1);

namespace Prosper202\Ltv\Cohort;

/**
 * Retention and lifetime value by monthly cohort, from what CohortMeasures
 * reads: each cohort's customers still active month by month, the curve
 * fitted to them (CohortCurves) and extended to 36 months, and what a
 * starting customer is worth over 12, 24 and 36 months.
 *
 * A cohort is observed through the last complete month: the month in
 * progress would read as churn for every customer who has not paid in it yet.
 * Lifetime value is months active times the revenue per active customer-month
 * over the last ARPA_MONTHS complete months (all revenue in the account's
 * currency, refunds subtracted, over the customers active in those months),
 * times the gross margin when one is given, discounted at the yearly rate.
 * Figures are rounded for reading: fractions to 4 places, months and money
 * to 2.
 *
 * One bar, MIN_CUSTOMERS, says when customers are too few to read much into.
 * A cohort that started with fewer is marked and given no projection of its
 * own (its observed months are still shown), and is left out of the trend,
 * the spread and the recent cohorts. Read by traffic source, each source's
 * cohorts get their own all-cohort curve and revenue; a source with fewer
 * customers is marked, since a curve from a handful says more about the
 * handful.
 */
final class CohortReport
{
    /** Complete months the revenue per active customer-month is measured over. */
    public const int ARPA_MONTHS = 12;

    /** Below this a cohort or a source is marked as resting on few customers. */
    public const int MIN_CUSTOMERS = 30;

    /** Below this a source's curve is marked as resting on few customers. */
    public const int MIN_SOURCE_CUSTOMERS = self::MIN_CUSTOMERS;

    /** Months whose fitted retention each row states. */
    public const array MILESTONES = [1, 3, 6, 12, 24, 36];

    /**
     * Cohorts for one set of rows (all of them, or one source's), each with
     * counts and revenue for months 0..T, T running to the last complete month.
     *
     * @param list<array{cohort: int, last: int, customers: int}> $customers
     * @param list<array{cohort: int, month: int, revenue: float, other_currency: int}> $revenue
     * @return array{cohorts: list<array{key: int, counts: list<int>, revenue: list<float>}>, other_currency: int}
     */
    public static function cohorts(array $customers, array $revenue, int $firstKey, int $lastKey): array
    {
        $byKey = [];
        foreach ($customers as $row) {
            self::addCustomers($byKey, $row, $firstKey, $lastKey);
        }
        $other = 0;
        foreach ($revenue as $row) {
            $other += self::addRevenue($byKey, $row, $lastKey);
        }

        return self::built($byKey, $other);
    }

    /**
     * cohorts() a row at a time: every customers row first, then revenue,
     * then built().
     *
     * @param array<int, array{key: int, counts: list<int>, revenue: list<float>}> $byKey
     * @param array{cohort: int, last: int, customers: int} $row
     */
    public static function addCustomers(array &$byKey, array $row, int $firstKey, int $lastKey): void
    {
        $key = $row['cohort'];
        if ($key < $firstKey || $key > $lastKey) {
            return;
        }
        $span = $lastKey - $key;
        $byKey[$key] ??= ['key' => $key, 'counts' => array_fill(0, $span + 1, 0), 'revenue' => array_fill(0, $span + 1, 0.0)];
        $through = min($span, max(0, $row['last'] - $key));
        for ($k = 0; $k <= $through; $k++) {
            $byKey[$key]['counts'][$k] += $row['customers'];
        }
    }

    /**
     * @param array<int, array{key: int, counts: list<int>, revenue: list<float>}> $byKey
     * @param array{cohort: int, month: int, revenue: float, other_currency: int} $row
     * @return int the row's events in another currency
     */
    public static function addRevenue(array &$byKey, array $row, int $lastKey): int
    {
        $key = $row['cohort'];
        if (isset($byKey[$key])) {
            $k = max(0, $row['month'] - $key);
            if ($k <= $lastKey - $key) {
                $byKey[$key]['revenue'][$k] += $row['revenue'];
            }
        }

        return $row['other_currency'];
    }

    /**
     * @param array<int, array{key: int, counts: list<int>, revenue: list<float>}> $byKey
     * @return array{cohorts: list<array{key: int, counts: list<int>, revenue: list<float>}>, other_currency: int}
     */
    public static function built(array $byKey, int $otherCurrency): array
    {
        ksort($byKey);

        return ['cohorts' => array_values($byKey), 'other_currency' => $otherCurrency];
    }

    /**
     * Revenue per active customer-month over the last ARPA_MONTHS complete
     * months; null with no active customer-month or no revenue in them.
     *
     * @param list<array{key: int, counts: list<int>, revenue: list<float>}> $cohorts
     */
    public static function arpa(array $cohorts, int $lastKey): ?float
    {
        $revenue = 0.0;
        $months = 0;
        foreach ($cohorts as $c) {
            foreach ($c['counts'] as $k => $count) {
                if ($c['key'] + $k > $lastKey - self::ARPA_MONTHS) {
                    $months += $count;
                    $revenue += $c['revenue'][$k];
                }
            }
        }

        return $months > 0 && $revenue > 0 ? $revenue / $months : null;
    }

    /**
     * The account's answer: every cohort's row and the all-cohort summary.
     *
     * @param list<array{key: int, counts: list<int>, revenue: list<float>}> $cohorts
     * @param array{gross_margin: float, discount_rate: float} $settings
     * @return array{rows: list<array<string, mixed>>, total: array<string, mixed>}
     */
    public static function account(array $cohorts, int $lastKey, int $otherCurrency, array $settings): array
    {
        $arpa = self::arpa($cohorts, $lastKey);
        $value = self::valuer($arpa, $settings['gross_margin']);
        $fit = $cohorts === [] ? null : CohortCurves::analyse(
            array_map(static fn (array $c): array => ['key' => $c['key'], 'counts' => $c['counts']], $cohorts),
            $settings['discount_rate'],
            true,
            self::MIN_CUSTOMERS
        );
        $customers = array_sum(array_map(static fn (array $c): int => $c['counts'][0], $cohorts));

        $rows = [];
        foreach ($cohorts as $i => $c) {
            $n = $c['counts'][0];
            $few = $n < self::MIN_CUSTOMERS;
            $own = $few ? null : ($fit['cohorts'][$i] ?? null);
            $rows[] = [
                'cohort' => self::label($c['key']),
                'customers' => $n,
                'months_observed' => count($c['counts']) - 1,
                'active' => $c['counts'],
                'retention' => array_map(static fn (int $v): float => round($v / $n, 4), $c['counts']),
                'revenue' => array_map(static fn (float $v): float => round($v, 2), $c['revenue']),
                'revenue_per_customer' => round(array_sum($c['revenue']) / $n, 2),
                'few_customers' => $few,
                'projected_retention' => $own === null ? null : self::milestones($own['fit']),
                'months_active' => $own === null ? null : self::ranges($own['months'], null),
                'ltv' => $own === null || $value === null ? null : self::ranges($own['months'], $value),
            ];
        }

        $total = [
            'customers' => $customers,
            'cohorts' => count($cohorts),
            'revenue_per_active_month' => $arpa === null ? null : round($arpa, 2),
            'other_currency_events' => $otherCurrency,
        ];
        if ($fit === null) {
            $total['problems'] = [$cohorts === []
                ? 'No customer made a first payment in these months.'
                : 'Every cohort has only its first month, so there is no retention to measure yet.'];

            return ['rows' => $rows, 'total' => $total + [
                'curve' => [], 'months_active' => null, 'ltv' => null, 'trend' => null, 'spread' => null,
                'recent' => null,
            ]];
        }
        $problems = [];
        if ($arpa === null) {
            $problems[] = 'No revenue in the account\'s currency in the last ' . self::ARPA_MONTHS
                . ' complete months, so months active are given without a lifetime value.';
        }

        $curve = [];
        foreach ($fit['curve'] as $point) {
            $t = $point['t'];
            $reached = array_values(array_filter($cohorts, static fn (array $c): bool => count($c['counts']) > $t));
            $start = array_sum(array_map(static fn (array $c): int => $c['counts'][0], $reached));
            $still = array_sum(array_map(static fn (array $c): int => $c['counts'][$t], $reached));
            $curve[] = [
                'month' => $t,
                'observed' => $start > 0 ? round($still / $start, 4) : null,
                'cohorts' => count($reached),
                'fitted' => round($point['s'], 4),
                'low' => $point['lo'] === null ? null : round($point['lo'], 4),
                'high' => $point['hi'] === null ? null : round($point['hi'], 4),
            ];
        }
        $total['curve'] = $curve;
        $total['months_active'] = self::ranges($fit['blend'], null);
        $total['ltv'] = $value === null ? null : self::ranges($fit['blend'], $value);
        $total['trend'] = self::trend($fit['verdict'], $fit['trend'], $cohorts);
        if ($total['trend'] === null && self::reachedMonthOne($cohorts) >= CohortCurves::TREND_MIN_COHORTS) {
            $problems[] = 'Too few customers to compare newer cohorts with older ones: a comparison needs '
                . self::MIN_CUSTOMERS . ' or more customers in each of at least ' . CohortCurves::TREND_MIN_COHORTS
                . ' cohorts.';
        }
        if ($problems !== []) {
            $total['problems'] = $problems;
        }
        $total['spread'] = null;
        if (!in_array(null, $fit['spread'], true) && $fit['spread'] !== []) {
            $total['spread'] = [];
            foreach (CohortCurves::HORIZONS as $i => $h) {
                $lo = $fit['spread'][$i]['lo'];
                $hi = $fit['spread'][$i]['hi'];
                $total['spread'][] = [
                    'months' => $h,
                    'months_active_lowest' => round($lo, 2),
                    'months_active_highest' => round($hi, 2),
                    'ltv_lowest' => $value === null ? null : round($value($lo), 2),
                    'ltv_highest' => $value === null ? null : round($value($hi), 2),
                ];
            }
        }
        $total['recent'] = null;
        if ($fit['recent'] !== null) {
            $recent = [];
            foreach (CohortCurves::HORIZONS as $i => $h) {
                $recent[] = [
                    'months' => $h,
                    'months_active' => round($fit['recent'][$i], 2),
                    'ltv' => $value === null ? null : round($value($fit['recent'][$i]), 2),
                ];
            }
            $total['recent'] = [
                'cohorts' => array_map(self::label(...), $fit['recentKeys']),
                'values' => $recent,
            ];
        }

        return ['rows' => $rows, 'total' => $total];
    }

    /**
     * One source's row: its customers and cohorts, its all-cohort curve at the
     * milestones, months active and lifetime value with ranges.
     *
     * @param list<array{key: int, counts: list<int>, revenue: list<float>}> $cohorts
     * @param array{gross_margin: float, discount_rate: float} $settings
     * @return array<string, mixed>
     */
    public static function source(?int $id, ?string $name, array $cohorts, int $lastKey, array $settings): array
    {
        $customers = array_sum(array_map(static fn (array $c): int => $c['counts'][0], $cohorts));
        $arpa = self::arpa($cohorts, $lastKey);
        $value = self::valuer($arpa, $settings['gross_margin']);
        $fit = CohortCurves::analyse(
            array_map(static fn (array $c): array => ['key' => $c['key'], 'counts' => $c['counts']], $cohorts),
            $settings['discount_rate'],
            false
        );
        $retention = null;
        if ($fit !== null) {
            $retention = self::milestones(array_map(static fn (array $p): float => $p['s'], $fit['curve']));
        }

        return [
            'id' => $id,
            'name' => $name,
            'customers' => $customers,
            'cohorts' => count($cohorts),
            'few_customers' => $customers < self::MIN_SOURCE_CUSTOMERS,
            'revenue_per_active_month' => $arpa === null ? null : round($arpa, 2),
            'projected_retention' => $retention,
            'months_active' => $fit === null ? null : self::ranges($fit['blend'], null),
            'ltv' => $fit === null || $value === null ? null : self::ranges($fit['blend'], $value),
        ];
    }

    /**
     * Cohorts with a month after their first, whatever their size.
     *
     * @param list<array{key: int, counts: list<int>, revenue: list<float>}> $cohorts
     */
    private static function reachedMonthOne(array $cohorts): int
    {
        return count(array_filter($cohorts, static fn (array $c): bool => count($c['counts']) > 1));
    }

    /** "2026-03" for a month key. */
    public static function label(int $key): string
    {
        return sprintf('%04d-%02d', intdiv($key, 12), $key % 12 + 1);
    }

    /** @return ?callable(float): float months active to money */
    private static function valuer(?float $arpa, float $margin): ?callable
    {
        return $arpa === null ? null : static fn (float $months): float => $months * $arpa * $margin;
    }

    /**
     * @param list<float> $fit retention for months 0..CURVE_MONTHS
     * @return list<array{month: int, retention: float}>
     */
    private static function milestones(array $fit): array
    {
        return array_map(
            static fn (int $m): array => ['month' => $m, 'retention' => round($fit[$m], 4)],
            self::MILESTONES
        );
    }

    /**
     * @param list<array{h: int, mid: float, lo: ?float, hi: ?float}> $values months active per horizon
     * @param ?callable(float): float $value months to money, or null for months
     * @return list<array{months: int, expected: float, low: ?float, high: ?float}>
     */
    private static function ranges(array $values, ?callable $value): array
    {
        $shown = static fn (?float $v): ?float => $v === null ? null : round($value === null ? $v : $value($v), 2);

        return array_map(static fn (array $m): array => [
            'months' => $m['h'],
            'expected' => $shown($m['mid']),
            'low' => $shown($m['lo']),
            'high' => $shown($m['hi']),
        ], $values);
    }

    /**
     * @param ?array{k: int, n: int, t: float, dir: string} $verdict
     * @param list<array<string, mixed>> $trend
     * @param list<array{key: int, counts: list<int>, revenue: list<float>}> $cohorts
     * @return ?array<string, mixed>
     */
    private static function trend(?array $verdict, array $trend, array $cohorts): ?array
    {
        if ($verdict === null) {
            return null;
        }
        foreach ($trend as $t) {
            if ($t['k'] !== $verdict['k']) {
                continue;
            }

            return [
                'direction' => $verdict['dir'],
                'month' => $t['k'],
                'cohorts' => $t['n'],
                'older_cohorts' => self::between($cohorts, $t['k'], $t['oldKeys']),
                'newer_cohorts' => self::between($cohorts, $t['k'], $t['newKeys']),
                'older_retention' => round($t['oldAvg'], 4),
                'newer_retention' => round($t['newAvg'], 4),
                'change_per_month' => round($t['slope'], 4),
                't_stat' => round($t['t'], 2),
            ];
        }

        return null;
    }

    /**
     * The cohorts of one third a trend compares: CohortCurves gives its first
     * and last, and the third is every cohort between them that has reached
     * the trend's month.
     *
     * @param list<array{key: int, counts: list<int>, revenue: list<float>}> $cohorts
     * @param array{0: int, 1: int} $ends
     * @return list<string>
     */
    private static function between(array $cohorts, int $month, array $ends): array
    {
        $labels = [];
        foreach ($cohorts as $c) {
            $compared = $c['counts'][0] >= self::MIN_CUSTOMERS;
            if ($compared && $c['key'] >= $ends[0] && $c['key'] <= $ends[1] && count($c['counts']) - 1 >= $month) {
                $labels[] = self::label($c['key']);
            }
        }

        return $labels;
    }
}
