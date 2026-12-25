<?php

declare(strict_types=1);

namespace Tests\Click;

use Api\V3\Controllers\ClicksController;
use Api\V3\Controllers\ReportsController;
use PHPUnit\Framework\TestCase;
use Prosper202\Click\ClickDeletion;
use Prosper202\Click\Filter\ClickFilterVerdict;
use Prosper202\Click\LatestVisit;
use Prosper202\Click\RepeatVisitOutcomes;
use Prosper202\Conversion\Ledger\ClickBreakdown;
use Prosper202\Conversion\MysqlConversionRepository;
use Prosper202\Click\ClickRetention;
use Prosper202\Click\RepeatVisitBackfill;
use Prosper202\DataEngine\ClickRollupSql;
use Tracking202\Report\RotatorBreakdown;

require_once dirname(__DIR__, 2) . '/202-config/static-endpoint-helpers.php';

/**
 * An outcome of a repeat visit counts on the visitor's real click in every
 * show=real report, once (RepeatVisitOutcomes, ShowRows), and the reports,
 * their breakdowns and the click list agree with each other.
 *
 * @group integration
 */
final class RepeatVisitOutcomesIntegrationTest extends TestCase
{
    use RepeatVisitFixture;

    private const REPEAT = ['reason' => ClickFilterVerdict::REPEAT_VISIT];

