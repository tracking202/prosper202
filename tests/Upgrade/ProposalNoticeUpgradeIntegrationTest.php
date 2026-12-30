<?php

declare(strict_types=1);

namespace Tests\Upgrade;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\PrereleaseRepair;
use Prosper202\Database\Tables\UserTables;
use Prosper202\User\UserDataPurge;

/** @group integration */
final class ProposalNoticeUpgradeIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 990769;

    /** table => a column to lose */
    private const TABLES = [
        'proposal_notices' => 'retry_at',
        'api_key_activity' => 'last_at',
        'api_key_revocations' => 'listed',
    ];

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
    public function testAnInstallStampedBeforeTheTableWasAddedGetsItAndCanDeleteAUser(string $stamp, string $table, string $damage): void
    {
        $db = self::requireScratch();
        $versions = $db->query('SELECT version FROM 202_version')->fetch_all(MYSQLI_ASSOC);
        $fresh = self::shape($table);
        try {
            self::q("$damage 202_$table" . ($damage === 'DROP TABLE' ? '' : ' DROP COLUMN ' . self::TABLES[$table]));
            self::q('DELETE FROM 202_version');
            self::row('202_version', ['version' => $stamp]);
            self::q('DELETE FROM 202_schema_repairs'); // an early build's database has no record of this version's step
            // No earlier build with another definition recorded this one's revision.
            self::q('DELETE FROM 202_schema_repairs');
            self::assertTrue(PrereleaseRepair::needed($db, $stamp));

            self::assertStringContainsString('RETURNED true', self::runLadder('--needed'));

            self::assertStringContainsString('RETURNED true', self::runLadder());

            self::assertSame('1.9.80', $db->query('SELECT version FROM 202_version')->fetch_row()[0]);
            self::assertStringContainsString('RETURNED false', self::runLadder('--needed'));
            self::assertFalse(PrereleaseRepair::needed($db, '1.9.80'));
            self::assertSame($fresh, self::shape($table));

            self::q('DELETE FROM 202_users WHERE user_id = ' . self::USER);
            self::row('202_users', [
                'user_id' => self::USER, 'user_name' => 'proposal-notices', 'user_pass' => 'x', 'user_email' => 'proposal-notices@example.test',
                'user_dash_email' => '', 'user_time_register' => 0, 'install_hash' => '', 'user_hash' => '',
            ]);
            (new UserDataPurge($db))->deleteUser(self::USER);
            self::assertSame('1', (string) $db->query('SELECT user_deleted FROM 202_users WHERE user_id = ' . self::USER)
                ->fetch_row()[0]);
        } finally {
            self::q("DROP TABLE IF EXISTS 202_$table");
            self::q((match ($table) {
                'proposal_notices' => UserTables::proposalNotices(),
                'api_key_activity' => UserTables::apiKeyActivity(),
                'api_key_revocations' => UserTables::apiKeyRevocations(),
            })->createStatement);
            self::q('DELETE FROM 202_version');
            foreach ($versions as $row) {
                self::row('202_version', $row);
            }
            PrereleaseRepair::record($db);
        }
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function stamps(): iterable
    {
        foreach (array_keys(self::TABLES) as $table) {
            yield "$table: 1.9.81 without the table" => ['1.9.81', $table, 'DROP TABLE'];
            yield "$table: 1.9.82 without the table" => ['1.9.82', $table, 'DROP TABLE'];
            yield "$table: 1.9.82 with a column missing" => ['1.9.82', $table, 'ALTER TABLE'];
        }
    }

    private static function shape(string $table): string
    {
        return (string) self::requireScratch()->query("SHOW CREATE TABLE 202_$table")->fetch_row()[1];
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
