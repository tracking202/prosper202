<?php

declare(strict_types=1);

namespace Prosper202\Ltv\Payback\Learning;

use Prosper202\Database\Connection;

/**
 * The fitted payback models (202_payback_learning): one row per account and
 * currency. A failure is recorded only where no fitted model is kept, so a
 * refresh that fails never takes away a model that worked.
 */
final class PaybackLearningStore
{
    public const string FITTED = 'fitted';
    public const string FAILED = 'failed';

    public function __construct(private readonly Connection $conn)
    {
    }

    /**
     * @return ?array{status: string, message: ?string, currency: string, model_version: int, fitted_at: int,
     *     data_through: int, fit_seconds: float, model: ?array<string, mixed>}
     */
    public function read(int $userId, string $currency): ?array
    {
        $stmt = $this->conn->prepareRead(
            'SELECT status, message, currency, model_version, fitted_at, data_through, fit_seconds, model
             FROM 202_payback_learning WHERE user_id = ? AND currency = ?'
        );
        $this->conn->bind($stmt, 'is', [$userId, $currency]);
        $row = $this->conn->fetchOne($stmt);
        if ($row === null) {
            return null;
        }
        $model = null;
        if ($row['model'] !== null) {
            try {
                $model = json_decode((string) $row['model'], true, 64, JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                throw new \UnexpectedValueException('The stored payback model is not valid JSON: ' . $e->getMessage(), 0, $e);
            }
            if (!is_array($model)) {
                throw new \UnexpectedValueException('The stored payback model is not an object');
            }
        }

        return [
            'status' => (string) $row['status'],
            'message' => $row['message'] === null ? null : (string) $row['message'],
            'currency' => (string) $row['currency'],
            'model_version' => (int) $row['model_version'],
            'fitted_at' => (int) $row['fitted_at'],
            'data_through' => (int) $row['data_through'],
            'fit_seconds' => (float) $row['fit_seconds'],
            'model' => $model,
        ];
    }

    /** @param array<string, mixed> $model */
    public function saveFitted(int $userId, string $currency, array $model, int $fittedAt, float $seconds): void
    {
        try {
            $json = json_encode($model, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        } catch (\JsonException $e) {
            throw new \UnexpectedValueException('The payback model could not be encoded: ' . $e->getMessage(), 0, $e);
        }
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO 202_payback_learning
                 (user_id, currency, model_version, status, message, fitted_at, data_through, tried_at, fit_seconds,
                  model)
             VALUES (?, ?, ?, ?, NULL, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE model_version = VALUES(model_version), status = VALUES(status), message = NULL,
                 fitted_at = VALUES(fitted_at), data_through = VALUES(data_through), tried_at = VALUES(tried_at),
                 fit_seconds = VALUES(fit_seconds), model = VALUES(model)'
        );
        $this->conn->bind($stmt, 'isisiiids', [
            $userId,
            $currency,
            PaybackLearner::MODEL_VERSION,
            self::FITTED,
            $fittedAt,
            (int) $model['now'],
            $fittedAt,
            round($seconds, 2),
            $json,
        ]);
        $this->conn->executeUpdate($stmt);
    }

    /** A failed fit, recorded where no fitted model is kept; a kept one stays. */
    public function saveFailed(int $userId, string $currency, string $message, int $at): void
    {
        $stmt = $this->conn->prepareWrite(
            "INSERT INTO 202_payback_learning
                 (user_id, currency, model_version, status, message, fitted_at, data_through, tried_at, fit_seconds,
                  model)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, NULL)
             ON DUPLICATE KEY UPDATE
                 tried_at = VALUES(tried_at),
                 message = IF(status = 'fitted', message, VALUES(message)),
                 fitted_at = IF(status = 'fitted', fitted_at, VALUES(fitted_at)),
                 data_through = IF(status = 'fitted', data_through, VALUES(data_through))"
        );
        $this->conn->bind($stmt, 'isissiii', [
            $userId,
            $currency,
            PaybackLearner::MODEL_VERSION,
            self::FAILED,
            mb_substr($message, 0, 500),
            $at,
            $at,
            $at,
        ]);
        $this->conn->executeUpdate($stmt);
    }

    /**
     * Accounts with Customer LTV revenue whose model is missing, of another
     * version or fitted before $before, least recently tried first: an
     * account whose fit keeps failing keeps its old fitted_at, and would
     * otherwise come first every hour and take the budget from the rest.
     *
     * @return list<int>
     */
    public function due(int $before, int $limit): array
    {
        $stmt = $this->conn->prepareRead(
            'SELECT u.user_id
             FROM 202_users u
             LEFT JOIN 202_payback_learning pl ON pl.user_id = u.user_id
             WHERE EXISTS (SELECT 1 FROM 202_revenue_events re WHERE re.user_id = u.user_id)
             GROUP BY u.user_id
             HAVING COALESCE(MAX(CASE WHEN pl.model_version = ? THEN pl.fitted_at END), 0) < ?
             ORDER BY COALESCE(MAX(pl.tried_at), 0), u.user_id
             LIMIT ?'
        );
        $this->conn->bind($stmt, 'iii', [PaybackLearner::MODEL_VERSION, $before, $limit]);
        $ids = [];
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $ids[] = (int) $row['user_id'];
        }

        return $ids;
    }
}
