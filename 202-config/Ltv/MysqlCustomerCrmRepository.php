<?php

declare(strict_types=1);

namespace Prosper202\Ltv;

use Prosper202\Database\Connection;
use Prosper202\Database\Exceptions\QueryException;
use Prosper202\Identity\CustomerId;
use Prosper202\Identity\IdentityKeys;
use Prosper202\Identity\IdentitySignal;
use Prosper202\Identity\SignalType;

/**
 * API-side customer CRUD: detail reads, CRM upserts, aliasing, merge and
 * erasure. Ingest-side identity resolution lives in MysqlCustomerRepository;
 * this class serves the /ltv/customers endpoints.
 */
final class MysqlCustomerCrmRepository
{
    private const CRM_COLUMNS = [
        'first_name', 'last_name', 'phone', 'company',
        'address_line1', 'address_line2', 'city', 'region', 'postal_code', 'country',
    ];

    /**
     * The per-customer rows erase() deletes outright, in the order it
     * deletes them, each keyed (customer_id, user_id). One list for the
     * erasure and its preview (erasurePreview()), so the preview cannot
     * report a table the erasure no longer touches, or miss one it does.
     * Personalization tokens hold sealed PII snapshots, so erasure reaches
     * them too.
     */
    private const ERASED_TABLES = [
        'offer-decisions' => '202_offer_decisions',
        'customer-aliases' => '202_customer_aliases',
        'personalization-tokens' => '202_personalization_tokens',
        'customer-field-values' => '202_customer_field_values',
        'engagement-events' => '202_engagement_events',
    ];

    /**
     * The per-customer rows erase() keeps: money stays for revenue
     * integrity, and none of these rows carries personal data once the
     * customer record is anonymized.
     */
    private const KEPT_TABLES = [
        'revenue-events' => '202_revenue_events',
        'subscriptions' => '202_subscriptions',
    ];

    public function __construct(
        private Connection $conn,
        private MysqlCustomerRepository $customers,
        private MysqlCustomerFieldRepository $fields
    ) {
    }

    /**
     * Full customer detail: record + aliases + custom-field values +
     * subscriptions + recent ledger events (with line items).
     *
     * @param int $eventLimit How many recent revenue events to include.
     * @return array<string, mixed>|null
     */
    public function get(int $userId, int $customerId, int $eventLimit = 20): ?array
    {
        return $this->conn->atOneMoment(fn (): ?array => $this->getNow($userId, $customerId, $eventLimit));
    }

    /** @return array<string, mixed>|null get()'s answer */
    private function getNow(int $userId, int $customerId, int $eventLimit): ?array
    {
        $eventLimit = max(1, min(200, $eventLimit));
        $customer = LtvCurrencies::of($this->conn, $userId)->customer(
            'customer_id, merged_into_customer_id, primary_ref, first_name, last_name, email,
                    phone, company, company_id, address_line1, address_line2, city, region, postal_code, country,
                    first_seen_time, last_activity_time, first_click_id,
                    order_count, total_revenue, refunded_amount, active_subscription_count, mrr,
                    status, created_at, updated_at',
            $customerId
        );
        if ($customer === null) {
            return null;
        }

        $stmt = $this->conn->prepareRead(
            'SELECT alias_id, alias_type, alias_value, created_at FROM 202_customer_aliases
             WHERE customer_id = ? AND user_id = ? ORDER BY alias_id ASC'
        );
        $this->conn->bind($stmt, 'ii', [$customerId, $userId]);
        $customer['aliases'] = $this->conn->fetchAll($stmt);

        $stmt = $this->conn->prepareRead(
            'SELECT f.field_key, f.field_type, v.value_text, v.value_number, v.value_date
             FROM 202_customer_field_values v
             JOIN 202_customer_fields f ON f.field_id = v.field_id
             WHERE v.customer_id = ? AND v.user_id = ?
             ORDER BY f.sort_order ASC, f.field_id ASC'
        );
        $this->conn->bind($stmt, 'ii', [$customerId, $userId]);
        $customFields = [];
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $customFields[(string) $row['field_key']] = match ((string) $row['field_type']) {
                'number' => $row['value_number'] !== null ? (float) $row['value_number'] : null,
                'boolean' => $row['value_number'] !== null ? ((float) $row['value_number'] > 0) : null,
                'date' => $row['value_date'] !== null ? (int) $row['value_date'] : null,
                default => $row['value_text'],
            };
        }
        $customer['custom_fields'] = $customFields;

