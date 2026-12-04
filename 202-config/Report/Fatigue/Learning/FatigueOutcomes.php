<?php

declare(strict_types=1);

namespace Prosper202\Report\Fatigue\Learning;

/**
 * What happened to each ad after each past day, from its own counts, with
 * no model in between: the labels the replay is graded on.
 *
 * An ad's day d compares its rate over the WINDOW days after d with its rate
 * over the WINDOW days up to d: its own earlier level. Each window is two
 * whole weeks, so a weekday cycle cancels, and the swings every ad shared
 * for a few days (a holiday, a slow day on the platform) are taken out
 * (seasonOffsets()). Slower moves are not: an account-wide slide cannot be
 * told from wear every ad shares, and comparing with the other ads (or with
 * the newest ones) reads the second as steady, which is the costlier error
 * for a fatigue report. The ratio is tested exactly: given the ad's events
 * in both windows, those after d are binomial, with the share the ratio and
 * the two windows' exposures imply. Counts are scaled down by the ad's
 * dispersion (how much more its days vary than counting explains, from the
 * account's extra variation and the ad's events a day), so a noisy or busy
 * ad needs more events to be sure.
 *
 *  - fell: the ratio is below FELL_RATIO with CONFIDENCE_FELL (one-sided);
 *  - steady: it is above FELL_RATIO with CONFIDENCE_STEADY;
 *  - unclear: neither, too little in either window, or no other ad ran to
 *    read the shared swings from.
 *
 * FELL_RATIO is about 3.5% a week over the two weeks between the windows'
 * middles.
 */
final class FatigueOutcomes
{
    public const string FELL = 'fell';
    public const string STEADY = 'steady';
    public const string UNCLEAR = 'unclear';

    /** Days in each window, before and after the day graded. */
    public const int WINDOW = 14;

    /** The ratio of after to before, beside the account's, below which an ad fell. */
    public const float FELL_RATIO = 0.93;

    /** The one-sided confidence a fall needs. */
    public const float CONFIDENCE_FELL = 0.975;

    /** The one-sided confidence a steady day needs. */
    public const float CONFIDENCE_STEADY = 0.95;

    /** Days either side of a day its ad's local level is read over (seasonOffsets()). */
    private const int LEVEL_HALF = 7;

    /** Events an ad's local level needs before its day is read against it. */
    private const float LEVEL_EVENTS = 10.0;

    /** Days with exposures each window needs. */
    public const int MIN_DAYS = 7;

    /** The median of a chi-square on 6 degrees of freedom, over 6. */
    private const float CHI6_MEDIAN = 0.8914;

    /** Above this many (scaled) events with enough spread, the normal approximation stands in for the exact sum. */
    private const float NORMAL_VARIANCE = 25.0;

    private function __construct()
    {
    }

    /**
     * Each ad's label on each day from $from to $to whose WINDOW days after
     * are in the history.
     *
     * @param array{ads: list<array{name: string, days: list<array<string, int|float>>}>, last: int} $history
     * @return array{labels: array<int, array<string, string>>, extra_variation: float}
     */
    public static function label(array $history, int $from, int $to): array
    {
        $extra = self::extraVariation($history);
        $series = [];
        foreach ($history['ads'] as $ad) {
            $byDay = [];
            foreach ($ad['days'] as $r) {
                $byDay[(int) $r['d']] = $r;
            }
            $series[$ad['name']] = $byDay;
        }
        $offsets = self::seasonOffsets($series, $extra);
        $last = min($to, $history['last'] - self::WINDOW);
        $labels = [];
        for ($d = $from; $d <= $last; $d++) {
            foreach ($series as $name => $rows) {
                $s = self::sums($rows, $offsets[$name], $d);
                if ($s === null) {
                    continue;
                }
                [$cb, $eb, $cf, $ef, $days, $season] = $s;
                $labels[$d][$name] = $season === null
                    ? self::UNCLEAR
                    : self::test($cb, $eb, $cf, $ef, $season, self::dispersion($extra, ($cb + $cf) / $days));
            }
        }

        return ['labels' => $labels, 'extra_variation' => $extra];
    }

