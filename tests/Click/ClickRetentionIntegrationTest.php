<?php

declare(strict_types=1);

namespace Tests\Click;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\ClickRetention;
use Prosper202\Database\Connection;
use Prosper202\Database\SchemaInstaller;

/**
 * The cron job's two click deletions, on a real schema: exactly the clicks
 * they promise go, from every table that holds a click's rows, and nothing
 * else does.
 *
 * The automatic deletion used to take MIN(click_id) of the expired clicks
 * and delete the ids below it: below the oldest expired click, so the
 * expired clicks stayed — and, since ids are not ordered by time, a newer
 * click with a smaller id went. The clicks here sit on both sides of the
 * cutoff in both id orders, so either half of that reads as a failure.
 *
 * @group integration
 */
final class ClickRetentionIntegrationTest extends TestCase
{
    private static ?\mysqli $db = null;
    private Connection $conn;
    private string $zone = 'UTC';

    private const NOW = 1_780_000_000;
    private const DAYS = 30;

    /** What each table needs beside click_id (the rest take their defaults). */
    private const ROW = [
        '202_clicks' => 'user_id = {u}, click_time = {t}',
        '202_clicks_spy' => 'user_id = {u}, click_time = {t}',
        '202_clicks_advance' => '',
        '202_clicks_record' => 'click_id_public = {id}',
        '202_clicks_site' => '',
        '202_offer_decisions' => "user_id = {u}, decision = 'd{id}', approval = 'a', assignment = 's{id}',"
            . " customer_id = {id}, campaign_id = 8, variant = 'hero', rendered = 1, shown_at = {t}",
        '202_clicks_tracking' => '',
        '202_clicks_variable' => 'variable_set_id = 1',
        '202_clicks_rotator' => '',
        '202_cpa_trackers' => 'tracker_id_public = 1',
        '202_google' => "gclid = 'g{id}'",
        '202_bing' => "msclkid = 'b{id}'",
        '202_facebook' => "fbclid = 'f{id}'",
        '202_dataengine' => 'user_id = {u}, click_time = {t}',
        '202_identity_observations' => "signal_type = 'cookie', signal_hash = SHA2('{id}', 256), observed_at = {t}",
        '202_clicks_visitor' => 'user_id = {u}, visitor_key = {id}, click_time = {t}',
        '202_clicks_filter_reason' => "filter_reason = 'repeat_visit'",
        '202_repeat_visit_outcomes' => 'user_id = {u}, click_time = {t}, counted_click_id = {id}, is_repeat = 1',
        '202_repeat_visit_superseded' => 'conv_id = {id}, user_id = {u}',
        '202_purlink_exit_order' => 'user_id = {u}, landing_page_id = 1, sequence = 1, campaign_id = 1, expires_at = {t}',
        '202_purlink_pixel_fires' => 'conv_id = {id}, user_id = {u}, expires_at = {t}',
        '202_clicks_publisher' => 'publisher_user_id = {u}',
        '202_clicks_ad_ids' => "id_hash = UNHEX(LEFT(SHA2('g{id}', 256), 16))",
        '202_click_consent_refusals' => 'refused_at = {t}',
        '202_click_consent_states' => "state = 'granted', answered_at = {t}",
        '202_consent_records' => "user_id = {u}, landing_page_id = 1, choice = 'granted', source = 'banner', created_at = {t}",
        '202_click_openai_refs' => "obref = 'o{id}', recorded_at = {t}",
        '202_click_request_flags' => 'entry = 1, recorded_at = {t}',
        '202_click_agents' => 'agent_id = 10, proof = 1',
        '202_click_latest_visits' => 'click_time = {t}',
        '202_edge_clicks' => "kind = 0, fingerprint = REPEAT('f', 32), click_time = {t}, stored_at = {t}",
        '202_ledger_records' => "user_id = {u}, nonce = UNHEX(LEFT(SHA2('n{id}', 256), 32)), record = '{}',"
            . " commitment = UNHEX(SHA2('c{id}', 256)), recorded_at = {t}",
    ];

