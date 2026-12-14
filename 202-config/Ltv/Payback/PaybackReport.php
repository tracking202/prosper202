<?php

declare(strict_types=1);

namespace Prosper202\Ltv\Payback;

/**
 * Payback months and LTV:CAC per traffic source, from what PaybackMeasures
 * reads and the reports' spend: each source's acquisition cost is its spend
 * in the window over the paying customers it brought in the window, judged
 * against the revenue per account (less what refunds take back), churn and
 * expansion of its customers.
 *
 * A source's rates are its own customers' blended with the account's, in
 * proportion to how much history each has: the account's rates count as
 * PRIOR_SUBSCRIPTION_MONTHS of subscription history (twenty subscriptions
 * over the 90-day churn window) and a source's own history is added to
 * them. A source with years of its own subscribers is judged on them; one
 * with a handful leans on the account; one with none is the account's. No
 * cliff at a customer count moves a source's figures from one day to the
 * next. `measured.own_share` says how much of a source's churn is its own.
 *
 * Every judged figure carries an 80% likely range (PaybackUncertainty) from
 * the two counts it rests on, the cancellations behind churn and the new
 * customers behind the cost, and a verdict read from the range, not the
 * middle: a source is worth scaling only when even its cautious end pays
 * back within a year at three times its cost, and costs more than it earns
 * only when even its hopeful end does.
 *
 * The account's own figure (`total`) takes every new customer and every
 * cost the reports know of: `paid` is the spend over the paying customers
 * whose source spent, `blended` adds other_spend (what no click carries:
 * salaries, tools) over every new paying customer, tracked or not.
 */
final class PaybackReport
{
    /** Subscription-months of history the account's churn counts as in a source's (20 x 3). */
    public const float PRIOR_SUBSCRIPTION_MONTHS = 60.0;

    /** Customers the account's revenue per account and billing mix count as in a source's. */
    public const float PRIOR_CUSTOMERS = 5.0;

    /**
     * Below this many paying customers the account's own rates are rough,
     * and said so: the likely ranges show how rough.
     */
    public const int FEW_PAYING_CUSTOMERS = 20;

    /**
     * The most a year of revenue retention the model is given: 120%, what
     * the best subscription businesses keep up year after year. A month-on-month figure is
     * compounded over the whole horizon, so one large upgrade in a short
     * history (a $10 plan moved to $5,000) would otherwise make a lifetime
     * value of billions; expansion past it is cut back, and said so.
     */
    public const float MAX_NET_RETENTION_12M = 1.2;

    /** The most a staying customer's revenue is taken to have grown in a month (startingRevenue()). */
    public const float MAX_SURVIVOR_GROWTH = 0.05;

    /**
     * Customer-months of history at no growth that the account's growth is
     * weighed against before it takes back starting revenue (growthUsed()):
     * a few customers' plan changes are mostly noise, a steady rate over
     * hundreds of customers is not. Simulated books with steady, compounding
     * and randomly changing plans, large and small, read closest to their
     * true lifetime value between about 60 and 300; 150 is the middle.
     */
    public const float GROWTH_PRIOR_MONTHS = 150.0;

    /**
     * Events added to a count the account's churn is measured on: the
     * median of the rate a Poisson count of c gives under a Jeffreys prior
     * is near (c + 1/6) over the exposure, so a count of none reads as a
     * small rate, not as none at all (no churn would make every lifetime
     * the whole horizon).
     */
    public const float UNSEEN_EVENTS = 1 / 6;

    /** A source is worth scaling when its cautious end returns this and pays back within SCALE_PAYBACK_MONTHS. */
    public const float SCALE_LTV_CAC = 3.0;
    public const float SCALE_PAYBACK_MONTHS = 12.0;

    /** Each verdict, best first. */
    public const array VERDICTS = ['scale', 'keep', 'unsure', 'cut'];

    /** A range whose high end is at most this many times its low end is High confidence; MEDIUM_SPREAD for Medium. */
    private const float HIGH_SPREAD = 1.6;
    private const float MEDIUM_SPREAD = 3.0;

    /** More new customers than this to settle a verdict is not said as a number. */
    private const int MOST_TO_SETTLE = 10000;

    /**
     * A day with at least this many clicks and no cost, of a source that has
     * cost on other days of the range, is a day whose cost was not recorded.
     */
    public const int COST_GAP_MIN_CLICKS = 5;

    /** The figures a cost per customer feeds: what a source's partial cost leaves empty. */
    public const array COST_FIGURES = ['cac', 'cac_low', 'cac_high', 'payback_months', 'payback_low', 'payback_high',
        'cash_payback_months', 'simple_payback_months', 'ltv_cac', 'ltv_cac_low', 'ltv_cac_high',
        'profit_per_customer', 'payback_mark', 'ltv_cac_mark', 'confidence', 'verdict', 'customers_to_settle',
        'levers'];

