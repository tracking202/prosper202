<?php

declare(strict_types=1);

namespace Prosper202\Ltv\Payback;

/**
 * Months to pay back what a customer cost, and lifetime value against it, for
 * a subscription business. It is a port of a JavaScript model, and
 * PaybackEngineParityTest holds it to that model's recorded answers, so a
 * change here is a change there.
 *
 * A cohort's monthly revenue is ARPA x r^t, r = 1 - gross revenue churn +
 * expansion; gross profit is that times gross margin. Lifetime value is the
 * gross profit summed over a capped horizon (12 to 240 months, 60 by
 * default), so a low churn cannot make it infinite. Payback is the month the
 * running gross profit reaches the acquisition cost, fractional within that
 * month, or null when it never does within 600 months. Customers on annual
 * prepay pay twelve months up front at a discount, which moves cash payback
 * earlier without moving the gross-profit payback.
 *
 * Every rate is a fraction a month (0.03 for 3%); a value left out is null.
 */
final class PaybackEngine
{
    public const int DEFAULT_HORIZON_MONTHS = 60;
    public const int MIN_HORIZON_MONTHS = 12;
    public const int MAX_HORIZON_MONTHS = 240;
    private const int MAX_PAYBACK_MONTHS = 600;

    /** The lever each `levers` row moves, in the order they are tried. */
    public const array LEVERS = [
        'cut_acquisition_cost' => 'Cut acquisition cost 10%',
        'raise_arpa' => 'Raise revenue per account 10%',
        'cut_churn' => 'Cut churn 10%',
        'raise_margin' => 'Gross margin up 5 points',
        'raise_expansion' => 'Expansion up 0.5 points a month',
        'more_annual' => 'Move 20% more customers to annual',
    ];

    /** Gross profit from one monthly-billed customer over months 1..m. */
    public static function cumMonthly(float $g, float $r, int $m): float
    {
        if ($m <= 0) {
            return 0.0;
        }

        return abs($r - 1) < 1e-12 ? $g * $m : $g * (1 - $r ** $m) / (1 - $r);
    }

    /**
     * Gross profit collected by month m from one annual-prepay customer:
     * twelve months at a discount at month 0, renewals at 12, 24, ...
     */
    public static function cumAnnual(float $g, float $r, float $discount, int $m): float
    {
        if ($m <= 0) {
            return 0.0;
        }
        $sum = 0.0;
        for ($year = 0; 12 * $year < $m; $year++) {
            $sum += 12 * $g * (1 - $discount) * $r ** (12 * $year);
        }

        return $sum;
    }

    /**
     * Months until $cumulative(m) covers $cac, fractional within the month
     * it is crossed; 0 for no cost; null if never within 600 months.
     *
     * @param callable(int): float $cumulative
     */
    public static function paybackOf(callable $cumulative, float $cac): ?float
    {
        if (!($cac > 0)) {
            return 0.0;
        }
        $previous = 0.0;
        for ($m = 1; $m <= self::MAX_PAYBACK_MONTHS; $m++) {
            $c = $cumulative($m);
            if ($c >= $cac) {
                return $m - 1 + ($c - $previous > 0 ? ($cac - $previous) / ($c - $previous) : 1);
            }
            $previous = $c;
        }

        return null;
    }

