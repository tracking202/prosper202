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
    /** The operator turned a visitor's request down. */
    public const DISMISSED = 'dismissed';
    public const STATES = [self::RECEIVED, self::STARTED, self::DONE, self::PARTIAL, self::FAILED, self::DISMISSED];

    /** Visitors' requests one account holds unanswered: more than a person can read, less than a flood. */
    public const MAX_WAITING = 1000;

    /** A request still started after this long is one whose process died. */
    public const ABANDONED = 3600;

    public function __construct(private readonly Connection $conn)
    {
    }

    /**
     * What a request is filed under. The account's current key makes the
     * first; one filed before the key was replaced has the second.
     *
     * @return non-empty-list<string>
     */
    public function subjectHashes(int $userId, string $kind, #[\SensitiveParameter] string $value): array
    {
        $keys = new IdentityKeys($this->conn);
        if ($kind === PersonData::CLICK_ID) {
            $own = $keys->forUser($userId);

            return array_map(
                static fn (string $key): string => hash_hmac('sha256', "click\0" . $value, (string) hex2bin($key)),
                $own['old'] === null ? [$own['hash']] : [$own['hash'], $own['old']]
            );
        }

        return $keys->hashes($userId, match ($kind) {
            PersonData::VISITOR_ID => new IdentitySignal(SignalType::VISITOR_COOKIE, $value),
            PersonData::EMAIL => new IdentitySignal(SignalType::CUSTOMER, 'email_sha256:' . $value),
        });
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
     * @param array{all: list<int>, customers: list<int>, signals: list<string>, stripped: list<int>} $person
     * @param int $more visits of the person that are not among `all`
     */
    public function keep(int $userId, int $requestId, array $person, int $more = 0): void
    {
        $this->store($userId, $requestId, ['clicks' => $person['all'], 'customers' => $person['customers'],
            'signals' => $person['signals'], 'stripped' => $person['stripped'], 'more' => $more]);
    }

    /**
     * This customer is erased and its event queued: no request for the
     * person has it left to do. In the transaction that did it.
     *
     * @param list<string> $hashes
     */
    public function customerDone(int $userId, array $hashes, int $customerId): void
    {
        $stmt = $this->conn->prepareWrite('SELECT request_id, pending FROM 202_privacy_requests WHERE user_id = ? AND subject_hash IN ('
            . self::marks($hashes) . ') AND pending IS NOT NULL ORDER BY request_id FOR UPDATE');
        $this->conn->bind($stmt, 'i' . str_repeat('s', count($hashes)), [$userId, ...$hashes]);
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $kept = self::read((string) $row['pending']);
            if (in_array($customerId, $kept['customers'], true)) {
                $kept['customers'] = array_values(array_diff($kept['customers'], [$customerId]));
                $this->store($userId, (int) $row['request_id'], $kept);
            }
        }
    }

    /**
     * What earlier deletions of this person found and did not finish.
     *
     * @param list<string> $hashes
     * @return array{clicks: list<int>, customers: list<int>, signals: list<string>, stripped: list<int>, more: int}
     */
    public function kept(int $userId, array $hashes): array
    {
        $found = PersonData::NOTHING + ['more' => 0];
        $stmt = $this->conn->prepareWrite('SELECT pending FROM 202_privacy_requests WHERE user_id = ? AND subject_hash IN ('
            . self::marks($hashes) . ') AND pending IS NOT NULL');
        $this->conn->bind($stmt, 'i' . str_repeat('s', count($hashes)), [$userId, ...$hashes]);
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $found = self::union($found, self::read((string) $row['pending']));
        }

        return $found;
    }

    /**
     * The person is deleted: no request for them has anything left to
     * finish, and one the visitor sent themselves is answered.
     *
     * @param list<string> $hashes
     */
    public function personDone(int $userId, array $hashes, string $actor, int $now): void
    {
        $where = ' WHERE user_id = ? AND subject_hash IN (' . self::marks($hashes) . ')';
        $types = 'i' . str_repeat('s', count($hashes));
        $stmt = $this->conn->prepareWrite("UPDATE 202_privacy_requests SET state = 'done', actor = ?, finished_at = ?" . $where
            . " AND action = 'delete' AND source = 'visitor' AND state IN ('received', 'partial', 'failed')");
        $this->conn->bind($stmt, 'si' . $types, [mb_substr($actor, 0, 191), $now, $userId, ...$hashes]);
        $this->conn->executeUpdate($stmt);
        $stmt = $this->conn->prepareWrite('UPDATE 202_privacy_requests SET pending = NULL' . $where);
        $this->conn->bind($stmt, $types, [$userId, ...$hashes]);
        $this->conn->executeUpdate($stmt);
    }

    /**
     * Turn down visitors' requests that wait; the visitor may ask again.
     *
     * @param list<int> $requestIds
     * @return list<int> those that were waiting
     */
    public function dismiss(int $userId, array $requestIds, string $actor, int $now): array
    {
        $done = [];
        foreach ($requestIds as $id) {
            $stmt = $this->conn->prepareWrite("UPDATE 202_privacy_requests SET state = 'dismissed', actor = ?, finished_at = ?, pending = NULL"
                . " WHERE user_id = ? AND request_id = ? AND source = 'visitor' AND state = 'received'");
            $this->conn->bind($stmt, 'siii', [mb_substr($actor, 0, 191), $now, $userId, $id]);
            if ($this->conn->executeUpdate($stmt) === 1) {
                $done[] = $id;
            }
        }

        return $done;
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
     * Asking twice is one request, and one being carried out is left alone.
     * False when the account's list is full.
     *
     * @param list<string> $hashes subjectHashes()
     * @param array{all: list<int>, customers: list<int>, signals: list<string>, stripped: list<int>} $person what names them now
     */
    public function receive(int $userId, array $hashes, array $person, int $now, int $more = 0): bool
    {
        for ($attempt = 1; true; $attempt++) {
            try {
                return $this->conn->transaction(fn (): bool => $this->receiveOnce($userId, $hashes, $person, $now, $more));
            } catch (\Throwable $e) {
                if ($attempt >= 3 || !Connection::isRetryableLockError($e)) {
                    throw $e;
                }
            }
        }
    }

    /**
     * @param list<string> $hashes
     * @param array{all: list<int>, customers: list<int>, signals: list<string>, stripped: list<int>} $person
     */
    private function receiveOnce(int $userId, array $hashes, array $person, int $now, int $more): bool
    {
        $stmt = $this->conn->prepareWrite('SELECT request_id, state, started_at, pending FROM 202_privacy_requests WHERE user_id = ? AND subject_hash IN ('
            . self::marks($hashes) . ") AND action = 'delete' AND source = 'visitor' AND state IN ('received', 'started', 'partial', 'failed')"
            . ' ORDER BY request_id LIMIT 1 FOR UPDATE');
        $this->conn->bind($stmt, 'i' . str_repeat('s', count($hashes)), [$userId, ...$hashes]);
        $row = $this->conn->fetchOne($stmt);
        $found = ['clicks' => $person['all'], 'customers' => $person['customers'], 'signals' => $person['signals'],
            'stripped' => $person['stripped'], 'more' => $more];
        if ($row !== null) {
            if ($row['state'] !== self::STARTED || (int) $row['started_at'] < $now - self::ABANDONED) {
                $this->store($userId, (int) $row['request_id'], $row['pending'] === null ? $found : self::union(self::read((string) $row['pending']), $found));
            }

            return true;
        }
        if ($this->waiting($userId) >= self::MAX_WAITING) {
            return false;
        }
        $id = $this->insert($userId, self::DELETE, 'visitor', self::RECEIVED, '', PersonData::VISITOR_ID, $hashes[0], $now);
        $this->store($userId, $id, $found);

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

    /** @param array{clicks: list<int>, customers: list<int>, signals: list<string>, stripped: list<int>, more: int} $kept */
    private function store(int $userId, int $requestId, array $kept): void
    {
        $stmt = $this->conn->prepareWrite('UPDATE 202_privacy_requests SET pending = ? WHERE user_id = ? AND request_id = ?');
        $this->conn->bind($stmt, 'sii', [json_encode($kept, JSON_THROW_ON_ERROR), $userId, $requestId]);
        $this->conn->executeUpdate($stmt);
    }

    /** @return array{clicks: list<int>, customers: list<int>, signals: list<string>, stripped: list<int>, more: int} */
    private static function read(string $pending): array
    {
        $kept = json_decode($pending, true, 4, JSON_THROW_ON_ERROR);

        return ['clicks' => array_map('intval', $kept['clicks']), 'customers' => array_map('intval', $kept['customers']),
            'signals' => array_map('strval', $kept['signals']), 'stripped' => array_map('intval', $kept['stripped']), 'more' => (int) $kept['more']];
    }

    /**
     * @param array{clicks: list<int>, customers: list<int>, signals: list<string>, stripped: list<int>, more: int} $a
     * @param array{clicks: list<int>, customers: list<int>, signals: list<string>, stripped: list<int>, more: int} $b
     * @return array{clicks: list<int>, customers: list<int>, signals: list<string>, stripped: list<int>, more: int}
     */
    private static function union(array $a, array $b): array
    {
        foreach (array_keys(PersonData::NOTHING) as $what) {
            $a[$what] = array_values(array_unique([...$a[$what], ...$b[$what]]));
        }
        $a['more'] = max($a['more'], $b['more']);

        return $a;
    }

    /** @param list<string> $values */
    private static function marks(array $values): string
    {
        return implode(',', array_fill(0, count($values), '?'));
    }
}
