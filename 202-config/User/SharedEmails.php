<?php

declare(strict_types=1);

namespace Prosper202\User;

use Prosper202\Database\Connection;

/**
 * Emails held by more than one account, as 202_users.user_email compares
 * them (its collation, grouped by the server). Installs may hold some from
 * before every email write was claimed (EmailClaim); which account owns
 * such an email is not ours to pick, so they are counted and reported,
 * never changed.
 */
final class SharedEmails
{
    /** @return array{emails: int, accounts: int} emails held by more than one account, and the accounts holding them */
    public static function count(Connection $conn): array
    {
        $stmt = $conn->prepareWrite(
            "SELECT COUNT(*) AS emails, COALESCE(SUM(n), 0) AS accounts
             FROM (SELECT COUNT(*) AS n FROM 202_users WHERE user_email <> '' GROUP BY user_email HAVING COUNT(*) > 1) AS shared"
        );
        $row = $conn->fetchOne($stmt);
        if ($row === null) {
            throw new \RuntimeException('the accounts sharing an email could not be counted');
        }

        return ['emails' => (int) $row['emails'], 'accounts' => (int) $row['accounts']];
    }

    /** The line the 1.9.81 upgrade logs, or null when no email is shared. */
    public static function report(Connection $conn): ?string
    {
        $shared = self::count($conn);
        if ($shared['emails'] === 0) {
            return null;
        }

        return $shared['emails'] . ' email address(es) are each held by more than one account (' . $shared['accounts']
            . ' accounts in all). Nothing was changed: Account › Users lists the accounts; give each its own email.'
            . ' A new account or a change of email can no longer take an email another account holds.';
    }
}
