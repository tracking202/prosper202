<?php

declare(strict_types=1);

namespace Prosper202\Conversion\Ledger;

use Prosper202\Database\Connection;

/**
 * Which sale a transaction id names on a click, for the source naming it.
 *
 * A network sends one id per sale, and its payment notification and its
 * postback for that sale both name it, so a sale is keyed tx:<id> whatever
 * path reports it and the second report is the first's duplicate. Two
 * payment platforms are two namespaces, though: a JVZoo sale and a Zaxaa
 * sale on one click can carry the same id, and under one key the second
 * was refused (another amount) or merged into the first (the same amount),
 * and its refund took back the other platform's sale. So a platform's sale
 * is keyed tx:<id> unless another platform's sale holds that key on the
 * click, and ptx:<platform>:<id> then (key()); and what a platform's
 * reversal takes back is its own sale under the id, or, with none of its
 * own, one no other platform recorded (restriction(), order()).
 *
 * A verified receipt can bind the shared postback row to one platform.
 * Another platform must then use its own key. Generic reversals prefer
 * the transaction sale over unrelated goal outcomes on the same click.
 *
 * One event of a click can reach several goals, each with a row of its own
 * under the event's transaction id. A reversal no payment platform sent
 * takes back every paid one of them, so its target names them all (`event`),
 * and a tracked goal's row, which paid nothing, is never one (`unpaid` when
 * the id has no other).
 *
 * @phpstan-type ReversalTarget array{sale:?array<string, mixed>, claimed:bool, manual_direct:bool, event:list<array<string, mixed>>, unpaid:bool}
 */
final class TransactionSale
{
    private function __construct()
    {
    }

    /**
     * The key a sale under this transaction id takes on the click. Read under
     * the click's lock (the writer's), so two platforms' first sales cannot
     * both read the key free.
     */
    public static function key(Connection $conn, int $clickId, string $transactionId, ConversionSource $source): string
    {
        $shared = DedupeKey::transaction($transactionId);
        if (!$source->isPaymentProvider()) {
            return $shared;
        }
        // From the primary, as the writer reads its duplicates; deleted rows
        // keep their key, so they are read too.
        $stmt = $conn->prepareWrite('SELECT source, user_id, conv_id FROM 202_conversion_logs WHERE click_id = ? AND dedupe_key = ? LIMIT 1');
        $conn->bind($stmt, 'is', [$clickId, $shared]);
        $holder = $conn->fetchOne($stmt);
        if ($holder === null) {
            return $shared;
        }
        $holderSource = ConversionSource::tryFrom((string) $holder['source']);
        if ($holderSource === $source) {
            return $shared;
        }
        if (!$holderSource?->isPaymentProvider() && !self::ownedByAnother(
            $conn,
            (int) $holder['user_id'],
            $clickId,
            (int) $holder['conv_id'],
            $source
        )) {
            return $shared;
        }

        return DedupeKey::providerTransaction($source, $transactionId);
    }

