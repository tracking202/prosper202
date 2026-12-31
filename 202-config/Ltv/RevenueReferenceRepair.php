<?php

declare(strict_types=1);

namespace Prosper202\Ltv;

use Prosper202\Conversion\Ledger\Amount;
use Prosper202\Database\Connection;

/**
 * Fill the transaction_id or external_ref a ledger event was recorded
 * without, and list the events that lack one. A held reconciliation row
 * ("possible prior event without a transaction ID") is the usual reason to:
 * once the event names its payment, RevenueReconciliation matches it.
 *
 * Only an empty reference is written, once, with a 202_revenue_reference_repairs
 * row saying what it was checked against and why. The amount, date, customer,
 * totals, subscription and conversion are not touched, and no webhook is queued.
 */
final class RevenueReferenceRepair
{
    private const string TABLE = '202_revenue_reference_repairs';

    /** What the caller states about the event; each must be what is stored. */
    public const array VERIFIED = ['customer_id', 'idempotency_key', 'event_type', 'amount', 'currency', 'occurred_at'];

    private const string PAID = "re.event_type IN ('purchase', 'one_time', 'renewal')";

    /** A payment or refund that names no transaction, and money sent back that names no payment. */
    private const string NO_TRANSACTION = "(re.amount <> 0 AND re.event_type <> 'adjustment' AND COALESCE(re.transaction_id, '') = '')";
    private const string NO_PAYMENT = "(re.amount < 0 AND NOT " . self::PAID . " AND COALESCE(re.external_ref, '') = '')";

    private const string COLUMNS = 're.event_id, re.customer_id, re.event_type, re.amount, re.currency, re.occurred_at,
        re.source, re.conv_id, re.subscription_id, re.external_ref, re.transaction_id, re.idempotency_key, re.created_at, '
        . self::NO_TRANSACTION . ' AS no_transaction, ' . self::NO_PAYMENT . ' AS no_payment';

    private readonly MysqlCustomerRepository $customers;

    public function __construct(private readonly Connection $conn, private readonly int $user)
    {
        $this->customers = new MysqlCustomerRepository($conn);
    }

    /**
     * @param list<int|string> $values
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql, string $types, array $values): array
    {
        $stmt = $this->conn->prepareWrite($sql);
        $this->conn->bind($stmt, 'i' . $types, [$this->user, ...$values]);

        return $this->conn->fetchAll($stmt);
    }

    /**
     * Events missing a reference, by event id. Whether the totals agree is
     * not asked: an event without its reference counts in them all the same.
     *
     * @return array{events: list<array<string, mixed>>, next_after: ?int}
     */
    public function missing(int $after, int $limit, ?int $customer, ?string $source): array
    {
        $where = '';
        $types = 'i';
        $values = [$after];
        if ($customer !== null) {
            $where .= ' AND re.customer_id = ?';
            $types .= 'i';
            $values[] = $customer;
        }
        if ($source !== null) {
            $where .= ' AND re.source = ?';
            $types .= 's';
            $values[] = $source;
        }
        $rows = $this->rows(
            'SELECT ' . self::COLUMNS . ' FROM 202_revenue_events re WHERE re.user_id = ? AND re.event_id > ?' . $where
                . ' AND (' . self::NO_TRANSACTION . ' OR ' . self::NO_PAYMENT . ') ORDER BY re.event_id LIMIT ?',
            $types . 'i',
            [...$values, $limit + 1]
        );
        $next = null;
        if (count($rows) > $limit) {
            array_pop($rows);
            $next = (int) $rows[$limit - 1]['event_id'];
        }

        return ['events' => array_map(self::present(...), $rows), 'next_after' => $next];
    }

