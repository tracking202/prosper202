<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\ReportsController;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\SchemaInstaller;

/**
 * GET /reports/bot-clicks' SQL on a real server: an address stored in two
 * 202_ips rows is scored as one, an IPv6 address reads as its text, the small
 * hours are the account's own, Prosper202's bot check, the always-filtered
 * list and the crawler ranges count, another account's clicks count nowhere,
 * and a click with no address is scored without one.
 *
 * Skips unless a scratch database is configured (P202_TEST_DB_HOST,
 * P202_TEST_DB_PORT, P202_TEST_DB_USER, P202_TEST_DB_PASS, P202_TEST_DB_NAME);
 * it installs the schema there and writes users 6131 and 6132's rows.
 *
 * @group integration
 */
final class BotClicksIntegrationTest extends TestCase
{
    private const int ACCOUNT = 6131;
    private const int OTHER = 6132;
    private const int FIRST_CLICK = 613100;
    /** Monday 1 June 2026 12:00 in New York (EDT, UTC-4). */
    private const int NOON = 1780329600;

    private static ?\mysqli $db = null;
    private static int $clickId = self::FIRST_CLICK;
    /** @var array<string, int> */
    private static array $ids = [];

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
        self::$db = $db;
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
            self::$db->close();
        }
        self::$db = null;
    }

    private static function cleanUp(): void
    {
        $from = self::FIRST_CLICK;
        $to = self::FIRST_CLICK + 9999;
        foreach (['202_clicks_filter_reason', '202_clicks_ad_ids'] as $table) {
            self::$db->query("DELETE FROM $table WHERE click_id BETWEEN $from AND $to");
        }
        foreach ([self::ACCOUNT, self::OTHER] as $u) {
            self::$db->query("DELETE FROM 202_dataengine WHERE user_id = $u");
            self::$db->query("DELETE FROM 202_users WHERE user_id = $u");
        }
        self::$db->query("DELETE FROM 202_ips WHERE ip_address LIKE '203.0.113.%' OR ip_address LIKE '198.51.100.%'"
            . " OR ip_address LIKE '192.0.2.%'");
        self::$db->query("DELETE FROM 202_ips_v6 WHERE ip_address = INET6_ATON('2001:db8:5::9')");
        self::$db->query("DELETE FROM 202_locations_isp WHERE isp_name LIKE 'bcit %'");
        self::$db->query("DELETE FROM 202_locations_country WHERE country_name LIKE 'bcit %'");
        self::$db->query("DELETE FROM 202_utm_campaign WHERE utm_campaign LIKE 'bcit %'");
        self::$db->query("DELETE FROM 202_keywords WHERE keyword LIKE 'bcit %'");
        self::$db->query("DELETE FROM 202_tracking_c1 WHERE c1 LIKE 'bcit-%'");
        self::$db->query("DELETE FROM 202_site_urls WHERE site_url_address LIKE 'https://bcit-%'");
        self::$db->query("DELETE FROM 202_site_domains WHERE site_domain_host LIKE 'bcit-%'");
        self::$ids = [];
    }

    private static function q(string $sql): int
    {
        self::assertTrue(self::$db->query($sql), self::$db->error . ' in ' . $sql);

        return (int) self::$db->insert_id;
    }

    private static function user(int $id, string $zone): void
    {
        self::q("INSERT INTO 202_users SET user_id = $id, user_name = 'bcit$id', user_email = 'bcit$id@example.com',"
            . " user_dash_email = '', user_pass = 'x', user_timezone = '$zone', user_time_register = 0,"
            . " install_hash = '', user_hash = ''");
    }

    /** A new 202_ips row each time, so one address can sit in two rows. */
    private static function ip(string $address): int
    {
        if (str_contains($address, ':')) {
            $v6 = self::q("INSERT INTO 202_ips_v6 SET ip_address = INET6_ATON('$address')");

            return self::q("INSERT INTO 202_ips SET ip_address = '$v6'");
        }

        return self::q("INSERT INTO 202_ips SET ip_address = '$address'");
    }

    /** The id of a name in a lookup table, made once. */
    private static function named(string $table, string $column, string $name, string $extra = ''): int
    {
        $key = "$table|$name";
        if (!isset(self::$ids[$key])) {
            self::$ids[$key] = self::q("INSERT INTO $table SET $column = '$name'$extra");
        }

        return self::$ids[$key];
    }

    private static function referer(string $host): int
    {
        $domain = self::named('202_site_domains', 'site_domain_host', $host);

        return self::named('202_site_urls', 'site_url_address', "https://$host/page", ", site_domain_id = $domain");
    }

    /**
     * A click at a UTC instant.
     *
     * @param array{isp?: string, country?: string, cost?: float, leads?: int, bot?: bool, filtered?: bool,
     *     reason?: string, landing?: bool, out?: bool, ad_id?: bool, campaign?: string, keyword?: string,
     *     referer?: string, c1?: string} $o
     */
    private static function click(int $user, ?int $ipId, int $t, array $o = []): int
    {
        $id = ++self::$clickId;
        $isp = self::named('202_locations_isp', 'isp_name', 'bcit ' . ($o['isp'] ?? 'Comcast Cable'));
        $code = $o['country'] ?? 'US';
        $country = self::named('202_locations_country', 'country_name', "bcit $code", ", country_code = '$code'");
        $campaign = self::named('202_utm_campaign', 'utm_campaign', 'bcit ' . ($o['campaign'] ?? 'Spring sale'));
        $keyword = self::named('202_keywords', 'keyword', 'bcit ' . ($o['keyword'] ?? 'running shoes'));
        $referer = self::referer('bcit-' . ($o['referer'] ?? 'news.example'));
        $c1 = isset($o['c1']) ? self::named('202_tracking_c1', 'c1', 'bcit-' . $o['c1']) : 0;
        $leads = $o['leads'] ?? 0;
        $cost = $o['cost'] ?? 1.0;
        $ip = $ipId === null ? 'NULL' : (string) $ipId;
        $landing = ($o['landing'] ?? false) ? 7 : 0;
        $filtered = ($o['filtered'] ?? false) ? 1 : 0;
        $bot = ($o['bot'] ?? false) ? 1 : 0;
        self::q("INSERT INTO 202_dataengine SET user_id = $user, click_id = $id, click_time = $t,"
            . " aff_campaign_id = 0, ppc_account_id = 0, landing_page_id = $landing, keyword_id = $keyword,"
            . " ip_id = $ip, click_referer_site_url_id = $referer, device_id = 0, isp_id = $isp,"
            . " country_id = $country, utm_campaign_id = $campaign, c1_id = $c1,"
            . " click_filtered = $filtered, click_bot = $bot"
            . ", click_lead = $leads, clicks = 1, click_out = " . (($o['out'] ?? false) ? 1 : 0)
            . ", leads = $leads, payout = 0, income = 0, cost = $cost");
        if (isset($o['reason'])) {
            self::q("INSERT INTO 202_clicks_filter_reason SET click_id = $id, filter_reason = '{$o['reason']}'");
        }
        if ($o['ad_id'] ?? false) {
            self::q("INSERT INTO 202_clicks_ad_ids SET click_id = $id, id_hash = UNHEX('0011223344556677')");
        }

        return $id;
    }

    protected function setUp(): void
    {
        if (self::$db === null) {
            self::markTestSkipped('No test database configured (P202_TEST_DB_HOST).');
        }
        self::cleanUp();
        self::user(self::ACCOUNT, 'America/New_York');
        self::user(self::OTHER, 'UTC');
        // The session's zone is not the account's and must not matter.
        self::q("SET time_zone = '+07:00'");
    }

    /** @return array<string, array<string, mixed>> address => its row */
    private static function byAddress(array $answer): array
    {
        $out = [];
        foreach ($answer['data'] as $row) {
            self::assertArrayNotHasKey($row['address'], $out, "{$row['address']} is listed once");
            $out[$row['address']] = $row;
        }

        return $out;
    }

    public function testTheAccountsClicksAreScoredOneAddressAtATime(): void
    {
        $farm = 'Hetzner Online GmbH';
        // Three data-centre addresses in one /24, each clicking three times within a minute: likely (4 + 3 + 3),
        // and enough likely clicks for each to be excluded.
        foreach (['203.0.113.5', '203.0.113.6', '203.0.113.7'] as $k => $address) {
            $ip = self::ip($address);
            $farmClick = ['isp' => $farm, 'referer' => 'games.example', 'cost' => 2.0];
            self::click(self::ACCOUNT, $ip, self::NOON + $k * 600, $farmClick + ['ad_id' => $k === 0]);
            self::click(self::ACCOUNT, $ip, self::NOON + $k * 600 + 20, $farmClick);
            self::click(self::ACCOUNT, $ip, self::NOON + $k * 600 + 40, $farmClick);
        }
        // The owner's own test clicks, filtered as from a sign-in address: three in twenty seconds would score
        // likely, and are not scored at all.
        $own = ['reason' => 'sign_in_address', 'filtered' => true];
        foreach ([0, 10, 20] as $s) {
            self::click(self::ACCOUNT, self::ip('198.51.100.44'), self::NOON + 200 + $s, $own);
        }
        // One address in two 202_ips rows, three clicks an hour apart on one
        // day: suspect (repeat, 3) only if read as one.
        $a = self::ip('198.51.100.20');
        $b = self::ip('198.51.100.20');
        self::click(self::ACCOUNT, $a, self::NOON);
        self::click(self::ACCOUNT, $b, self::NOON + 3600);
        self::click(self::ACCOUNT, $a, self::NOON + 7200);
        // An IPv6 address Prosper202's bot check caught, already filtered.
        $caught = ['bot' => true, 'filtered' => true, 'reason' => 'click_bot'];
        self::click(self::ACCOUNT, self::ip('2001:db8:5::9'), self::NOON + 50, $caught);
        // An address on the always-filtered list, and one in a crawler range with a residential ISP name.
        $listed = ['reason' => 'filter_list', 'filtered' => true];
        self::click(self::ACCOUNT, self::ip('198.51.100.30'), self::NOON + 60, $listed);
        $crawler = ['reason' => 'crawler_range', 'landing' => true, 'out' => false];
        self::click(self::ACCOUNT, self::ip('198.51.100.31'), self::NOON + 70, $crawler);
        // 07:30 UTC is 2:30 AM in Colombia, the visitor's one zone: the small hours (1) with a
        // data centre (4) is likely. 04:30 UTC is 11:30 PM there: a data centre alone is
        // suspect. The account's New York clock (3:30 AM and 0:30 AM) decides neither; from
        // the US, whose zones never all share the small hours, 07:30 UTC is not night.
        self::click(self::ACCOUNT, self::ip('192.0.2.40'), self::NOON - 30600, ['isp' => 'OVH SAS', 'country' => 'CO']);
        self::click(self::ACCOUNT, self::ip('192.0.2.41'), self::NOON - 41400, ['isp' => 'OVH SAS', 'country' => 'CO']);
        self::click(self::ACCOUNT, self::ip('192.0.2.42'), self::NOON - 30600, ['isp' => 'OVH SAS']);
        // A buyer on a home network, and a masked address that clicks three times in ten seconds.
        self::click(self::ACCOUNT, self::ip('192.0.2.50'), self::NOON + 80, ['leads' => 1]);
        $masked = self::ip('192.0.2.0');
        foreach ([0, 4, 9] as $s) {
            self::click(self::ACCOUNT, $masked, self::NOON + 90 + $s);
        }
        // A click with no address at all, which Prosper202's bot check caught.
        self::click(self::ACCOUNT, null, self::NOON + 100, ['bot' => true]);
        // Another account's bot clicks from the same farm, in the same window.
        foreach ([0, 5, 10] as $s) {
            $theirs = ['bot' => true, 'isp' => $farm, 'cost' => 50.0];
            self::click(self::OTHER, self::ip('203.0.113.5'), self::NOON + $s, $theirs);
        }

        $reports = new ReportsController(self::$db, self::ACCOUNT);
        $answer = $reports->botClicks(['time_from' => '2026-06-01', 'time_to' => '2026-06-01', 'cpc' => '0.5']);
        $s = $answer['summary'];

        self::assertSame('America/New_York', $answer['timezone']);
        self::assertFalse($answer['period_defaulted']);
        self::assertSame(23, $s['clicks'], 'the account\'s clicks only, the owner\'s own left out');
        $rows = self::byAddress($answer);
        $split = $rows['198.51.100.20'];
        self::assertSame([3, 0, 3], [$split['clicks'], $split['likely'], $split['suspect']], 'two rows, one address');
        self::assertContains('repeat', array_keys($rows['198.51.100.20']['signals']));

        self::assertArrayHasKey('2001:db8:5::9', $rows, 'an IPv6 address reads as its text');
        self::assertSame(1, $rows['2001:db8:5::9']['likely']);
        self::assertSame(['botua' => 1], $rows['2001:db8:5::9']['signals']);
        self::assertSame(['listed' => 1], $rows['198.51.100.30']['signals']);
        self::assertSame(1, $rows['198.51.100.31']['likely'], 'a crawler range (4) and no click on to the offer (1)');
        self::assertEqualsCanonicalizing(['dc', 'noact'], array_keys($rows['198.51.100.31']['signals']));
        self::assertSame(1, $rows['192.0.2.40']['likely'], '2:30 AM on the visitor\'s clock');
        self::assertSame(['dc', 'hour'], array_keys($rows['192.0.2.40']['signals']));
        $early = $rows['192.0.2.41'];
        self::assertSame([0, 1], [$early['likely'], $early['suspect']], '0:30 AM is not the small hours');
        $us = $rows['192.0.2.42'];
        self::assertSame([0, 1], [$us['likely'], $us['suspect']], 'not the small hours across the US');
        self::assertSame(['dc'], array_keys($us['signals']));
        self::assertArrayNotHasKey('192.0.2.50', $rows, 'a buyer on a home network is not flagged');
        self::assertArrayNotHasKey('192.0.2.0', $rows, 'a masked address skips the minute and repeat checks');
        foreach (['203.0.113.5', '203.0.113.6', '203.0.113.7'] as $address) {
            $row = $rows[$address];
            self::assertSame([3, 3, 6.0], [$row['clicks'], $row['likely'], $row['likely_cost']], $address);
            self::assertSame('bcit Hetzner Online GmbH', $rows[$address]['isp']);
        }

        self::assertArrayNotHasKey('198.51.100.44', $rows, 'the owner\'s own clicks are not scored');
        self::assertStringContainsString('Your own clicks: 3 clicks came', implode(' ', $answer['not_checked']));
        self::assertSame(
            14,
            $s['likely'],
            'nine farm clicks, the bot, the listed one, the crawler, the small hours and the one with no address'
        );
        self::assertSame(5, $s['suspect'], 'with the data-centre click from the US at the same hour');
        self::assertSame(2, $s['likely_already_filtered']);
        self::assertSame(1, $s['likely_with_click_id']);
        self::assertSame(1, $s['conversions']);
        self::assertSame(3, $s['masked_clicks']);
        self::assertTrue($s['cost_known']);
        // farm clicks cost $2 each; every other click $1
        self::assertEqualsWithDelta(18.0 + 5.0, $s['likely_cost'], 1e-9);

        $ex = $answer['exclusions'];
        self::assertSame('google', $ex['platform']);
        self::assertSame([['block' => '203.0.113.*', 'addresses' => 3]], $ex['wildcards']);
        self::assertSame(1, $ex['wildcards_total']);
        self::assertNotContains('198.51.100.44', $ex['ips'], 'the owner\'s own address is never excluded');
        self::assertContains('203.0.113.*', $ex['ips']);
        self::assertNotContains('203.0.113.5', $ex['ips'], 'a wildcard stands in for its addresses');
        self::assertContains('2001:db8:5::9', $ex['ips']);
        self::assertNotContains('192.0.2.0', $ex['ips'], 'a masked address is never excluded');
        $placements = array_column($answer['placements'], null, 'placement');
        self::assertSame(9, $placements['bcit-games.example']['likely']);
        self::assertStringContainsString('bcit Spring sale', $answer['request']['text']);
        self::assertStringContainsString('bcit running shoes', $answer['request']['text']);
        self::assertSame('2026-06-01', $answer['window']['first_click_day']);
    }

    /**
     * A /24 goes as one wildcard only when every address read in it is
     * excluded: a converting neighbour or a masked row (which stands for the
     * whole /24) keeps its three bot addresses listed one by one. The review
     * request counts the likely clicks' own conversions and says how many of
     * each address's clicks scored likely, and says the figures cover every
     * traffic source until one is picked.
     */
    public function testAWildcardNeverCoversAnAddressThatWasKept(): void
    {
        $bot = ['bot' => true];
        foreach (['203.0.113', '198.51.100', '192.0.2'] as $b => $block) {
            foreach ([11, 12, 13] as $k => $last) {
                self::click(self::ACCOUNT, self::ip("$block.$last"), self::NOON + $b * 1000 + $k * 100, $bot);
            }
        }
        // a buyer next to the first block's bots, with three sales and no flag
        $buyer = self::ip('203.0.113.50');
        foreach ([0, 3600, 7200] as $s) {
            self::click(self::ACCOUNT, $buyer, self::NOON + 3000 + $s, ['leads' => 1]);
        }
        // a masked row in the second block, a sale among its visitors
        self::click(self::ACCOUNT, self::ip('198.51.100.0'), self::NOON + 4000, ['leads' => 1]);
        // one address with three clicks, one of them likely; its sale is on a click that is not
        $mixed = self::ip('2001:db8:5::9');
        self::click(self::ACCOUNT, $mixed, self::NOON - 20000, $bot);
        self::click(self::ACCOUNT, $mixed, self::NOON - 16000);
        self::click(self::ACCOUNT, $mixed, self::NOON - 12000, ['leads' => 1]);

        $reports = new ReportsController(self::$db, self::ACCOUNT);
        $window = ['time_from' => '2026-06-01', 'time_to' => '2026-06-01'];
        $answer = $reports->botClicks($window);
        $ex = $answer['exclusions'];
        $rows = self::byAddress($answer);

        self::assertFalse($rows['2001:db8:5::9']['exclude'], 'a third of its clicks likely is not half');
        self::assertSame([['block' => '192.0.2.*', 'addresses' => 3]], $ex['wildcards'], 'only the block with nothing kept');
        self::assertNotContains('192.0.2.11', $ex['ips']);
        foreach (['203.0.113', '198.51.100'] as $block) {
            self::assertNotContains("$block.*", $ex['ips'], "$block.* would cover what was kept");
            foreach ([11, 12, 13] as $last) {
                self::assertContains("$block.$last", $ex['ips']);
            }
        }
        self::assertNotContains('203.0.113.50', $ex['ips']);
        self::assertNotContains('198.51.100.0', $ex['ips']);

        $s = $answer['summary'];
        self::assertSame(10, $s['likely']);
        self::assertSame(0, $s['likely_conversions'], 'no likely click converted');
        $text = $answer['request']['text'];
        self::assertStringContainsString('- Conversions from these clicks: 0', $text);
        self::assertStringContainsString('- 2001:db8:5::9: 1 of 3 clicks scored likely', $text);
        self::assertStringContainsString('- 203.0.113.11: 1 of 1 click scored likely', $text);

        self::assertTrue($answer['request']['all_traffic_sources']);
        self::assertStringContainsString('cover every traffic source you track, not only Google Ads', $text);
        self::assertStringContainsString('every traffic source', $ex['ip_note']);
        $none = $reports->botClicks($window + ['ppc_network_id' => 'none']);
        self::assertTrue($none['request']['all_traffic_sources'], 'the clicks with no traffic source are no platform\'s');
        $scoped = $reports->botClicks($window + ['ppc_account_id' => '99999999']);
        self::assertFalse($scoped['request']['all_traffic_sources']);
        self::assertStringNotContainsString('every traffic source', $scoped['request']['text']);
        self::assertStringNotContainsString('every traffic source', $scoped['exclusions']['ip_note']);
    }

    public function testPlacementsCanBeReadFromATrackingVariable(): void
    {
        $ip = self::ip('203.0.113.9');
        foreach ([0, 10, 20, 30, 40] as $s) {
            self::click(self::ACCOUNT, $ip, self::NOON + $s, ['bot' => true, 'c1' => 'site-123']);
        }
        self::click(self::ACCOUNT, self::ip('198.51.100.9'), self::NOON, ['c1' => 'site-456']);

        $answer = (new ReportsController(self::$db, self::ACCOUNT))->botClicks([
            'time_from' => '2026-06-01', 'time_to' => '2026-06-01', 'place_by' => 'c1', 'platform' => 'microsoft',
        ]);
        self::assertSame('c1', $answer['place_by']);
        self::assertSame(['bcit-site-123'], array_column($answer['placements'], 'placement'));
        self::assertTrue($answer['placements'][0]['exclude']);
        self::assertSame(['bcit-site-123'], $answer['exclusions']['placements']);
        self::assertSame('microsoft', $answer['request']['platform']);
    }

    public function testWithNoWindowTheLastThirtyDaysAreScored(): void
    {
        $now = time();
        self::click(self::ACCOUNT, self::ip('198.51.100.60'), $now - 2 * 86400, ['bot' => true]);
        self::click(self::ACCOUNT, self::ip('198.51.100.61'), $now - 60 * 86400, ['bot' => true]);

        $answer = (new ReportsController(self::$db, self::ACCOUNT))->botClicks([]);
        self::assertTrue($answer['period_defaulted']);
        self::assertSame(1, $answer['summary']['clicks'], 'the click two months ago is outside the last 30 days');
        self::assertSame('198.51.100.60', $answer['data'][0]['address']);
    }
}
