<?php

declare(strict_types=1);

namespace Tests\Upgrade;

use Api\V3\Controllers\ClicksController;
use PHPUnit\Framework\TestCase;
use Prosper202\Click\ClickAgent;
use Prosper202\Click\ClickAgentSchema;
use Prosper202\Click\ClickRecord;
use Prosper202\Click\ClickRetention;
use Prosper202\Click\MysqlClickRepository;
use Prosper202\Database\Connection;
use Prosper202\Database\Tables\ClickTables;

/**
 * An install stamped 1.9.82 before 202_click_agents was in that step: the
 * version matches, so only the repair adds it, and until then no click is
 * listed and none can be deleted.
 *
 * @group integration
 */
final class ClickAgentUpgradeIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 990783;
    private const CLICK = 99078301;

    public static function setUpBeforeClass(): void
    {
        self::connectScratch();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::$db->close();
            self::$db = null;
        }
    }

    /** @dataProvider stamps */
    public function testAnInstallStampedBeforeTheTableWasAddedGetsItAndListsAndDeletesItsClicks(string $stamp, string $damage): void
    {
        $db = self::requireScratch();
        $conn = new Connection($db);
        $versions = $db->query('SELECT version FROM 202_version')->fetch_all(MYSQLI_ASSOC);
        $fresh = self::shape();
        try {
            self::q($damage);
            self::q('DELETE FROM 202_version');
            self::row('202_version', ['version' => $stamp]);
            self::assertTrue(ClickAgentSchema::needsRepair($db));

            self::assertStringContainsString('RETURNED true', self::runLadder('--needed'));

            self::assertStringContainsString('RETURNED true', self::runLadder());

            self::assertSame('1.9.82', $db->query('SELECT version FROM 202_version')->fetch_row()[0]);
            self::assertStringContainsString('RETURNED false', self::runLadder('--needed'));
            self::assertFalse(ClickAgentSchema::needsRepair($db));
            self::assertSame($fresh, self::shape());

            (new MysqlClickRepository($conn))->recordClick(new ClickRecord(
                clickId: self::CLICK,
                userId: self::USER,
                clickTime: 1_700_000_000,
                affCampaignId: 4,
                clickIdPublic: (string) self::CLICK,
                agent: new ClickAgent(15, true),
            ));
            $listed = (new ClicksController($db, self::USER))->list(['time_from' => '1', 'time_to' => '1800000000'])['data'];
            self::assertSame(['Google-Agent'], array_column($listed, 'agent'));
            self::assertSame(1, (new ClickRetention($conn))->deleteClicks([self::CLICK])['202_click_agents']);
        } finally {
            // Made afresh: a failure above leaves the damaged one, which CREATE TABLE IF NOT EXISTS would keep.
            self::q('DROP TABLE IF EXISTS 202_click_agents');
            self::q(ClickTables::clickAgents()->createStatement);
            (new ClickRetention($conn))->deleteClicks([self::CLICK]);
            self::q('DELETE FROM 202_version');
            foreach ($versions as $row) {
                self::row('202_version', $row);
            }
        }
    }

    /** @return array<string, array{string, string}> */
    public static function stamps(): array
    {
        $drop = 'DROP TABLE 202_click_agents';

        return [
            '1.9.81, before the table' => ['1.9.81', $drop],
            '1.9.82 without the table' => ['1.9.82', $drop],
            '1.9.82 with a column missing' => ['1.9.82', 'ALTER TABLE 202_click_agents DROP COLUMN proof'],
        ];
    }

    private static function shape(): string
    {
        return (string) self::requireScratch()->query('SHOW CREATE TABLE 202_click_agents')->fetch_row()[1];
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
