<?php

declare(strict_types=1);

namespace Prosper202\Report\ReviewPlan;

use Prosper202\Database\Connection;

/**
 * Saved review plans, their checks and the checks' runs. Every read and
 * write names the account (user_id) in its own WHERE; a plan or check id of
 * another account reads as no plan.
 */
final class ReviewPlanStore
{
    /** Runs kept per check: a quarter of weekly runs. */
    public const KEEP_RUNS = 12;

    private const PLAN_COLUMNS = 'plan_id, user_id, plan_name, target_mode, target_value, monthly_budget, created_at, updated_at';
    private const CHECK_COLUMNS = 'check_id, plan_id, check_key, check_cadence, check_position, lookback_days, skip_recent_days,'
        . ' cut_multiple, scale_multiple, min_cost, min_conversions, pace_tolerance_pct, next_run_at, last_run_at';

    public function __construct(private readonly Connection $conn)
    {
    }

    /** @return list<array<string, mixed>> the account's plans, each with its checks */
    public function plans(int $userId): array
    {
        $stmt = $this->conn->prepareRead('SELECT ' . self::PLAN_COLUMNS . ' FROM 202_review_plans WHERE user_id = ? ORDER BY plan_id');
        $this->conn->bind($stmt, 'i', [$userId]);
        $plans = array_map(self::plan(...), $this->conn->fetchAll($stmt));
        if ($plans === []) {
            return [];
        }
        $checks = $this->checksOf($userId, null);
        foreach ($plans as &$plan) {
            $plan['checks'] = $checks[$plan['id']] ?? [];
        }
        unset($plan);

        return $plans;
    }

    /** @return array<string, mixed>|null */
    public function find(int $userId, int $planId, bool $forUpdate = false): ?array
    {
        $sql = 'SELECT ' . self::PLAN_COLUMNS . ' FROM 202_review_plans WHERE plan_id = ? AND user_id = ? LIMIT 1';
        $stmt = $forUpdate ? $this->conn->prepareWrite($sql . ' FOR UPDATE') : $this->conn->prepareRead($sql);
        $this->conn->bind($stmt, 'ii', [$planId, $userId]);
        $row = $this->conn->fetchOne($stmt);
        if ($row === null) {
            return null;
        }
        $plan = self::plan($row);
        $plan['checks'] = $this->checksOf($userId, $planId)[$planId] ?? [];

        return $plan;
    }

