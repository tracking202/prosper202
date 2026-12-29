<?php

declare(strict_types=1);

namespace Prosper202\Home;

use Prosper202\Database\Connection;
use Prosper202\Database\Schema\TableRegistry;

/**
 * The offers as the ads host last gave them (202_home_offers, one row for
 * the install) and the ones each user has hidden (202_home_offer_answers).
 * All are read from the primary: each is read straight after it is written.
 *
 * @phpstan-import-type Offer from OfferPage
 * @phpstan-type Row array{offers: list<Offer>|null, fetched_at: int, attempted_at: int}
 */
final class OfferStore
{
    private const PARTS = ['key', 'from', 'title', 'text', 'button', 'url'];

    public function __construct(private readonly Connection $conn)
    {
    }

    /**
     * What is kept; null before the first attempt. Offers that do not read
     * are logged and read as none fetched, so they are asked for again.
     *
     * @return Row|null
     */
    public function read(): ?array
    {
        $stmt = $this->conn->prepareWrite('SELECT offers, fetched_at, attempted_at FROM '
            . TableRegistry::HOME_OFFERS . ' WHERE page_id = 1 LIMIT 1');
        $row = $this->conn->fetchOne($stmt);
        if ($row === null) {
            return null;
        }
        $offers = null;
        if ($row['offers'] !== null) {
            $offers = self::offers((string) $row['offers']);
            if ($offers === null) {
                error_log('Home offers: ' . TableRegistry::HOME_OFFERS . '.offers does not read; they are asked for again.');
            }
        }

        return [
            'offers' => $offers,
            'fetched_at' => (int) $row['fetched_at'],
            'attempted_at' => (int) $row['attempted_at'],
        ];
    }

    /**
     * Take the next attempt: true for one caller, false for any other until
     * the wait is over.
     */
    public function claim(int $now, int $wait): bool
    {
        $stmt = $this->conn->prepareWrite('INSERT IGNORE INTO ' . TableRegistry::HOME_OFFERS
            . ' (page_id, attempted_at) VALUES (1, 0)');
        $this->conn->executeUpdate($stmt);
        $stmt = $this->conn->prepareWrite('UPDATE ' . TableRegistry::HOME_OFFERS
            . ' SET attempted_at = ? WHERE page_id = 1 AND (attempted_at <= ? OR attempted_at > ?)');
        $this->conn->bind($stmt, 'iii', [$now, $now - $wait, $now]);

        return $this->conn->executeUpdate($stmt) === 1;
    }

    /** @param list<Offer> $offers */
    public function keep(array $offers, int $at): void
    {
        $stmt = $this->conn->prepareWrite('UPDATE ' . TableRegistry::HOME_OFFERS
            . ' SET offers = ?, fetched_at = ?, failure = NULL WHERE page_id = 1');
        $this->conn->bind($stmt, 'si', [
            json_encode($offers, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $at,
        ]);
        $this->conn->executeUpdate($stmt);
    }

    /** A failed attempt: the offers kept are left as they are. */
    public function fail(string $why): void
    {
        $stmt = $this->conn->prepareWrite('UPDATE ' . TableRegistry::HOME_OFFERS . ' SET failure = ? WHERE page_id = 1');
        $this->conn->bind($stmt, 's', [mb_substr($why, 0, 255)]);
        $this->conn->executeUpdate($stmt);
    }

    /** Whether the account's ad settings show offers, which they do until it hides them all. */
    public function wantedBy(int $accountId): bool
    {
        $stmt = $this->conn->prepareWrite('SELECT user_pref_ad_settings FROM ' . TableRegistry::USERS_PREF . ' WHERE user_id = ? LIMIT 1');
        $this->conn->bind($stmt, 'i', [$accountId]);

        return ($this->conn->fetchOne($stmt)['user_pref_ad_settings'] ?? null) !== 'hide_all';
    }

    /** @return list<string> the offers $userId does not see at $now */
    public function hidden(int $userId, int $now): array
    {
        $stmt = $this->conn->prepareWrite('SELECT offer_key FROM ' . TableRegistry::HOME_OFFER_ANSWERS
            . ' WHERE user_id = ? AND (hidden_until = 0 OR hidden_until > ?)');
        $this->conn->bind($stmt, 'ii', [$userId, $now]);

        return array_map(static fn (array $row): string => (string) $row['offer_key'], $this->conn->fetchAll($stmt));
    }

    /** @param int $until 0 for good */
    public function hide(int $userId, string $key, string $answer, int $until, int $at): void
    {
        $stmt = $this->conn->prepareWrite('INSERT INTO ' . TableRegistry::HOME_OFFER_ANSWERS
            . ' (user_id, offer_key, answer, hidden_until, answered_at) VALUES (?, ?, ?, ?, ?)'
            . ' ON DUPLICATE KEY UPDATE answer = VALUES(answer), hidden_until = VALUES(hidden_until),'
            . ' answered_at = VALUES(answered_at)');
        $this->conn->bind($stmt, 'issii', [$userId, $key, $answer, $until, $at]);
        $this->conn->executeUpdate($stmt);
    }

    /** @return list<Offer>|null */
    private static function offers(string $json): ?array
    {
        $list = json_decode($json, true, 4);
        if (!is_array($list) || !array_is_list($list)) {
            return null;
        }
        $offers = [];
        foreach ($list as $offer) {
            if (!is_array($offer) || array_keys($offer) !== self::PARTS || array_filter($offer, is_string(...)) !== $offer) {
                return null;
            }
            /** @var Offer $offer */
            $offers[] = $offer;
        }

        return $offers;
    }
}
