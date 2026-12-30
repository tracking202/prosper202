<?php

declare(strict_types=1);

namespace Prosper202\Conversion\PostbackAuth;

use Prosper202\Database\Connection;
use Prosper202\Database\SchemaReconciler;
use Prosper202\Database\Tables\ConversionTables;

/**
 * 202_saved_postbacks and 202_inbound_log.postback_id: what the 1.9.81 rung
 * runs, and what repairs a database an earlier 1.9.81 build stamped. Safe to
 * run again: a database that has both is left as it is.
 */
final class SavedPostbackSchema
{
    private const PROBES = [
        'SELECT postback_id, user_id, public_id, name, auth_mode, mode_is_own, token_required_from, switch_checked_at,'
            . ' created_at, updated_at, deleted_at FROM 202_saved_postbacks LIMIT 0',
        'SELECT postback_id FROM 202_inbound_log LIMIT 0',
    ];

    /** Read-only check for the upgrade page. */
    public static function needsRepair(\mysqli $db): bool
    {
        $conn = new Connection($db);
        foreach (self::PROBES as $probe) {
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

    /** Make what is missing, under the upgrade lock; false (noted) when something could not be made. */
    public static function repair(\mysqli $db): bool
    {
        if (!self::needsRepair($db)) {
            return true;
        }
        $reconciler = new SchemaReconciler(static fn (string $sql) => \_upgrade_query($sql));
        foreach ([ConversionTables::savedPostbacks(), ConversionTables::inboundLog()] as $definition) {
            if (\_upgrade_query($definition->createStatement) === false || !$reconciler->reconcile($definition)) {
                \_upgrade_note('could not bring ' . $definition->tableName . ' up to saved postbacks; the 1.9.81 upgrade will retry.');

                return false;
            }
        }

        return !self::needsRepair($db);
    }
}
