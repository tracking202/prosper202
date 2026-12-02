<?php

declare(strict_types=1);

namespace Prosper202\Report\ReviewPlan;

/**
 * Runs one review check over the account's own reports and answers what it
 * found: the rows past the plan's action points, the month's pacing, or,
 * for a check done on a page of its own, that it is due and where.
 *
 * Reports read only real clicks (`show=real`: Prosper202's filters keep
 * bot and duplicate clicks out) and conversions as the reports count them
 * when the check runs, so sales that arrived late for earlier days are in.
 */
final class CheckRunner
{
    public const STATUS_FLAGGED = 'flagged';
    public const STATUS_CLEAR = 'clear';
    public const STATUS_DUE = 'due';
    public const STATUS_FAILED = 'failed';
    public const STATUS_UNAVAILABLE = 'unavailable';

    /** Rows a breakdown page holds (ReportsController's most). */
    private const PAGE_ROWS = 500;
    /** Pages read before a check says it stopped short. */
    private const MAX_PAGES = 5;
    /** Flagged rows kept on a run. */
    public const KEEP_FLAGGED = 100;

    public function __construct(
        private readonly ReportReader $reports,
        private readonly string $installRoot,
    ) {
    }

    /**
     * @param array<string, mixed> $plan a stored plan (ReviewPlanStore::plan())
     * @param array<string, mixed> $check one of its checks
     * @return array{status: string, flagged_rows: int, window_from: ?int, window_to: ?int, result: array<string, mixed>}
     */
    public function run(array $plan, array $check, int $now, \DateTimeZone $zone): array
    {
        $key = $check['check'];
        if (!PlanCatalog::known($key)) {
            return self::answer(self::STATUS_UNAVAILABLE, 0, null, null, ['reason' => 'Prosper202 does not do this check.']);
        }
        $where = PlanCatalog::where($key, $this->installRoot);
        if ($where === null) {
            return self::answer(self::STATUS_UNAVAILABLE, 0, null, null, [
                'reason' => 'This version of Prosper202 does not have the page this check is done on.',
            ]);
        }

        return match (PlanCatalog::kind($key)) {
            PlanCatalog::KIND_ROWS => $this->rows($plan, $check, $where, $now, $zone),
            PlanCatalog::KIND_PACING => $this->pacing($plan, $check, $where, $now, $zone),
            default => self::answer(self::STATUS_DUE, 0, null, null, [
                'title' => PlanCatalog::KINDS[$key]['title'],
                'tells' => PlanCatalog::KINDS[$key]['tells'],
            ] + $where),
        };
    }

    /**
     * @param array<string, mixed> $plan
     * @param array<string, mixed> $check
     * @param array{page: ?string, path: ?string, command: string} $where
     * @return array{status: string, flagged_rows: int, window_from: ?int, window_to: ?int, result: array<string, mixed>}
     */
    private function rows(array $plan, array $check, array $where, int $now, \DateTimeZone $zone): array
    {
        $kind = PlanCatalog::KINDS[$check['check']];
        $points = ActionPoints::of(
            $plan['target_mode'],
            $plan['target'],
            $check['cut_multiple'],
            $check['scale_multiple'],
            $check['min_cost'],
            $check['min_conversions'],
            null,
            $plan['monthly_budget'],
        );
        $lookback = $check['lookback_days'] ?? Cadence::defaultLookback($check['cadence'], $check['check']);
        [$from, $to] = Cadence::window($now, $lookback, $check['skip_recent_days'] ?? 0, $zone);
        $window = ['time_from' => $from, 'time_to' => $to, 'show' => 'real'];

        $complete = true;
        $read = 0;
        if ($kind['report'] === 'hour_of_day') {
            $rows = [];
            foreach (self::data($this->reports->daypart($window)) as $row) {
                $hour = self::int($row, 'hour_of_day');
                $rows[] = ['id' => $hour, 'name' => sprintf('%02d:00', $hour)] + $row;
            }
        } else {
            $rows = [];
            for ($page = 0; $page < self::MAX_PAGES; $page++) {
                $answer = $this->reports->breakdown($window + [
                    'breakdown' => $kind['report'],
                    'sort' => 'total_cost',
                    'sort_dir' => 'DESC',
                    'limit' => self::PAGE_ROWS,
                    'offset' => $page * self::PAGE_ROWS,
                ]);
                $data = self::data($answer);
                array_push($rows, ...$data);
                $last = $data === [] ? null : self::float($data[count($data) - 1], 'total_cost');
                $more = ($answer['truncated'] ?? false) === true;
                if (!$more || $last === null || $last <= 0 || $last < $points->minCost) {
                    break;
                }
                if ($page === self::MAX_PAGES - 1) {
                    $complete = false;
                }
            }
        }

        $flagged = [];
        $cut = 0;
        $scale = 0;
        foreach ($rows as $row) {
            $read++;
            $cost = self::float($row, 'total_cost');
            $conversions = self::int($row, 'total_leads');
            $income = self::float($row, 'total_income');
            $action = $points->judge($cost, $conversions, $income);
            if ($action === null || ($action === 'scale' && !$kind['scale']) || ($action === 'cut' && !$kind['cut'])) {
                continue;
            }
            $action === 'cut' ? $cut++ : $scale++;
            if (count($flagged) < self::KEEP_FLAGGED) {
                $flagged[] = [
                    'id' => $row['id'] ?? null,
                    'name' => $row['name'] ?? null,
                    'action' => $action,
                    'cost' => round($cost, 2),
                    'conversions' => $conversions,
                    'income' => round($income, 2),
                    'cpa' => $conversions > 0 ? round($cost / $conversions, 2) : null,
                    'roas' => $cost > 0 ? round($income / $cost, 4) : null,
                ];
            }
        }

        return self::answer($cut + $scale > 0 ? self::STATUS_FLAGGED : self::STATUS_CLEAR, $cut + $scale, self::dayStart($from, $zone), self::dayEnd($to, $zone), [
            'title' => $kind['title'],
            'report' => $kind['report'],
            'time_from' => $from,
            'time_to' => $to,
            'action_points' => [
                'mode' => $points->mode,
                'target' => $points->target,
                'cut_at' => round($points->cutAt(), 4),
                'scale_at' => $kind['scale'] ? round($points->scaleAt(), 4) : null,
                'min_cost' => $points->minCost,
                'min_conversions' => $points->minConversions,
            ],
            'rows_read' => $read,
            'complete' => $complete,
            'cut' => $cut,
            'scale' => $scale,
            'rows' => $flagged,
            'rows_kept' => count($flagged),
        ] + $where);
    }

