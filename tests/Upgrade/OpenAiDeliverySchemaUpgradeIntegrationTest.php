<?php

declare(strict_types=1);

namespace Tests\Upgrade;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\SchemaReconciler;
use Prosper202\Database\Tables\ConversionTables;
use Prosper202\Destinations\OpenAiDeliverySchema;

/** @group integration */
final class OpenAiDeliverySchemaUpgradeIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    public static function setUpBeforeClass(): void
    {
        self::connectScratch();
    }

    public static function tearDownAfterClass(): void
    {
        self::$db?->close();
        self::$db = null;
    }

    public static function storedVersions(): array
    {
        return ['1.9.79 upgrade' => ['1.9.79'], 'an early build of 1.9.80' => ['1.9.80'], 'one numbered 1.9.81' => ['1.9.81']];
    }

    /** @dataProvider storedVersions */
    public function testExistingDeliveriesGainTheInstalledHistoryColumnWithoutLosingTheirReceipts(string $version): void
    {
        $db = self::requireScratch();
        $versions = $db->query('SELECT version FROM 202_version')->fetch_all(MYSQLI_ASSOC);
        $installed = self::column();
        self::assertSame('mediumtext', $installed['Type']);
        self::assertFalse(OpenAiDeliverySchema::needsRepair($db));
        $summary = '{"pixel_id":"px_previous","strategy_decided":true}';
        $receipt = self::insert("INSERT INTO 202_destination_deliveries SET user_id=66181,destination_id=66181,
            conv_id=66181,kind='conversion',status='withheld',created_at=1,next_attempt_at=1,summary=" . self::str($summary));

        try {
            self::q('ALTER TABLE 202_destination_deliveries DROP COLUMN openai_strategy_receipts');
            self::q('DELETE FROM 202_version');
            self::row('202_version', ['version' => $version]);
            self::q('DELETE FROM 202_schema_repairs'); // an early build's database has no record of this version's step
            self::assertTrue(OpenAiDeliverySchema::needsRepair($db));

            $process = proc_open(
                [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_log=', __DIR__ . '/fixtures/ladder-runner.php'],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                null,
                getenv()
            );
            self::assertIsResource($process);
            $out = (string) stream_get_contents($pipes[1]);
            $err = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame(0, proc_close($process), $err);
            self::assertSame('RETURNED true', trim($out), $err);

            self::assertFalse(OpenAiDeliverySchema::needsRepair($db));
            self::assertSame($installed, self::column());
            self::assertSame('1.9.80', $db->query('SELECT version FROM 202_version')->fetch_row()[0]);
            self::assertSame(['withheld', $summary, null], $db->query(
                "SELECT status, summary, openai_strategy_receipts FROM 202_destination_deliveries WHERE delivery_id=$receipt"
            )->fetch_row());
        } finally {
            self::q("DELETE FROM 202_destination_deliveries WHERE delivery_id=$receipt");
            self::q('DELETE FROM 202_version');
            foreach ($versions as $row) {
                self::row('202_version', $row);
            }
            if (OpenAiDeliverySchema::needsRepair($db)) {
                (new SchemaReconciler($db->query(...)))->reconcile(ConversionTables::destinationDeliveries());
            }
        }
    }

    /** @return array<string, mixed> */
    private static function column(): array
    {
        return self::requireScratch()->query(
            "SHOW COLUMNS FROM 202_destination_deliveries WHERE Field = 'openai_strategy_receipts'"
        )->fetch_assoc() ?? [];
    }
}
