<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\FatigueController;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Database\SchemaInstaller;
use Prosper202\Report\Fatigue\FatigueModel;
use Prosper202\Report\Fatigue\Learning\FatigueLearner;
use Prosper202\Report\Fatigue\Learning\FatigueLearningStore;
use Prosper202\Spend\SpendLedger;

/**
 * GET /reports/fatigue on a real server (CLAUDE.md #9): the days the SQL
 * builds are the days the model is handed, in the account's zone, of the
 * account's own clicks and ads only, and the spend ledger's ads carry the
 * sales of the clicks that name them.
 *
 * Skips unless a scratch database is configured (P202_TEST_DB_HOST,
 * P202_TEST_DB_PORT, P202_TEST_DB_USER, P202_TEST_DB_PASS, P202_TEST_DB_NAME);
 * it installs the schema there and writes users 6401 and 6402's rows.
 *
 * @group integration
 */
final class FatigueReportIntegrationTest extends TestCase
{
    private const USER = 6401;
    private const OTHER = 6402;
    private const NETWORK = 6401;
    private const ZONE = 'America/New_York';
    private const DAYS = 21;

    /**
     * The limit the long read is run at (testManyAdsOverALongWindowAreReadInLittleMemory).
     * PHP takes memory 2 MB at a time. 14M had none left, and the report's currency code is
     * 95 KB more to load; the rows it holds are the same 9.3 MB. With every day held it needs 38 MB.
     */
    private const LONG_READ_LIMIT = '16M';

    /** utm_content ids: a falling ad, a steady ad, and one only the other account's clicks carry. */
    private const FALLING = 640101;
    private const STEADY = 640102;
    private const OTHERS = 640103;

    /** Text ads: the account's, and the other account's that a click of this account names. */
    private const OUR_AD = 64011;
    private const THEIR_AD = 64012;

    /** Local noon of the first day, and that day as days since 1970-01-01 in the account's zone. */
    private static int $noon = 0;
    private static int $firstDay = 0;

