<?php

declare(strict_types=1);

namespace Prosper202\Database;

use Prosper202\Database\Exceptions\QueryException;
use Prosper202\Database\Schema\PartitionStrategy;

/**
 * Which of the tables a new install partitions are in one piece here, for
 * Settings, GET /system/info and GET /system/partitions. Before 1.9.82 every
 * install on MySQL 8 was left so (PartitionStrategy::isSupported()).
 *
 * Nothing here changes a table: partitioning one copies it while clicks
 * wait, so the operator gets the statements and picks the moment.
 */
final class TablePartitions
{
    /** Every table is partitioned; some are not; or the server cannot, and nothing is missing. */
    public const PARTITIONED = 'partitioned';
    public const UNPARTITIONED = 'unpartitioned';
    public const UNSUPPORTED = 'unsupported';

    private function __construct()
    {
    }

    /**
     * The state, and the tables in one piece, smallest first. The sizes are
     * the server's estimates. A table that does not exist is not listed.
     *
     * @return array{state: string, unpartitioned: list<array{table: string, rows_estimate: int, size_bytes: int}>}
     * @throws QueryException when the server does not say
     */
    public static function read(\mysqli $db): array
    {
        $wanted = PartitionStrategy::statements(0);
        $result = $db->query(
            "SELECT TABLE_NAME AS name, CREATE_OPTIONS AS options, COALESCE(TABLE_ROWS, 0) AS held,"
            . " COALESCE(DATA_LENGTH, 0) + COALESCE(INDEX_LENGTH, 0) AS size"
            . " FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('"
            . implode("', '", array_keys($wanted)) . "')"
        );
        if (!$result instanceof \mysqli_result) {
            throw new QueryException('MySQL query failed: ' . $db->error . ' [errno ' . $db->errno . ']');
        }
        $whole = [];
        foreach ($result->fetch_all(MYSQLI_ASSOC) as $row) {
            if (!str_contains(strtolower((string) $row['options']), 'partitioned')) {
                $whole[] = [
                    'table' => (string) $row['name'],
                    'rows_estimate' => (int) $row['held'],
                    'size_bytes' => (int) $row['size'],
                ];
            }
        }
        usort($whole, static fn (array $a, array $b): int
            => [$a['size_bytes'], $a['table']] <=> [$b['size_bytes'], $b['table']]);
        if ($whole === []) {
            return ['state' => self::PARTITIONED, 'unpartitioned' => []];
        }

        return [
            'state' => PartitionStrategy::isSupported($db) ? self::UNPARTITIONED : self::UNSUPPORTED,
            'unpartitioned' => $whole,
        ];
    }

    /**
     * The sentence Settings and the API say, or null when there is nothing to do.
     *
     * @param array{state: string, unpartitioned: list<array{table: string, rows_estimate: int, size_bytes: int}>} $read
     */
    public static function notice(array $read): ?string
    {
        if ($read['state'] !== self::UNPARTITIONED) {
            return null;
        }
        $n = count($read['unpartitioned']);

        return $n . ' of the ' . count(PartitionStrategy::statements(0)) . ' tables a new install partitions '
            . ($n === 1 ? 'is' : 'are')
            . ' in one piece here, as every install made on MySQL 8 before 1.9.82 left them.'
            . ' Tracking and reports work the same, and nothing was changed: partitioning copies a'
            . ' table, and clicks wait while it does, so when to do it is up to you.';
    }

    /**
     * The SQL that partitions them as the installer does, for the mysql
     * client, or null when there is nothing to do.
     *
     * The costs are measured on MySQL 8.0.46 with 3 million rows in each of
     * 202_clicks, _advance, _record and _site: 28 to 174 s, and an INSERT
     * begun during the copy waited for the rest of it.
     *
     * @param array{state: string, unpartitioned: list<array{table: string, rows_estimate: int, size_bytes: int}>} $read
     * @param int $now Where the weekly partitions begin, unix seconds
     */
    public static function sql(array $read, int $now): ?string
    {
        if ($read['state'] !== self::UNPARTITIONED) {
            return null;
        }
        $statements = PartitionStrategy::statements($now);
        $bytes = 0;
        $each = '';
        foreach ($read['unpartitioned'] as ['table' => $table, 'rows_estimate' => $rows, 'size_bytes' => $size]) {
            $bytes = max($bytes, $size);
            $each .= "\n-- $table: about " . number_format($rows) . ' rows, ' . self::megabytes($size) . "\n"
                . $statements[$table] . ";\n";
        }

        $largest = self::megabytes($bytes);

        return <<<SQL
            -- Prosper202: partitions for the tables that are in one piece, as a new install has them.
            --
            -- Run it when traffic is low or paused, after a backup:
            --     mysql -h HOST -u USER -p DATABASE < THIS_FILE
            --
            -- Each statement copies one table.
            --   Clicks:  while a table is copied, reads of it go on and writes to it wait. Clicks and conversions
            --            wait too, and a visitor whose redirect waits past your server's time limit gets an error.
            --   Time:    allow 10 to 60 seconds for each million rows of each table, and a minute or two in all for
            --            making the empty partitions. The slowest is 202_clicks.
            --   Disk:    keep free space for a second copy of the largest table and a fifth more; the largest here
            --            is {$largest}. The copy replaces the table when it is done. Afterwards the empty
            --            partitions take about 300 MB in all, in about 2,000 files.
            --   Replica: it runs the same statements, and falls behind while it does.
            --
            -- A statement that fails or is stopped leaves its table as it was, and the file stops there. Then get
            -- this file again: it lists only the tables still in one piece.

            SET SESSION sql_mode = '';
            -- Give up after 30 seconds when a long read holds a table, instead of holding every click behind it.
            SET SESSION lock_wait_timeout = 30;
            {$each}
            SQL;
    }

    private static function megabytes(int $bytes): string
    {
        return $bytes < 1048576 ? 'under 1 MB' : number_format($bytes / 1048576) . ' MB';
    }
}
