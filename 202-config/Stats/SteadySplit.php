<?php

declare(strict_types=1);

namespace Prosper202\Stats;

/**
 * Whether a split's visitors arrived as its weights say on every day they
 * are counted from: each visitor is drawn at random by weight
 * (getSplitTestValue()), so other weights show in the counts.
 *
 * Asked of a rule whose split has no time recorded. Two splits put together
 * can call a winner neither had; the total alone does not show it, since
 * 70/30 and then 30/70 add up to 50/50.
 *
 * Each run of days is tested against the weights: each day alone, where a
 * large change shows, and every stretch of them, where one of a few points
 * does. Days with few visitors are joined until every version expects 5. The
 * test is the likelihood-ratio chi-square, whose far tail holds at small
 * expected counts where Pearson's refuses too often, at ALPHA over the number
 * of runs (Bonferroni). A visitor on a version the weights send nobody to is
 * proof on its own.
 *
 * Not seen: a change that kept the weights (a destination's address, the
 * criteria), and one too small, or too short, for its visitors to show.
 */
final class SteadySplit
{
    /** The share of steady splits one reading may refuse. */
    public const ALPHA = 0.0005;
    private const EXPECTED = 5;

    private function __construct()
    {
    }

    /**
     * The first day from which every run of days fits the weights: the first
     * given when all do, null when not even the last day does.
     *
     * @param array<string, array<array-key, int>> $days visitors by day (Y-m-d, oldest first) and version
     * @param array<array-key, int> $weights by version, those above 0 that can be sent a visitor
     */
    public static function since(array $days, array $weights): ?string
    {
        $total = array_sum($weights);
        $shares = array_values(array_map(static fn (int $w): float => $w / $total, $weights));
        $counts = [];
        foreach ($days as $day => $visitors) {
            if (array_filter(array_diff_key($visitors, $weights)) !== []) {
                $counts = [];
                continue;
            }
            $counts[$day] = array_values(array_replace(array_fill_keys(array_keys($weights), 0), array_intersect_key($visitors, $weights)));
        }
        $since = null;
        $groups = array_reverse(self::joined($counts, min($shares)), true);
        $later = [];
        $worst = 0.0;
        foreach ($groups as $day => $group) {
            // The runs that start here: this group, and with each more after it.
            array_unshift($later, $group);
            $run = array_fill(0, count($shares), 0);
            foreach ($later as $next) {
                foreach ($next as $i => $n) {
                    $run[$i] += $n;
                }
                $worst = max($worst, self::distance($run, $shares));
            }
            $runs = count($later) * (count($later) + 1) / 2;
            if (count($shares) < 2 || Distributions::chiSquareSurvival($worst, count($shares) - 1) >= self::ALPHA / $runs) {
                $since = $day;
            }
        }

        return $since;
    }

    /**
     * The days in order, joined until the least version of each group expects
     * EXPECTED, by the first day of each.
     *
     * @param array<string, list<int>> $days
     * @return array<string, list<int>>
     */
    private static function joined(array $days, float $least): array
    {
        $groups = [];
        $open = $last = null;
        foreach ($days as $day => $visitors) {
            $open ??= $day;
            $groups[$open] = isset($groups[$open]) ? self::sum($groups[$open], $visitors) : $visitors;
            if (array_sum($groups[$open]) * $least >= self::EXPECTED) {
                $last = $open;
                $open = null;
            }
        }
        if ($open !== null && $last !== null) {
            // The last days' few visitors go with those before them.
            $groups[$last] = self::sum($groups[$last], $groups[$open]);
            unset($groups[$open]);
        }

        return $groups;
    }

    /**
     * How far counts are from the weights: 2 times the sum of each times the log of it over what the weights expect.
     *
     * @param list<int> $counts
     * @param list<float> $shares
     */
    private static function distance(array $counts, array $shares): float
    {
        $n = array_sum($counts);
        $g = 0.0;
        foreach ($counts as $i => $count) {
            if ($count > 0) {
                $g += $count * log($count / ($n * $shares[$i]));
            }
        }

        return 2 * $g;
    }

    /**
     * @param list<int> $a
     * @param list<int> $b
     * @return list<int>
     */
    private static function sum(array $a, array $b): array
    {
        return array_map(static fn (int $x, int $y): int => $x + $y, $a, $b);
    }
}
