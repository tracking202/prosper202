<?php

declare(strict_types=1);

namespace Tests\Report\ReviewPlan;

use Api\V3\Controllers\ReviewPlansController;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Database\SchemaInstaller;
use Prosper202\Report\ReviewPlan\AccountReports;
use Prosper202\Report\ReviewPlan\ReportReader;
use Prosper202\Report\ReviewPlan\ReviewPlanRunner;
use Prosper202\Report\ReviewPlan\ReviewPlanStore;
use Tests\Support\SnapshotWatch;

/**
 * Review plans end to end on a real server: saved through the API's
 * controller, run by the hourly runner and by hand over the real
 * ReportsController, recorded, replaced and deleted, each account seeing
 * only its own plans and its own clicks.
 *
 * Skips unless a scratch database is configured (P202_TEST_DB_HOST,
 * P202_TEST_DB_PORT, P202_TEST_DB_USER, P202_TEST_DB_PASS, P202_TEST_DB_NAME);
 * it installs the schema there and writes users 9701-9703's rows, keywords
 * 970101-970104 and role 9701.
 *
 * @group integration
 */
final class ReviewPlanIntegrationTest extends TestCase
{
    private const int OWNER = 9701;
    private const int OTHER = 9702;
    private const int NO_FIGURES = 9703;
    private const int ROLE = 9701;

    private static ?\mysqli $db = null;
    private static ?int $addedPermission = null;

