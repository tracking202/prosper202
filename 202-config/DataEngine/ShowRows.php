<?php

declare(strict_types=1);

namespace Prosper202\DataEngine;

use Prosper202\Click\RepeatVisitOutcomes;
use Prosper202\Conversion\Ledger\LedgerReportSql;
use Prosper202\Database\Connection;

/**
 * What a report narrowed by `show` reads in place of 202_dataengine, so that
 * the outcomes of a repeat visit count where RepeatVisitOutcomes
 * says they do.
 *
 * REAL: a real click has the value of its outcomes and of those moved to it.
 * A repeat visit whose outcomes were moved is out; one whose outcomes have
 * no real click to go to is in with its outcomes and no click, click-through
 * or click cost. FILTERED: every repeat visit is in, as the click it is,
 * without its outcomes. The clicks and costs of the two add up to every
 * click's, and an outcome is in REAL alone. Any other `show` reads
 * 202_dataengine, where every outcome is on its own click, as does an
 * account with nothing to move.
 *
 * A query that reads the ledger beside its rows joins the ledger rows of a
 * report row through logs() (or logsOf(), correlated), and names the ones
 * that count through counted().
 */
final class ShowRows
{
    private const PLAIN = 'plain';
    private const REAL = 'real';
    private const FILTERED = 'filtered';

    /**
     * The columns a repeat visit's outcomes change: %1$s is the click's own
     * column, %2$s its alias, %3$s its row of 202_repeat_visit_outcomes.
     */
    private const REAL_COLUMNS = [
        'click_lead' => 'IF(%3$s.click_id IS NULL, %1$s, %3$s.leads)',
        'click_filtered' => 'IF(%3$s.is_repeat = 1, IF(%3$s.has_outcomes = 1 AND %3$s.counted_click_id = %2$s.click_id, 0, 1), %1$s)',
        'clicks' => 'IF(%3$s.is_repeat = 1, 0, %1$s)',
        'click_out' => 'IF(%3$s.is_repeat = 1, 0, %1$s)',
        'leads' => 'IF(%3$s.click_id IS NULL, %1$s, %3$s.leads)',
        'payout' => 'IF(%3$s.leads = 1, %3$s.income, %1$s)',
        'income' => 'IF(%3$s.click_id IS NULL, %1$s, %3$s.income)',
        'cost' => 'IF(%3$s.is_repeat = 1, IF(%3$s.cost_moved = 1, %1$s, 0), %1$s + COALESCE(%3$s.cost_added, 0))',
    ];
    private const FILTERED_COLUMNS = [
        'click_lead' => 'IF(%3$s.is_repeat = 1, 0, %1$s)',
        'click_filtered' => 'IF(%3$s.is_repeat = 1, 1, %1$s)',
        'leads' => 'IF(%3$s.is_repeat = 1, 0, %1$s)',
        'income' => 'IF(%3$s.is_repeat = 1, 0, %1$s)',
        'cost' => 'IF(%3$s.is_repeat = 1 AND %3$s.cost_moved = 1, 0, %1$s)',
    ];

    private function __construct(private readonly string $mode)
    {
    }

    /** Every click as it is stored. */
    public static function plain(): self
    {
        return new self(self::PLAIN);
    }

    /**
     * of() for a page's `user_pref_show`.
     */
    public static function forPage(\mysqli $db, ?int $userId, string $show): self
    {
        return self::of(new Connection($db), $userId, [$show]);
    }

    /**
     * The rows for the `show` values a report is narrowed to (none for all),
     * over $userId's clicks, or every account's (null).
     *
     * @param list<string> $shows
     */
    public static function of(Connection $conn, ?int $userId, array $shows): self
    {
        $real = in_array('real', $shows, true);
        $filtered = in_array('filtered', $shows, true);
        // `filtered` beside `real` is every click, and beside `leads` a click
        // is listed for either: each outcome stays on its own click.
        if ($real === $filtered || ($filtered && in_array('leads', $shows, true)) || !self::anyMoved($conn, $userId)) {
            return self::plain();
        }

        return new self($real ? self::REAL : self::FILTERED);
    }

