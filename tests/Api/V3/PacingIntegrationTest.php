<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\PacingController;
use PHPUnit\Framework\TestCase;
use Prosper202\Conversion\Ledger\MatchMethod;
use Prosper202\Conversion\MysqlConversionRepository;
use Prosper202\Database\Connection;
use Prosper202\Database\SchemaInstaller;
use Prosper202\Report\Pacing\PaceEngine;
use Prosper202\Spend\LedgerCost;

/**
 * GET /reports/pacing on a real server (CLAUDE.md #9): the account's days are
 * its own timezone's, read through the reports' own daily series; today is
 * left out of the month so far, as are the last day of the month before and
 * another account's clicks, and a report filter narrows the days.
 *
 * Skips unless a scratch database is configured (P202_TEST_DB_HOST,
 * P202_TEST_DB_PORT, P202_TEST_DB_USER, P202_TEST_DB_PASS, P202_TEST_DB_NAME);
 * it installs the schema there and writes users 6401 and 6402's rows.
 *
 * @group integration
 */
final class PacingIntegrationTest extends TestCase
{
    private const USER = 6401;
    private const OTHER = 6402;
    private const MIDNIGHT_TRANSITION_USER = 6403;
    private const WRITER_CLICK = 64019001;
    private const ZONE = 'America/New_York';

    private static ?\mysqli $db = null;

    /** @var array<string, int> */
    private static array $networks = [];

