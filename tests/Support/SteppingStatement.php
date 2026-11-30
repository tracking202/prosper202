<?php

declare(strict_types=1);

namespace Tests\Support;

/** A statement of SteppingMysqli: a seam before it runs, and a lock wait noted when it is refused. */
final class SteppingStatement extends \mysqli_stmt
{
    public function __construct(\mysqli $db, string $query, private readonly ?string $label)
    {
        parent::__construct($db, $query);
    }

    public function execute(?array $params = null): bool
    {
        if ($this->label !== null) {
            Interleavings::step($this->label);
        }
        try {
            $ok = parent::execute($params);
        } catch (\mysqli_sql_exception $e) {
            SteppingMysqli::noteLockWait($e->getCode());
            throw $e;
        }
        if (!$ok) {
            SteppingMysqli::noteLockWait($this->errno);
        }

        return $ok;
    }

    /** A locking read is refused here, not at execute(). */
    public function get_result(): \mysqli_result|false
    {
        try {
            $result = parent::get_result();
        } catch (\mysqli_sql_exception $e) {
            SteppingMysqli::noteLockWait($e->getCode());
            throw $e;
        }
        if ($result === false) {
            SteppingMysqli::noteLockWait($this->errno);
        }

        return $result;
    }
}
