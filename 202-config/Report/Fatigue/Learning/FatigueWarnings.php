<?php

declare(strict_types=1);

namespace Prosper202\Report\Fatigue\Learning;

use Prosper202\Report\Fatigue\FatigueModel;

/**
 * "Crosses the target in about N days (a to b)": the model's own crossing,
 * calibrated on the account's past forecasts.
 *
 * Every forecast a replay made (an ad's first day with a crossing ahead) is
 * graded by when it then happened: the first later day whose 7-day rate fell
 * to the rate at which the ad's cost per sale meets the target (its cost
 * per exposure and sale rate held at the forecast's). A forecast whose ad
 * ran on at least twice as long without crossing is graded as crossing
 * beyond any range; one that stopped sooner is not graded.
 *
 * Two axes are compared: days as the model reads them (time), and days
 * scaled by the ad's exposures now against its window's (exposure: an ad
 * worn by each impression wears faster when it is shown more). The forecasts
 * are split by day: the older half chooses the axis and the estimate (the
 * median log of happened over forecast), the newer half sets each end of
 * the range so it holds COVERAGE of them (split conformal on the log of
 * happened over forecast, each tail its own: the floor((n + 1) 10%)-th and
 * ceil((n + 1) 90%)-th of n held out), so the range's coverage is a
 * measured one, not the model's assumed 80%. A forecast that never came
 * true counts as the latest outcome, so a later end it reaches is open.
 * With fewer than MIN graded forecasts, nothing is calibrated and the
 * model's own range stands.
 */
final class FatigueWarnings
{
    /** Graded forecasts a calibration needs: half held out, 9 the fewest whose 10% and 90% ends are both outcomes. */
    public const int MIN = 18;

    public const float COVERAGE = 0.8;

    /** A forecast is graded "beyond the range" when its ad ran this many times as long without crossing. */
    private const float CENSOR_FACTOR = 2.0;

    private function __construct()
    {
    }

    /**
     * @param array<string, mixed> $history as FatigueReplay::run() takes it
     * @param array{days: array<int, array<string, list<float>>>} $replay
     * @return array{graded: int, model_covered: int, calibrated: ?array{axis: string, bias: float, lo: float,
     *   hi: float, coverage: float, fitted_on: int, held_out: int, held_out_covered: int}} lo, hi: the log of
     *   happened over forecast at each end (-INF, INF: open)
     */
    public static function fit(array $history, array $replay, ?float $target): array
    {
        $graded = self::graded($history, $replay, $target);
        $modelCovered = 0;
        foreach ($graded as $g) {
            $modelCovered += $g['happened'] >= $g['lo'] && $g['happened'] <= $g['hi'] ? 1 : 0;
        }
        $out = ['graded' => count($graded), 'model_covered' => $modelCovered, 'calibrated' => null];
        if (count($graded) < self::MIN) {
            return $out;
        }
        usort($graded, static fn (array $a, array $b): int => $a['d'] <=> $b['d']);
        $half = intdiv(count($graded), 2);
        $fit = array_slice($graded, 0, $half);
        $hold = array_slice($graded, $half);
        $best = null;
        foreach (['time', 'exposure'] as $axis) {
            $res = array_values(array_filter(
                array_map(static fn (array $g): float => self::residual($g, $axis), $fit),
                'is_finite'
            ));
            if ($res === []) {
                continue;
            }
            $bias = self::median($res);
            $spread = self::median(array_map(static fn (float $r): float => abs($r - $bias), $res));
            // Exposure only where it measurably narrows the forecasts: a tenth less spread.
            if ($best === null || ($axis === 'exposure' && $spread < 0.9 * $best['spread'])) {
                $best = ['axis' => $axis, 'bias' => $bias, 'spread' => $spread];
            }
        }
        if ($best === null) {
            return $out;
        }
        // Split conformal, each end on its own: the range holds COVERAGE of the held-out forecasts' outcomes,
        // (1 - COVERAGE) / 2 missed early and as many late; an end past every outcome is open (INF).
        $scores = array_map(static fn (array $g): float => self::residual($g, $best['axis']), $hold);
        $n = count($scores);
        [$lo, $hi] = self::ends($scores);
        $covered = 0;
        foreach ($scores as $r) {
            $covered += $r >= $lo && $r <= $hi ? 1 : 0;
        }
        $out['calibrated'] = [
            'axis' => $best['axis'], 'bias' => $best['bias'], 'lo' => $lo, 'hi' => $hi, 'coverage' => self::COVERAGE,
            'fitted_on' => count($fit), 'held_out' => $n, 'held_out_covered' => $covered,
        ];

        return $out;
    }

    /**
     * The range's two ends from the held-out residuals: the
     * floor((n + 1) tail)-th smallest and the ceil((n + 1) (1 - tail))-th, an
     * end past every residual open (-INF, INF).
     *
     * @param list<float> $scores
     * @return array{0: float, 1: float}
     */
    public static function ends(array $scores): array
    {
        sort($scores);
        $n = count($scores);
        $tail = (1 - self::COVERAGE) / 2;
        // (1 - 0.8) / 2 is 0.0999...: a rank that is whole on paper is read as whole.
        $loRank = (int) floor(($n + 1) * $tail + 1e-9);
        $hiRank = (int) ceil(($n + 1) * (1 - $tail) - 1e-9);

        return [$loRank < 1 ? -INF : $scores[$loRank - 1], $hiRank > $n ? INF : $scores[$hiRank - 1]];
    }

