<?php

declare(strict_types=1);

namespace Prosper202\Click;

use Prosper202\Conversion\Ledger\SupersededReason;
use Prosper202\Database\Connection;
use Prosper202\Edge\EdgeLedger;
use Prosper202\Report\RollupDirty;

/**
 * Click-data retention: the one routine that deletes clicks, behind both of
 * the cron job's deletions (202-cronjobs/index.php), which read their
 * settings from user 1's preferences and apply to every account's clicks:
 *
 *  - **automatic** (`user_auto_database_optimization_days`; the page's
 *    "Delete click data older than", PUT /system/retention): every click all
 *    of whose rows are older than midnight that began the day that many days
 *    before today (cutoff());
 *  - **scheduled** (`user_delete_data_before`; the page's Advanced ›
 *    "Delete click data from before", POST /system/retention/delete-before):
 *    every click all of whose rows are older than the stored time, midnight
 *    that began the chosen day in the scheduler's zone — the same rule as the
 *    automatic deletion, by the same query (expiredClicks()), and the one the
 *    API's preview counts by (countOlderThan()).
 *
 * The scheduled deletion used to store an id instead: MAX(click_id) of the
 * clicks recorded at or before the day, in `user_delete_data_clickid`, and
 * delete every click below it. An id range is not a time range (below), so
 * it deleted a click re-clicked after the day and kept the newest click from
 * before it (measured live: a deletion "from before Oct 7" deleted a click
 * whose second row was recorded on Oct 7, and kept one from Oct 4). Nothing
 * writes the id any more; an install that scheduled one before still has it
 * honoured as it was promised (deleteBelow()), because the day it was made
 * from was never stored and cannot be recovered from it. A stored time wins
 * over an id beside it: every writer of the time clears the id in the same
 * statement, so the two together are only ever a hand edit, and the time is
 * the schedule the current page or API made.
 *
 * Both select click ids and hand them to deleteClicks(), which deletes a
 * batch from every table in TABLES in one transaction — so no table keeps a
 * row of a click another table has lost — and marks the attribution report
 * rollup's hours in the same transaction (RollupDirty::clicksDeleted();
 * AttributionRollup rule 2), so the rollup re-sums them from what remains,
 * as 202_dataengine, deleted in the same batch, already reads.
 *
 * Why a deletion by date selects the expired clicks' ids rather than an id
 * boundary: click_id is not ordered by click_time. A redirect takes
 * click_time before it allocates the id (dl.php reads time() some two
 * hundred lines earlier, with geo and filter lookups between), so concurrent
 * requests interleave; and a rotator re-click (rtr.php, ?lpr=) gives an
 * existing click another 202_clicks row at the time of the re-click. The
 * automatic job this replaced took MIN(click_id) of the expired clicks and
 * deleted the ids below it — below the oldest expired click, so in practice
 * nothing (CLAUDE.md #26).
 *
 * A click is expired when every one of its rows is: a click re-clicked
 * inside the window is kept whole, old row included, until its newest row
 * ages out, because its other tables' rows are the re-click's.
 *
 * Batching: BATCH clicks a transaction, for as long as the caller's deadline
 * allows; a backlog drains over the following runs, oldest first, each batch
 * holding row locks on its own clicks only. Every read and write goes
 * through Connection, which throws on any failure (CLAUDE.md #1): a failed
 * batch rolls back whole and the exception reaches the cron job's log.
 */
final class ClickRetention
{
    /** Clicks deleted in one transaction. */
    public const BATCH = 1000;

    /** How long each of the two deletions may run in one cron run. */
    public const RUN_SECONDS = 20;

    /** The most days automatic deletion accepts (the page's and the API's limit). */
    public const MAX_DAYS = 36500;

    /** How many click ids the preview reads at once. */
    public const COUNT_SPAN = 10000;

