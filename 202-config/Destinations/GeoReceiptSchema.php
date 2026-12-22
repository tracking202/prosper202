<?php

declare(strict_types=1);

namespace Prosper202\Destinations;

use Prosper202\Database\Connection;
use Prosper202\Database\SchemaReconciler;
use Prosper202\Database\Tables\ConversionTables;

/** Repair the Google Ads geo receipts table on installs stamped 1.9.81 or 1.9.82 before it was added. */
final class GeoReceiptSchema
{
    /** Read-only probe for the upgrade page and the locked repair. */
    public static function needsRepair(\mysqli $db): bool
    {
        try {
            (new Connection($db))->prepareWrite(
                'SELECT user_id, ads_account_id, campaign_id, geo_id, evidence, report_evidence, status, start_modifier,
                    target_modifier, expected_criterion, location_signature, attempted_at, resolved_at
                 FROM 202_google_ads_geo_receipts LIMIT 0'
            )->close();
        } catch (\Throwable $error) {
            if (Connection::isMysqlError($error, 1054, '') || Connection::isMysqlError($error, 1146, '')) {
                return true;
            }
            throw $error;
        }

        return false;
    }

    /** Add the missing table or columns while the caller holds the upgrade lock. */
    public static function repair(\mysqli $db): bool
    {
        if (!self::needsRepair($db)) {
            return true;
        }
        $definition = ConversionTables::googleAdsGeoReceipts();
        $reconciler = new SchemaReconciler(static fn (string $sql) => \_upgrade_query($sql));
        if (\_upgrade_query($definition->createStatement) === false || !$reconciler->reconcile($definition)) {
            \_upgrade_note('Could not repair the Google Ads geo receipts table ' . $definition->tableName);

            return false;
        }

        return !self::needsRepair($db);
    }
}
