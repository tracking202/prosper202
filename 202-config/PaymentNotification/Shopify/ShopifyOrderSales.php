<?php

declare(strict_types=1);

namespace Prosper202\PaymentNotification\Shopify;

use Prosper202\Database\Connection;

/** Locate a Shopify order on its original provider or verified generic sale. */
final class ShopifyOrderSales
{
    /**
     * @param list<int> $accounts
     * @param list<string> $orderIds
     * @return list<array<string, mixed>>
     */
    public static function find(Connection $conn, array $accounts, array $orderIds, bool $withCurrency = false): array
    {
        if ($accounts === [] || $orderIds === []) {
            return [];
        }
        $accountsIn = implode(',', array_fill(0, count($accounts), '?'));
        $ordersIn = implode(',', array_fill(0, count($orderIds), '?'));
        $currency = $withCurrency ? 'c.currency' : 'NULL AS currency';
        $sales = "SELECT c.conv_id, c.click_id, c.transaction_id, c.source, $currency, NULL AS receipt_hash
            FROM 202_conversion_logs c
            WHERE c.user_id IN ($accountsIn) AND c.source = 'shopify' AND c.transaction_id IN ($ordersIn)
              AND c.reverses_conv_id IS NULL AND c.deleted = 0";
        $confirmed = "SELECT c.conv_id, c.click_id, c.transaction_id, c.source, $currency, pc.receipt_hash
            FROM 202_provider_receipt_claims pc INNER JOIN 202_conversion_logs c
              ON pc.user_id = c.user_id AND pc.conv_id = c.conv_id AND pc.click_id = c.click_id
            WHERE pc.user_id IN ($accountsIn) AND pc.provider = 'shopify' AND pc.receipt_hash IN ($ordersIn)
              AND c.source <> 'shopify' AND c.reverses_conv_id IS NULL AND c.deleted = 0";
        $types = str_repeat('i', count($accounts)) . str_repeat('s', count($orderIds));
        $values = [...$accounts, ...$orderIds];
        try {
            $stmt = $conn->prepareWrite("$sales UNION ALL $confirmed ORDER BY conv_id");
            $types .= $types;
            $values = [...$values, ...$accounts, ...array_map(static fn (string $order): string => hash('sha256', $order), $orderIds)];
        } catch (\RuntimeException $failure) {
            if (!Connection::isMysqlError($failure, 1146, '')) {
                throw $failure;
            }
            $stmt = $conn->prepareWrite("$sales ORDER BY conv_id");
        }
        $conn->bind($stmt, $types, $values);

        return array_values(array_filter($conn->fetchAll($stmt), static fn (array $sale): bool =>
            $sale['source'] === 'shopify' || $sale['receipt_hash'] === hash('sha256', (string) $sale['transaction_id'])));
    }
}
