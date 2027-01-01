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
 * How sure that is comes from a fit's own error: the chance the next dollar
 * at today's spend brings at least t, over seeded draws of the curve (as
 * BudgetPlanner draws it). On the plan's curve that is chance_pays, and
 * action() reads it alone.
 *
 * The call (call()) does not rest on the plan's curve, whose bend leans on
 * the account's other sources: where a source's own days cannot show how
 * fast its returns fall off, that bend is a guess, and a guess cuts sources
 * whose returns stay flat. So its own days are read twice, once leaning to
 * flat returns (FLAT_BEND) and once to returns that fall off fast
 * (STEEP_BEND). Cut only when, even read flat, its next dollar very likely
 * brings less than CUT_BELOW of t; raise only when, even read steep, it very
 * likely brings more than RAISE_ABOVE of t; hold otherwise. Days that do
 * show the bend move both reads to it, so the call follows them.
 */
final class BreakEven
{
    public const float SCALE_CHANCE = 0.8;
    public const float CUT_CHANCE = 0.2;
    /** A cut needs the flat read to give its next dollar at most this chance of CUT_BELOW of t. */
    public const float SURE_CUT_CHANCE = 0.1;
    public const float CUT_BELOW = 0.9;
    public const float RAISE_ABOVE = 1.1;
    /** The prior on the bend of the flat read (draws capped at 1: no falloff) and of the steep read. */
    public const float FLAT_BEND = 1.3;
    public const float FLAT_SD = 0.5;
    public const float STEEP_BEND = 0.4;
    public const float STEEP_SD = 0.4;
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
     * DRAWS seeded draws from the fit's error, each draw's bend capped at
     * $bendMax.
     *
     * @param array{
     *     a: float, b: float, m: float,
     *     cov: array{0: array{0: float, 1: float}, 1: array{0: float, 1: float}}
     * } $fit
     */
    public static function chancePays(
        array $fit,
        float $spend,
        float $threshold,
        float $bendMax = BudgetPlanner::BEND_MAX
    ): ?float {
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
            $curve = BudgetPlanner::curveOf(
                $fit['a'] + $l00 * $z0,
                $fit['b'] + $l10 * $z0 + $l11 * $z1,
                $fit['m'],
                $bendMax
            );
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
     * The call on a source from its own days at today's $spend: the action
     * and the two reads' chances (null when a read could not be fitted).
     *
     * @param list<array{d: int, spend: float, conv: float, rev: float}> $days
     * @param 'rev'|'conv' $goal
     * @return array{action: string, flat: ?float, steep: ?float}
     */
    public static function call(array $days, string $goal, float $spend, float $threshold, bool $weekdays): array
    {
        $flatFit = BudgetPlanner::ownFit($days, $goal, self::FLAT_BEND, self::FLAT_SD, $weekdays);
        $steepFit = BudgetPlanner::ownFit($days, $goal, self::STEEP_BEND, self::STEEP_SD, $weekdays);
        $flat = $flatFit === null ? null : self::chancePays($flatFit, $spend, $threshold * self::CUT_BELOW, 1.0);
        $steep = $steepFit === null ? null : self::chancePays($steepFit, $spend, $threshold * self::RAISE_ABOVE);

        return ['action' => self::decide($flat, $steep), 'flat' => $flat, 'steep' => $steep];
    }

    /**
     * Cut when the flat read gives at most SURE_CUT_CHANCE, raise when the
     * steep read gives at least SCALE_CHANCE, hold when neither or both (or
     * a read is missing for its side).
     */
    public static function decide(?float $flat, ?float $steep): string
    {
        $cut = $flat !== null && $flat <= self::SURE_CUT_CHANCE;
        $raise = $steep !== null && $steep >= self::SCALE_CHANCE;

        return match (true) {
            $cut && !$raise => self::CUT,
            $raise && !$cut => self::SCALE,
            default => self::HOLD,
        };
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
