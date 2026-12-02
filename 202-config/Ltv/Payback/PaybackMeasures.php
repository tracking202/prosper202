<?php

declare(strict_types=1);

namespace Prosper202\Ltv\Payback;

use Prosper202\Click\LatestVisit;
use Prosper202\Database\Connection;
use Prosper202\Report\LocalTime;

/**
 * What the payback model needs from an account's own Customer LTV data, per
 * traffic source and for the whole account: new customers, revenue per
 * paying account, customer churn, revenue churn and expansion, and how many
 * subscriptions are billed yearly.
 *
 * A customer's source is the one their first click came through, read at
 * that click's latest visit, as GET /ltv/breakdown reads it. Each dimension
 * row is joined from the click's own account (CLAUDE.md #27): a click naming
 * another account's traffic source counts as naming none. Every query keeps
 * the customers with no source as the row whose id is null, so the
 * account's totals are the sum of the rows.
 *
 * Every figure is a rate or a count over the source's customers as they
 * stand, whenever they were acquired: churn needs a history that the
 * customers acquired in a report's window do not have yet.
 */
final class PaybackMeasures
{
    /** The dimensions a source can be, the reports' breakdown names. */
    public const array SOURCES = ['ppc_network', 'ppc_account', 'campaign'];

    /** Cancellations are counted over this window, as GET /ltv/mrr counts them. */
    public const int CHURN_WINDOW_DAYS = 90;

    /** Month-on-month comparisons, over the complete calendar months before this one. */
    public const int REVENUE_MONTHS = 6;

    private const array JOINS = [
        'ppc_network' => [
            'join' => 'LEFT JOIN 202_ppc_accounts pa
                           ON pa.ppc_account_id = ck.ppc_account_id AND pa.user_id = ck.user_id
                       LEFT JOIN 202_ppc_networks ref
                           ON ref.ppc_network_id = pa.ppc_network_id AND ref.user_id = pa.user_id',
            'id' => 'ref.ppc_network_id',
            'name' => 'ref.ppc_network_name',
        ],
        'ppc_account' => [
            'join' => 'LEFT JOIN 202_ppc_accounts ref
                           ON ref.ppc_account_id = ck.ppc_account_id AND ref.user_id = ck.user_id',
            'id' => 'ref.ppc_account_id',
            'name' => 'ref.ppc_account_name',
        ],
        'campaign' => [
            'join' => 'LEFT JOIN 202_aff_campaigns ref
                           ON ref.aff_campaign_id = ck.aff_campaign_id AND ref.user_id = ck.user_id',
            'id' => 'ref.aff_campaign_id',
            'name' => 'ref.aff_campaign_name',
        ],
    ];

    public function __construct(private readonly Connection $conn)
    {
    }

    /**
     * Customers first seen in the window, by source.
     *
     * @return list<array{id: ?int, name: ?string, new_customers: int}>
     */
    public function newCustomers(int $userId, string $by, ?int $from, ?int $to): array
    {
        [$sourceJoin, $id, $name] = $this->source($by);
        $where = 'c.user_id = ? AND c.merged_into_customer_id IS NULL';
        $types = 'i';
        $binds = [$userId];
        if ($from !== null) {
            $where .= ' AND c.first_seen_time >= ?';
            $types .= 'i';
            $binds[] = $from;
        }
        if ($to !== null) {
            $where .= ' AND c.first_seen_time <= ?';
            $types .= 'i';
            $binds[] = $to;
        }
        $stmt = $this->conn->prepareRead(
            "SELECT $id AS id, $name AS name, COUNT(*) AS new_customers
             FROM 202_customers c
             $sourceJoin
             WHERE $where
             GROUP BY $id, $name"
        );
        $this->conn->bind($stmt, $types, $binds);

        return array_map(static fn (array $row): array => [
            'id' => self::idOf($row['id']),
            'name' => $row['name'] === null ? null : (string) $row['name'],
            'new_customers' => self::count($row['new_customers'], 'new_customers'),
        ], $this->conn->fetchAll($stmt));
    }

