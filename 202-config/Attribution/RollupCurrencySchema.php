<?php

declare(strict_types=1);

namespace Prosper202\Attribution;

use Prosper202\Database\Connection;
use Prosper202\Database\SchemaReconciler;
use Prosper202\Database\Tables\AttributionTables;

/**
 * The report rollup's sum for each currency (202_attribution_rollup.currency
 * and its place in the key, 202_attribution_rollup_state.unlabelled_currency)
 * on an install upgraded, or stamped 1.9.82, before it had one. No row is
 * summed again here: AttributionRollup::sync() finds the few hours that need it.
 */
final class RollupCurrencySchema
{
    /** Read-only probe for the upgrade page and the locked repair. */
    public static function needsRepair(\mysqli $db): bool
    {
        try {
            (new Connection($db))->prepareWrite('SELECT unlabelled_currency FROM 202_attribution_rollup_state LIMIT 0')->close();

            return !self::keyed($db);
        } catch (\Throwable $error) {
            if (Connection::isMysqlError($error, 1054, '') || Connection::isMysqlError($error, 1146, '')) {
                return true;
            }
            throw $error;
        }
    }

    /** Add what is missing while the caller holds the upgrade lock. */
    public static function repair(\mysqli $db): bool
    {
        if (!self::needsRepair($db)) {
            return true;
        }
        $reconciler = new SchemaReconciler(static fn (string $sql) => \_upgrade_query($sql));
        foreach ([AttributionTables::attributionRollup(), AttributionTables::attributionRollupState()] as $definition) {
            if (\_upgrade_query($definition->createStatement) === false || !$reconciler->reconcile($definition)) {
                \_upgrade_note('Could not add the currency to the report rollup table ' . $definition->tableName);

                return false;
            }
        }
        // The reconciler adds a column and never changes a key; an earlier
        // rung that reconciles this table leaves the column without it too.
        if (!self::keyed($db) && \_upgrade_query('ALTER TABLE `202_attribution_rollup` DROP PRIMARY KEY,'
            . ' ADD PRIMARY KEY (`user_id`,`part`,`dim`,`model_id`,`grain`,`bucket`,`key_null`,`dim_key`,`currency`)') === false) {
            \_upgrade_note('Could not add the currency to the key of 202_attribution_rollup');

            return false;
        }

        return !self::needsRepair($db);
    }

    /** Whether the rollup's primary key tells two currencies of one sum apart. */
    private static function keyed(\mysqli $db): bool
    {
        $conn = new Connection($db);
        $stmt = $conn->prepareWrite(
            "SELECT COUNT(*) AS n FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()
                AND TABLE_NAME = '202_attribution_rollup' AND INDEX_NAME = 'PRIMARY' AND COLUMN_NAME = 'currency'"
        );
        $row = $conn->fetchOne($stmt);
        if ($row === null) {
            throw new \RuntimeException('could not read the key of 202_attribution_rollup');
        }

        return (int) $row['n'] === 1;
    }
}
