<?php

declare(strict_types=1);

namespace Prosper202\Setup;

use Prosper202\Click\PublicId;
use Prosper202\Database\Connection;

/**
 * A campaign's or a landing page's public id (acip, lpip), made by the one
 * generator (Prosper202\Click\PublicId::forRow(): a digit, the record's id,
 * a digit, inside the column) and stored under PublicIdLock, drawn again
 * while another record of the kind holds it. Every minting site of these
 * two kinds calls assign().
 */
final class RecordPublicId
{
    public const string CAMPAIGN = 'campaign';
    public const string LANDING_PAGE = 'landing_page';

    private const int ATTEMPTS = 20;

    /** kind => [table, public id column, id column, lock] */
    private const array KINDS = [
        self::CAMPAIGN => ['202_aff_campaigns', 'aff_campaign_id_public', 'aff_campaign_id', PublicIdLock::CAMPAIGN],
        self::LANDING_PAGE => ['202_landing_pages', 'landing_page_id_public', 'landing_page_id', PublicIdLock::LANDING_PAGE],
    ];

    private function __construct()
    {
    }

    /**
     * Give record $rowId of $userId a public id no other record of $kind
     * holds, and store it: in the caller's transaction on $conn, or one of
     * its own. A failed statement throws; so does a record no id fits.
     */
    public static function assign(Connection $conn, string $kind, int $rowId, int $userId): int
    {
        [$table, $column, $idColumn, $lock] = self::KINDS[$kind] ?? throw new \InvalidArgumentException("Unknown kind $kind");

        return PublicIdLock::run($conn, $lock, static function () use ($conn, $table, $column, $idColumn, $rowId, $userId): int {
            for ($i = 0; $i < self::ATTEMPTS; $i++) {
                $publicId = PublicId::forRow($rowId, PublicId::UNSIGNED_INT_MAX);
                $taken = $conn->prepareWrite("SELECT 1 FROM `$table` WHERE `$column` = ? AND `$idColumn` <> ? LIMIT 1 LOCK IN SHARE MODE");
                $conn->bind($taken, 'ii', [$publicId, $rowId]);
                if ($conn->fetchOne($taken) !== null) {
                    continue;
                }
                $write = $conn->prepareWrite("UPDATE `$table` SET `$column` = ? WHERE `$idColumn` = ? AND `user_id` = ?");
                $conn->bind($write, 'iii', [$publicId, $rowId, $userId]);
                $conn->executeUpdate($write);

                return $publicId;
            }

            throw new \RuntimeException("No free public id of $table for record $rowId after " . self::ATTEMPTS . ' draws');
        });
    }
}
