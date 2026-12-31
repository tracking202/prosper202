<?php

declare(strict_types=1);

namespace Prosper202\PaymentNotification;

use Prosper202\Click\ClickRef;
use Prosper202\Conversion\Ledger\ConversionSource;
use Prosper202\Database\Connection;

/**
 * What a payment platform's own ids stand for (202_payment_references), by
 * account and platform. The first notification that says it decides: an id is
 * never pointed at another click or sale afterwards.
 */
final class PaymentReferences
{
    /** The version whose upgrade makes the table. */
    public const SINCE = '1.9.80';

    /** How long a payment's sale is kept: past any refund or dispute of it. A subscription's click has no end. */
    public const KEEP_SECONDS = 400 * 86400;

    private const PRUNE_BATCH = 5000;

    public function __construct(private readonly Connection $conn)
    {
    }

    /**
     * @param list<int> $accounts the ones whose secret verified the notification
     * @param list<PaymentReference> $references
     */
    public function keep(array $accounts, ConversionSource $provider, array $references, int $now): void
    {
        foreach ($references as $reference) {
            foreach ($accounts as $account) {
                $stmt = $this->conn->prepareWrite('INSERT INTO 202_payment_references'
                    . ' (user_id, provider, reference, click_id, purlink_subid, transaction_id, stored_at)'
                    . ' VALUES (?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE stored_at = stored_at');
                $this->conn->bind($stmt, 'ississi', [
                    $account, $provider->value, $reference->reference, $reference->click?->clickId,
                    $reference->click?->purLinkSubid, $reference->transactionId, $now,
                ]);
                $this->conn->executeUpdate($stmt);
            }
        }
    }

    /**
     * The click an id stands for in the accounts, or null when none says.
     *
     * @param list<int> $accounts
     */
    public function click(array $accounts, ConversionSource $provider, string $reference): ?ClickRef
    {
        $row = $this->row($accounts, $provider, [$reference], 'click_id');
        if ($row === null) {
            return null;
        }

        return $row['purlink_subid'] === null
            ? ClickRef::click((int) $row['click_id'])
            : ClickRef::parse((string) $row['purlink_subid']);
    }

    /**
     * The transaction id of the sale the first of the ids known here belongs
     * to, or null when none is.
     *
     * @param list<int> $accounts
     * @param list<string> $references in the order they are asked
     */
    public function sale(array $accounts, ConversionSource $provider, array $references): ?string
    {
        $row = $this->row($accounts, $provider, $references, 'transaction_id');

        return $row === null ? null : (string) $row['transaction_id'];
    }

    /** Deletes the payments past KEEP_SECONDS; answers how many went. */
    public function prune(int $now): int
    {
        $before = $now - self::KEEP_SECONDS;
        $stmt = $this->conn->prepareWrite('SELECT DISTINCT user_id FROM 202_payment_references'
            . ' WHERE stored_at < ? AND transaction_id IS NOT NULL');
        $this->conn->bind($stmt, 'i', [$before]);
        $gone = 0;
        foreach ($this->conn->fetchAll($stmt) as $row) {
            do {
                $stmt = $this->conn->prepareWrite('DELETE FROM 202_payment_references WHERE user_id = ?'
                    . ' AND stored_at < ? AND transaction_id IS NOT NULL ORDER BY stored_at LIMIT '
                        . self::PRUNE_BATCH);
                $this->conn->bind($stmt, 'ii', [(int) $row['user_id'], $before]);
                $gone += $n = $this->conn->executeUpdate($stmt);
            } while ($n === self::PRUNE_BATCH);
        }

        return $gone;
    }

    /**
     * @param list<int> $accounts
     * @param list<string> $references
     * @return array<string, mixed>|null
     */
    private function row(array $accounts, ConversionSource $provider, array $references, string $says): ?array
    {
        foreach ($references as $reference) {
            foreach ($accounts as $account) {
                // From the primary: the notification that said it may be a moment old.
                $stmt = $this->conn->prepareWrite('SELECT click_id, purlink_subid, transaction_id'
                    . ' FROM 202_payment_references WHERE user_id = ? AND provider = ? AND reference = ?');
                $this->conn->bind($stmt, 'iss', [$account, $provider->value, $reference]);
                $row = $this->conn->fetchOne($stmt);
                if ($row !== null && $row[$says] !== null) {
                    return $row;
                }
            }
        }

        return null;
    }
}
