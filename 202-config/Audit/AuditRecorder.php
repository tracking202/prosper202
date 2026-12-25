<?php

declare(strict_types=1);

namespace Prosper202\Audit;

/**
 * The writes one connection has made and not yet logged. AuditedMysqli notes
 * each statement here and stores what is noted before it commits, so a write
 * and its line are committed together or not at all.
 */
final class AuditRecorder
{
    /** Lines one transaction adds for one entity and action before they become one line with a count. */
    private const MOST_IDS = 200;

    /** @var array<string, AuditRecord> */
    private array $pending = [];
    /** @var array<string, int> ids noted per entity and action */
    private array $ids = [];
    /** @var array<string, array{array<string, AuditRecord>, array<string, int>}> what was noted at each savepoint */
    private array $savepoints = [];

    /** @param \Closure(): AuditContext $context */
    public function __construct(private readonly \Closure $context)
    {
    }

    /**
     * @param array<int, mixed> $bound the statement's placeholder values, in order
     */
    public function note(WriteStatement $write, array $bound, int $affected, int $insertId): void
    {
        if ($affected < 1) {
            return;
        }
        $kind = ($this->context)()->kind;
        foreach ($write->targets as $table => $columns) {
            $action = $write->action;
            if ($action === AuditRecord::CREATE && $affected === 2 && $write->oneRow) {
                $action = AuditRecord::UPDATE;
            }
            $watched = AuditTables::entityOf($table, $columns, $action, $kind);
            if ($watched === null) {
                continue;
            }
            $id = $watched['id'] === null ? null : self::placed($write, $watched['id'], $bound);
            if (
                $id === null && $watched['id'] !== null && $insertId > 0 && $write->oneRow
                && !in_array($table, AuditTables::NAMED_BY_PARENT, true)
            ) {
                $id = (string) $insertId;
            }
            if ($id !== null && (AuditTables::COUNTERS[$table] ?? null) === $id) {
                continue;
            }
            $account = $table === '202_users' ? $id : self::placed($write, 'user_id', $bound);
            $this->add(AuditRecord::captured(
                $watched['entity'],
                $id,
                $action,
                $columns,
                $account !== null && ctype_digit($account) ? (int) $account : null,
                $id === null ? $affected : 1
            ));
        }
    }

    public function add(AuditRecord $record): void
    {
        $group = $record->entity . "\0" . $record->action . "\0" . ($record->accountId ?? '');
        if ($record->entityId !== null && ($this->ids[$group] ?? 0) >= self::MOST_IDS) {
            $record = $record->withoutId();
        }
        $key = $group . "\0" . ($record->entityId ?? '') . "\0" . implode(',', $record->details);
        if (isset($this->pending[$key])) {
            $this->pending[$key] = $this->pending[$key]->with($record);

            return;
        }
        $this->pending[$key] = $record;
        if ($record->entityId !== null) {
            $this->ids[$group] = ($this->ids[$group] ?? 0) + 1;
        }
    }

    public function savepoint(string $name): void
    {
        $this->savepoints[$name] = [$this->pending, $this->ids];
    }

    /** Whatever was noted since $name was rolled back with it. */
    public function rolledBackTo(string $name): void
    {
        [$this->pending, $this->ids] = $this->savepoints[$name] ?? [$this->pending, $this->ids];
    }

    public function forget(): void
    {
        $this->pending = [];
        $this->ids = [];
        $this->savepoints = [];
    }

    public function isEmpty(): bool
    {
        return $this->pending === [];
    }

    /**
     * What is noted, and forget it.
     *
     * @return list<AuditRecord>
     */
    public function take(): array
    {
        $records = array_values($this->pending);
        $this->forget();

        return $records;
    }

    public function context(): AuditContext
    {
        return ($this->context)();
    }

    /** @param array<int, mixed> $bound */
    private static function placed(WriteStatement $write, string $column, array $bound): ?string
    {
        if (!array_key_exists($column, $write->placed)) {
            return null;
        }
        $value = $write->placed[$column];
        if (is_int($value)) {
            $value = $bound[$value] ?? null;
        }

        return is_int($value) || is_string($value) ? (string) $value : null;
    }
}