    private static function anyMoved(Connection $conn, ?int $userId): bool
    {
        try {
            $stmt = $conn->prepareRead(
                'SELECT 1 FROM 202_repeat_visit_outcomes' . ($userId === null ? '' : ' WHERE user_id = ?') . ' LIMIT 1'
            );
            if ($userId !== null) {
                $conn->bind($stmt, 'i', [$userId]);
            }

            return $conn->fetchOne($stmt) !== null;
        } catch (\Throwable $e) {
            // Code deployed before the 1.9.82 upgrade has made the table.
            if (RepeatVisitOutcomes::tableMissing($e)) {
                return false;
            }
            throw $e;
        }
    }

    public function isPlain(): bool
    {
        return $this->mode === self::PLAIN;
    }

    /** Whether a row has other clicks' outcomes beside its own. */
    public function combinesClicks(): bool
    {
        return $this->mode === self::REAL;
    }

    /** What stands for 202_dataengine in a FROM, before its alias. */
    public function table(): string
    {
        if ($this->mode === self::PLAIN) {
            return LedgerClicks::TABLE;
        }
        $select = [];
        foreach ([...LedgerClicks::COLUMNS, 'cost'] as $column) {
            $select[] = $this->column($column, 'd.' . $column, 'd') . ' AS ' . $column;
        }

        return '(SELECT ' . implode(', ', $select) . ' FROM ' . LedgerClicks::TABLE . ' AS d ' . $this->columnJoin('d') . ')';
    }

    /**
     * For a report that reads 202_clicks ($click): the join column() needs.
     */
    public function columnJoin(string $click): string
    {
        return $this->mode === self::PLAIN ? ''
            : "LEFT JOIN 202_repeat_visit_outcomes AS {$click}_rv ON {$click}_rv.click_id = $click.click_id"
                . " AND {$click}_rv.user_id = $click.user_id";
    }

    /** What a column of 202_dataengine reads in these rows, given what the click's own ($own) is. */
    public function column(string $column, string $own, string $click): string
    {
        $changed = match ($this->mode) {
            self::PLAIN => [],
            self::REAL => self::REAL_COLUMNS,
            self::FILTERED => self::FILTERED_COLUMNS,
        };

        return isset($changed[$column]) ? sprintf($changed[$column], $own, $click, $click . '_rv') : $own;
    }

    /**
     * The filter flag a list of clicks ($click) is narrowed by, so that it
     * holds the clicks these rows count: a repeat visit is no real click,
     * whether or not a conversion lifted its filter.
     */
    public function clickFiltered(string $click): string
    {
        return $this->mode === self::PLAIN ? "$click.click_filtered"
            : "IF(EXISTS (SELECT 1 FROM 202_repeat_visit_outcomes AS own_rv WHERE own_rv.click_id = $click.click_id"
                . " AND own_rv.user_id = $click.user_id AND own_rv.is_repeat = 1), 1, $click.click_filtered)";
    }

    /**
     * clickFiltered() read after columnJoin($click), for a locking read: a
     * nested query would answer from the transaction's snapshot.
     */
    public function clickFilteredJoined(string $click): string
    {
        return $this->mode === self::PLAIN ? "$click.click_filtered"
            : "IF({$click}_rv.is_repeat = 1, 1, $click.click_filtered)";
    }

    /**
     * The join of the ledger rows ($log) of the report rows $row, up to an ON
     * the caller goes on with AND. A report row repeats, so a query that also
     * sums the click's own columns uses logsOf().
     *
     * @param 'INNER'|'LEFT' $kind
     */
    public function logs(string $kind, string $log, string $row = 'de'): string
    {
        return $this->logJoin($row) . " $kind JOIN 202_conversion_logs $log ON $log.click_id = " . $this->logClick($row)
            . " AND $log.user_id = $row.user_id";
    }

    /** One row for each click whose outcomes count on the report row. */
    private function logJoin(string $row): string
    {
        return match ($this->mode) {
            self::PLAIN => '',
            self::REAL => "LEFT JOIN 202_repeat_visit_outcomes {$row}_mv ON {$row}_mv.counted_click_id = $row.click_id"
                . " AND {$row}_mv.user_id = $row.user_id AND {$row}_mv.has_outcomes = 1",
            self::FILTERED => "LEFT JOIN 202_repeat_visit_outcomes {$row}_mv ON {$row}_mv.click_id = $row.click_id"
                . " AND {$row}_mv.user_id = $row.user_id AND {$row}_mv.is_repeat = 1",
        };
    }

