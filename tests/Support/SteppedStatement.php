<?php

declare(strict_types=1);

namespace Tests\Support;

/** A statement of SteppedMysqli: see there. */
final class SteppedStatement extends \mysqli_stmt
{
    /** Lock wait timeout, and MySQL 8's answer to NOWAIT. */
    private const WOULD_WAIT = [1205, 3572];

    public function __construct(private readonly SteppedMysqli $on, string $sent, private readonly string $sql)
    {
        parent::__construct($on, $sent);
        if ($this->errno !== 0) {
            throw new \RuntimeException('prepare failed: ' . $this->error . ': ' . $sent);
        }
    }

    public function execute(?array $params = null): bool
    {
        $this->on->before($this->sql);
        while (true) {
            try {
                if (parent::execute($params)) {
                    return true;
                }
                $errno = $this->errno;
            } catch (\mysqli_sql_exception $e) {
                if (!in_array($e->getCode(), self::WOULD_WAIT, true)) {
                    throw $e;
                }
                $errno = $e->getCode();
            }
            if (!in_array($errno, self::WOULD_WAIT, true) || \Fiber::getCurrent() === null) {
                return false;
            }
            SteppedMysqli::stop(SteppedMysqli::WAITS);
        }
    }
}
