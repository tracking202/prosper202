<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\PlatformClaimsController;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\SchemaInstaller;

/**
 * GET /reports/claims on a real server (CLAUDE.md #9): each claimed source's
 * own conversions, revenue and cost, the account's total, and so the sales
 * no claimed source had, read through the reports' own queries; each
 * purchase counted as the platforms count them (a click that bought twice
 * is two, a refunded sale is still one) unless the caller asks for one per
 * click; claimed revenue held to the revenue before refunds; another
 * account's traffic source is refused by name and its clicks never counted.
 *
 * Skips unless a scratch database is configured (P202_TEST_DB_HOST,
 * P202_TEST_DB_PORT, P202_TEST_DB_USER, P202_TEST_DB_PASS, P202_TEST_DB_NAME);
 * it installs the schema there and writes users 6201 and 6202's rows.
 *
 * @group integration
 */
final class PlatformClaimsIntegrationTest extends TestCase
{
    private const USER = 6201;
    private const OTHER = 6202;

    private static ?\mysqli $db = null;

    /** @var array<string, int> */
    private static array $networks = [];

    public static function setUpBeforeClass(): void
    {
        $host = getenv('P202_TEST_DB_HOST');
        if ($host === false || $host === '') {
            return;
        }
        if (!function_exists('_mysqli_query')) {
            eval('function _mysqli_query($dbOrSql, $sql = null) {'
                . ' return $sql === null ? null : $dbOrSql->query($sql); }');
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
        $db->query("SET SESSION sql_mode='ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
        self::$db = $db;
        self::seed();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
            self::$db->close();
        }
        self::$db = null;
    }

    protected function setUp(): void
    {
        if (self::$db === null) {
            self::markTestSkipped('No test database configured (P202_TEST_DB_HOST).');
        }
    }

    private static function q(string $sql): void
    {
        if (self::$db->query($sql) === false) {
            throw new \RuntimeException(self::$db->error . ' in ' . $sql);
        }
    }

    private static function cleanUp(): void
    {
        foreach ([self::USER, self::OTHER] as $u) {
            self::$db->query("DELETE FROM 202_dataengine WHERE user_id = $u");
            self::$db->query("DELETE FROM 202_conversion_logs WHERE user_id = $u");
            self::$db->query("DELETE FROM 202_ppc_networks WHERE user_id = $u");
            self::$db->query("DELETE FROM 202_users WHERE user_id = $u");
        }
        self::$networks = [];
    }

    private static function seed(): void
    {
        self::cleanUp();
        foreach ([self::USER, self::OTHER] as $u) {
            self::q("INSERT INTO 202_users SET user_id = $u, user_name = 'pc$u', user_email = 'pc$u@example.com',"
                . " user_dash_email = '', user_pass = 'x', user_timezone = 'UTC', user_time_register = 0, install_hash = '', user_hash = ''");
        }
        foreach (['meta' => [self::USER, 'Facebook Ads'], 'google' => [self::USER, 'Google Ads'], 'native' => [self::USER, 'Native'], 'theirs' => [self::OTHER, 'Facebook']] as $key => [$u, $name]) {
            self::q("INSERT INTO 202_ppc_networks SET user_id = $u, ppc_network_name = '$name', ppc_network_time = 0");
            self::$networks[$key] = (int) self::$db->insert_id;
        }

        $now = time() - 3600;
        $click = 0;
        $row = static function (int $user, int $network, int $leads, float $income, float $cost) use (&$click, $now): void {
            $click++;
            self::q("INSERT INTO 202_dataengine SET user_id = $user, click_id = " . (620100 + $click)
                . ", click_time = $now, ppc_account_id = 1, ppc_network_id = $network, keyword_id = 0, clicks = 1,"
                . ' landing_page_id = 0, ip_id = 0, click_referer_site_url_id = 0, device_id = 0, c1_id = 0,'
                . ' utm_source_id = 0, rotator_id = 0, rule_id = 0,'
                . " click_out = 1, leads = $leads, click_lead = " . ($leads > 0 ? 1 : 0) . ', click_filtered = 0, click_bot = 0,'
                . " payout = 0, income = $income, cost = $cost");
        };
        // Facebook: 30 sales, 1,500 revenue, 600 cost. Google: 20, 1,200, 500.
        for ($i = 0; $i < 30; $i++) {
            $row(self::USER, self::$networks['meta'], 1, 50.0, 20.0);
        }
        for ($i = 0; $i < 20; $i++) {
            $row(self::USER, self::$networks['google'], 1, 60.0, 25.0);
        }
        // Sources nobody claims: 10 sales on Native, 5 on clicks with no source.
        for ($i = 0; $i < 10; $i++) {
            $row(self::USER, self::$networks['native'], 1, 40.0, 0.0);
        }
        for ($i = 0; $i < 5; $i++) {
            $row(self::USER, 0, 1, 30.0, 0.0);
        }
        // Another account's sales on its own Facebook: never counted here.
        for ($i = 0; $i < 7; $i++) {
            $row(self::OTHER, self::$networks['theirs'], 1, 99.0, 1.0);
        }
    }

    public function testEachClaimBesideTheSourcesOwnCount(): void
    {
        $meta = self::$networks['meta'];
        $google = self::$networks['google'];
        $out = (new PlatformClaimsController(self::$db, self::USER))->claims([
            'time_from' => (string) (time() - 86400),
            'claimed_conversions' => "$meta:48,$google:22",
            'claimed_revenue' => "$meta:2400",
            'claimed_view_through' => "$meta:12",
        ]);

        [$fb, $g] = $out['data'];
        self::assertSame($meta, $fb['ppc_network_id']);
        self::assertSame('Facebook Ads', $fb['name']);
        self::assertSame('Meta', $fb['platform']);
        self::assertSame(30, $fb['tracked_conversions']);
        self::assertSame(1500.0, $fb['tracked_revenue']);
        self::assertSame(600.0, $fb['cost']);
        self::assertSame(1.6, $fb['over_claim']);
        self::assertSame(1.6, $fb['revenue_over_claim']);
        self::assertSame(12.5, $fb['cpa_claimed']);
        self::assertSame(20.0, $fb['cpa_tracked']);
        self::assertSame(0.25, $fb['view_share']);

        self::assertSame('Google Ads', $g['platform']);
        self::assertSame(20, $g['tracked_conversions']);
        self::assertSame(1.1, $g['over_claim']);
        self::assertNull($g['claimed_revenue']);

        $t = $out['totals'];
        self::assertSame(65, $t['conversions']);
        self::assertSame(50, $t['claimed_sources_conversions']);
        self::assertSame(15, $t['other_conversions']);
        self::assertSame(70.0, $t['claimed']);
        self::assertSame(1.4, $t['over_claim']);
        self::assertSame('over', $t['verdict']);
        self::assertSame(3250.0, $t['revenue']);
        self::assertSame(2700.0, $t['claimed_sources_revenue']);
        self::assertSame(1100.0, $t['cost']);
        self::assertSame('USD', $out['currency']);
    }

    public function testClickOnlyAndASourceWithNoTraffic(): void
    {
        self::q("INSERT INTO 202_ppc_networks SET user_id = " . self::USER . ", ppc_network_name = 'TikTok', ppc_network_time = 0");
        $tiktok = (int) self::$db->insert_id;
        $meta = self::$networks['meta'];
        try {
            $out = (new PlatformClaimsController(self::$db, self::USER))->claims([
                'time_from' => (string) (time() - 86400),
                'claimed_conversions' => "$meta:48,$tiktok:9",
                'claimed_view_through' => "$meta:12,$tiktok:9",
                'click_only' => '1',
            ]);
        } finally {
            self::q("DELETE FROM 202_ppc_networks WHERE ppc_network_id = $tiktok");
        }
        self::assertTrue($out['click_only']);
        self::assertSame(36.0, $out['data'][0]['counted_conversions']);
        self::assertSame(1.2, $out['data'][0]['over_claim']);
        self::assertSame(0, $out['data'][1]['tracked_conversions']);
        self::assertSame(0.0, $out['data'][1]['counted_conversions']);
        self::assertNull($out['data'][1]['over_claim']);
        self::assertSame(30, $out['totals']['claimed_sources_conversions']);
    }

    public function testAClaimOnASourceThatCountedNothingIsAnOverClaim(): void
    {
        // The source sold nothing in the window while the others sold 65.
        self::q("INSERT INTO 202_ppc_networks SET user_id = " . self::USER . ", ppc_network_name = 'TikTok', ppc_network_time = 0");
        $idle = (int) self::$db->insert_id;
        try {
            $out = (new PlatformClaimsController(self::$db, self::USER))->claims([
                'time_from' => (string) (time() - 86400),
                'claimed_conversions' => "$idle:50",
            ]);
        } finally {
            self::q("DELETE FROM 202_ppc_networks WHERE ppc_network_id = $idle");
        }
        self::assertSame(0, $out['data'][0]['tracked_conversions']);
        self::assertTrue($out['data'][0]['claim_above_sales']);
        self::assertSame(0, $out['totals']['claimed_sources_conversions']);
        self::assertSame(65, $out['totals']['other_conversions']);
        self::assertNull($out['totals']['over_claim']);
        self::assertSame('over', $out['totals']['verdict']);
    }

    public function testEveryPurchaseIsASaleAndRevenueIsComparedBeforeRefunds(): void
    {
        self::q("INSERT INTO 202_ppc_networks SET user_id = " . self::USER . ", ppc_network_name = 'Shop', ppc_network_time = 0");
        $shop = (int) self::$db->insert_id;
        $now = time() - 3600;
        $seq = 0;
        $click = static function (int $n, int $leads, float $income) use ($shop, $now): void {
            self::q("INSERT INTO 202_dataengine SET user_id = " . self::USER . ", click_id = " . (620300 + $n)
                . ", click_time = $now, ppc_account_id = 1, ppc_network_id = $shop, keyword_id = 0, clicks = 1,"
                . ' landing_page_id = 0, ip_id = 0, click_referer_site_url_id = 0, device_id = 0, c1_id = 0,'
                . ' utm_source_id = 0, rotator_id = 0, rule_id = 0,'
                . " click_out = 1, leads = $leads, click_lead = $leads, click_filtered = 0, click_bot = 0,"
                . " payout = 0, income = $income, cost = 0");
        };
        $sale = static function (int $n, string $amount, ?int $reverses = null) use (&$seq, $now): int {
            $seq++;
            self::q('INSERT INTO 202_conversion_logs SET click_id = ' . (620300 + $n) . ', user_id = ' . self::USER
                . ", campaign_id = 0, click_payout = $amount, click_time = $now, conv_time = $now, time_difference = '',"
                . " pixel_type = 0, user_agent = '', source = 'postback', dedupe_key = 'pc:$seq', payable = 1, deleted = 0,"
                . ' reverses_conv_id = ' . ($reverses ?? 'NULL'));

            return (int) self::$db->insert_id;
        };
        try {
            // Ten clicks that each bought twice, at 50 a purchase.
            for ($n = 1; $n <= 10; $n++) {
                $click($n, 1, 100.0);
                $sale($n, '50.00000');
                $sale($n, '50.00000');
            }
            // A sale refunded in full: its click is worth nothing now.
            $click(11, 0, 0.0);
            $sale(11, '-50.00000', $sale(11, '50.00000'));
            // A click that converted before the ledger: one sale, no row.
            $click(12, 1, 50.0);

            $claims = static fn (array $more = []): array => (new PlatformClaimsController(self::$db, self::USER))->claims($more + [
                'time_from' => (string) (time() - 86400),
                'claimed_conversions' => "$shop:22",
                'claimed_revenue' => "$shop:1100",
            ]);

            $every = $claims();
            $row = $every['data'][0];
            self::assertSame('every', $every['counting']);
            self::assertSame(22, $row['tracked_conversions']);
            self::assertSame(1.0, $row['over_claim']);
            self::assertSame(1050.0, $row['tracked_revenue']);
            self::assertSame(1100.0, $row['tracked_revenue_before_refunds']);
            self::assertSame(50.0, $row['refunded']);
            self::assertSame(1.0, $row['revenue_over_claim']);
            self::assertSame('matches', $every['totals']['verdict']);
            self::assertSame(65 + 22, $every['totals']['conversions']);

            // Counted one per click, the same claim runs twice past the 11 clicks that bought.
            $one = $claims(['counting' => 'one']);
            self::assertSame('one', $one['counting']);
            self::assertSame(11, $one['data'][0]['tracked_conversions']);
            self::assertSame(2.0, $one['data'][0]['over_claim']);
            self::assertSame('over', $one['totals']['verdict']);
            self::assertSame(65 + 11, $one['totals']['conversions']);
        } finally {
            self::q('DELETE FROM 202_conversion_logs WHERE click_id BETWEEN 620301 AND 620399');
            self::q('DELETE FROM 202_dataengine WHERE click_id BETWEEN 620301 AND 620399');
            self::q("DELETE FROM 202_ppc_networks WHERE ppc_network_id = $shop");
        }
    }

    public function testTheSourceListOffersDeletedSourcesLast(): void
    {
        self::q("INSERT INTO 202_ppc_networks SET user_id = " . self::USER . ", ppc_network_name = 'Archived', ppc_network_time = 0, ppc_network_deleted = 1");
        $archived = (int) self::$db->insert_id;
        try {
            $sources = (new PlatformClaimsController(self::$db, self::USER))->sources();
        } finally {
            self::q("DELETE FROM 202_ppc_networks WHERE ppc_network_id = $archived");
        }
        self::assertSame(
            [['Facebook Ads', false], ['Google Ads', false], ['Native', false], ['Archived', true]],
            array_map(static fn (array $s): array => [$s['name'], $s['deleted']], $sources)
        );
        self::assertSame($archived, $sources[3]['id']);
    }

    public function testAnotherAccountsSourceIsRefusedByName(): void
    {
        $theirs = self::$networks['theirs'];
        try {
            (new PlatformClaimsController(self::$db, self::USER))->claims(['claimed_conversions' => "$theirs:5"]);
            self::fail('counted another account\'s traffic source');
        } catch (ValidationException $e) {
            self::assertStringContainsString("No traffic source $theirs in this account", $e->getFieldErrors()['claimed_conversions']);
        }
    }

    public function testAFilterNarrowsBothSides(): void
    {
        $meta = self::$networks['meta'];
        // No click has keyword text: the filter leaves no sales on either side.
        $out = (new PlatformClaimsController(self::$db, self::USER))->claims([
            'time_from' => (string) (time() - 86400),
            'keyword' => 'nothing matches this',
            'claimed_conversions' => "$meta:5",
        ]);
        self::assertSame(0, $out['data'][0]['tracked_conversions']);
        self::assertSame(0, $out['totals']['conversions']);
        self::assertNull($out['totals']['verdict']);
    }
}