    /** The click whose ledger rows are the report row's, after logJoin($row). */
    private function logClick(string $row): string
    {
        return match ($this->mode) {
            self::PLAIN => "$row.click_id",
            self::REAL => "COALESCE({$row}_mv.click_id, $row.click_id)",
            self::FILTERED => "IF({$row}_mv.click_id IS NULL, $row.click_id, NULL)",
        };
    }

    /**
     * The join after which sourceClick() is each stored click a report row's
     * figures come from: its own, and the ones moved to it.
     */
    public function sourceJoin(string $row): string
    {
        return $this->mode === self::REAL ? $this->logJoin($row) : '';
    }

    public function sourceClick(string $row): string
    {
        return $this->mode === self::REAL ? $this->logClick($row) : "$row.click_id";
    }

    /**
     * The FROM of a correlated read of the ledger rows ($log) of the outer
     * query's report row ($row), up to a WHERE that holds: the caller goes on
     * with AND.
     */
    public function logsOf(string $log, string $row = 'de'): string
    {
        $tied = "$log.click_id = " . $this->logClick($row) . " AND $log.user_id = $row.user_id";
        if ($this->mode === self::PLAIN) {
            return "FROM 202_conversion_logs $log WHERE $tied";
        }

        return "FROM (SELECT 1 AS one) {$row}_one " . $this->logJoin($row) . " INNER JOIN 202_conversion_logs $log ON $tied WHERE 1 = 1";
    }

    /**
     * For a read that finds a window's clicks by their ledger rows ($log)
     * before it reads them through logs(): the real clicks that an outcome
     * moved from another click counts on, where a row of that click $holds,
     * by the real click's own time, or by its latest visit where it was
     * clicked again. '' when no outcome is moved to a click here. Binds the
     * account, $holds', then the bounds twice, or $to once with no $from.
     */
    public function movedKeys(string $log, string $holds, bool $from, bool $to): string
    {
        return $this->mode !== self::REAL ? ''
            : 'SELECT DISTINCT mvr.click_id FROM 202_repeat_visit_outcomes mv'
                . ' INNER JOIN 202_repeat_visit_outcomes mvr ON mvr.click_id = mv.counted_click_id AND mvr.user_id = mv.user_id'
                . " INNER JOIN 202_conversion_logs $log ON $log.click_id = mv.click_id AND $log.user_id = mv.user_id"
                . ($from ? ' LEFT JOIN 202_click_latest_visits mvl ON mvl.click_id = mvr.click_id' : '')
                . " WHERE mv.user_id = ? AND mv.is_repeat = 1 AND mv.has_outcomes = 1 AND mv.counted_click_id <> mv.click_id AND $holds"
                . match (true) {
                    $from && $to => ' AND (mvr.click_time BETWEEN ? AND ? OR (mvr.click_time < mvl.click_time AND mvl.click_time BETWEEN ? AND ?))',
                    $from => ' AND (mvr.click_time >= ? OR mvl.click_time >= ?)',
                    $to => ' AND mvr.click_time <= ?',
                    default => '',
                };
    }

    /** LedgerReportSql::countedPredicate(), once the clicks' rows are combined. */
    public function counted(string $log): string
    {
        $counted = LedgerReportSql::countedPredicate($log);

        return $this->mode !== self::REAL ? $counted
            : "($counted AND NOT EXISTS (SELECT 1 FROM 202_repeat_visit_superseded {$log}_s"
                . " WHERE {$log}_s.conv_id = $log.conv_id AND {$log}_s.user_id = $log.user_id))";
    }

    /**
     * For a read that starts from the ledger or the goal outcomes: the join
     * after which outcomeClick() is the click $click's outcomes count on.
     */
    public function outcomeJoin(string $click, string $user): string
    {
        return $this->mode === self::PLAIN ? ''
            : "LEFT JOIN 202_repeat_visit_outcomes omv ON omv.click_id = $click AND omv.user_id = $user AND omv.is_repeat = 1";
    }

    /** After outcomeJoin($click, …): the click its outcomes count on, NULL when they are in none of these rows. */
    public function outcomeClick(string $click): string
    {
        return match ($this->mode) {
            self::PLAIN => $click,
            self::REAL => "COALESCE(omv.counted_click_id, $click)",
            self::FILTERED => "IF(omv.click_id IS NULL, $click, NULL)",
        };
    }
}
