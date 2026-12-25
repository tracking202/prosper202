<?php

declare(strict_types=1);

namespace Prosper202\Ltv;

use Prosper202\Database\Connection;
use Prosper202\Database\Exceptions\RetryTransactionException;
use RuntimeException;

/**
 * Subscription lifecycle writes. Renewals/refunds append 202_revenue_events
 * (the ledger stays the source of truth for money); status/MRR live on
 * 202_subscriptions; the customer's cached mrr/active_subscription_count are
 * recomputed from the subscriptions table after every write (cheap per-
 * customer aggregate — no drift), and the ltv_maintenance cron reconciles
 * everything anyway.
 *
 * Time-based transitions (active, trialing or paused -> past_due -> canceled)
 * are LtvMaintenance's sweep, which the hourly cron runs, not here.
 */
final class MysqlSubscriptionRepository
{
    private const INTERVALS = ['day', 'week', 'month', 'year'];
    /** A subscription's lifecycle states; GET /ltv/subscriptions filters by them. */
    public const STATUSES = ['trialing', 'active', 'past_due', 'paused', 'canceled'];

    /** Months per interval unit, for normalizing amounts to MRR. */
    private const MONTHS_PER_INTERVAL = [
        'day' => 0.0328542,   // 1 / 30.4375
        'week' => 0.2299795,  // 7 / 30.4375
        'month' => 1.0,
        'year' => 12.0,
    ];

    public function __construct(
        private Connection $conn,
        private MysqlCustomerRepository $customers
    ) {
    }