    /**
     * Each source's days in the range by clicks and cost, from the reports'
     * day-by-day series grouped by source (ReportsController::timeseries()).
     *
     * @param list<array<string, mixed>> $days rows with period, group_id, total_clicks and total_cost
     * @return array<int, array{days: int, clicks: int, gap_days: list<string>, gap_clicks: int, costed_days: int}>
     */
    public static function costDays(array $days): array
    {
        $out = [];
        foreach ($days as $day) {
            foreach (['period', 'group_id', 'total_clicks', 'total_cost'] as $key) {
                if (!array_key_exists($key, $day)) {
                    throw new \UnexpectedValueException("A day of the cost series has no $key.");
                }
            }
            if ($day['group_id'] === null) {
                continue;
            }
            $id = (int) $day['group_id'];
            $clicks = (int) $day['total_clicks'];
            $cost = (float) $day['total_cost'];
            $out[$id] ??= ['days' => 0, 'clicks' => 0, 'gap_days' => [], 'gap_clicks' => 0, 'costed_days' => 0];
            $out[$id]['days'] += $clicks > 0 ? 1 : 0;
            $out[$id]['clicks'] += $clicks;
            $out[$id]['costed_days'] += $cost > 0 ? 1 : 0;
            if ($clicks >= self::COST_GAP_MIN_CLICKS && !($cost > 0)) {
                $out[$id]['gap_days'][] = (string) $day['period'];
                $out[$id]['gap_clicks'] += $clicks;
            }
        }
        foreach ($out as $id => $entry) {
            // A source with no cost on any day has no cost at all: that is the spend problem, not a gap.
            if ($entry['costed_days'] === 0) {
                $out[$id]['gap_days'] = [];
                $out[$id]['gap_clicks'] = 0;
            }
            sort($out[$id]['gap_days']);
        }

        return $out;
    }

    /**
     * A source whose cost covers only some of its days in the range (costDays())
     * keeps its lifetime value, and every figure its cost per customer feeds
     * is left empty, with the problem partial_cost: its cost would read as
     * lower than it is.
     *
     * @param array<string, mixed> $report build()'s answer
     * @param array<int, array<string, mixed>> $costDays costDays() for (at least) the report's rows
     * @return array<string, mixed>
     */
    public static function withCostGaps(array $report, array $costDays): array
    {
        foreach ($report['rows'] as $k => $row) {
            $gaps = $costDays[$row['id']]['gap_days'] ?? [];
            if (!($row['spend'] > 0) || $gaps === []) {
                continue;
            }
            $entry = $costDays[$row['id']];
            $problem = sprintf(
                '%d of the %d days it had clicks in this range have no cost recorded (%s), %d of its %d clicks:'
                . ' its cost per customer would read as lower than it is.',
                count($gaps),
                $entry['days'],
                count($gaps) === 1 ? 'on ' . $gaps[0] : 'the first on ' . $gaps[0] . ', the last on ' . end($gaps),
                $entry['gap_clicks'],
                $entry['clicks']
            );
            $row = array_replace($row, array_fill_keys(self::COST_FIGURES, null));
            $row['problems'] = ($row['problems'] ?? []) + ['partial_cost' => $problem];
            $row['verdict_reason'] = 'Not judged: ' . implode(' ', $row['problems']);
            $report['rows'][$k] = $row;
        }
        $report['summary'] = self::summary($report['rows']);

        return $report;
    }

    /**
     * @param list<array{id: int, name: string, cost: float}> $spend the reports' cost per source in the window
     * @param float $totalSpend the reports' cost in the window, sources or none
     * @param list<array<string, mixed>> $newCustomers PaybackMeasures::newCustomers()
     * @param list<array<string, mixed>> $subscriptions PaybackMeasures::subscriptions()
     * @param list<array<string, mixed>> $movement PaybackMeasures::revenueMovement()['rows']
     * @param list<array<string, mixed>> $refunds PaybackMeasures::refunds()
     * @param array{gross_margin: float, horizon_months: int, other_spend: float, currency?: string} $settings
     * @param int $offset the first row to work out, in the rows' order (spend, then new customers)
     * @param ?int $take how many rows to work out from $offset (null: every one). Only these get a
     *     model: the total needs every source's spend and customers, not every source's model, and an
     *     account with tens of thousands of sources would not fit a request's memory otherwise.
     * @return array{rows: list<array<string, mixed>>, total: array<string, mixed>} no summary: the caller cuts
     *     the rows to the page it answers and summarises those (summary())
     */
    public static function build(
        array $spend,
        float $totalSpend,
        array $newCustomers,
        array $subscriptions,
        array $movement,
        array $refunds,
        array $settings,
        int $offset = 0,
        ?int $take = null
    ): array {
        if ($offset < 0 || ($take !== null && $take < 0)) {
            throw new \LogicException('PaybackReport: offset and take are counts');
        }
        $sources = [];
        $named = static function (array &$sources, ?int $id, ?string $name): void {
            if ($id !== null && !isset($sources[$id])) {
                $sources[$id] = ['id' => $id, 'name' => $name, 'spend' => 0.0, 'new_customers' => 0,
                    'new_on_trial' => 0, 'new_identified' => 0];
            }
        };
        foreach ($spend as $row) {
            if ($row['cost'] > 0) {
                $named($sources, $row['id'], $row['name']);
                $sources[$row['id']]['spend'] = $row['cost'];
            }
        }
        $all = ['new_customers' => 0, 'new_on_trial' => 0, 'new_identified' => 0];
        $untracked = 0;
        foreach ($newCustomers as $row) {
            $counts = [
                'new_customers' => $row['new_paying'],
                'new_on_trial' => $row['new_on_trial'],
                'new_identified' => $row['new_customers'],
            ];
            foreach ($counts as $key => $n) {
                $all[$key] += $n;
            }
            if ($row['id'] === null) {
                $untracked += $counts['new_customers'];
                continue;
            }
            $named($sources, $row['id'], $row['name']);
            $sources[$row['id']] = $counts + $sources[$row['id']];
        }

        $account = self::accountRates(
            self::summed($subscriptions),
            self::summed($movement),
            self::summed($refunds),
            (int) $settings['horizon_months']
        );
        $currency = $settings['currency'] ?? null;

        $paid = ['new_customers' => 0, 'new_on_trial' => 0];
        $sourcedSpend = 0.0;
        foreach ($sources as $source) {
            $sourcedSpend += $source['spend'];
            if ($source['spend'] > 0) {
                $paid['new_customers'] += $source['new_customers'];
                $paid['new_on_trial'] += $source['new_on_trial'];
            }
        }
        $sources = array_values($sources);
        usort($sources, static fn (array $a, array $b): int => [$b['spend'], $b['new_customers'], $a['id']]
            <=> [$a['spend'], $a['new_customers'], $b['id']]);

        $subsById = self::byId($subscriptions);
        $moveById = self::byId($movement);
        $refundsById = self::byId($refunds);
        $rows = [];
        foreach (array_slice($sources, $offset, $take) as $source) {
            $id = $source['id'];
            $measured = self::sourceRates(
                $subsById[$id] ?? null,
                $moveById[$id] ?? null,
                $refundsById[$id] ?? null,
                $account,
                (int) $settings['horizon_months']
            );
            $in = self::inputs($measured, $settings) + [
                'paid_spend' => $source['spend'],
                'paid_customers' => (float) $source['new_customers'],
            ];
            $rows[] = [
                'id' => $source['id'],
                'name' => $source['name'],
                'spend' => $source['spend'],
                'new_customers' => $source['new_customers'],
                'new_on_trial' => $source['new_on_trial'],
                'new_identified' => $source['new_identified'],
            ] + self::judged($in, $measured, $currency, $source['new_on_trial']) + ['measured' => $measured];
        }

        $in = self::inputs($account, $settings) + [
            'paid_spend' => $totalSpend,
            'paid_customers' => (float) $paid['new_customers'],
            'all_customers' => (float) $all['new_customers'],
            'other_spend' => $settings['other_spend'],
        ];
        $model = self::explained(PaybackEngine::calc($in), $account, $currency, $in);
        $total = [
            'spend' => $totalSpend,
            'other_spend' => $settings['other_spend'],
            'unattributed_spend' => max(0.0, round($totalSpend - $sourcedSpend, 5)),
            'new_customers' => $all['new_customers'],
            'new_on_trial' => $all['new_on_trial'],
            'new_identified' => $all['new_identified'],
            'paid_customers' => $paid['new_customers'],
            'untracked_new_customers' => $untracked,
            'measured' => $account,
        ];
        if (isset($model['problems'])) {
            $total += ['paid' => null, 'blended' => null, 'main' => null, 'problems' => $model['problems']];
        } else {
            $total += array_intersect_key($model, array_flip([
                'paid', 'blended', 'main', 'ltv', 'ltv_formula', 'lifetime_months', 'gross_profit_per_month',
                'gross_revenue_churn', 'revenue_retained_per_month', 'net_revenue_retention_12m',
                'levers', 'curve', 'notes',
            ]));
            foreach (['paid' => $paid['new_on_trial'], 'blended' => $all['new_on_trial']] as $view => $trial) {
                if ($total[$view] !== null) {
                    $total[$view] += self::ranged($in, $model, $account, $view, $trial);
                }
            }
        }

        return ['rows' => $rows, 'total' => $total];
    }

