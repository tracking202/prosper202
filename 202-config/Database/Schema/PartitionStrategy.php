<?php
declare(strict_types=1);

namespace Prosper202\Database\Schema;

use mysqli;
use Prosper202\Database\Exceptions\QueryException;

/**
 * Strategies for creating MySQL table partitions.
 */
final class PartitionStrategy
{
    /**
     * Weeks of partitions made ahead of now, by the installer and then by
     * PartitionMaintenance: every lookup by a column outside the partition
     * key probes each one, the empty ones too.
     */
    public const int WEEKS_AHEAD = 8;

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
        int $weeksAhead = self::WEEKS_AHEAD
    ): string {
        $sql = "/*!50100 ALTER TABLE `{$tableName}` PARTITION BY RANGE ({$column}) (";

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
        $sql .= ") */";

        return $sql;
    }

    /**
     * Check if MySQL partitioning is supported and enabled.
     *
     * @param mysqli $connection The database connection
     * @return bool True if partitioning is supported
     * @throws QueryException when the server's plugins cannot be read: that
     *   is not "unsupported", which the installer skips without a word
     */
    public static function isSupported(mysqli $connection): bool
    {
        $sql = "SELECT PLUGIN_NAME as Name, PLUGIN_STATUS as Status
                FROM INFORMATION_SCHEMA.PLUGINS
                WHERE PLUGIN_TYPE='STORAGE ENGINE'
                AND PLUGIN_NAME='partition'
                AND PLUGIN_STATUS='ACTIVE'";

        $result = $connection->query($sql);

        if ($result === false) {
            throw new QueryException(
                'MySQL query failed: ' . $connection->error . ' [errno ' . $connection->errno . ']'
            );
        }

        $supported = $result->num_rows === 1;
        $result->free();

        return $supported;
    }

    /**
     * The tables installs made before 1.9.80 partitioned by id, 100
     * partitions of 500,000, and the column. New installs keep them whole:
     * they are read by value or by one id, which 101 partitions only slow.
     *
     * @return list<array{table: string, column: string}>
     */
    public static function formerIdPartitionTables(): array
    {
        return [
            ['table' => TableRegistry::CLICKS_TRACKING, 'column' => 'click_id'],
            ['table' => TableRegistry::TRACKING_C1, 'column' => 'c1_id'],
            ['table' => TableRegistry::TRACKING_C2, 'column' => 'c2_id'],
            ['table' => TableRegistry::TRACKING_C3, 'column' => 'c3_id'],
            ['table' => TableRegistry::TRACKING_C4, 'column' => 'c4_id'],
            ['table' => TableRegistry::CLICKS_ADVANCE, 'column' => 'click_id'],
            ['table' => TableRegistry::CLICKS_RECORD, 'column' => 'click_id'],
            ['table' => TableRegistry::CLICKS_SITE, 'column' => 'click_id'],
            ['table' => TableRegistry::IPS, 'column' => 'ip_id'],
            ['table' => TableRegistry::IPS_V6, 'column' => 'ip_id'],
            ['table' => TableRegistry::KEYWORDS, 'column' => 'keyword_id'],
            ['table' => TableRegistry::SITE_DOMAINS, 'column' => 'site_domain_id'],
            ['table' => TableRegistry::SITE_URLS, 'column' => 'site_url_id'],
            ['table' => TableRegistry::CLICKS_VARIABLE, 'column' => 'click_id'],
            ['table' => TableRegistry::CLICKS_ROTATOR, 'column' => 'click_id'],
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