    /**
     * The label of an ad whose window before held $cb events in $eb
     * exposures and whose window after held $cf in $ef, the shared swings
     * moving it by $r (after over before).
     */
    public static function test(float $cb, float $eb, float $cf, float $ef, float $r, float $phi): string
    {
        $n = (int) round(($cb + $cf) / $phi);
        $k = (int) round($cf / $phi);
        if ($n < 1 || $eb <= 0 || $ef <= 0) {
            return self::UNCLEAR;
        }
        $k = min($k, $n);
        // The share of the events after d if the ad's own ratio were FELL_RATIO.
        $after = $ef * $r * self::FELL_RATIO;
        $p = $after / ($eb + $after);
        if (self::atMost($k, $n, $p) < 1 - self::CONFIDENCE_FELL) {
            return self::FELL;
        }
        if ($k > 0 && 1 - self::atMost($k - 1, $n, $p) < 1 - self::CONFIDENCE_STEADY) {
            return self::STEADY;
        }

        return self::UNCLEAR;
    }

    /**
     * How much more an ad's days vary than counting explains, as the
     * account's extra variation v: a day expecting m events varies by
     * m (1 + v m), so a busier ad varies more beyond counting (dispersion()).
     *
     * Each whole week of an ad with exposures every day is read against the
     * week's own rate, moved day by day as the account's other ads moved (so
     * a day or weekday every ad shared is not counted as noise): its
     * Pearson's chi-square over 6 degrees of freedom, over 0.891 (the median
     * of that ratio from counting alone), less 1 and over the week's mean
     * events a day, is that week's v. The median over weeks is the account's,
     * so a week an ad stepped down in is not read as noise; at least 0.
     *
     * @param array{ads: list<array{days: list<array<string, int|float>>}>} $history
     */
    public static function extraVariation(array $history): float
    {
        $series = [];
        foreach ($history['ads'] as $k => $ad) {
            foreach ($ad['days'] as $r) {
                $series[$k][(int) $r['d']] = $r;
            }
        }
        // Each ad's exposures weighted by its hours, in impressions (over its mean mix), so ads read by their
        // hours and ads read by their days add up in one unit.
        $hourly = array_map(self::hourly(...), $series);
        $scale = [];
        foreach ($series as $k => $rows) {
            $impr = $weighted = 0.0;
            foreach ($rows as $r) {
                $impr += $r['impr'];
                $weighted += self::exposure($r, $hourly[$k]);
            }
            $scale[$k] = $weighted > 0 ? $impr / $weighted : 1.0;
        }
        $total = [];
        foreach ($series as $k => $rows) {
            foreach ($rows as $d => $r) {
                $total[$d][0] = ($total[$d][0] ?? 0.0) + $r['clicks'];
                $total[$d][1] = ($total[$d][1] ?? 0.0) + self::exposure($r, $hourly[$k]) * $scale[$k];
            }
        }
        $weeks = [];
        foreach ($series as $k => $rows) {
            $start = min(array_keys($rows));
            $end = max(array_keys($rows));
            for ($w = $start; $w + 6 <= $end; $w += 7) {
                $c = 0.0;
                $shift = [];
                $oc = $oi = 0.0;
                for ($d = $w; $d < $w + 7; $d++) {
                    if (!isset($rows[$d]) || $rows[$d]['impr'] <= 0) {
                        continue 2;
                    }
                    $c += $rows[$d]['clicks'];
                    $shift[$d] = [$total[$d][0] - $rows[$d]['clicks'],
                        $total[$d][1] - self::exposure($rows[$d], $hourly[$k]) * $scale[$k]];
                    $oc += $shift[$d][0];
                    $oi += $shift[$d][1];
                }
                if ($c < 7) {
                    continue;
                }
                $weight = [];
                $sum = 0.0;
                for ($d = $w; $d < $w + 7; $d++) {
                    [$dc, $di] = $shift[$d];
                    // The other ads' day against their week; 1 where they had none to read.
                    $move = $oc > 0 && $di > 0 && $dc > 0 ? ($dc / $di) / ($oc / $oi) : 1.0;
                    $weight[$d] = self::exposure($rows[$d], $hourly[$k]) * $move;
                    $sum += $weight[$d];
                }
                $chi = 0.0;
                for ($d = $w; $d < $w + 7; $d++) {
                    $expected = $c * $weight[$d] / $sum;
                    $chi += ($rows[$d]['clicks'] - $expected) ** 2 / $expected;
                }
                $weeks[] = ($chi / 6 / self::CHI6_MEDIAN - 1) / ($c / 7);
            }
        }
        if ($weeks === []) {
            return 0.0;
        }
        sort($weeks);
        $n = count($weeks);
        $median = $n % 2 === 1 ? $weeks[intdiv($n, 2)] : ($weeks[$n / 2 - 1] + $weeks[$n / 2]) / 2;

        return max(0.0, $median);
    }