    /**
     * Every table that holds a click's rows, deleted with it. 202_clicks
     * goes last only for readability; the batch is one transaction.
     */
    public const TABLES = [
        '202_clicks_advance',
        '202_clicks_record',
        '202_clicks_site',
        '202_clicks_spy',
        // A decision must not outlive its customer link or refusal history.
        '202_offer_decisions',
        '202_clicks_tracking',
        '202_clicks_variable',
        '202_clicks_rotator',
        '202_cpa_trackers',
        '202_google',
        '202_bing',
        '202_facebook',
        '202_dataengine',
        // The identity graph's per-click rows: the signals a click carried
        // and the visitor key it was given. UserDataPurge can reach
        // observations only through the click's 202_clicks row, so left
        // behind they would outlive a later deletion of their account.
        '202_identity_observations',
        '202_clicks_visitor',
        '202_clicks_filter_reason',
        '202_repeat_visit_outcomes',
        '202_repeat_visit_superseded',
        '202_purlink_exit_order',
        '202_purlink_pixel_fires',
        '202_clicks_publisher',
        '202_clicks_ad_ids',
        '202_click_consent_refusals',
        '202_click_consent_states',
        '202_consent_records',
        '202_click_openai_refs',
        '202_click_request_flags',
        '202_click_agents',
        '202_edge_clicks',
        '202_click_latest_visits',
        // The records behind the event ledger's commitments; the chain itself names no click.
        '202_ledger_records',
        '202_clicks',
    ];

    /** The index deleteSql() finds a click's rows by, where it is not the primary key. */
    public const CLICK_INDEX = [
        '202_clicks' => 'click_id',
        '202_clicks_spy' => 'click_id',
        '202_clicks_variable' => 'click_id',
        '202_consent_records' => 'click_id',
        '202_ledger_records' => 'click_conversion',
        '202_offer_decisions' => 'click_retention',
        '202_purlink_pixel_fires' => 'click_id',
        '202_repeat_visit_superseded' => 'click_id',
    ];

    /**
     * Every other table with a column that holds a click id, and why its rows
     * stay when the click goes. ClickRetentionCoversEveryClickTableTest holds
     * TABLES and this list to the schema: a new click-keyed table fails it
     * until it is placed in one of them.
     */
    public const KEPT = [
        '202_clicks_counter' => 'the click id allocator: an emptied AUTO_INCREMENT table restarts at 1 on MySQL 5.7 and MariaDB before 10.2.4 after a restart, and new clicks would reuse the ids conversions still name',
        '202_conversion_logs' => 'conversions: the money, and the ledger that counts it, outlive the click they came through',
        '202_purlink_goal_subjects' => 'the per-offer goal subjects stay with their outcomes when the click is deleted',
        '202_attribution_journeys' => 'a conversion\'s journey, kept with the conversion; the rollup and the reports join the click and drop a touch whose click is gone',
        '202_attribution_credits' => 'a conversion\'s credits, kept with the conversion: its totals stay whole; breakdowns join the click',
        '202_attribution_rollup_dirty_clicks' => 'rollup marks: resolving a click that is gone marks the hours of the journeys that still hold it',
        '202_attribution_backfill' => 'next_click_id and through_click_id are the ledger backfill\'s cursor, not a click\'s row',
        '202_postback_queue' => 'postbacks waiting to be recorded, pruned on their own ages; one whose click is gone fails and is shown',
        '202_reclick_backfill' => 'next_click_id and through_click_id are the re-click backfill\'s cursor,'
            . ' not a click\'s row',
        '202_repeat_visit_backfill' => 'next_click_id and through_click_id are the repeat visits\' backfill\'s cursor,'
            . ' not a click\'s row',
        '202_ipqs_progress' => 'cursor_click_id is IPQualityScore scoring\'s cursor, not a click\'s row',
        '202_identity_merges' => 'a merge of two visitors, with the click that proved it: the visitors stay merged, and the row goes with its account',
        '202_app_installs' => 'app installs, pruned by AppRetention on their own windows',
        '202_revenue_events' => 'the LTV revenue ledger: money, kept with the customer',
        '202_engagement_events' => 'LTV engagement events, kept with the customer',
        '202_personalization_tokens' => 'personalization tokens, purged on their own replay window',
        '202_customers' => 'first_click_id: the customer\'s first click, kept as the customer\'s acquisition record',
        '202_users_pref' => 'user_delete_data_clickid is the scheduled deletion\'s marker (an earlier version\'s form)',
        '202_inbound_log' => 'the inbound log names the click a request asked for, which may never have existed; it is pruned to its own bound',
        '202_held_payment_notifications' => 'held for its currency; recorded later, a click that is gone is refused',
        '202_payment_references' => 'a subscription\'s click; a payment for a click that is gone is refused',
        '202_edge_state' => 'the running count of the clicks an edge sent and their highest ids: what the install has recorded, whatever is deleted since',
        '202_edge_refusals' => 'clicks an edge sent that were refused, so no click has the id; pruned to its own bound',
        '202_provider_receipt_claims' => 'a receipt\'s owner, kept with its conversion: a retry cannot claim another sale',
        '202_referral_documents' => 'merchant-signed receipts: evidence of a sale, kept as its conversion is; no buyer data',
        '202_shopify_pending_refunds' => 'click_id is always zero; the order click is resolved only when the refund settles',
    ];

