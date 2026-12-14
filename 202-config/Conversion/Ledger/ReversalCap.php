<?php

declare(strict_types=1);

namespace Prosper202\Conversion\Ledger;

use Prosper202\Database\Connection;

/** The sale credit available when a partial refund was booked. */
final class ReversalCap
{
    /** @var \WeakMap<\mysqli, true>|null */
    private static ?\WeakMap $present = null;

    /** Recognize the column while an installation is upgrading to 1.9.81. */
    public static function columnPresent(Connection $conn): bool
    {
        $handle = $conn->writeConnection();
        if (isset(self::$present[$handle])) {
            return true;
        }
        try {
            $stmt = $conn->prepareWrite('SELECT reversal_cap FROM 202_conversion_logs LIMIT 0');
        } catch (\RuntimeException $error) {
            for ($cause = $error; $cause !== null; $cause = $cause->getPrevious()) {
                if (Connection::isMysqlError($cause, 1054, '') && str_contains($cause->getMessage(), 'reversal_cap')) {
                    return false;
                }
            }
            throw $error;
        }
        $stmt->close();
        self::$present ??= new \WeakMap();
        self::$present[$handle] = true;

        return true;
    }
}
