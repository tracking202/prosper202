<?php

declare(strict_types=1);

namespace Tests\Upgrade;

use PHPUnit\Framework\TestCase;

/**
 * The 1.9.80 -> 1.9.81 rung adds 202_ltv_webhook_deliveries.claim_token
 * (MysqlWebhookRepository::claimDelivery()) as the installer makes it, keeps every stored row
 * as it was with no claim, and converges again on a table that already has
 * the column (a retried upgrade).
 *
 * @group integration
 */
final class LtvDeliveryClaimTokenUpgradeIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const COLUMNS = 'delivery_id, webhook_id, user_id, event_name, payload, status, attempts, next_attempt_at, last_status_code, last_response_body, created_at, updated_at';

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
        self::q('DELETE FROM 202_ltv_webhook_deliveries');
        $long = self::$db->real_escape_string(str_repeat('é', 1000));
        self::q("INSERT INTO 202_ltv_webhook_deliveries (" . self::COLUMNS . ") VALUES
            (1, 10, 1, 'revenue.recorded', '{}', 'pending', 0, 1800000300, NULL, NULL, 1799999000, 1799999000),
            (2, 10, 1, 'revenue.recorded', '{\"id\":\"msg_x\"}', 'pending', 5, 4294967295, 500, 'down', 1, 1),
            (3, 10, 1, 'customer.updated', '{}', 'failed', 6, 0, 2147483647, '$long', 1799999000, 1799999000),
            (4, 20, 2, 'revenue.recorded', '{}', 'delivered', 1, 0, 204, 'ok', 1799999000, 1799999000),
            (5, 99, 2, 'revenue.recorded', '{}', 'pending', 0, 0, NULL, NULL, 1799999000, 1799999000)");
    }

    /** @return list<array<string, mixed>> */
    private static function stored(): array
    {
        $rows = self::$db->query('SELECT ' . self::COLUMNS . ' FROM 202_ltv_webhook_deliveries ORDER BY delivery_id');
        self::assertInstanceOf(\mysqli_result::class, $rows);

        return $rows->fetch_all(MYSQLI_ASSOC);
    }

    public function testTheRungAddsTheInstalledColumnAndKeepsEveryRow(): void
    {
        self::requireScratch();
        $fresh = self::shape();
        self::assertContains('claim_token', array_column($fresh['columns'], 'COLUMN_NAME'), 'the installer makes the column');
        self::q('ALTER TABLE 202_ltv_webhook_deliveries DROP COLUMN claim_token');
        self::assertNotSame($fresh, self::shape(), 'the positive control: the 1.9.80 table lacks it');
        self::seed();
        $before = self::stored();
        self::version('1.9.80');

        [$out, $err] = self::upgrade();

        self::assertSame('RETURNED true', $out, $err);
        self::assertSame($fresh, self::shape(), 'the table is the installed one');
        self::assertSame($before, self::stored(), 'every row is kept as it was');
        self::assertSame('5', (string) self::$db->query('SELECT COUNT(*) FROM 202_ltv_webhook_deliveries WHERE claim_token IS NULL')->fetch_row()[0], 'and no row has a claim');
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
            FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '202_ltv_webhook_deliveries' ORDER BY ORDINAL_POSITION");
        $keys = self::$db->query("SELECT INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME
            FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '202_ltv_webhook_deliveries' ORDER BY INDEX_NAME, SEQ_IN_INDEX");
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