    /** @var callable(): int */
    private $clock;

    /** @param (callable(): int)|null $clock */
    public function __construct(private Connection $conn, private int $batch = self::BATCH, ?callable $clock = null)
    {
        if ($batch < 1) {
            throw new \InvalidArgumentException('a retention batch holds at least one click');
        }
        $this->clock = $clock ?? static fn (): int => time();
    }

    /**
     * The automatic deletion's cutoff: midnight that began the day $days days
     * before $now's, in PHP's time zone (the cron job's, as it always was).
     * Clicks before it are deleted; $days whole days and today are kept.
     */
    public static function cutoff(int $days, int $now): int
    {
        if ($days < 1 || $days > self::MAX_DAYS) {
            throw new \InvalidArgumentException('automatic deletion keeps 1 to ' . self::MAX_DAYS . ' days, not ' . $days);
        }

        return (new \DateTimeImmutable('@' . $now))
            ->setTimezone(new \DateTimeZone(date_default_timezone_get()))
            ->setTime(0, 0)
            ->modify('-' . $days . ' days')
            ->getTimestamp();
    }

    /**
     * Run the automatic deletion user 1's preferences ask for, until
     * $deadline. Off (0, or no preferences row) deletes nothing.
     *
     * @return array{days: int, cutoff: int|null, clicks: int, rows: array<string, int>, batches: int, complete: bool}
     */
    public function runAutomatic(int $deadline): array
    {
        $prefs = $this->ownerPrefs();
        $days = self::days($prefs['user_auto_database_optimization_days'] ?? null);
        if ($days === 0) {
            return ['days' => 0, 'cutoff' => null] + self::emptyReport();
        }
        $cutoff = self::cutoff($days, ($this->clock)());
        $report = $this->deleteOlderThan($cutoff, $deadline);
        // The receipts clicks deleted by name left (ClickDeletion): from here on the cutoff keeps those clicks out.
        $ledger = new EdgeLedger($this->conn);
        $left = $report['complete'];
        while ($left && ($this->clock)() < $deadline) {
            $left = $ledger->dropReceipts($cutoff, $this->batch) > 0;
        }

        return ['days' => $days, 'cutoff' => $cutoff] + $report;
    }

