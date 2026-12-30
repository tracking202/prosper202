<?php

declare(strict_types=1);

namespace Prosper202\Delivery;

use Prosper202\Database\Connection;
use Prosper202\Database\Schema\TableRegistry;
use Prosper202\Database\Tables\MiscTables;

/**
 * Makes the delivery queue's table for the 1.9.82 step, numbered above the
 * old webhook queue. The step's table list makes the rest and the indexes; an
 * install stamped 1.9.82 before them takes the step again (PrereleaseRepair).
 */
final class OutboxSchema
{
    /**
     * How far above the old webhook queue's ids the new ones start: a
     * receiver may tell deliveries apart by X-P202-Delivery alone, and rows
     * written to the old queue until the upgrade is done keep theirs.
     */
    private const ID_HEADROOM = 1000000;

    /** Safe to run twice: a table that is there keeps its numbers. */
    public static function repair(\mysqli $db): bool
    {
        try {
            $made = \_upgrade_query(MiscTables::outbox()->createStatement . ' AUTO_INCREMENT=' . self::firstId($db)) !== false;
        } catch (\Throwable $error) {
            \_upgrade_note('the delivery queue: ' . $error->getMessage());
            $made = false;
        }
        if (!$made) {
            \_upgrade_note('Could not make the delivery queue ' . TableRegistry::OUTBOX);
        }

        return $made;
    }

    /** The first number of a table this makes: above every one of the old webhook queue's. */
    private static function firstId(\mysqli $db): int
    {
        $conn = new Connection($db);
        $last = $conn->fetchOne($conn->prepareWrite('SELECT MAX(delivery_id) AS id FROM 202_ltv_webhook_deliveries'));

        return ($last['id'] ?? null) === null ? 1 : (int) $last['id'] + self::ID_HEADROOM;
    }
}
