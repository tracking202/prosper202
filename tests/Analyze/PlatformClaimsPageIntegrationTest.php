<?php

declare(strict_types=1);

namespace Tests\Analyze;

use PHPUnit\Framework\TestCase;
use Tests\Support\ScratchFiles;

/**
 * Analyze › Platform Claims run as the signed-in account against the scratch
 * database (tests/Setup/fixtures/page-runner.php): the headline for a claim
 * on a source that counted no sales while others did, and the note on the
 * currency claimed revenue is compared in.
 *
 * Needs a 202-config.php (connect.php exits without one) and P202_TEST_DB_*.
 *
 * @group integration
 */
final class PlatformClaimsPageIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;
    use \Tests\Ltv\GrantsLtvRole;

    private const OWNER = 990941;
    private const ROLE = 990941;
    private const FIRST_CLICK = 99094100;

    private static string $sessions = '';

    /** @var list<string>|null 202_version as this class found it, put back after */
    private static ?array $versions = null;

    /** @var array<string, int> */
    private static array $networks = [];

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
        self::$sessions = sys_get_temp_dir() . '/p202-claims-page-' . getmypid();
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
        self::revokeLtvRole(self::OWNER, self::ROLE);
        self::q('DELETE FROM 202_user_role WHERE user_id = ' . self::OWNER);
        foreach (['202_users', '202_users_pref', '202_ppc_networks', '202_dataengine'] as $table) {
            self::q("DELETE FROM $table WHERE user_id = " . self::OWNER);
        }
        self::$networks = [];
    }

    private static function seed(): void
    {
        self::user(self::OWNER);
        self::row('202_users_pref', ['user_id' => self::OWNER]);
        self::q("UPDATE 202_users_pref SET user_pref_time_predefined = 'alltime' WHERE user_id = " . self::OWNER);
        self::q("UPDATE 202_users SET install_hash = 'claimspage-install', p202_customer_api_key = 'page-runner'"
            . ' WHERE user_id = ' . self::OWNER);
        self::grantLtvRole(self::OWNER, self::ROLE);
        foreach (['tiktok' => 'TikTok', 'native' => 'Native'] as $key => $name) {
            self::$networks[$key] = self::insert('INSERT INTO 202_ppc_networks SET user_id = ' . self::OWNER
                . ", ppc_network_name = '$name', ppc_network_time = 0");
        }
        // 40 sales, all from Native; TikTok sent clicks that sold nothing.
        $now = time() - 3600;
        for ($i = 0; $i < 45; $i++) {
            $network = $i < 40 ? self::$networks['native'] : self::$networks['tiktok'];
            $leads = $i < 40 ? 1 : 0;
            self::q('INSERT INTO 202_dataengine SET user_id = ' . self::OWNER
                . ', click_id = ' . (self::FIRST_CLICK + $i) . ", click_time = $now, ppc_account_id = 1,"
                . " ppc_network_id = $network, keyword_id = 0, clicks = 1,"
                . ' landing_page_id = 0, ip_id = 0, click_referer_site_url_id = 0, device_id = 0, c1_id = 0,'
                . ' utm_source_id = 0, rotator_id = 0, rule_id = 0,'
                . " click_out = 1, leads = $leads, click_lead = $leads, click_filtered = 0, click_bot = 0,"
                . ' payout = 0, income = ' . ($leads * 50) . ', cost = 2');
        }
    }

    /** @param array<string, mixed> $get */
    private static function page(array $get): string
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
                dirname(__DIR__) . '/Setup/fixtures/page-runner.php', 'tracking202/analyze/platform_claims.php',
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

        return $out;
    }

    public function testAClaimOnASourceThatSoldNothingReadsAsAnOverClaim(): void
    {
        $tiktok = self::$networks['tiktok'];
        $html = self::page(['conv' => [$tiktok => '50'], 'rev' => [$tiktok => '2500']]);

        self::assertStringContainsString('Prosper202 counted none from those sources, and 40 from others', $html);
        self::assertStringNotContainsString('nothing to compare', $html);
        self::assertStringContainsString('Claimed revenue is compared as it was typed, in USD', $html);
    }

    public function testClickOnlyNeedsViewThroughFromEveryClaimedSource(): void
    {
        $tiktok = self::$networks['tiktok'];
        $native = self::$networks['native'];
        $claims = ['conv' => [$tiktok => '50', $native => '40'], 'click_only' => '1'];
        $missing = self::page($claims + ['view' => [$tiktok => '10']]);
        self::assertStringContainsString('Enter view-through under Advanced for Native.', $missing);
        self::assertStringNotContainsString('>Prosper202 counted</div>', $missing, 'no report');

        $complete = self::page($claims + ['view' => [$tiktok => '10', $native => '0']]);
        self::assertStringContainsString('clicks only</div>', $complete);
        self::assertStringNotContainsString('Enter view-through under Advanced for Native.', $complete);
        self::assertStringContainsString('>Prosper202 counted</div>', $complete);
    }
}
