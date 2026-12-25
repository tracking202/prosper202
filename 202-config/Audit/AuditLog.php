<?php

declare(strict_types=1);

namespace Prosper202\Audit;

use Prosper202\Database\Connection;

/**
 * The append-only log of what people, keys and the system changed.
 *
 * A line is stored in the transaction of the write it is about, with a
 * commitment to everything in it. seal() then puts each commitment in a hash
 * chain, in the order they were committed; an exported entry carries its
 * place, so changing, removing or inserting one later shows (verify()).
 *
 * Lines and chain entries are only ever inserted. The one thing that removes
 * lines is AuditRetention, by a setting an administrator turns on, and it
 * leaves the chain whole.
 */
final class AuditLog
{
    /** The version whose upgrade makes the log's tables. */
    public const SINCE = '1.9.83';

    public const STATE = 1;
    private const BATCH = 500;
    private const INSERT_ROWS = 100;
    /** Read again behind the last seal for lines committed late, and further once a day. */
    private const OVERLAP = 3600;
    private const SWEEP = 3 * 86400;

    public const MAX_LIMIT = 500;

    /** Exact filters of entries(): name => [column, bind type]. */
    private const FILTERS = [
        'entity' => ['l.entity', 's'],
        'entity_id' => ['l.entity_id', 's'],
        'action' => ['l.action', 's'],
        'surface' => ['l.surface', 's'],
        'actor_user_id' => ['l.actor_user_id', 'i'],
    ];

    public function __construct(private readonly Connection $conn)
    {
    }

    /**
     * Log something no watched statement writes: a request answered, a file
     * written, an act on another system. Inside a transaction on this
     * connection it commits or rolls back with it. A failure throws, and the
     * caller must not go on as if it was logged.
     */
    public function append(AuditContext $who, AuditRecord $what, ?int $now = null): void
    {
        self::insert($this->conn, $who, [$what], $now ?? time());
    }

    /**
     * @internal for AuditedMysqli, whose own lines go in the open transaction
     * @param list<AuditRecord> $records
     */
    public static function insert(Connection $conn, AuditContext $who, array $records, int $now): void
    {
        foreach (array_chunk($records, self::INSERT_ROWS) as $chunk) {
            $values = [];
            foreach ($chunk as $record) {
                $row = [
                    'nonce' => random_bytes(16),
                    'user_id' => $record->accountId ?? $who->accountId,
                    'actor_kind' => $who->kind,
                    'actor_user_id' => $who->userId,
                    'actor_ref' => $who->ref,
                    'surface' => $who->surface,
                    'operation' => mb_strcut($who->operation, 0, 191, 'UTF-8'),
                    'entity' => $record->entity,
                    'entity_id' => $record->entityId,
                    'action' => $record->action,
                    'fields' => json_encode($record->fields, JSON_THROW_ON_ERROR),
                    'details' => json_encode((object) $record->details, JSON_THROW_ON_ERROR),
                    'row_count' => $record->rows,
                    'created_at' => $now,
                ];
                array_push($values, ...array_values($row), ...[self::commitment($row)]);
            }
            $stmt = $conn->prepareWrite(
                'INSERT INTO 202_audit_log (nonce, user_id, actor_kind, actor_user_id, actor_ref, surface, operation,'
                . ' entity, entity_id, action, fields, details, row_count, created_at, commitment) VALUES '
                . implode(', ', array_fill(0, count($chunk), '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'))
            );
            $conn->bind($stmt, str_repeat('sisissssssssiis', count($chunk)), $values);
            $conn->executeUpdate($stmt);
        }
    }

    /** @param array<string, mixed> $row a line as it is stored */
    public static function commitment(array $row): string
    {
        $fields = [];
        foreach (
            ['nonce', 'user_id', 'actor_kind', 'actor_user_id', 'actor_ref', 'surface', 'operation', 'entity',
            'entity_id', 'action', 'fields', 'details', 'row_count', 'created_at'] as $name
        ) {
            $fields[] = (string) $row[$name];
        }

        return AuditHash::of(AuditHash::RECORD, ...$fields);
    }

    /**
     * Put every line committed since the last run in the chain, until
     * $deadline. Two at once add one after the other: each holds the state
     * row from before its first read.
     *
     * @param (callable(): int)|null $clock
     * @return array{sealed: int, complete: bool}
     */
    public function seal(int $deadline, ?callable $clock = null): array
    {
        $clock ??= time(...);
        $sealed = 0;
        do {
            $added = $this->sealBatch($clock());
            $sealed += $added;
        } while ($added === self::BATCH && $clock() < $deadline);

        return ['sealed' => $sealed, 'complete' => $added < self::BATCH];
    }

