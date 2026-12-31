<?php

declare(strict_types=1);

namespace Tests\Click;

use PHPUnit\Framework\TestCase;
use Tests\Support\ClickIdOrderScan;
use Tests\Support\SourceScan;

/**
 * No code takes a larger click id for a later click (CLAUDE.md #26).
 *
 * The install's ids come from one counter; the edge's come from its own
 * allocators, all above them (ClickId::EDGE_FIRST), and the two record clicks
 * side by side. So an edge click made an hour ago has a higher id than one
 * the install records now, and "the newest click", "the clicks since" and "up
 * to the last one I saw" are questions about click_time. Every place that
 * puts click ids in order is listed in DECIDED with why the order is not
 * read as time; a new one fails until it is asked of click_time or listed.
 *
 * What ClickIdOrderScan sees, in the served PHP:
 *
 * - in SQL as PHP assembles it (AssembledStrings): a click_id, a
 *   click_id_public or a `…_click_id` column inside MAX, MIN, GREATEST,
 *   LEAST or a window function that picks a row; compared by <, <=, >, >=
 *   (either way round, or as part of a row) or BETWEEN; or in an ORDER BY,
 *   GROUP_CONCAT's and OVER's among them. A comparison of the column with 0
 *   asks whether there is an id and is not listed;
 * - in PHP: a value named for a click id ($clickId, $row['click_id'],
 *   $this->clickId) compared by <, <=, >, >= or <=> with anything but 0 or 1,
 *   or given to max(), min(), a sort or a string comparison.
 *
 * What it does not see: a value under another name ($marker, $a <=> $b in a
 * comparator; JourneyBuilder::latestTouches() is one, a tie broken after
 * time); a column whose name is built at runtime, or an ORDER BY split from
 * its column by one; `ORDER BY 1` and an alias that does not end in click_id;
 * a table read in the order of its index with no ORDER BY; and what is not
 * PHP (scripts/p202-adaptive-delete.py and the Go CLI order by no click id;
 * the browser's Spy page asks by time). Nor whether a reason is true, but
 * for a statement listed as a tie, which must name click_time first; a PHP
 * comparison listed as one (ClickByAdClickId::decide()) is the reader's to ask.
 */
final class ClickIdOrderIsDecidedTest extends TestCase
{
    private const TIE = 'Time is asked first; the id only settles two clicks of one second, whose order nothing records.';
    private const SET = 'The order the set is read or locked in; every click of it is taken, so none is chosen by it.';
    private const REPEAT_VISIT_WALK = 'Walks every id with a filter reason up to the highest one at the upgrade, each'
        . ' once; the outcome of a click recorded since, with an id above that or below, is worked out as it is recorded.';
    private const BEFORE_EDGE = 'An upgrade step of 1.9.80 or earlier: it runs once, before the install is on a'
        . ' version an edge click can reach, so every id it meets came from the install\'s own counter.';

