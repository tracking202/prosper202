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
 * The same holds for the months before it wherever customers buy every few
 * months rather than on a subscription: a customer who last paid three months
 * ago and pays every four has not left, and counting them as gone made every
 * recent month read as churn (months active about a third short, newer
 * cohorts "worse" than identical older ones). Those trailing months are
 * maturing (maturingMonths(), from how far apart customers' payments fall):
 * retention is counted, fitted and compared only through the last settled
 * month, and the months after it are shown as maturing, not as churn.
 *
 * Months active and lifetime value come from CohortValue: what each cohort
 * was paid month by month of its age (all revenue in the account's currency,
 * refunds subtracted), its months still to come carried forward by the
 * cohorts that have reached them, discounted at the yearly rate, with a range
 * meant to hold the true value 9 times in 10. It is revenue unless a gross
 * margin is given, and then gross profit: a margin nobody gave is never
 * assumed. The first month's revenue per customer and the revenue per active
 * month after it (arpa()) are given beside it, to read; the value is no
 * longer worked out from them. Figures are rounded for reading: fractions to
 * 4 places, months and money to 2.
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

    /** The most customers a cohort counts for in the recent cohorts' average. */
    private const int RECENT_WEIGHT_CAP = 400;

    /** Months whose fitted retention each row states. */
    public const array MILESTONES = [1, 3, 6, 12, 24, 36];

    /**
     * The share of active customer-months a settled month may still miss:
     * maturingMonths() holds back months until customers whose next payment
     * has not come yet are at most this share of the customers counted at
     * the last settled month (fewer at each month before it). Chosen by
     * simulating repeat buyers (CohortReportMaturingTest): 2% held back so
     * many months that the curve was extended further and read high, 10%
     * left recent months short again; 5% came closest.
     */
    public const float MATURING_MISS = 0.05;

    /**
     * MATURING_MISS for months active (CohortValue), which carries each
     * cohort's last settled month forward to every month after it, so what
     * that month misses is missed again in each: at 5% months active read 2
     * to 4% short in simulation, at 1% within about 1% for an account with
     * two years of cohorts (CohortValueTest).
     */
    public const float ACTIVE_MATURING_MISS = 0.01;

    /**
     * Months held back as maturing: the fewest trailing months L such that,
     * at the month L before the last complete one, the customers still
     * between two payments whose next payment comes after the last complete
     * month are at most MATURING_MISS of the customer-months counted.
     *
     * $gaps counts consecutive payments of the same customer by how many
     * calendar months apart they fell (CohortMeasures::paymentGaps()). A gap
     * of d months covers d customer-months, and d - 1 - L of them lie more
     * than L months before the payment that ends it, so those would read as
     * churn at lag L; weighing gaps by their length is what a month in the
     * middle of one sees (a long gap covers more months than a short one).
     * No repeat payments (subscriptions, or customers who buy once) is 0.
     *
     * Only customers without a subscription can be missed this way, so what
     * they would miss is weighed by $share, the part of the cohorts' customers
     * they are: a few repeat buyers among many subscribers do not hold back
     * the subscribers' months. (Their share of customers, not of
     * customer-months; subscribers mostly stay longer, so this holds back as
     * many months as needed or more.)
     *
     * $miss is the share a settled month may miss: MATURING_MISS for
     * retention, ACTIVE_MATURING_MISS for months active.
     *
     * @param array<int, int> $gaps months apart => how many times
     * @param float $share customers without a subscription over all customers, 0 to 1
     */
    public static function maturingMonths(array $gaps, float $share = 1.0, float $miss = self::MATURING_MISS): int
    {
        if (!($share >= 0.0 && $share <= 1.0)) {
            throw new \InvalidArgumentException('A share of customers is from 0 to 1');
        }
        if (!($miss > 0.0 && $miss < 1.0)) {
            throw new \InvalidArgumentException('A settled month misses a share of customer-months above 0 and below 1');
        }
        $covered = 0;
        $longest = 0;
        foreach ($gaps as $d => $n) {
            if ($d < 0 || $n < 0) {
                throw new \InvalidArgumentException('A payment gap is a count of months apart');
            }
            $covered += $d * $n;
            if ($n > 0) {
                $longest = max($longest, $d);
            }
        }
        if ($covered === 0) {
            return 0;
        }
        for ($lag = 0; $lag < $longest; $lag++) {
            $missed = 0;
            foreach ($gaps as $d => $n) {
                $missed += max(0, $d - 1 - $lag) * $n;
            }
            if ($missed * $share <= $miss * $covered) {
                return $lag;
            }
        }

        return max(0, $longest - 1);
    }

    /**
     * The cohorts with their counts cut at the last settled month, $lastKey
     * minus $maturing: month 0 always stands (every customer paid in it).
     * Revenue is not cut: it is money that came in.
     *
     * @param list<array{key: int, counts: list<int>, revenue: list<float>}> $cohorts
     * @return list<array{key: int, counts: list<int>, revenue: list<float>}>
     */
    public static function settled(array $cohorts, int $lastKey, int $maturing): array
    {
        if ($maturing < 0) {
            throw new \InvalidArgumentException('Maturing months cannot be negative');
        }
        $edge = $lastKey - $maturing;

        return array_map(static function (array $c) use ($edge): array {
            $c['counts'] = array_slice($c['counts'], 0, max(1, $edge - $c['key'] + 1));

            return $c;
        }, $cohorts);
    }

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
     * What a customer pays in the ARPA_MONTHS months up to and including
     * $lastKey, given beside the lifetime value to read: `first`, revenue
     * per customer in the month of their first payment, and `later`, revenue
     * per active customer-month after it.
     * Null with no customer-month or no revenue in them. Read on settled()
     * cohorts with the last settled month, so a customer between payments is
     * not missing from the months their revenue is divided by.
     *
     * The first month is apart because it is not like the others: every
     * customer pays in it, and one who buys once pays only in it. One rate
     * for every month read a young account's many first payments as what
     * every later month brings, and its lifetime value was a third too high.
     *
     * @param list<array{key: int, counts: list<int>, revenue: list<float>}> $cohorts
     * @return ?array{first: float, later: float}
     */
    public static function arpa(array $cohorts, int $lastKey): ?array
    {
        $revenue = [0.0, 0.0];
        $months = [0, 0];
        foreach ($cohorts as $c) {
            foreach ($c['counts'] as $k => $count) {
                $month = $c['key'] + $k;
                if ($month > $lastKey - self::ARPA_MONTHS && $month <= $lastKey) {
                    $months[$k === 0 ? 0 : 1] += $count;
                    $revenue[$k === 0 ? 0 : 1] += $c['revenue'][$k];
                }
            }
        }
        if ($months[0] + $months[1] === 0 || $revenue[0] + $revenue[1] <= 0) {
            return null;
        }

        // With no customer counted in a part of the window there is nothing
        // to divide its revenue by; a later month nobody stayed for adds 0.
        return [
            'first' => $months[0] > 0 ? $revenue[0] / $months[0] : 0.0,
            'later' => $months[1] > 0 ? $revenue[1] / $months[1] : 0.0,
        ];
    }

    /**
     * The account's answer: every cohort's row and the all-cohort summary.
     * $cohorts run to $lastKey, the last complete month; retention is read
     * through the last settled month, $maturing months before it.
     *
     * Months active and lifetime value come from CohortValue, months active
     * read through $activeMaturing months before $lastKey (null: $maturing).
     *
     * @param list<array{key: int, counts: list<int>, revenue: list<float>}> $cohorts
     * @param array{gross_margin: ?float, discount_rate: float} $settings gross_margin null: revenue
     * @return array{rows: list<array<string, mixed>>, total: array<string, mixed>}
     */
    public static function account(
        array $cohorts,
        int $lastKey,
        int $otherCurrency,
        array $settings,
        int $maturing = 0,
        ?int $activeMaturing = null
    ): array {
        $activeMaturing ??= $maturing;
        if ($activeMaturing < 0) {
            throw new \InvalidArgumentException('Maturing months cannot be negative');
        }
        $settled = self::settled($cohorts, $lastKey, $maturing);
        $edge = $lastKey - $maturing;
        $arpa = self::arpa($settled, $edge);
        $fit = $cohorts === [] ? null : CohortCurves::analyse(
            array_map(static fn (array $c): array => ['key' => $c['key'], 'counts' => $c['counts']], $settled),
            $settings['discount_rate'],
            true,
            self::MIN_CUSTOMERS
        );
        $customers = array_sum(array_map(static fn (array $c): int => $c['counts'][0], $cohorts));
        $value = $fit === null ? null : CohortValue::estimate($cohorts, $lastKey - $activeMaturing, $settings['discount_rate']);
        $money = self::paid($cohorts) ? ($settings['gross_margin'] ?? 1.0) : null;

        $rows = [];
        foreach ($settled as $i => $c) {
            $n = $c['counts'][0];
            $few = $n < self::MIN_CUSTOMERS;
            $own = $few ? null : ($fit['cohorts'][$i] ?? null);
            $worth = $own === null ? null : ($value['cohorts'][$i] ?? null);
            $observed = count($cohorts[$i]['counts']) - 1;
            $rows[] = [
                'cohort' => self::label($c['key']),
                'customers' => $n,
                'months_observed' => $observed,
                'months_maturing' => $observed - (count($c['counts']) - 1),
                'active' => $c['counts'],
                'retention' => array_map(static fn (int $v): float => round($v / $n, 4), $c['counts']),
                'revenue' => array_map(static fn (float $v): float => round($v, 2), $c['revenue']),
                'revenue_per_customer' => round(array_sum($c['revenue']) / $n, 2),
                'few_customers' => $few,
                'projected_retention' => $own === null ? null : self::milestones($own['fit']),
                'months_active' => $worth === null || $worth['months'] === null ? null : self::ranges($worth['months'], 1.0),
                'ltv' => $worth === null || $money === null ? null : self::ranges($worth['revenue'], $money),
            ];
        }

        $total = [
            'customers' => $customers,
            'cohorts' => count($cohorts),
            'maturing_months' => $maturing,
            'settled_through' => self::label($edge),
            'revenue_first_month' => $arpa === null ? null : round($arpa['first'], 2),
            'revenue_per_active_month' => $arpa === null ? null : round($arpa['later'], 2),
            'other_currency_events' => $otherCurrency,
            'range_level' => CohortValue::LEVEL,
            'months_active_settled_through' => self::label($lastKey - $activeMaturing),
        ];
        if ($fit === null) {
            $total['problems'] = [$cohorts === []
                ? 'No customer made a first payment in these months.'
                : ($maturing > 0 && self::reachedMonthOne($cohorts) > 0
                    ? 'Every cohort is still maturing: customers here can go ' . ($maturing + 1)
                        . ' months between payments, so retention can be counted only once a cohort is '
                        . ($maturing + 1) . ' or more complete months old.'
                    : 'Every cohort has only its first month, so there is no retention to measure yet.')];

            return ['rows' => $rows, 'total' => $total + [
                'curve' => [], 'months_active' => null, 'ltv' => null, 'trend' => null, 'spread' => null,
                'recent' => null,
            ]];
        }
        $problems = [];
        if ($money === null) {
            $problems[] = 'No revenue in the account\'s currency from these cohorts, so months active are given'
                . ' without a lifetime value.';
        }
        if ($value['months'] === null) {
            $problems[] = 'Customers here can go ' . ($activeMaturing + 1) . ' months between payments, so months'
                . ' active are counted only once a cohort is ' . ($activeMaturing + 1) . ' or more complete months'
                . ' old, and no cohort is yet.';
        }

        $curve = [];
        foreach ($fit['curve'] as $point) {
            $t = $point['t'];
            $reached = array_values(array_filter($settled, static fn (array $c): bool => count($c['counts']) > $t));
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
        $total['months_active'] = $value['months'] === null ? null : self::ranges($value['months'], 1.0);
        $total['ltv'] = $money === null ? null : self::ranges($value['revenue'], $money);
        $total['trend'] = self::trend($fit['verdict'], $fit['trend'], $settled);
        if ($total['trend'] === null && self::reachedMonthOne($settled) >= CohortCurves::TREND_MIN_COHORTS) {
            $problems[] = 'Too few customers to compare newer cohorts with older ones: a comparison needs '
                . self::MIN_CUSTOMERS . ' or more customers in each of at least ' . CohortCurves::TREND_MIN_COHORTS
                . ' cohorts.';
        }
        if ($problems !== []) {
            $total['problems'] = $problems;
        }
        $seasoned = [];
        foreach ($settled as $i => $c) {
            if ($c['counts'][0] >= self::MIN_CUSTOMERS && count($c['counts']) - 1 >= CohortCurves::SEASONED_MONTHS) {
                $seasoned[] = $i;
            }
        }
        $mid = static fn (int $i, string $what, int $h): ?float => $value['cohorts'][$i][$what][$h]['mid'] ?? null;
        $total['spread'] = null;
        if (count($seasoned) >= 3) {
            $total['spread'] = [];
            foreach (CohortCurves::HORIZONS as $h => $months) {
                $active = array_map(static fn (int $i): ?float => $mid($i, 'months', $h), $seasoned);
                $paid = array_map(static fn (int $i): ?float => $mid($i, 'revenue', $h), $seasoned);
                $total['spread'][] = [
                    'months' => $months,
                    'months_active_lowest' => in_array(null, $active, true) ? null : round(min($active), 2),
                    'months_active_highest' => in_array(null, $active, true) ? null : round(max($active), 2),
                    'ltv_lowest' => $money === null ? null : round(min($paid) * $money, 2),
                    'ltv_highest' => $money === null ? null : round(max($paid) * $money, 2),
                ];
            }
        }
        $total['recent'] = null;
        $recent = array_slice($seasoned, -3);
        if ($recent !== []) {
            $values = [];
            foreach (CohortCurves::HORIZONS as $h => $months) {
                $weighed = static function (string $what) use ($recent, $settled, $mid, $h): ?float {
                    $num = 0.0;
                    $den = 0.0;
                    foreach ($recent as $i) {
                        $v = $mid($i, $what, $h);
                        if ($v === null) {
                            return null;
                        }
                        $wt = min(self::RECENT_WEIGHT_CAP, $settled[$i]['counts'][0]);
                        $num += $v * $wt;
                        $den += $wt;
                    }

                    return $num / $den;
                };
                $active = $weighed('months');
                $paid = $weighed('revenue');
                $values[] = [
                    'months' => $months,
                    'months_active' => $active === null ? null : round($active, 2),
                    'ltv' => $money === null || $paid === null ? null : round($paid * $money, 2),
                ];
            }
            $total['recent'] = [
                'cohorts' => array_map(static fn (int $i): string => self::label($settled[$i]['key']), $recent),
                'values' => $values,
            ];
        }

        return ['rows' => $rows, 'total' => $total];
    }

    /**
     * One source's row: its customers and cohorts, its all-cohort curve at the
     * milestones, months active and lifetime value with ranges.
     *
     * @param list<array{key: int, counts: list<int>, revenue: list<float>}> $cohorts
     * @param array{gross_margin: ?float, discount_rate: float} $settings
     * @return array<string, mixed>
     */
    public static function source(
        ?int $id,
        ?string $name,
        array $cohorts,
        int $lastKey,
        array $settings,
        int $maturing = 0,
        ?int $activeMaturing = null
    ): array {
        $activeMaturing ??= $maturing;
        if ($activeMaturing < 0) {
            throw new \InvalidArgumentException('Maturing months cannot be negative');
        }
        $customers = array_sum(array_map(static fn (array $c): int => $c['counts'][0], $cohorts));
        $settled = self::settled($cohorts, $lastKey, $maturing);
        $arpa = self::arpa($settled, $lastKey - $maturing);
        $fit = CohortCurves::analyse(
            array_map(static fn (array $c): array => ['key' => $c['key'], 'counts' => $c['counts']], $settled),
            $settings['discount_rate'],
            false
        );
        $retention = null;
        $value = null;
        if ($fit !== null) {
            $retention = self::milestones(array_map(static fn (array $p): float => $p['s'], $fit['curve']));
            $value = CohortValue::estimate($cohorts, $lastKey - $activeMaturing, $settings['discount_rate']);
        }
        $money = self::paid($cohorts) ? ($settings['gross_margin'] ?? 1.0) : null;

        return [
            'id' => $id,
            'name' => $name,
            'customers' => $customers,
            'cohorts' => count($cohorts),
            'few_customers' => $customers < self::MIN_SOURCE_CUSTOMERS,
            'revenue_first_month' => $arpa === null ? null : round($arpa['first'], 2),
            'revenue_per_active_month' => $arpa === null ? null : round($arpa['later'], 2),
            'projected_retention' => $retention,
            'months_active' => $value === null || $value['months'] === null ? null : self::ranges($value['months'], 1.0),
            'ltv' => $value === null || $money === null ? null : self::ranges($value['revenue'], $money),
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

    /**
     * Whether the cohorts were paid anything in the account's currency, net
     * of refunds: with nothing there is no lifetime value to give.
     *
     * @param list<array{key: int, counts: list<int>, revenue: list<float>}> $cohorts
     */
    private static function paid(array $cohorts): bool
    {
        $sum = 0.0;
        foreach ($cohorts as $c) {
            $sum += array_sum($c['revenue']);
        }

        return $sum > 0;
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
     * @param list<array{h: int, mid: float, lo: float, hi: float}> $values per starting customer per horizon
     * @param float $times 1.0, or the gross margin for money
     * @return list<array{months: int, expected: float, low: float, high: float}>
     */
    private static function ranges(array $values, float $times): array
    {
        return array_map(static fn (array $m): array => [
            'months' => $m['h'],
            'expected' => round($m['mid'] * $times, 2),
            'low' => round($m['lo'] * $times, 2),
            'high' => round($m['hi'] * $times, 2),
        ], $values);
    }

    /**
     * @param ?array{k: int, n: int, t: float, p: float, dir: string} $verdict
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
                'degrees_of_freedom' => $t['df'],
                'p_value' => round($t['p'], 4),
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
