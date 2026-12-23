<?php

declare(strict_types=1);

namespace Prosper202\Referral;

use Prosper202\Database\Connection;

/**
 * The key registry: whose keys a referrer id names. An install that opens
 * its own answers from here; any install can ask another's through
 * resolve(). An id belongs to the first key it was made from, so nobody else
 * can register or change it.
 */
final class Registry
{
    private const REFRESH_AFTER = 86400;
    private const REFRESH_BATCH = 20;

    public function __construct(private readonly Connection $conn, private readonly RemoteJson $remote = new RemoteJson())
    {
    }

    /** @return array{referrer: string, domain: string, registered_at: int, checked_at: int, document: array<string, mixed>}|null */
    public function find(string $referrerId): ?array
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT referrer_id, domain, document, registered_at, checked_at FROM 202_referral_registry WHERE referrer_id = ?'
        );
        $this->conn->bind($stmt, 's', [$referrerId]);
        $row = $this->conn->fetchOne($stmt);

        return $row === null ? null : [
            'referrer' => (string) $row['referrer_id'], 'domain' => (string) $row['domain'],
            'registered_at' => (int) $row['registered_at'], 'checked_at' => (int) $row['checked_at'],
            'document' => json_decode((string) $row['document'], true, 16, JSON_THROW_ON_ERROR),
        ];
    }

    /**
     * Read a domain's key document and list it, or bring its entry up to
     * date; the referrer id. Another domain takes an id over only by
     * publishing the very first key it was made from.
     *
     * @throws KeysUnavailable
     * @throws InvalidDocument when the id is another key's
     */
    public function register(string $domain, int $now): string
    {
        $read = $this->remote->keysOf($domain);
        $id = $read['document']->referrerId;

        return $this->conn->transaction(function () use ($read, $id, $domain, $now): string {
            $stmt = $this->conn->prepareWrite('SELECT document FROM 202_referral_registry WHERE referrer_id = ? FOR UPDATE');
            $this->conn->bind($stmt, 's', [$id]);
            $row = $this->conn->fetchOne($stmt);
            if ($row !== null) {
                $listed = KeyDocument::parse(json_decode((string) $row['document'], true));
                if (!hash_equals($listed->firstKey(), $read['document']->firstKey())) {
                    throw new InvalidDocument('domain', 'publishes a key whose id ' . $id . ' is registered to another key');
                }
                if (!$read['document']->continues($listed)) {
                    throw new InvalidDocument('domain', 'publishes a key document older than the one registered for ' . $id);
                }
            }
            $stmt = $this->conn->prepareWrite(
                'INSERT INTO 202_referral_registry (referrer_id, domain, document, registered_at, checked_at, refresh_at)'
                . ' VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE domain = VALUES(domain), document = VALUES(document),'
                . ' checked_at = VALUES(checked_at), refresh_at = VALUES(refresh_at)'
            );
            $this->conn->bind($stmt, 'sssiii', [$id, $domain, $read['text'], $now, $now, $now + self::REFRESH_AFTER]);
            $this->conn->executeUpdate($stmt);

            return $id;
        });
    }

    /** Read again the entries checked longest ago, so a rotated or revoked key reaches whoever asks here. */
    public function refresh(int $now, int $deadline): int
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT referrer_id, domain FROM 202_referral_registry WHERE refresh_at <= ? ORDER BY refresh_at LIMIT ' . self::REFRESH_BATCH
        );
        $this->conn->bind($stmt, 'i', [$now]);
        $read = 0;
        foreach ($this->conn->fetchAll($stmt) as $row) {
            if (time() >= $deadline) {
                break;
            }
            $id = null;
            try {
                $id = $this->register((string) $row['domain'], $now);
                $read++;
            } catch (KeysUnavailable | InvalidDocument) {
                // Unreachable now, or not its keys any more: the entry stays, its checked_at says since when.
            }
            if ($id !== (string) $row['referrer_id']) {
                // Out of the next batch's way until tomorrow (CLAUDE.md #37).
                $this->postpone((string) $row['referrer_id'], $now);
            }
        }

        return $read;
    }

    /**
     * Whose keys an id names: this install's list, else the registry at
     * $url, whose answer is checked rather than trusted.
     *
     * @return array{source: string, referrer: string, domain: string|null, document: array<string, mixed>}|null
     * @throws KeysUnavailable
     */
    public function resolve(string $referrerId, ?string $url): ?array
    {
        $own = $this->find($referrerId);
        if ($own !== null) {
            return ['source' => 'this install', 'referrer' => $referrerId, 'domain' => $own['domain'], 'document' => $own['document']];
        }
        if ($url === null) {
            return null;
        }
        $answer = $this->remote->ask(rtrim($url, '/') . '/' . $referrerId);
        if ($answer['status'] === 404) {
            return null;
        }
        $entry = is_array($answer['body']) ? ($answer['body']['data'] ?? null) : null;
        if ($answer['status'] !== 200 || !is_array($entry)) {
            throw new KeysUnavailable('the registry answered HTTP ' . $answer['status'] . ' without an entry');
        }
        try {
            $document = KeyDocument::parse($entry['document'] ?? null);
        } catch (InvalidDocument $e) {
            throw new KeysUnavailable('the registry\'s key document is not valid: ' . $e->getMessage(), 0, $e);
        }
        if ($document->referrerId !== $referrerId) {
            throw new KeysUnavailable('the registry answered with the keys of ' . $document->referrerId);
        }
        $domain = $entry['domain'] ?? null;

        return [
            'source' => (string) parse_url($url, PHP_URL_HOST), 'referrer' => $referrerId,
            'domain' => is_string($domain) && MerchantDomain::isOne($domain) ? $domain : null, 'document' => $entry['document'],
        ];
    }

    private function postpone(string $referrerId, int $now): void
    {
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO 202_referral_registry (referrer_id, domain, document, registered_at, checked_at, refresh_at)'
            . ' SELECT referrer_id, domain, document, registered_at, checked_at, refresh_at FROM 202_referral_registry WHERE referrer_id = ?'
            . ' ON DUPLICATE KEY UPDATE refresh_at = ?'
        );
        $this->conn->bind($stmt, 'si', [$referrerId, $now + self::REFRESH_AFTER]);
        $this->conn->executeUpdate($stmt);
    }
}
