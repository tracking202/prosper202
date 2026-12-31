<?php

declare(strict_types=1);

namespace Prosper202\Click;

use Prosper202\Conversion\BatchInterrupted;
use Prosper202\Conversion\Ledger\MysqlConversionLedger;
use Prosper202\Conversion\MysqlConversionRepository;
use Prosper202\Database\Connection;
use Prosper202\Goals\GoalSubject;
use Prosper202\Notifications\NotificationOutbox;
use Prosper202\Report\RollupDirty;

/**
 * Delete clicks the account names, such as its own test clicks, together
 * with everything they produced: their conversions, their goal outcomes and
 * the goal evidence behind them, and every row ClickRetention deletes with a
 * click.
 *
 * Each click is one transaction, taking the locks the goal engine and the
 * conversion ledger take, in their order: the click's
 * (MysqlConversionLedger::lockClick()), then each of its goal subjects'
 * (202_goal_subjects). Inside it:
 *
 * 1. Every live conversion is soft-deleted as the Delete Subids page
 *    deletes one (MysqlConversionRepository::clearClickInTransaction()):
 *    its revenue event voided, its postbacks cancelled or, where one may
 *    have gone out, retracted, the ledger recomputed and requeued.
 * 2. The goal rows of the click's subjects (the click, and its PurLink
 *    offer subjects) are deleted: outcomes, progress, events and the
 *    subject rows, and the PurLink subjects themselves.
 * 3. The click's rows go (ClickRetention::deleteClicksInTransaction()),
 *    marking the report hours they were summed into.
 *
 * So a click is either wholly deleted or untouched, and a conversion or goal
 * event arriving for it waits on its lock and then finds no click. A batch
 * stopped part-way keeps the clicks before the failure deleted
 * (BatchInterrupted), which names the unfinished IDs so the caller can
 * check and retry them.
 *
 * A click an app install names is refused: the install's goal outcomes are
 * the install's, and its conversions sit on the click, so deleting the click
 * would leave the install counting outcomes whose money was removed.
 *
 * What stays (KEPT): the conversion rows themselves, marked deleted, with
 * their voiding revenue events (the LTV ledger is append-only); a customer
 * whose first click this was; attribution journeys and credits, which the
 * reports read through the click and drop when it is gone; the receipt of a
 * click an edge sent, which keeps the edge from storing it again.
 */
final class ClickDeletion
{
    /** The most clicks one request deletes: each is its own transaction. */
    public const MAX_CLICKS = 500;

    /** What is kept when a click is deleted here, and why. */
    public const KEPT = [
        'conversions' => 'Each conversion row stays, marked deleted, as deleting a conversion leaves it: no report counts it.',
        'revenue_events' => 'The LTV revenue ledger only adds: a deleted conversion\'s revenue is taken back by a voiding event.',
        'customers' => 'A customer whose first click this was stays; the revenue the deleted conversions gave it is voided.',
        'attribution' => 'Journeys and credits stay with their conversions; the reports read them through the click and drop a click that is gone.',
        'edge_receipts' => 'The receipt of a click an edge sent stays, so that sending the click again does not bring it back.',
    ];

    public function __construct(
        private Connection $conn,
        /** Null where only deleteGoalRows() is called. */
        private ?MysqlConversionRepository $conversions,
        private ClickRetention $retention,
    ) {
    }

    /**
     * Which of these click ids are the account's.
     *
     * @param list<int> $clickIds
     * @return list<int> the account's, ascending
     */
    public function owned(int $userId, array $clickIds): array
    {
        $ids = self::ids($clickIds);
        if ($ids === []) {
            return [];
        }
        $stmt = $this->conn->prepareWrite(
            'SELECT DISTINCT click_id FROM 202_clicks WHERE user_id = ? AND click_id ' . self::in($ids) . ' ORDER BY click_id'
        );
        $this->conn->bind($stmt, 'i' . str_repeat('i', count($ids)), [$userId, ...$ids]);

        return array_map(static fn (array $r): int => (int) $r['click_id'], $this->conn->fetchAll($stmt));
    }