    /**
     * Create or update a subscription, keyed on (user_id, external_sub_id).
     *
     * @param array<string, mixed> $payload Requires external_sub_id, amount,
     *        and a customer (customer_id, or customer_ref + optional
     *        customer_ref_type). Optional: plan_name, currency,
     *        billing_interval (default month), billing_interval_count,
     *        status, started_at, current_period_start, current_period_end,
     *        grace_days, customer_crm.
     * @param (callable(int, int, string, ?string): void)|null $also run last, in the
     *        transaction, with the subscription's and the customer's id, the
     *        status written and the one it replaced (null: created here)
     * @return array{subscriptionId: int, customerId: int}
     */
    public function upsert(int $userId, array $payload, ?callable $also = null): array
    {
        $externalSubId = trim((string) ($payload['external_sub_id'] ?? ''));
        if ($externalSubId === '') {
            throw new LtvInputException(
                'external_sub_id',
                'external_sub_id is required',
                'Required: the billing system\'s id for the subscription'
            );
        }

        $interval = strtolower(trim((string) ($payload['billing_interval'] ?? 'month')));
        if (!in_array($interval, self::INTERVALS, true)) {
            throw new LtvInputException(
                'billing_interval',
                'billing_interval must be one of: ' . implode(', ', self::INTERVALS)
            );
        }
        $intervalCount = max(1, (int) ($payload['billing_interval_count'] ?? 1));
        $amount = (float) ($payload['amount'] ?? 0);
        if ($amount < 0) {
            throw new LtvInputException('amount', 'amount must not be negative');
        }

        $currency = $this->validateCurrency($userId, $payload['currency'] ?? null);

        $status = strtolower(trim((string) ($payload['status'] ?? 'active')));
        if (!in_array($status, self::STATUSES, true)) {
            throw new LtvInputException(
                'status',
                'invalid subscription status: ' . $status,
                'Must be one of: ' . implode(', ', self::STATUSES)
            );
        }

        $now = time();
        $startedAt = (int) ($payload['started_at'] ?? $now);
        $periodStart = (int) ($payload['current_period_start'] ?? $startedAt);
        $periodEnd = (int) ($payload['current_period_end'] ?? self::advancePeriod($periodStart, $interval, $intervalCount));
        if ($periodEnd <= $periodStart) {
            throw new LtvInputException('current_period_end', 'current_period_end must be after current_period_start');
        }
        $periodField = isset($payload['current_period_end']) ? 'current_period_end' : 'billing_interval_count';
        self::assertStorableTime($periodEnd, $periodField, $periodField);
        $graceDays = max(0, (int) ($payload['grace_days'] ?? 3));
        $planName = trim((string) ($payload['plan_name'] ?? ''));

        // Trials do not collect money yet, so they carry no MRR.
        $mrr = $status === 'trialing' ? 0.0 : self::normalizeMrr($amount, $interval, $intervalCount);

        $write = fn (): array => $this->conn->transaction(function () use (
            $userId,
            $payload,
            $externalSubId,
            $planName,
            $amount,
            $currency,
            $interval,
            $intervalCount,
            $status,
            $mrr,
            $startedAt,
            $periodStart,
            $periodEnd,
            $graceDays,
            $now,
            $also
        ): array {
            // Identity creation inside the same transaction: a failed
            // subscription write must roll the fresh customer/alias back
            // with it, never leave an orphan zero-MRR record.
            $customerId = $this->resolveCustomer($userId, $payload, $now);

            // An upsert may MOVE the subscription to a different customer;
            // capture the previous owner so their rollups get corrected too.
            // FOR UPDATE serializes concurrent upserts of the same sub (like
            // recordEvent's lock): the second writer blocks here until the
            // first commits, then reads the owner IT actually displaces —
            // an unlocked read would let both see the same stale owner and
            // leave an intermediate owner's MRR rollup never refreshed.
            // Locked only when it is there: locking a row that is not locks
            // the gap other new subscriptions go into (CLAUDE.md #36).
            $previous = null;
            foreach (['', ' FOR UPDATE'] as $lock) {
                $prevStmt = $this->conn->prepareWrite(
                    'SELECT customer_id, status FROM 202_subscriptions WHERE user_id = ? AND external_sub_id = ? LIMIT 1' . $lock
                );
                $this->conn->bind($prevStmt, 'is', [$userId, $externalSubId]);
                $previous = $this->conn->fetchOne($prevStmt);
                if ($previous === null) {
                    break;
                }
            }

            // A first failed charge keeps its unpaid trial origin. Repeated
            // delinquency snapshots preserve the origin until payment or a status change.
            $stmt = $this->conn->prepareWrite(
                "INSERT INTO 202_subscriptions
                    (user_id, customer_id, external_sub_id, plan_name, amount, currency,
                     billing_interval, billing_interval_count, status, mrr,
                     started_at, current_period_start, current_period_end, grace_days,
                     canceled_at, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE
                    customer_id = VALUES(customer_id),
                    plan_name = VALUES(plan_name),
                    amount = VALUES(amount),
                    billing_interval = VALUES(billing_interval),
                    billing_interval_count = VALUES(billing_interval_count),
                    status_before_cancel = CASE
                        WHEN status = 'trialing' AND VALUES(status) = 'past_due' THEN status
                        WHEN status = 'past_due' AND VALUES(status) = 'past_due' THEN status_before_cancel
                        WHEN VALUES(status) <> 'canceled' THEN NULL
                        WHEN status = 'canceled' THEN status_before_cancel
                        ELSE COALESCE(status_before_cancel, status)
                    END,
                    status = VALUES(status),
                    mrr = IF(status = 'past_due' AND status_before_cancel = 'trialing', 0, VALUES(mrr)),
                    current_period_start = VALUES(current_period_start),
                    current_period_end = VALUES(current_period_end),
                    grace_days = VALUES(grace_days),
                    canceled_at = IF(VALUES(status) = 'canceled', COALESCE(canceled_at, VALUES(canceled_at), VALUES(updated_at)), NULL),
                    updated_at = VALUES(updated_at)"
            );
            // user_id(i) customer_id(i) external_sub_id(s) plan_name(s) amount(d)
            // currency(s) billing_interval(s) billing_interval_count(i) status(s)
            // mrr(d) started_at(i) period_start(i) period_end(i) grace_days(i)
            // canceled_at(i) created_at(i) updated_at(i)
            // A first-time INSERT arriving already canceled must carry
            // canceled_at — mrr()'s trailing-churn window filters on it.
            $this->conn->bind($stmt, 'iissdssisdiiiiiii', [
                $userId,
                $customerId,
                $externalSubId,
                $planName !== '' ? $planName : null,
                $amount,
                $currency,
                $interval,
                $intervalCount,
                $status,
                $mrr,
                $startedAt,
                $periodStart,
                $periodEnd,
                $graceDays,
                $status === 'canceled' ? $now : null,
                $now,
                $now,
            ]);
            // 1 is a new row. Anything else, where the look above found none,
            // changed one committed since: run again to read its owner.
            if ($this->conn->executeUpdate($stmt) !== 1 && $previous === null) {
                throw new RetryTransactionException('The subscription was created by another request at the same moment. Send it again.');
            }
            $idStmt = $this->conn->prepareWrite(
                'SELECT subscription_id FROM 202_subscriptions WHERE user_id = ? AND external_sub_id = ? LIMIT 1'
            );
            $this->conn->bind($idStmt, 'is', [$userId, $externalSubId]);
            $subscriptionId = (int) ($this->conn->fetchOne($idStmt)['subscription_id'] ?? 0);
            if ($subscriptionId <= 0) {
                throw new RuntimeException('Subscription upsert did not yield a subscription_id');
            }

            $this->refreshCustomerSubscriptionRollups($userId, $customerId, $now);
            if ($previous !== null && (int) $previous['customer_id'] !== $customerId) {
                // Reassigned: the old owner must not keep the moved MRR.
                $this->refreshCustomerSubscriptionRollups($userId, (int) $previous['customer_id'], $now);
            }

            if ($also !== null) {
                $also($subscriptionId, $customerId, $status, $previous === null ? null : (string) $previous['status']);
            }

            return ['subscriptionId' => $subscriptionId, 'customerId' => $customerId];
        });

        return Connection::retryLockErrors($write);
    }

    /**
     * Record a subscription lifecycle event.
     *
     * - renewal: appends a 'renewal' ledger event (idempotent on the caller's
     *   idempotency_key/transaction_id — both are scoped internally to this
     *   subscription + event type, so a key the account already used on
     *   /ltv/revenue or another subscription never reads as a replay here),
     *   advances the paid-through period and re-activates the subscription.
     * - cancel: marks the subscription canceled (no money movement).
     * - refund: appends a negative 'refund' ledger event.
     *
     * @param array<string, mixed> $payload Optional: amount (defaults to the
     *        subscription amount for renewal), occurred_at, idempotency_key,
     *        transaction_id, current_period_end (renewal).
     * @param (callable(int, int, string, ?string): void)|null $also run last, in the
     *        transaction, with the subscription's and the customer's id, the
     *        status written and the one it replaced, when the event changed something
     * @return array{eventId: int|null, inserted: bool, changed: bool, subscriptionId: int, customerId: int}
     *         `changed` is false for idempotent replays (duplicate
     *         renewal/refund keys, repeat cancels) — nothing was modified.
     */
    public function recordEvent(
        int $userId,
        string $externalSubId,
        string $eventType,
        array $payload,
        ?callable $also = null
    ): array {
        if (!in_array($eventType, ['renewal', 'cancel', 'refund'], true)) {
            throw new LtvInputException('event_type', 'event type must be renewal, cancel or refund');
        }

        $now = time();
        $occurredAt = (int) ($payload['occurred_at'] ?? $now);
        $currency = $this->validateCurrency($userId, $payload['currency'] ?? null);

        $write = function () use ($userId, $externalSubId, $eventType, $payload, $currency, $occurredAt, $now, $also): array {
            // Lock the subscription row so concurrent renewals serialize.
            $stmt = $this->conn->prepareWrite(
                'SELECT subscription_id, customer_id, amount, billing_interval, billing_interval_count,
                        status, mrr, current_period_end
                 FROM 202_subscriptions
                 WHERE user_id = ? AND external_sub_id = ? LIMIT 1 FOR UPDATE'
            );
            $this->conn->bind($stmt, 'is', [$userId, $externalSubId]);
            $sub = $this->conn->fetchOne($stmt);
            if ($sub === null) {
                throw new SubscriptionNotFoundException('Subscription not found: ' . $externalSubId);
            }

            $subscriptionId = (int) $sub['subscription_id'];
            $customerId = (int) $sub['customer_id'];
            $eventId = null;
            $inserted = false;
            $changed = false;
            $status = (string) $sub['status'];

            if ($eventType === 'cancel') {
                // A repeat cancel is an idempotent no-op — report it as
                // unchanged so callers (webhooks) don't re-notify.
                $changed = ((string) $sub['status']) !== 'canceled';
                $status = 'canceled';
                $upd = $this->conn->prepareWrite(
                    "UPDATE 202_subscriptions
                     SET status_before_cancel = IF(status = 'canceled', status_before_cancel, COALESCE(status_before_cancel, status)),
                         status = 'canceled', canceled_at = COALESCE(canceled_at, ?), updated_at = ?
                     WHERE subscription_id = ?"
                );
                $this->conn->bind($upd, 'iii', [$occurredAt, $now, $subscriptionId]);
                $this->conn->executeUpdate($upd);
            } else {
                $isRefund = $eventType === 'refund';
                $amount = isset($payload['amount']) ? (float) $payload['amount'] : (float) $sub['amount'];
                if ($amount < 0) {
                    throw new LtvInputException(
                        'amount',
                        'amount must not be negative; refunds are negated automatically'
                    );
                }
                $ledgerAmount = $isRefund ? -$amount : $amount;

                $idempotencyKey = trim((string) ($payload['idempotency_key'] ?? ''));
                $transactionId = trim((string) ($payload['transaction_id'] ?? ''));
                $rawKey = $idempotencyKey;
                if ($idempotencyKey !== '') {
                    // Caller-supplied keys must not squat the internal
                    // namespaces (void:/backfill:/sub:) — see the ledger's
                    // per-(user, key) uniqueness contract.
                    MysqlCustomerRepository::assertExternalIdempotencyKey($idempotencyKey);
                    // Scope the key to this subscription + event type. The
                    // ledger's uniqueness is account-wide (user_id, key), so a
                    // key the account already spent on /ltv/revenue (or on a
                    // different subscription/event) would otherwise make this
                    // event read as an idempotent replay and silently skip the
                    // renewal/refund. 'sub:' is a reserved internal namespace,
                    // so scoped keys can never collide with externally-stored
                    // ones; hash oversized keys to stay inside varchar(191).
                    $scoped = 'sub:' . $subscriptionId . ':' . $eventType . ':key:' . $idempotencyKey;
                    if (strlen($scoped) > 191) {
                        $scoped = 'sub:' . $subscriptionId . ':' . $eventType . ':keyh:' . hash('sha256', $idempotencyKey);
                    }
                    $idempotencyKey = $scoped;
                }
                if ($idempotencyKey === '' && $transactionId !== '') {
                    // A billing-system transaction id is a natural idempotency
                    // key. transaction_id can be up to 255 chars (the ledger
                    // column), so a long one makes the scoped key exceed
                    // idempotency_key's varchar(191) and fail the insert —
                    // hash oversized ids, exactly like the explicit-key path.
                    $scoped = 'sub:' . $subscriptionId . ':' . $eventType . ':' . $transactionId;
                    if (strlen($scoped) > 191) {
                        $scoped = 'sub:' . $subscriptionId . ':' . $eventType . ':txnh:' . hash('sha256', $transactionId);
                    }
                    $idempotencyKey = $scoped;
                }

                // A key that recorded an event is a replay only for the same
                // request. It only located the event: a renewal resent under
                // the same key or transaction id with another amount answered
                // `changed: false` and the money was dropped (CLAUDE.md #15).
                // Under the row lock, so a concurrent event cannot slip in.
                $replay = false;
                if ($idempotencyKey !== '') {
                    $replay = $this->refuseADifferentEvent(
                        $userId,
                        $idempotencyKey,
                        $payload,
                        $ledgerAmount,
                        $currency,
                        $occurredAt,
                        $transactionId
                    );
                }

                // Payment IDs identify account-wide imports. A delivery key
                // alone is scoped and only suggests a duplicate for this owner.
                $reference = $transactionId !== '' ? $transactionId : $rawKey;
                $import = !$replay && $reference !== ''
                    ? $this->customers->importedPayment($userId, $reference)
                    : null;
                if ($import !== null && ($transactionId !== '' || $import['customer_id'] === $customerId)) {
                    throw new LtvConflictException(
                        'This reference was imported as historical revenue. Check the ledger and subscription period before retrying.'
                    );
                }

                $event = $this->customers->insertRevenueEvent($userId, $customerId, [
                    'event_type' => $isRefund ? 'refund' : 'renewal',
                    'amount' => $ledgerAmount,
                    'currency' => $currency,
                    'occurred_at' => $occurredAt,
                    'source' => 'subscription',
                    'subscription_id' => $subscriptionId,
                    'external_ref' => $externalSubId,
                    'transaction_id' => $transactionId !== '' ? $transactionId : null,
                    'idempotency_key' => $idempotencyKey !== '' ? $idempotencyKey : null,
                ], $now);
                $eventId = $event['eventId'];
                $inserted = $event['inserted'];
                // An import the reference only suggested (another customer's) was let through above.
                if ($inserted && $import === null && $reference !== '') {
                    $this->customers->retryIfImported($userId, $reference);
                }
                // Money events only change state when the ledger insert is
                // new; an idempotent replay leaves everything untouched.
                $changed = $inserted;

                if ($inserted) {
                    $this->customers->applyEventToRollups(
                        $userId,
                        $customerId,
                        $isRefund ? 'refund' : 'renewal',
                        $ledgerAmount,
                        $occurredAt,
                        $now
                    );

                    if (!$isRefund) {
                        // A renewal extends the paid-through period and clears
                        // past_due/paused back to active. MRR is recomputed
                        // here too: a trial row was stored with mrr = 0, and
                        // flipping it active without setting mrr would keep
                        // the converted subscriber reporting zero MRR.
                        $newPeriodEnd = isset($payload['current_period_end'])
                            ? (int) $payload['current_period_end']
                            : self::advancePeriod(
                                max((int) $sub['current_period_end'], $occurredAt),
                                (string) $sub['billing_interval'],
                                (int) $sub['billing_interval_count']
                            );
                        self::assertStorableTime(
                            $newPeriodEnd,
                            'current_period_end',
                            isset($payload['current_period_end']) ? 'current_period_end' : 'the subscription\'s billing_interval_count, or send current_period_end'
                        );
                        $mrr = self::normalizeMrr(
                            (float) $sub['amount'],
                            (string) $sub['billing_interval'],
                            (int) $sub['billing_interval_count']
                        );
                        $upd = $this->conn->prepareWrite(
                            "UPDATE 202_subscriptions
                             SET status = 'active', mrr = ?, current_period_start = ?, current_period_end = ?,
                                 canceled_at = NULL, status_before_cancel = NULL, updated_at = ?
                             WHERE subscription_id = ?"
                        );
                        $this->conn->bind($upd, 'diiii', [$mrr, $occurredAt, $newPeriodEnd, $now, $subscriptionId]);
                        $this->conn->executeUpdate($upd);
                        $status = 'active';
                    }
                }
            }

            $this->refreshCustomerSubscriptionRollups($userId, $customerId, $now);
            if ($changed && $also !== null) {
                $also($subscriptionId, $customerId, $status, (string) $sub['status']);
            }

            return [
                'eventId' => $eventId,
                'inserted' => $inserted,
                'changed' => $changed,
                'subscriptionId' => $subscriptionId,
                'customerId' => $customerId,
            ];
        };

        // A deadlock runs again, a lock wait timeout does not (#34).
        return Connection::retryLockErrors(fn (): array => $this->conn->transaction($write), timeoutTries: 1);
    }

    /**
     * Refuse a renewal or refund whose key (idempotency_key, else the
     * transaction id) already recorded a different one, naming the field the
     * key came from. What a stored event holds is compared as RevenueReplay
     * compares a revenue event: the amount, currency and occurred_at when
     * the request states them (left out, they mean the subscription's amount,
     * the account's currency and now), and the transaction id always. The
     * event type and the subscription are part of the key itself.
     *
     * @param array<string, mixed> $payload
     * @return bool True when the scoped key already recorded this request.
     */
    private function refuseADifferentEvent(
        int $userId,
        string $key,
        array $payload,
        float $ledgerAmount,
        string $currency,
        int $occurredAt,
        string $transactionId
    ): bool {
        $existing = $this->customers->findEventByIdempotencyKey($userId, $key);
        if ($existing === null) {
            return false;
        }
        $stated = ['transaction_id' => $transactionId !== '' ? $transactionId : null];
        if (isset($payload['amount'])) {
            $stated['amount'] = $ledgerAmount;
        }
        if (isset($payload['currency']) && trim((string) $payload['currency']) !== '') {
            $stated['currency'] = $currency;
        }
        if (isset($payload['occurred_at'])) {
            $stated['occurred_at'] = $occurredAt;
        }
        $differences = (new RevenueReplay($this->customers))->differences($userId, $existing, $stated);
        if ($differences === []) {
            return true;
        }
        $field = trim((string) ($payload['idempotency_key'] ?? '')) !== '' ? 'idempotency_key' : 'transaction_id';
        $what = implode('; ', array_map(
            static fn (string $name, string $difference): string => $name . ' ' . $difference,
            array_keys($differences),
            $differences
        ));
        throw new LtvInputException(
            $field,
            'This ' . $field . ' already recorded event ' . $existing['event_id'] . ' on this subscription for a'
                . ' different request (' . $what . '). Nothing was recorded: resend the original request to replay'
                . ' it, or send a new ' . $field . ' for a different ' . $existing['event_type'] . '.',
            'Already used for event ' . $existing['event_id'] . ' with a different '
                . implode(', ', array_keys($differences)) . '; send a new ' . $field . ' for a different one'
        );
    }

    /**
     * Normalize a per-period amount to a monthly recurring figure.
     */
    public static function normalizeMrr(float $amount, string $interval, int $intervalCount): float
    {
        $months = (self::MONTHS_PER_INTERVAL[$interval] ?? 1.0) * max(1, $intervalCount);

        return round($amount / $months, 5);
    }

    /**
     * Advance a period boundary by one billing interval. Month/year use
     * calendar arithmetic; day/week are fixed spans.
     */
    public static function advancePeriod(int $from, string $interval, int $intervalCount): int
    {
        $count = max(1, $intervalCount);
        $advanced = match ($interval) {
            'day' => strtotime("+{$count} day", $from),
            'week' => strtotime("+{$count} week", $from),
            'month' => strtotime("+{$count} month", $from),
            'year' => strtotime("+{$count} year", $from),
            default => strtotime("+{$count} month", $from),
        };

        return $advanced !== false ? $advanced : $from + $count * 2630016; // ~1 month fallback
    }

    /**
     * A period end the int(10) unsigned columns can hold. One interval
     * advanced from a start in 2025 passes 4294967295 (2106-02-07) at 81
     * yearly intervals, and the write then failed in strict mode ("Out of
     * range value", a 500); the message names what to change.
     */
    private static function assertStorableTime(int $periodEnd, string $field, string $lower): void
    {
        if ($periodEnd > 4294967295) {
            throw new LtvInputException(
                $field,
                'the period would end after 2106-02-07 06:28:15 UTC (unix time 4294967295), the latest the subscription can store: '
                    . 'lower ' . $lower
            );
        }
    }

    /**
     * Recompute the customer's cached mrr / active_subscription_count from
     * the subscriptions table (precise, per-customer, cheap).
     */
    private function refreshCustomerSubscriptionRollups(int $userId, int $customerId, int $now): void
    {
        $stmt = $this->conn->prepareWrite(
            "UPDATE 202_customers c
             LEFT JOIN (
                SELECT customer_id,
                       SUM(CASE WHEN status = 'active' THEN mrr ELSE 0 END) AS mrr,
                       SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) AS active_subs
                FROM 202_subscriptions
                WHERE customer_id = ?
                GROUP BY customer_id
             ) s ON s.customer_id = c.customer_id
             SET c.mrr = COALESCE(s.mrr, 0),
                 c.active_subscription_count = COALESCE(s.active_subs, 0),
                 c.updated_at = ?
             WHERE c.customer_id = ? AND c.user_id = ?"
        );
        $this->conn->bind($stmt, 'iiii', [$customerId, $now, $customerId, $userId]);
        $this->conn->executeUpdate($stmt);
    }

