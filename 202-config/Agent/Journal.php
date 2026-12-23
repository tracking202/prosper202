<?php

declare(strict_types=1);

namespace Prosper202\Agent;

use Prosper202\Database\Connection;

/**
 * What agents proposed, changed and tried on an account, and what came of
 * it, for the next one to look up.
 *
 * Revenue is provisional when it is written. A sale can still be reversed,
 * so it is confirmed at the earliest CONFIRM_FROM days after the entry's
 * date and is overdue for it after CONFIRM_BY.
 */
final class Journal
{
    /** Each kind's statuses; the first is what a new entry has. */
    public const STATUSES = [
        'proposal' => ['proposed', 'accepted', 'rejected', 'withdrawn'],
        'applied_change' => ['applied', 'reverted'],
        'experiment' => ['running', 'completed', 'stopped'],
        'note' => ['noted'],
    ];
    public const PROVISIONAL = 'provisional';
    public const CONFIRMED = 'confirmed';
    public const CONFIRM_FROM = 30;
    public const CONFIRM_BY = 60;
    /** What an entry holds that its writer sends, with each column's bind type. */
    public const FIELDS = [
        'status' => 's', 'title' => 's', 'body' => 's', 'agent' => 's', 'subject_type' => 's', 'subject_id' => 's',
        'related_id' => 'i', 'tags' => 's', 'hypothesis' => 's', 'metric' => 's', 'expected' => 's', 'horizon_days' => 'i',
        'outcome' => 's', 'revenue' => 's', 'currency' => 's', 'revenue_state' => 's', 'occurred_at' => 'i',
    ];
    private const JSON = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
    /** Where a keyword is looked for. */
    private const SEARCHED = ['title', 'body', 'hypothesis', 'expected', 'outcome', 'metric', 'tags', 'agent', 'subject_type', 'subject_id'];

    public function __construct(private readonly Connection $conn)
    {
    }

    /** @param array<string, int|string|null> $fields by column (FIELDS), tags as JSON */
    public function add(int $userId, string $kind, array $fields, int $now): int
    {
        $columns = array_keys($fields);
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO 202_agent_journal (user_id, kind, created_at, updated_at, ' . implode(', ', $columns) . ') VALUES (?, ?, ?, ?'
            . str_repeat(', ?', count($columns)) . ')'
        );
        $this->conn->bind($stmt, 'isii' . self::types($columns), [$userId, $kind, $now, $now, ...array_values($fields)]);

        return $this->conn->executeInsert($stmt);
    }

    /** @param non-empty-array<string, int|string|null> $fields */
    public function change(int $userId, int $id, array $fields, int $now): void
    {
        $columns = array_keys($fields);
        $stmt = $this->conn->prepareWrite(
            'UPDATE 202_agent_journal SET updated_at = ?, ' . implode(', ', array_map(static fn (string $c): string => $c . ' = ?', $columns))
            . ' WHERE entry_id = ? AND user_id = ?'
        );
        $this->conn->bind($stmt, 'i' . self::types($columns) . 'ii', [$now, ...array_values($fields), $id, $userId]);
        $this->conn->executeUpdate($stmt);
    }

    public function delete(int $userId, int $id): bool
    {
        $stmt = $this->conn->prepareWrite('DELETE FROM 202_agent_journal WHERE entry_id = ? AND user_id = ?');
        $this->conn->bind($stmt, 'ii', [$id, $userId]);

        return $this->conn->executeUpdate($stmt) === 1;
    }

    /** @return array<string, mixed>|null */
    public function find(int $userId, int $id): ?array
    {
        $stmt = $this->conn->prepareWrite('SELECT * FROM 202_agent_journal WHERE entry_id = ? AND user_id = ?');
        $this->conn->bind($stmt, 'ii', [$id, $userId]);
        $row = $this->conn->fetchOne($stmt);

        return $row === null ? null : self::entry($row);
    }

