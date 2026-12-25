<?php

declare(strict_types=1);

namespace Prosper202\Conversion\PostbackQueue;

use Prosper202\Database\Connection;

/** Whether an account's server postbacks are answered before their conversions are recorded. */
final class FastPostbacks
{
    public const COLUMN = 'user_pref_fast_postbacks';

    private function __construct()
    {
    }

    /** Anything but a stored 1 is off: the postback is recorded before it is answered. */
    public static function enabledFor(Connection $conn, int $userId): bool
    {
        try {
            $stmt = $conn->prepareRead('SELECT ' . self::COLUMN . ' FROM 202_users_pref WHERE user_id = ?');
            $conn->bind($stmt, 'i', [$userId]);
            $row = $conn->fetchOne($stmt);
        } catch (\Throwable $e) {
            if (!Connection::isMysqlError($e, 1054, 'Unknown column')) {
                error_log('p202 postback queue: user ' . $userId . '\'s ' . self::COLUMN . ' could not be read, so the postback'
                    . ' is recorded before it is answered: ' . $e->getMessage());
            }

            return false;
        }

        return (string) ($row[self::COLUMN] ?? '0') === '1';
    }
}
