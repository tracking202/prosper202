<?php

declare(strict_types=1);

namespace Tests\Upgrade;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\ClickId;
use Prosper202\Database\PartitionInstaller;
use Prosper202\Database\Schema\PartitionStrategy;

/**
 * The tables partitioned by click_id hold the edge's clicks in partitions of
 * their own, on a new install (PartitionInstaller) and on one upgraded from
 * 1.9.81 (_upgrade_edge_partitions(), run through the ladder), whose last
 * partition took every id past the install's hundred.
 *
 * @group integration
 */
final class EdgePartitionsUpgradeIntegrationTest extends TestCase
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
        self::$versions = $found instanceof \mysqli_result ? array_column($found->fetch_all(MYSQLI_ASSOC), 'version') : [];
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db === null) {
            return;
        }
        self::unpartition();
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
        self::unpartition();
    }

    /** The installer itself, on every table it partitions. */
    public function testTheInstallerGivesTheTablesCutByClickIdTheEdgesPartitions(): void
    {
        $installer = new PartitionInstaller(self::$db);
        $installer->install();

        self::assertCount(6, self::clickTables());
        // MySQL 8 lists no partition plugin, which the installer reads as "cannot partition".
        if (!$installer->isPartitioningSupported()) {
            foreach (self::clickTables() as $table) {
                self::assertSame([], self::partitions($table), $table);
            }
            return;
        }
        foreach (self::clickTables() as $table) {
            self::assertSame('e1', self::partitionOf($table, ClickId::EDGE_FIRST), $table);
            self::assertSame('emax', self::partitionOf($table, ClickId::EDGE_FALLBACK_FIRST), $table);
        }
        // 202_clicks and 202_dataengine are cut by week: an edge click falls in its week's partition.
        foreach (['202_clicks', '202_dataengine'] as $table) {
            self::assertSame([], preg_grep('/^e/', array_keys(self::partitions($table))));
        }
    }

    public function testANewInstallAndAnUpgradedOnePutAnEdgeClickInTheSamePartition(): void
    {
        $fresh = [];
        foreach (self::clickTables() as $table) {
            self::q(PartitionStrategy::byRange($table, 'click_id', 100, 500000, true));
            $fresh[$table] = self::partitions($table);
            self::assertSame('p101', self::partitionOf($table, 60_000_000));
            self::assertSame('p101', self::partitionOf($table, ClickId::EDGE_FIRST - 1));
            self::assertSame('e1', self::partitionOf($table, ClickId::EDGE_FIRST));
            self::assertSame('e2', self::partitionOf($table, ClickId::EDGE_FIRST + 2_500_000));
            self::assertSame('e21', self::partitionOf($table, ClickId::EDGE_FALLBACK_FIRST - 1));
            self::assertSame('emax', self::partitionOf($table, ClickId::EDGE_FALLBACK_FIRST));
            self::q("DELETE FROM $table");
            self::q("ALTER TABLE $table REMOVE PARTITIONING");
            // As 1.9.81 and every release before it left the table.
            self::q(PartitionStrategy::byRange($table, 'click_id', 100, 500000));
            self::insertClick($table, 60_000_000);
        }
        self::q(PartitionStrategy::byRange('202_ips', 'ip_id', 100, 500000));
        $ips = self::partitions('202_ips');

        for ($pass = 1; $pass <= 2; $pass++) {
            // As on a server set to utf8_unicode_ci, whose collation MySQL 8 does not compare with its own words'.
            self::upgradeFrom('1.9.81', $pass, 'utf8_unicode_ci');
            foreach (self::clickTables() as $table) {
                self::assertSame($fresh[$table], self::partitions($table), "$table, pass $pass");
            }
            self::assertSame($ips, self::partitions('202_ips'), 'no edge id is an ip_id');
        }
        foreach (self::clickTables() as $table) {
            self::assertSame(1, self::held($table, 'p101'), "$table keeps the click its last partition held");
            self::assertSame('e1', self::partitionOf($table, ClickId::EDGE_FIRST + 7));
        }
    }

    public function testATableThatIsNotPartitionedIsLeftAlone(): void
    {
        self::upgradeFrom('1.9.81', 1);
        foreach (self::clickTables() as $table) {
            self::assertSame([], self::partitions($table));
        }
    }

    /** The split copies the partition and holds clicks back meanwhile: a full one waits for the operator. */
    public function testALastPartitionHoldingMillionsOfClicksIsLeftAndTheStatementLogged(): void
    {
        $table = '202_clicks_variable';
        self::q(PartitionStrategy::byRange($table, 'click_id', 100, 500000));
        $before = self::partitions($table);
        $digits = '(SELECT 0 AS d UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4'
            . ' UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9)';
        self::q("INSERT INTO $table (click_id, variable_set_id)"
            . ' SELECT 60000000 + a.d + 10*b.d + 100*c.d + 1000*d.d + 10000*e.d + 100000*f.d + 1000000*g.d, 0'
            . " FROM $digits a, $digits b, $digits c, $digits d, $digits e, $digits f, (SELECT 0 AS d UNION ALL SELECT 1) g");
        $analyzed = self::$db->query("ANALYZE TABLE $table");
        self::assertInstanceOf(\mysqli_result::class, $analyzed);

        $err = self::runUpgrade('1.9.81');

        self::assertSame($before, self::partitions($table));
        self::assertStringContainsString("Prosper202 upgrade: $table keeps one partition for the click ids past 50000000", $err);
        $statement = PartitionStrategy::splitAtEdge($table, 'p101');
        self::assertStringContainsString($statement, $err);
        // The statement in the log is one the operator can run.
        self::q("DELETE FROM $table");
        self::q($statement);
        self::assertSame('e1', self::partitionOf($table, ClickId::EDGE_FIRST));
    }

    /** Every table the installer partitions, emptied and in one piece. */
    private static function unpartition(): void
    {
        foreach ([...PartitionStrategy::getRangePartitionTables(), ...PartitionStrategy::getTimePartitionTables()] as $config) {
            self::q('DELETE FROM ' . $config['table']);
            if (self::partitions($config['table']) !== []) {
                self::q('ALTER TABLE ' . $config['table'] . ' REMOVE PARTITIONING');
            }
        }
    }

    /** @return list<string> */
    private static function clickTables(): array
    {
        $tables = [];
        foreach (PartitionStrategy::getRangePartitionTables() as $config) {
            if ($config['column'] === 'click_id') {
                $tables[] = $config['table'];
            }
        }

        return $tables;
    }

    /** @return array<string, string> name => upper bound */
    private static function partitions(string $table): array
    {
        $found = self::$db->query('SELECT PARTITION_NAME, PARTITION_DESCRIPTION FROM INFORMATION_SCHEMA.PARTITIONS'
            . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$table' AND PARTITION_NAME IS NOT NULL"
            . ' ORDER BY PARTITION_ORDINAL_POSITION');
        self::assertInstanceOf(\mysqli_result::class, $found);

        return array_column($found->fetch_all(MYSQLI_NUM), 1, 0);
    }

    private static function insertClick(string $table, int $clickId): void
    {
        $columns = ['click_id' => $clickId];
        $found = self::$db->query('SELECT COLUMN_NAME, IS_NULLABLE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE()'
            . " AND TABLE_NAME = '$table' AND COLUMN_DEFAULT IS NULL");
        self::assertInstanceOf(\mysqli_result::class, $found);
        foreach ($found->fetch_all(MYSQLI_NUM) as [$column, $nullable]) {
            if ($nullable === 'NO' && $column !== 'click_id') {
                $columns[$column] = 0;
            }
        }
        self::row($table, $columns);
    }

    /** The partition a click written with this id is in. */
    private static function partitionOf(string $table, int $clickId): string
    {
        self::insertClick($table, $clickId);
        $in = [];
        foreach (array_keys(self::partitions($table)) as $name) {
            $found = self::$db->query("SELECT 1 FROM $table PARTITION ($name) WHERE click_id = $clickId");
            self::assertInstanceOf(\mysqli_result::class, $found);
            if ($found->num_rows === 1) {
                $in[] = $name;
            }
        }
        self::assertCount(1, $in);

        return $in[0];
    }

    private static function held(string $table, string $partition): int
    {
        $found = self::$db->query("SELECT COUNT(*) FROM $table PARTITION ($partition)");
        self::assertInstanceOf(\mysqli_result::class, $found);

        return (int) $found->fetch_row()[0];
    }

    private static function upgradeFrom(string $version, int $pass, string $collation = ''): void
    {
        $err = self::runUpgrade($version, $collation);
        self::assertStringNotContainsString('Prosper202 upgrade', $err, "pass $pass: a rung that converged logs nothing");
    }

    /** @return string what the ladder logged */
    private static function runUpgrade(string $version, string $collation = ''): string
    {
        self::q('DELETE FROM 202_version');
        self::row('202_version', ['version' => $version]);
        $proc = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_log=', __DIR__ . '/fixtures/ladder-runner.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            ['P202_TEST_COLLATION' => $collation] + getenv()
        );
        self::assertIsResource($proc);
        $out = trim((string) stream_get_contents($pipes[1]));
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($proc), $err);
        self::assertSame('RETURNED true', $out, $err);
        $stored = self::$db->query('SELECT version FROM 202_version');
        self::assertInstanceOf(\mysqli_result::class, $stored);
        self::assertSame('1.9.82', (string) $stored->fetch_row()[0]);

        return $err;
    }
}
