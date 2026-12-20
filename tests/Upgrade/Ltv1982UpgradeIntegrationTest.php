<?php

declare(strict_types=1);

namespace Tests\Upgrade;

use PHPUnit\Framework\TestCase;

/**
 * Exercise the actual upgrade from the preceding release and a repeat run.
 *
 * @group integration
 */
final class Ltv1982UpgradeIntegrationTest extends TestCase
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

    /** Existing revenue must remain available for ledger and reconciliation reads. */
    public function test1981LedgerGetsItsIndexesAndCanResumeFromAReceipt(): void
    {
        $db = self::requireScratch();
        self::version('1.9.81');
        self::q('DROP TABLE 202_revenue_receipts');
        self::q('ALTER TABLE 202_revenue_events DROP INDEX user_transaction, DROP INDEX user_customer_event');
        self::q("INSERT INTO 202_revenue_events SET user_id=97082, customer_id=982, event_type='purchase',
            amount=24.50, occurred_at=1, source='api', transaction_id='order-982', created_at=1");
        $id = (int) $db->insert_id;
        try {
            [$out, $err] = self::upgrade();
            self::assertSame('RETURNED true', $out, $err);
            self::assertSame('1.9.82', self::storedVersion());
            self::assertSame(1, $db->query("SHOW TABLES LIKE '202_revenue_receipts'")->num_rows);
            $keys = $db->query('SHOW INDEX FROM 202_revenue_events')->fetch_all(MYSQLI_ASSOC);
            self::assertContains('user_transaction', array_column($keys, 'Key_name'));
            self::assertContains('user_customer_event', array_column($keys, 'Key_name'));
            self::q("INSERT INTO 202_revenue_receipts SET user_id=97082, batch_hash=REPEAT('b', 64),
                export_hash=REPEAT('e', 64), receipt='{}', updated_at=1");

            [$out, $err] = self::upgrade();
            self::assertSame('RETURNED true', $out, $err);
            self::assertSame('1.9.82', self::storedVersion());
            self::assertSame('{}', $db->query('SELECT receipt FROM 202_revenue_receipts WHERE user_id=97082')
                ->fetch_row()[0]);
            self::assertSame('24.50000', $db->query("SELECT amount FROM 202_revenue_events WHERE event_id=$id")
                ->fetch_row()[0]);
        } finally {
            self::q("DELETE FROM 202_revenue_events WHERE event_id=$id");
            if ($db->query("SHOW TABLES LIKE '202_revenue_receipts'")->num_rows > 0) {
                self::q('DELETE FROM 202_revenue_receipts WHERE user_id=97082');
            }
        }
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
