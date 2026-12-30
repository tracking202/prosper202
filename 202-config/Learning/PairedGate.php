<?php

declare(strict_types=1);

namespace Prosper202\Learning;

/**
 * Whether a learned value may replace the expert default: on paired past
 * units its loss must be lower by at least two standard errors of the paired
 * difference, over at least MIN_UNITS units. A tie, too few units, or a gain
 * inside the noise keeps the default. Losses that differ only by how a float
 * is rounded are a tie: their gain has no spread to be weighed against.
 */
final class PairedGate
{
    public const int MIN_UNITS = 8;
    public const float SE_MULTIPLE = 2.0;

    /** A mean gain below this share of the default's mean loss is a tie. */
    public const float ROUNDING = 1e-9;

    public static function judge(Backtest $b): GateVerdict
    {
        $n = $b->units();
        if ($n < self::MIN_UNITS) {
            return new GateVerdict(false, $n, 0.0, 0.0, "only {$n} past units to check, " . self::MIN_UNITS . ' needed');
        }
        $diff = [];
        for ($i = 0; $i < $n; $i++) {
            $diff[] = $b->lossDefault[$i] - $b->lossLearned[$i];
        }
        $mean = array_sum($diff) / $n;
        $ss = 0.0;
        foreach ($diff as $d) {
            $ss += ($d - $mean) ** 2;
        }
        $se = sqrt($ss / ($n - 1) / $n);
        if ($mean <= self::ROUNDING * array_sum(array_map(abs(...), $b->lossDefault)) / $n) {
            return new GateVerdict(false, $n, $mean, $se, 'not better than the expert default on past data');
        }
        if ($se > 0.0 && $mean < self::SE_MULTIPLE * $se) {
            return new GateVerdict(false, $n, $mean, $se, 'better on past data, but within the noise');
        }

        return new GateVerdict(true, $n, $mean, $se, 'better than the expert default on past data');
    }
}
