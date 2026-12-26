<?php

declare(strict_types=1);

namespace Prosper202\Ltv;

use Prosper202\Conversion\Ledger\RowCurrency;
use Prosper202\Database\Connection;
use Prosper202\Database\Exceptions\RetryTransactionException;
use RuntimeException;

/**
 * Ingest-side customer identity + revenue ledger writes.
 *
 * Every method here is designed to run INSIDE an already-open transaction on
 * the shared Connection (MysqlConversionRepository::record() opens it), so the
 * customer upsert, ledger event, line items and rollup bump commit or roll
 * back together with the conversion row.
 *
 * Lock ordering contract (all ingest paths): click row (FOR UPDATE) →
 * customer → ledger → line items. Callers retry the whole transaction once on
 * deadlock (MySQL 1213/1205).
 *
 * The 202_revenue_events ledger is the source of truth for money; the rollup
 * columns on 202_customers are a derived cache bumped here for freshness and
 * reconciled from the ledger by the ltv_maintenance cronjob.
 */
final class MysqlCustomerRepository
{
    /** Alias types accepted from ingest. 'custom' is the default for opaque refs. */
    public const ALIAS_TYPES = ['email_md5', 'email_sha256', 'esp_id', 'merchant_id', 'subid', 'custom'];

    /** Event types that count as an order in the rollup cache. */
    public const ORDER_EVENT_TYPES = ['purchase', 'renewal', 'one_time'];

    /**
     * Idempotency-key namespaces the system mints internally: soft-delete
     * voids ('void:'/'void-nc:'), the re-posting of a revived goal
     * conversion's voided revenue ('reinstate:'), the historical backfill
     * ('backfill:') and derived subscription-renewal keys ('sub:'). The
     * ledger's uniqueness is per (user, key) across ALL sources, so an
     * external caller supplying e.g. 'void:conv:123' would make the later
     * compensating void of conversion 123 read as a replay and silently
     * skip — leaving deleted revenue in LTV totals. External surfaces
     * reject these prefixes.
     */
    public const RESERVED_IDEMPOTENCY_PREFIXES = ['void:', 'void-nc:', 'reinstate:', 'backfill:', 'sub:'];

    public function __construct(private Connection $conn)
    {
    }

    /**
     * Resolve the customer for a conversion, following the documented
     * precedence: explicit ref → cached click link → per-user c-param
     * fallback. Returns null when no identity signal exists (the conversion
     * records unlinked, exactly as before the LTV feature).
     *
     * @param array<string, mixed> $crm CRM fields applied on INSERT only.
     */
    public function resolveForConversion(
        int $userId,
        int $clickId,
        ?string $customerRef,
        ?string $customerRefType,
        array $crm,
        int $now
    ): ?int {
        // 1. Explicit ref supplied on the pixel/postback/API call.
        if ($customerRef !== null && $customerRef !== '') {
            return $this->resolveOrCreateByAlias($userId, (string) $customerRefType, $customerRef, $crm, $clickId, $now);
        }

        // 2. Cached customer on the click (a prior conversion on this subid
        //    already resolved it — "linked once, never again").
        $cached = $this->customerIdForClick($clickId);
        if ($cached !== null) {
            return $this->followMergePointer($cached);
        }

        // 3. Per-user c-param fallback: the account has designated one of the
        //    c1-c4 tracking params as carrying the customer reference.
        $cparam = $this->customerCParamPref($userId);
        if ($cparam >= 1 && $cparam <= 4) {
            $ref = $this->clickCParamValue($clickId, $cparam);
            if ($ref !== null && $ref !== '') {
                return $this->resolveOrCreateByAlias($userId, 'custom', $ref, $crm, $clickId, $now);
            }
        }

        return null;
    }

    /**
     * Find or create the customer owning (user, alias_type, alias_value).
     *
     * Race-safe: the UNIQUE (user_id, alias_type, alias_hash) key arbitrates
     * concurrent first-time ingests. The loser of the race deletes its orphan
     * customer row and adopts the winner's, so both writers converge on one
     * customer.
     *
     * @param array<string, mixed> $crm CRM fields applied on INSERT only.
     */
    public function resolveOrCreateByAlias(
        int $userId,
        string $aliasType,
        string $aliasValue,
        array $crm,
        ?int $firstClickId,
        int $now,
        bool $stampCompany = true
    ): int {
        $aliasValue = trim($aliasValue);
        if ($aliasValue === '') {
            throw new LtvInputException('customer_ref', 'Customer reference must not be empty');
        }
        if (strlen($aliasValue) > 255) {
            throw new LtvInputException('customer_ref', 'Customer reference exceeds 255 characters');
        }
        // Every resolution path funnels through here, so the allowlist is
        // enforced once for all of them: a type stored as 'Merchant_ID' would
        // never match conversion/personalization lookups again.
        $aliasType = $this->normalizeAliasType($aliasType, 'customer_ref_type');
        $aliasValue = self::canonicalizeAliasValue($aliasType, $aliasValue, 'customer_ref');
        $aliasHash = hash('sha256', $aliasValue, true);

        $existing = $this->aliasCustomerId($userId, $aliasType, $aliasHash);
        if ($existing !== null) {
            return $this->followMergePointer($existing);
        }

        $newCustomerId = $this->insertCustomer($userId, $aliasValue, $crm, $firstClickId, $now);

        // Claim the alias. The no-op ON DUPLICATE KEY UPDATE reports
        // affected_rows = 1 on insert (we won) and 0 when the row already
        // exists (a concurrent transaction won after our SELECT above).
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO 202_customer_aliases (user_id, customer_id, alias_type, alias_value, alias_hash, created_at)
             VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE customer_id = customer_id'
        );
        $this->conn->bind($stmt, 'iisssi', [$userId, $newCustomerId, $aliasType, $aliasValue, $aliasHash, $now]);
        $affected = $this->conn->executeUpdate($stmt);