    /**
     * This month's cost through yesterday, run on to the month's last day at
     * the same daily rate, beside the plan's monthly budget. On the 1st the
     * month just ended is judged whole.
     *
     * @param array<string, mixed> $plan
     * @param array<string, mixed> $check
     * @param array{page: ?string, path: ?string, command: string} $where
     * @return array{status: string, flagged_rows: int, window_from: ?int, window_to: ?int, result: array<string, mixed>}
     */
    private function pacing(array $plan, array $check, array $where, int $now, \DateTimeZone $zone): array
    {
        $budget = $plan['monthly_budget'];
        if ($budget === null || !($budget > 0)) {
            throw new \InvalidArgumentException('A pacing check needs the plan\'s monthly_budget.');
        }
        [, $yesterday] = Cadence::window($now, 1, 0, $zone);
        $first = substr($yesterday, 0, 8) . '01';
        $daysInMonth = (int) self::midnight($first, $zone)->format('t');
        $elapsed = (int) substr($yesterday, 8, 2);
        $answer = $this->reports->summary(['time_from' => $first, 'time_to' => $yesterday, 'show' => 'real']);
        $totals = $answer['data'] ?? null;
        if (!is_array($totals)) {
            throw new \UnexpectedValueException('The summary answered no totals.');
        }
        $cost = self::float($totals, 'total_cost');
        $projected = $cost / $elapsed * $daysInMonth;
        $offPct = ($projected - $budget) / $budget * 100;
        $tolerance = $check['pace_tolerance_pct'] ?? 10.0;
        $left = $daysInMonth - $elapsed;
        $flag = abs($offPct) > $tolerance;

        return self::answer($flag ? self::STATUS_FLAGGED : self::STATUS_CLEAR, $flag ? 1 : 0, self::dayStart($first, $zone), self::dayEnd($yesterday, $zone), [
            'title' => PlanCatalog::KINDS['pacing']['title'],
            'time_from' => $first,
            'time_to' => $yesterday,
            'monthly_budget' => $budget,
            'spent' => round($cost, 2),
            'days_elapsed' => $elapsed,
            'days_in_month' => $daysInMonth,
            'projected' => round($projected, 2),
            'off_pct' => round($offPct, 2),
            'tolerance_pct' => $tolerance,
            'direction' => !$flag ? null : ($offPct > 0 ? 'over' : 'under'),
            'daily_budget_to_land' => $left > 0 ? round(max(0.0, $budget - $cost) / $left, 2) : null,
        ] + $where);
    }

    /**
     * @param array<string, mixed> $result
     * @return array{status: string, flagged_rows: int, window_from: ?int, window_to: ?int, result: array<string, mixed>}
     */
    private static function answer(string $status, int $flagged, ?int $from, ?int $to, array $result): array
    {
        return ['status' => $status, 'flagged_rows' => $flagged, 'window_from' => $from, 'window_to' => $to, 'result' => $result];
    }

    /**
     * @param array<string, mixed> $answer
     * @return list<array<string, mixed>>
     */
    private static function data(array $answer): array
    {
        $data = $answer['data'] ?? null;
        if (!is_array($data) || !array_is_list($data)) {
            throw new \UnexpectedValueException('The report answered no rows list.');
        }

        return $data;
    }

    /** @param array<string, mixed> $row */
    private static function float(array $row, string $field): float
    {
        $value = $row[$field] ?? null;
        if (!is_int($value) && !is_float($value)) {
            throw new \UnexpectedValueException('The report row has no number ' . $field . '.');
        }

        return (float) $value;
    }

    /** @param array<string, mixed> $row */
    private static function int(array $row, string $field): int
    {
        $value = $row[$field] ?? null;
        if (!is_int($value)) {
            throw new \UnexpectedValueException('The report row has no whole number ' . $field . '.');
        }

        return $value;
    }

    private static function midnight(string $day, \DateTimeZone $zone): \DateTimeImmutable
    {
        $at = \DateTimeImmutable::createFromFormat('!Y-m-d', $day, $zone);
        if ($at === false) {
            throw new \LogicException('Could not read the day ' . $day);
        }

        return $at;
    }

    private static function dayStart(string $day, \DateTimeZone $zone): int
    {
        return self::midnight($day, $zone)->getTimestamp();
    }

    private static function dayEnd(string $day, \DateTimeZone $zone): int
    {
        return self::midnight($day, $zone)->modify('+1 day')->getTimestamp() - 1;
    }
}