    /**
     * file::function ({main} outside any named function) => [how many times
     * it orders click ids, why that is not time]. The count is held exactly:
     * one statement counts once for each of the scan's kinds.
     *
     * @var array<string, array{int, string}>
     */
    private const DECIDED = [
        // Ties within a second.
        '202-config/Attribution/JourneyBuilder.php::earlierClicks' => [2, self::TIE . ' A touch of the converting'
            . ' click\'s own second is before it or after it by id, the same way at every rebuild.'],
        '202-config/Click/ClickByAdClickId.php::decide' => [1, self::TIE],
        '202-config/Click/LastClickFromAddress.php::latest' => [2, self::TIE . ' MAX(click_id_public) reads the one'
            . ' value a grouped click has.'],
        '202-config/Click/LastClickOfVisitor.php::find' => [1, self::TIE],
        '202-config/Click/ParallelTrackingClick.php::read' => [1, self::TIE],
        '202-config/Goals/WebEvents.php::clickForVisitor' => [2, self::TIE],
        '202-config/Setup/SetupProgress.php::click' => [1, self::TIE . ' The clicks compared are those of the account\'s'
            . ' earliest click_time.'],
        '202-config/Update/CpcUpdate.php::preview' => [1, self::TIE . ' MAX() is over (time, id) as one text; the'
            . ' update is bounded by that click\'s time, never by its id.'],
        'api/v3/Controllers/ClicksController.php::page' => [1, self::TIE],
        '202-config/functions-tracking202.php::query' => [1, 'After the list\'s own order, by time, which'
            . ' its caller hands in: it settles two clicks of one second.'],
        'api/v3/Controllers/ReportsController.php::botClicksNow' => [1, self::TIE],
        '202-config/Fraud/IpqsScoring.php::clicks' => [2, self::TIE . ' A cursor on (time, id) over the clicks of seconds'
            . ' SETTLE_SECONDS old: the id orders one second\'s clicks, and reading resumes after the pair.'],

        '202-config/Click/RepeatVisitOutcomes.php::realClickOf' => [2, self::TIE],

        // Every click of a set is taken.
        '202-config/Click/RepeatVisitOutcomes.php::explain' => [1, self::SET],
        '202-config/Click/RepeatVisitOutcomes.php::members' => [1, self::SET],
        '202-config/Click/AdClickIdIndex.php::lookupSql' => [1, 'The highest ids first, one more than the limit: past'
            . ' it the caller refuses the lookup whole, and up to it the set is all there is; the click is then'
            . ' chosen by time (ClickByAdClickId::decide()).'],
        '202-config/Click/ClickByAdClickId.php::clicksCarrying' => [1, self::SET],
        '202-config/Click/ClickRetention.php::preserveLegacyPurchaseStanding' => [1, self::SET],
        '202-config/Conversion/UploadBatchUndo.php::liveClicks' => [1, self::SET],
        '202-config/Conversion/UploadBatchUndo.php::clickValues' => [1, 'The first LISTED clicks of a batch, for the'
            . ' preview\'s table: which are shown means nothing about when they were made.'],
        '202-config/Fraud/FraudVerdictUndo.php::scoredClicksFrom' => [1, 'A batch of the clicks from one address:'
            . ' each one counted again leaves the selection, and the answer says more remain.'],
        '202-config/Click/ClickDeletion.php::owned' => [1, self::SET],
        '202-config/Click/ClickDeletion.php::visitOwners' => [1, self::SET],
        '202-config/Click/ClickDeletion.php::namedByInstalls' => [1, self::SET],
        '202-config/Identity/VisitorWithdrawal.php::run' => [2, 'A cursor over the refusals of the last LOOKBACK, from the'
            . ' lowest id in each run: one that arrives behind it is taken the next hour.'],
        '202-config/Identity/VisitorWithdrawal.php::eraseBatch' => [1, self::SET . ' A batch at a time, each leaving the selection.'],
        '202-config/Privacy/PersonData.php::clicksOfSignals' => [1, self::SET . ' One more than may be read is a refusal.'],
        '202-config/Referral/Claims.php::issue' => [1, self::SET . ' One more than may be signed is a refusal.'],
        'api/v3/Controllers/PrivacyController.php::records' => [1, self::SET],
        'api/v3/Controllers/ClicksController.php::filterIds' => [1, self::SET . ' One more than may be deleted is a'
            . ' refusal, not a choice.'],
        'api/v3/Controllers/ClicksController.php::bounded' => [1, 'The highest id a preview listed. A click that came'
            . ' since with a lower one is let in here and changes selection_hash, which delete() compares: nothing is'
            . ' deleted, and the preview is asked for again.'],
        '202-config/Conversion/Ledger/MysqlConversionLedger.php::lockStoredVisits' => [1, self::SET],
        '202-config/Update/SubidBatch.php::resetClicks' => [2, self::SET . ' The earliest is read from click_time.'],

        // A stretch of the index, not of time.
        '202-config/Click/ClickRetention.php::rowsByClick' => [1, 'The span of the batch\'s ids, to count the rows a'
            . ' table has of each; a click in between that is not of the batch is counted and not used.'],
        '202-config/Ltv/Cohort/CohortMeasures.php::stageSources' => [2, 'The span of the ids already chosen, which'
            . ' bounds one index scan joined back to those ids: a click in between that is not one of them never'
            . ' joins. Edge ids widen it, and fitsClickRange() then refuses the scan.'],
        '202-config/Ltv/Cohort/CohortMeasures.php::fitsClickRange' => [1, 'How many rows that index scan would read.'],

        // The id as a number.
        '202-config/Click/ClickId.php::isEdge' => [1, 'Which allocator an id came from, the one thing its size says.'],
        '202-config/Edge/EdgeLedger.php::count' => [1, 'The highest id stored from each of the edge\'s own two ranges, kept'
            . ' apart: which ids were used, for the edge\'s allocators, never which click is the latest.'],
        '202-config/Click/ClicksRecorded.php::total' => [1, 'The last id the install\'s own counter gave out, which is how'
            . ' many it did; an edge\'s clicks are counted beside it.'],
        '202-config/Click/PublicClickId.php::assertClickId' => [1, 'The largest id a public id has digits for.'],

        // A deletion an earlier version scheduled by id (ClickRetention's docblock). Nothing schedules one now.
        '202-config/Click/ClickRetention.php::deleteBelow' => [2, 'Deletes the ids below the one stored, which is'
            . ' what was promised; the id was the install\'s own, so no edge click is below it.'],
        '202-account/administration.php::p202_admin_scheduled_deletion' => [2, 'Shows that stored id\'s click.'],
        'api/v3/Controllers/AdministrationController.php::retentionState' => [3, 'Shows that stored id\'s click, and'
            . ' counts the ids below it, which are the ones deleted.'],

        // One-off walks of every click there was at an upgrade.
        '202-config/Attribution/ConversionBackfill.php::{main}' => [1, self::BEFORE_EDGE],
        '202-config/Attribution/ConversionBackfill.php::run' => [2, 'Walks every id up to the marker the upgrade'
            . ' wrote, each once; a click recorded since has a higher id, whoever recorded it, and wrote its own'
            . ' ledger rows.'],
        '202-config/Attribution/ConversionBackfill.php::progress' => [1, 'How far that walk is.'],
        '202-config/Click/AdClickIdIndex.php::backfillSql' => [1, self::BEFORE_EDGE . ' The stretch bounds one'
            . ' statement; which clicks are filled is asked of click_time.'],
        '202-config/Click/ReClickBackfill.php::{main}' => [1, self::BEFORE_EDGE],
        '202-config/Click/ReClickBackfill.php::reClickedClicks' => [2, 'Walks every id up to the marker the upgrade'
            . ' wrote, each once; a click recorded since has a higher id, whoever recorded it, and records its own'
            . ' latest visit.'],
        '202-config/Click/ReClickBackfill.php::moveCursor' => [1, 'Whether that walk is past the click it failed on.'],
        '202-config/Click/ReClickBackfill.php::progress' => [1, 'How far that walk is.'],
        '202-config/Click/RepeatVisitBackfill.php::{main}' => [1, self::REPEAT_VISIT_WALK],
        '202-config/Click/RepeatVisitBackfill.php::step' => [2, self::REPEAT_VISIT_WALK],
        '202-config/Click/RepeatVisitBackfill.php::progress' => [1, 'How far that walk is.'],
        '202-config/functions-upgrade.php::_upgrade_repeat_visit_backfill_mark' => [1, self::REPEAT_VISIT_WALK],
        '202-config/functions-upgrade.php::_upgrade_fill_click_ad_ids' => [2, self::BEFORE_EDGE],
        '202-config/functions-upgrade.php::_upgrade_measurement_tables' => [1, self::BEFORE_EDGE],
        '202-config/functions-upgrade.php::_upgrade_reclick_backfill_mark' => [1, self::BEFORE_EDGE],
    ];

