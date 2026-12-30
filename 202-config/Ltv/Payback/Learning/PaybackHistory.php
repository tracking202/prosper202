<?php

declare(strict_types=1);

namespace Prosper202\Ltv\Payback\Learning;

use Prosper202\Click\LatestVisit;
use Prosper202\Database\Connection;

/**
 * Reads an account's History from its Customer LTV data, in the account's
 * currency: every subscription billed monthly or yearly, every customer who
 * bought without one, and the revenue of each subscription by month of
 * tenure.
 *
 * A customer's sources are their first click's at its latest visit, each
 * dimension joined on the click's own account (CLAUDE.md #27), as
 * PaybackMeasures reads them; 0 is none. The joins are one literal
 * (SOURCE_JOIN) so AccountScopedJoinTest reads every tie.
 *
 * A subscription begins to bill at its first payment, the way
 * PaybackMeasures::subscriptions() counts it. A first payment more than
 * IMPORTED_AFTER_DAYS after its start is a subscription imported with only
 * its recent payments: it began to bill at its start and is observed from
 * that payment (left truncation, so its earlier renewals are not taken as
 * certain). A first payment within that and more than TRIAL_DAYS after its
 * start followed a trial. An account that records no payment for any
 * subscription treats plans with a positive recurring price as billing from
 * their start, with trials kept separate from paid exposure.
 *
 * The first week's signals are the customer's: their other payment days
 * within seven days of the first payment, and whether a refund or
 * chargeback landed then.
 *
 * Two statements: the subscriptions, then every revenue event in the
 * account's currency in customer order, streamed (Connection::eachRow) so
 * only one customer's events are held at once.
 *
 * A book of more than MAX_CUSTOMERS subscriptions and buyers is read as a
 * sample of whole customers, the same ones on every read (by a hash of the
 * customer id), so what a fit holds stays inside PHP's default 128 MB and
 * its time budget; History::$sampled says what share was read. The input
 * checks' payments and refunds by month are every customer's.
 */
final class PaybackHistory
{
    public const int IMPORTED_AFTER_DAYS = 45;
    public const int TRIAL_DAYS = 2;

    /** Subscriptions and buyers read at most; more, and a sample of whole customers is read. */
    public const int MAX_CUSTOMERS = 25000;

    /** The buckets a customer is hashed into for the sample: those below the share read are in it. */
    private const int BUCKETS = 10000;

    private const string BUCKET = 'MOD(CRC32(x.customer_id), ' . self::BUCKETS . ')';

    private const string SOURCES = 'COALESCE(pn.ppc_network_id, 0) AS pn, COALESCE(pa.ppc_account_id, 0) AS pa,
        COALESCE(ac.aff_campaign_id, 0) AS ac';

    /** A row's (x's) customer and their first click's sources, each tied to the row's account. */
    private const string SOURCE_JOIN = 'LEFT JOIN 202_customers c ON c.customer_id = x.customer_id AND c.user_id = x.user_id
        LEFT JOIN 202_clicks ck ON ck.click_id = c.first_click_id AND ck.user_id = c.user_id
        LEFT JOIN 202_ppc_accounts pa ON pa.ppc_account_id = ck.ppc_account_id AND pa.user_id = ck.user_id
        LEFT JOIN 202_ppc_networks pn ON pn.ppc_network_id = pa.ppc_network_id AND pn.user_id = pa.user_id
        LEFT JOIN 202_aff_campaigns ac ON ac.aff_campaign_id = ck.aff_campaign_id AND ac.user_id = ck.user_id';

    public function __construct(private readonly Connection $conn, private readonly int $maxCustomers = self::MAX_CUSTOMERS)
    {
    }

    /**
     * The first click's latest visit, or no click: every click has a latest
     * visit, so this keeps one row per row of x, as the condition in the
     * join's ON would.
     */
    private static function latestClick(): string
    {
        return '(ck.click_id IS NULL OR ' . LatestVisit::isLatest('ck') . ')';
    }