    /**
     * Subscriptions by their customer's source: paying customers and their
     * MRR in $currency, active subscriptions, those billed yearly, and
     * cancellations in the last 90 days, which GET /ltv/mrr turns into its
     * churn, every one of them in $currency, so each rate is over the same
     * subscriptions; those active in another currency are counted apart
     * (`other_currency_active`), for the report to say they were left out.
     *
     * @return list<array{id: ?int, name: ?string, paying_customers: int, mrr: float, active: int,
     *     active_annual: int, canceled_in_window: int, other_currency_active: int}>
     */
    public function subscriptions(int $userId, string $by, string $currency, int $now): array
    {
        [$sourceJoin, $id, $name] = $this->source($by);
        $stmt = $this->conn->prepareRead(
            "SELECT $id AS id, $name AS name,
                    COUNT(DISTINCT CASE WHEN s.status = 'active' AND s.currency = ? THEN s.customer_id END)
                        AS paying_customers,
                    COALESCE(SUM(CASE WHEN s.status = 'active' AND s.currency = ? THEN s.mrr END), 0) AS mrr,
                    COALESCE(SUM(s.status = 'active' AND s.currency = ?), 0) AS active,
                    COALESCE(SUM(s.status = 'active' AND s.currency = ? AND s.billing_interval = 'year'), 0)
                        AS active_annual,
                    COALESCE(SUM(s.status = 'canceled' AND s.currency = ? AND s.canceled_at >= ?), 0)
                        AS canceled_in_window,
                    COALESCE(SUM(s.status = 'active' AND s.currency <> ?), 0) AS other_currency_active
             FROM 202_subscriptions s
             LEFT JOIN 202_customers c ON c.customer_id = s.customer_id AND c.user_id = s.user_id
             $sourceJoin
             WHERE s.user_id = ?
             GROUP BY $id, $name"
        );
        $windowStart = $now - self::CHURN_WINDOW_DAYS * 86400;
        $this->conn->bind($stmt, 'sssssisi', [
            $currency, $currency, $currency, $currency, $currency, $windowStart, $currency, $userId,
        ]);

        return array_map(static fn (array $row): array => [
            'id' => self::idOf($row['id']),
            'name' => $row['name'] === null ? null : (string) $row['name'],
            'paying_customers' => self::count($row['paying_customers'], 'paying_customers'),
            'mrr' => self::money($row['mrr'], 'mrr'),
            'active' => self::count($row['active'], 'active'),
            'active_annual' => self::count($row['active_annual'], 'active_annual'),
            'canceled_in_window' => self::count($row['canceled_in_window'], 'canceled_in_window'),
            'other_currency_active' => self::count($row['other_currency_active'], 'other_currency_active'),
        ], $this->conn->fetchAll($stmt));
    }

