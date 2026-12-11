<?php

declare(strict_types=1);

namespace Prosper202\Skills;

use Api\V3\Controllers\UsersController;
use Prosper202\Database\Connection;

/** What a skill takes from the account when a setting is not given. */
final class SkillAccount
{
    private function __construct()
    {
    }

    /**
     * The account's currency as the report pages print it (USD when unset).
     * A failed read throws (Connection), so it never reads as USD.
     */
    public static function currency(Connection $conn, int $userId): string
    {
        $stmt = $conn->prepareRead('SELECT user_account_currency FROM `202_users_pref` WHERE user_id = ? LIMIT 1');
        $conn->bind($stmt, 'i', [$userId]);
        $row = $conn->fetchOne($stmt);

        return UsersController::normalizeCurrency($row['user_account_currency'] ?? null);
    }
}
