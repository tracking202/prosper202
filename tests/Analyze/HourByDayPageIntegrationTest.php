<?php

declare(strict_types=1);

namespace Tests\Analyze;

use PHPUnit\Framework\TestCase;

/**
 * Analyze › Hour by Day, run as the signed-in account against the scratch
 * database (tests/Setup/fixtures/page-runner.php): a saved range too short
 * to show a weekly pattern (a new account's is today) reads the last 28
 * whole days and says so, and a range the request names is read as named.
 *
 * Needs a 202-config.php (connect.php exits without one) and P202_TEST_DB_*.
 *
 * @group integration
 */
final class HourByDayPageIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;
    use \Tests\Ltv\GrantsLtvRole;

    private const OWNER = 990961;
    private const ROLE = 990961;
    private const NOTICE = 'Your saved range is shorter than a week';

    private static string $sessions = '';

    /** @var list<string>|null 202_version as this class found it, put back after */
    private static ?array $versions = null;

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
        self::user(self::OWNER);
        self::row('202_users_pref', ['user_id' => self::OWNER]);
        self::q("UPDATE 202_users SET p202_customer_api_key = 'page-runner' WHERE user_id = " . self::OWNER);
        self::grantLtvRole(self::OWNER, self::ROLE);
        // Clicks every hour of the last 35 days, a sale in ten, so the page judges.
        $now = time();
        for ($t = $now - 35 * 86400; $t < $now; $t += 3600) {
            self::q('INSERT INTO 202_dataengine SET user_id = ' . self::OWNER . ", click_id = 0, click_time = $t,"
                . ' aff_campaign_id = 0, ppc_account_id = 0, landing_page_id = 0, keyword_id = 0, ip_id = 0,'
                . ' click_referer_site_url_id = 0, device_id = 0, click_filtered = 0, click_bot = 0,'
                . ' click_lead = 1, clicks = 10, click_out = 10, leads = 1, payout = 0, income = 10, cost = 5');
        }
        self::$sessions = sys_get_temp_dir() . '/p202-hour-by-day-page-' . getmypid();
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
            array_map('unlink', glob(self::$sessions . '/sess_*') ?: []);
            rmdir(self::$sessions);
        }
    }

    private static function cleanUp(): void
    {
        $u = self::OWNER;
        self::revokeLtvRole($u, self::ROLE);
        self::q("DELETE FROM 202_user_role WHERE user_id = $u");
        foreach (['202_users', '202_users_pref', '202_dataengine'] as $table) {
            self::q("DELETE FROM $table WHERE user_id = $u");
        }
    }

    /** @param array<string, mixed> $get */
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
                dirname(__DIR__) . '/Setup/fixtures/page-runner.php', 'tracking202/analyze/hour_by_day.php',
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
        self::assertStringNotContainsString('could not be read', $out, $err);

        return html_entity_decode($out, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private static function savedRange(): string
    {
        $found = self::$db->query(
            'SELECT user_pref_time_predefined FROM 202_users_pref WHERE user_id = ' . self::OWNER
        );
        self::assertInstanceOf(\mysqli_result::class, $found);

        return (string) $found->fetch_row()[0];
    }

    public function testASavedRangeOfADayReadsTheLastFourWeeksAndSaysSo(): void
    {
        self::q("UPDATE 202_users_pref SET user_pref_time_predefined = 'today' WHERE user_id = " . self::OWNER);
        $html = self::page();
        self::assertStringContainsString(self::NOTICE, $html);
        self::assertStringContainsString('reads the last 28 whole days', $html);
        self::assertStringContainsString('id="hour-by-day-grid"', $html, 'four weeks of clicks are judged');
        self::assertSame('today', self::savedRange(), 'the saved range is left as it was');
        // With no sale on older clicks, the last days are read as recorded, and the page says so.
        self::assertStringContainsString('No delay between click and sale is measured yet', $html);
    }

    public function testARangeTheRequestNamesIsReadAsNamed(): void
    {
        self::q("UPDATE 202_users_pref SET user_pref_time_predefined = 'last30' WHERE user_id = " . self::OWNER);
        self::assertStringNotContainsString(self::NOTICE, self::page());

        $html = self::page(['range' => 'today']);
        self::assertStringNotContainsString(self::NOTICE, $html, 'a range picked on the page is not overridden');
        self::assertSame('today', self::savedRange());
    }
}
