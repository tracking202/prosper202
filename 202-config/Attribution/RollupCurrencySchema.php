<?php

declare(strict_types=1);

namespace Prosper202\Attribution;

use Prosper202\Database\Connection;

/**
 * The currency's place in the key of 202_attribution_rollup, on an install
 * upgraded, or stamped 1.9.82, before the report rollup kept a sum for each
 * currency. The 1.9.82 step's table list adds the column, and
 * 202_attribution_rollup_state.unlabelled_currency; it never changes a key.
 * No row is summed again here: AttributionRollup::sync() finds the few hours
 * that need it.
 */
final class RollupCurrencySchema
{
    /** Put the currency in the key while the caller holds the upgrade lock. */
    public static function repair(\mysqli $db): bool
    {
        if (self::keyed($db)) {
            return true;
        }
        if (\_upgrade_query('ALTER TABLE `202_attribution_rollup` DROP PRIMARY KEY,'
            . ' ADD PRIMARY KEY (`user_id`,`part`,`dim`,`model_id`,`grain`,`bucket`,`key_null`,`dim_key`,`currency`)') === false) {
            \_upgrade_note('Could not add the currency to the key of 202_attribution_rollup');

            return false;
        }

        return self::keyed($db);
    }

    /** Whether the rollup's primary key tells two currencies of one sum apart. */
    private static function keyed(\mysqli $db): bool
    {
        $conn = new Connection($db);
        $stmt = $conn->prepareWrite(
            "SELECT COUNT(*) AS n FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()
                AND TABLE_NAME = '202_attribution_rollup' AND INDEX_NAME = 'PRIMARY' AND COLUMN_NAME = 'currency'"
        );
        $row = $conn->fetchOne($stmt);
        if ($row === null) {
            throw new \RuntimeException('could not read the key of 202_attribution_rollup');
        }

        return (int) $row['n'] === 1;
    }
}
