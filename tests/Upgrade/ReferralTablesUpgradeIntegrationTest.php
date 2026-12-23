<?php

declare(strict_types=1);

namespace Tests\Upgrade;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Tables\MiscTables;
use Prosper202\Database\Tables\ReferralTables;

/**
 * The 1.9.82 -> 1.9.83 rung makes the referral, event ledger and
 * agent journal tables as the installer does, and a rerun keeps what they hold.
 *
 * @group integration
 */
final class ReferralTablesUpgradeIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    /** @var list<string> */
    private static array $versions = [];

    public static function setUpBeforeClass(): void
    {
        if (self::connectScratch()) {
            $found = self::$db->query('SELECT version FROM 202_version');
            self::$versions = $found instanceof \mysqli_result ? array_column($found->fetch_all(MYSQLI_ASSOC), 'version') : [];
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db === null) {
            return;
        }
        self::q('DELETE FROM 202_version');
        foreach (self::$versions as $version) {
            self::row('202_version', ['version' => $version]);
        }
        self::q('DELETE FROM 202_ledger_entries');
        self::$db->close();
        self::$db = null;
    }

    public function testTheRungMakesTheTablesAndARerunKeepsTheirRows(): void
    {
        self::requireScratch();
        $installed = self::shapes();
        foreach (array_keys($installed) as $table) {
            self::q("DROP TABLE `$table`");
        }
        for ($pass = 1; $pass <= 2; $pass++) {
            self::q('DELETE FROM 202_version');
            self::row('202_version', ['version' => '1.9.82']);
            [$out, $err] = self::upgrade();
            self::assertSame('RETURNED true', $out, $err);
            self::assertStringNotContainsString('Prosper202 upgrade', $err, "pass $pass: a rung that converged logs nothing");
            self::assertSame('1.9.83', (string) self::$db->query('SELECT version FROM 202_version')->fetch_row()[0]);
            self::assertSame($installed, self::shapes(), "pass $pass");
            if ($pass === 1) {
                self::q("INSERT INTO 202_ledger_entries VALUES (1, 'click', 1, REPEAT('a', 32), REPEAT('b', 32))");
            }
        }
        self::assertSame('1', (string) self::$db->query('SELECT COUNT(*) FROM 202_ledger_entries')->fetch_row()[0]);
    }

    /** @return array<string, string> */
    private static function shapes(): array
    {
        $shapes = [];
        foreach ([...ReferralTables::getDefinitions(), MiscTables::agentJournal()] as $definition) {
            $ddl = self::$db->query('SHOW CREATE TABLE `' . $definition->tableName . '`');
            self::assertInstanceOf(\mysqli_result::class, $ddl, $definition->tableName);
            $shapes[$definition->tableName] = (string) preg_replace('/ AUTO_INCREMENT=\d+/', '', (string) $ddl->fetch_row()[1]);
        }

        return $shapes;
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