    /**
     * The account's rates from its sources' sums. Customer and revenue churn
     * add UNSEEN_EVENTS to what they count.
     *
     * @param array<string, int|float> $subs
     * @param array<string, int|float> $move
     * @param array<string, int|float> $refunds
     * @return array<string, mixed>
     */
    public static function accountRates(
        array $subs,
        array $move,
        array $refunds,
        int $horizon = PaybackEngine::DEFAULT_HORIZON_MONTHS
    ): array
    {
        $raw = self::raw($subs, $move, $refunds);
        $arpa = $raw['paying'] > 0 ? $raw['mrr'] / $raw['paying'] : null;
        $growth = $raw['kept_starting'] > 0 ? $raw['kept_change'] / $raw['kept_starting'] : null;
        $revenueChurn = null;
        if ($raw['starting'] > 0) {
            $unseen = $arpa === null ? 0.0 : self::UNSEEN_EVENTS * $arpa;
            $revenueChurn = min(1.0, ($raw['lost_and_contraction'] + $unseen) / $raw['starting']);
        }
        $logoChurn = $raw['exposure'] > 0 ? ($raw['canceled'] + self::UNSEEN_EVENTS) / $raw['exposure'] : null;
        $expansion = $raw['starting'] > 0 ? $raw['expansion'] / $raw['starting'] : null;
        $contraction = $raw['starting'] > 0 ? $raw['contraction'] / $raw['starting'] : null;
        $customerMonths = $arpa !== null && $arpa > 0 ? max(0.0, $raw['kept_starting']) / $arpa : 0.0;
        $weight = $customerMonths / ($customerMonths + self::GROWTH_PRIOR_MONTHS);
        [$taken, $modelExpansion, $capped, $weighed] = self::growthUsed(
            $expansion,
            $contraction,
            $revenueChurn ?? $logoChurn,
            $raw['mrr_by_age'] === [] ? 0.0 : $weight
        );
        $measured = self::finished([
            'arpa' => $arpa,
            'arpa_start' => $raw['paying'] > 0 ? self::startingRevenue($raw, $taken, $horizon) / $raw['paying'] : null,
            'survivor_growth' => $growth,
            'survivor_growth_used' => $taken,
            'refund_rate' => $raw['billed'] > 0 ? min(1.0, $raw['refunded'] / $raw['billed']) : null,
            'logo_churn' => $logoChurn,
            'revenue_churn' => $revenueChurn,
            'expansion' => $expansion,
            'expansion_model' => $modelExpansion,
            'expansion_capped' => $capped,
            'expansion_weighed' => $weighed,
            'contraction' => $contraction,
            'growth_weight' => $weight,
            'annual_share' => $raw['active'] > 0 ? $raw['annual'] / $raw['active'] : null,
            'churn_events' => $raw['canceled'] + PaybackUncertainty::MIN_EVENTS,
            'churn_exposure' => $raw['exposure'],
            'own_share' => 1.0,
        ], $raw, 'account');
        if ($raw['paying'] < self::FEW_PAYING_CUSTOMERS) {
            $measured['basis_reason'] = 'The account has ' . self::customers((int) $raw['paying']) . ', so its'
                . ' churn and expansion rest on little history' . ($raw['canceled'] === 0 ? ' and no cancellation'
                . ' yet' : '') . ': the likely ranges show how far the figures could move as more customers pay'
                . ' for longer.';
        }

        return $measured;
    }

