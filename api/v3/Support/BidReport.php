<?php

declare(strict_types=1);

namespace Api\V3\Support;

use Api\V3\Controllers\ReportsController;
use Api\V3\Exception\ValidationException;
use Prosper202\Bids\BidEngine;
use Prosper202\Bids\CampaignEconomics;
use Prosper202\Bids\Evidence;
use Prosper202\Bids\MeasuredCustomers;
use Prosper202\Database\Connection;

/**
 * A campaign's target bids (GET /reports/bids, Analyze › Target Bids, `p202
 * report bids`): what a new customer is worth over a horizon, and the cost
 * per sale, per click and per 1,000 views that keeps the profit the owner
 * wants, worked out by BidEngine.
 *
 * Each input is taken, in this order, from the request (`override`), the
 * campaign's saved economics (`saved`, CampaignEconomics), the campaign's
 * own figures over the report's window and its customers (`measured`), or
 * a default (`default`), and the answer names which. The measured ones:
 *
 *  - conversion rate: leads per click (the clicks the ads paid for, not
 *    the click-throughs the reports' conv_rate divides by), shrunk toward
 *    the account's other campaigns and taken at its 20th percentile
 *    (Evidence::conversionRate()): a few lucky sales do not set the bid;
 *  - order value: under the orders model the first counted sale per lead
 *    (repeat orders come in through repeat orders a year, not added to the
 *    first order); under the subscription model a subscription's average
 *    MRR when the campaign's customers have enough subscriptions, else the
 *    average payment, (income + refunded amount) / conversions, so a
 *    click's renewals are averaged rather than summed. Each is before
 *    refunds when a refund rate is applied and after them when none is, so
 *    refunds are taken off once. The campaign's payout when the window has
 *    no recorded sale amount;
 *  - refund rate: the share of the income before refunds that the
 *    summary's refunds took back (a partial refund counts as its part);
 *  - repeat orders, monthly churn and a subscription's price:
 *    MeasuredCustomers, over all of the campaign's customers (churn over
 *    the last 90 days, an exposure hazard taken at its 80th percentile,
 *    Evidence::churn()), not the report's window: a lifetime is not seen
 *    in a week of clicks;
 *  - the cost per click paid now: the window's average CPC.
 *
 * Future revenue is discounted at DISCOUNT_RATE_PCT a year and the repeat
 * rate halves every REPEAT_HALF_LIFE_MONTHS; the answer says so.
 *
 * Beside the campaign's bids, each traffic source's: its own leads per
 * click, shrunk toward the campaign's rate and taken at its 20th
 * percentile, priced at the campaign's customer value, against what it
 * costs. A cost per click is called under or over its target only when
 * Evidence::MIN_SALES sales stand behind the rate (`too_few_sales`).
 *
 * @phpstan-import-type Economics from CampaignEconomics
 */
final class BidReport
{
    /** A year's rate future revenue is discounted at, in percent. */
    public const float DISCOUNT_RATE_PCT = 10.0;

    /** Months for a customer's repeat-order rate to halve. */
    public const float REPEAT_HALF_LIFE_MONTHS = 12.0;

    /** The account's campaigns read for the conversion rate's prior, most clicks first. */
    public const int PRIOR_CAMPAIGNS_MAX = 500;

    /** What an input is when nothing gives it. order_value and conv_rate_pct have none. */
    public const array DEFAULTS = [
        'monthly_churn_pct' => 5.0,
        'repeat_orders_per_year' => 0.0,
        'horizon_months' => 12,
        'gross_margin_pct' => 100.0,
        'payment_fees_pct' => 0.0,
        'refund_rate_pct' => 0.0,
        'fixed_cost_per_customer' => 0.0,
        'close_rate_pct' => 100.0,
        'keep_profit_pct' => 30.0,
    ];

    /** The traffic sources compared, most clicks first. */
    public const int SOURCES_MAX = 25;

    /** The parameters beside the report window's: the campaign, the inputs, and the CPC paid now. */
    public static function params(): array
    {
        $inputs = array_values(array_diff(CampaignEconomics::FIELDS, ['platforms']));

        return array_values(array_unique([...ReportFilter::params(), ...$inputs, 'current_cpc']));
    }

    public function __construct(
        private readonly \mysqli $db,
        private readonly int $userId,
        private readonly ?int $now = null
    ) {
    }

    /**
     * @param array<string, mixed> $params
     * @return array{data: array<string, mixed>, other_currencies: mixed}
     */
    public function read(array $params): array
    {
        ReportFilter::rejectUnknown($params, self::params());
        $campaignId = QueryInt::required($params, 'aff_campaign_id', 1, PHP_INT_MAX, "the campaign's internal id");
        $overrides = self::overrides($params);
        $current = self::currentCpc($params);
        $window = array_intersect_key($params, array_flip(ReportFilter::params()));

        return $this->forCampaign($campaignId, $window, $overrides, $current);
    }

