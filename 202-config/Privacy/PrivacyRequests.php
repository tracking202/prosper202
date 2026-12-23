<?php

declare(strict_types=1);

namespace Prosper202\Privacy;

use Prosper202\Database\Connection;
use Prosper202\Identity\IdentityKeys;
use Prosper202\Identity\IdentitySignal;
use Prosper202\Identity\SignalType;

/**
 * The record of every request to export or delete a person's data
 * (202_privacy_requests), and the requests visitors sent that wait for the
 * operator. The record is written before the work, so work that fails is
 * still on it. It names the person by the account's keyed hash only: once
 * the key is replaced (IdentityKeys::rotateDue()) nobody can match it.
 */
final class PrivacyRequests
{
    public const EXPORT = 'export';
    public const DELETE = 'delete';

    /** Sent by a visitor, waiting for the operator. */
    public const RECEIVED = 'received';
    public const STARTED = 'started';
    public const DONE = 'done';
    /** Some of the person's clicks are left: send the request again. */
    public const PARTIAL = 'partial';
    public const FAILED = 'failed';
    public const STATES = [self::RECEIVED, self::STARTED, self::DONE, self::PARTIAL, self::FAILED];

    /** Visitors' requests one account holds unanswered: more than a person can read, less than a flood. */
    public const MAX_WAITING = 1000;

    /** A request still started after this long is one whose process died. */
    public const ABANDONED = 3600;

    public function __construct(private readonly Connection $conn)
    {
    }

    public function subjectHash(int $userId, string $kind, #[\SensitiveParameter] string $value): string
    {
        $keys = new IdentityKeys($this->conn);

        return match ($kind) {
            PersonData::VISITOR_ID => $keys->hashes($userId, new IdentitySignal(SignalType::VISITOR_COOKIE, $value))[0],
            PersonData::EMAIL => $keys->hashes($userId, new IdentitySignal(SignalType::CUSTOMER, 'email_sha256:' . $value))[0],
            PersonData::CLICK_ID => hash_hmac('sha256', "click\0" . $value, (string) hex2bin($keys->forUser($userId)['hash'])),
        };
    }

    /** Record that $actor starts this now; the row's id. */
    public function start(int $userId, string $action, string $source, string $actor, string $kind, string $hash, int $now): int
    {
        return $this->insert($userId, $action, $source, self::STARTED, $actor, $kind, $hash, $now);
    }

    /** Take a visitor's waiting request over; false when it is not waiting, or another person is on it. */
    public function take(int $userId, int $requestId, string $actor, int $now): bool
    {
        $stmt = $this->conn->prepareWrite("UPDATE 202_privacy_requests SET state = 'started', actor = ?, started_at = ?"
            . " WHERE user_id = ? AND request_id = ? AND (state IN ('received', 'partial', 'failed')"
            . " OR (state = 'started' AND started_at < ?))");
        $this->conn->bind($stmt, 'siiii', [mb_substr($actor, 0, 191), $now, $userId, $requestId, $now - self::ABANDONED]);

        return $this->conn->executeUpdate($stmt) === 1;
    }

    /**
     * Keep what a deletion found, before it deletes any of it.
     *
     * @param array{all: list<int>, customers: list<int>, visitors: list<int>} $person
     */
    public function keep(int $userId, int $requestId, array $person): void
    {
        $json = json_encode(['clicks' => $person['all'], 'customers' => $person['customers'], 'visitors' => $person['visitors']], JSON_THROW_ON_ERROR);
        $stmt = $this->conn->prepareWrite('UPDATE 202_privacy_requests SET pending = ? WHERE user_id = ? AND request_id = ?');
        $this->conn->bind($stmt, 'sii', [$json, $userId, $requestId]);
        $this->conn->executeUpdate($stmt);
    }

    /**
     * What earlier deletions of this person found and did not finish.
     *
     * @return array{clicks: list<int>, customers: list<int>, visitors: list<int>}
     */
    public function kept(int $userId, string $hash): array
    {
        $found = ['clicks' => [], 'customers' => [], 'visitors' => []];
        $stmt = $this->conn->prepareWrite('SELECT pending FROM 202_privacy_requests WHERE user_id = ? AND subject_hash = ? AND pending IS NOT NULL');
        $this->conn->bind($stmt, 'is', [$userId, $hash]);
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $kept = json_decode((string) $row['pending'], true, 4, JSON_THROW_ON_ERROR);
            foreach (array_keys($found) as $what) {
                $found[$what] = [...$found[$what], ...array_map('intval', $kept[$what])];
            }
        }

        return $found;
    }

