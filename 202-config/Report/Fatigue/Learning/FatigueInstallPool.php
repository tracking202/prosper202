<?php

declare(strict_types=1);

namespace Prosper202\Report\Fatigue\Learning;

use Prosper202\Report\Fatigue\FatigueModel;

/**
 * What the install's accounts learned, pooled: each account's prior shrunk
 * toward the install's by how much its own history says
 * (Bühlmann-Straub credibility), and the model's own crossing range
 * calibrated on every account's past forecasts at once (split conformal).
 * The pool is each account's latest observation (FatigueLearner::
 * observation()): its raw prior estimates with their error variances and
 * its graded forecasts, no ad or figure of its own. Nothing leaves the
 * install.
 */
final class FatigueInstallPool
{
    /** An account's own prior with no other account to pool with: the starting prior's weight, in samples. */
    private const float SHRINK = 20.0;

    /** Forecasts the pooled check needs before a pooled range is shown. */
    public const int RANGE_MIN = 30;

    /** How far the pooled check's coverage may sit from FatigueWarnings::COVERAGE. */
    public const float RANGE_TOLERANCE = 0.05;

    private function __construct()
    {
    }

    /**
     * The account's prior: with other accounts' estimates, each parameter
     * (the log dispersion, the trend spread squared, each weekday offset)
     * is Z times its own plus 1 - Z times the install's mean, Z = a / (a + v)
     * for its own error variance v and a the spread between accounts beyond
     * their errors (DerSimonian and Laird), the mean weighted by 1 / (a + v);
     * alone, its own shrunk toward the starting prior by SHRINK samples, as
     * FatigueAccountPrior::estimate() does. Null when the account has no
     * estimate of its own.
     *
     * @param array<array-key, ?array<string, mixed>> $raws each account's FatigueAccountPrior::raw(), by account
     * @param array{tau: float, phi: float, phiWeight: float, weekday: list<float>} $start
     * @return ?array{prior: array{tau: float, phi: float, phiWeight: float, weekday: list<float>}, accounts: int,
     *   credibility: float}
     *   accounts: those pooled, the account included; credibility: its own weight on its dispersion
     */
    public static function prior(array $raws, int|string $own, array $start): ?array
    {
        $mine = $raws[$own] ?? null;
        if ($mine === null) {
            return null;
        }
        $all = array_values(array_filter($raws, static fn (?array $r): bool => $r !== null));
        if (count($all) < 2) {
            $n = $mine['samples'];
            $tau2 = ($n * max(0.005 ** 2, $mine['tau2'][0]) + self::SHRINK * $start['tau'] ** 2) / ($n + self::SHRINK);

            return [
                'prior' => [
                    'tau' => min(0.2, max(0.005, sqrt($tau2))),
                    'phi' => min(50.0, max(1.0, exp($mine['lphi'][0]))),
                    'phiWeight' => $mine['phi_weight'],
                    'weekday' => self::ownWeekday($mine['weekday']),
                ],
                'accounts' => 1,
                'credibility' => $n / ($n + self::SHRINK),
            ];
        }
        [$lphi, $z] = self::credible(array_map(static fn (array $r): array => $r['lphi'], $all), $mine['lphi']);
        [$tau2] = self::credible(array_map(static fn (array $r): array => $r['tau2'], $all), $mine['tau2']);
        $weekday = [];
        for ($w = 0; $w < 7; $w++) {
            $each = [];
            foreach ($all as $r) {
                if ($r['weekday'] !== null) {
                    $each[] = [$r['weekday'][0][$w], $r['weekday'][1][$w]];
                }
            }
            if ($each === []) {
                $weekday[] = 0.0;
                continue;
            }
            $own = $mine['weekday'] === null ? null : [$mine['weekday'][0][$w], $mine['weekday'][1][$w]];
            $weekday[] = max(-1.0, min(1.0, self::credible($each, $own)[0]));
        }

        return [
            'prior' => [
                'tau' => min(0.2, max(0.005, sqrt(max(0.005 ** 2, $tau2)))),
                'phi' => min(50.0, max(1.0, exp($lphi))),
                'phiWeight' => $mine['phi_weight'],
                'weekday' => $weekday,
            ],
            'accounts' => count($all),
            'credibility' => $z,
        ];
    }

    /**
     * The pooled estimate for one account: [value, its own weight Z]; with
     * no estimate of its own ($own null), the install's mean.
     *
     * @param list<array{0: float, 1: float}> $each every account's [estimate, error variance]
     * @param ?array{0: float, 1: float} $own
     * @return array{0: float, 1: float}
     */
    public static function credible(array $each, ?array $own): array
    {
        $sw = $swx = $sw2 = 0.0;
        foreach ($each as [$x, $v]) {
            $w = 1 / max(1e-12, $v);
            $sw += $w;
            $swx += $w * $x;
            $sw2 += $w * $w;
        }
        $fixed = $swx / $sw;
        $q = 0.0;
        foreach ($each as [$x, $v]) {
            $q += ($x - $fixed) ** 2 / max(1e-12, $v);
        }
        $c = $sw - $sw2 / $sw;
        $between = $c > 0 ? max(0.0, ($q - (count($each) - 1)) / $c) : 0.0;
        $sw = $swx = 0.0;
        foreach ($each as [$x, $v]) {
            $w = 1 / ($between + max(1e-12, $v));
            $sw += $w;
            $swx += $w * $x;
        }
        $mean = $swx / $sw;
        if ($own === null) {
            return [$mean, 0.0];
        }
        $z = $between > 0 ? $between / ($between + max(1e-12, $own[1])) : 0.0;

        return [$z * $own[0] + (1 - $z) * $mean, $z];
    }

