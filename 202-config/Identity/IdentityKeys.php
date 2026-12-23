<?php

declare(strict_types=1);

namespace Prosper202\Identity;

use Prosper202\Database\Connection;
use Prosper202\Security\PlaceholderSecret;

/**
 * The two secrets each Prosper202 account holds for the identity graph.
 *
 * - The hashing key turns a signal into what is stored: HMAC-SHA256 over the
 *   signal, so a raw cookie value or customer id is never written and the
 *   same person hashes the same way on every path.
 * - The linking key is what the operator's own server signs customer ids
 *   with (cust_sig = HMAC-SHA256(linking key, canonical id)); an id without
 *   a valid signature links nothing, because on a public pixel anyone can
 *   send any cust.
 *
 * Both are minted by one idempotent function the first time an account
 * needs them, so a fresh install, an upgraded one and a user created later
 * all get keys on the same path. Rotating the linking key invalidates every
 * signature the operator computed with the old one.
 *
 * The hashing key is replaced on a schedule (rotateDue()). For
 * OLD_KEY_KEPT the old one is still read: a signal found under it is
 * written again under the new one (IdentityGraph::attachClick()), so nobody
 * who comes back in that time is split in two. Then the rows still under
 * the old key go, and the key with them. Every reader asks hashes(), which
 * answers under both.
 */
final class IdentityKeys
{
    /** How long a hashing key makes new rows. */
    public const HASH_KEY_LIFE = 400 * 86400;
    /** How long a replaced one is still read: past the last p202vid cookie set under it. */
    public const OLD_KEY_KEPT = 400 * 86400;
    private const BATCH = 500;

    /** @var array<int, array{hash: string, link: string, no: int, old: ?string}> */
    private array $cache = [];

    public function __construct(private Connection $conn)
    {
    }

    /**
     * @return array{hash: string, link: string, no: int, old: ?string} Hex-encoded 32-byte keys; `no` counts the
     *     hashing keys the account has had, `old` is the one before while it is still read.
     */
    public function forUser(int $userId): array
    {
        if ($userId <= 0) {
            throw new \InvalidArgumentException('identity keys belong to an account; user id ' . $userId . ' is not one');
        }
        if (isset($this->cache[$userId])) {
            return $this->cache[$userId];
        }

        $keys = $this->read($userId);
        if ($keys === null) {
            $mint = $this->conn->prepareWrite(
                'INSERT IGNORE INTO 202_identity_keys (user_id, hash_key, link_key, created_at) VALUES (?, ?, ?, ?)'
            );
            $this->conn->bind($mint, 'issi', [$userId, bin2hex(random_bytes(32)), bin2hex(random_bytes(32)), time()]);
            $this->conn->executeUpdate($mint);
            // Read back rather than trust the values just generated: a
            // concurrent first click may have won the INSERT IGNORE.
            $keys = $this->read($userId);
            if ($keys === null) {
                throw new \RuntimeException('identity keys for user ' . $userId . ' could not be minted');
            }
        }

        return $this->cache[$userId] = $keys;
    }

    /**
     * The account's hashing key, or null when it has none yet: no signal of
     * the account is stored, and a lookup mints nothing.
     */
    public function existingHashKey(int $userId): ?string
    {
        return ($this->cache[$userId] ?? $this->read($userId))['hash'] ?? null;
    }

    /** Replace the linking key; returns the new one (hex). */
    public function rotateLinkKey(int $userId): string
    {
        $this->forUser($userId);
        $new = bin2hex(random_bytes(32));
        $stmt = $this->conn->prepareWrite('UPDATE 202_identity_keys SET link_key = ?, rotated_at = ? WHERE user_id = ?');
        $this->conn->bind($stmt, 'sii', [$new, time(), $userId]);
        $this->conn->executeUpdate($stmt);
        unset($this->cache[$userId]);

        return $new;
    }

    /**
     * The hashes a signal may be stored under: the current key's first, then the old one's.
     *
     * @return non-empty-list<string>
     */
    public function hashes(int $userId, IdentitySignal $signal): array
    {
        $keys = $this->forUser($userId);
        $hashes = [IdentityGraph::hash($keys['hash'], $signal)];
        if ($keys['old'] !== null) {
            $hashes[] = IdentityGraph::hash($keys['old'], $signal);
        }

        return $hashes;
    }

    /**
     * As hashes(), for an account that may have no keys: none then, and none are minted.
     *
     * @return list<string>
     */
    public function hashesIfAny(int $userId, IdentitySignal $signal): array
    {
        return isset($this->cache[$userId]) || $this->read($userId) !== null ? $this->hashes($userId, $signal) : [];
    }

