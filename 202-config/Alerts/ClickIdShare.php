<?php

declare(strict_types=1);

namespace Prosper202\Alerts;

/**
 * The decision behind the missing click id alert, on counts alone (no
 * database), so it can be run hour by hour over simulated traffic
 * (ClickIdShareSimulationTest).
 *
 * What a traffic source is expected to send is its own history at the same
 * hours: for each of the BASELINE_DAYS days before, its real clicks in the
 * RECENT_HOURS ending at this time of day. A day with at least
 * MIN_DAY_CLICKS of them gives a share carrying the family's id; the usual
 * share is the upper median of those days' shares (at least MIN_BASELINE_DAYS
 * of them and MIN_BASELINE_CLICKS clicks in all), so an outage that has
 * lasted fewer than half of those days does not lower it, and the family is
 * expected when it is at least BASELINE_SHARE.
 *
 * The recent clicks come in hourly buckets, the latest first. Each suffix
 * (the last hour, the last two, ... the last RECENT_HOURS) is tested against
 * DROP_FACTOR of the usual share with an exact binomial test, in both
 * directions, the shortest first: the first suffix whose clicks are
 * significantly below it is a drop, the first significantly above it is
 * clear, and neither is no answer yet. ALPHA is split over the
 * 2 × RECENT_HOURS tests (Bonferroni), so a source whose share really is at
 * half its usual one is called dropped in fewer than ALPHA of the hourly
 * runs, and a source at its usual share far less often than that.
 *
 * An incident opens the hour a family of a source is first called dropped
 * and closes the first hour it is called clear; an hour with no answer
 * leaves it as it is, for at most BASELINE_DAYS. The alert's incident key is the latest opening among
 * the families dropped now, so a source that starts failing during another
 * source's incident, or the same source failing again after it recovered,
 * is told again, and a continuing incident is not.
 */
final class ClickIdShare
{
    public const RECENT_HOURS = 6;
    public const BASELINE_DAYS = 7;
    public const MIN_DAY_CLICKS = 10;
    public const MIN_BASELINE_DAYS = 2;
    public const MIN_BASELINE_CLICKS = 50;
    public const BASELINE_SHARE = 0.8;
    public const DROP_FACTOR = 0.5;
    /** The chance, per family of a source and hourly run, of a call against a share at DROP_FACTOR of the usual. */
    public const ALPHA = 0.001;

    private function __construct()
    {
    }

    /**
     * The usual share from the days before, or null when they are too few
     * to tell.
     *
     * @param list<array{0: int, 1: int}> $days [clicks, clicks with the id], one per day
     */
    public static function baseline(array $days): ?float
    {
        $shares = [];
        $clicks = 0;
        foreach ($days as [$n, $x]) {
            if ($n < self::MIN_DAY_CLICKS) {
                continue;
            }
            $shares[] = $x / $n;
            $clicks += $n;
        }
        if (count($shares) < self::MIN_BASELINE_DAYS || $clicks < self::MIN_BASELINE_CLICKS) {
            return null;
        }
        sort($shares);

        // The upper median: an outage only lowers a day's share, so of the
        // two middle days the higher is the one less likely to hold it.
        return $shares[intdiv(count($shares), 2)];
    }

    /**
     * Whether the recent clicks show the share dropped below DROP_FACTOR of
     * the usual one, recovered above it, or neither yet.
     *
     * @param list<array{0: int, 1: int}> $hours [clicks, clicks with the id], the latest hour first
     * @return array{state: string, hours: int, clicks: int, with_id: int, p: float}
     */
    public static function classify(array $hours, float $usual): array
    {
        $threshold = self::DROP_FACTOR * $usual;
        $alpha = self::ALPHA / (2 * self::RECENT_HOURS);
        $n = 0;
        $x = 0;
        foreach (array_slice($hours, 0, self::RECENT_HOURS) as $k => [$clicks, $withId]) {
            $n += $clicks;
            $x += $withId;
            if ($n === 0) {
                continue;
            }
            $low = self::binomialCdf($x, $n, $threshold);
            if ($low < $alpha) {
                return ['state' => 'dropped', 'hours' => $k + 1, 'clicks' => $n, 'with_id' => $x, 'p' => $low];
            }
            $high = self::binomialSf($x, $n, $threshold);
            if ($high < $alpha) {
                return ['state' => 'clear', 'hours' => $k + 1, 'clicks' => $n, 'with_id' => $x, 'p' => $high];
            }
        }

        return ['state' => 'unknown', 'hours' => 0, 'clicks' => $n, 'with_id' => $x, 'p' => 1.0];
    }

