<?php

declare(strict_types=1);

namespace Prosper202\Consent;

use Prosper202\Database\Connection;
use Prosper202\Database\Schema\TableRegistry;

/**
 * The record of each consent choice made on an account's landing pages
 * (202_consent_records), and the wording each banner choice was made under
 * (202_consent_notices).
 */
final class ConsentRecords
{
    public function __construct(private readonly Connection $conn)
    {
    }

    /**
     * Record one choice. The notice is kept only when it is one the account
     * showed: its current wording (stored now, once) or a wording stored
     * before. A hash the page sent that is neither is not one the record can
     * show, so the record names none.
     */
    public function record(
        int $userId,
        int $clickId,
        int $landingPageId,
        string $choice,
        string $source,
        ?string $noticeHash,
        int $now
    ): void {
        if (!in_array($choice, ConsentIntake::CHOICES, true) || !in_array($source, ConsentIntake::SOURCES, true)) {
            throw new \InvalidArgumentException('Not a consent choice or source: ' . $choice . ' / ' . $source);
        }
        $notice = $noticeHash !== null ? $this->knownNotice($userId, $noticeHash, $now) : null;
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO `' . TableRegistry::CONSENT_RECORDS . '`'
            . ' (user_id, click_id, landing_page_id, choice, source, notice_hash, created_at)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $this->conn->bind($stmt, 'iiisssi', [$userId, $clickId, $landingPageId, $choice, $source, $notice, $now]);
        $this->conn->executeUpdate($stmt);
    }

    /**
     * The account's choices since $since, by choice: Personal settings'
     * counts. A failed read throws.
     *
     * @return array<string, int> choice => count, every choice present
     */
    public function countsSince(int $userId, int $since): array
    {
        $stmt = $this->conn->prepareRead(
            'SELECT choice, COUNT(*) AS n FROM `' . TableRegistry::CONSENT_RECORDS . '`'
            . ' WHERE user_id = ? AND created_at >= ? GROUP BY choice'
        );
        $this->conn->bind($stmt, 'ii', [$userId, $since]);
        $counts = array_fill_keys(ConsentIntake::CHOICES, 0);
        foreach ($this->conn->fetchAll($stmt) as $row) {
            if (isset($counts[$row['choice']])) {
                $counts[$row['choice']] = (int) $row['n'];
            }
        }

        return $counts;
    }

    private function knownNotice(int $userId, string $noticeHash, int $now): ?string
    {
        $current = BannerSettings::forAccount($this->conn, $userId);
        if (hash_equals($current->noticeHash(), $noticeHash)) {
            $stmt = $this->conn->prepareWrite(
                'INSERT IGNORE INTO `' . TableRegistry::CONSENT_NOTICES . '` (user_id, notice_hash, notice, first_seen)'
                . ' VALUES (?, ?, ?, ?)'
            );
            $this->conn->bind($stmt, 'issi', [$userId, $noticeHash, $current->noticeJson(), $now]);
            $this->conn->executeUpdate($stmt);

            return $noticeHash;
        }
        // On the write handle: the wording may have been stored moments ago.
        $stmt = $this->conn->prepareWrite(
            'SELECT 1 AS known FROM `' . TableRegistry::CONSENT_NOTICES . '`'
            . ' WHERE user_id = ? AND notice_hash = ? LIMIT 1'
        );
        $this->conn->bind($stmt, 'is', [$userId, $noticeHash]);

        return $this->conn->fetchOne($stmt) !== null ? $noticeHash : null;
    }
}
