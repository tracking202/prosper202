<?php

declare(strict_types=1);

namespace Api\V3\Support;

use Prosper202\Audit\AuditRecord;

/**
 * The audit log's line for a write kept in a file (ServerStateStore), which
 * no database transaction can hold. The line goes first: without it the
 * write is not made. A write that then fails, or finds nothing to do, gets a
 * second line saying so.
 */
trait AuditsFileWrites
{
    /** @var (\Closure(AuditRecord): void)|null null where nobody signed in asks: a command, a test of the controller alone */
    private ?\Closure $audit = null;

    /** @param \Closure(AuditRecord): void $audit */
    public function auditedBy(\Closure $audit): static
    {
        $this->audit = $audit;

        return $this;
    }

    /** A line alone: for an act with effects of its own, which a failure part way does not undo. */
    private function auditLine(string $entity, string $id, string $action): void
    {
        if ($this->audit !== null) {
            ($this->audit)(AuditRecord::of($entity, $id, $action));
        }
    }

    /**
     * @template T
     * @param callable(): T $write null when it changed nothing
     * @return T
     */
    private function audited(string $entity, string $id, string $action, callable $write): mixed
    {
        if ($this->audit === null) {
            return $write();
        }
        ($this->audit)(AuditRecord::of($entity, $id, $action));
        $done = null;
        try {
            return $done = $write();
        } finally {
            if ($done === null) {
                ($this->audit)(AuditRecord::of($entity, $id, $action, [], ['status' => 'not_made']));
            }
        }
    }
}