    /** Rows in tables ClickRetention keeps, naming a click it deletes. */
    private const KEPT_ROWS = [
        '202_clicks_counter' => 'click_id = {id}',
        '202_conversion_logs' => "click_id = {id}, user_id = {u}, dedupe_key = 'k{id}', conv_time = {t}, click_time = {t}",
        '202_attribution_journeys' => 'conv_id = {id}, position = 0, click_id = {id}, click_time = {t}',
        '202_attribution_credits' => 'conv_id = {id}, model_id = 1, click_id = {id}, position = 0, conv_time = {t}',
        '202_attribution_rollup_dirty_clicks' => 'user_id = {u}, click_id = {id}',
        '202_identity_merges' => "user_id = {u}, from_key = 1, into_key = 2, click_id = {id}, signal_type = 'cookie', signal_hash = 'h', merged_at = {t}",
        '202_app_installs' => "click_id = {id}, install_uuid = 'i{id}'",
        '202_revenue_events' => "user_id = {u}, click_id = {id}, conv_id = {id}, idempotency_key = 'r{id}'",
        '202_engagement_events' => 'user_id = {u}, click_id = {id}',
        '202_personalization_tokens' => 'user_id = {u}, click_id = {id}, token_hash = UNHEX(SHA2(\'{id}\', 256))',
        '202_customers' => 'user_id = {u}, first_click_id = {id}',
    ];

