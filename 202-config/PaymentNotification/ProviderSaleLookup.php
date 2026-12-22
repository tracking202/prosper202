<?php

declare(strict_types=1);

namespace Prosper202\PaymentNotification;

use Prosper202\Conversion\Ledger\ConversionSource;
use Prosper202\Database\Connection;

/** Locate a provider order on its original sale or a generic sale with its verified receipt. */
final class ProviderSaleLookup
{
    /**
     * @param list<int> $accounts
     * @param list<string> $orderIds
     * @return list<array<string, mixed>>
     */
    public static function find(Connection $conn, ConversionSource $provider, array $accounts, array $orderIds, bool $withCurrency = false): array
    {
        if ($accounts === [] || $orderIds === []) {
            return [];
        }
        $accountsIn = implode(',', array_fill(0, count($accounts), '?'));
        $ordersIn = implode(',', array_fill(0, count($orderIds), '?'));
        $currency = $withCurrency ? 'c.currency' : 'NULL AS currency';
        $sales = "SELECT c.conv_id, c.user_id, c.click_id, c.transaction_id, c.source, $currency, NULL AS receipt_hash
            FROM 202_conversion_logs c
            WHERE c.user_id IN ($accountsIn) AND c.source = ? AND c.transaction_id IN ($ordersIn)
              AND c.reverses_conv_id IS NULL AND c.deleted = 0";
        $confirmed = "SELECT c.conv_id, c.user_id, c.click_id, c.transaction_id, c.source, $currency, pc.receipt_hash
            FROM 202_provider_receipt_claims pc INNER JOIN 202_conversion_logs c
              ON pc.user_id = c.user_id AND pc.conv_id = c.conv_id AND pc.click_id = c.click_id
            WHERE pc.user_id IN ($accountsIn) AND pc.provider = ? AND pc.receipt_hash IN ($ordersIn)
              AND c.source IN ('postback','pixel','universal_pixel','api','subid_upload','revenue_upload','legacy_pixel')
              AND c.reverses_conv_id IS NULL AND c.deleted = 0";
        $types = str_repeat('i', count($accounts)) . str_repeat('s', count($orderIds) + 1);
        $values = [...$accounts, $provider->value, ...$orderIds];
        try {
            $stmt = $conn->prepareWrite("$sales UNION ALL $confirmed ORDER BY conv_id");
            $types .= $types;
            $values = [...$values, ...$accounts, $provider->value, ...array_map(static fn (string $order): string => hash('sha256', $order), $orderIds)];
        } catch (\RuntimeException $failure) {
            if (!Connection::isMysqlError($failure, 1146, '')) {
                throw $failure;
            }
            $stmt = $conn->prepareWrite("$sales ORDER BY conv_id");
        }
        $conn->bind($stmt, $types, $values);

        return array_values(array_filter($conn->fetchAll($stmt), static fn (array $sale): bool =>
            $sale['source'] === $provider->value || $sale['receipt_hash'] === hash('sha256', (string) $sale['transaction_id'])));
    }
}
