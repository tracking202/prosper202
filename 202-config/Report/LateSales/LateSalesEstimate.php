<?php

declare(strict_types=1);

namespace Prosper202\Report\LateSales;

/**
 * GET /reports/late-sales's answer from what the reader measured: for each
 * recent day, the sales seen so far and the sales expected once the day's
 * clicks have had the horizon to convert, with a range, and the cost per
 * sale and ROI both ways.
 *
 * Each traffic source gets its own delay curve, from the time between its
 * clicks and their first sale over the history window. A source with few
 * measured sales leans on the account's curve (SHRINK sales' worth of it),
 * and the account's curve leans the same way on the fallback preset, which
 * is all there is when no sale was measured. Each source is projected on
 * its own (Projector); the days and the totals add the sources' means and
 * variances and take the range of a negative binomial with those moments.
 *
 * A source with no sale yet in the recent days is projected at its sales
 * per click over the history window (its sales within the horizon over its
 * clicks), leaning on the account's the same SHRINK sales' worth, so a slow
 * source's first days do not read as final; its sales still to come are
 * then worth its income per sale over that window. A history too thin to
 * be a rate (isARate()) is no history rate. With no history rate
 * and too little of its own clicks' sales in to measure one, a source's
 * projection is not known: its rows, and every row it adds to, serve the
 * figures seen and null for the expected ones (`estimate_known` false),
 * never a 0 that reads as final.
 */
final class LateSalesEstimate
{
    /** How many measured sales' worth of weight the broader curve carries. */
    public const int SHRINK = 20;

    /** A curve this much its own source's reads as measured, not blended. */
    private const float MEASURED_WEIGHT = 0.8;

    /** The days after a click the answer says how much has arrived by. */
    private const array ARRIVED_BY = [1, 3, 7, 14, 30, 60, 90];

    /** The range: the 10th and 90th percentile of the sales still to come. */
    public const float LOW = 0.1;
    public const float HIGH = 0.9;

    private function __construct()
    {
    }

