<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\ReportsController;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\SchemaInstaller;
use Prosper202\Report\Geo\GeoConfidence;

/**
 * GET /reports/geo run as SQL on a real server (CLAUDE.md #9): each
 * location's sums are the account's alone, the judgement is GeoConfidence's
 * on those sums, an unplaced location is summed apart and judged nowhere, a
 * location with neither cost nor a sale is left out, and regions and cities
 * are named with their country.
 *
 * Skips unless a scratch database is configured (P202_TEST_DB_HOST,
 * P202_TEST_DB_PORT, P202_TEST_DB_USER, P202_TEST_DB_PASS, P202_TEST_DB_NAME);
 * it installs the schema there and writes users 6131 to 6137's rows.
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
    private const USERS = [self::USER, self::OTHER, self::NO_SALES, self::NO_INCOME, self::UNPLACED, self::CORRECTED, self::MOVED];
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
        foreach (self::$cities as $id) {
            self::$db->query("DELETE FROM 202_locations_city WHERE city_id = $id");
        }
        foreach (self::USERS as $u) {
            self::$db->query("DELETE FROM 202_conversion_logs WHERE user_id = $u");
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
        foreach (['North' => 'G1', 'South' => 'G1', 'Unknown region' => 'G1', 'Lostregion' => 'non'] as $name => $code) {
            self::q("INSERT INTO 202_locations_region SET main_country_id = " . self::$countries[$code] . ", region_name = '$name'");
            self::$regions[$name] = (int) self::$db->insert_id;
        }
        self::q("INSERT INTO 202_locations_city SET main_country_id = " . self::$countries['G1'] . ", city_name = 'Capital'");
        self::$cities['Capital'] = (int) self::$db->insert_id;
        self::q("INSERT INTO 202_locations_city SET main_country_id = " . self::$countries['non'] . ", city_name = 'Lostcity'");
        self::$cities['Lostcity'] = (int) self::$db->insert_id;

        $now = time() - 3600;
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
        // Lossland sold as Midland does the week before, and went quiet in this one.
        foreach ([
            [self::WEEK_END - 3600, ['G1' => [1000.0, 60], 'L1' => [1000.0, 2], 'M1' => [1000.0, 30]]],
            [self::WEEK_END - 7 * 86400 - 3600, ['G1' => [1000.0, 60], 'L1' => [1000.0, 30], 'M1' => [1000.0, 30], 'T1' => [500.0, 15]]],
        ] as [$at, $countries]) {
            foreach ($countries as $code => [$cost, $leads]) {
                $placedAt(self::MOVED, self::$countries[$code], 0, 0, $cost, $leads, $leads * 50.0, $at);
            }
        }
    }

    /** @return array<string, mixed> */
    private function geo(array $params, int $user = self::USER): array
    {
        return (new ReportsController(self::$db, $user))->geo($params);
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
        ], 'cpa', null, 0.5);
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
        self::assertSame(['locations' => 1, 'total_clicks' => 10, 'total_cost' => 50.0, 'total_leads' => 1, 'total_income' => 50.0], $answer['unplaced']);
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
        self::assertSame(['Capital, Geoland'], array_column($cities['data'], 'location'));
        self::assertSame(40, $cities['data'][0]['total_leads']);
    }

    public function testTrafficGeoIpCouldNotPlaceIsSummedApartAtEveryLevel(): void
    {
        $countries = $this->geo([], self::UNPLACED);
        self::assertSame(['Geoland'], array_column($countries['data'], 'location'));
        self::assertSame(205.0, $countries['data'][0]['total_cost']);
        self::assertSame(['locations' => 2, 'total_clicks' => 20, 'total_cost' => 50.0, 'total_leads' => 2, 'total_income' => 65.0],
            $countries['unplaced'], 'clicks with no country row, and the unknown country');

        foreach (['region' => 'North, Geoland', 'city' => 'Capital, Geoland'] as $level => $placed) {
            $answer = $this->geo(['level' => $level], self::UNPLACED);
            self::assertSame([$placed], array_column($answer['data'], 'location'), $level);
            self::assertSame(
                ['locations' => 2, 'total_clicks' => 30, 'total_cost' => 55.0, 'total_leads' => 2, 'total_income' => 65.0],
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
        $original = $this->geo($ask);
        self::assertTrue($original['judged']);
        self::assertNotNull($original['exports']['google_ads']);
        $cpa = $this->geo([]);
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
                $answer = $this->geo($ask);
                $rows = self::byLocation($answer);
                self::assertFalse($answer['judged'], $change);
                self::assertStringContainsString('could not be verified in USD', $answer['not_judged_because']);
                self::assertSame(3000.0, $rows['Geoland']['total_income']);
                self::assertNull($rows['Geoland']['class']);
                self::assertNull($rows['Geoland']['bid_adjustment']);
                self::assertNull($answer['model']);
                self::assertSame([null, null, null, null], array_values($answer['exports']));
                self::assertTrue($this->geo($ask + ['ppc_account_id' => '1'])['judged']);
                $currencyLimitedCpa = $this->geo([]);
                self::assertTrue($currencyLimitedCpa['judged']);
                self::assertSame($cpaWithoutRevenue, $currencyLimitedCpa['model']);
                self::assertSame($cpa['data'], $currencyLimitedCpa['data']);
                self::assertSame($cpa['exports'], $currencyLimitedCpa['exports']);
            }
        } finally {
            self::q("UPDATE 202_conversion_logs SET currency = 'USD', click_payout = 2000, payable = 1 $where");
            self::q("UPDATE 202_dataengine SET ppc_account_id = 1 $where");
        }
        self::assertSame($original, $this->geo($ask));
        self::assertSame($cpa, $this->geo([]));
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
        self::assertEqualsWithDelta(1400.0 / 61.0, $cpa['model']['target'], 1e-4, $what);

        $cities = $this->geo(['level' => 'city', 'metric' => 'roas'], self::CORRECTED);
        self::assertTrue($cities['judged']);
        self::assertSame(['Capital, Geoland'], array_column($cities['data'], 'location'));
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
        self::assertSame(['time_from' => self::WEEK_END - 7 * 86400, 'time_to' => self::WEEK_END], $answer['window']);
        self::assertTrue($answer['previous']['judged']);
        self::assertSame(self::WEEK_END - 7 * 86400 - 1, $answer['previous']['time_to'], 'the week before ends where this one starts');
        self::assertContains($rows['Lossland']['class'], ['pull', 'exclude']);
        self::assertContains($rows['Lossland']['previous_class'], ['keep', 'early']);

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