    public function testEveryOrderOfClickIdsIsDecided(): void
    {
        $undecided = [];
        foreach (self::tree() as $site => $lines) {
            if (!isset(self::DECIDED[$site])) {
                array_push($undecided, ...$lines);
            }
        }

        self::assertSame([], $undecided, "These put click ids in order:\n  " . implode("\n  ", $undecided)
            . "\nA larger click id is not a later click: the edge's ids are all above the install's, and arrive"
            . ' among them. Ask click_time (click_id only after it, to settle one second), or list the function in'
            . ' DECIDED with why its order is not time.');
    }

    public function testEachDecisionHoldsWhatItWeighed(): void
    {
        $found = array_map('count', array_intersect_key(self::tree(), self::DECIDED));
        $weighed = array_map(static fn (array $entry): int => $entry[0], self::DECIDED);
        ksort($found);
        ksort($weighed);

        self::assertSame($weighed, $found, 'A listed function orders click ids a different number of times than its'
            . ' entry weighs. One added beside the one weighed is not the one weighed: decide it. One gone: drop it'
            . ' from the entry.');
    }

    /** The one reason that is about the statement itself is read from it, so the time cannot be dropped later. */
    public function testATieIsSettledOnlyAfterTime(): void
    {
        $problems = [];
        $asked = 0;
        foreach (self::sites() as $site => $orders) {
            if (!str_starts_with(self::DECIDED[$site][1] ?? '', self::TIE)) {
                continue;
            }
            foreach ($orders as $order) {
                if (!isset(self::AFTER_TIME[$order['how']])) {
                    continue;
                }
                $asked++;
                if (!self::settlesATie($order['how'], $order['text'])) {
                    $problems[] = "$site:{$order['line']} ({$order['how']}) {$order['text']}";
                }
            }
        }

        self::assertSame([], $problems, "Listed as asking time first, and it does not:\n  "
            . implode("\n  ", $problems));
        self::assertGreaterThanOrEqual(10, $asked, 'the orders and ranges listed as ties were read');
    }

