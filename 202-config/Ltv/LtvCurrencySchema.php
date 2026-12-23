<?php

declare(strict_types=1);

namespace Prosper202\Ltv;

use Prosper202\Database\Connection;
use Prosper202\Database\SchemaReconciler;
use Prosper202\Database\Tables\LtvTables;

/**
 * The user_currency keys LtvCurrencies reads, on an install stamped 1.9.82
 * before they were added. The reads answer the same without them, from a scan
 * of the account's revenue events and subscriptions.
 */
final class LtvCurrencySchema
{
    /** Read-only probe for the upgrade page and the locked repair. */
    public static function needsRepair(\mysqli $db): bool
    {
        $conn = new Connection($db);
        $keyed = $conn->fetchAll($conn->prepareWrite(
            "SELECT DISTINCT TABLE_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()
                AND TABLE_NAME IN ('202_revenue_events', '202_subscriptions') AND INDEX_NAME = 'user_currency'"
        ));

        return count($keyed) !== 2;
    }

    /** Add what is missing while the caller holds the upgrade lock. */
    public static function repair(\mysqli $db): bool
    {
        if (!self::needsRepair($db)) {
            return true;
        }
        $reconciler = new SchemaReconciler(static fn (string $sql) => \_upgrade_query($sql));
        foreach ([LtvTables::revenueEvents(), LtvTables::subscriptions()] as $definition) {
            if (\_upgrade_query($definition->createStatement) === false || !$reconciler->reconcile($definition)) {
                \_upgrade_note('Could not add the currency key to the customer revenue table ' . $definition->tableName);

                return false;
            }
        }

        return !self::needsRepair($db);
    }
}
