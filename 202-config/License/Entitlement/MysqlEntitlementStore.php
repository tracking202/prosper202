<?php

declare(strict_types=1);

namespace Prosper202\License\Entitlement;

use Prosper202\Database\Connection;

/** EntitlementStore in the install's database: 202_licence_entitlement's one row and 202_licence_revocations. */
final class MysqlEntitlementStore implements EntitlementStore
{
    private const int ROW = 1;
    private const int MESSAGE_CHARACTERS = 500;
    /** A next attempt further off than this was set by a clock that was wrong. */
    private const int LONGEST_WAIT = 2 * 86400;

    public function __construct(private readonly Connection $conn)
    {
    }

    public function read(): Held
    {
        return $this->held('');
    }

    public function change(\Closure $change): Taken
    {
        return $this->conn->transaction(function () use ($change): Taken {
            // Made first on an install that has none; this locks the row as the read below does.
            $this->makeRow();
            $before = $this->held(' FOR UPDATE');
            $taken = $change($before);
            $after = $taken->held;
            $stmt = $this->conn->prepareWrite(
                'UPDATE 202_licence_entitlement SET entitlement = ?, key_document = ?, last_seen = ?, renew_after = ?
                 WHERE held_id = ?'
            );
            $this->conn->bind(
                $stmt,
                'ssiii',
                [$after->entitlement, $after->keyDocument, $after->lastSeen, $after->renewAfter, self::ROW]
            );
            $this->conn->executeUpdate($stmt);
            foreach ($after->revocations as $issuer => $list) {
                if (($before->revocations[$issuer] ?? null) === $list) {
                    continue;
                }
                $stmt = $this->conn->prepareWrite(
                    'INSERT INTO 202_licence_revocations (issuer, revocations) VALUES (?, ?)
                     ON DUPLICATE KEY UPDATE revocations = ?'
                );
                $this->conn->bind($stmt, 'sss', [$issuer, $list, $list]);
                $this->conn->executeUpdate($stmt);
            }

            return $taken;
        });
    }

    public function saw(int $clock): void
    {
        $stmt = $this->conn->prepareWrite(
            'UPDATE 202_licence_entitlement SET last_seen = ? WHERE held_id = ? AND last_seen < ?'
        );
        $this->conn->bind($stmt, 'iii', [$clock, self::ROW, $clock]);
        $this->conn->executeUpdate($stmt);
    }

    public function claimAttempt(int $clock, int $holdOff, bool $urgent = false, bool $asked = false): bool
    {
        $this->makeRow();
        $stmt = $this->conn->prepareWrite(
            'UPDATE 202_licence_entitlement SET last_attempt_at = ?, next_attempt_at = ?
             WHERE held_id = ? AND (? = 1 OR next_attempt_at IS NULL OR next_attempt_at <= ? OR next_attempt_at > ?
                 OR (? = 1 AND (last_attempt_at IS NULL OR last_attempt_at <= ? OR last_attempt_at > ?)))'
        );
        $this->conn->bind($stmt, 'iiiiiiiii', [
            $clock, $clock + $holdOff, self::ROW, $asked ? 1 : 0, $clock, $clock + self::LONGEST_WAIT,
            $urgent ? 1 : 0, $clock - $holdOff, $clock,
        ]);

        return $this->conn->executeUpdate($stmt) > 0 || $asked;
    }

    public function recordOutcome(string $outcome, string $message, int $nextAttemptAt): void
    {
        $stmt = $this->conn->prepareWrite(
            'UPDATE 202_licence_entitlement SET last_outcome = ?, last_message = ?, next_attempt_at = ? WHERE held_id = ?'
        );
        $message = mb_substr($message, 0, self::MESSAGE_CHARACTERS);
        $this->conn->bind($stmt, 'ssii', [$outcome, $message, $nextAttemptAt, self::ROW]);
        $this->conn->executeUpdate($stmt);
    }

    public function askSoon(): void
    {
        $stmt = $this->conn->prepareWrite('UPDATE 202_licence_entitlement SET next_attempt_at = NULL WHERE held_id = ?');
        $this->conn->bind($stmt, 'i', [self::ROW]);
        $this->conn->executeUpdate($stmt);
    }

    private function makeRow(): void
    {
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO 202_licence_entitlement (held_id) VALUES (?) ON DUPLICATE KEY UPDATE held_id = held_id'
        );
        $this->conn->bind($stmt, 'i', [self::ROW]);
        $this->conn->executeUpdate($stmt);
    }

    /** @param ''|' FOR UPDATE' $lock */
    private function held(string $lock): Held
    {
        // The primary: a replica behind it would answer with the licence before this one.
        $stmt = $this->conn->prepareWrite(
            'SELECT entitlement, key_document, last_seen, renew_after, last_attempt_at, next_attempt_at, last_outcome,
                    last_message
             FROM 202_licence_entitlement WHERE held_id = ?' . $lock
        );
        $this->conn->bind($stmt, 'i', [self::ROW]);
        $row = $this->conn->fetchOne($stmt);
        $lists = [];
        foreach ($this->conn->fetchAll($this->conn->prepareWrite('SELECT issuer, revocations FROM 202_licence_revocations' . $lock)) as $list) {
            $lists[(string) $list['issuer']] = (string) $list['revocations'];
        }
        if ($row === null) {
            return new Held(revocations: $lists);
        }

        return new Held(
            self::text($row['entitlement']),
            self::text($row['key_document']),
            $lists,
            self::number($row['last_seen']) ?? 0,
            self::number($row['renew_after']),
            self::number($row['last_attempt_at']),
            self::number($row['next_attempt_at']),
            self::text($row['last_outcome']),
            self::text($row['last_message']),
        );
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    private static function number(mixed $value): ?int
    {
        return $value === null ? null : (int) $value;
    }
}
