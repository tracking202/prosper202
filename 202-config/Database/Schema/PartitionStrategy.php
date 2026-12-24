<?php
declare(strict_types=1);

namespace Prosper202\Database\Schema;

use mysqli;
use Prosper202\Click\ClickId;
use Prosper202\Database\Exceptions\QueryException;

/**
 * Strategies for creating MySQL table partitions.
 */
final class PartitionStrategy
{
    /**
     * Default number of range partitions to create.
     */
    private const int DEFAULT_PARTITION_COUNT = 100;

    /**
     * Default increment for range partitions.
     */
    private const int DEFAULT_RANGE_INCREMENT = 500000;

    /**
     * The edge's click ids (ClickId::EDGE_FIRST up) in the tables keyed on
     * click_id: 20 partitions of 2,500,000, the 50 million ids the install's
     * own 100 hold in a fifth of the files, since an install with no edge
     * keeps them empty.
     */
    private const int EDGE_PARTITION_COUNT = 20;
    private const int EDGE_INCREMENT = 2500000;

    /**
     * Generate a RANGE partition SQL statement by ID column.
     *
     * @param string $tableName The table to partition
     * @param string $column The column to partition by
     * @param int $partitions Number of partitions to create
     * @param int $increment Value increment per partition
     * @param bool $edge Whether the column holds click ids, so the last partition is split at the edge's
     * @return string The ALTER TABLE statement for partitioning
     */
    public static function byRange(
        string $tableName,
        string $column,
        int $partitions = self::DEFAULT_PARTITION_COUNT,
        int $increment = self::DEFAULT_RANGE_INCREMENT,
        bool $edge = false
    ): string {
        $sql = "ALTER TABLE `{$tableName}` PARTITION BY RANGE ({$column}) (";

        $partitionDefs = [];
        for ($i = 1; $i <= $partitions; $i++) {
            $value = $increment * $i;
            $partitionDefs[] = "PARTITION p{$i} VALUES LESS THAN ({$value}) ENGINE = InnoDB";
        }

        // Add MAXVALUE partition
        $maxPartition = $partitions + 1;
        if ($edge) {
            array_push($partitionDefs, ...self::edgeRanges("p{$maxPartition}"));
        } else {
            $partitionDefs[] = "PARTITION p{$maxPartition} VALUES LESS THAN MAXVALUE ENGINE = InnoDB";
        }

        $sql .= implode(',', $partitionDefs);
        $sql .= ")";

        return $sql;
    }

    /**
     * The statement that splits a table's last partition (VALUES LESS THAN
     * MAXVALUE, named $last) at the edge's click ids, as byRange() makes it
     * on a new install. It copies the rows $last holds, none on an install
     * that has given out fewer ids than its own partitions cover.
     */
    public static function splitAtEdge(string $tableName, string $last): string
    {
        return "ALTER TABLE `{$tableName}` REORGANIZE PARTITION `{$last}` INTO ("
            . implode(',', self::edgeRanges("`{$last}`")) . ')';
    }

    /**
     * The install's last partition, ended at the edge's first id; the edge's;
     * one for the rest of its main range; and the last, for its fallback ids.
     *
     * @return list<string>
     */
    private static function edgeRanges(string $last): array
    {
        $ranges = ["PARTITION {$last} VALUES LESS THAN (" . ClickId::EDGE_FIRST . ') ENGINE = InnoDB'];
        for ($i = 1; $i <= self::EDGE_PARTITION_COUNT; $i++) {
            $value = ClickId::EDGE_FIRST + self::EDGE_INCREMENT * $i;
            $ranges[] = "PARTITION e{$i} VALUES LESS THAN ({$value}) ENGINE = InnoDB";
        }
        $rest = self::EDGE_PARTITION_COUNT + 1;
        $ranges[] = "PARTITION e{$rest} VALUES LESS THAN (" . ClickId::EDGE_FALLBACK_FIRST . ') ENGINE = InnoDB';
        $ranges[] = 'PARTITION emax VALUES LESS THAN MAXVALUE ENGINE = InnoDB';

        return $ranges;
    }

    /**
     * Generate a RANGE partition SQL statement by time column.
     *
     * @param string $tableName The table to partition
     * @param string $column The time column to partition by
     * @param int $startTime Unix timestamp to start from
     * @param int $weeksAhead Number of weeks into the future to partition
     * @return string The ALTER TABLE statement for partitioning
     */
    public static function byTime(
        string $tableName,
        string $column,
        int $startTime,
        int $weeksAhead = 156 // 3 years
    ): string {
        $sql = "ALTER TABLE `{$tableName}` PARTITION BY RANGE ({$column}) (";

        $partitionDefs = [];
        $partitionTime = $startTime;
        $endTime = strtotime("+{$weeksAhead} weeks", $startTime);

        $i = 0;
        while ($partitionTime <= $endTime) {
            $partitionDefs[] = "PARTITION p{$i} VALUES LESS THAN ({$partitionTime}) ENGINE = InnoDB";
            $partitionTime = strtotime('+1 week', $partitionTime);
            $i++;
        }

        // Add MAXVALUE partition
        $partitionDefs[] = "PARTITION p{$i} VALUES LESS THAN MAXVALUE ENGINE = InnoDB";

        $sql .= implode(',', $partitionDefs);
        $sql .= ")";

        return $sql;
    }

