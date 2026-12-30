<?php

declare(strict_types=1);

namespace Prosper202\Bids;

use Prosper202\Click\LatestVisit;
use Prosper202\Database\Connection;
use UnexpectedValueException;

/**
 * What a campaign's own customers show about their lifetime, for the bids:
 * how often they order again, and for subscriptions how many cancel a month
 * and what one pays a month. A customer is the campaign's when the latest
 * visit of the customer's first click is one of the campaign's clicks, as
 * Analyze › LTV's campaign breakdown reads it (MysqlLtvRepository), and the
 * customer is the account's own (not merged into another).
 *
 *  - repeat orders a year: orders after each customer's first, over the
 *    years since each was first seen (at least a month each, so a customer
 *    of last week does not count as a year's buyer);
 *  - monthly churn: the cancellations of the last 90 days and the
 *    subscriber-months at risk in them, over paid subscriptions (MRR above
 *    0) started by the observation time. A subscription is at risk from
 *    when it started, or the window opened, while active or past due (still
 *    billed, so still able to cancel), and until it was canceled when it
 *    was canceled from active status (or from no recorded status) on or
 *    after it started; one canceled for a time still to come is active
 *    until then. The same for the account's other campaigns, for the
 *    estimate to lean on (Evidence);
 *  - monthly price: the average positive MRR of the active subscriptions in the
 *    account's currency.
 *
 * Repeat orders are offered to the bids only when MIN_SAMPLE customers
 * stand behind them, and churn when MIN_SAMPLE subscriptions were at risk;
 * below that they are reported, not used.
 */
final class MeasuredCustomers
{
    public const int MIN_SAMPLE = 20;
    private const int MONTH = 2629800;
    private const int YEAR = 31557600;
    private const int CHURN_WINDOW = 90 * 86400;