    /**
     * The answer for a campaign over a report window ($window: ReportFilter's
     * parameters), with figures given for this answer only ($overrides,
     * checked as CampaignEconomics::fromBody() checks them; platforms
     * included) and the cost per click paid now, if given. Without the
     * saved economics ($useSaved false), a figure not given here is the
     * measured one or the default: Analyze › Target Bids' "try" of a form
     * that is all of the economics, as saving it would make them.
     *
     * @param array<string, mixed> $window
     * @param array<string, mixed> $overrides
     * @return array{data: array<string, mixed>, other_currencies: mixed}
     */
    public function forCampaign(
        int $campaignId,
        array $window,
        array $overrides,
        ?float $current,
        bool $useSaved = true
    ): array {
        $account = $window;
        unset($account['aff_campaign_id']);
        $window['aff_campaign_id'] = (string) $campaignId;
        $reports = new ReportsController($this->db, $this->userId);
        [$campaign, $summary, $sources, $siblings, $stored, $customers, $firstOrder] = (new Connection($this->db))->atOneMoment(function () use ($reports, $campaignId, $window, $account, $useSaved): array {
            $campaign = $reports->payout(['aff_campaign_id' => (string) $campaignId])['data'];
            $summary = $reports->summary($window);
            $traffic = $summary['data'];
            $sources = $reports->breakdown($window + [
                'breakdown' => 'ppc_network', 'sort' => 'total_clicks', 'sort_dir' => 'DESC',
                'limit' => (string) self::SOURCES_MAX,
            ]);
            $siblings = $reports->breakdown($account + [
                'breakdown' => 'campaign', 'sort' => 'total_clicks', 'sort_dir' => 'DESC',
                'limit' => (string) self::PRIOR_CAMPAIGNS_MAX,
            ])['data'];
            $conn = new Connection($this->db);
            $stored = $useSaved ? (new CampaignEconomics($conn))->load($this->userId, $campaignId) : null;
            $customers = (new MeasuredCustomers($conn))->forCampaign(
                $this->userId,
                $campaignId,
                (string) $traffic['currency'],
                $this->now ?? time()
            );

            $firstOrder = $traffic['total_income'] != 0 || $traffic['total_conversions'] > 0 || $traffic['total_refunds'] > 0
                ? $reports->firstOrderAmounts($window, (string) $traffic['currency'])
                : ['gross' => 0.0, 'refunded' => 0.0, 'sales' => 0, 'verified' => true, 'explicit_zero' => false];

            return [$campaign, $summary, $sources, $siblings, $stored, $customers, $firstOrder];
        });
        $traffic = $summary['data'];
        $saved = $stored ?? CampaignEconomics::none();
        $rate = self::campaignRate($campaignId, $traffic, $siblings);
        $measured = self::measured($traffic, $customers, (float) $campaign['aff_campaign_payout'], $firstOrder, $rate);
        [$inputs, $platforms, $assumptions] = self::resolve($overrides, $saved, $measured);
        $currentSource = 'override';
        if ($current === null && $traffic['total_clicks'] > 0 && $traffic['avg_cpc'] > 0) {
            $current = (float) $traffic['avg_cpc'];
            $currentSource = 'measured';
        }

        $engine = self::engineInputs($inputs, $platforms, $current ?? 0.0);
        // A figure found nowhere is said as such; the engine's own checks
        // (which every given figure already passed) speak only otherwise.
        $problems = [];
        foreach (['order_value', 'conv_rate_pct'] as $required) {
            if ($inputs[$required]['value'] === null) {
                $problems[] = match ($required) {
                    'order_value' => match (true) {
                        $measured['income'] > 0 && $traffic['total_leads'] === 0
                            => 'The campaign has income but no leads in this window to divide it by: give an order value.',
                        !$measured['revenue_verified']
                            => 'Campaign revenue could not be verified in the account currency. Give an order value.',
                        $measured['income'] > 0 => 'Give an order value for this campaign.',
                        default => 'The campaign has no income in this window and no payout: give an order value.',
                    },
                    default => 'The campaign has no leads in this window: give a conversion rate,'
                        . ' or pick a window with leads.',
                };
            }
        }
        if ($problems === []) {
            $problems = BidEngine::problems($engine);
        }

        $data = [
            'aff_campaign_id' => $campaignId,
            'aff_campaign_name' => $campaign['aff_campaign_name'],
            'currency' => $traffic['currency'],
            'model' => $inputs['model']['value'],
            'inputs' => $inputs,
            'platforms_source' => $platforms['source'],
            'assumptions' => $assumptions,
            'measured' => $measured['shown'],
            'problems' => $problems,
            'result' => null,
            'profit_curve' => [],
            'current' => null,
            'platforms' => [],
            'traffic_sources' => [],
            'drivers' => [],
        ];
        if ($problems === []) {
            // The rate is the campaign's measure only when it was measured:
            // a rate given for it is the owner's evidence, not these sales.
            $rateMeasured = $inputs['conv_rate_pct']['source'] === 'measured';
            $data = self::answered(
                $data,
                BidEngine::analyze($engine),
                $engine,
                $currentSource,
                $sources['data'],
                $rateMeasured ? (int) $traffic['total_leads'] : null,
                $rate
            );
        }

        return ['data' => $data, 'other_currencies' => $summary['other_currencies']];
    }