    /** How many times its count's variance a day expecting $perDay events has, at extra variation $extra. */
    public static function dispersion(float $extra, float $perDay): float
    {
        return 1 + $extra * max(0.0, $perDay);
    }

    /**
     * The ad's events and exposures before and after $d; null when either
     * window has fewer than MIN_DAYS days with exposures. The fifth is the
     * days with exposures in both, the sixth the shared swings' ratio over
     * them (after over before, each day weighted by the ad's exposures),
     * null when either window has fewer than MIN_DAYS days with a swing
     * read from another ad.
     *
     * @param array<int, array<string, int|float>> $rows
     * @param array<int, float> $offsets seasonOffsets()'s for this ad
     * @return ?array{0: float, 1: float, 2: float, 3: float, 4: int, 5: ?float}
     */
    private static function sums(array $rows, array $offsets, int $d): ?array
    {
        $out = [0.0, 0.0, 0.0, 0.0];
        $days = [0, 0];
        $read = [0, 0];
        $swing = [0.0, 0.0];
        $mixed = [0.0, 0.0];
        $hourly = self::hourly($rows);
        for ($k = $d - self::WINDOW + 1; $k <= $d + self::WINDOW; $k++) {
            $r = $rows[$k] ?? null;
            if ($r === null || $r['impr'] <= 0) {
                continue;
            }
            $side = $k <= $d ? 0 : 1;
            $out[2 * $side] += $r['clicks'];
            $out[2 * $side + 1] += $r['impr'];
            $days[$side]++;
            if (isset($offsets[$k])) {
                $read[$side]++;
            }
            $swing[$side] += $r['impr'] * ($offsets[$k] ?? 0.0);
            $mixed[$side] += self::exposure($r, $hourly);
        }
        if ($days[0] < self::MIN_DAYS || $days[1] < self::MIN_DAYS) {
            return null;
        }
        // A move to hours that click less is not wear (FatigueModel reads an ad known by the hour so).
        $season = $read[0] < self::MIN_DAYS || $read[1] < self::MIN_DAYS
            ? null
            : exp($swing[1] / $out[3] - $swing[0] / $out[1]) * ($mixed[1] / $out[3]) / ($mixed[0] / $out[1]);

        return [...$out, $days[0] + $days[1], $season];
    }