    public function read(int $userId, string $currency, string $timezone, int $now): History
    {
        $zone = new \DateTimeZone($timezone);
        $h = new History($now, $currency);
        $records = $this->conn->prepareRead(
            'SELECT 1 FROM 202_revenue_events WHERE user_id = ? AND subscription_id IS NOT NULL AND amount > 0 LIMIT 1'
        );
        $this->conn->bind($records, 'i', [$userId]);
        $recordsPayments = $this->conn->fetchOne($records) !== null;
        $inSample = $this->sampleBuckets($userId, $currency, $now);
        $h->sampled = $inSample / self::BUCKETS;

        // Subscriptions by customer.
        $subs = [];
        $stmt = $this->conn->prepareRead(
            'SELECT x.subscription_id, x.customer_id, x.billing_interval, x.billing_interval_count, x.status, x.status_before_cancel,
                    x.started_at, x.canceled_at, x.current_period_end, x.mrr, x.amount, x.currency, ' . self::SOURCES . '
             FROM 202_subscriptions x ' . self::SOURCE_JOIN . '
             WHERE x.user_id = ? AND x.started_at <= ? AND ' . self::BUCKET . ' < ? AND ' . self::latestClick()
        );
        $this->conn->bind($stmt, 'iii', [$userId, $now, $inSample]);
        $this->conn->eachRow($stmt, function (array $row) use (&$subs, $h, $currency): void {
            if ((string) $row['currency'] !== $currency) {
                $h->otherCurrency++;
                return;
            }
            $count = self::int($row['billing_interval_count'], 'billing_interval_count');
            $interval = (string) $row['billing_interval'];
            if ($count !== 1 || ($interval !== 'month' && $interval !== 'year')) {
                $h->otherIntervals++;
                return;
            }
            $subs[self::int($row['customer_id'], 'customer_id')][] = [
                'id' => self::int($row['subscription_id'], 'subscription_id'),
                'annual' => $interval === 'year',
                'status' => (string) $row['status'],
                'before_cancel' => $row['status_before_cancel'],
                'started' => self::int($row['started_at'], 'started_at'),
                'canceled' => $row['canceled_at'] === null ? null : self::int($row['canceled_at'], 'canceled_at'),
                'period_end' => self::int($row['current_period_end'], 'current_period_end'),
                'mrr' => self::money($row['mrr'], 'mrr'),
                'amount' => self::money($row['amount'], 'amount'),
                'sources' => self::sources($row),
            ];
        });

        $stmt = $this->conn->prepareRead(
            'SELECT x.customer_id, x.subscription_id, x.event_type, x.amount, x.occurred_at, ' . self::BUCKET . ' AS bucket, '
                . self::SOURCES . '
             FROM 202_revenue_events x ' . self::SOURCE_JOIN . '
             WHERE x.user_id = ? AND x.currency = ? AND x.occurred_at <= ? AND ' . self::latestClick() . '
             ORDER BY x.customer_id, x.occurred_at, x.event_id'
        );
        $this->conn->bind($stmt, 'isi', [$userId, $currency, $now]);
        $current = null;
        $events = [];
        $sourcesOf = [];
        $flush = function () use (&$current, &$events, &$sourcesOf, &$subs, $h, $zone, $recordsPayments, $now): void {
            if ($current === null) {
                return;
            }
            $this->customer($h, $current, $subs[$current] ?? [], $events, $sourcesOf, $zone, $recordsPayments, $now);
            unset($subs[$current]);
            $events = [];
        };
        $this->conn->eachRow($stmt, function (array $row) use (&$current, &$events, &$sourcesOf, $flush, $h, $inSample): void {
            $customer = self::int($row['customer_id'], 'customer_id');
            $sampled = self::int($row['bucket'], 'bucket') < $inSample;
            if ($customer !== $current) {
                $flush();
                $current = $sampled ? $customer : null;
                $sourcesOf = self::sources($row);
            }
            $event = [
                'sub' => $row['subscription_id'] === null ? null : self::int($row['subscription_id'], 'subscription_id'),
                'type' => (string) $row['event_type'],
                'amount' => self::money($row['amount'], 'amount'),
                'at' => self::int($row['occurred_at'], 'occurred_at'),
            ];
            if ($sampled) {
                $events[] = $event;
            }
            // What the input checks (InputChecks) read: payments and refunds by month, every customer's.
            $block = History::block($event['at']);
            if ($event['amount'] > 0) {
                $h->paymentsByBlock[$block] = ($h->paymentsByBlock[$block] ?? 0) + 1;
            } elseif ($event['amount'] < 0 && in_array($event['type'], ['refund', 'chargeback'], true)) {
                $h->refundsByBlock[$block] = ($h->refundsByBlock[$block] ?? 0) + 1;
            }
        });
        $flush();
        // Customers with subscriptions and no event in the currency.
        foreach ($subs as $customer => $list) {
            $this->customer($h, $customer, $list, [], $list[0]['sources'], $zone, $recordsPayments, $now);
        }

        return $h;
    }

