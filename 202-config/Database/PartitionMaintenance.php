<?php

declare(strict_types=1);

namespace Prosper202\Database;

use Prosper202\Database\Exceptions\QueryException;
use Prosper202\Database\Schema\PartitionStrategy;

/**
 * Keeps the partitions few, from the cron's hourly tier. A lookup by a column
 * outside the partition key probes every partition, so empty ones slow every
 * click and conversion. Two changes, each to partitions at the end of a table:
 *
 *  - the empty ones are folded into the last: all of them on a table
 *    partitioned by id, those over WEEKS_AHEAD ahead on one by week;
 *  - a table by week with under EXTEND_BELOW_WEEKS left gets more, split off
 *    its last partition while that holds at most SPLIT_ROWS rows.
 *
 * A row that arrives between the look and the change is moved with its
 * partition, never lost: REORGANIZE PARTITION copies what it finds. Clicks
 * wait while a table changes (0.1 s as a rule, 1 to 3 s while the server is
 * busy writing), so a run ends at the first change over SLOW_SECONDS, or the
 * first table not free within LOCK_SECONDS, and the next run goes on. Each
 * hour starts at another table, so one that is always busy does not keep the
 * rest waiting. Folding a few partitions at a time was no shorter a wait, and
 * more of them.
 */
final class PartitionMaintenance
{
    public const RUN_SECONDS = 20;
    public const EXTEND_BELOW_WEEKS = 4;
    public const SPLIT_ROWS = 20000;
    private const LOCK_SECONDS = 1;
    private const SLOW_SECONDS = 1.0;
    private const PAUSE_MICROSECONDS = 200000;
    private const WEEK = 604800;
    // The original installer included the first boundary beyond three years.
    private const LAST_INSTALLER_WEEK = 157;
    private const LOCK_PREFIX = 'p202_partitions_';

    /** @param int $now unix seconds the weeks are counted from */
    public function __construct(
        private readonly Connection $conn,
        private readonly int $now,
        private readonly float $slowSeconds = self::SLOW_SECONDS
    ) {
    }

    /**
     * One run under the maintenance's lock, or null when another holds it.
     *
     * @return array{changed: array<string, array{int, int}>, stopped: ?string, failed: array<string, string>}
     *   the partitions of each changed table before and after; why the run
     *   ended early; each table that failed, with the error
     */
    public function runExclusive(float $deadline): ?array
    {
        $db = $this->one('SELECT DATABASE() AS db')['db'] ?? null;
        if (!is_string($db) || $db === '') {
            throw new \RuntimeException('The partition maintenance needs a selected database to name its lock.');
        }
        $lock = self::LOCK_PREFIX . sha1($db);
        $got = $this->one('SELECT GET_LOCK(?, 0) AS got', $lock)['got'] ?? null;
        if ($got === null) {
            throw new \RuntimeException('GET_LOCK failed for ' . $lock);
        }
        if ((int) $got !== 1) {
            return null;
        }
        try {
            $waits = (int) ($this->one('SELECT @@SESSION.lock_wait_timeout AS waits')['waits'] ?? 0);
            if ($waits < 1) {
                throw new \RuntimeException('The server did not say how long this session waits for a table.');
            }
            $this->change('SET SESSION lock_wait_timeout = ' . self::LOCK_SECONDS);
            try {
                return $this->run($deadline);
            } finally {
                $this->afterwards('SET SESSION lock_wait_timeout = ' . $waits);
            }
        } finally {
            $this->afterwards('DO RELEASE_LOCK(\'' . $lock . '\')');
        }
    }

    /** @return array{changed: array<string, array{int, int}>, stopped: ?string, failed: array<string, string>} */
    private function run(float $deadline): array
    {
        $report = ['changed' => [], 'stopped' => null, 'failed' => []];
        $tables = $this->tables();
        $first = $tables === [] ? 0 : intdiv($this->now, 3600) % count($tables);
        foreach (array_slice($tables, $first) + $tables as $table => $below) {
            $byWeek = self::columns()[$table]['week'];
            try {
                $partitions = self::partitions($below);
                $change = $this->statement($table, $partitions, $byWeek);
                if ($change === null) {
                    continue;
                }
                if (microtime(true) >= $deadline) {
                    $report['stopped'] = 'out of time';

                    return $report;
                }
                $started = microtime(true);
                $this->change($change[0]);
                $took = microtime(true) - $started;
                $report['changed'][$table] = [count($partitions), $change[1]];
                if ($took > $this->slowSeconds) {
                    $report['stopped'] = sprintf('%s took %.1f s', $table, $took);

                    return $report;
                }
                usleep(self::PAUSE_MICROSECONDS);
            } catch (\Throwable $e) {
                if (Connection::isMysqlError($e, 1205, 'Lock wait timeout')) {
                    $report['stopped'] = $table . ' was busy';

                    return $report;
                }
                $report['failed'][$table] = $e->getMessage();
            }
        }

        return $report;
    }