    /**
     * @param list<string> $dates the recent days, oldest first (Y-m-d, account time)
     * @param array<string, array{id: ?int, name: ?string,
     *   days: array<string, array{clicks: int, cost: float, income: float, sales: int, other_currency?: bool}>,
     *   hours: array<string, list<array{0: int, 1: int}>>,
     *   lags: array<int, int>, after_horizon: int, history_clicks: int, history_sales: int,
     *   history_income: float}> $sources keyed by id, `none` for no traffic source; hours are each day's
     *   [hour start, clicks], lags the measured sales by LagCurve bucket, history_* the clicks, sales
     *   (any delay) and income of the window they were measured on
     * @return array{days: list<array<string, mixed>>, sources: list<array<string, mixed>>,
     *   totals: array<string, mixed>, curve: array<string, mixed>}
     */
    public static function build(array $dates, array $sources, int $now, int $horizonDays, string $fallback): array
    {
        $curves = self::curves($sources, $horizonDays, $fallback);
        [$account, $accountBasis, $accountWeight, $accountMeasured, $afterAll] = $curves['account'];
        $accountClicks = array_sum(array_column($sources, 'history_clicks'));
        $accountRunClicks = 0;
        foreach ($sources as $source) {
            foreach ($dates as $date) {
                $accountRunClicks += $source['days'][$date]['clicks'] ?? 0;
            }
        }
        $accountRate = self::isARate($accountMeasured, $accountClicks, $accountRunClicks)
            ? $accountMeasured / $accountClicks
            : null;

        $dayTotals = array_fill_keys($dates, null);
        foreach ($dates as $date) {
            $dayTotals[$date] = self::emptyFigures();
        }
        $total = self::emptyFigures();
        $sourceRows = [];
        foreach ($sources as $key => $source) {
            [$curve, $basis, $weight, $measured] = $curves['sources'][$key];

            $days = [];
            foreach ($dates as $date) {
                $figures = $source['days'][$date] ?? ['clicks' => 0, 'cost' => 0.0, 'income' => 0.0, 'sales' => 0];
                $days[] = $figures + ['arrived' => self::arrived($curve, $source['hours'][$date] ?? [], $now)];
            }
            $runClicks = array_sum(array_column($days, 'clicks'));
            $rate = self::historyRate($measured, $source['history_clicks'], $accountRate, $runClicks);
            $projection = Projector::project(
                array_map(static fn (array $d): array => ['units' => $d['clicks'], 'arrived' => $d['arrived'], 'seen' => $d['sales']], $days),
                self::LOW,
                self::HIGH,
                $rate
            );
            // Every sale measured prices the ones to come, the days' and the
            // history's alike: one recent sale is one draw of the order value.
            $sales = array_sum(array_column($days, 'sales')) + $source['history_sales'];
            $perSale = $sales > 0
                ? (array_sum(array_column($days, 'income')) + $source['history_income']) / $sales
                : 0.0;

            $sourceDays = [];
            $sourceTotal = self::emptyFigures();
            foreach ($days as $i => $day) {
                $p = $projection['days'][$i];
                $figures = [
                    'clicks' => $day['clicks'], 'cost' => $day['cost'], 'income' => $day['income'], 'sales' => $day['sales'],
                    'to_come' => $p['to_come'], 'variance' => $p['variance'], 'income_to_come' => $p['to_come'] * $perSale,
                    'unknown' => !$projection['known'] && $day['clicks'] > 0 ? 1 : 0,
                    'arrived_cost' => $day['arrived'] * (float) $day['cost'],
                    'other_currency' => ($day['other_currency'] ?? false) ? 1 : 0,
                ];
                $sourceDays[] = ['date' => $dates[$i]] + self::present($figures, [$p['low'], $p['high']]);
                $dayTotals[$dates[$i]] = self::add($dayTotals[$dates[$i]], $figures);
                $sourceTotal = self::add($sourceTotal, $figures);
            }
            $sourceTotal['variance'] = $projection['variance'];
            $total = self::add($total, $sourceTotal);
            if ($sourceTotal['clicks'] === 0 && $sourceTotal['sales'] === 0) {
                continue; // measured in the history only: its sales shaped the account's curve
            }

            $sourceRows[] = [
                'ppc_network_id' => $source['id'],
                'ppc_network_name' => $source['name'],
                'curve' => self::describe($curve, $basis, $weight, $measured, $source['after_horizon'])
                    + ['history_clicks' => $source['history_clicks'], 'history_sales_per_click' => $rate === null ? null : round($rate, 6)],
                'totals' => self::present($sourceTotal),
                'days' => $sourceDays,
            ];
        }
        // Most still to come first; no traffic source after the sources it ties with.
        usort($sourceRows, static function (array $a, array $b): int {
            return [$b['totals']['sales_to_come'] ?? -1, $a['ppc_network_id'] === null, $a['ppc_network_id'] ?? 0]
                <=> [$a['totals']['sales_to_come'] ?? -1, $b['ppc_network_id'] === null, $b['ppc_network_id'] ?? 0];
        });

        $days = [];
        foreach ($dayTotals as $date => $figures) {
            $days[] = ['date' => (string) $date] + self::present($figures);
        }

        return [
            'days' => $days,
            'sources' => $sourceRows,
            'totals' => self::present($total),
            'curve' => self::describe($account, $accountBasis, $accountWeight, $accountMeasured, $afterAll)
                + ['history_clicks' => $accountClicks, 'history_sales_per_click' => $accountRate === null ? null : round($accountRate, 6)],
        ];
    }

    /**
     * The delay curves build() projects with, for any report that needs to
     * know how much of a click's sales are in: the account's (measured on
     * every source's sales, leaning on the fallback preset by SHRINK sales'
     * worth) and each source's (leaning on the account's the same way).
     * Each is [curve, basis, weight, sales measured]; the account's also
     * carries the sales measured after the horizon.
     *
     * @param array<string, array{lags: array<int, int>, after_horizon: int}> $sources
     * @return array{account: array{0: LagCurve, 1: string, 2: float, 3: int, 4: int},
     *   sources: array<string, array{0: LagCurve, 1: string, 2: float, 3: int}>}
     */
    public static function curves(array $sources, int $horizonDays, string $fallback): array
    {
        $allLags = [];
        $afterAll = 0;
        foreach ($sources as $source) {
            foreach ($source['lags'] as $bucket => $sales) {
                $allLags[$bucket] = ($allLags[$bucket] ?? 0) + $sales;
            }
            $afterAll += $source['after_horizon'];
        }
        $accountMeasured = array_sum($allLags);
        [$account, $basis, $weight] = self::shrunk(
            LagCurve::measured($allLags, $horizonDays),
            $accountMeasured,
            LagCurve::preset($fallback, $horizonDays),
            'preset'
        );
        $bySource = [];
        foreach ($sources as $key => $source) {
            $measured = array_sum($source['lags']);
            $bySource[(string) $key] = [...self::shrunk(
                LagCurve::measured($source['lags'], $horizonDays),
                $measured,
                $account,
                $accountMeasured > 0 ? 'account' : 'preset'
            ), $measured];
        }

        return ['account' => [$account, $basis, $weight, $accountMeasured, $afterAll], 'sources' => $bySource];
    }

