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
            'SELECT acknowledgement_sequence, transport_lease_until, attempt_evidence FROM 202_notification_pending LIMIT 0',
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

        $behind = $conn->prepareWrite(
            'SELECT 1 FROM 202_notification_pending AS n
             LEFT JOIN 202_notification_ack_counters AS c ON c.user_id = n.user_id
             WHERE n.acknowledgement_sequence > COALESCE(c.last_sequence, 0) LIMIT 1'
        );
        return $conn->fetchOne($behind) !== null;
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

        // A restored or recreated counter must never reuse a persisted sequence.
        $seeded = \_upgrade_query(
            'INSERT INTO 202_notification_ack_counters (user_id, last_sequence)
             SELECT observed.user_id, observed.last_sequence
             FROM (
                 SELECT user_id, MAX(acknowledgement_sequence) AS last_sequence
                 FROM 202_notification_pending WHERE acknowledgement_sequence IS NOT NULL
                 GROUP BY user_id
             ) AS observed
             ON DUPLICATE KEY UPDATE last_sequence = GREATEST(
                 202_notification_ack_counters.last_sequence, observed.last_sequence
             )'
        );
        if ($seeded === false) {
            \_upgrade_note('Could not restore the traffic-source acknowledgement counters');
            return false;
        }

        return !self::needsRepair($db);
    }
}
