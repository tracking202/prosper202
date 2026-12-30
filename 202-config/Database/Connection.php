<?php

declare(strict_types=1);

namespace Prosper202\Database;

use LogicException;
use mysqli;
use mysqli_result;
use mysqli_stmt;
use Prosper202\Database\Exceptions\QueryException;
use Prosper202\Database\Exceptions\RetryTransactionException;
use Prosper202\Edge\ConfigChanges;
use Throwable;

/**
 * Typed wrapper around mysqli providing read/write connection routing,
 * safe parameter binding, checked execute, and closure-based transactions.
 *
 * Consolidates the prepare/bind/execute boilerplate that was duplicated
 * across every Attribution repository implementation.
 *
 * It is the one place a transaction begins or ends
 * (TransactionsBeginOnlyInConnectionTest): mysqli's begin_transaction()
 * inside an open transaction commits it, so a transaction opened anywhere
 * else is one transaction() cannot refuse to nest inside.
 */
final class Connection
{
    /** How often retryLockErrors() runs a transaction that keeps deadlocking. */
    public const DEADLOCK_TRIES = 6;

    /**
     * The connections a transaction() is open on. One handle is wrapped by
     * many Connections, so it is kept per handle, not per wrapper. The value
     * is true for an open transaction, or why the handle may still hold
     * writes nobody will commit or roll back (a rollback that failed).
     *
     * @var \WeakMap<mysqli, true|string>|null
     */
    private static ?\WeakMap $open = null;

    /**
     * The open transactions that may only roll back, with why: a savepoint
     * whose ROLLBACK TO or RELEASE failed, after which what the transaction
     * holds is not known.
     *
     * @var \WeakMap<mysqli, string>|null
     */
    private static ?\WeakMap $rollbackOnly = null;

    /**
     * The open transactions that have run a plain read (isPlainRead()). Under
     * REPEATABLE READ that read fixed the snapshot every later plain read in
     * the transaction answers from, so a lock taken after it does not make
     * them current (CLAUDE.md #36). Kept per handle, as $open is.
     *
     * @var \WeakMap<mysqli, true>|null
     */
    private static ?\WeakMap $snapshotTaken = null;

    /**
     * The locks each open transaction has said it holds (holdLock()), by
     * name, until it ends.
     *
     * @var \WeakMap<mysqli, array<string, true>>|null
     */
    private static ?\WeakMap $held = null;

    /**
     * What each open transaction does last (beforeCommit()), by name.
     *
     * @var \WeakMap<mysqli, array<string, array{items: list<mixed>, run: callable(list<mixed>): void}>>|null
     */
    private static ?\WeakMap $beforeCommit = null;

    /**
     * The statements that are plain reads of a table, with the handle each
     * was prepared on.
     *
     * @var \WeakMap<object, mysqli>|null
     */
    private static ?\WeakMap $plainReads = null;

    /** Names each savepoint apart, so a nested one never replaces another. */
    private static int $savepoints = 0;

    private readonly mysqli $read;

    /**
     * Keeps bound parameter values alive until the statement is executed.
     *
     * mysqli's bind_param stores references; if the values go out of scope
     * before execute(), the parameters can become NULL/garbled.
     *
     * @var array<int, array<int, mixed>> keyed by spl_object_id($stmt)
     */
    private array $boundValues = [];

    public function __construct(
        private readonly mysqli $write,
        ?mysqli $read = null
    ) {
        $this->read = $read ?? $this->write;
    }

    /**
     * Prepare a statement on the write (primary) connection.
     *
     * Return type is enforced by PHPStan via annotation. PHP runtime type is
     * relaxed to allow test doubles — PHP 8.4 readonly properties on internal
     * classes (mysqli_stmt::$insert_id, $affected_rows, $error) make it
     * impossible to create proper subclass fakes.
     *
     * @return mysqli_stmt
     * @throws QueryException if the prepare fails
     */
    public function prepareWrite(string $sql)
    {
        return $this->prepare($this->write, $sql);
    }

    /**
     * Prepare a statement on the read (replica) connection, falling back to write.
     *
     * @return mysqli_stmt
     * @throws QueryException if the prepare fails
     */
    public function prepareRead(string $sql)
    {
        return $this->prepare($this->read, $sql);
    }