    /**
     * The model's own crossing range widened (or narrowed) to hold the
     * crossing COVERAGE of the time, from every pooled account's graded
     * forecasts (split conformal): each forecast's score is how far, in log
     * days, the crossing fell outside the model's range (negative inside
     * it), and the range moves by the ceil((N + 1) COVERAGE)-th smallest
     * score at each end. When that score is infinite (more than 1 - COVERAGE
     * of the forecasts never came true though the model's range closed), the
     * later end is open and the earlier end alone is set, from how far each
     * crossing came before it (`open`), as FatigueWarnings::ends() does for
     * one account.
     *
     * It is checked leaving each account out in turn (its forecasts scored
     * against the others' calibration); the range is offered only when at
     * least RANGE_MIN were checked and their share inside is within
     * RANGE_TOLERANCE of COVERAGE.
     *
     * @param array<array-key, list<array{0: float, 1: float, 2: float}>> $forecasts each account's [lo, hi,
     *   happened] (INF: never), by account
     * @return array{q: ?float, open: bool, checked: int, checked_covered: int, accounts: int, holds: bool}
     *   q: the log widening (null: none could be set)
     */
    public static function range(array $forecasts): array
    {
        $both = $early = [];
        foreach ($forecasts as $key => $list) {
            foreach ($list as $f) {
                $both[$key][] = self::score($f);
                $early[$key][] = self::earlyScore($f);
            }
        }
        $flat = static fn (array $by): array => $by === [] ? [] : array_merge(...array_values($by));
        $open = self::quantile($flat($both)) === null;
        $scores = $open ? $early : $both;
        $q = self::quantile($flat($scores));
        $checked = $inside = 0;
        foreach ($scores as $key => $own) {
            $others = [];
            foreach ($scores as $k => $list) {
                if ($k !== $key) {
                    array_push($others, ...$list);
                }
            }
            $cut = self::quantile($others);
            if ($cut === null) {
                continue;
            }
            foreach ($own as $score) {
                $checked++;
                $inside += $score <= $cut ? 1 : 0;
            }
        }
        $holds = $q !== null && $checked >= self::RANGE_MIN
            && abs($inside / $checked - FatigueWarnings::COVERAGE) <= self::RANGE_TOLERANCE + 1e-9;

        return [
            'q' => $q, 'open' => $open, 'checked' => $checked, 'checked_covered' => $inside,
            'accounts' => count($scores), 'holds' => $holds,
        ];
    }

    /**
     * The model's range [lo, hi] for a crossing forecast in $crossIn days,
     * widened by $q at each end on the log scale (only the earlier end, and
     * the later one open, when $open), in whole days outward; a later end
     * past the model's horizon is open (INF).
     *
     * @return ?array{in: int, lo: int, hi: int|float}
     */
    public static function widen(int|float|null $crossIn, int|float|null $lo, int|float|null $hi, float $q, bool $open = false): ?array
    {
        if (!is_int($crossIn) || $crossIn < 1) {
            return null;
        }
        $lo = is_int($lo) ? min($lo, $crossIn) : $crossIn;
        $hi = is_int($hi) && !$open ? max($hi, $crossIn) : INF;
        $newLo = (int) max(1, floor(max(1, $lo) * exp(-$q) + 1e-9));
        $newHi = is_finite($hi) ? ceil($hi * exp($q) - 1e-9) : INF;
        $newHi = $newHi > FatigueModel::HORIZON ? INF : (int) $newHi;
        $newLo = min($newLo, $crossIn);
        $newHi = is_finite($newHi) ? max($newHi, $crossIn) : INF;

        return ['in' => $crossIn, 'lo' => $newLo, 'hi' => $newHi];
    }

    /** @param array{0: float, 1: float, 2: float} $f [lo, hi, happened] */
    public static function score(array $f): float
    {
        [$lo, $hi, $at] = $f;
        $hi = $hi > FatigueModel::HORIZON ? INF : $hi;
        if (is_finite($hi)) {
            $above = is_finite($at) ? log(max(1.0, $at) / $hi) : INF;
        } else {
            $above = -INF;
        }

        return max(self::earlyScore($f), $above);
    }

    /**
     * How far before the model's earlier end the crossing came, in log days
     * (negative after it; -INF: never).
     *
     * @param array{0: float, 1: float, 2: float} $f
     */
    public static function earlyScore(array $f): float
    {
        return is_finite($f[2]) ? log(max(1.0, $f[0]) / max(1.0, $f[2])) : -INF;
    }

    /**
     * The ceil((n + 1) COVERAGE)-th smallest score, null past the last or
     * when it is infinite.
     *
     * @param list<float> $scores
     */
    private static function quantile(array $scores): ?float
    {
        $n = count($scores);
        if ($n === 0) {
            return null;
        }
        sort($scores);
        $rank = (int) ceil(($n + 1) * FatigueWarnings::COVERAGE - 1e-9);
        if ($rank > $n) {
            return null;
        }
        $q = $scores[$rank - 1];

        return is_finite($q) ? $q : null;
    }

    /**
     * @param ?array{0: list<float>, 1: list<float>} $raw
     * @return list<float>
     */
    private static function ownWeekday(?array $raw): array
    {
        if ($raw === null) {
            return array_fill(0, 7, 0.0);
        }
        [$m, $var] = $raw;
        $spread = $noise = 0.0;
        for ($w = 0; $w < 7; $w++) {
            $spread += $m[$w] ** 2;
            $noise += $var[$w];
        }
        $between = max(0.0, ($spread - $noise) / 7);
        $out = [];
        for ($w = 0; $w < 7; $w++) {
            $out[] = max(-1.0, min(1.0, $m[$w] * $between / ($between + $var[$w])));
        }

        return $out;
    }
}
