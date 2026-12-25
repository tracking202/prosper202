<?php

declare(strict_types=1);

namespace Prosper202\Click;

use Prosper202\Click\Filter\ClickFilterVerdict;
use Prosper202\Click\Filter\MysqlClickFilterStore;
use Prosper202\Conversion\Ledger\Amount;
use Prosper202\Conversion\Ledger\ClickValue;
use Prosper202\Conversion\Ledger\ClickValueCalculator;
use Prosper202\Conversion\Ledger\ConversionSource;
use Prosper202\Conversion\Ledger\LedgerRow;
use Prosper202\Conversion\Ledger\MysqlConversionLedger;
use Prosper202\DataEngine\ClickRollupSql;
use Prosper202\Database\Connection;
use Prosper202\Identity\IdentityGraph;

/**
 * Where the outcomes of a repeat visit count in a show=real report.
 *
 * An outcome (a conversion or a goal outcome) recorded on a click filtered
 * as `repeat_visit` counts on the visitor's real click: the latest one of the
 * same account and campaign before it, by the same visitor, else from the
 * same address within the account's repeat window. With no such click it
 * counts on the click it happened on, which adds no click. The rows of the
 * clicks counted together are combined by ClickValueCalculator, as the rows
 * of one click are, so an outcome counts once.
 *
 * A click is a repeat visit by its recorded reason, not by click_filtered,
 * which a postback conversion clears. A real click is unfiltered, no bot, and
 * has no reason recorded.
 *
 * The answer is kept in 202_repeat_visit_outcomes and
 * 202_repeat_visit_superseded; 202_clicks, the ledger and 202_dataengine are
 * left as they are. Both tables are derived, so everything that changes what
 * they come from calls refreshOrQueue() after it commits (the click path,
 * where a visitor waits, only queues: rolledUp()), and the cron job's dirty
 * hours run refreshRange().
 */
final class RepeatVisitOutcomes
{
    private const ATTEMPTS = 3;

    public function __construct(private readonly Connection $conn)
    {
    }

    /**
     * refresh(), for a caller whose own write has landed: a failure is
     * logged, and the click's hour queued for the cron job.
     */
    public static function refreshOrQueue(Connection $conn, int $clickId, string $after): void
    {
        try {
            (new self($conn))->refresh($clickId);
        } catch (\Throwable $e) {
            if (self::tableMissing($e)) {
                // The upgrade that makes the table marks every click up to it
                // for the backfill.
                return;
            }
            error_log($after . ': where the outcomes of click ' . $clickId . ' count in the real-only reports was not'
                . ' worked out: ' . $e->getMessage() . '; ' . ClickRollupSql::queueRetry($conn, $clickId));
        }
    }

    /**
     * After the click path wrote and rolled up a click (an exit names its
     * campaign, a re-click moves it): queue the hour of its row here, which a
     * click just recorded never has, for the cron job's refreshRange().
     * refresh() reads every click of a visitor or an address, which a
     * redirect may not wait for. The hour is the row's own, by which
     * refreshRange() finds it wherever the click has moved to.
     */
    public static function rolledUp(Connection $conn, int $clickId): void
    {
        try {
            $row = (new self($conn))->stored($clickId);
            if ($row !== null) {
                ClickRollupSql::queueHourOf($conn, $row['user_id'], $row['click_time']);
            }
        } catch (\Throwable $e) {
            if (!self::tableMissing($e)) {
                error_log('Repeat visit outcomes of click ' . $clickId . ' not queued: ' . $e->getMessage() . '; '
                    . ClickRollupSql::queueRetry($conn, $clickId));
            }
        }
    }