    /**
     * The customer a subscription body names, created when it is new, inside
     * upsert()'s transaction so a failed subscription write rolls a fresh
     * customer/alias back with it.
     *
     * @param array<string, mixed> $payload
     */
    private function resolveCustomer(int $userId, array $payload, int $now): int
    {
        $explicitId = isset($payload['customer_id']) ? (int) $payload['customer_id'] : 0;
        if ($explicitId > 0) {
            if (!$this->customers->customerBelongsToUser($explicitId, $userId)) {
                throw new LtvInputException(
                    'customer_id',
                    'customer_id ' . $explicitId . ' not found for this account',
                    'No such customer in this account (see `p202 ltv customers`)'
                );
            }
            return $this->customers->followMergePointer($explicitId);
        }

        $ref = trim((string) ($payload['customer_ref'] ?? ''));
        if ($ref === '') {
            throw new LtvInputException(
                'customer_ref',
                'A customer is required: pass customer_id or customer_ref',
                'Identify the customer: your id for them (customer_ref), or customer_id'
            );
        }
        $refType = isset($payload['customer_ref_type']) ? (string) $payload['customer_ref_type'] : 'custom';
        $crm = $payload['customer_crm'] ?? [];
        if (!is_array($crm)) {
            // Read as none, it answered 201 with the customer created bare.
            throw new LtvInputException('customer_crm', 'customer_crm must be an object of CRM fields');
        }

        $resolve = fn (): int => $this->customers->resolveOrCreateByAlias($userId, $refType, $ref, $crm, null, $now);

        return $this->conn->joinTransaction($resolve);
    }

