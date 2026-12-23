<?php

declare(strict_types=1);

namespace Tests\Upgrade;

use PHPUnit\Framework\TestCase;

/**
 * The 1.9.82 -> 1.9.83 rung makes the extension tables and gives API keys
 * and webhooks their extension_id, and a rerun is a no-op. Run through the
 * ladder itself, not the reconciler.
 *
 * @group integration
 */
final class ExtensionsUpgradeIntegrationTest extends TestCase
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

    public function testTheRungMakesTheTablesAndColumnsAndARerunChangesNothing(): void
    {
        self::requireScratch();
        $tables = ['202_extensions', '202_extension_versions', '202_extension_events', '202_api_keys', '202_ltv_webhooks'];
        $fresh = array_map(self::shape(...), $tables);
        self::assertStringContainsString('`extension_id`', $fresh[3]);
        self::assertStringContainsString('`extension_id`', $fresh[4]);

        // The 1.9.82 shape, with a key and a webhook an account already has.
        self::q('DROP TABLE 202_extensions, 202_extension_versions, 202_extension_events');
        self::q('ALTER TABLE 202_api_keys DROP COLUMN extension_id');
        self::q('ALTER TABLE 202_ltv_webhooks DROP COLUMN extension_id');
        self::q("DELETE FROM 202_ltv_webhooks WHERE user_id = 9873");
        self::q("INSERT INTO 202_ltv_webhooks SET user_id = 9873, webhook_url = 'https://a.example.com/', webhook_secret = 's',"
            . " subscribed_events = '', status = 'active', created_at = 1, updated_at = 1");
        self::version('1.9.82');

        for ($pass = 1; $pass <= 2; $pass++) {
            [$out, $err] = self::upgrade();
            self::assertSame('RETURNED true', $out, $err);
            self::assertStringNotContainsString('Prosper202 upgrade', $err, "pass $pass: a rung that converged logs nothing");
            self::assertSame('1.9.83', self::storedVersion(), "pass $pass");
            self::assertSame($fresh, array_map(self::shape(...), $tables), "pass $pass: the tables are the installed ones");
        }
        $kept = self::$db->query('SELECT extension_id FROM 202_ltv_webhooks WHERE user_id = 9873');
        self::assertInstanceOf(\mysqli_result::class, $kept);
        self::assertSame([['extension_id' => null]], $kept->fetch_all(MYSQLI_ASSOC), 'an existing webhook belongs to no extension');
        self::q('DELETE FROM 202_ltv_webhooks WHERE user_id = 9873');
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

    private static function shape(string $table): string
    {
        $ddl = self::$db->query('SHOW CREATE TABLE ' . $table);
        self::assertInstanceOf(\mysqli_result::class, $ddl);

        return (string) preg_replace('/ AUTO_INCREMENT=\d+/', '', (string) $ddl->fetch_row()[1]);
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
