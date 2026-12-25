<?php

declare(strict_types=1);

namespace Tests\Support;

use mysqli;
use mysqli_result;
use mysqli_stmt;

final class FakeMysqliConnection extends mysqli
{
    /**
     * @var list<string>
     */
    public array $preparedSql = [];

    /**
     * @var list<FakeMysqliStatement>
     */
    public array $statements = [];

    public bool $beginTransactionCalled = false;
    public bool $commitCalled = false;
    public bool $rollbackCalled = false;
    public string $error = '';
    public string|int $insert_id = 0;

    /**
     * @var array<string, list<array<string, mixed>>>
     */
    private array $rowsByNeedle = [];

    /**
     * @var array<string, int>
     */
    private array $insertIdByNeedle = [];

    /**
     * @var array<string, int>
     */
    private array $affectedRowsByNeedle = [];

    /**
     * @var array<string, bool>
     */
    private array $executeReturnByNeedle = [];

    /**
     * @var array<string, bool>
     */
    private array $resultFailsByNeedle = [];

    /**
     * @var array<string, list<\Throwable>>
     */
    private array $executeThrowsByNeedle = [];

    public function __construct()
    {
        // Skip parent constructor to avoid real DB usage.
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    public function whenQueryContainsReturnRows(string $needle, array $rows): void
    {
        $this->rowsByNeedle[$needle] = $rows;
    }

    public function whenQueryContainsInsertId(string $needle, int $insertId): void
    {
        $this->insertIdByNeedle[$needle] = $insertId;
    }

    public function whenQueryContainsAffectedRows(string $needle, int $affectedRows): void
    {
        $this->affectedRowsByNeedle[$needle] = $affectedRows;
    }

    /**
     * Make get_result() return false for statements matching $needle — the
     * fetch failure a real server produces on a lost connection or without
     * mysqlnd, which Connection must surface as an error rather than as an
     * empty result set.
     */
    public function whenQueryContainsResultFails(string $needle): void
    {
        $this->resultFailsByNeedle[$needle] = true;
    }

    public function whenQueryContainsExecuteReturns(string $needle, bool $ok): void
    {
        $this->executeReturnByNeedle[$needle] = $ok;
    }

    /**
     * The next executes of statements matching $needle throw these, in
     * order (a deadlock under STRICT|ERROR reporting is mysqli's own
     * exception); after them, execute() answers as configured.
     */
    public function whenQueryContainsExecuteThrows(string $needle, \Throwable ...$throws): void
    {
        $this->executeThrowsByNeedle[$needle] = $throws;
    }

    public function takeExecuteThrow(string $sql): ?\Throwable
    {
        foreach ($this->executeThrowsByNeedle as $needle => $throws) {
            if (str_contains($sql, $needle) && $throws !== []) {
                $next = array_shift($throws);
                $this->executeThrowsByNeedle[$needle] = $throws;

                return $next;
            }
        }

        return null;
    }

    #[\ReturnTypeWillChange]
    public function prepare(string $query): mysqli_stmt|false
    {
        $this->preparedSql[] = $query;

        $stmt = new FakeMysqliStatement(
            $query,
            $this,
            $this->resolveRows($query),
            $this->resolveInsertId($query),
            $this->resolveAffectedRows($query),
            $this->resolveExecuteReturn($query),
            $this->resolveResultFails($query),
        );

        $this->statements[] = $stmt;

        return $stmt;
    }

    /**
     * A plain query registered with whenQueryContainsReturnRows() answers its
     * rows; any other is mysqli's own query() on this unconnected fake, which
     * throws, as every query() here did before. Configuring a transaction, whose
     * begin and commit this answers, succeeds.
     */
    #[\ReturnTypeWillChange]
    public function query(string $query, int $result_mode = MYSQLI_STORE_RESULT): mysqli_result|bool
    {
        if (str_starts_with($query, 'SET TRANSACTION ') || str_starts_with($query, 'ROLLBACK TO SAVEPOINT ')) {
            return true;
        }
        $rows = $this->resolveRows($query);
        if ($rows === null) {
            return parent::query($query, $result_mode);
        }

        return new FakeMysqliResult($rows);
    }

    public function begin_transaction(int $flags = 0, ?string $name = null): bool
    {
        $this->beginTransactionCalled = true;

        return true;
    }

    public function savepoint(string $name): bool
    {
        return true;
    }

    public function release_savepoint(string $name): bool
    {
        return true;
    }

    public function commit(int $flags = 0, ?string $name = null): bool
    {
        $this->commitCalled = true;

        return true;
    }

    public function rollback(int $flags = 0, ?string $name = null): bool
    {
        $this->rollbackCalled = true;

        return true;
    }

    /**
     * @return list<FakeMysqliStatement>
     */
    private function resolveResultFails(string $query): bool
    {
        foreach ($this->resultFailsByNeedle as $needle => $fails) {
            if ($fails && str_contains($query, $needle)) {
                return true;
            }
        }

        return false;
    }

    public function statementsContaining(string $needle): array
    {
        return array_values(array_filter(
            $this->statements,
            static fn (FakeMysqliStatement $stmt): bool => str_contains($stmt->sql, $needle),
        ));
    }

    /**
     * @return list<array<string, mixed>>|null
     */
    private function resolveRows(string $query): ?array
    {
        foreach ($this->rowsByNeedle as $needle => $rows) {
            if (str_contains($query, $needle)) {
                return $rows;
            }
        }

        return null;
    }

    private function resolveInsertId(string $query): int
    {
        foreach ($this->insertIdByNeedle as $needle => $insertId) {
            if (str_contains($query, $needle)) {
                return $insertId;
            }
        }

        return 0;
    }

    private function resolveAffectedRows(string $query): int
    {
        foreach ($this->affectedRowsByNeedle as $needle => $affectedRows) {
            if (str_contains($query, $needle)) {
                return $affectedRows;
            }
        }

        // Default 0, matching the contract every existing test was written
        // against (the native property read always threw on fakes and
        // Connection::executeUpdate reported 0): atomic-claim, scoped-delete
        // and race-loser tests rely on an unconfigured UPDATE matching
        // nothing. Tests that need a write to land opt in via
        // whenQueryContainsAffectedRows().
        return 0;
    }

    private function resolveExecuteReturn(string $query): bool
    {
        foreach ($this->executeReturnByNeedle as $needle => $ok) {
            if (str_contains($query, $needle)) {
                return $ok;
            }
        }

        return true;
    }
}

final class FakeMysqliStatement extends mysqli_stmt
{
    public string $boundTypes = '';

