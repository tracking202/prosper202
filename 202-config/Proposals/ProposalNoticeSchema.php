<?php

declare(strict_types=1);

namespace Prosper202\Proposals;

use Prosper202\Database\Connection;
use Prosper202\Database\SchemaReconciler;
use Prosper202\Database\Tables\UserTables;

/** Repair the proposal notices table on installs stamped 1.9.82 before it, or a column of it, was added. */
final class ProposalNoticeSchema
{
    /** Read-only probe for the upgrade page and the locked repair. */
    public static function needsRepair(\mysqli $db): bool
    {
        try {
            (new Connection($db))->prepareWrite(
                'SELECT user_id, enabled, waiting, waiting_since, first_change_id, first_expires_at, sent_at, retry_at
                 FROM 202_proposal_notices LIMIT 0'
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
        $definition = UserTables::proposalNotices();
        $reconciler = new SchemaReconciler(static fn (string $sql) => \_upgrade_query($sql));
        if (\_upgrade_query($definition->createStatement) === false || !$reconciler->reconcile($definition)) {
            \_upgrade_note('Could not repair the proposal notices table ' . $definition->tableName);

            return false;
        }

        return !self::needsRepair($db);
    }
}
