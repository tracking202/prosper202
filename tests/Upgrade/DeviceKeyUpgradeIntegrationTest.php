<?php

declare(strict_types=1);

namespace Tests\Upgrade;

use Api\V3\Auth;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\PrereleaseRepair;
use Prosper202\Database\Tables\UserTables;
use Prosper202\User\ApiKeyStore;

/**
 * 202_api_keys.device_name on an install an earlier build stamped before the
 * column was added (PrereleaseRepair), and on one the 1.9.82 step reaches.
 *
 * @group integration
 */
final class DeviceKeyUpgradeIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 990742;

    public static function setUpBeforeClass(): void
    {
        self::connectScratch();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::q('DELETE FROM 202_api_keys WHERE user_id = ' . self::USER);
            self::$db->close();
            self::$db = null;
        }
    }

    /** @dataProvider stamps */
    public function testAnInstallWithoutTheColumnGetsItAndKeepsItsKeys(string $stamp): void
    {
        $db = self::requireScratch();
        $versions = $db->query('SELECT version FROM 202_version')->fetch_all(MYSQLI_ASSOC);
        $fresh = self::shape();
        self::q('DELETE FROM 202_api_keys WHERE user_id = ' . self::USER);
        try {
            self::q('ALTER TABLE 202_api_keys DROP COLUMN device_name');
            self::q('DELETE FROM 202_version');
            self::row('202_version', ['version' => $stamp]);
            if ($stamp === '1.9.82') {
                self::q("UPDATE 202_schema_repairs SET revision = REPEAT('0', 64) WHERE `repair` = '" . PrereleaseRepair::trigger() . "'");
                self::assertSame(1, $db->affected_rows, 'the installer records its build');
                self::assertTrue(PrereleaseRepair::needed($db, $stamp));
            }
            $key = bin2hex(random_bytes(32));
            // A connection of its own: Auth remembers which columns a connection saw.
            $before = self::connection();
            ApiKeyStore::insert($before, self::USER, $key, 'read', 'Kept', 100);
            self::assertSame('', ApiKeyStore::deviceColumn($before));
            $before->close();

            self::assertFalse(self::hasColumn());
            self::assertStringContainsString('RETURNED true', self::runLadder('--needed'));
            self::assertStringContainsString('RETURNED true', self::runLadder());
            self::assertStringContainsString('RETURNED false', self::runLadder('--needed'));
            self::assertFalse(PrereleaseRepair::needed($db, '1.9.82'));
            self::assertTrue(self::hasColumn());
            self::assertSame($fresh, self::shape());
            self::assertTrue(Auth::apiKeyDeviceColumnExists($db));

            $row = $db->query('SELECT key_hash, scope, label, device_name FROM 202_api_keys WHERE user_id = ' . self::USER)->fetch_row();
            self::assertSame([ApiKeyStore::hash($key), 'read', 'Kept', null], $row, 'a key from before is no device\'s');
        } finally {
            if (!self::hasColumn()) {
                self::q('DROP TABLE 202_api_keys');
                self::q(UserTables::apiKeys()->createStatement);
            }
            PrereleaseRepair::record($db);
            self::q('DELETE FROM 202_version');
            foreach ($versions as $row) {
                self::row('202_version', $row);
            }
        }
    }

    /** @return array<string, array{string}> */
    public static function stamps(): array
    {
        return ['from 1.9.81, by the step' => ['1.9.81'], 'stamped 1.9.82 already, by the repair' => ['1.9.82']];
    }

    private static function hasColumn(): bool
    {
        return in_array('device_name', array_column(self::shape(), 'COLUMN_NAME'), true);
    }

    private static function connection(): \mysqli
    {
        return new \mysqli(
            (string) getenv('P202_TEST_DB_HOST'),
            (string) getenv('P202_TEST_DB_USER'),
            (string) getenv('P202_TEST_DB_PASS'),
            (string) getenv('P202_TEST_DB_NAME'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
    }

    /** @return list<array<string, mixed>> the columns, in order */
    private static function shape(): array
    {
        return self::requireScratch()->query('SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, COLLATION_NAME'
            . " FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '202_api_keys'"
            . ' ORDER BY COLUMN_NAME')->fetch_all(MYSQLI_ASSOC);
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
