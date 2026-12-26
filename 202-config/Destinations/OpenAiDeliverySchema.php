<?php

declare(strict_types=1);

namespace Prosper202\Destinations;

use Prosper202\Database\SchemaReconciler;
use Prosper202\Database\Tables\ConversionTables;

/** Adds pixel-specific decision history to delivery rows on early 1.9.81 installs. */
final class OpenAiDeliverySchema
{
    public static function needsRepair(\mysqli $db): bool
    {
        $columns = $db->query("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME = '202_destination_deliveries' AND COLUMN_NAME = 'openai_strategy_receipts'");
        if (!$columns instanceof \mysqli_result) {
            throw new \RuntimeException('Could not check the ChatGPT Ads delivery receipt column.');
        }
        $missing = $columns->num_rows === 0;
        $columns->free();

        return $missing;
    }

    /** Run under the upgrade lock, using the installer's definition. */
    public static function repair(): bool
    {
        $definition = ConversionTables::destinationDeliveries();
        if (\_upgrade_query($definition->createStatement) === false) {
            return false;
        }

        return (new SchemaReconciler(static fn (string $sql) => \_upgrade_query($sql)))->reconcile($definition);
    }
}
