<?php

declare(strict_types=1);

namespace Tests\Support;

use Prosper202\Database\Connection;

/**
 * A connection whose work, run in a Fiber, stops before every statement that
 * names one of $tables and before every commit, so that a test can run two
 * pieces of work through each other statement by statement in one process.
 * Two kinds of statement in a transaction are passed over, since the other
 * work cannot tell on which side of them it ran: a plain read after the
 * first, which answers from the snapshot already taken and locks nothing, and
 * a write, which is seen at the commit. A write does lock:
 * P202_STEP_EVERY_WRITE=1 stops before each one too, for the order the locks
 * are taken in.
 *
 * A statement that would wait for the other connection's lock suspends with
 * WAITS and is sent again when its Fiber is resumed: the work goes on from
 * where it stood, as a statement that waited does. The lock error undoes the
 * statement alone, never the transaction (innodb_rollback_on_timeout is off).
 */
final class SteppedMysqli extends \mysqli
{
    public const WAITS = 'waits for a lock';

    /** The pattern of the statements it stops at. */
    private string $stops;
    private bool $mariaDb;
    private bool $everyWrite;
    private bool $inTransaction = false;
    private bool $snapshotTaken = false;

    /** @param non-empty-list<string> $tables */
    public function __construct(array $tables)
    {
        parent::__construct(
            (string) getenv('P202_TEST_DB_HOST'),
            (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: ''),
            (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
        $this->mariaDb = str_contains($this->server_info, 'MariaDB');
        $this->everyWrite = getenv('P202_STEP_EVERY_WRITE') === '1';
        $this->stops = '/\b(?:' . implode('|', $tables) . ')\b/';
        foreach (["sql_mode = 'STRICT_TRANS_TABLES'", 'innodb_lock_wait_timeout = 1'] as $setting) {
            if (parent::query('SET SESSION ' . $setting) !== true) {
                throw new \RuntimeException('SET SESSION ' . $setting . ': ' . $this->error);
            }
        }
    }

    public function prepare(string $query): \mysqli_stmt|false
    {
        return new SteppedStatement($this, $this->withoutWaiting($query), $query);
    }

    public function begin_transaction(int $flags = 0, ?string $name = null): bool
    {
        [$this->inTransaction, $this->snapshotTaken] = [true, false];

        return parent::begin_transaction($flags, $name);
    }

    public function commit(int $flags = 0, ?string $name = null): bool
    {
        self::stop('COMMIT');
        $this->inTransaction = false;

        return parent::commit($flags, $name);
    }

    public function rollback(int $flags = 0, ?string $name = null): bool
    {
        $this->inTransaction = false;

        return parent::rollback($flags, $name);
    }

    /** Suspends the Fiber this runs in, if the statement is one it stops at. */
    public function before(string $sql): void
    {
        $plain = Connection::isPlainRead($sql);
        $write = preg_match('/\A\s*(?:SELECT|WITH)\b/i', $sql) !== 1;
        $passed = $this->inTransaction && ($plain && $this->snapshotTaken || $write && !$this->everyWrite);
        if (!$passed && preg_match($this->stops, $sql) === 1) {
            self::stop($sql);
        }
        $this->snapshotTaken = $this->snapshotTaken || $this->inTransaction && $plain;
    }

    public static function stop(string $at): void
    {
        if (\Fiber::getCurrent() !== null) {
            \Fiber::suspend($at);
        }
    }

    /** A locking read says at once that it would wait; only a write waits out its second. */
    private function withoutWaiting(string $sql): string
    {
        $sql = rtrim($sql);
        if (str_ends_with($sql, 'FOR UPDATE')) {
            return $sql . ' NOWAIT';
        }
        if (str_ends_with($sql, 'LOCK IN SHARE MODE')) {
            return $this->mariaDb
                ? $sql . ' NOWAIT'
                : substr($sql, 0, -strlen('LOCK IN SHARE MODE')) . 'FOR SHARE NOWAIT';
        }

        return $sql;
    }
}