    /**
     * The campaign's conversion rate as Evidence reads it: shrunk toward the
     * account's other campaigns over the same window (their pooled rate, once
     * Evidence::PRIOR_MEAN_MIN_SALES sales stand behind it), with a strength
     * the campaigns' spread measures.
     *
     * @param array<string, mixed> $traffic the summary's data
     * @param list<array<string, mixed>> $siblings the campaign breakdown's rows
     * @return array{observed: ?float, prior_mean: ?float, prior_clicks: float, mean: float, lower: float,
     *     quantile: float, sales: int, clicks: int}
     */
    private static function campaignRate(int $campaignId, array $traffic, array $siblings): array
    {
        $units = [];
        $otherSales = 0;
        $otherClicks = 0;
        foreach ($siblings as $row) {
            $sales = (int) $row['total_leads'];
            $clicks = (int) $row['total_clicks'];
            $units[] = [min($sales, $clicks), $clicks];
            if ((int) $row['id'] !== $campaignId) {
                $otherSales += min($sales, $clicks);
                $otherClicks += $clicks;
            }
        }
        $priorMean = $otherSales >= Evidence::PRIOR_MEAN_MIN_SALES && $otherClicks > $otherSales
            ? $otherSales / $otherClicks : null;
        $clicks = (int) $traffic['total_clicks'];

        return Evidence::conversionRate(
            min((int) $traffic['total_leads'], $clicks),
            $clicks,
            $priorMean,
            $priorMean === null ? null : Evidence::priorClicks($units)
        );
    }

    /**
     * The overrides in the query string, read as the body of PATCH
     * /campaigns/{id}/economics is: a number written as one, a refused value
     * named by its parameter.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private static function overrides(array $params): array
    {
        $body = [];
        foreach (CampaignEconomics::FIELDS as $field) {
            if ($field === 'platforms' || !array_key_exists($field, $params) || $params[$field] === '') {
                continue;
            }
            $raw = $params[$field];
            if (!is_string($raw)) {
                throw new ValidationException(
                    'Invalid ' . $field,
                    [$field => 'One value: ' . CampaignEconomics::what($field) . '.']
                );
            }
            if ($field === 'model') {
                $body[$field] = $raw;
            } elseif ($field === 'horizon_months') {
                $body[$field] = preg_match('/^[0-9]{1,3}$/D', $raw) === 1 ? (int) $raw : $raw;
            } else {
                $body[$field] = preg_match('/^[0-9]+(\.[0-9]+)?$/D', $raw) === 1 ? (float) $raw : $raw;
            }
        }
        $errors = [];
        $checked = CampaignEconomics::fromBody($body, $errors);
        PayloadKeys::refuse($errors);

        return $checked;
    }

    /** @param array<string, mixed> $params */
    private static function currentCpc(array $params): ?float
    {
        if (!array_key_exists('current_cpc', $params) || $params['current_cpc'] === '') {
            return null;
        }
        $raw = $params['current_cpc'];
        if (!is_string($raw) || preg_match('/^[0-9]{1,9}(\.[0-9]{1,8})?$/D', $raw) !== 1 || (float) $raw <= 0) {
            throw new ValidationException(
                'Invalid current_cpc',
                ['current_cpc' => 'The cost per click paid now: a number above 0.']
            );
        }

        return (float) $raw;
    }

