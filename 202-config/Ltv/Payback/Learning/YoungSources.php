<?php

declare(strict_types=1);

namespace Prosper202\Ltv\Payback\Learning;

/**
 * What a source launched into the account turns out to be against what it
 * looked like in its first weeks, from the account's own past launches.
 *
 * A source's figures lean on the account's until its own cancellations
 * come in (credibility Z), so a source in its first weeks reads as the
 * account moved by its first-week signals. A past launch (a source first
 * seen LAUNCH_AFTER_DAYS or more after the account's first subscriber, and
 * ENDED_AFTER_DAYS or more ago; the MAX_LAUNCHES most recent) is read
 * twice: as it looked AGES days in (the account's figures, moved by the
 * first weeks its subscribers of those days had shown by then) and as it
 * ended (its credibility figures now). The log of ended over then is one launch's shift; their
 * credibility mean (PRIOR_LAUNCHES launches' worth of no shift) and spread
 * (PRIOR_LAUNCHES launches' worth of DEFAULT_SPREAD) move and widen a
 * young source's figures, in proportion to what its own history does not
 * yet carry (1 - Z). With fewer than MIN_LAUNCHES launches there is no
 * shift, only DEFAULT_SPREAD, and the row says its figures are the
 * account's (basis 'default').
 */
final class YoungSources
{
    /** A source first seen this long after the account's first subscriber was launched into it. */
    public const int LAUNCH_AFTER_DAYS = 90;

    /** A launch is read as ended once first seen this long ago. */
    public const int ENDED_AFTER_DAYS = 150;

    /** Subscribers a past launch needs to be read. */
    public const int MIN_SUBSCRIBERS = 30;

    /** Past launches needed before the shift is fitted from them. */
    public const int MIN_LAUNCHES = 3;

    /** Launches' worth of weight the default (no shift, DEFAULT_SPREAD) has against the account's own. */
    public const float PRIOR_LAUNCHES = 1.0;

    /**
     * How far a launch's lifetime value may land from its first weeks' read,
     * as a standard deviation of the log, where the account has no launches
     * to measure it from. Checked on the development books (new_source):
     * 80% ranges hold the truth about 80% of the time with it.
     */
    public const float DEFAULT_SPREAD = 0.10;

    /** Days into a launch it is read at; a young source takes the last one its age has reached. */
    public const array AGES = [7, 14];

    /** A source is labelled young (its figures the account's) while its churn credibility is below this. */
    public const float YOUNG_Z = 0.3;

    /** A source first seen within this many days, launched into the account, takes the launch correction. */
    public const int RECENT_DAYS = 365;

    /** The most recent launches read per dimension: each takes two reads of the history as it stood. */
    public const int MAX_LAUNCHES = 20;

    /** Months a launch's lifetime value is summed over to compare its two reads. */
    private const int VALUE_MONTHS = 60;

    /**
     * Per dimension: each source's first subscriber, the past launches read
     * and the shift and spread at each age.
     *
     * @param array<string, mixed> $model PaybackLearner::core()'s answer, with its sources
     * @return array<string, array<string, mixed>>
     */
    public static function fit(History $h, array $model, ?FitDeadline $deadline = null): array
    {
        $out = [];
        $subs = $model['subscriptions'] ?? null;
        $early = $subs['early'] ?? null;
        $ridge = $early === null || $early['model'] === null ? null : PoissonRidge::fromArray($early['model']);
        $median = (float) ($early['median_first'] ?? 0.0);
        $accountFirst = $h->subStart === [] ? $h->now : min($h->subStart);
        $asOf = [];
        foreach (History::DIMENSIONS as $dim) {
            $first = [];
            $members = [];
            foreach ($h->subStart as $i => $start) {
                $id = $h->subSource[$dim][$i];
                $first[$id] = min($first[$id] ?? PHP_INT_MAX, $start);
                $members[$id][] = $i;
            }
            foreach ($h->buyerFirst as $j => $start) {
                $id = $h->buyerSource[$dim][$j];
                $first[$id] = min($first[$id] ?? PHP_INT_MAX, $start);
            }
            $candidates = [];
            foreach ($first as $id => $seen) {
                if ($seen >= $accountFirst + self::LAUNCH_AFTER_DAYS * 86400
                    && $seen <= $h->now - self::ENDED_AFTER_DAYS * 86400
                    && count($members[$id] ?? []) >= self::MIN_SUBSCRIBERS && $subs !== null) {
                    $candidates[$id] = $seen;
                }
            }
            arsort($candidates);
            $launches = [];
            foreach (array_slice($candidates, 0, self::MAX_LAUNCHES, true) as $id => $seen) {
                $ended = Projection::group($model, $dim, (int) $id);
                $endedValue = self::value($model, $ended);
                if (!($endedValue > 0)) {
                    continue;
                }
                $shifts = [];
                foreach (self::AGES as $age) {
                    $at = $seen + $age * 86400;
                    $asOf[$at] ??= $h->asOf($at);
                    $then = $asOf[$at];
                    $firstWeeks = [];
                    foreach ($then->subStart as $i => $start) {
                        if ($then->subSource[$dim][$i] === $id && $then->subFrom[$i] === $start) {
                            $firstWeeks[] = $i;
                        }
                    }
                    $looked = self::accountView($model, $ended, EarlySignals::mixture($then, $ridge, $median,
                        $firstWeeks, self::pending($then, $dim, (int) $id)));
                    $lookedValue = self::value($model, $looked);
                    $shifts[$age] = $lookedValue > 0 ? log($endedValue / $lookedValue) : null;
                }
                $deadline?->check();
                if (in_array(null, $shifts, true)) {
                    continue;
                }
                $launches[] = ['id' => (int) $id, 'first_seen' => (int) $seen,
                    'shift' => array_map(static fn (float $s): float => round($s, 6), $shifts)];
            }
            usort($launches, static fn (array $a, array $b): int => $a['first_seen'] <=> $b['first_seen'] ?: $a['id'] <=> $b['id']);
            $out[$dim] = [
                'first_seen' => $first,
                'account_first' => $accountFirst,
                'launches' => $launches,
            ] + self::summary($launches);
        }

        return $out;
    }

