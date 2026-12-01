<?php

declare(strict_types=1);

namespace Tests\Upgrade;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\DataSeeder;
use Prosper202\Database\Tables\UserTables;

/**
 * 202_role_permission holds one row per role and permission
 * (documentation/invariants/auth.md, AUTH-18): seeding twice leaves what
 * seeding once does, and the 1.9.80 -> 1.9.81 rung removes the exact
 * duplicates an older table holds, keeps one row of every pair, and leaves
 * the table as the installer makes it.
 *
 * The rung runs as the upgrade page runs it (fixtures/ladder-runner.php).
 *
 * @group integration
 */
final class RolePermissionUniqueUpgradeIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    /** The table as every version before 1.9.81 made it. */
    private const OLD_TABLE = 'CREATE TABLE `202_role_permission` (
          `role_id` int(11) NOT NULL,
          `permission_id` int(11) NOT NULL,
          KEY `role_id` (`role_id`),
          KEY `permission_id` (`permission_id`),
          CONSTRAINT `202_role_permission_ibfk_1` FOREIGN KEY (`role_id`) REFERENCES `202_roles` (`role_id`),
          CONSTRAINT `202_role_permission_ibfk_2` FOREIGN KEY (`permission_id`) REFERENCES `202_permissions` (`permission_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci';

    /** @var list<string>|null 202_version as this class found it */
    private static ?array $versions = null;

    /** @var list<string> the seeded pairs, as the installer leaves them */
    private static array $seeded = [];

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        $found = self::$db->query('SELECT version FROM 202_version');
        self::$versions = array_column($found instanceof \mysqli_result ? $found->fetch_all(MYSQLI_ASSOC) : [], 'version');
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db === null) {
            return;
        }
        self::fresh();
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
        self::fresh();
        self::$seeded = self::pairs();
    }

    private static function fresh(): void
    {
        self::q('DROP TABLE IF EXISTS 202_role_permission');
        self::q(UserTables::rolePermission()->createStatement);
        $seeder = new DataSeeder(self::$db);
        $seeder->seedRoles();
        $seeder->seedPermissions();
        $seeder->seedRolePermissions();
    }

    /** @return list<string> every row as "role>permission", duplicates kept, sorted */
    private static function pairs(): array
    {
        $rows = self::$db->query("SELECT CONCAT(role_id, '>', permission_id) FROM 202_role_permission ORDER BY role_id, permission_id")
            ->fetch_all();

        return array_column($rows, 0);
    }

    /** @return list<array<string, mixed>> the table's indexes, from information_schema */
    private static function indexes(): array
    {
        $result = self::$db->query('SELECT INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME FROM information_schema.STATISTICS'
            . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '202_role_permission' ORDER BY INDEX_NAME, SEQ_IN_INDEX");

        return $result->fetch_all(MYSQLI_ASSOC);
    }

    /** @return list<array<string, mixed>> */
    private static function columns(): array
    {
        $result = self::$db->query('SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS'
            . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '202_role_permission' ORDER BY ORDINAL_POSITION");

        return $result->fetch_all(MYSQLI_ASSOC);
    }

    /** @return array{string, string} */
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

    public function testSeedingTwiceLeavesWhatSeedingOnceDoes(): void
    {
        self::assertNotSame([], self::$seeded);
        self::assertSame(self::$seeded, array_values(array_unique(self::$seeded)), 'one seed writes each pair once');
        (new DataSeeder(self::$db))->seedRolePermissions();
        self::assertSame(self::$seeded, self::pairs());
    }

    public function testADuplicatePairIsRefused(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Duplicate entry');
        self::q('INSERT INTO 202_role_permission (role_id, permission_id) VALUES (1, 1)');
    }

    public function testTheRungKeepsOneRowOfEveryPairAndLeavesTheInstalledTable(): void
    {
        $indexes = self::indexes();
        $columns = self::columns();
        self::assertContains(
            ['INDEX_NAME' => 'role_permission', 'NON_UNIQUE' => '0', 'SEQ_IN_INDEX' => '2', 'COLUMN_NAME' => 'permission_id'],
            array_map(static fn (array $r): array => array_map('strval', $r), $indexes)
        );

        // A 1.9.80 install's table, seeded twice, one pair three times and a
        // pair the seed does not write (an admin's own grant) twice.
        self::q('DROP TABLE 202_role_permission');
        self::q(self::OLD_TABLE);
        (new DataSeeder(self::$db))->seedRolePermissions();
        (new DataSeeder(self::$db))->seedRolePermissions();
        self::q('INSERT INTO 202_role_permission (role_id, permission_id) VALUES (1, 1), (6, 2), (6, 2)');
        self::assertCount(2 * count(self::$seeded) + 3, self::pairs(), 'the old table holds every copy');
        $expected = self::$seeded;
        $expected[] = '6>2';
        sort($expected);

        foreach (['first run', 'second run'] as $run) {
            self::q('DELETE FROM 202_version');
            self::row('202_version', ['version' => '1.9.80']);
            [$out, $err] = self::upgrade();

            self::assertSame('RETURNED true', $out, "$run: $err");
            self::assertStringNotContainsString('Prosper202 upgrade', $err, "$run: a rung that converged logs nothing");
            self::assertSame('1.9.81', (string) self::$db->query('SELECT version FROM 202_version')->fetch_row()[0], $run);
            $pairs = self::pairs();
            sort($pairs);
            self::assertSame($expected, $pairs, "$run: one row of every pair, none lost");
            self::assertSame($indexes, self::indexes(), "$run: the indexes of a fresh install");
            self::assertSame($columns, self::columns(), "$run: the columns of a fresh install");
        }
    }
}