    /** Active at the observation time, a cancellation still to come included. */
    private const string ACTIVE = "(s.status = 'active' OR (s.status = 'canceled' AND s.status_before_cancel = 'active'
            AND s.canceled_at > observation.at_time))";

    /** Canceled in the window, from active status (or none recorded), on or after it started. */
    private const string CANCELED = "(s.status = 'canceled' AND (s.status_before_cancel = 'active'
            OR s.status_before_cancel IS NULL) AND s.canceled_at >= s.started_at
            AND s.canceled_at BETWEEN observation.since_time AND observation.at_time)";

    public function __construct(private readonly Connection $conn)
    {
    }

    /**
     * @return array{customers: int, repeat_orders_per_year: ?float, subscriptions_active: int,
     *     subscriptions_past_due: int, subscriptions_canceled_90d: int, subscriber_months_90d: float,
     *     account_canceled_90d: int, account_subscriber_months_90d: float, subscriptions_priced: int,
     *     monthly_price: ?float}
     */
    public function forCampaign(int $userId, int $campaignId, string $currency, int $now): array
    {
        $stmt = $this->conn->prepareRead(
            "SELECT COUNT(*) AS customers,
                    COALESCE(SUM(c.order_count - 1), 0) AS extra_orders,
                    COALESCE(SUM(GREATEST(
                        CAST(? AS SIGNED) - CAST(c.first_seen_time AS SIGNED), " . self::MONTH . '
                    )), 0) AS exposure
               FROM 202_customers c
               INNER JOIN 202_clicks ck ON ck.click_id = c.first_click_id AND ck.user_id = c.user_id
              WHERE c.user_id = ? AND c.merged_into_customer_id IS NULL AND c.order_count >= 1
                AND ck.aff_campaign_id = ? AND ' . LatestVisit::isLatest('ck')
        );
        $this->conn->bind($stmt, 'iii', [$now, $userId, $campaignId]);
        $orders = $this->conn->fetchOne($stmt);

        $active = self::ACTIVE;
        $stmt = $this->conn->prepareRead(
            "SELECT COALESCE(SUM($active), 0) AS active,
                    COALESCE(SUM(s.status = 'past_due'), 0) AS past_due,
                    COALESCE(SUM($active AND s.currency = ?), 0) AS priced,
                    AVG(CASE WHEN $active AND s.currency = ? THEN s.mrr END) AS monthly_price,
                    " . self::riskColumns() . '
               FROM 202_subscriptions s
               INNER JOIN 202_customers c ON c.customer_id = s.customer_id AND c.user_id = s.user_id
               INNER JOIN 202_clicks ck ON ck.click_id = c.first_click_id AND ck.user_id = c.user_id
               CROSS JOIN (SELECT CAST(? AS SIGNED) AS at_time, CAST(? AS SIGNED) AS since_time) observation
              WHERE s.user_id = ? AND s.mrr > 0 AND s.started_at <= observation.at_time
                AND c.merged_into_customer_id IS NULL
                AND ck.aff_campaign_id = ? AND ' . LatestVisit::isLatest('ck')
        );
        $since = $now - self::CHURN_WINDOW;
        $this->conn->bind($stmt, 'ssiiii', [$currency, $currency, $now, $since, $userId, $campaignId]);
        $subs = $this->conn->fetchOne($stmt);

        // The account's, every campaign's and none's, for the estimate's prior.
        $stmt = $this->conn->prepareRead(
            'SELECT ' . self::riskColumns() . '
               FROM 202_subscriptions s
               INNER JOIN 202_customers c ON c.customer_id = s.customer_id AND c.user_id = s.user_id
               CROSS JOIN (SELECT CAST(? AS SIGNED) AS at_time, CAST(? AS SIGNED) AS since_time) observation
              WHERE s.user_id = ? AND s.mrr > 0 AND s.started_at <= observation.at_time
                AND c.merged_into_customer_id IS NULL'
        );
        $this->conn->bind($stmt, 'iii', [$now, $since, $userId]);
        $account = $this->conn->fetchOne($stmt);
        if ($orders === null || $subs === null || $account === null) {
            // An aggregate always answers one row: none is a failure, not "no customers".
            throw new UnexpectedValueException('The campaign\'s customer counts answered no row');
        }

        $customers = self::count($orders, 'customers');
        $extra = self::count($orders, 'extra_orders');
        $exposure = self::count($orders, 'exposure');
        $price = $subs['monthly_price'];
        if ($price !== null && !is_numeric($price)) {
            throw new UnexpectedValueException('The campaign\'s monthly_price is not a number');
        }

        return [
            'customers' => $customers,
            'repeat_orders_per_year' => $customers > 0 && $exposure > 0 ? $extra / ($exposure / self::YEAR) : null,
            'subscriptions_active' => self::count($subs, 'active'),
            'subscriptions_past_due' => self::count($subs, 'past_due'),
            'subscriptions_canceled_90d' => self::count($subs, 'canceled_90d'),
            'subscriber_months_90d' => self::count($subs, 'at_risk_seconds') / self::MONTH,
            'account_canceled_90d' => self::count($account, 'canceled_90d'),
            'account_subscriber_months_90d' => self::count($account, 'at_risk_seconds') / self::MONTH,
            'subscriptions_priced' => self::count($subs, 'priced'),
            'monthly_price' => $price === null ? null : (float) $price,
        ];
    }

    /**
     * The cancellations in the window and the seconds at risk in it, read
     * against the query's `observation` (at_time, since_time).
     */
    private static function riskColumns(): string
    {
        $active = self::ACTIVE;
        $canceled = self::CANCELED;

        return "COALESCE(SUM($canceled), 0) AS canceled_90d,
                    COALESCE(SUM(CASE
                        WHEN $active OR s.status = 'past_due' THEN GREATEST(0, observation.at_time
                            - GREATEST(CAST(s.started_at AS SIGNED), observation.since_time))
                        WHEN $canceled THEN GREATEST(0, CAST(s.canceled_at AS SIGNED)
                            - GREATEST(CAST(s.started_at AS SIGNED), observation.since_time))
                        ELSE 0 END), 0) AS at_risk_seconds";
    }

    /** @param array<string, mixed> $row */
    private static function count(array $row, string $field): int
    {
        $value = $row[$field] ?? null;
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?[0-9]+(\.0+)?$/D', $value) === 1) {
            return (int) $value;
        }
        throw new UnexpectedValueException("The campaign's $field is not a whole number");
    }
}
