<?php

declare(strict_types=1);

namespace Tests\Upgrade;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Tables\TwoFactorTables;
use Prosper202\User\RememberMeKeys;

/**
 * The 1.9.83 -> 1.9.84 rung makes the two-factor sign-in's tables as the
 * installer does, and a rerun keeps what they hold. It ends the remembered
 * browsers and reset links whose keys the database holds readable.
 *
 * @group integration
 */
final class TwoFactorTablesUpgradeIntegrationTest extends TestCase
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
        self::q('DELETE FROM 202_user_two_factor');
        self::q('DELETE FROM 202_auth_keys WHERE user_id = 990981');
        self::q('DELETE FROM 202_users WHERE user_id = 990981');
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
            self::row('202_version', ['version' => '1.9.83']);
            [$out, $err] = self::upgrade();
            self::assertSame('RETURNED true', $out, $err);
            self::assertStringNotContainsString('Prosper202 upgrade', $err, "pass $pass: a rung that converged logs nothing");
            self::assertSame('1.9.84', (string) self::$db->query('SELECT version FROM 202_version')->fetch_row()[0]);
            self::assertSame($installed, self::shapes(), "pass $pass");
            if ($pass === 1) {
                self::q("INSERT INTO 202_user_two_factor (user_id, enabled_at, last_step) VALUES (990981, 1, 1)");
            }
        }
        self::assertSame('1', (string) self::$db->query('SELECT COUNT(*) FROM 202_user_two_factor')->fetch_row()[0]);
    }

    /** @return array<string, array{string}> */
    public static function startingVersions(): array
    {
        return ['the version before' => ['1.9.83'], 'an earlier build of 1.9.84, which left them' => ['1.9.84']];
    }

    /** @dataProvider startingVersions */
    public function testTheRungEndsTheReadableKeysAndKeepsTheHashedOnes(string $version): void
    {
        self::requireScratch();
        self::q('DELETE FROM 202_users WHERE user_id = 990981');
        self::q('DELETE FROM 202_auth_keys WHERE user_id = 990981');
        self::q("INSERT INTO 202_users SET user_id = 990981, user_name = 'up990981', user_email = '', user_dash_email = '',"
            . " user_pass = 'x', user_timezone = 'UTC', user_time_register = 0, install_hash = '', user_hash = '',"
            . " secret_key = REPEAT('k', 48), p202_customer_api_key = '',"
            . " user_pass_key = REPEAT('a', 64), user_pass_time = " . time());
        $hashed = RememberMeKeys::stored('made by the new code before the upgrade was run');
        foreach ([str_repeat('r', 48), $hashed] as $key) {
            self::row('202_auth_keys', ['user_id' => 990981, 'auth_key' => $key, 'expires' => time() + 86400]);
        }
        self::q('DELETE FROM 202_version');
        self::row('202_version', ['version' => $version]);
        self::q("UPDATE 202_schema_repairs SET revision = REPEAT('0', 64)");

        [$out, $err] = self::upgrade();
        self::assertSame('RETURNED true', $out, $err);
        self::assertStringNotContainsString('Prosper202 upgrade', $err);
        $keys = self::$db->query('SELECT auth_key FROM 202_auth_keys WHERE user_id = 990981')->fetch_all(MYSQLI_NUM);
        self::assertSame([[$hashed]], $keys);
        $user = self::$db->query('SELECT user_pass_key, user_pass_time, user_pass FROM 202_users WHERE user_id = 990981');
        self::assertSame([null, '0', 'x'], array_map(static fn ($v) => $v === null ? null : (string) $v, $user->fetch_row()));
    }

    public function testKeysThatCouldNotBeEndedHoldTheVersionBack(): void
    {
        self::requireScratch();
        self::q('DELETE FROM 202_version');
        self::row('202_version', ['version' => '1.9.83']);
        self::q("CREATE TRIGGER p202_keep_keys BEFORE DELETE ON 202_auth_keys FOR EACH ROW SIGNAL SQLSTATE '45000'");
        self::row('202_auth_keys', ['user_id' => 990981, 'auth_key' => str_repeat('r', 48), 'expires' => time() + 86400]);
        try {
            [, $err] = self::upgrade();
        } finally {
            self::q('DROP TRIGGER p202_keep_keys');
        }
        self::assertStringContainsString('could not end the remembered browsers', $err);
        self::assertSame('1.9.83', self::$db->query('SELECT version FROM 202_version')->fetch_row()[0]);

        [$out, $err] = self::upgrade();
        self::assertSame('RETURNED true', $out, $err);
        self::assertNotSame('1.9.83', self::$db->query('SELECT version FROM 202_version')->fetch_row()[0]);
    }

    /** @return array<string, string> */
    private static function shapes(): array
    {
        $shapes = [];
        foreach (TwoFactorTables::getDefinitions() as $definition) {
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
