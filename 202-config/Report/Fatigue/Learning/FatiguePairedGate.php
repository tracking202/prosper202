<?php

declare(strict_types=1);

namespace Prosper202\Report\Fatigue\Learning;

/**
 * Whether a learned setting may replace the default, judged on the same
 * account's two replays graded on the same labels, unit by unit
 * (FatigueGrader::unitsAt()), so each unit is its own control.
 *
 * Three differences are read, each with its paired standard error (the
 * units' differences' spread, sqrt(n) times their standard deviation, for
 * a sum over n units):
 *
 *  - catches: units that fell, caught by the setting less by the default;
 *  - false alarms: steady units flagged, the setting's less the default's
 *    (lower is better);
 *  - flags right: the share of flags on a day that fell, the setting's less
 *    the default's, its error by linearising each share over its units.
 *
 * The setting is accepted only when none of the three is worse by more than
 * WORSE standard errors and at least one is better by more than BETTER. A
 * difference with no spread (every unit the same either way) is neither.
 */
final class FatiguePairedGate
{
    public const float WORSE = 1.0;

    public const float BETTER = 2.0;

    private function __construct()
    {
    }

    /**
     * @param array<string, array{type: string, hit: int, flags: int, right: int}> $base the default's units
     * @param array<string, array{type: string, hit: int, flags: int, right: int}> $alt the setting's, keyed alike
     * @return array{accepted: bool, catches: array{0: float, 1: float}, false_alarms: array{0: float, 1: float},
     *   flags_right: array{0: float, 1: float}} each [difference, its standard error], signed as the setting
     *   less the default
     */
    public static function judge(array $base, array $alt): array
    {
        $caught = $steady = [];
        foreach ($base as $key => $u) {
            $v = $alt[$key] ?? null;
            if ($v === null || $v['type'] !== $u['type']) {
                throw new \InvalidArgumentException('Two replays graded on different labels cannot be paired (unit ' . str_replace("\0", '#', $key) . ')');
            }
            if ($u['type'] === 'fell') {
                $caught[] = $v['hit'] - $u['hit'];
            } elseif ($u['type'] === 'steady') {
                $steady[] = $v['hit'] - $u['hit'];
            }
        }
        if (count($alt) !== count($base)) {
            throw new \InvalidArgumentException('Two replays graded on different labels cannot be paired (unit counts differ)');
        }
        $catches = self::sum($caught);
        $alarms = self::sum($steady);
        $precision = self::shareDifference($base, $alt);
        $worse = self::below($catches, self::WORSE) || self::below([-$alarms[0], $alarms[1]], self::WORSE)
            || self::below($precision, self::WORSE);
        $better = self::above($catches, self::BETTER) || self::above([-$alarms[0], $alarms[1]], self::BETTER)
            || self::above($precision, self::BETTER);

        return [
            'accepted' => !$worse && $better,
            'catches' => $catches, 'false_alarms' => $alarms, 'flags_right' => $precision,
        ];
    }

    /**
     * A sum of paired differences and its standard error.
     *
     * @param list<int|float> $d
     * @return array{0: float, 1: float}
     */
    private static function sum(array $d): array
    {
        $n = count($d);
        if ($n === 0) {
            return [0.0, 0.0];
        }
        $total = (float) array_sum($d);
        if ($n === 1) {
            return [$total, 0.0];
        }
        $mean = $total / $n;
        $ss = 0.0;
        foreach ($d as $x) {
            $ss += ($x - $mean) ** 2;
        }

        return [$total, sqrt($n * $ss / ($n - 1))];
    }

    /**
     * The flags-right share's difference, and its error from each unit's
     * linearised part ((right - share * flags) / all flags) in either replay.
     *
     * @param array<string, array{flags: int, right: int}> $base
     * @param array<string, array{flags: int, right: int}> $alt
     * @return array{0: float, 1: float}
     */
    private static function shareDifference(array $base, array $alt): array
    {
        $f = $r = $f2 = $r2 = 0;
        foreach ($base as $key => $u) {
            $f += $u['flags'];
            $r += $u['right'];
            $f2 += $alt[$key]['flags'];
            $r2 += $alt[$key]['right'];
        }
        if ($f === 0 || $f2 === 0) {
            return [0.0, 0.0];
        }
        $p = $r / $f;
        $p2 = $r2 / $f2;
        $d = [];
        foreach ($base as $key => $u) {
            $v = $alt[$key];
            if ($u['flags'] === 0 && $v['flags'] === 0) {
                continue;
            }
            $d[] = ($v['right'] - $p2 * $v['flags']) / $f2 - ($u['right'] - $p * $u['flags']) / $f;
        }
        // The linearised parts sum to none by construction; their spread is the error.
        $se = self::sum($d)[1];

        return [$p2 - $p, $se];
    }

    /** @param array{0: float, 1: float} $x */
    private static function below(array $x, float $k): bool
    {
        return $x[1] > 0 && $x[0] < -$k * $x[1];
    }

    /** @param array{0: float, 1: float} $x */
    private static function above(array $x, float $k): bool
    {
        return $x[1] > 0 && $x[0] > $k * $x[1];
    }
}
