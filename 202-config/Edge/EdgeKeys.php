<?php

declare(strict_types=1);

namespace Prosper202\Edge;

use Api\V3\Apps\Android\InstallTokenKey;
use Prosper202\Database\Connection;
use Prosper202\Database\Schema\TableRegistry;

/**
 * The key the edge signs in to this install with. It opens the edge's own
 * endpoints and nothing else: it is no row of 202_api_keys, so v1, v2 and
 * every other v3 route refuse it (EdgeIngestIntegrationTest).
 *
 * Only its SHA-256 is stored, as an API key's is; the key is shown once.
 * Replacing it leaves the one before working for a day, so the edge can be
 * given the new one without a gap; revoking ends every key at once.
 *
 * With the first key comes a second secret, which signs the proof cookie of
 * the clicks the edge redirects (InstallTokenKey::EDGE_SECRET_NAME). It
 * outlives a replaced key, since tokens it signed are in circulation, and is
 * deleted when the keys are revoked.
 */
final class EdgeKeys
{
    public const PREFIX = 'p202edge_';

    /** Seconds a replaced key goes on working. */
    public const REPLACED_KEY_GRACE = 86400;

    public const ACTIVE = 'active';
    public const REPLACED = 'replaced';

    /** Seconds between two notes of a key's use. */
    private const USE_STAMP_INTERVAL = 60;

    private const FORMAT = '/\Ap202edge_[0-9a-f]{64}\z/';

    public function __construct(private readonly Connection $conn)
    {
    }

    /**
     * A new key, which is the active one from here on. The key before it, if
     * any, works for REPLACED_KEY_GRACE seconds more; one replaced already ends.
     *
     * @return array{key: string, install_token_key: string} the second as 64 hex characters
     */
    public function issue(int $userId, int $now): array
    {
        $key = self::PREFIX . bin2hex(random_bytes(32));
        $signing = $this->conn->transaction(function () use ($key, $userId, $now): string {
            $this->write(
                'UPDATE `' . TableRegistry::EDGE_KEYS . '` SET revoked_at = ? WHERE revoked_at = 0 AND expires_at > 0',
                'i',
                [$now]
            );
            $this->write(
                'UPDATE `' . TableRegistry::EDGE_KEYS . '` SET expires_at = ? WHERE revoked_at = 0 AND expires_at = 0',
                'i',
                [$now + self::REPLACED_KEY_GRACE]
            );
            $this->write(
                'INSERT INTO `' . TableRegistry::EDGE_KEYS . '` (key_hash, key_prefix, created_by, created_at)'
                    . ' VALUES (?, ?, ?, ?)',
                'ssii',
                [hash('sha256', $key), substr($key, 0, strlen(self::PREFIX) + 6), $userId, $now]
            );

            return InstallTokenKey::ensureEdge($this->conn);
        });

        return ['key' => $key, 'install_token_key' => bin2hex($signing)];
    }

    /** Turns the edge off: ends every key now, and the tokens it signed. Answers how many keys were working. */
    public function revokeAll(int $now): int
    {
        return $this->conn->transaction(function () use ($now): int {
            $working = count($this->working($now));
            $this->write('UPDATE `' . TableRegistry::EDGE_KEYS . '` SET revoked_at = ? WHERE revoked_at = 0', 'i', [$now]);
            InstallTokenKey::deleteEdge($this->conn);
            EdgeConfig::forget($this->conn);

            return $working;
        });
    }

    /** Whether this install has an edge set up. */
    public function anyWorking(int $now): bool
    {
        return $this->working($now) !== [];
    }

    /**
     * The working keys, the active one first; none of them can be read back.
     *
     * @return list<array{status: string, key_prefix: string, created_at: int, last_used_at: ?int, expires_at: ?int}>
     */
    public function working(int $now): array
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT key_prefix, created_at, last_used_at, expires_at FROM `' . TableRegistry::EDGE_KEYS . '`'
                . ' WHERE revoked_at = 0 AND (expires_at = 0 OR expires_at > ?) ORDER BY expires_at = 0 DESC, edge_key_id DESC'
        );
        $this->conn->bind($stmt, 'i', [$now]);

        return array_map(self::shown(...), $this->conn->fetchAll($stmt));
    }

    /**
     * The key sent, when it is one that works, with its use noted.
     *
     * @return array{status: string, key_prefix: string, created_at: int, last_used_at: ?int, expires_at: ?int}|null
     */
    public function authenticate(string $key, int $now): ?array
    {
        if (preg_match(self::FORMAT, $key) !== 1) {
            return null;
        }
        $stmt = $this->conn->prepareWrite(
            'SELECT edge_key_id, key_prefix, created_at, last_used_at, expires_at FROM `' . TableRegistry::EDGE_KEYS . '`'
                . ' WHERE key_hash = ? AND revoked_at = 0 AND (expires_at = 0 OR expires_at > ?)'
        );
        $this->conn->bind($stmt, 'si', [hash('sha256', $key), $now]);
        $row = $this->conn->fetchOne($stmt);
        if ($row === null) {
            return null;
        }
        if ((int) $row['last_used_at'] <= $now - self::USE_STAMP_INTERVAL) {
            try {
                $this->write(
                    'UPDATE `' . TableRegistry::EDGE_KEYS . '` SET last_used_at = ? WHERE edge_key_id = ?',
                    'ii',
                    [$now, (int) $row['edge_key_id']]
                );
            } catch (\Throwable $e) {
                error_log('Prosper202 edge key: its use was not noted: ' . $e->getMessage());
            }
        }

        return self::shown($row);
    }

    /**
     * @param array<string, mixed> $row
     * @return array{status: string, key_prefix: string, created_at: int, last_used_at: ?int, expires_at: ?int}
     */
    private static function shown(array $row): array
    {
        $expires = (int) $row['expires_at'];
        $used = (int) $row['last_used_at'];

        return [
            'status' => $expires === 0 ? self::ACTIVE : self::REPLACED,
            'key_prefix' => (string) $row['key_prefix'],
            'created_at' => (int) $row['created_at'],
            'last_used_at' => $used === 0 ? null : $used,
            'expires_at' => $expires === 0 ? null : $expires,
        ];
    }

    /** @param list<int|string> $values */
    private function write(string $sql, string $types, array $values): void
    {
        $stmt = $this->conn->prepareWrite($sql);
        $this->conn->bind($stmt, $types, $values);
        $this->conn->executeUpdate($stmt);
    }
}
