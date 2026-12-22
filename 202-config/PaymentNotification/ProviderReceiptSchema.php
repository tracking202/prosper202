<?php

declare(strict_types=1);

namespace Prosper202\PaymentNotification;

use Prosper202\Database\Connection;
use Prosper202\Database\SchemaReconciler;
use Prosper202\Database\Tables\ConversionTables;

/** Reconcile payment receipt and verification storage on early 1.9.81 installs. */
final class ProviderReceiptSchema
{
    /** These keys make repeated notifications refer to the same stored record. */
    private const array UNIQUE_KEYS = [
        '202_provider_receipt_claims' => [
            'receipt_owner' => ['user_id', 'provider', 'receipt_hash'],
            'payment_owner' => ['user_id', 'provider', 'payment_hash'],
        ],
        '202_provider_payment_aliases' => [
            'alias_owner' => ['user_id', 'provider', 'payment_hash'],
        ],
        '202_held_payment_notifications' => [
            'held_owner' => ['user_id', 'dedupe'],
        ],
    ];

    /** Read-only check for the upgrade page. */
    public static function needsRepair(\mysqli $db): bool
    {
        $conn = new Connection($db);
        if (!self::hasConfirmationState($conn) || !self::hasReceiptIndex($conn)) {
            return true;
        }
        foreach ([
            'SELECT user_id, provider, receipt_hash, payment_hash, click_id, conv_id FROM 202_provider_receipt_claims LIMIT 0',
            'SELECT user_id, provider, receipt_hash, payment_hash FROM 202_provider_payment_aliases LIMIT 0',
            'SELECT user_id, dedupe, uniquely_verified FROM 202_held_payment_notifications LIMIT 0',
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
        return self::missingUniqueKeys($conn) !== [];
    }

    /**
     * A named index can be nonunique or cover a different set of columns.
     * Accept a custom key in any order if it enforces the same identity.
     *
     * @return list<string> DDL for missing keys, using only fixed schema names.
     */
    private static function missingUniqueKeys(Connection $conn): array
    {
        $changes = [];
        foreach (self::UNIQUE_KEYS as $table => $required) {
            $indexes = [];
            $stmt = $conn->prepareWrite("SHOW INDEX FROM `$table`");
            foreach ($conn->fetchAll($stmt) as $row) {
                $key = (string) $row['Key_name'];
                $indexes[$key][] = (int) $row['Non_unique'] === 0 && $row['Sub_part'] === null
                    ? (string) $row['Column_name'] : '';
            }
            foreach ($indexes as &$columns) {
                sort($columns);
            }
            unset($columns);
            foreach ($required as $name => $wanted) {
                $sorted = $wanted;
                sort($sorted);
                if (in_array($sorted, $indexes, true)) {
                    continue;
                }
                $primary = ($name === 'receipt_owner' || $name === 'alias_owner') && !isset($indexes['PRIMARY']);
                $key = $primary ? 'PRIMARY KEY' : "UNIQUE KEY `$name`";
                $changes[] = "ALTER TABLE `$table` ADD $key (`" . implode('`,`', $wanted) . "`)";
            }
        }

        return $changes;
    }

    /** Install missing confirmation and receipt storage under the upgrade lock. */
    public static function repair(\mysqli $db): bool
    {
        if (!self::needsRepair($db)) {
            return true;
        }
        $conn = new Connection($db);
        if (!self::hasConfirmationState($conn)
            && \_upgrade_query("ALTER TABLE `202_conversion_logs` ADD COLUMN `maxx_paid_confirmed`"
                . " tinyint(1) unsigned NOT NULL DEFAULT '0' AFTER `ingested_at`") === false) {
            \_upgrade_note('Could not repair Maxx payment confirmation state.');
            return false;
        }
        if (!self::hasReceiptIndex($conn)
            && \_upgrade_query('ALTER TABLE `202_conversion_logs` ADD KEY `provider_receipt` (`user_id`,`source`,`transaction_id`)') === false) {
            \_upgrade_note('Could not repair the historical provider receipt index.');
            return false;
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

        foreach (self::missingUniqueKeys($conn) as $sql) {
            // An existing conflict needs operator reconciliation. Never
            // rewrite or discard receipts to force the constraint to fit.
            if (\_upgrade_query($sql) === false) {
                \_upgrade_note('Could not restore payment receipt uniqueness. Check for conflicting records before retrying.');
                return false;
            }
        }

        return !self::needsRepair($db);
    }

    private static function hasConfirmationState(Connection $conn): bool
    {
        $stmt = $conn->prepareWrite("SHOW COLUMNS FROM 202_conversion_logs WHERE Field = 'maxx_paid_confirmed'");

        return $conn->fetchOne($stmt) !== null;
    }

    private static function hasReceiptIndex(Connection $conn): bool
    {
        $stmt = $conn->prepareWrite("SHOW INDEX FROM 202_conversion_logs WHERE Key_name = 'provider_receipt'");

        return $conn->fetchOne($stmt) !== null;
    }
}
