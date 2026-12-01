<?php

declare(strict_types=1);

namespace Prosper202\Click;

use InvalidArgumentException;
use Prosper202\Database\Connection;

/**
 * A redirector re-click gives the click another 202_clicks row, at its own
 * visit's time; the click as it is now is its latest row, the one its route,
 * redirect URL and cloaked link are. A read of one click's row that takes no
 * order gets whichever row the database reads first, usually the first visit.
 *
 * Two visits in one second share a time, and the table has no per-visit key
 * to order them by. Since 1.9.79 a re-click in a second the click already
 * has a row at rewrites that row rather than adding one
 * (MysqlClickRepository::writeVisitRows()), so such pairs are rows written
 * before it. Of those, the one on the route the click holds now
 * (202_clicks_rotator, written with the latest visit) is taken first; after
 * that the row is chosen by its own values (TIE_BREAK), so every read
 * names the same row: two rows that tie on all of them are the same visit
 * to every reader.
 */
final class LatestVisit
{
    /**
     * The ORDER BY that puts a click's latest visit first: $clicks is the
     * 202_clicks alias, $route the 202_clicks_rotator one, joined on the
     * click (a LEFT JOIN: a click off the redirector has no route row).
     */
    public static function orderBy(string $clicks, string $route): string
    {
        return self::byTime($clicks) . ', ' . self::tieBreak($clicks, $route);
    }

    /**
     * The 202_clicks columns that order two rows of one second after their
     * route: every column but the click and its time, so the row chosen is
     * the same whichever order the server reads them in.
     */
    private const TIE_BREAK = ['aff_campaign_id', 'ppc_account_id', 'landing_page_id', 'click_cpc', 'click_payout',
        'click_lead', 'click_filtered', 'click_bot', 'click_alp', 'rotator_id', 'rule_id', 'user_id'];

    /** Two rows of one click in one second, the one orderBy() puts first first. */
    private static function tieBreak(string $clicks, string $route): string
    {
        self::alias($clicks);
        self::alias($route);

        return "({$clicks}.rotator_id = {$route}.rotator_id AND {$clicks}.rule_id = {$route}.rule_redirect_id) DESC, "
            . implode(', ', array_map(static fn (string $c): string => "{$clicks}.{$c}", self::TIE_BREAK));
    }

    /**
     * One 202_clicks row per click: the row of() reads, its latest visit
     * and, of two rows in that second (written before 1.9.79), the one
     * orderBy() puts first. A derived table, to stand where a statement that
     * sums many clicks read `202_clicks` with isLatest(): there each row of
     * the second was latest, so a credit on such a click was summed once a
     * row, and a breakdown summed more than its totals.
     *
     * $where selects the clicks, over the alias `v`: it must hold for every
     * row of a click or for none (the click's id, its account), so it cannot
     * change which row is chosen. A condition on the chosen row (its time,
     * click_bot) goes outside. A statement that selects by time reads
     * rowEachSecond().
     */
    public static function rowEach(string $where): string
    {
        return self::ranked($where, 'v.click_id');
    }

    /**
     * One 202_clicks row per click and second, for a statement that selects
     * the rows by their time (a range of whole seconds may go in $where):
     * rowEach(), except that a click with no record of its latest visit (a
     * re-click the 1.9.79 backfill has not reached, or stepped over) counts
     * at each second it has a row, as isLatest() reads it.
     */
    public static function rowEachSecond(string $where): string
    {
        return self::ranked($where, 'v.click_id, v.click_time');
    }

    private static function ranked(string $where, string $partition): string
    {
        return '(SELECT vc.* FROM (SELECT v.*, ROW_NUMBER() OVER (PARTITION BY ' . $partition
            . ' ORDER BY v.click_time DESC, ' . self::tieBreak('v', 'vr') . ') AS visit_rank'
            . ' FROM 202_clicks AS v LEFT JOIN 202_clicks_rotator AS vr ON vr.click_id = v.click_id'
            . ' WHERE (' . $where . ') AND ' . self::isLatest('v') . ') AS vc WHERE vc.visit_rank = 1)';
    }

    /**
     * The ORDER BY that puts a click's latest second first, for a read that
     * tells two visits in one second apart itself (orderBy() does it by
     * their route).
     */
    public static function byTime(string $clicks): string
    {
        self::alias($clicks);

        return "ORDER BY {$clicks}.click_time DESC";
    }