    /**
     * After clicks were stored some time after they were made: one may be the
     * real click of a repeat visit already worked out, so the hours of the
     * accounts' repeat visits since are queued for the cron job.
     *
     * @param non-empty-list<int> $clickIds rolled up
     * @param int $from the first time one was made
     */
    public static function storedLate(Connection $conn, array $clickIds, int $from): void
    {
        $stmt = $conn->prepareWrite(
            'SELECT DISTINCT rv.user_id, rv.click_time DIV 3600 * 3600 AS hour'
            . ' FROM (SELECT DISTINCT user_id FROM 202_dataengine WHERE click_id IN ('
            . implode(',', array_fill(0, count($clickIds), '?')) . ')) AS late'
            . ' JOIN 202_repeat_visit_outcomes AS rv ON rv.user_id = late.user_id AND rv.click_time >= ? AND rv.is_repeat = 1'
        );
        $conn->bind($stmt, str_repeat('i', count($clickIds) + 1), [...$clickIds, $from]);
        foreach ($conn->fetchAll($stmt) as $row) {
            ClickRollupSql::queueHourOf($conn, (int) $row['user_id'], (int) $row['hour']);
        }
    }

    /** Whether $e is the server's 1146 for a table the 1.9.82 upgrade makes. */
    public static function tableMissing(\Throwable $e): bool
    {
        return Connection::isMysqlError($e, 1146, '') && str_contains($e->getMessage(), '202_repeat_visit_');
    }

    /**
     * After a click was filtered or counted again: the click itself, and the
     * later repeat visits it can now be, or no longer be, the real click of.
     */
    public static function standingChanged(Connection $conn, int $clickId, string $after): void
    {
        self::refreshOrQueue($conn, $clickId, $after);
        try {
            $later = (new self($conn))->laterRepeatVisits($clickId);
        } catch (\Throwable $e) {
            error_log($after . ': the repeat visits after click ' . $clickId . ' were not read: ' . $e->getMessage()
                . '; ' . ClickRollupSql::queueRetry($conn, $clickId));

            return;
        }
        foreach ($later as $repeat) {
            self::refreshOrQueue($conn, $repeat, $after);
        }
    }

    /**
     * Work out again where the click's outcomes count, and the clicks they
     * were counted on before. Outside a transaction: it takes its own, under
     * the lock of the click counted on.
     */
    public function refresh(int $clickId): void
    {
        $todo = [$clickId => true];
        $done = [];
        while ($todo !== []) {
            $id = array_key_first($todo);
            unset($todo[$id]);
            $done[$id] = true;
            foreach ($this->refreshOne($id) as $next) {
                if (!isset($done[$next])) {
                    $todo[$next] = true;
                }
            }
        }
    }

    /**
     * refresh() for every click of the account in [$from, $to] whose row
     * could be out of date: the ones with a row, and the repeat visits with
     * a conversion.
     *
     * @return array<int, string> click id => why it could not be worked out
     */
    public function refreshRange(int $userId, int $from, int $to): array
    {
        $ids = [];
        try {
            $rows = $this->conn->prepareWrite(
                'SELECT click_id FROM 202_repeat_visit_outcomes WHERE user_id = ? AND click_time BETWEEN ? AND ?'
            );
            $this->conn->bind($rows, 'iii', [$userId, $from, $to]);
            foreach ($this->conn->fetchAll($rows) as $row) {
                $ids[(int) $row['click_id']] = true;
            }
        } catch (\Throwable $e) {
            if (self::tableMissing($e)) {
                return [];
            }
            throw $e;
        }
        $repeats = $this->conn->prepareWrite(
            'SELECT DISTINCT c.click_id FROM 202_clicks AS c'
            . ' JOIN 202_clicks_filter_reason AS fr ON fr.click_id = c.click_id AND fr.filter_reason = ?'
            . ' WHERE c.user_id = ? AND c.click_time BETWEEN ? AND ?'
            . ' AND EXISTS (SELECT 1 FROM 202_conversion_logs AS l WHERE l.click_id = c.click_id AND l.user_id = c.user_id)'
        );
        $this->conn->bind($repeats, 'siii', [ClickFilterVerdict::REPEAT_VISIT, $userId, $from, $to]);
        foreach ($this->conn->fetchAll($repeats) as $row) {
            $ids[(int) $row['click_id']] = true;
        }

        $failed = [];
        foreach (array_keys($ids) as $id) {
            try {
                $this->refresh($id);
            } catch (\Throwable $e) {
                $failed[$id] = $e->getMessage();
            }
        }

        return $failed;
    }