    /**
     * A source's rates: its own counts with the account's rates added as
     * history of PRIOR_SUBSCRIPTION_MONTHS (churn, revenue churn, expansion
     * and refunds, the revenue ones weighted by the account's revenue per
     * account) and PRIOR_CUSTOMERS (revenue per account, the share billed
     * yearly). A rate the account cannot measure either is the source's own,
     * or null.
     *
     * @param ?array<string, mixed> $subs
     * @param ?array<string, mixed> $move
     * @param ?array<string, mixed> $refunds
     * @param array<string, mixed> $account accountRates()
     * @return array<string, mixed>
     */
    public static function sourceRates(
        ?array $subs,
        ?array $move,
        ?array $refunds,
        array $account,
        int $horizon = PaybackEngine::DEFAULT_HORIZON_MONTHS
    ): array
    {
        $raw = self::raw($subs ?? [], $move ?? [], $refunds ?? []);
        $k = self::PRIOR_SUBSCRIPTION_MONTHS;
        $prior = self::PRIOR_CUSTOMERS;
        $revenueWeight = $account['arpa'] === null ? 0.0 : $k * $account['arpa'];
        $blend = static function (float $own, float $over, ?float $accountRate, float $weight): ?float {
            if ($accountRate === null || !($weight > 0)) {
                return $over > 0 ? $own / $over : null;
            }

            return ($own + $accountRate * $weight) / ($over + $weight);
        };
        $accountLogo = $account['logo_churn'];
        $ownShare = $accountLogo === null
            ? ($raw['exposure'] > 0 ? 1.0 : 0.0)
            : $raw['exposure'] / ($raw['exposure'] + $k);
        $basis = $ownShare >= 0.5 ? 'source' : ($ownShare > 0 ? 'blended' : 'account');
        // What the range rests on: the source's own counts and at most $k
        // months of the rest of the account's, never its own counted twice.
        $restExposure = max(0.0, (float) $account['exposure_months'] - $raw['exposure']);
        $restCanceled = max(0, (int) $account['canceled_in_window'] - $raw['canceled']);
        $restWeight = $restExposure > 0 ? min(1.0, $k / $restExposure) : 0.0;
        $growth = $blend($raw['kept_change'], $raw['kept_starting'], $account['survivor_growth'], $revenueWeight);
        $logoChurn = $blend($raw['canceled'], $raw['exposure'], $accountLogo, $k);
        $revenueChurn = $blend($raw['lost_and_contraction'], $raw['starting'], $account['revenue_churn'], $revenueWeight);
        $expansion = $blend($raw['expansion'], $raw['starting'], $account['expansion_measured'], $revenueWeight);
        $contraction = $blend($raw['contraction'], $raw['starting'], $account['contraction'], $revenueWeight);
        // Weighed as the account's growth is: a source's history is part of it.
        $weight = (float) $account['growth_weight'];
        [$taken, $modelExpansion, $capped, $weighed] = self::growthUsed(
            $expansion,
            $contraction,
            $revenueChurn ?? $logoChurn,
            $raw['mrr_by_age'] === [] ? 0.0 : $weight
        );
        $measured = self::finished([
            'arpa' => $blend($raw['mrr'], $raw['paying'], $account['arpa'], $prior),
            'arpa_start' => $blend(
                self::startingRevenue($raw, $taken, $horizon),
                $raw['paying'],
                $account['arpa_start'],
                $prior
            ),
            'survivor_growth' => $growth,
            'survivor_growth_used' => $taken,
            'refund_rate' => $blend($raw['refunded'], $raw['billed'], $account['refund_rate'], $revenueWeight),
            'logo_churn' => $logoChurn,
            'revenue_churn' => $revenueChurn,
            'expansion' => $expansion,
            'expansion_model' => $modelExpansion,
            'expansion_capped' => $capped,
            'expansion_weighed' => $weighed,
            'contraction' => $contraction,
            'growth_weight' => $weight,
            'annual_share' => $blend($raw['annual'], $raw['active'], $account['annual_share'], $prior),
            'churn_events' => $raw['canceled'] + $restWeight * $restCanceled + PaybackUncertainty::MIN_EVENTS,
            'churn_exposure' => $raw['exposure'] + $restWeight * $restExposure,
            'own_share' => $ownShare,
        ], $raw, $basis);
        if ($basis !== 'source') {
            $measured['basis_reason'] = $basis === 'account'
                ? 'None of its customers has a subscription history yet, so the account\'s rates stand in for its'
                    . ' own; its cost is its own.'
                : 'Its ' . self::customers((int) $raw['paying']) . ' carry ' . round($ownShare * 100)
                    . '% of its churn figure and the account\'s rates the rest, until it has more history of'
                    . ' its own.';
            if ($account['basis_reason'] !== null) {
                $measured['basis_reason'] .= ' ' . $account['basis_reason'];
            }
        }

        return $measured;
    }

