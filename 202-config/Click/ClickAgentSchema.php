<?php

declare(strict_types=1);

namespace Prosper202\Click;

use Prosper202\Database\Connection;
use Prosper202\Database\SchemaReconciler;
use Prosper202\Database\Tables\ClickTables;

/** Repair the click agents table on installs stamped 1.9.82 before it was added. */
final class ClickAgentSchema
{
    /** Read-only probe for the upgrade page and the locked repair. */
    public static function needsRepair(\mysqli $db): bool
    {
        try {
            (new Connection($db))->prepareWrite(
                'SELECT click_id, agent_id, proof FROM 202_click_agents LIMIT 0'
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
        $definition = ClickTables::clickAgents();
        $reconciler = new SchemaReconciler(static fn (string $sql) => \_upgrade_query($sql));
        if (\_upgrade_query($definition->createStatement) === false || !$reconciler->reconcile($definition)) {
            \_upgrade_note('Could not repair the click agents table ' . $definition->tableName);

            return false;
        }

        return !self::needsRepair($db);
    }
}
