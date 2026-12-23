<?php

declare(strict_types=1);

namespace Prosper202\Delivery;

use Prosper202\Database\Connection;
use Prosper202\Database\Schema\TableRegistry;
use Prosper202\Database\SchemaReconciler;
use Prosper202\Database\Tables\ConversionTables;
use Prosper202\Database\Tables\MiscTables;

/**
 * The delivery queue's tables and the indexes the senders and DeliveryLog
 * read the three queues by, for the 1.9.82 step and for installs stamped
 * 1.9.82 before they were added.
 */
final class OutboxSchema
{
    /**
     * How far above the old webhook queue's ids the new ones start: a
     * receiver may tell deliveries apart by X-P202-Delivery alone, and rows
     * written to the old queue until the upgrade is done keep theirs.
     */
    private const ID_HEADROOM = 1000000;

    /** The indexes added to the queues, by table. */
    private const INDEXES = [
        TableRegistry::OUTBOX => ['endpoint_due', 'queued'],
        TableRegistry::DESTINATION_DELIVERIES => ['user_log', 'user_status', 'receiver_due'],
        TableRegistry::NOTIFICATION_PENDING => ['user_status', 'receiver_due'],
    ];

    /** Read-only probe for the upgrade page and the locked repair. */
    public static function needsRepair(\mysqli $db): bool
    {
        $conn = new Connection($db);

        return self::queueNeedsRepair($conn) || self::indexesNeedRepair($conn);
    }

    private static function indexesNeedRepair(Connection $conn): bool
    {
        foreach (self::INDEXES as $table => $indexes) {
            try {
                $held = array_column($conn->fetchAll($conn->prepareWrite('SHOW INDEX FROM `' . $table . '`')), 'Key_name');
            } catch (\Throwable $error) {
                // Not this repair's table: its reader names it, and the pages that do without it still answer.
                if (Connection::isMysqlError($error, 1146, '')) {
                    continue;
                }
                throw $error;
            }
            if (array_diff($indexes, $held) !== []) {
                return true;
            }
        }

        return false;
    }

    private static function queueNeedsRepair(Connection $conn): bool
    {
        try {
            $conn->prepareWrite(
                'SELECT delivery_id, channel, endpoint_id, user_id, event_name, message_id, payload, status, attempts,
                    next_attempt_at, lease_until, replayed_at, first_failed_at, last_status_code, last_response_body, created_at, updated_at
                 FROM 202_outbox LIMIT 0'
            )->close();
            $conn->prepareWrite(
                'SELECT channel, receiver_id, user_id, standing, tried_at, failing_since, failures
                 FROM 202_delivery_receivers LIMIT 0'
            )->close();
        } catch (\Throwable $error) {
            if (Connection::isMysqlError($error, 1054, '') || Connection::isMysqlError($error, 1146, '')) {
                return true;
            }
            throw $error;
        }

        return false;
    }

    /** Add the missing table, columns or indexes while the caller holds the upgrade lock. */
    public static function repair(\mysqli $db): bool
    {
        try {
            $conn = new Connection($db);
            $reconciler = new SchemaReconciler(static fn (string $sql) => \_upgrade_query($sql));
            $done = true;
            if (self::queueNeedsRepair($conn)) {
                $queue = MiscTables::outbox();
                $done = \_upgrade_query($queue->createStatement . ' AUTO_INCREMENT=' . self::firstId($db)) !== false
                    && $reconciler->reconcile($queue);
                $receivers = MiscTables::deliveryReceivers();
                $done = \_upgrade_query($receivers->createStatement) !== false && $reconciler->reconcile($receivers) && $done;
            }
            if (self::indexesNeedRepair($conn)) {
                foreach ([MiscTables::outbox(), ConversionTables::destinationDeliveries(), ConversionTables::notificationPending()] as $definition) {
                    $done = \_upgrade_query($definition->createStatement) !== false && $reconciler->reconcile($definition) && $done;
                }
            }
            $done = $done && !self::needsRepair($db);
        } catch (\Throwable $error) {
            \_upgrade_note('the delivery queue: ' . $error->getMessage());
            $done = false;
        }
        if (!$done) {
            \_upgrade_note('Could not repair the delivery queue ' . TableRegistry::OUTBOX . ', ' . TableRegistry::DELIVERY_RECEIVERS . ' or the indexes the queues are read by');
        }

        return $done;
    }

    /** The first number of a table this makes: above every one of the old webhook queue's. */
    private static function firstId(\mysqli $db): int
    {
        $conn = new Connection($db);
        $last = $conn->fetchOne($conn->prepareWrite('SELECT MAX(delivery_id) AS id FROM 202_ltv_webhook_deliveries'));

        return ($last['id'] ?? null) === null ? 1 : (int) $last['id'] + self::ID_HEADROOM;
    }
}