    /**
     * What a table needs now and the partitions that leaves, or null.
     *
     * @param list<array{name: string, below: ?int}> $partitions in order; below is null for MAXVALUE
     * @return array{string, int}|null
     */
    private function statement(string $table, array $partitions, bool $byWeek): ?array
    {
        $count = count($partitions);
        $last = $partitions[$count - 1];
        if ($count < 2 || $last['below'] !== null) {
            return null;
        }
        if (!self::installedRanges($partitions, $byWeek)) {
            return null;
        }

        if ($byWeek) {
            $weeks = self::weeksToAdd((int) $partitions[$count - 2]['below'], $this->now);
            if ($weeks !== []) {
                return $this->holdsMoreThan($table, $last['name'], self::SPLIT_ROWS)
                    ? null
                    : [self::reorganize($table, [$last['name']], $weeks), $count + count($weeks)];
            }
        }

        // The run of empty partitions at the end, the last one included.
        $empty = [];
        for ($i = $count - 1; $i >= 0; $i--) {
            $from = $i === 0 ? null : (int) $partitions[$i - 1]['below'];
            if ($byWeek && ($from === null || $from < $this->now + PartitionStrategy::WEEKS_AHEAD * self::WEEK)) {
                break;
            }
            if ($this->holdsMoreThan($table, $partitions[$i]['name'], 0)) {
                break;
            }
            array_unshift($empty, $partitions[$i]['name']);
        }

        return count($empty) < 2 ? null : [self::reorganize($table, $empty, []), $count - count($empty) + 1];
    }

    /**
     * A matching column alone also finds operator-defined tiers, months or days.
     * The oldest weeks may have been dropped. The installer's remaining pN
     * boundaries still count up without gaps, followed by the cron's wYYYYMMDD
     * boundaries, sometimes after a long gap. MAXVALUE keeps its name.
     *
     * @param non-empty-list<array{name: string, below: ?int}> $partitions
     */
    private static function installedRanges(array $partitions, bool $byWeek): bool
    {
        $last = array_pop($partitions);
        if (!$byWeek && $last['name'] !== 'p101') {
            return false;
        }
        if ($byWeek && count($partitions) < 2) {
            return false;
        }
        $previous = null;
        $nextWeek = null;
        $fromCron = false;
        foreach ($partitions as $i => ['name' => $name, 'below' => $below]) {
            if ($below === null) {
                return false;
            }
            if (!$byWeek) {
                if ($name !== 'p' . ($i + 1) || $below !== ($i + 1) * 500000) {
                    return false;
                }
                continue;
            }
            if ($name === 'w' . gmdate('Ymd', $below)) {
                $fromCron = true;
            } else {
                $nextWeek ??= (int) substr($name, 1);
                if (
                    $fromCron || $nextWeek < 0 || $nextWeek > self::LAST_INSTALLER_WEEK
                    || $name !== 'p' . $nextWeek
                ) {
                    return false;
                }
                $nextWeek++;
            }
            if ($previous !== null) {
                $span = $below - $previous;
                // The installer counts calendar weeks in local time, including
                // daylight saving changes. A cron extension counts whole weeks.
                if ($fromCron ? $span % self::WEEK !== 0 : abs($span - self::WEEK) > 2 * 3600) {
                    return false;
                }
            }
            $previous = $below;
        }
        return true;
    }

    /**
     * The upper bounds to add after $end, none while EXTEND_BELOW_WEEKS are
     * left. The first is past $now, so weeks nothing was made for become one
     * partition, not one each.
     *
     * @return list<int>
     */
    public static function weeksToAdd(int $end, int $now): array
    {
        if ($end >= $now + self::EXTEND_BELOW_WEEKS * self::WEEK) {
            return [];
        }
        $below = $end + self::WEEK * max(1, intdiv($now - $end, self::WEEK) + 1);
        $weeks = [$below];
        while ($below < $now + PartitionStrategy::WEEKS_AHEAD * self::WEEK) {
            $below += self::WEEK;
            $weeks[] = $below;
        }

        return $weeks;
    }