    /**
     * One event as it stands, with the repairs made to it.
     *
     * @return array{event: array<string, mixed>, repairs: list<array<string, mixed>>}
     */
    public function show(int $eventId): array
    {
        $repairs = array_map(static function (array $row): array {
            $row['verified'] = json_decode((string) $row['verified'], true, 8, JSON_THROW_ON_ERROR);

            return $row;
        }, $this->rows(
            'SELECT repair_id, transaction_id, external_ref, verified, reason, created_at FROM ' . self::TABLE
                . ' WHERE user_id = ? AND event_id = ? ORDER BY repair_id',
            'i',
            [$eventId]
        ));

        return ['event' => self::present($this->event($eventId, false)), 'repairs' => $repairs];
    }

    /**
     * @param array<string, mixed> $stated VERIFIED as the caller read them; an event with no idempotency key states null
     * @param array{transaction_id?: string, external_ref?: string} $references
     * @return array{status: string, filled: array<string, string>, repair_id: ?int, event: array<string, mixed>}
     */
    public function fill(int $eventId, array $stated, array $references, string $reason, bool $dryRun): array
    {
        foreach ($references as $field => $value) {
            self::assertReference($field, $value);
        }
        $write = fn (): array => $this->conn->transaction(
            fn (): array => $this->fillLocked($eventId, $stated, $references, $reason, $dryRun)
        );
        try {
            return $write();
        } catch (\Throwable $e) {
            // Two repairs naming one reference can deadlock on its index gap; the second then sees the first's.
            if (!Connection::isMysqlError($e, 1213, 'Deadlock found')) {
                throw $e;
            }

            return $write();
        }
    }

