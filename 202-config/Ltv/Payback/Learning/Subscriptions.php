<?php

declare(strict_types=1);

namespace Prosper202\Ltv\Payback\Learning;

/**
 * What a History's subscriptions say, in the terms the models take: each
 * one's lifetime in payments (monthly plans in months, yearly ones in
 * years), the life tables of a set of them, the constant churn rate the
 * report has always measured (cancellations over the months billed in the
 * last 90 days), and the revenue a subscription that is still billing
 * brings in each month of its tenure.
 */
final class Subscriptions
{
    /** The report's churn window (PaybackMeasures::CHURN_WINDOW_DAYS). */
    public const int WINDOW_DAYS = 90;

    /** Events added to the window's count, as the report adds (PaybackReport::UNSEEN_EVENTS). */
    public const float UNSEEN_EVENTS = 1 / 6;

    /** Months of tenure a revenue curve is measured over. */
    public const int CURVE_MONTHS = 24;

    /** The most a staying subscriber's revenue is taken to move a month (PaybackReport::MAX_SURVIVOR_GROWTH). */
    public const float MAX_GROWTH = 0.05;

    /** The constant rate's renewals (recentRenewals()). */
    public const int RENEWAL_WINDOW_DAYS = 180;

    /** Recent: started in the last this many months, what a new subscriber is read from. */
    public const int RECENT_MONTHS = 6;

    /**
     * Subscription $i's lifetime as of the history's now: payments made
     * (one per period, the first at the start), whether it left at a
     * renewal, and the renewals it had survived when it was first observed.
     *
     * A cancellation counts at the renewal it skipped. One whose renewal is
     * still to come is censored before it, as every subscription still
     * billing is: customers who cancel part-way through a period would
     * otherwise be counted as leaving at a renewal that the others have not
     * reached yet, and read churn as higher than it is.
     *
     * @return array{payments: int, churned: bool, entered: int}
     */
    public static function observe(History $h, int $i): array
    {
        $period = $h->subAnnual[$i] ? 12 * History::MONTH_SECONDS : History::MONTH_SECONDS;
        $start = $h->subStart[$i];
        $end = $h->subEnd[$i];
        $until = $end !== 0 ? $end : $h->now;
        $payments = (int) floor(max(0, $until - $start) / $period) + 1;
        $entered = (int) floor(max(0, $h->subFrom[$i] - $start) / $period);
        $churned = $end !== 0 && $start + $payments * $period <= $h->now;

        return ['payments' => $payments, 'churned' => $churned, 'entered' => min($entered, $payments - 1)];
    }

    /** Whether subscription $i left at a renewal that has come (observe()). */
    public static function churned(History $h, int $i): bool
    {
        return self::observe($h, $i)['churned'];
    }

    /**
     * One constant churn rate, fitted as a geometric lifetime on the renewals
     * of the last RENEWAL_WINDOW_DAYS: those that left over those that came
     * due (observe()'s counting), plus UNSEEN_EVENTS.
     *
     * @return array{rate: ?float, events: float, exposure: float}
     */
    public static function recentRenewals(History $h): array
    {
        $from = $h->now - self::RENEWAL_WINDOW_DAYS * 86400;
        $events = 0.0;
        $due = 0.0;
        foreach ($h->subStart as $i => $start) {
            if ($h->subAnnual[$i]) {
                continue;
            }
            $o = self::observe($h, $i);
            $last = $o['churned'] ? $o['payments'] : $o['payments'] - 1;
            for ($k = max(1, $o['entered'] + 1); $k <= $last; $k++) {
                $at = $start + $k * History::MONTH_SECONDS;
                if ($at >= $from && $at <= $h->now) {
                    $due++;
                    $events += $o['churned'] && $k === $last ? 1 : 0;
                }
            }
        }

        return ['rate' => $due > 0 ? min(0.99, ($events + self::UNSEEN_EVENTS) / $due) : null, 'events' => $events,
            'exposure' => $due];
    }

    /**
     * The life table of the subscriptions of one billing interval, those
     * $keep takes (all when null).
     *
     * @param ?callable(int): bool $keep
     */
    public static function lifeTable(History $h, bool $annual, ?callable $keep = null): LifeTable
    {
        $table = new LifeTable();
        foreach ($h->subStart as $i => $_) {
            if ($h->subAnnual[$i] !== $annual || ($keep !== null && !$keep($i))) {
                continue;
            }
            $o = self::observe($h, $i);
            $table->add($o['payments'], $o['churned'], $o['entered']);
        }

        return $table;
    }

    /**
     * The report's churn as of the history's now: monthly subscriptions'
     * cancellations in the last WINDOW_DAYS over the months they billed in
     * that window.
     *
     * @return array{events: float, exposure: float, rate: ?float}
     */
    public static function windowChurn(History $h): array
    {
        $windowStart = $h->now - self::WINDOW_DAYS * 86400;
        $events = 0.0;
        $seconds = 0.0;
        foreach ($h->subStart as $i => $start) {
            if ($h->subAnnual[$i]) {
                continue;
            }
            $end = $h->subEnd[$i];
            if ($end !== 0 && $end >= $windowStart && $start <= $end) {
                $events += 1;
            }
            $seconds += max(0, min($end !== 0 ? $end : $h->now, $h->now) - max($start, $windowStart));
        }
        $exposure = $seconds / History::MONTH_SECONDS;

        return [
            'events' => $events,
            'exposure' => $exposure,
            'rate' => $exposure > 0 ? min(0.99, ($events + self::UNSEEN_EVENTS) / $exposure) : null,
        ];
    }

