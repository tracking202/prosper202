<?php

declare(strict_types=1);

namespace Prosper202\HostSurvey;

use Prosper202\Database\Connection;
use Prosper202\Database\SchemaReconciler;
use Prosper202\Database\Schema\TableRegistry;
use Prosper202\Database\Tables\SecretTables;

/** Adds the hosting survey's table on an install stamped 1.9.82 before the 1.9.82 step had it. */
final class HostSurveySchema
{
    /** Read-only probe for the upgrade page and the locked repair. */
    public static function needsRepair(\mysqli $db): bool
    {
        try {
            (new Connection($db))->prepareWrite(
                'SELECT survey_id, answer, panel, container, php, db_server, answered_at, answered_by, tries, tried_at,'
                . ' sent_at FROM ' . TableRegistry::HOST_SURVEY . ' LIMIT 0'
            )->close();
        } catch (\Throwable $error) {
            if (Connection::isMysqlError($error, 1054, '') || Connection::isMysqlError($error, 1146, '')) {
                return true;
            }
            throw $error;
        }

        return false;
    }

    /** Add the missing table or columns while the caller holds the upgrade lock. */
    public static function repair(\mysqli $db): bool
    {
        if (!self::needsRepair($db)) {
            return true;
        }
        $definition = SecretTables::hostSurvey();
        $reconciler = new SchemaReconciler(static fn (string $sql) => \_upgrade_query($sql));
        if (\_upgrade_query($definition->createStatement) === false || !$reconciler->reconcile($definition)) {
            \_upgrade_note('Could not add the hosting survey table ' . $definition->tableName);

            return false;
        }

        return !self::needsRepair($db);
    }
}
