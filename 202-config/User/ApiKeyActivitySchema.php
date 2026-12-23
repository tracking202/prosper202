<?php

declare(strict_types=1);

namespace Prosper202\User;

use Prosper202\Database\Connection;
use Prosper202\Database\Schema\SchemaDefinition;
use Prosper202\Database\SchemaReconciler;
use Prosper202\Database\Tables\UserTables;

/** Repair the key activity tables on installs stamped 1.9.82 before one of them, or a column of it, was added. */
final class ApiKeyActivitySchema
{
    /** Read-only probe for the upgrade page and the locked repair. */
    public static function needsRepair(\mysqli $db): bool
    {
        return self::damaged($db) !== [];
    }

    /** Add the missing tables or columns while the caller holds the upgrade lock. */
    public static function repair(\mysqli $db): bool
    {
        $reconciler = new SchemaReconciler(static fn (string $sql) => \_upgrade_query($sql));
        foreach (self::damaged($db) as $definition) {
            if (\_upgrade_query($definition->createStatement) === false || !$reconciler->reconcile($definition)) {
                \_upgrade_note('Could not repair the key activity table ' . $definition->tableName);

                return false;
            }
        }

        return !self::needsRepair($db);
    }

    /** @return list<SchemaDefinition> the tables that are missing or lack a column */
    private static function damaged(\mysqli $db): array
    {
        $damaged = [];
        foreach ([
            'SELECT key_hash, area, kind, user_id, first_at, last_at FROM 202_api_key_activity LIMIT 0' => UserTables::apiKeyActivity(...),
            'SELECT activity_id, user_id, label, key_start, revoked_by, revoked_at, listed FROM 202_api_key_revocations LIMIT 0' => UserTables::apiKeyRevocations(...),
        ] as $probe => $definition) {
            try {
                (new Connection($db))->prepareWrite($probe)->close();
            } catch (\Throwable $error) {
                if (!Connection::isMysqlError($error, 1054, '') && !Connection::isMysqlError($error, 1146, '')) {
                    throw $error;
                }
                $damaged[] = $definition();
            }
        }

        return $damaged;
    }
}
