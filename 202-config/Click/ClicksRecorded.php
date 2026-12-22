<?php

declare(strict_types=1);

namespace Prosper202\Click;

use Prosper202\Database\Connection;
use Prosper202\Edge\EdgeLedger;

/**
 * The clicks this install ever recorded, as Settings and GET /system/info
 * show them: the click counter's, plus those an edge sent, whose ids the
 * counter never gave out. No click table is counted.
 */
final class ClicksRecorded
{
    /**
     * Null when the server does not say where the counter stands. MySQL 8
     * answers AUTO_INCREMENT from statistics up to a day old, so the last id
     * given out is read too.
     */
    public static function total(Connection $conn): ?int
    {
        $counter = $conn->fetchOne($conn->prepareRead(
            "SELECT GREATEST(`AUTO_INCREMENT` - 1, COALESCE((SELECT MAX(click_id) FROM 202_clicks_counter), 0)) AS clicks
             FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '202_clicks_counter'"
        ));
        if ($counter === null || $counter['clicks'] === null) {
            return null;
        }
        try {
            $edge = (new EdgeLedger($conn))->totals()['clicks_stored'];
        } catch (\Throwable $e) {
            // A database waiting for the upgrade that makes the table holds none.
            if (!Connection::isMysqlError($e, 1146, "doesn't exist")) {
                throw $e;
            }
            $edge = 0;
        }

        return max(0, (int) $counter['clicks']) + $edge;
    }
}