    /**
     * A source's sales per click over the history window, leaning on the
     * account's (a rate by isARate()) by SHRINK sales' worth, and the
     * account's alone for a source with no clicks there. With no account
     * rate, the source's own if it is a rate by isARate(), else null.
     */
    public static function historyRate(int $sales, int $clicks, ?float $accountRate, int $runClicks): ?float
    {
        if ($sales < 0 || $clicks < 0 || $runClicks < 0) {
            throw new \InvalidArgumentException("A history of $clicks clicks and $sales sales for $runClicks clicks");
        }
        if ($accountRate === null || $accountRate <= 0.0) {
            return self::isARate($sales, $clicks, $runClicks) ? $sales / $clicks : null;
        }

        return ($sales + self::SHRINK) / ($clicks + self::SHRINK / $accountRate);
    }

    /**
     * Whether $sales on $clicks of the history are a rate to project
     * $runClicks recent clicks at. Projector gives a history rate
     * PRIOR_STRENGTH sales' worth of weight, which is PRIOR_STRENGTH / rate
     * clicks: at PRIOR_STRENGTH sales or more that is never more sales or
     * clicks than the history holds, where a test click and its test sale
     * (1 on 2) would count as 3 sales on 6 and put hundreds to come on 1000
     * young clicks. And it stands in for the run's own rate only on as many
     * clicks as that rate needs before it is read (MIN_OWN_ARRIVED of the
     * run's), so 3 sales on 3 clicks is no rate for 1000. Fewer, and a run
     * too young to measure its own is not known.
     */
    public static function isARate(int $sales, int $clicks, int $runClicks): bool
    {
        return $clicks > 0 && $sales >= Projector::PRIOR_STRENGTH && $clicks >= Projector::MIN_OWN_ARRIVED * $runClicks;
    }

    /**
     * An account's curve from its sales by days from click to sale, leaning
     * on the $fallback preset by SHRINK sales (none measured: the preset).
     *
     * @param array<int, int> $buckets sales by whole days from click to sale
     */
    public static function accountCurve(array $buckets, int $horizonDays, string $fallback): LagCurve
    {
        $preset = LagCurve::preset($fallback, $horizonDays);

        return self::shrunk(LagCurve::measured($buckets, $horizonDays), array_sum($buckets), $preset, 'preset')[0];
    }

    /**
     * One source's curve as build() makes it: its own measured lags leaning
     * on the account's (every source's), which lean on the preset, each by
     * SHRINK sales' worth. [curve, basis, own weight]; basis as describe()
     * names it.
     *
     * @param array<int, int> $ownLags the source's measured sales by LagCurve bucket
     * @param array<int, int> $allLags every source's, the source's included
     * @return array{0: LagCurve, 1: string, 2: float}
     */
    public static function curveFor(array $ownLags, array $allLags, int $horizonDays, string $fallback): array
    {
        $allMeasured = array_sum($allLags);
        [$account] = self::shrunk(LagCurve::measured($allLags, $horizonDays), $allMeasured, LagCurve::preset($fallback, $horizonDays), 'preset');

        return self::shrunk(LagCurve::measured($ownLags, $horizonDays), array_sum($ownLags), $account, $allMeasured > 0 ? 'account' : 'preset');
    }

    /**
     * A measured curve leaning on a broader one by how few sales it rests
     * on: [curve, basis, own weight].
     *
     * @return array{0: LagCurve, 1: string, 2: float}
     */
    public static function shrunk(?LagCurve $measured, int $sales, LagCurve $broader, string $broaderBasis): array
    {
        if ($measured === null) {
            return [$broader, $broaderBasis, 0.0];
        }
        $weight = $sales / ($sales + self::SHRINK);

        return [$measured->blend($weight, $broader), $weight >= self::MEASURED_WEIGHT ? 'measured' : 'blended', $weight];
    }

    /**
     * The share of a day's sales in by $now: the curve at each hour's clicks'
     * age, weighted by the clicks. A day with no clicks is complete.
     *
     * @param list<array{0: int, 1: int}> $hours
     */
    public static function arrived(LagCurve $curve, array $hours, int $now): float
    {
        $clicks = 0;
        $weighted = 0.0;
        foreach ($hours as [$start, $count]) {
            if ($count <= 0) {
                continue;
            }
            // The hour's clicks are spread over it; the hour still running
            // has had them only up to now.
            $middle = $start + min(1800, intdiv(max(0, $now - $start), 2));
            $weighted += $count * $curve->at(max(0, $now - $middle) / 86400);
            $clicks += $count;
        }

        return $clicks === 0 ? 1.0 : $weighted / $clicks;
    }

