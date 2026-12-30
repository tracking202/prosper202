<?php

declare(strict_types=1);

namespace Prosper202\Ltv\Payback\Learning;

/**
 * What a History's repeat buyers (customers with no subscription) say:
 * each one's repeat purchases x, the month of the last t_x and their age T
 * in months since the first, the values of their purchases, and the signals
 * of their first week (later purchases within it, the first purchase
 * against the account's median).
 */
final class Buyers
{
    public const int DAYS_PER_FIRST_WEEK = 7;

    /** @return array{x: int, tx: float, t: float, first: float, repeat_mean: ?float, week: int} */
    public static function summary(History $h, int $i): array
    {
        $days = $h->buyerDays($i);
        $values = $h->buyerValues($i);
        $monthDays = History::MONTH_SECONDS / 86400;
        $repeat = array_slice($values, 1);
        $week = 0;
        foreach ($days as $d) {
            if ($d < self::DAYS_PER_FIRST_WEEK) {
                $week++;
            }
        }

        return [
            'x' => count($days),
            'tx' => $days === [] ? 0.0 : end($days) / $monthDays,
            't' => max(0.0, ($h->now - $h->buyerFirst[$i]) / History::MONTH_SECONDS),
            'first' => $values[0],
            'repeat_mean' => $repeat === [] ? null : array_sum($repeat) / count($repeat),
            'week' => $week,
        ];
    }

    /**
     * The buyers as BG/NBD cells (x, t_x and T to a hundredth of a month,
     * counted together), and the spend of those with repeat purchases as
     * Gamma-Gamma cells in units of $scale.
     *
     * @return array{frequency: list<array{x: int, tx: float, t: float, count: float}>,
     *     spend: list<array{x: int, mean: float, count: float}>, repeats: float, months: float,
     *     first_mean: float, repeat_mean: float, refund_rate: float, buyers: int}
     */
    public static function cells(History $h): array
    {
        $freq = [];
        $spendSum = 0.0;
        $spendN = 0;
        $repeats = 0.0;
        $months = 0.0;
        $first = 0.0;
        $billed = 0.0;
        $refunded = 0.0;
        $summaries = [];
        foreach ($h->buyerFirst as $i => $_) {
            $s = self::summary($h, $i);
            $summaries[] = $s;
            // Tenths of a month (three days) group buyers into cells the
            // likelihood is summed over once each.
            $tx = round($s['tx'], 1);
            $t = max(0.1, round($s['t'], 1));
            $key = $s['x'] . ':' . $tx . ':' . $t;
            $freq[$key] ??= ['x' => $s['x'], 'tx' => min($tx, $t), 't' => $t, 'count' => 0.0];
            $freq[$key]['count'] += 1.0;
            $repeats += $s['x'];
            $months += $s['t'];
            $first += $s['first'];
            if ($s['repeat_mean'] !== null) {
                $spendSum += $s['repeat_mean'] * $s['x'];
                $spendN += $s['x'];
            }
            $billed += array_sum($h->buyerValues($i));
            $refunded += $h->buyerRefunded[$i];
        }
        $repeatMean = $spendN > 0 ? $spendSum / $spendN : 0.0;
        $spend = [];
        if ($repeatMean > 0) {
            foreach ($summaries as $s) {
                if ($s['repeat_mean'] !== null && $s['repeat_mean'] > 0) {
                    $key = $s['x'] . ':' . round($s['repeat_mean'] / $repeatMean, 3);
                    $spend[$key] ??= ['x' => $s['x'], 'mean' => round($s['repeat_mean'] / $repeatMean, 3),
                        'count' => 0.0];
                    $spend[$key]['count'] += 1.0;
                }
            }
        }
        $n = count($summaries);

        return [
            'frequency' => array_values($freq),
            'spend' => array_values($spend),
            'repeats' => $repeats,
            'months' => $months,
            'first_mean' => $n > 0 ? $first / $n : 0.0,
            'repeat_mean' => $repeatMean,
            'refund_rate' => $billed > 0 ? min(1.0, $refunded / $billed) : 0.0,
            'buyers' => $n,
        ];
    }