    private static ?\mysqli $db = null;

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
        $db->query("SET SESSION sql_mode='ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,"
            . "ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
        self::$db = $db;
        $zone = new \DateTimeZone(self::ZONE);
        $first = (new \DateTimeImmutable('today', $zone))->modify('-' . self::DAYS . ' days')->setTime(12, 0);
        self::$noon = $first->getTimestamp();
        self::$firstDay = intdiv($first->getTimestamp() + $first->getOffset(), 86400);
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
        self::cleanUp();
        self::seed();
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
            self::q("DELETE FROM 202_dataengine WHERE user_id = $u");
            self::q("DELETE FROM 202_fatigue_learning WHERE user_id = $u");
            self::q("DELETE FROM 202_spend_ledger WHERE user_id = $u");
            self::q("DELETE FROM 202_users_pref WHERE user_id = $u");
            self::q("DELETE FROM 202_users WHERE user_id = $u");
            self::q("DELETE FROM 202_ppc_networks WHERE user_id = $u");
            self::q("DELETE FROM 202_text_ads WHERE user_id = $u");
            self::q("DELETE FROM 202_conversion_logs WHERE user_id = $u");
        }
        self::q('DELETE FROM 202_utm_content WHERE utm_content_id BETWEEN 640100 AND 640199');
        self::q('DELETE FROM 202_ppc_network_variables WHERE ppc_network_id = ' . self::NETWORK);
        self::q('DELETE FROM 202_custom_variables WHERE custom_variable_id BETWEEN 640100 AND 640199');
        self::q('DELETE FROM 202_variable_sets2 WHERE variable_set_id BETWEEN 640100 AND 640199');
    }

    private static function seed(): void
    {
        foreach ([self::USER, self::OTHER] as $u) {
            self::q("INSERT INTO 202_users SET user_id = $u, user_name = 'fat$u', user_email = 'fat$u@example.com',"
                . " user_dash_email = '', user_pass = 'x', user_timezone = '" . self::ZONE . "',"
                . " user_time_register = 0, install_hash = '', user_hash = ''");
            self::q("INSERT INTO 202_users_pref SET user_id = $u, user_account_currency = 'USD'");
        }
        $names = [self::FALLING => 'spring-video', self::STEADY => 'static-banner', self::OTHERS => 'their-ad'];
        foreach ($names as $id => $name) {
            self::q("INSERT INTO 202_utm_content SET utm_content_id = $id, utm_content = '$name'");
        }
        foreach ([self::OUR_AD => self::USER, self::THEIR_AD => self::OTHER] as $id => $u) {
            self::q("INSERT INTO 202_text_ads SET text_ad_id = $id, user_id = $u, aff_campaign_id = 1,"
                . " landing_page_id = 0, text_ad_name = 'ad$id', text_ad_headline = '', text_ad_description = '',"
                . " text_ad_display_url = '', text_ad_time = 0");
        }
    }

    /**
     * One row per ad and day, at local noon: $clicks clicks, $sales sales
     * and $cost cost (a whole day in one row; the report sums).
     */
    private static function click(
        int $user,
        int $day,
        int $utm,
        int $textAd,
        int $clicks,
        int $sales,
        float $cost,
        int $set = 0,
        int $at = 12 * 3600
    ): void {
        static $id = 6400000;
        $id++;
        $time = self::$noon - 12 * 3600 + $at + $day * 86400;
        self::q("INSERT INTO 202_dataengine SET user_id = $user, click_id = $id, click_time = $time,"
            . ' ppc_network_id = ' . ($set === 0 ? 0 : self::NETWORK)
            . ", ppc_account_id = 1, aff_campaign_id = 1, landing_page_id = 0,"
            . " keyword_id = 0, variable_set_id = '$set', utm_content_id = $utm, text_ad_id = $textAd,"
            . " clicks = $clicks, click_out = $clicks, leads = $sales, click_lead = " . ($sales > 0 ? 1 : 0) . ','
            . " click_filtered = 0, click_bot = 0, payout = 0, income = 0, cost = $cost");
    }

    /** The falling ad's sales on day $t: 24 falling 7% a day; the steady ad's 12. */
    private static function fallingSales(int $t): int
    {
        return (int) round(24 * exp(-0.07 * $t));
    }

    private static function seedTrackedAds(): void
    {
        for ($t = 0; $t < self::DAYS; $t++) {
            self::click(self::USER, $t, self::FALLING, self::OUR_AD, 400, self::fallingSales($t), 40.0);
            self::click(self::USER, $t, self::STEADY, self::OUR_AD, 400, 12 + ($t % 3) - 1, 40.0);
            // The other account's clicks: never in this account's report.
            self::click(self::OTHER, $t, self::FALLING, self::THEIR_AD, 900, 1, 90.0);
            self::click(self::OTHER, $t, self::OTHERS, self::THEIR_AD, 900, 1, 90.0);
        }
    }

    /** @return array<string, string> */
    private static function window(): array
    {
        return [
            'time_from' => (string) (self::$noon - 12 * 3600),
            'time_to' => (string) (self::$noon + self::DAYS * 86400),
        ];
    }

    private static function report(array $params): array
    {
        return (new FatigueController(self::$db, self::USER))->fatigue($params);
    }

    /** A Y-m-d date as the model's day number. */
    private static function dayOf(string $date): int
    {
        return intdiv((int) strtotime($date . ' 00:00:00 UTC'), 86400);
    }

    /** @return array<string, array<string, mixed>> */
    private static function byName(array $report): array
    {
        return array_column($report['data'], null, 'name');
    }

    public function testAClickDimensionReadsSalesPerClickOfTheAccountsOwnClicks(): void
    {
        self::seedTrackedAds();
        $report = self::report(self::window() + ['by' => 'utm_content', 'target' => '6']);
        self::assertSame('utm_content', $report['by']);
        self::assertFalse($report['by_is_default']);
        self::assertSame(
            ['exposures' => 'clicks', 'events' => 'sales', 'rate' => 'sales_per_click'],
            $report['measure']
        );
        self::assertSame(self::ZONE, $report['timezone']);
        self::assertSame('USD', $report['currency']);
        $rows = self::byName($report);
        self::assertSame(['spring-video', 'static-banner'], array_keys($rows), 'the other account\'s ad is no row');

        $falling = $rows['spring-video'];
        self::assertSame(self::FALLING, $falling['id']);
        self::assertSame(400 * self::DAYS, $falling['exposures'], 'only this account\'s clicks');
        $sales = 0;
        for ($t = 0; $t < self::DAYS; $t++) {
            $sales += self::fallingSales($t);
        }
        self::assertSame($sales, $falling['events']);
        self::assertSame($sales, $falling['sales']);
        self::assertEqualsWithDelta(40.0 * self::DAYS, $falling['spend'], 1e-6);
        self::assertSame(gmdate('Y-m-d', self::$firstDay * 86400), $falling['first_day']);
        self::assertSame(self::DAYS, $falling['active_days']);
        self::assertContains($falling['status'], ['worn', 'wearing']);
        self::assertGreaterThan(0.99, $falling['chance_falling']);
        // Its own fall, beyond the account's: most of its rate's 39% a week,
        // with part read as the account's (two ads, one of them falling).
        self::assertLessThan(-0.25, $falling['change_per_week']);
        self::assertGreaterThan(exp(-0.49) - 1 - 0.05, $falling['change_per_week']);
        self::assertNotNull($falling['crosses_target']);
        self::assertSame('holding', $rows['static-banner']['status']);
        self::assertSame(6.0, $report['target']);
        self::assertFalse($report['target_is_auto']);

        // The report is the model on the days the SQL built: rebuild them by
        // hand. Every click came at noon, so every day's hours are alike.
        $days = static fn (callable $sales): array => array_map(static fn (int $t): array => [
            'd' => self::$firstDay + $t, 'impr' => 400, 'clicks' => $sales($t), 'spend' => 40.0, 'conv' => $sales($t),
            'mix' => 1.0,
        ], range(0, self::DAYS - 1));
        $data = ['ads' => [
            ['name' => 'spring-video', 'days' => $days(self::fallingSales(...))],
            ['name' => 'static-banner', 'days' => $days(static fn (int $t): int => 12 + ($t % 3) - 1)],
        ], 'has_spend' => true, 'has_conv' => true,
            'first' => self::$firstDay, 'last' => self::$firstDay + self::DAYS - 1];
        // No sale measures the lag here, so two days are allowed for sales still to come.
        self::assertFalse($report['sales_lag_measured']);
        self::assertSame(48.0, $report['sales_lag_hours']);
        $settled = self::dayOf($report['sales_settled_through']);
        self::assertLessThan(self::$firstDay + self::DAYS - 1, $settled, 'yesterday\'s sales are still coming');
        self::assertArrayHasKey('sales_settled_note', $report);
        self::assertArrayNotHasKey('settled_day', $report);
        $model = FatigueModel::analyze(
            $data,
            ['target' => 6.0, 'lead' => 5, 'events' => 'sales', 'settled' => $settled]
        );
        $ids = ['spring-video' => self::FALLING, 'static-banner' => self::STEADY];
        $expected = FatigueController::present($model, $data, $ids, 'utm_content');
        self::assertSame(
            json_encode($expected['data'], JSON_PRESERVE_ZERO_FRACTION),
            json_encode($report['data'], JSON_PRESERVE_ZERO_FRACTION)
        );
        self::assertSame(json_encode($expected['summary']), json_encode($report['summary']));
    }

    /**
     * The account's learning is the ledger's (clicks per impression): a
     * click dimension reads as if none were stored, though the same learning
     * applied to its ads would change what they say.
     */
    public function testALedgerLearningIsNotReadByAClickDimension(): void
    {
        self::seedTrackedAds();
        $params = self::window() + ['by' => 'utm_content', 'target' => '12'];
        $before = self::report($params);
        $learned = [
            'version' => FatigueLearner::VERSION, 'basis' => 'account',
            'fall' => ['chance' => 0.8, 'week' => -0.03, 'held' => true, 'step' => 7, 'default_step' => 3],
            'prior' => ['used' => false, 'from' => 'default', 'samples' => 0, 'estimate' => null, 'record' => null],
            'warnings' => ['graded' => 30, 'model_covered' => 10, 'checked' => 20, 'checked_covered' => 16,
                'calibrated' => ['axis' => 'time', 'bias' => log(2), 'lo' => 0.0, 'hi' => log(3), 'coverage' => 0.8,
                    'fitted_on' => 30]],
        ];
        (new FatigueLearningStore(new Connection(self::$db)))
            ->save(self::USER, FatigueLearningStore::LEDGER, $learned, self::$firstDay - 200, self::$firstDay, time());

        $after = self::report($params);
        self::assertSame(['applies' => false, 'status' => 'not_applicable'], array_slice($after['learning'], 0, 2));
        self::assertSame(
            json_encode($before['data'], JSON_PRESERVE_ZERO_FRACTION),
            json_encode($after['data'], JSON_PRESERVE_ZERO_FRACTION),
            'the ledger\'s learning is not applied to a click dimension'
        );
        self::assertSame(json_encode($before['summary']), json_encode($after['summary']));

        // Applied, the learning would give the falling ad's crossing a learned range: the comparison above sees it.
        $falling = array_column($before['data'], null, 'name')['spring-video'];
        self::assertIsInt($falling['crosses_target']['in_days'] ?? null);
        self::assertGreaterThan(0, $falling['crosses_target']['in_days']);
        self::assertNull($falling['crosses_target']['learned'], 'no learned range');
    }

    /**
     * A steady ad whose last day is short of sales still to come (40% in)
     * is holding, not wearing: the days whose sales are not all
     * in, by the account's own measured lag, are left out of its trend.
     */
    public function testSalesStillComingAreLeftOutOfTheTrend(): void
    {
        $sales = static fn (int $t): int => $t === self::DAYS - 1 ? 24 : 60;
        for ($t = 0; $t < self::DAYS; $t++) {
            self::click(self::USER, $t, self::STEADY, self::OUR_AD, 1000, $sales($t), 100.0);
        }
        // 30 sales, each arriving 30 hours after its click: nine in ten within 30 hours.
        $now = time();
        for ($i = 0; $i < 30; $i++) {
            self::q('INSERT INTO 202_conversion_logs SET click_id = ' . (6409000 + $i) . ', campaign_id = 1,'
                . ' click_payout = 0, user_id = ' . self::USER . ', click_time = ' . ($now - 5 * 86400 - 30 * 3600)
                . ', conv_time = ' . ($now - 5 * 86400) . ", time_difference = '', pixel_type = 0,"
                . " user_agent = '', dedupe_key = 'lag$i'");
        }
        // The other account's slow sales measure nothing here.
        self::q('INSERT INTO 202_conversion_logs SET click_id = 6409100, campaign_id = 1, click_payout = 0,'
            . ' user_id = ' . self::OTHER . ', click_time = ' . ($now - 20 * 86400) . ', conv_time = ' . ($now - 86400)
            . ", time_difference = '', pixel_type = 0, user_agent = '', dedupe_key = 'other'");

        $report = self::report(self::window() + ['by' => 'utm_content']);
        self::assertTrue($report['sales_lag_measured']);
        self::assertSame(30.0, $report['sales_lag_hours']);
        $yesterday = self::$firstDay + self::DAYS - 1;
        $settled = self::dayOf($report['sales_settled_through']);
        self::assertGreaterThanOrEqual($yesterday - 2, $settled);
        self::assertLessThan($yesterday, $settled);
        self::assertStringContainsString('within 30 hours of the click', $report['sales_settled_note']);
        $row = self::byName($report)['static-banner'];
        self::assertSame('holding', $row['status'], 'a steady ad is not worn by sales still to come');
        self::assertSame(gmdate('Y-m-d', $yesterday * 86400), $row['last_day']);

        // Read through to yesterday, the same days slope down: the case this
        // guards. One short day is read as noise as often as not, so the
        // guard shows in the trend and its odds, not always in the status.
        $days = array_map(static fn (int $t): array => [
            'd' => self::$firstDay + $t, 'impr' => 1000, 'clicks' => $sales($t), 'spend' => 100.0, 'conv' => $sales($t),
        ], range(0, self::DAYS - 1));
        $unsettled = FatigueModel::analyze(['ads' => [['name' => 'static-banner', 'days' => $days]],
            'has_spend' => true, 'has_conv' => true, 'first' => self::$firstDay, 'last' => $yesterday], ['events' => 'sales']);
        $read = $unsettled['ads'][0];
        self::assertLessThan(-0.05, $read['week']);
        self::assertGreaterThan(0.5, $read['pDown']);
        self::assertGreaterThan(-0.01, $row['change_per_week']);
        self::assertLessThan($read['pDown'] - 0.2, $row['chance_falling'] ?? 0.0);
    }

    public function testAnAdWhoseSalesSteppedDownIsWornAndInThePlan(): void
    {
        // 30 sales a day for 400 clicks, then 1 a day from 8 days before the
        // end: a flat level after the step, which the trend reads as no fall.
        $step = self::DAYS - 8;
        for ($t = 0; $t < self::DAYS; $t++) {
            self::click(self::USER, $t, self::FALLING, self::OUR_AD, 400, $t < $step ? 30 : 1, 40.0);
            self::click(self::USER, $t, self::STEADY, self::OUR_AD, 400, 30 + ($t % 3) - 1, 40.0);
        }
        $report = self::report(self::window() + ['by' => 'utm_content']);
        $rows = self::byName($report);
        $fell = $rows['spring-video'];
        self::assertSame('worn', $fell['status']);
        self::assertStringStartsWith(
            'Stepped down 97% on ' . gmdate('Y-m-d', (self::$firstDay + $step) * 86400) . ' and has stayed down',
            (string) $fell['why']
        );
        self::assertNotNull($fell['new_ad_live_by']);
        self::assertSame('holding', $rows['static-banner']['status']);
        self::assertSame(1, $report['summary']['worn']);
    }

    /** Clicks that cost nothing have no cost per sale and no target, never a target of 0. */
    /**
     * A long window is read a few ads at a time and only the days the model
     * reads are kept (FatigueInput): the answer is the model's over every
     * day the SQL holds, to the last bit. The ads are ranked by clicks in
     * the opposite order of their ids, their costs carry cents (so the order
     * the account's cost is summed in shows), one pauses for a month, one
     * has days that cost and drew no click, one ran only in the first weeks
     * and again yesterday.
     */
    public function testALongWindowAnswersAsTheModelOverEveryDay(): void
    {
        $from = -110;
        $shapes = [
            640106 => ['steady-long', 500],
            640105 => ['paused-long', 400],
            640104 => ['early-and-yesterday', 300],
        ];
        $raw = [];
        foreach ($shapes as $id => [$name, $clicks]) {
            self::q("INSERT INTO 202_utm_content SET utm_content_id = $id, utm_content = '$name'");
            $days = [];
            for ($t = $from; $t < self::DAYS; $t++) {
                if ($name === 'paused-long' && $t >= -60 && $t < -30) {
                    continue;
                }
                if ($name === 'early-and-yesterday' && $t >= $from + 20 && $t < self::DAYS - 1) {
                    continue;
                }
                $n = $name === 'steady-long' && $t % 9 === 4 ? 0 : $clicks + ($t * 7) % 23;
                $sales = $n === 0 ? 0 : (int) round($n * 0.05 * exp(0.004 * min(0, $t)));
                $cost = round(0.13 * $n + 1.37 + (($t * 3) % 10) / 100, 2);
                self::click(self::USER, $t, $id, self::OUR_AD, $n, $sales, $cost);
                $days[] = [
                    'd' => self::$firstDay + $t, 'impr' => $n, 'clicks' => $sales, 'spend' => $cost, 'conv' => $sales,
                    'revenue' => 0.0, 'mix' => $n > 0 ? 1.0 : null,
                ];
            }
            $raw[$name] = ['name' => $name, 'days' => $days];
        }
        $report = self::report([
            'time_from' => (string) (self::$noon - 12 * 3600 + $from * 86400),
            'time_to' => (string) (self::$noon + self::DAYS * 86400),
            'by' => 'utm_content',
        ]);
        $settled = self::dayOf($report['sales_settled_through']);
        // Ranked by clicks: the order the account's sums are folded in.
        $ads = [$raw['steady-long'], $raw['paused-long'], $raw['early-and-yesterday']];
        $first = self::$firstDay + $from;
        $last = self::$firstDay + self::DAYS - 1;
        $data = ['ads' => $ads, 'has_spend' => true, 'has_conv' => true, 'first' => $first, 'last' => $last];
        $model = FatigueModel::analyze(
            $data,
            ['events' => 'sales', 'settled' => $settled, 'salesSettled' => $settled]
        );
        $expected = FatigueController::present(
            $model,
            $data,
            ['steady-long' => 640106, 'paused-long' => 640105, 'early-and-yesterday' => 640104],
            'utm_content'
        );
        // The hour mix the SQL works out is one number for every day here, but a day's offset against
        // its week's (log of mix over mix) is not exactly 0 in floating point: rates and odds are compared
        // to 1e-12, and every sum (which no mix touches) to the last bit.
        self::assertSame(array_column($expected['data'], 'name'), array_column($report['data'], 'name'));
        foreach ($expected['data'] as $k => $row) {
            foreach ($row as $field => $value) {
                $what = "{$row['name']}: $field";
                if (is_float($value) && !in_array($field, ['spend', 'spend_7d', 'cost_per_sale_7d'], true)) {
                    $near = 1e-12 * max(1.0, abs($value));
                    self::assertEqualsWithDelta($value, $report['data'][$k][$field], $near, $what);
                } else {
                    self::assertSame($value, $report['data'][$k][$field], $what);
                }
            }
        }
        foreach (['avg_cost_per_sale', 'spend_7d', 'judged', 'statuses'] as $key) {
            self::assertSame($expected['summary'][$key], $report['summary'][$key], "summary $key");
        }
        foreach (['first_day', 'last_day', 'target', 'target_basis'] as $key) {
            self::assertSame($expected[$key], $report[$key], $key);
        }
        self::assertGreaterThan(0, $report['summary']['judged']);
        self::assertSame(3, $report['ads_read']);
    }

    /**
     * A long window of many ads is read without holding every day of every
     * ad (FatigueInput keeps about 40 an ad): 90 ads of 400 days, read in a
     * child process at a memory limit the report fits in only that way.
     */
    public function testManyAdsOverALongWindowAreReadInLittleMemory(): void
    {
        $from = -380;
        $rows = [];
        $id = 6450000;
        for ($a = 0; $a < 90; $a++) {
            $utm = 640110 + $a;
            self::q("INSERT INTO 202_utm_content SET utm_content_id = $utm, utm_content = 'long-$a'");
            for ($t = $from; $t < self::DAYS - 1; $t++) {
                $n = 200 + ($t * 7 + $a) % 41;
                $sales = (int) round($n * 0.05);
                $time = self::$noon + $t * 86400;
                $rows[] = '(' . self::USER . ', ' . ++$id . ", $time, 0, 1, 1, 0, 0, '0', $utm, " . self::OUR_AD
                    . ", $n, $n, $sales, 1, 0, 0, 0, 0, " . round(0.13 * $n, 2) . ')';
                if (count($rows) === 2000) {
                    self::insertClicks($rows);
                    $rows = [];
                }
            }
        }
        self::insertClicks($rows);
        $out = [];
        $status = 0;
        exec(
            escapeshellarg(PHP_BINARY) . ' -d memory_limit=' . self::LONG_READ_LIMIT . ' '
                . escapeshellarg(__DIR__ . '/fatigue-controller-memory-child.php') . ' ' . self::USER . ' '
                . (self::$noon - 12 * 3600 + $from * 86400) . ' ' . (self::$noon + self::DAYS * 86400) . ' 2>&1',
            $out,
            $status
        );
        $text = implode("\n", $out);
        self::assertSame(0, $status, $text);
        $r = json_decode((string) end($out), true);
        self::assertIsArray($r, $text);
        self::assertSame(self::LONG_READ_LIMIT, $r['limit']);
        self::assertSame(90, $r['ads']);
        self::assertSame(90, $r['judged']);
    }

    /** @param list<string> $rows */
    private static function insertClicks(array $rows): void
    {
        if ($rows === []) {
            return;
        }
        self::q('INSERT INTO 202_dataengine (user_id, click_id, click_time, ppc_network_id, ppc_account_id,'
            . ' aff_campaign_id, landing_page_id, keyword_id, variable_set_id, utm_content_id, text_ad_id, clicks,'
            . ' click_out, leads, click_lead, click_filtered, click_bot, payout, income, cost) VALUES '
            . implode(', ', $rows));
    }

    public function testNoCostReadsNoTargetRatherThanAZeroOne(): void
    {
        for ($t = 0; $t < self::DAYS; $t++) {
            self::click(self::USER, $t, self::FALLING, self::OUR_AD, 400, self::fallingSales($t), 0.0);
            self::click(self::USER, $t, self::STEADY, self::OUR_AD, 400, 12 + ($t % 3) - 1, 0.0);
        }
        foreach ([[], ['target' => '6']] as $asked) {
            $report = self::report(self::window() + ['by' => 'utm_content'] + $asked);
            self::assertNull($report['target']);
            self::assertFalse($report['target_is_auto']);
            self::assertNull($report['summary']['avg_cost_per_sale']);
            self::assertNull($report['summary']['spend_7d']);
            foreach ($report['data'] as $row) {
                self::assertNull($row['cost_per_sale_now']);
                self::assertNull($row['crosses_target']);
                self::assertNull($row['spend']);
            }
        }
    }

    /** A click at 23:30 local is that day's, though it is the next day in UTC (CLAUDE.md #29). */
    public function testDaysAreTheAccountsDays(): void
    {
        self::click(self::USER, 0, self::STEADY, self::OUR_AD, 10, 0, 1.0, 0, 23 * 3600 + 1800);
        $report = self::report(self::window() + ['by' => 'utm_content']);
        $row = self::byName($report)['static-banner'];
        self::assertSame(gmdate('Y-m-d', self::$firstDay * 86400), $row['first_day']);
        self::assertSame($row['first_day'], $row['last_day']);
        self::assertSame('thin', $row['status']);
    }

    /**
     * Today's clicks are left out (their sales are still coming in), and a
     * window that starts today is refused by name rather than read empty.
     */
    public function testTodayIsLeftOut(): void
    {
        self::click(self::USER, self::DAYS - 1, self::STEADY, self::OUR_AD, 10, 1, 1.0);
        self::click(self::USER, self::DAYS, self::STEADY, self::OUR_AD, 99, 9, 9.0, 0, 60);
        $report = self::report(self::window() + ['by' => 'utm_content']);
        self::assertTrue($report['today_left_out']);
        $row = self::byName($report)['static-banner'];
        self::assertSame(10, $row['exposures'], 'today\'s 99 clicks are not read');
        self::assertSame(gmdate('Y-m-d', (self::$firstDay + self::DAYS - 1) * 86400), $row['last_day']);
        self::assertTrue(self::report(['period' => 'last7', 'by' => 'utm_content'])['today_left_out']);
        self::assertFalse(self::report(['period' => 'yesterday', 'by' => 'utm_content'])['today_left_out']);
        $startingToday = ['time_from' => (string) (self::$noon + self::DAYS * 86400 - 6 * 3600)];
        foreach ([['period' => 'today'], $startingToday] as $params) {
            try {
                self::report($params + ['by' => 'utm_content']);
                self::fail('a window starting today answered');
            } catch (ValidationException $e) {
                self::assertSame([array_key_first($params)], array_keys($e->getFieldErrors()));
            }
        }
    }

    /** A click naming another account's text ad names nothing (CLAUDE.md #27). */
    public function testATextAdOfAnotherAccountIsNoRow(): void
    {
        self::click(self::USER, 0, self::STEADY, self::OUR_AD, 10, 1, 1.0);
        self::click(self::USER, 0, self::STEADY, self::THEIR_AD, 50, 1, 1.0);
        $rows = self::byName(self::report(self::window() + ['by' => 'text_ad']));
        self::assertSame(['ad' . self::OUR_AD], array_keys($rows));
        self::assertSame(10, $rows['ad' . self::OUR_AD]['exposures']);
    }

    public function testFiltersNarrowAClickDimension(): void
    {
        self::seedTrackedAds();
        self::q('UPDATE 202_dataengine SET aff_campaign_id = 2 WHERE user_id = ' . self::USER
            . ' AND utm_content_id = ' . self::STEADY);
        $rows = self::byName(self::report(self::window() + ['by' => 'utm_content', 'aff_campaign_id' => '2']));
        self::assertSame(['static-banner'], array_keys($rows));
    }

    private static function seedLedger(): void
    {
        self::q('INSERT INTO 202_ppc_networks SET ppc_network_id = ' . self::NETWORK . ', user_id = ' . self::USER
            . ", ppc_network_name = 'Meta', ppc_network_time = 0");
        self::q('INSERT INTO 202_ppc_network_variables SET ppc_variable_id = ' . self::NETWORK
            . ', ppc_network_id = ' . self::NETWORK
            . ", name = 'ad_id', parameter = 'ad_id', placeholder = '{ad_id}'");
        foreach ([640101 => 'ad_FALL', 640102 => 'ad_FLAT'] as $id => $ref) {
            self::q('INSERT INTO 202_custom_variables SET custom_variable_id = ' . $id
                . ', ppc_variable_id = ' . self::NETWORK . ", variable = '$ref'");
            self::q("INSERT INTO 202_variable_sets2 SET variable_set_id = $id, variables = '$id'");
        }
        $rows = [];
        for ($t = 0; $t < self::DAYS; $t++) {
            $hour = self::$noon + $t * 86400 - (self::$noon % 3600);
            $rows[] = self::ledgerRow('ad_FALL', $hour, 20000, (int) round(400 * exp(-0.06 * $t)), '50.00');
            $rows[] = self::ledgerRow('ad_FLAT', $hour, 20000, 300 + ($t % 2) * 10, '50.00');
            // The clicks the platform's ads sent: their sales are the ads'.
            self::click(self::USER, $t, 0, 0, 30, 3, 0.0, 640101);
            self::click(self::USER, $t, 0, 0, 30, 2, 0.0, 640102);
        }
        $ledger = new SpendLedger(new Connection(self::$db));
        [$parsed, $errors] = $ledger->parse(self::USER, $rows);
        self::assertSame([], $errors);
        $ledger->write(self::USER, $parsed);
        // A row in another currency is counted aside, never read.
        self::q('INSERT INTO 202_spend_ledger SET user_id = ' . self::USER
            . ", platform = 'meta', account_ref = 'act_eur',"
            . " ad_ref = 'ad_FALL', hour_start = " . ($rows[0]['hour_start']) . ", impressions = 99999, spend = 50,"
            . " currency = 'EUR', created_at = 0, updated_at = 0");
    }

    /** @return array<string, mixed> */
    private static function ledgerRow(string $ad, int $hourStart, int $impressions, int $clicks, string $spend): array
    {
        return ['platform' => 'meta', 'account_ref' => 'act_1', 'campaign_ref' => 'cmp_1', 'ad_group_ref' => null,
            'ad_ref' => $ad, 'hour_start' => $hourStart, 'impressions' => $impressions, 'clicks' => $clicks,
            'spend' => $spend, 'currency' => 'USD'];
    }

    public function testTheLedgersAdsAreReadByDefaultWithTheSalesOfTheirClicks(): void
    {
        self::seedLedger();
        $report = self::report(self::window());
        self::assertSame('ad', $report['by']);
        self::assertTrue($report['by_is_default']);
        self::assertSame(
            ['exposures' => 'impressions', 'events' => 'clicks', 'rate' => 'click_rate'],
            $report['measure']
        );
        self::assertTrue($report['sales_tied']);
        self::assertSame(1, $report['other_currency_rows']);
        self::assertSame(['meta'], $report['platforms']);
        $rows = self::byName($report);
        self::assertSame(['ad_FALL', 'ad_FLAT'], array_keys($rows));
        self::assertSame(
            20000 * self::DAYS,
            $rows['ad_FALL']['exposures'],
            'the other currency\'s impressions are not read'
        );
        self::assertSame(3 * self::DAYS, $rows['ad_FALL']['sales']);
        self::assertSame(2 * self::DAYS, $rows['ad_FLAT']['sales']);
        self::assertEqualsWithDelta(50.0 * self::DAYS, $rows['ad_FALL']['spend'], 1e-6);
        self::assertNull($rows['ad_FALL']['id']);
        self::assertContains($rows['ad_FALL']['status'], ['worn', 'wearing']);
        // Flat, so not wearing; over_target only when past the default target.
        self::assertContains($rows['ad_FLAT']['status'], ['holding', 'over_target']);
        if ($rows['ad_FLAT']['status'] === 'over_target') {
            self::assertSame(0, $rows['ad_FLAT']['crosses_target']['in_days']);
        }

        // A click dimension is still there to ask for.
        self::assertSame('utm_content', self::report(self::window() + ['by' => 'utm_content'])['by']);
        // And a click filter turns the default to it: the ledger cannot be narrowed by one.
        $filtered = self::report(self::window() + ['aff_campaign_id' => '1']);
        self::assertSame('utm_content', $filtered['by']);
        self::assertTrue($filtered['by_is_default']);
    }

    /**
     * The install's pooled check of the model's range is kept with a
     * learning but gives no range: not in the ads' crossing dates, not in
     * the learning block, also when an answer stored earlier carries one.
     * The account's own calibration still does.
     */
    public function testTheInstallsPooledCheckIsNoRangeInTheAnswer(): void
    {
        self::seedLedger();
        // A target the falling ad crosses in about 9 days.
        $params = self::window() + ['target' => '60'];
        $before = self::report($params);
        $record = ['flags' => 4, 'flags_right' => 3, 'steady_units' => 9, 'false_alarms' => 1, 'fell_units' => 5,
            'caught' => 3, 'false_alarm_upper' => 0.4, 'graded_days' => 300, 'unclear_days' => 100];
        $learned = [
            'version' => FatigueLearner::VERSION, 'basis' => 'default',
            'fall' => ['chance' => 0.97, 'week' => -0.07, 'held' => false, 'step' => 2, 'default_step' => 2],
            'prior' => ['used' => false, 'from' => 'default', 'samples' => 0, 'accounts' => 6, 'credibility' => null,
                'estimate' => null, 'record' => null, 'gate' => null],
            'false_alarm_target' => 0.05, 'confidence' => 0.9,
            'record' => $record, 'default_record' => $record,
            'warnings' => ['graded' => 30, 'model_covered' => 10, 'checked' => 20, 'checked_covered' => 20,
                'calibrated' => null,
                'pool' => ['q' => log(2), 'open' => false, 'checked' => 140, 'checked_covered' => 112, 'accounts' => 6,
                    'holds' => true],
                'pooled' => ['q' => log(2), 'open' => false, 'coverage' => 0.8]],
            'replay' => ['from' => 1, 'to' => 2, 'ad_reads' => 10, 'cut' => false, 'days' => 60, 'ads' => 2],
        ];
        $store = new FatigueLearningStore(new Connection(self::$db));
        $store->save(self::USER, FatigueLearningStore::LEDGER, $learned, self::$firstDay - 60, self::$firstDay, time());

        $after = self::report($params);
        self::assertSame('learned', $after['learning']['status']);
        self::assertSame(['graded', 'model_range_covered', 'calibrated', 'coverage_target', 'checked', 'checked_covered', 'by'],
            array_keys($after['learning']['warnings']));
        self::assertSame(
            json_encode($before['data'], JSON_PRESERVE_ZERO_FRACTION),
            json_encode($after['data'], JSON_PRESERVE_ZERO_FRACTION),
            'no ad reads differently for the pool\'s check'
        );
        $falling = self::byName($after)['ad_FALL']['crosses_target'];
        self::assertIsInt($falling['in_days']);
        self::assertGreaterThan(0, $falling['in_days']);
        self::assertNull($falling['learned']);

        // The account's own calibration, where it holds, gives the same ad its range: the comparison above sees one.
        $learned['warnings']['calibrated'] = ['axis' => 'time', 'bias' => 0.0, 'lo' => 0.0, 'hi' => log(2),
            'coverage' => 0.8, 'fitted_on' => 30];
        $store->save(self::USER, FatigueLearningStore::LEDGER, $learned, self::$firstDay - 60, self::$firstDay, time());
        self::assertIsArray(self::byName(self::report($params))['ad_FALL']['crosses_target']['learned']);
    }

    public function testTheLedgersAdsRefuseAClickFilterByName(): void
    {
        self::seedLedger();
        try {
            self::report(self::window() + ['by' => 'ad', 'aff_campaign_id' => '1', 'keyword' => 'shoes']);
            self::fail('by=ad with a click filter answered');
        } catch (ValidationException $e) {
            self::assertSame(['aff_campaign_id', 'keyword'], array_keys($e->getFieldErrors()));
            self::assertStringContainsString('by=ad cannot filter by aff_campaign_id, keyword', $e->getMessage());
        }
    }

    public function testWithNoClickNamingAnAdNoSaleIsTiedToOne(): void
    {
        self::seedLedger();
        self::q('DELETE FROM 202_ppc_network_variables WHERE ppc_network_id = ' . self::NETWORK);
        $report = self::report(self::window() + ['by' => 'ad']);
        self::assertFalse($report['sales_tied']);
        self::assertStringContainsString('ad_id={ad_id}', $report['sales_note']);
        $row = self::byName($report)['ad_FALL'];
        self::assertNull($row['sales']);
        self::assertNull($row['cost_per_sale_7d']);
        self::assertNull($row['crosses_target']);
        self::assertContains($row['status'], ['worn', 'wearing'], 'the click rate is still judged');
    }

    public function testAnAdNoClickIsTiedToIsNotJudgedOnSalesNorCountedInTheAverage(): void
    {
        self::seedLedger();
        // ad_FALL's clicks still come in, but nothing names the ad any more.
        self::q('DELETE FROM 202_custom_variables WHERE custom_variable_id = 640101');
        $report = self::report(self::window() + ['by' => 'ad']);
        self::assertTrue($report['sales_tied']);
        self::assertSame(1, $report['ads_without_sales']);
        $rows = self::byName($report);
        $untied = $rows['ad_FALL'];
        self::assertNull($untied['sales']);
        self::assertNull($untied['sales_7d']);
        self::assertNull($untied['cost_per_sale_7d']);
        self::assertNull($untied['cost_per_sale_now']);
        self::assertNull($untied['crosses_target'], 'a zero that is not a zero crosses no target');
        self::assertContains($untied['status'], ['worn', 'wearing'], 'the click rate is still judged');
        self::assertSame(2 * self::DAYS, $rows['ad_FLAT']['sales']);
        self::assertNotNull($rows['ad_FLAT']['cost_per_sale_now']);
        // The average and the target are ad_FLAT's alone: 50 a day over 2 sales a day.
        self::assertEqualsWithDelta(25.0, $report['summary']['avg_cost_per_sale'], 1e-9);
        self::assertEqualsWithDelta(30.0, $report['target'], 1e-9);
        self::assertTrue($report['target_is_auto']);
        self::assertSame('above_average', $report['target_basis'], 'no sale brought in revenue');
        self::assertNull($report['revenue_per_sale']);
    }

    public function testTheLedgersNewestSalesStillComingLeaveCostPerSaleNotTheClickTrend(): void
    {
        self::seedLedger();
        // Yesterday's clicks have not converted yet.
        $yesterday = self::$noon + (self::DAYS - 1) * 86400;
        self::q('UPDATE 202_dataengine SET leads = 0, click_lead = 0 WHERE user_id = ' . self::USER
            . ' AND click_time = ' . $yesterday);
        $report = self::report(self::window());
        self::assertSame('ad', $report['by']);
        $settled = self::dayOf($report['sales_settled_through']);
        self::assertLessThan(self::$firstDay + self::DAYS - 1, $settled);
        self::assertStringContainsString('its clicks are all read', $report['sales_settled_note']);
        $flat = self::byName($report)['ad_FLAT'];
        // Every settled day: 50 of spend over 2 sales.
        self::assertEqualsWithDelta(25.0, $flat['cost_per_sale_7d'], 1e-9);
        self::assertEqualsWithDelta(20.0, $report['summary']['avg_cost_per_sale'], 1e-9, '100 a day over 5 sales');
        // The clicks of every day are read, yesterday's included.
        self::assertSame(gmdate('Y-m-d', (self::$firstDay + self::DAYS - 1) * 86400), $flat['last_day']);
        $clicks7 = 0;
        for ($t = self::DAYS - 7; $t < self::DAYS; $t++) {
            $clicks7 += 300 + ($t % 2) * 10;
        }
        self::assertSame($clicks7, $flat['events_7d']);
    }

    public function testWithRevenueTheTargetIsWhatASaleBringsIn(): void
    {
        self::seedLedger();
        // Every sale of the ads' clicks brings in 40; the other account's
        // revenue is not this account's.
        self::q('UPDATE 202_dataengine SET income = leads * 40 WHERE user_id = ' . self::USER);
        self::recordRevenueCurrency();
        self::click(self::OTHER, 0, 0, 0, 30, 3, 0.0, 640101);
        self::q('UPDATE 202_dataengine SET income = 9999 WHERE user_id = ' . self::OTHER);
        $report = self::report(self::window());
        self::assertSame('break_even', $report['target_basis']);
        self::assertEqualsWithDelta(40.0, $report['revenue_per_sale'], 1e-9);
        self::assertEqualsWithDelta(40.0, $report['target'], 1e-9);
        self::assertTrue($report['target_is_auto']);
        $own = self::report(self::window() + ['target' => '35']);
        self::assertSame('yours', $own['target_basis']);
        self::assertEqualsWithDelta(35.0, $own['target'], 1e-9);
    }

    public function testNetLossDoesNotUseTheRelativeCostTarget(): void
    {
        self::seedLedger();
        self::q('UPDATE 202_dataengine SET income = leads * -4 WHERE user_id = ' . self::USER);
        self::recordRevenueCurrency();

        $report = self::report(self::window());
        self::assertSame('nonpositive_revenue', $report['target_basis']);
        self::assertSame(-4.0, $report['revenue_per_sale']);
        self::assertNull($report['target']);
        self::assertFalse($report['target_is_auto']);
        self::assertNotNull($report['summary']['avg_cost_per_sale']);
    }

    public function testAHistoricalCurrencyMismatchLeavesOnlyTheRateSchedule(): void
    {
        self::seedTrackedAds();
        self::q('UPDATE 202_dataengine SET income = leads * 20 WHERE user_id = ' . self::USER);
        self::recordRevenueCurrency();

        $params = self::window() + ['by' => 'utm_content'];
        $usd = self::report($params);
        self::assertSame('break_even', $usd['target_basis']);
        self::assertSame(20.0, $usd['target']);

        self::q("UPDATE 202_users_pref SET user_account_currency = 'EUR' WHERE user_id = " . self::USER);
        $eur = self::report($params);
        self::assertSame('unverified_currency', $eur['target_basis']);
        self::assertNull($eur['target']);
        self::assertNull($eur['revenue_per_sale']);
        self::assertNotEmpty($eur['data']);
    }

    public function testRevenueWithoutMatchingLedgerRowsHasNoProfitabilityTarget(): void
    {
        self::seedLedger();
        self::q('UPDATE 202_dataengine SET income = leads * 20 WHERE user_id = ' . self::USER);

        $report = self::report(self::window() + ['by' => 'ad']);
        self::assertSame('unverified_currency', $report['target_basis']);
        self::assertNull($report['target']);
        self::assertNull($report['revenue_per_sale']);
        self::assertNotEmpty($report['data']);
    }

    public function testFullyRefundedSettledClickHasVerifiedZeroRevenue(): void
    {
        self::seedLedger();
        $user = self::USER;
        self::q("UPDATE 202_dataengine SET utm_content_id = " . self::FALLING . " WHERE user_id = $user");
        self::q("INSERT INTO 202_conversion_logs
            (click_id, user_id, campaign_id, click_payout, click_time, conv_time, time_difference, pixel_type,
             user_agent, dedupe_key, currency)
            SELECT click_id, user_id, 1, 17.75, click_time, click_time, '', 0, '', 'fatigue-payment', 'USD'
            FROM 202_dataengine WHERE user_id = $user AND leads > 0 AND income = 0
            ORDER BY click_time, click_id LIMIT 1");
        self::assertSame(1, self::$db->affected_rows);
        $sale = self::$db->insert_id;
        self::q("INSERT INTO 202_conversion_logs
            (click_id, user_id, campaign_id, click_payout, click_time, conv_time, time_difference, pixel_type,
             user_agent, dedupe_key, currency, reverses_conv_id)
            SELECT click_id, user_id, campaign_id, -17.75, click_time, conv_time, '', 0, '',
                   'fatigue-full-refund', 'USD', conv_id
            FROM 202_conversion_logs WHERE conv_id = $sale");
        $refund = self::$db->insert_id;

        foreach (['ad', 'utm_content'] as $by) {
            $report = self::report(self::window() + ['by' => $by]);
            self::assertSame('nonpositive_revenue', $report['target_basis'], $by);
            self::assertSame(0.0, $report['revenue_per_sale'], $by);
            self::assertNull($report['target'], $by);
            self::assertFalse($report['target_is_auto'], $by);
        }

        self::q("UPDATE 202_conversion_logs SET currency = 'EUR' WHERE conv_id = $refund");
        foreach (['ad', 'utm_content'] as $by) {
            $report = self::report(self::window() + ['by' => $by]);
            self::assertSame('unverified_currency', $report['target_basis'], $by);
            self::assertNull($report['revenue_per_sale'], $by);
            self::assertNull($report['target'], $by);
        }

        self::q("UPDATE 202_conversion_logs SET deleted = 1 WHERE conv_id IN ($sale, $refund)");
        $other = self::OTHER;
        self::q("INSERT INTO 202_conversion_logs
            (click_id, user_id, campaign_id, click_payout, click_time, conv_time, time_difference, pixel_type,
             user_agent, dedupe_key, currency)
            SELECT click_id, $other, campaign_id, 100, click_time, conv_time, '', 0, '', 'fatigue-foreign', 'EUR'
            FROM 202_conversion_logs WHERE conv_id = $sale");
        foreach (['ad', 'utm_content'] as $by) {
            $report = self::report(self::window() + ['by' => $by]);
            self::assertSame('above_average', $report['target_basis'], $by);
            self::assertNull($report['revenue_per_sale'], $by);
            self::assertNotNull($report['target'], $by);
        }
    }

    /** @dataProvider offsettingRevenue */
    public function testOffsettingSettledRevenueHasNoProfitabilityCrossing(bool $sameDay): void
    {
        self::seedLedger();
        self::q('UPDATE 202_dataengine SET utm_content_id = ' . self::FALLING . ' WHERE user_id = ' . self::USER);
        $payments = $sameDay ? [0 => '25.00', 1 => '-25.00'] : [0 => '0.10', 86400 => '0.20', 172800 => '-0.30'];
        foreach ($payments as $offset => $amount) {
            $day = intdiv($offset, 86400);
            $seconds = $offset % 86400;
            self::click(self::USER, $day, self::FALLING, self::OUR_AD, 1, 1, 10.0, 640101, 12 * 3600 + $seconds);
            // The click id is assigned in the fixture, so identify the row by insertion order.
            self::q("UPDATE 202_dataengine SET income = $amount WHERE user_id = " . self::USER . ' ORDER BY click_id DESC LIMIT 1');
        }
        self::recordRevenueCurrency();

        foreach (['ad', 'utm_content'] as $by) {
            $report = self::report(self::window() + ['by' => $by]);
            self::assertSame('nonpositive_revenue', $report['target_basis'], $by);
            self::assertSame(0.0, $report['revenue_per_sale'], $by);
            self::assertNull($report['target'], $by);
        }
    }

    /** @return array<string, array{bool}> */
    public static function offsettingRevenue(): array
    {
        return ['one day' => [true], 'decimal amounts over three days' => [false]];
    }

    private static function recordRevenueCurrency(): void
    {
        self::q("INSERT INTO 202_conversion_logs
            (click_id, user_id, campaign_id, click_payout, click_time, conv_time, time_difference, pixel_type,
             user_agent, dedupe_key, currency)
            SELECT click_id, user_id, 1, income, click_time, click_time, '', 0, '', 'fatigue-currency', 'USD'
            FROM 202_dataengine WHERE income <> 0 AND user_id = " . self::USER);
    }

    public function testAnAdMovedToHoursThatClickLessIsNotWear(): void
    {
        // The account clicks 2% at 14:00 and 1% at 02:00. Two ads show half
        // and half; one shows mostly by day until day 10 and mostly by night
        // after; one is reported a day at a time, so its hours are unknown.
        $local = self::$noon - 12 * 3600;
        $rows = [];
        for ($t = 0; $t < self::DAYS; $t++) {
            $byDay = $t < 10 ? 0.8 : 0.2;
            foreach (['ad_H1' => 0.5, 'ad_H2' => 0.5, 'ad_MOVED' => $byDay] as $ad => $share) {
                foreach ([14, 2] as $h) {
                    $impr = (int) round(20000 * ($h === 14 ? $share : 1 - $share));
                    $clicks = (int) round($impr * ($h === 14 ? 0.02 : 0.01));
                    $rows[] = self::ledgerRow($ad, $local + $t * 86400 + $h * 3600, $impr, $clicks, '10.00');
                }
            }
            // A whole day in one row, stamped 14:00: it says nothing of 14:00's rate.
            $rows[] = self::ledgerRow('ad_DAILY', $local + $t * 86400 + 14 * 3600, 20000, 200, '20.00');
        }
        $ledger = new SpendLedger(new Connection(self::$db));
        [$parsed, $errors] = $ledger->parse(self::USER, $rows);
        self::assertSame([], $errors);
        $ledger->write(self::USER, $parsed);

        $ads = self::byName(self::report(self::window()));
        self::assertSame('holding', $ads['ad_MOVED']['status']);
        // 0.8 of its impressions at a share of 4/3 and 0.2 at 2/3, then the reverse: a mix of 0.8 against 1.2.
        self::assertEqualsWithDelta(0.8 / 1.2 - 1, $ads['ad_MOVED']['hour_mix_change'], 0.01);
        self::assertEqualsWithDelta(0.0, $ads['ad_MOVED']['change_per_week'], 0.02);
        self::assertStringContainsString('hours that click 33% less', (string) $ads['ad_MOVED']['why']);
        self::assertEqualsWithDelta(0.012, $ads['ad_MOVED']['rate_now'], 0.0005, 'the rate at the hours it shows now');
        self::assertEqualsWithDelta(0.0, $ads['ad_H1']['hour_mix_change'], 1e-9);
        self::assertSame('holding', $ads['ad_H1']['status']);
        self::assertNull($ads['ad_DAILY']['hour_mix_change'], 'a day in one row says nothing of its hours');
    }

    public function testAClickDimensionReadsTheHoursItsClicksCameAt(): void
    {
        // The account's clicks sell 5% at 14:00 and 2% at 02:00; one value
        // of utm_content moves its clicks from day to night on day 10.
        for ($t = 0; $t < self::DAYS; $t++) {
            foreach ([self::FALLING => $t < 10 ? 480 : 120, self::STEADY => 300] as $utm => $day) {
                $night = 600 - $day;
                self::click(self::USER, $t, $utm, self::OUR_AD, $day, (int) round($day * 0.05), 10.0, 0, 14 * 3600);
                self::click(self::USER, $t, $utm, self::OUR_AD, $night, (int) round($night * 0.02), 10.0, 0, 2 * 3600);
            }
        }
        $report = self::report(self::window() + ['by' => 'utm_content']);
        $ads = self::byName($report);
        // Its hours sell less, so it costs more per sale: past the target on
        // its cost now, not surely on 7 days' sales, and never wear.
        self::assertSame(0, $ads['spring-video']['crosses_target']['in_days']);
        self::assertSame('holding', $ads['spring-video']['status']);
        self::assertStringStartsWith('Its cost per sale now is past the target, but not surely', (string) $ads['spring-video']['why']);
        self::assertLessThan(-0.2, $ads['spring-video']['hour_mix_change']);
        self::assertStringContainsString('hours that sell', (string) $ads['spring-video']['why']);
        self::assertEqualsWithDelta(0.0, $ads['static-banner']['hour_mix_change'], 1e-9);
    }

    /**
     * What the model holds grows with ad-days, so past AD_DAYS_MAX a window
     * reads the most exposed ads that fit and says it read fewer: on the
     * ledger and on a click dimension alike.
     */
    public function testAWindowOfMoreAdDaysThanTheBoundReadsTheMostExposedAdsAndSaysSo(): void
    {
        self::seedLedger();
        self::seedTrackedAds();
        // Two ads over the window on each: the ledger's, and the tracked ones the click dimension reads.
        foreach (['ad' => self::window(), 'utm_content' => self::window() + ['by' => 'utm_content']] as $by => $params) {
            $whole = (new FatigueController(self::$db, self::USER, 2 * self::DAYS))->fatigue($params);
            self::assertSame([2, false], [$whole['ads_read'], $whole['truncated']], "$by: both ads fit");
            $cut = (new FatigueController(self::$db, self::USER, 2 * self::DAYS - 1))->fatigue($params);
            self::assertSame([1, true, 1], [$cut['ads_read'], $cut['truncated'], count($cut['data'])],
                "$by: one ad-day short, one ad is read and the answer says there were more");
        }
        self::assertSame(FatigueController::AD_DAYS_MAX,
            (new \ReflectionParameter([FatigueController::class, '__construct'], 'adDaysMax'))->getDefaultValue());
    }

    public function testAnEmptyWindowAnswersNoAds(): void
    {
        $report = self::report(['period' => 'yesterday', 'by' => 'utm_content']);
        self::assertSame([], $report['data']);
        self::assertSame(0, $report['summary']['ads']);
        self::assertNull($report['first_day']);
        self::assertFalse($report['truncated']);
        // No window asked is the last 30 days; nothing here either way.
        self::assertSame([], self::report([])['data']);
    }
}
