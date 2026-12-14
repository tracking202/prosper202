<?php

declare(strict_types=1);

namespace Prosper202\Conversion\Ledger;

use Prosper202\Database\Connection;

/** The available sale credit and stated amount when a partial refund was booked. */
final class ReversalCap
{
    /** @var \WeakMap<\mysqli, true>|null */
    private static ?\WeakMap $present = null;

    /** Recognize both columns while an installation is upgrading to 1.9.81. */
    public static function columnsPresent(Connection $conn): bool
    {
        $handle = $conn->writeConnection();
        if (isset(self::$present[$handle])) {
            return true;
        }
        try {
            $stmt = $conn->prepareWrite('SELECT reversal_cap, reversal_requested FROM 202_conversion_logs LIMIT 0');
        } catch (\RuntimeException $error) {
            for ($cause = $error; $cause !== null; $cause = $cause->getPrevious()) {
                if (Connection::isMysqlError($cause, 1054, '')
                    && (str_contains($cause->getMessage(), 'reversal_cap')
                        || str_contains($cause->getMessage(), 'reversal_requested'))
                ) {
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
