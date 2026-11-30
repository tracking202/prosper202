<?php

declare(strict_types=1);

namespace Tests\Support;

/** A prepared statement of a SteppedMysqli: the stop and the failure come before it is executed. */
final class SteppedStatement extends \mysqli_stmt
{
    public function __construct(private readonly SteppedMysqli $link, private readonly string $text)
    {
        parent::__construct($link, $text);
    }

    public function execute(?array $params = null): bool
    {
        return $this->link->sending($this->text, fn (): bool => parent::execute($params), fn (): int => $this->errno);
    }
}