    /**
     * The counts behind a set of rates, every one 0 when the row is missing.
     *
     * @param array<string, mixed> $subs
     * @param array<string, mixed> $move
     * @param array<string, mixed> $refunds
     * @return array<string, float|int>
     */
    private static function raw(array $subs, array $move, array $refunds): array
    {
        $active = (int) ($subs['active'] ?? 0);
        $canceled = (int) ($subs['canceled_in_window'] ?? 0);

        return [
            'paying' => (int) ($subs['paying_customers'] ?? 0),
            'mrr' => (float) ($subs['mrr'] ?? 0.0),
            'active' => $active,
            'annual' => (int) ($subs['active_annual'] ?? 0),
            'canceled' => $canceled,
            // Cancellations in the window over the months subscriptions
            // were billing in it (PaybackMeasures::subscriptions()).
            'exposure' => (float) ($subs['exposure_months'] ?? 0.0),
            'other_currency_active' => (int) ($subs['other_currency_active'] ?? 0),
            'starting' => (float) ($move['starting'] ?? 0.0),
            'lost_and_contraction' => (float) ($move['lost'] ?? 0.0) + (float) ($move['contraction'] ?? 0.0),
            'contraction' => (float) ($move['contraction'] ?? 0.0),
            // How the revenue of customers who stayed moved: what they started
            // the month with, and what expansion less contraction made of it.
            'kept_starting' => (float) ($move['starting'] ?? 0.0) - (float) ($move['lost'] ?? 0.0),
            'kept_change' => (float) ($move['expansion'] ?? 0.0) - (float) ($move['contraction'] ?? 0.0),
            'mrr_by_age' => $subs['mrr_by_age'] ?? [],
            'expansion' => (float) ($move['expansion'] ?? 0.0),
            'billed' => (float) ($refunds['billed'] ?? 0.0),
            'refunded' => (float) ($refunds['refunded'] ?? 0.0),
        ];
    }

    /**
     * The growth a staying customer's revenue is taken back by to its start,
     * and the expansion the model grows a new customer's revenue by, kept to
     * one rate so the two cancel: expansion is first cut back where it would
     * retain more than MAX_NET_RETENTION_12M of a year's revenue; what it
     * leaves over contraction (at most MAX_SURVIVOR_GROWTH) is weighed by
     * $weight, how much history the account's growth rests on, and the part
     * not believed comes off both. A rate below 0 takes nothing back: revenue
     * churn already charges the contraction, and starting higher would let
     * one downgrade make a source look better. With no ages to take back by
     * ($weight 0) expansion is only cut back.
     *
     * @return array{0: float, 1: ?float, 2: bool, 3: bool} the rate taken back by, the expansion the
     *     model is given, whether the retention cut applied and whether the weighing did
     */
    private static function growthUsed(?float $expansion, ?float $contraction, ?float $gross, float $weight): array
    {
        if ($expansion === null) {
            return [0.0, null, false, false];
        }
        $used = $expansion;
        if ($gross !== null) {
            $used = min($expansion, max(0.0, self::MAX_NET_RETENTION_12M ** (1 / 12) - 1 + $gross));
        }
        $capped = $used < $expansion;
        if (!($weight > 0)) {
            return [0.0, $used, $capped, false];
        }
        $grows = min(self::MAX_SURVIVOR_GROWTH, max(0.0, $used - ($contraction ?? 0.0)));
        $taken = $weight * $grows;

        return [$taken, $used - ($grows - $taken), $capped, $grows > $taken];
    }

    /**
     * Rates made into what the report answers: revenue per account after
     * refunds (`arpa_kept`, what the model is given), and the expansion the
     * model is given (growthUsed(); `expansion_measured` is the figure before).
     *
     * @param array<string, float|bool|null> $rates
     * @param array<string, float|int> $raw
     * @return array<string, mixed>
     */
    private static function finished(array $rates, array $raw, string $basis): array
    {
        $expansion = $rates['expansion'];
        $used = $rates['expansion_model'];
        $start = $rates['arpa_start'];

        return [
            'paying_customers' => (int) $raw['paying'],
            'arpa' => $rates['arpa'],
            'arpa_start' => $start,
            'survivor_growth' => $rates['survivor_growth'],
            'survivor_growth_used' => $rates['survivor_growth_used'],
            'contraction' => $rates['contraction'],
            'growth_weight' => $rates['growth_weight'],
            'refund_rate' => $rates['refund_rate'],
            'arpa_kept' => $start === null ? null : $start * (1 - ($rates['refund_rate'] ?? 0.0)),
            'logo_churn' => $rates['logo_churn'],
            'revenue_churn' => $rates['revenue_churn'],
            'expansion' => $used,
            'expansion_measured' => $expansion,
            'expansion_capped' => $rates['expansion_capped'],
            'expansion_weighed' => $rates['expansion_weighed'],
            'annual_share' => $rates['annual_share'],
            'canceled_in_window' => (int) $raw['canceled'],
            'exposure_months' => (float) $raw['exposure'],
            'churn_events' => $rates['churn_events'],
            'churn_exposure' => $rates['churn_exposure'],
            'own_share' => $rates['own_share'],
            'other_currency_active' => (int) $raw['other_currency_active'],
            'basis' => $basis,
            'basis_reason' => null,
        ];
    }

    /**
     * What today's billing customers paid when they began, summed: each
     * month-of-age's MRR taken back by $growth a month, the rate a staying
     * customer's revenue moves at (expansion less contraction, over the
     * revenue of those who stayed). The model grows a new customer's revenue
     * by expansion from their first month, so it starts from this, not from
     * today's average: customers who have stayed for years have already
     * expanded, and counting it again would overstate lifetime value by about
     * churn over net churn.
     *
     * $growth is growthUsed()'s: weighed by the history it rests on, and the
     * same rate the model grows by, so a rate that is wrong moves the start
     * and the growth after it the opposite ways. A subscription is taken back
     * over at most $horizon months, as the model grows a new one over no more.
     *
     * @param array<string, mixed> $raw
     */
    private static function startingRevenue(array $raw, ?float $growth, int $horizon): float
    {
        $byAge = $raw['mrr_by_age'];
        if ($byAge === [] || $growth === null || !($growth > 0)) {
            return (float) $raw['mrr'];
        }
        $step = 1 + min(self::MAX_SURVIVOR_GROWTH, $growth);
        $sum = 0.0;
        foreach ($byAge as $age => $mrr) {
            $sum += $mrr / $step ** min((int) $age, $horizon);
        }

        return $sum;
    }