    /**
     * Run the one-off deletion scheduled on user 1's preferences, until
     * $deadline: by the stored time when there is one, else by an id marker
     * an earlier version stored. None scheduled deletes nothing.
     *
     * @return array{before: int|null, marker: int|null, clicks: int, rows: array<string, int>, batches: int,
     *     complete: bool}
     */
    public function runScheduled(int $deadline): array
    {
        ['before' => $before, 'marker' => $marker] = self::scheduled($this->ownerPrefs());
        if ($before !== null) {
            return ['before' => $before, 'marker' => null] + $this->deleteOlderThan($before, $deadline);
        }
        if ($marker !== null) {
            return ['before' => null, 'marker' => $marker] + $this->deleteBelow($marker, $deadline);
        }

        return ['before' => null, 'marker' => null] + self::emptyReport();
    }

    /**
     * What user 1's preferences schedule: the time (user_delete_data_before)
     * when one is stored — an id beside it is not read — else the id marker
     * an earlier version stored (user_delete_data_clickid). Unreadable is an
     * error, never "none".
     *
     * @param array<string, mixed> $prefs a 202_users_pref row
     * @return array{before: int|null, marker: int|null}
     */
    public static function scheduled(array $prefs): array
    {
        $before = self::cutoffTime($prefs['user_delete_data_before'] ?? null);
        if ($before !== null) {
            return ['before' => $before, 'marker' => null];
        }

        return ['before' => null, 'marker' => self::marker($prefs['user_delete_data_clickid'] ?? null)];
    }

    /**
     * Delete every click all of whose rows are older than $cutoff, a batch
     * at a time, each account in turn, until none is left or $deadline.
     *
     * @return array{clicks: int, rows: array<string, int>, batches: int, complete: bool}
     */
    public function deleteOlderThan(int $cutoff, int $deadline): array
    {
        $report = self::emptyReport();
        $users = $this->accountsOlderThan($cutoff);
        if ($users !== []) {
            (new EdgeLedger($this->conn))->clicksDeleted($cutoff);
        }

        while ($users !== []) {
            foreach ($users as $k => $userId) {
                if (($this->clock)() >= $deadline) {
                    return $report;
                }
                $ids = $this->expiredClicks($userId, $cutoff, $this->batch);
                if ($ids === []) {
                    unset($users[$k]);
                    continue;
                }
                $report = self::add($report, $this->deleteClicks($ids), count($ids));
            }
        }
        $report['complete'] = true;

        return $report;
    }

    /**
     * What deleteOlderThan($cutoff) would delete now: the clicks, and their
     * rows in each of TABLES. The API's preview of a scheduled deletion. A
     * click re-clicked at or after the cutoff is in neither, and neither is a
     * row whose 202_clicks row is already gone — deleteOlderThan() reaches a
     * click through its 202_clicks rows.
     *
     * @return array{clicks: int, rows: array<string, int>}
     */
    public function countOlderThan(int $cutoff): array
    {
        $counts = ['clicks' => 0, 'rows' => array_fill_keys(self::TABLES, 0)];
        foreach ($this->expiredByIds($cutoff) as [$first, $last, $visits]) {
            $counts['clicks'] += count($visits);
            foreach (self::TABLES as $table) {
                $rows = $table === '202_clicks' ? $visits : $this->rowsByClick($table, $first, $last);
                $counts['rows'][$table] += array_sum(array_intersect_key($rows, $visits));
            }
        }

        return $counts;
    }

    /** How many clicks deleteOlderThan($cutoff) would delete now: countOlderThan()'s clicks alone. */
    public function clicksOlderThan(int $cutoff): int
    {
        $clicks = 0;
        foreach ($this->expiredByIds($cutoff) as [, , $visits]) {
            $clicks += count($visits);
        }

        return $clicks;
    }

