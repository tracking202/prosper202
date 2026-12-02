<?php

declare(strict_types=1);

namespace Prosper202\Report\Waste;

/**
 * What a waste report judges rows against, settled once from the request and
 * the account's own totals over the same window and filters.
 *
 * Two modes:
 *  - roas (the default): a row is worth what it earned. Each row's sales are
 *    valued at its recorded income per conversion, pulled toward the
 *    account's by one average sale (a row with one $900 sale is not assumed
 *    to keep earning $900 a sale), or at `payout` when given. A row pays its
 *    way when its income is at least its cost times `target_roas` (1, break
 *    even, by default).
 *  - cpa: `target_cpa` given. A row pays its way when its cost per
 *    conversion is at most the target; its income is not read.
 *
 * A row's odds start from one conversion (PRIOR_CONVERSIONS) at its target,
 * an even start its own traffic has to move, so the odds rest on the row's
 * own figures (WasteScorer). Its estimated cost per conversion starts from
 * one conversion at the account's own (priorCpa), an average row.
 */
final class WasteModel
{
    public const string MODE_ROAS = 'roas';
    public const string MODE_CPA = 'cpa';

    public const float PRIOR_CONVERSIONS = 1.0;
    /** A converting row is called overpriced only when it is this far over the target (25%). */
    public const float BID_MARGIN = 1.25;
    /** The odds at which a row's overspend is counted as wasted. */
    public const float WASTE_SURENESS = 0.9;
    /** The odds at which a row is worth watching. */
    public const float WATCH_SURENESS = 0.7;
    /** Below this share of its target, a converting row is cut rather than bid down. */
    public const float CUT_SHARE = 0.3;

    private function __construct(
        public readonly string $mode,
        public readonly ?float $targetCpa,
        public readonly float $targetRoas,
        public readonly ?float $payout,
        public readonly float $accountCost,
        public readonly float $accountConversions,
        public readonly float $accountIncome,
        /** The estimate's prior spend for its one conversion: the account's cost per conversion (est_cpa only). */
        public readonly float $priorCpa,
        /** The account's value per conversion (roas mode): its income per conversion, or the payout. */
        public readonly ?float $accountValue,
    ) {
    }

    /**
     * @throws WasteModelException naming the parameter that would let the
     *     rows be judged, when the account's totals leave nothing to judge by
     */
    public static function settle(
        ?float $targetCpa,
        ?float $targetRoas,
        ?float $payout,
        float $accountCost,
        float $accountConversions,
        float $accountIncome
    ): self {
        foreach (['target_cpa' => $targetCpa, 'target_roas' => $targetRoas, 'payout' => $payout] as $name => $value) {
            if ($value !== null && (!is_finite($value) || $value <= 0.0)) {
                throw new WasteModelException($name, 'must be a number above 0');
            }
        }
        if ($targetCpa !== null && ($targetRoas !== null || $payout !== null)) {
            throw new WasteModelException(
                'target_cpa',
                'judges rows by cost per conversion alone, so it takes neither target_roas nor payout'
            );
        }
        foreach ([$accountCost, $accountConversions, $accountIncome] as $total) {
            if (!is_finite($total) || $total < 0.0) {
                throw new \InvalidArgumentException('The account totals must be finite and not negative');
            }
        }

        if ($targetCpa !== null) {
            $prior = $accountConversions > 0.0 ? $accountCost / $accountConversions : $targetCpa;

            return new self(self::MODE_CPA, $targetCpa, 1.0, null, $accountCost, $accountConversions, $accountIncome, $prior, null);
        }

        $roas = $targetRoas ?? 1.0;
        if ($payout !== null) {
            $prior = $accountConversions > 0.0 ? $accountCost / $accountConversions : $payout / $roas;

            return new self(self::MODE_ROAS, null, $roas, $payout, $accountCost, $accountConversions, $accountIncome, $prior, $payout);
        }
        if ($accountConversions <= 0.0 || $accountIncome <= 0.0) {
            throw new WasteModelException(
                'target_cpa',
                'is needed: these clicks have no recorded revenue to judge them by. Give target_cpa (the most a conversion may cost), '
                    . 'or payout (what a conversion is worth)'
            );
        }

        return new self(
            self::MODE_ROAS,
            null,
            $roas,
            null,
            $accountCost,
            $accountConversions,
            $accountIncome,
            $accountCost / $accountConversions,
            $accountIncome / $accountConversions
        );
    }

    /**
     * A row's value per conversion in roas mode: the payout, or its income
     * per conversion with one account-average sale added. Null in cpa mode.
     */
    public function valuePerConversion(float $conversions, float $income): ?float
    {
        if ($this->mode === self::MODE_CPA) {
            return null;
        }
        if ($this->payout !== null) {
            return $this->payout;
        }

        return ($income + (float) $this->accountValue * self::PRIOR_CONVERSIONS) / ($conversions + self::PRIOR_CONVERSIONS);
    }

    /**
     * The most a conversion of this row may cost: the target, or its value
     * per conversion over the target ROAS. A row whose value comes to 0 (it
     * and the account earned nothing) can afford nothing, answered as the
     * smallest positive cost so every chance is still defined.
     */
    public function targetCostFor(float $conversions, float $income): float
    {
        if ($this->mode === self::MODE_CPA) {
            return (float) $this->targetCpa;
        }
        $cost = (float) $this->valuePerConversion($conversions, $income) / $this->targetRoas;

        return $cost > 0.0 ? $cost : PHP_FLOAT_MIN;
    }

    /** What the row spent beyond what its sales allow at the target; never below 0. */
    public function overspend(float $cost, float $conversions, float $income): float
    {
        $allowed = $this->allowedSpend($conversions, $income);

        return max(0.0, $cost - $allowed);
    }

    /** What its sales allow it to spend at the target. */
    public function allowedSpend(float $conversions, float $income): float
    {
        return match (true) {
            $this->mode === self::MODE_CPA => $conversions * (float) $this->targetCpa,
            $this->payout !== null => $conversions * $this->payout / $this->targetRoas,
            default => $income / $this->targetRoas,
        };
    }

    /** @return array<string, mixed> the model as an answer states it */
    public function describe(): array
    {
        return [
            'mode' => $this->mode,
            'target_cpa' => $this->targetCpa,
            'target_roas' => $this->mode === self::MODE_ROAS ? $this->targetRoas : null,
            'payout' => $this->payout,
            'value_per_conversion' => $this->accountValue,
            'prior_cpa' => $this->priorCpa,
            'prior_conversions' => self::PRIOR_CONVERSIONS,
            'waste_sureness' => self::WASTE_SURENESS,
            'watch_sureness' => self::WATCH_SURENESS,
            'bid_margin' => self::BID_MARGIN,
        ];
    }
}