    /**
     * The campaign's own figures, as the answer shows them (`shown`) and as
     * inputs (`inputs`, a field only where the figure is there to use;
     * the order value by model in `order_values`, after refunds, and in
     * `gross_order_values`, before them).
     *
     * A click's income is net of its reversals (a refund nets against its
     * sale, ClickValueCalculator rule 4), and the engine takes the refund
     * rate off the price: so the price a refund rate is applied to is the
     * income before refunds, and the measured rate is the share of that
     * income refunded, so that price × (1 − rate) is the value kept again
     * whether a refund was of all of a sale or part of it. `income`
     * is the income before refunds: what tells "no sales" from "every sale
     * refunded". The orders model takes the first counted sale per lead
     * because it projects the later purchases separately; the subscription
     * model, without enough subscriptions to price, the average payment,
     * since a click's income sums its renewals.
     *
     * @param array<string, mixed> $traffic the summary's data
     * @param array<string, mixed> $customers MeasuredCustomers::forCampaign()
     * @param array{gross: float, refunded: float, sales: int, verified: bool, explicit_zero: bool} $firstOrder
     * @param array<string, mixed> $rate campaignRate()
     * @return array{shown: array<string, mixed>, inputs: array<string, mixed>, payout: float, income: float, revenue_verified: bool,
     *     order_values: array{subscription: ?float, orders: ?float},
     *     gross_order_values: array{subscription: ?float, orders: ?float},
     *     refund_rates: array{subscription: ?float, orders: ?float}}
     */
    private static function measured(
        array $traffic,
        array $customers,
        float $payout,
        array $firstOrder,
        array $rate
    ): array {
        $clicks = (int) $traffic['total_clicks'];
        $leads = (int) $traffic['total_leads'];
        $income = (float) $traffic['total_income'];
        $refunded = max(0.0, (float) $traffic['total_refund_amount']);
        $gross = $income + $refunded;
        $conversions = (int) $traffic['total_conversions'];
        $inputs = [];
        if ($clicks > 0 && $leads > 0) {
            $inputs['conv_rate_pct'] = min(100.0, $rate['lower'] * 100);
        }
        $atRisk = $customers['subscriptions_active'] + $customers['subscriptions_past_due']
            + $customers['subscriptions_canceled_90d'];
        $enoughSubs = $atRisk >= MeasuredCustomers::MIN_SAMPLE;
        $churn = null;
        if ($customers['subscriber_months_90d'] > 0) {
            $otherMonths = $customers['account_subscriber_months_90d'] - $customers['subscriber_months_90d'];
            $otherCancels = $customers['account_canceled_90d'] - $customers['subscriptions_canceled_90d'];
            $default = self::DEFAULTS['monthly_churn_pct'] / 100;
            $priorBasis = $otherMonths >= Evidence::CHURN_PRIOR_MEAN_MIN_MONTHS ? 'account' : 'default';
            $prior = $priorBasis === 'account'
                ? Evidence::churn(max(0, $otherCancels), $otherMonths, $default)['mean']
                : $default;
            $churn = Evidence::churn(
                $customers['subscriptions_canceled_90d'],
                $customers['subscriber_months_90d'],
                $prior
            ) + ['prior_basis' => $priorBasis];
        }
        if ($enoughSubs) {
            $inputs['model'] = 'subscription';
            if ($churn !== null && $churn['upper'] < 1) {
                $inputs['monthly_churn_pct'] = $churn['upper'] * 100;
            }
        }
        // The order value is measured for the model the answer ends up with
        // (resolve()): a subscription's average MRR is no order's value.
        // A subscription's MRR is a price, before refunds, in both.
        $verified = $firstOrder['verified'];
        $canMeasurePerLead = $verified && $leads > 0 && ($gross > 0 || $firstOrder['explicit_zero']);
        // A lead is at least one payment, also where the ledger holds no
        // counted row of it (a click from before the ledger).
        $payments = max($conversions, $leads);
        $perPayment = $canMeasurePerLead ? max(0.0, $income) / $payments : null;
        $grossPerPayment = $canMeasurePerLead ? max(0.0, $gross) / $payments : null;
        $orderGross = $firstOrder['gross'];
        $orderRefund = max(0.0, $firstOrder['refunded']);
        $orderSales = $firstOrder['sales'];
        $firstPriceKnown = $orderGross > 0 || ($gross > 0 && $orderSales > 0) || $firstOrder['explicit_zero'];
        $grossFirst = $verified && $leads > 0 && $firstPriceKnown ? max(0.0, $orderGross) / $leads : null;
        $netFirst = $grossFirst === null ? null : max(0.0, $orderGross - $orderRefund) / $leads;
        $enoughPrices = $customers['subscriptions_priced'] >= MeasuredCustomers::MIN_SAMPLE;
        $mrr = $enoughSubs && $enoughPrices && $customers['monthly_price'] > 0
            ? (float) $customers['monthly_price'] : null;
        $orderValues = ['subscription' => $mrr ?? $perPayment, 'orders' => $netFirst];
        $grossOrderValues = ['subscription' => $mrr ?? $grossPerPayment, 'orders' => $grossFirst];
        $refundShare = $gross > 0 ? min(100.0, $refunded / $gross * 100) : 0.0;
        if ($customers['customers'] >= MeasuredCustomers::MIN_SAMPLE && $customers['repeat_orders_per_year'] !== null) {
            $inputs['repeat_orders_per_year'] = min(365.0, $customers['repeat_orders_per_year']);
        }
        $pct = static fn (?float $v): ?float => $v === null ? null : round($v * 100, 6);

        return [
            'inputs' => $inputs,
            'shown' => [
                'clicks' => $clicks,
                'leads' => $leads,
                'income' => $verified ? round($income, 5) : null,
                'cost' => round((float) $traffic['total_cost'], 5),
                'avg_cpc' => round((float) $traffic['avg_cpc'], 5),
                'conv_rate_pct' => $clicks > 0 ? round($leads / $clicks * 100, 6) : null,
                'conversion_rate' => [
                    'observed_pct' => $pct($rate['observed']),
                    'prior_pct' => $pct($rate['prior_mean']),
                    'prior_basis' => $rate['prior_mean'] === null ? 'none' : 'account',
                    'prior_clicks' => round($rate['prior_clicks'], 2),
                    'posterior_mean_pct' => $pct($rate['mean']),
                    'used_pct' => $pct($rate['lower']),
                    'quantile_pct' => round($rate['quantile'] * 100, 6),
                    'sales_needed_for_verdict' => Evidence::MIN_SALES,
                ],
                'income_per_lead' => $verified && $leads > 0 ? round($income / $leads, 5) : null,
                'income_per_lead_before_refunds' => $verified && $leads > 0 ? round($gross / $leads, 5) : null,
                'average_order_value' => $verified ? self::rounded($grossPerPayment) : null,
                'payout' => round($payout, 5),
                'conversions' => $conversions,
                'refunds' => (int) $traffic['total_refunds'],
                'refund_amount' => $verified ? round($refunded, 5) : null,
                'refund_rate_pct' => $verified ? round($refundShare, 6) : null,
                'customers' => $customers['customers'],
                'repeat_orders_per_year' => self::rounded($customers['repeat_orders_per_year']),
                'subscriptions_active' => $customers['subscriptions_active'],
                'subscriptions_past_due' => $customers['subscriptions_past_due'],
                'subscriptions_canceled_90d' => $customers['subscriptions_canceled_90d'],
                'subscriber_months_90d' => round($customers['subscriber_months_90d'], 4),
                'monthly_churn_pct' => $pct($churn['observed'] ?? null),
                'churn' => $churn === null ? null : [
                    'prior_pct' => $pct($churn['prior']),
                    'prior_basis' => $churn['prior_basis'],
                    'prior_subscriber_months' => $churn['prior_months'],
                    'posterior_mean_pct' => $pct($churn['mean']),
                    'used_pct' => $pct($churn['upper']),
                    'quantile_pct' => round($churn['quantile'] * 100, 6),
                ],
                'monthly_price' => self::rounded($customers['monthly_price']),
                'min_sample' => MeasuredCustomers::MIN_SAMPLE,
            ],
        ] + [
            'payout' => $payout, 'income' => $gross, 'revenue_verified' => $verified,
            'order_values' => $orderValues, 'gross_order_values' => $grossOrderValues,
            'refund_rates' => [
                'subscription' => $verified && $conversions >= MeasuredCustomers::MIN_SAMPLE ? $refundShare : null,
                'orders' => $verified && $orderSales >= MeasuredCustomers::MIN_SAMPLE && $orderGross > 0
                    ? min(100.0, $orderRefund / $orderGross * 100) : null,
            ],
        ];
    }

