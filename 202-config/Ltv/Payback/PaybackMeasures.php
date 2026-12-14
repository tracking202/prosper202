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

    /** An average calendar month, the month churn is a rate per. */
    public const float MONTH_SECONDS = 365.25 / 12 * 86400;

    /** Subscriptions billing longer than this many months are counted as this old. */
    public const int MAX_AGE_MONTHS = 240;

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

    /** Whether an older cancellation lacks the billing state needed for this report. */
    public function hasUnknownScheduledCancellation(int $userId, int $asOf): bool
    {
        $stmt = $this->conn->prepareRead(
            "SELECT 1 FROM 202_subscriptions
             WHERE user_id = ? AND status = 'canceled' AND canceled_at > ?
               AND status_before_cancel IS NULL LIMIT 1"
        );
        $this->conn->bind($stmt, 'ii', [$userId, $asOf]);

        return $this->conn->fetchOne($stmt) !== null;
    }

    private static function statusAt(string $alias): string
    {
        return "CASE WHEN $alias.status = 'past_due'
                    THEN COALESCE($alias.status_before_cancel, 'past_due')
                    WHEN $alias.status = 'canceled' AND $alias.canceled_at > ?
                    THEN COALESCE($alias.status_before_cancel, 'canceled') ELSE $alias.status END";
    }

    /**
     * Customers acquired in the window, by source: everyone identified
     * (`new_customers`, sign-ups and leads included), those of them who have
     * paid (`new_paying`: revenue that a refund has not taken back, or an
     * active or past-due subscription that bills), and those who have not
     * paid but are on a trial (`new_on_trial`), who may still pay. An
     * acquisition cost is spend over paying customers: over sign-ups it reads
     * as cheaper than it is by however many never pay.
     *
     * A customer is acquired when the click their source is read from was
     * made, the time the spend on it is counted at, so the window's spend is
     * divided by the customers that spend brought in: one who clicked before
     * the window and signed up in it was paid for by the window before. A
     * customer with no click, or first seen before it, is acquired when first
     * seen.
     *
     * @return list<array{id: ?int, name: ?string, new_customers: int, new_paying: int, new_on_trial: int}>
     */
    public function newCustomers(int $userId, string $by, ?int $from, ?int $to, ?int $asOf = null): array
    {
        [$sourceJoin, $id, $name] = $this->source($by);
        $where = 'c.user_id = ? AND c.merged_into_customer_id IS NULL';
        $asOf ??= time();
        // The expression appears twice, followed by the trial and account predicates.
        $types = 'iiii';
        $binds = [$asOf, $asOf, $asOf, $userId];
        $acquired = "LEAST(COALESCE(ck.click_time, c.first_seen_time), c.first_seen_time)";
        if ($from !== null) {
            $where .= " AND $acquired >= ?";
            $types .= 'i';
            $binds[] = $from;
        }
        if ($to !== null) {
            $where .= " AND $acquired <= ?";
            $types .= 'i';
            $binds[] = $to;
        }
        $payerStatus = self::statusAt('ps');
        $trialStatus = self::statusAt('ts');
        $paying = "(c.total_revenue > 0 OR EXISTS (
                        SELECT 1 FROM 202_subscriptions ps
                        WHERE ps.customer_id = c.customer_id AND ps.user_id = c.user_id
                          AND ($payerStatus) IN ('active', 'past_due') AND ps.mrr > 0))";
        $stmt = $this->conn->prepareRead(
            "SELECT $id AS id, $name AS name, COUNT(*) AS new_customers,
                    COALESCE(SUM($paying), 0) AS new_paying,
                    COALESCE(SUM(NOT $paying AND EXISTS (
                        SELECT 1 FROM 202_subscriptions ts
                        WHERE ts.customer_id = c.customer_id AND ts.user_id = c.user_id
                          AND ($trialStatus) = 'trialing')), 0) AS new_on_trial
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
            'new_paying' => self::count($row['new_paying'], 'new_paying'),
            'new_on_trial' => self::count($row['new_on_trial'], 'new_on_trial'),
        ], $this->conn->fetchAll($stmt));
    }

    /**
     * Subscription revenue taken back by refunds and chargebacks, by source,
     * over the same complete calendar months revenueMovement() compares, in
     * $currency: `billed` is what was charged, `refunded` what was returned
     * (a positive figure). A refund of a charge made before these months still
     * counts: what matters is the share of billing that does not stay.
     *
     * @return list<array{id: ?int, name: ?string, billed: float, refunded: float}>
     */
    public function refunds(int $userId, string $by, string $currency, string $timezone, int $now): array
    {
        [$sourceJoin, $id, $name] = $this->source($by);
        [$first, $thisMonth] = self::revenueMonths($timezone, $now);
        $stmt = $this->conn->prepareRead(
            "SELECT $id AS id, $name AS name,
                    COALESCE(SUM(CASE WHEN re.amount > 0 THEN re.amount ELSE 0 END), 0) AS billed,
                    COALESCE(SUM(CASE WHEN re.event_type IN ('refund', 'chargeback') AND re.amount < 0
                        THEN -re.amount ELSE 0 END), 0) AS refunded
             FROM 202_revenue_events re
             INNER JOIN 202_subscriptions s ON s.subscription_id = re.subscription_id AND s.user_id = re.user_id
             LEFT JOIN 202_customers c ON c.customer_id = re.customer_id AND c.user_id = re.user_id
             $sourceJoin
             WHERE re.user_id = ? AND re.currency = ? AND re.occurred_at >= ? AND re.occurred_at < ?
             GROUP BY $id, $name"
        );
        $this->conn->bind($stmt, 'isii', [$userId, $currency, $first->getTimestamp(), $thisMonth->getTimestamp()]);

        return array_map(static fn (array $row): array => [
            'id' => self::idOf($row['id']),
            'name' => $row['name'] === null ? null : (string) $row['name'],
            'billed' => self::money($row['billed'], 'billed'),
            'refunded' => self::money($row['refunded'], 'refunded'),
        ], $this->conn->fetchAll($stmt));
    }

    /**
     * The first of the months compared and the start of this month, in
     * $timezone: REVENUE_MONTHS comparisons need one month more.
     *
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable}
     */
    private static function revenueMonths(string $timezone, int $now): array
    {
        $thisMonth = (new \DateTimeImmutable('@' . $now))->setTimezone(new \DateTimeZone($timezone))
            ->modify('first day of this month')->setTime(0, 0);

        return [$thisMonth->modify('-' . (self::REVENUE_MONTHS + 1) . ' months'), $thisMonth];
    }

    /**
     * Subscriptions in $currency by source as they stand: customers with one
     * billing (`paying_customers`: active, past due or scheduled to cancel,
     * with positive MRR), their
     * MRR, how many bill yearly, the subscriptions in another currency (left out, for the
     * report to say so), and churn's two counts over the last
     * CHURN_WINDOW_DAYS: cancellations, and `exposure_months`, the months
     * subscriptions were billing in the window, each one's own (from the later
     * of the window's start and its first payment to the earlier of now and
     * its cancellation), in months of MONTH_SECONDS.
     *
     * Counting every subscription as billing the whole window reads churn as
     * lower than it is by however many started in it, and a cancelled trial is
     * not a paying customer leaving. A subscription bills from its first paid
     * revenue event; an account that records none for any subscription has
     * nothing to tell its trials apart by, so subscriptions with positive MRR
     * are assumed to bill from their start unless they are still on a trial.
     *
     * `mrr_by_age` is the billing MRR by whole months since each subscription
     * began to bill (at most MAX_AGE_MONTHS).
     *
     * @return list<array{id: ?int, name: ?string, mrr_by_age: array<int, float>, paying_customers: int,
     *     mrr: float, active: int,
     *     active_annual: int, canceled_in_window: int, exposure_months: float, other_currency_active: int}>
     */
    public function subscriptions(int $userId, string $by, string $currency, int $now): array
    {
        [$sourceJoin, $id, $name] = $this->source($by);
        $windowStart = $now - self::CHURN_WINDOW_DAYS * 86400;
        $tracks = $this->conn->prepareRead(
            "SELECT 1 FROM 202_revenue_events
             WHERE user_id = ? AND subscription_id IS NOT NULL AND amount > 0 LIMIT 1"
        );
        $this->conn->bind($tracks, 'i', [$userId]);
        $recordsPayments = $this->conn->fetchOne($tracks) !== null;
        // From when each subscription bills: its first payment, or with no
        // payments recorded on the account, its start for a non-trial paid plan.
        $billsFrom = $recordsPayments
            ? 'paid.first_paid'
            : "CASE WHEN s.status <> 'trialing' AND s.mrr > 0
                    AND COALESCE(s.status_before_cancel, 'active') IN ('active', 'past_due')
                    THEN s.started_at END";
        $paidJoin = $recordsPayments
            ? 'LEFT JOIN (SELECT subscription_id, MIN(occurred_at) AS first_paid FROM 202_revenue_events
                          WHERE user_id = ? AND subscription_id IS NOT NULL AND amount > 0
                          GROUP BY subscription_id) paid ON paid.subscription_id = s.subscription_id'
            : '';
        $live = "(s.status IN ('active', 'past_due')
            AND COALESCE(s.status_before_cancel, s.status) IN ('active', 'past_due'))";
        $statusAt = self::statusAt('s');
        $billing = "(($statusAt) IN ('active', 'past_due') AND s.mrr > 0)";
        $exposed = "($live OR (s.status = 'canceled'
            AND COALESCE(s.status_before_cancel, 'active') IN ('active', 'past_due')))";
        $stmt = $this->conn->prepareRead(
            "SELECT $id AS id, $name AS name,
                    COUNT(DISTINCT CASE WHEN $billing AND s.currency = ? THEN s.customer_id END)
                        AS paying_customers,
                    COALESCE(SUM(CASE WHEN $billing AND s.currency = ? THEN s.mrr END), 0) AS mrr,
                    COALESCE(SUM($billing AND s.currency = ?), 0) AS active,
                    COALESCE(SUM($billing AND s.currency = ? AND s.billing_interval = 'year'), 0)
                        AS active_annual,
                    COALESCE(SUM(s.status = 'canceled' AND $exposed AND s.currency = ? AND s.canceled_at > ?
                        AND s.canceled_at <= ? AND $billsFrom IS NOT NULL AND $billsFrom < s.canceled_at), 0)
                        AS canceled_in_window,
                    COALESCE(SUM(CASE WHEN s.currency = ? AND $exposed
                        AND $billsFrom IS NOT NULL
                        THEN GREATEST(0, CAST(LEAST(COALESCE(s.canceled_at, ?), ?) AS SIGNED)
                            - CAST(GREATEST($billsFrom, ?) AS SIGNED)) END), 0) AS exposure_seconds,
                    COALESCE(SUM($billing AND s.currency <> ?), 0) AS other_currency_active
             FROM 202_subscriptions s
             $paidJoin
             LEFT JOIN 202_customers c ON c.customer_id = s.customer_id AND c.user_id = s.user_id
             $sourceJoin
             WHERE s.user_id = ?
             GROUP BY $id, $name"
        );
        // The select's placeholders, then the payments join's, then the WHERE's.
        $values = [
            $now, $currency, $now, $currency, $now, $currency, $now, $currency,
            $currency, $windowStart, $now, $currency, $now, $now, $windowStart,
            $now, $currency,
        ];
        $types = 'isisisis' . 'siisiii' . 'is';
        if ($recordsPayments) {
            $values[] = $userId;
            $types .= 'i';
        }
        $values[] = $userId;
        $this->conn->bind($stmt, $types . 'i', $values);
        $rows = $this->conn->fetchAll($stmt);

        // Billing MRR by how many months each subscription has billed, so the
        // report can tell what a customer paid at the start from what years
        // of expansion made of it (PaybackReport::startingRevenue()).
        $ages = $this->conn->prepareRead(
            "SELECT $id AS id,
                    LEAST(FLOOR(GREATEST(0, CAST(? AS SIGNED) - CAST(COALESCE($billsFrom, s.started_at) AS SIGNED))
                        / " . (int) self::MONTH_SECONDS . "), " . self::MAX_AGE_MONTHS . ") AS age,
                    COALESCE(SUM(s.mrr), 0) AS mrr
             FROM 202_subscriptions s
             $paidJoin
             LEFT JOIN 202_customers c ON c.customer_id = s.customer_id AND c.user_id = s.user_id
             $sourceJoin
             WHERE s.user_id = ? AND $billing AND s.currency = ?
             GROUP BY $id, age"
        );
        $ageValues = [$now];
        $ageTypes = 'i';
        if ($recordsPayments) {
            $ageValues[] = $userId;
            $ageTypes .= 'i';
        }
        array_push($ageValues, $userId, $now, $currency);
        $this->conn->bind($ages, $ageTypes . 'iis', $ageValues);
        $byAge = [];
        foreach ($this->conn->fetchAll($ages) as $row) {
            $key = self::idOf($row['id']) ?? 'none';
            $age = self::count($row['age'], 'age');
            $byAge[$key][$age] = ($byAge[$key][$age] ?? 0.0) + self::money($row['mrr'], 'mrr');
        }
        $byAge = array_map(static function (array $list): array {
            ksort($list);

            return $list;
        }, $byAge);

        return array_map(static fn (array $row): array => [
            'id' => self::idOf($row['id']),
            'name' => $row['name'] === null ? null : (string) $row['name'],
            'mrr_by_age' => $byAge[self::idOf($row['id']) ?? 'none'] ?? [],
            'paying_customers' => self::count($row['paying_customers'], 'paying_customers'),
            'mrr' => self::money($row['mrr'], 'mrr'),
            'active' => self::count($row['active'], 'active'),
            'active_annual' => self::count($row['active_annual'], 'active_annual'),
            'canceled_in_window' => self::count($row['canceled_in_window'], 'canceled_in_window'),
            'exposure_months' => self::count($row['exposure_seconds'], 'exposure_seconds') / self::MONTH_SECONDS,
            'other_currency_active' => self::count($row['other_currency_active'], 'other_currency_active'),
        ], $rows);
    }

    /**
     * Month-on-month movement of monthly-billed subscription revenue in
     * $currency, six comparisons over the last seven complete calendar
     * months in $timezone, by source. Each customer's revenue in a month is compared with theirs
     * in the next: `starting` is the revenue of customers who paid in the
     * first month of a pair, `lost` what those who paid nothing in the next
     * month had paid, `contraction` what those who paid less gave up and
     * `expansion` what those who paid more added. A pair moves contraction or
     * expansion only when the customer also paid in the month before it, so
     * a customer's first paid month counts in `starting` and in `lost` (a
     * customer who paid once and left has churned) but never in either: what
     * a first month charges is an introductory price, a prorated part or a
     * setup fee, so its step to the regular price is neither. That is also
     * why only the month before the first pair is read, not all history.
     * Only subscriptions billed every month count,
     * since a yearly renewal reads as eleven months of churn and a weekly one
     * moves with the number of weeks in a month.
     *
     * A renewal paid late, a retry after a failed charge, can land in the
     * month after the one it is for: one month with nothing and the next with
     * two. So a customer is lost only when they paid nothing in the next month
     * and nothing in the month after it either (this month so far, for the
     * last pair), and the month after the gap, which follows a month with
     * nothing, moves neither contraction nor expansion. A customer who
     * stopped for a month and came back is not counted as lost, and the
     * month with nothing counts in `starting` at the month before's revenue:
     * they were a customer who could have left in it, and leaving it out
     * would make every late renewal raise revenue churn.
     *
     * A month's revenue is each subscription's largest payment in it, summed
     * over the customer's subscriptions: monthly recurring revenue, not cash.
     * Two renewals of one subscription in a month (two late in a row, or a
     * customer's last month holding a late one) are one month's price, so
     * neither reads as contraction or as twice the revenue lost, and a
     * prorated upgrade charge beside the new price reads as the new price.
     * Refunds are left out: the report takes them off revenue per account
     * (refunds()), and counting them here too would charge them twice.
     *
     * @return array{rows: list<array{id: ?int, name: ?string, starting: float, lost: float,
     *     contraction: float, expansion: float}>, from: int, to: int}
     */
    public function revenueMovement(int $userId, string $by, string $currency, string $timezone, int $now): array
    {
        [$sourceJoin, $id, $name] = $this->source($by);
        [$first, $thisMonth] = self::revenueMonths($timezone, $now);
        $lastMonth = $thisMonth->modify('-1 month');
        $local = LocalTime::datetimeSql('re.occurred_at', $timezone, $now);
        $stmt = $this->conn->prepareRead(
            "WITH by_subscription AS (
                 SELECT re.customer_id, re.subscription_id, EXTRACT(YEAR_MONTH FROM $local) AS ym,
                        MAX(re.amount) AS rev
                 FROM 202_revenue_events re
                 INNER JOIN 202_subscriptions s ON s.subscription_id = re.subscription_id AND s.user_id = re.user_id
                 WHERE re.user_id = ? AND re.occurred_at >= ? AND re.occurred_at <= ? AND re.currency = ?
                   AND re.amount > 0 AND re.event_type IN ('purchase', 'renewal', 'one_time')
                   AND s.billing_interval = 'month' AND s.billing_interval_count = 1
                 GROUP BY re.customer_id, re.subscription_id, ym
             ),
             everything AS (
                 SELECT customer_id, ym, SUM(rev) AS rev
                 FROM by_subscription
                 GROUP BY customer_id, ym
             ),
             paid AS (
                 SELECT customer_id, ym, rev,
                        LAG(ym) OVER (PARTITION BY customer_id ORDER BY ym) AS before_ym,
                        LEAD(ym) OVER (PARTITION BY customer_id ORDER BY ym) AS next_ym,
                        LEAD(rev) OVER (PARTITION BY customer_id ORDER BY ym) AS next_rev,
                        LEAD(ym, 2) OVER (PARTITION BY customer_id ORDER BY ym) AS after_ym
                 FROM everything
                 WHERE rev > 0
             ),
             pairs AS (
                 SELECT customer_id, rev, COALESCE(before_ym = PERIOD_ADD(ym, -1), 0) AS settled,
                        CASE WHEN next_ym = PERIOD_ADD(ym, 1) THEN next_rev END AS next_rev,
                        COALESCE(next_ym = PERIOD_ADD(ym, 2), 0) OR COALESCE(after_ym = PERIOD_ADD(ym, 2), 0)
                            AS paid_after,
                        CASE WHEN next_ym = PERIOD_ADD(ym, 2) AND PERIOD_ADD(ym, 1) < ? THEN rev ELSE 0 END
                            AS carried
                 FROM paid
                 WHERE ym >= ? AND ym < ?
             )
             SELECT $id AS id, $name AS name,
                    COALESCE(SUM(p.rev + p.carried), 0) AS opening_revenue,
                    COALESCE(SUM(CASE WHEN p.next_rev IS NULL AND NOT p.paid_after THEN p.rev ELSE 0 END), 0) AS lost,
                    COALESCE(SUM(CASE WHEN p.settled AND p.next_rev < p.rev THEN p.rev - p.next_rev ELSE 0 END), 0)
                        AS contraction,
                    COALESCE(SUM(CASE WHEN p.settled AND p.next_rev > p.rev THEN p.next_rev - p.rev ELSE 0 END), 0)
                        AS expansion
             FROM pairs p
             LEFT JOIN 202_customers c ON c.customer_id = p.customer_id AND c.user_id = ?
             $sourceJoin
             GROUP BY $id, $name"
        );
        $this->conn->bind($stmt, 'iiisiiii', [
            $userId,
            $first->modify('-1 month')->getTimestamp(),
            $now,
            $currency,
            (int) $lastMonth->format('Ym'),
            (int) $first->format('Ym'),
            (int) $lastMonth->format('Ym'),
            $userId,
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
