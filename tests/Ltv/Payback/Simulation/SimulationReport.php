<?php

declare(strict_types=1);

namespace Tests\Ltv\Payback\Simulation;

/**
 * The simulation study's figures: per kind of book and over all, before
 * and after, the median signed and absolute error of LTV and of LTV:CAC
 * against the truth, how often the true LTV:CAC fell inside the 80% range,
 * the median width of that range (high over low), and how often the
 * verdict was a confident call (keep, scale or cut) on the right side of
 * break-even, and a wrong one.
 */
final class SimulationReport
{
    /** @param list<array<string, mixed>> $rows */
    public static function metrics(array $rows, string $which): array
    {
        $bias = [];
        $abs = [];
        $ratioAbs = [];
        $ratioBias = [];
        $covered = 0;
        $ranged = 0;
        $widths = [];
        $right = 0;
        $wrong = 0;
        $judged = 0;
        foreach ($rows as $r) {
            $f = $r[$which];
            if ($f['ltv'] === null || !($f['ltv'] > 0)) {
                continue;
            }
            $judged++;
            $e = $f['ltv'] / $r['truth_ltv'] - 1;
            $bias[] = $e;
            $abs[] = abs($e);
            if ($f['ltv_cac'] !== null) {
                $re = $f['ltv_cac'] / $r['truth_ltv_cac'] - 1;
                $ratioBias[] = $re;
                $ratioAbs[] = abs($re);
            }
            if ($f['ltv_cac_low'] !== null && $f['ltv_cac_high'] !== null) {
                $ranged++;
                $covered += $r['truth_ltv_cac'] >= $f['ltv_cac_low'] && $r['truth_ltv_cac'] <= $f['ltv_cac_high'] ? 1 : 0;
                if ($f['ltv_cac_low'] > 0) {
                    $widths[] = $f['ltv_cac_high'] / $f['ltv_cac_low'];
                }
            }
            $confident = in_array($f['verdict'], ['keep', 'scale', 'cut'], true);
            if ($confident) {
                $says = $f['verdict'] === 'cut' ? 'below' : 'above';
                $is = $r['truth_ltv_cac'] >= 1 ? 'above' : 'below';
                $says === $is ? $right++ : $wrong++;
            }
        }

        return [
            'rows' => count($rows),
            'judged' => $judged,
            'ltv_median_bias' => self::median($bias),
            'ltv_median_abs_error' => self::median($abs),
            'ltv_cac_median_bias' => self::median($ratioBias),
            'ltv_cac_median_abs_error' => self::median($ratioAbs),
            'coverage_80' => $ranged > 0 ? $covered / $ranged : null,
            'range_width' => self::median($widths),
            'confident_right' => $judged > 0 ? $right / count($rows) : null,
            'confident_wrong' => $judged > 0 ? $wrong / count($rows) : null,
        ];
    }

    /** @param list<array<string, mixed>> $results */
    public static function table(array $results, bool $newSource): string
    {
        $groups = [];
        foreach ($results as $r) {
            $key = $newSource ? sprintf('day %3d %s', $r['since_days'], $r['early'] ? 'week-one on ' : 'week-one off')
                : $r['kind'];
            $groups[$key][] = $r;
        }
        if (!$newSource) {
            $groups['ALL'] = $results;
        }
        $out = sprintf("%-22s %-6s %5s %9s %9s %9s %9s %7s %7s %7s %7s\n", 'group', 'set', 'rows', 'LTV bias', 'LTV |e|',
            'L:C bias', 'L:C |e|', 'cov80', 'width', 'right', 'wrong');
        foreach ($groups as $key => $rows) {
            foreach (['before', 'after'] as $which) {
                $m = self::metrics($rows, $which);
                $out .= sprintf(
                    "%-22s %-6s %5d %9s %9s %9s %9s %7s %7s %7s %7s\n",
                    $key,
                    $which,
                    $m['judged'],
                    self::pct($m['ltv_median_bias']),
                    self::pct($m['ltv_median_abs_error']),
                    self::pct($m['ltv_cac_median_bias']),
                    self::pct($m['ltv_cac_median_abs_error']),
                    self::pct($m['coverage_80']),
                    $m['range_width'] === null ? '-' : number_format($m['range_width'], 2),
                    self::pct($m['confident_right']),
                    self::pct($m['confident_wrong'])
                );
            }
        }

        return $out;
    }

    /** @param list<float> $xs */
    private static function median(array $xs): ?float
    {
        if ($xs === []) {
            return null;
        }
        sort($xs);
        $n = count($xs);

        return $n % 2 === 1 ? $xs[intdiv($n, 2)] : ($xs[$n / 2 - 1] + $xs[$n / 2]) / 2;
    }

    private static function pct(?float $x): string
    {
        return $x === null ? '-' : sprintf('%+.1f%%', $x * 100);
    }
}
