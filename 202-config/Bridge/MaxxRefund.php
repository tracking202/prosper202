<?php

declare(strict_types=1);

namespace Prosper202\Bridge;

use Prosper202\Conversion\Ledger\Amount;
use Prosper202\Conversion\Ledger\ConsentWithheld;
use Prosper202\Database\Connection;
use Prosper202\Ltv\MysqlWebhookRepository;

/**
 * A sale's money taken back, for the account's paired Maxx webhook: a
 * conversion.recorded with a negative payout, which Maxx takes off the order
 * it names or, before it could, ignores. No other webhook is sent one, since
 * to it conversion.recorded is a new conversion.
 *
 * Maxx can take money off an order and never put it back, so only what the
 * ledger cannot restore is sent: a reversal, and a sale a person deleted.
 */
final class MaxxRefund
{
    private const EVENT = 'conversion.recorded';

    // Written with skip_bridge, so Maxx was never sent them.
    private const NEVER_SENT = "'revenue_upload', 'legacy_baseline'";

    /**
     * Queue it in the ledger write's transaction, under the click's lock.
     *
     * @param int $convId the reversal's row, or the sale itself when it is being deleted
     * @param int $units what the ledger took back, above 0
     */
    public static function queue(Connection $conn, int $user, int $saleId, int $convId, int $units, int $at): void
    {
        $webhook = $units > 0 ? self::pairedWebhook($conn, $user) : null;
        if ($webhook === null) {
            return;
        }
        $sale = self::sentSale($conn, $user, $saleId);
        if ($sale === null || ConsentWithheld::ofConversion($conn, $user, (int) $sale['click_id'], $saleId)) {
            return;
        }
        $click = (int) $sale['click_id'];
        (new MysqlWebhookRepository($conn))->enqueueTo($user, $webhook, self::EVENT, [
            'bridge_version' => EventBridge::BRIDGE_VERSION,
            'install' => EventBridge::installContext($conn, $user),
            'payload' => [
                'paid_order' => false,
                'idempotency_key' => $click . ':' . $sale['transaction_id'] . ':refund:' . $convId,
                'click_id' => $click,
                'transaction_id' => (string) $sale['transaction_id'],
                'conv_id' => $convId,
                'reverses_conv_id' => $saleId,
                'campaign_id' => (int) $sale['campaign_id'],
                'payout' => (float) Amount::fromUnits(-$units),
                'currency' => (string) $sale['currency'],
                'conv_time' => $at,
                'click_time' => (int) $sale['click_time'],
                'consent_withheld' => false,
            ],
            'ext' => new \stdClass(),
        ]);
    }

    /**
     * The sale a queued payload takes money back from, or null when it is
     * not a refund.
     *
     * @param array<string, mixed> $payload
     */
    public static function saleOf(array $payload): ?int
    {
        if (!array_key_exists('reverses_conv_id', $payload)) {
            return null;
        }
        $sale = $payload['reverses_conv_id'];
        if (!is_int($sale) || $sale <= 0) {
            throw new \RuntimeException('The Maxx refund delivery has no valid reverses_conv_id');
        }

        return $sale;
    }

    /** Whether the reversal was deleted while its sale stands, so the sale credits the money again. */
    public static function undone(Connection $conn, int $user, int $convId): bool
    {
        $stmt = $conn->prepareWrite('SELECT 1 FROM 202_conversion_logs r
            JOIN 202_conversion_logs s ON s.conv_id = r.reverses_conv_id AND s.user_id = r.user_id
            WHERE r.conv_id = ? AND r.user_id = ? AND r.deleted = 1 AND s.deleted = 0');
        $conn->bind($stmt, 'ii', [$convId, $user]);

        return $conn->fetchOne($stmt) !== null;
    }

    /** The paired webhook while it takes conversion.recorded; a dead one's deliveries are held for its revival. */
    private static function pairedWebhook(Connection $conn, int $user): ?int
    {
        $paired = (new MysqlWebhookRepository($conn))->pairingWebhookOf($user, true);
        if ($paired === false) {
            throw new \RuntimeException('The Maxx pairing could not be decoded');
        }
        if ($paired === null) {
            return null;
        }
        $stmt = $conn->prepareWrite("SELECT webhook_id FROM 202_ltv_webhooks
            WHERE user_id = ? AND webhook_id = ? AND status IN ('active', 'dead')
              AND (subscribed_events = '' OR FIND_IN_SET(?, subscribed_events) > 0)");
        $conn->bind($stmt, 'iis', [$user, $paired, self::EVENT]);

        return $conn->fetchOne($stmt) === null ? null : $paired;
    }

    /**
     * The sale, when Maxx was sent it as an order it can find again: Maxx
     * knows an order by its click and transaction id, so of two sales under
     * one id (two payment platforms) it counted the first.
     *
     * @return array<string, mixed>|null
     */
    private static function sentSale(Connection $conn, int $user, int $saleId): ?array
    {
        $stmt = $conn->prepareWrite('SELECT s.click_id, s.transaction_id, s.campaign_id, s.click_time, s.currency
            FROM 202_conversion_logs s
            WHERE s.conv_id = ? AND s.user_id = ? AND s.transaction_id <> \'\'
              AND s.payable = 1 AND s.click_payout > 0 AND s.reverses_conv_id IS NULL
              AND s.source NOT IN (' . self::NEVER_SENT . ')
              AND NOT EXISTS (SELECT 1 FROM 202_conversion_logs e
                  WHERE e.click_id = s.click_id AND e.user_id = s.user_id AND e.conv_id < s.conv_id
                    AND e.transaction_id = BINARY s.transaction_id
                    AND e.payable = 1 AND e.click_payout > 0 AND e.reverses_conv_id IS NULL
                    AND e.source NOT IN (' . self::NEVER_SENT . '))');
        $conn->bind($stmt, 'ii', [$saleId, $user]);

        return $conn->fetchOne($stmt);
    }
}
