<?php

declare(strict_types=1);

namespace Tests\Report\Fatigue\Learning;

use Prosper202\Report\Fatigue\FatigueModel;
use Prosper202\Report\Fatigue\Learning\FatigueLearning;

/**
 * Grades fatigue reads against a simulated account's truth
 * (FatigueSimulator), read each day of its evaluation period as a user
 * would have read the report that day: the 30 days before it.
 *
 * What is counted, per account (summed over accounts by add()):
 *  - recall: of the ads whose own wear reached 10% a week (on a day the ad
 *    had run 7 days and ran a week more), those flagged (worn or wearing)
 *    within 7 days of that day;
 *  - precision: of the flags raised (a first flagged day), those on an ad
 *    then truly wearing on its own by 3.5% a week or more;
 *  - false alarms: of the steady ads that ran 10 days or more of the
 *    period, those flagged on any day;
 *  - warnings: an ad's first forecast of a crossing to come, its range
 *    against the day its 7-day expected cost per sale truly crosses the
 *    target (covered), counted apart for the learned ranges and the
 *    model's own, and how many days before a true crossing the first
 *    forecast came (lead).
 */
final class FatigueEvaluation
{
    /** Days a report reads: the 30 before the day it is read. */
    public const int WINDOW = 30;

    /** Own wear per week the recall is counted on. */
    public const float WEARING = -0.10;

    /** Own wear per week a flag is right at. */
    public const float RIGHT = -0.035;

    /**
     * The model's input as it stood at the end of $day: every ad's days in
     * the 30 before it, none before $from.
     *
     * @param array<string, mixed> $account
     * @return array<string, mixed>
     */
    public static function window(array $account, int $day, ?int $from = null, int $days = self::WINDOW): array
    {
        $lo = max($day - $days + 1, $from ?? PHP_INT_MIN);
        $ads = [];
        $first = PHP_INT_MAX;
        $last = PHP_INT_MIN;
        foreach ($account['ads'] as $ad) {
            $rows = [];
            foreach ($ad['days'] as $r) {
                if ($r['d'] >= $lo && $r['d'] <= $day) {
                    $rows[] = $r;
                }
            }
            if ($rows === []) {
                continue;
            }
            $first = min($first, $rows[0]['d']);
            $last = max($last, $rows[count($rows) - 1]['d']);
            $ads[] = ['name' => $ad['name'], 'days' => $rows];
        }

        return [
            'ads' => $ads, 'has_spend' => true, 'has_conv' => true,
            'first' => $ads === [] ? $day : $first, 'last' => $ads === [] ? $day : $last,
        ];
    }

    /**
     * Each day of the evaluation period, what the read said of each ad.
     *
     * @param array<string, mixed> $account
     * @param callable(array<string, mixed>, int): array<string, mixed> $read the read of a window on a day
     *   (FatigueModel::analyze()'s answer, with any `warn` an ad was given)
     * @return array<int, array<string, array<string, mixed>>> by day, by ad name
     */
    public static function daily(array $account, callable $read): array
    {
        $out = [];
        for ($d = $account['eval_start'] - 1; $d <= $account['eval_end']; $d++) {
            $model = $read(self::window($account, $d), $d);
            $out[$d] = [];
            foreach ($model['ads'] as $a) {
                $out[$d][$a['name']] = [
                    'status' => $a['status'],
                    'crossIn' => $a['crossIn'], 'crossLo' => $a['crossLo'], 'crossHi' => $a['crossHi'],
                    'warn' => $a['warn'] ?? null,
                ];
            }
        }

        return $out;
    }

    /** The ad's own wear over the week to $d, as a weekly change. */
    public static function trueWeek(array $ad, int $d): ?float
    {
        if (!isset($ad['own'][$d])) {
            return null;
        }
        if (isset($ad['own'][$d - 7])) {
            return exp($ad['own'][$d] - $ad['own'][$d - 7]) - 1;
        }
        $age = $d - $ad['launch'];

        return $age < 1 ? 0.0 : exp(($ad['own'][$d] - $ad['own'][$ad['launch']]) * 7 / $age) - 1;
    }

