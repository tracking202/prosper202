<?php

declare(strict_types=1);

namespace Prosper202\Report\Fatigue\Learning;

use Prosper202\Report\Fatigue\FatigueModel;

/**
 * "Crosses the target in about N days (a to b)": the model's own crossing,
 * calibrated on the account's past forecasts, and shown only where the
 * account's own replay shows it holding.
 *
 * Every forecast a replay made (an ad's first day with a crossing ahead) is
 * graded by when it then happened: the first later day whose rate over the
 * 14 days around it (the 7 before, the day and the 6 after) fell to
 * the rate at which the ad's cost per sale meets the target (its cost per
 * exposure and sale rate held at the forecast's), on a day whose window held
 * enough events to read a rate from. A forecast whose ad ran on at least
 * twice as long without crossing is graded as crossing beyond any range; one
 * that stopped sooner is not graded.
 *
 * Two axes are compared: days as the model reads them (time), and days
 * scaled by the ad's exposures now against its window's (exposure: an ad
 * worn by each impression wears faster when it is shown more). The range is
 * split conformal on the log of happened over forecast, each tail its own
 * (the floor((n + 1) 10%)-th and ceil((n + 1) 90%)-th of n), so its coverage
 * is a measured one, not the model's assumed 80%. A forecast that never
 * came true counts as the latest outcome, so a later end it reaches is open,
 * and the earlier end then takes all of the 20% (ends()).
 *
 * Whether it holds is checked on the replay in order: each forecast after
 * the first FIRST is tested against the range made from the forecasts
 * before it alone. The range is shown only when at least CHECK_MIN were
 * tested and the share inside is within TOLERANCE of COVERAGE; otherwise no
 * learned range is shown.
 */
final class FatigueWarnings
{
    /** Forecasts the first tested range is made from: 9, the fewest whose 10% and 90% ends are both outcomes. */
    public const int FIRST = 9;

    /** Forecasts tested an account's own range needs before it is shown; fewer, and the install's pooled range (FatigueInstallPool) is offered instead. */
    public const int CHECK_MIN = 30;

    public const float COVERAGE = 0.8;

    /** How far the tested share may sit from COVERAGE. */
    public const float TOLERANCE = 0.05;

    /** Days either side of a day its rate is read over: the day and 6 after, the 7 before. */
    private const int HALF = 7;

    /** Days with exposures a crossing's window needs. */
    private const int WINDOW_DAYS = 10;

    /** Events (scaled by their dispersion, FatigueOutcomes) a crossing's window must expect at the bar. */
    private const float WINDOW_EVENTS = 20.0;

    /** A forecast is graded "beyond the range" when its ad ran this many times as long without crossing. */
    private const float CENSOR_FACTOR = 2.0;

    private function __construct()
    {
    }

    /**
     * @param array<string, mixed> $history as FatigueReplay::run() takes it
     * @param array{days: array<int, array<string, list<float>>>} $replay
     * @param float $extra FatigueOutcomes::extraVariation()'s for the account
     * @return array{graded: int, model_covered: int, checked: int, checked_covered: int,
     *   calibrated: ?array{axis: string, bias: float, lo: float, hi: float, coverage: float, fitted_on: int}}
     *   lo, hi: the log of happened over forecast at each end (-INF, INF: open); calibrated null when the
     *   check did not hold
     */
    public static function fit(array $history, array $replay, ?float $target, float $extra = 0.0): array
    {
        $graded = self::graded($history, $replay, $target, $extra);
        $modelCovered = 0;
        foreach ($graded as $g) {
            $modelCovered += $g['happened'] >= $g['lo'] && $g['happened'] <= $g['hi'] ? 1 : 0;
        }
        usort($graded, static fn (array $a, array $b): int => $a['d'] <=> $b['d']);
        $checked = 0;
        $inside = 0;
        for ($i = self::FIRST; $i < count($graded); $i++) {
            $cal = self::calibrate(array_slice($graded, 0, $i));
            if ($cal === null) {
                continue;
            }
            $r = self::residual($graded[$i], $cal['axis']);
            $checked++;
            $inside += $r >= $cal['lo'] && $r <= $cal['hi'] ? 1 : 0;
        }
        $out = [
            'graded' => count($graded), 'model_covered' => $modelCovered,
            'checked' => $checked, 'checked_covered' => $inside, 'calibrated' => null,
        ];
        if (!self::holds($inside, $checked)) {
            return $out;
        }
        $cal = self::calibrate($graded);
        if ($cal !== null) {
            $out['calibrated'] = $cal + ['coverage' => self::COVERAGE, 'fitted_on' => count($graded)];
        }

        return $out;
    }