    public static function setUpBeforeClass(): void
    {
        $host = getenv('P202_TEST_DB_HOST');
        if ($host === false || $host === '') {
            return;
        }
        if (!function_exists('_mysqli_query')) {
            eval('function _mysqli_query($dbOrSql, $sql = null) { return $sql === null ? null : $dbOrSql->query($sql); }');
        }
        mysqli_report(MYSQLI_REPORT_STRICT);
        try {
            $db = @mysqli_connect(
                $host,
                (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
                (string) (getenv('P202_TEST_DB_PASS') ?: ''),
                (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
                (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
            );
        } catch (\Throwable) {
            return;
        }
        if (!$db) {
            return;
        }
        $db->query("SET SESSION sql_mode=''");
        (new SchemaInstaller($db))->install();
        self::$db = $db;
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
            if (self::$addedPermission !== null) {
                self::q('DELETE FROM 202_permissions WHERE permission_id = ' . self::$addedPermission);
            }
            self::$db->close();
        }
        self::$db = null;
    }

    private static function cleanUp(): void
    {
        $users = self::OWNER . ',' . self::OTHER . ',' . self::NO_FIGURES;
        foreach (['202_review_plan_runs', '202_review_plan_checks', '202_review_plans', '202_dataengine', '202_user_role', '202_users'] as $table) {
            self::q("DELETE FROM $table WHERE user_id IN ($users)");
        }
        self::q('DELETE FROM 202_role_permission WHERE role_id = ' . self::ROLE);
        self::q('DELETE FROM 202_roles WHERE role_id = ' . self::ROLE);
        self::q('DELETE FROM 202_keywords WHERE keyword_id BETWEEN 970101 AND 970104');
    }

    private static function q(string $sql): void
    {
        self::assertTrue(self::$db->query($sql), self::$db->error . ' in ' . $sql);
    }

    private static function user(int $id, bool $figures): void
    {
        self::q("INSERT INTO 202_users SET user_id = $id, user_name = 'rp$id', user_email = 'rp$id@example.com',"
            . " user_dash_email = '', user_pass = 'x', user_timezone = 'America/New_York', user_time_register = 0,"
            . " install_hash = '', user_hash = ''");
        if ($figures) {
            self::q("INSERT INTO 202_user_role SET user_id = $id, role_id = " . self::ROLE);
        }
    }

    /** One day's clicks for a keyword, at noon New York time. */
    private static function day(int $user, int $keyword, string $day, int $clicks, float $cost, int $leads, float $income, int $bot = 0): void
    {
        static $n = 0;
        $n++;
        $t = (new \DateTimeImmutable($day . ' 12:00', new \DateTimeZone('America/New_York')))->getTimestamp();
        self::q("INSERT INTO 202_dataengine SET user_id = $user, click_id = " . (97010000 + $n) . ", click_time = $t,"
            . " aff_campaign_id = 0, ppc_account_id = 0, landing_page_id = 0, keyword_id = $keyword, ip_id = 0,"
            . " click_referer_site_url_id = 0, device_id = 0, click_filtered = $bot, click_bot = $bot,"
            . " click_lead = " . ($leads > 0 ? 1 : 0) . ", clicks = $clicks, click_out = $clicks, leads = $leads,"
            . " payout = 0, income = $income, cost = $cost");
    }

    /** Wednesday 2026-12-02 12:00 UTC: weekly checks read Nov 17-30 in New York. */
    private const int NOW = 1796212800;

    protected function setUp(): void
    {
        if (self::$db === null) {
            self::markTestSkipped('No test database configured (P202_TEST_DB_HOST).');
        }
        self::cleanUp();
        $found = self::$db->query("SELECT permission_id FROM 202_permissions WHERE permission_description = 'access_to_campaign_data'")->fetch_row();
        if ($found === null) {
            self::q("INSERT INTO 202_permissions SET permission_description = 'access_to_campaign_data'");
            self::$addedPermission = (int) self::$db->insert_id;
            $permission = self::$addedPermission;
        } else {
            $permission = (int) $found[0];
        }
        self::q('INSERT INTO 202_roles SET role_id = ' . self::ROLE . ", role_name = 'review plan test'");
        self::q('INSERT INTO 202_role_permission SET role_id = ' . self::ROLE . ", permission_id = $permission");
        self::user(self::OWNER, true);
        self::user(self::OTHER, true);
        self::user(self::NO_FIGURES, false);
        self::q("INSERT INTO 202_keywords (keyword_id, keyword) VALUES (970101, 'rp losing'), (970102, 'rp winning'), (970103, 'rp silent'), (970104, 'rp other account')");
        // Target $40, cut over $60.
        self::day(self::OWNER, 970101, '2026-11-20', 100, 300.0, 2, 0.0);   // $150 a sale: cut
        self::day(self::OWNER, 970101, '2026-12-01', 100, 900.0, 0, 0.0);   // today-1 in UTC, Dec 1 in NY: inside
        self::day(self::OWNER, 970102, '2026-11-25', 50, 100.0, 5, 0.0);    // $20 a sale: fine for a cut-only check
        self::day(self::OWNER, 970103, '2026-11-10', 80, 500.0, 0, 0.0);    // before the window
        self::day(self::OWNER, 970103, '2026-11-26', 80, 400.0, 0, 0.0, 1); // bot clicks: not read
        self::day(self::OTHER, 970104, '2026-11-20', 100, 5000.0, 0, 0.0);  // another account's
    }

    private static function controller(int $user): ReviewPlansController
    {
        return new ReviewPlansController(self::$db, $user);
    }

    /** @return array<string, mixed> */
    private static function body(array $checks): array
    {
        return ['name' => 'Monday review', 'target_mode' => 'cpa', 'target' => 40, 'monthly_budget' => 3000, 'checks' => $checks];
    }

    private static function runner(?\Closure $reportsFor = null): ReviewPlanRunner
    {
        return new ReviewPlanRunner(new Connection(self::$db), self::$db, dirname(__DIR__, 3), $reportsFor);
    }

    public function testAPlanIsSavedRunAndRecorded(): void
    {
        $api = self::controller(self::OWNER);
        $plan = $api->create(self::body([
            ['check' => 'wasted_spend', 'cadence' => 'weekly', 'lookback_days' => 14],
            ['check' => 'pacing', 'cadence' => 'monthly'],
        ]))['data'];
        self::assertSame('Monday review', $plan['name']);
        self::assertSame(['wasted_spend', 'pacing'], array_column($plan['checks'], 'check'));
        self::assertSame('Wasted spend by keyword', $plan['checks'][0]['title']);
        self::assertNotNull($plan['checks'][0]['next_run_at']);
        $local = (new \DateTimeImmutable('@' . $plan['checks'][0]['next_run_at']))->setTimezone(new \DateTimeZone('America/New_York'));
        self::assertSame(['1', '06:00'], [$local->format('N'), $local->format('H:i')], 'weekly checks run Monday at 6 in the account\'s zone');

        $runs = self::runner()->runNow(self::OWNER, $plan['id'], $plan['checks'][0]['id'], self::NOW);
        self::assertCount(1, $runs);
        $run = $runs[0];
        self::assertSame('flagged', $run['status'], json_encode($run));
        self::assertSame(['2026-11-18', '2026-12-01'], [$run['result']['time_from'], $run['result']['time_to']]);
        self::assertSame([970101], array_map('intval', array_column($run['result']['rows'], 'id')), json_encode($run['result']));
        self::assertSame('rp losing', $run['result']['rows'][0]['name']);
        self::assertSame(1200.0, (float) $run['result']['rows'][0]['cost'], 'Nov 20 and Dec 1, not the bot clicks, the earlier day or another account\'s');
        self::assertSame('cut', $run['result']['rows'][0]['action']);

        $recorded = $api->runs($plan['id'], [])['data'];
        self::assertCount(1, $recorded);
        self::assertSame('flagged', $recorded[0]['status']);
        self::assertSame(self::NOW, $recorded[0]['ran_at']);
        self::assertFalse($recorded[0]['result_unreadable']);
        self::assertSame($run['result']['rows'], $recorded[0]['result']['rows']);
        // Running by hand left the schedule as it was.
        self::assertSame($plan['checks'][0]['next_run_at'], $api->get($plan['id'])['data']['checks'][0]['next_run_at']);
    }

    public function testRunningByHandThroughTheApiRecordsEveryCheck(): void
    {
        $api = self::controller(self::OWNER);
        $plan = $api->create(self::body([
            ['check' => 'wasted_spend', 'cadence' => 'weekly'],
            ['check' => 'pacing', 'cadence' => 'monthly'],
        ]))['data'];
        $runs = $api->run($plan['id'], [])['data'];
        self::assertSame(array_column($plan['checks'], 'id'), array_column($runs, 'check_id'));
        foreach ($runs as $run) {
            self::assertContains($run['status'], ['clear', 'flagged'], json_encode($run));
        }
        self::assertCount(2, $api->runs($plan['id'], [])['data']);
        self::assertCount(1, $api->runs($plan['id'], ['check_id' => (string) $plan['checks'][1]['id']])['data']);
        try {
            $api->run($plan['id'], ['check_id' => 999999999]);
            self::fail('A check id not in the plan was run');
        } catch (NotFoundException) {
        }
    }

    public function testTheWindowEndsOnTheAccountsYesterday(): void
    {
        // At 2026-12-02 12:00 UTC, yesterday in New York is Dec 1: the $900 is read.
        $api = self::controller(self::OWNER);
        $plan = $api->create(self::body([['check' => 'wasted_spend', 'cadence' => 'once', 'lookback_days' => 1]]))['data'];
        $run = self::runner()->runNow(self::OWNER, $plan['id'], null, self::NOW)[0];
        self::assertSame(['2026-12-01', '2026-12-01'], [$run['result']['time_from'], $run['result']['time_to']]);
        self::assertSame(900.0, (float) $run['result']['rows'][0]['cost']);
        self::assertNull($api->get($plan['id'])['data']['checks'][0]['next_run_at'], 'a one-time check that ran has no next run');
    }

    public function testTheHourlyRunTakesWhatIsDueAndMovesItOn(): void
    {
        $api = self::controller(self::OWNER);
        $plan = $api->create(self::body([['check' => 'wasted_spend', 'cadence' => 'weekly']]))['data'];
        $other = self::controller(self::OTHER)->create(self::body([['check' => 'wasted_spend', 'cadence' => 'weekly']]))['data'];
        $masked = self::controller(self::NO_FIGURES)->create(self::body([['check' => 'wasted_spend', 'cadence' => 'weekly']]))['data'];
        // All three due now.
        self::q('UPDATE 202_review_plan_checks SET next_run_at = ' . (self::NOW - 60) . ' WHERE user_id IN (9701, 9702, 9703)');

        $db = new SnapshotWatch();
        $tally = (new ReviewPlanRunner(new Connection($db), $db, dirname(__DIR__, 3)))->due(self::NOW, time() + 60);
        $db->close();
        self::assertSame([], $db->outside, 'a check\'s reports are read at one moment');
        self::assertSame(2, $db->snapshots);
        self::assertSame(['ran' => 2, 'flagged' => 2, 'failed' => 0], $tally, 'the account without campaign figures is not run');

        $mine = $api->runs($plan['id'], [])['data'];
        self::assertCount(1, $mine);
        self::assertSame([970101], array_map('intval', array_column($mine[0]['result']['rows'], 'id')));
        $theirs = self::controller(self::OTHER)->runs($other['id'], [])['data'];
        self::assertSame([970104], array_map('intval', array_column($theirs[0]['result']['rows'], 'id')));
        self::assertSame([], self::controller(self::NO_FIGURES)->runs($masked['id'], [])['data'], 'a role without campaign figures is not run');

        $next = $api->get($plan['id'])['data']['checks'][0]['next_run_at'];
        self::assertSame('2026-12-07 06:00', (new \DateTimeImmutable('@' . $next))->setTimezone(new \DateTimeZone('America/New_York'))->format('Y-m-d H:i'));
        self::assertSame(0, self::runner()->due(self::NOW, time() + 60)['ran'], 'nothing it ran is taken again');
    }

    public function testAFailedCheckIsRecordedAndTriedAgainInAnHour(): void
    {
        $plan = self::controller(self::OWNER)->create(self::body([['check' => 'wasted_spend', 'cadence' => 'weekly']]))['data'];
        self::q('UPDATE 202_review_plan_checks SET next_run_at = ' . (self::NOW - 60) . ' WHERE user_id = ' . self::OWNER);
        $failing = new class () implements ReportReader {
            public function breakdown(array $params): array { throw new \RuntimeException('report read failed'); }
            public function daypart(array $params): array { throw new \RuntimeException('report read failed'); }
            public function summary(array $params): array { throw new \RuntimeException('report read failed'); }
            public function lateSales(array $params): array { throw new \RuntimeException('report read failed'); }
        };
        $log = ini_set('error_log', '/dev/null');
        try {
            $tally = self::runner(static fn (int $u): ReportReader => $failing)->due(self::NOW, time() + 60);
        } finally {
            ini_set('error_log', (string) $log);
        }
        self::assertSame(1, $tally['failed']);
        $runs = self::controller(self::OWNER)->runs($plan['id'], [])['data'];
        self::assertSame('failed', $runs[0]['status']);
        self::assertStringNotContainsString('report read failed', json_encode($runs[0]), 'the detail goes to the log, not the record');
        self::assertSame(self::NOW + 3600, self::controller(self::OWNER)->get($plan['id'])['data']['checks'][0]['next_run_at']);
    }

    public function testACheckWithoutItsPlanLeavesTheSchedule(): void
    {
        $api = self::controller(self::OWNER);
        $plan = $api->create(self::body([['check' => 'wasted_spend', 'cadence' => 'weekly']]))['data'];
        self::q('UPDATE 202_review_plan_checks SET next_run_at = ' . (self::NOW - 60)
            . ' WHERE user_id = ' . self::OWNER);
        self::q('DELETE FROM 202_review_plans WHERE plan_id = ' . $plan['id']);

        $started = time();
        self::assertSame(['ran' => 1, 'flagged' => 0, 'failed' => 0], self::runner()->due(self::NOW, time() + 5));
        self::assertLessThan(5, time() - $started, 'the run ended before its deadline');
        $sql = 'SELECT next_run_at FROM 202_review_plan_checks WHERE plan_id = ' . $plan['id'];
        self::assertNull(self::$db->query($sql)->fetch_row()[0]);
        self::assertSame(0, self::runner()->due(self::NOW, time() + 5)['ran']);
    }

    public function testAFailureThatCannotBeRecordedDoesNotStopTheHour(): void
    {
        $api = self::controller(self::OWNER);
        $first = $api->create(self::body([['check' => 'wasted_spend', 'cadence' => 'weekly']]))['data'];
        $second = $api->create(self::body([['check' => 'wasted_spend', 'cadence' => 'weekly']]))['data'];
        foreach ([[$first, 120], [$second, 60]] as [$plan, $ago]) {
            self::q('UPDATE 202_review_plan_checks SET next_run_at = ' . (self::NOW - $ago)
                . ' WHERE plan_id = ' . $plan['id']);
        }
        // The first check's read fails with the runs table gone, so its
        // failure cannot be recorded either; the second's read puts it back.
        $reader = new class (self::$db) implements ReportReader {
            private bool $broken = false;
            private bool $restored = false;

            public function __construct(private readonly \mysqli $db)
            {
            }

            private function step(): ReportReader
            {
                if (!$this->broken) {
                    $this->broken = true;
                    $this->db->query('RENAME TABLE 202_review_plan_runs TO 202_review_plan_runs_away');
                    throw new \RuntimeException('report read failed');
                }
                if (!$this->restored) {
                    $this->restored = true;
                    $this->db->query('RENAME TABLE 202_review_plan_runs_away TO 202_review_plan_runs');
                }

                return new AccountReports($this->db, 9701);
            }

            public function breakdown(array $params): array
            {
                return $this->step()->breakdown($params);
            }

            public function daypart(array $params): array
            {
                return $this->step()->daypart($params);
            }

            public function summary(array $params): array
            {
                return $this->step()->summary($params);
            }

            public function lateSales(array $params): array
            {
                return $this->step()->lateSales($params);
            }
        };
        $log = ini_set('error_log', '/dev/null');
        try {
            $tally = self::runner(static fn (int $u): ReportReader => $reader)->due(self::NOW, time() + 5);
        } finally {
            ini_set('error_log', (string) $log);
            if (self::$db->query("SHOW TABLES LIKE '202_review_plan_runs_away'")->num_rows > 0) {
                self::q('RENAME TABLE 202_review_plan_runs_away TO 202_review_plan_runs');
            }
        }
        $taken = 'the unrecorded check is not taken again';
        self::assertSame(['ran' => 2, 'flagged' => 1, 'failed' => 1], $tally, $taken);
        self::assertSame([], $api->runs($first['id'], [])['data']);
        $next = $api->get($first['id'])['data']['checks'][0]['next_run_at'];
        self::assertSame(self::NOW - 120, $next, 'still due next hour');
        self::assertCount(1, $api->runs($second['id'], [])['data']);
    }

    public function testReplacingKeepsNamedChecksAndDropsTheRest(): void
    {
        $api = self::controller(self::OWNER);
        $plan = $api->create(self::body([
            ['check' => 'wasted_spend', 'cadence' => 'weekly'],
            ['check' => 'pacing', 'cadence' => 'monthly'],
        ]))['data'];
        [$waste, $pacing] = $plan['checks'];
        self::runner()->runNow(self::OWNER, $plan['id'], null, self::NOW);
        self::assertCount(2, $api->runs($plan['id'], [])['data']);

        $updated = $api->update($plan['id'], self::body([
            ['id' => $waste['id'], 'check' => 'wasted_spend', 'cadence' => 'weekly', 'cut_multiple' => 2],
            ['check' => 'countries', 'cadence' => 'quarterly'],
        ]))['data'];
        self::assertSame([$waste['id']], array_values(array_intersect(array_column($updated['checks'], 'id'), [$waste['id'], $pacing['id']])));
        self::assertSame(2.0, $updated['checks'][0]['cut_multiple']);
        self::assertSame($waste['next_run_at'], $updated['checks'][0]['next_run_at'], 'same cadence, same schedule');
        $runs = $api->runs($plan['id'], [])['data'];
        self::assertSame([$waste['id']], array_values(array_unique(array_column($runs, 'check_id'))), 'the dropped check\'s runs went with it');

        try {
            $api->update($plan['id'], self::body([['id' => $pacing['id'], 'check' => 'pacing', 'cadence' => 'weekly']]));
            self::fail('A deleted check\'s id was taken');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('checks.0.id', $e->getFieldErrors());
        }
    }

    public function testAnotherAccountsPlanIsNotThere(): void
    {
        $plan = self::controller(self::OWNER)->create(self::body([['check' => 'wasted_spend', 'cadence' => 'weekly']]))['data'];
        $other = self::controller(self::OTHER);
        self::assertSame([], $other->list([])['data']);
        foreach ([
            static fn () => $other->get($plan['id']),
            static fn () => $other->run($plan['id'], []),
            static fn () => $other->runs($plan['id'], []),
            static fn () => $other->update($plan['id'], self::body([['check' => 'pacing', 'cadence' => 'weekly']])),
            static fn () => $other->delete($plan['id']),
            static fn () => $other->deletePreview($plan['id']),
        ] as $i => $act) {
            try {
                $act();
                self::fail('Act ' . $i . ' reached another account\'s plan');
            } catch (NotFoundException) {
            }
        }
        // A check id of the owner's sent in the other account's own plan.
        $mine = $other->create(self::body([['check' => 'pacing', 'cadence' => 'weekly']]))['data'];
        try {
            $other->update($mine['id'], self::body([['id' => $plan['checks'][0]['id'], 'check' => 'wasted_spend', 'cadence' => 'weekly']]));
            self::fail('Another account\'s check id was taken');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('checks.0.id', $e->getFieldErrors());
        }
        self::assertCount(1, self::controller(self::OWNER)->get($plan['id'])['data']['checks']);
    }

    public function testDeletingRemovesThePlanItsChecksAndRuns(): void
    {
        $api = self::controller(self::OWNER);
        $plan = $api->create(self::body([['check' => 'wasted_spend', 'cadence' => 'weekly']]))['data'];
        $api->run($plan['id'], []);
        $preview = $api->deletePreview($plan['id'])['data'];
        self::assertSame($plan['id'], $preview['record']['id']);
        self::assertSame([
            ['resource' => 'review-plan-checks', 'count' => 1],
            ['resource' => 'review-plan-runs', 'count' => 1],
        ], $preview['cascade']);
        self::assertSame($plan['id'], $api->get($plan['id'])['data']['id'], 'the preview removed nothing');
        $api->delete($plan['id']);
        foreach (['202_review_plans', '202_review_plan_checks', '202_review_plan_runs'] as $table) {
            self::assertSame('0', self::$db->query("SELECT COUNT(*) FROM $table WHERE plan_id = " . $plan['id'])->fetch_row()[0], $table);
        }
        $this->expectException(NotFoundException::class);
        $api->get($plan['id']);
    }

    public function testRequestsAreReadStrictly(): void
    {
        $api = self::controller(self::OWNER);
        foreach ([
            [static fn () => $api->create(self::body([['check' => 'pacing', 'cadence' => 'weekly']]) + ['owner' => 1]), 'owner'],
            [static fn () => $api->create(self::body([['check' => 'pacing', 'cadence' => 'weekly', 'colour' => 'red']])), 'checks.0.colour'],
            [static fn () => $api->list(['limit' => '5']), 'limit'],
            [static fn () => $api->runs(1, ['check_id' => '2x']), 'check_id'],
            [static fn () => $api->run(1, ['check_id' => '2']), 'check_id'],
            [static fn () => $api->suggest(['budget' => '12000', 'target' => '40abc']), 'target'],
            [static fn () => $api->suggest(['budget' => '12000', 'channels' => 'google,myspace']), 'channels'],
            [static fn () => $api->suggest(['target' => '40']), 'budget'],
        ] as [$act, $field]) {
            try {
                $act();
                self::fail($field . ' was taken');
            } catch (ValidationException $e) {
                self::assertArrayHasKey($field, $e->getFieldErrors(), json_encode($e->getFieldErrors()));
            }
        }
    }

    public function testASuggestionFromTheAccountsOwnDataSavesAsIs(): void
    {
        // suggest() reads the last 30 days by the clock, which the fixed days above fall out of.
        self::day(self::OWNER, 970101, 'yesterday', 100, 300.0, 2, 0.0);
        $api = self::controller(self::OWNER);
        $suggested = $api->suggest(['target' => '40', 'from_data' => '1', 'channels' => 'google'])['data'];
        self::assertNotNull($suggested['filled_from_data']);
        self::assertArrayHasKey('budget', $suggested['filled_from_data']);
        self::assertNotNull($suggested['draft']);
        $saved = $api->create($suggested['draft'])['data'];
        self::assertSame(array_column($suggested['draft']['checks'], 'check'), array_column($saved['checks'], 'check'));
    }

    public function testAnUnreadableRecordIsThatRunsAlone(): void
    {
        $api = self::controller(self::OWNER);
        $plan = $api->create(self::body([['check' => 'wasted_spend', 'cadence' => 'weekly']]))['data'];
        $api->run($plan['id'], []);
        $api->run($plan['id'], []);
        self::q("UPDATE 202_review_plan_runs SET run_result = '{not json' WHERE user_id = " . self::OWNER . ' ORDER BY run_id LIMIT 1');
        $runs = (new ReviewPlanStore(new Connection(self::$db)))->runs(self::OWNER, $plan['id'], null, 10);
        self::assertCount(2, $runs);
        self::assertSame([false, true], array_column($runs, 'result_unreadable'));
    }
}
