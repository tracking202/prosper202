<?php

declare(strict_types=1);

namespace Prosper202\Report\ReviewPlan;

/**
 * Where a report row crosses a plan's action points.
 *
 * The points are multiples of the plan's target. Cost per conversion
 * (cpa): cut a row whose cost per conversion is over target × cut, or that
 * spent with no conversion at all; scale one under target × scale. Return
 * on ad spend (roas, as a multiple): cut under target ÷ cut, scale over
 * target ÷ scale. A row is judged only once it has spent min_cost, and
 * scaled only with min_conversions conversions behind it, so one lucky
 * sale is not a reason to spend more.
 */
final class ActionPoints
{
    public const DEFAULT_CUT = 1.5;
    public const DEFAULT_SCALE = 0.8;
    public const DEFAULT_MIN_CONVERSIONS = 3;

    private function __construct(
        public readonly string $mode,
        public readonly float $target,
        public readonly float $cut,
        public readonly float $scale,
        public readonly float $minCost,
        public readonly int $minConversions,
    ) {
    }

    /**
     * @param float|null $minCost null takes the default: 1.5 × the target in
     *   cpa mode; in roas mode 1.5 × the order value ÷ the target where one
     *   is known, else 1% of the monthly budget where one is set, else 0
     */
    public static function of(
        string $mode,
        float $target,
        ?float $cut,
        ?float $scale,
        ?float $minCost,
        ?int $minConversions,
        ?float $orderValue = null,
        ?float $monthlyBudget = null,
    ): self {
        if ($mode !== 'cpa' && $mode !== 'roas') {
            throw new \InvalidArgumentException('target_mode must be cpa or roas');
        }
        if (!($target > 0)) {
            throw new \InvalidArgumentException('The target must be above 0');
        }
        $cut ??= self::DEFAULT_CUT;
        $scale ??= self::DEFAULT_SCALE;
        if (!($cut > 1) || !($scale > 0) || !($scale < 1)) {
            throw new \InvalidArgumentException('cut_multiple must be above 1, scale_multiple between 0 and 1');
        }
        if ($minCost === null) {
            $minCost = match (true) {
                $mode === 'cpa' => $target * $cut,
                $orderValue !== null && $orderValue > 0 => $orderValue / $target * $cut,
                $monthlyBudget !== null && $monthlyBudget > 0 => $monthlyBudget * 0.01,
                default => 0.0,
            };
        }

        return new self($mode, $target, $cut, $scale, round($minCost, 2), $minConversions ?? self::DEFAULT_MIN_CONVERSIONS);
    }

    /**
     * cut, scale, or null for a row inside its points or too small to judge.
     */
    public function judge(float $cost, int $conversions, float $income): ?string
    {
        if (!($cost > 0) || $cost < $this->minCost) {
            return null;
        }
        if ($this->mode === 'cpa') {
            if ($conversions === 0 || $cost / $conversions > $this->target * $this->cut) {
                return 'cut';
            }
            if ($conversions >= $this->minConversions && $cost / $conversions < $this->target * $this->scale) {
                return 'scale';
            }

            return null;
        }
        $roas = $income / $cost;
        if ($roas < $this->target / $this->cut) {
            return 'cut';
        }
        if ($conversions >= $this->minConversions && $roas > $this->target / $this->scale) {
            return 'scale';
        }

        return null;
    }

    /** The point a cut crosses, in the plan's own measure. */
    public function cutAt(): float
    {
        return $this->mode === 'cpa' ? $this->target * $this->cut : $this->target / $this->cut;
    }

    public function scaleAt(): float
    {
        return $this->mode === 'cpa' ? $this->target * $this->scale : $this->target / $this->scale;
    }
}