    private static function customers(int $n): string
    {
        return $n . ($n === 1 ? ' paying customer' : ' paying customers');
    }

    /**
     * A source row's figures: the paid view of the model with its likely
     * ranges and verdict, or nulls and what stopped them.
     *
     * @param array<string, mixed> $in
     * @param array<string, mixed> $measured
     * @return array<string, mixed>
     */
    private static function judged(array $in, array $measured, ?string $currency, int $trial): array
    {
        $keys = ['cac', 'cac_low', 'cac_high', 'payback_months', 'payback_low', 'payback_high', 'cash_payback_months',
            'simple_payback_months', 'ltv', 'ltv_cac', 'ltv_cac_low', 'ltv_cac_high', 'profit_per_customer',
            'payback_mark', 'ltv_cac_mark', 'net_revenue_retention_12m', 'confidence', 'verdict',
            'customers_to_settle'];
        $model = self::explained(PaybackEngine::calc($in), $measured, $currency, $in);
        if (isset($model['problems'])) {
            return array_fill_keys($keys, null) + [
                'verdict_reason' => 'Not judged: ' . implode(' ', $model['problems']),
                'levers' => null,
                'problems' => $model['problems'],
            ];
        }
        $judged = $model['paid'];
        $ranged = self::ranged($in, $model, $measured, 'paid', $trial);

        return [
            'cac' => $judged['cac'],
            'cac_low' => $ranged['cac_low'],
            'cac_high' => $ranged['cac_high'],
            'payback_months' => $judged['payback_months'],
            'payback_low' => $ranged['payback_low'],
            'payback_high' => $ranged['payback_high'],
            'cash_payback_months' => $judged['cash_payback_months'],
            'simple_payback_months' => $judged['simple_payback_months'],
            'ltv' => $model['ltv'],
            'ltv_cac' => $judged['ltv_cac'],
            'ltv_cac_low' => $ranged['ltv_cac_low'],
            'ltv_cac_high' => $ranged['ltv_cac_high'],
            'profit_per_customer' => $judged['profit_per_customer'],
            'payback_mark' => $judged['payback_mark'],
            'ltv_cac_mark' => $judged['ltv_cac_mark'],
            'net_revenue_retention_12m' => $model['net_revenue_retention_12m'],
            'confidence' => $ranged['confidence'],
            'verdict' => $ranged['verdict'],
            'verdict_reason' => $ranged['verdict_reason'],
            'customers_to_settle' => $ranged['customers_to_settle'],
            'levers' => $model['levers'],
            'problems' => null,
        ];
    }

    /**
     * The likely range of a view's cost, payback and LTV:CAC, its confidence
     * and its verdict. Churn moves by the 80% range of the cancellations and
     * months it was measured on, churn_events over churn_exposure (customer
     * and revenue churn by the same factor); the
     * cost by that of the new paying customers it is spread over, those
     * still on a trial ($trial) counted as paying at the low end. The engine
     * is run with each input at each end and the two moves are added in
     * quadrature.
     *
     * @param array<string, mixed> $in the engine's inputs for $model
     * @param array<string, mixed> $model PaybackEngine::calc($in)
     * @param array<string, mixed> $measured
     * @return array<string, mixed>
     */
    private static function ranged(array $in, array $model, array $measured, string $view, int $trial): array
    {
        $judged = $model[$view];
        $count = (float) ($view === 'paid' ? $in['paid_customers'] : $in['all_customers']);
        $run = static function (array $patch) use ($in, $view): ?array {
            $again = PaybackEngine::calc(array_merge($in, $patch), false);

            return isset($again['problems']) ? null : $again[$view];
        };
        $point = (float) $measured['logo_churn'];
        $exposure = (float) $measured['churn_exposure'];
        [$low, $high] = $point > 0 && $exposure > 0
            ? PaybackUncertainty::rangeAround($point, (float) $measured['churn_events'], $exposure)
            : PaybackUncertainty::rateFactors((float) $measured['churn_events']);
        $churn = static function (float $factor) use ($in): array {
            $scaled = static fn (?float $rate): ?float => $rate === null ? null : min(0.99, $rate * $factor);

            return ['logo_churn' => $scaled($in['logo_churn']), 'revenue_churn' => $scaled($in['revenue_churn'])];
        };
        $fewest = PaybackUncertainty::gammaQuantile(
            $count + PaybackUncertainty::MIN_EVENTS,
            1.0,
            PaybackUncertainty::LOW
        );
        $most = PaybackUncertainty::gammaQuantile(
            $count + $trial + PaybackUncertainty::MIN_EVENTS,
            1.0,
            PaybackUncertainty::HIGH
        );
        $customers = static function (float $n) use ($in, $view, $count): array {
            if ($view === 'paid') {
                // All new customers hold the paid ones, so they move by as many.
                $all = $in['all_customers'] ?? null;

                return ['paid_customers' => $n] + (is_numeric($all) && $all > 0
                    ? ['all_customers' => max($n, (float) $all + $n - $count)] : []);
            }
            // Every new customer moves together, paid traffic's in proportion.
            return ['all_customers' => $n, 'paid_customers' => (float) ($in['paid_customers'] ?? 0.0) * $n / $count];
        };
        $better = [$run($churn($low)), $run($customers($most))];
        $worse = [$run($churn($high)), $run($customers($fewest))];
        $of = static fn (?array $moved, string $key): ?float => $moved === null ? null : $moved[$key];

        [$ratioLow, $ratioHigh] = PaybackUncertainty::combined(
            $judged['ltv_cac'],
            [$of($worse[0], 'ltv_cac'), $of($worse[1], 'ltv_cac')],
            [$of($better[0], 'ltv_cac'), $of($better[1], 'ltv_cac')]
        );
        [$paybackLow, $paybackHigh] = PaybackUncertainty::combined(
            $judged['payback_months'],
            [$of($better[0], 'payback_months'), $of($better[1], 'payback_months')],
            [$of($worse[0], 'payback_months'), $of($worse[1], 'payback_months')]
        );
        $spread = $ratioLow !== null && $ratioLow > 0 && $ratioHigh !== null ? $ratioHigh / $ratioLow : null;
        $confidence = $spread === null ? 'low'
            : ($spread <= self::HIGH_SPREAD ? 'high' : ($spread <= self::MEDIUM_SPREAD ? 'medium' : 'low'));
        $ratio = $judged['ltv_cac'];
        $logMove = static fn (?float $moved): ?float => $moved !== null && $moved > 0 && $ratio > 0
            ? abs(log($moved / $ratio)) : null;
        [$verdict, $reason, $toSettle] = self::verdictOf(
            $ratio,
            $ratioLow,
            $ratioHigh,
            $paybackHigh,
            $count,
            $trial,
            [$logMove($of($worse[0], 'ltv_cac')), $logMove($of($better[0], 'ltv_cac'))]
        );

        return [
            'cac_low' => $judged['cac'] * $count / $most,
            'cac_high' => $fewest > 0 ? $judged['cac'] * $count / $fewest : null,
            'payback_low' => $paybackLow,
            'payback_high' => $paybackHigh,
            'ltv_cac_low' => $ratioLow,
            'ltv_cac_high' => $ratioHigh,
            'confidence' => $confidence,
            'verdict' => $verdict,
            'verdict_reason' => $reason,
            'customers_to_settle' => $toSettle,
        ];
    }

