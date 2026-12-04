<?php

declare(strict_types=1);

namespace Prosper202\Ltv\Payback\Learning;

use Prosper202\Database\Connection;

/**
 * The fitted payback models (202_payback_learning): one row per account and
 * currency. A failure never takes away a model that worked: it is counted
 * (failures, the reason in failure) beside the kept model, and the
 * maintenance backs off by the count (backoffSeconds()).
 */
final class PaybackLearningStore
{
    public const string FITTED = 'fitted';
    public const string FAILED = 'failed';

    /** A row whose first fit is running: nothing fitted or failed yet. */
    public const string PENDING = 'pending';

    public const string BY_MAINTENANCE = 'maintenance';
    public const string BY_REQUEST = 'request';

    /** After a failed fit the maintenance waits an hour, then twice as long after each further one, up to a day. */
    public const int BACKOFF_FIRST_SECONDS = 3600;
    public const int BACKOFF_MAX_SECONDS = 86400;

    /** The maintenance runs hourly but not to the second: a wait this close to over counts as over. */
    public const int BACKOFF_SLACK_SECONDS = 300;

    public function __construct(private readonly Connection $conn)
    {
    }

    /**
     * How long the maintenance waits after $failures failed fits in a row:
     * 1h, 2h, 4h ... up to a day; 0 with none. The SQL in due() is the same
     * rule (PaybackLearningIntegrationTest compares them).
     */
    public static function backoffSeconds(int $failures): int
    {
        if ($failures <= 0) {
            return 0;
        }

        return min(self::BACKOFF_MAX_SECONDS, self::BACKOFF_FIRST_SECONDS << min($failures - 1, 6));
    }

    /**
     * @return ?array{status: string, message: ?string, currency: string, model_version: int, fitted_at: int,
     *     data_through: int, fit_seconds: float, model: ?array<string, mixed>, tried_at: int, failures: int,
     *     failure: ?string}
     */
    public function read(int $userId, string $currency): ?array
    {
        $stmt = $this->conn->prepareRead(
            'SELECT status, message, currency, model_version, fitted_at, data_through, fit_seconds, model, tried_at,
                    failures, failure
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
            'tried_at' => (int) $row['tried_at'],
            'failures' => (int) $row['failures'],
            'failure' => $row['failure'] === null ? null : (string) $row['failure'],
        ];
    }

    /**
     * Names the fit about to run, for the answer to a second one: a row is
     * made for an account with none yet ('pending', which reads as no model).
     * Called while holding the account's fit lock.
     */
    public function markRunning(int $userId, string $currency, string $by, int $since): void
    {
        $stmt = $this->conn->prepareWrite(
            "INSERT INTO 202_payback_learning
                 (user_id, currency, model_version, status, message, fitted_at, data_through, tried_at, fit_seconds,
                  model, running_by, running_since)
             VALUES (?, ?, ?, ?, NULL, 0, 0, 0, 0, NULL, ?, ?)
             ON DUPLICATE KEY UPDATE running_by = VALUES(running_by), running_since = VALUES(running_since)"
        );
        $this->conn->bind($stmt, 'isissi', [$userId, $currency, PaybackLearner::MODEL_VERSION, self::PENDING, $by,
            $since]);
        $this->conn->executeUpdate($stmt);
    }

    /**
     * The running fit's mark (markRunning()), or nulls where none is kept.
     *
     * @return array{by: ?string, since: ?int}
     */
    public function running(int $userId, string $currency): array
    {
        $stmt = $this->conn->prepareRead(
            'SELECT running_by, running_since FROM 202_payback_learning WHERE user_id = ? AND currency = ?'
        );
        $this->conn->bind($stmt, 'is', [$userId, $currency]);
        $row = $this->conn->fetchOne($stmt);
        if ($row === null || (string) $row['running_by'] === '' || (int) $row['running_since'] === 0) {
            return ['by' => null, 'since' => null];
        }

        return ['by' => (string) $row['running_by'], 'since' => (int) $row['running_since']];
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
                 fit_seconds = VALUES(fit_seconds), model = VALUES(model), failures = 0, failure = NULL,
                 running_by = \'\', running_since = 0'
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

    /**
     * A failed fit: counted, with its reason (shown to the account, so the
     * caller passes words meant for it, not the error's own), beside a kept
     * model, which stays. Without one the row reads as failed.
     */
    public function saveFailed(int $userId, string $currency, string $reason, int $at): void
    {
        $reason = mb_substr($reason, 0, 200);
        $stmt = $this->conn->prepareWrite(
            "INSERT INTO 202_payback_learning
                 (user_id, currency, model_version, status, message, fitted_at, data_through, tried_at, fit_seconds,
                  model, failures, failure)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, NULL, 1, ?)
             ON DUPLICATE KEY UPDATE
                 message = IF(status = 'fitted', message, VALUES(message)),
                 fitted_at = IF(status = 'fitted', fitted_at, VALUES(fitted_at)),
                 data_through = IF(status = 'fitted', data_through, VALUES(data_through)),
                 status = IF(status = 'fitted', status, VALUES(status)),
                 tried_at = VALUES(tried_at),
                 failures = LEAST(failures + 1, 1000),
                 failure = VALUES(failure),
                 running_by = '',
                 running_since = 0"
        );
        $this->conn->bind($stmt, 'isissiiis', [
            $userId,
            $currency,
            PaybackLearner::MODEL_VERSION,
            self::FAILED,
            mb_substr('The last fit failed: ' . $reason, 0, 500),
            $at,
            $at,
            $at,
            $reason,
        ]);
        $this->conn->executeUpdate($stmt);
    }

    /**
     * Accounts with Customer LTV revenue whose fitted model is missing, of
     * another version or fitted before $before, and not waiting out a backoff at
     * $now, least recently tried first: an account whose fit keeps failing
     * keeps its old fitted_at, and would otherwise come first every hour and
     * take the budget from the rest.
     *
     * @return list<int>
     */
    public function due(int $before, int $now, int $limit): array
    {
        $stmt = $this->conn->prepareRead(
            'SELECT u.user_id
             FROM 202_users u
             LEFT JOIN 202_payback_learning pl ON pl.user_id = u.user_id
             WHERE EXISTS (SELECT 1 FROM 202_revenue_events re WHERE re.user_id = u.user_id)
             GROUP BY u.user_id
             HAVING COALESCE(MAX(CASE WHEN pl.model_version = ? AND pl.status = ? THEN pl.fitted_at END), 0) < ?
                AND COALESCE(MAX(CASE WHEN pl.failures > 0
                    THEN pl.tried_at + LEAST(?, ? << LEAST(CAST(pl.failures AS SIGNED) - 1, 6)) END), 0) <= ?
             ORDER BY COALESCE(MAX(pl.tried_at), 0), u.user_id
             LIMIT ?'
        );
        $this->conn->bind($stmt, 'isiiiii', [PaybackLearner::MODEL_VERSION, self::FITTED, $before,
            self::BACKOFF_MAX_SECONDS, self::BACKOFF_FIRST_SECONDS, $now + self::BACKOFF_SLACK_SECONDS, $limit]);
        $ids = [];
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $ids[] = (int) $row['user_id'];
        }

        return $ids;
    }
}