    private static int $now = 0;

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
        self::$db = $db;
        self::q("SET SESSION sql_mode=''");
        (new SchemaInstaller($db))->install();
        self::q("SET SESSION sql_mode='ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,"
            . "NO_ENGINE_SUBSTITUTION'");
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
        foreach ([self::USER, self::OTHER, self::MIDNIGHT_TRANSITION_USER] as $u) {
            self::$db->query("DELETE FROM 202_dataengine WHERE user_id = $u");
            self::$db->query("DELETE FROM 202_spend_ledger WHERE user_id = $u");
            self::$db->query("DELETE FROM 202_ppc_networks WHERE user_id = $u");
            self::$db->query("DELETE FROM 202_users WHERE user_id = $u");
        }
        self::removeWriterClick();
        self::$networks = [];
    }

    /** The click the ledger-writer test records on, and every row its conversions roll up into. */
    private static function removeWriterClick(): void
    {
        $writerClick = self::WRITER_CLICK;
        $user = self::USER;
        foreach (['202_dataengine', '202_conversion_logs', '202_clicks', '202_clicks_spy'] as $table) {
            if (self::$db->query("DELETE FROM $table WHERE user_id = $user AND click_id = $writerClick") === false) {
                throw new \RuntimeException(self::$db->error . " removing the writer click from $table");
            }
        }
    }

    private static function localTime(string $local): int
    {
        return (new \DateTimeImmutable($local, new \DateTimeZone(self::ZONE)))->getTimestamp();
    }

    private static function seed(): void
    {
        self::cleanUp();
        foreach ([self::USER, self::OTHER] as $u) {
            self::q("INSERT INTO 202_users SET user_id = $u, user_name = 'pace$u', user_email = 'pace$u@example.com',"
                . " user_dash_email = '', user_pass = 'x', user_timezone = '" . self::ZONE . "',"
                . " user_time_register = 0, install_hash = '', user_hash = ''");
        }
        $networks = [
            'search' => [self::USER, 'Search'],
            'social' => [self::USER, 'Social'],
            'theirs' => [self::OTHER, 'Search'],
        ];
        foreach ($networks as $key => [$u, $name]) {
            self::q("INSERT INTO 202_ppc_networks SET user_id = $u, ppc_network_name = '$name', ppc_network_time = 0");
            self::$networks[$key] = (int) self::$db->insert_id;
        }

        // 10pm on the 10th of December in New York, already the 11th in UTC.
        self::$now = self::localTime('2026-12-10 22:00:00');
        $click = 0;
        $row = static function (int $user, int $network, int $time, int $leads, float $cost) use (&$click): void {
            $click++;
            self::q("INSERT INTO 202_dataengine SET user_id = $user, click_id = " . (640100 + $click)
                . ", click_time = $time, ppc_account_id = 1, ppc_network_id = $network, keyword_id = 0, clicks = 1,"
                . ' landing_page_id = 0, ip_id = 0, click_referer_site_url_id = 0, device_id = 0, c1_id = 0,'
                . ' utm_source_id = 0, rotator_id = 0, rule_id = 0,'
                . " click_out = 1, leads = $leads, click_lead = " . ($leads > 0 ? 1 : 0) . ','
                . ' click_filtered = 0, click_bot = 0,'
                . " payout = 0, income = 0, cost = $cost");
        };
        // Noon every day from November 1st through today: $100 and 4 sales.
        $day = new \DateTimeImmutable('2026-11-01 12:00:00', new \DateTimeZone(self::ZONE));
        for (; $day->getTimestamp() <= self::$now; $day = $day->modify('+1 day')) {
            $row(self::USER, self::$networks['search'], $day->getTimestamp(), 4, 100.0);
            $row(self::OTHER, self::$networks['theirs'], $day->getTimestamp(), 40, 999.0);
        }
        // 2am UTC on December 5th is 9pm on the 4th in New York.
        $utc = static fn (string $at): int => (new \DateTimeImmutable($at, new \DateTimeZone('UTC')))->getTimestamp();
        $row(self::USER, self::$networks['social'], $utc('2026-12-05 02:00:00'), 1, 7.0);
        // 3am UTC on December 1st is still November 30th there.
        $row(self::USER, self::$networks['social'], $utc('2026-12-01 03:00:00'), 1, 5.0);
    }

    private function pacing(array $params, int $user = self::USER): array
    {
        $answer = (new PacingController(self::$db, $user, null, self::$now))->pacing($params);
        self::assertIsArray($answer['other_currencies']);

        return $answer['data'];
    }

    public function testTheMonthSoFarIsTheAccountsOwnDaysThroughYesterday(): void
    {
        $a = $this->pacing(['budget' => '3100', 'platform' => 'google']);
        self::assertSame('2026-12-10', $a['today']);
        self::assertSame(self::ZONE, $a['timezone']);
        self::assertSame([
            'month' => '2026-12', 'start' => '2026-12-01', 'end' => '2026-12-31',
            'days' => 31, 'days_done' => 9, 'days_left' => 22, 'through' => '2026-12-09',
        ], $a['month']);
        self::assertTrue($a['tracked']);
        // Nine days at $100, and the $7 that was the 4th in New York; not
        // today's $100, not November 30th's $5, not the other account's.
        self::assertEqualsWithDelta(907.0, $a['so_far']['spend'], 1e-9);
        self::assertEqualsWithDelta(37.0, $a['so_far']['conversions'], 1e-9);
        self::assertSame(
            array_map(static fn (int $d): string => sprintf('2026-12-%02d', $d), range(1, 9)),
            array_column($a['days'], 'date')
        );
        self::assertEqualsWithDelta(107.0, $a['days'][3]['spend'], 1e-9);
        self::assertEqualsWithDelta(100.0, $a['days'][4]['spend'], 1e-9);
        self::assertEqualsWithDelta((3100.0 - 907.0) / 22, $a['plan']['daily_budget'], 1e-9);
        self::assertEqualsWithDelta(3100.0, $a['plan']['month_cap'], 1e-6);
        self::assertNotEmpty($a['currency']);
        self::assertGreaterThan(0.0, $a['forecast']['spend']['mid']);
    }

    public function testObservedRevenueIsReportedWithoutANonpositiveForecast(): void
    {
        $search = self::$networks['search'];
        $social = self::$networks['social'];
        $user = self::USER;
        $time = self::localTime('2026-12-04 12:00:00');
        $socialTime = self::localTime('2026-12-04 21:00:00');
        self::$db->begin_transaction();
        try {
            $missing = $this->pacing([]);
            self::assertNull($missing['so_far']['revenue']);
            self::assertNull($missing['days'][3]['revenue']);

            self::q("UPDATE 202_dataengine SET income = -30 WHERE user_id = $user
                AND ppc_network_id = $search AND click_time = $time");
            self::assertSame(1, self::$db->affected_rows);
            self::assertNull($this->pacing([])['so_far']['revenue'], 'a rollup without ledger currency cannot be labeled');
            $this->stampPacingRevenue($search, $time, -30);
            $refund = $this->pacing([]);
            self::assertSame(-30.0, $refund['so_far']['revenue']);
            self::assertSame(-30.0, $refund['days'][3]['revenue']);
            self::assertNull($refund['forecast']['revenue']);
            self::assertNull($refund['forecast']['roas']);

            self::q("UPDATE 202_dataengine SET income = 30 WHERE user_id = $user
                AND ppc_network_id = $social AND click_time = $socialTime");
            self::assertSame(1, self::$db->affected_rows);
            $this->stampPacingRevenue($social, $socialTime, 30);
            $offset = $this->pacing([]);
            self::assertSame(0.0, $offset['so_far']['revenue']);
            self::assertSame(0.0, $offset['days'][3]['revenue']);
            self::assertNull($offset['forecast']['revenue']);
            self::assertNull($offset['forecast']['roas']);

            $positive = $this->pacing(['ppc_network_id' => (string) $social]);
            self::assertSame(30.0, $positive['so_far']['revenue']);
            self::assertGreaterThan(0, $positive['forecast']['roas']);

            self::q("UPDATE 202_conversion_logs SET currency = 'EUR' WHERE user_id = $user AND click_time = $time");
            $mixed = $this->pacing([]);
            self::assertSame($offset['so_far']['spend'], $mixed['so_far']['spend']);
            self::assertSame($offset['so_far']['conversions'], $mixed['so_far']['conversions']);
            self::assertNull($mixed['so_far']['revenue']);
            self::assertNull($mixed['days'][3]['revenue']);
            self::assertNull($mixed['forecast']['revenue']);
            self::assertNull($mixed['forecast']['roas']);
            self::assertSame($positive, $this->pacing(['ppc_network_id' => (string) $social]));
        } finally {
            self::$db->rollback();
        }
    }

    public function testRevenueEvidenceStaysOnItsObservedDayAndMonth(): void
    {
        $source = self::$networks['search'];
        $user = self::USER;
        $november = self::localTime('2026-11-30 12:00:00');
        $missing = self::localTime('2026-12-03 12:00:00');
        $december = self::localTime('2026-12-04 12:00:00');
        $read = fn (): array => $this->pacing(['ppc_network_id' => (string) $source]);
        self::$db->begin_transaction();
        try {
            $this->stampPacingRevenue($source, $november, 0);
            self::q("UPDATE 202_conversion_logs SET explicit_zero_payout = 1 WHERE user_id = $user AND click_time = $november");
            self::q("DELETE FROM 202_dataengine WHERE user_id = $user AND ppc_network_id = $source AND click_time = $missing");

            $priorZero = $read();
            self::assertNull($priorZero['so_far']['revenue']);
            self::assertNull($priorZero['days'][3]['revenue']);
            self::assertNull($priorZero['forecast']['revenue']);

            $this->stampPacingRevenue($source, $december, 0);
            self::q("UPDATE 202_conversion_logs SET explicit_zero_payout = 1 WHERE user_id = $user AND click_time = $december");
            $currentZero = $read();
            self::assertSame(0.0, $currentZero['so_far']['revenue']);
            self::assertSame([
                'date' => '2026-12-03',
                'spend' => 0.0,
                'spend_complete' => true,
                'unallocated' => 0.0,
                'conversions' => 0.0,
                'conversions_to_come' => 0.0,
                'sales_complete' => true,
                'revenue' => null,
            ], $currentZero['days'][2]);
            self::assertSame(0.0, $currentZero['days'][3]['revenue']);
            self::assertNull($currentZero['days'][4]['revenue']);
            self::assertNull($currentZero['forecast']['roas']);

            self::q("UPDATE 202_dataengine SET income = 30 WHERE user_id = $user
                AND ppc_network_id = $source AND click_time = $november");
            self::q("UPDATE 202_conversion_logs SET click_payout = 30 WHERE user_id = $user AND click_time = $november");
            $withHistory = $read();
            self::assertSame(0.0, $withHistory['so_far']['revenue']);
            self::assertGreaterThan(0.0, $withHistory['forecast']['roas']);
        } finally {
            self::$db->rollback();
        }
    }

    private function stampPacingRevenue(int $network, int $time, int $payout): void
    {
        $user = self::USER;
        self::q("INSERT INTO 202_conversion_logs
            (user_id, click_id, campaign_id, click_time, conv_time, click_payout, deleted,
                time_difference, pixel_type, user_agent, payable, currency, dedupe_key)
            SELECT user_id, click_id, 1, click_time, click_time, $payout, 0, '', 0, '', 1, 'USD', 'pacing-currency'
            FROM 202_dataengine WHERE user_id = $user AND ppc_network_id = $network AND click_time = $time");
    }

    public function testASameClickFullRefundKeepsItsObservedZero(): void
    {
        $user = self::USER;
        $network = self::$networks['search'];
        $time = self::localTime('2026-12-04 12:00:00');
        $params = ['ppc_network_id' => (string) $network];
        self::$db->begin_transaction();
        try {
            $click = self::$db->query("SELECT click_id FROM 202_dataengine
                WHERE user_id = $user AND ppc_network_id = $network AND click_time = $time")->fetch_row()[0];
            self::q("INSERT INTO 202_conversion_logs SET user_id = $user, click_id = $click, campaign_id = 1,
                click_time = $time, conv_time = $time, click_payout = 30, deleted = 1,
                time_difference = '', pixel_type = 0, user_agent = '', payable = 1, currency = 'USD',
                dedupe_key = 'pacing-sale'");
            $sale = self::$db->insert_id;
            self::assertNull($this->pacing($params)['so_far']['revenue'], 'a deleted sale is not evidence');

            self::q("UPDATE 202_conversion_logs SET deleted = 0 WHERE conv_id = $sale AND user_id = $user");
            self::q("INSERT INTO 202_conversion_logs SET user_id = $user, click_id = $click, campaign_id = 1,
                click_time = $time, conv_time = $time, click_payout = -30, reverses_conv_id = $sale,
                time_difference = '', pixel_type = 0, user_agent = '', payable = 1, currency = 'USD',
                dedupe_key = 'pacing-refund'");
            // The production rollup keeps the seeded lead and nets the two amounts to zero.
            $refund = $this->pacing($params);
            self::assertSame(0.0, $refund['days'][3]['revenue']);
            self::assertSame(0.0, $refund['so_far']['revenue']);
            self::assertNull($refund['forecast']['revenue']);
            self::assertNull($refund['forecast']['roas']);
            self::assertNull($this->pacing(['ppc_network_id' => (string) self::$networks['social']])['so_far']['revenue']);

            self::q("UPDATE 202_conversion_logs SET currency = 'EUR' WHERE reverses_conv_id = $sale");
            self::assertNull($this->pacing($params)['so_far']['revenue']);
        } finally {
            self::$db->rollback();
        }
    }

    public function testLedgerWriteMustReconcileWithTheRollupToReportAnObservedZero(): void
    {
        try {
            $this->writeAndReconcile();
        } finally {
            // Its sale is not part of the seed the other tests count.
            self::removeWriterClick();
        }
    }

    private function writeAndReconcile(): void
    {
        $user = self::USER;
        $click = self::WRITER_CLICK;
        $time = self::localTime('2026-12-04 12:00:00');
        self::q("INSERT INTO 202_clicks SET click_id = $click, user_id = $user, aff_campaign_id = 0,
            ppc_account_id = 0, click_cpc = 0, click_payout = 0, click_lead = 0, click_time = $time");
        $conn = new Connection(self::$db);
        $repo = new MysqlConversionRepository($conn);
        $input = [
            'click_id' => $click, 'click_time' => $time, 'conv_time' => self::$now,
            'source' => 'postback', 'skip_ltv' => true,
        ];

        $repo->record($user, $input + ['transaction_id' => 'conversion-only'], MatchMethod::CLICK_ID);
        $only = $this->pacing([]);
        self::assertNull($only['days'][3]['revenue']);
        self::assertNull($only['so_far']['revenue']);

        $repo->record($user, $input + ['transaction_id' => 'known-zero', 'payout' => '0', 'currency' => 'USD'], MatchMethod::CLICK_ID);
        $zero = $this->pacing([]);
        self::assertSame(0.0, $zero['days'][3]['revenue']);
        self::assertSame(0.0, $zero['so_far']['revenue']);
        self::assertNull($zero['forecast']['revenue']);
        self::assertNull($zero['forecast']['roas']);

        $sale = $conn->transaction(static fn (): array => $repo->recordInTransaction(
            $user,
            $input + ['transaction_id' => 'settled-later', 'payout' => '30', 'currency' => 'USD'],
            MatchMethod::CLICK_ID
        ));
        $stale = $this->pacing([]);
        self::assertNull($stale['days'][3]['revenue']);
        self::assertNull($stale['so_far']['revenue']);

        $repo->afterRecordInTransaction($user, $sale);
        $settled = $this->pacing([]);
        self::assertSame(30.0, $settled['days'][3]['revenue']);
        self::assertSame(30.0, $settled['so_far']['revenue']);
        self::assertGreaterThan(0, $settled['forecast']['roas']);

        $repo->record($user, $input + ['transaction_id' => 'different-currency', 'payout' => '20', 'currency' => 'EUR'],
            MatchMethod::CLICK_ID);
        $mixed = $this->pacing([]);
        self::assertGreaterThan(0, $mixed['so_far']['conversions']);
        self::assertNull($mixed['so_far']['revenue']);
        self::assertNull($mixed['forecast']['revenue']);
        self::assertNull($mixed['forecast']['roas']);
    }

    public function testAReportFilterNarrowsTheDays(): void
    {
        $a = $this->pacing(['ppc_network_id' => (string) self::$networks['search']]);
        self::assertEqualsWithDelta(900.0, $a['so_far']['spend'], 1e-9);
        self::assertEqualsWithDelta(100.0, $a['days'][3]['spend'], 1e-9);

        $b = $this->pacing(['ppc_network_id' => (string) self::$networks['social']]);
        self::assertEqualsWithDelta(7.0, $b['so_far']['spend'], 1e-9);
        $spent = array_filter($b['days'], static fn (array $d): bool => $d['spend'] > 0);
        self::assertSame(1, count($spent), 'one day of December had social clicks');
    }

    public function testAnotherAccountsSourceNamesNoDays(): void
    {
        $a = $this->pacing(['ppc_network_id' => (string) self::$networks['theirs']]);
        self::assertFalse($a['tracked']);
        self::assertArrayNotHasKey('so_far', $a);
    }

    public function testTheOtherAccountSeesOnlyItsOwn(): void
    {
        $a = $this->pacing([], self::OTHER);
        self::assertEqualsWithDelta(9 * 999.0, $a['so_far']['spend'], 1e-9);
        self::assertEqualsWithDelta(360.0, $a['so_far']['conversions'], 1e-9);
    }

    /** @return iterable<string, array{string, string, string, list<string>}> */
    public static function midnightTransitions(): iterable
    {
        yield 'midnight repeats' => [
            'America/Havana', '2026-11-01T13:30:00-05:00', '2026-11-01',
            ['2026-10-31T23:15:00-04:00', '2026-11-01T00:15:00-04:00'],
        ];
        yield 'midnight is skipped' => [
            'America/Havana', '2026-03-08T13:30:00-04:00', '2026-03-08',
            ['2026-01-04T00:15:00-05:00'],
        ];
        yield 'clock rolls back into yesterday' => [
            'America/St_Johns', '2009-11-01T13:30:00-03:30', '2009-11-01',
            ['2009-11-01T00:00:30-02:30', '2009-10-31T23:15:00-03:30'],
        ];
    }

    /**
     * @dataProvider midnightTransitions
     * @param list<string> $clicks
     */
    public function testHistoryKeepsWholeLocalDaysAcrossMidnightTransitions(
        string $timezone,
        string $now,
        string $today,
        array $clicks
    ): void {
        $user = self::MIDNIGHT_TRANSITION_USER;
        self::q("DELETE FROM 202_dataengine WHERE user_id = $user");
        self::q("DELETE FROM 202_users WHERE user_id = $user");
        self::q("INSERT INTO 202_users SET user_id = $user, user_name = 'pace$user', user_email = 'pace$user@example.com',"
            . " user_dash_email = '', user_pass = 'x', user_timezone = '$timezone',"
            . " user_time_register = 0, install_hash = '', user_hash = ''");
        foreach ($clicks as $i => $click) {
            $timestamp = (new \DateTimeImmutable($click))->getTimestamp();
            $clickId = 640300 + $i;
            self::q("INSERT INTO 202_dataengine SET user_id = $user, click_id = $clickId, click_time = $timestamp,"
                . ' ppc_account_id = 1, ppc_network_id = 0, keyword_id = 0, clicks = 1, landing_page_id = 0, ip_id = 0,'
                . ' click_referer_site_url_id = 0, device_id = 0, c1_id = 0, utm_source_id = 0, rotator_id = 0, rule_id = 0,'
                . ' click_out = 1, leads = 0, click_lead = 0, click_filtered = 0, click_bot = 0, payout = 0, income = 0, cost = 50');
        }
        $timestamp = (new \DateTimeImmutable($now))->getTimestamp();
        $answer = (new PacingController(self::$db, $user, null, $timestamp))->pacing([])['data'];
        self::assertSame($today, $answer['today']);
        self::assertTrue($answer['tracked'], 'the complete history includes the click before today');
        self::assertEqualsWithDelta(0.0, $answer['so_far']['spend'], 1e-9);
    }

    /**
     * Ledger spend no click carries is the account's: in the unfiltered
     * month, named in a filtered one. The days after the last one the ledger
     * holds whole are forecast, not read.
     */
    public function testLedgerSpendNoClickCarriesCountsAndUnfinishedDaysAreForecast(): void
    {
        // Written directly: the ledger's own writer refuses an hour after the
        // real clock, and this account's now is a fixed day.
        foreach (['2026-11-20 12:00:00' => 30, '2026-12-03 12:00:00' => 50, '2026-12-08 15:00:00' => 20] as $at => $spend) {
            self::q('INSERT INTO 202_spend_ledger SET user_id = ' . self::USER . ", platform = 'openai_ads',"
                . " account_ref = 'adacct_pace', ad_ref = 'ad_Z', hour_start = " . self::localTime($at)
                . ", spend = $spend, currency = 'USD', created_at = 0, updated_at = 0");
        }
        try {
            $a = $this->pacing(['budget' => '3100']);
            self::assertEqualsWithDelta(907.0 + 70.0, $a['so_far']['spend'], 1e-9);
            self::assertEqualsWithDelta(70.0, $a['so_far']['unallocated'], 1e-9);
            self::assertTrue($a['so_far']['unallocated_included']);
            self::assertEqualsWithDelta(150.0, $a['days'][2]['spend'], 1e-9);
            self::assertEqualsWithDelta(50.0, $a['days'][2]['unallocated'], 1e-9);
            // The ledger reaches 4pm on the 8th: the 8th and the 9th are not whole.
            self::assertSame('2026-12-07', $a['so_far']['spend_complete_through']);
            // On days this steady, the two days the ledger lifted are far off
            // their neighbours: named, left out of the pace, still counted.
            self::assertSame(
                [['date' => '2026-11-20', 'reason' => 'odd_day', 'spend' => 130.0],
                    ['date' => '2026-12-03', 'reason' => 'odd_day', 'spend' => 150.0],
                    ['date' => '2026-12-08', 'reason' => 'spend_incomplete', 'spend' => 120.0],
                    ['date' => '2026-12-09', 'reason' => 'spend_incomplete', 'spend' => 100.0]],
                $a['left_out']
            );
            self::assertGreaterThanOrEqual(220.0 + 707.0 + 50.0, $a['so_far']['spend_expected']);
            self::assertFalse($a['days'][7]['spend_complete']);
            self::assertTrue($a['days'][6]['spend_complete']);

            $search = $this->pacing(['ppc_network_id' => (string) self::$networks['search']]);
            self::assertEqualsWithDelta(900.0, $search['so_far']['spend'], 1e-9);
            self::assertEqualsWithDelta(70.0, $search['so_far']['unallocated'], 1e-9);
            self::assertFalse($search['so_far']['unallocated_included']);
            self::assertStringContainsString('not in these figures', implode(' ', $search['notes']));
        } finally {
            self::q('DELETE FROM 202_spend_ledger WHERE user_id = ' . self::USER);
        }
    }

    public function testFractionalTimeZoneKeepsUntiedLedgerSpendOnItsHourStartDay(): void
    {
        $zone = new \DateTimeZone('Asia/Kolkata');
        $now = new \DateTimeImmutable('2026-12-10 22:00:00', $zone);
        $firstDay = $now->setTime(0, 0)->modify('-' . PaceEngine::HISTORY_DAYS . ' days');
        $bucket = intdiv($firstDay->getTimestamp(), 3600) * 3600;
        $nextBucket = $bucket + 3600;
        $user = self::USER;
        self::q("UPDATE 202_users SET user_timezone = 'Asia/Kolkata' WHERE user_id = $user");
        try {
            foreach ([$bucket => 25, $nextBucket => 13] as $hour => $spend) {
                self::q("INSERT INTO 202_spend_ledger SET user_id = $user, platform = 'openai_ads',"
                    . " account_ref = 'adacct_pace', ad_ref = 'ad_unallocated_boundary', hour_start = $hour,"
                    . " spend = $spend, currency = 'USD', created_at = 0, updated_at = 0");
            }
            $ledger = new Connection(self::$db);
            $from = $firstDay->getTimestamp();
            $past = LedgerCost::unallocatedByDay($ledger, $user, $bucket, $from - 1, 'USD', $zone->getName());
            $next = LedgerCost::unallocatedByDay($ledger, $user, $from, $nextBucket, 'USD', $zone->getName());
            self::assertSame([$firstDay->modify('-1 day')->format('Y-m-d') => 25.0], $past);
            self::assertSame([$firstDay->format('Y-m-d') => 13.0], $next);
            $answer = (new PacingController(self::$db, $user, null, $now->getTimestamp()))->pacing([])['data'];
            self::assertTrue($answer['tracked']);
        } finally {
            self::q("DELETE FROM 202_spend_ledger WHERE user_id = $user");
            self::q("UPDATE 202_users SET user_timezone = '" . self::ZONE . "' WHERE user_id = $user");
        }
    }

    public function testThePageWithNoBudgetPlansAgainstLastMonth(): void
    {
        $answer = (new PacingController(self::$db, self::USER, null, self::$now, true))->pacing([]);
        $a = $answer['data'];
        // November: 30 days at $100 and the $5 that was November 30th in New York.
        self::assertSame(['month' => '2026-11', 'spend' => 3005.0, 'usable' => true], $a['last_month']);
        self::assertSame('last_month', $a['budget_source']);
        self::assertEqualsWithDelta(3005.0, $a['budget'], 1e-9);
        self::assertNotNull($a['plan']);

        $api = $this->pacing([]);
        self::assertNull($api['budget']);
        self::assertNull($api['plan']);
    }

    /**
     * The sales still to come on recent days' clicks (GET /reports/late-sales)
     * count in the month's sales and cost per sale; a day under 95% arrived is
     * not complete. Too many traffic sources for one estimate leaves the days
     * as seen, and says so.
     */
    public function testSalesStillToComeCountInTheMonth(): void
    {
        $late = new class (self::$db, self::USER) extends \Api\V3\Controllers\ReportsController {
            public bool $refuse = false;

            public function lateSales(array $params, ?int $now = null): array
            {
                if ($this->refuse) {
                    throw new \Api\V3\Exception\ValidationException('Too many traffic sources', ['days' => 'too many']);
                }
                \PHPUnit\Framework\Assert::assertSame('43', $params['days']);
                $day = static fn (string $date, float $toCome, int $seen): array => [
                    'date' => $date, 'total_clicks' => 1, 'total_cost' => 100.0, 'total_income' => 0.0,
                    'sales_seen' => $seen, 'estimate_known' => true, 'sales_to_come' => $toCome,
                    'sales_expected' => $seen + $toCome, 'sales_low' => $seen, 'sales_high' => $seen + 4,
                    'share_arrived' => $seen / ($seen + $toCome), 'income_expected' => 0.0,
                ];

                return ['data' => ['days' => [
                    $day('2026-12-07', 0.1, 4), $day('2026-12-08', 1.0, 4), $day('2026-12-09', 3.0, 4),
                    ['date' => '2026-12-10', 'estimate_known' => false],
                ]]];
            }
        };
        $a = (new PacingController(self::$db, self::USER, $late, self::$now))->pacing([])['data'];
        self::assertEqualsWithDelta(4.1, $a['so_far']['conversions_to_come'], 1e-9);
        self::assertEqualsWithDelta(41.1, $a['so_far']['conversions_expected'], 1e-9);
        self::assertEqualsWithDelta(907.0 / 41.1, $a['so_far']['cpa'], 1e-9);
        self::assertEqualsWithDelta(907.0 / 37.0, $a['so_far']['cpa_seen'], 1e-9);
        self::assertTrue($a['days'][6]['sales_complete'], '4 of 4.1 is past 95%');
        self::assertFalse($a['days'][7]['sales_complete']);
        self::assertEqualsWithDelta(3.0, $a['days'][8]['conversions_to_come'], 1e-9);
        self::assertStringContainsString('more sales are expected', implode(' ', $a['notes']));

        $late->refuse = true;
        $b = (new PacingController(self::$db, self::USER, $late, self::$now))->pacing([])['data'];
        self::assertEqualsWithDelta(0.0, $b['so_far']['conversions_to_come'], 1e-9);
        self::assertStringContainsString('Too many traffic sources', implode(' ', $b['notes']));
    }
}
