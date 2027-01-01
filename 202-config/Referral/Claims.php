<?php

declare(strict_types=1);

namespace Prosper202\Referral;

use Prosper202\Database\Connection;

/**
 * Claims this install signs: the clicks an account sent to a merchant in a
 * period, with each one's commitment. Evidence for finding a gap, never a
 * reason to pay: it is the referrer's word.
 */
final class Claims
{
    public const MAX_CLICKS = 5000;
    /** Clicks this recent may not have their record yet. */
    public const SETTLE = 600;

    public function __construct(private readonly Connection $conn, private readonly ReferralKeys $keys)
    {
    }

    /**
     * @param non-empty-list<int> $campaignIds whose clicks went to the merchant
     * @return array{claim_id: int, clicks: int, without_record: int}
     * @throws InvalidDocument naming the field at fault
     */
    public function issue(
        int $userId,
        string $merchant,
        int $from,
        int $to,
        array $campaignIds,
        bool $withExcluded,
        int $now
    ): array {
        $in = implode(', ', array_fill(0, count($campaignIds), '?'));
        $stmt = $this->conn->prepareWrite(
            'SELECT DISTINCT c.click_id, r.record, r.commitment FROM 202_clicks c'
            . ' LEFT JOIN 202_ledger_records r ON r.click_id = c.click_id AND r.conv_id = 0 AND r.user_id = c.user_id'
            . " WHERE c.user_id = ? AND c.click_time >= ? AND c.click_time <= ? AND c.aff_campaign_id IN ($in)"
            . ($withExcluded ? '' : ' AND c.click_bot = 0 AND c.click_filtered = 0')
            . ' ORDER BY c.click_id LIMIT ' . (self::MAX_CLICKS + 1)
        );
        $this->conn->bind($stmt, 'iii' . str_repeat('i', count($campaignIds)), [$userId, $from, $to, ...$campaignIds]);
        $rows = $this->conn->fetchAll($stmt);
        if (count($rows) > self::MAX_CLICKS) {
            throw new InvalidDocument('time_to', 'the period holds more than ' . self::MAX_CLICKS . ' clicks; sign it in shorter periods');
        }
        $referrerId = $this->keys->ensure('api', $now);
        $clicks = [];
        foreach ($rows as $row) {
            if ($row['commitment'] === null) {
                continue;
            }
            $record = json_decode((string) $row['record'], true, 4, JSON_THROW_ON_ERROR);
            // A re-click keeps the record of its first visit: what was committed is what is claimed.
            if (!$withExcluded && ($record['bot'] || $record['filtered'])) {
                continue;
            }
            $clicks[] = [
                'click' => (int) $row['click_id'],
                'at' => (int) $record['at'],
                'commitment' => bin2hex((string) $row['commitment']),
                'token' => ReferralToken::issue($referrerId, (int) $row['click_id'], (string) $row['commitment']),
            ];
        }
        $without = count(array_filter($rows, static fn (array $row): bool => $row['commitment'] === null));
        if ($clicks === []) {
            throw new InvalidDocument('time_from', $without > 0
                ? 'none of the period\'s ' . $without . ' clicks has a ledger record, so there is nothing to sign'
                : 'the campaigns sent no clicks in the period' . ($withExcluded ? '' : ' that were not bots or filtered (include_excluded takes those too)'));
        }
        $envelope = $this->keys->sign(Envelope::CLAIM, json_encode([
            'v' => 1, 'referrer' => $referrerId, 'merchant' => $merchant, 'from' => $from, 'to' => $to,
            'issued_at' => $now, 'clicks' => $clicks,
        ], JSON_THROW_ON_ERROR), $now);
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO 202_referral_claims (user_id, merchant, period_from, period_to, clicks, envelope, issued_at)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $this->conn->bind($stmt, 'isiiisi', [
            $userId, $merchant, $from, $to, count($clicks), json_encode($envelope, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), $now,
        ]);

        return ['claim_id' => $this->conn->executeInsert($stmt), 'clicks' => count($clicks), 'without_record' => $without];
    }

    /** @return list<array<string, mixed>> newest first, without the documents */
    public function list(int $userId, int $limit): array
    {
        $stmt = $this->conn->prepareRead(
            'SELECT claim_id, merchant, period_from, period_to, clicks, issued_at FROM 202_referral_claims'
            . ' WHERE user_id = ? ORDER BY claim_id DESC LIMIT ?'
        );
        $this->conn->bind($stmt, 'ii', [$userId, $limit]);

        return array_map(self::shown(...), $this->conn->fetchAll($stmt));
    }

    /** @return array<string, mixed>|null with the signed document */
    public function get(int $userId, int $claimId): ?array
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT claim_id, merchant, period_from, period_to, clicks, issued_at, envelope FROM 202_referral_claims'
            . ' WHERE claim_id = ? AND user_id = ?'
        );
        $this->conn->bind($stmt, 'ii', [$claimId, $userId]);
        $row = $this->conn->fetchOne($stmt);

        return $row === null ? null
            : self::shown($row) + ['document' => json_decode((string) $row['envelope'], true, 8, JSON_THROW_ON_ERROR)];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function shown(array $row): array
    {
        return [
            'claim_id' => (int) $row['claim_id'], 'merchant' => (string) $row['merchant'], 'from' => (int) $row['period_from'],
            'to' => (int) $row['period_to'], 'clicks' => (int) $row['clicks'], 'issued_at' => (int) $row['issued_at'],
        ];
    }
}
