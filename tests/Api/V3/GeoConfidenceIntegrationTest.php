<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\ReportsController;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\SchemaInstaller;
use Prosper202\Report\Geo\GeoConfidence;
use Prosper202\Report\LateSales\LagCurve;
use Prosper202\Report\LateSales\LateSalesEstimate;

/**
 * GET /reports/geo run as SQL on a real server (CLAUDE.md #9): each
 * location's sums are the account's alone, the judgement is GeoConfidence's
 * on those sums, an unplaced location is summed apart and judged nowhere, a
 * location with neither cost nor a sale is left out, and regions and cities
 * are named with their country.
 *
 * Skips unless a scratch database is configured (P202_TEST_DB_HOST,
 * P202_TEST_DB_PORT, P202_TEST_DB_USER, P202_TEST_DB_PASS, P202_TEST_DB_NAME);
 * it installs the schema there and writes users 6131 to 6142's rows.
 *
 * @group integration
 */
final class GeoConfidenceIntegrationTest extends TestCase
{
    private const USER = 6131;
    private const OTHER = 6132;
    private const NO_SALES = 6133;
    private const NO_INCOME = 6134;
    private const UNPLACED = 6135;
    private const CORRECTED = 6136;
    private const MOVED = 6137;
    private const LATE = 6138;
    private const PRICED = 6139;
    private const SAME_NAME = 6140;
    private const FREE_BEFORE = 6141;
    private const CROWDED_BEFORE = 6142;
    private const USERS = [self::USER, self::OTHER, self::NO_SALES, self::NO_INCOME, self::UNPLACED, self::CORRECTED, self::MOVED,
        self::LATE, self::PRICED, self::SAME_NAME, self::FREE_BEFORE, self::CROWDED_BEFORE];
    /** Regions CROWDED_BEFORE's week before is spread over, one more than an answer lists. */
    private const CROWD = 'Crowd region ';
    /** MOVED's two weeks: this one ends at WEEK_END, the one before it a week earlier. */
    private const WEEK_END = 1_700_000_000;

    private const STRICT = "SET SESSION sql_mode='ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,"
        . "ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'";

    private static ?\mysqli $db = null;

