<?php

declare(strict_types=1);

namespace Prosper202\Notifications;

use Prosper202\Database\Connection;
use Prosper202\Database\SchemaReconciler;
use Prosper202\Database\Tables\ConversionTables;

/** Repair the traffic-source outbox on installs already stamped 1.9.81. */
final class NotificationSchema
{
    /** Read-only probe for the upgrade page and the locked repair. */
    public static function needsRepair(\mysqli $db): bool
    {
        $conn = new Connection($db);
        foreach ([
            'SELECT acknowledgement_sequence, transport_lease_until FROM 202_notification_pending LIMIT 0',
            'SELECT user_id, last_sequence FROM 202_notification_ack_counters LIMIT 0',
        ] as $probe) {
            try {
                $conn->prepareWrite($probe)->close();
            } catch (\Throwable $error) {
                if (Connection::isMysqlError($error, 1054, '') || Connection::isMysqlError($error, 1146, '')) {
                    return true;
                }
                throw $error;
            }
        }

        return false;
    }

    /** Add missing outbox metadata while the caller holds the upgrade lock. */
    public static function repair(\mysqli $db): bool
    {
        if (!self::needsRepair($db)) {
            return true;
        }

        $reconciler = new SchemaReconciler(static fn (string $sql) => \_upgrade_query($sql));
        foreach ([ConversionTables::notificationPending(), ConversionTables::notificationAckCounters()] as $definition) {
            if (\_upgrade_query($definition->createStatement) === false || !$reconciler->reconcile($definition)) {
                \_upgrade_note('Could not repair the traffic-source outbox table ' . $definition->tableName);
                return false;
            }
        }

        return !self::needsRepair($db);
    }
}
