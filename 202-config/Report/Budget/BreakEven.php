<?php

declare(strict_types=1);

namespace Prosper202\Report\Budget;

/**
 * Where a source's next dollar stops paying for itself, read off its fitted
 * curve (outcome a day = A * spend^b), and what to do about it: scale, hold
 * or cut.
 *
 * The threshold is in the curve's own unit per dollar: revenue back per
 * dollar (the break-even return, 1 when revenue is all profit), or
 * conversions per dollar (1 / the most a conversion may cost). The next
 * dollar at spend s brings A·b·s^(b-1), so it brings exactly the threshold t
 * at s = (A·b / t)^(1 / (1 - b)); b is clamped below 1, so that is defined.
 *
 * How sure that is comes from the fit's own error: the chance the next
 * dollar at today's spend brings at least t, over seeded draws of the curve
 * (as BudgetPlanner draws it). Scale when that is at least SCALE_CHANCE, cut
 * when it is at most CUT_CHANCE, hold otherwise; decide() holds a cut on a
 * source whose average dollar pays unless its own days carry the cut too.
 */
final class BreakEven
{
    public const float SCALE_CHANCE = 0.8;
    public const float CUT_CHANCE = 0.2;
    /** The most one suggestion cuts or raises a source's budget at once, as a share of today. */
    public const float MOST_CUT = 0.5;
    public const float MOST_RAISE = 0.5;
    public const int DRAWS = 400;
    public const int SEED = 11;

    public const string SCALE = 'scale';
    public const string HOLD = 'hold';
    public const string CUT = 'cut';

    private function __construct()
    {
    }

    /**
     * The spend a day at which the next dollar brings exactly $threshold.
     *
     * @param array{A: float, b: float} $curve
     */
    public static function spend(array $curve, float $threshold): ?float
    {
        if (!($threshold > 0) || !($curve['A'] > 0) || !($curve['b'] > 0) || !($curve['b'] < 1)) {
            return null;
        }
        $spend = ($curve['A'] * $curve['b'] / $threshold) ** (1 / (1 - $curve['b']));

        return is_finite($spend) ? $spend : null;
    }

    /**
     * The chance the next dollar at $spend brings at least $threshold, over
     * DRAWS seeded draws from the fit's error.
     *
     * @param array{
     *     a: float, b: float, m: float,
     *     cov: array{0: array{0: float, 1: float}, 1: array{0: float, 1: float}}
     * } $fit
     */
    public static function chancePays(array $fit, float $spend, float $threshold): ?float
    {
        if (!($spend > 0) || !($threshold > 0)) {
            return null;
        }
        [[$v00, $v01], [, $v11]] = $fit['cov'];
        if (!($v00 > 0)) {
            return null;
        }
        $l00 = sqrt($v00);
        $l10 = $v01 / $l00;
        $l11 = sqrt(max(0.0, $v11 - $l10 * $l10));
        $x = self::SEED;
        $random = static function () use (&$x): float {
            $x = ($x * 1664525 + 1013904223) & 0xFFFFFFFF;

            return $x / 4294967296;
        };
        $gauss = static function () use ($random): float {
            $u = $random();

            return sqrt(-2 * log($u === 0.0 ? 1e-12 : $u)) * cos(2 * M_PI * $random());
        };
        $pays = 0;
        for ($k = 0; $k < self::DRAWS; $k++) {
            $z0 = $gauss();
            $z1 = $gauss();
            $curve = BudgetPlanner::curveOf($fit['a'] + $l00 * $z0, $fit['b'] + $l10 * $z0 + $l11 * $z1, $fit['m']);
            $pays += BudgetPlanner::marginal($curve, $spend) >= $threshold ? 1 : 0;
        }

        return $pays / self::DRAWS;
    }

    public static function action(float $chance): string
    {
        return match (true) {
            $chance >= self::SCALE_CHANCE => self::SCALE,
            $chance <= self::CUT_CHANCE => self::CUT,
            default => self::HOLD,
        };
    }

    /**
     * Whether a cut must also be carried by the source's own days: when its
     * average dollar pays for itself, only the curve's bend says its next
     * one does not, and a source with few sales takes that bend mostly from
     * how sources usually bend (BudgetPlanner's prior).
     */
    public static function cutNeedsOwnDays(string $action, ?float $average, float $threshold): bool
    {
        return $action === self::CUT && $average !== null && $average >= $threshold;
    }

    /**
     * The action, with such a cut held unless the source's days fitted with
     * a wide prior on the bend (BudgetPlanner::ownFit()) also give at most
     * CUT_CHANCE ($ownChance; null when they could not be fitted).
     */
    public static function decide(float $chance, ?float $ownChance, ?float $average, float $threshold): string
    {
        $action = self::action($chance);
        $ownCuts = $ownChance !== null && $ownChance <= self::CUT_CHANCE;
        if (self::cutNeedsOwnDays($action, $average, $threshold) && !$ownCuts) {
            return self::HOLD;
        }

        return $action;
    }

    /**
     * The budget a day the action suggests: the break-even spend, but no
     * more than MOST_CUT or MOST_RAISE of today at once, since the curve is
     * a guess far from the spend its days have shown. A hold keeps today.
     */
    public static function target(string $action, float $today, ?float $breakEvenSpend): float
    {
        return match (true) {
            $action === self::SCALE && $breakEvenSpend !== null
                => min(max($breakEvenSpend, $today), $today * (1 + self::MOST_RAISE)),
            $action === self::SCALE => $today * (1 + self::MOST_RAISE),
            $action === self::CUT && $breakEvenSpend !== null
                => max(min($breakEvenSpend, $today), $today * (1 - self::MOST_CUT)),
            $action === self::CUT => $today * (1 - self::MOST_CUT),
            default => $today,
        };
    }
}
