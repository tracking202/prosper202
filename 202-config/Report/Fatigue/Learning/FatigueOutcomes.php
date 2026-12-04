<?php

declare(strict_types=1);

namespace Prosper202\Report\Fatigue\Learning;

/**
 * What happened to each ad after each past day, from its own counts, with
 * no model in between: the labels the replay is graded on.
 *
 * An ad's day d compares its rate over the WINDOW days after d with its rate
 * over the WINDOW days up to d, beside the same comparison for the account's
 * other ads (so a season or an audience shift every ad shared is not taken
 * for wear). The ratio is tested exactly: given the ad's events in both
 * windows, those after d are binomial, with the share the ratio and the two
 * windows' exposures imply. Counts are scaled down by the ad's dispersion
 * (how much more its days vary than counting explains, from the account's
 * extra variation and the ad's events a day), so a noisy or busy ad needs
 * more events to be sure. Each window is two whole
 * weeks, so a weekday cycle cancels.
 *
 *  - fell: the ratio is below FELL with 95% confidence (one-sided);
 *  - steady: it is above FELL with 95% confidence;
 *  - unclear: neither, or too little in either window to say.
 *
 * FELL is about 3.5% a week over the two weeks between the windows' middles.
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

    /** Each one-sided test's confidence. */
    public const float CONFIDENCE = 0.95;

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
        $last = min($to, $history['last'] - self::WINDOW);
        $labels = [];
        for ($d = $from; $d <= $last; $d++) {
            $sums = [];
            $totals = [0.0, 0.0, 0.0, 0.0];
            foreach ($series as $name => $rows) {
                $s = self::sums($rows, $d);
                if ($s === null) {
                    continue;
                }
                $sums[$name] = $s;
                for ($i = 0; $i < 4; $i++) {
                    $totals[$i] += $s[$i];
                }
            }
            foreach ($sums as $name => [$cb, $eb, $cf, $ef, $days]) {
                $phi = self::dispersion($extra, ($cb + $cf) / $days);
                $labels[$d][$name] = self::test($cb, $eb, $cf, $ef, self::accountRatio($totals, $cb, $eb, $cf, $ef), $phi);
            }
        }

        return ['labels' => $labels, 'extra_variation' => $extra];
    }

    /**
     * The label of an ad whose window before held $cb events in $eb
     * exposures and whose window after held $cf in $ef, against the
     * account's ratio $r of after to before.
     */
    public static function test(float $cb, float $eb, float $cf, float $ef, float $r, float $phi): string
    {
        $n = (int) round(($cb + $cf) / $phi);
        $k = (int) round($cf / $phi);
        if ($n < 1 || $eb <= 0 || $ef <= 0) {
            return self::UNCLEAR;
        }
        $k = min($k, $n);
        // The share of the events after d if the ad's ratio, beside the account's, were FELL_RATIO.
        $after = $ef * $r * self::FELL_RATIO;
        $p = $after / ($eb + $after);
        $alpha = 1 - self::CONFIDENCE;
        if (self::atMost($k, $n, $p) < $alpha) {
            return self::FELL;
        }
        if ($k > 0 && 1 - self::atMost($k - 1, $n, $p) < $alpha) {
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
        $total = [];
        foreach ($history['ads'] as $k => $ad) {
            foreach ($ad['days'] as $r) {
                $d = (int) $r['d'];
                $series[$k][$d] = $r;
                $total[$d][0] = ($total[$d][0] ?? 0.0) + $r['clicks'];
                $total[$d][1] = ($total[$d][1] ?? 0.0) + $r['impr'];
            }
        }
        $weeks = [];
        foreach ($series as $rows) {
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
                    $shift[$d] = [$total[$d][0] - $rows[$d]['clicks'], $total[$d][1] - $rows[$d]['impr']];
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
                    $weight[$d] = $rows[$d]['impr'] * $move;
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
     * days with exposures in both.
     *
     * @param array<int, array<string, int|float>> $rows
     * @return ?array{0: float, 1: float, 2: float, 3: float, 4: int}
     */
    private static function sums(array $rows, int $d): ?array
    {
        $out = [0.0, 0.0, 0.0, 0.0];
        $days = [0, 0];
        for ($k = $d - self::WINDOW + 1; $k <= $d + self::WINDOW; $k++) {
            $r = $rows[$k] ?? null;
            if ($r === null || $r['impr'] <= 0) {
                continue;
            }
            $side = $k <= $d ? 0 : 1;
            $out[2 * $side] += $r['clicks'];
            $out[2 * $side + 1] += $r['impr'];
            $days[$side]++;
        }

        return $days[0] < self::MIN_DAYS || $days[1] < self::MIN_DAYS ? null : [...$out, $days[0] + $days[1]];
    }

    /**
     * The other ads' rate after over their rate before, pooled; 1 when they
     * have none to compare.
     *
     * @param array{0: float, 1: float, 2: float, 3: float} $totals
     */
    private static function accountRatio(array $totals, float $cb, float $eb, float $cf, float $ef): float
    {
        $ocb = $totals[0] - $cb;
        $oeb = $totals[1] - $eb;
        $ocf = $totals[2] - $cf;
        $oef = $totals[3] - $ef;
        if ($ocb <= 0 || $oeb <= 0 || $ocf <= 0 || $oef <= 0) {
            return 1.0;
        }

        return ($ocf / $oef) / ($ocb / $oeb);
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