    /**
     * Each input with its value and where it came from; the platforms; and
     * the defaults that stand in for something only the owner knows.
     *
     * @param array<string, mixed> $overrides
     * @param Economics $saved
     * @param array{shown: array<string, mixed>, inputs: array<string, mixed>, payout: float, income: float, revenue_verified: bool,
     *     order_values: array{subscription: ?float, orders: ?float},
     *     gross_order_values: array{subscription: ?float, orders: ?float},
     *     refund_rates: array{subscription: ?float, orders: ?float}} $measured
     * @return array{
     *     0: array<string, array{value: mixed, source: string}>,
     *     1: array{list: list<array{name: string, ctr_pct: float, converts_pct: float}>, source: string},
     *     2: list<string>
     * }
     */
    private static function resolve(array $overrides, array $saved, array $measured): array
    {
        $inputs = [];
        // The measured order value a refund rate is applied to is the one
        // before refunds; with none applied, the one after (measured()).
        foreach (CampaignEconomics::FIELDS as $field) {
            if ($field === 'platforms') {
                continue;
            }
            if (array_key_exists($field, $overrides) && $overrides[$field] !== null) {
                $inputs[$field] = ['value' => $overrides[$field], 'source' => 'override'];
            } elseif ($saved[$field] !== null) {
                $inputs[$field] = ['value' => $saved[$field], 'source' => 'saved'];
            } elseif ($field === 'order_value') {
                $model = $inputs['model']['value'];
                // The model comes before order_value. A supplied rate, including zero, uses gross.
                $refundRate = $overrides['refund_rate_pct'] ?? $saved['refund_rate_pct'] ?? $measured['refund_rates'][$model];
                $measuredValue = $measured[$refundRate !== null ? 'gross_order_values' : 'order_values'][$model];
                $inputs[$field] = match (true) {
                    $measuredValue !== null => ['value' => $measuredValue, 'source' => 'measured'],
                    // The payout stands in only for income there is none of:
                    // income without leads to divide it by is no payout.
                    $measured['revenue_verified'] && $measured['income'] <= 0 && $measured['payout'] > 0
                        => ['value' => $measured['payout'], 'source' => 'payout'],
                    default => ['value' => null, 'source' => 'default'],
                };
            } elseif ($field === 'refund_rate_pct' && $measured['refund_rates'][$inputs['model']['value']] !== null) {
                $inputs[$field] = ['value' => $measured['refund_rates'][$inputs['model']['value']], 'source' => 'measured'];
            } elseif (array_key_exists($field, $measured['inputs'])) {
                $inputs[$field] = ['value' => $measured['inputs'][$field], 'source' => 'measured'];
            } elseif ($field === 'model') {
                $inputs[$field] = ['value' => 'orders', 'source' => 'default'];
            } else {
                $inputs[$field] = ['value' => self::DEFAULTS[$field] ?? null, 'source' => 'default'];
            }
        }
        foreach ($inputs as $field => $input) {
            if (is_float($input['value'])) {
                $inputs[$field]['value'] = round($input['value'], 6);
            }
        }
        // No platform's click-through rate is assumed: a CPM per platform is
        // shown for the platforms the owner names, with their own CTRs.
        $platforms = match (true) {
            ($overrides['platforms'] ?? null) !== null => ['list' => $overrides['platforms'], 'source' => 'override'],
            $saved['platforms'] !== null => ['list' => $saved['platforms'], 'source' => 'saved'],
            default => ['list' => [], 'source' => 'none'],
        };

        $assumptions = [];
        if (!$measured['revenue_verified']) {
            $assumptions[] = 'Recorded revenue was withheld because it could not be verified in the account currency.';
        }
        if ($inputs['gross_margin_pct']['source'] === 'default') {
            $assumptions[] = 'Gross margin is taken as 100%, the order value all profit.'
                . ' Give the margin if the sale has costs of goods.';
        }
        $shown = $measured['shown'];
        if ($inputs['conv_rate_pct']['source'] === 'measured') {
            $cr = $shown['conversion_rate'];
            $assumptions[] = 'The conversion rate is ' . self::pct($cr['used_pct']) . ', not the '
                . self::pct($cr['observed_pct']) . ' measured: ' . $shown['leads'] . ' leads in '
                . number_format((int) $shown['clicks']) . ' clicks'
                . ($cr['prior_basis'] === 'account'
                    ? ', weighed with the account\'s other campaigns (' . self::pct($cr['prior_pct']) . ')'
                    : '')
                . ', taken at the rate it is at least with 80% probability, so a few lucky sales do not raise the bid.';
            if ($shown['leads'] < Evidence::MIN_SALES) {
                $assumptions[] = 'Fewer than ' . Evidence::MIN_SALES . ' leads stand behind the conversion rate:'
                    . ' the bids are a careful first estimate, and no CPC is called under or over its target yet.';
            }
        }
        if ($inputs['model']['value'] === 'subscription' && $inputs['monthly_churn_pct']['source'] === 'default') {
            $assumptions[] = 'Monthly churn is taken as ' . self::DEFAULTS['monthly_churn_pct']
                . '%: too few of the campaign\'s subscriptions to measure it.';
        }
        if ($inputs['model']['value'] === 'subscription' && $inputs['monthly_churn_pct']['source'] === 'measured') {
            $churn = $shown['churn'];
            $assumptions[] = 'Monthly churn is ' . self::pct($churn['used_pct']) . ': '
                . $shown['subscriptions_canceled_90d'] . ' cancellations in '
                . number_format((float) $shown['subscriber_months_90d'], 1)
                . ' subscriber-months of the last 90 days (past-due ones still at risk), weighed with '
                . ($churn['prior_basis'] === 'account' ? 'the account\'s other campaigns' : 'a 5% prior')
                . ' and taken at the churn it is under with 80% probability.';
        }
        if ($inputs['model']['value'] === 'orders' && $inputs['repeat_orders_per_year']['source'] === 'default') {
            $assumptions[] = 'No repeat orders are counted: too few of the campaign\'s customers to measure them.';
        }
        if ($inputs['keep_profit_pct']['source'] === 'default') {
            $assumptions[] = 'The target keeps ' . self::DEFAULTS['keep_profit_pct']
                . '% of each customer\'s profit; the most to bid keeps none.';
        }
        if ($inputs['horizon_months']['value'] > 1) {
            $assumptions[] = 'Revenue after the first sale is discounted at ' . self::pct(self::DISCOUNT_RATE_PCT)
                . ' a year' . ($inputs['model']['value'] === 'orders'
                    ? ', and the repeat-order rate is taken to halve every '
                        . (int) self::REPEAT_HALF_LIFE_MONTHS . ' months'
                    : '')
                . '. A refunded customer is counted as buying nothing after.';
        }
        if ($inputs['order_value']['source'] === 'payout') {
            $assumptions[] = 'The order value is the campaign\'s payout: no sale amount was recorded in this window.';
        }

        return [$inputs, $platforms, $assumptions];
    }

