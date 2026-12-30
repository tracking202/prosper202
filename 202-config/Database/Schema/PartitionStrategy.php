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
        foreach (self::getTimePartitionTables() as ['table' => $table, 'column' => $column]) {
            $statements[$table] = self::byTime($table, $column, $start);
        }

        return $statements;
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
     * How those tables were cut: partition => its upper bound, in order. The
     * last partition, without a bound, is p101; or emax, where an unreleased
     * build of 1.9.82 cut p101 again at the edge's click ids.
     *
     * @return array<string, int>
     */
    public static function formerIdRanges(): array
    {
        $ranges = [];
        for ($i = 1; $i <= 100; $i++) {
            $ranges['p' . $i] = $i * 500000;
        }
        $ranges['p101'] = ClickId::EDGE_FIRST;
        for ($i = 1; $i <= 20; $i++) {
            $ranges['e' . $i] = ClickId::EDGE_FIRST + $i * 2500000;
        }
        $ranges['e21'] = ClickId::EDGE_FALLBACK_FIRST;

        return $ranges;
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
