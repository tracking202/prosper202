<?php

declare(strict_types=1);

namespace Prosper202\Delivery;

use Prosper202\Database\Connection;
use Prosper202\Database\SchemaReconciler;
use Prosper202\Database\Tables\MiscTables;

/** The delivery queue's table, for the 1.9.82 step and for installs stamped 1.9.82 before it was added. */
final class OutboxSchema
{
    /**
     * How far above the old webhook queue's ids the new ones start: a
     * receiver may tell deliveries apart by X-P202-Delivery alone, and rows
     * written to the old queue until the upgrade is done keep theirs.
     */
    private const ID_HEADROOM = 1000000;

    /** Read-only probe for the upgrade page and the locked repair. */
    public static function needsRepair(\mysqli $db): bool
    {
        try {
            (new Connection($db))->prepareWrite(
                'SELECT delivery_id, channel, endpoint_id, user_id, event_name, message_id, payload, status, attempts,
                    next_attempt_at, lease_until, replayed_at, last_status_code, last_response_body, created_at, updated_at
                 FROM 202_outbox LIMIT 0'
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
        $definition = MiscTables::outbox();
        try {
            if (!self::needsRepair($db)) {
                return true;
            }
            $reconciler = new SchemaReconciler(static fn (string $sql) => \_upgrade_query($sql));
            $done = \_upgrade_query($definition->createStatement . ' AUTO_INCREMENT=' . self::firstId($db)) !== false
                && $reconciler->reconcile($definition) && !self::needsRepair($db);
        } catch (\Throwable $error) {
            \_upgrade_note('the delivery queue: ' . $error->getMessage());
            $done = false;
        }
        if (!$done) {
            \_upgrade_note('Could not repair the delivery queue ' . $definition->tableName);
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