    /**
     * The clicks EXPIRED selects, over every account: those whose latest
     * visit is before the cutoff. Read by spans of COUNT_SPAN ids, only those
     * that hold a visit from before it, each as its first id, its last and
     * its clicks (id => rows in 202_clicks). A span is one read a partition;
     * EXPIRED looks each click up in every later partition.
     *
     * @return \Generator<int, array{int, int, non-empty-array<int, int>}>
     */
    private function expiredByIds(int $cutoff): \Generator
    {
        $spans = [];
        foreach ($this->accountsOlderThan($cutoff) as $userId) {
            $stmt = $this->conn->prepareWrite(
                'SELECT DISTINCT click_id DIV ? AS span FROM 202_clicks WHERE user_id = ? AND click_time < ?'
            );
            $this->conn->bind($stmt, 'iii', [self::COUNT_SPAN, $userId, $cutoff]);
            foreach ($this->conn->fetchAll($stmt) as $row) {
                $spans[(int) $row['span']] = true;
            }
        }
        foreach (array_keys($spans) as $span) {
            $first = $span * self::COUNT_SPAN;
            $last = $first + self::COUNT_SPAN - 1;
            $visits = $this->rowsByClick('202_clicks', $first, $last, $cutoff);
            if ($visits !== []) {
                yield [$first, $last, $visits];
            }
        }
    }

    /**
     * How many rows a table holds of each click from $first to $last. With
     * $before (202_clicks), only of the clicks with no visit at or after it.
     *
     * @return array<int, int> click_id => rows
     */
    private function rowsByClick(string $table, int $first, int $last, ?int $before = null): array
    {
        $stmt = $this->conn->prepareWrite('SELECT click_id, COUNT(*) AS n FROM `' . $table . '`'
            . ' FORCE INDEX (' . (self::CLICK_INDEX[$table] ?? 'PRIMARY') . ') WHERE click_id BETWEEN ? AND ?'
            . ' GROUP BY click_id' . ($before === null ? '' : ' HAVING MAX(click_time) < ?'));
        if ($before === null) {
            $this->conn->bind($stmt, 'ii', [$first, $last]);
        } else {
            $this->conn->bind($stmt, 'iii', [$first, $last, $before]);
        }
        $rows = [];
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $rows[(int) $row['click_id']] = (int) $row['n'];
        }