    /** The ad's expected cost per sale on $d: its level and the account's last 7 days, without noise. */
    public static function trueCpa(array $account, array $ad, int $d): ?float
    {
        if (!isset($ad['level'][$d])) {
            return null;
        }
        $s = 0.0;
        for ($k = 0; $k < 7; $k++) {
            $s += exp($account['shared'][$d - $k] ?? 0.0);
        }

        return $ad['cpa_scale'] / ($ad['level'][$d] * $s / 7);
    }

    /**
     * @param array<string, mixed> $account
     * @param array<int, array<string, array<string, mixed>>> $daily
     * @return array<string, int|float|list<int>>
     */
    public static function grade(array $account, array $daily): array
    {
        $m = self::empty();
        $start = $account['eval_start'];
        $end = $account['eval_end'];
        $target = $account['target'];
        $flagged = static fn (?array $r): bool => $r !== null && in_array($r['status'], ['worn', 'wearing'], true);
        foreach ($account['ads'] as $ad) {
            $name = $ad['name'];
            $since = max($ad['launch'], $account['first']);
            $stop = $ad['launch'] + count($ad['own']) - 1;
            // Recall: the first day its own wear reaches 10% a week, it has run 7 days and runs 7 more.
            for ($d = $start; $d <= $end - 7; $d++) {
                $w = self::trueWeek($ad, $d);
                if ($w === null || $d - $since < 6 || $stop < $d + 7 || $w > self::WEARING) {
                    continue;
                }
                $m['wearing_ads']++;
                for ($k = 0; $k <= 7; $k++) {
                    if ($flagged($daily[$d + $k][$name] ?? null)) {
                        $m['wearing_caught']++;
                        break;
                    }
                }
                break;
            }
            // Precision: each first flagged day.
            for ($d = $start; $d <= $end; $d++) {
                if ($flagged($daily[$d][$name] ?? null) && !$flagged($daily[$d - 1][$name] ?? null)) {
                    $m['flags']++;
                    $w = self::trueWeek($ad, $d);
                    if ($w !== null && $w <= self::RIGHT) {
                        $m['flags_right']++;
                    }
                }
            }
            // False alarms on steady ads.
            if ($ad['wear'] === 'steady') {
                $ran = 0;
                $hit = false;
                for ($d = $start; $d <= $end; $d++) {
                    if (isset($daily[$d][$name])) {
                        $ran++;
                        $hit = $hit || $flagged($daily[$d][$name]);
                    }
                }
                if ($ran >= 10) {
                    $m['steady_ads']++;
                    $m['steady_flagged'] += $hit ? 1 : 0;
                }
            }
            // Warnings: the first forecast of a crossing to come.
            $trueCross = null;
            for ($d = $since; $d <= $stop; $d++) {
                $c = self::trueCpa($account, $ad, $d);
                if ($c !== null && $c >= $target) {
                    $trueCross = $d;
                    break;
                }
            }
            $first = null;
            for ($d = $start; $d <= $end; $d++) {
                $r = $daily[$d][$name] ?? null;
                $range = $r === null ? null : self::range($r);
                if ($range === null || ($trueCross !== null && $trueCross <= $d)) {
                    continue;
                }
                [$n, $lo, $hi] = $range;
                $first ??= $d;
                if ($first !== $d) {
                    break;
                }
                // Determinate: it crossed while running, or ran past the range's end without.
                if ($trueCross === null && $stop < $d + $hi) {
                    break;
                }
                $m['warnings']++;
                $at = $trueCross === null ? INF : $trueCross - $d;
                $in = $at >= $lo && $at <= $hi ? 1 : 0;
                $m['warnings_covered'] += $in;
                $mine = isset($r['warn']) ? 'learned' : 'model';
                $m[$mine . '_warnings']++;
                $m[$mine . '_covered'] += $in;
                if (is_finite($at)) {
                    $m['warn_log_err'][] = (int) round(100 * log(max(1, $at) / max(1, $n)));
                }
            }
            // Lead: a true crossing in the period, after two weeks of the ad's running.
            if ($trueCross !== null && $trueCross >= $start + 7 && $trueCross <= $end && $trueCross - $since >= 14) {
                $m['crossings']++;
                $lead = null;
                for ($d = max($start, $trueCross - 60); $d < $trueCross; $d++) {
                    $r = $daily[$d][$name] ?? null;
                    if ($r !== null && self::range($r) !== null) {
                        $lead = $trueCross - $d;
                        break;
                    }
                }
                if ($lead !== null) {
                    $m['crossings_warned']++;
                    $m['crossings_warned_5d'] += $lead >= 5 ? 1 : 0;
                    $m['lead_days'][] = $lead;
                }
            }
        }

        return $m;
    }