    /**
     * Account-wide subscription list, optionally filtered by status, joined
     * to the owning customer for display. Newest lifecycle activity first.
     *
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public function listForUser(int $userId, ?string $status = null, int $limit = 50, int $offset = 0): array
    {
        if ($status !== null && $status !== '' && !in_array($status, self::STATUSES, true)) {
            throw new LtvInputException('status', 'status must be one of: ' . implode(', ', self::STATUSES));
        }
        $statusWhere = ($status !== null && $status !== '') ? ' AND s.status = ?' : '';

        return $this->conn->atOneMoment(fn (): array => $this->listNow($userId, $status, $statusWhere, max(1, $limit), max(0, $offset)));
    }

    /** @return array{rows: list<array<string, mixed>>, total: int} listForUser()'s answer */
    private function listNow(int $userId, ?string $status, string $statusWhere, int $limit, int $offset): array
    {
        $cur = LtvCurrencies::of($this->conn, $userId);
        $columns = 's.subscription_id, s.external_sub_id, s.plan_name, s.amount, s.currency,
                       s.billing_interval, s.billing_interval_count, s.status, s.mrr,
                       s.started_at, s.current_period_end, s.canceled_at, s.customer_id';
        $customer = 'c.first_name, c.last_name, c.email, c.company';
        // The page first: what its customers paid in other currencies is summed for them alone, by the
        // statement that reads the stored sum it is taken from. The page is named once: MariaDB sorts
        // the account's subscriptions again for each use of a WITH.
        $sql = "SELECT $columns, $customer, c.total_revenue AS customer_ltv"
            . ($cur->mixed() ? ', re.currency AS other_currency, SUM(CASE WHEN ' . $cur->foreign('re') . ' THEN re.amount END) AS other_paid' : '') . "
                FROM (
                    SELECT $columns, s.user_id, s.updated_at
                    FROM 202_subscriptions s
                    WHERE s.user_id = ?$statusWhere
                    ORDER BY s.updated_at DESC, s.subscription_id DESC
                    LIMIT ? OFFSET ?
                ) s" . ($cur->mixed() ? "
                LEFT JOIN 202_customers c ON c.customer_id = s.customer_id AND c.user_id = s.user_id
                LEFT JOIN 202_revenue_events re ON re.customer_id = s.customer_id AND re.user_id = s.user_id
                GROUP BY $columns, $customer, c.total_revenue, s.updated_at, re.currency
                ORDER BY s.updated_at DESC, s.subscription_id DESC" : "
                LEFT JOIN 202_customers c ON c.customer_id = s.customer_id AND c.user_id = s.user_id
                ORDER BY s.updated_at DESC, s.subscription_id DESC");
        $stmt = $this->conn->prepareRead($sql);
        if ($statusWhere !== '') {
            $this->conn->bind($stmt, 'isii', [$userId, $status, $limit, $offset]);
        } else {
            $this->conn->bind($stmt, 'iii', [$userId, $limit, $offset]);
        }
        $rows = $paid = [];
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $id = (int) $row['subscription_id'];
            if (($row['other_paid'] ?? null) !== null) {
                $paid[] = ['k' => $id, 'currency' => $row['other_currency'], 'total_revenue' => $row['other_paid']];
            }
            unset($row['other_currency'], $row['other_paid']);
            $rows[$id] ??= $row;
        }
        $others = $cur->listed($paid);
        // customer_ltv is null for a subscription whose customer row is gone.
        // It is in the account's currency, the subscription's own amounts in `currency`.
        $rows = array_map(static function (array $row) use ($cur, $others): array {
            $row = LtvNumbers::decimals($row, ['amount', 'mrr', 'customer_ltv']) + ['customer_ltv_currency' => $cur->currency];
            $paid = $others[(string) $row['subscription_id']] ?? [];
            if ($paid !== [] && $row['customer_ltv'] !== null) {
                $row['customer_ltv'] = round($row['customer_ltv'] - array_sum(array_column($paid, 'total_revenue')), 5);
                $row['customer_ltv_other_currencies'] = $paid;
            }

            return $row;
        }, array_values($rows));

        $countSql = 'SELECT COUNT(*) AS total FROM 202_subscriptions s WHERE s.user_id = ?' . $statusWhere;
        $countStmt = $this->conn->prepareRead($countSql);
        if ($statusWhere !== '') {
            $this->conn->bind($countStmt, 'is', [$userId, $status]);
        } else {
            $this->conn->bind($countStmt, 'i', [$userId]);
        }
        $count = $this->conn->fetchOne($countStmt);

        return ['rows' => $rows, 'total' => (int) ($count['total'] ?? 0)];
    }

    /**
     * @param mixed $requested
     */
    private function validateCurrency(int $userId, mixed $requested): string
    {
        $accountCurrency = $this->customers->accountCurrency($userId);
        if ($requested === null || trim((string) $requested) === '') {
            return $accountCurrency;
        }
        $currency = strtoupper(trim((string) $requested));
        if ($currency !== $accountCurrency) {
            throw new LtvInputException(
                'currency',
                "currency {$currency} does not match the account currency {$accountCurrency};"
                    . ' multi-currency is not supported',
                'Must be the account currency, ' . $accountCurrency . ' (or leave it out)'
            );
        }

        return $currency;
    }
}
