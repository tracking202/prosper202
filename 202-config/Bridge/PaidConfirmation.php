<?php

declare(strict_types=1);

namespace Prosper202\Bridge;

use Prosper202\Conversion\Ledger\Amount;
use Prosper202\Conversion\Ledger\MysqlConversionLedger;
use Prosper202\Conversion\Ledger\RowCurrency;
use Prosper202\Database\Connection;
use Prosper202\Identity\ConsentRefusal;
use Prosper202\Integrations\Registry;
use Prosper202\Ltv\MysqlWebhookRepository;
use Prosper202\PaymentNotification\ProviderReceipt;
use Prosper202\PaymentNotification\ProviderReceiptConflict;
use Prosper202\PaymentNotification\Shopify\RefundSettlementStore;
use Prosper202\Webhooks\StandardWebhook;

/** A verified provider matched a generic sale already announced to ordinary webhooks. */
final class PaidConfirmation
{
    public const EVENT = 'conversion.paid_confirmed';

    // Existing rows and installations without a capable receiver default to 0.
    // Only a new sale recorded under the shared order protocol may be confirmed.
    public const AWAITING_PROVIDER = 2;
    private const QUEUED = 1;
    private const REFUNDED_SHOPIFY = 3;

    // Bound both queueing and retries by the sale's age. Bandit retains its
    // shared order credit markers for 30 days and attributes purchases for
    // at most seven days.
    private const MAX_CONFIRMATION_AGE_SECONDS = 7 * 86400;

    public static function acceptsNewSale(Connection $conn, int $user): bool
    {
        if (!self::destination($conn, $user)) {
            return false;
        }
        try {
            // A rolling upgrade may still be running the previous ledger schema.
            $conn->prepareWrite('SELECT maxx_paid_confirmed FROM 202_conversion_logs LIMIT 0')->close();

            return true;
        } catch (\Throwable $error) {
            if (!Connection::isMysqlError($error, 1054, '')
                || !str_contains($error->getMessage(), 'maxx_paid_confirmed')) {
                throw $error;
            }

            return false;
        }
    }

