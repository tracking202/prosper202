<?php

declare(strict_types=1);

namespace Tests\Upgrade;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\PrereleaseRepair;

/** @group integration */
final class OutboxUpgradeIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 990742;

    public static function setUpBeforeClass(): void
    {
        self::connectScratch();
    }

    public static function tearDownAfterClass(): void
    {
        self::$db?->close();
        self::$db = null;
    }

    /** @dataProvider stamps */
    public function testAnInstallStampedBeforeTheTableWasAddedGetsItAboveTheOldQueuesNumbers(string $stamp, string $damage): void
    {
        $db = self::requireScratch();
        $versions = $db->query('SELECT version FROM 202_version')->fetch_all(MYSQLI_ASSOC);
        $fresh = self::shape();
        self::assertFalse(PrereleaseRepair::needed($db, '1.9.80'));
        try {
            self::q('DELETE FROM 202_schema_repairs');
            self::q($damage);
            self::q('DELETE FROM 202_version');
            self::row('202_version', ['version' => $stamp]);
            self::q('DELETE FROM 202_schema_repairs'); // an early build's database has no record of this version's step
            self::row('202_ltv_webhook_deliveries', ['delivery_id' => 4321, 'webhook_id' => 1, 'user_id' => self::USER,
                'event_name' => 'revenue.recorded', 'payload' => '{}', 'status' => 'pending', 'attempts' => 0,
                'next_attempt_at' => 1, 'created_at' => 1, 'updated_at' => 1]);
            self::assertStringContainsString('RETURNED true', self::runLadder('--needed'));

            self::assertStringContainsString('RETURNED true', self::runLadder());

            self::assertSame('1.9.80', $db->query('SELECT version FROM 202_version')->fetch_row()[0]);
            self::assertStringContainsString('RETURNED false', self::runLadder('--needed'));
            self::assertSame($fresh, self::shape());
            self::row('202_outbox', ['channel' => 'webhook', 'endpoint_id' => 1,
                'user_id' => self::USER, 'event_name' => 'x', 'message_id' => 'msg_1', 'payload' => '{}', 'status' => 'pending',
                'next_attempt_at' => 1, 'created_at' => 1, 'updated_at' => 1]);
            self::assertGreaterThan(1000000, $db->insert_id, 'a new delivery never has an old one\'s number');
        } finally {
            self::shape() === $fresh || self::runLadder();
            foreach (['202_outbox', '202_ltv_webhook_deliveries'] as $table) {
                self::q("DELETE FROM $table WHERE user_id = " . self::USER);
            }
            self::q('DELETE FROM 202_version');
            foreach ($versions as $row) {
                self::row('202_version', $row);
            }
        }
    }

    /** @return array<string, array{string, string}> */
    public static function stamps(): array
    {
        return [
            '1.9.81 without the table' => ['1.9.81', 'DROP TABLE 202_outbox'],
            '1.9.82 without the table' => ['1.9.82', 'DROP TABLE 202_outbox'],
            '1.9.83 without the table' => ['1.9.83', 'DROP TABLE 202_outbox'],
            '1.9.82 without an index of the log' => ['1.9.82', 'ALTER TABLE 202_destination_deliveries DROP INDEX user_status'],
            '1.9.82 without the receivers\' table' => ['1.9.82', 'DROP TABLE 202_delivery_receivers'],
            '1.9.82 without the receivers\' order' => ['1.9.82', 'ALTER TABLE 202_outbox DROP INDEX endpoint_due, DROP INDEX queued'],
            '1.9.82 without the pixels\' order' => ['1.9.82', 'ALTER TABLE 202_notification_pending DROP INDEX receiver_due'],
            '1.9.82 without the destinations\' order' => ['1.9.82', 'ALTER TABLE 202_destination_deliveries DROP INDEX receiver_due'],
            '1.9.82 with a column missing' => ['1.9.82', 'ALTER TABLE 202_outbox DROP COLUMN replayed_at'],
            '1.9.82 without when a delivery first failed' => ['1.9.82', 'ALTER TABLE 202_outbox DROP COLUMN first_failed_at'],
        ];
    }

    private static function shape(): string
    {
        $shape = '';
        foreach (['202_outbox', '202_delivery_receivers', '202_notification_pending', '202_destination_deliveries'] as $table) {
            if (self::requireScratch()->query("SHOW TABLES LIKE '$table'")->num_rows === 0) {
                continue;
            }
            // The next number is part of the statement and not of the shape; an index put back stands last.
            $lines = explode("\n", (string) preg_replace('/ AUTO_INCREMENT=\d+/', '',
                (string) self::requireScratch()->query('SHOW CREATE TABLE ' . $table)->fetch_row()[1]));
            $lines = array_map(static fn (string $line): string => rtrim($line, ','), $lines);
            sort($lines);
            $shape .= implode("\n", $lines) . "\n";
        }

        return $shape;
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