    /**
     * An ad's calibrated range from the model's crossing (crossIn, days
     * ahead), its mean exposures a day over its window and its last 7 days.
     *
     * @param array{axis: string, bias: float, lo: float, hi: float} $cal
     * @return ?array{in: int, lo: int, hi: int|float} hi INF: no later end
     */
    public static function range(int|float|null $crossIn, float $imprWin, float $impr7, array $cal): ?array
    {
        if (!is_int($crossIn) || $crossIn < 1) {
            return null;
        }
        $n = $cal['axis'] === 'exposure' && $impr7 > 0 ? $crossIn * $imprWin / $impr7 : (float) $crossIn;
        $at = static fn (float $x): float => max(1.0, $n) * exp($x);
        // Whole days outward, a rounding error short of a whole day counted as on it.
        $lo = is_finite($cal['lo']) ? (int) max(1, floor($at($cal['lo']) + 1e-9)) : 1;
        $hiAt = is_finite($cal['hi']) ? ceil($at($cal['hi']) - 1e-9) : INF;
        $hi = $hiAt > FatigueModel::HORIZON ? INF : (int) max($lo, $hiAt);
        $in = (int) round($at($cal['bias']));

        return ['in' => (int) max($lo, min(is_finite($hi) ? $hi : FatigueModel::HORIZON, $in)), 'lo' => $lo, 'hi' => $hi];
    }

    /**
     * Each forecast's first day, and when the crossing happened.
     *
     * @return list<array{d: int, n: float, lo: float, hi: float, ratio: float, happened: float}>
     */
    private static function graded(array $history, array $replay, ?float $target): array
    {
        if ($target === null || $target <= 0) {
            return [];
        }
        $rows = [];
        $lastOf = [];
        foreach ($history['ads'] as $ad) {
            foreach ($ad['days'] as $r) {
                $rows[$ad['name']][$r['d']] = $r;
            }
            if (isset($rows[$ad['name']])) {
                $lastOf[$ad['name']] = array_key_last($rows[$ad['name']]);
            }
        }
        $out = [];
        $warned = [];
        foreach ($replay['days'] as $d => $reads) {
            foreach ($reads as $name => $read) {
                $cross = $read[FatigueReplay::CROSS];
                $ahead = $cross >= 1 && is_finite($cross);
                $was = $warned[$name] ?? false;
                $warned[$name] = $ahead;
                if (!$ahead || $was || $read[FatigueReplay::CPA] <= 0) {
                    continue;
                }
                $bar = $read[FatigueReplay::RATE] * $read[FatigueReplay::CPA] / $target;
                $happened = self::crossing($rows[$name] ?? [], $d, $lastOf[$name] ?? $d, $bar, $cross);
                if ($happened === null) {
                    continue;
                }
                $b = $read[FatigueReplay::B];
                $se = $read[FatigueReplay::SE];
                $gap = log($target / $read[FatigueReplay::CPA]);
                $days = static fn (float $slope): float => $slope < 0 ? $gap / -$slope : INF;
                $out[] = [
                    'd' => $d, 'n' => $cross,
                    'lo' => min($cross, max(1.0, ceil($days($b - 1.2816 * $se)))),
                    'hi' => max($cross, ceil($days($b + 1.2816 * $se))),
                    'ratio' => $read[FatigueReplay::IMPR_7] > 0
                        ? $read[FatigueReplay::IMPR_WIN] / $read[FatigueReplay::IMPR_7]
                        : 1.0,
                    'happened' => $happened,
                ];
            }
        }

        return $out;
    }

    /**
     * Days after $d until the 7-day rate is at or below $bar; INF when the ad
     * ran CENSOR_FACTOR times the forecast without; null when it stopped sooner.
     *
     * @param array<int, array<string, int|float>> $rows
     */
    private static function crossing(array $rows, int $d, int $last, float $bar, float $forecast): ?float
    {
        for ($t = $d + 1; $t <= $last; $t++) {
            $clicks = $impr = 0.0;
            for ($k = $t - 6; $k <= $t; $k++) {
                $clicks += $rows[$k]['clicks'] ?? 0;
                $impr += $rows[$k]['impr'] ?? 0;
            }
            if ($impr > 0 && $clicks / $impr <= $bar) {
                return (float) ($t - $d);
            }
        }

        return $last - $d >= self::CENSOR_FACTOR * $forecast ? INF : null;
    }

    private static function residual(array $g, string $axis): float
    {
        $n = $axis === 'exposure' ? $g['n'] * $g['ratio'] : $g['n'];

        return log($g['happened']) - log(max(1.0, $n));
    }

    /** @param list<float> $xs */
    private static function median(array $xs): float
    {
        sort($xs);
        $n = count($xs);

        return $n % 2 === 1 ? $xs[intdiv($n, 2)] : ($xs[$n / 2 - 1] + $xs[$n / 2]) / 2;
    }
}
