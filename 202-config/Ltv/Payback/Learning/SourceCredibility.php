<?php

declare(strict_types=1);

namespace Prosper202\Ltv\Payback\Learning;

/**
 * How far each source's (and each season's) own history is trusted over
 * the account's, by Bühlmann-Straub credibility estimated from the data
 * (BuhlmannStraub), for:
 *
 *  - churn: actual over expected cancellations (A/E) of its monthly
 *    subscriptions, expected under the account's curve and the first-week
 *    signals, in cells of the quarter each began in, weighted by expected
 *    cancellations;
 *  - starting revenue: each subscription's first payment over the
 *    account's mean, weighted one each;
 *  - the share of its new subscribers on a yearly plan, and of its new
 *    paying customers who buy without a subscription, weighted one each;
 *  - repeat purchases of its buyers: actual over expected under the
 *    account's BG/NBD model.
 *
 * Each answer keeps k (the weight at which a group is half its own), the
 * two variance components and where the process variance came from, and
 * per group its weight, its own figure, Z and the credibility figure.
 */
final class SourceCredibility
{
    /** A month's cohorts enter the season index once they are this many months old. */
    public const int SEASON_MIN_MONTHS = 12;

    /** Renewals each cohort is read over in the season index. */
    public const int SEASON_TENURE = 12;

    /** A group's credibility figure and its basis. */
    public static function entry(float $own, float $weight, float $z, float $credible): array
    {
        return ['own' => round($own, 6), 'weight' => round($weight, 4), 'z' => round($z, 6),
            'value' => round($credible, 6)];
    }

    /**
     * @param array<int|string, list<array{0: float, 1: float}>> $groups
     * @return array{k: ?float, process_variance: float, hypothetical_variance: float, basis: string,
     *     degrees: int, mean: float, groups: array<int|string, array<string, float>>}
     */
    public static function estimate(array $groups, ?float $fallback): array
    {
        $est = BuhlmannStraub::estimate($groups, $fallback);
        $out = [];
        foreach ($est['groups'] as $id => $g) {
            $out[$id] = self::entry($g['mean'] ?? $est['mean'], $g['weight'], $g['z'], $g['credibility_mean']);
        }

        return [
            'k' => $est['k'],
            'process_variance' => $est['process_variance'],
            'hypothetical_variance' => $est['hypothetical_variance'],
            'basis' => $est['process_variance_basis'],
            'degrees' => $est['degrees'],
            'mean' => $est['mean'],
            'groups' => $out,
        ];
    }

    /**
     * Churn A/E by source in dimension $dim: cells are the quarter a
     * subscription began in. Each subscription's expected count is under
     * the account's curve times its first-week multiplier, so what
     * credibility weighs is what the signals leave unexplained.
     *
     * @param list<float> $expected each monthly subscription's expected cancellations (by index; 0 if not monthly)
     * @return array<string, mixed>
     */
    public static function churn(History $h, string $dim, array $expected): array
    {
        $cells = [];
        foreach ($h->subStart as $i => $start) {
            if ($h->subAnnual[$i] || !($expected[$i] > 0)) {
                continue;
            }
            $g = $h->subSource[$dim][$i];
            $q = intdiv(History::block($start), 3);
            $cells[$g][$q][0] = ($cells[$g][$q][0] ?? 0.0) + (Subscriptions::churned($h, $i) ? 1.0 : 0.0);
            $cells[$g][$q][1] = ($cells[$g][$q][1] ?? 0.0) + $expected[$i];
        }

        return self::ratioCells($cells, true);
    }

    /**
     * A same-month season index: groups are the calendar month a monthly
     * subscription began in, cells each year's cohort of that month (its
     * start block), each read over its first SEASON_TENURE renewals so every
     * month is read over the same ages. A month has an index only where the
     * history holds a cohort of it begun SEASON_MIN_MONTHS or more before
     * now, so a month is set against the same month of another year, never
     * against a season the history has not been round yet; that year's
     * cohort and any since are its cells. A history shorter than that has
     * no index (every month 1).
     *
     * @param array<int, float> $multipliers each monthly subscription's first-week multiplier (by index)
     * @param list<float> $cumulative the account's cumulative hazard per renewal
     * @return array<string, mixed>
     */
    public static function seasons(History $h, array $multipliers, array $cumulative): array
    {
        $last = History::block($h->now) - self::SEASON_MIN_MONTHS;
        $cap = min(self::SEASON_TENURE, count($cumulative) - 1);
        $indexed = [];
        foreach ($h->subStart as $i => $start) {
            if (!$h->subAnnual[$i] && History::block($start) <= $last) {
                $indexed[$h->subSeason[$i]] = true;
            }
        }
        $cells = [];
        foreach ($h->subStart as $i => $start) {
            $c = History::block($start);
            if ($h->subAnnual[$i] || !isset($indexed[$h->subSeason[$i]]) || !isset($multipliers[$i])) {
                continue;
            }
            $o = Subscriptions::observe($h, $i);
            $top = min($o['churned'] ? $o['payments'] : $o['payments'] - 1, $cap);
            $from = min($o['entered'], $cap);
            $expected = ($cumulative[$top] - $cumulative[$from]) * $multipliers[$i];
            if (!($expected > 0)) {
                continue;
            }
            $g = $h->subSeason[$i];
            $cells[$g][$c][0] = ($cells[$g][$c][0] ?? 0.0) + ($o['churned'] && $o['payments'] <= $cap ? 1.0 : 0.0);
            $cells[$g][$c][1] = ($cells[$g][$c][1] ?? 0.0) + $expected;
        }

        return self::ratioCells($cells, true) + ['min_months' => self::SEASON_MIN_MONTHS, 'tenure' => $cap];
    }