    /**
     * Whether this server can partition an InnoDB table. MariaDB does it with
     * a plugin named partition, which can be missing or switched off. MySQL 8
     * has it in InnoDB itself and lists no plugin, so there the version
     * answers; the server's own, since a proxy may put another in
     * mysqli::$server_info.
     *
     * @throws QueryException when the server does not say: that is not
     *   "unsupported", which the installer skips without a word
     */
    public static function isSupported(mysqli $connection): bool
    {
        $result = $connection->query(
            "SELECT VERSION() AS version, (SELECT COUNT(*) FROM INFORMATION_SCHEMA.PLUGINS"
            . " WHERE PLUGIN_NAME = 'partition' AND PLUGIN_STATUS = 'ACTIVE') AS plugin"
        );
        if (!$result instanceof \mysqli_result) {
            throw new QueryException(
                'MySQL query failed: ' . $connection->error . ' [errno ' . $connection->errno . ']'
            );
        }
        $row = $result->fetch_assoc();
        if (!is_array($row)) {
            throw new QueryException('The server did not say whether it partitions tables: ' . $connection->error);
        }

        return (int) $row['plugin'] > 0 || self::isBuiltIn((string) $row['version']);
    }

    /**
     * Whether a server of this version partitions with no plugin to list.
     *
     * @throws QueryException when it is no version
     */
    public static function isBuiltIn(string $version): bool
    {
        if (preg_match('/^\d+\.\d+/', $version, $number) !== 1) {
            throw new QueryException('The database server\'s version could not be read: ' . $version);
        }

        return stripos($version, 'mariadb') === false && version_compare($number[0], '8.0', '>=');
    }

    /**
     * What partitions each table of a new install, in the order the installer
     * runs them: table => its ALTER TABLE. Each copies the table's rows.
     *
     * @param int $start Where the weekly partitions begin, unix seconds; rows from before are in the first
     * @return array<string, string>
     */
    public static function statements(int $start): array
    {
        $statements = [];
        foreach (self::getRangePartitionTables() as $ranged) {
            ['table' => $table, 'column' => $column, 'increment' => $increment] = $ranged;
            $statements[$table] = self::byRange(
                $table,
                $column,
                self::DEFAULT_PARTITION_COUNT,
                $increment,
                $column === 'click_id'
            );
        }
        foreach (self::getTimePartitionTables() as ['table' => $table, 'column' => $column]) {
            $statements[$table] = self::byTime($table, $column, $start);
        }

        return $statements;
    }

    /**
     * Get a list of tables that should be partitioned by range (ID). Those
     * partitioned by click_id hold the edge's click ids too, which start far
     * above the install's.
     *
     * @return array<array{table: string, column: string, increment: int}>
     */
    public static function getRangePartitionTables(): array
    {
        return [
            ['table' => TableRegistry::CLICKS_TRACKING, 'column' => 'click_id', 'increment' => 500000],
            ['table' => TableRegistry::TRACKING_C1, 'column' => 'c1_id', 'increment' => 500000],
            ['table' => TableRegistry::TRACKING_C2, 'column' => 'c2_id', 'increment' => 500000],
            ['table' => TableRegistry::TRACKING_C3, 'column' => 'c3_id', 'increment' => 500000],
            ['table' => TableRegistry::TRACKING_C4, 'column' => 'c4_id', 'increment' => 500000],
            ['table' => TableRegistry::CLICKS_ADVANCE, 'column' => 'click_id', 'increment' => 500000],
            ['table' => TableRegistry::CLICKS_RECORD, 'column' => 'click_id', 'increment' => 500000],
            ['table' => TableRegistry::CLICKS_SITE, 'column' => 'click_id', 'increment' => 500000],
            ['table' => TableRegistry::IPS, 'column' => 'ip_id', 'increment' => 500000],
            ['table' => TableRegistry::IPS_V6, 'column' => 'ip_id', 'increment' => 500000],
            ['table' => TableRegistry::KEYWORDS, 'column' => 'keyword_id', 'increment' => 500000],
            ['table' => TableRegistry::SITE_DOMAINS, 'column' => 'site_domain_id', 'increment' => 500000],
            ['table' => TableRegistry::SITE_URLS, 'column' => 'site_url_id', 'increment' => 500000],
            ['table' => TableRegistry::CLICKS_VARIABLE, 'column' => 'click_id', 'increment' => 500000],
            ['table' => TableRegistry::CLICKS_ROTATOR, 'column' => 'click_id', 'increment' => 500000],
        ];
    }

    /**
     * Get a list of tables that should be partitioned by time.
     *
     * @return array<array{table: string, column: string}>
     */
    public static function getTimePartitionTables(): array
    {
        return [
            ['table' => TableRegistry::CLICKS, 'column' => 'click_time'],
            ['table' => TableRegistry::DATAENGINE, 'column' => 'click_time'],
        ];
    }
}
