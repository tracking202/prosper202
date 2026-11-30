<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * A real connection whose statements are seams for Interleavings: before a
 * statement the test's $seam names (and before a commit, when it names
 * 'COMMIT') the running actor hands control back, and a statement refused
 * for another session's lock marks the schedule blocked. The session waits
 * for no lock (innodb_lock_wait_timeout = 0), so a schedule that would wait
 * is known at once.
 */
final class SteppingMysqli extends \mysqli
{
    /** @var null|\Closure(string): ?string the seam's label for a statement, or null */
    public ?\Closure $seam = null;

    public static function open(string $host, string $user, string $pass, string $name, int $port): self
    {
        $db = new self($host, $user, $pass, $name, $port);
        if ($db->real_query('SET SESSION innodb_lock_wait_timeout = 0') !== true) {
            throw new \RuntimeException('The session could not be told to wait for no lock: ' . $db->error);
        }

        return $db;
    }

    /** The scratch database P202_TEST_DB_* names. */
    public static function scratch(): self
    {
        return self::open(
            (string) getenv('P202_TEST_DB_HOST'),
            (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: ''),
            (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
    }

    public function prepare(string $query): \mysqli_stmt|false
    {
        try {
            return new SteppingStatement($this, $query, $this->seam !== null ? ($this->seam)($query) : null);
        } catch (\mysqli_sql_exception) {
            return false;
        }
    }

    public function query(string $query, int $result_mode = MYSQLI_STORE_RESULT): \mysqli_result|bool
    {
        $label = $this->seam !== null ? ($this->seam)($query) : null;
        if ($label !== null) {
            Interleavings::step($label);
        }
        try {
            $result = parent::query($query, $result_mode);
        } catch (\mysqli_sql_exception $e) {
            self::noteLockWait($e->getCode());
            throw $e;
        }
        if ($result === false) {
            self::noteLockWait($this->errno);
        }

        return $result;
    }

    public function commit(int $flags = 0, ?string $name = null): bool
    {
        $label = $this->seam !== null ? ($this->seam)('COMMIT') : null;
        if ($label !== null) {
            Interleavings::step($label);
        }

        return parent::commit($flags, $name);
    }

    /** 1205: the lock wait ended (at once, here). 1213: the wait would have been a deadlock. */
    public static function noteLockWait(int $errno): void
    {
        if ($errno === 1205 || $errno === 1213) {
            Interleavings::blocked();
        }
    }
}