    /**
     * @param array<string, mixed> $stated
     * @param array{transaction_id?: string, external_ref?: string} $references
     * @return array{status: string, filled: array<string, string>, repair_id: ?int, event: array<string, mixed>}
     */
    private function fillLocked(int $eventId, array $stated, array $references, string $reason, bool $dryRun): array
    {
        // The customer before the event, as a merge and a reconciliation lock them.
        $this->rows(
            'SELECT customer_id FROM 202_customers WHERE user_id = ? AND customer_id = ? FOR UPDATE',
            'i',
            [(int) $stated['customer_id']]
        );
        $event = $this->event($eventId, true);
        $this->assertVerified($event, $stated);
        $held = self::unrepairable($event);
        if ($held !== null) {
            throw new LtvConflictException('Revenue event ' . $eventId . ' ' . $held . ' Nothing was changed.');
        }

        $filled = [];
        foreach ($references as $field => $value) {
            $stored = (string) ($event[$field] ?? '');
            if ($stored === $value) {
                continue;
            }
            if (trim($stored) !== '') {
                throw new LtvConflictException('Revenue event ' . $eventId . ' already has ' . $field . ' "' . $stored
                    . '", not "' . $value . '". A recorded reference is never replaced. Nothing was changed.');
            }
            $filled[$field] = $value;
        }
        if (isset($filled['transaction_id'])) {
            $this->assertUnused($event, $filled['transaction_id']);
        }
        if (isset($filled['external_ref']) && Amount::toUnits($event['amount']) < 0) {
            $this->assertNamesItsPayment($event, $filled['external_ref'], $references['transaction_id'] ?? null);
        }
        if ($filled === [] || $dryRun) {
            return [
                'status' => $filled === [] ? 'unchanged' : 'would_fill', 'filled' => $filled, 'repair_id' => null,
                'event' => self::present($event),
            ];
        }

        $now = time();
        $stmt = $this->conn->prepareWrite(
            "UPDATE 202_revenue_events SET transaction_id = COALESCE(NULLIF(transaction_id, ''), ?),
                    external_ref = COALESCE(NULLIF(external_ref, ''), ?)
             WHERE user_id = ? AND event_id = ?"
        );
        $this->conn->bind($stmt, 'ssii', [$filled['transaction_id'] ?? null, $filled['external_ref'] ?? null, $this->user, $eventId]);
        if ($this->conn->executeUpdate($stmt) !== 1) {
            throw new \RuntimeException('Revenue event ' . $eventId . ' was locked to be filled and was not');
        }
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO ' . self::TABLE . ' (user_id, event_id, transaction_id, external_ref, verified, reason, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $verified = json_encode(
            array_intersect_key(self::present($event), array_flip(self::VERIFIED)),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION
        );
        $this->conn->bind($stmt, 'iissssi', [
            $this->user, $eventId, $filled['transaction_id'] ?? null, $filled['external_ref'] ?? null, $verified, $reason, $now,
        ]);
        $repairId = $this->conn->executeInsert($stmt);
        $this->customers->stampCustomer($this->user, (int) $event['customer_id'], $now);

        return [
            'status' => 'filled', 'filled' => $filled, 'repair_id' => $repairId,
            'event' => self::present($this->event($eventId, true)),
        ];
    }

    /** @return array<string, mixed> */
    private function event(int $eventId, bool $lock): array
    {
        $rows = $this->rows(
            'SELECT ' . self::COLUMNS . ' FROM 202_revenue_events re WHERE re.user_id = ? AND re.event_id = ?'
                . ($lock ? ' FOR UPDATE' : ''),
            'i',
            [$eventId]
        );

        return $rows[0] ?? throw new RecordNotFoundException('Revenue event not found: ' . $eventId);
    }

    /**
     * @param array<string, mixed> $event
     * @param array<string, mixed> $stated
     */
    private function assertVerified(array $event, array $stated): void
    {
        $differs = [];
        foreach (self::VERIFIED as $field) {
            $same = match ($field) {
                'amount' => Amount::toUnits($event['amount']) === Amount::toUnits($stated['amount']),
                'customer_id', 'occurred_at' => (int) $event[$field] === (int) $stated[$field],
                'idempotency_key' => $event[$field] === ($stated[$field] ?? null),
                default => (string) $event[$field] === (string) $stated[$field],
            };
            if (!$same) {
                $differs[] = $field;
            }
        }
        if ($differs !== []) {
            throw new LtvConflictException('Revenue event ' . $event['event_id'] . ' is not the one described: '
                . implode(', ', $differs) . (count($differs) === 1 ? ' differs' : ' differ')
                . '. Read the event again and check it is the right one. Nothing was changed.');
        }
    }

    /**
     * Another event with this reference is the same payment recorded twice, or
     * another payment: a person decides which. The keys are the ones
     * RevenueReconciliation looks a payment up by.
     *
     * @param array<string, mixed> $event
     */
    private function assertUnused(array $event, string $transaction): void
    {
        $id = (int) $event['event_id'];
        $own = 'SELECT event_id FROM 202_revenue_events WHERE user_id = ? AND event_id <> ? AND ';
        foreach ([
            $this->rows($own . 'transaction_id = ? AND transaction_id = BINARY ? LIMIT 1 FOR UPDATE', 'iss', [$id, $transaction, $transaction]),
            $this->rows($own . 'idempotency_key = ? LIMIT 1 FOR UPDATE', 'is', [$id, $transaction]),
            $this->rows(
                $own . "customer_id = ? AND source = 'subscription' AND COALESCE(transaction_id, '') = ''
                    AND (idempotency_key = BINARY CONCAT('sub:', subscription_id, ':', event_type, ':key:', ?)
                      OR idempotency_key = BINARY CONCAT('sub:', subscription_id, ':', event_type, ':keyh:', ?))
                    LIMIT 1 FOR UPDATE",
                'iiss',
                [$id, (int) $event['customer_id'], $transaction, hash('sha256', $transaction)]
            ),
        ] as $found) {
            if ($found !== []) {
                throw new LtvConflictException('transaction_id "' . $transaction . '" already names revenue event '
                    . $found[0]['event_id'] . '. Nothing was changed.');
            }
        }
    }

    /**
     * On money sent back, external_ref is the payment it came from: a void of
     * that sale and a reconciliation both subtract by it.
     *
     * @param array<string, mixed> $event
     */
    private function assertNamesItsPayment(array $event, string $payment, ?string $transaction): void
    {
        $paid = $this->rows(
            'SELECT re.event_id, re.customer_id, re.currency, re.occurred_at, re.amount, re.subscription_id,
                    ' . RevenueEventSql::NOT_VOIDED . ' AS live
             FROM 202_revenue_events re
             WHERE re.user_id = ? AND re.transaction_id = ? AND re.transaction_id = BINARY ? AND ' . self::PAID . "
               AND COALESCE(re.idempotency_key, '') NOT LIKE 'reinstate:conv:%'
             LIMIT 2 FOR UPDATE",
            'ss',
            [$payment, $payment]
        );
        $refuse = static fn (string $why): LtvConflictException => new LtvConflictException(
            'external_ref "' . $payment . '" ' . $why . ' Nothing was changed.'
        );
        if ($payment === ($transaction ?? $event['transaction_id'])) {
            throw $refuse('is this event\'s own transaction_id; it must name the payment the money came from.');
        }
        if (count($paid) !== 1) {
            throw $refuse($paid === []
                ? 'is the transaction_id of no payment. Fill the payment\'s transaction_id first.'
                : 'is the transaction_id of more than one payment.');
        }
        $sale = $paid[0];
        if (
            (int) $sale['customer_id'] !== (int) $event['customer_id'] || $sale['currency'] !== $event['currency']
            || (int) $sale['occurred_at'] > (int) $event['occurred_at']
        ) {
            throw $refuse('names revenue event ' . $sale['event_id'] . ', which is another customer\'s, in another currency or later.');
        }
        if ($sale['subscription_id'] !== null) {
            throw $refuse('names a subscription payment, whose refunds are recorded on the subscription.');
        }
        if (!(int) $sale['live']) {
            // Its void took back what was left then, and the reports pair the two by that.
            throw $refuse('names a payment that was voided.');
        }
        $left = Amount::toUnits($sale['amount']) + Amount::toUnits($event['amount']);
        foreach ($this->rows(
            'SELECT re.amount FROM 202_revenue_events re WHERE re.user_id = ? AND re.customer_id = ? AND re.currency = ?
               AND re.event_id <> ? AND re.amount < 0 AND NOT ' . self::PAID . '
               AND re.external_ref = BINARY ? FOR UPDATE',
            'isis',
            [(int) $event['customer_id'], (string) $event['currency'], (int) $event['event_id'], $payment]
        ) as $debit) {
            $left += Amount::toUnits($debit['amount']);
        }
        if ($left < 0) {
            throw $refuse('names a payment with less left than this event sends back.');
        }
    }

    /**
     * Why this event's references are not this repair's to fill, or null.
     * A conversion's event copies its transaction id from the conversion, so
     * filling the copy alone would leave the two disagreeing.
     *
     * @param array<string, mixed> $event
     */
    private static function unrepairable(array $event): ?string
    {
        return $event['source'] === 'conversion' || $event['conv_id'] !== null
            ? 'was recorded from a conversion, which holds its transaction ID.'
            : null;
    }

    /** void: and its like in either reference are read as this install's own corrections, in any case. */
    private static function assertReference(string $field, string $value): void
    {
        $reserved = array_filter(
            MysqlCustomerRepository::RESERVED_IDEMPOTENCY_PREFIXES,
            static fn (string $prefix): bool => stripos($value, $prefix) === 0
        );
        if ($reserved !== []) {
            throw new LtvInputException($field, $field . ' must not start with "' . reset($reserved)
                . '" (reserved for the events this install records itself)');
        }
        if (preg_match('/^[^\p{C}]{1,255}$/uD', $value) !== 1 || trim($value) !== $value) {
            throw new LtvInputException($field, $field . ' must be 1 to 255 printable characters with no space at either end');
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function present(array $row): array
    {
        $missing = array_keys(array_filter([
            'transaction_id' => (bool) (int) $row['no_transaction'],
            'external_ref' => (bool) (int) $row['no_payment'],
        ]));
        unset($row['no_transaction'], $row['no_payment']);
        $held = self::unrepairable($row);

        return LtvNumbers::decimals($row, ['amount'])
            + ['missing' => $missing, 'repairable' => $held === null]
            + ($held === null ? [] : ['reason' => 'This event ' . $held]);
    }
}