    /**
     * @param non-empty-list<string> $names the partitions replaced, in order, the table's last one included
     * @param list<int> $weeks the upper bounds added before it
     */
    private static function reorganize(string $table, array $names, array $weeks): string
    {
        $into = array_map(
            static fn (int $below): string => 'PARTITION ' . self::name('w' . gmdate('Ymd', $below))
                . ' VALUES LESS THAN (' . $below . ')',
            $weeks
        );
        $into[] = 'PARTITION ' . self::name($names[count($names) - 1]) . ' VALUES LESS THAN MAXVALUE';

        return 'ALTER TABLE ' . self::name($table) . ' REORGANIZE PARTITION '
            . implode(', ', array_map(self::name(...), $names)) . ' INTO (' . implode(', ', $into) . ')';
    }

    private static function name(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }

    private function holdsMoreThan(string $table, string $partition, int $rows): bool
    {
        return $this->one('SELECT 1 AS found FROM ' . self::name($table) . ' PARTITION (' . self::name($partition)
            . ') LIMIT 1 OFFSET ' . $rows) !== null;
    }

    /**
     * The tables still partitioned as the installer did it. One an operator
     * partitioned another way is left alone.
     *
     * @return array<string, non-empty-array<string, string>> table => partition => its upper bound, in order
     */
    private function tables(): array
    {
        $columns = self::columns();
        $rows = $this->conn->fetchAll($this->conn->prepareWrite(
            'SELECT TABLE_NAME AS tbl, PARTITION_NAME AS name, PARTITION_DESCRIPTION AS below'
            . ' FROM INFORMATION_SCHEMA.PARTITIONS WHERE TABLE_SCHEMA = DATABASE()'
            . " AND PARTITION_METHOD = 'RANGE' AND SUBPARTITION_NAME IS NULL"
            . " AND CONCAT(TABLE_NAME, '.', REPLACE(PARTITION_EXPRESSION, '`', '')) IN ('"
            . implode("', '", array_map(
                static fn (string $table, array $by): string => $table . '.' . $by['column'],
                array_keys($columns),
                $columns
            )) . "') ORDER BY TABLE_NAME, PARTITION_ORDINAL_POSITION"
        ));
        $tables = [];
        foreach ($rows as $row) {
            $tables[(string) $row['tbl']][(string) $row['name']] = (string) $row['below'];
        }

        return $tables;
    }

    /**
     * @param non-empty-array<int|string, string> $below
     * @return non-empty-list<array{name: string, below: ?int}>
     */
    private static function partitions(array $below): array
    {
        $partitions = [];
        foreach ($below as $name => $bound) {
            if ($bound !== 'MAXVALUE' && preg_match('/^-?\d+$/D', $bound) !== 1) {
                throw new QueryException('partition ' . $name . ' ends at ' . $bound);
            }
            $partitions[] = ['name' => (string) $name, 'below' => $bound === 'MAXVALUE' ? null : (int) $bound];
        }

        return $partitions;
    }

    /** @return array<string, array{column: string, week: bool}> */
    private static function columns(): array
    {
        $columns = [];
        foreach (PartitionStrategy::getTimePartitionTables() as ['table' => $table, 'column' => $column]) {
            $columns[$table] = ['column' => $column, 'week' => true];
        }
        foreach (PartitionStrategy::formerIdPartitionTables() as ['table' => $table, 'column' => $column]) {
            $columns[$table] = ['column' => $column, 'week' => false];
        }

        return $columns;
    }

    /** @return array<string, mixed>|null */
    private function one(string $sql, ?string $value = null): ?array
    {
        $stmt = $this->conn->prepareWrite($sql);
        if ($value !== null) {
            $this->conn->bind($stmt, 's', [$value]);
        }

        return $this->conn->fetchOne($stmt);
    }

    private function change(string $sql): void
    {
        $this->conn->executeUpdate($this->conn->prepareWrite($sql));
    }

    /** Putting the session back: a failure is logged and does not hide what the run did. */
    private function afterwards(string $sql): void
    {
        try {
            $this->change($sql);
        } catch (\Throwable $e) {
            error_log('Partition maintenance: ' . $sql . ' failed: ' . $e->getMessage());
        }
    }
}
