<?php

declare(strict_types=1);

namespace Prosper202\AccountHealth;

/**
 * Which rows (keywords, search terms, campaigns) spent with no sales by
 * more than chance, and what that spend is likely to be worth.
 *
 * A row is compared with the other rows counted the same way (Prosper202's
 * tracked sales, or Google's conversions): the null is that it sells at
 * their rate per unit of exposure. Exposure is the row's cost times the
 * share of its clicks whose sales are counted (TrackedSales' coverage; 1 for
 * Google's own count), so a keyword Prosper202 saw 55% of the clicks of is
 * expected 55% of the sales. Given the group's sales T, a row's sales under
 * the null are binomial with T trials and the row's share of the group's
 * exposure, so its chance of none is (1 - share)^T: exact for any T, and it
 * carries the uncertainty of the group's own rate, which a plug-in Poisson
 * would not. Every row with exposure is a test (a row with sales has p = 1),
 * and Benjamini-Hochberg at FDR over all of them decides which are flagged:
 * among 200 keywords that all sell alike, at most about FDR of the
 * exports would show one flagged.
 *
 * A flagged row's money is its spend less what that spend is likely to be
 * worth at the group's average cost per sale. Its rate is shrunk toward the
 * group's (empirical Bayes: a gamma prior of strength alpha, in sales'
 * worth, estimated by moments from how much the rows' sales vary beyond
 * Poisson, within ALPHA_MIN..ALPHA_MAX), so a row expected 3 sales that had
 * none is likely worth alpha / (alpha + 3) of the average, not nothing.
 */
final class ZeroSales
{
    /** The false discovery rate the flagged rows are held to. */
    public const float FDR = 0.05;

    /** The prior's strength is estimated within these bounds (sales' worth). */
    public const float ALPHA_MIN = 0.5;
    public const float ALPHA_MAX = 10.0;

    private function __construct()
    {
    }

    /**
     * @param array<int|string, array{cost: float, cover: float, sales: float, group: string, test: bool}> $rows
     *     cost and sales finite and >= 0, cover above 0; rows with test false shape the rates only
     * @return array{
     *     rows: array<int|string, array{expected: float, p: float, flagged: bool, money: float}>,
     *     flagged: int, tested: int, alpha: array<string, float>
     * } columns()'s answer, a row at a time
     */
    public static function judge(array $rows): array
    {
        $groups = [];
        foreach ($rows as $key => $r) {
            $groups[$r['group']]['cost'][$key] = $r['cost'];
            $groups[$r['group']]['cover'][$key] = $r['cover'];
            $groups[$r['group']]['sales'][$key] = $r['sales'];
            $groups[$r['group']]['test'][$key] = $r['test'];
        }

        $j = self::columns($groups);
        $out = [];
        foreach ($j['p'] as $key => $p) {
            $out[$key] = [
                'expected' => $j['expected'][$key],
                'p' => $p,
                'flagged' => isset($j['money'][$key]),
                'money' => $j['money'][$key] ?? 0.0,
            ];
        }

        return ['rows' => $out, 'flagged' => count($j['money']), 'tested' => $j['tested'], 'alpha' => $j['alpha']];
    }