    /**
     * The condition that the 202_clicks row $clicks is its click's latest
     * visit, for a statement that reads many clicks' rows (a report, a
     * rollup): no visit of the click is later, as 202_click_latest_visits
     * records it. A click then counts once, under its latest visit, except
     * that two rows in one second (written before 1.9.79) are both latest.
     * A statement that sums reads rowEach(), which keeps one of them; a
     * rollup keyed by click and time folds them into one row.
     *
     * The record is read by its primary key. A probe of 202_clicks itself
     * reads its click_id index in every partition (installs partition it by
     * week), and a 30-day report went from 1 s to 80 s that way. A click
     * with no record has one visit, or is a re-click the 1.9.79 backfill has
     * not reached yet, and then counts at each visit, as it did before.
     */
    public static function isLatest(string $clicks): string
    {
        self::alias($clicks);
        if (strtolower($clicks) === 'lv_later') {
            throw new InvalidArgumentException('lv_later is the alias isLatest() reads the later visits by');
        }

        return 'NOT EXISTS (SELECT 1 FROM 202_click_latest_visits AS lv_later'
            . " WHERE lv_later.click_id = {$clicks}.click_id AND lv_later.click_time > {$clicks}.click_time)";
    }

    /**
     * The condition that a visit of the click $clicks names, among its
     * account's rows, is a lead: "converted already", as a conversion that
     * counts once per click asks it. Since 1.9.79 every visit carries the
     * click's lead (a re-click copies it, and the ledger's recompute writes
     * every row), so this is the latest visit's own flag. A re-click written
     * before stored its row as no lead, and until the backfill reaches the
     * click its latest visit alone would let an id-less retry convert it
     * again, where 1.9.78 read the first visit and refused.
     */
    public static function anyVisitIsLead(string $clicks): string
    {
        self::alias($clicks);
        if (strtolower($clicks) === 'lead_visit') {
            throw new InvalidArgumentException('lead_visit is the alias anyVisitIsLead() reads the visits by');
        }

        return 'EXISTS (SELECT 1 FROM 202_clicks AS lead_visit WHERE lead_visit.click_id = ' . $clicks . '.click_id'
            . ' AND lead_visit.user_id = ' . $clicks . '.user_id AND lead_visit.click_lead = 1)';
    }

    /**
     * Whether $e, or one it wraps, is the server's 1146 for
     * 202_click_latest_visits: code deployed before the 1.9.79 upgrade has
     * made the table. A reader that must answer in that window reads every
     * visit as latest, as isLatest() reads a click with no record.
     */
    public static function tableMissing(\Throwable $e): bool
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if (
                Connection::isMysqlError($current, 1146, '')
                && preg_match('/\b202_click_latest_visits\b/', $current->getMessage()) === 1
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Record the click's latest visit time, the latest of its 202_clicks
     * rows (not the visit just written: a web server's clock can put a
     * re-click before the visit it follows). Run by whatever adds a visit,
     * under the click's lock, after the row is written. The rows are read
     * plainly: a read inside INSERT ... SELECT would lock them, and the gap
     * after the newest click's rows is where every new click is inserted.
     * Known limit: the record only rises, so a row a fast clock stamped
     * ahead stays the latest visit, and later visits stamped before it are
     * not counted, until a visit is stamped later still.
     */
    public static function refresh(Connection $conn, int $clickId): void
    {
        // The write handle: the caller's transaction holds the row it just wrote.
        $stmt = $conn->prepareWrite('SELECT MAX(click_time) AS latest FROM 202_clicks WHERE click_id = ?');
        $conn->bind($stmt, 'i', [$clickId]);
        $latest = $conn->fetchOne($stmt)['latest'] ?? null;
        if ($latest === null) {
            throw new \UnexpectedValueException("Click {$clickId} has no visit to record");
        }
        if (!is_int($latest) && !(is_string($latest) && preg_match('/\A\d+\z/', $latest) === 1)) {
            throw new \UnexpectedValueException("Click {$clickId}'s latest click_time read as " . get_debug_type($latest));
        }
        $stmt = $conn->prepareWrite(
            'INSERT INTO 202_click_latest_visits (click_id, click_time) VALUES (?, ?)'
                . ' ON DUPLICATE KEY UPDATE click_time = GREATEST(click_time, VALUES(click_time))'
        );
        $conn->bind($stmt, 'ii', [$clickId, (int) $latest]);
        $conn->execute($stmt);
    }

    /**
     * A derived table holding one click's latest 202_clicks row, to stand
     * where the statement read `202_clicks`: $clickId is `?` (bound) or the
     * click id as digits.
     */
    public static function of(string $clickId): string
    {
        if ($clickId !== '?' && preg_match('/\A[1-9][0-9]{0,19}\z/', $clickId) !== 1) {
            throw new InvalidArgumentException('A click id is ? or its digits');
        }

        return '(SELECT lv.* FROM 202_clicks AS lv'
            . ' LEFT JOIN 202_clicks_rotator AS lvr ON lvr.click_id = lv.click_id'
            . " WHERE lv.click_id = {$clickId} " . self::orderBy('lv', 'lvr') . ' LIMIT 1)';
    }

    private static function alias(string $alias): void
    {
        if (preg_match('/\A[A-Za-z0-9_]+\z/', $alias) !== 1) {
            throw new InvalidArgumentException('Not a table alias: ' . $alias);
        }
    }
}
