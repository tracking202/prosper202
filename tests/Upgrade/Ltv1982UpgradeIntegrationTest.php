<?php

declare(strict_types=1);

namespace Tests\Upgrade;

use PHPUnit\Framework\TestCase;
use Prosper202\Ltv\LtvCurrencySchema;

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
        self::q('ALTER TABLE 202_revenue_events DROP INDEX user_transaction, DROP INDEX user_customer_event, DROP INDEX user_currency');
        self::q('ALTER TABLE 202_subscriptions DROP INDEX user_currency');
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
            self::assertContains('user_currency', array_column($keys, 'Key_name'));
            self::assertSame(2, $db->query("SHOW INDEX FROM 202_subscriptions WHERE Key_name = 'user_currency'")->num_rows);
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

    /** @return array<string, array{list<string>}> */
    public static function missingCurrencyKeys(): array
    {
        return [
            'both' => [['202_revenue_events', '202_subscriptions']],
            'the events\'' => [['202_revenue_events']],
            'the subscriptions\'' => [['202_subscriptions']],
        ];
    }

    /**
     * An install stamped 1.9.82 before the currency keys is asked to upgrade, once.
     *
     * @dataProvider missingCurrencyKeys
     * @param list<string> $tables
     */
    public function testAnInstallStamped1982WithoutTheCurrencyKeysGetsThem(array $tables): void
    {
        $db = self::requireScratch();
        self::version('1.9.82');
        $keys = static fn (): array => $db->query("SELECT TABLE_NAME, SEQ_IN_INDEX, COLUMN_NAME FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE() AND INDEX_NAME = 'user_currency' ORDER BY 1, 2")->fetch_all();
        $fresh = $keys();
        self::assertCount(5, $fresh);
        self::assertFalse(LtvCurrencySchema::needsRepair($db));
        try {
            foreach ($tables as $table) {
                self::q("ALTER TABLE $table DROP INDEX user_currency");
            }
            self::assertSame('RETURNED true', self::upgrade('--needed')[0]);
            [$out, $err] = self::upgrade();
            self::assertSame('RETURNED true', $out, $err);
            self::assertSame($fresh, $keys());
            self::assertSame('RETURNED false', self::upgrade('--needed')[0]);
        } finally {
            LtvCurrencySchema::needsRepair($db) && self::upgrade();
        }
    }

    /** Existing exposures retain their keys while new experiments get their own tables. */
    public function test1981ExposureHistoryRemainsCaseExactAfterUpgradeAndRetry(): void
    {
        $db = self::requireScratch();
        self::version('1.9.81');
        self::q('DROP TABLE IF EXISTS 202_offer_tests, 202_offer_decisions');
        self::q('ALTER TABLE 202_offer_exposures MODIFY pool varchar(40) COLLATE utf8mb4_general_ci NOT NULL');
        self::q("INSERT INTO 202_offer_exposures (user_id, customer_id, pool, campaign_id, shown_at)
            VALUES (97082, 982, 'Studio', 8, 1), (97082, 982, 'studio', 8, 2)");
        try {
            foreach (['upgrade', 'retry'] as $run) {
                [$out, $err] = self::upgrade();
                self::assertSame('RETURNED true', $out, $err);
                self::assertSame('1.9.82', self::storedVersion());
                foreach (['202_offer_tests', '202_offer_decisions'] as $table) {
                    self::assertSame(1, $db->query("SHOW TABLES LIKE '$table'")->num_rows, "$run missing $table");
                }
                self::assertSame(1, $db->query("SHOW COLUMNS FROM 202_offer_tests LIKE 'recorded_count'")->num_rows);
                self::assertSame(
                    [['Studio', '1']],
                    $db->query("SELECT pool, shown_at FROM 202_offer_exposures
                        WHERE user_id=97082 AND pool='Studio'")->fetch_all()
                );
                self::assertSame(2, $db->query('SELECT pool FROM 202_offer_exposures WHERE user_id=97082')->num_rows);
                self::version('1.9.81');
            }
        } finally {
            self::q('DELETE FROM 202_offer_exposures WHERE user_id=97082');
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
    private static function upgrade(string ...$args): array
    {
        $proc = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_log=', __DIR__ . '/fixtures/ladder-runner.php', ...$args],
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