    /**
     * Expected repeat purchases of a new buyer within 0 .. $months months,
     * month by month, under a fitted model or, with $rate, a constant rate.
     *
     * @return list<float>
     */
    public static function expectedByMonth(?BgNbd $model, ?float $rate, int $months): array
    {
        $out = [];
        for ($t = 0; $t <= $months; $t++) {
            $out[] = $model !== null ? $model->expectedRepeats((float) $t) : (float) $rate * $t;
        }

        return $out;
    }

    /** Months at which spread() measures the repeat curve's parameter uncertainty. */
    public const array SPREAD_MONTHS = [1, 3, 6, 12, 24, 60, 120, 240];

    /** Parameter draws spread() takes. */
    public const int SPREAD_DRAWS = 60;

    /**
     * The standard deviation of the log expected repeats over draws of the
     * fitted parameters, at each of SPREAD_MONTHS: what a draw of the
     * projection scales the fitted curve by, so a report read does not
     * integrate the curve again for every draw.
     *
     * @return list<float>
     */
    public static function spread(BgNbd $model): array
    {
        $rng = new Rng(0xB6);
        $logs = array_fill(0, count(self::SPREAD_MONTHS), []);
        for ($d = 0; $d < self::SPREAD_DRAWS; $d++) {
            $m = $model->draw([$rng->normal(), $rng->normal(), $rng->normal(), $rng->normal()]);
            foreach (self::SPREAD_MONTHS as $k => $t) {
                $logs[$k][] = log(max(1e-12, $m->expectedRepeats((float) $t)));
            }
        }
        $out = [];
        foreach ($logs as $values) {
            $mean = array_sum($values) / count($values);
            $ss = 0.0;
            foreach ($values as $v) {
                $ss += ($v - $mean) ** 2;
            }
            $out[] = sqrt($ss / (count($values) - 1));
        }

        return $out;
    }

    /**
     * A draw of the repeat curve: the fitted curve scaled at each month by
     * exp(z · sd), sd read from $spread between SPREAD_MONTHS (log months).
     *
     * @param list<float> $byMonth
     * @param list<float> $spread
     * @return list<float>
     */
    public static function scaled(array $byMonth, array $spread, float $z): array
    {
        $knots = self::SPREAD_MONTHS;
        $last = count($knots) - 1;
        $out = [];
        foreach ($byMonth as $t => $v) {
            if ($t <= $knots[0]) {
                $sd = $spread[0];
            } elseif ($t >= $knots[$last]) {
                $sd = $spread[$last];
            } else {
                $k = 0;
                while ($knots[$k + 1] < $t) {
                    $k++;
                }
                $w = (log($t) - log($knots[$k])) / (log($knots[$k + 1]) - log($knots[$k]));
                $sd = $spread[$k] + $w * ($spread[$k + 1] - $spread[$k]);
            }
            $out[] = $v * exp($z * $sd);
        }

        return $out;
    }

    /** Linear interpolation of a month-by-month curve at fractional months, flat past its end. */
    public static function at(array $byMonth, float $t): float
    {
        $top = count($byMonth) - 1;
        if ($t >= $top) {
            return $byMonth[$top] + ($top > 0 ? ($t - $top) * ($byMonth[$top] - $byMonth[$top - 1]) : 0.0);
        }
        $lo = (int) floor($t);

        return $byMonth[$lo] + ($t - $lo) * ($byMonth[$lo + 1] - $byMonth[$lo]);
    }

    /** @return list<float> */
    public static function features(array $summary, float $median): array
    {
        $ratio = $median > 0 && $summary['first'] > 0 ? log($summary['first'] / $median) : 0.0;

        return [(float) min(3, $summary['week']), round(max(-2.0, min(2.0, $ratio)) * 4) / 4];
    }
}
