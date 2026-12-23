<?php

declare(strict_types=1);

namespace Tests\Upgrade;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Tables\ConversionTables;
use Prosper202\Destinations\GeoReceiptSchema;
use Prosper202\User\UserDataPurge;

/** @group integration */
final class GeoReceiptUpgradeIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 990741;

    public static function setUpBeforeClass(): void
    {
        self::connectScratch();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::q('DELETE FROM 202_users WHERE user_id = ' . self::USER);
            self::$db->close();
            self::$db = null;
        }
    }

    /** @dataProvider stamps */
    public function testAnInstallStampedBeforeTheTableWasAddedGetsItAndCanDeleteAUser(string $stamp, string $damage): void
    {
        $db = self::requireScratch();
        $versions = $db->query('SELECT version FROM 202_version')->fetch_all(MYSQLI_ASSOC);
        $fresh = self::shape();
        try {
            self::q($damage);
            self::q('DELETE FROM 202_version');
            self::row('202_version', ['version' => $stamp]);
            self::assertTrue(GeoReceiptSchema::needsRepair($db));

            self::assertStringContainsString('RETURNED true', self::runLadder('--needed'));

            self::assertStringContainsString('RETURNED true', self::runLadder());

            self::assertSame('1.9.83', $db->query('SELECT version FROM 202_version')->fetch_row()[0]);
            self::assertStringContainsString('RETURNED false', self::runLadder('--needed'));
            self::assertFalse(GeoReceiptSchema::needsRepair($db));
            self::assertSame($fresh, self::shape());

            self::q('DELETE FROM 202_users WHERE user_id = ' . self::USER);
            self::row('202_users', [
                'user_id' => self::USER, 'user_name' => 'geo-receipts', 'user_pass' => 'x', 'user_email' => 'geo-receipts@example.test',
                'user_dash_email' => '', 'user_time_register' => 0, 'install_hash' => '', 'user_hash' => '',
            ]);
            (new UserDataPurge($db))->deleteUser(self::USER);
            self::assertSame('1', (string) $db->query('SELECT user_deleted FROM 202_users WHERE user_id = ' . self::USER)
                ->fetch_row()[0]);
        } finally {
            self::q(ConversionTables::googleAdsGeoReceipts()->createStatement);
            self::q('DELETE FROM 202_version');
            foreach ($versions as $row) {
                self::row('202_version', $row);
            }
        }
    }

    /** @return array<string, array{string, string}> */
    public static function stamps(): array
    {
        $drop = 'DROP TABLE 202_google_ads_geo_receipts';

        return [
            '1.9.81 without the table' => ['1.9.81', $drop],
            '1.9.82 without the table' => ['1.9.82', $drop],
            '1.9.83 without the table' => ['1.9.83', $drop],
            '1.9.82 with a column missing' => ['1.9.82', 'ALTER TABLE 202_google_ads_geo_receipts DROP COLUMN resolved_at'],
        ];
    }

    private static function shape(): string
    {
        return (string) self::requireScratch()->query('SHOW CREATE TABLE 202_google_ads_geo_receipts')->fetch_row()[1];
    }

    private static function runLadder(string ...$args): string
    {
        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_log=', __DIR__ . '/fixtures/ladder-runner.php', ...$args],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            getenv()
        );
        self::assertIsResource($process);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), "$stdout $stderr");

        return (string) $stdout;
    }
}
