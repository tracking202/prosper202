<?php

declare(strict_types=1);

namespace Prosper202\Ltv\Payback\Learning;

use Api\V3\Controllers\UsersController;
use Prosper202\Database\Connection;
use Prosper202\Database\Exceptions\QueryException;
use Prosper202\Ltv\Payback\Learning\Prior\PriorChain;
use Prosper202\Report\AccountZone;

/**
 * Fits an account's payback model from its own data and stores it: on
 * demand (POST /reports/payback/learning) and from the hourly maintenance
 * (due()), which refits each account whose model is a day old. Every fit
 * has the same time budget (BUDGET_SECONDS), one fit per account runs at a
 * time (a lock per database and account), and an account whose fits fail
 * waits longer after each (PaybackLearningStore::backoffSeconds()); a fit
 * is counted from its start, so one that ends the process counts too. The
 * history is read, fitted and stored here; nothing of it leaves the install.
 * An account that switched payback sharing on also has the shared benchmark
 * read (PaybackBenchmarkRead): shown beside its model, or, with $blend
 * (PaybackBenchmarkPrior::BLEND_BY_DEFAULT), blended into its churn curve
 * while its own history is short (PaybackBenchmarkPrior).
 */
final class PaybackLearningRefresh
{
    /** A model older than this is refitted by the maintenance. */
    public const int REFIT_AFTER_SECONDS = 20 * 3600;

    /** One fit's budget, and the hourly maintenance's for all of its fits. */
    public const int BUDGET_SECONDS = 45;

    private const string LOCK_PREFIX = 'p202pbfit:';

    public function __construct(
        private readonly Connection $conn,
        private readonly ?PriorChain $priors = null,
        private readonly ?PaybackBenchmarkRead $benchmarks = null,
        private readonly bool $blend = PaybackBenchmarkPrior::BLEND_BY_DEFAULT
    ) {
    }

    /**
     * Fit and store one account's model within $deadline (a whole budget
     * from now when null). A fit of the same account already running throws
     * FitAlreadyRunning and records nothing. A failure is counted with its
     * reason (the model kept, if any, stays) and thrown; a fit the
     * maintenance cut short of its whole budget is thrown uncounted.
     *
     * @return array{status: string, currency: string, fitted_at: int, fit_seconds: float, model: array<string, mixed>}
     * @throws FitAlreadyRunning
     */
    public function refresh(
        int $userId,
        int $now,
        string $by = PaybackLearningStore::BY_REQUEST,
        ?FitDeadline $deadline = null
    ): array {
        [$currency, $zone] = $this->account($userId);
        $store = new PaybackLearningStore($this->conn);
        $lock = $this->lockName($userId);
        if (!$this->lock($lock)) {
            $running = $store->running($userId, $currency);
            throw new FitAlreadyRunning($userId, $running['by'], $running['since']);
        }
        $failure = null;
        try {
            $deadline ??= FitDeadline::after(self::BUDGET_SECONDS);
            $before = $store->markRunning($userId, $currency, $by, $now);
            $started = microtime(true);
            try {
                $history = (new PaybackHistory($this->conn))->read($userId, $currency, $zone, $now);
                $deadline->check();
                $shared = ($this->benchmarks ?? new PaybackBenchmarkRead($this->conn))->forFit($userId, $history, $now);
                $deadline->check();
                $options = ['deadline' => $deadline];
                if ($shared['benchmark'] !== null) {
                    try {
                        $shown = PaybackBenchmarkPrior::shown($shared['benchmark']);
                        if ($this->blend) {
                            $options['benchmark'] = $shared['benchmark'];
                        } else {
                            $shared['read']['shown'] = $shown;
                        }
                    } catch (\InvalidArgumentException $e) {
                        // A benchmark this install cannot read fails no fit: the account is told, the server's log has why.
                        error_log('Payback benchmark refused for user ' . $userId . ': ' . $e->getMessage());
                        $shared['read'] = ['reason' => 'refused', 'words' => 'The shared benchmark could not be read.'];
                    }
                }
                $model = PaybackLearner::fit($history, $this->priors ?? PriorChain::standard(), $now, $options);
                $model['prior']['benchmark_read'] = $shared['read'];
                // The share of the account's customers the fit read (PaybackHistory::MAX_CUSTOMERS).
                $model['counts']['sampled_share'] = round($history->sampled, 4);
                $seconds = microtime(true) - $started;
                $store->saveFitted($userId, $currency, $model, $now, $seconds);
            } catch (FitTimedOut $e) {
                if ($e->deadline->whole) {
                    self::record($store, $userId, $currency, $e, $now);
                } else {
                    self::uncount($store, $userId, $currency, $before, $e);
                }
                throw $e;
            } catch (\Throwable $e) {
                // The error's own words stay in the server's log (the caller
                // logs what it catches): the reason stored is shown to the account.
                self::record($store, $userId, $currency, $e, $now);
                throw $e;
            }

            return ['status' => PaybackLearningStore::FITTED, 'currency' => $currency, 'fitted_at' => $now,
                'fit_seconds' => round($seconds, 2), 'model' => $model];
        } catch (\Throwable $e) {
            $failure = $e;
            throw $e;
        } finally {
            try {
                $this->unlock($lock);
            } catch (\Throwable $releaseError) {
                if ($failure === null) {
                    throw $releaseError;
                }
            }
        }
    }

