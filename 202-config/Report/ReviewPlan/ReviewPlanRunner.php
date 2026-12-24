<?php

declare(strict_types=1);

namespace Prosper202\Report\ReviewPlan;

use Prosper202\Database\Connection;
use Prosper202\Report\AccountZone;

/**
 * Runs a plan's checks and records what each found: on its schedule
 * (due(), from the hourly cron) or when someone asks (runNow()).
 */
final class ReviewPlanRunner
{
    /** Checks read per batch of the cron's run. */
    private const BATCH = 50;
    /** A check that failed is tried again an hour later. */
    public const RETRY_SECONDS = 3600;

    /** @var \Closure(int): ReportReader */
    private readonly \Closure $reportsFor;

    /**
     * @param (\Closure(int): ReportReader)|null $reportsFor the account's
     *     reports (AccountReports on $db by default)
     */
    public function __construct(
        private readonly Connection $conn,
        \mysqli $db,
        private readonly string $installRoot,
        ?\Closure $reportsFor = null,
    ) {
        $this->reportsFor = $reportsFor ?? static fn (int $userId): ReportReader => new AccountReports($db, $userId);
    }

    /**
     * Run checks due by $now until none is left or $deadline passes. Each
     * check taken leaves the selection: a run moves its next_run_at on, and
     * a failure records itself and moves it an hour on (CLAUDE.md #37).
     *
     * @return array{ran: int, flagged: int, failed: int}
     */
    public function due(int $now, int $deadline): array
    {
        $store = new ReviewPlanStore($this->conn);
        $tally = ['ran' => 0, 'flagged' => 0, 'failed' => 0];
        // A check whose run could not be recorded is still due: it is not
        // taken twice in one run, and the read reaches past those.
        $taken = [];
        $limit = self::BATCH;
        while (time() < $deadline) {
            $rows = $store->due($now, $limit);
            $batch = array_values(array_filter($rows, static fn (array $d): bool => !isset($taken[$d['check_id']])));
            if ($batch === [] && count($rows) < $limit) {
                break;
            }
            $limit = self::BATCH + count($rows) - count($batch);
            foreach ($batch as $due) {
                $taken[$due['check_id']] = true;
                if (time() >= $deadline) {
                    break 2;
                }
                $status = $this->runScheduled($store, $due['user_id'], $due['plan_id'], $due['check_id'], $now);
                $tally['ran']++;
                if ($status === CheckRunner::STATUS_FLAGGED) {
                    $tally['flagged']++;
                } elseif ($status === CheckRunner::STATUS_FAILED) {
                    $tally['failed']++;
                }
            }
        }

        return $tally;
    }

    /**
     * Run one check of the account's plan, or every check when $checkId is
     * null, now, leaving each check's schedule as it was (a "once" check
     * that has run has no next run). Null when the account has no such plan
     * or check.
     *
     * @return list<array<string, mixed>>|null the runs recorded, in the plan's order
     */
    public function runNow(int $userId, int $planId, ?int $checkId, int $now): ?array
    {
        $store = new ReviewPlanStore($this->conn);
        $plan = $store->find($userId, $planId);
        if ($plan === null) {
            return null;
        }
        $checks = $checkId === null
            ? $plan['checks']
            : array_values(array_filter($plan['checks'], static fn (array $c): bool => $c['id'] === $checkId));
        if ($checks === []) {
            return $checkId === null ? [] : null;
        }
        $zone = new \DateTimeZone(AccountZone::read($this->conn, $userId));
        $runner = new CheckRunner(($this->reportsFor)($userId), $this->installRoot);
        $runs = [];
        foreach ($checks as $check) {
            // A check that throws is answered and recorded as failed, so the
            // runs already recorded above it are not answered as a 500 (#13).
            try {
                $answer = $this->conn->atOneMoment(static fn (): array => $runner->run($plan, $check, $now, $zone));
            } catch (\Throwable $e) {
                error_log('Review plan ' . $planId . ' check ' . $check['id'] . ' (account ' . $userId . ') failed: '
                    . $e::class . ': ' . $e->getMessage());
                $answer = [
                    'status' => CheckRunner::STATUS_FAILED,
                    'flagged_rows' => 0,
                    'window_from' => null,
                    'window_to' => null,
                    'result' => ['reason' => 'The check could not run. The server\'s error log has the detail.'],
                ];
            }
            $next = $check['cadence'] === 'once' ? null : $check['next_run_at'];
            if ($store->recordRun($userId, $planId, $check['id'], $answer, $now, $next)) {
                $runs[] = ['check_id' => $check['id'], 'check' => $check['check'], 'ran_at' => $now] + $answer;
            }
        }

        return $runs;
    }

    private function runScheduled(ReviewPlanStore $store, int $userId, int $planId, int $checkId, int $now): string
    {
        $plan = null;
        $check = null;
        try {
            $plan = $store->find($userId, $planId);
            foreach ($plan['checks'] ?? [] as $c) {
                if ($c['id'] === $checkId) {
                    $check = $c;
                }
            }
            if ($plan === null || $check === null) {
                // Deleted since due() read it, or a check whose plan row is
                // gone: either way it leaves the selection (#37).
                $store->unschedule($userId, $planId, $checkId);

                return CheckRunner::STATUS_UNAVAILABLE;
            }
            $zone = new \DateTimeZone(AccountZone::read($this->conn, $userId));
            $runner = new CheckRunner(($this->reportsFor)($userId), $this->installRoot);
            $answer = $this->conn->atOneMoment(static fn (): array => $runner->run($plan, $check, $now, $zone));
            $store->recordRun($userId, $planId, $checkId, $answer, $now, Cadence::nextRunAt($check['cadence'], $now, $zone, true));

            return $answer['status'];
        } catch (\Throwable $e) {
            error_log('Review plan ' . $planId . ' check ' . $checkId . ' (account ' . $userId . ') failed: '
                . $e::class . ': ' . $e->getMessage());
            // Recording the failure can fail too (a lost connection); that is
            // logged, and due() does not take the check again this run, so
            // the rest of the hour's checks still run.
            try {
                $store->recordRun($userId, $planId, $checkId, [
                    'status' => CheckRunner::STATUS_FAILED,
                    'flagged_rows' => 0,
                    'window_from' => null,
                    'window_to' => null,
                    'result' => ['reason' => 'The check could not run; it will be tried again in an hour.'
                        . ' The server\'s error log has the detail.'],
                ], $now, $now + self::RETRY_SECONDS);
            } catch (\Throwable $recordFailure) {
                error_log('Review plan ' . $planId . ' check ' . $checkId . ' (account ' . $userId . ')'
                    . ' failure not recorded: '
                    . $recordFailure::class . ': ' . $recordFailure->getMessage());
            }

            return CheckRunner::STATUS_FAILED;
        }
    }
}