    private function sealBatch(int $now): int
    {
        return $this->conn->transaction(function () use ($now): int {
            $state = $this->lockedState();
            $sweep = $now - (int) $state['swept_at'] >= 86400;
            $from = (int) $state['sealed_through'];
            if ($sweep) {
                $stmt = $this->conn->prepareWrite('SELECT MIN(audit_id) AS n FROM 202_audit_log WHERE created_at >= ?');
                $this->conn->bind($stmt, 'i', [$now - self::SWEEP]);
                $from = min($from, max(0, (int) ($this->conn->fetchOne($stmt)['n'] ?? 0) - 1));
            }
            // A line taken here gets an entry, so the next batch does not find it again.
            $stmt = $this->conn->prepareWrite(
                'SELECT l.audit_id, l.user_id, l.commitment FROM 202_audit_log l LEFT JOIN 202_audit_chain c ON c.audit_id = l.audit_id'
                . ' WHERE l.audit_id > ? AND c.audit_id IS NULL ORDER BY l.audit_id LIMIT ' . self::BATCH
            );
            $this->conn->bind($stmt, 'i', [$from]);
            $rows = $this->conn->fetchAll($stmt);
            $seq = (int) $state['seq'];
            $head = (string) $state['head'];
            $values = [];
            foreach ($rows as $row) {
                $head = AuditHash::entry(++$seq, (int) $row['audit_id'], (int) $row['user_id'], $now, (string) $row['commitment'], $head);
                array_push($values, $seq, (int) $row['audit_id'], (int) $row['user_id'], $now, (string) $row['commitment'], $head);
            }
            if ($rows !== []) {
                $stmt = $this->conn->prepareWrite(
                    'INSERT INTO 202_audit_chain (seq, audit_id, user_id, sealed_at, commitment, entry_hash) VALUES '
                    . implode(', ', array_fill(0, count($rows), '(?, ?, ?, ?, ?, ?)'))
                );
                $this->conn->bind($stmt, str_repeat('iiiiss', count($rows)), $values);
                $this->conn->executeUpdate($stmt);
            }
            $whole = count($rows) < self::BATCH;
            // Ids are not committed in order, so the place moves only to lines an hour old.
            $through = (int) $state['sealed_through'];
            if ($whole) {
                $stmt = $this->conn->prepareWrite('SELECT MAX(audit_id) AS n FROM 202_audit_log WHERE audit_id > ? AND created_at < ?');
                $this->conn->bind($stmt, 'ii', [$through, $now - self::OVERLAP]);
                $through = max($through, (int) ($this->conn->fetchOne($stmt)['n'] ?? 0));
            }
            if ($rows !== [] || $through !== (int) $state['sealed_through'] || ($whole && $sweep)) {
                $stmt = $this->conn->prepareWrite(
                    'INSERT INTO 202_audit_state (state_id, seq, head, sealed_through, swept_at) VALUES (?, ?, ?, ?, ?)'
                    . ' ON DUPLICATE KEY UPDATE seq = VALUES(seq), head = VALUES(head),'
                    . ' sealed_through = VALUES(sealed_through), swept_at = VALUES(swept_at)'
                );
                $this->conn->bind($stmt, 'iisii', [
                    self::STATE, $seq, $head, $through, $whole && $sweep ? $now : (int) $state['swept_at'],
                ]);
                $this->conn->executeUpdate($stmt);
            }

            return count($rows);
        });
    }