    /**
     * Refit the accounts that are due until $deadline, each within what is
     * left of it. A failed account is logged and the next one goes on; one
     * whose fit is running elsewhere is left to it.
     *
     * @return array{fitted: int, failed: int}
     */
    public function due(int $now, int $deadline): array
    {
        $store = new PaybackLearningStore($this->conn);
        $tally = ['fitted' => 0, 'failed' => 0];
        foreach ($store->due($now - self::REFIT_AFTER_SECONDS, $now, 200) as $userId) {
            $left = $deadline - microtime(true);
            if ($left <= 0) {
                break;
            }
            $whole = $left >= self::BUDGET_SECONDS;
            $fitDeadline = new FitDeadline(
                microtime(true) + min($left, self::BUDGET_SECONDS),
                self::BUDGET_SECONDS,
                $whole
            );
            try {
                $this->refresh($userId, $now, PaybackLearningStore::BY_MAINTENANCE, $fitDeadline);
                $tally['fitted']++;
            } catch (FitAlreadyRunning) {
                continue;
            } catch (FitTimedOut $e) {
                if (!$e->deadline->whole) {
                    // Cut short by the maintenance's own budget: not counted,
                    // and least recently tried, it goes first next hour.
                    break;
                }
                error_log("Payback learning: account $userId failed: " . $e->getMessage());
                $tally['failed']++;
            } catch (\Throwable $e) {
                error_log("Payback learning: account $userId failed: " . $e->getMessage());
                $tally['failed']++;
            }
        }

        return $tally;
    }

    /**
     * Counts a failed fit; a failure to count it is logged and the fit's own
     * error is what the caller gets.
     */
    private static function record(PaybackLearningStore $store, int $userId, string $currency, \Throwable $e, int $now): void
    {
        try {
            // markRunning() counted the attempt; this gives it its reason.
            $store->saveFailed($userId, $currency, self::reason($e), $now, true);
        } catch (\Throwable $saveError) {
            error_log("Payback learning: account $userId: the failed fit could not be recorded: "
                . $saveError->getMessage());
        }
    }

    /**
     * Takes back markRunning()'s count of a fit the maintenance cut short;
     * a failure to is logged (the account then waits one backoff) and the
     * fit's own error is what the caller gets.
     *
     * @param array{failures: int, failure: ?string, tried_at: int} $before
     */
    private static function uncount(PaybackLearningStore $store, int $userId, string $currency, array $before, \Throwable $e): void
    {
        try {
            $store->uncount($userId, $currency, $before);
        } catch (\Throwable $saveError) {
            error_log("Payback learning: account $userId: the fit cut short could not be uncounted: "
                . $saveError->getMessage() . ' (the fit: ' . $e->getMessage() . ')');
        }
    }

    /** What the account is shown of a failure; the error's own words go to the server's log. */
    public static function reason(\Throwable $e): string
    {
        if ($e instanceof FitTimedOut) {
            return sprintf('it took longer than its %d-second budget.', $e->deadline->budget);
        }
        if ($e instanceof QueryException || $e instanceof \mysqli_sql_exception) {
            return 'a database query failed; the server\'s error log has the details.';
        }

        return 'an unexpected error; the server\'s error log has the details.';
    }

    /**
     * Per database and account: GET_LOCK names are server-wide and at most
     * 64 characters, so the database is named by its SHA-1.
     */
    public function lockName(int $userId): string
    {
        $row = $this->conn->fetchOne($this->conn->prepareRead('SELECT DATABASE() AS db'));
        $db = $row['db'] ?? null;
        if (!is_string($db) || $db === '') {
            throw new \RuntimeException('The payback fit needs a selected database to name its lock.');
        }

        return self::LOCK_PREFIX . sha1($db) . ':' . $userId;
    }

    private function lock(string $name): bool
    {
        $stmt = $this->conn->prepareWrite('SELECT GET_LOCK(?, 0) AS got');
        $this->conn->bind($stmt, 's', [$name]);
        $got = $this->conn->fetchOne($stmt);
        if ($got === null || $got['got'] === null) {
            throw new \RuntimeException('GET_LOCK failed for ' . $name);
        }

        return (int) $got['got'] === 1;
    }

    private function unlock(string $name): void
    {
        $stmt = $this->conn->prepareWrite('SELECT RELEASE_LOCK(?) AS released');
        $this->conn->bind($stmt, 's', [$name]);
        $this->conn->fetchOne($stmt);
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