    /**
     * Bind parameters to a prepared statement with reference safety.
     *
     * mysqli's bind_param requires values by reference. This method
     * handles the reference indirection so callers can pass a plain array.
     *
     * @param mysqli_stmt $stmt
     * @param array<int, mixed> $values positional parameter values
     * @throws QueryException if the bind fails
     */
    public function bind(object $stmt, string $types, array $values): void
    {
        if ($types === '' && $values === []) {
            return;
        }

        if (strlen($types) !== count($values)) {
            throw new QueryException(
                'bind_param type string length (' . strlen($types) . ') does not match value count (' . count($values) . ').'
            );
        }

        // Re-index to ensure contiguous numeric keys.
        $values = array_values($values);

        // Store values on the Connection so the references survive until execute().
        $stmtId = spl_object_id($stmt);
        $this->boundValues[$stmtId] = $values;

        $refs = [$types];
        foreach ($this->boundValues[$stmtId] as $index => $value) {
            $refs[] = &$this->boundValues[$stmtId][$index];
        }

        if (!call_user_func_array($stmt->bind_param(...), $refs)) {
            unset($this->boundValues[$stmtId]);
            throw new QueryException('Failed to bind MySQL parameters.');
        }
    }

    /**
     * Execute a prepared statement, throwing on failure.
     *
     * This is the core safety mechanism: every execute() in the codebase
     * must check the return value. By centralising the check here, no
     * repository can accidentally forget.
     *
     * Calls the OOP $stmt->execute() (not procedural mysqli_stmt_execute) so
     * test doubles can intercept it; the procedural function reaches into the
     * native statement handle and fails on fakes/mocks. Param type is relaxed
     * to object for the same reason bind()/prepare() are (see class note);
     * PHPStan enforces mysqli_stmt via the annotation.
     *
     * @param mysqli_stmt $stmt
     * @throws QueryException if execute returns false
     */
    public function execute(object $stmt): void
    {
        // Before the statement runs: a read that fails part way may still
        // have taken the snapshot.
        $handle = self::$plainReads[$stmt] ?? null;
        if ($handle !== null && (self::$open[$handle] ?? null) === true) {
            $taken = self::$snapshotTaken ??= new \WeakMap();
            $taken[$handle] = true;
        }
        ConfigChanges::beforeExecute($stmt);
        try {
            $ran = $stmt->execute();
        } catch (\mysqli_sql_exception $refused) {
            throw self::refusedWithoutValues($refused);
        } finally {
            unset($this->boundValues[spl_object_id($stmt)]);
        }
        if (!$ran) {
            $error = self::text(static fn (): string => $stmt->error, '(unknown)');
            $errno = self::number(static fn (): int => $stmt->errno);
            $stmt->close();
            // The errno tag makes error-class detection (deadlock, duplicate
            // key, unknown column) locale-independent — the message text
            // follows the server's lc_messages setting.
            throw new QueryException(
                'MySQL execute failed: ' . self::withoutValues($errno, $error) . ($errno > 0 ? ' [errno ' . $errno . ']' : '')
            );
        }
    }

    /**
     * True when the throwable (or anything in its previous-chain) is a MySQL
     * deadlock (1213), lock-wait timeout (1205) or changed table (1412) —
     * the retryable lock errors — or itself a RetryTransactionException, which a writer that
     * joined the transaction throws for its owner to run it again. Works
     * across both mysqli reporting modes this codebase runs
     * under: STRICT|ERROR paths surface mysqli_sql_exception with the errno
     * as its code; STRICT-only paths surface this class's QueryException,
     * detected via the [errno N] tag with an English-message fallback for
     * exceptions raised before the tag existed.
     */
    public static function isRetryableLockError(Throwable $e): bool
    {
        return $e instanceof RetryTransactionException
            || self::isRunAgainError($e)
            || self::isMysqlError($e, 1205, 'Lock wait timeout');
    }

    /**
     * True for the errors that end a transaction and that running it again
     * at once can clear: a deadlock (1213), and a table changed since the
     * transaction's snapshot (1412), as PartitionMaintenance changes one
     * under a conversion being recorded.
     */
    public static function isRunAgainError(Throwable $e): bool
    {
        return self::isMysqlError($e, 1213, 'Deadlock found')
            || self::isMysqlError($e, 1412, 'Table definition has changed');
    }