    /**
     * The original conversion stays a postback even after a provider verifies
     * it. Read without a lock: a conversion is claimed only under its click's
     * lock, which the writers hold (CLAUDE.md #36).
     */
    public static function ownedByAnother(
        Connection $conn,
        int $user,
        int $click,
        int $conversion,
        ConversionSource $source
    ): bool {
        try {
            $stmt = $conn->prepareWrite("SELECT 1 FROM 202_provider_receipt_claims
                WHERE user_id = ? AND click_id = ? AND conv_id = ? AND provider <> ? LIMIT 1");
            $conn->bind($stmt, 'iiis', [$user, $click, $conversion, $source->value]);

            return $conn->fetchOne($stmt) !== null;
        } catch (\RuntimeException $failure) {
            if (!Connection::isMysqlError($failure, 1146, '')) {
                throw $failure;
            }
            // Historical installations can have direct sales without a claim table.
            return false;
        }
    }

    /**
     * A verified provider receipt fixes the reversal's ledger row. A claim
     * on another click, or a claim left behind by a removed row, prevents
     * automatic fallback to another conversion with the same transaction.
     *
     * @return ReversalTarget
     */
    public static function reversalTarget(
        Connection $conn,
        int $user,
        int $click,
        string $transaction,
        ConversionSource $source,
        bool $withCurrency,
        bool $lockClaim = false,
        bool $allowHistoricalDirect = false,
    ): array {
        $currency = $withCurrency ? 'c.currency' : 'NULL AS currency';
        $columns = "c.conv_id, c.click_payout, c.conv_time, c.deleted, c.source, c.payable, c.superseded_reason, $currency";
        $historicalDirect = false;
        if ($source->isPaymentProvider()) {
            try {
                $claim = $conn->prepareWrite("SELECT p.click_id AS receipt_click_id, $columns
                    FROM 202_provider_receipt_claims p LEFT JOIN 202_conversion_logs c
                      ON c.user_id = p.user_id AND c.click_id = p.click_id AND c.conv_id = p.conv_id
                      AND c.click_id = ? AND c.transaction_id = ? AND c.reverses_conv_id IS NULL
                      AND c.payable = 1 AND c.superseded_by IS NULL AND COALESCE(c.superseded_reason, '') = ''
                    WHERE p.user_id = ? AND p.provider = ? AND p.receipt_hash = ?" . ($lockClaim ? ' FOR UPDATE' : ''));
                $conn->bind($claim, 'isiss', [$click, $transaction, $user, $source->value, hash('sha256', $transaction)]);
                $claimed = $conn->fetchOne($claim);
                if ($claimed !== null) {
                    // Inbound Log can explicitly select a historical direct
                    // sale on another click for an ambiguous old Shopify order.
                    $historicalDirect = $allowHistoricalDirect && $source === ConversionSource::SHOPIFY
                        && (int) $claimed['receipt_click_id'] !== $click;
                    if (!$historicalDirect) {
                        $ambiguous = $claimed['conv_id'] !== null && self::ownedByAnother(
                            $conn, $user, $click, (int) $claimed['conv_id'], $source
                        );
                        return ['sale' => $claimed['conv_id'] === null || $ambiguous ? null : $claimed, 'claimed' => true,
                            'manual_direct' => $allowHistoricalDirect, 'event' => [], 'unpaid' => false];
                    }
                }
            } catch (\RuntimeException $failure) {
                if (!Connection::isMysqlError($failure, 1146, '')) {
                    throw $failure;
                }
                // Older installs have provider sales on file without a receipt table.
            }
        }

        $direct = $historicalDirect ? ' AND c.source = ' . self::quoted($source) : '';
        // A goal can reuse a receipt string without being its payment.
        // Prefer the exact shared key, retaining historical direct provider
        // rows and explicit non-provider reversals of a standalone goal.
        // A negative row is a refund that came before its sale, never a sale.
        $stmt = $conn->prepareWrite("SELECT $columns, c.dedupe_key FROM 202_conversion_logs c
            WHERE c.user_id = ? AND c.click_id = ? AND c.transaction_id = ? AND c.reverses_conv_id IS NULL AND c.click_payout >= 0"
            . self::restriction('c.source', $source) . $direct . ' ORDER BY ' . self::order('c.', $source) . ' LIMIT 1'
            . ($lockClaim ? ' FOR UPDATE' : ''));
        $shared = DedupeKey::transaction($transaction);
        $conn->bind($stmt, 'iiss', [$user, $click, $transaction, $shared]);
        $sale = $conn->fetchOne($stmt);
        if ($sale !== null && $source->isPaymentProvider() && $sale['source'] !== $source->value
            && ($sale['dedupe_key'] !== $shared || in_array($sale['source'], ['goal', 'app_install', 'legacy_baseline'], true)
                || self::ownedByAnother($conn, $user, $click, (int) $sale['conv_id'], $source))) {
            // Do not let the carried-value fallback debit a different owner.
            return ['sale' => null, 'claimed' => true, 'manual_direct' => $allowHistoricalDirect, 'event' => [], 'unpaid' => false];
        }
        $rows = [];
        $unpaid = false;
        $event = $sale !== null && !$source->isPaymentProvider() ? DedupeKey::goalEvent((string) $sale['dedupe_key']) : null;
        if ($event !== null) {
            $unpaid = !self::paidGoalRow($sale);
            $rows = $unpaid || (int) $sale['deleted'] === 1 ? [] : self::eventRows($conn, $user, $click, $transaction, $event, $columns, $lockClaim);
            $sale = $unpaid ? null : $sale;
        }

        return ['sale' => $sale, 'claimed' => $historicalDirect, 'manual_direct' => $allowHistoricalDirect, 'event' => $rows, 'unpaid' => $unpaid];
    }

    /**
     * The live paid rows one goal event wrote under a transaction id.
     *
     * @return list<array<string, mixed>>
     */
    private static function eventRows(Connection $conn, int $user, int $click, string $transaction, string $event, string $columns, bool $lock): array
    {
        $stmt = $conn->prepareWrite("SELECT $columns, c.dedupe_key FROM 202_conversion_logs c
            WHERE c.user_id = ? AND c.click_id = ? AND c.transaction_id = ? AND c.reverses_conv_id IS NULL
              AND c.source = ? AND c.payable = 1 AND c.deleted = 0 ORDER BY c.conv_id"
            . ($lock ? ' FOR UPDATE' : ''));
        $conn->bind($stmt, 'iiss', [$user, $click, $transaction, ConversionSource::GOAL->value]);

        return array_values(array_filter(
            $conn->fetchAll($stmt),
            static fn (array $row): bool => self::paidGoalRow($row) && DedupeKey::goalEvent((string) $row['dedupe_key']) === $event
        ));
    }

    /**
     * The reversals, deleted ones too, of the paid goal rows the event of
     * $row wrote under a transaction id, in the order they were recorded.
     * One of a row deleted since is among them: its refund was still taken.
     *
     * @param array<string, mixed> $row from ReversalTarget's `event`
     * @return list<array<string, mixed>> with the reversed row's amount as sale_payout
     */
    public static function eventReversals(Connection $conn, int $user, int $click, string $transaction, array $row): array
    {
        $event = DedupeKey::goalEvent((string) $row['dedupe_key']);
        $stmt = $conn->prepareWrite('SELECT r.conv_id, r.reverses_conv_id, r.dedupe_key, r.deleted, r.click_payout,
              c.click_payout AS sale_payout, c.dedupe_key AS sale_key, c.payable, c.superseded_reason
            FROM 202_conversion_logs r
            JOIN 202_conversion_logs c ON c.conv_id = r.reverses_conv_id AND c.user_id = r.user_id AND c.click_id = r.click_id
            WHERE r.click_id = ? AND r.user_id = ? AND c.transaction_id = ? AND c.source = ? ORDER BY r.conv_id');
        $conn->bind($stmt, 'iiss', [$click, $user, $transaction, ConversionSource::GOAL->value]);

        return array_values(array_filter(
            $conn->fetchAll($stmt),
            static fn (array $reversal): bool => self::paidGoalRow($reversal) && DedupeKey::goalEvent((string) $reversal['sale_key']) === $event
        ));
    }

    /**
     * Whether a goal row stands for money: a paid goal's, and not one the
     * goals engine replaced by another outcome.
     *
     * @param array<string, mixed> $row
     */
    private static function paidGoalRow(array $row): bool
    {
        return (int) $row['payable'] === 1
            && !in_array($row['superseded_reason'], [SupersededReason::REPLAY->value, SupersededReason::REEVALUATION->value], true);
    }

    /**
     * @param ReversalTarget $target
     * @return array{conv_id:?int, currency:?string, claimed:bool, manual_direct:bool}
     */
    public static function reversalExpectation(array $target): array
    {
        return [
            'conv_id' => isset($target['sale']['conv_id']) ? (int) $target['sale']['conv_id'] : null,
            'currency' => $target['sale']['currency'] ?? null,
            'claimed' => $target['claimed'],
            'manual_direct' => $target['manual_direct'],
        ];
    }

    /**
     * ' AND …' leaving out the rows another payment platform recorded, for a
     * query of the sales (or the reversals) a transaction id names on a
     * click; '' for a source that names no platform, which reads them all.
     * $column is the source column as the query names it ("s.source").
     */
    public static function restriction(string $column, ConversionSource $source): string
    {
        if (!$source->isPaymentProvider()) {
            return '';
        }
        $platforms = array_values(array_filter(
            ConversionSource::cases(),
            static fn (ConversionSource $s): bool => $s->isPaymentProvider()
        ));

        return ' AND (' . $column . ' = ' . self::quoted($source) . ' OR ' . $column . ' NOT IN ('
            . implode(', ', array_map(self::quoted(...), $platforms)) . '))';
    }

    /**
     * The ORDER BY that picks the sale: the platform's own first, then the
     * shared transaction key, then the earliest. With no platform, a paid
     * row before a tracked one, a live one before a deleted one, and an
     * outcome that stands before one the goals engine replaced.
     * $prefix is the table's alias with its dot ("s."), or ''.
     */
    public static function order(string $prefix, ConversionSource $source): string
    {
        $own = $source->isPaymentProvider() ? $prefix . 'source = ' . self::quoted($source) . ' DESC, ' : '';

        $paid = $source->isPaymentProvider() ? '' : $prefix . 'payable DESC, ' . $prefix . 'deleted, COALESCE(' . $prefix
            . "superseded_reason, '') IN ('" . SupersededReason::REPLAY->value . "', '" . SupersededReason::REEVALUATION->value . "'), ";

        return $own . $prefix . 'dedupe_key = ? DESC, ' . $paid . $prefix . 'conv_id';
    }

    /** A source as an SQL string: its values are fixed lower-case words. */
    private static function quoted(ConversionSource $source): string
    {
        if (preg_match('/^[a-z][a-z0-9_]*$/D', $source->value) !== 1) {
            throw new \LogicException('source "' . $source->value . '" is not a plain word');
        }

        return "'" . $source->value . "'";
    }
}
