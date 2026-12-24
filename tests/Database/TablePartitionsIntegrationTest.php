<?php

declare(strict_types=1);

namespace Tests\Database;

use Api\V3\Controllers\SystemController;
use Api\V3\Exception\DatabaseException;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\Exceptions\QueryException;
use Prosper202\Database\PartitionInstaller;
use Prosper202\Database\Schema\PartitionStrategy;
use Prosper202\Database\TablePartitions;

/**
 * An install whose large tables are in one piece, as one made on MySQL 8
 * before 1.9.82 has them, is told so, and the SQL it is given leaves them as
 * the installer makes them on every server.
 *
 * @group integration
 */
final class TablePartitionsIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    public static function setUpBeforeClass(): void
    {
        self::connectScratch();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::unpartition();
            self::$db->close();
            self::$db = null;
        }
    }

    protected function setUp(): void
    {
        self::requireScratch();
        self::unpartition();
    }

    /** @return iterable<string, array{string}> the connection's collation, which is the server's on an install */
    public static function collations(): iterable
    {
        yield 'utf8_unicode_ci' => ['utf8_unicode_ci'];
        yield 'utf8mb4_general_ci' => ['utf8mb4_general_ci'];
        yield 'utf8mb4_bin' => ['utf8mb4_bin'];
    }

    /** @dataProvider collations */
    public function testThisServerCanPartition(string $collation): void
    {
        self::q("SET collation_connection = '$collation'");
        self::assertTrue(PartitionStrategy::isSupported(self::$db));
        self::assertSame(TablePartitions::UNPARTITIONED, TablePartitions::read(self::$db)['state']);
    }

    public function testTheTablesInOnePieceAreListedAndTheSqlPartitionsThemAsTheInstallerDoes(): void
    {
        self::row('202_clicks_record', ['click_id' => 60_000_001, 'click_id_public' => 7]);
        self::row('202_clicks_record', ['click_id' => 3, 'click_id_public' => 8]);
        $layout = self::expectedLayout();

        $read = TablePartitions::read(self::$db);
        self::assertSame(TablePartitions::UNPARTITIONED, $read['state']);
        $listed = array_column($read['unpartitioned'], 'table');
        self::assertEqualsCanonicalizing(array_keys($layout), $listed);
        $sizes = array_column($read['unpartitioned'], 'size_bytes');
        $sorted = $sizes;
        sort($sorted);
        self::assertSame($sorted, $sizes, 'smallest first');
        self::assertStringStartsWith('17 of the 17 tables', (string) TablePartitions::notice($read));

        // As the operator runs it: a session of its own, in the server's own mode.
        $other = self::otherConnection();
        self::assertTrue($other->multi_query((string) TablePartitions::sql($read, time())), $other->error);
        while ($other->more_results()) {
            self::assertTrue($other->next_result(), $other->error);
        }
        self::assertSame(0, $other->errno, $other->error);
        $other->close();

        self::assertSame($layout, self::layout());
        $done = TablePartitions::read(self::$db);
        self::assertSame(['state' => TablePartitions::PARTITIONED, 'unpartitioned' => []], $done);
        self::assertNull(TablePartitions::notice($done));
        self::assertNull(TablePartitions::sql($done, time()));
        $kept = self::$db->query('SELECT click_id_public FROM 202_clicks_record ORDER BY click_id');
        self::assertInstanceOf(\mysqli_result::class, $kept);
        self::assertSame([['8'], ['7']], array_map(
            static fn (array $row): array => [(string) $row[0]],
            $kept->fetch_all(MYSQLI_NUM)
        ));

        // A run that stopped: only what is left is listed, and only that is in the SQL.
        self::q('ALTER TABLE 202_ips REMOVE PARTITIONING');
        $left = TablePartitions::read(self::$db);
        self::assertSame(['202_ips'], array_column($left['unpartitioned'], 'table'));
        self::assertSame(1, substr_count((string) TablePartitions::sql($left, time()), 'ALTER TABLE'));
        self::assertStringStartsWith(
            '1 of the 17 tables a new install partitions is in one piece',
            (string) TablePartitions::notice($left)
        );
    }

    public function testTheInstallerLeavesTheSameLayout(): void
    {
        (new PartitionInstaller(self::$db))->install();

        self::assertSame(self::expectedLayout(), self::layout());
    }

    public function testTheApiGivesTheSqlOnlyWhenAsked(): void
    {
        $controller = new SystemController(self::$db);

        $plain = $controller->partitions([])['data'];
        self::assertSame(['state', 'unpartitioned', 'notice', 'sql'], array_keys($plain));
        self::assertCount(17, $plain['unpartitioned']);
        self::assertNull($plain['sql']);
        self::assertNull($controller->partitions(['sql' => 'false'])['data']['sql']);
        $sql = (string) $controller->partitions(['sql' => '1'])['data']['sql'];
        self::assertSame(17, substr_count($sql, "\nALTER TABLE"));
        self::assertSame([], self::layout(), 'reading it changes nothing');

        $this->expectException(ValidationException::class);
        $controller->partitions(['sql' => 'maybe']);
    }

    public function testAnUnreadServerIsNotOneThatCannotPartition(): void
    {
        $refusing = self::otherConnection(new class () extends \mysqli {
            public function query(string $query, int $result_mode = MYSQLI_STORE_RESULT): \mysqli_result|bool
            {
                return false;
            }
        });
        foreach (
            [
                static fn () => PartitionStrategy::isSupported($refusing),
                static fn () => TablePartitions::read($refusing),
                static fn () => new PartitionInstaller($refusing),
            ] as $ask
        ) {
            try {
                $ask();
                self::fail('a failed read answered');
            } catch (QueryException $e) {
                self::assertStringContainsString('MySQL query failed', $e->getMessage());
            }
        }
        $this->expectException(DatabaseException::class);
        (new SystemController($refusing))->partitions([]);
    }

    /** @return array<string, string> table => "column, partitions, the last boundaries", the same on every server */
    private static function expectedLayout(): array
    {
        $layout = [];
        foreach (['advance', 'record', 'rotator', 'site', 'tracking', 'variable'] as $clicks) {
            $layout['202_clicks_' . $clicks] = 'RANGE click_id 123: 500000 .. 90000000000, MAXVALUE';
        }
        foreach (
            [
                '202_ips' => 'ip_id', '202_ips_v6' => 'ip_id', '202_keywords' => 'keyword_id',
                '202_site_domains' => 'site_domain_id', '202_site_urls' => 'site_url_id',
                '202_tracking_c1' => 'c1_id', '202_tracking_c2' => 'c2_id', '202_tracking_c3' => 'c3_id',
                '202_tracking_c4' => 'c4_id',
            ] as $table => $column
        ) {
            $layout[$table] = "RANGE $column 101: 500000 .. 50000000, MAXVALUE";
        }
        $layout['202_clicks'] = $layout['202_dataengine'] = 'RANGE click_time 158 by week';
        ksort($layout);

        return $layout;
    }

    /** @return array<string, string> */
    private static function layout(): array
    {
        $found = self::$db->query('SELECT TABLE_NAME AS t, PARTITION_METHOD AS m, PARTITION_EXPRESSION AS e,'
            . ' PARTITION_DESCRIPTION AS d FROM INFORMATION_SCHEMA.PARTITIONS WHERE TABLE_SCHEMA = DATABASE()'
            . ' AND PARTITION_NAME IS NOT NULL ORDER BY TABLE_NAME, PARTITION_ORDINAL_POSITION');
        self::assertInstanceOf(\mysqli_result::class, $found);
        $tables = [];
        foreach ($found->fetch_all(MYSQLI_ASSOC) as $row) {
            $tables[$row['t']][$row['m'] . ' ' . trim((string) $row['e'], '`')][] = $row['d'];
        }
        $layout = [];
        foreach ($tables as $table => $by) {
            foreach ($by as $how => $bounds) {
                $n = count($bounds);
                $layout[$table] = "$how $n" . (str_ends_with($how, 'click_time')
                    ? ' by week'
                    : ': ' . $bounds[0] . ' .. ' . $bounds[$n - 2] . ', ' . $bounds[$n - 1]);
            }
        }
        ksort($layout);

        return $layout;
    }

    private static function unpartition(): void
    {
        foreach (array_keys(PartitionStrategy::statements(0)) as $table) {
            self::q("DELETE FROM $table");
        }
        foreach (array_keys(self::layout()) as $table) {
            self::q("ALTER TABLE $table REMOVE PARTITIONING");
        }
    }

    private static function otherConnection(\mysqli $db = new \mysqli()): \mysqli
    {
        $db->real_connect(
            (string) getenv('P202_TEST_DB_HOST'),
            (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: ''),
            (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );

        return $db;
    }
}
