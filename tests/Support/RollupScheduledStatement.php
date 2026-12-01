<?php

declare(strict_types=1);

namespace Tests\Support;

/** A prepared statement of a RollupScheduledMysqli: the actor stops before it is executed. */
final class RollupScheduledStatement extends \mysqli_stmt
{
    public function __construct(private readonly RollupScheduledMysqli $link, private readonly string $text)
    {
        parent::__construct($link, $text);
    }

    public function execute(?array $params = null): bool
    {
        return $this->link->sending($this->text, fn (): bool => parent::execute($params), fn (): int => $this->errno);
    }
}
