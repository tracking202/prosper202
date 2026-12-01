<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * A real connection whose actor (RollupSchedules) stops before each
 * statement it sends, so the explorer decides which connection goes next.
 * A lock another connection holds is answered at once (MariaDB takes a lock
 * wait of 0; the statement is rolled back, the transaction kept): the actor
 * then waits, and sends the statement again once the other has let its
 * locks go.
 *
 * Under REPEATABLE READ every plain read of a transaction after its first
 * reads the first one's snapshot and takes no lock, so another connection's
 * commit before it or after it is the same to it. With $snapshotReadsStop
 * false such a read is not a stop: the schedules that differ only there are
 * one schedule. A statement matching $commutes is not one either. Every
 * other statement is.
 */
final class RollupScheduledMysqli extends \mysqli
{
    private bool $inTransaction = false;
    private bool $snapshot = false;
    public bool $snapshotReadsStop = true;
    /**
     * Statements that are not stops: each touches only tables no other actor
     * reads or writes and asks for no lock another actor holds, so it
     * commutes with every statement of theirs. The test names them and why.
     */
    public ?string $commutes = null;

    public static function open(): self
    {
        $db = new self(
            (string) getenv('P202_TEST_DB_HOST'),
            (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: ''),
            (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
        if (!str_contains($db->server_info, 'MariaDB')) {
            throw new \RuntimeException('RollupSchedules needs a lock wait of 0, which only MariaDB takes');
        }
        $db->raw('SET SESSION innodb_lock_wait_timeout = 0');

        return $db;
    }

    /** A statement of the test's own: never a stop. */
    public function raw(string $query): \mysqli_result|bool
    {
        return parent::query($query);
    }

    /**
     * @template T
     * @param callable(): T $send
     * @param callable(): int $errno
     * @return T
     */
    public function sending(string $statement, callable $send, callable $errno): mixed
    {
        $plain = preg_match('/^\s*SELECT\b/i', $statement) === 1
            && preg_match('/\b(FOR\s+UPDATE|LOCK\s+IN\s+SHARE\s+MODE)\b/i', $statement) !== 1;
        $commutes = $this->commutes !== null && preg_match($this->commutes, $statement) === 1;
        if (!$commutes && ($this->snapshotReadsStop || !($plain && $this->inTransaction && $this->snapshot))) {
            RollupSchedules::step($statement);
        }
        if ($plain && $this->inTransaction) {
            $this->snapshot = true;
        }
        while (true) {
            try {
                $answer = $send();
                if ($answer !== false || $errno() !== 1205 || !RollupSchedules::waited($statement)) {
                    if (!$this->inTransaction) {
                        RollupSchedules::released();
                    }

                    return $answer;
                }
            } catch (\mysqli_sql_exception $e) {
                if ($e->getCode() !== 1205 || !RollupSchedules::waited($statement)) {
                    throw $e;
                }
            }
        }
    }

    public function prepare(string $query): \mysqli_stmt|false
    {
        return new RollupScheduledStatement($this, $query);
    }

    public function query(string $query, int $result_mode = MYSQLI_STORE_RESULT): \mysqli_result|bool
    {
        return $this->sending($query, fn (): \mysqli_result|bool => parent::query($query, $result_mode), fn (): int => $this->errno);
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- mysqli's name
    public function begin_transaction(int $flags = 0, ?string $name = null): bool
    {
        $begun = parent::begin_transaction($flags, $name);
        $this->inTransaction = true;
        $this->snapshot = false;

        return $begun;
    }

    public function commit(int $flags = 0, ?string $name = null): bool
    {
        $this->inTransaction = false;
        $this->snapshot = false;

        return $this->sending('COMMIT', fn (): bool => parent::commit($flags, $name), fn (): int => $this->errno);
    }

    public function rollback(int $flags = 0, ?string $name = null): bool
    {
        $this->inTransaction = false;
        $this->snapshot = false;
        RollupSchedules::released();

        return parent::rollback($flags, $name);
    }
}
