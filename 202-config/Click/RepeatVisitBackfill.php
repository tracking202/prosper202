<?php

declare(strict_types=1);

namespace Prosper202\Click;

use Prosper202\Click\Filter\ClickFilterVerdict;
use Prosper202\DataEngine\ClickRollupSql;
use Prosper202\Database\Connection;

/**
 * Works out, from the cron job, where the outcomes of the repeat visits
 * recorded before 1.9.82 count (RepeatVisitOutcomes). A click filtered before
 * 1.9.79 has no reason recorded, so nothing says it is a repeat visit: it
 * stays filtered, outcomes and all.
 *
 * The upgrade writes the marker (202_repeat_visit_backfill) with the last
 * click that has a reason; the walk goes up the ids from there on its own
 * cursor. A click that fails is logged, its hour is queued for the
 * dirty-hours pass, which tries it again, and the walk goes on; when that
 * cannot be queued either, the run stops at the click and the next one starts
 * there.
 */
final class RepeatVisitBackfill
{
    /** Clicks with a reason read per step. */
    public const CHUNK = 2000;

    /** How long one cron run walks. */
    public const RUN_SECONDS = 10;

    /** The last click with a reason, for markSql(). NULL when there is none, and nothing to mark. */
    public const NEWEST_REASON_SQL = 'SELECT MAX(`click_id`) AS `newest` FROM `202_clicks_filter_reason`';

    /** @var callable(): int */
    private $clock;

    /** @param (callable(): int)|null $clock */
    public function __construct(private readonly Connection $conn, ?callable $clock = null)
    {
        $this->clock = $clock ?? static fn (): int => time();
    }

    /** The upgrade's marker. INSERT IGNORE: run again, it leaves a walk where it is. */
    public static function markSql(int $throughClickId): string
    {
        if ($throughClickId < 1) {
            throw new \InvalidArgumentException('A click id is 1 or more, not ' . $throughClickId);
        }

        return 'INSERT IGNORE INTO `202_repeat_visit_backfill` (`backfill_id`, `next_click_id`, `through_click_id`,'
            . ' `started_at`) VALUES (1, 1, ' . $throughClickId . ', UNIX_TIMESTAMP())';
    }

    /**
     * Walk until $deadline or the end, at least one step.
     *
     * @return int|null the clicks worked out, null when there is nothing to walk
     */
    public function run(int $deadline): ?int
    {
        $state = $this->state();
        if ($state === null || $state['finished_at'] !== null) {
            return null;
        }
        $next = $state['next_click_id'];
        $through = $state['through_click_id'];
        $total = 0;
        do {
            [$ids, $last] = $this->step($next, $through);
            foreach ($ids as $id) {
                $this->workOut($id);
            }
            $total += count($ids);
            $finished = $last === null;
            $this->moveCursor($next, $finished ? $through + 1 : $last + 1, count($ids), $finished);
            $next = $finished ? $through + 1 : $last + 1;
        } while (!$finished && ($this->clock)() < $deadline);

        return $total;
    }

    /**
     * How far the walk is, for GET /system/dataengine: null when there is
     * nothing to walk or it is done.
     *
     * @return array{started_at: int, worked_out_clicks: int, percent: int}|null
     */
    public function progress(): ?array
    {
        $state = $this->state();
        if ($state === null || $state['finished_at'] !== null) {
            return null;
        }

        return [
            'started_at' => $state['started_at'],
            'worked_out_clicks' => $state['worked_out_clicks'],
            'percent' => min(99, intdiv(($state['next_click_id'] - 1) * 100, $state['through_click_id'])),
        ];
    }

    private function workOut(int $clickId): void
    {
        try {
            (new RepeatVisitOutcomes($this->conn))->refresh($clickId);
        } catch (\Throwable $e) {
            if (!ClickRollupSql::queueHour($this->conn, $clickId)) {
                throw new \RuntimeException('repeat visit backfill: click ' . $clickId . ' was not worked out: '
                    . $e->getMessage() . '; it has no visit whose hour could be queued', 0, $e);
            }
            error_log('Repeat visit backfill: click ' . $clickId . ' was not worked out: ' . $e->getMessage()
                . '; its hour is queued for the cron job to try again');
        }
    }

    /**
     * The next CHUNK clicks with a reason: the repeat visits with a
     * conversion among them, and the last of them all (null past the end).
     *
     * @return array{0: list<int>, 1: int|null}
     */
    private function step(int $from, int $through): array
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT s.click_id, s.filter_reason = ?'
            . ' AND EXISTS (SELECT 1 FROM 202_conversion_logs AS l WHERE l.click_id = s.click_id) AS due'
            . ' FROM (SELECT click_id, filter_reason FROM 202_clicks_filter_reason'
            . ' WHERE click_id BETWEEN ? AND ? ORDER BY click_id LIMIT ' . self::CHUNK . ') AS s ORDER BY s.click_id'
        );
        $this->conn->bind($stmt, 'sii', [ClickFilterVerdict::REPEAT_VISIT, $from, $through]);
        $ids = [];
        $last = null;
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $last = (int) $row['click_id'];
            if ((int) $row['due'] === 1) {
                $ids[] = $last;
            }
        }

        return [$ids, $last];
    }

    private function moveCursor(int $from, int $to, int $clicks, bool $finished): void
    {
        $stmt = $this->conn->prepareWrite(
            'UPDATE 202_repeat_visit_backfill SET next_click_id = ?, worked_out_clicks = worked_out_clicks + ?,'
            . ' finished_at = ? WHERE backfill_id = 1 AND next_click_id = ? AND finished_at IS NULL'
        );
        $this->conn->bind($stmt, 'iiii', [$to, $clicks, $finished ? ($this->clock)() : null, $from]);
        if ($this->conn->executeUpdate($stmt) !== 1) {
            throw new \RuntimeException('the repeat visit backfill cursor moved under this run (expected ' . $from . ')');
        }
    }

    /** @return array{next_click_id: int, through_click_id: int, started_at: int, finished_at: int|null, worked_out_clicks: int}|null */
    private function state(): ?array
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT next_click_id, through_click_id, started_at, finished_at, worked_out_clicks'
            . ' FROM 202_repeat_visit_backfill WHERE backfill_id = 1'
        );
        $row = $this->conn->fetchOne($stmt);
        if ($row === null) {
            return null;
        }

        return [
            'next_click_id' => (int) $row['next_click_id'],
            'through_click_id' => (int) $row['through_click_id'],
            'started_at' => (int) $row['started_at'],
            'finished_at' => $row['finished_at'] === null ? null : (int) $row['finished_at'],
            'worked_out_clicks' => (int) $row['worked_out_clicks'],
        ];
    }
}
