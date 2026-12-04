<?php

declare(strict_types=1);

namespace Prosper202\Report\Fatigue\Learning;

use Prosper202\Database\Connection;
use Prosper202\Database\Schema\TableRegistry;

/**
 * Each account's learned fatigue settings (FatigueLearner::learn()'s
 * answer), one row per account and source of ads, in 202_fatigue_learning.
 *
 * The answer is kept as JSON with its infinities written as "INF" and
 * "-INF", the one string either holds; an answer of another learner version
 * reads as none, so it is learned again.
 */
final class FatigueLearningStore
{
    /** The spend ledger's ads, read by clicks per impression (GET /reports/fatigue?by=ad). */
    public const string LEDGER = 'ledger';

    /** Days after which a learning is done again. */
    public const int REFRESH_DAYS = 7;

    /** Days the ledger must have shown impressions in for an account to be learned. */
    public const int ACTIVE_DAYS = 30;

    public function __construct(private readonly Connection $conn)
    {
    }

    /**
     * @return ?array{learned_at: int, history_from: int, history_to: int, learned: array<string, mixed>}
     *   null: never learned, or learned by another version
     */
    public function find(int $userId, string $source): ?array
    {
        $stmt = $this->conn->prepareRead(
            'SELECT learned_at, learner_version, history_from, history_to, result FROM ' . TableRegistry::FATIGUE_LEARNING
            . ' WHERE user_id = ? AND source = ?'
        );
        $this->conn->bind($stmt, 'is', [$userId, $source]);
        $row = $this->conn->fetchOne($stmt);
        if ($row === null || (int) $row['learner_version'] !== FatigueLearner::VERSION) {
            return null;
        }
        try {
            $learned = json_decode((string) $row['result'], true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \UnexpectedValueException("The fatigue learning stored for account $userId is not JSON", 0, $e);
        }
        if (!is_array($learned) || ($learned['version'] ?? null) !== FatigueLearner::VERSION) {
            throw new \UnexpectedValueException("The fatigue learning stored for account $userId is not a learner's answer");
        }
        array_walk_recursive($learned, static function (mixed &$v): void {
            if ($v === 'INF' || $v === '-INF') {
                $v = $v === 'INF' ? INF : -INF;
            }
        });

        return [
            'learned_at' => (int) $row['learned_at'],
            'history_from' => (int) $row['history_from'],
            'history_to' => (int) $row['history_to'],
            'learned' => $learned,
        ];
    }

    /** @param array<string, mixed> $learned FatigueLearner::learn()'s answer */
    public function save(int $userId, string $source, array $learned, int $historyFrom, int $historyTo, int $now): void
    {
        array_walk_recursive($learned, static function (mixed &$v): void {
            if (is_float($v) && !is_finite($v)) {
                if (is_nan($v)) {
                    throw new \UnexpectedValueException('A fatigue learning holds a figure that is not a number');
                }
                $v = $v > 0 ? 'INF' : '-INF';
            }
        });
        $json = json_encode($learned, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO ' . TableRegistry::FATIGUE_LEARNING
            . ' (user_id, source, learned_at, learner_version, history_from, history_to, basis, result)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            . ' ON DUPLICATE KEY UPDATE learned_at = VALUES(learned_at), learner_version = VALUES(learner_version),'
            . ' history_from = VALUES(history_from), history_to = VALUES(history_to), basis = VALUES(basis),'
            . ' result = VALUES(result)'
        );
        $this->conn->bind($stmt, 'isiiiiss', [
            $userId, $source, $now, FatigueLearner::VERSION, $historyFrom, $historyTo, (string) $learned['basis'], $json,
        ]);
        $this->conn->executeUpdate($stmt);
    }

    /**
     * The active accounts whose ledger showed impressions in the last
     * ACTIVE_DAYS and whose learning is missing, of another version or
     * REFRESH_DAYS old, the longest waiting first.
     *
     * @return list<int>
     */
    public function due(int $now, int $limit): array
    {
        $stmt = $this->conn->prepareRead(
            // Table names written out so AccountScopedJoinTest reads the ties.
            'SELECT u.user_id FROM 202_users u'
            . ' LEFT JOIN 202_fatigue_learning f ON f.user_id = u.user_id AND f.source = ?'
            . ' WHERE u.user_active = 1 AND u.user_deleted = 0'
            . ' AND (f.user_id IS NULL OR f.learned_at < ? OR f.learner_version <> ?)'
            . ' AND EXISTS (SELECT 1 FROM 202_spend_ledger l'
            . ' WHERE l.user_id = u.user_id AND l.hour_start >= ? AND l.impressions > 0)'
            . ' ORDER BY COALESCE(f.learned_at, 0), u.user_id LIMIT ?'
        );
        $this->conn->bind($stmt, 'siiii', [
            self::LEDGER, $now - self::REFRESH_DAYS * 86400, FatigueLearner::VERSION, $now - self::ACTIVE_DAYS * 86400, $limit,
        ]);

        return array_map(static fn (array $r): int => (int) $r['user_id'], $this->conn->fetchAll($stmt));
    }
}
