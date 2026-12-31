<?php

declare(strict_types=1);

namespace Prosper202\DataEngine;

/**
 * Shared SQL fragments for the reporting metric columns (clicks, CTR, EPC,
 * ROI, ...). Every report against 202_dataengine selects this same set of
 * aggregates; previously the fragment was duplicated in every report method.
 *
 * CTR is click_out/clicks over the aggregated group — the orientation and
 * aggregation the variable report and the display formatter always used.
 * The legacy fragment computed (clicks/click_out) from the bare columns of
 * an arbitrary row in the group, which only affected ORDER BY `ctr` because
 * the formatter recomputes CTR for display.
 */
final class MetricsSql
{
    /**
     * Metric SELECT list for reports grouped by a dimension. The table alias
     * for 202_dataengine is `2st`.
     */
    public const GROUPED_SELECT = '
sum(clicks) as clicks, sum(click_out) as click_out,
CASE WHEN SUM(clicks) > 0 THEN (SUM(click_out)/SUM(clicks))*100 ELSE 0 END as ctr,
SUM(leads) AS leads,
CASE WHEN SUM(clicks) > 0 THEN (SUM(2st.click_lead)/SUM(clicks))*100 ELSE 0 END as su_ratio,
CASE WHEN SUM(leads) > 0 THEN (SUM(income) / SUM(leads)) ELSE 0 END AS payout,
SUM(2st.income) AS income,
CASE WHEN SUM(clicks) > 0 THEN SUM(2st.income)/SUM(clicks) ELSE 0 END as epc,
SUM(2st.cost) AS cost,
CASE WHEN SUM(clicks) > 0 THEN SUM(2st.cost)/SUM(clicks) ELSE 0 END AS cpc,
(SUM(2st.income)-SUM(2st.cost)) AS net,
CASE WHEN SUM(2st.cost) > 0 THEN ((SUM(2st.income)-SUM(2st.cost))/SUM(2st.cost)*100) ELSE 0 END as roi';

    /** groupedSelect() over rows that hold their group's sums already (ReportAggregation::byLabel()). */
    public static function ofSums(?ClickCurrencies $currencies = null): string
    {
        return (string) preg_replace('/\bSUM\(((?:2st\.)?\w+)\)/i', '$1', self::groupedSelect($currencies));
    }

    /**
     * GROUPED_SELECT, or, over clicks some of whose income is in another
     * currency, the same with that income beside it: each currency's sums
     * (ClickCurrencies::columns()), MIXED, 1 on a row with such an amount,
     * and the figures income is part of (payout, EPC, net, ROI) null there,
     * since nothing converts it. A row's income is the account's currency's.
     */
    public static function groupedSelect(?ClickCurrencies $currencies): string
    {
        if ($currencies === null) {
            return self::GROUPED_SELECT;
        }
        $sum = static fn (string $column): string => "SUM(2st.$column)";
        $mixed = $currencies->mixedSql($sum);
        $sql = preg_replace_callback(
            '/^(CASE WHEN .* END|\(SUM\(2st\.income\)-SUM\(2st\.cost\)\)) as (payout|epc|net|roi)\b/mi',
            static fn (array $m): string => "CASE WHEN $mixed THEN NULL ELSE $m[1] END AS $m[2]",
            self::GROUPED_SELECT,
            -1,
            $replaced
        );
        if ($sql === null || $replaced !== 4) {
            throw new \LogicException('The four figures income is part of were not found in GROUPED_SELECT');
        }

        return $sql . $currencies->columns($sum) . ", $mixed AS " . self::MIXED;
    }

    /** groupedSelect()'s column saying a row earned an amount in another currency. */
    public const string MIXED = 'other_money';

    private function __construct()
    {
    }
}
