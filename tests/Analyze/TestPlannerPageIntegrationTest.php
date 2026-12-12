<?php

declare(strict_types=1);

namespace Tests\Analyze;

use Api\V3\Support\TestPlanParams;
use PHPUnit\Framework\TestCase;
use Prosper202\DataEngine\ClickRollupSql;
use Tests\Support\ScratchFiles;

/**
 * Analyze › Test Planner, run as the signed-in account against the scratch
 * database (tests/Setup/fixtures/page-runner.php): the figures a person
 * types, a plan read from one of their split tests, and what is refused.
 *
 * Needs a 202-config.php (connect.php exits without one) and P202_TEST_DB_*.
 *
 * @group integration
 */
final class TestPlannerPageIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;
    use \Tests\Ltv\GrantsLtvRole;

    private const OWNER = 990941;
    private const OTHER = 990942;
    private const ROLE = 990941;
    private const FIRST_CLICK = 99094101;

    private static string $sessions = '';

    /** @var list<string>|null 202_version as this class found it, put back after */
    private static ?array $versions = null;

    /** @var array<string, int> */
    private static array $ids = [];

    public static function setUpBeforeClass(): void
    {
        $root = dirname(__DIR__, 2);
        if (!is_file($root . '/202-config.php')) {
            self::markTestSkipped('No 202-config.php: connect.php would exit before any page ran.'
                . ' tests/run-integration-suites.sh writes one.');
        }
        if (!self::connectScratch()) {
            return;
        }
        require_once $root . '/202-config/version.php';
        $found = self::$db->query('SELECT version FROM 202_version');
        $rows = $found instanceof \mysqli_result ? $found->fetch_all(MYSQLI_ASSOC) : [];
        self::$versions = array_column($rows, 'version');
        self::q('DELETE FROM 202_version');
        self::row('202_version', ['version' => PROSPER202_VERSION]);
        self::cleanUp();
        self::$db->query("SET SESSION sql_mode=''");
        self::seed();
        self::$db->query(self::$strict);
        self::$sessions = sys_get_temp_dir() . '/p202-test-planner-' . getmypid();
        if (!is_dir(self::$sessions) && !mkdir(self::$sessions, 0700)) {
            throw new \RuntimeException('could not create ' . self::$sessions);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
            if (self::$versions !== null) {
                self::q('DELETE FROM 202_version');
                foreach (self::$versions as $version) {
                    self::row('202_version', ['version' => $version]);
                }
            }
            self::$db->close();
            self::$db = null;
        }
        if (self::$sessions !== '' && is_dir(self::$sessions)) {
            ScratchFiles::removeDirectory(self::$sessions, 'sess_*');
        }
    }

    protected function setUp(): void
    {
        self::requireScratch();
    }

    private static function cleanUp(): void
    {
        $users = self::OWNER . ', ' . self::OTHER;
        self::revokeLtvRole(self::OWNER, self::ROLE);
        self::q("DELETE FROM 202_user_role WHERE user_id IN ($users)");
        $range = 'BETWEEN ' . self::FIRST_CLICK . ' AND ' . (self::FIRST_CLICK + 19);
        foreach (['202_clicks', '202_clicks_tracking', '202_clicks_record', '202_dataengine'] as $table) {
            self::q("DELETE FROM $table WHERE click_id $range");
        }
        foreach (['202_landing_page_split_tests', '202_landing_pages', '202_users', '202_users_pref'] as $table) {
            self::q("DELETE FROM $table WHERE user_id IN ($users)");
        }
        self::q("DELETE FROM 202_tracking_c4 WHERE c4 IN ('tppShort', 'tppLong')");
    }

    private static function seed(): void
    {
        self::user(self::OWNER);
        self::user(self::OTHER);
        self::row('202_users_pref', ['user_id' => self::OWNER]);
        self::q("UPDATE 202_users SET install_hash = 'tpp-install', p202_customer_api_key = 'page-runner' WHERE user_id = " . self::OWNER);
        self::grantLtvRole(self::OWNER, self::ROLE);
        $page = static fn (int $user, string $name): int => self::insert("INSERT INTO 202_landing_pages SET user_id = $user,"
            . ' aff_campaign_id = 0, landing_page_nickname = ' . self::str($name) . ", landing_page_url = 'https://example.com/lp',"
            . ' landing_page_time = ' . time());
        // Weights saved before the clicks: a plan counts only clicks made
        // under the weights in force.
        $test = static fn (int $lp, int $user, int $setAt) => self::row('202_landing_page_split_tests', [
            'landing_page_id' => $lp, 'user_id' => $user, 'split_status' => 1, 'split_overwrite_c4' => 0,
            'split_variants' => '[{"name":"tppShort","weight":50},{"name":"tppLong","weight":50}]', 'split_updated_at' => $setAt,
        ]);
        self::$ids['lpOlder'] = $page(self::OWNER, 'Autumn page');
        self::$ids['lp'] = $page(self::OWNER, 'Spring sale page');
        self::$ids['lpOther'] = $page(self::OTHER, 'Not yours page');
        $test(self::$ids['lpOlder'], self::OWNER, time() - 86400 * 60);
        $test(self::$ids['lp'], self::OWNER, time() - 86400 * 30);
        $test(self::$ids['lpOther'], self::OTHER, time() - 86400);
        $short = self::insert("INSERT INTO 202_tracking_c4 SET c4 = 'tppShort'");
        $long = self::insert("INSERT INTO 202_tracking_c4 SET c4 = 'tppLong'");
        // 10 visitors on each version, 3 converting on each, over the last 10 days.
        for ($n = 0; $n < 20; $n++) {
            $lead = $n % 8 < 2 ? 1 : 0;
            $id = self::FIRST_CLICK + $n;
            self::row('202_clicks', [
                'click_id' => $id, 'user_id' => self::OWNER, 'aff_campaign_id' => 0, 'landing_page_id' => self::$ids['lp'],
                'ppc_account_id' => 0, 'click_cpc' => 0.1, 'click_payout' => 10 * $lead, 'click_lead' => $lead,
                'click_filtered' => 0, 'click_bot' => 0, 'click_alp' => 0, 'click_time' => time() - 86400 * (10 - intdiv($n, 2)),
                'rotator_id' => 0, 'rule_id' => 0,
            ]);
            self::row('202_clicks_record', ['click_id' => $id, 'click_id_public' => $id, 'click_out' => 0]);
            self::row('202_clicks_tracking', ['click_id' => $id, 'c1_id' => 0, 'c2_id' => 0, 'c3_id' => 0, 'c4_id' => $n % 2 === 0 ? $short : $long]);
        }
        self::q(ClickRollupSql::insertSelect('202_dataengine', '2c.user_id = ' . self::OWNER));
    }

    /** @param array<string, string> $get */
    private static function page(array $get = []): string
    {
        $env = [
            'P202_TEST_REPORT_USER' => (string) self::OWNER,
            'P202_TEST_SESSION_DIR' => self::$sessions,
            'P202_TEST_GET' => (string) json_encode((object) $get),
            'P202_TEST_POST' => '{}',
        ] + getenv();
        $proc = proc_open(
            [
                PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=E_ALL & ~E_DEPRECATED',
                dirname(__DIR__) . '/Setup/fixtures/page-runner.php', 'tracking202/analyze/test_planner.php',
            ],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $env
        );
        self::assertIsResource($proc);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        self::assertNotSame(2, $code, "the runner could not set up: $err");
        self::assertStringNotContainsString('Fatal error', $out . $err, $err);
        self::assertStringNotContainsString('Warning', $err, 'the page warned: ' . $err);
        self::assertStringNotContainsString('Notice', $err, 'the page noticed: ' . $err);
        self::assertStringContainsString('Test Planner', $out, 'the page rendered: ' . $err);

        return $out;
    }

    private static function text(string $html): string
    {
        return trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    /** @return array<string, string> label => value of each tile */
    private static function tiles(string $html): array
    {
        preg_match_all('~p202-tile__label">(.*?)</div>\s*<div class="p202-tile__value">(.*?)</div>~s', $html, $m);

        return array_combine(array_map([self::class, 'text'], $m[1]), array_map([self::class, 'text'], $m[2]));
    }

    public function testThePageOpensOnTheTestWhoseWeightsWereSetLast(): void
    {
        // At the 10% lift asked when none is given, 2 visitors a day cannot
        // finish within ten years: the test is selected, nothing is flashed.
        $html = self::page();
        self::assertStringContainsString('No plan yet', $html);
        self::assertStringContainsString('<option value="lp:' . self::$ids['lp'] . '" selected>Landing page: Spring sale page</option>', $html);
        self::assertStringContainsString('<option value="lp:' . self::$ids['lpOlder'] . '">Landing page: Autumn page</option>', $html);
        self::assertStringNotContainsString('Not yours page', $html);
        self::assertStringNotContainsString('p202-flash', $html);
        self::assertStringNotContainsString('name="one_sided"', $html, 'the split test results have no one-sided test');
        self::assertMatchesRegularExpression('~<details class="p202-disclosure[^"]*">~', $html, 'the advanced fields start closed');
        self::assertDoesNotMatchRegularExpression('~<details class="p202-disclosure[^"]*" open>~', $html);

        $text = self::text(self::page(['mde' => '50']));
        self::assertStringContainsString("From Spring sale page's real clicks", $text, 'a test that can be planned is planned on opening');
        self::assertStringContainsString('a rate of 30.00% (measured)', $text);

        $html = self::page(['test' => '']);
        self::assertStringContainsString('<option value="" selected>', $html, 'a person who chose to type figures is not given a test');
        self::assertStringContainsString('No plan yet', $html);
    }

    public function testFiguresTypedArePlanned(): void
    {
        $get = ['plan' => '1', 'baseline' => '3.2', 'visitors_per_day' => '4000', 'mde' => '10', 'weights' => '70,30',
            'start' => '2026-12-01', 'end' => '2026-12-29', 'cost_per_visitor' => '0.4'];
        $html = self::page($get);
        $in = TestPlanParams::read($get) + TestPlanParams::shape($get);
        $in['today'] = '2026-12-01';
        $plan = TestPlanParams::plan($in);

        $tiles = self::tiles($html);
        self::assertSame(number_format($plan['visitors_needed_per_variant']), $tiles['Visitors each version needs']);
        self::assertSame($plan['weeks'] . ' weeks', $tiles['Run it for']);
        self::assertSame(date('M j, Y', (int) strtotime($plan['planned_end'] . ' 12:00')), $tiles['Can stop on']);
        self::assertSame(number_format($plan['cost_planned'], 2), $tiles['Traffic cost']);
        self::assertStringContainsString('Ending by Tue Dec 29, 2026', self::text($html));
        self::assertStringContainsString($plan['power_check']['enough'] ? 'Enough:' : 'Not enough:', self::text($html));
        self::assertStringContainsString('value="70,30"', $html, 'what was typed is shown again');
        preg_match_all('~<tr( class="table-active")?>\s*<td>(\d+) weeks?</td>~', $html, $rows);
        self::assertSame(['1', '2', '3', '4', '6', '8'], array_slice($rows[2], 0, 6), 'a few weeks, not every one');
        self::assertLessThanOrEqual(11, count($rows[2]));
        self::assertSame([(string) $plan['weeks']], array_values(array_filter($rows[2], static fn (string $w, int $n): bool => $rows[1][$n] !== '', ARRAY_FILTER_USE_BOTH)), 'the planned week is marked');
        self::assertStringNotContainsString('p202-flash', $html);
        self::assertStringNotContainsString('So far', $html, 'a test not started has no progress');
        self::assertStringContainsString('two-sided', self::text($html));
        self::assertStringContainsString('no call before a week and 30 conversions a version', self::text($html));
        self::assertSame('sequential', $plan['settings']['rule']);

        $html = self::page(['one_sided' => '1'] + $get);
        self::assertStringContainsString('One-sided: The split test results test both directions', self::text($html), 'an old link asking one-sided is refused, not dropped');
        self::assertStringContainsString('No plan yet', $html);
    }

    public function testAPlanIsReadFromOneOfTheirTests(): void
    {
        // A lift of 50%: at 2 visitors a day, 10% would take more than ten years.
        $html = self::page(['plan' => '1', 'test' => 'lp:' . self::$ids['lp'], 'mde' => '50']);
        $text = self::text($html);
        self::assertStringContainsString("From Spring sale page's real clicks", $text);
        self::assertStringContainsString('a rate of 30.00% (measured)', $text);
        self::assertStringContainsString('split 50 / 50', $text);
        self::assertStringContainsString('So far', $text);
        self::assertStringContainsString('<option value="lp:' . self::$ids['lp'] . '" selected>', $html, 'the test asked for stays selected');
        self::assertArrayHasKey('Visitors each version needs', self::tiles($html));
        self::assertStringContainsString('At this pace, all versions will have enough visitors in', $html);
    }

    public function testWhatCannotBePlannedIsSaid(): void
    {
        foreach ([
            'a test that is not one' => [['test' => 'lp:12abc'], 'Plan from: Choose one of the listed tests'],
            "another account's test" => [['test' => 'lp:' . self::$ids['lpOther']], 'not found'],
            'a malformed rate' => [['baseline' => '3.2abc', 'visitors_per_day' => '4000'], 'Conversion rate now:'],
            'no traffic' => [['baseline' => '3.2'], 'Visitors a day: Required'],
            'a flag that is not one' => [['baseline' => '3.2', 'visitors_per_day' => '4000', 'one_sided' => 'maybe'], 'One-sided:'],
            'a version too few' => [['baseline' => '3.2', 'visitors_per_day' => '4000', 'weights' => '100'], 'Weights:'],
            'a test that cannot finish' => [
                ['baseline' => '0.01', 'mde' => '0.01', 'visitors_per_day' => '1'],
                'Plan: At this traffic the test needs more than 10 years',
            ],
        ] as $what => [$get, $said]) {
            $html = self::page(['plan' => '1'] + $get);
            self::assertStringContainsString('p202-flash', $html, $what);
            self::assertStringContainsString(strtolower($said), strtolower(self::text($html)), $what);
            self::assertStringContainsString('No plan yet', $html, "$what draws no plan");
        }
        $html = self::page(['plan' => '1', 'test' => 'lp:12abc']);
        self::assertStringContainsString('<option value="lp:12abc" selected>lp:12abc (not one of your tests)</option>', $html);
        $html = self::page(['plan' => '1', 'baseline' => '3.2', 'visitors_per_day' => '4000', 'weights' => '100']);
        self::assertMatchesRegularExpression('~<details class="p202-disclosure[^"]*" open>~', $html, 'an advanced field in error is shown');
    }
}