    /**
     * The entries that match every filter given, the latest first.
     *
     * @param array{kind?: string, status?: string, subject_type?: string, subject_id?: string, agent?: string, revenue_state?: string,
     *     from?: int, to?: int, confirm_due?: int, tag?: string, words?: list<string>} $filter confirm_due is the time it is asked at
     * @return list<array<string, mixed>>
     */
    public function search(int $userId, array $filter, int $limit, int $offset): array
    {
        $where = ['user_id = ?'];
        $types = 'i';
        $values = [$userId];
        $add = static function (string $condition, string $type, int|string ...$bound) use (&$where, &$types, &$values): void {
            $where[] = $condition;
            $types .= str_repeat($type, count($bound));
            array_push($values, ...$bound);
        };
        foreach (['kind', 'status', 'subject_type', 'subject_id', 'agent', 'revenue_state'] as $column) {
            if (isset($filter[$column])) {
                $add($column . ' = ?', 's', $filter[$column]);
            }
        }
        if (isset($filter['from'])) {
            $add('occurred_at >= ?', 'i', $filter['from']);
        }
        if (isset($filter['to'])) {
            $add('occurred_at <= ?', 'i', $filter['to']);
        }
        if (isset($filter['confirm_due'])) {
            $add("revenue_state = '" . self::PROVISIONAL . "' AND occurred_at <= ?", 'i', $filter['confirm_due'] - self::CONFIRM_FROM * 86400);
        }
        if (isset($filter['tag'])) {
            $add('tags LIKE ?', 's', self::like((string) json_encode($filter['tag'], self::JSON)));
        }
        foreach ($filter['words'] ?? [] as $word) {
            $add(
                '(' . implode(' OR ', array_map(static fn (string $c): string => $c . ' LIKE ?', self::SEARCHED)) . ')',
                's',
                ...array_fill(0, count(self::SEARCHED), self::like($word))
            );
        }
        $stmt = $this->conn->prepareRead(
            'SELECT * FROM 202_agent_journal WHERE ' . implode(' AND ', $where) . ' ORDER BY occurred_at DESC, entry_id DESC LIMIT ? OFFSET ?'
        );
        $this->conn->bind($stmt, $types . 'ii', [...$values, $limit, $offset]);

        return array_map(self::entry(...), $this->conn->fetchAll($stmt));
    }

    /** @return list<array<string, mixed>> the entries after $afterId, in the order they were written */
    public function export(int $userId, int $afterId, int $limit): array
    {
        $stmt = $this->conn->prepareRead('SELECT * FROM 202_agent_journal WHERE user_id = ? AND entry_id > ? ORDER BY entry_id LIMIT ?');
        $this->conn->bind($stmt, 'iii', [$userId, $afterId, $limit]);

        return array_map(self::entry(...), $this->conn->fetchAll($stmt));
    }

    /** @param list<string> $tags */
    public static function tags(array $tags): string
    {
        return json_encode($tags, self::JSON);
    }

    private static function like(string $text): string
    {
        return '%' . addcslashes($text, '%_\\') . '%';
    }

    /** @param list<string> $columns */
    private static function types(array $columns): string
    {
        return implode('', array_map(static fn (string $column): string => self::FIELDS[$column], $columns));
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function entry(array $row): array
    {
        $at = (int) $row['occurred_at'];
        $horizon = $row['horizon_days'] === null ? null : (int) $row['horizon_days'];
        $entry = ['id' => (int) $row['entry_id'], 'kind' => (string) $row['kind']];
        foreach (array_keys(self::FIELDS) as $field) {
            $entry[$field] = $row[$field] === null ? null : match ($field) {
                'related_id', 'horizon_days', 'occurred_at' => (int) $row[$field],
                'revenue' => (float) $row[$field],
                'tags' => json_decode((string) $row[$field], true, 2, JSON_THROW_ON_ERROR),
                default => (string) $row[$field],
            };
        }

        return $entry + [
            'ends_at' => $horizon === null ? null : $at + $horizon * 86400,
            'confirm_from' => $row['revenue_state'] === self::PROVISIONAL ? $at + self::CONFIRM_FROM * 86400 : null,
            'confirm_by' => $row['revenue_state'] === self::PROVISIONAL ? $at + self::CONFIRM_BY * 86400 : null,
            'created_at' => (int) $row['created_at'],
            'updated_at' => (int) $row['updated_at'],
        ];
    }
}
