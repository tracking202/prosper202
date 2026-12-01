<?php

declare(strict_types=1);

namespace Tests\Upgrade;

use PHPUnit\Framework\TestCase;

/**
 * The 1.9.80 -> 1.9.81 rung adds 202_destination_deliveries.claim_token
 * (DeliveryRows::claim()) as the installer makes it, keeps every stored row
 * as it was with no claim, and converges again on a table that already has
 * the column (a retried upgrade).
 *
 * @group integration
 */
final class DestinationClaimTokenUpgradeIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const COLUMNS = 'delivery_id, user_id, destination_id, conv_id, kind, status, attempts, next_attempt_at, last_status_code, last_error, summary, created_at, sent_at';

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

    /** Rows of every kind the 1.9.80 table can hold, edge values among them. */
    private static function seed(): void
    {
        self::q('DELETE FROM 202_destination_deliveries');
        $long = self::$db->real_escape_string(str_repeat('é', 255));
        self::q("INSERT INTO 202_destination_deliveries (" . self::COLUMNS . ") VALUES
            (1, 1, 10, 500, 'conversion', 'pending', 1, 1800000060, NULL, NULL, NULL, 1799999000, NULL),
            (2, 1, 10, 501, 'conversion', 'pending', 0, 1800003600, 401, 'waiting for you: connect the account', NULL, 1799999000, NULL),
            (3, 1, 10, 502, 'conversion', 'failed', 65535, 4294967295, 65535, '$long', '{\"event\":\"purchase\"}', 1, NULL),
            (4, 2, 20, 500, 'conversion', 'sent', 8, 0, 204, NULL, NULL, 1799999000, 1799999100),
            (5, 2, 20, NULL, 'test', 'failed', 1, 1799999000, 400, 'bad', NULL, 1799999000, NULL),
            (6, 2, 20, NULL, 'test', 'sent', 1, 1799999000, 204, NULL, NULL, 1799999000, 1799999000),
            (7, 1, 11, 500, 'conversion', 'sending', 3, 1800000000, NULL, NULL, NULL, 1799999000, NULL)");
    }

    /** @return list<array<string, mixed>> */
    private static function stored(): array
    {
        $rows = self::$db->query('SELECT ' . self::COLUMNS . ' FROM 202_destination_deliveries ORDER BY delivery_id');
        self::assertInstanceOf(\mysqli_result::class, $rows);

        return $rows->fetch_all(MYSQLI_ASSOC);
    }

    public function testTheRungAddsTheInstalledColumnAndKeepsEveryRow(): void
    {
        self::requireScratch();
        $fresh = self::shape();
        self::assertContains('claim_token', array_column($fresh['columns'], 'COLUMN_NAME'), 'the installer makes the column');
        self::q('ALTER TABLE 202_destination_deliveries DROP COLUMN claim_token');
        self::assertNotSame($fresh, self::shape(), 'the positive control: the 1.9.80 table lacks it');
        self::seed();
        $before = self::stored();
        self::version('1.9.80');

        [$out, $err] = self::upgrade();

        self::assertSame('RETURNED true', $out, $err);
        self::assertSame($fresh, self::shape(), 'the table is the installed one');
        self::assertSame($before, self::stored(), 'every row is kept as it was');
        self::assertSame('7', (string) self::$db->query('SELECT COUNT(*) FROM 202_destination_deliveries WHERE claim_token IS NULL')->fetch_row()[0], 'and no row has a send out');
        self::assertSame('1.9.81', self::storedVersion());

        // Run again from 1.9.80: the column is there, and nothing changes.
        self::version('1.9.80');
        [$out, $err] = self::upgrade();
        self::assertSame('RETURNED true', $out, $err);
        self::assertSame($fresh, self::shape());
        self::assertSame($before, self::stored());
        self::assertSame('1.9.81', self::storedVersion());
    }

    private static function version(string $version): void
    {
        self::q('DELETE FROM 202_version');
        self::row('202_version', ['version' => $version]);
    }

    private static function storedVersion(): string
    {
        $found = self::$db->query('SELECT version FROM 202_version LIMIT 1');
        self::assertInstanceOf(\mysqli_result::class, $found);

        return (string) $found->fetch_row()[0];
    }

    /** @return array{columns: list<array<string, mixed>>, keys: list<array<string, mixed>>} read from information_schema, which MySQL and MariaDB spell alike */
    private static function shape(): array
    {
        $columns = self::$db->query("SELECT COLUMN_NAME, ORDINAL_POSITION, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, COLLATION_NAME, EXTRA
            FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '202_destination_deliveries' ORDER BY ORDINAL_POSITION");
        $keys = self::$db->query("SELECT INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME
            FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '202_destination_deliveries' ORDER BY INDEX_NAME, SEQ_IN_INDEX");
        self::assertInstanceOf(\mysqli_result::class, $columns);
        self::assertInstanceOf(\mysqli_result::class, $keys);

        return ['columns' => $columns->fetch_all(MYSQLI_ASSOC), 'keys' => $keys->fetch_all(MYSQLI_ASSOC)];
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