    /** @var array<string, int> country code => id */
    private static array $countries = [];
    /** @var array<string, int> */
    private static array $regions = [];
    /** @var array<string, int> */
    private static array $cities = [];
    /** LATE's seeding time, its traffic source and its last click id. */
    private static int $lateNow = 0;
    private static int $lateSource = 0;
    private static int $lateClick = 613500;
    /** When seed() placed its clicks. */
    private static int $seededAt = 0;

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
        $db->query(self::STRICT);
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
        foreach (self::$countries as $id) {
            self::$db->query("DELETE FROM 202_locations_country WHERE country_id = $id");
        }
        foreach (self::$regions as $id) {
            self::$db->query("DELETE FROM 202_locations_region WHERE region_id = $id");
        }
        self::$db->query("DELETE FROM 202_locations_region WHERE region_name LIKE '" . self::CROWD . "%'");
        foreach (self::$cities as $id) {
            self::$db->query("DELETE FROM 202_locations_city WHERE city_id = $id");
        }
        foreach (self::USERS as $u) {
            self::$db->query("DELETE FROM 202_conversion_logs WHERE user_id = $u");
            self::$db->query("DELETE FROM 202_ppc_networks WHERE user_id = $u");
            self::$db->query("DELETE FROM 202_dataengine WHERE user_id = $u");
            self::$db->query("DELETE FROM 202_users WHERE user_id = $u");
        }
        self::$countries = self::$regions = self::$cities = [];
    }

    private static function seed(): void
    {
        self::cleanUp();
        foreach (self::USERS as $u) {
            self::q("INSERT INTO 202_users SET user_id = $u, user_name = 'geo$u',"
                . " user_email = 'geo$u@example.com', user_dash_email = '', user_pass = 'x',"
                . " user_timezone = 'UTC', user_time_register = 0, install_hash = '', user_hash = ''");
        }
        foreach ([
            'G1' => 'Geoland', 'L1' => 'Lossland', 'M1' => 'Midland', 'T1' => 'Tinyland',
            'Z1' => 'Zeroland', 'non' => 'Unknown country',
        ] as $code => $name) {
            self::q("INSERT INTO 202_locations_country SET country_code = '$code', country_name = '$name'");
            self::$countries[$code] = (int) self::$db->insert_id;
        }
        foreach (['North' => 'G1', 'South' => 'G1', 'Unknown region' => 'G1', 'Lostregion' => 'non', 'Elsewhere' => 'M1'] as $name => $code) {
            self::q("INSERT INTO 202_locations_region SET main_country_id = " . self::$countries[$code] . ", region_name = '$name'");
            self::$regions[$name] = (int) self::$db->insert_id;
        }
        self::q("INSERT INTO 202_locations_city SET main_country_id = " . self::$countries['G1'] . ", city_name = 'Capital'");
        self::$cities['Capital'] = (int) self::$db->insert_id;
        self::q("INSERT INTO 202_locations_city SET main_country_id = " . self::$countries['non'] . ", city_name = 'Lostcity'");
        self::$cities['Lostcity'] = (int) self::$db->insert_id;

        $now = time() - 3600;
        self::$seededAt = $now;
        $click = 0;
        $placedAt = static function (int $user, int $countryId, int $regionId, int $cityId, float $cost, int $leads, float $income, ?int $at = null)
            use (&$click, $now): void {
            $click++;
            $clickId = 613100 + $click;
            $at ??= $now;
            self::q("INSERT INTO 202_dataengine SET user_id = $user, click_id = $clickId"
                . ", click_time = $at, ppc_account_id = 1, keyword_id = 0, clicks = 10,"
                . " country_id = $countryId, region_id = $regionId, city_id = $cityId,"
                . ' landing_page_id = 0, ip_id = 0, click_referer_site_url_id = 0, device_id = 0, c1_id = 0,'
                . ' utm_source_id = 0, rotator_id = 0, rule_id = 0,'
                . " click_out = 1, leads = $leads, click_lead = 0, click_filtered = 0, click_bot = 0,"
                . " payout = 0, income = $income, cost = $cost");
            if ($income !== 0.0) {
                self::q("INSERT INTO 202_conversion_logs SET user_id = $user, click_id = $clickId, campaign_id = 1,"
                    . " click_payout = $income, click_time = $at, conv_time = $at, currency = 'USD', payable = 1,"
                    . " time_difference = '', pixel_type = 0, user_agent = '', dedupe_key = 'geo-$clickId'");
            }
        };
        $row = static function (int $user, string $code, string $region, float $cost, int $leads, float $income)
            use ($placedAt): void {
            $cityId = $region === 'North' ? self::$cities['Capital'] : 0;
            $placedAt($user, self::$countries[$code], self::$regions[$region] ?? 0, $cityId, $cost, $leads, $income);
        };
        // Geoland's two rows split over two regions; Lossland's sales are few.
        $row(self::USER, 'G1', 'North', 600.0, 40, 2000.0);
        $row(self::USER, 'G1', 'South', 400.0, 20, 1000.0);
        $row(self::USER, 'L1', '', 1000.0, 2, 100.0);
        $row(self::USER, 'M1', '', 1000.0, 30, 1500.0);
        $row(self::USER, 'T1', '', 5.0, 0, 0.0);
        $row(self::USER, 'Z1', '', 0.0, 0, 0.0);
        $row(self::USER, 'non', 'Unknown region', 50.0, 1, 50.0);
        // Another account's sales in Lossland: never in USER's answer.
        $row(self::OTHER, 'L1', '', 10.0, 500, 9000.0);
        $row(self::NO_SALES, 'G1', 'North', 100.0, 0, 0.0);
        $row(self::NO_INCOME, 'G1', 'North', 100.0, 3, 0.0);
        // Unplaced three ways: no location at all (ids 0), a region and city
        // GeoIP named in no known country, and a region row that is gone.
        $row(self::UNPLACED, 'G1', 'North', 200.0, 10, 500.0);
        $placedAt(self::UNPLACED, 0, 0, 0, 30.0, 1, 40.0);
        $placedAt(self::UNPLACED, self::$countries['non'], self::$regions['Lostregion'], self::$cities['Lostcity'], 20.0, 1, 25.0);
        $placedAt(self::UNPLACED, self::$countries['G1'], 987654321, 0, 5.0, 0, 0.0);
        // A correction larger than Lossland's sale leaves its income below 0,
        // and Zeroland's sales carry no cost.
        $row(self::CORRECTED, 'G1', 'North', 600.0, 40, 2000.0);
        $row(self::CORRECTED, 'M1', '', 500.0, 20, 1000.0);
        $row(self::CORRECTED, 'L1', '', 300.0, 1, -20.0);
        $row(self::CORRECTED, 'Z1', '', 0.0, 5, 60.0);
        // One Capital row, visited from two regions; the account spends more than it earns.
        $placedAt(self::SAME_NAME, self::$countries['G1'], self::$regions['North'], self::$cities['Capital'], 600.0, 40, 400.0);
        $placedAt(self::SAME_NAME, self::$countries['G1'], self::$regions['South'], self::$cities['Capital'], 400.0, 10, 100.0);
        $placedAt(self::SAME_NAME, self::$countries['G1'], self::$regions['Unknown region'], self::$cities['Capital'], 100.0, 5, 50.0);
        // No region, one whose row is gone, and one of another country: all region unknown.
        $placedAt(self::SAME_NAME, self::$countries['G1'], 0, self::$cities['Capital'], 50.0, 2, 20.0);
        $placedAt(self::SAME_NAME, self::$countries['G1'], 987654321, self::$cities['Capital'], 25.0, 1, 10.0);
        $placedAt(self::SAME_NAME, self::$countries['G1'], self::$regions['Elsewhere'], self::$cities['Capital'], 5.0, 0, 0.0);
        // The day before, North sold far better than South.
        $placedAt(self::SAME_NAME, self::$countries['G1'], self::$regions['North'], self::$cities['Capital'], 600.0, 60, 1200.0, $now - 86400);
        $placedAt(self::SAME_NAME, self::$countries['G1'], self::$regions['South'], self::$cities['Capital'], 600.0, 1, 10.0, $now - 86400);
        // Lossland sold as Midland does the week before, and went quiet in this one.
        foreach ([
            [self::WEEK_END - 3600, ['G1' => [1000.0, 60], 'L1' => [1000.0, 2], 'M1' => [1000.0, 30]]],
            [self::WEEK_END - 7 * 86400 - 3600, ['G1' => [1000.0, 60], 'L1' => [1000.0, 30], 'M1' => [1000.0, 30], 'T1' => [500.0, 15]]],
        ] as [$at, $countries]) {
            foreach ($countries as $code => [$cost, $leads]) {
                $placedAt(self::MOVED, self::$countries[$code], 0, 0, $cost, $leads, $leads * 50.0, $at);
            }
        }
        // This week sells with income; the week before has one free sign-up, a sale worth nothing.
        foreach (['G1' => [1000.0, 60], 'L1' => [1000.0, 2], 'M1' => [1000.0, 30]] as $code => [$cost, $leads]) {
            $at = self::WEEK_END - 3600;
            $placedAt(self::FREE_BEFORE, self::$countries[$code], 0, 0, $cost, $leads, $leads * 50.0, $at);
        }
        $placedAt(self::FREE_BEFORE, self::$countries['G1'], 0, 0, 1.0, 1, 0.0, self::WEEK_END - 7 * 86400 - 3600);
        self::seedCrowdedBefore();
        self::seedLate();
        self::seedPriced();
    }

    /**
     * CROWDED_BEFORE: two regions this week, and the week before spread over
     * more regions than one answer lists.
     */
    private static function seedCrowdedBefore(): void
    {
        $at = self::WEEK_END - 7 * 86400 - 3600;
        $regions = [];
        for ($i = 0; $i <= ReportsController::GEO_MAX_LOCATIONS; $i++) {
            $regions[] = '(' . self::$countries['G1'] . ", '" . self::CROWD . "$i')";
        }
        self::q('INSERT INTO 202_locations_region (main_country_id, region_name) VALUES ' . implode(', ', $regions));
        self::q('INSERT INTO 202_dataengine (user_id, click_id, click_time, ppc_account_id, keyword_id, clicks,'
            . ' country_id, region_id, city_id, landing_page_id, ip_id, click_referer_site_url_id, device_id, c1_id,'
            . ' utm_source_id, rotator_id, rule_id, click_out, leads, click_lead, click_filtered, click_bot, payout,'
            . ' income, cost)'
            . ' SELECT ' . self::CROWDED_BEFORE . ', 61420000 + region_id, ' . $at . ', 1, 0, 1, main_country_id,'
            . ' region_id, 0, 0, 0, 0, 0, 0, 0, 0, 0, 1, 0, 0, 0, 0, 0, 0, 1'
            . " FROM 202_locations_region WHERE region_name LIKE '" . self::CROWD . "%'");
        $click = 61419000;
        foreach (['North' => [600.0, 40], 'South' => [400.0, 10]] as $region => [$cost, $leads]) {
            $click++;
            self::q('INSERT INTO 202_dataengine SET user_id = ' . self::CROWDED_BEFORE . ", click_id = $click,"
                . ' click_time = ' . (self::WEEK_END - 3600) . ', ppc_account_id = 1, keyword_id = 0, clicks = 10,'
                . ' country_id = ' . self::$countries['G1'] . ', region_id = ' . self::$regions[$region] . ','
                . ' city_id = 0, landing_page_id = 0, ip_id = 0, click_referer_site_url_id = 0, device_id = 0,'
                . ' c1_id = 0, utm_source_id = 0, rotator_id = 0, rule_id = 0, click_out = 1,'
                . " leads = $leads, click_lead = 0, click_filtered = 0, click_bot = 0, payout = 0, income = 0,"
                . " cost = $cost");
        }
    }

    /**
     * PRICED: traffic source account 7 records one CPC on every click,
     * account 8 records cost only on clicks with a sale, and account 9 a
     * CPC that varies.
     */
    private static function seedPriced(): void
    {
        $at = time() - 40 * 86400;
        $click = 613900;
        $one = static function (int $account, string $code, float $cost, int $leads) use (&$click, $at): void {
            $click++;
            self::q('INSERT INTO 202_dataengine SET user_id = ' . self::PRICED . ", click_id = $click, click_time = $at,"
                . " ppc_account_id = $account, keyword_id = 0, clicks = 1, country_id = " . self::$countries[$code] . ','
                . ' region_id = 0, city_id = 0, landing_page_id = 0, ip_id = 0, click_referer_site_url_id = 0, device_id = 0,'
                . ' c1_id = 0, utm_source_id = 0, rotator_id = 0, rule_id = 0, click_out = 1,'
                . " leads = $leads, click_lead = $leads, click_filtered = 0, click_bot = 0, payout = 0,"
                . ' income = ' . ($leads * 50) . ", cost = $cost");
        };
        for ($i = 0; $i < 40; $i++) {
            $one(7, $i % 2 === 0 ? 'G1' : 'M1', 0.5, $i % 4 === 0 ? 1 : 0);
        }
        for ($i = 0; $i < 30; $i++) {
            $one(8, 'G1', $i < 10 ? 2.0 : 0.0, $i < 10 ? 1 : 0);
        }
        for ($i = 0; $i < 30; $i++) {
            $one(9, 'L1', 0.4 + $i / 100, $i % 3 === 0 ? 1 : 0);
        }
    }

    /** One LATE click from its traffic source; returns its id. */
    private static function lateClick(string $code, int $at, float $cost, int $leads, float $income): int
    {
        $id = ++self::$lateClick;
        self::q('INSERT INTO 202_dataengine SET user_id = ' . self::LATE . ", click_id = $id, click_time = $at,"
            . ' ppc_network_id = ' . self::$lateSource . ', ppc_account_id = 0, keyword_id = 0, clicks = 1,'
            . ' country_id = ' . self::$countries[$code] . ', region_id = 0, city_id = 0,'
            . ' landing_page_id = 0, ip_id = 0, click_referer_site_url_id = 0, device_id = 0, c1_id = 0,'
            . ' utm_source_id = 0, rotator_id = 0, rule_id = 0,'
            . " click_out = 1, leads = $leads, click_lead = " . min(1, $leads) . ', click_filtered = 0, click_bot = 0,'
            . " payout = 0, income = $income, cost = $cost");

        return $id;
    }

    /** A conversion row on a click; a reversal names the row it reverses. Returns its id. */
    private static function conversion(int $click, int $at, float $amount, ?int $reverses = null, int $user = self::LATE, int $deleted = 0): int
    {
        self::q("INSERT INTO 202_conversion_logs SET click_id = $click, campaign_id = 0, click_payout = $amount,"
            . " user_id = $user, click_time = $at, conv_time = $at, time_difference = '', pixel_type = 0,"
            . " user_agent = '', dedupe_key = '" . ($reverses === null ? 'sale' : 'refund') . "-$click-$user',"
            . ' reverses_conv_id = ' . ($reverses ?? 'NULL') . ", deleted = $deleted, payable = 1");

        return (int) self::$db->insert_id;
    }

    /**
     * LATE: a traffic source whose sales come ten days after the click
     * (40 of them, measured on clicks old enough), then a window of recent
     * clicks: Lossland's only a day old, and five of Midland's sales
     * refunded to nothing beside three that were kept.
     */
    private static function seedLate(): void
    {
        $day = 86400;
        self::$lateNow = $now = time();
        self::q('INSERT INTO 202_ppc_networks SET user_id = ' . self::LATE . ", ppc_network_name = 'Slow Source', ppc_network_time = 0");
        self::$lateSource = (int) self::$db->insert_id;
        for ($i = 0; $i < 40; $i++) {
            $at = $now - 40 * $day + $i * 60;
            $click = self::lateClick('T1', $at, 1.0, 1, 50.0);
            self::conversion($click, $at + 10 * $day, 50.0);
        }

        self::lateClick('G1', $now - 15 * $day, 500.0, 25, 1250.0);
        self::lateClick('G1', $now - 2 * $day, 500.0, 5, 250.0);
        self::lateClick('L1', $now - $day, 1000.0, 2, 100.0);
        self::lateClick('M1', $now - 19 * $day, 1000.0, 30, 1500.0);
        $at = $now - 18 * $day;
        for ($i = 0; $i < 5; $i++) {
            // Refunded in full: still a lead, no value left.
            $click = self::lateClick('M1', $at, 1.0, 1, 0.0);
            self::conversion($click, $at + 60, 50.0, self::conversion($click, $at, 50.0));
        }
        // Kept: a part refund, and two sales worth nothing whose reversal
        // does not count, one deleted and one another account's.
        $click = self::lateClick('M1', $at, 1.0, 1, 30.0);
        self::conversion($click, $at + 60, -20.0, self::conversion($click, $at, 50.0));
        $click = self::lateClick('M1', $at, 1.0, 1, 0.0);
        self::conversion($click, $at + 60, 0.0, self::conversion($click, $at, 0.0), deleted: 1);
        $click = self::lateClick('M1', $at, 1.0, 1, 0.0);
        self::conversion($click, $at + 60, 0.0, self::conversion($click, $at, 0.0), self::OTHER);
    }

    /**
     * The answer as of $now: by default two months on, when every seeded
     * click's sales have had time to come in.
     *
     * @return array<string, mixed>
     */
    private function geo(array $params, int $user = self::USER, ?int $now = null): array
    {
        return (new ReportsController(self::$db, $user))->geo($params, $now ?? time() + 60 * 86400);
    }

    /** @return array<string, array<string, mixed>> */
    private static function byLocation(array $answer): array
    {
        return array_column($answer['data'], null, 'location');
    }

    public function testCountriesAreTheAccountsSumsJudgedAsTheModelJudgesThem(): void
    {
        $answer = $this->geo([]);
        $rows = self::byLocation($answer);

        self::assertSame('country', $answer['level']);
        self::assertTrue($answer['judged']);
        self::assertNull($answer['not_judged_because']);
        self::assertSame(['Geoland', 'Lossland', 'Midland', 'Tinyland'], array_keys($rows) === [] ? [] : self::sorted(array_keys($rows)));
        self::assertSame(1000.0, $rows['Geoland']['total_cost']);
        self::assertSame(60, $rows['Geoland']['total_leads']);
        self::assertSame(2, $rows['Lossland']['total_leads'], "the other account's sales are not counted");
        self::assertSame('L1', $rows['Lossland']['country_code']);
        self::assertNull($rows['Lossland']['country_name']);

        $want = GeoConfidence::judge([
            ['key' => 'Geoland', 'cost' => 1000.0, 'sales' => 60.0, 'income' => 3000.0],
            ['key' => 'Lossland', 'cost' => 1000.0, 'sales' => 2.0, 'income' => 100.0],
            ['key' => 'Midland', 'cost' => 1000.0, 'sales' => 30.0, 'income' => 1500.0],
            ['key' => 'Tinyland', 'cost' => 5.0, 'sales' => 0.0, 'income' => 0.0],
        ], 'cpa', null, 0.5, (float) $answer['model']['dispersion']);
        self::assertSame(array_keys($want['rows']), array_column($answer['data'], 'location'), 'served in the model\'s order');
        foreach ($want['rows'] as $location => $j) {
            self::assertSame($j['class'], $rows[$location]['class'], $location);
            self::assertEqualsWithDelta($j['bid_adjustment'], $rows[$location]['bid_adjustment'], 1e-4, $location);
            self::assertEqualsWithDelta($j['chance_beats_target'], $rows[$location]['chance_beats_target'], 1e-4, $location);
        }
        self::assertSame('scale', $rows['Geoland']['class']);
        self::assertSame('early', $rows['Tinyland']['class']);
        self::assertContains($rows['Lossland']['class'], ['pull', 'exclude']);
        self::assertEqualsWithDelta($want['model']['target'], $answer['model']['target'], 1e-6);
        self::assertSame(92.0, $answer['model']['account_sales'], 'the page says how many of the sales it needs');
        self::assertSame(GeoConfidence::MIN_ACCOUNT_SALES, $answer['model']['min_account_sales']);
        self::assertSame('account', $answer['model']['shrunk_toward'], 'countries toward the account');
        self::assertGreaterThanOrEqual(1.0, $answer['model']['dispersion']);
        self::assertNull($answer['exports_withheld_because'], 'one traffic source account');
        self::assertSame(['locations' => 1, 'total_clicks' => 10, 'total_cost' => 50.0, 'total_leads' => 1,
            'refunded_sales' => 0, 'kept_sales' => 1, 'total_income' => 50.0], $answer['unplaced']);
        self::assertSame(1.0, $rows['Geoland']['arrived'], 'two months on, every sale has had time');
        self::assertSame(0.0, $rows['Geoland']['sales_to_come']);
        self::assertStringContainsString("Geoland\t+", (string) $answer['exports']['google_ads']);
    }

    public function testRegionsAndCitiesAreNamedWithTheirCountry(): void
    {
        $regions = self::byLocation($this->geo(['level' => 'region']));
        self::assertSame(['North, Geoland', 'South, Geoland'], self::sorted(array_keys($regions)));
        self::assertSame('G1', $regions['North, Geoland']['country_code']);
        self::assertSame('Geoland', $regions['North, Geoland']['country_name']);
        self::assertSame(600.0, $regions['North, Geoland']['total_cost']);

        $cities = $this->geo(['level' => 'city']);
        self::assertSame(['Capital, North, Geoland'], array_column($cities['data'], 'location'));
        self::assertSame(40, $cities['data'][0]['total_leads']);
        self::assertSame('North', $cities['data'][0]['region_name']);
        self::assertSame(self::$regions['North'], $cities['data'][0]['region_id']);
        self::assertNull($regions['North, Geoland']['region_name'], 'a region row names no region of its own');
    }

    /**
     * A city row is kept by name and country, so clicks from two regions
     * share it: each region is its own location, named with it, its cost
     * waiting for its own sales; a region GeoIP could not name leaves the
     * city as it is. An account spending more than it earns is judged
     * against break-even, so none of it is scaled.
     */
    public function testACityNameInTwoRegionsIsTwoLocations(): void
    {
        $day = ['time_from' => (string) (self::$seededAt - 43200), 'time_to' => (string) (self::$seededAt + 43199)];
        $answer = $this->geo($day + ['level' => 'city', 'metric' => 'roas'], self::SAME_NAME);
        $cities = self::byLocation($answer);
        self::assertSame(['Capital, Geoland', 'Capital, North, Geoland', 'Capital, South, Geoland'], self::sorted(array_keys($cities)));
        self::assertSame(600.0, $cities['Capital, North, Geoland']['total_cost']);
        self::assertSame(400.0, $cities['Capital, South, Geoland']['total_cost']);
        self::assertSame('South', $cities['Capital, South, Geoland']['region_name']);
        self::assertSame(self::$cities['Capital'], $cities['Capital, South, Geoland']['id']);
        self::assertNull($cities['Capital, Geoland']['region_id']);
        self::assertNull($cities['Capital, Geoland']['region_name']);
        self::assertSame(180.0, $cities['Capital, Geoland']['total_cost'], 'every click with no known region of its own country is one row');
        self::assertSame('break_even', $answer['model']['target_basis']);
        self::assertSame(1.0, $answer['model']['target']);
        self::assertSame([], array_keys(array_filter($cities, static fn (array $c): bool => $c['class'] === 'scale')));
        // Geoland has regions, so its row with none holds every Capital whose region GeoIP did not know.
        self::assertSame('exclude', $cities['Capital, Geoland']['class']);
        self::assertStringContainsString('Capital, South, Geoland', (string) $answer['exports']['exclusions']);
        foreach ($answer['exports'] as $list) {
            self::assertNotContains('Capital, Geoland', explode("\n", (string) $list), 'not one place to bid on');
        }
        self::assertTrue($cities['Capital, Geoland']['ambiguous']);
        self::assertFalse($cities['Capital, North, Geoland']['ambiguous']);
        self::assertSame('country', $answer['model']['shrunk_toward'], 'each city toward its own country');

        $recent = self::byLocation($this->geo($day + ['level' => 'city', 'metric' => 'roas'], self::SAME_NAME, time()));
        foreach (['Capital, North, Geoland', 'Capital, South, Geoland'] as $where) {
            self::assertLessThan(1.0, $recent[$where]['arrived'], "$where: an hour-old click's sales are still to come");
        }
        $then = self::byLocation($this->geo(
            ['time_from' => (string) (self::$seededAt - 129600), 'time_to' => (string) (self::$seededAt - 43201), 'level' => 'city', 'metric' => 'roas'],
            self::SAME_NAME
        ));
        self::assertNotSame($then['Capital, North, Geoland']['class'], $then['Capital, South, Geoland']['class']);
        $compared = self::byLocation($this->geo($day + ['level' => 'city', 'metric' => 'roas', 'compare' => 'previous'], self::SAME_NAME));
        foreach (['Capital, North, Geoland', 'Capital, South, Geoland'] as $where) {
            self::assertSame($then[$where]['class'], $compared[$where]['previous_class'], "$where: last window's call is its own region's");
        }
        self::assertNull($compared['Capital, Geoland']['previous_class']);
    }

    public function testTrafficGeoIpCouldNotPlaceIsSummedApartAtEveryLevel(): void
    {
        $countries = $this->geo([], self::UNPLACED);
        self::assertSame(['Geoland'], array_column($countries['data'], 'location'));
        self::assertSame(205.0, $countries['data'][0]['total_cost']);
        self::assertSame(['locations' => 2, 'total_clicks' => 20, 'total_cost' => 50.0, 'total_leads' => 2,
            'refunded_sales' => 0, 'kept_sales' => 2, 'total_income' => 65.0],
            $countries['unplaced'], 'clicks with no country row, and the unknown country');

        foreach (['region' => 'North, Geoland', 'city' => 'Capital, North, Geoland'] as $level => $placed) {
            $answer = $this->geo(['level' => $level], self::UNPLACED);
            self::assertSame([$placed], array_column($answer['data'], 'location'), $level);
            self::assertSame(
                ['locations' => 2, 'total_clicks' => 30, 'total_cost' => 55.0, 'total_leads' => 2,
                    'refunded_sales' => 0, 'kept_sales' => 2, 'total_income' => 65.0],
                $answer['unplaced'],
                "$level: one nameless row for every click with no $level row, and the named $level in no known country"
            );
        }
    }

    public function testRoasJudgesIncomeAgainstCost(): void
    {
        $answer = $this->geo(['metric' => 'roas', 'target' => '2.5', 'max_increase' => '100']);
        self::assertTrue($answer['judged']);
        self::assertSame('roas', $answer['model']['metric']);
        self::assertSame(2.5, $answer['model']['target']);
        self::assertSame(100, $answer['model']['max_increase'], 'the cap as asked, in percent');
    }

    public function testRoasWithholdsRecommendationsForIncomparableRevenueInScope(): void
    {
        $ask = ['metric' => 'roas', 'target' => '2.5'];
        // One instant for every answer, so late_sales.as_of cannot tick between them.
        $now = time() + 60 * 86400;
        $original = $this->geo($ask, self::USER, $now);
        self::assertTrue($original['judged']);
        self::assertNotNull($original['exports']['google_ads']);
        // A target set, since income that cannot be verified sets no break-even one.
        $cpaAsk = ['target' => '50'];
        $cpa = $this->geo($cpaAsk, self::USER, $now);
        self::assertNotNull($cpa['model']['account_roas']);
        self::assertNotNull($cpa['model']['average_sale_value']);
        $cpaWithoutRevenue = $cpa['model'];
        $cpaWithoutRevenue['account_roas'] = $cpaWithoutRevenue['average_sale_value'] = null;

        $where = 'WHERE user_id = ' . self::USER . ' AND click_id = 613101';
        try {
            self::q("UPDATE 202_dataengine SET ppc_account_id = 2 $where");
            foreach (["currency = 'EUR'", "currency = ''", "currency = 'USD', click_payout = 1999",
                "click_payout = 2000, payable = 0"] as $change) {
                self::q("UPDATE 202_conversion_logs SET $change $where");
                $answer = $this->geo($ask, self::USER, $now);
                $rows = self::byLocation($answer);
                self::assertFalse($answer['judged'], $change);
                self::assertStringContainsString('could not be verified in USD', $answer['not_judged_because']);
                // An amount recorded in euros is beside the dollars, not in them.
                $euro = $change === "currency = 'EUR'";
                self::assertSame($euro ? 1000.0 : 3000.0, $rows['Geoland']['total_income'], $change);
                self::assertSame($euro ? [['currency' => 'EUR', 'conversions' => 1, 'amount' => 2000.0]] : null, $rows['Geoland']['other_currencies'] ?? null, $change);
                self::assertNull($rows['Geoland']['class']);
                self::assertNull($rows['Geoland']['bid_adjustment']);
                self::assertNull($answer['model']);
                self::assertSame([null, null, null, null], array_values($answer['exports']));
                self::assertTrue($this->geo($ask + ['ppc_account_id' => '1'], self::USER, $now)['judged']);
                $currencyLimitedCpa = $this->geo($cpaAsk, self::USER, $now);
                self::assertTrue($currencyLimitedCpa['judged']);
                self::assertSame($cpaWithoutRevenue, $currencyLimitedCpa['model']);
                // A sale in euros moves the money out of the row and nothing the judgement reads.
                $money = array_flip(['total_income', 'total_net', 'epc', 'roi', 'other_currencies']);
                $data = static fn (array $rows): array => $euro ? array_map(static fn (array $r): array => array_diff_key($r, $money), $rows) : $rows;
                self::assertSame($data($cpa['data']), $data($currencyLimitedCpa['data']), $change);
                self::assertSame([null, null, null, null], array_values($currencyLimitedCpa['exports']), 'two accounts now');
                self::assertStringContainsString('2 traffic source accounts', (string) $currencyLimitedCpa['exports_withheld_because']);
            }
        } finally {
            self::q("UPDATE 202_conversion_logs SET currency = 'USD', click_payout = 2000, payable = 1 $where");
            self::q("UPDATE 202_dataengine SET ppc_account_id = 1 $where");
        }
        self::assertSame($original, $this->geo($ask, self::USER, $now));
        self::assertSame($cpa, $this->geo($cpaAsk, self::USER, $now));
    }

    /**
     * How much sales vary from day to day is read from whole days. The
     * clicks' own region is no part of a country's day, whatever names the
     * query gives its columns.
     */
    public function testACountrysDayIsOneDayHoweverManyRegionsItsClicksCameFrom(): void
    {
        $now = time() + 60 * 86400;
        $until = (string) (self::$seededAt + 43199);
        $oneDay = $this->geo(['time_from' => (string) (self::$seededAt - 43200), 'time_to' => $until], self::SAME_NAME, $now);
        self::assertTrue($oneDay['judged']);
        self::assertSame(0, $oneDay['model']['dispersion_blocks'], 'one day has nothing to vary from');
        self::assertSame(1.0, $oneDay['model']['dispersion']);

        $twoDays = $this->geo(['time_from' => (string) (self::$seededAt - 129600), 'time_to' => $until], self::SAME_NAME, $now);
        self::assertTrue($twoDays['judged']);
        self::assertSame(2, $twoDays['model']['dispersion_blocks']);
    }

    /**
     * Break-even under CPA is the average sale value, so income that cannot be
     * verified in the account's currency sets no break-even target: the
     * account's own cost per sale is the target instead.
     */
    public function testUnverifiedIncomeSetsNoBreakEvenTarget(): void
    {
        // One instant for every answer, so late_sales.as_of cannot tick between them.
        $now = time() + 60 * 86400;
        $day = ['time_from' => (string) (self::$seededAt - 43200), 'time_to' => (string) (self::$seededAt + 43199)];
        $verified = $this->geo($day, self::SAME_NAME, $now);
        self::assertTrue($verified['judged']);
        self::assertSame('break_even', $verified['model']['target_basis']);

        $where = 'WHERE user_id = ' . self::SAME_NAME;
        try {
            self::q("UPDATE 202_conversion_logs SET currency = 'EUR' $where ORDER BY click_id LIMIT 1");
            $answer = $this->geo($day, self::SAME_NAME, $now);
            self::assertTrue($answer['judged']);
            self::assertSame('account', $answer['model']['target_basis']);
            self::assertSame(round(1180.0 / 58, 6), $answer['model']['target'], 'cost over sales, not income over sales');
            self::assertNull($answer['model']['average_sale_value']);
        } finally {
            self::q("UPDATE 202_conversion_logs SET currency = 'USD' $where");
        }
        self::assertSame($verified, $this->geo($day, self::SAME_NAME, $now));
    }

    /**
     * A location whose income is below 0, and one whose sales carry no cost,
     * are judged with the rest under every metric and level: neither fails
     * the report.
     */
    public function testIncomeBelowZeroAndSalesWithoutCostAreJudgedNotRefused(): void
    {
        foreach (['cpa', 'roas'] as $metric) {
            $answer = $this->geo(['metric' => $metric], self::CORRECTED);
            $rows = self::byLocation($answer);
            self::assertTrue($answer['judged'], $metric);
            self::assertSame(['Geoland', 'Lossland', 'Midland', 'Zeroland'], self::sorted(array_keys($rows)), $metric);
            self::assertSame(-20.0, $rows['Lossland']['total_income'], $metric);
            self::assertNotNull($rows['Lossland']['class'], $metric);
            self::assertNotNull($rows['Lossland']['chance_beats_target'], $metric);
            self::assertSame('early', $rows['Zeroland']['class'], $metric);
            self::assertNull($rows['Zeroland']['chance_beats_target'], $metric);
            self::assertSame(['locations' => 1, 'sales' => 5.0], $answer['totals']['no_cost'], $metric);
            foreach ($answer['exports'] as $list) {
                self::assertStringNotContainsString('Zeroland', (string) $list, $metric);
            }
        }
        $roas = self::byLocation($this->geo(['metric' => 'roas'], self::CORRECTED));
        self::assertEqualsWithDelta(-20.0 / 300.0, $roas['Lossland']['seen'], 1e-4);
        $cpa = $this->geo([], self::CORRECTED);
        $what = 'the sales with no cost are not in the target';
        self::assertSame('break_even', $cpa['model']['target_basis']);
        self::assertEqualsWithDelta(3000.0 / 61.0, $cpa['model']['target'], 1e-4, $what);

        $cities = $this->geo(['level' => 'city', 'metric' => 'roas'], self::CORRECTED);
        self::assertTrue($cities['judged']);
        self::assertSame(['Capital, North, Geoland'], array_column($cities['data'], 'location'));
    }

    public function testAnAccountWithoutSalesIsListedNotJudged(): void
    {
        $answer = $this->geo([], self::NO_SALES);
        self::assertFalse($answer['judged']);
        self::assertIsString($answer['not_judged_because']);
        self::assertSame(['Geoland'], array_column($answer['data'], 'location'));
        self::assertNull($answer['data'][0]['class']);
        self::assertNull($answer['model']);
        self::assertSame(['google_ads' => null, 'microsoft_ads' => null, 'exclusions' => null, 'budget_moves' => null], $answer['exports']);
    }

    /**
     * compare=previous judges the week before against this week's target and
     * serves each location's class then; a location with no traffic then has
     * none. Each row carries its test budget fields, and the totals price the
     * spend on locations to pull back at the winners' pace.
     */
    public function testLastWeeksCallIsServedBesideThisWeeks(): void
    {
        $week = ['time_from' => (string) (self::WEEK_END - 7 * 86400), 'time_to' => (string) self::WEEK_END];
        $answer = $this->geo($week + ['compare' => 'previous'], self::MOVED);
        $rows = self::byLocation($answer);

        self::assertSame(['Geoland', 'Lossland', 'Midland'], self::sorted(array_keys($rows)));
        self::assertSame(['time_from' => self::WEEK_END - 7 * 86400, 'time_to' => self::WEEK_END, 'days' => 7.0], $answer['window']);
        self::assertTrue($answer['previous']['judged']);
        self::assertSame(self::WEEK_END - 7 * 86400 - 1, $answer['previous']['time_to'], 'the week before ends where this one starts');
        self::assertContains($rows['Lossland']['class'], ['pull', 'exclude']);
        self::assertNotContains($rows['Lossland']['previous_class'], ['pull', 'exclude'], 'a sale cost 33 then, below its 50');

        $then = GeoConfidence::judge([
            ['key' => 'Geoland', 'cost' => 1000.0, 'sales' => 60.0, 'income' => 3000.0],
            ['key' => 'Lossland', 'cost' => 1000.0, 'sales' => 30.0, 'income' => 1500.0],
            ['key' => 'Midland', 'cost' => 1000.0, 'sales' => 30.0, 'income' => 1500.0],
            ['key' => 'Tinyland', 'cost' => 500.0, 'sales' => 15.0, 'income' => 750.0],
        ], 'cpa', (float) $answer['model']['target'], 0.5);
        foreach (['Geoland', 'Lossland', 'Midland'] as $location) {
            self::assertSame($then['rows'][$location]['class'], $rows[$location]['previous_class'], $location);
        }
        self::assertSame(
            ['scale' => $then['totals']['classes']['scale']['locations'], 'pull' => $then['totals']['classes']['pull']['locations']],
            ['scale' => $answer['previous']['classes']['scale']['locations'], 'pull' => $answer['previous']['classes']['pull']['locations']]
        );

        $plain = $this->geo($week, self::MOVED);
        self::assertArrayNotHasKey('previous', $plain, 'no comparison unless asked');
        self::assertArrayNotHasKey('previous_class', $plain['data'][0]);
        foreach ($plain['data'] as $row) {
            self::assertArrayHasKey('stop_at', $row);
            self::assertArrayHasKey('call_at', $row);
            self::assertArrayHasKey('call_toward', $row);
        }
        $moved = $plain['totals']['move_to_scale'];
        self::assertSame(1000.0, $moved['spend'], "Lossland's spend");
        self::assertSame(2.0, $moved['sales']);
        self::assertGreaterThan(2.0, $moved['likely_sales_low']);
    }

    /**
     * A week before that cannot be judged as asked (roas with no income, or
     * more locations than one answer lists) is served as not judged; this
     * week's answer stands.
     */
    public function testAWeekBeforeThatCannotBeJudgedLeavesThisWeeksAnswer(): void
    {
        $week = ['time_from' => (string) (self::WEEK_END - 7 * 86400), 'time_to' => (string) self::WEEK_END];
        $answer = $this->geo($week + ['metric' => 'roas', 'compare' => 'previous'], self::FREE_BEFORE);
        self::assertTrue($answer['judged']);
        self::assertSame(['Geoland', 'Lossland', 'Midland'], self::sorted(array_column($answer['data'], 'location')));
        self::assertFalse($answer['previous']['judged']);
        self::assertStringContainsString('roas needs income', (string) $answer['previous']['not_judged_because']);
        self::assertNull($answer['previous']['classes']);
        self::assertSame([null, null, null], array_column($answer['data'], 'previous_class'));
        $cpa = $this->geo($week + ['compare' => 'previous'], self::FREE_BEFORE);
        self::assertTrue($cpa['previous']['judged'], 'cpa judges it');

        $sinceTheStart = ['time_from' => '1', 'time_to' => (string) self::WEEK_END, 'compare' => 'previous'];
        $sinceTheStart = $this->geo($sinceTheStart, self::FREE_BEFORE);
        self::assertTrue($sinceTheStart['judged']);
        self::assertFalse($sinceTheStart['previous']['judged'], 'a window before 1970 has nothing to judge');
        self::assertStringContainsString('before 1970', (string) $sinceTheStart['previous']['not_judged_because']);

        $crowded = $this->geo($week + ['level' => 'region', 'compare' => 'previous'], self::CROWDED_BEFORE);
        self::assertTrue($crowded['judged']);
        $regions = self::sorted(array_column($crowded['data'], 'location'));
        self::assertSame(['North, Geoland', 'South, Geoland'], $regions);
        self::assertFalse($crowded['previous']['judged']);
        $why = (string) $crowded['previous']['not_judged_because'];
        self::assertStringContainsString('More than ' . ReportsController::GEO_MAX_LOCATIONS, $why);
        self::assertSame([null, null], array_column($crowded['data'], 'previous_class'));
    }

    /**
     * Recent cost counts only as the share whose sales the traffic source's
     * delay curve has in by the click's age, and a sale refunded to nothing
     * is not kept: the model is fed both, and the answer says so.
     */
    public function testRecentCostWaitsForItsSalesAndRefundedSalesAreNotKept(): void
    {
        $now = self::$lateNow;
        $day = 86400;
        $window = ['time_from' => (string) ($now - 20 * $day), 'time_to' => (string) $now];
        $answer = $this->geo($window, self::LATE, $now);
        $rows = self::byLocation($answer);

        self::assertSame(['Geoland', 'Lossland', 'Midland'], self::sorted(array_keys($rows)));
        self::assertSame(38, $rows['Midland']['total_leads']);
        self::assertSame(5, $rows['Midland']['refunded_sales'], 'only the sales a counted refund of this account took to nothing');
        self::assertSame(33, $rows['Midland']['kept_sales']);
        self::assertSame(0, $rows['Geoland']['refunded_sales']);
        self::assertSame(30, $rows['Geoland']['kept_sales']);

        $curves = LateSalesEstimate::curves(
            [(string) self::$lateSource => ['lags' => [LagCurve::bucketOf(10 * $day, 30) => 40], 'after_horizon' => 0]],
            30,
            'days'
        );
        $curve = $curves['sources'][(string) self::$lateSource][0];
        $arrived = [
            'Geoland' => (500.0 * $curve->at(15.0) + 500.0 * $curve->at(2.0)) / 1000.0,
            'Lossland' => $curve->at(1.0),
            'Midland' => (1000.0 * $curve->at(19.0) + 8.0 * $curve->at(18.0)) / 1008.0,
        ];
        foreach ($arrived as $location => $share) {
            self::assertEqualsWithDelta($share, $rows[$location]['arrived'], 1e-4, $location);
        }
        self::assertLessThan(0.5, $arrived['Lossland'], 'a day-old click has most of its sales to come');
        self::assertSame(40, $answer['late_sales']['sales_measured']);
        self::assertSame(30, $answer['late_sales']['horizon_days']);

        self::assertNull($answer['model']['account_roas'], 'its income is not verified, so it sets no break-even target');
        $judge = static fn (bool $late): array => GeoConfidence::judge([
            ['key' => 'Geoland', 'cost' => 1000.0, 'sales' => 30.0, 'income' => 0.0] + ($late ? ['arrived' => $arrived['Geoland']] : []),
            ['key' => 'Lossland', 'cost' => 1000.0, 'sales' => 2.0, 'income' => 0.0] + ($late ? ['arrived' => $arrived['Lossland']] : []),
            ['key' => 'Midland', 'cost' => 1008.0, 'sales' => 33.0, 'income' => 0.0] + ($late ? ['arrived' => $arrived['Midland']] : []),
        ], 'cpa', null, 0.5, (float) $answer['model']['dispersion']);
        $want = $judge(true);
        foreach ($want['rows'] as $location => $j) {
            self::assertSame($j['class'], $rows[$location]['class'], $location);
            self::assertEqualsWithDelta($j['chance_beats_target'], $rows[$location]['chance_beats_target'], 1e-4, $location);
            self::assertEqualsWithDelta($j['sales_to_come'], $rows[$location]['sales_to_come'], 0.01, $location);
        }
        self::assertGreaterThan(1.0, $rows['Lossland']['sales_to_come']);
        self::assertContains($judge(false)['rows']['Lossland']['class'], ['pull', 'exclude'], 'read as final, its sales look missing');
        self::assertNotContains($rows['Lossland']['class'], ['pull', 'exclude'], 'its sales are still to come');
    }

    /**
     * The answer says where the cost came from: one CPC on every click of an
     * account prices each location by its clicks, and cost carried only by
     * clicks with a sale says nothing about where to bid, so most of the
     * cost carried that way is not judged.
     */
    public function testTheAnswerSaysHowTheCostWasKnown(): void
    {
        $all = $this->geo([], self::PRICED);
        $basis = $all['cost_basis'];
        $cost = 20.0 + 20.0;
        for ($i = 0; $i < 30; $i++) {
            $cost += 0.4 + $i / 100;
        }
        self::assertTrue($all['judged'], (string) $all['not_judged_because']);
        self::assertEqualsWithDelta(20.0 / $cost, $basis['flat_cpc_share'], 1e-4);
        self::assertEqualsWithDelta(20.0 / $cost, $basis['on_sales_share'], 1e-4);
        self::assertSame(0.0, $basis['ledger_share']);
        self::assertSame([['id' => 7, 'name' => null, 'cpc' => 0.5, 'cost' => 20.0]], $basis['flat_cpc_accounts']);
        self::assertSame([['id' => 8, 'name' => null, 'cost' => 20.0]], $basis['on_sales_accounts']);
        // Where the visitors were placed is said beside how the cost was known (GeoPlacementTest).
        self::assertSame(['geoip', 'proxy_warning'], array_keys($all['placement']));
        self::assertSame(['state', 'built_at', 'built_on', 'age_days', 'stale_after_days', 'warning'], array_keys($all['placement']['geoip']));

        $onSales = $this->geo(['ppc_account_id' => '8'], self::PRICED);
        self::assertFalse($onSales['judged']);
        self::assertStringContainsString('only on clicks with a sale', (string) $onSales['not_judged_because']);
        self::assertSame(1.0, $onSales['cost_basis']['on_sales_share']);

        $varied = $this->geo(['ppc_account_id' => '9'], self::PRICED)['cost_basis'];
        self::assertSame([0.0, 0.0, []], [$varied['flat_cpc_share'], $varied['on_sales_share'], $varied['flat_cpc_accounts']]);
        self::assertSame(0.0, $this->geo([])['cost_basis']['flat_cpc_share'], 'CPCs that differ are not one price');

        // Three accounts' results pooled: a list pasted into one would carry the others'.
        self::assertSame(3, $basis['traffic_source_accounts']);
        self::assertSame([null, null, null, null], array_values($all['exports']));
        self::assertStringContainsString('3 traffic source accounts', (string) $all['exports_withheld_because']);
        $one = $this->geo(['ppc_account_id' => '7'], self::PRICED);
        self::assertSame(1, $one['cost_basis']['traffic_source_accounts']);
        self::assertNull($one['exports_withheld_because']);
    }

    public function testMalformedAsksNameTheirField(): void
    {
        foreach ([
            [['compare' => 'last'], self::USER, 'compare'],
            [['level' => 'zip'], self::USER, 'level'],
            [['metric' => 'cpc'], self::USER, 'metric'],
            [['target' => '12abc'], self::USER, 'target'],
            [['target' => '0'], self::USER, 'target'],
            [['max_increase' => '5'], self::USER, 'max_increase'],
            [['max_increase' => '50.5'], self::USER, 'max_increase'],
            [['metric' => 'roas'], self::NO_INCOME, 'metric'],
            [['country' => 'G1'], self::USER, 'country'],
        ] as [$params, $user, $field]) {
            try {
                $this->geo($params, $user);
                self::fail('accepted ' . json_encode($params));
            } catch (ValidationException $e) {
                self::assertArrayHasKey($field, $e->getFieldErrors(), json_encode($params));
            }
        }
    }

    /** @param list<string> $names */
    private static function sorted(array $names): array
    {
        sort($names);

        return $names;
    }
}
