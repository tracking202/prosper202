<?php

declare(strict_types=1);

namespace Prosper202\Audit;

use Prosper202\Database\Connection;

/**
 * The one thing that removes lines from the audit log: those older than an
 * administrator's setting. Off (0) keeps them for ever, and is the default.
 *
 * Only lines are removed. Their entries in the chain stay, and hold nothing
 * but a hash, so what is left still verifies; and the removal is itself a
 * line, stored before the first one goes.
 */
final class AuditRetention
{
    public const ENTITY = 'audit-log';
    public const REMOVE = 'remove';
    public const MIN_DAYS = 30;
    public const MAX_DAYS = 36500;
    private const BATCH = 2000;

    public function __construct(private readonly Connection $conn)
    {
    }

    /** @param int $days 0 to keep every line, or MIN_DAYS to MAX_DAYS */
    public function setDays(int $days, AuditContext $who, ?int $now = null): void
    {
        if ($days !== 0 && ($days < self::MIN_DAYS || $days > self::MAX_DAYS)) {
            throw new \InvalidArgumentException('Audit lines are kept for ever (0), or for ' . self::MIN_DAYS . ' to ' . self::MAX_DAYS . ' days');
        }
        $log = new AuditLog($this->conn);
        $this->conn->transaction(function () use ($log, $days, $who, $now): void {
            $log->saveState('retention_days = ?', 'i', [$days]);
            $log->record($who, AuditRecord::of(
                self::ENTITY,
                null,
                AuditRecord::UPDATE,
                ['retention_days'],
                ['retention_days' => $days],
                0
            ), $now);
        });
    }

    /**
     * Remove what the setting no longer keeps, until $deadline. A line not
     * yet in the chain is never removed.
     *
     * @param (callable(): int)|null $clock
     * @return int the lines removed
     */
    public function run(int $deadline, ?callable $clock = null): int
    {
        $clock ??= time(...);
        $log = new AuditLog($this->conn);
        $days = $log->state()['retention_days'];
        if ($days < self::MIN_DAYS) {
            return 0;
        }
        $cutoff = $clock() - $days * 86400;
        $stmt = $this->conn->prepareWrite(
            'SELECT COUNT(*) AS n FROM 202_audit_log l INNER JOIN 202_audit_chain c ON c.audit_id = l.audit_id AND c.user_id = l.user_id WHERE c.sealed_at < ? AND l.created_at < ?'
        );
        $this->conn->bind($stmt, 'ii', [$cutoff, $cutoff]);
        $due = (int) ($this->conn->fetchOne($stmt)['n'] ?? 0);
        if ($due === 0) {
            return 0;
        }
        $log->record(
            AuditContext::system('audit retention'),
            AuditRecord::of(self::ENTITY, null, self::REMOVE, [], ['removed_before' => $cutoff, 'retention_days' => $days, 'rows' => $due], 0),
            $clock()
        );
        $removed = 0;
        do {
            // Taken by the chain's own index; a line removed is out of the next batch.
            $stmt = $this->conn->prepareWrite(
                'SELECT l.audit_id, l.user_id FROM 202_audit_log l INNER JOIN 202_audit_chain c ON c.audit_id = l.audit_id AND c.user_id = l.user_id'
                . ' WHERE c.sealed_at < ? AND l.created_at < ? ORDER BY l.audit_id LIMIT ' . self::BATCH
            );
            $this->conn->bind($stmt, 'ii', [$cutoff, $cutoff]);
            $rows = $this->conn->fetchAll($stmt);
            $accounts = [];
            foreach ($rows as $row) {
                $accounts[(int) $row['user_id']][] = (int) $row['audit_id'];
            }
            foreach ($accounts as $account => $ids) {
                $stmt = $this->conn->prepareWrite(
                    'DELETE FROM 202_audit_log WHERE user_id = ? AND audit_id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')'
                );
                $this->conn->bind($stmt, 'i' . str_repeat('i', count($ids)), [$account, ...$ids]);
                $removed += $this->conn->executeUpdate($stmt);
            }
        } while (count($rows) === self::BATCH && $clock() < $deadline);

        return $removed;
    }
}
