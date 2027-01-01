<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\ReportsController;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\SchemaInstaller;

/**
 * GET /reports/late-sales against a real server: the delay curve is
 * measured from the account's own clicks and counted sales (not a
 * reversal, a deleted or an unpayable row), by traffic source joined within
 * the account, and the recent days are the reports' own figures in the
 * account's days.
 *
 * Skips unless a scratch database is configured (P202_TEST_DB_HOST,
 * P202_TEST_DB_PORT, P202_TEST_DB_USER, P202_TEST_DB_PASS, P202_TEST_DB_NAME);
 * it installs the schema there and writes users 6801 and 6802's rows.
 *
 * @group integration
 */
final class LateSalesIntegrationTest extends TestCase
{
    private const USER = 6801;
    private const OTHER = 6802;
    private const ZONE = 'Asia/Kolkata';
    /** An account in a zone whose daylight saving starts at midnight (Havana, 8 March 2026). */
    private const SKIPPED_MIDNIGHT = 6803;

    private static ?\mysqli $db = null;
    private static int $now = 0;

    /** @var array<string, int> */
    private static array $sources = [];

    public static function setUpBeforeClass(): void
    {
        $host = getenv('P202_TEST_DB_HOST');
        if ($host === false || $host === '') {
            return;
        }
        if (!function_exists('_mysqli_query')) {
            eval('function _mysqli_query($dbOrSql, $sql = null) { return $sql === null ? null : $dbOrSql->query($sql); }');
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
        self::cleanUp();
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

    private static function cleanUp(): void
    {
        foreach ([self::USER, self::OTHER, self::SKIPPED_MIDNIGHT] as $u) {
            foreach (['202_dataengine', '202_conversion_logs', '202_ppc_networks', '202_users'] as $table) {
                self::$db->query("DELETE FROM $table WHERE user_id = $u");
            }
        }
    }

    private static function q(string $sql): int
    {
        self::assertTrue(self::$db->query($sql), self::$db->error . ' in ' . $sql);

        return (int) self::$db->insert_id;
    }

    private static int $lastClick = 0;

    private static function lastClick(): int
    {
        return self::$lastClick;
    }

    /** One click, and when $saleAfter is given its sale that many seconds later. */
    private static function click(int $user, ?int $source, int $at, ?int $saleAfter = null, string $cost = '0.10', string $income = '5.00', string $sale = 'live'): void
    {
        static $n = 0;
        $n++;
        $id = 6800000 + $n;
        self::$lastClick = $id;
        $lead = $saleAfter === null ? 0 : 1;
        $network = $source === null ? 'NULL' : (string) $source;
        self::q("INSERT INTO 202_dataengine SET user_id = $user, click_id = $id, click_time = $at, ppc_network_id = $network,"
            . ' aff_campaign_id = 0, ppc_account_id = 0, landing_page_id = 0, keyword_id = 0, ip_id = 0,'
            . ' click_referer_site_url_id = 0, device_id = 0, click_filtered = 0, click_bot = 0,'
            . " click_lead = $lead, clicks = 1, click_out = 1, leads = $lead, payout = 0,"
            . ' income = ' . ($lead ? $income : '0') . ", cost = $cost");
        if ($saleAfter === null) {
            return;
        }
        $conv = self::q("INSERT INTO 202_conversion_logs SET click_id = $id, campaign_id = 0, click_payout = $income,"
            . " user_id = $user, click_time = $at, conv_time = " . ($at + $saleAfter) . ", time_difference = '', pixel_type = 0,"
            . " user_agent = '', dedupe_key = 'sale-$id', deleted = " . ($sale === 'deleted' ? 1 : 0)
            . ', payable = ' . ($sale === 'unpayable' ? 0 : 1));
        if ($sale === 'refunded-earlier') {
            // A reversal stamped before the sale counts toward the click but is not a sale.
            self::q("INSERT INTO 202_conversion_logs SET click_id = $id, campaign_id = 0, click_payout = -$income,"
                . " user_id = $user, click_time = $at, conv_time = $at, time_difference = '', pixel_type = 0,"
                . " user_agent = '', dedupe_key = 'refund-$id', reverses_conv_id = $conv");
        }
    }

    private static function seed(): void
    {
        self::$now = time();
        // Today's clicks are an hour old and yesterday's run 100 seconds from
        // this time a day earlier, so near the account's midnight either set
        // lands on the wrong day: read at the last noon instead.
        $local = (new \DateTimeImmutable('@' . self::$now))->setTimezone(new \DateTimeZone(self::ZONE));
        $sinceMidnight = self::$now - $local->setTime(0, 0)->getTimestamp();
        if ($sinceMidnight < 2 * 3600) {
            self::$now -= $sinceMidnight + 12 * 3600;
        } elseif ($sinceMidnight > 22 * 3600) {
            self::$now -= $sinceMidnight - 12 * 3600;
        }
        $day = 86400;
        foreach ([self::USER => self::ZONE, self::OTHER => 'UTC'] as $u => $zone) {
            self::q("INSERT INTO 202_users SET user_id = $u, user_name = 'ls$u', user_pass = '', user_email = 'ls$u@example.com',"
                . " user_dash_email = '', user_timezone = '$zone', user_time_register = 0, install_hash = '', user_hash = ''");
        }
        self::$sources['fast'] = self::q('INSERT INTO 202_ppc_networks SET user_id = ' . self::USER . ", ppc_network_name = 'Fast Search'");
        self::$sources['slow'] = self::q('INSERT INTO 202_ppc_networks SET user_id = ' . self::USER . ", ppc_network_name = 'Slow Social'");
        self::$sources['foreign'] = self::q('INSERT INTO 202_ppc_networks SET user_id = ' . self::OTHER . ", ppc_network_name = 'Not Yours'");

        $history = self::$now - 40 * $day;
        // Fast: 40 sales two hours after the click, one 35 days after, and
        // two that do not count (deleted, unpayable).
        for ($i = 0; $i < 40; $i++) {
            self::click(self::USER, self::$sources['fast'], $history + $i * 60, 7200);
        }
        self::click(self::USER, self::$sources['fast'], self::$now - 50 * $day, 35 * $day);
        self::click(self::USER, self::$sources['fast'], $history, 60, sale: 'deleted');
        self::click(self::USER, self::$sources['fast'], $history, 60, sale: 'unpayable');
        // Slow: 11 sales five days after. One was refunded: it arrived when
        // it was made, not when its reversal was stamped (at the click); and
        // another account's row naming one of these clicks is not its sale.
        for ($i = 0; $i < 10; $i++) {
            self::click(self::USER, self::$sources['slow'], $history + $i * 60, 5 * $day);
        }
        self::click(self::USER, self::$sources['slow'], $history, 5 * $day, sale: 'refunded-earlier');
        self::q('INSERT INTO 202_conversion_logs SET click_id = ' . self::lastClick() . ', campaign_id = 0, click_payout = 1,'
            . ' user_id = ' . self::OTHER . ", click_time = $history, conv_time = " . ($history + 60) . ", time_difference = '',"
            . " pixel_type = 0, user_agent = '', dedupe_key = 'foreign-row'");
        // A click the reports count no sale on (the ledger netted it to
        // none) is no sale on the curve either.
        self::click(self::USER, self::$sources['slow'], $history, 60);
        self::q('UPDATE 202_dataengine SET click_lead = 0, leads = 0, income = 0 WHERE click_id = ' . self::lastClick());
        // A click naming another account's source reads as none, like one
        // with no source. Their sales come in fast's hour, so a count kept
        // by delay alone would hand them to fast.
        self::click(self::USER, self::$sources['foreign'], $history, 7200);
        self::click(self::USER, null, $history, 7200);
        // The other account's sales shape nothing here.
        for ($i = 0; $i < 30; $i++) {
            self::click(self::OTHER, self::$sources['foreign'], $history, 20 * $day);
        }

        // Recent: yesterday 100 clicks each with 4 and 1 sales; today, up to
        // an hour ago, 50 each and 1 fast sale.
        $yesterday = self::$now - $day;
        for ($i = 0; $i < 100; $i++) {
            self::click(self::USER, self::$sources['fast'], $yesterday + $i, $i < 4 ? 600 : null);
            self::click(self::USER, self::$sources['slow'], $yesterday + $i, $i < 1 ? 600 : null);
        }
        for ($i = 0; $i < 50; $i++) {
            self::click(self::USER, self::$sources['fast'], self::$now - 3600 - $i, $i < 1 ? 60 : null);
            self::click(self::USER, self::$sources['slow'], self::$now - 3600 - $i);
        }
        // Yesterday one free click each with no source and naming the other
        // account's, so the no-source row and its curve are listed.
        self::click(self::USER, null, $yesterday, cost: '0.00');
        self::click(self::USER, self::$sources['foreign'], $yesterday, cost: '0.00');
    }

    /** @return array<string, mixed> */
    private static function answer(array $params = []): array
    {
        return (new ReportsController(self::$db, self::USER))->lateSales($params + ['days' => '3'], self::$now);
    }

    public function testTheCurveIsMeasuredFromCountedSalesWithinTheAccount(): void
    {
        $answer = self::answer();
        $sources = array_column($answer['data']['sources'], null, 'ppc_network_name');

        // 40 counted fast sales within the horizon and one past it, 11 slow,
        // two with no source of this account's.
        self::assertSame(53, $answer['data']['curve']['sales_measured']);
        self::assertSame(1, $answer['data']['curve']['sales_after_horizon']);
        self::assertSame(40, $sources['Fast Search']['curve']['sales_measured']);
        self::assertSame(1, $sources['Fast Search']['curve']['sales_after_horizon']);
        self::assertSame(11, $sources['Slow Social']['curve']['sales_measured']);
        self::assertSame('blended', $sources['Fast Search']['curve']['basis']);
        self::assertSame(round(40 / 60, 3), $sources['Fast Search']['curve']['own_weight']);
        // Fast's own sales are all in by hour 3, so its blend has at least
        // its own weight in by day 1; slow's own are all on day 5.
        self::assertSame(1, $sources['Fast Search']['curve']['arrived_by'][0]['days']);
        self::assertGreaterThanOrEqual(40 / 60, $sources['Fast Search']['curve']['arrived_by'][0]['share']);
        self::assertSame(3, $sources['Slow Social']['curve']['arrived_by'][1]['days']);
        self::assertLessThanOrEqual(1 - 11 / 31, $sources['Slow Social']['curve']['arrived_by'][1]['share']);
        self::assertGreaterThan($sources['Fast Search']['curve']['median_days'], $sources['Slow Social']['curve']['median_days']);
        self::assertNotContains('Not Yours', array_keys($sources));
        $none = array_values(array_filter($answer['data']['sources'], static fn (array $s): bool => $s['ppc_network_id'] === null));
        self::assertCount(1, $none);
        self::assertNull($none[0]['ppc_network_name']);
        self::assertSame(2, $none[0]['curve']['sales_measured']);
    }

    public function testTheDaysAreTheReportsFiguresInTheAccountsDays(): void
    {
        $answer = self::answer();
        $today = (new \DateTimeImmutable('@' . self::$now))->setTimezone(new \DateTimeZone(self::ZONE));

        self::assertSame(self::ZONE, $answer['timezone']);
        self::assertSame(
            [$today->modify('-2 days')->format('Y-m-d'), $today->modify('-1 day')->format('Y-m-d'), $today->format('Y-m-d')],
            array_column($answer['data']['days'], 'date')
        );
        $totals = $answer['data']['totals'];
        self::assertSame(302, $totals['total_clicks']);
        self::assertSame(6, $totals['sales_seen']);
        self::assertEqualsWithDelta(30.0, $totals['total_cost'], 0.001);
        self::assertEqualsWithDelta(30.0, $totals['total_income'], 0.001);
        self::assertGreaterThan(0.0, $totals['sales_to_come']);
        self::assertGreaterThanOrEqual(6, $totals['sales_low']);
        self::assertGreaterThan($totals['sales_expected'], $totals['sales_high'] + 0.0);
        self::assertSame(round(30 / 6, 2), $totals['cpa_seen']);
        self::assertLessThan($totals['cpa_seen'], $totals['cpa_expected']);
        // The slow source has more of its sales still to come.
        $sources = array_column($answer['data']['sources'], null, 'ppc_network_name');
        self::assertLessThan($sources['Fast Search']['totals']['share_arrived'], $sources['Slow Social']['totals']['share_arrived']);
        // Most still to come first.
        self::assertGreaterThanOrEqual($answer['data']['sources'][1]['totals']['sales_to_come'], $answer['data']['sources'][0]['totals']['sales_to_come']);
        // A click is one sale at most, on every row served.
        $rows = [...$answer['data']['days'], $totals];
        foreach ($answer['data']['sources'] as $source) {
            array_push($rows, $source['totals'], ...$source['days']);
        }
        foreach ($rows as $row) {
            self::assertTrue($row['estimate_known']);
            self::assertLessThanOrEqual($row['total_clicks'], $row['sales_high']);
            self::assertLessThanOrEqual($row['total_clicks'], $row['sales_expected']);
        }
    }

    public function testAMidnightDaylightSavingSkipsMovesOnlyItsOwnDay(): void
    {
        $zone = new \DateTimeZone('America/Havana');
        $u = self::SKIPPED_MIDNIGHT;
        self::q("INSERT INTO 202_users SET user_id = $u, user_name = 'ls$u', user_pass = '', user_email = 'ls$u@example.com',"
            . " user_dash_email = '', user_timezone = 'America/Havana', user_time_register = 0, install_hash = '', user_hash = ''");
        $firstMidnight = \DateTimeImmutable::createFromFormat('!Y-m-d', '2026-02-23', $zone)->getTimestamp();
        self::assertSame('2026-02-23T00:00:00-05:00', (new \DateTimeImmutable('@' . $firstMidnight))->setTimezone($zone)->format('c'));
        self::click($u, null, $firstMidnight + 1800);
        $now = (new \DateTimeImmutable('2026-03-08 12:00', $zone))->getTimestamp();

        $answer = (new ReportsController(self::$db, $u))->lateSales(['days' => '14'], $now);

        $days = $answer['data']['days'];
        self::assertSame('2026-02-23', $days[0]['date']);
        self::assertSame('2026-03-08', $days[13]['date']);
        // The click at 00:30 on the first day, two weeks before the day
        // whose midnight is skipped, is in.
        self::assertSame(1, $days[0]['total_clicks']);
        self::assertSame(1, $answer['data']['totals']['total_clicks']);
    }

    public function testAFilterNarrowsTheCurveAndTheDays(): void
    {
        $answer = self::answer(['ppc_network_id' => (string) self::$sources['slow']]);

        self::assertSame(['Slow Social'], array_column($answer['data']['sources'], 'ppc_network_name'));
        // The account's curve is then slow's own 11 sales, all on day 5,
        // leaning on the preset: nothing of its own is in by day 1.
        self::assertSame(11, $answer['data']['curve']['sales_measured']);
        self::assertSame(
            round(20 / 31 * \Prosper202\Report\LateSales\LagCurve::preset('days', 30)->at(1.0), 4),
            $answer['data']['curve']['arrived_by'][0]['share']
        );
        self::assertSame(150, $answer['data']['totals']['total_clicks']);
    }

    public function testASourceWithNoSaleYetHasSalesToComeAtItsHistoryRate(): void
    {
        // Slow's clicks of today, an hour old, have no sale yet; its history
        // is 11 sales from 12 clicks (the netted one is a click, not a sale).
        $answer = self::answer(['ppc_network_id' => (string) self::$sources['slow'], 'days' => '1']);
        $slow = $answer['data']['sources'][0];

        self::assertSame(12, $slow['curve']['history_clicks']);
        self::assertSame(round(11 / 12, 6), $slow['curve']['history_sales_per_click']);
        self::assertSame(0, $slow['totals']['sales_seen']);
        self::assertSame(50, $slow['totals']['total_clicks']);
        self::assertGreaterThan(10.0, $slow['totals']['sales_to_come']);
        // Each worth slow's income per sale over the history, $5.
        self::assertEqualsWithDelta(5 * $slow['totals']['sales_to_come'], $slow['totals']['income_expected'], 0.05);
    }

    public function testNoTrafficSourceIsOneSource(): void
    {
        // The filter's none is the clicks with no source stored; the other
        // account's source is a stored id, outside it as in every report.
        $answer = self::answer(['ppc_network_id' => 'none', 'days' => '1']);

        self::assertSame(1, $answer['data']['curve']['sales_measured']);
        self::assertSame([], $answer['data']['sources']);
        self::assertSame(0, $answer['data']['totals']['total_clicks']);
    }
}