    public function testATieIsReadFromTheStatement(): void
    {
        self::assertTrue(self::settlesATie('order', 'SELECT 1 ORDER BY MAX(c.click_time) DESC, c.click_id DESC LIMIT 2'));
        self::assertTrue(self::settlesATie('range', 'click_time < ? OR (c.click_time = ? AND c.click_id < ?)'));
        foreach (['click_id DESC', 'c.click_id, c.click_time', 'c.click_id DESC LIMIT 1 /* click_time */'] as $order) {
            self::assertFalse(self::settlesATie('order', 'SELECT click_time FROM 202_clicks ORDER BY ' . $order), $order);
        }
        self::assertTrue(self::settlesATie('range', 'c.click_time >= ? AND (c.click_time > ? OR c.click_id > ?)'));
        self::assertFalse(self::settlesATie('range', 'c.user_id = ? AND (c.click_time > ? OR c.click_id > ?)'));
        self::assertFalse(self::settlesATie('range', 'click_time >= ? AND click_id < ?'));
        self::assertFalse(self::settlesATie('range', '(click_time = ? AND click_id < ?) OR click_id < ?'));
    }

    /**
     * @dataProvider spellings
     * @param list<string> $expected how the statement orders click ids
     */
    public function testTheScanReadsEachSpelling(string $code, array $expected): void
    {
        self::assertSame($expected, array_column(ClickIdOrderScan::of("<?php\n" . $code), 'how'));
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function spellings(): iterable
    {
        $sql = static fn (string $sql, string ...$how): array => ["\$s = '" . $sql . "';", $how];
        $most = 'greatest or least';

        yield 'MAX' => $sql('SELECT MAX(click_id) FROM 202_clicks', $most);
        yield 'MAX, quoted, qualified, spaced, lower case' => $sql('select max ( `c`.`click_id` ) from 202_clicks c', $most);
        yield 'MAX of a cast' => $sql('SELECT MAX(CAST(COALESCE(c.click_id, 0) AS UNSIGNED)) FROM 202_clicks c', $most);
        yield 'MAX beside another column\'s' => $sql('SELECT MAX(click_time), MAX(DISTINCT click_id) FROM 202_clicks', $most);
        yield 'a window function' => $sql('SELECT FIRST_VALUE(click_id) OVER (ORDER BY click_time) FROM 202_clicks', $most);
        yield 'a public id' => $sql('SELECT MAX(click_id_public) FROM 202_clicks_record', $most);
        yield 'a copied id' => $sql('SELECT MIN(first_click_id) FROM 202_customers', $most);
        yield 'below a value' => $sql('SELECT 1 FROM 202_clicks WHERE click_id < ?', 'range');
        yield 'at most, unspaced' => $sql('SELECT 1 FROM 202_clicks WHERE click_id<=5', 'range');
        yield 'above, the value first' => $sql('SELECT 1 FROM 202_clicks WHERE ? < c.click_id', 'range');
        yield 'at least' => $sql('SELECT 1 FROM 202_clicks c WHERE c.`click_id` >= :id', 'range');
        yield 'against another column' => $sql('SELECT 1 FROM 202_clicks a JOIN 202_clicks b ON a.click_id > b.click_id', 'range');
        yield 'BETWEEN' => $sql('SELECT 1 FROM 202_clicks WHERE click_id NOT BETWEEN ? AND ?', 'range');
        yield 'a row' => $sql('SELECT 1 FROM 202_clicks WHERE (click_time, click_id) > (?, ?)', 'range');
        yield 'a row, the id first' => $sql('SELECT 1 FROM 202_clicks WHERE (click_id, click_time) >= (?, ?)', 'range');
        yield 'above ten' => $sql('SELECT 1 FROM 202_clicks WHERE click_id > 10', 'range');
        yield 'ORDER BY' => $sql('SELECT click_id FROM 202_clicks ORDER BY click_id DESC LIMIT 1', 'order');
        yield 'ORDER BY, second and qualified' => $sql('SELECT 1 FROM 202_clicks c ORDER BY COALESCE(c.x, 0), c.click_id', 'order');
        yield 'GROUP_CONCAT' => $sql('SELECT GROUP_CONCAT(aff_campaign_id ORDER BY click_id) FROM 202_clicks', 'order');
        yield 'a window' => $sql('SELECT ROW_NUMBER() OVER (PARTITION BY user_id ORDER BY click_id DESC) FROM 202_clicks', 'order');
        yield 'a column for a builder' => ["\$q->orderBy('c.click_id DESC');", ['order']];
        yield 'the end of a statement' => ["\$s .= ' ORDER BY click_id';", ['order']];
        yield 'joined across literals' => ["\$s = 'SELECT 1 FROM 202_clicks WHERE ' . 'click_id' . ' > ' . \$last;", ['range']];
        yield 'interpolated' => ["\$s = \"SELECT 1 FROM 202_clicks WHERE click_id > {\$last}\";", ['range']];
        yield 'a heredoc' => ["\$s = <<<SQL\n  SELECT 1 FROM 202_clicks\n  WHERE click_id > ?\n  SQL;", ['range']];

        yield 'one click' => $sql('SELECT 1 FROM 202_clicks WHERE click_id = ? ORDER BY click_time DESC');
        yield 'null-safe' => $sql('SELECT 1 FROM 202_clicks WHERE click_id <=> ?');
        yield 'not equal' => $sql('SELECT 1 FROM 202_clicks WHERE click_id <> ? AND ? <> click_id');
        yield 'whether there is one' => $sql('SELECT 1 FROM 202_clicks WHERE click_id > 0');
        yield 'grouped' => $sql('SELECT click_id, MAX(click_time) FROM 202_clicks GROUP BY click_id ORDER BY click_time');
        yield 'the latest of a click named by id' => $sql('SELECT (SELECT MAX(click_time) FROM 202_clicks WHERE click_id = ?)');
        yield 'what a subquery selects' => $sql('SELECT MAX((SELECT click_id FROM 202_clicks LIMIT 1))', $most);
        yield 'what a subquery reads by' => $sql('SELECT MAX(COALESCE((SELECT SUM(p) FROM 202_x l WHERE l.click_id = d.click_id), 0))');
        yield 'another column' => $sql('SELECT MAX(conv_id) FROM 202_conversion_logs WHERE click_id_type < 5');

        yield 'compared in PHP' => ['if ($clickId > $last) {}', ['compared']];
        yield 'compared, the id second' => ['if ($last >= (int) $row[\'click_id\']) {}', ['compared']];
        yield 'a property' => ['return $this->clickId <= $other->clickId;', ['compared']];
        yield 'in parentheses' => ['return ($a["click_id"]) < $b;', ['compared']];
        yield 'a comparator' => ['usort($rows, fn ($a, $b) => $a[\'click_id\'] <=> $b[\'click_id\']);', ['compared', 'sorted']];
        yield 'max' => ['$last = max($last, (int) $row[\'click_id\']);', ['sorted']];
        yield 'max of a column' => ['$last = \max(array_column($rows, \'click_id\'));', ['sorted']];
        yield 'a sort' => ['rsort($clickIds);', ['sorted']];

        yield 'whether PHP has one' => ['if ($clickId > 0 && $click_id >= 1 && 0 < $clickId) {}', []];
        yield 'how many' => ['if (count($clickIds) > $limit || max(count($clickIds), 1) > 5) {}', []];
        yield 'an arrow and a key' => ['$f = [\'click_id\' => $clickId]; $o->click_id = $x;', []];
        yield 'a method named max' => ['$repo->max($clickId);', []];
    }

    /** Each click_id this kind of order reads, with the time asked before it. */
    private const AFTER_TIME = [
        'order' => '/\bORDER BY\s+(?:(?!\bclick_id\b|\bLIMIT\b).)*\bclick_time\b(?:(?!\bclick_id\b|\bLIMIT\b).)*\bclick_id\b/is',
        // The pair is (time, id) after (t, i): time = t AND id > i, or, with time >= t asked too, time > t OR id > i.
        'range' => '/\bclick_time\s*=\s*\S+\s+AND\s+(?:\w+\.)?click_id\s*[<>]'
            . '|\bclick_time\s*>=\s*(?:(?!\bOR\b).)*\(\s*(?:\w+\.)?click_time\s*>\s*\S+\s+OR\s+(?:\w+\.)?click_id\s*>/is',
    ];

    /** The same click_id, time asked or not. */
    private const ANY = [
        'order' => '/\bORDER BY\s+(?:(?!\bLIMIT\b).)*?\bclick_id\b/is',
        'range' => '/\bclick_id\s*(?:<(?![=>])|<=(?!>)|>)/i',
    ];

    private static function settlesATie(string $how, string $text): bool
    {
        $any = preg_match_all(self::ANY[$how], $text);

        return $any > 0 && $any === preg_match_all(self::AFTER_TIME[$how], $text);
    }

    /** @return array<string, list<string>> file::function => "path:line how text" for each order of click ids */
    private static function tree(): array
    {
        return array_map(static fn (array $orders): array => array_column($orders, 'shown'), self::sites());
    }

    /** @return array<string, list<array{line: int, how: string, text: string, shown: string}>> */
    private static function sites(): array
    {
        static $tree = null;
        if ($tree === null) {
            $tree = [];
            foreach (SourceScan::phpFiles() as $path => $source) {
                foreach (ClickIdOrderScan::of($source) as $site) {
                    $tree[$path . '::' . $site['function']][] = $site
                        + ['shown' => "$path:{$site['line']} ({$site['how']}) " . mb_substr($site['text'], 0, 200)];
                }
            }
        }

        return $tree;
    }
}
