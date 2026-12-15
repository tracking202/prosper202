<?php

declare(strict_types=1);

namespace Prosper202\PaymentNotification;

use Prosper202\Database\Connection;
use Prosper202\Database\SchemaReconciler;
use Prosper202\Database\Tables\ConversionTables;

/** Reconcile payment receipt and verification storage on early 1.9.81 installs. */
final class ProviderReceiptSchema
{
    /** Read-only check for the upgrade page. */
    public static function needsRepair(\mysqli $db): bool
    {
        $conn = new Connection($db);
        foreach ([
            'SELECT receipt_hash, payment_hash, conv_id FROM 202_provider_receipt_claims LIMIT 0',
            'SELECT receipt_hash, payment_hash FROM 202_provider_payment_aliases LIMIT 0',
            'SELECT uniquely_verified FROM 202_held_payment_notifications LIMIT 0',
        ] as $probe) {
            try {
                $conn->prepareWrite($probe)->close();
            } catch (\Throwable $failure) {
                if (Connection::isMysqlError($failure, 1146, '') || Connection::isMysqlError($failure, 1054, '')) {
                    return true;
                }
                throw $failure;
            }
        }
        return false;
    }

    /** Install missing receipt storage under the upgrade lock. */
    public static function repair(\mysqli $db): bool
    {
        if (!self::needsRepair($db)) {
            return true;
        }
        $reconciler = new SchemaReconciler(static fn (string $sql) => \_upgrade_query($sql));
        foreach ([
            ConversionTables::providerReceiptClaims(),
            ConversionTables::providerPaymentAliases(),
            ConversionTables::heldPaymentNotifications(),
        ] as $definition) {
            if (\_upgrade_query($definition->createStatement) === false || !$reconciler->reconcile($definition)) {
                \_upgrade_note('Could not repair payment receipt storage for ' . $definition->tableName);
                return false;
            }
        }

        return !self::needsRepair($db);
    }
}