    /**
     * The buckets below which a customer is read: every one, unless the
     * account's subscriptions and buyers are more than $maxCustomers.
     */
    private function sampleBuckets(int $userId, string $currency, int $now): int
    {
        $stmt = $this->conn->prepareRead(
            'SELECT (SELECT COUNT(*) FROM 202_subscriptions WHERE user_id = ? AND started_at <= ?)
                  + (SELECT COUNT(DISTINCT customer_id) FROM 202_revenue_events
                      WHERE user_id = ? AND currency = ? AND subscription_id IS NULL AND amount > 0 AND occurred_at <= ?) AS n'
        );
        $this->conn->bind($stmt, 'iiisi', [$userId, $now, $userId, $currency, $now]);
        $row = $this->conn->fetchOne($stmt);
        if ($row === null) {
            throw new \UnexpectedValueException('Counting the account\'s subscriptions and buyers answered no row');
        }
        $n = self::int($row['n'], 'the count of subscriptions and buyers');

        return $n <= $this->maxCustomers ? self::BUCKETS : max(1, intdiv($this->maxCustomers * self::BUCKETS, $n));
    }

    /**
     * One customer's subscriptions and purchases into the history.
     *
     * @param list<array<string, mixed>> $subs
     * @param list<array{sub: ?int, type: string, amount: float, at: int}> $events
     * @param array{ppc_network: int, ppc_account: int, campaign: int} $sources
     */
    private function customer(
        History $h,
        int $customer,
        array $subs,
        array $events,
        array $sources,
        \DateTimeZone $zone,
        bool $recordsPayments,
        int $now
    ): void {
        $bySub = [];
        foreach ($events as $e) {
            if ($e['sub'] !== null) {
                $bySub[$e['sub']][] = $e;
            }
        }
        foreach ($subs as $s) {
            $mine = $bySub[$s['id']] ?? [];
            $firstPaid = null;
            $firstAmount = 0.0;
            foreach ($mine as $e) {
                if ($e['amount'] > 0) {
                    if ($firstPaid === null) {
                        $firstPaid = $e['at'];
                    }
                    if (intdiv($e['at'] - $firstPaid, 86400) === 0) {
                        $firstAmount += $e['amount'];
                    }
                }
            }
            $started = $s['started'];
            $wasCanceled = $s['status'] === 'canceled';
            $status = match ($s['status']) {
                'canceled' => $s['before_cancel'] ?? 'active',
                'past_due' => $s['before_cancel'] ?? 'past_due',
                default => $s['status'],
            };
            $cancellation = $wasCanceled ? ($s['canceled'] ?? $s['period_end']) : null;
            $end = $cancellation !== null && $cancellation <= $now ? $cancellation : 0;

            if ($status === 'trialing' || ($recordsPayments && $firstPaid === null)) {
                // A known trial stays pending until its cancellation is effective.
                // With a payment feed, older priced cancellations with no recorded
                // payment still describe an unpaid trial.
                $legacyUnpaid = $wasCanceled && $s['before_cancel'] === null && $s['mrr'] > 0 && $firstPaid === null;
                if ($status === 'trialing' || $legacyUnpaid) {
                    if ($end === 0) {
                        $h->addPendingTrial($started, $s['annual'], $s['sources']);
                    } elseif ($end > $started) {
                        $h->addUnpaidTrial($started, $end, $s['annual'], $s['sources']);
                    }
                }
                continue;
            }
            if (!in_array($status, ['active', 'past_due'], true)) {
                continue;
            }
            if ($recordsPayments) {
                if ($firstPaid - $started > self::IMPORTED_AFTER_DAYS * 86400) {
                    $start = $started;
                    $from = $firstPaid;
                    $trial = false;
                } else {
                    $start = max($started, $firstPaid);
                    $from = $start;
                    $trial = $firstPaid - $started > self::TRIAL_DAYS * 86400;
                }
            } else {
                if ($s['mrr'] <= 0) {
                    continue;
                }
                $start = $started;
                $from = $started;
                $trial = false;
                $firstAmount = $s['annual'] ? ($s['amount'] > 0 ? $s['amount'] : 12 * $s['mrr']) : $s['mrr'];
            }
            if ($end !== 0 && $end <= $from) {
                continue;
            }
            $orders = [];
            $refundAt = -1;
            foreach ($events as $e) {
                if ($e['at'] < $start || $e['at'] >= $start + History::WEEK_SECONDS) {
                    continue;
                }
                if ($e['amount'] > 0 && intdiv($e['at'] - $start, 86400) > 0) {
                    $orders[intdiv($e['at'] - $start, 86400)] = true;
                }
                if (in_array($e['type'], ['refund', 'chargeback'], true) && $e['amount'] < 0
                    && ($refundAt < 0 || $e['at'] - $start < $refundAt)) {
                    $refundAt = $e['at'] - $start;
                }
            }
            ksort($orders);
            // The season is the month the customer signed up in, a trial's start, not its first bill.
            $season = (int) (new \DateTimeImmutable('@' . $started))->setTimezone($zone)->format('n');
            $h->addSubscription($start, $from, $end, $s['annual'], $firstAmount, $trial, count($orders), $refundAt >= 0,
                $customer, $season, $s['sources'], $refundAt, array_keys($orders), $started);
            $c = History::block($start);
            foreach ($mine as $e) {
                $tenure = max(0, (int) round(($e['at'] - $start) / History::MONTH_SECONDS));
                $h->addRevenue($s['annual'], $c, $tenure, $e['amount']);
            }
        }
        if ($subs !== []) {
            return;
        }
        // A buyer: purchases with no subscription of this account's in the currency.
        $days = [];
        $first = null;
        $refunded = 0.0;
        foreach ($events as $e) {
            if ($e['sub'] !== null) {
                continue;
            }
            if ($e['amount'] > 0) {
                $first ??= $e['at'];
                $day = intdiv($e['at'] - $first, 86400);
                $days[$day] = ($days[$day] ?? 0.0) + $e['amount'];
            } elseif ($e['amount'] < 0 && in_array($e['type'], ['refund', 'chargeback'], true)) {
                $refunded -= $e['amount'];
            }
        }
        if ($first === null) {
            return;
        }
        ksort($days);
        $values = array_values($days);
        $later = array_slice(array_keys($days), 1);
        $h->addBuyer($first, $later, $values, $refunded, $customer, $sources);
    }

    /** @return array{ppc_network: int, ppc_account: int, campaign: int} */
    private static function sources(array $row): array
    {
        return [
            'ppc_network' => self::int($row['pn'], 'ppc_network_id'),
            'ppc_account' => self::int($row['pa'], 'ppc_account_id'),
            'campaign' => self::int($row['ac'], 'aff_campaign_id'),
        ];
    }

    private static function int(mixed $value, string $what): int
    {
        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            return (int) $value;
        }
        throw new \UnexpectedValueException("$what is not a whole number");
    }

    private static function money(mixed $value, string $what): float
    {
        if (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))) {
            return (float) $value;
        }
        throw new \UnexpectedValueException("$what is not a number");
    }
}
