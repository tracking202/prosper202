<?php

declare(strict_types=1);

namespace Tests\Upgrade;

use PHPUnit\Framework\TestCase;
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
            self::q('ALTER TABLE 202_notification_pending DROP COLUMN transport_lease_until, DROP COLUMN acknowledgement_sequence');
            self::q('DROP TABLE 202_notification_ack_counters');
            self::q('INSERT INTO 202_notification_pending SET user_id=' . self::USER . ",conv_id=99066000,pixel_id=10,
                kind='reached',status='sent',url='https://network.test/reached',attempts=1,next_attempt_at=61,created_at=1,sent_at=1");
            self::q('DELETE FROM 202_version');
            self::row('202_version', ['version' => '1.9.80']);
            self::upgrade();

            self::assertSame($freshQueue, self::shape('202_notification_pending'));
            self::assertSame($freshCounter, self::shape('202_notification_ack_counters'));
            self::assertSame([null, null], $db->query('SELECT acknowledgement_sequence, transport_lease_until'
                . ' FROM 202_notification_pending WHERE user_id=' . self::USER)->fetch_row());
            self::q('INSERT INTO 202_notification_ack_counters SET user_id=' . self::USER . ',last_sequence=7');
            self::q('UPDATE 202_notification_pending SET acknowledgement_sequence=7 WHERE user_id=' . self::USER);
            self::upgrade();

            self::assertSame(7, (int) $db->query('SELECT acknowledgement_sequence FROM 202_notification_pending WHERE user_id=' . self::USER)
                ->fetch_row()[0]);
            self::assertSame(7, (int) $db->query('SELECT last_sequence FROM 202_notification_ack_counters WHERE user_id=' . self::USER)
                ->fetch_row()[0]);
        } finally {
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
            self::row('202_version', ['version' => '1.9.81']);
            self::assertFalse(NotificationSchema::needsRepair($db));

            foreach (['acknowledgement_sequence', 'transport_lease_until'] as $column) {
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
        self::assertSame('1.9.81', self::requireScratch()->query('SELECT version FROM 202_version')->fetch_row()[0]);
    }
}
