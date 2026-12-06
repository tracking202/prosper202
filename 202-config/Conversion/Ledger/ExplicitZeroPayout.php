<?php

declare(strict_types=1);

namespace Prosper202\Conversion\Ledger;

use Prosper202\Database\Connection;

/** A supplied zero payout is money evidence; a default zero on a lead is not. */
final class ExplicitZeroPayout
{
    public const COLUMN = 'explicit_zero_payout';

    /** @var \WeakMap<\mysqli, true>|null */
    private static ?\WeakMap $present = null;

    /** Recognize the column while installs are still upgrading to 1.9.81. */
    public static function columnPresent(Connection $conn): bool
    {
        $handle = $conn->writeConnection();
        if (isset(self::$present[$handle])) {
            return true;
        }
        try {
            $stmt = $conn->prepareWrite('SELECT explicit_zero_payout FROM 202_conversion_logs LIMIT 0');
        } catch (\RuntimeException $error) {
            for ($cause = $error; $cause !== null; $cause = $cause->getPrevious()) {
                if (Connection::isMysqlError($cause, 1054, '') && str_contains($cause->getMessage(), self::COLUMN)) {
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