    /**
     * @param array<string, array{value: mixed, source: string}> $inputs
     * @param array{list: list<array{name: string, ctr_pct: float, converts_pct: float}>, source: string} $platforms
     * @return array<string, mixed>
     */
    private static function engineInputs(array $inputs, array $platforms, float $current): array
    {
        $pct = static fn (string $f): float => (float) ($inputs[$f]['value'] ?? 0) / 100;

        return [
            'model' => (string) $inputs['model']['value'],
            'price' => (float) ($inputs['order_value']['value'] ?? 0),
            'churn' => $pct('monthly_churn_pct'),
            'repeat' => (float) $inputs['repeat_orders_per_year']['value'],
            'horizon' => (int) $inputs['horizon_months']['value'],
            'margin' => $pct('gross_margin_pct'),
            'fees' => $pct('payment_fees_pct'),
            'refunds' => $pct('refund_rate_pct'),
            'fixed' => (float) $inputs['fixed_cost_per_customer']['value'],
            'cr' => $pct('conv_rate_pct'),
            'close' => $pct('close_rate_pct'),
            'keep' => $pct('keep_profit_pct'),
            'current' => $current,
            'discount' => self::DISCOUNT_RATE_PCT / 100,
            'halfLife' => self::REPEAT_HALF_LIFE_MONTHS,
            'platforms' => array_map(static fn (array $p): array => [
                'name' => $p['name'],
                'ctr' => $p['ctr_pct'] / 100,
                'crMult' => $p['converts_pct'] / 100,
            ], $platforms['list']),
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $a BidEngine::analyze()
     * @param array<string, mixed> $engine
     * @param list<array<string, mixed>> $sources the ppc_network breakdown's rows
     * @param ?int $rateSales the sales behind the campaign's rate when it was measured, null when it was given
     * @param array<string, mixed> $rate campaignRate()
     * @return array<string, mixed>
     */
    private static function answered(
        array $data,
        array $a,
        array $engine,
        string $currentSource,
        array $sources,
        ?int $rateSales,
        array $rate
    ): array {
        $r = static fn (?float $v): ?float => self::rounded($v);
        $data['result'] = [
            'click_to_customer_rate_pct' => $r($a['rate'] * 100),
            'first_sale_revenue' => $r($a['revFirst']),
            'lifetime_revenue' => $r($a['revLife']),
            'first_sale_profit' => $r($a['first']),
            'lifetime_profit' => $r($a['life']),
            'target_cpa' => $r($a['tgtCpa']),
            'max_cpa' => $r($a['maxCpa']),
            'first_sale_cpa' => $r($a['firstCpa']),
            'target_cpc' => $r($a['tgtCpc']),
            'max_cpc' => $r($a['maxCpc']),
            'first_sale_cpc' => $r($a['firstCpc']),
            'target_roas' => $r($a['targetRoas']),
            'breakeven_roas' => $r($a['breakevenRoas']),
            'first_sale_roas' => $r($a['firstRoas']),
            'platform_roas_target' => $r($a['platformRoasTarget']),
            'platform_roas_breakeven' => $r($a['platformRoasBreak']),
            'payback_months_target' => $r($a['paybackTarget']),
            'first_sale_loss' => $a['firstLoss'],
            'discount_rate_pct' => self::DISCOUNT_RATE_PCT,
            'repeat_half_life_months' => $engine['model'] === 'orders' ? self::REPEAT_HALF_LIFE_MONTHS : null,
        ];
        $tooFew = $rateSales !== null && $rateSales < Evidence::MIN_SALES;
        $curve = [];
        foreach ($a['curve'] as $month => $profit) {
            $curve[] = ['month' => $month, 'profit' => $r($profit)];
        }
        $data['profit_curve'] = $curve;
        if (isset($a['current'])) {
            $c = $a['current'];
            $data['current'] = [
                'cpc' => $r($c['cpc']),
                'source' => $currentSource,
                'cpa' => $r($c['cpa']),
                'profit_per_customer' => $r($c['perCustomer']),
                'profit_per_1000_clicks' => $r($c['perThousand']),
                'needed_conv_rate_pct' => $c['needRate'] === null ? null : $r($c['needRate'] * 100),
                'needed_conv_rate_for_target_pct' => $c['needRateTgt'] === null ? null : $r($c['needRateTgt'] * 100),
                'payback_months' => $r($c['payback']),
                'verdict' => $tooFew ? 'too_few_sales' : self::verdict($c['cpc'], $a['tgtCpc'], $a['maxCpc']),
            ];
        }
        foreach ($a['platforms'] as $p) {
            $data['platforms'][] = [
                'name' => $p['name'],
                'ctr_pct' => $r($p['ctr'] * 100),
                'converts_pct' => $r($p['crMult'] * 100),
                'target_cpc' => $r($p['tgtCpc']),
                'max_cpc' => $r($p['maxCpc']),
                'target_cpm' => $r($p['tgtCpm']),
                'max_cpm' => $r($p['maxCpm']),
            ];
        }
        // Each source's rate is shrunk toward the campaign's (its posterior
        // mean when the rate was measured, the rate given otherwise), with a
        // strength the sources' spread measures, and taken at its 20th
        // percentile, as the campaign's is.
        $close = $engine['close'];
        $toward = $rateSales !== null ? $rate['mean'] : $engine['cr'];
        $units = array_map(
            static fn (array $row): array => [min((int) $row['total_leads'], (int) $row['total_clicks']),
                (int) $row['total_clicks']],
            $sources
        );
        $strength = $toward > 0 && $toward < 1 ? Evidence::priorClicks($units) : null;
        foreach ($sources as $row) {
            $clicks = (int) $row['total_clicks'];
            $leads = min((int) $row['total_leads'], $clicks);
            $estimate = Evidence::conversionRate(
                $leads,
                $clicks,
                $toward > 0 && $toward < 1 ? $toward : null,
                $strength
            );
            $sourceRate = $estimate['lower'] * $close;
            $avgCpc = (float) $row['avg_cpc'];
            $target = $a['tgtCpa'] * $sourceRate;
            $max = $a['maxCpa'] * $sourceRate;
            $data['traffic_sources'][] = [
                'ppc_network_id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'clicks' => $clicks,
                'leads' => $leads,
                'conv_rate_pct' => $clicks > 0 ? $r($leads / $clicks * 100) : null,
                'conv_rate_used_pct' => $r($estimate['lower'] * 100),
                'avg_cpc' => $r($avgCpc),
                'target_cpc' => $r($target),
                'max_cpc' => $r($max),
                'verdict' => match (true) {
                    $leads === 0 => 'no_leads',
                    $leads < Evidence::MIN_SALES => 'too_few_sales',
                    $avgCpc > 0 => self::verdict($avgCpc, $target, $max),
                    default => 'no_cost',
                },
            ];
        }
        foreach ($a['tornado'] as $d) {
            $data['drivers'][] = [
                'input' => self::DRIVER_FIELDS[$d['k']],
                'label' => $d['label'],
                'target_cpc_change_if_20pct_better' => $r($d['better']),
                'target_cpc_change_if_20pct_worse' => $r($d['worse']),
            ];
        }

        return $data;
    }

    /** The engine's driver keys, as the inputs name them. */
    private const array DRIVER_FIELDS = [
        'price' => 'order_value',
        'margin' => 'gross_margin_pct',
        'cr' => 'conv_rate_pct',
        'close' => 'close_rate_pct',
        'churn' => 'monthly_churn_pct',
        'repeat' => 'repeat_orders_per_year',
        'refunds' => 'refund_rate_pct',
        'fixed' => 'fixed_cost_per_customer',
    ];

    /** Where a cost per click stands: at or under the target, between it and the most, or over the most. */
    public static function verdict(float $cpc, float $target, float $max): string
    {
        if ($cpc <= $target) {
            return 'under_target';
        }

        return $cpc <= $max ? 'above_target' : 'over_max';
    }

    private static function pct(?float $v): string
    {
        return $v === null ? '–' : rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.') . '%';
    }

    private static function rounded(?float $v): ?float
    {
        return $v === null ? null : round($v, 6);
    }
}
