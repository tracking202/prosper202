<?php

declare(strict_types=1);

namespace Tests\Database;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\PartitionInstaller;
use Prosper202\Database\Schema\PartitionStrategy;

/**
 * An install that is run again leaves the tables it partitioned as they are,
 * and partitions the ones a stopped run did not reach.
 *
 * @group integration
 */
final class PartitionInstallerIntegrationTest extends TestCase
{
    private const string DATABASE = 'p202_partition_installer_test';

    private ?\mysqli $db = null;

    protected function setUp(): void
    {
        $host = getenv('P202_TEST_DB_HOST');
        if ($host === false || $host === '') {
            self::markTestSkipped('No test database configured (set P202_TEST_DB_HOST).');
        }
        mysqli_report(MYSQLI_REPORT_OFF);
        $db = new \mysqli(
            $host,
            (string) getenv('P202_TEST_DB_USER'),
            (string) getenv('P202_TEST_DB_PASS'),
            '',
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
        self::assertSame(0, $db->connect_errno, (string) $db->connect_error);
        if (!PartitionStrategy::isSupported($db)) {
            self::markTestSkipped('This server has no partition plugin, so nothing is partitioned.');
        }
        $this->db = $db;
        $this->statement('DROP DATABASE IF EXISTS `' . self::DATABASE . '`');
        $this->statement('CREATE DATABASE `' . self::DATABASE . '`');
        self::assertTrue($db->select_db(self::DATABASE));
        foreach ([...PartitionStrategy::getRangePartitionTables(), ...PartitionStrategy::getTimePartitionTables()] as $table) {
            $this->statement("CREATE TABLE `{$table['table']}` (`{$table['column']}` INT UNSIGNED NOT NULL, PRIMARY KEY (`{$table['column']}`))");
        }
    }

    protected function tearDown(): void
    {
        if ($this->db !== null) {
            $this->statement('DROP DATABASE IF EXISTS `' . self::DATABASE . '`');
            $this->db->close();
        }
    }

    private function statement(string $sql): void
    {
        self::assertNotNull($this->db);
        self::assertNotFalse($this->db->query($sql), $sql . ': ' . $this->db->error);
    }

    /** @return array<string, int> table => how many partitions */
    private function partitions(): array
    {
        self::assertNotNull($this->db);
        $result = $this->db->query(
            'SELECT TABLE_NAME AS name, COUNT(PARTITION_NAME) AS parts FROM INFORMATION_SCHEMA.PARTITIONS'
            . ' WHERE TABLE_SCHEMA = DATABASE() GROUP BY TABLE_NAME'
        );
        self::assertInstanceOf(\mysqli_result::class, $result);

        return array_map(intval(...), array_column($result->fetch_all(MYSQLI_ASSOC), 'parts', 'name'));
    }

    public function testASecondRunRebuildsNothingAndFinishesWhatIsMissing(): void
    {
        self::assertNotNull($this->db);
        (new PartitionInstaller($this->db))->install();
        $first = $this->partitions();
        self::assertGreaterThan(5, count($first));
        self::assertGreaterThan(1, min($first), 'every table was partitioned');

        // Told apart from what the installer makes, so a rebuild shows.
        $this->statement('ALTER TABLE `202_clicks` PARTITION BY RANGE (click_time) (PARTITION mine VALUES LESS THAN MAXVALUE)');
        $this->statement('ALTER TABLE `202_keywords` PARTITION BY RANGE (keyword_id) (PARTITION mine VALUES LESS THAN MAXVALUE)');
        $this->statement('ALTER TABLE `202_clicks_site` REMOVE PARTITIONING');
        (new PartitionInstaller($this->db))->install();

        self::assertEquals(['202_clicks' => 1, '202_keywords' => 1] + $first, $this->partitions());
    }
}