    /** Only the paired endpoint explicitly enabled by the signed config may receive this event. */
    private static function destination(Connection $conn, int $user, string $event = self::EVENT): ?array
    {
        // A visit read can predate a disconnect. Use current reads for both
        // records and hold them through dispatch inside the click transaction.
        $stmt = $conn->prepareWrite("SELECT lpo_bridge_config FROM 202_users_pref
            WHERE user_id = ? AND lpo_status = 'active' LOCK IN SHARE MODE");
        $conn->bind($stmt, 'i', [$user]);
        $state = json_decode((string) ($conn->fetchOne($stmt)['lpo_bridge_config'] ?? ''), true);
        $config = $state['config'] ?? [];
        $hook = $state['webhook_id'] ?? null;
        if (($config['paid_confirmation_v1'] ?? null) !== true || !is_int($hook) || $hook <= 0
            || !is_string($config['hook_url'] ?? null)
            || !is_array($config['enabled_events'] ?? null)
            || (!in_array('*', $config['enabled_events'], true) && !in_array($event, $config['enabled_events'], true))) {
            return null;
        }
        $stmt = $conn->prepareWrite("SELECT webhook_id, webhook_url FROM 202_ltv_webhooks
            WHERE user_id = ? AND webhook_id = ? AND status = 'active' AND webhook_url = BINARY ?
              AND (subscribed_events = '' OR FIND_IN_SET(?, subscribed_events)) LOCK IN SHARE MODE");
        $conn->bind($stmt, 'iiss', [$user, $hook, $config['hook_url'], $event]);

        return $conn->fetchOne($stmt);
    }

    /**
     * Queue the paired direct-sale event in the new conversion and receipt transaction.
     *
     * @param array<string, mixed> $payload the original conversion.recorded payload
     */
    public static function enqueueRecorded(Connection $conn, int $user, array $payload): ?int
    {
        $event = 'conversion.recorded';
        $hook = self::destination($conn, $user, $event);
        if ($hook === null) {
            return null;
        }
        $webhookId = (int) $hook['webhook_id'];
        (new MysqlWebhookRepository($conn))->enqueueTo($user, $webhookId, $event, [
            'bridge_version' => EventBridge::BRIDGE_VERSION,
            'install' => EventBridge::installContext($conn, $user),
            'payload' => $payload,
            'ext' => new \stdClass(),
        ]);

        return $webhookId;
    }

    /** Read the live sale under the click lock, using its original accounting unit. */
    private static function sale(Connection $conn, int $user, int $click, int $id, int $now, bool $confirmed = true): ?array
    {
        $sources = $confirmed
            ? "'postback','pixel','universal_pixel','api','subid_upload','revenue_upload','legacy_pixel'"
            : "'" . implode("','", [...array_keys(Registry::inbound()), 'goal']) . "'";
        $stmt = $conn->prepareWrite("SELECT c.transaction_id, c.campaign_id, c.click_payout, c.currency,
                c.conv_time, c.click_time, c.maxx_paid_confirmed, c.consent_withheld, c.currency_basis, c.stated_amount, c.stated_currency
            FROM 202_conversion_logs c WHERE c.user_id = ? AND c.click_id = ? AND c.conv_id = ?
              AND c.source IN ($sources)
              AND c.conv_time <= ?
              AND c.campaign_id > 0 AND c.click_payout > 0 AND c.deleted = 0 AND c.payable = 1
              AND c.reverses_conv_id IS NULL AND c.superseded_by IS NULL
              AND COALESCE(c.superseded_reason, '') = ''
              AND NOT EXISTS (SELECT 1 FROM 202_conversion_logs r WHERE r.user_id = c.user_id
                  AND r.click_id = c.click_id AND r.reverses_conv_id = c.conv_id AND r.deleted = 0
                  AND r.superseded_by IS NULL AND COALESCE(r.superseded_reason, '') = '') FOR UPDATE");
        $conn->bind($stmt, 'iiii', [$user, $click, $id, $now]);

        $sale = $conn->fetchOne($stmt);
        if (!$sale || (int) $sale['currency_basis'] !== RowCurrency::BASIS_WRITTEN) {
            return null;
        }
        // A matching nominal value in another currency is not a converted payment.
        // Re-read history at the sale time both when queueing and when dispatching.
        [$accountUnit, $basis] = RowCurrency::inForceAt($conn, $user, (int) $sale['conv_time'], false);
        if ($accountUnit === RowCurrency::UNKNOWN || $basis !== RowCurrency::BASIS_WRITTEN
            || $sale['currency'] !== $accountUnit
            || ($sale['stated_amount'] !== null && (RowCurrency::read($sale['stated_currency']) === RowCurrency::UNKNOWN
                || Amount::toUnits($sale['stated_amount']) <= 0))) {
            return null;
        }

        return $sale;
    }

    public static function canSend(Connection $conn, array $delivery, int $id, int $click, ?int $now = null): bool
    {
        $user = (int) $delivery['user_id'];
        $hook = self::destination($conn, $user);
        if (!$hook || (int) $hook['webhook_id'] !== (int) $delivery['webhook_id']
            || $hook['webhook_url'] !== $delivery['webhook_url']) {
            return false;
        }
        $now ??= time();
        $row = self::sale($conn, $user, $click, $id, $now);
        $payload = json_decode($delivery['payload'], true, 512, JSON_THROW_ON_ERROR)['data']['payload'];

        return $row && (int) $row['maxx_paid_confirmed'] === self::QUEUED
            && (int) $row['conv_time'] >= $now - self::MAX_CONFIRMATION_AGE_SECONDS
            && self::matchesDelivery($row, $payload);
    }

    /** Recheck a paid conversion.recorded immediately before its paired transport. */
    public static function canSendRecordedPaidOrder(Connection $conn, int $user, int $click, int $id, array $payload, int $now): bool
    {
        $row = self::sale($conn, $user, $click, $id, $now, confirmed: false);

        return $row !== null && (int) $row['maxx_paid_confirmed'] !== self::REFUNDED_SHOPIFY
            && self::matchesDelivery($row, $payload);
    }

    /**
     * A terminal Shopify refund can be on file before its ledger reversal.
     * Read its progress on the primary under the same click lock as handoff.
     */
    public static function awaitsShopifySettlement(
        Connection $conn,
        int $user,
        int $click,
        int $id,
        string $order,
        bool $confirmation,
    ): bool {
        if ($confirmation) {
            $stmt = $conn->prepareWrite("SELECT 1 FROM 202_provider_receipt_claims
                WHERE user_id = ? AND provider = 'shopify' AND receipt_hash = ? AND click_id = ? AND conv_id = ?
                LOCK IN SHARE MODE");
            $conn->bind($stmt, 'isii', [$user, hash('sha256', $order), $click, $id]);
        } else {
            $stmt = $conn->prepareWrite("SELECT 1 FROM 202_conversion_logs
                WHERE user_id = ? AND click_id = ? AND conv_id = ? AND source = 'shopify' AND transaction_id = ?
                LOCK IN SHARE MODE");
            $conn->bind($stmt, 'iiis', [$user, $click, $id, $order]);
        }
        if ($conn->fetchOne($stmt) === null) {
            return false;
        }

        foreach ((new RefundSettlementStore($conn))->forOrder($user, $order, lock: true) as $refund) {
            // Even a partial settlement prevents paid credit once recorded.
            // Other transactions in this refund may still be waiting.
            if ($refund['refused'] === null && Amount::toUnits($refund['amount']) > 0) {
                return true;
            }
        }

        return false;
    }

    private static function matchesDelivery(array $row, array $payload): bool
    {
        return (int) $row['consent_withheld'] === 0
            && $row['transaction_id'] === $payload['transaction_id']
            && (int) $row['campaign_id'] === $payload['campaign_id'] && $row['currency'] === $payload['currency']
            && Amount::toUnits($row['click_payout']) === Amount::toUnits($payload['payout']);
    }

    /** Persist Shopify's refunded status without affecting the gross sale or its ledger payouts. */
    public static function rememberRefundedShopifyOrder(Connection $conn, int $user, int $click, int $id): void
    {
        try {
            $stmt = $conn->prepareWrite('UPDATE 202_conversion_logs SET maxx_paid_confirmed = ?
                WHERE user_id = ? AND click_id = ? AND conv_id = ?');
            $conn->bind($stmt, 'iiii', [self::REFUNDED_SHOPIFY, $user, $click, $id]);
            $conn->executeUpdate($stmt);
        } catch (\Throwable $error) {
            // Before the bridge schema is upgraded, the gross sale can still
            // be recorded and its refunded notification cannot emit paid credit.
            if (!Connection::isMysqlError($error, 1054, '')
                || !str_contains($error->getMessage(), 'maxx_paid_confirmed')) {
                throw $error;
            }
        }
    }

    /** Own an accepted receipt, and confirm a matching sale only when its delivery is eligible. */
    public static function enqueue(
        Connection $conn,
        int $user,
        int $click,
        int $id,
        ProviderReceipt $receipt,
        string $amount,
        ?string $currency,
        int $providerTime,
        bool $shopifyRefunded = false,
    ): void {
        if (Amount::toUnits($amount) <= 0) {
            return;
        }
        $queueFailure = (new MysqlConversionLedger($conn))->clickTransaction($click, $user, static function (?array $visit) use (
            $conn, $user, $click, $id, $amount, $currency, $providerTime, $receipt, $shopifyRefunded
        ): ?\Throwable {
            if (!$visit) {
                throw new \RuntimeException('The matched conversion click is no longer available.');
            }
            $match = $conn->prepareWrite("SELECT transaction_id, click_payout, source FROM 202_conversion_logs
                WHERE user_id = ? AND click_id = ? AND conv_id = ? AND payable = 1 AND reverses_conv_id IS NULL
                  AND source IN ('postback','pixel','universal_pixel','api','subid_upload','revenue_upload','legacy_pixel', ?) FOR UPDATE");
            $conn->bind($match, 'iiis', [$user, $click, $id, $receipt->provider->value]);
            $row = $conn->fetchOne($match);
            if (!$row || $row['transaction_id'] !== $receipt->transactionId
                || Amount::toUnits($row['click_payout']) !== Amount::toUnits($amount)) {
                throw new ProviderReceiptConflict();
            }
            // Ownership stands for older sales and accounts without the bridge.
            $receipt->claim($conn, $user, $click, $id);
            if ($shopifyRefunded) {
                self::rememberRefundedShopifyOrder($conn, $user, $click, $id);
                return null;
            }
            if (!$receipt->allowsPaidCredit || $row['source'] === $receipt->provider->value) {
                return null;
            }
            try {
                $conn->withSavepoint(static function () use ($conn, $user, $click, $id, $receipt, $currency, $providerTime): void {
                    self::queueConfirmation($conn, $user, $click, $id, $receipt->transactionId, $currency, $providerTime);
                });
            } catch (\Throwable $failure) {
                if (Connection::isRetryableLockError($failure) || $conn->isRollbackOnly()) {
                    throw $failure;
                }
                // A failed outbox write leaves the receipt claimed and the sale
                // awaiting confirmation. Its provider retry can finish queueing.
                return $failure;
            }

            return null;
        });
        if ($queueFailure !== null) {
            throw $queueFailure;
        }
    }

    private static function queueConfirmation(
        Connection $conn,
        int $user,
        int $click,
        int $id,
        string $tx,
        ?string $currency,
        int $providerTime
    ): void {
        $now = time();
        $unit = RowCurrency::read($currency);
        if ($currency === null) {
            [$unit, $basis] = RowCurrency::inForceAt($conn, $user, $providerTime, false);
            if ($basis !== RowCurrency::BASIS_WRITTEN) {
                return;
            }
        }
        $row = self::sale($conn, $user, $click, $id, $now);
        if (!$row || $unit === RowCurrency::UNKNOWN || $row['currency'] !== $unit
            || (int) $row['maxx_paid_confirmed'] !== self::AWAITING_PROVIDER || (int) $row['consent_withheld'] !== 0
            || (int) $row['conv_time'] < $now - self::MAX_CONFIRMATION_AGE_SECONDS
            || ConsentRefusal::hasRefusalForDispatch($conn, $click)) {
            return;
        }
        $hook = self::destination($conn, $user);
        if (!$hook) {
            return;
        }
        $data = [
            'bridge_version' => EventBridge::BRIDGE_VERSION,
            'install' => EventBridge::installContext($conn, $user),
            'payload' => [
                'paid_order' => true, 'consent_withheld' => false,
                'click_id' => $click, 'conv_id' => $id, 'campaign_id' => (int) $row['campaign_id'],
                'transaction_id' => $tx, 'idempotency_key' => $click . ':' . $tx,
                'payout' => (float) $row['click_payout'], 'currency' => $unit,
                'conv_time' => (int) $row['conv_time'], 'click_time' => (int) $row['click_time'],
            ],
            'ext' => new \stdClass(),
        ];
        $body = json_encode(MysqlWebhookRepository::envelope(self::EVENT, $data, $now,
            StandardWebhook::newMessageId()), JSON_THROW_ON_ERROR);
        $stmt = $conn->prepareWrite("INSERT INTO 202_ltv_webhook_deliveries
            (webhook_id, user_id, event_name, payload, status, attempts, next_attempt_at, created_at, updated_at)
            VALUES (?, ?, ?, ?, 'pending', 0, ?, ?, ?)");
        $conn->bind($stmt, 'iissiii', [(int) $hook['webhook_id'], $user, self::EVENT, $body, $now, $now, $now]);
        if ($conn->executeUpdate($stmt) !== 1) {
            throw new \RuntimeException('The verified payment could not be queued for Maxx.');
        }
        $stmt = $conn->prepareWrite('UPDATE 202_conversion_logs SET maxx_paid_confirmed = ?
            WHERE user_id = ? AND click_id = ? AND conv_id = ? AND maxx_paid_confirmed = ?');
        $conn->bind($stmt, 'iiiii', [self::QUEUED, $user, $click, $id, self::AWAITING_PROVIDER]);
        if ($conn->executeUpdate($stmt) !== 1) {
            throw new \RuntimeException('The verified payment confirmation state could not be updated.');
        }
    }
}
