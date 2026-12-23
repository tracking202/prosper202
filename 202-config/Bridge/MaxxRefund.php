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
 * Only a row that reverses a sale is sent. A sale deleted, or cleared with its
 * subid, is not: a corrected subid list or a revenue upload often follows.
 * Maxx answers the list's sale as a duplicate and is never sent an upload's,
 * and it cannot put back money it took off.
 */
final class MaxxRefund
{
    private const EVENT = 'conversion.recorded';

    /**
     * Queue it in the ledger write's transaction, under the click's lock.
     *
     * @param int $convId the reversal's row
     * @param int $units what the ledger took back
     * @param string $reference the refund's, as in its dedupe key
     */
    public static function queue(Connection $conn, int $user, int $saleId, int $convId, int $units, int $at, string $reference): void
    {
        $webhook = self::pairedWebhook($conn, $user);
        if ($webhook === null) {
            return;
        }
        $sale = self::sentSale($conn, $user, $saleId);
        if ($sale === null || ConsentWithheld::ofConversion($conn, $user, (int) $sale['click_id'], $saleId)) {
            return;
        }
        $units -= self::takenOffGoals($conn, $user, $saleId, $sale, $reference);
        if ($units <= 0) {
            return; // a refund of 0 would read as a sale of 0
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
     * The sale a queued payload takes money back from: null when it is not a
     * refund, false when it is one that names no sale.
     *
     * @param array<string, mixed> $payload
     */
    public static function saleOf(array $payload): int|false|null
    {
        if (!array_key_exists('reverses_conv_id', $payload)) {
            return null;
        }
        $sale = $payload['reverses_conv_id'];

        return is_int($sale) && $sale > 0 ? $sale : false;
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
     * one id (two payment platforms) it counted the first. A goal's row under
     * the id is the same order as the payment, not another. Rows it was never
     * sent fail here: an upload's and the value carried from before the
     * ledger have no transaction id, and a goal's that is only tracked is not payable.
     *
     * @return array<string, mixed>|null
     */
    private static function sentSale(Connection $conn, int $user, int $saleId): ?array
    {
        $stmt = $conn->prepareWrite('SELECT s.click_id, s.transaction_id, s.campaign_id, s.click_time, s.currency
            FROM 202_conversion_logs s
            WHERE s.conv_id = ? AND s.user_id = ? AND s.transaction_id <> \'\'
              AND s.payable = 1 AND s.click_payout > 0
              AND NOT EXISTS (SELECT 1 FROM 202_conversion_logs e
                  WHERE e.click_id = s.click_id AND e.user_id = s.user_id AND e.conv_id < s.conv_id
                    AND e.transaction_id = s.transaction_id
                    AND e.source <> \'goal\' AND e.payable = 1 AND e.click_payout > 0)');
        $conn->bind($stmt, 'ii', [$saleId, $user]);

        return $conn->fetchOne($stmt);
    }

    /**
     * What this same refund already took off the order through a goal's row:
     * one that came before the payment reversed the goal, and sent again
     * after it reverses the payment.
     *
     * @param array<string, mixed> $sale from sentSale()
     */
    private static function takenOffGoals(Connection $conn, int $user, int $saleId, array $sale, string $reference): int
    {
        $stmt = $conn->prepareWrite('SELECT COALESCE(SUM(-r.click_payout), 0) AS taken
            FROM 202_conversion_logs g
            JOIN 202_conversion_logs r ON r.click_id = g.click_id AND r.user_id = g.user_id AND r.reverses_conv_id = g.conv_id
            WHERE g.click_id = ? AND g.user_id = ? AND g.transaction_id = ? AND g.conv_id <> ?
              AND g.source = \'goal\' AND g.payable = 1 AND g.click_payout > 0
              AND r.dedupe_key = CONCAT(\'rev:\', g.conv_id, \':\', ?) AND r.payable = 1 AND r.deleted = 0');
        $conn->bind($stmt, 'iisis', [(int) $sale['click_id'], $user, (string) $sale['transaction_id'], $saleId, $reference]);

        return Amount::toUnits((string) ($conn->fetchOne($stmt)['taken'] ?? '0'));
    }
}
