<?php

declare(strict_types=1);

namespace Prosper202\Database;

use Prosper202\Alerts\MysqlAlertStore;
use Prosper202\Database\Exceptions\QueryException;
use Prosper202\Database\Schema\PartitionStrategy;

/**
 * Keeps the partitions few, from the cron's hourly tier. A lookup by a column
 * outside the partition key probes every partition, so empty ones slow every
 * click and conversion. Three changes:
 *
 *  - on a table partitioned by id, the longest run of empty ones becomes one,
 *    wherever it is: the edge's click ids go into the last partition, with
 *    empty ones before it;
 *  - on a table by week, the empty ones over WEEKS_AHEAD ahead are folded into
 *    the last;
 *  - a table by week with under EXTEND_BELOW_WEEKS left gets more, split off
 *    its last partition while that is empty.
 *
 * Only partitions without a row are changed, on every server. REORGANIZE
 * PARTITION copies the rows it finds, and MariaDB can lose them when the copy
 * is interrupted (a KILL, a restart, a time limit) while the server's
 * innodb_alter_copy_bulk is on, as it is by default; it cannot be turned off
 * for one session. So the change runs with the table locked, after a second
 * look: a row that arrived since the first leaves the table for the next run,
 * and none can arrive before the change is done.
 *
 * A last partition that already holds rows therefore stays, and new clicks go
 * on landing in it. The server's log says so once, with the statement that
 * splits it (tellOnce()).
 *
 * Clicks wait while a table changes (0.1 s as a rule, 1 to 3 s while the
 * server is busy writing), so a run ends at the first change over
 * SLOW_SECONDS, or the first table not free within LOCK_SECONDS, and the next
 * run goes on. Each hour starts at another table, so one that is always busy
 * does not keep the rest waiting. Folding a few partitions at a time was no
 * shorter a wait, and more of them.
 */