    /**
     * The shift and spread at each age, by credibility against no shift and
     * DEFAULT_SPREAD.
     *
     * @param list<array{id: int, first_seen: int, shift: array<int, float>}> $launches
     * @return array{basis: string, shift: array<int, float>, spread: array<int, float>}
     */
    public static function summary(array $launches): array
    {
        $n = count($launches);
        if ($n < self::MIN_LAUNCHES) {
            return ['basis' => 'default', 'shift' => array_fill_keys(self::AGES, 0.0),
                'spread' => array_fill_keys(self::AGES, self::DEFAULT_SPREAD)];
        }
        $shift = [];
        $spread = [];
        foreach (self::AGES as $age) {
            $xs = array_column(array_column($launches, 'shift'), $age);
            $mean = array_sum($xs) / $n;
            $ss = 0.0;
            foreach ($xs as $x) {
                $ss += ($x - $mean) ** 2;
            }
            $post = $n / ($n + self::PRIOR_LAUNCHES);
            $between = ($ss + self::PRIOR_LAUNCHES * self::DEFAULT_SPREAD ** 2) / ($n - 1 + self::PRIOR_LAUNCHES);
            $shift[$age] = round($post * $mean, 6);
            // The next launch's spread about the mean, and the mean's own uncertainty.
            $spread[$age] = round(sqrt($between * (1 + 1 / ($n + self::PRIOR_LAUNCHES))), 6);
        }

        return ['basis' => 'launches', 'shift' => $shift, 'spread' => $spread];
    }

    /**
     * A source's launch correction now: null for a source not launched
     * into the account or launched more than RECENT_DAYS ago; otherwise
     * the multiplier on its figures (value, variance of the ratio) for the
     * share of them its own history does not carry, and whether it is
     * labelled young.
     *
     * @param array<string, mixed> $model
     * @return ?array{value: float, variance: float, weight: float, young: bool, age_days: int, basis: string,
     *     launches: int, shift: float, spread: float}
     */
    public static function correction(array $model, string $dim, int $id, float $z): ?array
    {
        $fit = $model['young_sources'][$dim] ?? null;
        if ($fit === null) {
            return null;
        }
        $seen = $fit['first_seen'][$id] ?? null;
        if ($seen === null || $seen < $fit['account_first'] + self::LAUNCH_AFTER_DAYS * 86400
            || $seen < $model['now'] - self::RECENT_DAYS * 86400) {
            return null;
        }
        $ageDays = intdiv(max(0, $model['now'] - (int) $seen), 86400);
        $use = self::AGES[0];
        foreach (self::AGES as $age) {
            if ($ageDays >= $age) {
                $use = $age;
            }
        }
        $weight = max(0.0, min(1.0, 1 - $z));
        $shift = (float) $fit['shift'][$use];
        $spread = (float) $fit['spread'][$use];
        $value = exp($weight * $shift);
        $s2 = ($weight * $spread) ** 2;

        return [
            'value' => $value,
            'variance' => $value * $value * (exp($s2) - 1),
            'weight' => round($weight, 4),
            'young' => $z < self::YOUNG_Z,
            'age_days' => $ageDays,
            'basis' => (string) $fit['basis'],
            'launches' => count($fit['launches']),
            'shift' => $shift,
            'spread' => $spread,
        ];
    }

    /**
     * A source as the account's figures see it, moved only by $mixture: what
     * a launch looked like in its first weeks.
     *
     * @param array<string, mixed> $model
     * @param array<string, mixed> $group
     * @param list<float> $mixture
     * @return array<string, mixed>
     */
    private static function accountView(array $model, array $group, array $mixture): array
    {
        $account = Projection::group($model, null, null);

        return ['mixture' => $mixture, 'season' => $group['season']] + $account;
    }

    /** @param array<string, mixed> $group */
    private static function value(array $model, array $group): float
    {
        return array_sum(Projection::revenue($model, $group, self::VALUE_MONTHS));
    }

    private static function pending(History $h, string $dim, int $id): int
    {
        $n = 0;
        foreach ($h->pendingTrials as $p) {
            if (!$p['annual'] && $p['sources'][$dim] === $id) {
                $n++;
            }
        }

        return $n;
    }
}