    /**
     * Where the click's outcomes count in a show=real report, for the
     * breakdown of its conversions: the click they were moved to (null when
     * they count on this one, or it has none), the clicks whose outcomes were
     * moved here, and the conversions of its own that another one replaces
     * there. Nothing before the 1.9.82 upgrade has made the tables.
     *
     * @return array{moved_to: int|null, moved_from: list<int>, replaced: array<int, int|null>}
     */
    public static function explain(Connection $conn, int $clickId): array
    {
        $out = ['moved_to' => null, 'moved_from' => [], 'replaced' => []];
        try {
            $stmt = $conn->prepareRead(
                'SELECT click_id, counted_click_id FROM 202_repeat_visit_outcomes'
                . ' WHERE (click_id = ? OR counted_click_id = ?) AND is_repeat = 1 AND has_outcomes = 1'
                . ' AND click_id <> counted_click_id ORDER BY click_id'
            );
            $conn->bind($stmt, 'ii', [$clickId, $clickId]);
            foreach ($conn->fetchAll($stmt) as $row) {
                if ((int) $row['click_id'] === $clickId) {
                    $out['moved_to'] = (int) $row['counted_click_id'];
                } else {
                    $out['moved_from'][] = (int) $row['click_id'];
                }
            }
            $stmt = $conn->prepareRead(
                'SELECT s.conv_id, s.superseded_by FROM 202_repeat_visit_superseded AS s'
                . ' JOIN 202_conversion_logs AS l ON l.conv_id = s.conv_id AND l.user_id = s.user_id WHERE l.click_id = ?'
            );
            $conn->bind($stmt, 'i', [$clickId]);
            foreach ($conn->fetchAll($stmt) as $row) {
                $out['replaced'][(int) $row['conv_id']] = $row['superseded_by'] === null ? null : (int) $row['superseded_by'];
            }
        } catch (\Throwable $e) {
            if (!self::tableMissing($e)) {
                throw $e;
            }
        }

        return $out;
    }

    /**
     * The clicks to work out again once $clickIds are deleted: the repeat
     * visits counted on one of them, and the real clicks one of them was
     * counted on. Read before the deletion, by its transaction.
     *
     * @param list<int> $clickIds
     * @return list<int>
     */
    public static function leftBehindBy(Connection $conn, array $clickIds): array
    {
        if ($clickIds === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($clickIds), '?'));
        $types = str_repeat('i', count($clickIds));
        $stmt = $conn->prepareWrite(
            'SELECT click_id, counted_click_id FROM 202_repeat_visit_outcomes WHERE counted_click_id IN (' . $in . ')'
            . ' UNION SELECT click_id, counted_click_id FROM 202_repeat_visit_outcomes WHERE click_id IN (' . $in . ')'
        );
        $conn->bind($stmt, $types . $types, [...$clickIds, ...$clickIds]);
        $left = [];
        foreach ($conn->fetchAll($stmt) as $row) {
            $left[(int) $row['click_id']] = true;
            $left[(int) $row['counted_click_id']] = true;
        }