    /**
     * The share of a window's sales in by now: its clicks older than the
     * curve's horizon have had all their time, the recent ones arrived()'s
     * share of it.
     *
     * @param int $older the window's clicks from before the recent hours
     * @param list<array{int, int}> $hours the recent clicks as arrived() takes them
     */
    public static function windowArrived(LagCurve $curve, int $older, array $hours, int $now): float
    {
        $recent = array_sum(array_column($hours, 1));
        $total = $older + $recent;

        return $total <= 0 ? 1.0 : ($older + $recent * self::arrived($curve, $hours, $now)) / $total;
    }

    /** @return array<string, int|float> */
    private static function emptyFigures(): array
    {
        return ['clicks' => 0, 'cost' => 0.0, 'income' => 0.0, 'sales' => 0, 'to_come' => 0.0, 'variance' => 0.0, 'income_to_come' => 0.0, 'unknown' => 0, 'arrived_cost' => 0.0, 'other_currency' => 0];
    }

    /**
     * @param array<string, int|float> $a
     * @param array<string, int|float> $b
     * @return array<string, int|float>
     */
    private static function add(array $a, array $b): array
    {
        foreach ($a as $key => $value) {
            $a[$key] = $value + $b[$key];
        }

        return $a;
    }

    /**
     * A row as served. $range is a projected day's own; otherwise the
     * negative binomial with the row's mean and variance. A click is one
     * sale at most, so the range ends at the clicks. A row holding a source
     * whose projection is not known serves null for every expected figure.
     *
     * @param array<string, int|float> $f
     * @param array{0: int, 1: int}|null $range
     * @return array<string, int|float|bool|null>
     */
    private static function present(array $f, ?array $range = null): array
    {
        $cost = (float) $f['cost'];
        // Part of what these clicks earned is in another currency, which
        // nothing converts: their return is not known.
        $roi = $cost > 0 && $f['other_currency'] === 0;
        $seen = [
            'total_clicks' => (int) $f['clicks'],
            'total_cost' => round($cost, 2),
            'total_income' => round((float) $f['income'], 2),
            'sales_seen' => (int) $f['sales'],
            'estimate_known' => $f['unknown'] === 0,
            // The delay curve's share of this spend's sales in by now, known
            // even where the sales still to come are not: spend-weighted.
            'curve_share_arrived' => $cost > 0 ? round($f['arrived_cost'] / $cost, 4) : null,
        ];
        if ($f['unknown'] !== 0) {
            return $seen + [
                'sales_to_come' => null, 'sales_expected' => null, 'sales_low' => null, 'sales_high' => null,
                'share_arrived' => null, 'income_expected' => null,
                'cpa_seen' => $f['sales'] > 0 ? round($cost / $f['sales'], 2) : null, 'cpa_expected' => null,
                'roi_seen' => $roi ? round(($f['income'] - $cost) / $cost * 100, 2) : null, 'roi_expected' => null,
            ];
        }
        $cap = max(0, (int) $f['clicks'] - (int) $f['sales']);
        [$low, $high] = $range ?? NegativeBinomial::range($f['to_come'], $f['variance'], self::LOW, self::HIGH);
        [$low, $high] = [min($low, $cap), min($high, $cap)];
        $expected = $f['sales'] + $f['to_come'];
        $incomeExpected = $f['income'] + $f['income_to_come'];

        return $seen + [
            'sales_to_come' => round($f['to_come'], 2),
            'sales_expected' => round($expected, 2),
            'sales_low' => (int) $f['sales'] + $low,
            'sales_high' => (int) $f['sales'] + $high,
            'share_arrived' => $expected > 0 ? round($f['sales'] / $expected, 4) : 1.0,
            'income_expected' => round($incomeExpected, 2),
            'cpa_seen' => $f['sales'] > 0 ? round($cost / $f['sales'], 2) : null,
            // Under one expected sale a cost per sale is more than the spend.
            'cpa_expected' => round($expected, 2) >= 1.0 ? round($cost / $expected, 2) : null,
            'roi_seen' => $roi ? round(($f['income'] - $cost) / $cost * 100, 2) : null,
            'roi_expected' => $roi ? round(($incomeExpected - $cost) / $cost * 100, 2) : null,
        ];
    }

    /** @return array<string, mixed> */
    private static function describe(LagCurve $curve, string $basis, float $weight, int $measured, int $after): array
    {
        $arrivedBy = [];
        foreach (self::ARRIVED_BY as $days) {
            if ($days <= $curve->horizonDays()) {
                $arrivedBy[] = ['days' => $days, 'share' => round($curve->at((float) $days), 4)];
            }
        }

        return [
            'basis' => $basis,
            'own_weight' => round($weight, 3),
            'sales_measured' => $measured,
            'sales_after_horizon' => $after,
            'median_days' => $curve->daysTo(0.5),
            'days_to_80' => $curve->daysTo(0.8),
            'days_to_90' => $curve->daysTo(0.9),
            'arrived_by' => $arrivedBy,
        ];
    }
}
