<?php

declare(strict_types=1);

namespace Prosper202\Ltv\Payback;

use Prosper202\Database\Connection;

/**
 * The account's gross margin as it saved it on Analyze › Payback, so the
 * report, the API and the CLI need it given once rather than on every
 * request (202_users_pref.user_payback_margin_pct, NULL until saved).
 */
final class PaybackMargin
{
    /** Typical gross margins, offered where the margin is first asked for: label => percent. */
    public const array PRESETS = [
        'Software' => 80,
        'Online service' => 70,
        'Agency or services' => 50,
        'Physical products' => 35,
    ];

    public function __construct(private readonly Connection $conn)
    {
    }

    /** The saved margin as a percent above 0 and at most 100, or null when none is saved. */
    public function saved(int $userId): ?float
    {
        $stmt = $this->conn->prepareRead(
            'SELECT user_payback_margin_pct FROM 202_users_pref WHERE user_id = ? LIMIT 1'
        );
        $this->conn->bind($stmt, 'i', [$userId]);
        $row = $this->conn->fetchOne($stmt);
        $value = $row['user_payback_margin_pct'] ?? null;
        if ($value === null) {
            return null;
        }
        if (!is_numeric($value) || !((float) $value > 0) || (float) $value > 100) {
            throw new \UnexpectedValueException('The saved gross margin is not a percent above 0 and at most 100');
        }

        return (float) $value;
    }

    /** Save $percent (above 0, at most 100, two decimals) as the account's margin. */
    public function save(int $userId, float $percent): void
    {
        $percent = round($percent, 2);
        if (!($percent > 0) || $percent > 100) {
            throw new \InvalidArgumentException('A gross margin is a percent from 0.01 to 100');
        }
        // A missing row is made with user_id alone, so its other settings
        // start at their column defaults (NewAccountPrivacyIsTheColumnDefaultTest).
        $insert = $this->conn->prepareWrite('INSERT IGNORE INTO 202_users_pref (user_id) VALUES (?)');
        $this->conn->bind($insert, 'i', [$userId]);
        $this->conn->executeUpdate($insert);
        $update = $this->conn->prepareWrite(
            'UPDATE 202_users_pref SET user_payback_margin_pct = ? WHERE user_id = ?'
        );
        $this->conn->bind($update, 'di', [$percent, $userId]);
        $this->conn->executeUpdate($update);
    }
}