    /**
     * judge() over rows given as columns, one set per group, keyed alike:
     * an export can hold tens of thousands of rows, and a column of floats
     * takes a fraction of the memory of a row array per row.
     *
     * @param array<string, array{
     *     cost: array<int|string, float>, cover: array<int|string, float>,
     *     sales: array<int|string, float>, test: array<int|string, bool>
     * }> $groups
     * @return array{
     *     expected: array<int|string, float>, p: array<int|string, float>,
     *     money: array<int|string, float>, tested: int, alpha: array<string, float>
     * } expected and p: of each tested row with no sales in a group that sold
     *   (the rows that can be flagged), its sales at the others' rate and its
     *   chance of none; money: of the flagged rows only, in the same order;
     *   tested counts every tested row with spend in such a group
     */
    public static function columns(array $groups): array
    {
        $expected = $p = $money = [];
        $alphas = [];
        $tested = 0;
        foreach ($groups as $name => $g) {
            $x = 0.0;
            $t = 0.0;
            foreach ($g['cost'] as $key => $cost) {
                $cover = $g['cover'][$key];
                $sales = $g['sales'][$key];
                $finite = is_finite($cost) && is_finite($sales) && is_finite($cover);
                if (!$finite || $cost < 0 || $sales < 0 || $cover <= 0) {
                    throw new \InvalidArgumentException("Row $key: cost, sales and cover must be finite, cover > 0");
                }
                if ($cost <= 0) {
                    continue; // no exposure: neither its spend nor its sales say anything about a rate
                }
                $x += $cost * $cover;
                $t += $sales;
            }
            if ($t <= 0 || $x <= 0) {
                continue; // nothing to compare against
            }
            $alpha = self::alpha($g, $t / $x);
            $alphas[$name] = $alpha;
            foreach ($g['cost'] as $key => $cost) {
                if ($cost <= 0 || !$g['test'][$key]) {
                    continue;
                }
                $tested++;
                if ($g['sales'][$key] > 0) {
                    continue; // p = 1: a row with sales is never flagged
                }
                $xi = $cost * $g['cover'][$key];
                $rest = $x - $xi;
                // The others' rate; with no other exposure the row is the group.
                $expected[$key] = $rest > 0 ? $xi * $t / $rest : 0.0;
                $p[$key] = (1 - $xi / $x) ** $t;
                // Spend less its likely worth: cost × (1 − α / (α + expected)).
                $money[$key] = $cost * $expected[$key] / ($alpha + $expected[$key]);
            }
        }

        // Every tested row is one of the m tests; those with sales sit at p = 1.
        $flagged = self::benjaminiHochberg($p, self::FDR, $tested);

        return ['expected' => $expected, 'p' => $p, 'money' => array_intersect_key($money, $flagged), 'tested' => $tested, 'alpha' => $alphas];
    }

    /**
     * The keys whose p-value Benjamini-Hochberg rejects at $q, of $m tests
     * (count($p) when null; more when the rest are known to be p = 1).
     *
     * @param array<int|string, float> $p
     * @return array<int|string, true>
     */
    public static function benjaminiHochberg(array $p, float $q, ?int $m = null): array
    {
        $m ??= count($p);
        if ($m < count($p)) {
            throw new \InvalidArgumentException("$m tests cannot hold " . count($p) . ' p-values');
        }
        if ($p === []) {
            return [];
        }
        asort($p);
        $keys = array_keys($p);
        $cut = -1;
        $rank = 0;
        foreach ($p as $value) {
            $rank++;
            if ($value <= $q * $rank / $m) {
                $cut = $rank;
            }
        }
        $out = [];
        for ($i = 0; $i < $cut; $i++) {
            $out[$keys[$i]] = true;
        }

        return $out;
    }

    /**
     * The gamma prior's shape for the rows' rates relative to the group's:
     * 1 / (their variance beyond Poisson), by moments, within the bounds.
     *
     * @param array{cost: array<int|string, float>, cover: array<int|string, float>, sales: array<int|string, float>} $g
     */
    private static function alpha(array $g, float $rate): float
    {
        $num = 0.0;
        $den = 0.0;
        foreach ($g['cost'] as $key => $cost) {
            if ($cost <= 0) {
                continue;
            }
            $mean = $rate * $cost * $g['cover'][$key];
            $num += ($g['sales'][$key] - $mean) ** 2 - $mean;
            $den += $mean ** 2;
        }
        $variance = $den > 0 ? $num / $den : 0.0;

        return $variance > 1 / self::ALPHA_MAX ? max(self::ALPHA_MIN, 1 / $variance) : self::ALPHA_MAX;
    }
}
