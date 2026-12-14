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
 * scaled only with min_conversions conversions behind it.
 *
 * Past a point is not enough: a row on target that spent a little more
 * than its target has a fair chance of no conversion at all (one in five
 * at 1.5 × the target), so a row is cut or scaled only when a row on
 * target would look this far off by chance at most ALPHA of the time, and
 * a check of many rows holds the share of its calls that are chance to
 * ALPHA (Evidence::discoveries()). A row past the cut point that is not
 * yet that far off is a row to watch. Conversions still to come for
 * recent days are allowed for by $arrived, the share of the window's
 * eventual conversions the delay curve says have arrived.
 */
final class ActionPoints
{
    public const DEFAULT_CUT = 1.5;
    public const DEFAULT_SCALE = 0.8;
    public const DEFAULT_MIN_CONVERSIONS = 3;
    /** The chance a row on target is called, and the share of a check's calls that are chance. */
    public const ALPHA = 0.1;
    /**
     * Var(order value) ÷ mean² + 1 assumed when a return is read as a count
     * of average orders: order values that vary about as much as their mean
     * (coefficient of variation 1) make income twice as noisy as the count.
     */
    public const VALUE_DISPERSION = 2.0;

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
     * cut, scale, watch (past the cut point, not yet past chance), or null
     * for a row inside its points or too small to judge. One row alone:
     * a check of many rows uses assess() and Evidence::discoveries().
     */
    public function judge(float $cost, int $conversions, float $income, float $arrived = 1.0, ?float $orderValue = null): ?string
    {
        $a = $this->assess($cost, $conversions, $income, $arrived, $orderValue);
        if ($a['candidate'] === null) {
            return null;
        }
        $proven = $a['p'] !== null && $a['p'] <= self::ALPHA;
        if ($a['candidate'] === 'cut') {
            return $proven ? 'cut' : 'watch';
        }

        return $proven ? 'scale' : null;
    }

    /**
     * Whether a row is judged, which point it is past and how likely a row
     * on target is to look that far off.
     *
     * @param float $arrived share of the window's eventual conversions that
     *   have arrived (0 < arrived ≤ 1); conversions and income are read as
     *   that share of what they will be
     * @param float|null $orderValue income per conversion across the check
     *   (roas mode reads a return as a count of such orders); null where no
     *   conversion has a value, when a roas row cannot be tested
     * @return array{judged: bool, candidate: ?string, p: ?float, conversions_expected: float, measure: ?float}
     *   candidate cut or scale, p the one-sided chance for it (null when it
     *   cannot be tested), measure the cost per conversion or return with
     *   late conversions allowed for
     */
    public function assess(float $cost, int $conversions, float $income, float $arrived = 1.0, ?float $orderValue = null): array
    {
        if (!($arrived > 0) || $arrived > 1) {
            throw new \InvalidArgumentException('The share arrived must be above 0 and at most 1');
        }
        $expected = $conversions / $arrived;
        $none = ['judged' => false, 'candidate' => null, 'p' => null, 'conversions_expected' => $expected, 'measure' => null];
        if (!($cost > 0) || $cost < $this->minCost) {
            return $none;
        }
        $none['judged'] = true;
        if ($this->mode === 'cpa') {
            // On target, a row expects cost ÷ target conversions, of which $arrived are in.
            $mu = $arrived * $cost / $this->target;
            $cpa = $conversions > 0 ? $cost / $expected : null;
            if ($cpa === null || $cpa > $this->target * $this->cut) {
                return ['candidate' => 'cut', 'p' => Evidence::atMost($conversions, $mu), 'measure' => $cpa] + $none;
            }
            if ($conversions >= $this->minConversions && $cpa < $this->target * $this->scale) {
                return ['candidate' => 'scale', 'p' => Evidence::atLeast($conversions, $mu), 'measure' => $cpa] + $none;
            }

            return ['measure' => $cpa] + $none;
        }
        $roas = $income / $arrived / $cost;
        $testable = $orderValue !== null && $orderValue > 0;
        // A return read as a count of average orders, scaled for how much order values vary.
        $unit = $testable ? $orderValue * self::VALUE_DISPERSION : 1.0;
        $mu = $arrived * $this->target * $cost / $unit;
        $k = $income / $unit;
        if ($roas < $this->target / $this->cut) {
            return ['candidate' => 'cut', 'p' => $testable ? Evidence::atMost($k, $mu) : null, 'measure' => $roas] + $none;
        }
        if ($conversions >= $this->minConversions && $roas > $this->target / $this->scale) {
            return ['candidate' => 'scale', 'p' => $testable ? Evidence::atLeast($k, $mu) : null, 'measure' => $roas] + $none;
        }

        return ['measure' => $roas] + $none;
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
