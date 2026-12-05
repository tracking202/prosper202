<?php

declare(strict_types=1);

namespace Api\V3\Support;

use Prosper202\Report\CampaignDataMask;

/**
 * Campaign figures hidden from a role without access_to_campaign_data, as
 * every report page hides them (Prosper202\Report\CampaignDataMask): the
 * absolute clicks, leads and money become null, the ratios (EPC, CPC, ROI,
 * conversion rate, CPA) stay, and the response says `masked: true`. The
 * pages print '?'; a JSON number field holds null instead, so a client
 * reads "hidden", never a figure.
 *
 * The API answered every role in full: a Campaign viewer's key read the
 * income and cost its pages showed as '?'.
 */
final class CampaignFigures
{
    /** CampaignDataMask::METRICS, as the reports name them. */
    public const array REPORT = [
        'total_clicks', 'total_click_throughs', 'total_leads', 'total_income', 'total_cost', 'total_net',
    ];

    /**
     * A split test's absolute figures (SplitTestsController): each
     * version's visitors, conversions and revenue, and the counts read from
     * them. The chances, lifts, rates and revenue per visitor stay, as a
     * report's ratios do, once the test has the conversions a call waits
     * for (SplitTestAnalysis::masked()).
     */
    public const array SPLIT_TEST = [
        'visitors', 'conversions', 'revenue', 'revenue_squares', 'expected_visitors', 'clicks_outside_test',
        'visitors_needed_per_version', 'visitors_needed_per_version_for_mde', 'more_visitors', 'more_visitors_for_mde', 'more_visitors_to_call',
        'visitors_per_day',
    ];

    /**
     * A test plan's figures read from the test's own traffic
     * (TestPlansController), beside SPLIT_TEST's: the visitors a day and
     * every figure the visitors a day or a version's visitors so far can be
     * read back from. That is each count and cost, the exact days, and the
     * lift and power reached by a day (the curve, the planned end, the end
     * date checked, 2 and 4 weeks, so far), since each is the visitors by
     * then put through the plan's own settings. The rates, the lift asked
     * for, the settings and the visitors a version needs (made from the rate
     * alone) stay, and so do the whole weeks, days and dates, which place
     * the traffic within a week's width, not on a number.
     */
    public const array TEST_PLAN = [
        'visitors_per_variant_per_day', 'visitors_planned', 'cost_needed', 'cost_planned',
        'visitors_per_variant', 'more_visitors_per_variant', 'share_of_needed',
        'exact_days', 'detectable_lift', 'detectable_lift_in_2_weeks', 'detectable_lift_in_4_weeks',
        'at_planned_end.power', 'power_check.power', 'power_now', 'detectable_lift_now',
    ];

    /**
     * GET /reports/late-sales's counts and money beside the report's: the
     * sales seen, to come and expected, the range, the income expected, and
     * the sales and clicks its delay curves and rates were measured on, and
     * a curve's own weight, sales / (sales + 20), which gives its sales back.
     * The ratios (cost per sale, ROI, share arrived, sales per click) stay.
     */
    public const array LATE_SALES = [
        'sales_seen', 'sales_to_come', 'sales_expected', 'sales_low', 'sales_high', 'income_expected',
        'sales_measured', 'sales_after_horizon', 'history_clicks', 'own_weight',
    ];

    /** GET /reports/payout's money: the campaign's default payout. */
    public const array PAYOUT = ['aff_campaign_payout'];

    /**
     * The summary's own counts and money beside the report's: its people,
     * its conversions and refunds. refund_rate, a ratio, stays. Its
     * `unmatched_conversions` is hidden as `conversions`, in OTHER_CURRENCIES.
     */
    public const array SUMMARY = [
        'unique_visitors', 'unidentified_clicks', 'total_conversions', 'total_refunds', 'total_refund_amount',
    ];

    /**
     * The figures of an answer's `other_currencies` (the revenue recorded in
     * another currency than the account's: how many conversions, and how
     * much), hidden with the report's or the breakdown's own.
     */
    public const array OTHER_CURRENCIES = ['conversions', 'amount'];

    /**
     * A click's and a conversion's money: its cost and what it earned, as
     * the click's conversions panel hides them.
     */
    public const array RECORD = ['click_cpc', 'click_payout', 'amount', 'ledger_value', 'stated_amount'];

    /**
     * GET /spend-ledger's figures: what a platform billed, the impressions
     * and clicks it counted, and the clicks here that carry its ads.
     */
    public const array SPEND = ['impressions', 'platform_clicks', 'spend', 'matched_clicks', 'unallocated_spend'];

    /**
     * GET /spend-ledger/conversions' figures: the platform's and Prosper202's
     * conversions of each ad and what the platform valued them at.
     */
    public const array PLATFORM_CONVERSIONS = ['platform_conversions', 'click_through', 'view_through', 'sales', 'prosper202_conversions'];

    /**
     * GET /conversions/match-methods' figures: how many conversions each
     * campaign has by match method, how many count, and what they earned —
     * the counts as a report's leads are, the money as its income.
     */
    public const array MATCH_METHODS = ['conversions', 'counted', 'income'];

    /**
     * A goal's money, where a goal's definition is in the answer: what a
     * campaign pays for it (`payout`) and its fixed value (the definition's
     * `value.amount`). Not `value`, which a definition's conditions also use
     * for the value they compare an event property with.
     */
    public const array GOAL = ['payout', 'amount'];

    /**
     * An outcome's money, where no definition is in the answer (a goal's
     * outcomes, a re-evaluation): what each is worth (`value`) and what it
     * was or would be recorded at (`payout`, `amount`).
     */
    public const array GOAL_OUTCOME = ['value', 'payout', 'amount'];

    private function __construct()
    {
    }

    /** The permission whose absence hides the figures (CampaignDataMask's). */
    public static function permission(): string
    {
        return 'access_to_campaign_data';
    }

    /**
     * $response with every $keys entry, at any depth, set to null, and
     * `masked: true` beside its data. An entry written `parent.key` is the
     * key only inside an object under that name (a plan's `power` reached by
     * a day, not the `power` its settings ask for).
     *
     * @param array<mixed> $response
     * @param list<string> $keys
     * @return array<mixed>
     */
    public static function mask(array $response, array $keys): array
    {
        $walk = static function (array $node, string $parent = '') use (&$walk, $keys): array {
            foreach ($node as $key => $value) {
                if (is_array($value)) {
                    $node[$key] = $walk($value, (string) $key);
                } elseif (is_string($key) && (in_array($key, $keys, true) || in_array("$parent.$key", $keys, true))) {
                    $node[$key] = null;
                }
            }

            return $node;
        };
        $masked = $walk($response);
        $masked['masked'] = true;

        return $masked;
    }

    /** The metric names the pages mask, for the parity test to compare. */
    public static function pageMetrics(): array
    {
        return CampaignDataMask::METRICS;
    }
}