        $stmt = $this->conn->prepareRead(
            'SELECT subscription_id, external_sub_id, plan_name, status, amount, currency,
                    billing_interval, billing_interval_count, mrr,
                    started_at, current_period_start, current_period_end, canceled_at
             FROM 202_subscriptions
             WHERE customer_id = ? AND user_id = ?
             ORDER BY subscription_id DESC'
        );
        $this->conn->bind($stmt, 'ii', [$customerId, $userId]);
        $customer['subscriptions'] = array_map(
            static fn (array $sub): array => LtvNumbers::decimals($sub, ['amount', 'mrr']),
            $this->conn->fetchAll($stmt)
        );

        // LEFT join: only subscription-sourced events carry a subscription_id;
        // direct purchases keep flowing through with plan_name = NULL.
        $stmt = $this->conn->prepareRead(
            'SELECT re.event_id, re.event_type, re.amount, re.currency, re.occurred_at, re.source,
                    re.conv_id, re.subscription_id, re.click_id, re.external_ref, re.transaction_id,
                    s.plan_name
             FROM 202_revenue_events re
             LEFT JOIN 202_subscriptions s
                    ON s.subscription_id = re.subscription_id AND s.user_id = re.user_id
             WHERE re.customer_id = ? AND re.user_id = ?
             ORDER BY re.occurred_at DESC, re.event_id DESC LIMIT ?'
        );
        $this->conn->bind($stmt, 'iii', [$customerId, $userId, $eventLimit]);
        $events = array_map(
            static fn (array $event): array => LtvNumbers::decimals($event, ['amount']),
            $this->conn->fetchAll($stmt)
        );

        if ($events !== []) {
            $eventIds = array_map(static fn (array $e): int => (int) $e['event_id'], $events);
            $placeholders = implode(', ', array_fill(0, count($eventIds), '?'));
            $stmt = $this->conn->prepareRead(
                "SELECT event_id, product_id, sku, product_name, quantity, unit_price, amount
                 FROM 202_revenue_line_items WHERE event_id IN ({$placeholders})"
            );
            $this->conn->bind($stmt, str_repeat('i', count($eventIds)), $eventIds);
            $itemsByEvent = [];
            foreach ($this->conn->fetchAll($stmt) as $item) {
                // quantity is DECIMAL(12,3): a measure, 1.5 as well as 2.
                $itemsByEvent[(int) $item['event_id']][] = LtvNumbers::decimals($item, ['quantity', 'unit_price', 'amount']);
            }
            foreach ($events as &$event) {
                $event['items'] = $itemsByEvent[(int) $event['event_id']] ?? [];
            }
            unset($event);
        }
        $customer['recent_events'] = $events;

