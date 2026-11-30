<?php

declare(strict_types=1);

namespace Tests\DataEngine;

use PHPUnit\Framework\TestCase;

/**
 * A queued hour that a writer arms again while the cron pass is rolling it
 * up is still queued when the pass ends (documentation/invariants/rollup.md,
 * ROLLUP-01).
 *
 * Every writer of the queue arms a row that is already there (ON DUPLICATE
 * KEY UPDATE processed = 0, deleted = 0), "so a pass that has just rolled it
 * up runs it once more". The pass marked a row by id after its rollup,
 * whatever had happened to the row since it read the clicks, so a mark
 * armed between the two was taken as its own and deleted, and the click it
 * was armed for was never rolled up.
 *
 * The second writer here is a trigger on 202_dataengine: it runs inside the
 * pass's own rollup statement, which is after the pass read the queue and
 * before it marks the row, and it arms the row with the statement
 * ClickRollupSql::queueRetry() runs. The pass is the real one
 * (DataEngine::processDirtyHours() in fixtures/rollup-runner.php).
 * tests/proofs/rollup/dirty_hours_model.py explores every interleaving of
 * the protocol for a bound; this test ties its one counterexample to the code.
 *
 * @group integration
 */
final class DirtyHourArmedDuringThePassIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 990951;
    private const FIRST_CLICK = 99095101;
    private const LATE_CLICK = 99095102;
    private const TRIGGER = 'p202_test_arm_dirty_hour';

    private static int $hour = 0;

    public static function setUpBeforeClass(): void
    {
        if (self::connectScratch()) {
            self::cleanUp();
        }
        self::$hour = (intdiv(time(), 3600) - 72) * 3600;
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
    }

    private static function cleanUp(): void
    {
        self::q('DROP TRIGGER IF EXISTS ' . self::TRIGGER);
        $clicks = self::FIRST_CLICK . ', ' . self::LATE_CLICK;
        foreach (['202_clicks', '202_clicks_advance', '202_clicks_record', '202_dataengine'] as $table) {
            self::q("DELETE FROM $table WHERE click_id IN ($clicks)");
        }
        self::q('DELETE FROM 202_dirty_hours WHERE user_id = ' . self::USER);
    }

    private static function click(int $click, int $time): void
    {
        self::row('202_clicks', [
            'click_id' => $click, 'user_id' => self::USER, 'aff_campaign_id' => 0, 'landing_page_id' => 0,
            'ppc_account_id' => 0, 'click_cpc' => '0.50', 'click_payout' => '1.00', 'click_time' => $time,
        ]);
        self::q("INSERT INTO 202_clicks_advance SET click_id = $click, text_ad_id = 0, keyword_id = 0, ip_id = 0,"
            . ' country_id = 0, region_id = 0, city_id = 0, platform_id = 0, browser_id = 0, device_id = 0');
        self::q("INSERT INTO 202_clicks_record SET click_id = $click, click_id_public = $click");
    }

    /** The statement every queue writer runs for the hour (ClickRollupSql::queueRetry()). */
    private static function armSql(): string
    {
        return 'INSERT INTO 202_dirty_hours (ppc_account_id, aff_campaign_id, user_id, click_time_from,'
            . ' click_time_to, landing_page_id) VALUES (0, 0, ' . self::USER . ', ' . self::$hour . ', '
            . (self::$hour + 3599) . ', 0) ON DUPLICATE KEY UPDATE processed = 0, deleted = 0';
    }

    /** @return list<int> the clicks of the account that have a report row */
    private static function rolledUp(): array
    {
        $result = self::$db->query('SELECT click_id FROM 202_dataengine WHERE user_id = ' . self::USER . ' ORDER BY click_id');
        self::assertInstanceOf(\mysqli_result::class, $result, self::$db->error);

        return array_map('intval', array_column($result->fetch_all(), 0));
    }

    /** @return list<list<string>> processed, deleted of the hour's queue rows */
    private static function queue(): array
    {
        $result = self::$db->query('SELECT processed + 0, deleted + 0 FROM 202_dirty_hours WHERE user_id = ' . self::USER);
        self::assertInstanceOf(\mysqli_result::class, $result, self::$db->error);

        return $result->fetch_all();
    }

    private static function pass(): void
    {
        $proc = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_log=', __DIR__ . '/fixtures/rollup-runner.php', 'full', 'dirty-hours'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            getenv()
        );
        self::assertIsResource($proc);
        $out = trim((string) stream_get_contents($pipes[1]));
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
        self::assertSame('RETURNED true', $out, $err);
    }

    public function testAMarkArmedWhileTheHourIsRolledUpIsStillQueuedAfterThePass(): void
    {
        self::click(self::FIRST_CLICK, self::$hour + 60);
        self::q(self::armSql());
        // The second writer, between the pass's read of the clicks and its mark.
        self::q('CREATE TRIGGER ' . self::TRIGGER . ' AFTER INSERT ON 202_dataengine FOR EACH ROW ' . self::armSql());

        self::pass();

        self::assertSame([self::FIRST_CLICK], self::rolledUp(), 'the pass rolled the hour up, and the trigger ran in it');
        self::assertSame([['0', '0']], self::queue(), 'the mark armed during the rollup is still queued');

        // What the mark was armed for: a click the pass's rollup did not read.
        self::q('DROP TRIGGER ' . self::TRIGGER);
        self::click(self::LATE_CLICK, self::$hour + 120);
        self::pass();

        self::assertSame([self::FIRST_CLICK, self::LATE_CLICK], self::rolledUp(), 'the next pass rolls the hour up again');
        self::assertSame([], self::queue(), 'and, with nothing arming it, takes the mark');
    }

    /** With no second writer the pass takes the mark: the fix must not leave every hour queued for good. */
    public function testAnHourNothingArmsAgainLeavesTheQueue(): void
    {
        self::click(self::FIRST_CLICK, self::$hour + 60);
        self::q(self::armSql());

        self::pass();

        self::assertSame([self::FIRST_CLICK], self::rolledUp());
        self::assertSame([], self::queue());
    }

    /**
     * A pass that stopped between taking a row and removing it leaves it
     * taken, and the next pass rolls it up: also a row the pass before
     * 1.9.81 marked processed and stopped before deleting.
     *
     * @dataProvider leftTaken
     */
    public function testARowAPassLeftHalfTakenIsRolledUpByTheNext(int $processed): void
    {
        self::click(self::FIRST_CLICK, self::$hour + 60);
        self::q(self::armSql());
        self::q("UPDATE 202_dirty_hours SET deleted = 1, processed = $processed WHERE user_id = " . self::USER);

        self::pass();

        self::assertSame([self::FIRST_CLICK], self::rolledUp());
        self::assertSame([], self::queue());
    }

    /** @return array<string, array{int}> */
    public static function leftTaken(): array
    {
        return ['taken, not rolled up' => [0], 'marked by the pass before 1.9.81' => [1]];
    }

    /** A rollup that fails leaves its row for the next run, and takes no row after it. */
    public function testAFailedRollupLeavesItsRowQueued(): void
    {
        self::click(self::FIRST_CLICK, self::$hour + 60);
        self::q(self::armSql());
        self::q('RENAME TABLE 202_click_latest_visits TO 202_click_latest_visits_away');
        try {
            $proc = proc_open(
                [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_log=', __DIR__ . '/fixtures/rollup-runner.php', 'full', 'dirty-hours'],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                null,
                getenv()
            );
            self::assertIsResource($proc);
            $out = trim((string) stream_get_contents($pipes[1]));
            stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($proc);
        } finally {
            self::q('RENAME TABLE 202_click_latest_visits_away TO 202_click_latest_visits');
        }
        self::assertStringStartsWith('THREW ', $out);
        self::assertSame([], self::rolledUp());
        self::assertCount(1, self::queue(), 'the row is still there');

        self::pass();
        self::assertSame([self::FIRST_CLICK], self::rolledUp(), 'and the next pass rolls it up');
        self::assertSame([], self::queue());
    }
}
