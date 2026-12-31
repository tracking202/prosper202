<?php

declare(strict_types=1);

namespace Tests\Upgrade;

use PHPUnit\Framework\TestCase;

/**
 * The 1.9.79 -> 1.9.80 step makes the shared goals' columns
 * (202_goals.every_campaign_since, 202_campaign_goals.payable), on a 1.9.79
 * database and on one a 1.9.80 build stamped before they existed. Run on
 * tables without them, as the upgrade page runs it
 * (fixtures/ladder-runner.php), it adds both as the installer makes them, and
 * a second run changes nothing.
 *
 * @group integration
 */
final class SharedGoalsUpgradeIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    /** @var list<string>|null 202_version as this class found it, put back after */
    private static ?array $versions = null;

    /** @var array<string, string> SHOW CREATE TABLE of both tables as installed */
    private static array $installed = [];

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        $found = self::$db->query('SELECT version FROM 202_version');
        $rows = $found instanceof \mysqli_result ? $found->fetch_all(MYSQLI_ASSOC) : [];
        self::$versions = array_column($rows, 'version');
        foreach (['202_goals', '202_campaign_goals'] as $table) {
            self::$installed[$table] = self::shape($table);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db === null) {
            return;
        }
        // Put the columns back if a failed run left them out.
        if (!self::hasColumn('202_goals', 'every_campaign_since')) {
            self::q('ALTER TABLE 202_goals ADD COLUMN `every_campaign_since` int(10) unsigned DEFAULT NULL AFTER `updated_at`');
        }
        if (!self::hasColumn('202_campaign_goals', 'payable')) {
            self::q("ALTER TABLE 202_campaign_goals ADD COLUMN `payable` tinyint(1) unsigned NOT NULL DEFAULT '1' AFTER `updated_at`");
        }
        self::q('DELETE FROM 202_version');
        foreach (self::$versions ?? [] as $version) {
            self::row('202_version', ['version' => $version]);
        }
        self::$db->close();
        self::$db = null;
    }

    protected function setUp(): void
    {
        self::requireScratch();
    }

    /** The table's DDL, less the AUTO_INCREMENT counter. */
    private static function shape(string $table): string
    {
        $ddl = (string) self::$db->query('SHOW CREATE TABLE `' . $table . '`')->fetch_row()[1];

        return (string) preg_replace('/ AUTO_INCREMENT=\d+/', '', $ddl);
    }

    private static function hasColumn(string $table, string $column): bool
    {
        $found = self::$db->query("SHOW COLUMNS FROM `$table` LIKE '$column'");
        self::assertInstanceOf(\mysqli_result::class, $found);

        return $found->num_rows === 1;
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

    private static function stored(string $version): void
    {
        self::q('DELETE FROM 202_version');
        self::row('202_version', ['version' => $version]);
        self::q('DELETE FROM 202_schema_repairs'); // an early build's database has no record of this version's step
    }

    /**
     * @testWith ["1.9.79"]
     *           ["1.9.80"]
     */
    public function testADatabaseWithoutSharedGoalsGetsThem(string $version): void
    {
        self::q('ALTER TABLE 202_goals DROP COLUMN `every_campaign_since`');
        self::q('ALTER TABLE 202_campaign_goals DROP COLUMN `payable`');
        self::assertNotSame(self::$installed['202_goals'], self::shape('202_goals'), 'the table is the early 1.9.80 one');
        self::stored($version);

        [$out, $err] = self::upgrade();

        self::assertSame('RETURNED true', $out, $err);
        self::assertSame('1.9.80', (string) self::$db->query('SELECT version FROM 202_version')->fetch_row()[0]);
        foreach (self::$installed as $table => $ddl) {
            self::assertSame($ddl, self::shape($table), "$table is the installed one");
        }

        // Run again: nothing moves.
        self::stored($version);
        [$out, $err] = self::upgrade();
        self::assertSame('RETURNED true', $out, $err);
        foreach (self::$installed as $table => $ddl) {
            self::assertSame($ddl, self::shape($table), "$table after a second run");
        }
    }
}