    /**
     * Month-on-month movement of monthly-billed subscription revenue in
     * $currency, six comparisons over the last seven complete calendar
     * months in $timezone, by source. Each customer's revenue in a month is compared with theirs
     * in the next: `starting` is the revenue of customers who paid in the
     * first month of a pair, `lost` what those who paid nothing in the next
     * month had paid, `contraction` what those who paid less gave up and
     * `expansion` what those who paid more added. A customer's first paid
     * month (the first in all their history, not only in these months) counts
     * in `starting` and in `lost` (a customer who paid once and left has
     * churned) but never in `contraction` or `expansion`: what a first month
     * charges is an introductory price, a prorated part or a setup fee, so
     * its step to the regular price is neither. Only subscriptions billed every month count,
     * since a yearly renewal reads as eleven months of churn and a weekly one
     * moves with the number of weeks in a month.
     *
     * @return array{rows: list<array{id: ?int, name: ?string, starting: float, lost: float,
     *     contraction: float, expansion: float}>, from: int, to: int}
     */
    public function revenueMovement(int $userId, string $by, string $currency, string $timezone, int $now): array
    {
        [$sourceJoin, $id, $name] = $this->source($by);
        $zone = new \DateTimeZone($timezone);
        $thisMonth = (new \DateTimeImmutable('@' . $now))->setTimezone($zone)
            ->modify('first day of this month')->setTime(0, 0);
        $first = $thisMonth->modify('-' . (self::REVENUE_MONTHS + 1) . ' months');
        $lastMonth = $thisMonth->modify('-1 month');
        $local = LocalTime::datetimeSql('re.occurred_at', $timezone, $now);
        $stmt = $this->conn->prepareRead(
            "WITH everything AS (
                 SELECT re.customer_id, EXTRACT(YEAR_MONTH FROM $local) AS ym, SUM(re.amount) AS rev
                 FROM 202_revenue_events re
                 INNER JOIN 202_subscriptions s ON s.subscription_id = re.subscription_id AND s.user_id = re.user_id
                 WHERE re.user_id = ? AND re.occurred_at < ? AND re.currency = ?
                   AND s.billing_interval = 'month' AND s.billing_interval_count = 1
                 GROUP BY re.customer_id, ym
             ),
             first_paid AS (
                 SELECT customer_id, MIN(ym) AS ym FROM everything WHERE rev > 0 GROUP BY customer_id
             ),
             cm AS (SELECT customer_id, ym, rev FROM everything WHERE ym >= ?)
             SELECT $id AS id, $name AS name,
                    COALESCE(SUM(p.rev), 0) AS opening_revenue,
                    COALESCE(SUM(CASE WHEN n.rev IS NULL OR n.rev <= 0 THEN p.rev ELSE 0 END), 0) AS lost,
                    COALESCE(SUM(CASE WHEN p.ym > fp.ym AND n.rev > 0 AND n.rev < p.rev
                        THEN p.rev - n.rev ELSE 0 END), 0) AS contraction,
                    COALESCE(SUM(CASE WHEN p.ym > fp.ym AND n.rev > p.rev THEN n.rev - p.rev ELSE 0 END), 0)
                        AS expansion
             FROM cm p
             INNER JOIN first_paid fp ON fp.customer_id = p.customer_id
             LEFT JOIN cm n ON n.customer_id = p.customer_id AND n.ym = PERIOD_ADD(p.ym, 1)
             LEFT JOIN 202_customers c ON c.customer_id = p.customer_id AND c.user_id = ?
             $sourceJoin
             WHERE p.rev > 0 AND p.ym < ?
             GROUP BY $id, $name"
        );
        $this->conn->bind($stmt, 'iisiii', [
            $userId,
            $thisMonth->getTimestamp(),
            $currency,
            (int) $first->format('Ym'),
            $userId,
            (int) $lastMonth->format('Ym'),
        ]);

        return [
            'rows' => array_map(static fn (array $row): array => [
                'id' => self::idOf($row['id']),
                'name' => $row['name'] === null ? null : (string) $row['name'],
                'starting' => self::money($row['opening_revenue'], 'opening_revenue'),
                'lost' => self::money($row['lost'], 'lost'),
                'contraction' => self::money($row['contraction'], 'contraction'),
                'expansion' => self::money($row['expansion'], 'expansion'),
            ], $this->conn->fetchAll($stmt)),
            'from' => $first->getTimestamp(),
            'to' => $thisMonth->getTimestamp() - 1,
        ];
    }

    /**
     * The joins from a customer (`c`) to its source, and the source's id
     * and name; both null for a customer
     * with no first click, or whose first click's source is not the
     * account's.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private function source(string $by): array
    {
        if (!isset(self::JOINS[$by])) {
            throw new \InvalidArgumentException("No source dimension named $by");
        }
        $dim = self::JOINS[$by];
        $join = 'LEFT JOIN 202_clicks ck ON ck.click_id = c.first_click_id AND ck.user_id = c.user_id AND '
            . LatestVisit::isLatest('ck') . "\n" . $dim['join'];

        return [$join, $dim['id'], $dim['name']];
    }

    private static function idOf(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }
        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            return (int) $value;
        }
        throw new \UnexpectedValueException('A source id that is not a whole number');
    }

    private static function count(mixed $value, string $what): int
    {
        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            return (int) $value;
        }
        throw new \UnexpectedValueException("$what is not a count");
    }

    private static function money(mixed $value, string $what): float
    {
        if (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))) {
            return (float) $value;
        }
        throw new \UnexpectedValueException("$what is not a number");
    }
}
