<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\AccountHealthController;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\SchemaInstaller;

/**
 * POST /reports/account-health on a real server (CLAUDE.md #9): the traffic
 * source's tracked sales are read through the reports' own keyword and
 * utm_campaign breakdowns over the export's dates, and take Google's place
 * where the match is sure. Another account's clicks, on its own source or
 * carrying this account's source id, are never counted; clicks outside the
 * window are not either; another account's source is refused by name.
 *
 * Skips unless a scratch database is configured (P202_TEST_DB_HOST,
 * P202_TEST_DB_PORT, P202_TEST_DB_USER, P202_TEST_DB_PASS, P202_TEST_DB_NAME);
 * it installs the schema there and writes users 6301 and 6302's rows.
 *
 * @group integration
 */
final class AccountHealthIntegrationTest extends TestCase
{
    private const int USER = 6301;
    private const int OTHER = 6302;

    /** The export of TrackedSalesTest: Google counts 10 conversions on 140 of spend. */
    private const string EXPORT = "Keyword report\n\"November 1, 2026 - November 30, 2026\"\n"
        . "Campaign,Ad group,Keyword,Match type,Status,Impr.,Clicks,Cost,Conversions\n"
        . "Roof,Leak,[roof leak],Exact match,Enabled,100,10,50.00,4\n"
        . "Roof,Leak,\"\"\"roof repair\"\"\",Phrase match,Enabled,100,10,40.00,2\n"
        . "Roof,Repair,roof repair,Broad match,Enabled,100,10,30.00,1\n"
        . "Gutters,Clean,gutter cleaning,Broad match,Enabled,100,10,20.00,3\n"
        . "Gutters,Clean,gutter guards,Broad match,Enabled,100,0,0.00,0\n";

