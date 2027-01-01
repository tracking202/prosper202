<?php

declare(strict_types=1);

namespace Prosper202\User;

use Api\V3\Auth;
use Api\V3\Support\ServerStateStore;
use Prosper202\Database\Connection;
use Prosper202\Database\Exceptions\QueryException;

/**
 * Revoking a key, and what Account › Key activity still shows of it for KEPT
 * seconds (202_api_key_revocations): its name, its first characters, who
 * revoked it and when, and what it did. Nothing the key can be told by is
 * kept, so its activity moves to a random id.
 */
final class RevokedKeys
{
    public const KEPT = 30 * 86400;

    /** The characters kept of a key. Its last ones are not stored anywhere to keep. */
    private const KEY_START = 4;

    /**
     * Deletes the one key $match finds, then keeps what it did. The key is
     * gone whether or not that can be kept.
     *
     * @param int|null $userId whose key it must be; null where the key itself was presented
     * @param array{0: string, 1: string, 2: list<string>} $match ApiKeyStore::matchKey() or matchRef()
     * @param int|null $revokedBy null where the key gave itself up: its own user
     * @return array{kept: bool, waiting: ?int}|null null when there is no such key; `waiting` is how many of
     *         its proposed changes still wait, null when that could not be read
     * @throws QueryException when the key could not be deleted
     */
    public static function revoke(\mysqli $db, ?int $userId, array $match, ?int $revokedBy, int $now): ?array
    {
        [$where, $types, $values] = $match;
        $conn = new Connection($db);
        $stmt = $conn->prepareWrite('SELECT user_id, ' . ApiKeyStore::columns($db)
            . (Auth::apiKeyLabelColumnExists($db) ? ', label' : '')
            . ' FROM 202_api_keys WHERE ' . $where . ($userId === null ? '' : ' AND user_id = ?') . ' LIMIT 1');
        $conn->bind($stmt, $types . ($userId === null ? '' : 'i'), $userId === null ? $values : [...$values, $userId]);
        $key = $conn->fetchOne($stmt);
        if ($key === null) {
            return null;
        }
        $owner = (int) $key['user_id'];
        $stmt = $conn->prepareWrite('DELETE FROM 202_api_keys WHERE user_id = ? AND ' . $where);
        $conn->bind($stmt, 'i' . $types, [$owner, ...$values]);
        if ($conn->executeUpdate($stmt) < 1) {
            return null;
        }
        try {
            return ['kept' => true, 'waiting' => self::keep($db, $conn, $owner, $key, $revokedBy ?? $owner, $now)];
        } catch (\Throwable $e) {
            error_log('Prosper202: what a revoked API key did could not be kept: ' . $e->getMessage());

            return ['kept' => false, 'waiting' => null];
        }
    }