final class PartitionMaintenance
{
    public const RUN_SECONDS = 20;
    public const EXTEND_BELOW_WEEKS = 4;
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
                $plan = $this->plan($table, $partitions, $byWeek);
                if ($plan === null) {
                    continue;
                }
                if (microtime(true) >= $deadline) {
                    $report['stopped'] = 'out of time';

                    return $report;
                }
                $started = microtime(true);
                $changed = $this->changeWhileEmpty($table, $plan['names'], $plan['weeks'], $plan['below']);
                $took = microtime(true) - $started;
                if ($changed) {
                    $before = count($partitions);
                    $report['changed'][$table] = [$before, $before - count($plan['names']) + 1 + count($plan['weeks'])];
                }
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
     * The empty partitions to make one, and the upper bounds of the weeks to
     * put before it; null when there is nothing to do.
     *
     * @param list<array{name: string, below: ?int}> $partitions in order; below is null for MAXVALUE
     * @return array{names: non-empty-list<string>, weeks: list<int>, below: ?int}|null
     *   below is the upper bound of the one they become, null for MAXVALUE
     */
    private function plan(string $table, array $partitions, bool $byWeek): ?array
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
            $end = (int) $partitions[$count - 2]['below'];
            $weeks = self::weeksToAdd($end, $this->now);
            if ($weeks !== []) {
                if ($this->holdRows($table, [$last['name']])) {
                    $this->tellOnce($table, $last['name'], $end, $weeks);

                    return null;
                }

                return ['names' => [$last['name']], 'weeks' => $weeks, 'below' => null];
            }
        }

        // The longest run of empty partitions; by week, the one that ends the table.
        $longest = ['names' => [], 'weeks' => [], 'below' => null];
        $names = [];
        $below = null;
        for ($i = $count - 1; $i >= 0; $i--) {
            $from = $i === 0 ? null : (int) $partitions[$i - 1]['below'];
            if ($byWeek && ($from === null || $from < $this->now + PartitionStrategy::WEEKS_AHEAD * self::WEEK)) {
                break;
            }
            if ($this->holdRows($table, [$partitions[$i]['name']])) {
                if ($byWeek) {
                    break;
                }
                $names = [];
                continue;
            }
            if ($names === []) {
                $below = $partitions[$i]['below'];
            }
            array_unshift($names, $partitions[$i]['name']);
            if (count($names) > count($longest['names'])) {
                $longest = ['names' => $names, 'weeks' => [], 'below' => $below];
            }
        }

        return count($longest['names']) < 2 ? null : $longest;
    }

    /**
     * Change $names, unless one of them holds a row once nothing else can
     * write to the table.
     *
     * @param non-empty-list<string> $names
     * @param list<int> $weeks
     * @return bool whether the table was changed
     */
    private function changeWhileEmpty(string $table, array $names, array $weeks, ?int $below): bool
    {
        return $this->conn->withTableLocked($table, function () use ($table, $names, $weeks, $below): bool {
            if ($this->holdRows($table, $names)) {
                return false;
            }
            $this->change(self::reorganize($table, $names, $weeks, $below));

            return true;
        });
    }

    /**
     * Tell the owner what to do about a last partition that holds rows: once
     * for each last week the table ran out at, not once an hour. Splitting it
     * copies those rows, which only the owner can choose a safe moment for.
     *
     * @param non-empty-list<int> $weeks
     */
    private function tellOnce(string $table, string $last, int $end, array $weeks): void
    {
        // Due again only when the last one was $now seconds ago: never.
        $turn = 'partitions_' . $table . '_' . $end;
        if ((new MysqlAlertStore($this->conn))->claimTurn(0, $turn, $this->now, $this->now) !== 0) {
            return;
        }
        error_log('Prosper202: ' . $table . ' needs more weekly partitions, but its last one, ' . $last . ', already'
            . ' holds clicks, so the cron job leaves the table as it is. No click is lost and nothing stops working:'
            . ' new clicks are recorded in that partition and reported as before, and it keeps growing. To give the'
            . ' table weeks again: (1) back it up; (2) on MariaDB, run SET GLOBAL innodb_alter_copy_bulk = OFF if the'
            . ' server has that setting, and set it back ON afterwards: while it is on, a split that is interrupted can'
            . ' lose clicks; (3) at a quiet time run this and let it finish, clicks wait until it has: '
            . self::reorganize($table, [$last], $weeks, null) . '; The cron job adds the later weeks itself.'
            . ' This is logged once.');
    }

    /**
     * A matching column alone also finds operator-defined tiers, months or days.
     * By id, folding leaves some of the installer's bounds, each under its own
     * name. By week, the oldest weeks may have been dropped. The installer's
     * remaining pN boundaries still count up without gaps, followed by the
     * cron's wYYYYMMDD boundaries, sometimes after a long gap. MAXVALUE keeps
     * its name.
     *
     * @param non-empty-list<array{name: string, below: ?int}> $partitions
     */
    private static function installedRanges(array $partitions, bool $byWeek): bool
    {
        $last = array_pop($partitions);
        if (!$byWeek) {
            $bounds = array_column($partitions, 'below', 'name');

            return in_array($last['name'], ['p101', 'emax'], true)
                && array_intersect_assoc(PartitionStrategy::formerIdRanges(), $bounds) === $bounds;
        }
        if (count($partitions) < 2) {
            return false;
        }
        $previous = null;
        $nextWeek = null;
        $fromCron = false;
        foreach ($partitions as ['name' => $name, 'below' => $below]) {
            if ($below === null) {
                return false;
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
     * @param non-empty-list<string> $names the partitions replaced, in order; the one they become has the last's name
     * @param list<int> $weeks the upper bounds added before it
     * @param ?int $below its own, null for MAXVALUE
     */
    private static function reorganize(string $table, array $names, array $weeks, ?int $below): string
    {
        $into = array_map(
            static fn (int $week): string => 'PARTITION ' . self::name('w' . gmdate('Ymd', $week))
                . ' VALUES LESS THAN (' . $week . ')',
            $weeks
        );
        $into[] = 'PARTITION ' . self::name($names[count($names) - 1]) . ' VALUES LESS THAN '
            . ($below === null ? 'MAXVALUE' : '(' . $below . ')');

        return 'ALTER TABLE ' . self::name($table) . ' REORGANIZE PARTITION '
            . implode(', ', array_map(self::name(...), $names)) . ' INTO (' . implode(', ', $into) . ')';
    }

    private static function name(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }

    /** @param non-empty-list<string> $partitions */
    private function holdRows(string $table, array $partitions): bool
    {
        return $this->one('SELECT 1 AS found FROM ' . self::name($table) . ' PARTITION ('
            . implode(', ', array_map(self::name(...), $partitions)) . ') LIMIT 1') !== null;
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
        // How a table is partitioned is compared here: MySQL 8 refuses to compare PARTITION_METHOD with a
        // string on a server set to utf8_unicode_ci (errno 1267).
        $rows = $this->conn->fetchAll($this->conn->prepareWrite(
            'SELECT TABLE_NAME AS tbl, PARTITION_NAME AS name, PARTITION_DESCRIPTION AS below,'
            . ' PARTITION_METHOD AS method, PARTITION_EXPRESSION AS cut_by'
            . ' FROM INFORMATION_SCHEMA.PARTITIONS WHERE TABLE_SCHEMA = DATABASE()'
            . " AND TABLE_NAME IN ('" . implode("', '", array_keys($columns)) . "')"
            . ' AND PARTITION_NAME IS NOT NULL AND SUBPARTITION_NAME IS NULL'
            . ' ORDER BY TABLE_NAME, PARTITION_ORDINAL_POSITION'
        ));
        $tables = [];
        foreach ($rows as $row) {
            $table = (string) $row['tbl'];
            $cutBy = str_replace('`', '', (string) $row['cut_by']);
            if ($row['method'] === 'RANGE' && $cutBy === ($columns[$table]['column'] ?? null)) {
                $tables[$table][(string) $row['name']] = (string) $row['below'];
            }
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
