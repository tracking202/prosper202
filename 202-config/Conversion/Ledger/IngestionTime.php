<?php

declare(strict_types=1);

namespace Prosper202\Conversion\Ledger;

use Prosper202\Database\Connection;

/** The ledger's ingestion time, separate from an import or provider's event date. */
final class IngestionTime
{
    public const COLUMN = 'ingested_at';

    /** Check the connection that will use the column during a rolling upgrade. */
    public static function columnPresent(Connection $conn, bool $write): bool
    {
        $sql = 'SELECT ingested_at FROM 202_conversion_logs LIMIT 0';
        try {
            $stmt = $write ? $conn->prepareWrite($sql) : $conn->prepareRead($sql);
        } catch (\RuntimeException $error) {
            if (Connection::isMysqlError($error, 1054, 'Unknown column')) {
                return false;
            }
            throw $error;
        }
        $stmt->close();

        return true;
    }

    /** Repair early 1.9.81 schemas without inventing dates for old rows. */
    public static function repair(\mysqli $db): bool
    {
        if (self::columnPresent(new Connection($db), true)) {
            return true;
        }
        if (\_upgrade_query('ALTER TABLE `202_conversion_logs` ADD COLUMN `ingested_at`'
            . ' int(10) unsigned DEFAULT NULL AFTER `reversal_requested`') !== false) {
            return true;
        }
        \_upgrade_note('could not add conversion ingestion time. The 1.9.81 upgrade will retry.');

        return false;
    }
}
