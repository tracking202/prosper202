<?php

declare(strict_types=1);

namespace Prosper202\Audit;

/** A prepared write whose every run is noted for the audit log (AuditedMysqli). */
final class AuditedStatement extends \mysqli_stmt
{
    /** @var array<int, mixed> references to what is bound, read when the statement runs */
    private array $bound = [];

    public function __construct(private readonly AuditedMysqli $connection, private readonly WriteStatement $write)
    {
        parent::__construct($connection);
    }

    public function bind_param(string $types, mixed &...$vars): bool
    {
        $this->bound = &$vars;

        return parent::bind_param($types, ...$vars);
    }

    public function execute(?array $params = null): bool
    {
        return $this->connection->audited(
            $this->write,
            fn (): bool => parent::execute($params),
            fn (): array => [array_values($params ?? $this->bound), (int) $this->affected_rows, (int) $this->insert_id]
        );
    }
}