    private static ?\mysqli $db = null;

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
            self::$db->query("DELETE FROM 202_ppc_accounts WHERE user_id = $u");
            self::$db->query("DELETE FROM 202_ppc_networks WHERE user_id = $u");
            self::$db->query("DELETE FROM 202_users WHERE user_id = $u");
        }
        foreach (self::$ids as $key => $id) {
            if (str_starts_with($key, 'kw:')) {
                self::$db->query("DELETE FROM 202_keywords WHERE keyword_id = $id");
            } elseif (str_starts_with($key, 'utm:')) {
                self::$db->query("DELETE FROM 202_utm_campaign WHERE utm_campaign_id = $id");
            }
        }
        self::$ids = [];
    }

    private static function insert(string $sql): int
    {
        self::q($sql);

        return (int) self::$db->insert_id;
    }

    private static function seed(): void
    {
        self::cleanUp();
        foreach ([self::USER, self::OTHER] as $u) {
            self::q("INSERT INTO 202_users SET user_id = $u, user_name = 'ah$u', user_email = 'ah$u@example.com',"
                . " user_dash_email = '', user_pass = 'x', user_timezone = 'UTC', user_time_register = 0, install_hash = '', user_hash = ''");
        }
        self::$ids['google'] = self::insert('INSERT INTO 202_ppc_networks SET user_id = ' . self::USER . ", ppc_network_name = 'Google Ads', ppc_network_time = 0");
        self::$ids['theirs'] = self::insert('INSERT INTO 202_ppc_networks SET user_id = ' . self::OTHER . ", ppc_network_name = 'Google', ppc_network_time = 0");
        foreach (['main' => 'Main', 'second' => 'Second'] as $key => $name) {
            self::$ids[$key] = self::insert('INSERT INTO 202_ppc_accounts SET user_id = ' . self::USER . ', ppc_network_id = ' . self::$ids['google']
                . ", ppc_account_name = '$name', ppc_account_time = 0");
        }
        foreach (['roof leak', 'roof repair', 'gutter cleaning'] as $keyword) {
            self::$ids["kw:$keyword"] = self::insert("INSERT INTO 202_keywords SET keyword = '$keyword'");
        }
        self::$ids['utm:Gutters'] = self::insert("INSERT INTO 202_utm_campaign SET utm_campaign = 'Gutters'");

        $inWindow = (new \DateTimeImmutable('2026-11-15 12:00:00', new \DateTimeZone('UTC')))->getTimestamp();
        $after = (new \DateTimeImmutable('2026-12-01 12:00:00', new \DateTimeZone('UTC')))->getTimestamp();
        $click = 0;
        $row = static function (int $user, int $network, int $account, string $keyword, int $utm, int $leads, float $income, int $time) use (&$click): void {
            $click++;
            self::q("INSERT INTO 202_dataengine SET user_id = $user, click_id = " . (630100 + $click)
                . ", click_time = $time, ppc_account_id = $account, ppc_network_id = $network, keyword_id = " . self::$ids["kw:$keyword"]
                . ", utm_campaign_id = $utm, clicks = 1, landing_page_id = 0, ip_id = 0, click_referer_site_url_id = 0, device_id = 0, c1_id = 0,"
                . ' utm_source_id = 0, rotator_id = 0, rule_id = 0,'
                . " click_out = 1, leads = $leads, click_lead = " . ($leads > 0 ? 1 : 0) . ', click_filtered = 0, click_bot = 0,'
                . " payout = 0, income = $income, cost = 0");
        };
        $google = self::$ids['google'];
        // [roof leak]: 9 clicks, no sale, on the main account.
        for ($i = 0; $i < 9; $i++) {
            $row(self::USER, $google, self::$ids['main'], 'roof leak', 0, 0, 0.0, $inWindow);
        }
        // roof repair: 9 sales on the second account; the text is in two places in the export.
        for ($i = 0; $i < 9; $i++) {
            $row(self::USER, $google, self::$ids['second'], 'roof repair', 0, 1, 100.0, $inWindow);
        }
        // gutter cleaning: 6 of Google's 10 clicks and one sale, under utm_campaign Gutters, on the main account.
        $row(self::USER, $google, self::$ids['main'], 'gutter cleaning', self::$ids['utm:Gutters'], 1, 50.0, $inWindow);
        for ($i = 0; $i < 5; $i++) {
            $row(self::USER, $google, self::$ids['main'], 'gutter cleaning', self::$ids['utm:Gutters'], 0, 0.0, $inWindow);
        }
        // After the export's dates: not counted.
        for ($i = 0; $i < 5; $i++) {
            $row(self::USER, $google, self::$ids['main'], 'gutter cleaning', self::$ids['utm:Gutters'], 1, 50.0, $after);
        }
        // Another account's sales, on its own source and carrying this account's source id: never counted.
        for ($i = 0; $i < 20; $i++) {
            $row(self::OTHER, self::$ids['theirs'], 0, 'roof leak', self::$ids['utm:Gutters'], 1, 99.0, $inWindow);
            $row(self::OTHER, $google, self::$ids['main'], 'roof leak', self::$ids['utm:Gutters'], 1, 99.0, $inWindow);
        }
    }

    public function testTrackedSalesTakeGooglesPlaceWhereTheMatchIsSure(): void
    {
        $answer = (new AccountHealthController(self::$db, self::USER, null, self::utc('2026-12-20 00:00:00')))->check(['export' => self::EXPORT, 'ppc_network_id' => self::$ids['google']])['data'];
        $t = $answer['tracked'];

        self::assertSame(['id' => self::$ids['google'], 'name' => 'Google Ads'], $t['traffic_source']);
        self::assertNull($t['ppc_account']);
        self::assertSame([
            'time_from' => '2026-11-01', 'time_to' => '2026-11-30', 'period' => null, 'from_export' => true,
            'time_zone' => 'UTC', 'time_zone_from' => 'prosper202', 'start' => self::utc('2026-11-01 00:00:00'), 'end' => self::utc('2026-11-30 23:59:59'),
            'sales_arrived_share' => 1.0, 'delay_basis' => 'preset',
        ], array_diff_key($t['window'], ['delay_median_days' => 0, 'sales_may_still_arrive' => 0]));
        self::assertFalse($t['window']['sales_may_still_arrive'], 'the 30 days\' delay window ended before the clicks');
        self::assertSame(['google' => 40.0, 'prosper202' => 24], $t['clicks'], 'this account\'s source clicks in the window, on both its accounts');
        self::assertSame([], $t['export_accounts']);
        self::assertTrue($t['conversions']['revenue_currency_matches']);
        self::assertSame(2, $t['keywords']['matched']);
        self::assertSame(2, $t['keywords']['in_several_places']);
        self::assertSame(0, $t['keywords']['too_few_clicks']);
        self::assertSame(0, $t['keywords']['too_many_clicks']);
        self::assertSame(1, $t['keywords']['not_found'], 'gutter guards: no click');
        self::assertSame(3, $t['keywords']['prosper202_rows']);
        self::assertFalse($t['keywords']['truncated']);
        self::assertSame(['matched_by_utm_campaign' => 1, 'matched_by_keywords' => 0, 'not_matched' => 1], array_intersect_key($t['campaigns'], array_flip(['matched_by_utm_campaign', 'matched_by_keywords', 'not_matched'])));
        // Roof keeps its keywords' mix (0 tracked + 2 + 1 Google's); Gutters takes utm_campaign Gutters' 1 sale.
        self::assertSame(10.0, (float) $t['conversions']['google']);
        self::assertSame(4.0, (float) $t['conversions']['used']);
        self::assertSame([7.0, 1.0], [$t['conversions']['matched_google'], $t['conversions']['matched_tracked']]);
        self::assertSame(10, $t['conversions']['prosper202_total']);
        self::assertSame(950.0, $t['conversions']['prosper202_revenue']);
        self::assertSame(['account' => 'mixed', 'campaigns' => 'mixed', 'keywords' => 'mixed', 'search_terms' => 'google'], $t['judged_on']);

        $byId = array_column($answer['checks'], null, 'id');
        self::assertSame('mixed', $byId['kw-waste']['judged_on']);
        // [roof leak]'s 0 tracked on $50 against Google's rate elsewhere is
        // no more than chance across the keywords; the check on Google's own
        // conversion tracking reads Google's 140 / 10.
        self::assertSame('pass', $byId['kw-waste']['status'], (string) $byId['kw-waste']['evidence']);
        self::assertSame('google', $byId['conv-any']['judged_on']);
        self::assertStringContainsString('$14.00 each', $byId['conv-any']['evidence']);
        self::assertSame(140.0, $answer['totals']['cost']);
        self::assertSame(10.0, (float) $answer['totals']['conversions']);
        // 1 sale tracked where Google counted 7 on the same keywords.
        self::assertSame('fix', $byId['tracked-gap']['status']);
        self::assertStringStartsWith('1 sale tracked against Google\'s 7 conversions on the 2 keywords matched.', (string) $byId['tracked-gap']['evidence']);
    }

    /**
     * The controller hands "the dates end this week" to the waste checks:
     * [roof leak] spent $400 with Google's 4 conversions and none of the 9
     * clicks Prosper202 saw sold. Read on 20 December it is to pause; on 16
     * November, a day after the clicks, when most of their sales are still
     * expected to arrive, it is to review, with both counts named.
     */
    public function testAKeywordGoogleCreditsIsToReviewWhileSalesMayStillArrive(): void
    {
        $export = "Keyword report\n\"November 1, 2026 - November 30, 2026\"\n"
            . "Campaign,Ad group,Keyword,Match type,Status,Impr.,Clicks,Cost,Conversions\n"
            . "Roof,Leak,[roof leak],Exact match,Enabled,100,10,400.00,4\n"
            . "Roof,Repair,roof repair,Exact match,Enabled,100,10,50.00,9\n"
            . "Gutters,Clean,gutter cleaning,Broad match,Enabled,100,10,20.00,3\n";
        $kwWaste = static function (string $now) use ($export): array {
            $answer = (new AccountHealthController(self::$db, self::USER, null, self::utc($now)))
                ->check(['export' => $export, 'ppc_network_id' => self::$ids['google']])['data'];
            $byId = array_column($answer['checks'], null, 'id');
            self::assertNotSame('fix', $byId['tracked-gap']['status'], 'the gap itself passes: 10 of Google\'s 16');

            return $byId['kw-waste'];
        };

        $settled = $kwWaste('2026-12-20 00:00:00');
        self::assertSame('fix', $settled['status']);
        self::assertSame(['[roof leak] (exact): $400, 0 conversions where 63.2 were expected, Roof > Leak'], $settled['items']);

        $late = $kwWaste('2026-11-16 12:00:00');
        self::assertSame('review', $late['status']);
        self::assertSame(['[roof leak] (exact): $400, 0 conversions where 63.2 were expected, Roof > Leak (review first: 0 tracked; Google counted 4)'], $late['items']);
        self::assertNull($late['copy']);
        self::assertStringContainsString('may still arrive', (string) $late['fix']);
    }

    private static function utc(string $time): int
    {
        return (new \DateTimeImmutable($time, new \DateTimeZone('UTC')))->getTimestamp();
    }

    /**
     * Whether the dates' sales can all be in is read from the share of
     * their clicks' sales the click-to-sale delay expects by now (the late
     * sales curve; with no sales measured, its assumed 'days' delay): a day
     * after the clicks most are still to come, three weeks after all are.
     */
    public function testWhetherSalesMayStillArriveFollowsTheClickToSaleDelay(): void
    {
        $window = static fn (string $now): array => (new AccountHealthController(self::$db, self::USER, null, self::utc($now)))
            ->check(['export' => self::EXPORT, 'ppc_network_id' => self::$ids['google']])['data']['tracked']['window'];

        $dayAfter = $window('2026-11-16 12:00:00');
        self::assertTrue($dayAfter['sales_may_still_arrive']);
        self::assertSame('preset', $dayAfter['delay_basis'], 'no sale of this source has a 30-day history yet');
        self::assertLessThan(0.95, $dayAfter['sales_arrived_share']);
        self::assertGreaterThan(0.0, $dayAfter['sales_arrived_share']);
        self::assertFalse($window('2026-12-07 12:00:00')['sales_may_still_arrive']);
    }

    /**
     * The export's dates are the Google Ads account's days: with
     * export_time_zone they are read in that zone, and Prosper202's clicks
     * are counted over those instants.
     */
    public function testTheExportsDatesAreReadInItsZone(): void
    {
        $w = (new AccountHealthController(self::$db, self::USER, null, self::utc('2026-12-20 00:00:00')))
            ->check(['export' => self::EXPORT, 'ppc_network_id' => self::$ids['google'], 'export_time_zone' => 'Pacific/Kiritimati'])['data']['tracked']['window'];

        self::assertSame(['Pacific/Kiritimati', 'export_time_zone'], [$w['time_zone'], $w['time_zone_from']]);
        self::assertSame(self::utc('2026-10-31 10:00:00'), $w['start']);
        self::assertSame(self::utc('2026-11-30 09:59:59'), $w['end']);
    }

    /**
     * With no ppc_account_id, the account the export names (its Account
     * column) is the one whose sales are read: Second's 9 sales on roof
     * repair, not Main's. A name that is none of the source's accounts
     * leaves every account read.
     */
    public function testTheAccountTheExportNamesIsTheOneRead(): void
    {
        $named = static fn (string $account): array => (new AccountHealthController(self::$db, self::USER))->check([
            'export' => str_replace("Campaign,Ad group,", "Account,Campaign,Ad group,", preg_replace('/^(Roof|Gutters),/m', "$account,$1,", self::EXPORT)),
            'ppc_network_id' => self::$ids['google'],
        ])['data']['tracked'];

        $second = $named(' second ');
        self::assertSame(['id' => self::$ids['second'], 'name' => 'Second', 'from' => 'export'], $second['ppc_account']);
        self::assertSame(['second'], $second['export_accounts']);
        self::assertSame(9, $second['conversions']['prosper202_total']);
        self::assertSame(9, $second['clicks']['prosper202']);

        $other = $named('Brand');
        self::assertNull($other['ppc_account']);
        self::assertSame(10, $other['conversions']['prosper202_total']);
    }

    /** Revenue in another currency than the export's never stands for Google's conversion value, and the answer says so. */
    public function testRevenueInAnotherCurrencyIsSaidAndNotUsed(): void
    {
        $t = (new AccountHealthController(self::$db, self::USER))->check([
            'export' => str_replace(',Cost,Conversions', ',Cost (EUR),Conversions', self::EXPORT),
            'ppc_network_id' => self::$ids['google'],
        ])['data'];
        self::assertSame('EUR', $t['currency']);
        self::assertFalse($t['tracked']['conversions']['revenue_currency_matches']);
        self::assertSame('USD', $t['tracked']['conversions']['revenue_currency']);
    }

    public function testOneAccountAndOtherDatesNarrowTheSales(): void
    {
        $controller = new AccountHealthController(self::$db, self::USER);
        $main = $controller->check(['export' => self::EXPORT, 'ppc_network_id' => self::$ids['google'], 'ppc_account_id' => self::$ids['main']])['data']['tracked'];
        self::assertSame(['id' => self::$ids['main'], 'name' => 'Main', 'from' => 'request'], $main['ppc_account']);
        self::assertSame(1, $main['conversions']['prosper202_total'], 'roof repair\'s sales are on the second account');

        $december = $controller->check(['export' => self::EXPORT, 'ppc_network_id' => self::$ids['google'], 'time_from' => '2026-12-01', 'time_to' => '2026-12-01'])['data']['tracked'];
        self::assertFalse($december['window']['from_export']);
        self::assertSame(5, $december['conversions']['prosper202_total']);
    }

    public function testAnotherAccountsSourceIsRefused(): void
    {
        try {
            (new AccountHealthController(self::$db, self::USER))->check(['export' => self::EXPORT, 'ppc_network_id' => self::$ids['theirs']]);
            self::fail('accepted another account\'s traffic source');
        } catch (ValidationException $e) {
            self::assertStringContainsString('No traffic source ' . self::$ids['theirs'] . ' in this account', $e->getFieldErrors()['ppc_network_id'] ?? '');
        }
    }

    public function testTheSourceListIsTheAccountsOwn(): void
    {
        $sources = (new AccountHealthController(self::$db, self::USER))->sources();

        self::assertSame([[
            'id' => self::$ids['google'],
            'name' => 'Google Ads',
            'accounts' => [['id' => self::$ids['main'], 'name' => 'Main'], ['id' => self::$ids['second'], 'name' => 'Second']],
        ]], $sources);
    }

    public function testAMalformedWindowIsRefusedByTheReportsRule(): void
    {
        try {
            (new AccountHealthController(self::$db, self::USER))->check(['export' => self::EXPORT, 'ppc_network_id' => self::$ids['google'], 'time_from' => 'November']);
            self::fail('accepted an unreadable date');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('time_from', $e->getFieldErrors(), $e->getMessage());
        }
    }
}