    /**
     * @var list<mixed>
     */
    public array $boundValues = [];

    public int $bindCount = 0;
    public int $executeCount = 0;
    public int $closeCount = 0;
    public string|int $insert_id = 0;
    public string $error = '';

    /**
     * @param list<array<string, mixed>>|null $rows
     */
    public function __construct(
        public string $sql,
        private FakeMysqliConnection $connection,
        private ?array $rows,
        private int $configuredInsertId,
        private int $configuredAffectedRows,
        private bool $executeReturn,
        private bool $resultFails = false,
    ) {
        // Skip parent constructor.
    }

    public function bind_param(string $types, mixed &...$vars): bool
    {
        $this->bindCount++;
        $this->boundTypes = $types;
        $this->boundValues = [];
        foreach ($vars as &$var) {
            $this->boundValues[] = $var;
        }

        return true;
    }

    public function execute(?array $params = null): bool
    {
        $this->executeCount++;
        $throw = $this->connection->takeExecuteThrow($this->sql);
        if ($throw !== null) {
            throw $throw;
        }
        if (!$this->executeReturn) {
            // mysqli_stmt::$error is read-only even on subclasses (PHP 8.4),
            // so it cannot be set here; Connection guards the read with a
            // try/catch and reports '(unknown)'.
            return false;
        }

        return true;
    }

    #[\ReturnTypeWillChange]
    public function get_result(): mysqli_result|false
    {
        // A real SELECT that matches nothing yields an EMPTY result set; false
        // is a fetch failure, which Connection now surfaces as an error. An
        // unconfigured statement is therefore "no rows", and a test that
        // wants the failure asks for it with whenQueryContainsResultFails().
        if ($this->resultFails) {
            return false;
        }

        return new FakeMysqliResult($this->rows ?? []);
    }

    public function close(): true
    {
        $this->closeCount++;
        return true;
    }

    /**
     * Native mysqli_stmt::$affected_rows (like ::$error) cannot be written
     * or even read on constructor-skipping fakes — PHP 8.4+ virtual
     * property reads throw "Property access is not allowed yet".
     * Connection::executeUpdate() falls back to this method inside its
     * existing \Error guard, so tests can express guard misses (0) and
     * landed writes (>0) via whenQueryContainsAffectedRows().
     */
    public function affectedRowsFallback(): int
    {
        return $this->executeCount > 0 ? $this->configuredAffectedRows : 0;
    }
}

final class FakeMysqliResult extends mysqli_result
{
    /**
     * @var list<array<string, mixed>>
     */
    private array $rows;
    private int $position = 0;

    /**
     * @param list<array<string, mixed>> $rows
     */
    public function __construct(array $rows)
    {
        $this->rows = $rows;
    }

    #[\ReturnTypeWillChange]
    public function fetch_assoc(): ?array
    {
        if (!isset($this->rows[$this->position])) {
            return null;
        }

        return $this->rows[$this->position++];
    }

    public function free(): void
    {
        $this->rows = [];
    }
}
