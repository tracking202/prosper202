<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * A prepared statement of a SteppedMysqli: the stop and the failure come before it is executed.
 *
 * GET_LOCK(?, ?) with a wait is one the server does not end with a lock error: it
 * would block this one PHP thread for its whole timeout while the actor that
 * holds the lock cannot run. So while another connection holds the named
 * lock the statement is not sent, and the actor waits as it does for a row
 * lock (StatementSchedules::waited()), until a release lets it try again.
 * With no wait (0) it answers at once, and is sent as it is.
 */
final class SteppedStatement extends \mysqli_stmt
{
    /** @var list<mixed> the values bound, for the name GET_LOCK asks for */
    private array $bound = [];

    public function __construct(private readonly SteppedMysqli $link, private readonly string $text)
    {
        parent::__construct($link, $text);
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- mysqli's name
    public function bind_param(string $types, mixed &...$vars): bool
    {
        $this->bound = [];
        foreach ($vars as &$var) {
            $this->bound[] = &$var;
        }
        unset($var);

        return parent::bind_param($types, ...$vars);
    }

    public function execute(?array $params = null): bool
    {
        $wait = $params[1] ?? $this->bound[1] ?? 0;
        if (preg_match('/\bGET_LOCK\(\s*\?\s*,\s*\?/i', $this->text) === 1 && is_numeric($wait) && (int) $wait > 0) {
            return $this->link->sending($this->text, function () use ($params): bool {
                $name = (string) ($params[0] ?? $this->bound[0] ?? '');
                while (!$this->link->namedLockFree($name)) {
                    if (!StatementSchedules::waited($this->text)) {
                        throw new \RuntimeException('every actor waits, one of them for the named lock ' . $name);
                    }
                }

                return parent::execute($params);
            }, fn (): int => $this->errno);
        }

        return $this->link->sending($this->text, fn (): bool => parent::execute($params), fn (): int => $this->errno);
    }
}
