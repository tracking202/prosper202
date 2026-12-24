<?php
declare(strict_types=1);

namespace Prosper202\Database;

use mysqli;
use Prosper202\Database\Schema\PartitionStrategy;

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
     * Partition the tables, on a server that can; on one that cannot they
     * stay whole.
     */
    public function install(): void
    {
        if (!$this->partitioningSupported) {
            return;
        }

        $this->disableStrictMode();

        foreach (PartitionStrategy::statements(time()) as $table => $sql) {
            $this->executePartitionSql($table, $sql);
        }
    }

    /**
     * Check if partitioning is supported on this MySQL server.
     */
    public function isPartitioningSupported(): bool
    {
        return $this->partitioningSupported;
    }

    /**
     * Execute partition SQL statement.
     */
    private function executePartitionSql(string $tableName, string $sql): void
    {
        $result = $this->connection->query($sql);

        // A table left in one piece works, and TablePartitions says so in Settings.
        if ($result === false) {
            $error = $this->connection->error;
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