    /**
     * An ad's forecast of a crossing to come: [days, earliest, latest], from
     * the learned warning when it has one, else the model's own crossing.
     *
     * @param array<string, mixed> $r
     * @return ?array{0: float, 1: float, 2: float}
     */
    public static function range(array $r): ?array
    {
        if (isset($r['warn'])) {
            return [(float) $r['warn']['in'], (float) $r['warn']['lo'], (float) $r['warn']['hi']];
        }
        if (!is_int($r['crossIn']) || $r['crossIn'] < 1) {
            return null;
        }
        $lo = is_int($r['crossLo']) ? $r['crossLo'] : INF;
        $hi = is_int($r['crossHi']) ? $r['crossHi'] : INF;

        return [(float) $r['crossIn'], (float) min($lo, $r['crossIn']), (float) max($hi, $r['crossIn'])];
    }

    /** @return array<string, int|list<int>> */
    public static function empty(): array
    {
        return [
            'wearing_ads' => 0, 'wearing_caught' => 0, 'flags' => 0, 'flags_right' => 0,
            'steady_ads' => 0, 'steady_flagged' => 0, 'warnings' => 0, 'warnings_covered' => 0,
            'learned_warnings' => 0, 'learned_covered' => 0, 'model_warnings' => 0, 'model_covered' => 0,
            'crossings' => 0, 'crossings_warned' => 0, 'crossings_warned_5d' => 0,
            'lead_days' => [], 'warn_log_err' => [],
        ];
    }

    /**
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     * @return array<string, mixed>
     */
    public static function add(array $a, array $b): array
    {
        foreach ($b as $k => $v) {
            $a[$k] = is_array($v) ? [...($a[$k] ?? []), ...$v] : ($a[$k] ?? 0) + $v;
        }

        return $a;
    }

    /**
     * The rates a table shows.
     *
     * @param array<string, mixed> $m
     * @return array<string, ?float>
     */
    public static function rates(array $m): array
    {
        $r = static fn (int $k, int $n): ?float => $n > 0 ? $k / $n : null;
        $lead = $m['lead_days'];
        sort($lead);

        return [
            'recall_7d' => $r($m['wearing_caught'], $m['wearing_ads']),
            'precision' => $r($m['flags_right'], $m['flags']),
            'false_alarms' => $r($m['steady_flagged'], $m['steady_ads']),
            'warning_coverage' => $r($m['warnings_covered'], $m['warnings']),
            'learned_coverage' => $r($m['learned_covered'] ?? 0, $m['learned_warnings'] ?? 0),
            'model_coverage' => $r($m['model_covered'] ?? 0, $m['model_warnings'] ?? 0),
            'crossings_warned_5d' => $r($m['crossings_warned_5d'], $m['crossings']),
            'median_lead' => $lead === [] ? null : (float) $lead[intdiv(count($lead), 2)],
        ];
    }

    /** The default read: #603's model as it is, with the account's target. */
    public static function defaultRead(array $account): callable
    {
        return static fn (array $data, int $d): array => FatigueModel::analyze($data, ['target' => $account['target']]);
    }

    /**
     * The account's last $days days before its evaluation period, as a learner reads it.
     *
     * @param array<string, mixed> $account
     * @return array<string, mixed>
     */
    public static function history(array $account, int $days): array
    {
        $end = $account['eval_start'] - 1;

        return self::window($account, $end, $end - $days + 1, $days);
    }

    /** The read with what was learned applied. */
    public static function learnedRead(array $account, array $learned): callable
    {
        return static fn (array $data, int $d): array => FatigueLearning::annotate(
            FatigueModel::analyze($data, FatigueLearning::options($learned) + ['target' => $account['target']]),
            $learned
        );
    }
}