    /**
     * @param array{
     *     paid_spend?: ?float, other_spend?: ?float, paid_customers?: ?float, all_customers?: ?float,
     *     arpa?: ?float, gross_margin?: ?float, logo_churn?: ?float, revenue_churn?: ?float,
     *     expansion?: ?float, annual_share?: ?float, annual_discount?: ?float, horizon_months?: ?float
     * } $in paid_spend and paid_customers: what paid traffic cost and the customers it brought;
     *     all_customers and other_spend: every new customer, and spend the paid figure does not hold
     *     (salaries, tools), for the blended cost
     * @return array<string, mixed> `problems` (field => what to enter) when the numbers cannot be
     *     judged; otherwise the model, `paid` and `blended` (each null when its figures are missing),
     *     `main` (which of the two the rest is about), `levers`, `curve` and `notes`
     */
    public static function calc(array $in, bool $withLevers = true): array
    {
        $v = static function (string $key) use ($in): ?float {
            $value = $in[$key] ?? null;
            if (is_int($value)) {
                $value = (float) $value;
            }

            return is_float($value) && is_finite($value) ? $value : null;
        };
        $paidSpend = $v('paid_spend');
        $otherSpend = max(0.0, $v('other_spend') ?? 0.0);
        $paidNew = $v('paid_customers');
        $totalNew = $v('all_customers');
        $arpa = $v('arpa');
        $gm = $v('gross_margin');
        $logo = $v('logo_churn');
        $rev = $v('revenue_churn');
        $exp = max(0.0, $v('expansion') ?? 0.0);
        $share = min(1.0, max(0.0, $v('annual_share') ?? 0.0));
        $discount = min(0.9, max(0.0, $v('annual_discount') ?? 0.0));
        $horizonIn = $v('horizon_months');
        $horizonAsked = $horizonIn === null || $horizonIn == 0.0 ? self::DEFAULT_HORIZON_MONTHS : $horizonIn;
        $horizon = (int) min(self::MAX_HORIZON_MONTHS, max(self::MIN_HORIZON_MONTHS, self::jsRound($horizonAsked)));

        $problems = [];
        if (!($arpa !== null && $arpa > 0)) {
            $problems['arpa'] = 'Average monthly revenue per customer account (ARPA) has to be above 0.';
        }
        if (!($gm !== null && $gm > 0 && $gm <= 1)) {
            $problems['gross_margin'] = 'Gross margin has to be above 0 and at most 100%.';
        }
        if (!($logo !== null && $logo >= 0 && $logo < 1)) {
            $problems['logo_churn'] = 'Monthly customer churn has to be at least 0 and under 100%.';
        }
        if ($rev !== null && !($rev >= 0 && $rev < 1)) {
            $problems['revenue_churn'] = 'Monthly revenue churn has to be at least 0 and under 100%.';
        }
        $hasPaid = $paidSpend !== null && $paidSpend > 0 && $paidNew !== null && $paidNew > 0;
        $hasBlend = $totalNew !== null && $totalNew > 0 && (($paidSpend !== null && $paidSpend > 0) || $otherSpend > 0);
        if (!$hasPaid && !$hasBlend) {
            $problems['spend'] = 'It needs spend and the new customers that spend brought in.';
        }
        if ($paidNew !== null && $paidNew > 0 && $totalNew !== null && $totalNew > 0 && $paidNew > $totalNew) {
            $problems['paid_customers'] = 'New customers from paid traffic cannot be more than all new customers.';
        }
        if ($problems !== []) {
            return ['problems' => $problems];
        }
        if ($arpa === null || $gm === null || $logo === null) {
            throw new \LogicException('The checks above refuse a missing ARPA, margin or churn');
        }

        $gross = $rev ?? $logo;
        $r = max(0.0, 1 - $gross + $exp);
        $g = $arpa * $gm;
        $cacPaid = $hasPaid ? $paidSpend / $paidNew : null;
        $paidPart = $paidSpend !== null && $paidSpend > 0 ? $paidSpend : 0.0;
        $cacBlend = $hasBlend ? ($paidPart + $otherSpend) / $totalNew : null;
        $cum = static fn (int $m): float => self::cumMonthly($g, $r, $m);
        $cumCash = static fn (int $m): float => (1 - $share) * self::cumMonthly($g, $r, $m)
            + $share * self::cumAnnual($g, $r, $discount, $m);

        $ltv = (1 - $share) * self::cumMonthly($g, $r, $horizon)
            + $share * self::cumAnnual($g, $r, $discount, $horizon);
        $netChurn = $gross - $exp;

        $judge = static function (?float $cac) use ($g, $cum, $cumCash, $share, $ltv): ?array {
            if ($cac === null) {
                return null;
            }
            $payback = self::paybackOf($cum, $cac);
            $cash = $share > 0 ? self::paybackOf($cumCash, $cac) : $payback;
            $ratio = $ltv / $cac;

            return [
                'cac' => $cac,
                'simple_payback_months' => $cac / $g,
                'payback_months' => $payback,
                'cash_payback_months' => $cash,
                'ltv_cac' => $ratio,
                'profit_per_customer' => $ltv - $cac,
                'payback_mark' => $payback === null
                    ? 'bad' : ($payback <= 12 ? 'ok' : ($payback <= 24 ? 'warn' : 'bad')),
                'ltv_cac_mark' => $ratio >= 3 ? 'ok' : ($ratio >= 1 ? 'warn' : 'bad'),
            ];
        };
        $paid = $judge($cacPaid);
        $blended = $judge($cacBlend);
        $main = $blended ?? $paid;

        $levers = null;
        if ($withLevers) {
            $lever = static function (string $code, array $patch) use ($in): array {
                $again = self::calc(array_merge($in, $patch), false);
                $view = $again['blended'] ?? $again['paid'] ?? [];

                return [
                    'lever' => $code,
                    'label' => self::LEVERS[$code],
                    'payback_months' => $view['payback_months'] ?? null,
                    'cash_payback_months' => $view['cash_payback_months'] ?? null,
                    'ltv_cac' => $view['ltv_cac'] ?? null,
                ];
            };
            $levers = [
                $lever('cut_acquisition_cost', [
                    'paid_spend' => $paidSpend === null ? null : $paidSpend * 0.9,
                    'other_spend' => $otherSpend * 0.9,
                ]),
                $lever('raise_arpa', ['arpa' => $arpa * 1.1]),
                $lever('cut_churn', $rev !== null
                    ? ['revenue_churn' => $rev * 0.9, 'logo_churn' => $logo * 0.9]
                    : ['logo_churn' => $logo * 0.9]),
                $lever('raise_margin', ['gross_margin' => min(1.0, $gm + 0.05)]),
                $lever('raise_expansion', ['expansion' => $exp + 0.005]),
            ];
            if ($share < 0.95) {
                $levers[] = $lever('more_annual', [
                    'annual_share' => min(1.0, $share + 0.2),
                    'annual_discount' => $share > 0 || $discount > 0 ? $discount : 0.15,
                ]);
            }
        }

        $mainPayback = $main['payback_months'] ?? null;
        $curveMonths = (int) min(
            $horizon,
            max(24, ceil(($mainPayback === null || $mainPayback == 0.0 ? 24 : $mainPayback) * 1.5 / 6) * 6)
        );
        $curve = [];
        for ($m = 0; $m <= $curveMonths; $m++) {
            $curve[] = ['month' => $m, 'gross_profit' => $cum($m), 'cash' => $cumCash($m)];
        }

        $notes = [];
        if ($r >= 1) {
            $notes[] = 'net_negative_churn';
        }
        if ($rev === null && $exp > 0) {
            $notes[] = 'revenue_churn_from_logo_churn';
        }

        return [
            'arpa' => $arpa,
            'gross_margin' => $gm,
            'gross_profit_per_month' => $g,
            'logo_churn' => $logo,
            'revenue_churn' => $rev,
            'gross_revenue_churn' => $gross,
            'expansion' => $exp,
            'revenue_retained_per_month' => $r,
            'net_revenue_retention_12m' => $r ** 12,
            'annual_share' => $share,
            'annual_discount' => $discount,
            'horizon_months' => $horizon,
            'ltv' => $ltv,
            // The textbook ARPA x margin / churn, for comparison; none when
            // expansion outgrows churn, as the sum has no end then.
            'ltv_formula' => $netChurn > 0 ? $g / $netChurn : null,
            'lifetime_months' => $logo > 0 ? 1 / $logo : null,
            'paid' => $paid,
            'blended' => $blended,
            'main' => $blended !== null ? 'blended' : 'paid',
            'levers' => $levers,
            'curve' => $curve,
            'notes' => $notes,
        ];
    }

    /** Math.round(): half up, toward +infinity. */
    private static function jsRound(float $x): float
    {
        return floor($x + 0.5);
    }
}