    /**
     * First payments by source, against the account's mean, of
     * subscriptions of one interval.
     *
     * @return array<string, mixed>
     */
    public static function revenue(History $h, string $dim, bool $annual): array
    {
        $sum = 0.0;
        $n = 0;
        foreach ($h->subFirst as $i => $first) {
            if ($h->subAnnual[$i] === $annual) {
                $sum += $first;
                $n++;
            }
        }
        if ($n === 0 || !($sum > 0)) {
            return self::none();
        }
        $mean = $sum / $n;
        $groups = [];
        foreach ($h->subFirst as $i => $first) {
            if ($h->subAnnual[$i] === $annual) {
                $groups[$h->subSource[$dim][$i]][] = [$first / $mean, 1.0];
            }
        }

        return self::estimate($groups, null);
    }

    /**
     * A share by source: $flag[i] of the members $members names, as a
     * Bernoulli mean (process variance p(1 - p) where cells are too few).
     *
     * @param list<int> $sources each member's source id
     * @param list<bool> $flags each member's indicator
     * @return array<string, mixed>
     */
    public static function share(array $sources, array $flags): array
    {
        if ($sources === []) {
            return self::none();
        }
        $groups = [];
        $yes = 0;
        foreach ($sources as $j => $g) {
            $groups[$g][] = [$flags[$j] ? 1.0 : 0.0, 1.0];
            $yes += $flags[$j] ? 1 : 0;
        }
        $p = $yes / count($sources);

        return self::estimate($groups, $p * (1 - $p));
    }

    /**
     * A/E of repeat purchases by source.
     *
     * @param list<int> $sources each buyer's source id
     * @param list<float> $actual each buyer's repeat purchases
     * @param list<float> $expected each buyer's expected repeat purchases
     * @param list<int> $quarters each buyer's first-purchase quarter
     * @return array<string, mixed>
     */
    public static function repeats(array $sources, array $actual, array $expected, array $quarters): array
    {
        $cells = [];
        foreach ($sources as $j => $g) {
            if (!($expected[$j] > 0)) {
                continue;
            }
            $q = $quarters[$j];
            $cells[$g][$q][0] = ($cells[$g][$q][0] ?? 0.0) + $actual[$j];
            $cells[$g][$q][1] = ($cells[$g][$q][1] ?? 0.0) + $expected[$j];
        }

        return self::ratioCells($cells, true);
    }

    /**
     * @param array<int|string, array<int, array{0: float, 1: float}>> $cells group => cell => [actual, expected]
     * @return array<string, mixed>
     */
    private static function ratioCells(array $cells, bool $poisson): array
    {
        if ($cells === []) {
            return self::none();
        }
        $groups = [];
        $a = 0.0;
        $e = 0.0;
        foreach ($cells as $g => $byCell) {
            foreach ($byCell as [$actual, $exp]) {
                if ($exp > 0) {
                    $groups[$g][] = [$actual / $exp, $exp];
                    $a += $actual;
                    $e += $exp;
                }
            }
        }
        if ($groups === []) {
            return self::none();
        }
        // A Poisson count of mean E has variance E, so A/E has variance
        // (A/E)/E per cell: process variance per unit weight is the mean.
        $out = self::estimate($groups, $poisson && $e > 0 ? $a / $e : null);
        foreach ($cells as $g => $byCell) {
            if (isset($out['groups'][$g])) {
                $out['groups'][$g]['actual'] = round(array_sum(array_column($byCell, 0)), 4);
            }
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private static function none(): array
    {
        return ['k' => null, 'process_variance' => 0.0, 'hypothetical_variance' => 0.0, 'basis' => 'none',
            'degrees' => 0, 'mean' => 1.0, 'groups' => []];
    }

    /**
     * A group's figure relative to the whole and its variance given the
     * data, (1 - Z) a in Bühlmann's normal approximation; a group never seen
     * gets Z = 0 and the whole's spread. $floor keeps a few groups that
     * happen to agree from claiming the next one cannot differ.
     *
     * @param array<string, mixed> $est estimate()'s answer
     * @return array{value: float, variance: float, z: float, weight: float}
     */
    public static function relative(array $est, int|string $id, float $floor): array
    {
        $mean = (float) $est['mean'];
        $a = max((float) $est['hypothetical_variance'], $floor * $mean * $mean);
        $g = $est['groups'][$id] ?? null;
        if ($g === null || !($mean > 0)) {
            return ['value' => 1.0, 'variance' => $mean > 0 ? $a / ($mean * $mean) : $floor, 'z' => 0.0, 'weight' => 0.0];
        }
        $z = (float) $g['z'];

        return [
            'value' => $g['value'] / $mean,
            'variance' => (1 - $z) * $a / ($mean * $mean),
            'z' => $z,
            'weight' => (float) $g['weight'],
        ];
    }
}