        return $rows;
    }

    /** One batch of an account's own retention (Prosper202\Privacy\AccountRetention): the clicks deleted. */
    public function deleteBatchOfAccount(int $userId, int $cutoff, int $limit): int
    {
        // A click another account has a row of too is not this account's to delete.
        $ids = $this->expiredClicks($userId, $cutoff, $limit, ' AND NOT EXISTS (SELECT 1 FROM 202_clicks AS other'
            . ' WHERE other.click_id = c.click_id AND other.user_id <> c.user_id)');
        // The cutoff an edge's late clicks are held to is the whole install's, so what this account deleted is known by its receipts.
        $this->deleteClicks($ids, keepingReceipts: true);

        return count($ids);
    }

    /** Whether deleteOlderThan($cutoff) would delete any click now. */
    public function anyOlderThan(int $cutoff): bool
    {
        foreach ($this->accountsOlderThan($cutoff) as $userId) {
            if ($this->expiredClicks($userId, $cutoff, 1) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Delete every click whose id is below $marker: the clicks first, then
     * whatever the other tables still hold below it (rows whose 202_clicks
     * row was already gone, which that version's preview counted too), until
     * nothing is left or $deadline. Only an id marker an earlier version
     * scheduled reaches this (runScheduled()); it is not a time range, which
     * is why nothing schedules one any more.
     *
     * @return array{clicks: int, rows: array<string, int>, batches: int, complete: bool}
     */
    public function deleteBelow(int $marker, int $deadline): array
    {
        $report = self::emptyReport();
        // 202_clicks last in TABLES, first here.
        foreach (array_reverse(self::TABLES) as $table) {
            while (true) {
                if (($this->clock)() >= $deadline) {
                    return $report;
                }
                $stmt = $this->conn->prepareWrite('SELECT click_id FROM `' . $table . '` WHERE click_id < ? ORDER BY click_id LIMIT ?');
                $this->conn->bind($stmt, 'ii', [$marker, $this->batch]);
                $ids = array_values(array_unique(array_map(static fn (array $r): int => (int) $r['click_id'], $this->conn->fetchAll($stmt))));
                if ($ids === []) {
                    break;
                }
                $report = self::add($report, $this->deleteClicks($ids), $table === '202_clicks' ? count($ids) : 0);
            }
        }
        $report['complete'] = true;

        return $report;
    }

    /**
     * Delete these clicks from every table in TABLES, and mark the rollup
     * hours they were summed into, in one transaction.
     *
     * @param list<int> $clickIds
     * @return array<string, int> rows deleted per table
     */
    public function deleteClicks(array $clickIds, bool $keepingReceipts = false): array
    {
        $ids = array_values(array_unique(array_map('intval', $clickIds)));
        if ($ids === []) {
            return [];
        }

        $accounts = RollupDirty::accountsOf($this->conn, $ids);
        $deleted = $this->conn->transaction(function () use ($ids, $accounts, $keepingReceipts): array {
            RollupDirty::holdAccounts($this->conn, $accounts);

            return $this->deleteClicksInTransaction($ids, $keepingReceipts);
        });
        self::refreshLeftBehind($this->conn, $deleted['left']);

        return $deleted['rows'];
    }

    /**
     * deleteClicks() in the caller's transaction, which holds the clicks'
     * accounts (RollupDirty::holdAccounts()): ClickDeletion deletes a
     * click with its conversions and goal rows, all under the click's lock.
     * The caller passes `left` to refreshLeftBehind() once it has committed.
     * An edge may send a click deleted by name again, and no cutoff says it
     * was deleted: $keepingReceipts leaves its receipt (EdgeLedger).
     *
     * @param list<int> $clickIds
     * @return array{rows: array<string, int>, left: list<int>} rows deleted per table, and RepeatVisitOutcomes::leftBehindBy()
     */
    public function deleteClicksInTransaction(array $clickIds, bool $keepingReceipts = false): array
    {
        $ids = array_values(array_unique(array_map('intval', $clickIds)));
        if ($ids === []) {
            return ['rows' => [], 'left' => []];
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        $types = str_repeat('i', count($ids));
        $list = json_encode($ids, JSON_THROW_ON_ERROR);

        return $this->conn->joinTransaction(function () use ($ids, $in, $types, $list, $keepingReceipts): array {
            $this->preserveLegacyPurchaseStanding($ids, $in, $types);
            $left = RepeatVisitOutcomes::leftBehindBy($this->conn, $ids);
            // Read before the rows go: the hours are the rows' own.
            RollupDirty::clicksDeleted($this->conn, $ids);
            $rows = [];
            foreach (self::TABLES as $table) {
                if ($keepingReceipts && $table === '202_edge_clicks') {
                    (new EdgeLedger($this->conn))->keepReceipts($ids);
                    $rows[$table] = 0;
                    continue;
                }
                $stmt = $this->conn->prepareWrite(self::deleteSql($table));
                $this->conn->bind($stmt, 's', [$list]);
                $rows[$table] = $this->conn->executeUpdate($stmt);
            }

            return ['rows' => $rows, 'left' => $left];
        });
    }

    /**
     * The delete of a batch's rows from one table; binds the ids as a JSON
     * list. Joined from the list, in that order: given `click_id IN (…)`, the
     * server read the whole of 202_clicks for a batch, and of any table
     * smaller than one, whatever index was named. A DELETE locks every row it
     * reads and the gap after the last, where a new click's row goes, so no
     * click was recorded until the batch committed.
     */
    public static function deleteSql(string $table): string
    {
        return 'DELETE FROM `' . $table
            . "` USING JSON_TABLE(?, '$[*]' COLUMNS (click_id BIGINT UNSIGNED PATH '$')) AS ids"
            . ' STRAIGHT_JOIN `' . $table . '` FORCE INDEX (' . (self::CLICK_INDEX[$table] ?? 'PRIMARY') . ')'
            . ' ON (`' . $table . '`.click_id = ids.click_id)';
    }

    /**
     * Work out again where the outcomes of these clicks count. It takes its
     * own transactions, so the deletion's has committed.
     *
     * @param list<int> $left
     */
    public static function refreshLeftBehind(Connection $conn, array $left): void
    {
        foreach ($left as $clickId) {
            RepeatVisitOutcomes::refreshOrQueue($conn, $clickId, 'click deletion');
        }
    }

    /**
     * Keep the standing of a pre-ledger non-lead before deleting its
     * visits. Its LTV revenue event may only be imported after retention.
     *
     * @param list<int> $ids
     */
    private function preserveLegacyPurchaseStanding(array $ids, string $in, string $types): void
    {
        // Take the same click row locks as ledger writers before changing
        // conversion rows, so their final lead state settles first.
        $lock = $this->conn->prepareWrite("SELECT user_id, click_id, click_lead FROM 202_clicks FORCE INDEX (click_id) WHERE click_id IN ($in)
            ORDER BY click_id FOR UPDATE");
        $this->conn->bind($lock, $types, $ids);
        $clicksByAccount = [];
        foreach ($this->conn->fetchAll($lock) as $visit) {
            $userId = (int) $visit['user_id'];
            $clickId = (int) $visit['click_id'];
            $clicksByAccount[$userId][$clickId] =
                ($clicksByAccount[$userId][$clickId] ?? false) || (int) $visit['click_lead'] === 1;
        }

        foreach ($clicksByAccount as $userId => $clicks) {
            $nonLeads = array_keys(array_filter($clicks, static fn (bool $hasLead): bool => !$hasLead));
            if ($nonLeads === []) {
                continue;
            }

            $placeholders = implode(',', array_fill(0, count($nonLeads), '?'));
            // By the click index: on a small account the server read, and so locked,
            // every conversion the account has, and a new sale waited for the batch.
            $stmt = $this->conn->prepareWrite(
                "UPDATE 202_conversion_logs FORCE INDEX (click_transaction) SET superseded_reason = ?
                 WHERE user_id = ? AND click_id IN ($placeholders)
                   AND superseded_reason = 'pre_ledger' AND superseded_by IS NULL
                   AND deleted = 0 AND payable = 1 AND reverses_conv_id IS NULL"
            );
            $this->conn->bind($stmt, 'si' . str_repeat('i', count($nonLeads)), [
                SupersededReason::LEGACY_NON_LEAD->value, $userId, ...$nonLeads,
            ]);
            $this->conn->executeUpdate($stmt);
        }
    }

    /**
     * An account's expired clicks' 202_clicks rows: a range of (user_id,
     * click_time), skipping a click that has a row at or after the cutoff.
     * The skip is a LEFT JOIN probing the click_id index row by row: written
     * as NOT EXISTS, MariaDB turned it into IN and materialized it with a
     * scan of the whole table, every batch. Binds, in order: the cutoff, the
     * account, the cutoff. The preview reads the same clicks by their ids
     * (expiredByIds()).
     */
    private const EXPIRED = 'FROM 202_clicks c
             LEFT JOIN 202_clicks n ON n.click_id = c.click_id AND n.click_time >= ?
             WHERE c.user_id = ? AND c.click_time < ? AND n.click_id IS NULL';

    /**
     * The accounts with a row before the cutoff: a loose scan of (user_id,
     * click_time), one probe an account.
     *
     * @return list<int>
     */
    private function accountsOlderThan(int $cutoff): array
    {
        $stmt = $this->conn->prepareWrite('SELECT user_id FROM 202_clicks GROUP BY user_id HAVING MIN(click_time) < ?');
        $this->conn->bind($stmt, 'i', [$cutoff]);

        return array_map(static fn (array $r): int => (int) $r['user_id'], $this->conn->fetchAll($stmt));
    }

    /**
     * Up to $limit of an account's expired clicks, oldest first.
     *
     * @return list<int>
     */
    private function expiredClicks(int $userId, int $cutoff, int $limit, string $only = ''): array
    {
        $stmt = $this->conn->prepareWrite('SELECT c.click_id ' . self::EXPIRED . $only . ' ORDER BY c.click_time LIMIT ?');
        $this->conn->bind($stmt, 'iiii', [$cutoff, $userId, $cutoff, $limit]);

        return array_values(array_unique(array_map(static fn (array $r): int => (int) $r['click_id'], $this->conn->fetchAll($stmt))));
    }

    /** @return array<string, mixed> user 1's retention settings; [] when it has no preferences row */
    private function ownerPrefs(): array
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT user_auto_database_optimization_days, user_delete_data_before, user_delete_data_clickid'
            . ' FROM 202_users_pref WHERE user_id = 1 LIMIT 1'
        );

        return $this->conn->fetchOne($stmt) ?? [];
    }

    /**
     * The stored number of days, 0 for off. A value that is not a number of
     * days deletes nothing and says so: never read as some other number.
     */
    private static function days(mixed $raw): int
    {
        if ($raw === null) {
            return 0;
        }
        $s = is_int($raw) ? (string) $raw : (is_string($raw) ? $raw : '');
        if (preg_match('/^[0-9]{1,5}$/D', $s) !== 1 || (int) $s > self::MAX_DAYS) {
            throw new \UnexpectedValueException('user 1\'s user_auto_database_optimization_days is ' . var_export($raw, true)
                . ', not a number of days from 0 to ' . self::MAX_DAYS . '; nothing was deleted');
        }

        return (int) $s;
    }

    /**
     * The stored time a scheduled deletion runs up to; null when none is
     * scheduled (NULL, or 0 as the marker reads it). Unreadable is an error,
     * never "none".
     */
    private static function cutoffTime(mixed $raw): ?int
    {
        if ($raw === null) {
            return null;
        }
        $s = is_int($raw) ? (string) $raw : (is_string($raw) ? $raw : '');
        if (preg_match('/^[0-9]{1,10}$/D', $s) !== 1 || (int) $s > 4294967295) {
            throw new \UnexpectedValueException('user 1\'s user_delete_data_before is ' . var_export($raw, true)
                . ', not a time; nothing was deleted');
        }

        return (int) $s === 0 ? null : (int) $s;
    }

    /** The stored marker; null when none is scheduled. Unreadable is an error, never "none". */
    private static function marker(mixed $raw): ?int
    {
        if ($raw === null) {
            return null;
        }
        $s = is_int($raw) ? (string) $raw : (is_string($raw) ? $raw : '');
        if (preg_match('/^[0-9]{1,20}$/D', $s) !== 1) {
            throw new \UnexpectedValueException('user 1\'s user_delete_data_clickid is ' . var_export($raw, true) . ', not a click id; nothing was deleted');
        }

        return (int) $s === 0 ? null : (int) $s;
    }

    /** @return array{clicks: int, rows: array<string, int>, batches: int, complete: bool} */
    private static function emptyReport(): array
    {
        return ['clicks' => 0, 'rows' => array_fill_keys(self::TABLES, 0), 'batches' => 0, 'complete' => false];
    }

    /**
     * @param array{clicks: int, rows: array<string, int>, batches: int, complete: bool} $report
     * @param array<string, int> $rows
     * @return array{clicks: int, rows: array<string, int>, batches: int, complete: bool}
     */
    private static function add(array $report, array $rows, int $clicks): array
    {
        foreach ($rows as $table => $n) {
            $report['rows'][$table] += $n;
        }
        $report['clicks'] += $clicks;
        $report['batches']++;

        return $report;
    }
}