    public static function setUpBeforeClass(): void
    {
        self::connectScratch();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
            self::$db->close();
            self::$db = null;
        }
    }

    protected function setUp(): void
    {
        self::requireScratch();
        self::cleanUp();
        self::seedAccounts();
    }

    /** @param array<string, mixed> $extra @return array<string, mixed> */
    private static function params(string $show, array $extra = []): array
    {
        $w = self::window();

        return ['time_from' => (string) $w['from'], 'time_to' => (string) $w['to'], 'show' => $show] + $extra;
    }

    private static function reports(): ReportsController
    {
        return new ReportsController(self::requireScratch(), self::USER);
    }

    /** clicks|leads|income|cost|click-throughs, from any row of a report. @param array<string, mixed> $row */
    private static function figures(array $row): string
    {
        return sprintf(
            '%d|%d|%.2f|%.2f|%d',
            $row['total_clicks'],
            $row['total_leads'],
            $row['total_income'],
            $row['total_cost'],
            $row['total_click_throughs']
        );
    }

    /** @param list<array<string, mixed>> $rows */
    private static function added(array $rows): string
    {
        $sum = array_fill_keys(['total_clicks', 'total_leads', 'total_income', 'total_cost', 'total_click_throughs'], 0);
        foreach ($rows as $row) {
            foreach (array_keys($sum) as $k) {
                $sum[$k] += $row[$k];
            }
        }

        return self::figures($sum);
    }

    /** Every report's total for `show`, each held to the summary's. */
    private static function total(string $show, string $why = ''): string
    {
        $r = self::reports();
        $summary = $r->summary(self::params($show))['data'];
        $total = self::figures($summary);
        $noName = $summary['total_clicks'] > 0 && self::$db->query('SELECT 1 FROM 202_dataengine WHERE user_id = ' . self::USER
            . ' AND (COALESCE(ip_id, 0) = 0 OR COALESCE(aff_campaign_id, 0) = 0)')->num_rows > 0;
        $groups = [
            'by campaign' => $r->breakdown(self::params($show, ['breakdown' => 'campaign']))['data'],
            'by IP address' => $r->breakdown(self::params($show, ['breakdown' => 'ip']))['data'],
            'by hour' => $r->timeseries(self::params($show, ['interval' => 'hour']))['data'],
            'by day' => $r->timeseries(self::params($show, ['interval' => 'day']))['data'],
            'by hour of the day' => $r->daypart(self::params($show))['data'],
            'by weekday' => $r->weekpart(self::params($show))['data'],
        ];
        if ($noName) {
            // A click with no address or campaign is in no row of these two.
            unset($groups['by campaign'], $groups['by IP address']);
        }
        foreach ($groups as $name => $rows) {
            self::assertSame($total, self::added($rows), "$why show=$show $name adds up to the summary");
        }
        $w = self::window();
        self::assertSame($total, self::figures($r->groups(self::params($show, ['by' => 'campaign,ip']))['totals']), "$why show=$show grouped");
        self::assertSame($total, self::figures($r->rotatorStats(self::USER, self::params($show))['data']['totals']), "$why show=$show rotator");
        $page = (new RotatorBreakdown(self::requireScratch()))->rotators(self::USER, $w['from'], $w['to'], $show)[0]['totals'];
        self::assertSame(
            [(int) $summary['total_clicks'], (int) $summary['total_leads'], round((float) $summary['total_income'], 5), round((float) $summary['total_cost'], 5)],
            [$page['clicks'], $page['leads'], round($page['income'], 5), round($page['cost'], 5)],
            "$why show=$show rotator page"
        );
        $list = (new ClicksController(self::requireScratch(), self::USER))->list(self::params($show));
        self::assertSame((int) $summary['total_clicks'], $list['pagination']['total'], "$why the show=$show click list holds the clicks counted");
        self::assertCount((int) $summary['total_clicks'], $list['data']);

        return $total;
    }

    /** The clicks and the cost of the real and the filtered add up to all, and an outcome is in one of them. */
    private static function assertSplit(string $why = ''): void
    {
        $r = self::reports();
        [$all, $real, $filtered] = array_map(static fn (string $s): array => $r->summary(self::params($s))['data'], ['all', 'real', 'filtered']);
        self::assertSame((int) $all['total_clicks'], $real['total_clicks'] + $filtered['total_clicks'], $why);
        self::assertSame((int) $all['total_click_throughs'], $real['total_click_throughs'] + $filtered['total_click_throughs'], $why);
        self::assertEqualsWithDelta((float) $all['total_cost'], $real['total_cost'] + $filtered['total_cost'], 0.00001, $why);
    }

    public function testAGoalOutcomeOnARepeatVisitCountsOnceOnTheRealClick(): void
    {
        $real = self::click(1, 0);
        $repeat = self::click(2, 15, self::REPEAT);
        $conv = self::reachGoal($repeat);

        $goals = ['goals' => (string) self::GOAL];
        $steps = static function (string $show) use ($goals): array {
            $rows = self::reports()->breakdown(self::params($show, $goals + ['breakdown' => 'campaign']))['data'];
            self::assertCount(1, $rows);

            return $rows[0]['goals'];
        };
        self::assertSame(1, $steps('real')[0]['reached'], 'counted once, on the real click');
        self::assertSame(100.0, (float) $steps('real')[0]['rate']);
        self::assertSame(0, $steps('filtered')[0]['reached'], 'and not a second time as filtered');
        self::assertSame(1, $steps('all')[0]['reached']);

        self::assertSame('1|0|0.00|0.50|1', self::total('real'), 'an unpaid outcome is no lead');
        self::assertSame('1|0|0.00|0.50|1', self::total('filtered'));
        self::assertSplit();

        $on = (new ClickBreakdown(self::conn()))->forClick($repeat, self::USER);
        self::assertSame($real, $on['click']['outcomes_moved_to']);
        self::assertSame([$conv, $real], [$on['rows'][0]['conv_id'], $on['rows'][0]['moved_to_click_id']]);
        $to = (new ClickBreakdown(self::conn()))->forClick($real, self::USER);
        self::assertSame([null, [$repeat]], [$to['click']['outcomes_moved_to'], $to['click']['outcomes_moved_from']]);
    }

    public function testASaleOnARepeatVisitCountsOnTheRealClickAndNotAsFiltered(): void
    {
        self::click(1, 0);
        $repeat = self::click(2, 15, self::REPEAT);
        self::convert($repeat, '25');

        self::assertSame('1|1|25.00|0.50|1', self::total('real'));
        self::assertSame('1|0|0.00|0.50|1', self::total('filtered'));
        self::assertSame('2|1|25.00|1.00|2', self::total('all'), 'show=all moves nothing');
        self::assertSplit();
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function notTheVisitorsRealClick(): iterable
    {
        yield 'another campaign' => [['campaign' => self::SECOND_CAMPAIGN]];
        yield 'another account' => [['user' => self::OTHER, 'campaign' => self::OTHERS_CAMPAIGN]];
        yield 'another account, naming this campaign' => [['user' => self::OTHER]];
        yield 'another visitor at another address' => [['visitor' => 5, 'ip' => self::SECOND_IP]];
        yield 'itself a bot' => [['bot' => 1]];
        yield 'itself filtered as crawler range' => [['reason' => ClickFilterVerdict::CRAWLER_RANGE]];
        yield 'itself a repeat visit' => [self::REPEAT];
        yield 'after the repeat visit' => [['minute' => 30]];
        yield 'an unknown address, as the repeat visit\'s is' => [['visitor' => null, 'ip' => 0], ['visitor' => null, 'ip' => 0]];
        yield 'the same address outside the repeat window' => [['visitor' => null, 'minute' => -1441]];
        yield 'no campaign, as the repeat visit has none' => [['campaign' => 0], ['campaign' => 0]];
    }

    /**
     * @dataProvider notTheVisitorsRealClick
     * @param array<string, mixed> $first
     * @param array<string, mixed> $repeat
     */
    public function testWithNoRealClickTheOutcomeCountsWhereItHappenedAndAddsNoClick(array $first, array $repeat = []): void
    {
        self::click(1, $first['minute'] ?? 0, $first);
        $id = self::click(2, 15, $repeat + self::REPEAT);
        $before = self::reports()->summary(self::params('real'))['data'];
        self::convert($id, '25');

        $after = self::reports()->summary(self::params('real'))['data'];
        self::assertSame((int) $before['total_clicks'], (int) $after['total_clicks'], 'no click is added');
        self::assertSame((int) $before['total_leads'] + 1, (int) $after['total_leads']);
        self::assertEqualsWithDelta($before['total_income'] + 25, $after['total_income'], 0.00001);
        self::assertEqualsWithDelta((float) $before['total_cost'], (float) $after['total_cost'], 0.00001);
        $filtered = self::reports()->summary(self::params('filtered'))['data'];
        self::assertSame(0, (int) $filtered['total_leads']);
        self::assertNull(RepeatVisitOutcomes::explain(self::conn(), $id)['moved_to']);
        self::total('real');
        self::assertSplit();
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function excluded(): iterable
    {
        yield 'bot' => [['bot' => 1]];
        yield 'bot with a repeat visit recorded too' => [['bot' => 1] + self::REPEAT];
        foreach ([ClickFilterVerdict::CRAWLER_RANGE, ClickFilterVerdict::FRAUD_SCORE, ClickFilterVerdict::SIGN_IN_ADDRESS, ClickFilterVerdict::FILTER_LIST] as $reason) {
            yield $reason => [['reason' => $reason]];
        }
    }

    /**
     * @dataProvider excluded
     * @param array<string, mixed> $options
     */
    public function testAnOutcomeOnAClickFilteredForAnyOtherReasonStaysExcluded(array $options): void
    {
        self::click(1, 0);
        $click = self::click(2, 15, $options);
        self::convert($click, '25');

        self::assertSame('1|0|0.00|0.50|1', self::total('real'));
        self::assertSame('1|1|25.00|0.50|1', self::total('filtered'));
    }

    public function testTheLatestRealClickBeforeTheRepeatVisitIsTheOneAndTheVisitorComesBeforeTheAddress(): void
    {
        self::click(1, 0);
        $latest = self::click(2, 5);
        self::click(3, 10, ['visitor' => 7]);
        $repeat = self::click(4, 15, self::REPEAT);
        self::convert($repeat, '25');
        self::assertSame($latest, RepeatVisitOutcomes::explain(self::conn(), $repeat)['moved_to'], 'the same visitor\'s, not a newer one at the address');

        $byAddress = self::click(5, 20, self::REPEAT + ['visitor' => 8]);
        self::convert($byAddress, '25');
        self::assertSame(self::FIRST_CLICK + 3, RepeatVisitOutcomes::explain(self::conn(), $byAddress)['moved_to'], 'no click of that visitor: the latest at the address');
        self::total('real');
    }

    public function testARealClickThatConvertedIsCombinedAsTheLedgerCombinesTwoConversions(): void
    {
        // Replace: the newer conversion is the click's value.
        $real = self::click(1, 0);
        $repeat = self::click(2, 15, self::REPEAT);
        $first = self::convert($real, '10');
        $second = self::convert($repeat, '25');
        self::assertSame('1|1|25.00|0.50|1', self::total('real'));
        self::assertSame('2|2|35.00|1.00|2', self::total('all'));
        self::assertSplit();
        $rows = (new ClickBreakdown(self::conn()))->forClick($real, self::USER)['rows'];
        self::assertSame([$first, $second], [$rows[0]['conv_id'], $rows[0]['replaced_in_real_by']]);

        // The same two on one click give the same value.
        $one = self::click(3, 60, ['visitor' => 9, 'ip' => self::SECOND_IP]);
        self::convert($one, '10');
        self::convert($one, '25');
        self::assertSame('2|2|50.00|1.00|2', self::total('real'));

        // Accumulate: they add up, as one click's do.
        $real = self::click(4, 0, ['campaign' => self::ACCUMULATE_CAMPAIGN]);
        $repeat = self::click(5, 15, self::REPEAT + ['campaign' => self::ACCUMULATE_CAMPAIGN]);
        self::convert($real, '10', ['transaction_id' => 'a']);
        self::convert($repeat, '25', ['transaction_id' => 'b']);
        self::assertSame('3|3|85.00|1.50|3', self::total('real'));
        self::assertSplit();
    }

    public function testAPostbackThatLiftsTheFilterAddsNoRealClick(): void
    {
        self::click(1, 0, ['cpa' => true, 'cpc' => '0']);
        $repeat = self::click(2, 15, self::REPEAT + ['cpa' => true, 'cpc' => '0']);
        self::convert($repeat, '25', cpa: '4');
        self::assertSame(['0', '4.00000'], self::$db->query("SELECT click_filtered, click_cpc FROM 202_clicks WHERE click_id = $repeat")->fetch_row());

        self::assertSame('1|1|25.00|4.00|1', self::total('real'), 'the cost per action goes with its action');
        self::assertSame('1|0|0.00|0.00|1', self::total('filtered'));
        self::assertSplit();
    }

    /** A click filtered before a reason was recorded, that converted, holds the marker for "no reason": it is still the real click. */
    public function testAClickMarkedAsFilteredForNoRecordedReasonIsStillARealClickOnceItConverted(): void
    {
        $real = self::click(1, 0);
        self::q("UPDATE 202_clicks SET click_filtered = 1 WHERE click_id = $real");
        ClickRollupSql::rollUpClick(self::conn(), $real);
        self::convert($real, '10', ['transaction_id' => 'a'], cpa: '');
        self::assertSame(
            [ClickFilterVerdict::NOT_RECORDED],
            self::$db->query("SELECT filter_reason FROM 202_clicks_filter_reason WHERE click_id = $real")->fetch_row()
        );
        $repeat = self::click(2, 15, self::REPEAT);
        self::convert($repeat, '25', ['transaction_id' => 'b']);

        self::assertSame($real, RepeatVisitOutcomes::explain(self::conn(), $repeat)['moved_to']);
        self::assertSplit();
    }

    public function testDeletingAndReversingAMovedConversionUndoesIt(): void
    {
        $real = self::click(1, 0);
        $repeat = self::click(2, 15, self::REPEAT);
        self::convert($real, '10');
        $moved = self::convert($repeat, '25', ['transaction_id' => 't1']);
        self::convert($repeat, '25', ['transaction_id' => 't1', 'reversal' => true]);
        self::assertSame('1|1|0.00|0.50|1', self::total('real'));

        (new MysqlConversionRepository(self::conn()))->softDelete($moved, self::USER);
        self::assertSame('1|1|10.00|0.50|1', self::total('real'), 'the real click\'s own conversion counts again');
        self::assertNull(RepeatVisitOutcomes::explain(self::conn(), $repeat)['moved_to']);
        self::assertSplit();
    }

    public function testARealClickFilteredLaterIsNoLongerCountedOn(): void
    {
        $earlier = self::click(1, 0);
        $real = self::click(2, 5);
        $repeat = self::click(3, 15, self::REPEAT);
        self::convert($repeat, '25');
        self::assertSame($real, RepeatVisitOutcomes::explain(self::conn(), $repeat)['moved_to']);

        self::q("UPDATE 202_clicks SET click_filtered = 1 WHERE click_id = $real");
        self::row('202_clicks_filter_reason', ['click_id' => $real, 'filter_reason' => ClickFilterVerdict::FRAUD_SCORE]);
        ClickRollupSql::rollUpClick(self::conn(), $real);
        RepeatVisitOutcomes::standingChanged(self::conn(), $real, 'test');
        self::assertSame($earlier, RepeatVisitOutcomes::explain(self::conn(), $repeat)['moved_to']);
        self::assertSame('1|1|25.00|0.50|1', self::total('real'));

        self::q("UPDATE 202_clicks SET click_filtered = 0 WHERE click_id = $real");
        self::q("DELETE FROM 202_clicks_filter_reason WHERE click_id = $real");
        ClickRollupSql::rollUpClick(self::conn(), $real);
        RepeatVisitOutcomes::standingChanged(self::conn(), $real, 'test');
        self::assertSame($real, RepeatVisitOutcomes::explain(self::conn(), $repeat)['moved_to'], 'and counts again once cleared');
        self::assertSame('2|1|25.00|1.00|2', self::total('real'));
    }

    public function testAnAccountWithNothingToMoveReadsAsBefore(): void
    {
        self::click(1, 0);
        self::click(2, 15, self::REPEAT);
        self::convert(self::FIRST_CLICK + 1, '10');
        self::assertSame('0', self::$db->query('SELECT COUNT(*) FROM 202_repeat_visit_outcomes WHERE user_id = ' . self::USER)->fetch_row()[0]);
        self::assertSame('1|1|10.00|0.50|1', self::total('real'));
        self::assertSame('1|0|0.00|0.50|1', self::total('filtered'));
    }

    /** @return list<string> every derived row, for comparing two ways to them */
    private static function derived(): array
    {
        $rows = [];
        foreach (['202_repeat_visit_outcomes' => 'click_id', '202_repeat_visit_superseded' => 'conv_id'] as $table => $key) {
            foreach (self::$db->query("SELECT * FROM $table WHERE user_id = " . self::USER . " ORDER BY $key")->fetch_all() as $row) {
                $rows[] = $table . ' ' . json_encode($row);
            }
        }

        return $rows;
    }

    /** A visitor with a moved sale that replaces the real click's, and a repeat visit with no real click. */
    private static function seedMoved(): void
    {
        self::convert(self::click(1, 0), '10', ['transaction_id' => 'own']);
        self::convert(self::click(2, 15, self::REPEAT), '25', ['transaction_id' => 'moved']);
        self::convert(self::click(3, 75, self::REPEAT + ['campaign' => self::SECOND_CAMPAIGN]), '7', ['transaction_id' => 'alone']);
        self::click(4, 80, self::REPEAT);
    }

    private static function runDirtyHours(): string
    {
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/DataEngine/fixtures/rollup-runner.php', 'full', 'dirty-hours'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        self::assertIsResource($process);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        proc_close($process);
        self::assertSame('RETURNED true', $out, $err);

        return $err;
    }

    private static function pendingHours(): int
    {
        return (int) self::$db->query('SELECT COUNT(*) FROM 202_dirty_hours WHERE processed = 0 AND user_id = ' . self::USER)->fetch_row()[0];
    }

    public function testTheBackfillWorksOutWhatTheWritersWouldHave(): void
    {
        self::seedMoved();
        $written = self::derived();
        self::assertCount(4, $written, 'the real click, its repeat visit, the one alone, and the replaced sale');
        $total = self::total('real');

        self::q('DELETE FROM 202_repeat_visit_outcomes WHERE user_id = ' . self::USER);
        self::q('DELETE FROM 202_repeat_visit_superseded WHERE user_id = ' . self::USER);
        self::q(RepeatVisitBackfill::markSql(self::FIRST_CLICK + 4));
        self::q(RepeatVisitBackfill::markSql(self::FIRST_CLICK + 90));
        $backfill = new RepeatVisitBackfill(self::conn());
        self::assertSame(0, $backfill->progress()['worked_out_clicks']);
        self::assertGreaterThanOrEqual(2, $backfill->run(time() + 60));
        self::assertNull($backfill->progress(), 'done');
        self::assertSame($written, self::derived());
        self::assertSame($total, self::total('real'));
        self::assertNull($backfill->run(time() + 60), 'and it does not walk again');
    }

    public function testAClickTheBackfillCannotWorkOutIsLeftToTheDirtyHours(): void
    {
        self::seedMoved();
        $written = self::derived();
        self::q('DELETE FROM 202_repeat_visit_outcomes WHERE user_id = ' . self::USER);
        self::q('DELETE FROM 202_repeat_visit_superseded WHERE user_id = ' . self::USER);
        self::q('DELETE FROM 202_dirty_hours WHERE user_id = ' . self::USER);
        self::q(RepeatVisitBackfill::markSql(self::FIRST_CLICK + 4));
        $broken = self::FIRST_CLICK + 2;
        self::q('DROP TRIGGER IF EXISTS rv_test_refuse');
        self::q("CREATE TRIGGER rv_test_refuse BEFORE INSERT ON 202_repeat_visit_outcomes FOR EACH ROW"
            . " IF NEW.click_id = $broken THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused by the test'; END IF");
        $log = tempnam(sys_get_temp_dir(), 'rvlog');
        $before = ini_set('error_log', $log);
        try {
            (new RepeatVisitBackfill(self::conn()))->run(time() + 60);
            self::assertStringContainsString("click $broken was not worked out", (string) file_get_contents($log));
            self::assertSame(1, self::pendingHours());
            self::assertCount(1, self::derived(), 'the others were');

            // The dirty hour fails too, says so, and stays; another account's hours are not held up.
            self::q("INSERT INTO 202_dirty_hours SET ppc_account_id = 0, aff_campaign_id = 0, landing_page_id = 0, user_id = " . self::OTHER
                . ', click_time_from = ' . (self::$base + 7200) . ', click_time_to = ' . (self::$base + 10799));
            $err = self::runDirtyHours();
            self::assertStringContainsString('the next run tries the hour again', $err);
            self::assertSame(1, self::pendingHours());
            self::assertSame('0', self::$db->query('SELECT COUNT(*) FROM 202_dirty_hours WHERE user_id = ' . self::OTHER)->fetch_row()[0]);
        } finally {
            self::q('DROP TRIGGER IF EXISTS rv_test_refuse');
            ini_set('error_log', (string) $before);
            unlink($log);
        }
        self::runDirtyHours();
        self::assertSame(0, self::pendingHours());
        self::assertSame($written, self::derived());
    }

    public function testAConversionStandsWhenItsPlaceCouldNotBeWorkedOutAndTheHourCatchesUp(): void
    {
        self::click(1, 0);
        $repeat = self::click(2, 15, self::REPEAT);
        self::q('DROP TRIGGER IF EXISTS rv_test_refuse');
        self::q("CREATE TRIGGER rv_test_refuse BEFORE INSERT ON 202_repeat_visit_outcomes FOR EACH ROW"
            . " SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused by the test'");
        $log = tempnam(sys_get_temp_dir(), 'rvlog');
        $before = ini_set('error_log', $log);
        try {
            self::assertGreaterThan(0, self::convert($repeat, '25'));
            self::assertStringContainsString("the outcomes of click $repeat count in the real-only reports was not worked out", (string) file_get_contents($log));
        } finally {
            self::q('DROP TRIGGER IF EXISTS rv_test_refuse');
            ini_set('error_log', (string) $before);
            unlink($log);
        }
        self::assertSame('1|0|0.00|0.50|1', self::total('real'));
        self::assertSame(1, self::pendingHours());
        self::runDirtyHours();
        self::assertSame('1|1|25.00|0.50|1', self::total('real'));
    }

    public function testADeletedRealClickLeavesItsOutcomesToTheNextOneAndADeletedRepeatVisitTakesItsOwn(): void
    {
        $earlier = self::click(1, 0);
        $real = self::click(2, 5);
        $repeat = self::click(3, 15, self::REPEAT);
        self::convert($repeat, '25');
        (new ClickRetention(self::conn()))->deleteClicks([$real]);
        self::assertSame($earlier, RepeatVisitOutcomes::explain(self::conn(), $repeat)['moved_to']);
        self::assertSame('1|1|25.00|0.50|1', self::total('real'));

        (new ClickRetention(self::conn()))->deleteClicks([$repeat]);
        self::assertSame([], self::derived());
        self::assertSame('1|0|0.00|0.50|1', self::total('real'));
    }

    public function testClicksDeletedByTheAccountLeaveTheirRepeatVisitsWorkedOutAgain(): void
    {
        $earlier = self::click(1, 0);
        $real = self::click(2, 5);
        $repeat = self::click(3, 15, self::REPEAT);
        self::convert($repeat, '25');
        $deletion = new ClickDeletion(self::conn(), new MysqlConversionRepository(self::conn()), new ClickRetention(self::conn()));

        self::assertSame(1, $deletion->delete(self::USER, [$real])['clicks_deleted']);
        self::assertSame($earlier, RepeatVisitOutcomes::explain(self::conn(), $repeat)['moved_to']);
        self::assertSame('1|1|25.00|0.50|1', self::total('real'));

        self::assertSame(1, $deletion->delete(self::USER, [$repeat])['clicks_deleted']);
        self::assertSame([], self::derived());
        self::assertSame('1|0|0.00|0.50|1', self::total('real'));
    }

    /** A postback lifts a repeat visit's filter flag; neither the list nor a deletion by the same filter takes it as a real click. */
    public function testDeletingRealClicksByFilterLeavesAConvertedRepeatVisit(): void
    {
        $real = self::click(1, 0);
        $repeat = self::click(2, 15, self::REPEAT);
        self::convert($repeat, '25', [], self::USER, '');
        self::assertSame('0', (string) self::requireScratch()->query("SELECT click_filtered FROM 202_clicks WHERE click_id = $repeat")->fetch_row()[0]);

        $w = self::window();
        $clicks = new ClicksController(self::requireScratch(), self::USER);
        $delete = static function (string $show) use ($clicks, $w): array {
            $filter = ['time_from' => $w['from'], 'time_to' => $w['to'], 'show' => $show];
            $listed = array_column($clicks->list(array_map('strval', $filter))['data'], 'click_id');
            $preview = $clicks->delete(['filter' => $filter], true)['data'];
            self::assertSame(array_map('intval', $listed), array_column($preview['clicks'], 'click_id'), "show=$show");
            $done = $clicks->delete(['filter' => $filter, 'expect_clicks' => $preview['matching'],
                'through_click_id' => $preview['through_click_id'], 'selection_hash' => $preview['selection_hash']], false)['data'];
            self::assertSame($preview['matching'], $done['deleted']['clicks_deleted']);

            return array_column($preview['clicks'], 'click_id');
        };
        self::assertSame([$real], $delete('real'));
        self::assertSame([$repeat], $delete('filtered'));
    }

    /** A redirect waits for none of it: it queues the hour the row is in, also when the click has moved to another. */
    public function testAClickMovedByItsExitOrAReClickIsWorkedOutAgainByTheCronJob(): void
    {
        $real = self::click(1, 0);
        $repeat = self::click(2, 15, self::REPEAT);
        self::convert($repeat, '25');
        foreach (['202_clicks', '202_clicks_spy'] as $table) {
            self::q("UPDATE $table SET aff_campaign_id = " . self::SECOND_CAMPAIGN . ", click_time = click_time + 7200 WHERE click_id = $repeat");
        }
        LatestVisit::refresh(self::conn(), $repeat);
        ClickRollupSql::rollUpClick(self::conn(), $repeat);
        self::assertSame(0, self::pendingHours());
        RepeatVisitOutcomes::rolledUp(self::conn(), $real + 50);
        self::assertSame(0, self::pendingHours(), 'a click with no row queues nothing');
        RepeatVisitOutcomes::rolledUp(self::conn(), $repeat);
        self::assertSame($real, RepeatVisitOutcomes::explain(self::conn(), $repeat)['moved_to'], 'left to the cron job');
        self::assertSame(1, self::pendingHours());
        self::assertSame((string) self::$base, (string) self::requireScratch()->query('SELECT click_time_from FROM 202_dirty_hours'
            . ' WHERE processed = 0 AND user_id = ' . self::USER)->fetch_row()[0], 'the hour its row is in, not the one it moved to');
        self::runDirtyHours();
        self::assertSame(0, self::pendingHours());
        self::assertNull(RepeatVisitOutcomes::explain(self::conn(), $repeat)['moved_to']);
        self::assertSame('1|1|25.00|0.50|1', self::total('real'));
    }

    /** The row is found by the hour it was written with, which the click has left. */
    public function testARealClickClickedAgainInALaterHourIsWorkedOutAgain(): void
    {
        $real = self::click(1, 0);
        $repeat = self::click(2, 15, self::REPEAT);
        self::convert($repeat, '25');
        self::assertSame($real, RepeatVisitOutcomes::explain(self::conn(), $repeat)['moved_to']);

        $visit = self::requireScratch()->query("SELECT * FROM 202_clicks WHERE click_id = $real")->fetch_assoc();
        self::row('202_clicks', ['click_time' => (int) $visit['click_time'] + 7200] + array_filter($visit, static fn (mixed $v): bool => $v !== null));
        LatestVisit::refresh(self::conn(), $real);
        ClickRollupSql::rollUpClick(self::conn(), $real);
        RepeatVisitOutcomes::rolledUp(self::conn(), $real);
        self::assertSame(1, self::pendingHours());
        self::assertSame('', self::runDirtyHours());
        self::assertNull(RepeatVisitOutcomes::explain(self::conn(), $repeat)['moved_to'], 'no real click is before it now');
    }
}
