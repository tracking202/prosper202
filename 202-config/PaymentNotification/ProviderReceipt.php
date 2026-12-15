<?php

declare(strict_types=1);

namespace Prosper202\PaymentNotification;

use Prosper202\Conversion\Ledger\ConversionSource;
use Prosper202\Conversion\Ledger\TransactionSale;
use Prosper202\Database\Connection;

/**
 * Receipt identity from the verified provider notification. Neither the
 * click nor the conversion is part of the key. Both provider ledger sales
 * and confirmations must claim it in the transaction that earns credit.
 */
final readonly class ProviderReceipt
{
    private string $receiptHash;
    private ?string $paymentHash;

    public function __construct(
        public ConversionSource $provider,
        public string $transactionId,
        ?string $signedPayment,
        public bool $allowsPaidCredit = false,
    ) {
        if (!$provider->isPaymentProvider() || $transactionId === '') {
            throw new \InvalidArgumentException('A provider receipt requires a payment provider and transaction ID.');
        }
        $this->receiptHash = hash('sha256', $transactionId);
        $this->paymentHash = $signedPayment === null ? null : hash('sha256', $signedPayment);
    }

    /** @throws ProviderReceiptConflict if a different sale owns the receipt or its signed payment identity */
    public function claim(Connection $conn, int $user, int $click, int $conversion): void
    {
        if (!$conn->inTransaction()) {
            throw new \LogicException('A payment receipt must be claimed in the credit transaction.');
        }

        // A duplicate sale and its confirmation use separate transactions.
        // Recheck under the click lock in case another provider claimed it.
        if (TransactionSale::ownedByAnother($conn, $user, $click, $conversion, $this->provider, true)) {
            throw new ProviderReceiptConflict();
        }

        // Both unique keys arbitrate across click locks. After a conflicting
        // insert waits on its owner, this locking read sees the winning row
        // even when the caller already established a read snapshot.
        $insert = $conn->prepareWrite('INSERT INTO 202_provider_receipt_claims
            (user_id, provider, receipt_hash, payment_hash, click_id, conv_id)
            VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE receipt_hash = receipt_hash');
        $conn->bind($insert, 'isssii', [$user, $this->provider->value, $this->receiptHash, $this->paymentHash, $click, $conversion]);
        $conn->executeUpdate($insert);

        $check = $conn->prepareWrite('SELECT click_id, conv_id FROM 202_provider_receipt_claims
            WHERE user_id = ? AND provider = ? AND receipt_hash = ? FOR UPDATE');
        $conn->bind($check, 'iss', [$user, $this->provider->value, $this->receiptHash]);
        $claim = $conn->fetchOne($check);
        if ($claim === null || (int) $claim['click_id'] !== $click || (int) $claim['conv_id'] !== $conversion) {
            throw new ProviderReceiptConflict();
        }
        if ($this->paymentHash !== null) {
            $this->claimSignedAlias($conn, $user);
        }

        // Older provider rows predate receipt claims. Honor their original
        // ownership without rewriting their ledger provenance. Any concurrent
        // new writer must claim the same key before it can commit its row.
        $historical = $conn->prepareWrite('SELECT conv_id FROM 202_conversion_logs
            WHERE user_id = ? AND source = ? AND transaction_id = ? AND reverses_conv_id IS NULL
              AND payable = 1 AND click_payout > 0 ORDER BY conv_id LIMIT 1');
        $conn->bind($historical, 'iss', [$user, $this->provider->value, $this->transactionId]);
        $owner = $conn->fetchOne($historical);
        if ($owner !== null && (int) $owner['conv_id'] !== $conversion) {
            throw new ProviderReceiptConflict();
        }
    }

    private function claimSignedAlias(Connection $conn, int $user): void
    {
        // Claims on older installs already carry their first signed identity.
        $old = $conn->prepareWrite('SELECT receipt_hash FROM 202_provider_receipt_claims
            WHERE user_id = ? AND provider = ? AND payment_hash = ? FOR UPDATE');
        $conn->bind($old, 'iss', [$user, $this->provider->value, $this->paymentHash]);
        $oldClaim = $conn->fetchOne($old);
        if ($oldClaim !== null && $oldClaim['receipt_hash'] !== $this->receiptHash) {
            throw new ProviderReceiptConflict();
        }

        $insert = $conn->prepareWrite('INSERT INTO 202_provider_payment_aliases (user_id, provider, payment_hash, receipt_hash)
            VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE receipt_hash = receipt_hash');
        $conn->bind($insert, 'isss', [$user, $this->provider->value, $this->paymentHash, $this->receiptHash]);
        $conn->executeUpdate($insert);
        $check = $conn->prepareWrite('SELECT receipt_hash FROM 202_provider_payment_aliases
            WHERE user_id = ? AND provider = ? AND payment_hash = ? FOR UPDATE');
        $conn->bind($check, 'iss', [$user, $this->provider->value, $this->paymentHash]);
        if (($conn->fetchOne($check)['receipt_hash'] ?? null) !== $this->receiptHash) {
            throw new ProviderReceiptConflict();
        }
    }
}