    /** Start a new hashing key; false when the old one has not gone yet. */
    public function rotateHashKey(int $userId, int $now): bool
    {
        $keys = $this->forUser($userId);
        $stmt = $this->conn->prepareWrite(
            'UPDATE 202_identity_keys SET old_hash_key = hash_key, hash_key = ?, hash_key_no = hash_key_no + 1, hash_rotated_at = ?'
            . ' WHERE user_id = ? AND hash_key_no = ? AND old_hash_key IS NULL'
        );
        $this->conn->bind($stmt, 'siii', [bin2hex(random_bytes(32)), $now, $userId, $keys['no']]);
        $rotated = $this->conn->executeUpdate($stmt) === 1;
        unset($this->cache[$userId]);

        return $rotated;
    }

    /**
     * The hourly pass: old keys past OLD_KEY_KEPT go with their rows, then
     * keys past HASH_KEY_LIFE, and any that is not random, are replaced.
     *
     * @return array{rotated: int, retired: int, errors: list<string>}
     */
    public function rotateDue(int $now, float $deadline): array
    {
        $report = ['rotated' => 0, 'retired' => 0, 'errors' => []];
        foreach ($this->conn->fetchAll($this->conn->prepareWrite('SELECT * FROM 202_identity_keys ORDER BY user_id')) as $row) {
            if (microtime(true) >= $deadline) {
                break;
            }
            $userId = (int) $row['user_id'];
            $since = (int) ($row['hash_rotated_at'] ?? $row['created_at']);
            try {
                if ($row['old_hash_key'] !== null) {
                    if ($since >= $now - self::OLD_KEY_KEPT || !$this->retireOldKey($userId, (int) $row['hash_key_no'], $deadline)) {
                        continue;
                    }
                    $report['retired']++;
                }
                if ($since < $now - self::HASH_KEY_LIFE || PlaceholderSecret::isKey((string) $row['hash_key'])) {
                    $report['rotated'] += (int) $this->rotateHashKey($userId, $now);
                }
            } catch (\Throwable $e) {
                $report['errors'][] = 'account ' . $userId . ': ' . $e->getMessage();
            }
        }

        return $report;
    }

    /** Delete the signals still under an earlier key, then the key. False when time ran out first. */
    private function retireOldKey(int $userId, int $current, float $deadline): bool
    {
        do {
            if (microtime(true) >= $deadline) {
                return false;
            }
            $taken = $this->conn->transaction(function () use ($userId, $current): int {
                $stmt = $this->conn->prepareWrite(
                    'SELECT signal_type, signal_hash, visitor_key FROM 202_identity_signals WHERE user_id = ? AND key_no < ?'
                    . ' ORDER BY signal_type, signal_hash LIMIT ' . self::BATCH . ' FOR UPDATE'
                );
                $this->conn->bind($stmt, 'ii', [$userId, $current]);
                $rows = $this->conn->fetchAll($stmt);
                foreach ($rows as $row) {
                    $stmt = $this->conn->prepareWrite(
                        'DELETE FROM 202_identity_signals WHERE user_id = ? AND signal_type = ? AND signal_hash = ?'
                    );
                    $this->conn->bind($stmt, 'iss', [$userId, $row['signal_type'], $row['signal_hash']]);
                    $this->conn->executeUpdate($stmt);
                }
                (new IdentityGraph($this->conn, $this))->deleteUnusedVisitors(
                    $userId,
                    array_map(static fn (array $row): int => (int) $row['visitor_key'], $rows)
                );

                return count($rows);
            });
        } while ($taken === self::BATCH);
        $stmt = $this->conn->prepareWrite('UPDATE 202_identity_keys SET old_hash_key = NULL WHERE user_id = ? AND hash_key_no = ?');
        $this->conn->bind($stmt, 'ii', [$userId, $current]);
        $this->conn->executeUpdate($stmt);
        unset($this->cache[$userId]);

        return true;
    }

    /** @return array{hash: string, link: string, no: int, old: ?string}|null */
    private function read(int $userId): ?array
    {
        // Every column: before the 1.9.83 upgrade has added the last three, no key has been replaced.
        $stmt = $this->conn->prepareWrite('SELECT * FROM 202_identity_keys WHERE user_id = ? LIMIT 1');
        $this->conn->bind($stmt, 'i', [$userId]);
        $row = $this->conn->fetchOne($stmt);
        if ($row === null) {
            return null;
        }
        $hash = (string) $row['hash_key'];
        $link = (string) $row['link_key'];
        $old = isset($row['old_hash_key']) ? (string) $row['old_hash_key'] : null;
        // A key that is not 32 bytes of hex would still produce hashes, just
        // weaker ones; an unreadable secret is refused, named (CLAUDE.md #11).
        foreach ([$hash, $link, $old ?? $hash] as $key) {
            if (preg_match('/^[0-9a-f]{64}$/D', $key) !== 1) {
                throw new \RuntimeException('identity keys for user ' . $userId . ' are not 32-byte hex values');
            }
        }

        return ['hash' => $hash, 'link' => $link, 'no' => (int) ($row['hash_key_no'] ?? 0), 'old' => $old];
    }
}
