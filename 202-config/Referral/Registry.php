<?php

declare(strict_types=1);

namespace Prosper202\Referral;

use Prosper202\Database\Connection;

/**
 * The key registry: whose keys a referrer id names. An install that opens
 * its own answers from here; any install can ask another's through
 * resolve(). An id belongs to the first key it was made from, and only the
 * holder of its newest key can list it or move it to another domain.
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
     * List the keys of whoever signed $said at the domain it names; the
     * referrer id. A key document is public, so without that signature a copy
     * on another domain would do.
     *
     * @throws KeysUnavailable
     * @throws InvalidDocument when the id stays as it is
     */
    public function register(Registration $said, int $now): string
    {
        $id = $said->referrerId;
        $read = $this->remote->keysOf($said->domain);
        if (!$said->isSignedBy($read['document'])) {
            throw new InvalidDocument('domain', 'publishes no key document of ' . $id . ' whose newest key signed this registration');
        }
        // A key replaced after it leaked still signs: the domain left behind may already publish its successor.
        $before = $this->find($id)['domain'] ?? null;
        $there = $before === null || $before === $said->domain ? null : $this->publishedAt($before);

        return $this->conn->transaction(function () use ($said, $id, $read, $before, $there, $now): string {
            $listed = $this->locked($id);
            if ($listed !== null) {
                $why = self::refusal($listed, $said, $read['document'], $before, $there);
                if ($why !== null) {
                    throw new InvalidDocument('domain', $why);
                }
            }
            $this->write($id, $said->domain, $read['text'], $now, max($said->at, $listed['signed_at'] ?? 0));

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
            if ($this->reread((string) $row['referrer_id'], (string) $row['domain'], $now)) {
                $read++;
            } else {
                // Unreachable now, or not its keys any more: the entry stays, its checked_at says since when, and
                // it is out of the next batch's way until tomorrow (CLAUDE.md #37).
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

    /**
     * Why the entry stays as it is; null when $said may change it.
     *
     * @param array{domain: string, document: KeyDocument, signed_at: int} $listed
     */
    private static function refusal(array $listed, Registration $said, KeyDocument $read, ?string $before, ?KeyDocument $there): ?string
    {
        $id = $said->referrerId;
        if (!hash_equals($listed['document']->firstKey(), $read->firstKey())) {
            return 'publishes a key whose id ' . $id . ' is registered to another key';
        }
        $moves = $listed['domain'] !== $said->domain;
        if ($moves && $listed['domain'] !== $before) {
            return 'was registered at the same moment as another domain for ' . $id . '; register again';
        }
        if ($moves && $said->at <= $listed['signed_at']) {
            return 'has a registration signed before the one listed for ' . $id . '; register again';
        }
        // "revoked" is not signed. After a move the domain left behind, which may be anyone's now, has no say in it.
        $holds = $moves ? $read->keeps($listed['document']) : $read->continues($listed['document']);
        if (!$holds || ($there !== null && $there->keeps($listed['document']) && !$read->keeps($there))) {
            return 'publishes a key document older than the one registered for ' . $id;
        }

        return null;
    }

    private function publishedAt(string $domain): ?KeyDocument
    {
        try {
            return $this->remote->keysOf($domain)['document'];
        } catch (KeysUnavailable) {
            return null;
        }
    }

    /** Bring an entry up to date from the domain it is listed at; whether that worked. */
    private function reread(string $id, string $domain, int $now): bool
    {
        try {
            $read = $this->remote->keysOf($domain);
        } catch (KeysUnavailable) {
            return false;
        }

        return $this->conn->transaction(function () use ($id, $domain, $read, $now): bool {
            $listed = $this->locked($id);
            if ($listed === null || $listed['domain'] !== $domain || !$read['document']->continues($listed['document'])) {
                return false;
            }
            $this->write($id, $domain, $read['text'], $now, $listed['signed_at']);

            return true;
        });
    }

    /** @return array{domain: string, document: KeyDocument, signed_at: int}|null */
    private function locked(string $id): ?array
    {
        $stmt = $this->conn->prepareWrite('SELECT domain, document, signed_at FROM 202_referral_registry WHERE referrer_id = ? FOR UPDATE');
        $this->conn->bind($stmt, 's', [$id]);
        $row = $this->conn->fetchOne($stmt);

        return $row === null ? null : [
            'domain' => (string) $row['domain'], 'signed_at' => (int) $row['signed_at'],
            'document' => KeyDocument::parse(json_decode((string) $row['document'], true)),
        ];
    }

    private function write(string $id, string $domain, string $document, int $now, int $signedAt): void
    {
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO 202_referral_registry (referrer_id, domain, document, signed_at, registered_at, checked_at, refresh_at)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE domain = VALUES(domain), document = VALUES(document),'
            . ' signed_at = VALUES(signed_at), checked_at = VALUES(checked_at), refresh_at = VALUES(refresh_at)'
        );
        $this->conn->bind($stmt, 'sssiiii', [$id, $domain, $document, $signedAt, $now, $now, $now + self::REFRESH_AFTER]);
        $this->conn->executeUpdate($stmt);
    }

    private function postpone(string $referrerId, int $now): void
    {
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO 202_referral_registry (referrer_id, domain, document, signed_at, registered_at, checked_at, refresh_at)'
            . ' SELECT referrer_id, domain, document, signed_at, registered_at, checked_at, refresh_at FROM 202_referral_registry WHERE referrer_id = ?'
            . ' ON DUPLICATE KEY UPDATE refresh_at = ?'
        );
        $this->conn->bind($stmt, 'si', [$referrerId, $now + self::REFRESH_AFTER]);
        $this->conn->executeUpdate($stmt);
    }
}
