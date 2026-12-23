<?php

declare(strict_types=1);

namespace Prosper202\Database;

use Prosper202\Attribution\RollupCurrencySchema;
use Prosper202\Destinations\GeoReceiptSchema;
use Prosper202\Ltv\LtvCurrencySchema;
use Prosper202\PaymentNotification\ProviderReceiptSchema;

/**
 * What a database stamped with this code's version can still lack, having
 * been stamped before the version was finished. One list, for the pages
 * that send to the upgrade (upgrade_needed()), GET /system/info, and the
 * cause a failed request names (SchemaVersion::unfinishedUpgrade()).
 */
final class SchemaRepairs
{
    private const SCHEMAS = [
        ProviderReceiptSchema::class,
        GeoReceiptSchema::class,
        RollupCurrencySchema::class,
        LtvCurrencySchema::class,
    ];

    /** Read-only; throws when the database cannot be asked. */
    public static function needed(\mysqli $db): bool
    {
        foreach (self::SCHEMAS as $schema) {
            if ($schema::needsRepair($db)) {
                return true;
            }
        }

        return false;
    }
}