    /**
     * What to do with a source, read from the ends of its range: scale when
     * the cautious end returns SCALE_LTV_CAC and pays back within
     * SCALE_PAYBACK_MONTHS, keep when it still returns its cost, cut when even
     * the hopeful end does not, and unsure between. An unsure verdict says how
     * many more new paying customers at the same cost would bring the near end
     * of its range across break-even (settled()).
     *
     * @param array{0: ?float, 1: ?float} $churnMoves the log move churn's own range makes toward the low end
     *     and toward the high end
     * @return array{0: string, 1: string, 2: ?int}
     */
    private static function verdictOf(
        float $ratio,
        ?float $low,
        ?float $high,
        ?float $paybackHigh,
        float $count,
        int $trial,
        array $churnMoves
    ): array {
        $scales = $low !== null && $low >= self::SCALE_LTV_CAC;
        if ($scales && $paybackHigh !== null && $paybackHigh <= self::SCALE_PAYBACK_MONTHS) {
            return ['scale', 'Even at the cautious end it pays back within ' . (int) self::SCALE_PAYBACK_MONTHS
                . ' months and returns at least ' . (int) self::SCALE_LTV_CAC . ' times its cost.', null];
        }
        if ($low !== null && $low >= 1) {
            return ['keep', 'Even at the cautious end a customer is worth more than they cost.', null];
        }
        if ($high !== null && $high < 1) {
            return ['cut', 'Even at the hopeful end a customer is worth less than they cost.', null];
        }
        $toSettle = $ratio > 0 ? self::settled($ratio, $count, $trial, $churnMoves) : null;
        $reason = 'It could land either side of break-even.';
        if ($toSettle !== null) {
            $reason .= ' About ' . number_format($toSettle) . ' more new paying '
                . ($toSettle === 1 ? 'customer' : 'customers') . ' from it at this cost would settle it.';
        } else {
            $reason .= ' It sits so close to break-even, or its churn is so little measured, that more customers'
                . ' alone will not settle it soon.';
        }

        return ['unsure', $reason, $toSettle];
    }

    /**
     * The fewest more new paying customers, at the same cost each, that bring
     * the near end of the LTV:CAC range across 1: the cost's move is the
     * Gamma quantile of the larger count, exactly as ranged() works it out,
     * and churn's own move stays as it is (more customers measure cost, not
     * churn). Null when churn's move alone already spans break-even or more
     * than MOST_TO_SETTLE would be needed.
     *
     * @param array{0: ?float, 1: ?float} $churnMoves
     */
    private static function settled(float $ratio, float $count, int $trial, array $churnMoves): ?int
    {
        $distance = abs(log($ratio));
        $churn = $churnMoves[$ratio >= 1 ? 0 : 1];
        if ($churn === null || $churn >= $distance) {
            return null;
        }
        $room = sqrt($distance ** 2 - $churn ** 2);
        $costMove = static function (float $n) use ($ratio, $trial): float {
            $half = PaybackUncertainty::MIN_EVENTS;

            return $ratio >= 1
                ? log($n / PaybackUncertainty::gammaQuantile($n + $half, 1.0, PaybackUncertainty::LOW))
                : log(PaybackUncertainty::gammaQuantile($n + $trial + $half, 1.0, PaybackUncertainty::HIGH) / $n);
        };
        $base = max(1.0, $count);
        if ($costMove($base + self::MOST_TO_SETTLE) > $room) {
            return null;
        }
        $lo = 0;
        $hi = self::MOST_TO_SETTLE;
        while ($lo < $hi) {
            $mid = intdiv($lo + $hi, 2);
            if ($costMove($base + $mid) <= $room) {
                $hi = $mid;
            } else {
                $lo = $mid + 1;
            }
        }

        return $lo > 0 ? $lo : null;
    }

