<?php

declare(strict_types=1);

namespace Prosper202\PaymentNotification\Shopify;

use InvalidArgumentException;
use Prosper202\Conversion\Ledger\Amount;
use JsonException;
use Prosper202\Database\Connection;
use Prosper202\InboundLog\Redactor;

/** Persists only Shopify transaction identifiers and amounts, never webhook bodies. */
final class RefundSettlementStore
{
    public function __construct(private readonly Connection $conn)
    {
    }

    /** @param list<array{id: string, status: string, amount: string, currency: string}> $transactions */
    public function register(int $userId, string $refundId, string $orderId, int $occurredAt, array $transactions): void
    {
        self::id($refundId);
        self::id($orderId);
        if ($userId <= 0 || $occurredAt < 0 || $transactions === []) {
            throw new InvalidArgumentException('A pending refund needs its account, click, time and transactions.');
        }
        RefundSettlement::resolve($transactions, []);
        usort($transactions, static fn (array $a, array $b): int => strcmp($a['id'], $b['id']));
        $json = json_encode($transactions, JSON_THROW_ON_ERROR);
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO 202_shopify_pending_refunds (user_id, refund_id, order_id, click_id, occurred_at, transactions)'
            . ' VALUES (?, ?, ?, 0, ?, ?) ON DUPLICATE KEY UPDATE refund_id = refund_id'
        );
        $this->conn->bind($stmt, 'issis', [$userId, $refundId, $orderId, $occurredAt, $json]);
        $this->conn->executeUpdate($stmt);
        $stmt = $this->conn->prepareWrite(
            'SELECT order_id, occurred_at, transactions FROM 202_shopify_pending_refunds WHERE user_id = ? AND refund_id = ?'
        );
        $this->conn->bind($stmt, 'is', [$userId, $refundId]);
        $row = $this->conn->fetchOne($stmt);
        if ($row === null || $row['order_id'] !== $orderId
            || (int) $row['occurred_at'] !== $occurredAt || $row['transactions'] !== $json) {
            throw new SettlementConflict(
                'Shopify refund ' . $refundId . ' was sent again with different details; the first is kept.'
            );
        }
    }

    public function update(int $userId, string $orderId, string $transactionId, string $status, string $amount, string $currency, int $receivedAt): void
    {
        self::id($orderId);
        self::id($transactionId);
        if ($userId <= 0 || $receivedAt <= 0 || !in_array($status, ['success', 'failure', 'error'], true)) {
            throw new InvalidArgumentException('A transaction update needs an account, time and terminal status.');
        }
        $currency = strtoupper($currency);
        RefundSettlement::resolve([['id' => $transactionId, 'status' => $status, 'amount' => $amount, 'currency' => $currency]], []);
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO 202_shopify_refund_transactions (user_id, transaction_id, order_id, status, amount, currency, received_at)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE transaction_id = transaction_id'
        );
        $this->conn->bind($stmt, 'isssssi', [$userId, $transactionId, $orderId, $status, $amount, $currency, $receivedAt]);
        $this->conn->executeUpdate($stmt);
        $stmt = $this->conn->prepareWrite(
            'SELECT order_id, status, amount, currency FROM 202_shopify_refund_transactions WHERE user_id = ? AND transaction_id = ?'
        );
        $this->conn->bind($stmt, 'is', [$userId, $transactionId]);
        $row = $this->conn->fetchOne($stmt);
        if ($row === null || $row['order_id'] !== $orderId || $row['status'] !== $status
            || Amount::toUnits((string) $row['amount']) !== Amount::toUnits($amount) || $row['currency'] !== $currency) {
            throw new SettlementConflict(
                'Shopify transaction ' . $transactionId . ' was sent again with different details; the first is kept.'
            );
        }
    }

    /**
     * Previously stored receipts for this refund or one of its transactions.
     * @param list<int> $accounts
     * @return list<array{user_id:int|string, refund_id:string}>
     */
    public function receiptsForEvent(array $accounts, string $orderId, string $id, bool $refund): array
    {
        $accountList = implode(',', array_fill(0, count($accounts), '?'));
        $match = $refund ? 'refund_id = ?'
            : "JSON_SEARCH(IF(JSON_VALID(transactions), transactions, '[]'), 'one', ?, NULL, '$[*].id') IS NOT NULL";
        $stmt = $this->conn->prepareWrite("SELECT user_id, refund_id FROM 202_shopify_pending_refunds
            WHERE user_id IN ($accountList) AND order_id = ? AND $match ORDER BY user_id, refund_id FOR UPDATE");
        $this->conn->bind($stmt, str_repeat('i', count($accounts)) . 'ss', [...$accounts, $orderId, $id]);

        return $this->conn->fetchAll($stmt);
    }

    /**
     * A terminal callback may arrive before the refund receipt. Its stored
     * account still constrains which verifying account can own that refund.
     *
     * @param list<int> $accounts
     * @param list<string> $transactionIds
     * @return list<int>
     */
    public function terminalOwners(array $accounts, string $orderId, array $transactionIds): array
    {
        if ($transactionIds === []) {
            return [];
        }
        $accountList = implode(',', array_fill(0, count($accounts), '?'));
        $transactionList = implode(',', array_fill(0, count($transactionIds), '?'));
        $stmt = $this->conn->prepareWrite("SELECT user_id FROM 202_shopify_refund_transactions
            WHERE user_id IN ($accountList) AND order_id = ? AND transaction_id IN ($transactionList) FOR UPDATE");
        $this->conn->bind($stmt, str_repeat('i', count($accounts)) . str_repeat('s', count($transactionIds) + 1),
            [...$accounts, $orderId, ...$transactionIds]);

        return array_values(array_unique(array_map('intval', array_column($this->conn->fetchAll($stmt), 'user_id'))));
    }

    /**
     * A legacy refund could have been copied to multiple verifying accounts.
     * Include closed copies so an old reversal cannot be applied a second time.
     *
     * @param list<int> $accounts
     * @return list<array{user_id:int|string, refund_id:string}>
     */
    public function duplicateReceiptsForOrder(array $accounts, string $orderId): array
    {
        $accountList = implode(',', array_fill(0, count($accounts), '?'));
        $stmt = $this->conn->prepareWrite("SELECT user_id, refund_id FROM 202_shopify_pending_refunds
            WHERE user_id IN ($accountList) AND order_id = ? ORDER BY user_id, refund_id FOR UPDATE");
        $this->conn->bind($stmt, str_repeat('i', count($accounts)) . 's', [...$accounts, $orderId]);

        $byRefund = [];
        foreach ($this->conn->fetchAll($stmt) as $receipt) {
            $byRefund[$receipt['refund_id']][] = $receipt;
        }

        return array_merge([], ...array_values(array_filter($byRefund, static fn (array $receipts): bool => count($receipts) > 1)));
    }

    /**
     * A refund whose own rows disagree is answered with `refused` set, so it
     * fails alone and the order's other refunds are still settled. A dispatcher
     * already holding the click lock uses current reads of both tables.
     *
     * @return list<array{refund_id: string, order_id: string, occurred_at: int, refused: ?string,
     *     pending: bool, amount: string, currency: ?string}>
     */
    public function forOrder(int $userId, string $orderId, bool $lock = false): array
    {
        self::id($orderId);
        $current = $lock ? ' LOCK IN SHARE MODE' : '';
        $stmt = $this->conn->prepareWrite(
            'SELECT refund_id, order_id, occurred_at, transactions FROM 202_shopify_pending_refunds'
            . ' WHERE user_id = ? AND order_id = ? AND completed_at IS NULL ORDER BY refund_id' . $current
        );
        $this->conn->bind($stmt, 'is', [$userId, $orderId]);
        $pending = $this->conn->fetchAll($stmt);
        if ($pending === []) {
            return [];
        }

        $stmt = $this->conn->prepareWrite(
            'SELECT transaction_id, status, amount, currency FROM 202_shopify_refund_transactions WHERE user_id = ? AND order_id = ?'
            . $current
        );
        $this->conn->bind($stmt, 'is', [$userId, $orderId]);
        $updates = [];
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $updates[$row['transaction_id']] = ['status' => $row['status'], 'amount' => $row['amount'], 'currency' => $row['currency']];
        }
        $result = [];
        foreach ($pending as $row) {
            $refused = null;
            try {
                $transactions = json_decode($row['transactions'], true, 64, JSON_THROW_ON_ERROR);
                if (!is_array($transactions)) {
                    throw new InvalidArgumentException('The stored refund transactions are not a list.');
                }
                $resolved = RefundSettlement::resolve($transactions, $updates);
            } catch (InvalidArgumentException | JsonException $e) {
                $refused = $e->getMessage();
                $resolved = ['pending' => false, 'amount' => Amount::fromUnits(0), 'currency' => null];
            }
            $result[] = [
                'refund_id' => $row['refund_id'], 'order_id' => $row['order_id'],
                'occurred_at' => (int) $row['occurred_at'], 'refused' => $refused,
            ] + $resolved;
        }

        return $result;
    }

    /** Closes a refund; $refused says why it was closed without a reversal. */
    public function complete(int $userId, string $refundId, int $now, ?string $refused = null): void
    {
        self::id($refundId);
        $stmt = $this->conn->prepareWrite(
            'UPDATE 202_shopify_pending_refunds SET completed_at = ?, refused_reason = ?'
            . ' WHERE user_id = ? AND refund_id = ? AND completed_at IS NULL'
        );
        $this->conn->bind($stmt, 'isis', [$now, self::reason($refused), $userId, $refundId]);
        $this->conn->executeUpdate($stmt);
    }

    /** A sale of the order is on file, so its refunds that are not recorded overstate it. */
    public function orderOnFile(int $userId, string $orderId): void
    {
        self::id($orderId);
        $stmt = $this->conn->prepareWrite(
            'UPDATE 202_shopify_pending_refunds SET order_on_file = 1'
            . ' WHERE user_id = ? AND order_id = ? AND order_on_file = 0'
        );
        $this->conn->bind($stmt, 'is', [$userId, $orderId]);
        $this->conn->executeUpdate($stmt);
    }

    /**
     * A refund refused outright, kept closed with its reason as one line
     * stating what it returned. One still open or already refused takes the
     * new reason; one recorded or closed by hand (completed, no reason)
     * stays as it is, so a webhook sent again does not list it again.
     */
    public function refuse(
        int $userId,
        string $refundId,
        string $orderId,
        int $occurredAt,
        string $amount,
        ?string $currency,
        string $reason,
        bool $orderOnFile,
        int $now
    ): void {
        self::id($refundId);
        self::id($orderId);
        if ($userId <= 0 || $occurredAt < 0 || $now <= 0 || preg_match('/^\d{1,6}(?:\.\d{1,5})?$/D', $amount) !== 1) {
            throw new InvalidArgumentException('A refused refund needs its account, time and amount.');
        }
        $json = json_encode([[
            'id' => $refundId, 'status' => 'success', 'amount' => $amount, 'currency' => strtoupper((string) $currency),
        ]], JSON_THROW_ON_ERROR);
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO 202_shopify_pending_refunds'
            . ' (user_id, refund_id, order_id, click_id, occurred_at, transactions, completed_at, refused_reason,'
            . ' order_on_file)'
            . ' VALUES (?, ?, ?, 0, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE'
            // The reason first: it reads completed_at as it was.
            . ' refused_reason = IF(completed_at IS NULL OR refused_reason IS NOT NULL, VALUES(refused_reason),'
            . ' refused_reason), completed_at = COALESCE(completed_at, VALUES(completed_at)),'
            . ' order_on_file = GREATEST(order_on_file, VALUES(order_on_file))'
        );
        $this->conn->bind($stmt, 'issisisi', [
            $userId, $refundId, $orderId, $occurredAt, $json, $now, self::reason($reason), $orderOnFile ? 1 : 0,
        ]);
        $this->conn->executeUpdate($stmt);
    }

    /**
     * Whether the refund is settled: recorded, or closed by hand, with no
     * reason left (a held copy of it records nothing more, HeldReplay).
     */
    public function settled(int $userId, string $refundId): bool
    {
        self::id($refundId);
        $stmt = $this->conn->prepareWrite(
            'SELECT 1 FROM 202_shopify_pending_refunds WHERE user_id = ? AND refund_id = ?'
            . ' AND completed_at IS NOT NULL AND refused_reason IS NULL LIMIT 1'
        );
        $this->conn->bind($stmt, 'is', [$userId, $refundId]);

        return $this->conn->fetchOne($stmt) !== null;
    }

    /**
     * Closes a refund an operator settled or closed by hand: nothing is left
     * to list. Answers whether the refund was one still listed.
     */
    public function settledByHand(int $userId, string $refundId, int $now): bool
    {
        self::id($refundId);
        $stmt = $this->conn->prepareWrite(
            'UPDATE 202_shopify_pending_refunds SET completed_at = COALESCE(completed_at, ?), refused_reason = NULL'
            . ' WHERE user_id = ? AND refund_id = ? AND (completed_at IS NULL OR refused_reason IS NOT NULL)'
        );
        $this->conn->bind($stmt, 'iis', [$now, $userId, $refundId]);

        return $this->conn->executeUpdate($stmt) > 0;
    }

    /** Shown under Setup › Inbound Log, so without an address it quotes, as the log keeps its own reasons. */
    private static function reason(?string $reason): ?string
    {
        return $reason === null ? null : mb_substr(Redactor::sentence($reason), 0, 500, 'UTF-8');
    }

    private static function id(string $id): void
    {
        if (preg_match('/^[1-9][0-9]{0,19}$/D', $id) !== 1) {
            throw new InvalidArgumentException('Expected a positive Shopify id.');
        }
    }
}
