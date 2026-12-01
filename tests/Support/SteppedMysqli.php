<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * A real connection that tells StatementSchedules before each statement, so an
 * operation of the real code can be stopped between any two of them, and
 * that can be made to fail there:
 *
 * - failAt(n, 'refused'): the nth statement from now is refused with a lock
 *   wait timeout (errno 1205) and not sent; the connection lives on.
 * - failAt(n, 'gone'): before the nth statement the server ends this
 *   connection (KILL, by $killer), as it does when the process dies: its
 *   transaction is rolled back and its locks are released, and every later
 *   statement on it fails.
 *
 * An injected failure is thrown (mysqli_sql_exception with the errno), which
 * Connection::isRetryableLockError() reads as it reads a refused statement.
 */
final class SteppedMysqli extends \mysqli
{
    private int $countdown = 0;
    private string $failure = '';
    private ?\mysqli $killer = null;
    private bool $inTransaction = false;
    public bool $gone = false;
    /** Statements sent since failAt() or since it was made. */
    public int $sent = 0;

    public static function open(string $host, string $user, string $pass, string $name, int $port): self
    {
        $db = new self($host, $user, $pass, $name, $port);
        // A lock another connection holds is answered at once, statement rolled back, transaction kept.
        // MySQL's shortest wait is a second, and it refuses nothing shorter with a warning; MariaDB takes none.
        $none = str_contains($db->server_info, 'MariaDB');
        $db->raw('SET SESSION innodb_lock_wait_timeout = ' . ($none ? 0 : 1));
        StatementSchedules::$locksCostTime = !$none;
        $db->raw("SET SESSION sql_mode = 'STRICT_TRANS_TABLES'");

        return $db;
    }

    /** A statement of the test's own: never a step, never failed. */
    public function raw(string $query): \mysqli_result|bool
    {
        return parent::query($query);
    }

    /** Whether no other connection holds the GET_LOCK named $name (asked as the test's own statement). */
    public function namedLockFree(string $name): bool
    {
        $holder = parent::query("SELECT IS_USED_LOCK('" . $this->real_escape_string($name) . "')");
        $id = $holder instanceof \mysqli_result ? ($holder->fetch_row()[0] ?? null) : false;
        if ($id === false) {
            throw new \RuntimeException('could not ask who holds the lock ' . $name);
        }

        return $id === null || (int) $id === $this->thread_id;
    }

    public function failAt(int $nth, string $failure, ?\mysqli $killer = null): void
    {
        if (!in_array($failure, ['refused', 'gone', ''], true) || ($failure === 'gone' && $killer === null)) {
            throw new \InvalidArgumentException('failAt() takes refused, or gone with the connection that ends this one.');
        }
        $this->countdown = $failure === '' ? 0 : $nth;
        $this->failure = $failure;
        $this->killer = $killer;
        $this->sent = 0;
    }

    /** Before every statement: the injected failure, then the scheduler's stop. */
    public function before(string $statement): void
    {
        if ($this->gone) {
            throw new \mysqli_sql_exception('MySQL server has gone away', 2006);
        }
        if ($this->countdown > 0 && --$this->countdown === 0) {
            if ($this->failure === 'gone') {
                $this->gone = true;
                $this->inTransaction = false;
                $this->endedByServer();
                StatementSchedules::released();
                throw new \mysqli_sql_exception('MySQL server has gone away', 2006);
            }
            throw new \mysqli_sql_exception('Lock wait timeout exceeded; try restarting transaction', 1205);
        }
        StatementSchedules::step($statement);
        $this->sent++;
    }

    /** KILL, then wait until the server has rolled this connection's work back and dropped its locks. */
    private function endedByServer(): void
    {
        $id = $this->thread_id;
        $killer = $this->killer ?? throw new \LogicException('no connection to end this one with');
        $killer->query('KILL CONNECTION ' . $id);
        for ($tries = 0; $tries < 400; $tries++) {
            $left = $killer->query('SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID = ' . $id);
            if ($left instanceof \mysqli_result && (int) $left->fetch_row()[0] === 0) {
                return;
            }
            usleep(5000);
        }
        throw new \RuntimeException('connection ' . $id . ' was killed and is still listed');
    }

    /**
     * Sends a statement, again after each wait for another actor's lock.
     * The suites run mysqli without exceptions, so a refusal is a false and
     * $errno says which.
     *
     * @template T
     * @param callable(): T $send
     * @param callable(): int $errno of the statement just sent
     * @return T
     */
    public function sending(string $statement, callable $send, callable $errno): mixed
    {
        $this->before($statement);
        while (true) {
            try {
                $answer = $send();
                if ($answer !== false || $errno() !== 1205 || !StatementSchedules::waited($statement)) {
                    if (!$this->inTransaction) {
                        // Sent outside a transaction (or ending one): its locks are gone with it.
                        StatementSchedules::released();
                    }

                    return $answer;
                }
            } catch (\mysqli_sql_exception $e) {
                if ($e->getCode() !== 1205 || !StatementSchedules::waited($statement)) {
                    throw $e;
                }
            }
        }
    }

    public function prepare(string $query): \mysqli_stmt|false
    {
        if ($this->gone) {
            throw new \mysqli_sql_exception('MySQL server has gone away', 2006);
        }

        return new SteppedStatement($this, $query);
    }

    public function query(string $query, int $result_mode = MYSQLI_STORE_RESULT): \mysqli_result|bool
    {
        if (preg_match('/^\s*(COMMIT|ROLLBACK(?!\s+TO\b))/i', $query) === 1) {
            $this->inTransaction = false;
        }

        return $this->sending($query, fn (): \mysqli_result|bool => parent::query($query, $result_mode), fn (): int => $this->errno);
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- mysqli's name
    public function begin_transaction(int $flags = 0, ?string $name = null): bool
    {
        $begun = $this->sending('BEGIN', fn (): bool => parent::begin_transaction($flags, $name), fn (): int => $this->errno);
        $this->inTransaction = true;

        return $begun;
    }

    public function commit(int $flags = 0, ?string $name = null): bool
    {
        $this->inTransaction = false;

        return $this->sending('COMMIT', fn (): bool => parent::commit($flags, $name), fn (): int => $this->errno);
    }

    public function rollback(int $flags = 0, ?string $name = null): bool
    {
        $this->inTransaction = false;
        StatementSchedules::released();
        if ($this->gone) {
            return false;
        }

        return parent::rollback($flags, $name);
    }
}