    /**
     * Entries in the chain's order, which is the order they were committed.
     *
     * @param int|null $userId the account, or null for every account's and the install's own
     * @param array<string, int|string> $filters of FILTERS, and time_from / time_to (Unix times, both included)
     * @return list<array<string, mixed>>
     */
    public function entries(?int $userId, array $filters, int $cursor, bool $oldestFirst, int $limit): array
    {
        $where = [];
        $types = '';
        $values = [];
        $add = static function (string $condition, string $type, int|string $value) use (&$where, &$types, &$values): void {
            $where[] = $condition;
            $types .= $type;
            $values[] = $value;
        };
        if ($userId !== null) {
            $add('c.user_id = ?', 'i', $userId);
        }
        if ($cursor > 0) {
            $add($oldestFirst ? 'c.seq > ?' : 'c.seq < ?', 'i', $cursor);
        }
        foreach ($filters as $name => $value) {
            if ($name === 'time_from' || $name === 'time_to') {
                $add($name === 'time_from' ? 'l.created_at >= ?' : 'l.created_at <= ?', 'i', (int) $value);
                continue;
            }
            [$column, $type] = self::FILTERS[$name] ?? throw new \InvalidArgumentException('"' . $name . '" is not an audit filter');
            $add($column . ' = ?', $type, $value);
        }
        $order = $oldestFirst ? 'ASC' : 'DESC';
        $stmt = $this->conn->prepareWrite(
            'SELECT c.seq, c.sealed_at, c.entry_hash, l.* FROM 202_audit_chain c INNER JOIN 202_audit_log l ON l.audit_id = c.audit_id AND l.user_id = c.user_id'
            . ' WHERE ' . implode(' AND ', ['1 = 1', ...$where]) . ' ORDER BY c.seq ' . $order . ' LIMIT ?'
        );
        $this->conn->bind($stmt, $types . 'i', [...$values, $limit]);

        return array_map(self::shown(...), $this->conn->fetchAll($stmt));
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function shown(array $row): array
    {
        return [
            'seq' => (int) $row['seq'],
            'audit_id' => (int) $row['audit_id'],
            'user_id' => (int) $row['user_id'],
            'created_at' => (int) $row['created_at'],
            'actor' => [
                'kind' => (string) $row['actor_kind'],
                'user_id' => (int) $row['actor_user_id'] === 0 ? null : (int) $row['actor_user_id'],
                'ref' => (string) $row['actor_ref'] === '' ? null : (string) $row['actor_ref'],
            ],
            'surface' => (string) $row['surface'],
            'operation' => (string) $row['operation'],
            'entity' => (string) $row['entity'],
            'entity_id' => $row['entity_id'] === null ? null : (string) $row['entity_id'],
            'action' => (string) $row['action'],
            'fields' => json_decode((string) $row['fields'], true, 8, JSON_THROW_ON_ERROR),
            'details' => (object) json_decode((string) $row['details'], true, 8, JSON_THROW_ON_ERROR),
            'rows' => (int) $row['row_count'],
            'sealed_at' => (int) $row['sealed_at'],
            'nonce' => bin2hex((string) $row['nonce']),
            'commitment' => bin2hex((string) $row['commitment']),
            'entry_hash' => bin2hex((string) $row['entry_hash']),
        ];
    }

    /**
     * Walk the whole chain and every line still kept. A line that is gone is
     * a problem unless a line still here says retention removed it.
     *
     * @return array{intact: bool, entries: int, head: string, records: int, removed: int, unsealed: int, problems: list<string>}
     */
    public function verify(): array
    {
        // The state first: entries added while this reads are past it and are not missed.
        $state = $this->state();
        $end = (int) $state['seq'];
        $seq = 0;
        $head = AuditHash::GENESIS;
        $records = 0;
        $removed = 0;
        $problems = [];
        $gone = ['seq' => 0, 'sealed_at' => -1];
        $removedBefore = 0;
        do {
            $stmt = $this->conn->prepareWrite(
                'SELECT c.seq, c.audit_id AS sealed_id, c.user_id AS sealed_user, c.sealed_at, c.commitment AS sealed, c.entry_hash, l.*'
                . ' FROM 202_audit_chain c LEFT JOIN 202_audit_log l ON l.audit_id = c.audit_id'
                . ' WHERE c.seq > ? AND c.seq <= ? ORDER BY c.seq LIMIT ' . self::BATCH
            );
            $this->conn->bind($stmt, 'ii', [$seq, $end]);
            $rows = $this->conn->fetchAll($stmt);
            foreach ($rows as $row) {
                if ((int) $row['seq'] !== $seq + 1) {
                    $problems[] = 'entry ' . ($seq + 1) . ' is missing: entry ' . $row['seq'] . ' comes after entry ' . $seq;
                } elseif (
                    !hash_equals(
                        AuditHash::entry($seq + 1, (int) $row['sealed_id'], (int) $row['sealed_user'], (int) $row['sealed_at'], (string) $row['sealed'], $head),
                        (string) $row['entry_hash']
                    )
                ) {
                    $problems[] = 'entry ' . $row['seq'] . ' was changed after it was sealed, or the entry before it was';
                } else {
                    $seq = (int) $row['seq'];
                    $head = (string) $row['entry_hash'];
                    if ($row['audit_id'] === null) {
                        $removed++;
                        if ((int) $row['sealed_at'] > $gone['sealed_at']) {
                            $gone = ['seq' => $seq, 'sealed_at' => (int) $row['sealed_at']];
                        }
                    } elseif ((int) $row['user_id'] !== (int) $row['sealed_user'] || !hash_equals((string) $row['sealed'], self::commitment($row))) {
                        $problems[] = 'the line of entry ' . $seq . ' was changed after it was sealed';
                    } else {
                        $records++;
                        if ($row['entity'] === AuditRetention::ENTITY && $row['action'] === AuditRetention::REMOVE) {
                            $details = json_decode((string) $row['details'], true, 8, JSON_THROW_ON_ERROR);
                            $removedBefore = max($removedBefore, (int) ($details['removed_before'] ?? 0));
                        }
                    }
                    continue;
                }
                break 2;
            }
        } while ($rows !== [] && count($problems) < 100);
        if ($gone['sealed_at'] >= $removedBefore) {
            $problems[] = 'the line of entry ' . $gone['seq'] . ' is gone, and retention did not remove it';
        }
        if ($problems === [] && ($seq !== $end || !hash_equals((string) $state['head'], $head))) {
            $problems[] = 'the chain ends at entry ' . $seq . ', not at entry ' . $end . ' as recorded';
        }

        return [
            'intact' => $problems === [], 'entries' => $seq, 'head' => bin2hex($head), 'records' => $records,
            'removed' => $removed, 'unsealed' => $this->unsealed(), 'problems' => $problems,
        ];
    }

    /** The hash of one entry, or null when the chain has none by that number: what a copy exported earlier is held to. */
    public function hashOf(int $seq): ?string
    {
        $stmt = $this->conn->prepareWrite('SELECT entry_hash FROM 202_audit_chain WHERE seq = ?');
        $this->conn->bind($stmt, 'i', [$seq]);
        $row = $this->conn->fetchOne($stmt);

        return $row === null ? null : bin2hex((string) $row['entry_hash']);
    }

    /** @return array{seq: int, head: string, retention_days: int, sealed_through: int, swept_at: int} */
    public function state(): array
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT seq, head, retention_days, sealed_through, swept_at FROM 202_audit_state WHERE state_id = ?'
        );
        $this->conn->bind($stmt, 'i', [self::STATE]);

