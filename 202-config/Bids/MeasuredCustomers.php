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
 *  - monthly churn: paid subscriptions canceled from active status in the 90 days through
 *    the observation time and on or after service started, divided by those at risk
 *    (paid and active then or canceled from that population in the window).
 *    The result is expressed as a month's share. Historical paid
 *    cancellations without a recorded prior status count once the cancellation takes effect;
 *  - monthly price: the average positive MRR of the active subscriptions in the
 *    account's currency.
 *
 * A figure is offered to the bids only when MIN_SAMPLE customers (or
 * subscriptions) stand behind it; below that it is reported, not used.
 */
final class MeasuredCustomers
{
    public const int MIN_SAMPLE = 20;
    private const int MONTH = 2629800;
    private const int YEAR = 31557600;
    private const int CHURN_WINDOW = 90 * 86400;

    public function __construct(private readonly Connection $conn)
    {
    }

    /**
     * @return array{customers: int, repeat_orders_per_year: ?float, subscriptions_active: int,
     *     subscriptions_canceled_90d: int, monthly_churn_pct: ?float, subscriptions_priced: int, monthly_price: ?float}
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

        $active = "(s.status = 'active' OR (s.status = 'canceled' AND s.status_before_cancel = 'active'
            AND s.canceled_at > observation.at_time))";
        $canceled = "(s.status = 'canceled' AND (s.status_before_cancel = 'active' OR s.status_before_cancel IS NULL)
            AND s.canceled_at >= s.started_at AND s.canceled_at BETWEEN ? AND observation.at_time)";
        $stmt = $this->conn->prepareRead(
            "SELECT COALESCE(SUM($active), 0) AS active,
                    COALESCE(SUM($canceled), 0) AS canceled_90d,
                    COALESCE(SUM($active AND s.currency = ?), 0) AS priced,
                    AVG(CASE WHEN $active AND s.currency = ? THEN s.mrr END) AS monthly_price
               FROM 202_subscriptions s
               INNER JOIN 202_customers c ON c.customer_id = s.customer_id AND c.user_id = s.user_id
               INNER JOIN 202_clicks ck ON ck.click_id = c.first_click_id AND ck.user_id = c.user_id
               CROSS JOIN (SELECT ? AS at_time) observation
              WHERE s.user_id = ? AND s.mrr > 0 AND s.started_at <= observation.at_time
                AND c.merged_into_customer_id IS NULL
                AND ck.aff_campaign_id = ? AND " . LatestVisit::isLatest('ck')
        );
        $this->conn->bind(
            $stmt,
            'issiii',
            [$now - self::CHURN_WINDOW, $currency, $currency, $now, $userId, $campaignId]
        );
        $subs = $this->conn->fetchOne($stmt);
        if ($orders === null || $subs === null) {
            // An aggregate always answers one row: none is a failure, not "no customers".
            throw new UnexpectedValueException('The campaign\'s customer counts answered no row');
        }

        $customers = self::count($orders, 'customers');
        $extra = self::count($orders, 'extra_orders');
        $exposure = self::count($orders, 'exposure');
        $active = self::count($subs, 'active');
        $canceled = self::count($subs, 'canceled_90d');
        $priced = self::count($subs, 'priced');
        $price = $subs['monthly_price'];
        if ($price !== null && !is_numeric($price)) {
            throw new UnexpectedValueException('The campaign\'s monthly_price is not a number');
        }
        $atRisk = $active + $canceled;

        return [
            'customers' => $customers,
            'repeat_orders_per_year' => $customers > 0 && $exposure > 0 ? $extra / ($exposure / self::YEAR) : null,
            'subscriptions_active' => $active,
            'subscriptions_canceled_90d' => $canceled,
            'monthly_churn_pct' => $atRisk > 0 ? ($canceled / 3) / $atRisk * 100 : null,
            'subscriptions_priced' => $priced,
            'monthly_price' => $price === null ? null : (float) $price,
        ];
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
