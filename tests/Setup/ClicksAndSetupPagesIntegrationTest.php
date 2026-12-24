<?php

declare(strict_types=1);

namespace Tests\Setup;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\DataEngine\ClickRollupSql;
use Tests\Support\ScratchDir;

/**
 * The pages, run as a signed-in account (fixtures/page-runner.php):
 *
 * - Setup › Landing Pages saves a URL typed without its scheme with
 *   https:// and says so, lists each page with its code check, and the
 *   check's endpoint keeps what it found (a loopback URL, so the guard
 *   refuses the fetch and nothing leaves the machine);
 * - Setup › Landing Pages saves a page's split test with the page, shows
 *   it on the edit form, refuses a list it cannot store without changing
 *   the stored one, and writes none for another account's page;
 * - Visitors shows why a click was filtered, offers Not fraud on one
 *   filtered for its score, and the endpoint counts it again;
 * - Update Subids reads a payout pasted with the account currency's sign.
 *
 * @group integration
 */
final class ClicksAndSetupPagesIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 990471;
    private const OTHER = 990472;
    private const ROLE = 990471;
    private const CLICKS = [99047101, 99047102, 99047103, 99047104];

    private static string $sessions = '';
    private static int $ip = 0;

    /** @var list<string>|null */
    private static ?array $versions = null;

    /** @var list<int> */
    private static array $addedPermissions = [];

    public static function setUpBeforeClass(): void
    {
        $root = dirname(__DIR__, 2);
        if (!is_file($root . '/202-config.php')) {
            self::markTestSkipped('No 202-config.php: connect.php would exit before any page ran. tests/run-integration-suites.sh writes one.');
        }
        if (!self::connectScratch()) {
            return;
        }
        require_once $root . '/202-config/functions-ui-overview.php';
        require_once $root . '/202-config/version.php';
        $found = self::$db->query('SELECT version FROM 202_version');
        self::$versions = array_column($found instanceof \mysqli_result ? $found->fetch_all(MYSQLI_ASSOC) : [], 'version');
        self::q('DELETE FROM 202_version');
        self::q("INSERT INTO 202_version SET version = '" . PROSPER202_VERSION . "'");
        self::cleanUp();
        self::seed();
        self::$sessions = sys_get_temp_dir() . '/p202-page-runner-' . getmypid() . '-clicks-setup';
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
                    self::q('INSERT INTO 202_version SET version = ' . self::str($version));
                }
            }
        }
        ScratchDir::remove(self::$sessions);
    }

    private static function cleanUp(): void
    {
        $users = self::USER . ', ' . self::OTHER;
        $clicks = implode(',', self::CLICKS);
        foreach (['202_clicks', '202_clicks_spy', '202_clicks_advance', '202_clicks_record', '202_clicks_site', '202_dataengine',
            '202_click_latest_visits', '202_clicks_filter_reason', '202_conversion_logs'] as $table) {
            self::q("DELETE FROM $table WHERE click_id IN ($clicks)");
        }
        foreach (['202_landing_page_checks', '202_landing_page_split_tests', '202_landing_page_ai_steps', '202_text_ads', '202_landing_pages', '202_click_filter_entries', '202_click_filter_settings', '202_dirty_hours',
            '202_revenue_events', '202_aff_campaigns', '202_aff_networks', '202_user_role', '202_users_pref', '202_users'] as $table) {
            self::q("DELETE FROM $table WHERE user_id IN ($users)");
        }
        self::q('DELETE FROM 202_role_permission WHERE role_id = ' . self::ROLE);
        self::q('DELETE FROM 202_roles WHERE role_id = ' . self::ROLE);
        foreach (self::$addedPermissions as $permission) {
            self::q('DELETE FROM 202_permissions WHERE permission_id = ' . $permission);
        }
        self::$addedPermissions = [];
        if (self::$ip > 0) {
            self::q('DELETE FROM 202_ips WHERE ip_id = ' . self::$ip);
            self::$ip = 0;
        }
    }

    private static function seed(): void
    {
        $u = self::USER;
        self::user($u);
        self::user(self::OTHER);
        self::q("INSERT INTO 202_users_pref SET user_id = $u, user_account_currency = 'USD'");
        self::q("UPDATE 202_users SET p202_customer_api_key = 'page-runner' WHERE user_id = $u");
        self::q('INSERT INTO 202_roles SET role_id = ' . self::ROLE . ", role_name = 'clicks and setup test'");
        foreach (['access_to_setup_section', 'access_to_update_section', 'access_to_personal_settings'] as $name) {
            $found = self::$db->query("SELECT permission_id FROM 202_permissions WHERE permission_description = '$name'");
            $permission = $found instanceof \mysqli_result ? ($found->fetch_row()[0] ?? null) : null;
            if ($permission === null) {
                $permission = self::insert("INSERT INTO 202_permissions SET permission_description = '$name'");
                self::$addedPermissions[] = $permission;
            }
            self::q('INSERT INTO 202_role_permission SET role_id = ' . self::ROLE . ', permission_id = ' . (int) $permission);
        }
        self::q("INSERT INTO 202_user_role SET user_id = $u, role_id = " . self::ROLE);
        self::$ip = self::insert("INSERT INTO 202_ips SET ip_address = '203.0.113.71'");
    }

    /**
     * @param array<string, string> $get
     * @param array<string, string> $post
     */
    private static function page(string $page, array $get = [], array $post = []): string
    {
        self::requireScratch();
        $env = [
            'P202_TEST_REPORT_USER' => (string) self::USER,
            'P202_TEST_SESSION_DIR' => self::$sessions,
            'P202_TEST_GET' => (string) json_encode((object) $get),
            'P202_TEST_POST' => (string) json_encode((object) $post),
        ] + getenv();
        $proc = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=E_ALL & ~E_DEPRECATED', __DIR__ . '/fixtures/page-runner.php', $page],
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
        self::assertStringNotContainsString('Fatal error', $out . $err, "$page: $err");
        self::assertStringNotContainsString('Warning', $err, "$page: $err");

        return $out;
    }

    private static function one(string $sql): ?string
    {
        $result = self::$db->query($sql);
        self::assertInstanceOf(\mysqli_result::class, $result, $sql);
        $row = $result->fetch_row();

        return $row === null || $row[0] === null ? null : (string) $row[0];
    }

    public function testLandingPagesCompletesAUrlTypedWithoutItsSchemeAndListsTheCodeCheck(): void
    {
        $u = self::USER;
        self::page('tracking202/setup/landing_pages.php', [], [
            'token' => 'SESSION', 'landing_page_type' => '1', 'landing_page_nickname' => 'Spring sale',
            'landing_page_url' => ' lp.example.com/spring?c=[[c1]] ', 'leave_behind_page_url' => '',
        ]);
        self::assertSame('https://lp.example.com/spring?c=[[c1]]', self::one("SELECT landing_page_url FROM 202_landing_pages WHERE user_id = $u AND landing_page_nickname = 'Spring sale'"));
        $said = self::page('tracking202/setup/landing_pages.php', ['added' => '1', 'https' => '1']);
        self::assertStringContainsString('so it was saved with https://', $said);

        // A URL that is no bare host is still refused, and nothing is saved.
        $refused = self::page('tracking202/setup/landing_pages.php', [], [
            'token' => 'SESSION', 'landing_page_type' => '1', 'landing_page_nickname' => 'Summer sale', 'landing_page_url' => 'ftp://lp.example.com/x',
        ]);
        self::assertStringContainsString('must start with http:// or https://', $refused);
        self::assertSame('0', self::one("SELECT COUNT(*) FROM 202_landing_pages WHERE user_id = $u AND landing_page_nickname = 'Summer sale'"));

        // An edit rewrites the page it names, keeps its public id, and leaves the others.
        $springId = (int) self::one("SELECT landing_page_id FROM 202_landing_pages WHERE user_id = $u AND landing_page_nickname = 'Spring sale'");
        $publicId = self::one("SELECT landing_page_id_public FROM 202_landing_pages WHERE landing_page_id = $springId");
        self::assertMatchesRegularExpression('/^[1-9]' . $springId . '[1-9]$/', (string) $publicId, 'a new page gets its public id');
        $others = self::insert('INSERT INTO 202_landing_pages SET user_id = ' . self::OTHER . ", aff_campaign_id = 0, landing_page_nickname = 'Not mine',"
            . " landing_page_url = 'https://store.example.net/', landing_page_id_public = 7125, landing_page_time = 0, landing_page_type = 1");
        self::page('tracking202/setup/landing_pages.php', ['edit_landing_page_id' => (string) $springId], [
            'token' => 'SESSION', 'landing_page_id' => (string) $springId, 'landing_page_type' => '1', 'landing_page_nickname' => "Spring's sale",
            'landing_page_url' => 'https://lp.example.com/spring?c=[[c1]]',
        ]);
        self::assertSame("Spring's sale", self::one("SELECT landing_page_nickname FROM 202_landing_pages WHERE landing_page_id = $springId"));
        self::assertSame($publicId, self::one("SELECT landing_page_id_public FROM 202_landing_pages WHERE landing_page_id = $springId"));
        self::assertSame('1', self::one("SELECT COUNT(*) FROM 202_landing_pages WHERE user_id = $u"));
        foreach ([(string) $others, $springId . 'abc'] as $named) {
            self::page('tracking202/setup/landing_pages.php', ['edit_landing_page_id' => $named], [
                'token' => 'SESSION', 'landing_page_id' => $named, 'landing_page_type' => '1', 'landing_page_nickname' => 'Taken',
                'landing_page_url' => 'https://lp.example.com/taken',
            ]);
        }
        self::assertSame('Not mine', self::one("SELECT landing_page_nickname FROM 202_landing_pages WHERE landing_page_id = $others"), 'another account\'s page is not rewritten');
        self::assertSame('0', self::one("SELECT COUNT(*) FROM 202_landing_pages WHERE landing_page_nickname = 'Taken'"), 'and "12abc" names no page');
        self::q("UPDATE 202_landing_pages SET landing_page_nickname = 'Spring sale' WHERE landing_page_id = $springId");
        self::q("DELETE FROM 202_landing_pages WHERE landing_page_id = $others");

        // A simple page is saved with its campaign; a campaign id that is no id is refused.
        $network = self::insert("INSERT INTO 202_aff_networks SET user_id = $u, aff_network_name = 'Store', aff_network_time = 0");
        $campaign = self::insert("INSERT INTO 202_aff_campaigns SET user_id = $u, aff_network_id = $network, aff_campaign_name = 'Autumn sale',"
            . " aff_campaign_url = 'https://shop.example.com', aff_campaign_payout = 3, aff_campaign_foreign_payout = 0, aff_campaign_time = 0");
        self::page('tracking202/setup/landing_pages.php', [], [
            'token' => 'SESSION', 'landing_page_type' => '0', 'aff_campaign_id' => (string) $campaign, 'landing_page_nickname' => 'Autumn page',
            'landing_page_url' => 'https://lp.example.com/autumn',
        ]);
        self::assertSame((string) $campaign, self::one("SELECT aff_campaign_id FROM 202_landing_pages WHERE user_id = $u AND landing_page_nickname = 'Autumn page'"));
        self::page('tracking202/setup/landing_pages.php', [], [
            'token' => 'SESSION', 'landing_page_type' => '0', 'aff_campaign_id' => $campaign . 'abc', 'landing_page_nickname' => 'Autumn page 2',
            'landing_page_url' => 'https://lp.example.com/autumn2',
        ]);
        self::assertSame('0', self::one("SELECT COUNT(*) FROM 202_landing_pages WHERE landing_page_nickname = 'Autumn page 2'"));
        self::q("DELETE FROM 202_landing_pages WHERE user_id = $u AND landing_page_nickname = 'Autumn page'");

        // The list: a page with no answer asks for one; a page with one shows it.
        $loopback = self::insert("INSERT INTO 202_landing_pages SET user_id = $u, aff_campaign_id = 0, landing_page_nickname = 'Local page',"
            . " landing_page_url = 'http://127.0.0.1:9/lp', landing_page_id_public = 7123, landing_page_time = 0, landing_page_type = 1");
        $spring = (int) self::one("SELECT landing_page_id FROM 202_landing_pages WHERE user_id = $u AND landing_page_nickname = 'Spring sale'");
        self::q("INSERT INTO 202_landing_page_checks SET landing_page_id = $spring, user_id = $u, checked_url = 'https://lp.example.com/spring?c=[[c1]]',"
            . " check_status = 'absent', check_message = 'The code was not found. Paste the code above right above </body>.', checked_at = 1");
        $list = self::page('tracking202/setup/landing_pages.php');
        self::assertStringContainsString('class="p202-pill p202-pill--bad" data-p202-lp-check-pill="' . $spring . '" title="The code was not found. Paste the code from Get LP Code', $list);
        self::assertStringContainsString('class="p202-pill" data-p202-lp-check-pill="' . $loopback . '" data-p202-lp-check-due', $list);
        self::assertStringContainsString('data-p202-lp-check-now="' . $loopback . '"', $list);
        self::assertStringContainsString('data-p202-lp-check-url="', $list);

        // The pill's endpoint: the guard refuses a loopback page, and the answer is kept.
        $pill = self::page('tracking202/ajax/check_landing_code.php', [], ['token' => 'SESSION', 'landing_page_id' => (string) $loopback, 'as' => 'pill']);
        self::assertStringContainsString('data-p202-lp-check-pill="' . $loopback . '"', $pill);
        self::assertStringContainsString('>Could not be checked</span>', $pill);
        self::assertStringContainsString('loopback address', $pill);
        self::assertStringNotContainsString('data-p202-lp-check-due', $pill);
        self::assertSame('error', self::one("SELECT check_status FROM 202_landing_page_checks WHERE landing_page_id = $loopback AND user_id = $u"));
        self::assertStringNotContainsString('data-p202-lp-check-due', self::page('tracking202/setup/landing_pages.php'), 'nothing is left to ask for');

        // Another account's page is not checked, and a request without the token is refused.
        $theirs = self::insert('INSERT INTO 202_landing_pages SET user_id = ' . self::OTHER . ", aff_campaign_id = 0, landing_page_nickname = 'Theirs',"
            . " landing_page_url = 'http://127.0.0.1:9/theirs', landing_page_id_public = 7124, landing_page_time = 0, landing_page_type = 1");
        $notMine = self::page('tracking202/ajax/check_landing_code.php', [], ['token' => 'SESSION', 'landing_page_id' => (string) $theirs, 'as' => 'pill']);
        self::assertStringContainsString('>Not checked yet</span>', $notMine);
        self::assertStringNotContainsString('data-p202-lp-check-due', $notMine);
        self::assertStringContainsString('Invalid token', self::page('tracking202/ajax/check_landing_code.php', [], ['token' => 'wrong', 'landing_page_id' => (string) $loopback]));
        self::assertSame('0', self::one("SELECT COUNT(*) FROM 202_landing_page_checks WHERE landing_page_id = $theirs"));
    }

    public function testLandingPagesSavesAPagesSplitTestWithIt(): void
    {
        $u = self::USER;
        $lp = 'tracking202/setup/landing_pages.php';
        $page = ['token' => 'SESSION', 'landing_page_type' => '1'];
        $page['landing_page_url'] = 'https://lp.example.com/split';
        $ab = "$u|1|0|" . '[{"name":"headline-a","weight":30},{"name":"headline-b","weight":70}]';
        self::page($lp, [], $page + [
            'landing_page_nickname' => 'Split page', 'split_status' => '1', 'split_overwrite_c4' => '0',
            'split_variants' => "headline-a 30\r\nheadline-b 70",
        ]);
        $id = (int) self::one("SELECT landing_page_id FROM 202_landing_pages WHERE user_id = $u"
            . " AND landing_page_nickname = 'Split page'");
        self::assertGreaterThan(0, $id, 'the page was saved');
        $edit = ['edit_landing_page_id' => (string) $id];
        $stored = "SELECT CONCAT_WS('|', user_id, split_status, split_overwrite_c4, split_variants)"
            . " FROM 202_landing_page_split_tests WHERE landing_page_id = $id";
        self::assertSame($ab, self::one($stored));

        // The edit form shows it, open.
        $form = self::page($lp, $edit);
        $opened = '~<details class="p202-disclosure mb-3" open>\s*<summary>Split test~';
        self::assertMatchesRegularExpression($opened, $form);
        self::assertStringContainsString(">headline-a 30\nheadline-b 70</textarea>", $form);
        self::assertMatchesRegularExpression('~id="split_status" name="split_status" value="1" checked>~', $form);
        self::assertMatchesRegularExpression('~id="split_overwrite_c4" name="split_overwrite_c4" value="1">~', $form);
        // What the test has found shows above the form. headline-b leads by far, but with an hour of clicks
        // and 16 conversions the call is held: no chance shows in the table, and the footnote says when one will.
        $c4 = [];
        foreach (['headline-a', 'headline-b'] as $variant) {
            $c4[] = self::insert('INSERT INTO 202_tracking_c4 SET c4 = ' . "'$variant'");
        }
        for ($n = 0; $n < 40; $n++) {
            $lead = $n % 20 < ($n < 20 ? 1 : 15) ? 1 : 0;
            self::q('INSERT INTO 202_dataengine SET user_id = ' . $u . ', click_id = ' . (99047200 + $n)
                . ', click_time = ' . (time() - 3600) . ", ppc_account_id = 0, landing_page_id = $id"
                . ', c4_id = ' . $c4[intdiv($n, 20)]
                . ", clicks = 1, click_lead = $lead, leads = $lead, payout = 0");
        }
        // The clicks came after the variants were set, which is where the results are counted from.
        self::q('UPDATE 202_landing_page_split_tests SET split_updated_at = ' . (time() - 7200)
            . " WHERE landing_page_id = $id");
        $named = "permission_description = 'access_to_campaign_data'";
        $found = self::$db->query("SELECT permission_id FROM 202_permissions WHERE $named");
        $figures = $found instanceof \mysqli_result ? ($found->fetch_row()[0] ?? null) : null;
        if ($figures === null) {
            $figures = self::insert("INSERT INTO 202_permissions SET $named");
            self::$addedPermissions[] = $figures;
        }
        $grant = 'role_id = ' . self::ROLE . ', permission_id = ' . (int) $figures;
        self::q("INSERT INTO 202_role_permission SET $grant");
        $form = self::page($lp, $edit);
        self::q('DELETE FROM 202_role_permission WHERE ' . str_replace(', ', ' AND ', $grant));
        self::q('DELETE FROM 202_dataengine WHERE click_id BETWEEN 99047200 AND 99047239');
        self::q('DELETE FROM 202_tracking_c4 WHERE c4_id IN (' . implode(', ', $c4) . ')');
        $verdict = '~<strong>Split test:</strong> Too early to call: headline-b is ahead so far\. [^<]*'
            . '<a href="#split-results">See the variants</a></p>\s*<details class="p202-disclosure mb-3" open>~';
        self::assertMatchesRegularExpression($verdict, $form);
        self::assertStringContainsString('Chances show once the test has run a week', $form);
        self::assertStringNotContainsString('chance it converts best', $form, 'a held call quotes no chance');
        self::assertMatchesRegularExpression('~<td>headline-b</td>\s*<td class="num"><span class="text-body-secondary">not known</span></td>'
            . '\s*<td class="num">70</td>\s*<td class="num">20</td>'
            . '\s*<td class="num">15</td>\s*<td class="num">75.00%</td>'
            . '\s*<td class="num">–</td>\s*<td class="num">–</td>~', $form);

        // A list that cannot be stored is refused under its field; the page and its test stay as they were.
        $refused = self::page($lp, $edit, $page + [
            'landing_page_id' => (string) $id, 'landing_page_nickname' => 'Split page renamed',
            'split_status' => '1', 'split_variants' => 'only-one 5',
        ]);
        self::assertStringContainsString('A split test that is on needs at least two variants.', $refused);
        self::assertStringContainsString('>only-one 5</textarea>', $refused, 'the lines are shown as typed');
        $name = "SELECT landing_page_nickname FROM 202_landing_pages WHERE landing_page_id = $id";
        self::assertSame('Split page', self::one($name));
        self::assertSame($ab, self::one($stored));

        // Turned off and emptied, the row says so.
        self::page($lp, $edit, $page + [
            'landing_page_id' => (string) $id, 'landing_page_nickname' => 'Split page',
            'split_status' => '0', 'split_overwrite_c4' => '0', 'split_variants' => '',
        ]);
        self::assertSame("$u|0|0|[]", self::one($stored));

        // Another account's page, named by id, gets no test.
        $others = self::insert('INSERT INTO 202_landing_pages SET user_id = ' . self::OTHER . ', aff_campaign_id = 0,'
            . " landing_page_nickname = 'Not mine', landing_page_url = 'https://store.example.net/',"
            . ' landing_page_id_public = 7126, landing_page_time = 0, landing_page_type = 1');
        self::page($lp, ['edit_landing_page_id' => (string) $others], $page + [
            'landing_page_id' => (string) $others, 'landing_page_nickname' => 'Taken',
            'split_status' => '1', 'split_variants' => "a 1\nb 1",
        ]);
        $noTest = "SELECT COUNT(*) FROM 202_landing_page_split_tests WHERE landing_page_id = $others";
        self::assertSame('0', self::one($noTest));
        self::q("DELETE FROM 202_landing_page_split_tests WHERE landing_page_id = $id");
        self::q("DELETE FROM 202_landing_pages WHERE landing_page_id IN ($id, $others)");
    }

    public function testLandingPagesSavesAPagesStepForAiAdVisitorsWithIt(): void
    {
        $u = self::USER;
        $lp = 'tracking202/setup/landing_pages.php';
        $page = ['token' => 'SESSION', 'landing_page_type' => '1', 'landing_page_url' => 'https://lp.example.com/ai'];
        $step = [
            'ai_step_status' => '1', 'ai_step_question_1' => 'What for? <b>', 'ai_step_answers_1' => "A gift\r\nMe",
            'ai_step_variable_1' => 'c2', 'ai_step_question_2' => '', 'ai_step_answers_2' => '', 'ai_step_variable_2' => 'c1',
            'ai_step_thanks' => 'Thanks', 'ai_step_themes' => 'gifts: Gifts by Friday',
        ];
        self::page($lp, [], $page + $step + ['landing_page_nickname' => 'AI page']);
        $id = (int) self::one("SELECT landing_page_id FROM 202_landing_pages WHERE user_id = $u AND landing_page_nickname = 'AI page'");
        self::assertGreaterThan(0, $id, 'the page was saved');
        $stored = "SELECT CONCAT_WS('|', user_id, ai_step_status, ai_step_config) FROM 202_landing_page_ai_steps WHERE landing_page_id = $id";
        $kept = "$u|1|" . '{"questions":[{"ask":"What for? <b>","answers":["A gift","Me"],"variable":"c2"}],"thanks":"Thanks",'
            . '"themes":[{"theme":"gifts","part":"","text":"Gifts by Friday"}]}';
        self::assertSame($kept, self::one($stored));

        // The edit form shows it, open, with the second question closed and offering a free variable; a copy starts with it.
        $edit = ['edit_landing_page_id' => (string) $id];
        foreach ([$edit, ['copy_landing_page_id' => (string) $id]] as $get) {
            $form = self::page($lp, $get);
            self::assertMatchesRegularExpression('~<details class="p202-disclosure mb-3" open>\s*<summary>ChatGPT and AI ad visitors~', $form);
            self::assertMatchesRegularExpression('~<details class="p202-disclosure mb-3">\s*<summary>Question 2~', $form);
            self::assertStringContainsString('value="What for? &lt;b&gt;"', $form);
            self::assertStringContainsString(">A gift\nMe</textarea>", $form);
            self::assertStringContainsString('>gifts: Gifts by Friday</textarea>', $form);
            foreach (['1' => 'c2', '2' => 'c1', '3' => 'c3'] as $n => $variable) {
                self::assertSame(1, preg_match('~ name="ai_step_variable_' . $n . '">(.*?)</select>~s', $form, $select));
                self::assertSame(1, preg_match_all('~<option value="(c\d)" selected>~', $select[1], $chosen), 'question ' . $n);
                self::assertSame($variable, $chosen[1][0]);
            }
        }

        // Refused under its field, as typed; the page and its step stay as they were.
        $refused = self::page($lp, $edit, ['ai_step_answers_1' => 'Only <one>'] + $page + $step + [
            'landing_page_id' => (string) $id, 'landing_page_nickname' => 'AI page renamed',
        ]);
        self::assertStringContainsString('A question needs 2 to 6 answers.', $refused);
        self::assertStringContainsString('>Only &lt;one&gt;</textarea>', $refused);
        // With the split test on, its C4 is taken.
        $refused = self::page($lp, $edit, ['ai_step_variable_1' => 'c4'] + $page + $step + [
            'landing_page_id' => (string) $id, 'landing_page_nickname' => 'AI page', 'split_status' => '1', 'split_variants' => "a 1\nb 1",
        ]);
        self::assertStringContainsString('split test records its variant in C4', $refused);
        self::assertSame($kept, self::one($stored));
        // An edit that is saved changes the one row.
        self::page($lp, $edit, ['ai_step_status' => '0', 'ai_step_themes' => ''] + $page + $step + [
            'landing_page_id' => (string) $id, 'landing_page_nickname' => 'AI page',
        ]);
        self::assertSame("$u|0|" . '{"questions":[{"ask":"What for? <b>","answers":["A gift","Me"],"variable":"c2"}],"thanks":"Thanks","themes":[]}', self::one($stored));
        self::assertSame('AI page', self::one("SELECT landing_page_nickname FROM 202_landing_pages WHERE landing_page_id = $id"));

        // Another account's page, named by id, gets no step.
        $others = self::insert('INSERT INTO 202_landing_pages SET user_id = ' . self::OTHER . ', aff_campaign_id = 0,'
            . " landing_page_nickname = 'Not mine', landing_page_url = 'https://store.example.net/',"
            . ' landing_page_id_public = 7127, landing_page_time = 0, landing_page_type = 1');
        self::page($lp, ['edit_landing_page_id' => (string) $others], $page + $step + [
            'landing_page_id' => (string) $others, 'landing_page_nickname' => 'Taken',
        ]);
        self::assertSame('0', self::one("SELECT COUNT(*) FROM 202_landing_page_ai_steps WHERE landing_page_id = $others"));
        self::q("DELETE FROM 202_landing_page_ai_steps WHERE landing_page_id = $id");
        self::q("DELETE FROM 202_landing_pages WHERE landing_page_id IN ($id, $others)");
    }

    /**
     * The page's price test, read by this role (no access to campaign data):
     * no buyer count, and nothing read from the counts until the prices have
     * 30 buyers each between them; from there, figures rounded to what the
     * role needs (PriceTestsController::asSeenBy()).
     */
    public function testAPriceTestWithNoStatedPricesShowsOnlyObservedPrices(): void
    {
        $u = self::USER;
        $lp = self::insert("INSERT INTO 202_landing_pages SET user_id = $u, aff_campaign_id = 0,"
            . " landing_page_nickname = 'Price page', landing_page_url = 'https://lp.example.com/price',"
            . ' landing_page_id_public = 7127, landing_page_time = 0, landing_page_type = 1');
        self::row('202_landing_page_split_tests', [
            'landing_page_id' => $lp, 'user_id' => $u, 'split_status' => 1, 'split_overwrite_c4' => 0,
            'split_variants' => '[{"name":"pgCheap","weight":50},{"name":"pgDear","weight":50}]', 'split_updated_at' => time() - 86400 * 30,
        ]);
        $c4 = [];
        foreach (['pgCheap', 'pgDear'] as $name) {
            $c4[$name] = self::insert('INSERT INTO 202_tracking_c4 SET c4 = ' . self::str($name));
        }
        $first = 99047200;
        $n = 0;
        $clicks = static function (string $name, int $visitors, int $buyers, float $price) use ($u, $lp, $c4, $first, &$n): void {
            $at = time() - 3600;
            for ($k = 0; $k < $visitors; $k++) {
                $n++;
                $sale = $k < $buyers;
                self::row('202_dataengine', [
                    'user_id' => $u, 'click_id' => $first + $n, 'click_time' => $at, 'ppc_account_id' => 0,
                    'landing_page_id' => $lp, 'c4_id' => $c4[$name], 'click_lead' => $sale ? 1 : 0, 'click_filtered' => 0,
                    'click_bot' => 0, 'clicks' => 1, 'click_out' => 1, 'leads' => $sale ? 1 : 0, 'payout' => 0,
                    'income' => $sale ? $price : 0, 'cost' => 0,
                ]);
                if ($sale) {
                    self::row('202_conversion_logs', [
                        'click_id' => $first + $n, 'user_id' => $u, 'campaign_id' => 0,
                        'click_payout' => $price, 'click_time' => $at, 'conv_time' => $at,
                        'time_difference' => '', 'pixel_type' => 0, 'user_agent' => '',
                        'dedupe_key' => "setup-price:$n", 'currency' => 'USD',
                    ]);
                }
            }
        };
        $lpPage = 'tracking202/setup/landing_pages.php';
        $edit = ['edit_landing_page_id' => (string) $lp];
        try {
            $clicks('pgCheap', 300, 9, 29.0);
            $clicks('pgDear', 310, 3, 49.0);
            self::assertOnlyObservedPrices(self::page($lpPage, $edit));

            $clicks('pgCheap', 1700, 51, 29.0);
            $clicks('pgDear', 1690, 40, 49.0);
            self::assertOnlyObservedPrices(self::page($lpPage, $edit));
            self::q("UPDATE 202_users_pref SET user_account_currency = 'EUR' WHERE user_id = $u");
            $unverified = self::page($lpPage, $edit);
            self::assertStringContainsString('Sale or refund amounts could not be verified', $unverified);
            self::assertStringContainsString('pgCheap', $unverified, 'conversion results remain visible');
            self::assertStringNotContainsString('id="price-results"', $unverified);
            self::assertStringNotContainsString('>Which price wins</h3>', $unverified);
        } finally {
            self::q("UPDATE 202_users_pref SET user_account_currency = 'USD' WHERE user_id = $u");
            self::q("DELETE FROM 202_conversion_logs WHERE user_id = $u AND click_id BETWEEN $first AND " . ($first + $n));
            self::q("DELETE FROM 202_dataengine WHERE click_id BETWEEN $first AND " . ($first + $n));
            self::q("DELETE FROM 202_landing_page_split_tests WHERE landing_page_id = $lp");
            self::q("DELETE FROM 202_landing_pages WHERE landing_page_id = $lp");
            self::q('DELETE FROM 202_tracking_c4 WHERE c4_id IN (' . implode(', ', $c4) . ')');
        }
    }

    private static function assertOnlyObservedPrices(string $page): void
    {
        self::assertSame(1, preg_match('~id="price-results">Observed average sale prices</h3>\s*<ul[^>]*>(.*?)</ul>~s', $page, $matches));
        self::assertMatchesRegularExpression('~<li>pgCheap: [^<]*29(?:\.00)?</li>~', $matches[1]);
        self::assertMatchesRegularExpression('~<li>pgDear: [^<]*49(?:\.00)?</li>~', $matches[1]);
        self::assertStringNotContainsString('>Which price wins</h3>', $page);
        self::assertStringNotContainsString('aria-describedby="price-results"', $page);
        self::assertStringContainsString('To compare fixed prices, use', $page);
    }

    /**
     * An advanced page is not made simple while text ads of type 1 or
     * trackers name it: Get Links offers those ads only on an advanced page,
     * and the trackers' links were built for one, so the save left them
     * offered nowhere. Once none names it, the change saves; a simple page
     * with such an ad stored before #260 still saves as it is.
     */
    public function testAnAdvancedPageWhoseLinksOfferTextAdsIsNotMadeSimple(): void
    {
        $u = self::USER;
        $network = self::insert("INSERT INTO 202_aff_networks SET user_id = $u, aff_network_name = 'Ads store', aff_network_time = 0");
        $campaign = self::insert("INSERT INTO 202_aff_campaigns SET user_id = $u, aff_network_id = $network, aff_campaign_name = 'Ads offer',"
            . " aff_campaign_url = 'https://shop.example.com', aff_campaign_payout = 3, aff_campaign_foreign_payout = 0, aff_campaign_time = 0");
        $page = self::insert("INSERT INTO 202_landing_pages SET user_id = $u, aff_campaign_id = 0, landing_page_nickname = 'Ads page',"
            . " landing_page_url = 'https://lp.example.com/ads', landing_page_id_public = 7131, landing_page_time = 0, landing_page_type = 1");
        $ad = static fn (string $name, int $type, int $deleted = 0, int $user = self::USER): int => self::insert("INSERT INTO 202_text_ads SET user_id = $user,"
            . " aff_campaign_id = 0, landing_page_id = $page, text_ad_type = $type, text_ad_name = '$name', text_ad_headline = 'h',"
            . " text_ad_description = 'd', text_ad_display_url = 'x', text_ad_deleted = $deleted, text_ad_time = 0");
        $first = $ad('Spring <b>banner</b>', 1);
        $ad('Removed banner', 1, 1);
        $ad('Campaign banner', 0);
        $ad('Their banner', 1, 0, self::OTHER);
        $makeSimple = static fn (string $nickname = 'Ads page'): string => self::page('tracking202/setup/landing_pages.php', ['edit_landing_page_id' => (string) $page], [
            'token' => 'SESSION', 'landing_page_id' => (string) $page, 'landing_page_type' => '0', 'aff_campaign_id' => (string) $campaign,
            'landing_page_nickname' => $nickname, 'landing_page_url' => 'https://lp.example.com/ads',
        ]);

        // The other tests count this account's pages, and the order is random.
        try {
            $refused = $makeSimple();
            self::assertStringContainsString('This advanced page&#039;s links offer 1 text ad (&quot;Spring &lt;b&gt;banner&lt;/b&gt;&quot;), and a simple page offers none', $refused);
            self::assertStringContainsString('Nothing was saved.', $refused);
            $type = self::one("SELECT landing_page_type FROM 202_landing_pages WHERE landing_page_id = $page");
            self::assertSame('1', $type, 'the refused save changed the type');
            self::assertSame('0', self::one("SELECT aff_campaign_id FROM 202_landing_pages WHERE landing_page_id = $page"));

            // Saved as advanced, the page's other fields still save.
            self::page('tracking202/setup/landing_pages.php', ['edit_landing_page_id' => (string) $page], [
                'token' => 'SESSION', 'landing_page_id' => (string) $page, 'landing_page_type' => '1', 'landing_page_nickname' => 'Ads page 2',
                'landing_page_url' => 'https://lp.example.com/ads',
            ]);
            self::assertSame('Ads page 2', self::one("SELECT landing_page_nickname FROM 202_landing_pages WHERE landing_page_id = $page"));

            // Trackers built on it hold it too (H5TL), beside the ad and alone; another account's do not.
            $tracker = static fn (int $user): int => self::insert("INSERT INTO 202_trackers SET user_id = $user,"
                . ' tracker_id_public = ' . random_int(100000000, 999999999) . ", aff_campaign_id = 0, text_ad_id = 0,"
                . " ppc_account_id = 0, landing_page_id = $page, rotator_id = 0, click_cloaking = 0, tracker_time = 0");
            $mine = $tracker($u);
            $tracker(self::OTHER);
            self::assertStringContainsString('so it would be offered nowhere. It is also used by 1 tracker'
                . " (tracker $mine), built for an advanced page, so making it simple would leave its link"
                . ' pointing at a page that no longer takes advanced traffic. In Text Ads, point the ad at'
                . ' another advanced page or at a campaign, and in Get Links, delete the tracker or build it'
                . ' on another page, then make this page simple.', $makeSimple());

            // Once the ad is a campaign's, the tracker alone still holds it.
            self::q("UPDATE 202_text_ads SET text_ad_type = 0, aff_campaign_id = $campaign WHERE text_ad_id = $first");
            $trackerOnly = $makeSimple();
            self::assertStringContainsString(
                "This advanced page is used by 1 tracker (tracker $mine), built for an advanced page",
                $trackerOnly
            );
            self::assertStringContainsString(
                'In Get Links, delete the tracker or build it on another page, then make this page simple.',
                $trackerOnly
            );
            self::assertStringNotContainsString('a simple page offers none', $trackerOnly);
            $type = self::one("SELECT landing_page_type FROM 202_landing_pages WHERE landing_page_id = $page");
            self::assertSame('1', $type, 'the refused save changed the type');

            // Once no tracker of the account's names it, the page is made simple.
            self::q("DELETE FROM 202_trackers WHERE tracker_id = $mine");
            $makeSimple();
            self::assertSame(['0', (string) $campaign], [
                self::one("SELECT landing_page_type FROM 202_landing_pages WHERE landing_page_id = $page"),
                self::one("SELECT aff_campaign_id FROM 202_landing_pages WHERE landing_page_id = $page"),
            ]);

            // A simple page an ad of type 1 already names saves as it is.
            self::q("UPDATE 202_text_ads SET text_ad_type = 1 WHERE text_ad_id = $first");
            $makeSimple('Ads page 3');
            self::assertSame('Ads page 3', self::one("SELECT landing_page_nickname FROM 202_landing_pages WHERE landing_page_id = $page"));
        } finally {
            self::q("DELETE FROM 202_trackers WHERE landing_page_id = $page");
            self::q("DELETE FROM 202_text_ads WHERE landing_page_id = $page");
            self::q("DELETE FROM 202_landing_pages WHERE landing_page_id = $page");
            self::q("DELETE FROM 202_aff_campaigns WHERE aff_campaign_id = $campaign");
            self::q("DELETE FROM 202_aff_networks WHERE aff_network_id = $network");
        }
    }

    public function testAnAdvancedPageItsAdsOrTrackersNameIsNotRemoved(): void
    {
        $u = self::USER;
        $page = self::insert("INSERT INTO 202_landing_pages SET user_id = $u, aff_campaign_id = 0,"
            . " landing_page_nickname = 'Held page', landing_page_url = 'https://lp.example.com/held',"
            . ' landing_page_id_public = 7132, landing_page_time = 0, landing_page_type = 1');
        $ad = self::insert("INSERT INTO 202_text_ads SET user_id = $u, aff_campaign_id = 0, landing_page_id = $page,"
            . " text_ad_type = 1, text_ad_name = 'Held <i>ad</i>', text_ad_headline = 'h', text_ad_description = 'd',"
            . " text_ad_display_url = 'x', text_ad_time = 0");
        $tracker = self::insert("INSERT INTO 202_trackers SET user_id = $u, tracker_id_public = 7132001,"
            . " aff_campaign_id = 0, text_ad_id = 0, ppc_account_id = 0, landing_page_id = $page, rotator_id = 0,"
            . ' click_cloaking = 0, tracker_time = 0');
        $name = "permission_description = 'remove_landing_page'";
        $permission = self::one("SELECT permission_id FROM 202_permissions WHERE $name");
        if ($permission === null) {
            $permission = (string) self::insert("INSERT INTO 202_permissions SET $name");
            self::$addedPermissions[] = (int) $permission;
        }
        $grant = 'role_id = ' . self::ROLE . ', permission_id = ' . (int) $permission;
        self::q("INSERT INTO 202_role_permission SET $grant");
        $remove = static fn (): string => self::page('tracking202/setup/landing_pages.php', [
            'delete_landing_page_id' => (string) $page, 'delete_landing_page_name' => 'Held page',
            'token' => 'p202pagerunnertoken',
        ]);
        $deleted = static fn (): ?string => self::one(
            "SELECT landing_page_deleted FROM 202_landing_pages WHERE landing_page_id = $page"
        );

        try {
            $refused = $remove();
            self::assertStringContainsString(
                'This advanced page is still used by 1 text ad'
                . ' (&quot;Held &lt;i&gt;ad&lt;/i&gt;&quot;) and 1 tracker (tracker ' . $tracker . '),'
                . ' so it was not removed: removing it would leave their links pointing at a page that is gone.',
                $refused
            );
            self::assertStringContainsString('In Text Ads, point each ad at another advanced page or at a campaign.'
                . ' In Get Links, delete each tracker or build it on another page. Then remove this page.', $refused);
            self::assertSame('0', $deleted(), 'the refused delete removed the page');

            self::q("DELETE FROM 202_text_ads WHERE text_ad_id = $ad");
            $refused = $remove();
            self::assertStringContainsString("This advanced page is still used by 1 tracker (tracker $tracker),"
                . ' so it was not removed: removing it would leave that link pointing', $refused);
            self::assertStringNotContainsString('In Text Ads', $refused);
            self::assertSame('0', $deleted());

            self::q("DELETE FROM 202_trackers WHERE tracker_id = $tracker");
            $removed = $remove();
            self::assertStringNotContainsString('so it was not removed', $removed);
            self::assertSame('1', $deleted());
        } finally {
            self::q('DELETE FROM 202_role_permission WHERE ' . str_replace(', ', ' AND ', $grant));
            self::q("DELETE FROM 202_trackers WHERE landing_page_id = $page");
            self::q("DELETE FROM 202_text_ads WHERE landing_page_id = $page");
            self::q("DELETE FROM 202_landing_pages WHERE landing_page_id = $page");
        }
    }

    public function testVisitorsSaysWhyAClickWasFilteredAndNotFraudCountsItAgain(): void
    {
        $u = self::USER;
        [$scored, $sameAddress, $ruled, $real] = self::CLICKS;
        // Visitors lists today in the account's zone (UTC here) and Spy the last 24 hours:
        // ten minutes ago is yesterday for the first ten minutes after midnight.
        $now = time();
        $time = max($now - 600, (new \DateTimeImmutable('@' . $now))->setTime(0, 0, 0)->getTimestamp());
        foreach (self::CLICKS as $click) {
            $filtered = $click === $real ? 0 : 1;
            foreach (['202_clicks', '202_clicks_spy'] as $table) {
                self::q("INSERT INTO $table SET click_id = $click, user_id = $u, aff_campaign_id = 0, landing_page_id = 0, ppc_account_id = 0,"
                    . " click_cpc = 0, click_payout = 0, click_lead = 0, click_filtered = $filtered, click_bot = 0, click_alp = 0, click_time = $time");
            }
            self::q("INSERT INTO 202_clicks_advance SET click_id = $click, text_ad_id = 0, keyword_id = 0, ip_id = " . self::$ip
                . ', country_id = 0, region_id = 0, city_id = 0, platform_id = 0, browser_id = 0, device_id = 0, isp_id = 0');
            ClickRollupSql::rollUpClick(new Connection(self::$db), $click);
        }
        self::q("INSERT INTO 202_clicks_filter_reason (click_id, filter_reason, entry_id) VALUES ($scored, 'fraud_score', 0), ($sameAddress, 'fraud_score', 0), ($ruled, 'repeat_visit', 0)");

        $spy = self::page('tracking202/ajax/click_history.php', ['spy' => '1']);
        self::assertSame(2, substr_count($spy, '>Filtered: fraud score</span>'), $spy === '' ? 'the fragment is empty' : '');
        self::assertSame(1, substr_count($spy, '>Filtered: repeat visit</span>'));
        self::assertSame(2, substr_count($spy, 'data-p202-not-fraud="'), 'only a click filtered for its score can be undone here');
        self::assertStringContainsString('data-p202-not-fraud="' . $scored . '" data-p202-not-fraud-url="', $spy);
        self::assertStringContainsString('ajax/click_not_fraud.php"', $spy);

        // The list by reason: only the clicks filtered for it, and the choice shown selected.
        $byReason = self::page('tracking202/ajax/click_history.php', ['spy' => '1', 'filter_reason' => 'repeat_visit']);
        self::assertSame(1, substr_count($byReason, 'data-click-id="'), 'one click was filtered as a repeat visit');
        self::assertStringContainsString('data-click-id="' . $ruled . '"', $byReason);
        self::assertStringContainsString('<option value="repeat_visit" selected>Filtered: repeat visit</option>', $byReason);
        $visitors = self::page('tracking202/ajax/click_history.php', ['filter_reason' => 'fraud_score'], ['offset' => '0']);
        self::assertSame(2, substr_count($visitors, 'data-click-id="'), 'Visitors lists the two filtered for their score');
        self::assertStringContainsString('Clicks <strong>1&ndash;2</strong> of <strong>2</strong>', $visitors, 'and counts them');
        $none = self::page('tracking202/ajax/click_history.php', ['spy' => '1', 'filter_reason' => 'crawler_range']);
        self::assertSame(0, substr_count($none, 'data-click-id="'));
        self::assertStringContainsString('data-p202-filter-reason', $none, 'an empty list still offers the choice');
        self::assertStringContainsString('No clicks filtered for this reason', $none);
        $bad = self::page('tracking202/ajax/click_history.php', ['spy' => '1', 'filter_reason' => "x' OR '1'='1"]);
        self::assertStringContainsString('filter_reason must be one of', $bad);
        self::assertSame(0, substr_count($bad, 'data-click-id="'));
        self::assertStringContainsString('<option value="">Any click</option>', $spy);
        // The page hands its ?filter_reason= to the list it draws.
        self::assertSame('/x/click_history.php?spy=1&filter_reason=fraud_score', p202_click_history_fragment('/x/click_history.php?spy=1', ['filter_reason' => 'fraud_score']));
        self::assertSame('/x/click_history.php?filter_reason=filter_list', p202_click_history_fragment('/x/click_history.php', ['filter_reason' => 'filter_list']));
        self::assertSame('/x/click_history.php', p202_click_history_fragment('/x/click_history.php', ['filter_reason' => 'nonsense']));
        self::assertSame('/x/click_history.php', p202_click_history_fragment('/x/click_history.php', ['filter_reason' => ['fraud_score']]));

        $refused = [
            [['click_id' => (string) $scored], 'token'],
            [['token' => 'SESSION', 'click_id' => (string) $ruled], 'not one of yours filtered for its fraud score'],
            [['token' => 'SESSION', 'click_id' => $scored . 'abc'], 'not a click'],
        ];
        foreach ($refused as [$post, $why]) {
            $answer = json_decode(self::page('tracking202/ajax/click_not_fraud.php', [], $post), true);
            self::assertFalse($answer['ok'] ?? null, json_encode($post));
            self::assertStringContainsString($why, $answer['message']);
        }
        self::assertSame('1', self::one("SELECT click_filtered FROM 202_dataengine WHERE click_id = $scored"), 'a refusal changes nothing');

        $answer = json_decode(self::page('tracking202/ajax/click_not_fraud.php', [], ['token' => 'SESSION', 'click_id' => (string) $scored]), true);
        self::assertTrue($answer['ok'] ?? null, json_encode($answer));
        self::assertStringContainsString('2 clicks from 203.0.113.71 count again.', $answer['message']);
        self::assertStringContainsString('always count', $answer['message']);
        foreach ([$scored, $sameAddress] as $click) {
            self::assertSame('0', self::one("SELECT MAX(click_filtered) FROM 202_clicks WHERE click_id = $click"));
            self::assertSame('0', self::one("SELECT MAX(click_filtered) FROM 202_clicks_spy WHERE click_id = $click"));
            self::assertSame('0', self::one("SELECT click_filtered FROM 202_dataengine WHERE click_id = $click"), 'the report row heard about it');
            self::assertNull(self::one("SELECT filter_reason FROM 202_clicks_filter_reason WHERE click_id = $click"));
        }
        self::assertSame('1', self::one("SELECT click_filtered FROM 202_clicks WHERE click_id = $ruled"), 'a click a rule filtered stays filtered');
        self::assertSame('count', self::one("SELECT action FROM 202_click_filter_entries WHERE user_id = $u"));

        $after = self::page('tracking202/ajax/click_history.php', ['spy' => '1']);
        self::assertSame(0, substr_count($after, 'data-p202-not-fraud="'));
        self::assertSame(0, substr_count($after, '>Filtered: fraud score</span>'));
    }

    public function testStartFromATemplateSaysWhenTheDatabaseRefusesTheCampaign(): void
    {
        self::requireScratch();
        $trackers = self::one('SELECT COUNT(*) FROM 202_trackers');
        self::q('DROP TRIGGER IF EXISTS p202_test_no_trackers');
        self::q("CREATE TRIGGER p202_test_no_trackers BEFORE INSERT ON 202_trackers FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused by the test'");
        try {
            $page = self::page('tracking202/setup/campaign_template.php', [], [
                'token' => 'SESSION', 'form_key' => 'f1', 'source' => 'google', 'network' => 'clickbank',
                'offer_name' => 'Template offer', 'offer_url' => 'https://offer.example/', 'payout' => '12.5',
            ]);
        } finally {
            self::q('DROP TRIGGER p202_test_no_trackers');
        }
        self::assertStringContainsString('The campaign could not be created, and nothing was saved.', $page);
        self::assertStringContainsString('Template offer', $page, 'the form keeps what was typed');
        self::assertSame([$trackers, '0'], [self::one('SELECT COUNT(*) FROM 202_trackers'), self::one('SELECT COUNT(*) FROM 202_aff_campaigns WHERE user_id = ' . self::USER . " AND aff_campaign_name = 'Template offer'")]);
    }

    public function testUpdateSubidsReadsAPayoutPastedWithTheAccountCurrencysSign(): void
    {
        $u = self::USER;
        $click = self::CLICKS[3];
        self::q("DELETE FROM 202_clicks WHERE click_id = $click");
        $network = self::insert("INSERT INTO 202_aff_networks SET user_id = $u, aff_network_name = 'Store', aff_network_time = 0");
        $campaign = self::insert("INSERT INTO 202_aff_campaigns SET user_id = $u, aff_network_id = $network, aff_campaign_name = 'Spring sale',"
            . " aff_campaign_url = 'https://shop.example.com', aff_campaign_payout = 3, aff_campaign_foreign_payout = 0, aff_campaign_time = 0");
        self::q("INSERT INTO 202_clicks SET click_id = $click, user_id = $u, aff_campaign_id = $campaign, ppc_account_id = 0, landing_page_id = 0,"
            . ' click_cpc = 0, click_payout = 3, click_lead = 0, click_time = ' . (time() - 7200));

        $other = self::page('tracking202/update/subids.php', [], ['token' => 'SESSION', 'subids' => "$click, \u{20AC}12.50, order-1", 'subid_timezone' => 'UTC']);
        self::assertStringContainsString('Nothing was recorded: 1 line(s) could not be read', $other);
        self::assertStringContainsString('(USD)', $other);

        $out = self::page('tracking202/update/subids.php', [], [
            'token' => 'SESSION', 'subids' => "$click, \$12.50, order-1\n$click,,order-2", 'subid_payout' => '4.25 USD', 'subid_timezone' => 'UTC',
        ]);
        self::assertStringContainsString('2 subid(s) marked as converted', $out);
        self::assertStringContainsString('Payouts written with a currency sign were read as USD amounts: 4.25 USD as 4.25, $12.50 as 12.50.', $out);
        $rows = self::$db->query("SELECT click_payout, transaction_id FROM 202_conversion_logs WHERE click_id = $click AND deleted = 0 ORDER BY conv_id")->fetch_all(MYSQLI_NUM);
        self::assertSame([[12.5, 'order-1'], [4.25, 'order-2']], array_map(static fn (array $r): array => [(float) $r[0], $r[1]], $rows));
    }
}
