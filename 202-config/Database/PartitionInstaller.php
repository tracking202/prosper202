<?php
declare(strict_types=1);

namespace Prosper202\Database;

use mysqli;
use Prosper202\Database\Schema\PartitionStrategy;
use Prosper202\Database\Exceptions\PartitionException;
use Prosper202\Database\Exceptions\QueryException;

/**
 * Handles creation of database partitions for high-volume tables.
 */
final readonly class PartitionInstaller
{
    private bool $partitioningSupported;

    public function __construct(private mysqli $connection)
    {
        $this->partitioningSupported = PartitionStrategy::isSupported($this->connection);
    }

    /**
     * Install all partitions.
     *
     * @throws PartitionException If partitioning is not supported
     */
    public function install(): void
    {
        if (!$this->partitioningSupported) {
            // Silently skip if partitioning is not supported (matches original behavior)
            return;
        }

        $this->disableStrictMode();

        $partitionStart = time();
        // An install run again would rebuild every one of them.
        $already = $this->partitionedTables();

        // Create range partitions
        foreach (PartitionStrategy::getRangePartitionTables() as $config) {
            if (isset($already[strtolower($config['table'])])) {
                continue;
            }
            $this->createRangePartitions(
                $config['table'],
                $config['column'],
                $config['increment']
            );
        }

        // Create time-based partitions
        foreach (PartitionStrategy::getTimePartitionTables() as $config) {
            if (isset($already[strtolower($config['table'])])) {
                continue;
            }
            $this->createTimePartitions(
                $config['table'],
                $config['column'],
                $partitionStart
            );
        }
    }

    /**
     * Check if partitioning is supported on this MySQL server.
     */
    public function isPartitioningSupported(): bool
    {
        return $this->partitioningSupported;
    }

    /** @return array<string, true> by table name, in lower case */
    private function partitionedTables(): array
    {
        $result = $this->connection->query(
            'SELECT DISTINCT LOWER(TABLE_NAME) AS name FROM INFORMATION_SCHEMA.PARTITIONS'
            . ' WHERE TABLE_SCHEMA = DATABASE() AND PARTITION_NAME IS NOT NULL'
        );
        if (!$result instanceof \mysqli_result) {
            throw new QueryException('Reading which tables are partitioned failed: ' . $this->connection->error);
        }

        return array_fill_keys(array_column($result->fetch_all(MYSQLI_ASSOC), 'name'), true);
    }

    /**
     * Create range partitions for a table.
     */
    private function createRangePartitions(string $tableName, string $column, int $increment): void
    {
        $sql = PartitionStrategy::byRange($tableName, $column, 100, $increment);
        $this->executePartitionSql($tableName, $sql);
    }

    /**
     * Create time-based partitions for a table.
     */
    private function createTimePartitions(string $tableName, string $column, int $startTime): void
    {
        $sql = PartitionStrategy::byTime($tableName, $column, $startTime, 156); // 3 years
        $this->executePartitionSql($tableName, $sql);
    }

    /**
     * Execute partition SQL statement.
     */
    private function executePartitionSql(string $tableName, string $sql): void
    {
        $result = $this->connection->query($sql);

        // Partition operations may fail silently if table already partitioned
        // This matches the original behavior where errors were ignored
        if ($result === false) {
            $error = $this->connection->error;
            // Log the error but don't throw - matches original behavior
            error_log("PartitionInstaller: Failed to partition {$tableName}: {$error}");
        }
    }

    /**
     * Disable MySQL strict mode for compatibility.
     */
    private function disableStrictMode(): void
    {
        // sql_mode is a SESSION variable, so it must be set on THIS connection —
        // the one-arg form resolves `global $db` and silently configured a
        // different session (and fatals from CLI/test contexts with no global
        // $db). Matches SchemaInstaller::disableStrictMode().
        $sql = "SET session sql_mode= ''";
        if ($this->connection->query($sql) === false) {
            // Logged and carried on, as a partition statement's failure is.
            error_log('PartitionInstaller: Failed to clear sql_mode: ' . $this->connection->error);
        }
    }
}
