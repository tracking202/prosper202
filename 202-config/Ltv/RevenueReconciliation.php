<?php

declare(strict_types=1);

namespace Prosper202\Ltv;

use Prosper202\Conversion\Ledger\Amount;
use Prosper202\Database\Connection;

/**
 * Review an export against the primary, then commit bounded batches. Store
 * only the approved work and its receipts. Never resolve a new customer,
 * modify a contact, attach a click, send a notification or create a subscription.
 */
final class RevenueReconciliation
{
    private readonly MysqlCustomerRepository $customers;

    public function __construct(private readonly Connection $conn, private readonly int $user)
    {
        $this->customers = new MysqlCustomerRepository($conn);
    }

    private function rows(string $sql, string $types, array $values): array
    {
        $stmt = $this->conn->prepareWrite($sql);
        $this->conn->bind($stmt, 'i' . $types, [$this->user, ...$values]);
        return $this->conn->fetchAll($stmt);
    }

    private static function check(bool $ok, string $message): void
    {
        if (!$ok) {
            throw new LtvInputException('export', $message);
        }
    }

    private static function identifier(mixed $id): string
    {
        self::check(is_string($id) && preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.:-]{0,190}$/D', $id) === 1,
            'Use a nonempty transaction or customer reference of at most 191 identifier characters.');
        return $id;
    }

    public function ledger(int $customer, int $after, int $limit, mixed $transaction): array
    {
        $params = [$customer, $after];
        $types = 'ii';
        $filter = '';
        if ($transaction !== null) {
            self::check(is_string($transaction) && trim($transaction) !== '' && preg_match('/^.{1,255}$/usD', $transaction) === 1,
                'Use an exact transaction ID.');
            $filter = ' AND transaction_id = BINARY ?';
            $params[] = $transaction;
            $types .= 's';
        }
        $rows = $this->rows(
            'SELECT event_id, event_type, amount, currency, occurred_at, source, conv_id, subscription_id, click_id,
                    external_ref, transaction_id, created_at
             FROM 202_revenue_events WHERE user_id = ? AND customer_id = ? AND event_id > ?'
             . $filter . ' ORDER BY event_id LIMIT ?',
            $types . 'i', [...$params, $limit + 1]
        );
        $next = null;
        if (count($rows) > $limit) {
            array_pop($rows);
            $next = (int) $rows[$limit - 1]['event_id'];
        }
        if ($rows) {
            $ids = array_column($rows, 'event_id');
            $marks = implode(',', array_fill(0, count($ids), '?'));
            $items = $this->rows("SELECT event_id, product_id, sku, quantity, amount FROM 202_revenue_line_items
                WHERE user_id = ? AND event_id IN ($marks) ORDER BY event_id", str_repeat('i', count($ids)), $ids);
            $byEvent = [];
            foreach ($items as $item) {
                $byEvent[$item['event_id']][] = LtvNumbers::decimals($item, ['amount', 'quantity']);
            }
            foreach ($rows as &$row) {
                $row = LtvNumbers::decimals($row, ['amount']);
                $row['items'] = $byEvent[$row['event_id']] ?? [];
            }
            unset($row);
        }
        return ['customer_id' => $customer, 'events' => $rows, 'next_after' => $next];
    }

    private static function digest(mixed $data): string
    {
        return hash('sha256', json_encode(self::canonical($data), JSON_THROW_ON_ERROR));
    }

    private static function canonical(mixed $data): mixed
    {
        if (!is_array($data)) {
            return $data;
        }
        if (!array_is_list($data)) {
            ksort($data, SORT_STRING);
        }
        return array_map(self::canonical(...), $data);
    }

    /** Match only a durable customer ID or custom alias. Emails are observations, never identity. */
    private function profile(array $profile, LtvCurrencies $currencies): array
    {
        self::check(!array_diff(array_keys($profile), ['customer_id', 'customer_ref', 'account_email',
            'billing_email', 'signup_at', 'events']), 'Unknown profile field.');
        foreach (['account_email', 'billing_email'] as $field) {
            if (isset($profile[$field])) {
                self::check(is_string($profile[$field]) && filter_var($profile[$field], FILTER_VALIDATE_EMAIL) !== false,
                    'Check the separate account and billing email addresses.');
            }
        }
        self::check(!in_array(null, $profile, true), 'Omit missing profile fields instead of sending null.');
        $signup = $profile['signup_at'] ?? null;
        self::check($signup === null || (is_int($signup) && $signup > 0 && $signup <= time()), 'Use signup time in Unix seconds.');
        $id = $profile['customer_id'] ?? null;
        $alias = $profile['customer_ref'] ?? null;
        self::check($id === null || (is_int($id) && $id > 0), 'Use a numeric customer ID.');
        $hash = null;
        if ($alias !== null) {
            $hash = hash('sha256', self::identifier($alias));
            $match = $this->aliasOwner($hash, false);
            if (!$match || ($id && $match !== $id)) {
                return ['status' => 'hold', 'reason' => 'unmatched or conflicting customer reference'];
            }
            $id = $match;
        }
        if (!$id) {
            return ['status' => 'hold', 'reason' => 'ambiguous contact without a stable identity'];
        }
        $row = $this->rows(
            "SELECT c.email, c.mrr, (SELECT MIN(CASE
                    WHEN " . RevenueEventSql::PAYMENT . " AND " . RevenueEventSql::NOT_VOIDED . "
                    THEN re.occurred_at END)
                FROM 202_revenue_events re
                WHERE re.user_id = c.user_id AND re.customer_id = c.customer_id) AS paid,
                (SELECT MIN(k.click_time) FROM 202_clicks k WHERE k.user_id = c.user_id
                  AND (k.click_id = c.first_click_id OR k.click_id IN (SELECT kt.click_id FROM 202_clicks_tracking kt WHERE kt.customer_id = c.customer_id))) AS visit
             FROM 202_customers c WHERE c.user_id = ? AND c.customer_id = ? AND c.merged_into_customer_id IS NULL",
            'i', [$id]
        )[0] ?? null;
        if (!$row) {
            return ['status' => 'hold', 'reason' => 'customer missing or merged'];
        }
        $matched = [
            'status' => 'matched', 'customer_id' => $id, 'alias_hash' => $hash, 'mrr' => $row['mrr'],
            'currency' => $currencies->currency,
            'contacts' => ['saved' => $row['email'], 'account' => $profile['account_email'] ?? null,
                'billing' => $profile['billing_email'] ?? null, 'action' => 'preserve'],
            'signup_at' => $signup, 'first_payment_at' => $row['paid'] === null ? null : (int) $row['paid'],
            'first_tracked_visit_at' => $row['visit'] === null ? null : (int) $row['visit'],
        ];
        if ($currencies->mixed()) {
            $sums = $currencies->customer('customer_id, total_revenue, refunded_amount, mrr', $id);
            if ($sums === null) {
                return ['status' => 'hold', 'reason' => 'customer missing or merged'];
            }
            $matched['mrr'] = $sums['mrr'];
            foreach ($sums['other_currencies'] ?? [] as $other) {
                if ($other['mrr'] !== 0.0) {
                    $matched['other_currencies'][] = ['currency' => $other['currency'], 'mrr' => $other['mrr']];
                }
            }
        }

        return $matched;
    }

    private function aliasOwner(string $hash, bool $lock): int
    {
        $owner = $this->rows("SELECT customer_id FROM 202_customer_aliases
            WHERE user_id = ? AND alias_type = 'custom' AND alias_hash = UNHEX(?)" . ($lock ? ' FOR UPDATE' : ''), 's', [$hash]);
        return (int) ($owner[0]['customer_id'] ?? 0);
    }

    private static function event(array $event): array
    {
        self::check(!array_diff(array_keys($event), ['transaction_id', 'event_type', 'amount', 'currency',
            'occurred_at', 'refund_of']), 'Unrecognized transaction field.');
        $tx = self::identifier($event['transaction_id'] ?? null);
        MysqlCustomerRepository::assertExternalIdempotencyKey($tx);
        $kind = $event['event_type'] ?? null;
        $time = $event['occurred_at'] ?? null;
        $amount = $event['amount'] ?? null;
        if (is_float($amount)) {
            // PHP's display precision can hide a sixth decimal or emit an exponent.
            self::check(is_finite($amount) && $amount > 0 && $amount < 1e9,
                'Give a positive amount below 1000000000.');
            $decimal = sprintf('%.5F', $amount);
            self::check((float) $decimal === $amount, 'Give an amount with at most five decimal places.');
            $amount = $decimal;
        }
        self::check(in_array($kind, ['purchase', 'one_time', 'renewal', 'refund'], true)
            && (is_string($amount) || is_int($amount))
            && preg_match('/^[0-9]{1,9}(\.[0-9]{1,5})?$/D', (string) $amount) === 1 && Amount::toUnits($amount) > 0
            && is_int($time) && $time > 0 && $time <= time()
            && is_string($event['currency'] ?? null) && preg_match('/^[A-Z]{3}$/D', $event['currency']) === 1,
            'Give a payment or refund, positive amount, three-letter currency and occurrence time in Unix seconds.');
        $parent = $kind === 'refund' ? self::identifier($event['refund_of'] ?? null) : null;
        self::check($parent !== $tx && ($parent !== null || !array_key_exists('refund_of', $event)), 'Check the original payment reference.');
        return ['transaction_id' => $tx, 'event_type' => $kind, 'amount' => Amount::fromUnits(
            Amount::toUnits($amount) * ($parent !== null ? -1 : 1)
        ), 'currency' => $event['currency'], 'occurred_at' => $time, 'refund_of' => $parent];
    }

    // A canceled reversal cannot claim a payment reference or reduce a
    // refund balance. Keep the original sale for receipt and liveness checks.
    private const string CURRENT_EVENT = "(re.source <> 'conversion' OR re.event_type <> 'adjustment'
        OR " . RevenueEventSql::NOT_VOIDED . ")";

    private function occurrences(string $tx, bool $lock): array
    {
        // Two lookups, each on its own index: an OR scans and locks every event of the account (#36).
        $columns = 'SELECT event_id, customer_id, event_type, amount, currency, occurred_at, transaction_id, external_ref,
                    conv_id, subscription_id, source
             FROM 202_revenue_events re WHERE user_id = ? AND ';
        $suffix = ' LIMIT 2' . ($lock ? ' FOR UPDATE' : '');
        $found = [];
        foreach ([
            // The original purchase remains the payment across internal goal revivals.
            $this->rows($columns . "transaction_id = ? AND transaction_id = BINARY ?
                AND (source <> 'conversion' OR COALESCE(idempotency_key, '') NOT LIKE 'reinstate:conv:%') AND " . self::CURRENT_EVENT . $suffix, 'ss', [$tx, $tx]),
            $this->rows($columns . 'idempotency_key = ?' . $suffix, 's', [$tx]),
        ] as $rows) {
            foreach ($rows as $row) {
                $found[(int) $row['event_id']] = $row;
            }
        }
        return array_slice(array_values($found), 0, 2);
    }

    /** A void or reversal may use its own receipt key rather than the billing transaction ID. */
    private function livePayment(array $sale, bool $lock): bool
    {
        if (empty($sale['conv_id'])) {
            return true;
        }
        $id = (int) $sale['conv_id'];
        $rows = $this->rows(
            'SELECT conv_id, deleted, reverses_conv_id FROM 202_conversion_logs
             WHERE user_id = ? AND (conv_id = ? OR (reverses_conv_id = ? AND deleted = 0))
             LIMIT 2' . ($lock ? ' FOR UPDATE' : ''),
            'ii', [$id, $id]
        );
        return count($rows) === 1 && (int) $rows[0]['conv_id'] === $id
            && !(int) $rows[0]['deleted'] && $rows[0]['reverses_conv_id'] === null;
    }

    /** Same reference with different money, time, owner or kind requires a human decision. */
    private function classify(array $event, array $planned, bool $lock): array
    {
        $matches = $this->occurrences($event['transaction_id'], $lock);
        if ($matches) {
            $hit = $matches[0];
            $exact = count($matches) === 1 && $hit['transaction_id'] === $event['transaction_id']
                && (int) $hit['customer_id'] === $event['customer_id'] && $hit['currency'] === $event['currency']
                && $hit['event_type'] === $event['event_type'] && (int) $hit['occurred_at'] === $event['occurred_at']
                && Amount::toUnits($hit['amount']) === Amount::toUnits($event['amount'])
                && ($event['refund_of'] === null || $hit['external_ref'] === $event['refund_of']);
            if ($exact && $event['refund_of'] !== null
                && (!empty($hit['subscription_id']) || $hit['source'] === 'subscription')
            ) {
                // A subscription refund names the subscription, not a purchase.
                return ['status' => 'hold', 'reason' => 'review this refund against the subscription history'];
            }
            if ($exact && $event['refund_of'] === null && !$this->livePayment($hit, $lock)) {
                return ['status' => 'hold', 'reason' => 'original conversion missing, voided or reversed'];
            }
            return $exact ? ['status' => 'matched', 'event_id' => (int) $hit['event_id']]
                : ['status' => 'conflict', 'reason' => 'transaction reference or existing receipt differs'];
        }
        if ($event['currency'] !== $this->customers->accountCurrency($this->user)) {
            return ['status' => 'hold', 'reason' => 'currency mismatch'];
        }
        // A subscription delivery can be keyed without a payment ID. The
        // writer scopes that key and timestamps delivery, which may be later
        // than billing. Check both storage forms for this customer only.
        $tx = $event['transaction_id'];
        if ($this->rows("SELECT event_id FROM 202_revenue_events
                WHERE user_id = ? AND customer_id = ? AND source = 'subscription'
                  AND subscription_id IS NOT NULL AND (transaction_id IS NULL OR transaction_id = '')
                  AND (idempotency_key = BINARY CONCAT('sub:', subscription_id, ':', event_type, ':key:', ?)
                    OR idempotency_key = BINARY CONCAT('sub:', subscription_id, ':', event_type, ':keyh:', ?))
                LIMIT 1" . ($lock ? ' FOR UPDATE' : ''),
            'iss', [$event['customer_id'], $tx, hash('sha256', $tx)])) {
            return ['status' => 'hold', 'reason' => 'possible subscription delivery with the same reference'];
        }
        // An older integration may have sent the payment without a transaction
        // reference. Similar money and time warrant review, never a second sale.
        if ($this->rows("SELECT event_id FROM 202_revenue_events re WHERE user_id = ? AND customer_id = ?
                AND occurred_at = ? AND amount = ? AND currency = ?
                AND (transaction_id IS NULL OR transaction_id = '')
                AND (source <> 'conversion' OR COALESCE(idempotency_key, '') NOT LIKE 'void:conv:%')
                AND " . self::CURRENT_EVENT . " LIMIT 1" . ($lock ? ' FOR UPDATE' : ''),
            'iiss', [$event['customer_id'], $event['occurred_at'], $event['amount'], $event['currency']])) {
            return ['status' => 'hold', 'reason' => 'possible prior event without a transaction ID'];
        }
        if ($event['refund_of'] === null) {
            return ['status' => 'missing_payment'];
        }
        $key = $event['refund_of'];
        $sales = isset($planned[$key]) ? [$planned[$key]] : $this->occurrences($key, $lock);
        $sale = $sales[0] ?? [];
        if (count($sales) !== 1 || $sale['transaction_id'] !== $key || $sale['currency'] !== $event['currency']
            || (int) $sale['customer_id'] !== $event['customer_id'] || (int) $sale['occurred_at'] > $event['occurred_at']
            || !in_array($sale['event_type'], ['purchase', 'one_time', 'renewal'], true)) {
            return ['status' => 'hold', 'reason' => 'original payment not uniquely identified'];
        }
        // Subscription refunds reference the subscription, not the individual
        // payment. Only its lifecycle writer can resolve that history safely.
        if (!empty($sale['subscription_id']) || ($sale['source'] ?? null) === 'subscription') {
            return ['status' => 'hold', 'reason' => 'review this refund against the subscription history'];
        }
        if (!$this->livePayment($sale, $lock)) {
            return ['status' => 'hold', 'reason' => 'original conversion missing, voided or reversed'];
        }
        $remaining = Amount::toUnits($sale['amount']);
        foreach ($this->rows(
            "SELECT amount, currency, external_ref FROM 202_revenue_events re WHERE user_id = ? AND customer_id = ?
              AND " . self::CURRENT_EVENT . "
              AND event_type IN ('refund','chargeback','adjustment') AND amount < 0
              AND subscription_id IS NULL AND source <> 'subscription'
              AND (external_ref = BINARY ? OR external_ref IS NULL OR external_ref = '')" . ($lock ? ' FOR UPDATE' : ''),
            'is', [$event['customer_id'], $key]
        ) as $prior) {
            if ($prior['external_ref'] !== $key || $prior['currency'] !== $event['currency']) {
                return ['status' => 'hold', 'reason' => 'unresolved previous adjustment'];
            }
            $remaining += Amount::toUnits($prior['amount']);
        }
        foreach ($planned as $prior) {
            if ($prior['refund_of'] === $key) {
                $remaining += Amount::toUnits($prior['amount']);
            }
        }
        if ($remaining + Amount::toUnits($event['amount']) < 0) {
            return ['status' => 'hold', 'reason' => 'refund exceeds remaining payment'];
        }
        return ['status' => 'missing_refund', 'approved_payment' => self::digest([
            $sale['transaction_id'], (int) $sale['customer_id'], $sale['event_type'],
            Amount::toUnits($sale['amount']), $sale['currency'], (int) $sale['occurred_at'],
        ])];
    }

    /** 500 records keep each preview and its stored approval bounded. */
    public function preview(mixed $export): array
    {
        return self::present($this->plan($export));
    }

    private function plan(mixed $export): array
    {
        return $this->conn->atOneMoment(fn (): array => $this->planNow($export));
    }

    private function planNow(mixed $export): array
    {
        self::check(is_array($export) && ($export['version'] ?? null) === 1 && !array_diff(array_keys($export), ['version', 'profiles'])
            && is_array($export['profiles'] ?? null) && array_is_list($export['profiles'])
            && count($export['profiles']) > 0 && count($export['profiles']) <= 100, 'Give a version 1 export with 1 to 100 profiles.');
        $events = $profiles = $planned = $seen = $rows = $blocked = [];
        $currencies = LtvCurrencies::of($this->conn, $this->user);
        foreach ($export['profiles'] as $i => $profile) {
            self::check(is_array($profile) && is_array($profile['events'] ?? null) && array_is_list($profile['events'])
                && count($events) + count($profile['events']) <= 500, 'Give up to 500 transactions across all profiles.');
            $profiles[$i] = $this->profile($profile, $currencies);
            foreach ($profile['events'] as $raw) {
                self::check(is_array($raw), 'Give an object for each transaction.');
                $event = self::event($raw);
                $tx = $event['transaction_id'];
                $seen[$tx] = ($seen[$tx] ?? 0) + 1;
                // A reference presented as a refund cannot also be an
                // undisputed payment, even if its row will sort last.
                if ($event['refund_of'] !== null) {
                    $blocked[$tx] = true;
                }
                $events[] = $event + ['profile' => $i, 'customer_id' => $profiles[$i]['customer_id'] ?? null];
            }
        }
        // Payments before refunds, independent of export order. A repeated
        // reference is ambiguous, even if the first instance looks valid.
        usort($events, static fn(array $a, array $b): int =>
            [$a['refund_of'] !== null, $a['occurred_at']] <=> [$b['refund_of'] !== null, $b['occurred_at']]);
        foreach ($events as $event) {
            $tx = $event['transaction_id'];
            $i = $event['profile'];
            $result = match (true) {
                !$event['customer_id'] => ['status' => 'hold', 'reason' => $profiles[$i]['reason']],
                $seen[$tx] > 1 => ['status' => 'conflict', 'reason' => 'repeated reference in export'],
                $event['refund_of'] !== null && isset($blocked[$event['refund_of']]) => ['status' => 'hold', 'reason' => 'disputed payment'],
                default => $this->classify($event, $planned, false),
            };
            if (str_starts_with($result['status'], 'missing_')) {
                $planned[$tx] = $event;
                if ($event['refund_of'] === null) {
                    $profiles[$i]['first_payment_at'] = min($event['occurred_at'], $profiles[$i]['first_payment_at'] ?? PHP_INT_MAX);
                }
            } elseif ($result['status'] !== 'matched') {
                $blocked[$tx] = true;
            }
            $rows[] = $event + $result;
        }
        // Different billing profiles can resolve to the same customer.
        // Share the earliest recorded or proposed payment before approval,
        // including with matched profiles that have no events of their own.
        $firstPayments = [];
        foreach ($profiles as $profile) {
            if (isset($profile['first_payment_at'])) {
                $customer = $profile['customer_id'];
                $firstPayments[$customer] = min($firstPayments[$customer] ?? PHP_INT_MAX, $profile['first_payment_at']);
            }
        }
        foreach ($profiles as $i => $profile) {
            if (isset($profile['customer_id'], $firstPayments[$profile['customer_id']])) {
                $profiles[$i]['first_payment_at'] = $firstPayments[$profile['customer_id']];
            }
        }
        $batch = self::digest([$this->user, $export, $profiles, $rows]);
        return ['batch_id' => $batch, 'outstanding' => count($planned), 'profiles' => $profiles, 'rows' => $rows];
    }

    private function journal(mixed $batch, bool $lock): ?array
    {
        self::check(is_string($batch) && preg_match('/^[a-f0-9]{64}$/D', $batch) === 1, 'Use the batch ID from preview.');
        return $this->rows('SELECT export_hash, receipt FROM 202_revenue_receipts WHERE user_id = ? AND batch_hash = ?'
            . ($lock ? ' FOR UPDATE' : ''), 's', [$batch])[0] ?? null;
    }

    private static function present(array $receipt): array
    {
        foreach ($receipt['profiles'] as &$profile) {
            unset($profile['alias_hash']);
            $profile = LtvNumbers::decimals($profile, ['mrr']);
        }
        unset($profile);
        foreach ($receipt['rows'] as &$row) {
            unset($row['approved_payment']);
            $row = LtvNumbers::decimals($row, ['amount']);
        }
        unset($row);
        return $receipt;
    }

    public function receipt(string $batch): array
    {
        $saved = $this->journal($batch, false);
        if (!$saved) {
            throw new RecordNotFoundException('No accepted reconciliation for this batch.');
        }
        return self::present(json_decode($saved['receipt'], true, 32, JSON_THROW_ON_ERROR));
    }

    public function apply(mixed $batch, mixed $export, int $limit): array
    {
        return $this->conn->transaction(function () use ($batch, $export, $limit): array {
            $saved = $this->journal($batch, true);
            if ($saved === null) {
                if ($export === null) {
                    throw new RecordNotFoundException('Send the approved export the first time.');
                }
                $receipt = $this->plan($export);
                if (!hash_equals($receipt['batch_id'], $batch)) {
                    throw new LtvConflictException('The export or customer ledger changed. Preview again.');
                }
                foreach ($receipt['profiles'] as &$profile) {
                    unset($profile['contacts']);
                }
                unset($profile);
                $stmt = $this->conn->prepareWrite(
                    'INSERT INTO 202_revenue_receipts (user_id, batch_hash, export_hash, receipt, updated_at) VALUES (?, ?, ?, ?, ?)'
                );
                $this->conn->bind($stmt, 'isssi', [$this->user, $batch, self::digest($export), '{}', time()]);
                $this->conn->executeUpdate($stmt);
            } else {
                if ($export !== null && !hash_equals($saved['export_hash'], self::digest($export))) {
                    throw new LtvConflictException('A different export cannot resume this batch.');
                }
                $receipt = json_decode($saved['receipt'], true, 32, JSON_THROW_ON_ERROR);
            }
            foreach ($receipt['rows'] as $i => $event) {
                if (!str_starts_with($event['status'], 'missing_')) {
                    continue;
                }
                $customer = $event['customer_id'];
                $alias = $receipt['profiles'][$event['profile']]['alias_hash'] ?? null;
                $live = $this->rows('SELECT customer_id FROM 202_customers
                    WHERE user_id = ? AND customer_id = ? AND merged_into_customer_id IS NULL FOR UPDATE', 'i', [$customer]);
                if (!$live || ($alias !== null && $this->aliasOwner($alias, true) !== $customer)) {
                    $result = ['status' => 'hold', 'reason' => 'customer identity changed since approval'];
                } else {
                    $result = $this->classify($event, [], true);
                    if ($result['status'] === 'missing_refund'
                        && $result['approved_payment'] !== ($event['approved_payment'] ?? null)) {
                        $result = ['status' => 'hold', 'reason' => 'original payment changed since approval'];
                    }
                    if (str_starts_with($result['status'], 'missing_')) {
                        $now = time();
                        $record = $this->customers->insertRevenueEvent($this->user, $customer, $event + [
                            'source' => 'import', 'idempotency_key' => $event['transaction_id'], 'external_ref' => $event['refund_of'],
                        ], $now);
                        if (!$record['inserted']) {
                            throw new LtvConflictException('A delivery arrived during reconciliation. Retry this batch.');
                        }
                        $this->customers->applyEventToRollups($this->user, $customer, $event['event_type'],
                            (float) $event['amount'], $event['occurred_at'], $now);
                        $result = ['status' => 'recorded', 'event_id' => $record['eventId']];
                    }
                }
                $receipt['rows'][$i] = $result + $event;
                --$receipt['outstanding'];
                if (--$limit === 0) {
                    break;
                }
            }
            $receipt['complete'] = $receipt['outstanding'] === 0;
            if ($receipt['complete']) {
                $receipt = self::present($receipt);
            }
            $stmt = $this->conn->prepareWrite(
                'UPDATE 202_revenue_receipts SET receipt = ?, updated_at = ? WHERE user_id = ? AND batch_hash = ?'
            );
            $this->conn->bind($stmt, 'siis', [json_encode($receipt, JSON_THROW_ON_ERROR), time(), $this->user, $batch]);
            $this->conn->executeUpdate($stmt);
            return self::present($receipt);
        });
    }
}
