<?php

declare(strict_types=1);

namespace Tests\Upgrade;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Database\Tables\ConversionTables;
use Prosper202\Notifications\NotificationOutbox;
use Prosper202\Notifications\NotificationSchema;

/** @group integration */
final class NotificationAcknowledgementUpgradeIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 990660;

    public static function setUpBeforeClass(): void
    {
        self::connectScratch();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::q('DELETE FROM 202_notification_pending WHERE user_id = ' . self::USER);
            self::q('DELETE FROM 202_notification_ack_counters WHERE user_id = ' . self::USER);
            self::$db->close();
            self::$db = null;
        }
    }

    public function testTheUpgradeInstallsAcknowledgementOrderWithoutInventingLegacySequences(): void
    {
        $db = self::requireScratch();
        $versions = $db->query('SELECT version FROM 202_version')->fetch_all(MYSQLI_ASSOC);
        $freshQueue = self::shape('202_notification_pending');
        $freshCounter = self::shape('202_notification_ack_counters');
        try {
            self::q('ALTER TABLE 202_notification_pending DROP COLUMN attempt_evidence, DROP COLUMN transport_lease_until,'
                . ' DROP COLUMN acknowledgement_sequence');
            self::q('DROP TABLE 202_notification_ack_counters');
            self::q('INSERT INTO 202_notification_pending SET user_id=' . self::USER . ",conv_id=99066000,pixel_id=10,
                kind='reached',status='sent',url='https://network.test/reached',attempts=1,next_attempt_at=61,created_at=1,sent_at=1");
            self::q('DELETE FROM 202_version');
            self::row('202_version', ['version' => '1.9.80']);
            self::upgrade();

            self::assertSame($freshQueue, self::shape('202_notification_pending'));
            self::assertSame($freshCounter, self::shape('202_notification_ack_counters'));
            self::assertSame([null, null, null], $db->query('SELECT acknowledgement_sequence, transport_lease_until, attempt_evidence'
                . ' FROM 202_notification_pending WHERE user_id=' . self::USER)->fetch_row());
            self::q('INSERT INTO 202_notification_ack_counters SET user_id=' . self::USER . ',last_sequence=7');
            self::q('UPDATE 202_notification_pending SET acknowledgement_sequence=7 WHERE user_id=' . self::USER);
            self::upgrade();

            self::assertSame(7, (int) $db->query('SELECT acknowledgement_sequence FROM 202_notification_pending WHERE user_id=' . self::USER)
                ->fetch_row()[0]);
            self::assertSame(7, (int) $db->query('SELECT last_sequence FROM 202_notification_ack_counters WHERE user_id=' . self::USER)
                ->fetch_row()[0]);
        } finally {
            // Keep the legacy receipt out of the next counter-recovery fixture.
            self::q('DELETE FROM 202_notification_pending WHERE user_id=' . self::USER . ' AND conv_id=99066000');
            self::q('DELETE FROM 202_notification_ack_counters WHERE user_id=' . self::USER);
            self::q('DELETE FROM 202_version');
            foreach ($versions as $row) {
                self::row('202_version', $row);
            }
        }
    }

    public function testTheCurrentVersionCanRepairAnIncompleteNotificationSchema(): void
    {
        $db = self::requireScratch();
        $versions = $db->query('SELECT version FROM 202_version')->fetch_all(MYSQLI_ASSOC);
        try {
            self::q('DELETE FROM 202_version');
            self::row('202_version', ['version' => '1.9.82']);
            self::assertFalse(NotificationSchema::needsRepair($db));

            self::q('ALTER TABLE 202_notification_pending DROP INDEX user_receipt');
            self::assertTrue(NotificationSchema::needsRepair($db));
            self::upgrade();
            self::assertFalse(NotificationSchema::needsRepair($db));

            foreach (['acknowledgement_sequence', 'transport_lease_until', 'attempt_evidence'] as $column) {
                self::q('ALTER TABLE 202_notification_pending DROP COLUMN ' . $column);
                self::assertTrue(NotificationSchema::needsRepair($db));
                self::upgrade();
                self::assertFalse(NotificationSchema::needsRepair($db));
            }

            self::q('DROP TABLE 202_notification_ack_counters');
            self::assertTrue(NotificationSchema::needsRepair($db));
            self::upgrade();
            self::assertFalse(NotificationSchema::needsRepair($db));
        } finally {
            self::q('DELETE FROM 202_version');
            foreach ($versions as $row) {
                self::row('202_version', $row);
            }
        }
    }

    /** @dataProvider missingCounterPaths */
    public function testAMissingCounterResumesAbovePersistedReceipts(bool $upgradeFirst, bool $stale = false): void
    {
        $db = self::requireScratch();
        $user = self::USER + 1;
        $conv = 99066001;
        $otherConv = 99066002;
        $now = 1800000000;
        $versions = $db->query('SELECT version FROM 202_version')->fetch_all(MYSQLI_ASSOC);
        try {
            self::q('DELETE FROM 202_version');
            self::row('202_version', ['version' => '1.9.82']);
            self::q("INSERT INTO 202_notification_pending
                SET user_id=$user,conv_id=$conv,pixel_id=10,kind='reached',status='sent',
                    url='https://network.test/reached',attempts=1,next_attempt_at=$now,
                    created_at=$now,sent_at=$now,acknowledgement_sequence=7");
            self::q('DROP TABLE 202_notification_ack_counters');

            if ($upgradeFirst) {
                self::upgrade();
                self::assertSame(7, (int) $db->query(
                    "SELECT last_sequence FROM 202_notification_ack_counters WHERE user_id=$user"
                )->fetch_row()[0]);
            } else {
                // The sender runs after CREATE TABLE, before the upgrade has seeded it.
                self::q(ConversionTables::notificationAckCounters()->createStatement);
                if ($stale) {
                    self::q("INSERT INTO 202_notification_ack_counters SET user_id=$user,last_sequence=1");
                }
                self::assertTrue(NotificationSchema::needsRepair($db));
            }

            self::q("INSERT INTO 202_notification_pending
                SET user_id=$user,conv_id=$conv,pixel_id=10,kind='retraction',status='pending',
                    url='https://network.test/retraction',next_attempt_at=$now,created_at=$now");
            $worker = new NotificationOutbox(new Connection($db), static fn (): int => $now, static fn (): bool => true);
            self::assertSame(1, $worker->sendDue(10, [$conv])['sent']);
            $receipts = $db->query(
                "SELECT acknowledgement_sequence FROM 202_notification_pending
                 WHERE user_id=$user AND sent_at=$now ORDER BY notification_id"
            )->fetch_all();
            self::assertSame([7, 8], array_map(static fn (array $row): int => (int) $row[0], $receipts));

            self::q("UPDATE 202_notification_ack_counters SET last_sequence=12 WHERE user_id=$user");
            self::q('DELETE FROM 202_notification_ack_counters WHERE user_id=' . self::USER);
            self::q('INSERT INTO 202_notification_pending SET user_id=' . self::USER
                . ",conv_id=$otherConv,pixel_id=10,kind='reached',status='sent',url='https://network.test/reached',
                    attempts=1,next_attempt_at=$now,created_at=$now,sent_at=$now,acknowledgement_sequence=4");
            self::upgrade();
            self::assertSame(12, (int) $db->query(
                "SELECT last_sequence FROM 202_notification_ack_counters WHERE user_id=$user"
            )->fetch_row()[0]);
            self::assertSame(4, (int) $db->query(
                'SELECT last_sequence FROM 202_notification_ack_counters WHERE user_id=' . self::USER
            )->fetch_row()[0]);
            self::assertFalse(NotificationSchema::needsRepair($db));
        } finally {
            self::q("DELETE FROM 202_notification_pending WHERE user_id=$user OR (user_id=" . self::USER
                . " AND conv_id=$otherConv)");
            self::q("DELETE FROM 202_notification_ack_counters WHERE user_id=$user");
            self::q('DELETE FROM 202_version');
            foreach ($versions as $row) {
                self::row('202_version', $row);
            }
        }
    }

    /** @return array<string, array{bool, 1?: bool}> */
    public static function missingCounterPaths(): array
    {
        return [
            'sender encounters a nonzero restored counter before repair' => [false, true],
            'upgrade recreates and seeds the counter' => [true],
            'sender uses a newly recreated counter before seeding' => [false],
        ];
    }

    private static function shape(string $table): string
    {
        $ddl = self::requireScratch()->query('SHOW CREATE TABLE ' . $table)->fetch_row()[1];

        return (string) preg_replace('/ AUTO_INCREMENT=\d+/', '', $ddl);
    }

    private static function upgrade(): void
    {
        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_log=', __DIR__ . '/fixtures/ladder-runner.php'],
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
        self::assertSame('1.9.82', self::requireScratch()->query('SELECT version FROM 202_version')->fetch_row()[0]);
    }
}