    /** @param list<int> $clickIds Clicks selected for this account. */
    public function assertVisitsOwned(int $userId, array $clickIds): void
    {
        $this->assertVisitOwners($userId, $this->visitOwners(self::ids($clickIds)));
    }

    /**
     * @param list<int> $ids
     * @return array<int, array<int, true>> Owner IDs keyed by click ID.
     */
    private function visitOwners(array $ids, bool $lockRows = false): array
    {
        if ($ids === []) {
            return [];
        }
        $stmt = $this->conn->prepareWrite(
            'SELECT click_id, user_id FROM 202_clicks WHERE click_id ' . self::in($ids) . ' ORDER BY click_id'
            . ($lockRows ? ' LOCK IN SHARE MODE' : '')
        );
        $this->conn->bind($stmt, str_repeat('i', count($ids)), $ids);
        $owners = [];
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $owners[(int) $row['click_id']][(int) $row['user_id']] = true;
        }

        return $owners;
    }

    /** @param array<int, array<int, true>> $owners */
    private function assertVisitOwners(int $userId, array $owners): void
    {
        $conflicts = [];
        foreach ($owners as $clickId => $accounts) {
            if ($accounts !== [$userId => true]) {
                $conflicts[] = $clickId;
            }
        }
        if ($conflicts !== []) {
            throw new ClickDeletionConflict('Not every visit of the selected clicks belongs to this account.', $conflicts);
        }
    }

    /**
     * The clicks an app install of the account names, each with how many.
     *
     * @param list<int> $clickIds
     * @return array<int, int>
     */
    public function namedByInstalls(int $userId, array $clickIds): array
    {
        $ids = self::ids($clickIds);
        if ($ids === []) {
            return [];
        }
        $stmt = $this->conn->prepareWrite(
            'SELECT click_id, COUNT(*) AS n FROM 202_app_installs WHERE user_id = ? AND click_id ' . self::in($ids)
            . ' GROUP BY click_id ORDER BY click_id'
        );
        $this->conn->bind($stmt, 'i' . str_repeat('i', count($ids)), [$userId, ...$ids]);
        $out = [];
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $out[(int) $row['click_id']] = (int) $row['n'];
        }

        return $out;
    }

    /**
     * What deleting these clicks of the account would remove, read now:
     * each click with its own counts, and the totals per kind and per table.
     *
     * @param list<int> $clickIds the account's (owned())
     * @return array{clicks: list<array<string, int|null>>, totals: array<string, int>, rows: array<string, int>, kept: array<string, string>}
     */
    public function preview(int $userId, array $clickIds): array
    {
        $ids = self::ids($clickIds);

        return $this->conn->transaction(function () use ($userId, $ids): array {
            $owners = $this->visitOwners($ids, lockRows: true);
            $this->assertVisitOwners($userId, $owners);

            return $this->previewCounts($userId, array_keys($owners));
        });
    }

    /** @param list<int> $ids */
    private function previewCounts(int $userId, array $ids): array
    {
        $clicks = [];
        $leadIds = [];
        $totals = array_fill_keys([
            'clicks', 'visits', 'conversions', 'revenue_events_voided', 'goal_outcomes', 'goal_outcomes_live',
            'goal_events', 'goal_progress', 'goal_subjects', 'purlink_goal_subjects',
            'postbacks_unsent_cancelled', 'postbacks_may_have_been_sent',
        ], 0);
        $rows = array_fill_keys(ClickRetention::TABLES, 0);
        if ($ids === []) {
            return ['clicks' => [], 'totals' => $totals, 'rows' => $rows, 'kept' => self::KEPT];
        }
        $in = self::in($ids);
        $idTypes = str_repeat('i', count($ids));

        // Every visit's row: the preview shows each click as it is now (its
        // latest visit's campaign and time) and how many visits go with it.
        $stmt = $this->conn->prepareWrite(
            'SELECT c.click_id, c.click_time, c.click_lead, c.aff_campaign_id FROM 202_clicks AS c'
            . ' LEFT JOIN 202_clicks_rotator AS r ON r.click_id = c.click_id WHERE c.user_id = ? AND c.click_id ' . $in
            . ' ' . LatestVisit::orderBy('c', 'r')
        );
        $this->conn->bind($stmt, 'i' . $idTypes, [$userId, ...$ids]);
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $clickId = (int) $row['click_id'];
            if ((int) $row['click_lead'] === 1) {
                $leadIds[$clickId] = $clickId;
            }
            $clicks[$clickId] ??= [
                'click_id' => $clickId,
                'aff_campaign_id' => (int) $row['aff_campaign_id'],
                'click_time' => (int) $row['click_time'],
                'click_lead' => 0,
                'visits' => 0,
                'conversions' => 0,
                'goal_outcomes' => 0,
            ];
            $clicks[$clickId]['click_lead'] = max((int) $row['click_lead'], $clicks[$clickId]['click_lead']);
            $clicks[$clickId]['visits']++;
        }

        // All conversions can have queued deliveries. Only live conversions
        // contribute to the deletion count. Voiding revenue also requires a customer and an event,
        // and no void yet under this generation's key (MysqlConversionRepository::voidRevenueEvent()):
        // a sale's deletion already voided its live reversal's event.
        $stmt = $this->conn->prepareWrite(
            "SELECT cl.conv_id, cl.click_id, cl.deleted,
                    CASE WHEN cl.source = 'goal' AND cl.superseded_reason IN ('replay', 'reevaluation') THEN cl.superseded_by ELSE NULL END AS replacement,
                    (cl.customer_id IS NOT NULL AND cl.customer_id > 0
                     AND EXISTS (SELECT 1 FROM 202_revenue_events re WHERE re.conv_id = cl.conv_id AND re.user_id = cl.user_id)
                     AND NOT EXISTS (SELECT 1 FROM 202_revenue_events rv WHERE rv.user_id = cl.user_id
                         AND rv.idempotency_key = CONCAT('void:conv:', cl.conv_id,
                             (SELECT IF(COUNT(*) = 0, '', CONCAT(':', COUNT(*))) FROM 202_revenue_events ri
                              WHERE ri.user_id = cl.user_id AND ri.idempotency_key LIKE CONCAT('reinstate:conv:', cl.conv_id, ':%'))))) AS voids
             FROM 202_conversion_logs cl
             WHERE cl.user_id = ? AND cl.click_id " . $in
        );
        $this->conn->bind($stmt, 'i' . $idTypes, [$userId, ...$ids]);
        $replacements = [];
        $conversionClicks = [];
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $convId = (int) $row['conv_id'];
            $conversionClicks[$convId] = (int) $row['click_id'];
            $replacements[$convId] = $row['replacement'] !== null ? (int) $row['replacement'] : null;
            if ((int) $row['deleted'] !== 0) {
                continue;
            }
            $totals['conversions']++;
            $totals['revenue_events_voided'] += (int) $row['voids'];
            if (isset($clicks[(int) $row['click_id']])) {
                $clicks[(int) $row['click_id']]['conversions']++;
            }
        }

        // Clearing an unmanaged lead records and deletes its carried value in a baseline row.
        foreach ((new MysqlConversionLedger($this->conn))->leadsMissingLegacyBaseline(array_values($leadIds)) as $clickId) {
            $clicks[$clickId]['conversions']++;
            $totals['conversions']++;
        }
        foreach ($replacements as $convId => $replacement) {
            if ($replacement !== null && ($conversionClicks[$replacement] ?? null) !== $conversionClicks[$convId]) {
                $replacements[$convId] = null;
            }
        }
        $totals = array_replace($totals, (new NotificationOutbox($this->conn))->previewRetirements($userId, $replacements));

        foreach ($this->subjectsOf($userId, $ids, false) as [$type, $subjectId, $clickId]) {
            if ($type === GoalSubject::PURLINK) {
                $totals['purlink_goal_subjects']++;
            }
            $outcomes = $this->countSubject(
                'SELECT COUNT(*) AS n, COALESCE(SUM(superseded_at IS NULL), 0) AS m FROM 202_goal_outcomes'
                . ' WHERE subject_type = ? AND subject_id = ? AND user_id = ?', $userId, $type, $subjectId);
            $totals['goal_outcomes'] += $outcomes['all'];
            $totals['goal_outcomes_live'] += $outcomes['matching'];
            if (isset($clicks[$clickId])) {
                $clicks[$clickId]['goal_outcomes'] += $outcomes['matching'];
            }
            $totals['goal_events'] += $this->countSubject(
                'SELECT COUNT(*) AS n, 0 AS m FROM 202_goal_events WHERE subject_type = ? AND subject_id = ? AND user_id = ?',
                $userId, $type, $subjectId)['all'];
            $totals['goal_progress'] += $this->countSubject(
                'SELECT COUNT(*) AS n, 0 AS m FROM 202_goal_progress WHERE subject_type = ? AND subject_id = ? AND user_id = ?',
                $userId, $type, $subjectId)['all'];
            $totals['goal_subjects'] += $this->countSubject(
                'SELECT COUNT(*) AS n, 0 AS m FROM 202_goal_subjects WHERE subject_type = ? AND subject_id = ? AND user_id = ?',
                $userId, $type, $subjectId)['all'];
        }

        foreach (ClickRetention::TABLES as $table) {
            if ($table === '202_edge_clicks') {
                continue; // kept (KEPT)
            }
            $stmt = $this->conn->prepareWrite('SELECT COUNT(*) AS n FROM `' . $table . '` WHERE click_id ' . $in);
            $this->conn->bind($stmt, $idTypes, $ids);
            $count = $this->conn->fetchOne($stmt);
            if ($count === null) {
                throw new \RuntimeException('A count of ' . $table . ' answered no row');
            }
            $rows[$table] = (int) $count['n'];
        }
        $totals['clicks'] = count($clicks);
        $totals['visits'] = $rows['202_clicks'];
        ksort($clicks, SORT_NUMERIC);

        return ['clicks' => array_values($clicks), 'totals' => $totals, 'rows' => $rows, 'kept' => self::KEPT];
    }

    /**
     * Delete these clicks of the account, each in its own transaction, in
     * ascending order. A click that is no longer there (deleted already, or
     * by another request) is counted as such and passed over.
     *
     * @param list<int> $clickIds
     * @param (callable(int): bool)|null $matchesFilter Rechecks the resolved selection while the click is locked.
     * @return array{clicks_deleted: int, already_gone: int, conversions: int, goal_outcomes: int, goal_events: int, goal_progress: int, goal_subjects: int, purlink_goal_subjects: int, rows: array<string, int>}
     * @throws ClickDeletionRefused when a click is named by an app install (nothing of that click was written)
     * @throws ClickDeletionConflict when ownership or filter membership changes before the first delete
     * @throws BatchInterrupted when a click's delete fails; the clicks before it stay deleted
     */
    public function delete(int $userId, array $clickIds, ?callable $matchesFilter = null): array
    {
        $done = [
            'clicks_deleted' => 0, 'already_gone' => 0, 'conversions' => 0, 'goal_outcomes' => 0,
            'goal_events' => 0, 'goal_progress' => 0, 'goal_subjects' => 0, 'purlink_goal_subjects' => 0,
            'rows' => array_fill_keys(ClickRetention::TABLES, 0),
        ];
        $ledger = new MysqlConversionLedger($this->conn);
        $ids = self::ids($clickIds);
        foreach ($ids as $index => $clickId) {
            $work = function () use ($ledger, $userId, $clickId, $matchesFilter): ?array {
                RollupDirty::holdAccounts($this->conn, [$userId]);
                $click = $ledger->lockClick($clickId, $userId);
                $owners = $this->visitOwners([$clickId], lockRows: true);
                if ($click !== null || isset($owners[$clickId][$userId])) {
                    $this->assertVisitOwners($userId, $owners);
                }
                if ($matchesFilter !== null && ($click === null || !$matchesFilter($clickId))) {
                    throw new ClickDeletionConflict('A click no longer matches the confirmed filter. Preview the selection again.', [$clickId]);
                }

                return $click === null ? null : $this->deleteLocked($userId, $clickId, $click);
            };
            try {
                try {
                    $one = $this->conn->transaction($work);
                } catch (\Throwable $e) {
                    // A deadlock, or a table changed by the cron, rolled the whole
                    // transaction back: run it again once. A lock wait timeout is not retried (CLAUDE.md #34).
                    if (!Connection::isRunAgainError($e)) {
                        throw $e;
                    }
                    $one = $this->conn->transaction($work);
                }
            } catch (ClickDeletionRefused | ClickDeletionConflict $e) {
                if ($done['clicks_deleted'] > 0) {
                    throw new BatchInterrupted('click ' . $clickId, $done['clicks_deleted'], null, $e, array_slice($ids, $index));
                }
                throw $e;
            } catch (\Throwable $e) {
                throw new BatchInterrupted('click ' . $clickId, $done['clicks_deleted'], null, $e, array_slice($ids, $index));
            }
            if ($one === null) {
                $done['already_gone']++;
                continue;
            }
            $done['clicks_deleted']++;
            ClickRetention::refreshLeftBehind($this->conn, $one['left']);
            foreach (['conversions', 'goal_outcomes', 'goal_events', 'goal_progress', 'goal_subjects', 'purlink_goal_subjects'] as $k) {
                $done[$k] += $one[$k];
            }
            foreach ($one['rows'] as $table => $n) {
                $done['rows'][$table] += $n;
            }
        }

        return $done;
    }

    /**
     * One click, under its lock (taken first in the transaction).
     *
     * @param array<string, mixed> $click the lock's row
     * @return array{conversions: int, goal_outcomes: int, goal_events: int, goal_progress: int, goal_subjects: int, purlink_goal_subjects: int, rows: array<string, int>, left: list<int>}
     */
    private function deleteLocked(int $userId, int $clickId, array $click): array
    {
        // The click's lock is held, so an install attributed to it has
        // committed before this read or waits for it and finds no click.
        $installs = $this->namedByInstalls($userId, [$clickId]);
        if ($installs !== []) {
            throw new ClickDeletionRefused([$clickId => $installs[$clickId]]);
        }

        $subjects = $this->lockedSubjects($userId, $clickId);
        if ($this->conversions === null) {
            throw new \LogicException('Deleting a click needs the conversion repository.');
        }
        $out = ['conversions' => count($this->conversions->clearClickInTransaction($userId, $clickId, $click, deletingClick: true))]
            + $this->deleteSubjects($userId, $clickId, $subjects);

        return $out + $this->retention->deleteClicksInTransaction([$clickId], keepingReceipts: true);
    }

    /**
     * The goal rows of a click whose conversions retention has deleted
     * (Prosper202\Privacy\AccountRetention), in the caller's transaction.
     *
     * @return array{goal_outcomes: int, goal_events: int, goal_progress: int, goal_subjects: int, purlink_goal_subjects: int}
     */
    public function deleteGoalRows(int $userId, int $clickId): array
    {
        return $this->conn->joinTransaction(
            fn (): array => $this->deleteSubjects($userId, $clickId, $this->lockedSubjects($userId, $clickId))
        );
    }

    /** @return list<array{0: string, 1: int, 2: int}> in the goal engine's order: the click's lock (the caller's), then each subject's row */
    private function lockedSubjects(int $userId, int $clickId): array
    {
        $subjects = $this->subjectsOf($userId, [$clickId], true);
        foreach ($subjects as [$type, $subjectId]) {
            $lock = $this->conn->prepareWrite('SELECT user_id FROM 202_goal_subjects WHERE subject_type = ? AND subject_id = ? FOR UPDATE');
            $this->conn->bind($lock, 'si', [$type, $subjectId]);
            $row = $this->conn->fetchOne($lock);
            if ($row !== null && (int) $row['user_id'] !== $userId) {
                throw new \RuntimeException('goal subject ' . $type . ' ' . $subjectId . ' of click ' . $clickId . ' is not this account\'s; nothing of the click was deleted');
            }
        }

        return $subjects;
    }

    /**
     * @param list<array{0: string, 1: int, 2: int}> $subjects
     * @return array{goal_outcomes: int, goal_events: int, goal_progress: int, goal_subjects: int, purlink_goal_subjects: int}
     */
    private function deleteSubjects(int $userId, int $clickId, array $subjects): array
    {
        $out = ['goal_outcomes' => 0, 'goal_events' => 0, 'goal_progress' => 0, 'goal_subjects' => 0, 'purlink_goal_subjects' => 0];
        foreach ($subjects as [$type, $subjectId]) {
            $out['goal_outcomes'] += $this->deleteOfSubject(
                'DELETE FROM 202_goal_outcomes WHERE subject_type = ? AND subject_id = ? AND user_id = ?', $type, $subjectId, $userId);
            $out['goal_progress'] += $this->deleteOfSubject(
                'DELETE FROM 202_goal_progress WHERE subject_type = ? AND subject_id = ? AND user_id = ?', $type, $subjectId, $userId);
            $out['goal_events'] += $this->deleteOfSubject(
                'DELETE FROM 202_goal_events WHERE subject_type = ? AND subject_id = ? AND user_id = ?', $type, $subjectId, $userId);
            $out['goal_subjects'] += $this->deleteOfSubject(
                'DELETE FROM 202_goal_subjects WHERE subject_type = ? AND subject_id = ? AND user_id = ?', $type, $subjectId, $userId);
        }
        $stmt = $this->conn->prepareWrite('DELETE FROM 202_purlink_goal_subjects WHERE click_id = ? AND user_id = ?');
        $this->conn->bind($stmt, 'ii', [$clickId, $userId]);
        $out['purlink_goal_subjects'] = $this->conn->executeUpdate($stmt);

        return $out;
    }

    private function deleteOfSubject(string $sql, string $type, int $subjectId, int $userId): int
    {
        $stmt = $this->conn->prepareWrite($sql);
        $this->conn->bind($stmt, 'sii', [$type, $subjectId, $userId]);

        return $this->conn->executeUpdate($stmt);
    }

    /**
     * The goal subjects of these clicks: each click itself, and each of its
     * PurLink offer subjects (202_purlink_goal_subjects).
     *
     * @param list<int> $clickIds
     * @return list<array{0: string, 1: int, 2: int}> [type, subject id, click id]
     */
    private function subjectsOf(int $userId, array $clickIds, bool $lock): array
    {
        $subjects = [];
        foreach ($clickIds as $clickId) {
            $subjects[] = [GoalSubject::CLICK, $clickId, $clickId];
        }
        $sql = 'SELECT subject_id, click_id FROM 202_purlink_goal_subjects WHERE user_id = ? AND click_id ' . self::in($clickIds)
            . ' ORDER BY subject_id' . ($lock ? ' FOR UPDATE' : '');
        $stmt = $this->conn->prepareWrite($sql);
        $this->conn->bind($stmt, 'i' . str_repeat('i', count($clickIds)), [$userId, ...$clickIds]);
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $subjects[] = [GoalSubject::PURLINK, (int) $row['subject_id'], (int) $row['click_id']];
        }

        return $subjects;
    }

    /** @return array{all: int, matching: int} */
    private function countSubject(string $sql, int $userId, string $type, int $subjectId): array
    {
        $stmt = $this->conn->prepareWrite($sql);
        $this->conn->bind($stmt, 'sii', [$type, $subjectId, $userId]);
        $row = $this->conn->fetchOne($stmt);
        if ($row === null) {
            throw new \RuntimeException('A count of a goal subject\'s rows answered no row');
        }

        return ['all' => (int) $row['n'], 'matching' => (int) $row['m']];
    }

    /**
     * @param list<int> $clickIds
     * @return list<int> positive, unique, ascending
     */
    private static function ids(array $clickIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $clickIds), static fn (int $id): bool => $id > 0)));
        sort($ids);

        return $ids;
    }

    /** @param list<int> $ids non-empty */
    private static function in(array $ids): string
    {
        return 'IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
    }
}