        return self::typed($this->conn->fetchOne($stmt));
    }

    /** @internal for AuditRetention */
    public function saveRetention(int $days): void
    {
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO 202_audit_state (state_id, head, retention_days) VALUES (?, ?, ?)'
            . ' ON DUPLICATE KEY UPDATE retention_days = VALUES(retention_days)'
        );
        $this->conn->bind($stmt, 'isi', [self::STATE, AuditHash::GENESIS, $days]);
        $this->conn->executeUpdate($stmt);
    }

    /** @return array{seq: int, head: string, retention_days: int, sealed_through: int, swept_at: int} */
    private function lockedState(): array
    {
        // Before the read: FOR UPDATE on a row that is not there yet locks only its gap,
        // which two first runs share until each waits for the other to insert.
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO 202_audit_state (state_id, head) VALUES (?, ?) ON DUPLICATE KEY UPDATE state_id = state_id'
        );
        $this->conn->bind($stmt, 'is', [self::STATE, AuditHash::GENESIS]);
        $this->conn->executeUpdate($stmt);
        $stmt = $this->conn->prepareWrite(
            'SELECT seq, head, retention_days, sealed_through, swept_at FROM 202_audit_state WHERE state_id = ? FOR UPDATE'
        );
        $this->conn->bind($stmt, 'i', [self::STATE]);
        $row = $this->conn->fetchOne($stmt) ?? throw new \RuntimeException('The audit log\'s state row was not stored');

        return self::typed($row);
    }

    /**
     * @param array<string, mixed>|null $row
     * @return array{seq: int, head: string, retention_days: int, sealed_through: int, swept_at: int}
     */
    private static function typed(?array $row): array
    {
        return [
            'seq' => (int) ($row['seq'] ?? 0),
            'head' => (string) ($row['head'] ?? AuditHash::GENESIS),
            'retention_days' => (int) ($row['retention_days'] ?? 0),
            'sealed_through' => (int) ($row['sealed_through'] ?? 0),
            'swept_at' => (int) ($row['swept_at'] ?? 0),
        ];
    }

    private function unsealed(): int
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT COUNT(*) AS n FROM 202_audit_log l LEFT JOIN 202_audit_chain c ON c.audit_id = l.audit_id WHERE c.audit_id IS NULL'
        );

        return (int) ($this->conn->fetchOne($stmt)['n'] ?? 0);
    }
}
