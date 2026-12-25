<?php

declare(strict_types=1);

namespace Prosper202\Referral;

use Prosper202\Database\Connection;

/**
 * A merchant's published keys, read from its domain and kept an hour. A copy
 * up to a day old stands in while the domain cannot be read; past that a
 * revoked key could still be trusted, so nothing does.
 */
final class MerchantKeys
{
    private const FRESH = 3600;
    private const STALE = 86400;
    /** Seconds between tries for a domain that failed, or whose document lacks the key named. */
    private const RETRY = 60;
    private const SLOTS = 4096;

    public function __construct(private readonly Connection $conn, private readonly RemoteJson $remote = new RemoteJson())
    {
    }

    /**
     * @param string $keyId the key a document names: one the copy lacks is worth another read
     * @throws KeysUnavailable
     */
    public function of(string $domain, string $keyId, int $now): KeyDocument
    {
        $stmt = $this->conn->prepareWrite('SELECT document, fetched_at, tried_at FROM 202_referral_merchant_keys WHERE slot = ? AND domain = ?');
        $this->conn->bind($stmt, 'is', [self::slot($domain), $domain]);
        $row = $this->conn->fetchOne($stmt);
        $kept = $row === null || $row['document'] === null || (int) $row['fetched_at'] < $now - self::STALE
            ? null : KeyDocument::parse(json_decode((string) $row['document'], true));
        if ($kept !== null && (int) $row['fetched_at'] > $now - self::FRESH && $kept->has($keyId)) {
            return $kept;
        }
        if ($row !== null && (int) $row['tried_at'] > $now - self::RETRY) {
            return $kept ?? throw new KeysUnavailable($domain . '\'s keys could not be read a moment ago');
        }
        try {
            $read = $this->remote->keysOf($domain);
        } catch (KeysUnavailable $e) {
            $this->keep($domain, null, $now);

            return $kept ?? throw $e;
        }
        $this->keep($domain, $read['text'], $now);

        return $read['document'];
    }

    private function keep(string $domain, ?string $text, int $now): void
    {
        $stmt = $this->conn->prepareWrite(
            // Assigned left to right: the domain last, so the first two still compare with the slot's old one.
            'INSERT INTO 202_referral_merchant_keys (slot, domain, document, fetched_at, tried_at) VALUES (?, ?, ?, ?, ?)'
            . ' ON DUPLICATE KEY UPDATE document = IF(domain = VALUES(domain), COALESCE(VALUES(document), document), VALUES(document)),'
            . ' fetched_at = IF(domain = VALUES(domain), COALESCE(VALUES(fetched_at), fetched_at), VALUES(fetched_at)),'
            . ' tried_at = VALUES(tried_at), domain = VALUES(domain)'
        );
        $this->conn->bind($stmt, 'issii', [self::slot($domain), $domain, $text, $text === null ? null : $now, $now]);
        $this->conn->executeUpdate($stmt);
    }

    private static function slot(string $domain): int
    {
        return crc32($domain) % self::SLOTS;
    }
}
