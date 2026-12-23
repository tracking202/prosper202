<?php

declare(strict_types=1);

namespace Prosper202\Audit;

/**
 * One line of the audit log: what was written, by its names. It holds no
 * value anybody typed. What may be in it is a list of what is allowed, so a
 * new column or a new caller cannot put a secret or a person's data here.
 */
final class AuditRecord
{
    public const CREATE = 'create';
    public const UPDATE = 'update';
    public const DELETE = 'delete';

    /** A field name is a column of ours; these are kept, in order, and no more. */
    private const MAX_FIELDS = 100;

    /**
     * The extra facts a record may carry, each with the only form it may
     * take: identifiers and numbers this code made, and words from a list.
     */
    private const DETAILS = [
        'rows' => '/\A\d{1,12}\z/',
        'staged_change_id' => '/\A[A-Za-z0-9_-]{1,64}\z/',
        'job_id' => '/\A[A-Za-z0-9_-]{1,64}\z/',
        'request_id' => '/\A[A-Za-z0-9_-]{1,64}\z/',
        'request_type' => '/\A[a-z_]{1,32}\z/',
        'status' => '/\A[a-z_]{1,32}\z/',
        'legal_basis' => '/\A[a-z_]{1,32}\z/',
        'subject_ref' => '/\A[a-z_]{1,16}:[0-9a-f]{16}\z/',
        'tables' => '/\A\d{1,4}\z/',
        'retention_days' => '/\A\d{1,6}\z/',
        'removed_before' => '/\A\d{1,12}\z/',
        'from_version' => '/\A[0-9.]{1,16}\z/',
        'to_version' => '/\A[0-9.]{1,16}\z/',
    ];

    /**
     * @param list<string> $fields
     * @param array<string, string> $details
     */
    private function __construct(
        public readonly string $entity,
        public readonly ?string $entityId,
        public readonly string $action,
        public readonly array $fields,
        public readonly array $details,
        public readonly ?int $accountId,
        public readonly int $rows
    ) {
    }

    /**
     * A record a caller writes itself. Refuses what a record may not hold,
     * naming the part, before anything is written.
     *
     * @param string $action a short word of lower-case letters and underscores
     * @param list<string> $fields the names of the fields written, never their values
     * @param array<string, int|string> $details from DETAILS
     * @param int|null $accountId whose record it is; null for the writer's own account
     */
    public static function of(
        string $entity,
        int|string|null $entityId,
        string $action,
        array $fields = [],
        array $details = [],
        ?int $accountId = null
    ): self {
        if (!in_array($entity, AuditTables::entities(), true)) {
            throw new \InvalidArgumentException('"' . $entity . '" is not an entity of the audit log: list it in AuditTables::NAMED_BY_CALLERS');
        }
        if (preg_match('/\A[a-z_]{1,16}\z/', $action) !== 1) {
            throw new \InvalidArgumentException('An audit action is one short word');
        }
        if ($entityId !== null && preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', (string) $entityId) !== 1) {
            throw new \InvalidArgumentException('An audit entity id is an identifier, not text');
        }
        if (self::names($fields) !== self::sorted($fields)) {
            throw new \InvalidArgumentException('An audit record holds field names, not values');
        }
        $kept = [];
        foreach ($details as $name => $value) {
            if (!isset(self::DETAILS[$name])) {
                throw new \InvalidArgumentException('"' . $name . '" is not a detail an audit record may hold');
            }
            if (preg_match(self::DETAILS[$name], (string) $value) !== 1) {
                throw new \InvalidArgumentException('The audit detail "' . $name . '" is not in the form it may take');
            }
            $kept[$name] = (string) $value;
        }
        ksort($kept);

        return new self($entity, $entityId === null ? null : (string) $entityId, $action, self::names($fields), $kept, $accountId, (int) ($kept['rows'] ?? 1));
    }

    /**
     * A record read off a statement: what does not have the right form is left out.
     *
     * @param list<string> $fields
     */
    public static function captured(string $entity, ?string $entityId, string $action, array $fields, ?int $accountId, int $rows): self
    {
        return new self(
            preg_match('/\A[a-z0-9-]{1,64}\z/', $entity) === 1 ? $entity : 'unknown',
            $entityId !== null && preg_match('/\A\d{1,20}\z/', $entityId) === 1 ? $entityId : null,
            $action,
            self::names($fields),
            [],
            $accountId,
            max(1, $rows)
        );
    }

    /** This and $other as one: the same thing written twice in one transaction. */
    public function with(self $other): self
    {
        return new self(
            $this->entity,
            $this->entityId,
            $this->action,
            self::names([...$this->fields, ...$other->fields]),
            $this->details,
            $this->accountId,
            $this->rows + ($this->entityId === null ? $other->rows : 0)
        );
    }

    /** This without its id: one line for a write of many rows. */
    public function withoutId(): self
    {
        return new self($this->entity, null, $this->action, $this->fields, $this->details, $this->accountId, $this->rows);
    }

    /**
     * @param array<array-key, mixed> $fields
     * @return list<string>
     */
    private static function names(array $fields): array
    {
        return array_slice(self::sorted(array_filter(
            $fields,
            static fn (mixed $name): bool => is_string($name) && preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $name) === 1
        )), 0, self::MAX_FIELDS);
    }

    /**
     * @param array<array-key, mixed> $fields
     * @return list<mixed>
     */
    private static function sorted(array $fields): array
    {
        $fields = array_values(array_unique($fields));
        sort($fields);

        return $fields;
    }
}