        return $customer;
    }

    /**
     * Upsert a customer from the API: resolve/create identity, then apply CRM
     * fields, email, extra aliases and custom-field values. Returns the
     * terminal customer_id.
     *
     * @param array<string, mixed> $payload customer_id OR customer_ref
     *        (+customer_ref_type); optional CRM columns, email, aliases
     *        (list of {type, value}), custom_fields (map key => value).
     * @param (callable(int): void)|null $also run last, in the transaction, with the customer's id
     */
    public function upsert(int $userId, array $payload, ?callable $also = null): int
    {
        $now = time();

        // ONE transaction end to end: a payload rejected part-way through —
        // invalid email, unknown custom field, alias conflict — must roll a
        // freshly created customer/alias back with it instead of leaving a
        // committed partial record. Connection::transaction() refuses to
        // nest, so every step below runs in this one.
        return Connection::retryLockErrors(fn (): int => $this->conn->transaction(function () use ($userId, $payload, $now, $also): int {
            $customerId = $this->resolveTarget($userId, $payload, $now);

            $this->applyCrmFields($userId, $customerId, $payload, $now);
            $this->syncCompanyLink($userId, $customerId, $payload, $now);

            if (isset($payload['aliases'])) {
                if (!is_array($payload['aliases'])) {
                    throw new LtvInputException('aliases', 'aliases must be an array of {type, value}');
                }
                foreach ($payload['aliases'] as $index => $alias) {
                    if (!is_array($alias) || trim((string) ($alias['value'] ?? '')) === '') {
                        throw new LtvInputException("aliases.{$index}.value", 'Each alias requires a non-empty value');
                    }
                    try {
                        $owner = $this->customers->addAlias(
                            $userId,
                            $customerId,
                            (string) ($alias['type'] ?? 'custom'),
                            (string) $alias['value'],
                            $now
                        );
                    } catch (LtvInputException $e) {
                        // The alias's field, at its place in the body.
                        throw new LtvInputException("aliases.{$index}." . $e->field, $e->getMessage());
                    }
                    if ($owner !== $customerId) {
                        // First-writer-wins: surfacing beats silent re-pointing.
                        throw new LtvInputException(
                            "aliases.{$index}.value",
                            'Alias "' . $alias['value'] . '" already belongs to customer ' . $owner
                                . '; use POST /ltv/customers/' . $customerId . '/merge to combine records',
                            'Already mapped to customer ' . $owner
                        );
                    }
                }
            }

            $this->applyCustomFields($userId, $customerId, $payload, $now);
            if ($also !== null) {
                $also($customerId);
            }

            return $customerId;
        }), timeoutTries: 1);
    }

    /**
     * Merge source into target: repoint aliases, ledger events, conversions,
     * click links, subscriptions and custom-field values; set the merge
     * pointer; reconcile the target's rollups from the ledger. One
     * transaction.
     *
     * @param (callable(): void)|null $also run last, in the transaction
     */
    public function merge(int $userId, int $sourceId, int $targetId, ?callable $also = null): void
    {
        if ($sourceId === $targetId) {
            throw new LtvInputException('source_customer_id', 'Cannot merge a customer into itself');
        }
        if (!$this->customers->customerBelongsToUser($targetId, $userId)) {
            throw new RecordNotFoundException('Customer not found');
        }
        if (!$this->customers->customerBelongsToUser($sourceId, $userId)) {
            throw new LtvInputException(
                'source_customer_id',
                'source_customer_id ' . $sourceId . ' not found for this account',
                'No such customer in this account (see `p202 ltv customers`)',
                missingRecord: true
            );
        }
        $terminalTarget = $this->customers->followMergePointer($targetId);
        if ($terminalTarget === $sourceId) {
            throw new LtvInputException(
                'source_customer_id',
                'Target already merges into source; merge the other way around'
            );
        }

        $now = time();
        $this->conn->transaction(function () use ($userId, $sourceId, $targetId, $terminalTarget, $now, $also): void {
            // Lock every involved customer row in ascending id order and
            // re-validate: two concurrent merges of the same pair (either
            // direction) would otherwise both pass the prechecks above and
            // mark each side as merged into the other — a pointer cycle that
            // removes both customers from every report.
            $lockIds = array_values(array_unique([$sourceId, $targetId, $terminalTarget]));
            sort($lockIds);
            $placeholders = implode(', ', array_fill(0, count($lockIds), '?'));
            $lockStmt = $this->conn->prepareWrite(
                "SELECT customer_id, merged_into_customer_id FROM 202_customers
                 WHERE customer_id IN ({$placeholders}) AND user_id = ?
                 ORDER BY customer_id FOR UPDATE"
            );
            $this->conn->bind($lockStmt, str_repeat('i', count($lockIds)) . 'i', array_merge($lockIds, [$userId]));
            $locked = [];
            foreach ($this->conn->fetchAll($lockStmt) as $row) {
                $locked[(int) $row['customer_id']] = $row;
            }
            if (!isset($locked[$sourceId], $locked[$terminalTarget])) {
                throw new LtvConflictException(
                    'A customer of this merge was removed by a concurrent request; nothing was merged'
                );
            }
            if ($locked[$sourceId]['merged_into_customer_id'] !== null) {
                throw new LtvConflictException('Source customer was already merged by a concurrent request');
            }
            if ($locked[$terminalTarget]['merged_into_customer_id'] !== null) {
                throw new LtvConflictException('Target customer was merged concurrently; retry the merge');
            }

            // Custom-field values first: target's existing value wins on
            // conflict (UNIQUE customer_id+field_id), source leftovers dropped.
            $stmt = $this->conn->prepareWrite(
                'UPDATE IGNORE 202_customer_field_values SET customer_id = ? WHERE customer_id = ? AND user_id = ?'
            );
            $this->conn->bind($stmt, 'iii', [$terminalTarget, $sourceId, $userId]);
            $this->conn->executeUpdate($stmt);
            $stmt = $this->conn->prepareWrite(
                'DELETE FROM 202_customer_field_values WHERE customer_id = ? AND user_id = ?'
            );
            $this->conn->bind($stmt, 'ii', [$sourceId, $userId]);
            $this->conn->executeUpdate($stmt);

            // Aliases are UNIQUE per (user, type, hash) across customers, so a
            // plain repoint cannot collide.
            foreach ([
                ['202_customer_aliases', 'customer_id', true],
                ['202_revenue_events', 'customer_id', true],
                ['202_conversion_logs', 'customer_id', true],
                ['202_subscriptions', 'customer_id', true],
                ['202_engagement_events', 'customer_id', true],
                ['202_offer_exposures', 'customer_id', true],
                ['202_offer_decisions', 'customer_id', true],
                ['202_personalization_tokens', 'customer_id', true],
                ['202_clicks_tracking', 'customer_id', false],
            ] as [$table, $column, $hasUserId]) {
                $sql = "UPDATE {$table} SET {$column} = ? WHERE {$column} = ?" . ($hasUserId ? ' AND user_id = ?' : '');
                $stmt = $this->conn->prepareWrite($sql);
                if ($hasUserId) {
                    $this->conn->bind($stmt, 'iii', [$terminalTarget, $sourceId, $userId]);
                } else {
                    $this->conn->bind($stmt, 'ii', [$terminalTarget, $sourceId]);
                }
                $this->conn->executeUpdate($stmt);
            }

            // Combine colliding delivery totals before moving the remaining
            // rows. Keep the earliest conversion and the latest attribution.
            $stmt = $this->conn->prepareWrite(
                'UPDATE 202_offer_recommendations t
                 JOIN 202_offer_recommendations s ON s.user_id = t.user_id
                    AND s.campaign_id = t.campaign_id AND s.surface = t.surface
                 SET t.times_shown = t.times_shown + s.times_shown,
                     t.basis = IF(s.last_shown_at > t.last_shown_at, s.basis, t.basis),
                     t.policy = IF(s.last_shown_at > t.last_shown_at, s.policy, t.policy),
                     t.first_shown_at = LEAST(t.first_shown_at, s.first_shown_at),
                     t.last_shown_at = GREATEST(t.last_shown_at, s.last_shown_at),
                     t.converted_at = COALESCE(LEAST(t.converted_at, s.converted_at), t.converted_at, s.converted_at)
                 WHERE t.user_id = ? AND t.customer_id = ? AND s.customer_id = ?'
            );
            $this->conn->bind($stmt, 'iii', [$userId, $terminalTarget, $sourceId]);
            $this->conn->executeUpdate($stmt);

            $stmt = $this->conn->prepareWrite(
                'UPDATE IGNORE 202_offer_recommendations SET customer_id = ? WHERE customer_id = ? AND user_id = ?'
            );
            $this->conn->bind($stmt, 'iii', [$terminalTarget, $sourceId, $userId]);
            $this->conn->executeUpdate($stmt);

            $stmt = $this->conn->prepareWrite(
                'DELETE FROM 202_offer_recommendations WHERE customer_id = ? AND user_id = ?'
            );
            $this->conn->bind($stmt, 'ii', [$sourceId, $userId]);
            $this->conn->executeUpdate($stmt);

            // The target absorbs the source's acquisition and recency BEFORE
            // the source is zeroed: the merged revenue must attribute to the
            // EARLIEST acquisition click/time (breakdowns and cohorts key on
            // it) and the freshest last_activity_time (reconcile dirty window
            // and the customer list sort key). Assignment order matters —
            // first_click_id's CASE reads first_seen_time, so it must be
            // assigned first (MySQL applies SET left to right).
            $stmt = $this->conn->prepareWrite(
                'UPDATE 202_customers t
                 JOIN 202_customers s ON s.customer_id = ? AND s.user_id = t.user_id
                 SET t.first_click_id = CASE
                         WHEN t.first_click_id IS NULL THEN s.first_click_id
                         WHEN s.first_click_id IS NOT NULL
                              AND s.first_seen_time > 0
                              AND (t.first_seen_time = 0 OR s.first_seen_time < t.first_seen_time)
                         THEN s.first_click_id
                         ELSE t.first_click_id END,
                     t.first_seen_time = CASE
                         WHEN s.first_seen_time > 0
                              AND (t.first_seen_time = 0 OR s.first_seen_time < t.first_seen_time)
                         THEN s.first_seen_time
                         ELSE t.first_seen_time END,
                     t.last_activity_time = GREATEST(t.last_activity_time, s.last_activity_time),
                     t.updated_at = ?
                 WHERE t.customer_id = ? AND t.user_id = ?'
            );
            $this->conn->bind($stmt, 'iiii', [$sourceId, $now, $terminalTarget, $userId]);
            $this->conn->executeUpdate($stmt);

            // Mark the source as merged (terminal pointer), zero its cache and
            // detach it from its company — merged rows are excluded from every
            // report, so a lingering company_id would only block company
            // deletion while being invisible in the rollups.
            $stmt = $this->conn->prepareWrite(
                "UPDATE 202_customers
                 SET merged_into_customer_id = ?, status = 'merged',
                     company = NULL, company_id = NULL,
                     order_count = 0, total_revenue = 0, refunded_amount = 0,
                     active_subscription_count = 0, mrr = 0, updated_at = ?
                 WHERE customer_id = ? AND user_id = ?"
            );
            $this->conn->bind($stmt, 'iiii', [$terminalTarget, $now, $sourceId, $userId]);
            $this->conn->executeUpdate($stmt);

            // Re-point any customers that previously merged into the source so
            // the pointer stays terminal (depth 1).
            $stmt = $this->conn->prepareWrite(
                'UPDATE 202_customers SET merged_into_customer_id = ?, updated_at = ?
                 WHERE merged_into_customer_id = ? AND user_id = ?'
            );
            $this->conn->bind($stmt, 'iiii', [$terminalTarget, $now, $sourceId, $userId]);
            $this->conn->executeUpdate($stmt);

            $this->reconcileCustomer($userId, $terminalTarget, $now);
            if ($also !== null) {
                $also();
            }
        });
    }

    /**
     * Erasure (GDPR-shaped): remove CRM fields, aliases and custom-field
     * values; anonymize the record. Ledger amounts are kept for revenue
     * integrity — they no longer reference any personal data.
     *
     * @param (callable(): void)|null $also run last, in the transaction
     */
    public function erase(int $userId, int $customerId, ?callable $also = null): void
    {
        if (!$this->customers->customerBelongsToUser($customerId, $userId)) {
            throw new RecordNotFoundException('Customer not found for this account');
        }

        $now = time();
        $this->conn->transaction(function () use ($userId, $customerId, $now, $also): void {
            // Take the same customer lock as delivery before clearing the
            // decisions, so an in-flight assignment cannot survive erasure.
            $customer = $this->conn->prepareWrite(
                'SELECT customer_id FROM 202_customers WHERE user_id = ? AND customer_id = ? FOR UPDATE'
            );
            $this->conn->bind($customer, 'ii', [$userId, $customerId]);
            if ($this->conn->fetchOne($customer) === null) {
                throw new RecordNotFoundException('Customer not found for this account');
            }

            // The identity graph links clicks by a keyed hash of the same
            // aliases, so it is reached before they go.
            $this->eraseIdentitySignals($userId, $customerId);
            \Prosper202\Conversion\ContactHashes::forget($this->conn, $userId, 'customer_id', [$customerId]);

            // Aliases, personalization tokens (sealed PII snapshots) and
            // custom-field values go outright; see ERASED_TABLES.
            foreach (self::ERASED_TABLES as $table) {
                $stmt = $this->conn->prepareWrite(
                    "DELETE FROM {$table} WHERE customer_id = ? AND user_id = ?"
                );
                $this->conn->bind($stmt, 'ii', [$customerId, $userId]);
                $this->conn->executeUpdate($stmt);
            }

            $stmt = $this->conn->prepareWrite(
                "UPDATE 202_customers
                 SET primary_ref = CONCAT('erased:', customer_id),
                     first_name = NULL, last_name = NULL, email = NULL, email_hash = NULL,
                     phone = NULL, company = NULL, company_id = NULL, address_line1 = NULL, address_line2 = NULL,
                     city = NULL, region = NULL, postal_code = NULL, country = NULL,
                     status = 'anonymized', updated_at = ?
                 WHERE customer_id = ? AND user_id = ?"
            );
            $this->conn->bind($stmt, 'iii', [$now, $customerId, $userId]);
            $this->conn->executeUpdate($stmt);
            if ($also !== null) {
                $also();
            }
        });
    }

    /**
     * What erase() would do to one customer, without doing it: per table,
     * how many of the customer's rows it deletes (ERASED_TABLES) and how
     * many it keeps (KEPT_TABLES). Read-only; the caller has already
     * checked the customer belongs to the account.
     *
     * @return list<array{resource: string, action: string, count: int}>
     */
    public function erasurePreview(int $userId, int $customerId): array
    {
        $cascade = [];
        foreach ([[self::ERASED_TABLES, 'delete'], [self::KEPT_TABLES, 'kept']] as [$tables, $action]) {
            foreach ($tables as $resource => $table) {
                $stmt = $this->conn->prepareRead(
                    "SELECT COUNT(*) AS c FROM {$table} WHERE customer_id = ? AND user_id = ?"
                );
                $this->conn->bind($stmt, 'ii', [$customerId, $userId]);
                $row = $this->conn->fetchOne($stmt);
                if ($row === null) {
                    // COUNT(*) always yields a row; none means the read
                    // failed, and a preview must not report it as zero.
                    throw new QueryException('COUNT(*) over ' . $table . ' returned no row');
                }
                $cascade[] = ['resource' => $resource, 'action' => $action, 'count' => (int) $row['c']];
            }
        }

        return $cascade;
    }

    /**
     * Remove the identity graph's record of an erased customer's ids.
     *
     * A customer id reaches the graph as a CUSTOMER signal whose value is the
     * alias in its canonical "type:value" form (CustomerId), stored only as
     * the account's keyed hash of it. Each alias is hashed the same way and
     * its signal row and the observations that name it are deleted and the
     * merges it caused lose the hash, so the id no longer maps to a visitor key and no later
     * click can join the erased customer's journeys through it. The visitor
     * keys the signal once merged stay merged: they are pseudonymous click
     * links that carry nothing of the customer.
     *
     * An account whose identity keys were never minted has no signals to
     * reach; the keys are read, never minted here.
     */
    private function eraseIdentitySignals(int $userId, int $customerId): void
    {
        $keys = new IdentityKeys($this->conn);
        $stmt = $this->conn->prepareWrite(
            'SELECT alias_type, alias_value FROM 202_customer_aliases WHERE customer_id = ? AND user_id = ?'
        );
        $this->conn->bind($stmt, 'ii', [$customerId, $userId]);
        $type = SignalType::CUSTOMER->value;
        foreach ($this->conn->fetchAll($stmt) as $alias) {
            $canonical = CustomerId::canonical((string) $alias['alias_value'], (string) $alias['alias_type']);
            if ($canonical === null) {
                continue;
            }
            foreach ($keys->hashesIfAny($userId, new IdentitySignal(SignalType::CUSTOMER, $canonical)) as $hash) {
                $stmt = $this->conn->prepareWrite(
                    'DELETE FROM 202_identity_signals WHERE user_id = ? AND signal_type = ? AND signal_hash = ?'
                );
                $this->conn->bind($stmt, 'iss', [$userId, $type, $hash]);
                $this->conn->executeUpdate($stmt);

                // Observations carry no account column; the hash is keyed by
                // this account's secret, so no other account's row shares it.
                $stmt = $this->conn->prepareWrite(
                    'DELETE FROM 202_identity_observations WHERE signal_type = ? AND signal_hash = ?'
                );
                $this->conn->bind($stmt, 'ss', [$type, $hash]);
                $this->conn->executeUpdate($stmt);

                // A merge row is the worker's to-do list (requeued_at IS NULL
                // re-queues the conversions it moved), so it stays; only the
                // hash that names the customer goes, replaced by a marker no
                // HMAC can equal.
                $stmt = $this->conn->prepareWrite(
                    "UPDATE 202_identity_merges SET signal_hash = 'erased'
                     WHERE user_id = ? AND signal_type = ? AND signal_hash = ?"
                );
                $this->conn->bind($stmt, 'iss', [$userId, $type, $hash]);
                $this->conn->executeUpdate($stmt);
            }
        }
    }

    /**
     * Recompute one customer's cached rollups from the ledger and
     * subscriptions (same definitions as the ltv_maintenance sweep). Voids
     * of non-order events carry a 'void-nc:%' external_ref, so only voids of
     * real orders subtract from the order count here.
     */
    public function reconcileCustomer(int $userId, int $customerId, int $now): void
    {
        $stmt = $this->conn->prepareWrite(
            "UPDATE 202_customers c
             LEFT JOIN (
                SELECT customer_id,
                    SUM(amount) AS revenue,
                    SUM(CASE WHEN event_type IN ('refund','chargeback') THEN -amount ELSE 0 END) AS refunded,
                    SUM(CASE WHEN event_type IN ('purchase','renewal','one_time') THEN 1
                             WHEN event_type = 'adjustment' AND external_ref LIKE 'void:%' THEN -1
                             ELSE 0 END) AS orders
                FROM 202_revenue_events WHERE customer_id = ? GROUP BY customer_id
             ) e ON e.customer_id = c.customer_id
             LEFT JOIN (
                SELECT customer_id,
                    SUM(CASE WHEN status = 'active' THEN mrr ELSE 0 END) AS mrr,
                    SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) AS active_subs
                FROM 202_subscriptions WHERE customer_id = ? GROUP BY customer_id
             ) s ON s.customer_id = c.customer_id
             SET c.order_count = GREATEST(0, COALESCE(e.orders, 0)),
                 c.total_revenue = COALESCE(e.revenue, 0),
                 c.refunded_amount = GREATEST(0, COALESCE(e.refunded, 0)),
                 c.mrr = COALESCE(s.mrr, 0),
                 c.active_subscription_count = COALESCE(s.active_subs, 0),
                 c.updated_at = ?
             WHERE c.customer_id = ? AND c.user_id = ?"
        );
        $this->conn->bind($stmt, 'iiiii', [$customerId, $customerId, $now, $customerId, $userId]);
        $this->conn->executeUpdate($stmt);
    }

    /**
     * The customer an upsert body names, created when it is new, inside
     * upsert()'s transaction.
     *
     * @param array<string, mixed> $payload
     */
    private function resolveTarget(int $userId, array $payload, int $now): int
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
                'customer_id or customer_ref is required',
                'Identify the customer: your id for them (customer_ref), or customer_id'
            );
        }
        $refType = isset($payload['customer_ref_type']) ? (string) $payload['customer_ref_type'] : 'custom';
        $crm = [];
        foreach (array_merge(self::CRM_COLUMNS, ['email']) as $column) {
            if (isset($payload[$column])) {
                $crm[$column] = $payload[$column];
            }
        }

        // stampCompany: false — upsert() runs syncCompanyLink right after,
        // which performs the same attachment once.
        $resolve = fn (): int => $this->customers->resolveOrCreateByAlias($userId, $refType, $ref, $crm, null, $now, false);

        return $this->conn->joinTransaction($resolve);
    }

    /**
     * Apply any CRM columns present in the payload (explicit-null clears a
     * column; absent keys are untouched).
     *
     * @param array<string, mixed> $payload
     */
    private function applyCrmFields(int $userId, int $customerId, array $payload, int $now): void
    {
        $sets = [];
        $types = '';
        $binds = [];

        foreach (self::CRM_COLUMNS as $column) {
            if (!array_key_exists($column, $payload)) {
                continue;
            }
            if ($column === 'company') {
                // The company string is owned by syncCompanyLink: it writes
                // the entity's canonical name on attach and the '' detach
                // marker on clear. Writing it here would clobber the marker
                // on every save that carries an empty company field.
                continue;
            }
            $value = $payload[$column];
            $sets[] = "{$column} = ?";
            $types .= 's';
            $binds[] = $value !== null && trim((string) $value) !== '' ? trim((string) $value) : null;
        }

        if (array_key_exists('email', $payload)) {
            $email = $payload['email'] !== null ? trim((string) $payload['email']) : '';
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                throw new LtvInputException('email', 'email is not a valid address');
            }
            $sets[] = 'email = ?';
            $types .= 's';
            $binds[] = $email !== '' ? $email : null;
            $sets[] = 'email_hash = ?';
            $types .= 's';
            $binds[] = $email !== '' ? hash('sha256', strtolower($email), true) : null;
        }

        if ($sets === []) {
            return;
        }

        $sets[] = 'updated_at = ?';
        $types .= 'i';
        $binds[] = $now;
        $types .= 'ii';
        $binds[] = $customerId;
        $binds[] = $userId;

        $stmt = $this->conn->prepareWrite(
            'UPDATE 202_customers SET ' . implode(', ', $sets) . ' WHERE customer_id = ? AND user_id = ?'
        );
        $this->conn->bind($stmt, $types, $binds);
        $this->conn->executeUpdate($stmt);
    }

    /**
     * Keep the company entity attachment in step with the CRM write. This
     * method OWNS the customers.company column (applyCrmFields skips it):
     *  - a non-empty company name attaches via the shared
     *    MysqlCompanyRepository::attachCustomer() — company_id plus the
     *    entity's canonical name are stamped together;
     *  - an emptied company detaches; the '' "detached" marker is written
     *    ONLY when the customer was actually attached (a true detach), so a
     *    routine save with a blank company field on a never-attached
     *    customer does not silently opt them out of future auto-attach;
     *  - a payload with an email but no company key auto-attaches by email
     *    domain — only when company is strictly NULL (never attached, never
     *    detached).
     *
     * @param array<string, mixed> $payload
     */
    private function syncCompanyLink(int $userId, int $customerId, array $payload, int $now): void
    {
        $companies = new MysqlCompanyRepository($this->conn);

        if (array_key_exists('company', $payload)) {
            $name = $payload['company'] !== null
                ? MysqlCompanyRepository::canonicalName((string) $payload['company'])
                : '';
            if ($name !== '') {
                $companies->attachCustomer($userId, $customerId, $name, '', $now);
                return;
            }

            // Detach. The IF keeps the marker semantics honest: only a
            // pristine row (no company_id AND no string) keeps NULL and
            // stays auto-attach eligible; everything else — attached,
            // unstamped ingest string awaiting the linking sweep, or an
            // existing marker — becomes/stays '' so the operator's clear is
            // never silently reversed by the sweep or domain auto-attach.
            $stmt = $this->conn->prepareWrite(
                "UPDATE 202_customers
                 SET company = IF(company_id IS NULL AND company IS NULL, NULL, ''),
                     company_id = NULL, updated_at = ?
                 WHERE customer_id = ? AND user_id = ?"
            );
            $this->conn->bind($stmt, 'iii', [$now, $customerId, $userId]);
            $this->conn->executeUpdate($stmt);
            return;
        }

        // No company in the payload: try domain auto-attach when an email is
        // present and the customer has never been attached (or detached).
        $email = isset($payload['email']) ? trim((string) $payload['email']) : '';
        if ($email === '') {
            return;
        }
        $companies->attachCustomer($userId, $customerId, '', $email, $now);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function applyCustomFields(int $userId, int $customerId, array $payload, int $now): void
    {
        $customFields = null;
        if (isset($payload['custom_fields'])) {
            if (!is_array($payload['custom_fields'])) {
                throw new LtvInputException('custom_fields', 'custom_fields must be an object of field_key => value');
            }
            $customFields = $payload['custom_fields'];
        }

        // Required fields are enforced on EVERY save, not just create: without
        // this, a save that omits custom_fields (or clears one to blank) could
        // leave a Required field empty, making the setting unreliable for
        // segmentation and personalization.
        $required = array_values(array_filter(
            $this->fields->list($userId),
            static fn (array $f): bool => !empty($f['is_required'])
        ));

        if ($customFields !== null) {
            foreach ($customFields as $key => $value) {
                $field = $this->fields->findByKey($userId, (string) $key);
                if ($field === null) {
                    throw new LtvInputException(
                        'custom_fields.' . $key,
                        'Unknown custom field "' . $key . '"; define it first via POST /ltv/fields',
                        'No such field: `p202 ltv fields list` lists them, POST /ltv/fields defines one'
                    );
                }
                // setValue() deletes blank values, so a blank on a required
                // field would silently clear it — reject before that happens.
                if (!empty($field['is_required'])
                    && ($value === null || (is_string($value) && trim($value) === ''))) {
                    throw new LtvInputException(
                        'custom_fields.' . $key,
                        'Custom field "' . (string) $field['field_key'] . '" is required and cannot be cleared'
                    );
                }
                try {
                    $this->fields->setValue($userId, $customerId, $field, $value, $now);
                } catch (LtvInputException $e) {
                    // The value's place in the body.
                    throw new LtvInputException('custom_fields.' . $key, $e->getMessage());
                }
            }
        }

        if ($required === []) {
            return;
        }

        // Every required field must now hold a value — one just written above
        // or one already stored on the customer. Read AFTER applying so a
        // required field supplied in THIS save satisfies the check, and a
        // partial update that doesn't touch already-populated required fields
        // still passes.
        $stored = $this->fields->fieldIdsWithValue($userId, $customerId);
        foreach ($required as $field) {
            if (!in_array((int) $field['field_id'], $stored, true)) {
                throw new LtvInputException(
                    'custom_fields.' . (string) $field['field_key'],
                    'Custom field "' . (string) $field['field_key']
                        . '" is required; supply it in custom_fields'
                );
            }
        }
    }
}