    /**
     * Every graded forecast as [the model's earlier end, its later end (INF:
     * none), when it happened (INF: beyond any range)], for the install's
     * pooled range (FatigueInstallPool::range()).
     *
     * @param array<string, mixed> $history
     * @param array{days: array<int, array<string, list<float>>>} $replay
     * @return list<array{0: float, 1: float, 2: float}>
     */
    public static function forecasts(array $history, array $replay, ?float $target, float $extra = 0.0): array
    {
        return array_map(
            static fn (array $g): array => [(float) $g['lo'], (float) $g['hi'], (float) $g['happened']],
            self::graded($history, $replay, $target, $extra)
        );
    }

    /** Whether $inside of $checked tested forecasts show the range holding COVERAGE. */
    public static function holds(int $inside, int $checked): bool
    {
        return $checked >= self::CHECK_MIN && abs($inside / $checked - self::COVERAGE) <= self::TOLERANCE + 1e-9;
    }

    /**
     * The axis, estimate and ends a set of graded forecasts gives; null when
     * none has a finite residual.
     *
     * @param list<array<string, float|int>> $graded
     * @return ?array{axis: string, bias: float, lo: float, hi: float}
     */
    private static function calibrate(array $graded): ?array
    {
        $best = null;
        foreach (['time', 'exposure'] as $axis) {
            $res = array_values(array_filter(
                array_map(static fn (array $g): float => self::residual($g, $axis), $graded),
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
            return null;
        }
        [$lo, $hi] = self::ends(array_map(static fn (array $g): float => self::residual($g, $best['axis']), $graded));

        return ['axis' => $best['axis'], 'bias' => $best['bias'], 'lo' => $lo, 'hi' => $hi];
    }

    /**
     * The range's two ends from a set of residuals: the
     * floor((n + 1) tail)-th smallest and the ceil((n + 1) (1 - tail))-th,
     * an end past every residual open (-INF, INF). When the later end is
     * open (enough forecasts never came true), every miss is early, so the
     * earlier end takes the whole 1 - COVERAGE: the
     * floor((n + 1) (1 - COVERAGE))-th.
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
        $hiRank = (int) ceil(($n + 1) * (1 - $tail) - 1e-9);
        $hi = $hiRank > $n ? INF : $scores[$hiRank - 1];
        $loRank = (int) floor(($n + 1) * (is_finite($hi) ? $tail : 2 * $tail) + 1e-9);

        return [$loRank < 1 ? -INF : $scores[$loRank - 1], $hi];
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
    private static function graded(array $history, array $replay, ?float $target, float $extra): array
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
                $happened = self::crossing($rows[$name] ?? [], $d, $lastOf[$name] ?? $d, $bar, $cross, $extra);
                if ($happened === null) {
                    continue;
                }
                $b = $read[FatigueReplay::B];
                $se = $read[FatigueReplay::SE];
                $gap = log($target / $read[FatigueReplay::CPA]);
                $days = static fn (float $slope): float => $slope < 0 ? $gap / -$slope : INF;
                $out[] = [
                    'ad' => $name, 'd' => $d, 'n' => $cross,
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
     * Days after $d until the rate over the days around a day (the 7 before
     * it, it and the 6 after) is at or below $bar, on a day whose window has
     * WINDOW_DAYS days with exposures and expects WINDOW_EVENTS events at the
     * bar (scaled by its dispersion, FatigueOutcomes); INF when such days
     * reached CENSOR_FACTOR times the forecast without; null when they
     * stopped sooner.
     *
     * @param array<int, array<string, int|float>> $rows
     */
    private static function crossing(array $rows, int $d, int $last, float $bar, float $forecast, float $extra): ?float
    {
        $readTo = $d;
        for ($t = $d + 1; $t + self::HALF - 1 <= $last; $t++) {
            $clicks = $impr = 0.0;
            $days = 0;
            for ($k = $t - self::HALF; $k <= $t + self::HALF - 1; $k++) {
                $r = $rows[$k] ?? null;
                if ($r === null || $r['impr'] <= 0) {
                    continue;
                }
                $clicks += $r['clicks'];
                $impr += $r['impr'];
                $days++;
            }
            if ($days < self::WINDOW_DAYS) {
                continue;
            }
            $atBar = $bar * $impr;
            if ($atBar / FatigueOutcomes::dispersion($extra, $atBar / $days) < self::WINDOW_EVENTS) {
                continue;
            }
            if ($clicks / $impr <= $bar) {
                return (float) ($t - $d);
            }
            $readTo = $t;
        }

        // Never crossed: beyond any range once it was read on days reaching CENSOR_FACTOR times the forecast.
        return $readTo - $d >= self::CENSOR_FACTOR * $forecast ? INF : null;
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
