<?php

declare(strict_types=1);

namespace Prosper202\Ltv\Payback\Learning;

use Api\V3\Controllers\UsersController;
use Prosper202\Database\Connection;
use Prosper202\Ltv\Payback\Learning\Prior\PriorChain;
use Prosper202\Report\AccountZone;

/**
 * Fits an account's payback model from its own data and stores it: on
 * demand (POST /reports/payback/learning) and from the hourly maintenance
 * (due()), which refits each account whose model is a day old, within a
 * time budget. Nothing leaves the install: the history is read, fitted and
 * stored here.
 */
final class PaybackLearningRefresh
{
    /** A model older than this is refitted by the maintenance. */
    public const int REFIT_AFTER_SECONDS = 20 * 3600;

    /** The hourly maintenance's budget. */
    public const int HOURLY_SECONDS = 45;

    public function __construct(private readonly Connection $conn, private readonly ?PriorChain $priors = null)
    {
    }

    /**
     * Fit and store one account's model. A failure is recorded (where no
     * model is kept) and thrown.
     *
     * @return array{status: string, currency: string, fitted_at: int, fit_seconds: float, model: array<string, mixed>}
     */
    public function refresh(int $userId, int $now): array
    {
        [$currency, $zone] = $this->account($userId);
        $store = new PaybackLearningStore($this->conn);
        $started = microtime(true);
        try {
            $history = (new PaybackHistory($this->conn))->read($userId, $currency, $zone, $now);
            $model = PaybackLearner::fit($history, $this->priors ?? PriorChain::standard(), $now);
        } catch (\Throwable $e) {
            // The error's own words stay in the server's log (the caller
            // logs what it catches): the row is read back by the report.
            $store->saveFailed($userId, $currency, 'The last fit failed; the reason is in the server\'s error log.', $now);
            throw $e;
        }
        $seconds = microtime(true) - $started;
        $store->saveFitted($userId, $currency, $model, $now, $seconds);

        return ['status' => PaybackLearningStore::FITTED, 'currency' => $currency, 'fitted_at' => $now,
            'fit_seconds' => round($seconds, 2), 'model' => $model];
    }

    /**
     * Refit the accounts that are due until $deadline. A failed account is
     * logged and the next one goes on.
     *
     * @return array{fitted: int, failed: int}
     */
    public function due(int $now, int $deadline): array
    {
        $store = new PaybackLearningStore($this->conn);
        $tally = ['fitted' => 0, 'failed' => 0];
        foreach ($store->due($now - self::REFIT_AFTER_SECONDS, 200) as $userId) {
            if (time() >= $deadline) {
                break;
            }
            try {
                $this->refresh($userId, $now);
                $tally['fitted']++;
            } catch (\Throwable $e) {
                error_log("Payback learning: account $userId failed: " . $e->getMessage());
                $tally['failed']++;
            }
        }

        return $tally;
    }

    /**
     * The account's currency and time zone, read as the reports read them.
     *
     * @return array{0: string, 1: string}
     */
    public function account(int $userId): array
    {
        $stmt = $this->conn->prepareRead('SELECT user_account_currency FROM 202_users_pref WHERE user_id = ? LIMIT 1');
        $this->conn->bind($stmt, 'i', [$userId]);
        $pref = $this->conn->fetchOne($stmt);
        $stmt = $this->conn->prepareRead('SELECT user_timezone FROM 202_users WHERE user_id = ? LIMIT 1');
        $this->conn->bind($stmt, 'i', [$userId]);
        $user = $this->conn->fetchOne($stmt);

        return [
            UsersController::normalizeCurrency($pref['user_account_currency'] ?? null),
            AccountZone::normalize(isset($user['user_timezone']) ? (string) $user['user_timezone'] : null),
        ];
    }
}