    /**
     * The swings every ad shared for a few days, as a log offset on each
     * ad's rate by day: each ad's day against its own level over the days
     * around it (LEVEL_HALF either side, so wear, a slide or a weekly cycle
     * stays in the level), averaged over the other ads that day (each
     * weighted by its precision, m / (1 + v m)), and shrunk by how much of
     * the day means is more than their noise. A day no other ad was read on
     * has no offset.
     *
     * @param array<string, array<int, array<string, int|float>>> $series each ad's days by day
     * @return array<string, array<int, float>>
     */
    public static function seasonOffsets(array $series, float $extra): array
    {
        $res = [];
        foreach ($series as $name => $rows) {
            $hourly = self::hourly($rows);
            foreach ($rows as $k => $r) {
                if ($r['impr'] <= 0) {
                    continue;
                }
                $c = $i = 0.0;
                for ($j = $k - self::LEVEL_HALF; $j <= $k + self::LEVEL_HALF; $j++) {
                    if (isset($rows[$j]) && $rows[$j]['impr'] > 0) {
                        $c += $rows[$j]['clicks'];
                        $i += self::exposure($rows[$j], $hourly);
                    }
                }
                if ($c < self::LEVEL_EVENTS) {
                    continue;
                }
                $mu = self::exposure($r, $hourly) * $c / $i;
                $res[$name][$k] = [log(($r['clicks'] + 0.5) / ($mu + 0.5)), $mu / (1 + $extra * $mu)];
            }
        }
        $sum = [];
        $weight = [];
        foreach ($res as $days) {
            foreach ($days as $k => [$e, $w]) {
                $sum[$k] = ($sum[$k] ?? 0.0) + $w * $e;
                $weight[$k] = ($weight[$k] ?? 0.0) + $w;
            }
        }
        $means = [];
        $noise = 0.0;
        foreach ($sum as $k => $v) {
            $means[] = $v / $weight[$k];
            $noise += 1 / $weight[$k];
        }
        $n = count($means);
        $shared = 0.0;
        if ($n > 1) {
            $mean = array_sum($means) / $n;
            $var = 0.0;
            foreach ($means as $m) {
                $var += ($m - $mean) ** 2;
            }
            $shared = max(0.0, $var / ($n - 1) - $noise / $n);
        }
        $out = [];
        foreach ($series as $name => $rows) {
            $own = $res[$name] ?? [];
            $out[$name] = [];
            foreach ($rows as $k => $_) {
                $s = ($sum[$k] ?? 0.0) - (isset($own[$k]) ? $own[$k][1] * $own[$k][0] : 0.0);
                $w = ($weight[$k] ?? 0.0) - (isset($own[$k]) ? $own[$k][1] : 0.0);
                if ($w <= 1e-12) {
                    continue;
                }
                $out[$name][$k] = $shared > 0 ? $shared / ($shared + 1 / $w) * ($s / $w) : 0.0;
            }
        }

        return $out;
    }

    /**
     * Whether every day the ad showed is known by the hour (a day's `mix`,
     * the rate its hours predict): an ad with any day without is read by
     * its days, as FatigueModel reads the ledger.
     *
     * @param array<int, array<string, mixed>> $rows
     */
    public static function hourly(array $rows): bool
    {
        if ($rows === []) {
            return false;
        }
        foreach ($rows as $r) {
            if ($r['impr'] > 0 && !(($r['mix'] ?? 0) > 0)) {
                return false;
            }
        }

        return true;
    }

    /**
     * A day's exposures weighted by the rate its hours predict, for an ad
     * read by its hours.
     *
     * @param array<string, mixed> $r
     */
    private static function exposure(array $r, bool $hourly): float
    {
        return $r['impr'] * ($hourly ? (float) $r['mix'] : 1.0);
    }

    /** P(X <= k) for X binomial(n, p): exact while the spread is small, normal with continuity correction past it. */
    private static function atMost(int $k, int $n, float $p): float
    {
        $var = $n * $p * (1 - $p);
        if ($var < self::NORMAL_VARIANCE) {
            return BinomialBound::cdf($k, $n, $p);
        }

        return self::normalCdf(($k + 0.5 - $n * $p) / sqrt($var));
    }

    /** The standard normal distribution function (Abramowitz and Stegun 7.1.26, error under 1.5e-7). */
    public static function normalCdf(float $z): float
    {
        $x = abs($z) / M_SQRT2;
        $t = 1 / (1 + 0.3275911 * $x);
        $erf = 1 - ((((1.061405429 * $t - 1.453152027) * $t + 1.421413741) * $t - 0.284496736) * $t + 0.254829592)
            * $t * exp(-$x * $x);

        return $z >= 0 ? (1 + $erf) / 2 : (1 - $erf) / 2;
    }
}
