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
 * A row's odds are not set here: they start from how the breakdown's own
 * rows vary (an empirical-Bayes prior fitted to them, WasteScorer), and its
 * own traffic moves them. Only the value of a conversion leans on the
 * account here, by one average sale.
 */
final class WasteModel
{
    public const string MODE_ROAS = 'roas';
    public const string MODE_CPA = 'cpa';

    /** The account-average sales a row's value per conversion is pulled toward (roas mode). */
    public const float VALUE_PRIOR_CONVERSIONS = 1.0;
    /**
     * The rows called waste are the largest set whose expected share of
     * rows that are in fact within their target is at most this (the
     * posterior expected false discovery rate).
     */
    public const float FALSE_SHARE_MAX = 0.1;
    /** The odds a row must reach on its own to be called waste, and at which one not called is watched. */
    public const float WATCH_SURENESS = 0.7;
    /** The odds spend_to_be_sure is the spend for, and a winner must reach. */
    public const float SURE = 0.9;
    /** A winner is this sure its cost per conversion is at least 25% under the target. */
    public const float WINNER_MARGIN = 1.25;
    /**
     * A bid-down is sized at this quantile of the row's conversions per unit
     * of spend (the 25th percentile of its cost per conversion): the cut a
     * row needs if it is better than its estimate, not worse.
     */
    public const float BID_QUANTILE = 0.75;

    private function __construct(
        public readonly string $mode,
        public readonly ?float $targetCpa,
        public readonly float $targetRoas,
        public readonly ?float $payout,
        public readonly float $accountCost,
        public readonly float $accountConversions,
        public readonly float $accountIncome,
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
            return new self(self::MODE_CPA, $targetCpa, 1.0, null, $accountCost, $accountConversions, $accountIncome, null);
        }

        $roas = $targetRoas ?? 1.0;
        if ($payout !== null) {
            return new self(self::MODE_ROAS, null, $roas, $payout, $accountCost, $accountConversions, $accountIncome, $payout);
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

        return ($income + (float) $this->accountValue * self::VALUE_PRIOR_CONVERSIONS) / ($conversions + self::VALUE_PRIOR_CONVERSIONS);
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

    /**
     * The conversions per unit of spend a row of this account converts at,
     * for a prior with nothing to fit: its conversions, half one added (the
     * Jeffreys estimate), over its cost; or, with no cost, one conversion
     * at the target's worth of the account's value.
     */
    public function fallbackRate(): float
    {
        if ($this->accountCost > 0.0) {
            return ($this->accountConversions + 0.5) / $this->accountCost;
        }

        return 1.0 / max(1e-9, $this->targetCostFor(0.0, 0.0));
    }

    /**
     * @param array<string, mixed> $prior the scorer's prior as an answer states it
     * @return array<string, mixed> the model as an answer states it
     */
    public function describe(array $prior): array
    {
        return [
            'mode' => $this->mode,
            'target_cpa' => $this->targetCpa,
            'target_roas' => $this->mode === self::MODE_ROAS ? $this->targetRoas : null,
            'payout' => $this->payout,
            'value_per_conversion' => $this->accountValue,
            'prior' => $prior,
            'false_share_max' => self::FALSE_SHARE_MAX,
            'watch_sureness' => self::WATCH_SURENESS,
            'sureness' => self::SURE,
            'winner_margin' => self::WINNER_MARGIN,
            'bid_quantile' => self::BID_QUANTILE,
        ];
    }
}
