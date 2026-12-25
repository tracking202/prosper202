<?php

declare(strict_types=1);

namespace Prosper202\Audit;

use Prosper202\Database\Connection;
use Prosper202\Database\Exceptions\QueryException;
use Prosper202\Database\SchemaVersion;

/**
 * The connection the pages, the API and the cron job write through: every
 * write to a table AuditTables watches adds a line to the audit log in the
 * write's own transaction.
 *
 * It reads the statement rather than relying on each of several hundred call
 * sites to say what it wrote. A write outside a transaction is given one.
 *
 * A write whose line cannot be stored is not made: it is rolled back, and
 * fails as a failed write does. The one exception is a database the upgrade
 * has not yet given the log's tables, where writes go on and the error log
 * says so.
 */
final class AuditedMysqli extends \mysqli
{
    private ?AuditRecorder $recorder = null;
    /** Whether the caller began a transaction. */
    private bool $callers = false;
    /**
     * Whether a write of ours failed with its transaction still open. It
     * holds nothing, and is ended by the next statement: ending it at once
     * would clear the error the caller is about to read.
     */
    private bool $failed = false;
    /** The insert id of the last statement, when what followed it here reset the handle's own. */
    private ?int $insertId = null;
    /** The rows the last statement changed, likewise. */
    private ?int $affected = null;

    /** @param \Closure(): AuditContext $context */
    public function watch(\Closure $context): void
    {
        $this->recorder = new AuditRecorder($context);
    }

    /**
     * Log nothing until the answer is called: for the upgrade, whose rewrites
     * of every account's rows are nobody's change.
     *
     * @return \Closure(): void
     */
    public function pause(): \Closure
    {
        $recorder = $this->recorder;
        $this->recorder = null;

        return function () use ($recorder): void {
            $this->recorder = $recorder;
        };
    }

    /** One line for an upgrade that is done; a line that cannot be stored is said in the error log, since the upgrade stands. */
    public function recordUpgrade(string $from, string $to): void
    {
        if ($this->recorder === null) {
            return;
        }
        try {
            (new AuditLog(new Connection($this)))->append($this->recorder->context(), AuditRecord::of(
                'schema',
                null,
                'upgrade',
                [],
                ['from_version' => $from, 'to_version' => $to],
                0
            ));
        } catch (\Throwable $e) {
            error_log('p202: the upgrade from ' . $from . ' to ' . $to . ' is not in the audit log: ' . $e->getMessage());
        }
    }

    /** The insert id a statement on $db gave: `$db->insert_id` is reset by the commit that follows an audited write. */
    public static function insertIdOf(\mysqli $db): int
    {
        return $db instanceof self && $db->insertId !== null ? $db->insertId : (int) $db->insert_id;
    }

    /** The rows a statement on $db changed, for the same reason. */
    public static function affectedRowsOf(\mysqli $db): int
    {
        return $db instanceof self && $db->affected !== null ? $db->affected : (int) $db->affected_rows;
    }

    public function prepare(string $query): \mysqli_stmt|false
    {
        $this->endFailed();
        $this->insertId = $this->affected = null;
        $write = $this->watched($query);
        if ($write === null) {
            return parent::prepare($query);
        }
        $statement = new AuditedStatement($this, $write);
        if (!$statement->prepare($query)) {
            // Freed first, or closing it would clear the error the native call leaves for the caller.
            unset($statement);

            return parent::prepare($query);
        }

        return $statement;
    }

    public function query(string $query, int $result_mode = MYSQLI_STORE_RESULT): \mysqli_result|bool
    {
        $this->endFailed();
        $this->insertId = $this->affected = null;
        $write = $this->watched($query);
        if ($write === null) {
            $answer = parent::query($query, $result_mode);
            if (
                $answer === true && $this->recorder !== null
                && preg_match('/\A\s*ROLLBACK\s+(?:WORK\s+)?TO\s+(?:SAVEPOINT\s+)?`?(\w+)`?\s*;?\s*\z/i', $query, $m) === 1
            ) {
                $this->recorder->rolledBackTo($m[1]);
            }

            return $answer;
        }

        return $this->audited(
            $write,
            fn (): bool => parent::query($query, $result_mode) !== false,
            fn (): array => [[], (int) $this->affected_rows, (int) $this->insert_id]
        );
    }

    public function begin_transaction(int $flags = 0, ?string $name = null): bool
    {
        $this->endFailed();
        $this->recorder?->forget();

        return $this->callers = parent::begin_transaction($flags, $name);
    }

    public function commit(int $flags = 0, ?string $name = null): bool
    {
        if ($this->callers && $this->recorder !== null) {
            $this->store($this->recorder);
        }
        $done = parent::commit($flags, $name);
        if ($done) {
            $this->callers = false;
        }

        return $done;
    }

    public function rollback(int $flags = 0, ?string $name = null): bool
    {
        $this->recorder?->forget();
        $this->failed = false;
        $this->callers = false;

        return parent::rollback($flags, $name);
    }

    public function savepoint(string $name): bool
    {
        $this->recorder?->savepoint($name);

        return parent::savepoint($name);
    }

    /**
     * Run a write and log it.
     *
     * @internal for AuditedStatement
     * @param \Closure(): bool $run
     * @param \Closure(): array{array<int, mixed>, int, int} $what the bound values, rows affected and insert id
     * @throws QueryException when the line cannot be stored; the write is then undone
     */
    public function audited(WriteStatement $write, \Closure $run, \Closure $what): bool
    {
        if ($this->recorder === null) {
            return $run();
        }
        $this->endFailed();
        $own = !$this->callers;
        if ($own && !parent::begin_transaction()) {
            return false;
        }
        try {
            $ran = $run();
        } catch (\Throwable $e) {
            $this->failed = $own;
            throw $e;
        }
        if (!$ran) {
            $this->failed = $own;

            return false;
        }
        [$bound, $affected, $insertId] = $what();
        $this->recorder->note($write, $bound, $affected, $insertId);
        if ($own) {
            $this->store($this->recorder);
            if (!parent::commit()) {
                return false;
            }
        }
        $this->insertId = $insertId;
        $this->affected = $affected;

        return true;
    }

    /** @throws QueryException after rolling the transaction back */
    private function store(AuditRecorder $recorder): void
    {
        if ($recorder->isEmpty()) {
            return;
        }
        try {
            $records = $recorder->take();
            AuditLog::insert(new Connection($this), $recorder->context(), $records, time());
        } catch (\Throwable $e) {
            if (Connection::isMysqlError($e, 1146, "doesn't exist") && $this->upgradePending()) {
                error_log('p202: the audit log\'s tables are not here until the upgrade is run; '
                    . count($records ?? []) . ' change(s) were made without a line in it');

                return;
            }
            parent::rollback();
            $this->callers = false;
            throw new QueryException('The change was not saved, because its line in the audit log could not be stored: '
                . $e->getMessage(), (int) $e->getCode(), $e);
        }
    }

    private function upgradePending(): bool
    {
        try {
            return SchemaVersion::pendingUpgrade($this, AuditLog::SINCE) !== null;
        } catch (\Throwable) {
            return false;
        }
    }

    private function endFailed(): void
    {
        if ($this->failed) {
            $this->failed = false;
            parent::rollback();
        }
    }

    private function watched(string $sql): ?WriteStatement
    {
        $write = $this->recorder === null ? null : WriteStatement::read($sql);

        return $write !== null && AuditTables::watches(array_keys($write->targets)) ? $write : null;
    }
}