    private static function connect(string $host): \mysqli
    {
        $db = mysqli_connect(
            $host,
            (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: ''),
            (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
        $db->query("SET SESSION sql_mode=''");

        return $db;
    }

    public static function setUpBeforeClass(): void
    {
        $host = getenv('P202_TEST_DB_HOST');
        if ($host === false || $host === '') {
            return;
        }
        if (!function_exists('_mysqli_query')) {
            require_once __DIR__ . '/../../202-config/functions.php';
        }
        mysqli_report(MYSQLI_REPORT_STRICT);
        try {
            $db = @self::connect($host);
        } catch (\Throwable) {
            return;
        }
        (new SchemaInstaller($db))->install();
        self::$db = $db;
    }

    public static function tearDownAfterClass(): void
    {
        self::$db?->close();
        self::$db = null;
    }

    protected function setUp(): void
    {
        if (!self::$db) {
            self::markTestSkipped('No test database configured (set P202_TEST_DB_HOST).');
        }
        $reset = array_merge(ClickRetention::TABLES, array_keys(self::KEPT_ROWS), [
            '202_attribution_journey_meta', '202_attribution_models', '202_attribution_rollup_dirty', '202_users_pref',
        ]);
        foreach ($reset as $t) {
            self::q('TRUNCATE TABLE ' . $t);
        }
        self::q('INSERT INTO 202_users_pref SET user_id = 1');
        $this->conn = new Connection(self::$db);
        $this->zone = date_default_timezone_get();
        date_default_timezone_set('UTC');
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->zone);
    }

    private static function q(string $sql): void
    {
        if (self::$db->query($sql) !== true) {
            throw new \RuntimeException('fixture failed: ' . self::$db->error . ' in ' . $sql);
        }
    }

    /** @return list<int> */
    private static function ids(string $table): array
    {
        $col = $table === '202_customers' ? 'first_click_id' : 'click_id';
        $r = self::$db->query("SELECT DISTINCT $col AS id FROM $table ORDER BY id");

        return array_map(static fn (array $row): int => (int) $row['id'], $r->fetch_all(MYSQLI_ASSOC));
    }

    private static function rowCount(string $table): int
    {
        return (int) self::$db->query("SELECT COUNT(*) FROM $table")->fetch_row()[0];
    }

    /** A click with a row in every table that holds a click's rows. */
    private static function click(int $id, int $time, int $user = 1, bool $childRowsOnly = false): void
    {
        foreach (self::ROW as $table => $set) {
            if ($childRowsOnly && $table === '202_clicks') {
                continue;
            }
            $set = strtr($set, ['{u}' => (string) $user, '{t}' => (string) $time, '{id}' => (string) $id]);
            self::q("INSERT INTO $table SET click_id = $id" . ($set === '' ? '' : ", $set"));
        }
    }

    private static function keptRows(int $id, int $time, int $user = 1): void
    {
        foreach (self::KEPT_ROWS as $table => $set) {
            self::q("INSERT INTO $table SET " . strtr($set, ['{u}' => (string) $user, '{t}' => (string) $time, '{id}' => (string) $id]));
        }
    }

    /** @param list<int> $expected */
    private static function assertEveryTableHolds(array $expected, string $context): void
    {
        sort($expected);
        foreach (ClickRetention::TABLES as $table) {
            self::assertSame($expected, self::ids($table), "$context: the clicks left in $table");
        }
    }

    private function retention(int $batch = ClickRetention::BATCH, ?callable $clock = null): ClickRetention
    {
        return new ClickRetention($this->conn, $batch, $clock ?? static fn (): int => self::NOW);
    }

    public function testAutomaticDeletionDeletesExactlyTheExpiredClicksFromEveryTable(): void
    {
        $cutoff = ClickRetention::cutoff(self::DAYS, self::NOW);
        self::assertSame(gmmktime(0, 0, 0, 4, 28, 2026), $cutoff, 'midnight that began the day 30 days before 2026-05-28 (NOW)');

        $expired = [];
        $kept = [];
        // Ids out of time order on both sides of the cutoff: the newest
        // expired click has the largest id below, a kept one the smallest.
        foreach ([
            5 => $cutoff + 500,     // kept: the smallest id, recorded after the cutoff
            7 => $cutoff - 200,
            10 => $cutoff - 3 * 86400,
            11 => $cutoff - 1,      // the last second before the cutoff
            12 => $cutoff,          // at the cutoff: kept
            13 => $cutoff + 100,
            20 => $cutoff - 5000,   // expired with a larger id than kept ones
        ] as $id => $time) {
            self::click($id, $time);
            if ($time < $cutoff) {
                $expired[] = $id;
            } else {
                $kept[] = $id;
            }
        }
        // Another account's clicks, on both sides.
        self::click(40, $cutoff - 10, 2);
        $expired[] = 40;
        self::click(41, $cutoff + 10, 2);
        $kept[] = 41;
        // A click a rotator re-click gave a second row after the cutoff:
        // its other rows are the re-click's, so it is kept whole.
        self::click(30, $cutoff - 90_000);
        self::q('INSERT INTO 202_clicks SET click_id = 30, user_id = 1, click_time = ' . ($cutoff + 60));
        $kept[] = 30;
        // A backlog of expired clicks, deleted a few at a time.
        for ($id = 100; $id < 125; $id++) {
            self::click($id, $cutoff - 86400 * 40 + $id);
            $expired[] = $id;
        }
        // Rows of the expired clicks in tables that keep theirs.
        foreach ([7, 10, 40, 100] as $id) {
            self::keptRows($id, $cutoff - 86400, $id === 40 ? 2 : 1);
        }
        $keptCounts = array_map(static fn (string $t): int => self::rowCount($t), array_combine(array_keys(self::KEPT_ROWS), array_keys(self::KEPT_ROWS)));
        self::q('UPDATE 202_users_pref SET user_auto_database_optimization_days = ' . self::DAYS . ' WHERE user_id = 1');

        $report = $this->retention(4)->runAutomatic(PHP_INT_MAX);

        self::assertSame(self::DAYS, $report['days']);
        self::assertSame($cutoff, $report['cutoff']);
        self::assertTrue($report['complete']);
        self::assertSame(count($expired), $report['clicks']);
        self::assertGreaterThan(5, $report['batches'], 'the backlog went a batch at a time');
        self::assertEveryTableHolds($kept, 'after the automatic deletion');
        self::assertSame([$cutoff - 90_000, $cutoff + 60], array_map('intval', array_column(
            self::$db->query('SELECT click_time FROM 202_clicks WHERE click_id = 30 ORDER BY click_time')->fetch_all(MYSQLI_ASSOC),
            'click_time'
        )), 'the re-clicked click keeps both rows');
        foreach ($keptCounts as $table => $n) {
            self::assertSame($n, self::rowCount($table), "$table keeps its rows");
        }
        foreach (ClickRetention::TABLES as $table) {
            self::assertSame(count($expired), $report['rows'][$table], "$table: the expired clicks' rows, one each, were counted");
        }

        // Nothing is left to delete: the next run deletes nothing.
        $again = $this->retention(4)->runAutomatic(PHP_INT_MAX);
        self::assertSame(0, $again['batches']);
        self::assertTrue($again['complete']);
        self::assertEveryTableHolds($kept, 'after a second run');
    }

    /** A click deleted by name leaves its edge receipt (ClickDeletion), until the cutoff says the same. */
    public function testTheAutomaticDeletionDropsTheReceiptsOfClicksDeletedByName(): void
    {
        $cutoff = ClickRetention::cutoff(self::DAYS, self::NOW);
        self::click(50, $cutoff + 60);
        self::q('UPDATE 202_edge_clicks SET click_time = ' . ($cutoff - 60) . ' WHERE click_id = 50');
        foreach ([1, 2, 3, 4, 5] as $id) {
            self::q("INSERT INTO 202_edge_clicks SET click_id = $id, kind = 0, fingerprint = REPEAT('f', 32), click_time = "
                . ($cutoff - $id) . ', stored_at = 1');
        }
        self::q("INSERT INTO 202_edge_clicks SET click_id = 6, kind = 0, fingerprint = REPEAT('f', 32), click_time = $cutoff, stored_at = 1");
        self::q('UPDATE 202_users_pref SET user_auto_database_optimization_days = ' . self::DAYS . ' WHERE user_id = 1');

        self::assertSame(0, $this->retention(2)->runAutomatic(PHP_INT_MAX)['clicks']);
        self::assertSame([6, 50], self::ids('202_edge_clicks'), 'those of a click still here, and from the cutoff on, stay');
        self::assertSame($cutoff, (int) self::$db->query('SELECT clicks_deleted_before FROM 202_edge_state')->fetch_row()[0]);
    }

    public function testABacklogDrainsAcrossRunsWithEveryTableConsistentInBetween(): void
    {
        $cutoff = ClickRetention::cutoff(self::DAYS, self::NOW);
        for ($id = 1; $id <= 30; $id++) {
            self::click($id, $cutoff - 86400 + $id);
        }
        self::click(31, $cutoff + 1);
        self::q('UPDATE 202_users_pref SET user_auto_database_optimization_days = ' . self::DAYS . ' WHERE user_id = 1');

        // A clock that moves a second a reading, so a run's budget runs out.
        $runs = 0;
        $complete = false;
        while (!$complete) {
            $t = self::NOW;
            $retention = $this->retention(4, static function () use (&$t): int {
                return $t++;
            });
            $report = $retention->runAutomatic(self::NOW + 3);
            $runs++;
            $complete = $report['complete'];
            self::assertTrue($complete || $report['batches'] > 0, "run $runs made progress or found nothing left");
            $left = self::ids('202_clicks');
            self::assertEveryTableHolds($left, "after run $runs");
            self::assertLessThan(20, $runs, 'the backlog drains');
        }
        self::assertGreaterThan(2, $runs, 'the budget split the backlog over runs');
        self::assertEveryTableHolds([31], 'when drained');
    }

    /**
     * The scheduled deletion by its stored time: every click all of whose
     * rows are older than it goes, from every table, whatever its id — and
     * the preview (countOlderThan()) counted exactly that beforehand.
     *
     * It used to store MAX(click_id) of the clicks at or before the day and
     * delete the ids below it. Here the newest click from before the day
     * (20) has the largest id there, so that kept it; a click re-clicked
     * after the day (8) and one recorded after it with a smaller id (5) sat
     * below it, so that deleted them.
     */
    public function testTheScheduledDeletionDeletesEveryClickOlderThanItsTimeAndThePreviewCountedIt(): void
    {
        $before = gmmktime(0, 0, 0, 5, 1, 2026);
        $expired = [];
        $kept = [];
        $clicks = [
            5 => $before + 500,    // kept: a small id, recorded after the day began
            7 => $before - 200,
            11 => $before - 1,     // the last second before it
            12 => $before,         // at it: kept
            20 => $before - 5000,  // the newest id from before it
            21 => $before + 10,
        ];
        foreach ($clicks as $id => $time) {
            self::click($id, $time);
            if ($time < $before) {
                $expired[] = $id;
            } else {
                $kept[] = $id;
            }
        }
        self::click(40, $before - 10, 2);
        $expired[] = 40;
        self::click(41, $before + 10, 2);
        $kept[] = 41;
        // A rotator re-click after the day on a click from before it: its
        // other rows are the re-click's, so it is kept whole.
        self::click(8, $before - 90_000);
        self::q('INSERT INTO 202_clicks SET click_id = 8, user_id = 1, click_time = ' . ($before + 60));
        $kept[] = 8;
        // Rows whose 202_clicks row is gone are not reached by time (an id
        // marker took them); the preview does not count them either.
        self::click(3, $before - 700, 1, true);
        self::keptRows(7, $before - 200);
        $keptTables = array_keys(self::KEPT_ROWS);
        $keptCounts = array_combine(
            $keptTables,
            array_map(static fn (string $t): int => self::rowCount($t), $keptTables)
        );
        // An id beside the time — which no writer leaves — is not read.
        self::q('UPDATE 202_users_pref SET user_delete_data_before = ' . $before
            . ', user_delete_data_clickid = 1000 WHERE user_id = 1');

        $preview = $this->retention()->countOlderThan($before);
        self::assertSame(count($expired), $preview['clicks']);
        self::assertSame(count($expired), $this->retention()->clicksOlderThan($before));
        self::assertTrue($this->retention()->anyOlderThan($before));
        self::assertFalse($this->retention()->anyOlderThan($before - 100_000), 'nothing is entirely older than that');

        $report = $this->retention(2)->runScheduled(PHP_INT_MAX);

        self::assertSame($before, $report['before']);
        self::assertNull($report['marker']);
        self::assertTrue($report['complete']);
        self::assertSame(count($expired), $report['clicks']);
        self::assertSame($preview['rows'], $report['rows'], 'the preview counted, table by table, what went');
        sort($kept);
        $left = array_merge($kept, [3]);
        sort($left);
        foreach (ClickRetention::TABLES as $table) {
            self::assertSame($table === '202_clicks' ? $kept : $left, self::ids($table), "the clicks left in $table");
        }
        $rows = self::$db->query('SELECT click_time FROM 202_clicks WHERE click_id = 8 ORDER BY click_time');
        self::assertSame(
            [$before - 90_000, $before + 60],
            array_map('intval', array_column($rows->fetch_all(MYSQLI_ASSOC), 'click_time')),
            'the re-clicked click keeps both rows'
        );
        foreach ($keptCounts as $table => $n) {
            self::assertSame($n, self::rowCount($table), "$table keeps its rows");
        }
        $stored = self::$db->query('SELECT user_delete_data_before FROM 202_users_pref WHERE user_id = 1')
            ->fetch_row()[0];
        self::assertSame((string) $before, (string) $stored, 'the time stays, as the API reports it');

        $again = $this->retention(2)->runScheduled(PHP_INT_MAX);
        self::assertSame(0, $again['batches'], 'a finished deletion deletes nothing more');
        self::assertTrue($again['complete']);
        self::assertSame(
            ['clicks' => 0, 'rows' => array_fill_keys(ClickRetention::TABLES, 0)],
            $this->retention()->countOlderThan($before)
        );
    }

    /**
     * The preview reads the clicks by their ids, a span at a time, and the
     * deletion by their time: they agree wherever an id lies. Here expired
     * clicks sit at a span's two edges, past the next one and past a stretch
     * of ids nobody holds, beside clicks that stay, clicks a later visit
     * keeps and rows whose click is gone.
     */
    public function testThePreviewCountsAnExpiredClickWhereverItsIdLies(): void
    {
        $before = self::NOW - 40 * 86400;
        $span = ClickRetention::COUNT_SPAN;
        $expired = [7, $span - 1, $span, 3 * $span, 90 * $span + 3];
        foreach ($expired as $i => $id) {
            self::click($id, $before - 100 - $i, 1 + $i % 2);
        }
        // Two visits, both before the day: one click, two rows.
        self::q('INSERT INTO 202_clicks SET click_id = 7, user_id = 1, click_time = ' . ($before - 50));
        self::q('INSERT INTO 202_clicks_variable SET click_id = 7, variable_set_id = 2');
        foreach ([1, $span - 2, $span + 1, 50 * $span, 90 * $span + 4] as $id) {
            self::click($id, $before + 5);
        }
        foreach ([9, 60 * $span] as $id) {
            self::click($id, $before - 900);
            self::q("INSERT INTO 202_clicks SET click_id = $id, user_id = 1, click_time = " . ($before + 900));
        }
        foreach ([10, 30 * $span] as $id) {
            self::click($id, $before - 900, 1, true);
        }

        $rows = array_fill_keys(ClickRetention::TABLES, count($expired));
        $rows['202_clicks']++;
        $rows['202_clicks_variable']++;
        self::assertSame(['clicks' => count($expired), 'rows' => $rows], $this->retention()->countOlderThan($before));
        self::assertSame(count($expired), $this->retention()->clicksOlderThan($before));

        self::q("UPDATE 202_users_pref SET user_delete_data_before = $before WHERE user_id = 1");
        $report = $this->retention(2)->runScheduled(PHP_INT_MAX);
        self::assertSame([count($expired), $rows], [$report['clicks'], $report['rows']], 'the deletion agrees');
    }

    /**
     * What the stored settings schedule, read strictly: a value that is not
     * a time is an error the cron job logs, never "nothing scheduled" and
     * never some other time. The column cannot hold most of these, so they
     * go to the reader directly.
     */
    public function testTheStoredScheduleIsReadStrictly(): void
    {
        foreach (['-5', '1.5', 'yesterday', '99999999999', ''] as $bad) {
            try {
                ClickRetention::scheduled(['user_delete_data_before' => $bad, 'user_delete_data_clickid' => null]);
                self::fail("'$bad' read as a time");
            } catch (\UnexpectedValueException $e) {
                self::assertStringContainsString('user_delete_data_before', $e->getMessage());
            }
        }
        $read = static fn (?string $before, ?string $marker): array => ClickRetention::scheduled(
            ['user_delete_data_before' => $before, 'user_delete_data_clickid' => $marker]
        );
        self::assertSame(['before' => null, 'marker' => null], ClickRetention::scheduled([]));
        self::assertSame(['before' => null, 'marker' => null], $read('0', null));
        self::assertSame(['before' => null, 'marker' => 9], $read(null, '9'));
        self::assertSame(['before' => 1700000000, 'marker' => null], $read('1700000000', '9'), 'the time wins');
    }

    public function testTheScheduledDeletionDeletesEveryRowBelowTheMarkerFromEveryTable(): void
    {
        foreach ([3 => 1000, 9 => 900, 14 => 5000, 15 => 4000, 16 => 100, 40 => 50] as $id => $time) {
            self::click($id, $time);
        }
        // Rows whose 202_clicks row is already gone: the preview counted
        // them, so they go too.
        self::click(6, 700, 1, true);
        self::keptRows(9, 900);
        $keptCounts = array_map(static fn (string $t): int => self::rowCount($t), array_combine(array_keys(self::KEPT_ROWS), array_keys(self::KEPT_ROWS)));
        self::q('UPDATE 202_users_pref SET user_delete_data_clickid = 15 WHERE user_id = 1');

        $report = $this->retention(2)->runScheduled(PHP_INT_MAX);

        self::assertSame(15, $report['marker']);
        self::assertNull($report['before'], 'an id an earlier version stored, with no time beside it');
        self::assertTrue($report['complete']);
        self::assertSame(3, $report['clicks'], 'clicks 3, 9 and 14');
        self::assertEveryTableHolds([15, 16, 40], 'below the marker nothing is left; the marker\'s own click stays');
        foreach ($keptCounts as $table => $n) {
            self::assertSame($n, self::rowCount($table), "$table keeps its rows");
        }
        self::assertSame('15', (string) self::$db->query('SELECT user_delete_data_clickid FROM 202_users_pref WHERE user_id = 1')->fetch_row()[0], 'the marker stays, as the API reports it');

        $again = $this->retention(2)->runScheduled(PHP_INT_MAX);
        self::assertSame(0, $again['batches'], 'a finished deletion deletes nothing more');
        self::assertTrue($again['complete']);
    }

    /**
     * A click that arrives while a batch is being deleted stores its rows at
     * once. A delete that reads its whole table locks the gap a new row goes
     * in until the batch commits, and the server reads the whole of a table
     * this small unless the statement leaves it no choice.
     */
    public function testANewClickIsStoredWhileABatchIsStillBeingDeleted(): void
    {
        $cutoff = ClickRetention::cutoff(self::DAYS, self::NOW);
        $expired = range(100, 139);
        foreach ($expired as $id) {
            self::click($id, $cutoff - 86400 + $id);
        }
        foreach ([200, 201, 202] as $id) {
            self::click($id, $cutoff + $id);
        }

        $visitor = self::connect((string) getenv('P202_TEST_DB_HOST'));
        $visitor->query('SET SESSION innodb_lock_wait_timeout = 1');
        self::$db->begin_transaction();
        try {
            $waited = [];
            foreach (ClickRetention::TABLES as $table) {
                $stmt = $this->conn->prepareWrite(ClickRetention::deleteSql($table));
                $this->conn->bind($stmt, 's', [json_encode($expired, JSON_THROW_ON_ERROR)]);
                self::assertSame(count($expired), $this->conn->executeUpdate($stmt), "$table: the batch's rows went");

                $set = strtr(self::ROW[$table], ['{u}' => '1', '{t}' => (string) self::NOW, '{id}' => '300']);
                try {
                    $stored = $visitor->query("INSERT INTO $table SET click_id = 300" . ($set === '' ? '' : ", $set"));
                    $errno = $stored === true ? 0 : $visitor->errno;
                } catch (\mysqli_sql_exception $e) {
                    $errno = $e->getCode();
                }
                if ($errno !== 0) {
                    $waited[$table] = $errno;
                }
            }
            self::assertSame([], $waited, 'tables where a new click waited for the deletion (errno 1205: a lock wait)');
        } finally {
            self::$db->rollback();
            $visitor->close();
        }
        self::assertEveryTableHolds(array_merge($expired, [200, 201, 202, 300]), 'after the batch was rolled back');
    }

    /** On an account of a few conversions, the server would rather read them all, and lock them. */
    public function testANewSaleIsStoredWhileABatchIsStillBeingDeleted(): void
    {
        $cutoff = ClickRetention::cutoff(self::DAYS, self::NOW);
        $expired = range(100, 139);
        foreach ($expired as $id) {
            self::click($id, $cutoff - 86400 + $id);
        }
        foreach (range(200, 260) as $id) {
            self::click($id, $cutoff + $id);
            self::q('INSERT INTO 202_conversion_logs SET ' . self::sale($id, "old-$id"));
        }

        $visitor = self::connect((string) getenv('P202_TEST_DB_HOST'));
        $visitor->query('SET SESSION innodb_lock_wait_timeout = 1');
        $errno = $this->conn->transaction(function () use ($expired, $visitor): int {
            \Prosper202\Report\RollupDirty::holdAccounts($this->conn, [1]);
            $this->retention()->deleteClicksInTransaction($expired);
            try {
                return $visitor->query('INSERT INTO 202_conversion_logs SET ' . self::sale(230, 'new')) === true ? 0 : $visitor->errno;
            } catch (\mysqli_sql_exception $e) {
                return $e->getCode();
            }
        });
        $visitor->close();
        self::assertSame(0, $errno, 'a new sale waited for the deletion (errno 1205: a lock wait)');
    }

    private static function sale(int $click, string $key): string
    {
        return "click_id = $click, user_id = 1, campaign_id = 1, click_payout = 1, transaction_id = '$key', dedupe_key = '$key',"
            . ' click_time = ' . self::NOW . ', conv_time = ' . self::NOW . ", ip = '', user_agent = '', time_difference = '', pixel_type = 0,"
            . " superseded_reason = 'pre_ledger'";
    }

    public function testOffDeletesNothing(): void
    {
        self::click(1, 1000);
        $auto = $this->retention()->runAutomatic(PHP_INT_MAX);
        $once = $this->retention()->runScheduled(PHP_INT_MAX);
        self::assertSame(0, $auto['days']);
        self::assertNull($once['marker']);
        self::assertNull($once['before']);
        self::assertSame(0, $auto['batches'] + $once['batches']);
        self::assertEveryTableHolds([1], 'with both deletions off');
    }

    public function testAFailedBatchRollsBackWhole(): void
    {
        $cutoff = ClickRetention::cutoff(self::DAYS, self::NOW);
        self::click(1, $cutoff - 10);
        self::q('UPDATE 202_users_pref SET user_auto_database_optimization_days = ' . self::DAYS . ' WHERE user_id = 1');
        // One of the last tables the batch deletes from is missing: what the
        // batch deleted before it must come back.
        $missing = ClickRetention::TABLES[count(ClickRetention::TABLES) - 3];
        self::assertSame('202_click_latest_visits', $missing);
        self::q("RENAME TABLE $missing TO p202_retention_hidden");
        try {
            $this->retention()->runAutomatic(PHP_INT_MAX);
            self::fail('a batch that cannot delete from every table is an error');
        } catch (\PHPUnit\Framework\AssertionFailedError $failed) {
            // A failed assertion is the test's verdict, never the error this catch is for.
            throw $failed;
        } catch (\Throwable $e) {
            self::assertStringContainsString($missing, $e->getMessage());
        } finally {
            self::q("RENAME TABLE p202_retention_hidden TO $missing");
        }
        self::assertEveryTableHolds([1], 'after a batch that failed on one of its last tables');
    }
}