    /**
     * The rows' verdicts counted, with the spend each holds, and the rows
     * that return the most and the least: over the rows of the page answered,
     * never the one past it a page is read with to say whether more remain.
     *
     * @param list<array<string, mixed>> $rows build()'s rows, cut to the page
     * @return array<string, mixed>
     */
    public static function summary(array $rows): array
    {
        $count = array_fill_keys(self::VERDICTS, 0) + ['not_judged' => 0];
        $spend = array_fill_keys(self::VERDICTS, 0.0) + ['not_judged' => 0.0];
        $best = null;
        $worst = null;
        $total = 0.0;
        foreach ($rows as $row) {
            $verdict = $row['verdict'] ?? 'not_judged';
            $count[$verdict]++;
            $spend[$verdict] += $row['spend'];
            $total += $row['spend'];
            if ($row['ltv_cac'] === null) {
                continue;
            }
            $named = ['id' => $row['id'], 'name' => $row['name'], 'ltv_cac' => $row['ltv_cac'],
                'verdict' => $verdict];
            if ($best === null || $row['ltv_cac'] > $best['ltv_cac']) {
                $best = $named;
            }
            if ($worst === null || $row['ltv_cac'] < $worst['ltv_cac']) {
                $worst = $named;
            }
        }

        return [
            'sources' => count($rows),
            'verdicts' => $count,
            'spend_by_verdict' => $spend,
            'spend' => $total,
            'spend_cut_share' => $total > 0 ? $spend['cut'] / $total : null,
            'best' => $best,
            'worst' => $worst,
        ];
    }

    /**
     * The engine's problems are worded for a form someone fills in; where a
     * measured figure caused one, say what in the data did.
     *
     * @param array<string, mixed> $model
     * @param array<string, mixed> $measured
     * @param array<string, mixed> $in the engine's inputs
     * @return array<string, mixed>
     */
    private static function explained(array $model, array $measured, ?string $currency, array $in): array
    {
        if (!isset($model['problems'])) {
            return $model;
        }
        $other = (int) $measured['other_currency_active'];
        if (isset($model['problems']['arpa'])) {
            $where = $currency === null ? 'the account\'s currency' : $currency;
            if ($measured['arpa'] !== null && ($measured['refund_rate'] ?? 0.0) >= 1) {
                $model['problems']['arpa'] = 'Refunds and chargebacks took back everything billed in the last '
                    . PaybackMeasures::REVENUE_MONTHS . ' complete months, so no revenue stays to pay a cost back.';
            } else {
                $model['problems']['arpa'] = $other > 0
                    ? "No active subscription bills in $where, the account's currency; $other bill in another currency"
                        . ' and are not counted, since their revenue cannot be added to it.'
                    : "No subscription in $where is active, so there is no revenue per account to measure.";
            }
        }
        if (isset($model['problems']['revenue_churn']) && $measured['revenue_churn'] !== null) {
            $model['problems']['revenue_churn'] = 'In the last ' . PaybackMeasures::REVENUE_MONTHS
                . ' complete months every customer who paid in one month paid nothing the next, so there'
                . ' is no lifetime to measure.';
        }
        if (isset($model['problems']['logo_churn']) && $measured['logo_churn'] === null) {
            $model['problems']['logo_churn'] = 'No subscription was active or canceled in the last '
                . PaybackMeasures::CHURN_WINDOW_DAYS . ' days, so there is no churn to measure.';
        }
        if (isset($model['problems']['spend'])) {
            $customers = max((float) ($in['paid_customers'] ?? 0.0), (float) ($in['all_customers'] ?? 0.0));
            $model['problems']['spend'] = $customers > 0
                ? 'Nothing was spent on it in this range, so there is no cost to pay back.'
                : 'None of the customers it brought in this range has paid yet, so there is no cost'
                    . ' per paying customer.';
        }

        return $model;
    }

    /**
     * @param array<string, mixed> $measured
     * @param array{gross_margin: float, horizon_months: int, other_spend: float} $settings
     * @return array<string, ?float>
     */
    private static function inputs(array $measured, array $settings): array
    {
        return [
            'arpa' => $measured['arpa_kept'],
            'gross_margin' => $settings['gross_margin'],
            'logo_churn' => $measured['logo_churn'],
            'revenue_churn' => $measured['revenue_churn'],
            'expansion' => $measured['expansion'],
            'annual_share' => $measured['annual_share'],
            // Revenue per account is what customers are charged, yearly plans
            // at their own price: their discount is already in it.
            'annual_discount' => 0.0,
            'horizon_months' => (float) $settings['horizon_months'],
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private static function byId(array $rows): array
    {
        $byId = [];
        foreach ($rows as $row) {
            if ($row['id'] !== null) {
                $byId[$row['id']] = $row;
            }
        }

        return $byId;
    }

    /**
     * Every row's counts and sums added, and its lists of them added entry by
     * entry (`mrr_by_age`): the account's, since every customer is in one row
     * (the null-id row holds those with no source).
     *
     * @param list<array<string, mixed>> $rows
     * @return array<string, int|float|array<int|string, int|float>>
     */
    private static function summed(array $rows): array
    {
        $sum = [];
        foreach ($rows as $row) {
            foreach ($row as $key => $value) {
                if ($key !== 'id' && (is_int($value) || is_float($value))) {
                    $sum[$key] = ($sum[$key] ?? 0) + $value;
                } elseif (is_array($value)) {
                    foreach ($value as $entry => $count) {
                        if (is_int($count) || is_float($count)) {
                            $sum[$key][$entry] = ($sum[$key][$entry] ?? 0) + $count;
                        }
                    }
                }
            }
        }

        return $sum;
    }
}