    /** @param array<string, mixed> $key */
    private static function keep(\mysqli $db, Connection $conn, int $userId, array $key, int $revokedBy, int $now): ?int
    {
        $ref = ApiKeyStore::ref($key);
        $report = KeyActivityReport::of($conn, ServerStateStore::forInstall($db), $userId, [$ref], $now);
        $did = $report['keys'][$ref];
        $listed = json_encode([
            'changes' => $did['changes'],
            // Every waiting one, so that the page can count them down.
            'proposals' => array_values(array_unique(array_column([
                ...array_slice($did['proposals'], 0, KeyActivityReport::LISTED),
                ...array_filter($did['proposals'], static fn (array $proposal): bool => $proposal['status'] === 'staged'),
            ], 'id'))),
            'unread' => $report['unread'],
        ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $id = bin2hex(random_bytes(32));
        $conn->transaction(static function () use ($conn, $id, $ref, $userId, $key, $revokedBy, $now, $listed, $did): void {
            $stmt = $conn->prepareWrite('INSERT INTO 202_api_key_revocations (activity_id, user_id, label, key_start, revoked_by, revoked_at, listed)'
                . ' VALUES (?, ?, ?, ?, ?, ?, ?)');
            $conn->bind($stmt, 'sissiis', [$id, $userId, $key['label'] ?? null, substr(ApiKeyStore::prefixOf($key), 0, self::KEY_START), $revokedBy, $now, $listed]);
            $conn->executeInsert($stmt);
            foreach ($did['areas'] as $area => $kinds) {
                foreach ($kinds as $kind => $when) {
                    $stmt = $conn->prepareWrite('INSERT INTO 202_api_key_activity (key_hash, area, kind, user_id, first_at, last_at) VALUES (?, ?, ?, ?, ?, ?)');
                    $conn->bind($stmt, 'sssiii', [$id, $area, $kind, $userId, $when['first_at'], $when['last_at']]);
                    $conn->executeUpdate($stmt);
                }
            }
            $stmt = $conn->prepareWrite('DELETE FROM 202_api_key_activity WHERE user_id = ? AND key_hash = ?');
            $conn->bind($stmt, 'is', [$userId, $ref]);
            $conn->executeUpdate($stmt);
        });

        return in_array(KeyActivityReport::NO_PROPOSALS_READ, $report['unread'], true) ? null : KeyActivityReport::waiting($did['proposals']);
    }

    /**
     * The user's revoked keys still kept, the newest first, each with what
     * KeyActivityReport tells of a key. The proposals are read again, so each
     * has the status it has now.
     *
     * @return list<array{id: string, label: string, key_start: string, revoked_at: int, revoked_by: ?string,
     *     unread: list<string>, areas: array<string, array<string, array{first_at: int, last_at: int}>>,
     *     changes: list<array{entity: string, operation: string, at: int, user_id: int, id: string, name: ?string}>,
     *     proposals: list<array{id: string, method: string, path: string, at: int, status: string}>}>
     * @throws QueryException
     */
    public static function ofUser(Connection $conn, ServerStateStore $store, int $userId, int $now): array
    {
        $stmt = $conn->prepareRead('SELECT r.activity_id, r.label, r.key_start, r.revoked_at, r.listed, u.user_name'
            . ' FROM 202_api_key_revocations r LEFT JOIN 202_users u ON u.user_id = r.revoked_by'
            . ' WHERE r.user_id = ? AND r.revoked_at > ? ORDER BY r.revoked_at DESC, r.activity_id');
        $conn->bind($stmt, 'ii', [$userId, $now - self::KEPT]);
        $rows = $conn->fetchAll($stmt);
        if ($rows === []) {
            return [];
        }
        $recorded = ApiKeyActivity::ofUser($conn, $userId);
        [$proposals, $failed] = KeyActivityReport::proposals($store, $userId, $now);
        $revoked = [];
        foreach ($rows as $row) {
            $listed = json_decode((string) $row['listed'], true);
            $ids = is_array($listed['proposals'] ?? null) ? $listed['proposals'] : [];
            $unread = is_array($listed['unread'] ?? null) ? $listed['unread'] : ['What it changed and proposed could not be read.'];
            $revoked[] = [
                'id' => (string) $row['activity_id'],
                'label' => (string) ($row['label'] ?? ''),
                'key_start' => (string) $row['key_start'],
                'revoked_at' => (int) $row['revoked_at'],
                'revoked_by' => $row['user_name'] === null ? null : (string) $row['user_name'],
                'unread' => $failed === null || in_array($failed, $unread, true) ? $unread : [...$unread, $failed],
                'areas' => $recorded[(string) $row['activity_id']] ?? [],
                'changes' => is_array($listed['changes'] ?? null) ? $listed['changes'] : [],
                'proposals' => array_values(array_filter($proposals, static fn (array $proposal): bool => in_array($proposal['id'], $ids, true))),
            ];
        }

        return $revoked;
    }

    /**
     * Removes the records kept KEPT seconds; ApiKeyActivity::removeOrphans()
     * then removes their activity. The number removed.
     *
     * @throws QueryException
     */
    public static function removeExpired(Connection $conn, int $now): int
    {
        $stmt = $conn->prepareWrite('SELECT DISTINCT user_id FROM 202_api_key_revocations WHERE revoked_at <= ?');
        $conn->bind($stmt, 'i', [$now - self::KEPT]);
        $removed = 0;
        foreach (array_column($conn->fetchAll($stmt), 'user_id') as $userId) {
            $stmt = $conn->prepareWrite('DELETE FROM 202_api_key_revocations WHERE user_id = ? AND revoked_at <= ?');
            $conn->bind($stmt, 'ii', [(int) $userId, $now - self::KEPT]);
            $removed += $conn->executeUpdate($stmt);
        }

        return $removed;
    }
}