    /**
     * Revenue per billing subscription by month of tenure: the first
     * month's (`first`, from the subscriptions that began in the last
     * RECENT_MONTHS whose first month has ended, or all), the step from
     * the first month to the second (`step`: an introductory price or a
     * setup fee is in the first), and the monthly growth after that
     * (`growth`: expansion less contraction of those who stay), each from
     * months of tenure that have ended. Yearly plans are read at tenure 0,
     * 12, 24, and grow by `step` a renewal.
     *
     * @return array{first: ?float, step: float, growth: float, first_count: int, first_sd: float}
     */
    public static function revenueCurve(History $h, bool $annual): array
    {
        $nowBlock = History::block($h->now);
        // Billing subscriptions at each tenure month by the block they began in.
        $alive = [];
        foreach ($h->subStart as $i => $start) {
            if ($h->subAnnual[$i] !== $annual) {
                continue;
            }
            $o = self::observe($h, $i);
            $c = History::block($start);
            $months = $annual ? $o['payments'] * 12 : $o['payments'];
            for ($t = 0; $t < min($months, self::CURVE_MONTHS + 1); $t += $annual ? 12 : 1) {
                $alive[$c][$t] = ($alive[$c][$t] ?? 0) + 1;
            }
        }
        $revenue = $h->revenue[$annual ? 1 : 0];
        $ended = static fn (int $c, int $t): bool => $c + $t + 2 <= $nowBlock;
        $per = static function (int $t, ?int $since = null) use ($alive, $revenue, $ended): array {
            $rev = 0.0;
            $n = 0;
            foreach ($alive as $c => $byT) {
                if (($since === null || $c >= $since) && $ended($c, $t) && isset($byT[$t])) {
                    $rev += $revenue[$c][$t] ?? 0.0;
                    $n += $byT[$t];
                }
            }

            return [$rev, $n];
        };
        [$rev0, $n0] = $per(0, $nowBlock - self::RECENT_MONTHS - 2);
        if ($n0 < 10) {
            [$rev0, $n0] = $per(0);
        }
        $first = $n0 > 0 ? $rev0 / $n0 : null;
        // The spread of first payments, for how well `first` is measured.
        $firsts = [];
        foreach ($h->subStart as $i => $_) {
            if ($h->subAnnual[$i] === $annual) {
                $firsts[] = $h->subFirst[$i];
            }
        }
        $sd = 0.0;
        if (count($firsts) > 1) {
            $m = array_sum($firsts) / count($firsts);
            $sd = sqrt(array_sum(array_map(static fn (float $x): float => ($x - $m) ** 2, $firsts)) / (count($firsts) - 1));
        }
        $stepFrom = $annual ? 12 : 1;
        $step = self::pairedRatio($alive, $revenue, $ended, 0, $stepFrom);
        $growth = 0.0;
        if (!$annual) {
            $logs = 0.0;
            $weights = 0.0;
            for ($t = 1; $t < self::CURVE_MONTHS - 1; $t++) {
                $ratio = self::pairedRatio($alive, $revenue, $ended, $t, $t + 1, $weight);
                if ($ratio !== null && $weight > 0) {
                    $logs += $weight * log($ratio);
                    $weights += $weight;
                }
            }
            if ($weights > 0) {
                $growth = max(-self::MAX_GROWTH, min(self::MAX_GROWTH, exp($logs / $weights) - 1));
            }
        }

        return [
            'first' => $first,
            'step' => $step === null ? 1.0 : max(0.2, min(5.0, $step)),
            'growth' => $growth,
            'first_count' => $n0,
            'first_sd' => $sd,
        ];
    }

    /**
     * Revenue per billing subscription at tenure $to over that at $from,
     * over the blocks where both months have ended.
     *
     * @param array<int, array<int, int>> $alive
     * @param array<int, array<int, float>> $revenue
     * @param callable(int, int): bool $ended
     */
    private static function pairedRatio(array $alive, array $revenue, callable $ended, int $from, int $to, ?float &$weight = null): ?float
    {
        $rf = 0.0;
        $nf = 0;
        $rt = 0.0;
        $nt = 0;
        foreach ($alive as $c => $byT) {
            if ($ended($c, $to) && isset($byT[$from], $byT[$to])) {
                $rf += $revenue[$c][$from] ?? 0.0;
                $nf += $byT[$from];
                $rt += $revenue[$c][$to] ?? 0.0;
                $nt += $byT[$to];
            }
        }
        $weight = (float) $nt;
        if ($nf < 5 || $nt < 5 || !($rf > 0) || !($rt > 0)) {
            return null;
        }

        return ($rt / $nt) / ($rf / $nf);
    }

    /**
     * Revenue a billing subscriber brings at tenure month $t, from a curve.
     *
     * @param array{first: ?float, step: float, growth: float} $curve
     */
    public static function revenueAt(array $curve, int $t, bool $annual = false): float
    {
        $first = (float) $curve['first'];
        if ($annual) {
            return $t % 12 === 0 ? $first * $curve['step'] ** intdiv($t, 12) : 0.0;
        }

        return $t === 0 ? $first : $first * $curve['step'] * (1 + $curve['growth']) ** ($t - 1);
    }

    /**
     * Survival after each number of renewals 0 .. $n from per-renewal
     * hazards, each multiplied by $multiplier (at most 0.999).
     *
     * @param list<float> $hazards
     * @return list<float>
     */
    public static function survival(array $hazards, int $n, float $multiplier = 1.0): array
    {
        $s = [1.0];
        $last = count($hazards) - 1;
        for ($t = 0; $t < $n; $t++) {
            $h = min(0.999, max(0.0, $multiplier * $hazards[min($t, $last)]));
            $s[] = $s[$t] * (1 - $h);
        }

        return $s;
    }
}