    /** The person is deleted: no earlier request has anything left to finish. */
    public function clearKept(int $userId, string $hash): void
    {
        $stmt = $this->conn->prepareWrite('UPDATE 202_privacy_requests SET pending = NULL WHERE user_id = ? AND subject_hash = ?');
        $this->conn->bind($stmt, 'is', [$userId, $hash]);
        $this->conn->executeUpdate($stmt);
    }

    /** @param array<string, int> $counts */
    public function finish(int $userId, int $requestId, string $state, array $counts, int $now): void
    {
        $stmt = $this->conn->prepareWrite('UPDATE 202_privacy_requests SET state = ?, clicks = ?, conversions = ?, customers = ?, finished_at = ?'
            . ' WHERE user_id = ? AND request_id = ?');
        $this->conn->bind($stmt, 'siiiiii', [$state, $counts['clicks'] ?? 0, $counts['conversions'] ?? 0, $counts['customers'] ?? 0,
            $now, $userId, $requestId]);
        $this->conn->executeUpdate($stmt);
    }

    /**
     * A visitor asked for the deletion of what their browser's cookie names.
     * Asking twice is one request. False when the account's list is full.
     *
     * @param array{all: list<int>, customers: list<int>, visitors: list<int>} $person what names them now
     */
    public function receive(int $userId, string $hash, array $person, int $now): bool
    {
        $stmt = $this->conn->prepareWrite("SELECT request_id FROM 202_privacy_requests WHERE user_id = ? AND subject_hash = ?"
            . " AND action = 'delete' AND source = 'visitor' AND state IN ('received', 'started', 'partial', 'failed') LIMIT 1");
        $this->conn->bind($stmt, 'is', [$userId, $hash]);
        $row = $this->conn->fetchOne($stmt);
        if ($row !== null) {
            $this->keep($userId, (int) $row['request_id'], $person);

            return true;
        }
        if ($this->waiting($userId) >= self::MAX_WAITING) {
            return false;
        }
        $id = $this->insert($userId, self::DELETE, 'visitor', self::RECEIVED, '', PersonData::VISITOR_ID, $hash, $now);
        $this->keep($userId, $id, $person);

        return true;
    }

    public function waiting(int $userId): int
    {
        $stmt = $this->conn->prepareWrite("SELECT COUNT(*) AS n FROM 202_privacy_requests WHERE user_id = ? AND state = 'received'");
        $this->conn->bind($stmt, 'i', [$userId]);

        return (int) ($this->conn->fetchOne($stmt)['n'] ?? throw new \RuntimeException('a count returned no row'));
    }

    /** @return array<string, mixed>|null */
    public function get(int $userId, int $requestId): ?array
    {
        $stmt = $this->conn->prepareWrite('SELECT request_id, action, source, state, subject_kind, subject_hash FROM 202_privacy_requests'
            . ' WHERE user_id = ? AND request_id = ?');
        $this->conn->bind($stmt, 'ii', [$userId, $requestId]);

        return $this->conn->fetchOne($stmt);
    }

    /** @return list<array<string, mixed>> newest first */
    public function list(int $userId, ?string $state, int $limit, int $offset): array
    {
        $stmt = $this->conn->prepareRead('SELECT request_id, action, source, state, actor, subject_kind, subject_hash, clicks, conversions,'
            . ' customers, requested_at, finished_at FROM 202_privacy_requests WHERE user_id = ?' . ($state !== null ? ' AND state = ?' : '')
            . ' ORDER BY request_id DESC LIMIT ? OFFSET ?');
        $this->conn->bind($stmt, $state !== null ? 'isii' : 'iii', $state !== null ? [$userId, $state, $limit, $offset] : [$userId, $limit, $offset]);

        return $this->conn->fetchAll($stmt);
    }

    private function insert(int $userId, string $action, string $source, string $state, string $actor, string $kind, string $hash, int $now): int
    {
        $stmt = $this->conn->prepareWrite('INSERT INTO 202_privacy_requests (user_id, action, source, state, actor, subject_kind, subject_hash, requested_at, started_at)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $this->conn->bind($stmt, 'issssssii', [$userId, $action, $source, $state, mb_substr($actor, 0, 191), $kind, $hash, $now,
            $state === self::STARTED ? $now : null]);

        return $this->conn->executeInsert($stmt);
    }
}
