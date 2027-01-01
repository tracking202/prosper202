<?php

declare(strict_types=1);

namespace Prosper202\Edge;

use Prosper202\Database\Connection;

/**
 * Which configuration an edge should be redirecting from. The edge asks for
 * the version every POLL_EVERY seconds and fetches the snapshot when it
 * differs from the one it holds; a version is published once the oldest
 * change noted (ConfigChanges) is GATHER seconds old, so one save of many
 * statements, or several in a row, are one snapshot.
 *
 * A version is compared for equality only. It is no counter: a database put
 * back from a backup would count to the same number with other contents.
 */
final class EdgeConfig
{
    public const GATHER = 5;
    /** What the contract asks of the edge. */
    public const POLL_EVERY = 10;
    /** Seconds until a change reaches a visitor, at most, as Setup says. */
    public const REACHES_IN = self::GATHER + self::POLL_EVERY;

    /** Seconds between two comparisons of the published snapshot with the tables, for a change no note tells of. */
    public const CHECK_EVERY = 600;

    /** Notes one publication takes; the rest are due at the next. */
    private const MOST_NOTES = 20000;

    public function __construct(private readonly Connection $conn)
    {
    }

    /** @return array{version: string, published_at: int} */
    public function version(int $now): array
    {
        // Read before the notes: a poll that publishes in between is seen by publish().
        $held = $this->held();
        $notes = $this->conn->fetchAll($this->conn->prepareWrite(
            'SELECT change_id, changed_at FROM 202_edge_config_changes ORDER BY change_id LIMIT ' . self::MOST_NOTES
        ));
        $ages = array_map(static fn (array $note): int => $now - (int) $note['changed_at'], $notes);
        // One from the future is a clock set back: not waited for.
        $due = $notes !== [] && (max($ages) >= self::GATHER || min($ages) < 0);
        if (!$due && $held !== null) {
            if ($held['checked_at'] > $now - self::CHECK_EVERY && $held['checked_at'] <= $now) {
                return ['version' => $held['version'], 'published_at' => $held['published_at']];
            }
            if ($held['digest'] !== null && $this->digest() === $held['digest']) {
                $this->write('UPDATE 202_edge_config SET checked_at = ? WHERE config_id = 1 AND version = ?', 'is', [$now, $held['version']]);

                return ['version' => $held['version'], 'published_at' => $held['published_at']];
            }
        }

        return $this->publish(array_map(static fn (array $note): int => (int) $note['change_id'], $notes), $held['version'] ?? '', $now);
    }

    /**
     * The snapshot of the version published, as JSON in a stream at its start.
     *
     * @return array{version: string, stream: resource, bytes: int}
     */
    public function snapshot(string $installId, int $now): array
    {
        $stream = fopen('php://temp/maxmemory:' . 4 * 1048576, 'w+b');
        if ($stream === false) {
            throw new \RuntimeException('No temporary stream for the edge\'s configuration');
        }
        $this->version($now);
        [$version, $digest] = $this->conn->transaction(function () use ($stream, $installId): array {
            // The first read, so what follows is no older than the version it is sent under.
            $held = $this->conn->fetchOne($this->conn->prepareWrite(
                'SELECT version, published_at FROM 202_edge_config WHERE config_id = 1'
            )) ?? throw new \RuntimeException('No edge configuration is published');
            self::put($stream, '{"data":{' . substr((string) json_encode([
                'version' => (string) $held['version'],
                'published_at' => (int) $held['published_at'],
                'install_id' => $installId,
            ], JSON_THROW_ON_ERROR), 1, -1));
            $digest = (new EdgeSnapshot($this->conn))->write(static fn (string $json) => self::put($stream, $json));
            self::put($stream, '}}');

            return [(string) $held['version'], $digest];
        });
        $this->write('UPDATE 202_edge_config SET digest = ? WHERE config_id = 1 AND version = ?', 'ss', [$digest, $version]);
        $bytes = ftell($stream);
        if ($bytes === false || !rewind($stream)) {
            throw new \RuntimeException('The edge\'s configuration could not be read back');
        }

        return ['version' => $version, 'stream' => $stream, 'bytes' => $bytes];
    }

    /** With no edge there is nothing published; the change notes stop with its secret (ConfigChanges). */
    public static function forget(Connection $conn): void
    {
        $conn->executeUpdate($conn->prepareWrite('DELETE FROM 202_edge_config_changes'));
        $conn->executeUpdate($conn->prepareWrite('DELETE FROM 202_edge_config'));
    }

    private function digest(): string
    {
        return $this->conn->transaction(fn (): string => (new EdgeSnapshot($this->conn))->write(static function (string $json): void {
        }));
    }

    /**
     * @param list<int> $notes the notes this version answers; one committed since stays for the next
     * @return array{version: string, published_at: int}
     */
    private function publish(array $notes, string $was, int $now): array
    {
        if ($was === '') {
            $this->write('INSERT IGNORE INTO 202_edge_config (config_id) VALUES (1)', '', []);
        }

        return $this->conn->transaction(function () use ($notes, $was, $now): array {
            $row = $this->conn->fetchOne($this->conn->prepareWrite(
                'SELECT version, published_at FROM 202_edge_config WHERE config_id = 1 FOR UPDATE'
            )) ?? throw new \RuntimeException('The edge configuration\'s row is gone');
            if ((string) $row['version'] !== $was) {
                return ['version' => (string) $row['version'], 'published_at' => (int) $row['published_at']];
            }
            if ($notes !== []) {
                $this->write(
                    'DELETE FROM 202_edge_config_changes WHERE change_id IN (' . implode(', ', array_fill(0, count($notes), '?')) . ')',
                    str_repeat('i', count($notes)),
                    $notes
                );
            }
            $version = $now . '-' . bin2hex(random_bytes(6));
            $this->write(
                'UPDATE 202_edge_config SET version = ?, published_at = ?, checked_at = ?, digest = NULL WHERE config_id = 1',
                'sii',
                [$version, $now, $now]
            );

            return ['version' => $version, 'published_at' => $now];
        });
    }

    /** @return array{version: string, published_at: int, checked_at: int, digest: ?string}|null null before the first */
    private function held(): ?array
    {
        $row = $this->conn->fetchOne($this->conn->prepareWrite(
            'SELECT version, published_at, checked_at, digest FROM 202_edge_config WHERE config_id = 1'
        ));

        return $row === null || (string) $row['version'] === '' ? null : [
            'version' => (string) $row['version'],
            'published_at' => (int) $row['published_at'],
            'checked_at' => (int) $row['checked_at'],
            'digest' => $row['digest'] === null ? null : (string) $row['digest'],
        ];
    }

    /** @param resource $stream */
    private static function put($stream, string $json): void
    {
        if (fwrite($stream, $json) !== strlen($json)) {
            throw new \RuntimeException('The edge\'s configuration could not be kept in the temporary folder: is the disk full?');
        }
    }

    /** @param list<int|string> $values */
    private function write(string $sql, string $types, array $values): void
    {
        $stmt = $this->conn->prepareWrite($sql);
        $this->conn->bind($stmt, $types, $values);
        $this->conn->executeUpdate($stmt);
    }
}
