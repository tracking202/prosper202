<?php

declare(strict_types=1);

namespace Tests\Upgrade;

use PHPUnit\Framework\TestCase;
use Prosper202\Conversion\PostbackAuth\SavedPostbackSchema;
use Prosper202\Database\Tables\ConversionTables;
use Prosper202\PaymentNotification\Shopify\SettlementSchema;

/**
 * The 1.9.79 -> 1.9.80 rung creates 202_inbound_log as the installer makes
 * it, logs nothing when it converges, and converges again on a table that
 * is already there (a retried upgrade).
 *
 * @group integration
 */
final class InboundLogUpgradeIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    /** @var list<string>|null 202_version as this class found it, put back after */
    private static ?array $versions = null;

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        $found = self::$db->query('SELECT version FROM 202_version');
        $rows = $found instanceof \mysqli_result ? $found->fetch_all(MYSQLI_ASSOC) : [];
        self::$versions = array_column($rows, 'version');
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db === null) {
            return;
        }
        self::q('DELETE FROM 202_version');
        foreach (self::$versions ?? [] as $version) {
            self::row('202_version', ['version' => $version]);
        }
        self::$db->close();
        self::$db = null;
    }

    public function testTheRungCreatesTheInstalledTableAndRecordsTheVersion(): void
    {
        self::requireScratch();
        $fresh = self::shape();
        self::q('DROP TABLE 202_inbound_log');
        self::version('1.9.79');

        [$out, $err] = self::upgrade();

        self::assertSame('RETURNED true', $out, $err);
        self::assertStringNotContainsString('Prosper202 upgrade', $err, 'a rung that converged logs nothing');
        self::assertSame($fresh, self::shape(), 'the table is the installed one');
        self::assertSame('1.9.80', self::storedVersion());
    }

    public function testTheRungConvergesOnATableAlreadyThere(): void
    {
        self::requireScratch();
        $fresh = self::shape();
        self::version('1.9.79');

        [$out, $err] = self::upgrade();

        self::assertSame('RETURNED true', $out, $err);
        self::assertStringNotContainsString('Prosper202 upgrade', $err);
        self::assertSame($fresh, self::shape());
        self::assertSame('1.9.80', self::storedVersion());
    }

    /** Moving from 1.9.81 and retrying the upgrade must leave the existing log intact. */
    public function testUpgradeFrom1981AndRetryKeepTheInboundLog(): void
    {
        self::requireScratch();
        $fresh = self::shape();
        self::version('1.9.81');

        for ($pass = 1; $pass <= 2; $pass++) {
            [$out, $err] = self::upgrade();
            self::assertSame('RETURNED true', $out, $err);
            self::assertSame('1.9.80', self::storedVersion());
            self::assertSame($fresh, self::shape());
        }
    }

    public function testAlreadyUpgradedDatabaseCanRepairMissingShopifyTables(): void
    {
        $db = self::requireScratch();
        self::version('1.9.80');
        self::q('DROP TABLE 202_shopify_pending_refunds');
        self::q('DROP TABLE 202_shopify_refund_transactions');
        self::assertTrue(SettlementSchema::needsRepair($db));

        [$out, $err] = self::upgrade();

        self::assertSame('RETURNED true', $out, $err);
        self::assertFalse(SettlementSchema::needsRepair($db));
        self::assertSame('1.9.80', self::storedVersion());
        // A failed reconcile can leave both tables but a missing index.
        self::q('ALTER TABLE 202_shopify_pending_refunds DROP INDEX pending_order');
        self::assertTrue(SettlementSchema::needsRepair($db));
        [$out, $err] = self::upgrade();
        self::assertSame('RETURNED true', $out, $err);
        self::assertFalse(SettlementSchema::needsRepair($db));
        // A table made before it kept why a refund was refused gains the columns.
        self::q('ALTER TABLE 202_shopify_pending_refunds DROP COLUMN refused_reason, DROP COLUMN order_on_file');
        self::assertTrue(SettlementSchema::needsRepair($db));
        [$out, $err] = self::upgrade();
        self::assertSame('RETURNED true', $out, $err);
        self::assertFalse(SettlementSchema::needsRepair($db));
        $columns = $db->query('SHOW COLUMNS FROM 202_shopify_pending_refunds'
            . " WHERE Field IN ('refused_reason', 'order_on_file')");
        self::assertInstanceOf(\mysqli_result::class, $columns);
        self::assertSame(2, $columns->num_rows);
    }

    public static function ledgerUpgradeVersions(): iterable
    {
        yield 'ordinary upgrade' => ['1.9.79'];
        yield 'early 1.9.81 upgrade' => ['1.9.81'];
        yield 'early 1.9.82 upgrade' => ['1.9.82'];
        yield 'early 1.9.83 upgrade' => ['1.9.83'];
        yield 'early 1.9.84 upgrade' => ['1.9.84'];
        yield 'early current-version upgrade' => ['1.9.80'];
    }

    /** @dataProvider ledgerUpgradeVersions */
    public function testTheUpgradeAddsConversionIngestionTimeWithoutRedatingOldRows(string $version): void
    {
        $db = self::requireScratch();
        $columns = static fn (): array => $db->query('SHOW COLUMNS FROM 202_conversion_logs')->fetch_all(MYSQLI_ASSOC);
        $fresh = $columns();
        self::q('ALTER TABLE 202_conversion_logs DROP COLUMN ingested_at');
        $id = self::insert("INSERT INTO 202_conversion_logs SET click_id=889000871, campaign_id=0, user_id=0,
            conv_time=12345, click_time=12344, click_payout=20, time_difference='', pixel_type=0, user_agent='', dedupe_key='ingestion-upgrade'");
        self::version($version);
        try {
            [$out, $err] = self::upgrade();
            self::assertSame('RETURNED true', $out, $err);
            self::assertSame('1.9.80', self::storedVersion());
            self::assertSame($fresh, $columns());
            $row = $db->query("SELECT conv_time, ingested_at FROM 202_conversion_logs WHERE conv_id=$id")->fetch_assoc();
            self::assertSame(12345, (int) $row['conv_time']);
            self::assertNull($row['ingested_at']);
        } finally {
            self::q("DELETE FROM 202_conversion_logs WHERE conv_id=$id");
        }
    }

    /** @dataProvider ledgerUpgradeVersions */
    public function testTheUpgradeMakesSavedPostbacksAsInstalledAndKeepsWhatTheLogHolds(string $version): void
    {
        $db = self::requireScratch();
        $shape = static fn (): array => array_map(
            static fn (string $table): array => [
                $db->query("SELECT COLUMN_NAME, ORDINAL_POSITION, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, COLLATION_NAME, EXTRA
                    FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$table' ORDER BY ORDINAL_POSITION")->fetch_all(MYSQLI_ASSOC),
                $db->query("SELECT INDEX_NAME, SEQ_IN_INDEX, COLUMN_NAME, NON_UNIQUE FROM information_schema.STATISTICS
                    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$table' ORDER BY INDEX_NAME, SEQ_IN_INDEX")->fetch_all(MYSQLI_ASSOC),
            ],
            ['202_saved_postbacks', '202_inbound_log']
        );
        $fresh = $shape();
        self::assertNotSame([], $fresh[0][0]);
        self::assertFalse(SavedPostbackSchema::needsRepair($db), 'the installer makes both');
        self::q('DROP TABLE 202_saved_postbacks');
        self::q('ALTER TABLE 202_inbound_log DROP COLUMN postback_id');
        self::assertTrue(SavedPostbackSchema::needsRepair($db));
        $id = self::insert("INSERT INTO 202_inbound_log SET user_id = 8900872, received_at = 12345, endpoint = 'gpb', method = 'GET',"
            . " http_status = 200, outcome = 'recorded', accepted = 1, fields = '[]', auth = 'none'");
        self::version($version);
        try {
            [$out, $err] = self::upgrade();
            self::assertSame('RETURNED true', $out, $err);
            self::assertStringNotContainsString('Prosper202 upgrade', $err);
            self::assertSame('1.9.80', self::storedVersion());
            self::assertSame($fresh, $shape());
            $row = $db->query("SELECT postback_id, auth FROM 202_inbound_log WHERE inbound_id = $id")->fetch_assoc();
            self::assertSame(['postback_id' => null, 'auth' => 'none'], $row, 'a request kept before named none');
            self::q("INSERT INTO 202_saved_postbacks SET user_id = 8900872, public_id = 'aaaaaaaaaaaaaaaaaaaaaaaa', name = 'kept',"
                . " auth_mode = 'signed', mode_is_own = 1, created_at = 1, updated_at = 1");

            // Half of it missing, and a second run over a whole one.
            self::q('ALTER TABLE 202_inbound_log DROP COLUMN postback_id');
            self::assertTrue(SavedPostbackSchema::needsRepair($db));
            foreach ([1, 2] as $run) {
                self::version('1.9.81');
                [$out, $err] = self::upgrade();
                self::assertSame('RETURNED true', $out, $err);
                self::assertSame($fresh, $shape(), "run $run");
            }
            self::assertSame('signed', $db->query('SELECT auth_mode FROM 202_saved_postbacks WHERE user_id = 8900872')->fetch_row()[0]);
        } finally {
            self::q('DELETE FROM 202_inbound_log WHERE user_id = 8900872');
            self::q('DELETE FROM 202_saved_postbacks WHERE user_id = 8900872');
        }
    }

    private static function version(string $version): void
    {
        self::q('DELETE FROM 202_version');
        self::row('202_version', ['version' => $version]);
        self::q('DELETE FROM 202_schema_repairs'); // an early build's database has no record of this version's step
    }

    private static function storedVersion(): string
    {
        $found = self::$db->query('SELECT version FROM 202_version LIMIT 1');
        self::assertInstanceOf(\mysqli_result::class, $found);

        return (string) $found->fetch_row()[0];
    }

    private static function shape(): string
    {
        $ddl = self::$db->query('SHOW CREATE TABLE 202_inbound_log');
        self::assertInstanceOf(\mysqli_result::class, $ddl);
        self::assertStringContainsString('`inbound_id`', ConversionTables::inboundLog()->createStatement);

        return (string) preg_replace('/ AUTO_INCREMENT=\d+/', '', (string) $ddl->fetch_row()[1]);
    }

    /** @return array{string, string} what the runner printed, and what was logged */
    private static function upgrade(): array
    {
        $proc = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_log=', __DIR__ . '/fixtures/ladder-runner.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            getenv()
        );
        self::assertIsResource($proc);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertNotSame(2, proc_close($proc), "the runner could not set up: $err");

        return [trim($out), $err];
    }
}
