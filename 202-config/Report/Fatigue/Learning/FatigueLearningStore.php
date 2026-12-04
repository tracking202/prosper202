<?php

declare(strict_types=1);

namespace Prosper202\Report\Fatigue\Learning;

use Prosper202\Database\Connection;
use Prosper202\Database\Schema\TableRegistry;

/**
 * Each account's learned fatigue settings (FatigueLearner::conclude()'s
 * answer, its observation for the install's pool among them), one row per
 * account and source of ads, in 202_fatigue_learning.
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

    /** Other accounts' observations a learning pools at most, the newest first. */
    public const int POOL_MAX = 200;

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
        $learned = self::decode((string) $row['result'], $userId);

        return [
            'learned_at' => (int) $row['learned_at'],
            'history_from' => (int) $row['history_from'],
            'history_to' => (int) $row['history_to'],
            'learned' => $learned,
        ];
    }

    /**
     * Every other active, undeleted account's observation
     * (FatigueLearner::observe()) from its latest learning of this version,
     * for the install's pool (FatigueInstallPool): the newest POOL_MAX, by
     * account. This reads across accounts on purpose, and takes only the
     * observation, which holds estimates and graded forecasts as numbers: no
     * ad name, count or figure of another account's reaches this one's
     * answer except through the pooled prior and range.
     *
     * Another account's malformed row is left out of the pool and logged
     * (its account and the field, no values), since this account cannot
     * repair it; the account's own row is read strictly by find().
     *
     * @return array<int, array{raw: ?array<string, mixed>, forecasts: list<array{0: float, 1: float, 2: float}>}>
     */
    public function observations(string $source, int $exceptUserId): array
    {
        $stmt = $this->conn->prepareRead(
            // Table names written out so AccountScopedJoinTest reads the tie.
            'SELECT f.user_id, f.result FROM 202_fatigue_learning f'
            . ' JOIN 202_users u ON u.user_id = f.user_id AND u.user_active = 1 AND u.user_deleted = 0'
            . ' WHERE f.source = ? AND f.learner_version = ? AND f.user_id <> ?'
            . ' ORDER BY f.learned_at DESC, f.user_id LIMIT ?'
        );
        $this->conn->bind($stmt, 'siii', [$source, FatigueLearner::VERSION, $exceptUserId, self::POOL_MAX]);
        $out = [];
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $userId = (int) $row['user_id'];
            [$seen, $fault] = self::foreignObservation((string) $row['result']);
            if ($seen === null) {
                error_log('p202 fatigue learning: account ' . $userId . '\'s stored learning is left out of the'
                    . ' install\'s pool: its ' . $fault . ' is malformed');
                continue;
            }
            $out[$userId] = $seen;
        }

        return $out;
    }

    /**
     * Another account's stored answer read for its observation alone, or the
     * first field that cannot be read as FatigueInstallPool reads it.
     *
     * @return array{0: ?array{raw: ?array<string, mixed>, forecasts: list<array{0: float, 1: float, 2: float}>}, 1: ?string}
     */
    public static function foreignObservation(string $json): array
    {
        try {
            $learned = self::decode($json, 0);
        } catch (\UnexpectedValueException) {
            return [null, 'result'];
        }
        $seen = $learned['observation'] ?? null;
        if (!is_array($seen)) {
            return [null, 'observation'];
        }
        $raw = array_key_exists('raw', $seen) ? $seen['raw'] : false;
        if ($raw !== null) {
            if (!is_array($raw)) {
                return [null, 'observation.raw'];
            }
            if (!is_int($raw['samples'] ?? null) || $raw['samples'] < 0) {
                return [null, 'observation.raw.samples'];
            }
            foreach (['lphi', 'tau2'] as $k) {
                if (!self::finitePair($raw[$k] ?? null)) {
                    return [null, 'observation.raw.' . $k];
                }
            }
            if (!self::isNumber($raw['phi_weight'] ?? null) || !is_finite((float) $raw['phi_weight'])) {
                return [null, 'observation.raw.phi_weight'];
            }
            $weekday = array_key_exists('weekday', $raw) ? $raw['weekday'] : false;
            if ($weekday !== null && !(is_array($weekday) && array_is_list($weekday) && count($weekday) === 2
                && self::finiteList($weekday[0], 7) && self::finiteList($weekday[1], 7))) {
                return [null, 'observation.raw.weekday'];
            }
        }
        $forecasts = $seen['forecasts'] ?? null;
        if (!is_array($forecasts) || !array_is_list($forecasts)) {
            return [null, 'observation.forecasts'];
        }
        foreach ($forecasts as $f) {
            if (!is_array($f) || !array_is_list($f) || count($f) !== 3 || !self::isNumber($f[0])
                || !self::isNumber($f[1]) || !self::isNumber($f[2])) {
                return [null, 'observation.forecasts'];
            }
        }

        return [['raw' => $raw, 'forecasts' => $forecasts], null];
    }

    private static function isNumber(mixed $v): bool
    {
        return is_int($v) || is_float($v);
    }

    private static function finitePair(mixed $v): bool
    {
        return self::finiteList($v, 2);
    }

    private static function finiteList(mixed $v, int $n): bool
    {
        if (!is_array($v) || !array_is_list($v) || count($v) !== $n) {
            return false;
        }
        foreach ($v as $x) {
            if (!self::isNumber($x) || !is_finite((float) $x)) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string, mixed> $learned FatigueLearner::conclude()'s answer */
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

    /** @return array<string, mixed> */
    private static function decode(string $json, int $userId): array
    {
        try {
            $learned = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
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

        return $learned;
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