        if ($affected === 1) {
            if ($stampCompany) {
                // Callers that run syncCompanyLink right after (the CRM
                // upsert) pass false to avoid doing this work twice.
                $this->stampCompanyOnCreate($userId, $newCustomerId, $crm, $now);
            }
            return $newCustomerId;
        }

        // Lost the race: adopt the winner's customer and drop our orphan row.
        $winner = $this->aliasCustomerId($userId, $aliasType, $aliasHash);
        if ($winner === null) {
            // Committed after this transaction's snapshot, which cannot see
            // what the winner stored for the customer either: run it again.
            throw new RetryTransactionException('The customer was created by another request at the same moment. Send it again.');
        }
        $del = $this->conn->prepareWrite('DELETE FROM 202_customers WHERE customer_id = ? AND user_id = ?');
        $this->conn->bind($del, 'ii', [$newCustomerId, $userId]);
        $this->conn->executeUpdate($del);

        return $this->followMergePointer($winner);
    }

    /**
     * Register an additional alias for an existing customer (e.g. mapping an
     * ESP email hash onto a customer first seen via merchant id). Returns the
     * customer that ends up owning the alias — if the alias already belongs
     * to a different customer, that binding wins (first-writer-wins; no
     * silent re-pointing). A new alias stamps the customer's updated_at.
     */
    public function addAlias(int $userId, int $customerId, string $aliasType, string $aliasValue, int $now): int
    {
        $aliasValue = trim($aliasValue);
        if ($aliasValue === '') {
            throw new LtvInputException('value', 'Alias value must not be empty');
        }
        $aliasType = $this->normalizeAliasType($aliasType, 'type');
        $aliasValue = self::canonicalizeAliasValue($aliasType, $aliasValue, 'value');
        $aliasHash = hash('sha256', $aliasValue, true);

        $stmt = $this->conn->prepareWrite(
            'INSERT INTO 202_customer_aliases (user_id, customer_id, alias_type, alias_value, alias_hash, created_at)
             VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE customer_id = customer_id'
        );
        $this->conn->bind($stmt, 'iisssi', [$userId, $customerId, $aliasType, $aliasValue, $aliasHash, $now]);
        // 1 inserted; 0 when the alias was there already, this customer's or another's.
        if ($this->conn->executeUpdate($stmt) === 1) {
            $this->stampCustomer($userId, $customerId, $now);

            return $this->followMergePointer($customerId);
        }

        $owner = $this->aliasCustomerId($userId, $aliasType, $aliasHash);
        if ($owner === null) {
            // Committed after this transaction's snapshot: seen when it runs again.
            throw new RetryTransactionException('The alias was added by another request at the same moment. Send it again.');
        }

        return $this->followMergePointer($owner);
    }

    /**
     * One alias of one customer, scoped exactly as deleteAlias() scopes its
     * DELETE (alias, customer, user), so the delete preview finds the row
     * the delete would remove and nothing else. Null when there is none.
     *
     * @return array<string, mixed>|null
     */
    public function findAlias(int $userId, int $customerId, int $aliasId): ?array
    {
        $stmt = $this->conn->prepareRead(
            'SELECT alias_id, customer_id, alias_type, alias_value, created_at FROM 202_customer_aliases
             WHERE alias_id = ? AND customer_id = ? AND user_id = ? LIMIT 1'
        );
        $this->conn->bind($stmt, 'iii', [$aliasId, $customerId, $userId]);

        return $this->conn->fetchOne($stmt);
    }

    /**
     * Remove one alias from a customer. Scoped to (user, customer) so a
     * stale/foreign alias_id cannot unlink someone else's identity. The
     * customer keeps its record; its updated_at is stamped with the delete.
     */
    public function deleteAlias(int $userId, int $customerId, int $aliasId): void
    {
        $delete = function () use ($userId, $customerId, $aliasId): void {
            $stmt = $this->conn->prepareWrite(
                'DELETE FROM 202_customer_aliases
                 WHERE alias_id = ? AND customer_id = ? AND user_id = ?'
            );
            $this->conn->bind($stmt, 'iii', [$aliasId, $customerId, $userId]);
            if ($this->conn->executeUpdate($stmt) === 0) {
                // Typed so callers can map exactly this to a 404 — a DB failure
                // above throws a plain RuntimeException and must NOT read as
                // "already deleted".
                throw new RecordNotFoundException('Alias not found on this customer');
            }
            $this->stampCustomer($userId, $customerId, time());
        };

        if ($this->conn->inTransaction()) {
            $this->conn->joinTransaction($delete);
        } else {
            $this->conn->transaction($delete);
        }
    }

    /** Stamp the customer when a related alias or ledger entry changes without changing the totals. */
    public function stampCustomer(int $userId, int $customerId, int $now): void
    {
        $stmt = $this->conn->prepareWrite('UPDATE 202_customers SET updated_at = ? WHERE customer_id = ? AND user_id = ?');
        $this->conn->bind($stmt, 'iii', [$now, $customerId, $userId]);
        $this->conn->executeUpdate($stmt);
    }

    /**
     * The existing ledger event for a caller idempotency key, if any, with
     * what it recorded — checked BEFORE resolving identity on API ingest, so
     * a replay never creates a customer, and compared with the request
     * (RevenueReplay): the key only locates the event, and a retry is the
     * same request only when what it states is what the event recorded.
     *
     * @return array{event_id: int, customer_id: int, event_type: string, amount: string, currency: string,
     *               occurred_at: int, external_ref: ?string, transaction_id: ?string, linked_import: bool}|null
     */
    public function findEventByIdempotencyKey(int $userId, string $idempotencyKey): ?array
    {
        return $this->eventByKey($userId, $idempotencyKey, ' LIMIT 1');
    }

    private const string IMPORT_OF_KEY = " AND source = 'import' AND BINARY transaction_id = BINARY idempotency_key LIMIT 1";

    /**
     * The payment reconciliation imported under $reference, locked, or null.
     * Asked without the lock first: a locking read of a key nobody has locks
     * the gap every other sale inserts into, and two sales at once then
     * deadlocked (4 in 10 of them with eight writers). A null is therefore
     * only what the transaction's snapshot says; retryIfImported() after the
     * insert asks again.
     *
     * @return array{event_id: int, customer_id: int, event_type: string, amount: string, currency: string,
     *               occurred_at: int, external_ref: ?string, transaction_id: ?string, linked_import: bool}|null
     */
    public function importedPayment(int $userId, string $reference): ?array
    {
        return $this->eventByKey($userId, $reference, self::IMPORT_OF_KEY) === null
            ? null
            : $this->eventByKey($userId, $reference, self::IMPORT_OF_KEY . ' FOR UPDATE');
    }

    /**
     * After the event importedPayment() found no import for is inserted: run
     * the transaction again when one was committed meanwhile. The gap this
     * locks keeps a later one out until the commit.
     */
    public function retryIfImported(int $userId, string $reference): void
    {
        if ($this->eventByKey($userId, $reference, self::IMPORT_OF_KEY . ' FOR UPDATE') !== null) {
            throw new RetryTransactionException('The payment was imported while it was being recorded. Send it again.');
        }
    }

    /** @return array<string, mixed>|null */
    private function eventByKey(int $userId, string $idempotencyKey, string $rest): ?array
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT event_id, customer_id, event_type, amount, currency, occurred_at, external_ref, transaction_id, source, conv_id
             FROM 202_revenue_events
             WHERE user_id = ? AND idempotency_key = ?' . $rest
        );
        $this->conn->bind($stmt, 'is', [$userId, $idempotencyKey]);
        $row = $this->conn->fetchOne($stmt);
        if ($row === null) {
            return null;
        }

        return [
            'linked_import' => $row['source'] === 'import' && $row['conv_id'] !== null,
            'event_id' => (int) $row['event_id'],
            'customer_id' => (int) $row['customer_id'],
            'event_type' => (string) $row['event_type'],
            'amount' => (string) $row['amount'],
            'currency' => (string) $row['currency'],
            'occurred_at' => (int) $row['occurred_at'],
            'external_ref' => $row['external_ref'] !== null ? (string) $row['external_ref'] : null,
            'transaction_id' => $row['transaction_id'] !== null ? (string) $row['transaction_id'] : null,
        ];
    }

    /** Whether RevenueReferenceRepair gave this event its external_ref or transaction_id after it was recorded. */
    public function referenceWasFilled(int $userId, int $eventId, string $reference): bool
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT 1 AS filled FROM 202_revenue_reference_repairs WHERE user_id = ? AND event_id = ? AND '
                . ($reference === 'external_ref' ? 'external_ref' : 'transaction_id') . ' IS NOT NULL LIMIT 1'
        );
        $this->conn->bind($stmt, 'ii', [$userId, $eventId]);

        return $this->conn->fetchOne($stmt) !== null;
    }

    /**
     * A ledger event's line items as stored, in the order they were written,
     * each with its product's external id (`sku:<sku>` for a product keyed
     * by its sku, as upsertProduct() keys it).
     *
     * @return list<array{external_product_id: ?string, sku: ?string, name: ?string, quantity: string,
     *                    unit_price: ?string, amount: string}>
     */
    public function lineItemsOfEvent(int $userId, int $eventId): array
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT p.external_product_id, li.sku, li.product_name, li.quantity, li.unit_price, li.amount
             FROM 202_revenue_line_items li
             LEFT JOIN 202_products p ON p.product_id = li.product_id AND p.user_id = li.user_id
             WHERE li.user_id = ? AND li.event_id = ?
             ORDER BY li.line_item_id'
        );
        $this->conn->bind($stmt, 'ii', [$userId, $eventId]);

        return array_map(static fn (array $row): array => [
            'external_product_id' => $row['external_product_id'] !== null ? (string) $row['external_product_id'] : null,
            'sku' => $row['sku'] !== null ? (string) $row['sku'] : null,
            'name' => $row['product_name'] !== null ? (string) $row['product_name'] : null,
            'quantity' => (string) $row['quantity'],
            'unit_price' => $row['unit_price'] !== null ? (string) $row['unit_price'] : null,
            'amount' => (string) $row['amount'],
        ], $this->conn->fetchAll($stmt));
    }

    /**
     * What the ledger's columns store for these numbers: an event or line
     * amount (decimal(16,5)), a quantity (decimal(12,3)) and a unit price
     * (decimal(14,5)), as MySQL converts the bound double -- the conversion
     * insertRevenueEvent() and insertLineItems() make, so a number sent again
     * reads exactly as it was stored. PHP's round() is not that conversion:
     * measured over 20,000 values, it disagreed with the stored decimal on
     * 100 (a double just below a half rounds down in MySQL), where this
     * disagreed on none.
     *
     * @return array{amount: string, quantity: string, unit_price: string}
     */
    public function ledgerDecimals(float $amount, float $quantity = 0.0, float $unitPrice = 0.0): array
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT CAST(? AS DECIMAL(16,5)) AS amount, CAST(? AS DECIMAL(12,3)) AS quantity,
                    CAST(? AS DECIMAL(14,5)) AS unit_price'
        );
        $this->conn->bind($stmt, 'ddd', [$amount, $quantity, $unitPrice]);
        $row = $this->conn->fetchOne($stmt);
        if ($row === null) {
            throw new RuntimeException('A SELECT of three casts returned no row');
        }

        return [
            'amount' => (string) $row['amount'],
            'quantity' => (string) $row['quantity'],
            'unit_price' => (string) $row['unit_price'],
        ];
    }

    /**
     * The customer an alias names now (merges followed), or null when none
     * does. Creates nothing: a replay compares the customer it names with the
     * one its key recorded before anything is resolved.
     *
     * @param string $typeField the body field that holds the type, which a refusal names
     * @param string $valueField the body field that holds the value
     */
    public function findCustomerByAlias(
        int $userId,
        ?string $aliasType,
        string $aliasValue,
        string $typeField = 'customer_ref_type',
        string $valueField = 'customer_ref'
    ): ?int {
        $aliasValue = trim($aliasValue);
        if ($aliasValue === '') {
            return null;
        }
        $aliasType = $this->normalizeAliasType($aliasType, $typeField);
        $aliasValue = self::canonicalizeAliasValue($aliasType, $aliasValue, $valueField);
        $owner = $this->aliasCustomerId($userId, $aliasType, hash('sha256', $aliasValue, true));

        return $owner !== null ? $this->followMergePointer($owner) : null;
    }

    /**
     * Reject a negative amount on an order-type event: applyEventToRollups
     * counts purchases/renewals/one_time as orders, so a signed refund sent
     * under the wrong event type would inflate order_count while draining
     * revenue. Negative money must arrive as refund/chargeback/adjustment.
     */
    public static function assertAmountSignMatchesType(string $eventType, float $amount): void
    {
        if ($amount < 0 && in_array($eventType, ['purchase', 'renewal', 'one_time'], true)) {
            throw new LtvInputException(
                'amount',
                'amount must not be negative for ' . $eventType
                    . ' events; use refund, chargeback or adjustment for negative money',
                'Must not be negative for ' . $eventType . ': send money back as event_type refund or chargeback'
                    . ' (with a positive amount), or a correction as adjustment'
            );
        }
    }

    /**
     * Insert a revenue ledger event. Returns [event_id, inserted]; on an
     * idempotent replay (same conv_id, or same user+idempotency_key) the
     * existing event's id is returned with inserted = false and NOTHING else
     * may be bumped by the caller.
     *
     * @param array{
     *   event_type: string, amount: float, currency: string, occurred_at: int,
     *   source: string, conv_id?: int|null, subscription_id?: int|null,
     *   click_id?: int|null, external_ref?: string|null,
     *   transaction_id?: string|null, idempotency_key?: string|null
     * } $event
     * @return array{eventId: int, inserted: bool}
     */
    public function insertRevenueEvent(int $userId, int $customerId, array $event, int $now): array
    {
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO 202_revenue_events
                (user_id, customer_id, event_type, amount, currency, occurred_at, source,
                 conv_id, subscription_id, click_id, external_ref, transaction_id, idempotency_key, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE event_id = LAST_INSERT_ID(event_id)'
        );
        $this->conn->bind($stmt, 'iisdsisiiisssi', [
            $userId,
            $customerId,
            (string) $event['event_type'],
            (float) $event['amount'],
            (string) $event['currency'],
            (int) $event['occurred_at'],
            (string) $event['source'],
            $event['conv_id'] ?? null,
            $event['subscription_id'] ?? null,
            $event['click_id'] ?? null,
            $event['external_ref'] ?? null,
            $event['transaction_id'] ?? null,
            $event['idempotency_key'] ?? null,
            $now,
        ]);

        // Need both the id and the inserted/duplicate distinction, so run the
        // checked execute and read affected_rows + insert_id before closing.
        // affected_rows: 1 = inserted, 0/2 = duplicate hit the no-op update.
        // Property reads are guarded like Connection's own accessors: PHP 8.4
        // internal readonly properties make subclass test fakes throw Error on
        // access (an inserted row is the default assumption there).
        $this->conn->execute($stmt);
        try {
            $affected = (int) $stmt->affected_rows;
        } catch (\Error) {
            $affected = 1;
        }
        try {
            $eventId = (int) $stmt->insert_id;
        } catch (\Error) {
            $eventId = 0;
        }
        $stmt->close();
        if ($eventId === 0) {
            try {
                $eventId = (int) $this->conn->writeConnection()->insert_id;
            } catch (\Error) {
                $eventId = 0;
            }
        }

        return ['eventId' => $eventId, 'inserted' => $affected === 1];
    }

    /**
     * Bump the cached rollups on 202_customers for a newly inserted ledger
     * event. Callers MUST skip this for idempotent replays (inserted=false).
     * GREATEST(0, ...) guards keep transient drift from going negative; the
     * reconcile cron corrects the cache from the ledger either way.
     */
    public function applyEventToRollups(int $userId, int $customerId, string $eventType, float $amount, int $occurredAt, int $now): void
    {
        $orderDelta = in_array($eventType, self::ORDER_EVENT_TYPES, true) ? 1 : 0;
        $refundDelta = ($eventType === 'refund' || $eventType === 'chargeback') ? abs($amount) : 0.0;

        $this->adjustRollups($userId, $customerId, $orderDelta, $amount, $refundDelta, $occurredAt, $now);
    }

    /**
     * Apply explicit rollup deltas (used for compensating events, e.g. a
     * conversion soft-delete voiding its purchase: orderDelta -1, negative
     * amountDelta).
     */
    public function adjustRollups(int $userId, int $customerId, int $orderDelta, float $amountDelta, float $refundDelta, int $occurredAt, int $now): void
    {
        $stmt = $this->conn->prepareWrite(
            'UPDATE 202_customers SET
                order_count = GREATEST(0, CAST(order_count AS SIGNED) + ?),
                total_revenue = total_revenue + ?,
                refunded_amount = GREATEST(0, refunded_amount + ?),
                last_activity_time = GREATEST(last_activity_time, ?),
                updated_at = ?
             WHERE customer_id = ? AND user_id = ?'
        );
        $this->conn->bind($stmt, 'iddiiii', [
            $orderDelta,
            $amountDelta,
            $refundDelta,
            $occurredAt,
            $now,
            $customerId,
            $userId,
        ]);
        $this->conn->executeUpdate($stmt);
    }

    /**
     * Cache the resolved customer on the click's tracking row so later
     * conversions on the same subid resolve without any identity signal.
     *
     * Upsert (legacy clicks may have no 202_clicks_tracking row; c-columns are
     * NOT NULL so the insert supplies 0). First-writer-wins: an existing,
     * different customer_id is kept, never silently rebound.
     */
    public function stampClickCustomer(int $clickId, int $customerId): void
    {
        if ($clickId <= 0) {
            return;
        }
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO 202_clicks_tracking (click_id, c1_id, c2_id, c3_id, c4_id, customer_id)
             VALUES (?, 0, 0, 0, 0, ?)
             ON DUPLICATE KEY UPDATE customer_id = IF(customer_id IS NULL, VALUES(customer_id), customer_id)'
        );
        $this->conn->bind($stmt, 'ii', [$clickId, $customerId]);
        if ($this->conn->executeUpdate($stmt) === 1) {
            // 1 is a new row: a click that had no tracking row now has c1–c4
            // of 0, which the attribution report rollup groups apart from no
            // row at all. Marked in the caller's transaction (AttributionRollup
            // rule 2); an update (2) changes only customer_id, which no sum reads.
            \Prosper202\Report\RollupDirty::clickOfAnyAccount($this->conn, $clickId);
        }
    }

    /**
     * Upsert a catalog product and return its product_id. At least one of
     * external_product_id / sku is required; when only a sku is supplied it
     * doubles as the external id so the unique key still applies.
     *
     * @param array{external_product_id?: string, sku?: string, name?: string, price?: float|null} $product
     */
    public function upsertProduct(int $userId, array $product, string $currency, int $now): int
    {
        $externalId = trim((string) ($product['external_product_id'] ?? ''));
        $sku = trim((string) ($product['sku'] ?? ''));
        if ($externalId === '' && $sku === '') {
            throw new LtvInputException('external_product_id', 'Product requires an external_product_id or sku');
        }
        if ($externalId === '') {
            $externalId = 'sku:' . $sku;
        }

        $name = isset($product['name']) ? trim((string) $product['name']) : null;
        $price = isset($product['price']) && $product['price'] !== null ? (float) $product['price'] : null;

        $stmt = $this->conn->prepareWrite(
            'INSERT INTO 202_products (user_id, external_product_id, sku, name, price, currency, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                product_id = LAST_INSERT_ID(product_id),
                sku = COALESCE(VALUES(sku), sku),
                name = COALESCE(VALUES(name), name),
                price = COALESCE(VALUES(price), price),
                updated_at = VALUES(updated_at)'
        );
        $this->conn->bind($stmt, 'isssdsii', [
            $userId,
            $externalId,
            $sku !== '' ? $sku : null,
            $name !== '' ? $name : null,
            $price,
            $currency,
            $now,
            $now,
        ]);
        $productId = $this->conn->executeInsert($stmt);
        if ($productId <= 0) {
            throw new RuntimeException('Product upsert did not yield a product_id');
        }

        return $productId;
    }

    /**
     * Attach product line items to a ledger event. Malformed items throw —
     * a rejected order must be visible, never silently truncated.
     *
     * $eventAmount is the parent ledger event's (signed) amount: on a
     * negative-money event (refund/chargeback/adjustment) every line amount
     * AND quantity is stored negative, whichever sign the caller supplied,
     * so product revenue and unit sums both net out the same way customer
     * revenue does.
     *
     * @param list<array<string, mixed>> $items
     */
    public function insertLineItems(int $userId, int $eventId, array $items, string $currency, int $now, float $eventAmount = 0.0): void
    {
        foreach ($items as $index => $item) {
            if (!is_array($item)) {
                throw new LtvInputException("items.{$index}", "Line item #{$index} is not an object");
            }
            $quantity = isset($item['quantity']) ? (float) $item['quantity'] : 1.0;
            if ($quantity <= 0) {
                throw new LtvInputException(
                    "items.{$index}.quantity",
                    "Line item #{$index} has a non-positive quantity"
                );
            }
            $unitPrice = isset($item['unit_price']) && $item['unit_price'] !== null ? (float) $item['unit_price'] : null;
            $amount = isset($item['amount']) && $item['amount'] !== null
                ? (float) $item['amount']
                : ($unitPrice !== null ? $unitPrice * $quantity : 0.0);
            if ($eventAmount < 0) {
                $amount = -abs($amount);
                $quantity = -$quantity;
            }

            try {
                $productId = $this->upsertProduct($userId, $item, $currency, $now);
            } catch (LtvInputException $e) {
                // The product's field, at the line item's place in the body.
                throw new LtvInputException("items.{$index}." . $e->field, "Line item #{$index}: " . $e->getMessage());
            }
            $sku = trim((string) ($item['sku'] ?? ''));
            $name = trim((string) ($item['name'] ?? ''));

            $stmt = $this->conn->prepareWrite(
                'INSERT INTO 202_revenue_line_items
                    (user_id, event_id, product_id, sku, product_name, quantity, unit_price, amount, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $this->conn->bind($stmt, 'iiissdddi', [
                $userId,
                $eventId,
                $productId,
                $sku !== '' ? $sku : null,
                $name !== '' ? $name : null,
                $quantity,
                $unitPrice,
                $amount,
                $now,
            ]);
            $this->conn->execute($stmt);
            $stmt->close();
        }
    }

    /**
     * The account currency all conversion-sourced ledger events are recorded
     * in (202_users_pref.user_account_currency, USD when unset).
     */
    public function accountCurrency(int $userId): string
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT user_account_currency FROM 202_users_pref WHERE user_id = ? LIMIT 1'
        );
        $this->conn->bind($stmt, 'i', [$userId]);
        $row = $this->conn->fetchOne($stmt);

        // The rule lives on UsersController, which owns preferences: the
        // ledger and every page that prints an amount must resolve an
        // unreadable currency the same way, and this held its own copy of
        // the regex and the fallback until they were one edit apart.
        return \Api\V3\Controllers\UsersController::normalizeCurrency(
            $row['user_account_currency'] ?? null
        );
    }

    /**
     * The currency of an event whose conversion recorded none: what the
     * account counted in at $at, as far as its currency history says
     * (RowCurrency::inForceAt()), never simply what it counts in today.
     */
    public function currencyAt(int $userId, int $at): string
    {
        $known = RowCurrency::inForceAt($this->conn, $userId, $at, false)[0];

        return $known !== RowCurrency::UNKNOWN ? $known : $this->accountCurrency($userId);
    }

    /**
     * Put the events of the conversions named in $currency, the one their
     * ledger rows were just given (RowCurrency::recordBefore()): the event
     * each was posted as, or backfilled as, with its voids and
     * reinstatements, which copied its currency. An imported payment a
     * conversion was linked to keeps the currency its import stated. No
     * customer's stored sums change (they add every currency up); what is
     * read from them does, so each customer is stamped. Inside the caller's
     * transaction, which holds the ledger rows.
     *
     * @param list<int> $convIds
     */
    public function relabelConversionEvents(int $userId, array $convIds, string $currency, int $now): void
    {
        $customers = [];
        foreach (array_chunk($convIds, 1000) as $ids) {
            // Read without a lock: the event was committed with its row,
            // which the caller holds, and a lock on one that is not there
            // would hold the gap other sales insert into.
            $originals = $this->eventsWhere($userId, 'conv_id IN (' . implode(',', array_map('intval', $ids)) . ')'
                . " AND (source = 'conversion' OR idempotency_key LIKE 'backfill:conv:%')", $currency);
            if ($originals === []) {
                continue;
            }
            $keys = array_map(static fn (array $e): string => "'void:conv:" . (int) $e['conv_id'] . "'", $originals);
            $events = [
                ...$originals,
                ...$this->eventsWhere($userId, 'idempotency_key IN (' . implode(',', $keys) . ')', $currency),
            ];
            // A reinstated goal row's later postings, few on any account.
            $of = array_flip(array_map(static fn (array $e): int => (int) $e['conv_id'], $originals));
            $laterKeys = "(idempotency_key LIKE 'reinstate:conv:%' OR idempotency_key LIKE 'void:conv:%:%')";
            foreach ($this->eventsWhere($userId, $laterKeys, $currency) as $later) {
                if (isset($of[(int) (explode(':', (string) $later['idempotency_key'])[2] ?? 0)])) {
                    $events[] = $later;
                }
            }
            foreach (array_chunk($events, 1000) as $chunk) {
                $ids = implode(',', array_map(static fn (array $e): int => (int) $e['event_id'], $chunk));
                $stmt = $this->conn->prepareWrite(
                    "UPDATE 202_revenue_events SET currency = ? WHERE user_id = ? AND event_id IN ($ids)"
                );
                $this->conn->bind($stmt, 'si', [$currency, $userId]);
                $this->conn->executeUpdate($stmt);
            }
            foreach ($events as $event) {
                $customers[(int) $event['customer_id']] = true;
            }
        }
        ksort($customers);
        foreach (array_chunk(array_keys($customers), 1000) as $ids) {
            $stmt = $this->conn->prepareWrite(
                'UPDATE 202_customers SET updated_at = ? WHERE user_id = ? AND customer_id IN ('
                . implode(',', $ids)
                . ')'
            );
            $this->conn->bind($stmt, 'ii', [$now, $userId]);
            $this->conn->executeUpdate($stmt);
        }
    }

    /**
     * The account's events $where selects that are not in $currency.
     *
     * @return list<array<string, mixed>>
     */
    private function eventsWhere(int $userId, string $where, string $currency): array
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT event_id, customer_id, conv_id, idempotency_key FROM 202_revenue_events'
            . ' WHERE user_id = ? AND currency <> ? AND ' . $where
        );
        $this->conn->bind($stmt, 'is', [$userId, $currency]);

        return $this->conn->fetchAll($stmt);
    }

    /**
     * True when the customer exists and belongs to the given account. Used to
     * reject cross-tenant explicit customer_id values at ingest.
     */
    public function customerBelongsToUser(int $customerId, int $userId): bool
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT customer_id FROM 202_customers WHERE customer_id = ? AND user_id = ? LIMIT 1'
        );
        $this->conn->bind($stmt, 'ii', [$customerId, $userId]);

        return $this->conn->fetchOne($stmt) !== null;
    }

    /**
     * Resolve a customer id, following the merge pointer to the terminal
     * record (bounded, defensively, at 5 hops — merges always point at the
     * terminal customer so one hop is the norm).
     */
    public function followMergePointer(int $customerId): int
    {
        for ($hop = 0; $hop < 5; $hop++) {
            $stmt = $this->conn->prepareWrite(
                'SELECT merged_into_customer_id FROM 202_customers WHERE customer_id = ? LIMIT 1'
            );
            $this->conn->bind($stmt, 'i', [$customerId]);
            $row = $this->conn->fetchOne($stmt);
            if ($row === null || $row['merged_into_customer_id'] === null) {
                return $customerId;
            }
            $customerId = (int) $row['merged_into_customer_id'];
        }

        return $customerId;
    }

    private function customerIdForClick(int $clickId): ?int
    {
        if ($clickId <= 0) {
            return null;
        }
        $stmt = $this->conn->prepareWrite(
            'SELECT customer_id FROM 202_clicks_tracking WHERE click_id = ? LIMIT 1'
        );
        $this->conn->bind($stmt, 'i', [$clickId]);
        $row = $this->conn->fetchOne($stmt);

        $customerId = $row !== null ? (int) ($row['customer_id'] ?? 0) : 0;
        return $customerId > 0 ? $customerId : null;
    }

    private function customerCParamPref(int $userId): int
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT user_ltv_customer_cparam FROM 202_users_pref WHERE user_id = ? LIMIT 1'
        );
        $this->conn->bind($stmt, 'i', [$userId]);
        $row = $this->conn->fetchOne($stmt);

        return $row !== null ? (int) ($row['user_ltv_customer_cparam'] ?? 0) : 0;
    }

    private function clickCParamValue(int $clickId, int $cparam): ?string
    {
        if ($clickId <= 0) {
            return null;
        }
        // $cparam is validated to 1-4 by the caller; the identifiers cannot be
        // bound as parameters.
        $column = 'c' . $cparam;
        $stmt = $this->conn->prepareWrite(
            "SELECT t.{$column} AS ref
             FROM 202_clicks_tracking ct
             JOIN 202_tracking_{$column} t ON ct.{$column}_id = t.{$column}_id
             WHERE ct.click_id = ? LIMIT 1"
        );
        $this->conn->bind($stmt, 'i', [$clickId]);
        $row = $this->conn->fetchOne($stmt);

        $ref = $row !== null ? trim((string) ($row['ref'] ?? '')) : '';
        return $ref !== '' ? $ref : null;
    }

    private function aliasCustomerId(int $userId, string $aliasType, string $aliasHash): ?int
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT customer_id FROM 202_customer_aliases
             WHERE user_id = ? AND alias_type = ? AND alias_hash = ? LIMIT 1'
        );
        $this->conn->bind($stmt, 'iss', [$userId, $aliasType, $aliasHash]);
        $row = $this->conn->fetchOne($stmt);

        return $row !== null ? (int) $row['customer_id'] : null;
    }

    /**
     * @param array<string, mixed> $crm
     */
    private function insertCustomer(int $userId, string $primaryRef, array $crm, ?int $firstClickId, int $now): int
    {
        $email = isset($crm['email']) ? trim((string) $crm['email']) : '';
        $emailHash = $email !== '' ? hash('sha256', strtolower($email), true) : null;

        $stmt = $this->conn->prepareWrite(
            'INSERT INTO 202_customers
                (user_id, primary_ref, first_name, last_name, email, email_hash, phone, company,
                 address_line1, address_line2, city, region, postal_code, country,
                 first_seen_time, last_activity_time, first_click_id, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );

        $str = static function (string $key) use ($crm): ?string {
            $value = isset($crm[$key]) ? trim((string) $crm[$key]) : '';
            if ($key === 'company' && $value !== '') {
                // Canonical form keeps the string equal to the company
                // entity's name (drill-downs match by string).
                $value = MysqlCompanyRepository::canonicalName($value);
            }
            return $value !== '' ? $value : null;
        };

        $this->conn->bind($stmt, 'isssssssssssssiiiii', [
            $userId,
            $primaryRef,
            $str('first_name'),
            $str('last_name'),
            $email !== '' ? $email : null,
            $emailHash,
            $str('phone'),
            $str('company'),
            $str('address_line1'),
            $str('address_line2'),
            $str('city'),
            $str('region'),
            $str('postal_code'),
            $str('country'),
            $now,
            $now,
            $firstClickId !== null && $firstClickId > 0 ? $firstClickId : null,
            $now,
            $now,
        ]);

        $customerId = $this->conn->executeInsert($stmt);
        if ($customerId <= 0) {
            throw new RuntimeException('Customer insert did not yield a customer_id');
        }

        return $customerId;
    }

    /**
     * Attach a freshly created customer to its company entity via the shared
     * MysqlCompanyRepository::attachCustomer() (name resolve, or email-domain
     * auto-attach). Runs ONLY on creation, so it can never override a later
     * explicit detach. Failures are logged, never fatal — company linkage is
     * auxiliary to ingest (the maintenance sweep converges any misses), and a
     * companies-table problem must not fail conversion recording. Lock errors
     * are the exception to the exception: they roll back the ENTIRE enclosing
     * ingest transaction server-side, so they must propagate for the caller's
     * retry — swallowing one would commit a hollowed-out transaction.
     *
     * @param array<string, mixed> $crm
     */
    private function stampCompanyOnCreate(int $userId, int $customerId, array $crm, int $now): void
    {
        $companyName = isset($crm['company']) ? MysqlCompanyRepository::canonicalName((string) $crm['company']) : '';
        $email = isset($crm['email']) ? trim((string) $crm['email']) : '';
        if ($companyName === '' && $email === '') {
            return;
        }

        try {
            (new MysqlCompanyRepository($this->conn))
                ->attachCustomer($userId, $customerId, $companyName, $email, $now);
        } catch (RuntimeException $e) {
            if (Connection::isRetryableLockError($e)) {
                throw $e;
            }
            error_log('LTV company stamp skipped for customer ' . $customerId . ': ' . $e->getMessage());
        }
    }

    /**
     * Guard for CALLER-SUPPLIED idempotency keys on the public API surfaces
     * (/ltv/revenue, subscription events): internal namespaces must not be
     * squattable. Internal writers build their keys directly and never pass
     * through this check.
     */
    public static function assertExternalIdempotencyKey(string $key): void
    {
        foreach (self::RESERVED_IDEMPOTENCY_PREFIXES as $prefix) {
            if (str_starts_with($key, $prefix)) {
                throw new LtvInputException(
                    'idempotency_key',
                    'idempotency_key prefix "' . $prefix . '" is reserved for internal events; choose a different key',
                    'Must not start with "' . $prefix . '" (reserved for the events this install records itself);'
                        . ' use your own id for the event, e.g. an order or charge id'
                );
            }
        }
    }

    /**
     * Canonicalize an alias VALUE for its (already-normalized) type. Email
     * digests are case-insensitive hex by construction — the same md5/sha256
     * sent uppercase by one ESP and lowercase by a conversion pixel must
     * resolve to ONE customer, not two — so they are lowercased and validated
     * before the alias_hash is computed. Case-sensitive identifiers
     * (esp_id/merchant_id/subid/custom) pass through untouched. Malformed
     * digests are rejected explicitly rather than stored as an unmatched
     * identity.
     *
     * @param string $field the body field that holds the value, which a refusal names
     */
    public static function canonicalizeAliasValue(string $type, string $value, string $field = 'value'): string
    {
        if ($type === 'email_md5' || $type === 'email_sha256') {
            $value = strtolower($value);
            $length = $type === 'email_md5' ? 32 : 64;
            if (preg_match('/^[0-9a-f]{' . $length . '}$/', $value) !== 1) {
                throw new LtvInputException(
                    $field,
                    $type . ' alias value must be a ' . $length . '-character hex digest'
                );
            }
        }

        return $value;
    }

    /** @param string $field the body field that holds the type, which a refusal names */
    private function normalizeAliasType(?string $type, string $field): string
    {
        $type = strtolower(trim((string) $type));
        if ($type === '') {
            return 'custom';
        }
        if (!in_array($type, self::ALIAS_TYPES, true)) {
            throw new LtvInputException(
                $field,
                'Unknown ' . $field . ' "' . $type . '"; expected one of: ' . implode(', ', self::ALIAS_TYPES)
            );
        }

        return $type;
    }
}