        return array_values(array_diff(array_keys($left), $clickIds));
    }

    /**
     * One click's group.
     *
     * @return list<int> clicks whose own group has to be worked out after it
     */
    private function refreshOne(int $clickId): array
    {
        $row = $this->stored($clickId);
        $stored = $row['counted_on'] ?? null;
        $click = $this->click($clickId);
        if ($click === null) {
            // Deleted: what counted on it finds another click.
            $left = array_map(static fn (array $m): int => $m['click_id'], $this->members($clickId));
            if ($row !== null) {
                $this->forget($clickId, $row['user_id']);
            }

            return $stored === null || $stored === $clickId ? $left : [...$left, $stored];
        }
        if ($stored === null && !$click['repeat']) {
            return $this->members($clickId) === [] ? [] : $this->rebuild($clickId, null);
        }
        $target = $click['repeat'] ? ($this->realClickOf($click) ?? $clickId) : $clickId;
        $next = $this->rebuild($target, $clickId);
        if ($stored !== null && $stored !== $target) {
            $next[] = $stored;
        }
        if ($target !== $clickId) {
            // Real until now, it may be what other repeat visits count on.
            foreach ($this->members($clickId) as $member) {
                $next[] = $member['click_id'];
            }
        }

        return $next;
    }

    /**
     * Write the rows of the clicks counted on $target, $joining among them.
     *
     * @return list<int> clicks that no longer count on it
     */
    private function rebuild(int $target, ?int $joining): array
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return (new MysqlConversionLedger($this->conn))->clickTransaction(
                    $target,
                    null,
                    fn (?array $locked): array => $locked === null
                        ? ($joining === null ? [] : [$joining])
                        : $this->rebuildLocked($target, $joining)
                );
            } catch (\Throwable $e) {
                if ($attempt >= self::ATTEMPTS || !Connection::isRetryableLockError($e)) {
                    throw $e;
                }
            }
        }
    }

    /** @return list<int> */
    private function rebuildLocked(int $target, ?int $joining): array
    {
        $root = $this->click($target);
        if ($root === null) {
            throw new \UnexpectedValueException('click ' . $target . ' is locked, and no visit of it was read');
        }

        $ids = array_map(static fn (array $m): int => $m['click_id'], $this->members($target));
        if ($joining !== null && $joining !== $target) {
            $ids[] = $joining;
        }
        $strays = [];
        $members = [];
        foreach (array_unique($ids) as $id) {
            $click = $this->click($id);
            if ($click !== null && $click['repeat'] && ($this->realClickOf($click) ?? $id) === $target) {
                $members[$id] = $click;
            } else {
                $strays[] = $id;
            }
        }
        if ($root['repeat'] && $this->realClickOf($root) !== null) {
            // It counts on another click now, and nothing counts on it.
            return [$target, ...$strays, ...array_keys($members)];
        }

        $ledger = new MysqlConversionLedger($this->conn);
        $rows = $ledger->loadRows($target);
        $ownOutcomes = self::hasOutcomes($rows);
        $countedAlone = ClickValueCalculator::countedAsStored($rows);
        $baseline = self::unrecordedValue($root, $rows);
        if ($baseline !== null) {
            $rows[] = $baseline;
        }
        $moved = false;
        $movedCpa = null;
        ksort($members);
        foreach ($members as $id => $click) {
            $own = $ledger->loadRows($id);
            $members[$id]['has_rows'] = $own !== [];
            $members[$id]['has_outcomes'] = self::hasOutcomes($own);
            $moved = $moved || $members[$id]['has_outcomes'];
            if ($click['cpa_units'] !== null && $members[$id]['has_outcomes']) {
                $movedCpa = $click['cpa_units'];
            }
            $countedAlone += ClickValueCalculator::countedAsStored($own);
            $rows = [...$rows, ...$own];
        }
        $mode = $ledger->campaignTerms($root['campaign_id'], $root['user_id'])['mode'];
        $value = ClickValueCalculator::calculate($rows, $mode);

        $this->clear($target, $root['user_id']);
        foreach ($members as $id => $click) {
            if ($click['has_rows'] || !$click['filtered']) {
                $this->write($click, $target, $click['has_outcomes'], null, 0);
            } else {
                $this->clear($id, $root['user_id']);
            }
        }
        if ($root['repeat']) {
            if ($rows !== [] || !$root['filtered']) {
                $this->write($root, $target, $ownOutcomes, $value, 0);
            }
        } elseif ($moved) {
            // The one cost per action of a click with several conversions;
            // a click bought at a price per click keeps that price beside it.
            $this->write($root, $target, true, $value, $movedCpa === null ? 0 : $movedCpa - ($root['cpa_units'] ?? 0));
        }
        if ($moved) {
            $this->writeSuperseded($root, $rows, $countedAlone, $value);
        }

        return $strays;
    }

    /**
     * The visitor's real click before $repeat, or null.
     *
     * @param array{click_id: int, user_id: int, campaign_id: int, click_time: int, ip_id: int, visitor_key: int|null} $repeat
     */
    private function realClickOf(array $repeat): ?int
    {
        // Two clicks with no campaign are not on the same one.
        if ($repeat['campaign_id'] === 0) {
            return null;
        }
        $real = ' AND c.aff_campaign_id = ? AND c.click_filtered = 0 AND c.click_bot = 0'
            // NOT_RECORDED stands for no reason, so it is none here either.
            . ' AND NOT EXISTS (SELECT 1 FROM 202_clicks_filter_reason AS fr WHERE fr.click_id = c.click_id'
            . " AND fr.filter_reason <> '" . ClickFilterVerdict::NOT_RECORDED . "')"
            . ' AND c.click_time >= ? AND c.click_time <= ? AND (c.click_time < ? OR (c.click_time = ? AND c.click_id < ?))'
            . ' AND ' . LatestVisit::isLatest('c')
            . ' ORDER BY c.click_time DESC, c.click_id DESC LIMIT 1';
        $time = $repeat['click_time'];
        $binds = static fn (int $since): array => [
            $repeat['campaign_id'], $since, $time, $time, $time, $repeat['click_id'],
        ];

        if ($repeat['visitor_key'] !== null) {
            $keys = (new IdentityGraph($this->conn))->keysOfPerson($repeat['user_id'], $repeat['visitor_key']);
            $keys = array_values(array_unique([...$keys, $repeat['visitor_key']]));
            $stmt = $this->conn->prepareWrite(
                'SELECT c.click_id FROM 202_clicks_visitor AS v JOIN 202_clicks AS c'
                . ' ON c.click_id = v.click_id AND c.user_id = v.user_id WHERE v.user_id = ? AND v.visitor_key IN (' . implode(',', array_fill(0, count($keys), '?')) . ')'
                . $real
            );
            $this->conn->bind($stmt, 'i' . str_repeat('i', count($keys)) . 'iiiiii', [
                $repeat['user_id'], ...$keys, ...$binds(0),
            ]);
            $row = $this->conn->fetchOne($stmt);
            if ($row !== null) {
                return (int) $row['click_id'];
            }
        }
        if ($repeat['ip_id'] === 0) {
            return null;
        }
        $window = (new MysqlClickFilterStore($this->conn))->settings($repeat['user_id'])->windowSeconds();
        $stmt = $this->conn->prepareWrite(
            'SELECT c.click_id FROM 202_clicks_advance AS a JOIN 202_clicks AS c'
            . ' ON c.click_id = a.click_id AND c.user_id = ? WHERE a.ip_id = ?' . $real
        );
        $this->conn->bind($stmt, 'iiiiiiii', [$repeat['user_id'], $repeat['ip_id'], ...$binds($time - $window)]);
        $row = $this->conn->fetchOne($stmt);

        return $row === null ? null : (int) $row['click_id'];
    }

    /**
     * The repeat visits with a row that are after the click, on its campaign,
     * and by its visitor or from its address.
     *
     * @return list<int>
     */
    private function laterRepeatVisits(int $clickId): array
    {
        $click = $this->click($clickId);
        if ($click === null) {
            return [];
        }
        $keys = $click['visitor_key'] === null
            ? [0]
            : [...(new IdentityGraph($this->conn))->keysOfPerson($click['user_id'], $click['visitor_key']), $click['visitor_key']];
        $stmt = $this->conn->prepareWrite(
            'SELECT rv.click_id FROM 202_repeat_visit_outcomes AS rv'
            . ' LEFT JOIN 202_clicks_visitor AS v ON v.click_id = rv.click_id AND v.user_id = rv.user_id'
            . ' LEFT JOIN 202_clicks_advance AS a ON a.click_id = rv.click_id'
            . ' WHERE rv.user_id = ? AND rv.click_time >= ? AND rv.campaign_id = ? AND rv.is_repeat = 1'
            . ' AND (v.visitor_key IN (' . implode(',', array_fill(0, count($keys), '?')) . ')'
            . ' OR (a.ip_id = ? AND a.ip_id <> 0))'
        );
        $this->conn->bind($stmt, 'iii' . str_repeat('i', count($keys)) . 'i', [
            $click['user_id'], $click['click_time'], $click['campaign_id'], ...$keys, $click['ip_id'],
        ]);

        return array_map(static fn (array $r): int => (int) $r['click_id'], $this->conn->fetchAll($stmt));
    }

    /**
     * The click at its latest visit, or null when it is gone.
     *
     * @return array{click_id: int, user_id: int, campaign_id: int, click_time: int, repeat: bool, filtered: bool,
     *     lead: bool, payout: string, cpa_units: int|null, ip_id: int, visitor_key: int|null}|null
     */
    private function click(int $clickId): ?array
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT c.click_id, c.user_id, c.aff_campaign_id, c.click_time, c.click_filtered, c.click_bot, c.click_lead,'
            . ' c.click_payout, c.click_cpc, fr.filter_reason, a.ip_id, v.visitor_key,'
            . ' cpa.click_id IS NOT NULL AS per_action'
            . ' FROM ' . LatestVisit::of('?') . ' AS c'
            . ' LEFT JOIN 202_clicks_filter_reason AS fr ON fr.click_id = c.click_id'
            . ' LEFT JOIN 202_clicks_advance AS a ON a.click_id = c.click_id'
            . ' LEFT JOIN 202_clicks_visitor AS v ON v.click_id = c.click_id AND v.user_id = c.user_id'
            . ' LEFT JOIN 202_cpa_trackers AS cpa ON cpa.click_id = c.click_id'
        );
        $this->conn->bind($stmt, 'i', [$clickId]);
        $row = $this->conn->fetchOne($stmt);
        if ($row === null) {
            return null;
        }
        $lead = (int) $row['click_lead'] === 1;
        $filtered = (int) $row['click_filtered'] === 1;

        return [
            'click_id' => $clickId,
            'user_id' => (int) $row['user_id'],
            'campaign_id' => (int) $row['aff_campaign_id'],
            'click_time' => (int) $row['click_time'],
            'repeat' => ($row['filter_reason'] ?? null) === ClickFilterVerdict::REPEAT_VISIT && (int) $row['click_bot'] === 0,
            'filtered' => $filtered,
            'lead' => $lead,
            'payout' => (string) $row['click_payout'],
            // A postback conversion puts its tracker's cost per action in
            // click_cpc and clears the filter (p202ApplyConversionClickSide()).
            'cpa_units' => (int) $row['per_action'] === 1 && $lead && !$filtered
                ? Amount::toUnits((string) $row['click_cpc']) : null,
            'ip_id' => (int) ($row['ip_id'] ?? 0),
            'visitor_key' => $row['visitor_key'] === null ? null : (int) $row['visitor_key'],
        ];
    }

    /**
     * The value of a click that was a lead before the ledger and has no row
     * for it, as the baseline row its next conversion would carry it in
     * (MysqlConversionLedger::ensureManaged()): the oldest of the rows.
     *
     * @param array{lead: bool, payout: string} $click
     * @param list<LedgerRow> $rows
     */
    private static function unrecordedValue(array $click, array $rows): ?LedgerRow
    {
        if (!$click['lead']) {
            return null;
        }
        foreach ($rows as $row) {
            if ($row->supersededReason !== \Prosper202\Conversion\Ledger\SupersededReason::PRE_LEDGER) {
                return null;
            }
        }

        return new LedgerRow(0, Amount::toUnits($click['payout']), true, false, null, ConversionSource::LEGACY_BASELINE, null, null, null);
    }

    /** @param list<LedgerRow> $rows */
    private static function hasOutcomes(array $rows): bool
    {
        foreach ($rows as $row) {
            if (!$row->deleted && !$row->isReversal() && !$row->hasFixedSupersession()) {
                return true;
            }
        }

        return false;
    }

    /** @return array{counted_on: int, user_id: int, click_time: int}|null */
    private function stored(int $clickId): ?array
    {
        $stmt = $this->conn->prepareWrite('SELECT counted_click_id, user_id, click_time FROM 202_repeat_visit_outcomes WHERE click_id = ?');
        $this->conn->bind($stmt, 'i', [$clickId]);
        $row = $this->conn->fetchOne($stmt);

        return $row === null ? null
            : ['counted_on' => (int) $row['counted_click_id'], 'user_id' => (int) $row['user_id'],
                'click_time' => (int) $row['click_time']];
    }

    /** @return list<array{click_id: int}> the other clicks stored as counted on this one */
    private function members(int $clickId): array
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT click_id FROM 202_repeat_visit_outcomes WHERE counted_click_id = ? AND click_id <> ? ORDER BY click_id'
        );
        $this->conn->bind($stmt, 'ii', [$clickId, $clickId]);

        return array_map(static fn (array $r): array => ['click_id' => (int) $r['click_id']], $this->conn->fetchAll($stmt));
    }

    private function forget(int $clickId, int $userId): void
    {
        $this->conn->transaction(function () use ($clickId, $userId): void {
            $this->clear($clickId, $userId);
        });
    }

    /** Remove the click's row, and what was superseded on it. */
    private function clear(int $clickId, int $userId): void
    {
        foreach (
            [
                'DELETE FROM 202_repeat_visit_outcomes WHERE click_id = ? AND user_id = ?',
                'DELETE FROM 202_repeat_visit_superseded WHERE click_id = ? AND user_id = ?',
            ] as $sql
        ) {
            $stmt = $this->conn->prepareWrite($sql);
            $this->conn->bind($stmt, 'ii', [$clickId, $userId]);
            $this->conn->executeUpdate($stmt);
        }
    }

    /**
     * @param array{click_id: int, user_id: int, campaign_id: int, click_time: int, repeat: bool, cpa_units: int|null} $click
     */
    private function write(array $click, int $target, bool $hasOutcomes, ?ClickValue $value, int $costUnits): void
    {
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO 202_repeat_visit_outcomes (click_id, user_id, campaign_id, click_time, counted_click_id,'
            . ' is_repeat, has_outcomes, leads, income, cost_moved, cost_added) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            . ' ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), campaign_id = VALUES(campaign_id),'
            . ' click_time = VALUES(click_time), counted_click_id = VALUES(counted_click_id),'
            . ' is_repeat = VALUES(is_repeat), has_outcomes = VALUES(has_outcomes), leads = VALUES(leads),'
            . ' income = VALUES(income), cost_moved = VALUES(cost_moved), cost_added = VALUES(cost_added)'
        );
        $lead = $value !== null && $value->lead;
        $this->conn->bind($stmt, 'iiiiiiiisis', [
            $click['click_id'], $click['user_id'], $click['campaign_id'], $click['click_time'], $target,
            $click['repeat'] ? 1 : 0, $hasOutcomes ? 1 : 0, $lead ? 1 : 0,
            Amount::fromUnits($lead ? (int) $value->valueUnits : 0),
            $click['repeat'] && $hasOutcomes && $click['cpa_units'] !== null ? 1 : 0,
            Amount::fromUnits($costUnits),
        ]);
        $this->conn->executeUpdate($stmt);
    }

    /**
     * @param array{click_id: int, user_id: int} $root
     * @param list<LedgerRow> $rows
     * @param array<int, true> $countedAlone
     */
    private function writeSuperseded(array $root, array $rows, array $countedAlone, ClickValue $value): void
    {
        foreach ($rows as $row) {
            if ($row->convId === 0 || !isset($countedAlone[$row->convId]) || isset($value->counted[$row->convId])) {
                continue;
            }
            $by = $value->derivedSupersessions[$row->reversesConvId ?? $row->convId]['by'] ?? null;
            $stmt = $this->conn->prepareWrite(
                'INSERT INTO 202_repeat_visit_superseded (conv_id, user_id, click_id, superseded_by) VALUES (?, ?, ?, ?)'
                . ' ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), click_id = VALUES(click_id),'
                . ' superseded_by = VALUES(superseded_by)'
            );
            $this->conn->bind($stmt, 'iiii', [$row->convId, $root['user_id'], $root['click_id'], $by]);
            $this->conn->executeUpdate($stmt);
        }
    }
}
