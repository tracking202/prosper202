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
 *
 * What the ledger took back is sent whole, and Maxx does the counting: it takes
 * a refund off once per conv_id, so that names the refund and not its row (firstRow()).
 */
final class MaxxRefund
{
    private const EVENT = 'conversion.recorded';

    /**
     * Queue it in the ledger write's transaction, under the click's lock.
     *
     * One refund is one conversion.recorded. A sale that goals recorded has a
     * row for each paid goal its event reached, and its refund reverses each:
     * those are its parts, and Maxx is sent their sum.
     *
     * @param non-empty-list<array{reversal: int, sale: int, units: int}> $parts each reversal's row, its sale's, and what the ledger took back
     * @param string $reference the refund's, as in its dedupe keys
     */
    public static function queue(Connection $conn, int $user, array $parts, int $at, string $reference): void
    {
        $webhook = self::pairedWebhook($conn, $user);
        if ($webhook === null) {
            return;
        }
        // Maxx holds the order as the first of its sales it was sent.
        usort($parts, static fn (array $a, array $b): int => $a['sale'] <=> $b['sale']);
        $sale = null;
        $taken = [];
        foreach ($parts as $part) {
            $sold = self::sentSale($conn, $user, $part['sale']);
            if ($sold === null || $part['units'] <= 0) {
                continue; // a refund of 0 would read as a sale of 0
            }
            if (ConsentWithheld::ofConversion($conn, $user, (int) $sold['click_id'], $part['sale'])) {
                return;
            }
            $sale ??= $sold;
            if ($sold['currency'] !== $sale['currency']) {
                error_log('The refund by conversion ' . $part['reversal'] . ' of user ' . $user . ' was not sent to Maxx: it is in '
                    . $sold['currency'] . ', and Maxx holds its order in ' . $sale['currency']);
                continue;
            }
            $taken[] = $part;
        }
        if ($sale === null || $taken === []) {
            return;
        }
        $click = (int) $sale['click_id'];
        $refund = self::firstRow($conn, $user, $click, (string) $sale['transaction_id'], $reference, $taken[0]['reversal']);
        (new MysqlWebhookRepository($conn))->enqueueTo($user, $webhook, self::EVENT, [
            'bridge_version' => EventBridge::BRIDGE_VERSION,
            'install' => EventBridge::installContext($conn, $user),
            'payload' => self::rowFields($taken) + [
                'paid_order' => false,
                'idempotency_key' => $click . ':' . $sale['transaction_id'] . ':refund:' . $refund,
                'click_id' => $click,
                'transaction_id' => (string) $sale['transaction_id'],
                'conv_id' => $refund,
                'campaign_id' => (int) $sale['campaign_id'],
                'currency' => (string) $sale['currency'],
                'conv_time' => $at,
                'click_time' => (int) $sale['click_time'],
                'consent_withheld' => false,
            ],
            'ext' => new \stdClass(),
        ]);
    }

    /**
     * The payload's fields that follow from the rows sent: their sum, and the
     * rows the dispatcher rechecks. `parts` is there only when there are several.
     *
     * @param non-empty-list<array{reversal: int, sale: int, units: int}> $parts
     * @return array<string, mixed>
     */
    private static function rowFields(array $parts): array
    {
        $fields = static fn (array $part): array => [
            'reversal_conv_id' => $part['reversal'],
            'reverses_conv_id' => $part['sale'],
            'payout' => (float) Amount::fromUnits(-$part['units']),
        ];
        $sum = ['units' => array_sum(array_column($parts, 'units'))] + $parts[0];

        return $fields($sum) + (count($parts) > 1 ? ['parts' => array_map($fields, $parts)] : []);
    }

    /**
     * The ledger rows a queued refund is rechecked by: each reversal, its
     * sale and what it took back. Null when the payload is not a refund, and
     * why it is set aside when it is one that does not name them.
     *
     * @param array<string, mixed> $payload
     * @return non-empty-list<array{reversal: int, sale: int, units: int}>|string|null
     */
    public static function rowsOf(array $payload): array|string|null
    {
        if (!array_key_exists('reverses_conv_id', $payload)) {
            return null;
        }
        $parts = array_key_exists('parts', $payload) ? $payload['parts'] : [$payload];
        if (!is_array($parts) || $parts === []) {
            return 'refund suppressed: its parts name no conversions';
        }
        $rows = [];
        foreach ([$payload, ...array_values($parts)] as $part) {
            $sale = is_array($part) ? $part['reverses_conv_id'] ?? null : null;
            if (!is_int($sale) || $sale <= 0) {
                return 'refund suppressed: its reverses_conv_id names no sale';
            }
            $reversal = $part['reversal_conv_id'] ?? null;
            if (!is_int($reversal) || $reversal <= 0) {
                return 'refund suppressed: its reversal_conv_id names no conversion';
            }
            $payout = $part['payout'] ?? null;
            if ((!is_int($payout) && !is_float($payout)) || $payout >= 0) {
                return 'refund suppressed: its payout is not an amount taken back';
            }
            $rows[] = ['reversal' => $reversal, 'sale' => $sale, 'units' => -Amount::toUnits($payout)];
        }

        return array_slice($rows, 1);
    }

    /**
     * A queued body without the parts undone since: Maxx is sent what the
     * others took back. Null when none is left.
     *
     * @param non-empty-list<array{reversal: int, sale: int, units: int}> $parts from rowsOf()
     */
    public static function bodyLeft(Connection $conn, int $user, array $parts, string $body): ?string
    {
        $left = array_values(array_filter($parts, static fn (array $part): bool => !self::undone($conn, $user, $part['reversal'])));
        if ($left === []) {
            return null;
        }
        if (count($left) === count($parts)) {
            return $body;
        }
        $envelope = json_decode($body, false, 512, JSON_THROW_ON_ERROR);
        unset($envelope->data->payload->parts);
        foreach (self::rowFields($left) as $field => $value) {
            $envelope->data->payload->{$field} = $value;
        }

        return json_encode($envelope, JSON_THROW_ON_ERROR);
    }

    /** Whether the reversal was deleted while its sale stands, so the sale credits the money again. */
    private static function undone(Connection $conn, int $user, int $convId): bool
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
     * The first row this refund has under the transaction id, deleted or not.
     * A refund that came between a goal and its payment reversed the goal's
     * row, and sent again it reverses the payment's under the same reference.
     * Only Maxx knows whether the first reached it.
     */
    private static function firstRow(Connection $conn, int $user, int $click, string $transaction, string $reference, int $convId): int
    {
        $stmt = $conn->prepareWrite('SELECT MIN(r.conv_id) AS first_row
            FROM 202_conversion_logs r
            JOIN 202_conversion_logs s ON s.conv_id = r.reverses_conv_id AND s.user_id = r.user_id
            WHERE r.click_id = ? AND r.user_id = ? AND s.transaction_id = ?
              AND r.dedupe_key = CONCAT(\'rev:\', r.reverses_conv_id, \':\', ?)');
        $conn->bind($stmt, 'iiss', [$click, $user, $transaction, $reference]);

        return (int) ($conn->fetchOne($stmt)['first_row'] ?? $convId);
    }
}