    /**
     * @param array{name: string, target_mode: string, target: float, monthly_budget: ?float, checks: list<array<string, mixed>>} $body
     */
    public function create(int $userId, array $body, int $now, \DateTimeZone $zone): int
    {
        return $this->conn->transaction(function () use ($userId, $body, $now, $zone): int {
            $stmt = $this->conn->prepareWrite(
                'INSERT INTO 202_review_plans (user_id, plan_name, target_mode, target_value, monthly_budget, created_at, updated_at)'
                . ' VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $this->conn->bind($stmt, 'issddii', [$userId, $body['name'], $body['target_mode'], $body['target'], $body['monthly_budget'], $now, $now]);
            $planId = $this->conn->executeInsert($stmt);
            foreach ($body['checks'] as $check) {
                $this->insertCheck($userId, $planId, $check, Cadence::nextRunAt($check['cadence'], $now, $zone));
            }

            return $planId;
        });
    }

    /**
     * Replace a plan's fields and checks. A check sent with its id keeps its
     * schedule and runs unless its cadence changed; a check left out is
     * deleted with its runs. Null when the account has no such plan.
     *
     * @param array{name: string, target_mode: string, target: float, monthly_budget: ?float, checks: list<array<string, mixed>>} $body
     * @throws PlanInputException when a check id is not one of this plan's
     */
    public function replace(int $userId, int $planId, array $body, int $now, \DateTimeZone $zone): ?int
    {
        return $this->conn->transaction(function () use ($userId, $planId, $body, $now, $zone): ?int {
            $current = $this->find($userId, $planId, true);
            if ($current === null) {
                return null;
            }
            $held = [];
            foreach ($current['checks'] as $check) {
                $held[$check['id']] = $check;
            }
            foreach ($body['checks'] as $i => $check) {
                if ($check['id'] !== null && !isset($held[$check['id']])) {
                    throw new PlanInputException("checks.$i.id", 'is not one of this plan\'s checks: leave it out for a new check');
                }
            }
            $stmt = $this->conn->prepareWrite(
                'UPDATE 202_review_plans SET plan_name = ?, target_mode = ?, target_value = ?, monthly_budget = ?, updated_at = ?'
                . ' WHERE plan_id = ? AND user_id = ?'
            );
            $this->conn->bind($stmt, 'ssddiii', [$body['name'], $body['target_mode'], $body['target'], $body['monthly_budget'], $now, $planId, $userId]);
            $this->conn->executeUpdate($stmt);

            $kept = [];
            foreach ($body['checks'] as $check) {
                if ($check['id'] === null) {
                    $this->insertCheck($userId, $planId, $check, Cadence::nextRunAt($check['cadence'], $now, $zone));
                    continue;
                }
                $was = $held[$check['id']];
                $kept[$check['id']] = true;
                $next = $was['cadence'] === $check['cadence']
                    ? $was['next_run_at']
                    : Cadence::nextRunAt($check['cadence'], $now, $zone);
                $stmt = $this->conn->prepareWrite(
                    'UPDATE 202_review_plan_checks SET check_key = ?, check_cadence = ?, check_position = ?, lookback_days = ?,'
                    . ' skip_recent_days = ?, cut_multiple = ?, scale_multiple = ?, min_cost = ?, min_conversions = ?,'
                    . ' pace_tolerance_pct = ?, next_run_at = ? WHERE check_id = ? AND plan_id = ? AND user_id = ?'
                );
                $this->conn->bind($stmt, 'ssiiidddidiiii', [
                    $check['check'], $check['cadence'], $check['position'], $check['lookback_days'], $check['skip_recent_days'],
                    $check['cut_multiple'], $check['scale_multiple'], $check['min_cost'], $check['min_conversions'],
                    $check['pace_tolerance_pct'], $next, $check['id'], $planId, $userId,
                ]);
                $this->conn->executeUpdate($stmt);
            }
            foreach (array_keys($held) as $checkId) {
                if (!isset($kept[$checkId])) {
                    $this->deleteCheck($userId, $planId, $checkId);
                }
            }

            return $planId;
        });
    }

    /** False when the account has no such plan. */
    public function delete(int $userId, int $planId): bool
    {
        return $this->conn->transaction(function () use ($userId, $planId): bool {
            if ($this->find($userId, $planId, true) === null) {
                return false;
            }
            foreach ([
                'DELETE FROM 202_review_plan_runs WHERE plan_id = ? AND user_id = ?',
                'DELETE FROM 202_review_plan_checks WHERE plan_id = ? AND user_id = ?',
                'DELETE FROM 202_review_plans WHERE plan_id = ? AND user_id = ?',
            ] as $sql) {
                $stmt = $this->conn->prepareWrite($sql);
                $this->conn->bind($stmt, 'ii', [$planId, $userId]);
                $this->conn->executeUpdate($stmt);
            }

            return true;
        });
    }

    /** How many runs a plan keeps (a delete removes them with it). */
    public function runCount(int $userId, int $planId): int
    {
        $stmt = $this->conn->prepareRead('SELECT COUNT(*) AS n FROM 202_review_plan_runs WHERE plan_id = ? AND user_id = ?');
        $this->conn->bind($stmt, 'ii', [$planId, $userId]);
        $rows = $this->conn->fetchAll($stmt);

        return (int) $rows[0]['n'];
    }

    /**
     * A plan's runs, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function runs(int $userId, int $planId, ?int $checkId, int $limit): array
    {
        $sql = 'SELECT r.run_id, r.check_id, c.check_key, r.ran_at, r.window_from, r.window_to, r.run_status, r.flagged_rows, r.run_result'
            . ' FROM 202_review_plan_runs r'
            . ' JOIN 202_review_plan_checks c ON c.check_id = r.check_id AND c.user_id = r.user_id'
            . ' WHERE r.plan_id = ? AND r.user_id = ?';
        $types = 'ii';
        $values = [$planId, $userId];
        if ($checkId !== null) {
            $sql .= ' AND r.check_id = ?';
            $types .= 'i';
            $values[] = $checkId;
        }
        $sql .= ' ORDER BY r.ran_at DESC, r.run_id DESC LIMIT ?';
        $types .= 'i';
        $values[] = $limit;
        $stmt = $this->conn->prepareRead($sql);
        $this->conn->bind($stmt, $types, $values);

        return array_map(self::run(...), $this->conn->fetchAll($stmt));
    }

    /**
     * Record a check's run and move its schedule on, keeping the newest
     * KEEP_RUNS runs. False when the check is no longer the account's (the
     * plan was deleted while it ran): nothing is written.
     *
     * @param array{status: string, flagged_rows: int, window_from: ?int, window_to: ?int, result: array<string, mixed>} $answer
     */
    public function recordRun(int $userId, int $planId, int $checkId, array $answer, int $ranAt, ?int $nextRunAt): bool
    {
        $result = json_encode($answer['result'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);

        return $this->conn->transaction(function () use ($userId, $planId, $checkId, $answer, $ranAt, $nextRunAt, $result): bool {
            $stmt = $this->conn->prepareWrite(
                'UPDATE 202_review_plan_checks SET last_run_at = ?, next_run_at = ? WHERE check_id = ? AND plan_id = ? AND user_id = ?'
            );
            $this->conn->bind($stmt, 'iiiii', [$ranAt, $nextRunAt, $checkId, $planId, $userId]);
            $this->conn->executeUpdate($stmt);
            $stmt = $this->conn->prepareWrite('SELECT check_id FROM 202_review_plan_checks WHERE check_id = ? AND plan_id = ? AND user_id = ?');
            $this->conn->bind($stmt, 'iii', [$checkId, $planId, $userId]);
            if ($this->conn->fetchOne($stmt) === null) {
                return false;
            }
            $stmt = $this->conn->prepareWrite(
                'INSERT INTO 202_review_plan_runs (check_id, plan_id, user_id, ran_at, window_from, window_to, run_status, flagged_rows, run_result)'
                . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $this->conn->bind($stmt, 'iiiiiisis', [
                $checkId, $planId, $userId, $ranAt, $answer['window_from'], $answer['window_to'],
                $answer['status'], min(65535, $answer['flagged_rows']), $result,
            ]);
            $this->conn->executeInsert($stmt);
            $stmt = $this->conn->prepareWrite(
                'SELECT run_id FROM 202_review_plan_runs WHERE check_id = ? AND user_id = ? ORDER BY ran_at DESC, run_id DESC LIMIT 1 OFFSET ?'
            );
            $this->conn->bind($stmt, 'iii', [$checkId, $userId, self::KEEP_RUNS - 1]);
            $oldestKept = $this->conn->fetchOne($stmt);
            if ($oldestKept !== null) {
                $stmt = $this->conn->prepareWrite('DELETE FROM 202_review_plan_runs WHERE check_id = ? AND user_id = ? AND run_id < ?');
                $this->conn->bind($stmt, 'iii', [$checkId, $userId, (int) $oldestKept['run_id']]);
                $this->conn->executeUpdate($stmt);
            }

            return true;
        });
    }

    /** Take a check out of the schedule (one left without its plan). */
    public function unschedule(int $userId, int $planId, int $checkId): void
    {
        $stmt = $this->conn->prepareWrite(
            'UPDATE 202_review_plan_checks SET next_run_at = NULL WHERE check_id = ? AND plan_id = ? AND user_id = ?'
        );
        $this->conn->bind($stmt, 'iii', [$checkId, $planId, $userId]);
        $this->conn->executeUpdate($stmt);
    }

    /**
     * Checks due by $now, oldest due first, of accounts that are active and
     * may see campaign figures (the reports a check reads show cost and
     * income). A check of an account that may not stays due, and runs once
     * the account may again.
     *
     * @return list<array{user_id: int, plan_id: int, check_id: int}>
     */
    public function due(int $now, int $limit): array
    {
        $stmt = $this->conn->prepareRead(
            'SELECT c.user_id, c.plan_id, c.check_id FROM 202_review_plan_checks c'
            . ' JOIN 202_users u ON u.user_id = c.user_id'
            . ' WHERE c.next_run_at IS NOT NULL AND c.next_run_at <= ? AND u.user_active = 1 AND u.user_deleted = 0'
            . ' AND EXISTS (SELECT 1 FROM 202_user_role ur'
            . ' JOIN 202_role_permission rp ON rp.role_id = ur.role_id'
            . ' JOIN 202_permissions p ON p.permission_id = rp.permission_id'
            . " WHERE ur.user_id = c.user_id AND p.permission_description = 'access_to_campaign_data')"
            . ' ORDER BY c.next_run_at, c.check_id LIMIT ?'
        );
        $this->conn->bind($stmt, 'ii', [$now, $limit]);

        return array_map(static fn (array $r): array => [
            'user_id' => (int) $r['user_id'],
            'plan_id' => (int) $r['plan_id'],
            'check_id' => (int) $r['check_id'],
        ], $this->conn->fetchAll($stmt));
    }

    /** @param array<string, mixed> $check */
    private function insertCheck(int $userId, int $planId, array $check, ?int $nextRunAt): void
    {
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO 202_review_plan_checks (plan_id, user_id, check_key, check_cadence, check_position, lookback_days,'
            . ' skip_recent_days, cut_multiple, scale_multiple, min_cost, min_conversions, pace_tolerance_pct, next_run_at)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $this->conn->bind($stmt, 'iissiiidddidi', [
            $planId, $userId, $check['check'], $check['cadence'], $check['position'], $check['lookback_days'],
            $check['skip_recent_days'], $check['cut_multiple'], $check['scale_multiple'], $check['min_cost'],
            $check['min_conversions'], $check['pace_tolerance_pct'], $nextRunAt,
        ]);
        $this->conn->executeInsert($stmt);
    }

    private function deleteCheck(int $userId, int $planId, int $checkId): void
    {
        foreach ([
            'DELETE FROM 202_review_plan_runs WHERE check_id = ? AND plan_id = ? AND user_id = ?',
            'DELETE FROM 202_review_plan_checks WHERE check_id = ? AND plan_id = ? AND user_id = ?',
        ] as $sql) {
            $stmt = $this->conn->prepareWrite($sql);
            $this->conn->bind($stmt, 'iii', [$checkId, $planId, $userId]);
            $this->conn->executeUpdate($stmt);
        }
    }

    /** @return array<int, list<array<string, mixed>>> keyed by plan id */
    private function checksOf(int $userId, ?int $planId): array
    {
        $sql = 'SELECT ' . self::CHECK_COLUMNS . ' FROM 202_review_plan_checks WHERE user_id = ?';
        $types = 'i';
        $values = [$userId];
        if ($planId !== null) {
            $sql .= ' AND plan_id = ?';
            $types .= 'i';
            $values[] = $planId;
        }
        $stmt = $this->conn->prepareRead($sql . ' ORDER BY plan_id, check_position, check_id');
        $this->conn->bind($stmt, $types, $values);
        $out = [];
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $out[(int) $row['plan_id']][] = self::check($row);
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function plan(array $row): array
    {
        return [
            'id' => (int) $row['plan_id'],
            'name' => (string) $row['plan_name'],
            'target_mode' => (string) $row['target_mode'],
            'target' => (float) $row['target_value'],
            'monthly_budget' => $row['monthly_budget'] === null ? null : (float) $row['monthly_budget'],
            'created_at' => (int) $row['created_at'],
            'updated_at' => (int) $row['updated_at'],
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function check(array $row): array
    {
        $int = static fn (mixed $v): ?int => $v === null ? null : (int) $v;
        $float = static fn (mixed $v): ?float => $v === null ? null : (float) $v;

        return [
            'id' => (int) $row['check_id'],
            'check' => (string) $row['check_key'],
            'cadence' => (string) $row['check_cadence'],
            'position' => (int) $row['check_position'],
            'lookback_days' => $int($row['lookback_days']),
            'skip_recent_days' => $int($row['skip_recent_days']),
            'cut_multiple' => $float($row['cut_multiple']),
            'scale_multiple' => $float($row['scale_multiple']),
            'min_cost' => $float($row['min_cost']),
            'min_conversions' => $int($row['min_conversions']),
            'pace_tolerance_pct' => $float($row['pace_tolerance_pct']),
            'next_run_at' => $int($row['next_run_at']),
            'last_run_at' => $int($row['last_run_at']),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function run(array $row): array
    {
        // One unreadable result is that run's, not the list's (CLAUDE.md #24):
        // it answers result null and says so.
        $result = json_decode((string) $row['run_result'], true, 32);

        return [
            'id' => (int) $row['run_id'],
            'check_id' => (int) $row['check_id'],
            'check' => (string) $row['check_key'],
            'ran_at' => (int) $row['ran_at'],
            'window_from' => $row['window_from'] === null ? null : (int) $row['window_from'],
            'window_to' => $row['window_to'] === null ? null : (int) $row['window_to'],
            'status' => (string) $row['run_status'],
            'flagged_rows' => (int) $row['flagged_rows'],
            'result' => is_array($result) ? $result : null,
            'result_unreadable' => !is_array($result),
        ];
    }
}