    /**
     * One hourly run for an account.
     *
     * @param array<int, array<int, array<string, int>>> $recent per source, per hour ago (0 the latest):
     *   ['clicks' => n, <family> => clicks with its id, ...]
     * @param array<int, array<int, array<string, int>>> $baseline per source, per day before (1..BASELINE_DAYS),
     *   the same counts
     * @param array<string, int> $open "source:family" => the hour index its incident opened
     * @param list<string> $families
     * @return array{
     *     dropped: list<array{ppc_network_id: int, family: string, hours: int, clicks: int, with_id: int,
     *         share: float, usual_share: float, p: float, since_hour: int}>,
     *     open: array<string, int>,
     *     key: ?int
     * }
     */
    public static function decide(array $recent, array $baseline, array $open, ?int $storedKey, int $hour, array $families): array
    {
        // An incident open longer than the days the usual share is read from
        // can no longer be called dropped as it stands: by its fourth day its
        // own share is the usual one. Kept that long, it is one the hourly
        // run never saw close (the run was off, or the source sent nothing),
        // and it must not pass a new drop off as itself.
        $open = array_filter($open, static fn (int $since): bool => $since > $hour - 24 * self::BASELINE_DAYS);
        $dropped = [];
        foreach ($baseline as $networkId => $days) {
            foreach ($families as $family) {
                $usual = self::baseline(array_map(
                    static fn (array $d): array => [$d['clicks'], $d[$family]],
                    array_values($days)
                ));
                if ($usual === null || $usual < self::BASELINE_SHARE) {
                    continue;
                }
                $hours = [];
                for ($ago = 0; $ago < self::RECENT_HOURS; $ago++) {
                    $row = $recent[$networkId][$ago] ?? null;
                    $hours[] = $row === null ? [0, 0] : [$row['clicks'], $row[$family]];
                }
                $verdict = self::classify($hours, $usual);
                $pair = $networkId . ':' . $family;
                if ($verdict['state'] === 'clear') {
                    unset($open[$pair]);
                } elseif ($verdict['state'] === 'dropped') {
                    $open[$pair] ??= $hour;
                    $dropped[] = [
                        'ppc_network_id' => $networkId,
                        'family' => $family,
                        'hours' => $verdict['hours'],
                        'clicks' => $verdict['clicks'],
                        'with_id' => $verdict['with_id'],
                        'share' => $verdict['with_id'] / $verdict['clicks'],
                        'usual_share' => $usual,
                        'p' => $verdict['p'],
                        'since_hour' => $open[$pair],
                    ];
                }
            }
        }
        if ($dropped === []) {
            return ['dropped' => [], 'open' => $open, 'key' => null];
        }
        $key = max(array_column($dropped, 'since_hour'));
        if ($storedKey !== null && $storedKey >= $key) {
            // Every family dropped now opened at or before the incident last
            // told: each was named the hour it opened.
            $key = $storedKey;
        }

        return ['dropped' => $dropped, 'open' => $open, 'key' => $key];
    }

    /** P(X ≤ x) for X ~ Binomial(n, p). */
    public static function binomialCdf(int $x, int $n, float $p): float
    {
        if ($x < 0) {
            return 0.0;
        }
        if ($x >= $n || $p <= 0.0) {
            return 1.0;
        }
        if ($p >= 1.0) {
            return 0.0;
        }

        return min(1.0, exp(self::logSumPmf(0, $x, $n, $p)));
    }

    /** P(X ≥ x) for X ~ Binomial(n, p). */
    public static function binomialSf(int $x, int $n, float $p): float
    {
        if ($x <= 0) {
            return 1.0;
        }
        if ($x > $n || $p <= 0.0) {
            return 0.0;
        }
        if ($p >= 1.0) {
            return 1.0;
        }

        return min(1.0, exp(self::logSumPmf($x, $n, $n, $p)));
    }

    /** log of the sum of Binomial(n, p)'s probabilities from $from to $to, in log space so nothing underflows. */
    private static function logSumPmf(int $from, int $to, int $n, float $p): float
    {
        $logP = log($p);
        $logQ = log1p(-$p);
        $log = $n * $logQ;              // log P(X = 0)
        $max = -INF;
        $terms = [];
        for ($i = 0; $i <= $to; $i++) {
            if ($i >= $from) {
                $terms[] = $log;
                $max = max($max, $log);
            }
            if ($i < $n) {
                $log += log($n - $i) - log($i + 1) + $logP - $logQ;
            }
        }
        $sum = 0.0;
        foreach ($terms as $t) {
            $sum += exp($t - $max);
        }

        return $max + log($sum);
    }
}