    /**
     * Runs $work, one whole transaction, again when MySQL rolled it back for
     * a lock: a deadlock up to DEADLOCK_TRIES times in all, since each one
     * lets one of its transactions through and N at once can take N turns; a
     * lock wait timeout, which has waited already, once more, or not at all
     * where $timeoutTries is 1. One that asks to run again
     * (RetryTransactionException) is tried as a deadlock is. The pause
     * between keeps the losers from starting together again.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public static function retryLockErrors(callable $work, int $timeoutTries = 2): mixed
    {
        for ($try = 1;; $try++) {
            try {
                return $work();
            } catch (Throwable $e) {
                $tries = $e instanceof RetryTransactionException || self::isRunAgainError($e)
                    ? self::DEADLOCK_TRIES
                    : $timeoutTries;
                if ($try >= $tries || !self::isRetryableLockError($e)) {
                    throw $e;
                }
                usleep(random_int(1_000, 10_000) * $try);
            }
        }
    }

    /**
     * True when the throwable (or anything in its previous-chain) is the
     * given MySQL error, detected locale-independently: mysqli_sql_exception
     * carries the errno as its code (STRICT|ERROR reporting paths), this
     * class's QueryException carries the [errno N] tag last in its message
     * (STRICT-only paths), and the English message fragment covers an
     * exception that carries neither.
     *
     * An errno, where there is one, is the whole answer: the server's words
     * can repeat a value as sent, so `Duplicate entry 'Deadlock found'` is a
     * 1062 and not a deadlock, and a tag inside the message is the value's.
     */
    public static function isMysqlError(Throwable $e, int $errno, string $englishFragment): bool
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof \mysqli_sql_exception) {
                if ((int) $current->getCode() === $errno) {
                    return true;
                }
                continue;
            }
            $message = $current->getMessage();
            if (preg_match('/ \[errno (\d+)\]\z/', $message, $tag) === 1) {
                if ((int) $tag[1] === $errno) {
                    return true;
                }
                continue;
            }
            if ($englishFragment !== '' && str_contains($message, $englishFragment)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Execute a statement, fetch a single row, and close the statement.
     *
     * @param mysqli_stmt $stmt
     * @return array<string, mixed>|null
     */
    public function fetchOne(object $stmt): ?array
    {
        $this->execute($stmt);
        $result = $this->resultSet($stmt);
        $row = $result->fetch_assoc();
        if ($row === false) {
            $this->fetchFailed($stmt, $result);
        }
        $result->free();
        $stmt->close();

        return $row;
    }

    /**
     * fetch_assoc() answers null for "no more rows" and false for a fetch
     * that failed, which must not read as the end of the rows.
     *
     * @param mysqli_stmt $stmt
     * @throws QueryException always
     */
    private function fetchFailed(object $stmt, mysqli_result $result): never
    {
        $error = self::text(static fn (): string => $stmt->error, '');
        $errno = self::number(static fn (): int => $stmt->errno);
        $result->free();
        $stmt->close();
        throw new QueryException('MySQL fetch failed: ' . ($error !== '' ? self::withoutValues($errno, $error) : '(unknown)')
            . ($errno > 0 ? ' [errno ' . $errno . ']' : ''));
    }

    /**
     * The result set of an executed read, or a QueryException.
     *
     * A SELECT that matched nothing is a mysqli_result with no rows; `false`
     * from get_result() means the fetch itself failed (no mysqlnd, a lost
     * connection, an out-of-memory result). Reading that false as "no rows"
     * turned a database failure into a silent empty answer — a click lookup
     * reported "no such click" and the conversion was dropped (CLAUDE.md
     * error pattern #1: a false that is indistinguishable from a legitimate
     * empty answer). It is an error, so it throws.
     *
     * @param mysqli_stmt $stmt
     * @throws QueryException
     */
    private function resultSet(object $stmt): mysqli_result
    {
        try {
            $result = $stmt->get_result();
            if (!$result instanceof mysqli_result) {
                $error = self::text(static fn (): string => $stmt->error, '(unknown)');
                // A lock wait that ends inside a locking read is told here, not by execute().
                $errno = self::number(static fn (): int => $stmt->errno);
                $stmt->close();
                throw new QueryException('MySQL get_result failed: ' . ($error !== '' ? self::withoutValues($errno, $error) : '(no result set)')
                    . ($errno > 0 ? ' [errno ' . $errno . ']' : ''));
            }
        } catch (\mysqli_sql_exception $refused) {
            throw self::refusedWithoutValues($refused);
        }
        return $result;
    }

    /**
     * Execute a statement, fetch all rows, and close the statement.
     *
     * @param mysqli_stmt $stmt
     * @return list<array<string, mixed>>
     */
    public function fetchAll(object $stmt): array
    {
        $this->execute($stmt);
        $result = $this->resultSet($stmt);
        $rows = [];
        while (($row = $result->fetch_assoc()) !== null) {
            if ($row === false) {
                $this->fetchFailed($stmt, $result);
            }
            $rows[] = $row;
        }
        $result->free();
        $stmt->close();

        return $rows;
    }

    /**
     * Execute a read and hand its rows to $fn one at a time as the server
     * sends them, then close the statement. fetchAll() and get_result() hold
     * the whole result in memory; this holds one row, for a read whose size
     * the data decides (an offline conversion file). Nothing else may run on
     * the statement's handle until it returns.
     *
     * A fetch() that answers false failed, and is not the end of the rows.
     * When $fn throws, the rows not read are discarded before the statement
     * closes, so the handle can be used again.
     *
     * @param mysqli_stmt $stmt
     * @param callable(array<string, mixed>): void $fn
     * @return int the rows handed to $fn
     * @throws QueryException
     */
    public function eachRow(object $stmt, callable $fn): int
    {
        $this->execute($stmt);
        try {
            $meta = $stmt->result_metadata();
            if (!$meta instanceof mysqli_result) {
                $error = self::text(static fn (): string => $stmt->error, '');
                throw new QueryException('MySQL result_metadata failed: ' . ($error !== '' ? $error : '(not a read)'));
            }
            $names = [];
            foreach ($meta->fetch_fields() as $field) {
                $names[] = (string) $field->name;
            }
            $meta->free();
            $values = array_fill(0, count($names), null);
            $refs = [];
            foreach (array_keys($values) as $i) {
                $refs[] = &$values[$i];
            }
            if (!$stmt->bind_result(...$refs)) {
                throw new QueryException('MySQL bind_result failed: ' . self::text(static fn (): string => $stmt->error, '(unknown)'));
            }
            $count = 0;
            while (true) {
                try {
                    $fetched = $stmt->fetch();
                } catch (\mysqli_sql_exception $refused) {
                    throw self::refusedWithoutValues($refused);
                }
                if ($fetched === null) {
                    break;
                }
                if ($fetched === false) {
                    $error = self::text(static fn (): string => $stmt->error, '');
                    $errno = self::number(static fn (): int => $stmt->errno);
                    throw new QueryException('MySQL fetch failed: ' . ($error !== '' ? self::withoutValues($errno, $error) : '(unknown)')
                        . ($errno > 0 ? ' [errno ' . $errno . ']' : ''));
                }
                $row = [];
                foreach ($names as $i => $name) {
                    $row[$name] = $values[$i];
                }
                $fn($row);
                $count++;
            }

            return $count;
        } finally {
            $stmt->free_result();
            $stmt->close();
        }
    }

    /**
     * Execute an INSERT statement, return the insert ID, and close.
     *
     * Falls back to the connection-level insert_id if the statement
     * does not report one (behaviour varies by mysqli driver version).
     *
     * @param mysqli_stmt $stmt
     * @throws QueryException if execute fails
     */
    public function executeInsert(object $stmt): int
    {
        $this->execute($stmt);

        $insertId = self::number(static fn (): int|string => $stmt->insert_id);
        if ($insertId === 0) {
            $write = $this->write;
            $insertId = self::number(static fn (): int|string => $write->insert_id);
        }

        $stmt->close();

        return $insertId;
    }

    /**
     * Execute an UPDATE/DELETE statement, return affected rows, and close.
     *
     * @param mysqli_stmt $stmt
     * @throws QueryException if execute fails
     */
    public function executeUpdate(object $stmt): int
    {
        $this->execute($stmt);

        // Native mysqli_stmt::$affected_rows is a virtual property whose read
        // throws on statements that skipped the real constructor (the test
        // fakes). Those fakes can expose the count through a plain method
        // instead — callers like the DimensionSync CAS persist branch on it
        // to detect guard misses, so it must be fakeable.
        $fallback = method_exists($stmt, 'affectedRowsFallback') ? $stmt->affectedRowsFallback() : 0;
        $affected = self::number(static fn (): int|string => $stmt->affected_rows, is_int($fallback) ? $fallback : 0);

        $stmt->close();

        return $affected;
    }

    /**
     * Run $fn in a transaction of its own: begin, commit, and roll back on
     * any throwable (which is passed on). A value returned from here has
     * been committed.
     *
     * Refused inside another transaction on the same connection, before
     * anything is written: mysqli's begin_transaction() there commits the
     * outer one (CLAUDE.md #13), whose rollback then undoes nothing it had
     * done so far. Work that belongs to the caller's transaction runs
     * through joinTransaction() instead.
     *
     * A rollback that fails leaves the transaction's writes pending on the
     * handle, so that is thrown (with the callback's throwable as previous)
     * and the handle stays marked with why: a later transaction() is refused
     * rather than beginning, which would commit them, and joinTransaction()
     * rather than adding to them.
     *
     * A transaction a failed withSavepoint() left rollback-only is rolled back
     * and a QueryException thrown, even when the callback returned.
     *
     * @template T
     * @param callable(): T $fn
     * @param bool $consistentRead Use a read-only repeatable snapshot for this transaction.
     * @param bool $ownTables With $consistentRead: not read-only, for reads that write to temporary tables of their own.
     * @return T
     * @throws LogicException inside another transaction on this connection
     * @throws Throwable re-throws whatever the callback threw after rollback
     * @throws QueryException when the rollback itself fails
     */
    public function transaction(callable $fn, bool $consistentRead = false, bool $ownTables = false): mixed
    {
        return $this->begun($fn, 0, $consistentRead, $ownTables);
    }

    /**
     * Run $fn over one unchanging view of the database, for a backup: a
     * read-only transaction whose snapshot is taken as it begins. $fn is
     * given a function that runs one step of the reading and then gives up
     * the metadata locks the step took, so that a table already read does not
     * hold up a schema change (and every query queued behind it) until the
     * last table is read; the snapshot stays.
     *
     * @template T
     * @param callable(callable(callable(): void): void): T $fn
     * @return T
     * @throws QueryException when the snapshot cannot be taken or kept
     */
    public function readSnapshot(callable $fn): mixed
    {
        if (!$this->write->query('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ')) {
            throw $this->boundaryFailed('Unable to set the isolation level');
        }
        $step = function (callable $read): void {
            if (!$this->write->query('SAVEPOINT p202_snapshot_step')) {
                throw $this->boundaryFailed('Unable to begin a step of the snapshot');
            }
            $read();
            if (!$this->write->query('ROLLBACK TO SAVEPOINT p202_snapshot_step')) {
                throw $this->boundaryFailed('Unable to end a step of the snapshot');
            }
        };

        return $this->begun(
            static fn (): mixed => $fn($step),
            MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT | MYSQLI_TRANS_START_READ_ONLY
        );
    }

    /**
     * @template T
     * @param callable(): T $fn
     * @param int $flags mysqli::begin_transaction()'s
     * @param bool $consistentRead transaction()'s
     * @param bool $ownTables transaction()'s
     * @return T
     */
    private function begun(callable $fn, int $flags, bool $consistentRead = false, bool $ownTables = false): mixed
    {
        $this->refuseAfterFailedRollback();
        if ($this->inTransaction()) {
            throw new LogicException(
                'A transaction was asked for inside another on the same connection; beginning it would'
                    . ' commit the outer one. Run work that belongs to the caller\'s transaction with'
                    . ' Connection::joinTransaction().'
            );
        }
        if ($consistentRead) {
            $configured = $this->write->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ' . ($ownTables ? '' : ', READ ONLY'));
            if ($configured === false) {
                throw $this->boundaryFailed('Unable to configure a consistent read transaction');
            }
        }
        if (!($flags === 0 ? $this->write->begin_transaction() : $this->write->begin_transaction($flags))) {
            throw $this->boundaryFailed('Unable to begin transaction');
        }
        $open = self::$open ??= new \WeakMap();
        $open[$this->write] = true;
        self::forgetReadsAndLocks($this->write);
        $rolledBack = true;

        try {
            $result = $fn();
            if (!$this->isRollbackOnly()) {
                $this->runBeforeCommit();
            }
            $why = self::$rollbackOnly[$this->write] ?? null;
            if ($why !== null) {
                throw new QueryException('Transaction not committed: it may only roll back (' . $why . ')');
            }
            if (!$this->write->commit()) {
                throw $this->boundaryFailed('Unable to commit transaction');
            }

            return $result;
        } catch (Throwable $e) {
            try {
                $rolledBack = $this->write->rollback();
            } catch (Throwable) {
                $rolledBack = false;
            }
            if (!$rolledBack) {
                $failed = $this->boundaryFailed('Unable to roll back transaction after "' . $e->getMessage() . '"');
                $open[$this->write] = $failed->getMessage();
                throw new QueryException($failed->getMessage(), $failed->getCode(), $e);
            }
            throw $e;
        } finally {
            self::forgetReadsAndLocks($this->write);
            if ($rolledBack) {
                unset($open[$this->write]);
                if (self::$rollbackOnly !== null) {
                    unset(self::$rollbackOnly[$this->write]);
                }
            }
        }
    }

    /** ER_CANT_CHANGE_TX_CHARACTERISTICS: a transaction is open on the handle. */
    private const TRANSACTION_IN_PROGRESS = 1568;

    /**
     * Run $fn's reads against one snapshot, so what one statement read still
     * holds for the next: in the transaction the caller holds, or in one of
     * its own. One begun on the handle itself, which this class does not
     * know, is the server's to name: it refuses to configure another inside
     * it, before anything is begun. $fn writes nothing but temporary tables: a report on
     * the spend ledger makes some (LedgerCost::stage()), which the server
     * refuses in a read-only transaction.
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    public function atOneMoment(callable $fn): mixed
    {
        if ($this->inTransaction()) {
            return $fn();
        }
        $began = false;
        try {
            return $this->transaction(static function () use ($fn, &$began): mixed {
                $began = true;

                return $fn();
            }, consistentRead: true, ownTables: true);
        } catch (QueryException | \mysqli_sql_exception $e) {
            if ($began || $e->getCode() !== self::TRANSACTION_IN_PROGRESS) {
                throw $e;
            }

            return $fn();
        }
    }

    /**
     * Run $fn inside the transaction the caller holds on this connection:
     * no begin and no commit of its own, so its writes commit or roll back
     * with the caller's. Refused when there is none, where each of its
     * statements would commit on its own.
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     * @throws LogicException outside a transaction on this connection
     */
    public function joinTransaction(callable $fn): mixed
    {
        $this->refuseAfterFailedRollback();
        if (!$this->inTransaction()) {
            throw new LogicException(
                'Work meant for the caller\'s transaction was run outside one; each of its statements would'
                    . ' commit on its own. Run it inside Connection::transaction().'
            );
        }
        $this->refuseRollbackOnly();

        return $fn();
    }

    /**
     * Have the transaction open on this handle run $run once, after
     * everything else in it and right before its commit, with every $item
     * registered under $name in order. One registered inside a
     * withSavepoint() that is rolled back is dropped with what it was for.
     * A failure in $run rolls the transaction back.
     *
     * @param callable(list<mixed>): void $run
     * @throws LogicException outside a transaction on this connection
     */
    public function beforeCommit(string $name, mixed $item, callable $run): void
    {
        if (!$this->inTransaction()) {
            throw new LogicException('There is no transaction whose commit this could come before.');
        }
        $all = self::$beforeCommit ??= new \WeakMap();
        $steps = $all[$this->write] ?? [];
        $steps[$name] = ['items' => [...($steps[$name]['items'] ?? []), $item], 'run' => $run];
        $all[$this->write] = $steps;
    }

    private function runBeforeCommit(): void
    {
        foreach (self::$beforeCommit[$this->write] ?? [] as $step) {
            ($step['run'])($step['items']);
        }
    }

    /**
     * Run $fn inside the caller's transaction, undone by itself if it throws:
     * SAVEPOINT before it, RELEASE after it, and on any throwable (passed on)
     * ROLLBACK TO the savepoint, which keeps the rest of the transaction.
     * Refused outside a transaction() on this connection, where a savepoint
     * undoes nothing.
     *
     * A deadlock rolls the whole transaction back on the server, savepoint
     * and all, and the handle's later statements then commit one by one
     * (measured on MariaDB 10.11). So a ROLLBACK TO or RELEASE that fails
     * leaves the transaction rollback-only: the transaction() around it rolls
     * back instead of committing, and joinTransaction() and withSavepoint()
     * refuse to add to it. The failure is a QueryException with the
     * callback's throwable as previous, so isRetryableLockError() still reads
     * a deadlock through it.
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     * @throws LogicException outside a transaction, or in one that may only roll back
     * @throws Throwable re-throws whatever the callback threw, once it is undone
     * @throws QueryException when the savepoint cannot be set, rolled back to or released
     */
    public function withSavepoint(callable $fn): mixed
    {
        $this->refuseAfterFailedRollback();
        if (!$this->inTransaction()) {
            throw new LogicException(
                'A savepoint was asked for outside a transaction; there is nothing for it to roll back to.'
                    . ' Run it inside Connection::transaction().'
            );
        }
        $this->refuseRollbackOnly();
        $name = 'p202_savepoint_' . ++self::$savepoints;
        // mysqli's savepoint() and release_savepoint() answer false, and do
        // not throw, whatever mysqli_report() says.
        if (!$this->write->savepoint($name)) {
            throw $this->boundaryFailed('Unable to set savepoint');
        }
        $last = self::$beforeCommit[$this->write] ?? null;

        try {
            $result = $fn();
        } catch (Throwable $e) {
            $this->rollBackTo($name, $e);
            if ($last !== null) {
                self::$beforeCommit?->offsetSet($this->write, $last);
            } elseif (self::$beforeCommit !== null) {
                unset(self::$beforeCommit[$this->write]);
            }
            throw $e;
        }
        if (!$this->write->release_savepoint($name)) {
            throw $this->spoiled('Unable to release savepoint', null);
        }

        return $result;
    }

    /**
     * Run $fn while no other connection can read or write $table (LOCK TABLES
     * … WRITE), so what $fn reads there still holds when it changes the table.
     * $fn may use no other table. Waits for the lock for the session's
     * lock_wait_timeout, then throws errno 1205. Refused inside a
     * transaction, which LOCK TABLES would commit.
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     * @throws LogicException inside a transaction on this connection
     * @throws QueryException when the table cannot be locked or let go
     */
    public function withTableLocked(string $table, callable $fn): mixed
    {
        $this->refuseAfterFailedRollback();
        if ($this->inTransaction()) {
            throw new LogicException('A table lock was asked for inside a transaction, which it would commit.');
        }
        // Neither statement can be prepared on MySQL 8 (errno 1295).
        if ($this->write->query('LOCK TABLES `' . str_replace('`', '``', $table) . '` WRITE') === false) {
            throw $this->boundaryFailed('Unable to lock ' . $table);
        }
        try {
            return $fn();
        } finally {
            if ($this->write->query('UNLOCK TABLES') === false) {
                throw $this->boundaryFailed('Unable to let go of ' . $table);
            }
        }
    }

    /** Whether the transaction open on this handle may only roll back (see withSavepoint()). */
    public function isRollbackOnly(): bool
    {
        return self::$rollbackOnly !== null && isset(self::$rollbackOnly[$this->write]);
    }

    /**
     * Whether a rollback on this connection's write handle failed, so what
     * the transaction wrote may still be pending (see transaction()).
     */
    public function rollbackFailed(): bool
    {
        return is_string(self::$open[$this->write] ?? null);
    }

    /** Whether a transaction() is open on this connection's write handle. */
    public function inTransaction(): bool
    {
        return self::$open !== null && isset(self::$open[$this->write]);
    }

    /**
     * Whether the transaction() open on this handle has run a plain read of
     * a table (isPlainRead()) through this class: from that read on, every
     * plain read in it answers from the snapshot the read took, whatever the
     * transaction locks after. False outside a transaction(). A statement
     * run on the raw handle (writeConnection()) is not seen.
     */
    public function snapshotTaken(): bool
    {
        return self::$snapshotTaken !== null && isset(self::$snapshotTaken[$this->write]);
    }

    /**
     * Record that the transaction() open on this handle holds the lock
     * $name (a name its taker chooses) until it ends. Outside a
     * transaction() nothing is recorded: a lock there ends with its
     * statement.
     */
    public function holdLock(string $name): void
    {
        if (!$this->inTransaction()) {
            return;
        }
        $held = self::$held ??= new \WeakMap();
        $names = $held[$this->write] ?? [];
        $names[$name] = true;
        $held[$this->write] = $names;
    }

    /** Whether the transaction() open on this handle recorded the lock $name (holdLock()). */
    public function holdsLock(string $name): bool
    {
        return $this->inTransaction() && isset((self::$held[$this->write] ?? [])[$name]);
    }

    /**
     * Whether $sql is a plain read of a table: the statement that fixes a
     * REPEATABLE READ transaction's snapshot. Measured on MariaDB 10.11, a
     * SELECT that names no table, a locking read (FOR UPDATE, LOCK IN SHARE
     * MODE) and every write, INSERT … SELECT and an UPDATE with a subquery
     * included, take none, and a SELECT of an InnoDB table takes it. Any
     * SELECT with a FROM counts, so a read the server answers without a
     * snapshot (information_schema on MariaDB) is counted as one.
     */
    public static function isPlainRead(string $sql): bool
    {
        $text = (string) preg_replace('~\A(?:\s+|\(|/\*.*?\*/|(?:--|#)[^\n]*\n)+~s', '', $sql);
        if (preg_match('/\A(?:SELECT|WITH)\b/i', $text) !== 1 || preg_match('/\bFROM\b/i', $text) !== 1) {
            return false;
        }

        $locking = '(?:\bFOR\s+UPDATE|\bLOCK\s+IN\s+SHARE\s+MODE|\bFOR\s+SHARE)';

        return preg_match('/' . $locking . '(?:\s+(?:NOWAIT|SKIP\s+LOCKED|WAIT\s+\d+))?[\s;)]*\z/i', $text) !== 1;
    }

    private static function forgetReadsAndLocks(mysqli $handle): void
    {
        if (self::$snapshotTaken !== null) {
            unset(self::$snapshotTaken[$handle]);
        }
        if (self::$held !== null) {
            unset(self::$held[$handle]);
        }
        if (self::$beforeCommit !== null) {
            unset(self::$beforeCommit[$handle]);
        }
    }

    /**
     * ROLLBACK TO a savepoint, or leave the transaction rollback-only and
     * throw why, with $cause (what the step threw) as previous.
     */
    private function rollBackTo(string $name, Throwable $cause): void
    {
        try {
            $undone = $this->write->query('ROLLBACK TO SAVEPOINT ' . $name);
            if ($undone === false) {
                throw new QueryException('ROLLBACK TO SAVEPOINT answered false');
            }
        } catch (Throwable) {
            throw $this->spoiled('Unable to roll back to savepoint after "' . $cause->getMessage() . '"', $cause);
        }
    }

    /** Mark the open transaction rollback-only, and the QueryException that says why. */
    private function spoiled(string $what, ?Throwable $previous): QueryException
    {
        $failed = $this->boundaryFailed($what);
        $marked = self::$rollbackOnly ??= new \WeakMap();
        $marked[$this->write] = $failed->getMessage();

        return new QueryException($failed->getMessage(), $failed->getCode(), $previous);
    }

    private function refuseRollbackOnly(): void
    {
        $why = self::$rollbackOnly[$this->write] ?? null;
        if ($why !== null) {
            throw new LogicException(
                'The transaction on this connection may only roll back (' . $why . '); nothing is added to it.'
            );
        }
    }

    /**
     * Neither begin a transaction nor join one on a handle whose rollback
     * failed: its writes may still be pending, and a begin would commit them.
     */
    private function refuseAfterFailedRollback(): void
    {
        $why = self::$open[$this->write] ?? true;
        if (is_string($why)) {
            throw new LogicException(
                'A rollback on this connection failed (' . $why . '), so its writes may still be pending;'
                    . ' no transaction is begun or joined on it until the error page ends them.'
            );
        }
    }

    /**
     * Rolls back what a request that died left open on $db, so that what is
     * written next stands on its own.
     *
     * @throws \mysqli_sql_exception
     */
    public static function endLeftOpen(mysqli $db): void
    {
        if (!$db->rollback()) {
            throw new \mysqli_sql_exception($db->error, $db->errno);
        }
        self::transactionsEnded($db);
    }

    /**
     * The transaction open on $connection was ended without transaction():
     * the database error page rolls back its caller's before it records, and
     * its own lookups then run outside any.
     */
    public static function transactionsEnded(mysqli $connection): void
    {
        if (self::$open !== null) {
            unset(self::$open[$connection]);
        }
        if (self::$rollbackOnly !== null) {
            unset(self::$rollbackOnly[$connection]);
        }
        self::forgetReadsAndLocks($connection);
    }

    /**
     * Expose the write (primary) connection for cases that need raw access.
     *
     * Use sparingly — prefer the typed methods above.
     */
    public function writeConnection(): mysqli
    {
        return $this->write;
    }

    /**
     * Expose the read (replica) connection for cases that need raw access.
     */
    public function readConnection(): mysqli
    {
        return $this->read;
    }

    /**
     * @return mysqli_stmt
     * @throws QueryException if the prepare fails
     */
    private function prepare(mysqli $connection, string $sql)
    {
        $stmt = $connection->prepare($sql);
        if ($stmt === false) {
            $error = self::text(static fn (): string => $connection->error, '(unknown)');
            $errno = self::number(static fn (): int => $connection->errno);
            throw new QueryException(
                'Failed to prepare MySQL statement: ' . $error . ($errno > 0 ? ' [errno ' . $errno . ']' : '')
            );
        }
        if (self::isPlainRead($sql)) {
            $reads = self::$plainReads ??= new \WeakMap();
            $reads[$stmt] = $connection;
        }
        ConfigChanges::prepared($connection, $stmt, $sql);

        return $stmt;
    }

    /** A failed begin or commit, with the server's errno as its tag and its code. */
    private function boundaryFailed(string $what): QueryException
    {
        $write = $this->write;
        $error = self::text(static fn (): string => $write->error, '(unknown)');
        $errno = self::number(static fn (): int => $write->errno);

        return new QueryException($what . ': ' . $error . ($errno > 0 ? ' [errno ' . $errno . ']' : ''), $errno);
    }

    /**
     * A handle's error text. Reading it throws \Error on a closed handle and
     * on a test double that skipped the native constructor.
     *
     * @param \Closure(): string $read
     */
    private static function text(\Closure $read, string $otherwise): string
    {
        try {
            return $read();
        } catch (\Error) {
            return $otherwise;
        }
    }

    /**
     * The server's message for a statement that ran, without the values it
     * quotes: callers log it. Values are bound, so an unknown column (1054) is
     * a name, and callers read which. prepare() sends no value and keeps its
     * message whole.
     */
    private static function withoutValues(int $errno, string $error): string
    {
        if ($errno === 1054) {
            return $error;
        }
        if (!function_exists('p202FailedQueryMessage')) {
            require_once dirname(__DIR__) . '/mysql-error-args.php';
        }

        return p202FailedQueryMessage($errno, $error);
    }

    /**
     * The driver's own exception, as the API's error mode throws it, without
     * the values: itself when it quotes none, or else one of the same class
     * and code. The original is not kept as the previous one, since a log that
     * walks the chain would write it. The API's own statement helpers rethrow
     * through it too.
     */
    public static function refusedWithoutValues(\mysqli_sql_exception $refused): \mysqli_sql_exception
    {
        $errno = (int) $refused->getCode();

        $message = self::withoutValues($errno, $refused->getMessage());

        return $message === $refused->getMessage() ? $refused : new \mysqli_sql_exception($message, $errno);
    }

    /**
     * A handle's errno, insert id or row count, read as text() reads.
     *
     * @param \Closure(): (int|string) $read
     */
    private static function number(\Closure $read, int $otherwise = 0): int
    {
        try {
            return (int) $read();
        } catch (\Error) {
            return $otherwise;
        }
    }
}
