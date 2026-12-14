<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\ReportsController;
use Api\V3\Support\HourByDayAnswer;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\SchemaInstaller;
use Prosper202\Report\Daypart\HourByDayMetric;
use Prosper202\Report\Daypart\HourByDayModel;

/**
 * GET /reports/hour-by-day's SQL on a real server: each click lands in its
 * own weekday and hour on the account's clock (the offset in force at its
 * instant, across a daylight-saving change), another account's clicks in
 * none, and the model judges what the cells add up to.
 *
 * Skips unless a scratch database is configured (P202_TEST_DB_HOST,
 * P202_TEST_DB_PORT, P202_TEST_DB_USER, P202_TEST_DB_PASS, P202_TEST_DB_NAME);
 * it installs the schema there and writes users 6121 and 6122's rows.
 *
 * @group integration
 */
final class HourByDayIntegrationTest extends TestCase
{
    private const int ACCOUNT = 6121;
    private const int OTHER = 6122;

    private static ?\mysqli $db = null;
    private static int $clickId = 612100;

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
        foreach ([self::ACCOUNT, self::OTHER] as $u) {
            self::$db->query("DELETE FROM 202_dataengine WHERE user_id = $u");
            self::$db->query("DELETE FROM 202_conversion_logs WHERE user_id = $u");
            self::$db->query("DELETE FROM 202_users WHERE user_id = $u");
        }
    }

    private static function q(string $sql): void
    {
        self::assertTrue(self::$db->query($sql), self::$db->error . ' in ' . $sql);
    }

    private static function user(int $id, string $zone): void
    {
        self::q("INSERT INTO 202_users SET user_id = $id, user_name = 'hbd$id', user_email = 'hbd$id@example.com',"
            . " user_dash_email = '', user_pass = 'x', user_timezone = '$zone', user_time_register = 0,"
            . " install_hash = '', user_hash = ''");
    }

    /** A click at a UTC instant with its cost, conversions and revenue; $clicks rolled into one row. */
    private static function click(
        int $user,
        int $t,
        float $cost,
        int $leads = 0,
        float $income = 0.0,
        int $clicks = 1
    ): int {
        $id = ++self::$clickId;
        self::q("INSERT INTO 202_dataengine SET user_id = $user, click_id = $id, click_time = $t,"
            . ' aff_campaign_id = 0, ppc_account_id = 0, landing_page_id = 0, keyword_id = 0, ip_id = 0,'
            . ' click_referer_site_url_id = 0, device_id = 0, click_filtered = 0, click_bot = 0,'
            . ' click_lead = ' . min(1, $leads) . ", clicks = $clicks, click_out = $clicks, leads = $leads,"
            . " payout = 0, income = $income, cost = $cost");

        return $id;
    }

    /** A click and its one sale $after seconds later. */
    private static function sale(int $user, int $t, int $after): void
    {
        $id = self::click($user, $t, 1.0, 1, 10.0);
        self::q("INSERT INTO 202_conversion_logs SET click_id = $id, campaign_id = 0, click_payout = 10,"
            . " user_id = $user, click_time = $t, conv_time = " . ($t + $after) . ','
            . " time_difference = '', pixel_type = 0, user_agent = '',"
            . " dedupe_key = 'hbd-$id'");
    }

    protected function setUp(): void
    {
        if (self::$db === null) {
            self::markTestSkipped('No test database configured (P202_TEST_DB_HOST).');
        }
        self::cleanUp();
        self::user(self::ACCOUNT, 'America/New_York');
        self::user(self::OTHER, 'UTC');
        self::q("SET time_zone = '+07:00'");
    }

    public function testEachClickLandsInItsOwnWeekdayAndHour(): void
    {
        // Monday 1 June to Sunday 7 June 2026, New York on EDT (UTC-4): $10
        // an hour every hour; nights (0-5) sell nothing, other hours one
        // sale an hour, evenings (18-21) three.
        $monday = (new \DateTimeImmutable('2026-06-01 00:00', new \DateTimeZone('America/New_York')))->getTimestamp();
        for ($d = 0; $d < 7; $d++) {
            for ($h = 0; $h < 24; $h++) {
                $leads = $h < 6 ? 0 : ($h >= 18 && $h <= 21 ? 3 : 1);
                self::click(self::ACCOUNT, $monday + ($d * 24 + $h) * 3600 + 1800, 10.0, $leads, $leads * 15.0);
            }
        }
        // Another account's click in the same window lands nowhere.
        self::click(self::OTHER, $monday + 3600, 500.0, 0);

        $reports = new ReportsController(self::$db, self::ACCOUNT);
        $answer = $reports->hourByDay(['time_from' => '2026-06-01', 'time_to' => '2026-06-07']);
        self::assertSame('America/New_York', $answer['timezone']);
        self::assertCount(168, $answer['data']);
        foreach ($answer['data'] as $i => $cell) {
            $d = intdiv($i, 24);
            $h = $i % 24;
            self::assertSame([$d, $h], [$cell['day_of_week'], $cell['hour_of_day']], 'Monday 0:00 first, hour by hour');
            self::assertSame(1, $cell['total_clicks'], "day $d hour $h has its one click");
            self::assertEqualsWithDelta(10.0, $cell['total_cost'], 1e-9, "day $d hour $h");
            self::assertSame($h < 6 ? 0 : ($h >= 18 && $h <= 21 ? 3 : 1), $cell['total_leads'], "day $d hour $h");
        }
        self::assertSame('cpa', $answer['metric'], 'cost in the window: judged on cost per conversion');
        self::assertTrue($answer['fitted']);
        self::assertSame(42, $answer['summary']['hours_off'], 'the six dead nights of every day');
        self::assertTrue($answer['data'][3]['off']);
        self::assertSame(50, $answer['data'][19]['bid_adjust'], 'Monday 7pm, three sales for $10, raised to the cap');
        self::assertStringContainsString("Monday\t6:00 AM\t", $answer['paste']['google_ads']);
        self::assertNull($answer['not_scheduled_reason'], 'the week, reached from its first click');

        $roas = $reports->hourByDay(['time_from' => '2026-06-01', 'time_to' => '2026-06-07', 'metric' => 'roas', 'target' => '2', 'same_every_day' => '1']);
        self::assertCount(24, $roas['data']);
        self::assertNull($roas['data'][0]['day_of_week']);
        self::assertSame(7, $roas['data'][12]['total_clicks'], 'every day: the hour across the week');
        self::assertEqualsWithDelta(2.0, $roas['target'], 1e-9);
        self::assertTrue($roas['target_set']);
        self::assertSame(['Every day'], array_unique(array_column($roas['schedule'], 'day_name')));
    }

    public function testAWindowThatMissesPartOfTheWeekGivesNoSchedule(): void
    {
        // Around the clock from Monday 1 June 2026 to Tuesday 15:00, New
        // York: the window says nothing of Tuesday evening to Sunday.
        $monday = (new \DateTimeImmutable('2026-06-01 00:00', new \DateTimeZone('America/New_York')))->getTimestamp();
        for ($i = 0; $i < 24 + 15; $i++) {
            $h = $i % 24;
            self::click(self::ACCOUNT, $monday + $i * 3600 + 1800, 20.0, $h >= 18 && $h <= 21 ? 3 : $i % 2, 60.0);
        }
        // Free clicks the week before reach every hour, and are no spend.
        for ($i = 0; $i < 7 * 24; $i++) {
            self::click(self::ACCOUNT, $monday - 7 * 86400 + $i * 3600 + 600, 0.0);
        }
        $reports = new ReportsController(self::$db, self::ACCOUNT);
        $answer = $reports->hourByDay(['time_from' => '2026-05-25', 'time_to' => (string) ($monday + 39 * 3600 - 1)]);
        self::assertTrue($answer['fitted']);
        self::assertSame('cpa', $answer['metric']);
        self::assertNull($answer['paste']);
        self::assertNull($answer['schedule']);
        self::assertStringContainsString(
            'the first cost in this window, Mon 1 Jun 2026 12:30 AM, had none in the 7 days before it, so the window does not reach 129 of its 168 hours (Tuesday 3:00 PM to 12:00 AM; Wednesday, Thursday, Friday, Saturday and Sunday all day)',
            (string) $answer['not_scheduled_reason']
        );

        // On clicks, the free week reaches every hour.
        $clicks = $reports->hourByDay(['time_from' => '2026-05-25', 'time_to' => (string) ($monday + 39 * 3600 - 1), 'metric' => 'epc']);
        self::assertNull($clicks['not_scheduled_reason']);
        self::assertNotNull($clicks['paste']);
    }

    public function testAWeekOfACampaignThatRanBeforeItIsWhole(): void
    {
        // 7am to 11pm only, from Monday 25 May 2026; judged on the week of
        // 1 June, whose first click is Monday 7am. It ran the week before,
        // so the week is reached from the window's midnight and the nights
        // are left out of the schedule.
        $start = (new \DateTimeImmutable('2026-05-25 00:00', new \DateTimeZone('America/New_York')))->getTimestamp();
        for ($d = 0; $d < 14; $d++) {
            for ($h = 7; $h < 23; $h++) {
                self::click(self::ACCOUNT, $start + ($d * 24 + $h) * 3600 + 900, 10.0, $h >= 18 && $h <= 21 ? 3 : 1, 30.0);
            }
        }
        $reports = new ReportsController(self::$db, self::ACCOUNT);
        $answer = $reports->hourByDay(['time_from' => '2026-06-01', 'time_to' => '2026-06-07']);
        self::assertNull($answer['not_scheduled_reason']);
        self::assertSame(56, $answer['summary']['hours_not_judged']);
        self::assertStringContainsString("Monday: 7:00 AM to 11:00 PM\n", $answer['paste']['meta_tiktok']);

        // Its first week alone: it began Monday 7am, and Monday's first
        // seven hours were never seen.
        $first = $reports->hourByDay(['time_from' => '2026-05-25', 'time_to' => '2026-05-31']);
        self::assertNull($first['paste']);
        self::assertStringContainsString('Mon 25 May 2026 7:15 AM, had none in the 7 days before it, so the window does not reach 7 of its 168 hours (Monday 12:00 AM to 7:00 AM)', (string) $first['not_scheduled_reason']);
    }

    public function testACampaignThatStoppedInsideTheWindowGivesNoSchedule(): void
    {
        // Around the clock from 11 May 2026, stopped at Friday 5 June 00:00.
        $zone = new \DateTimeZone('America/New_York');
        $start = (new \DateTimeImmutable('2026-05-11 00:00', $zone))->getTimestamp();
        $stop = (new \DateTimeImmutable('2026-06-05 00:00', $zone))->getTimestamp();
        for ($t = $start + 1800; $t < $stop; $t += 3600) {
            $h = (int) (new \DateTimeImmutable('@' . $t))->setTimezone($zone)->format('G');
            self::click(self::ACCOUNT, $t, 20.0, $h >= 18 && $h <= 21 ? 3 : intdiv($t, 3600) % 2, 60.0);
        }
        $reports = new ReportsController(self::$db, self::ACCOUNT);
        $answer = $reports->hourByDay(['time_from' => '2026-06-01', 'time_to' => '2026-06-07']);
        self::assertTrue($answer['fitted']);
        self::assertNull($answer['paste']);
        self::assertStringContainsString(
            'the campaign stopped inside the window: its last cost, Thu 4 Jun 2026 11:30 PM, had none after it, so the window does not reach 72 of its 168 hours (Friday, Saturday and Sunday all day)',
            (string) $answer['not_scheduled_reason']
        );

        // Running again the week after: a pause, not a stop.
        $resume = (new \DateTimeImmutable('2026-06-08 00:00', $zone))->getTimestamp();
        for ($t = $resume + 1800; $t < $resume + 2 * 86400; $t += 3600) {
            self::click(self::ACCOUNT, $t, 20.0, 1, 60.0);
        }
        $paused = $reports->hourByDay(['time_from' => '2026-06-01', 'time_to' => '2026-06-07']);
        self::assertNotNull($paused['not_scheduled_reason']);
        self::assertNull($paused['paste']);
    }

    public function testTheOffsetIsTheOneInForceAtEachClick(): void
    {
        // New York moves from EST to EDT at 2026-03-08 07:00 UTC: 04:30 UTC
        // is Saturday 23:30, 07:30 UTC is Sunday 03:30.
        self::click(self::ACCOUNT, (new \DateTimeImmutable('2026-03-08T04:30:00Z'))->getTimestamp(), 4.0, 1);
        self::click(self::ACCOUNT, (new \DateTimeImmutable('2026-03-08T07:30:00Z'))->getTimestamp(), 6.0, 1);
        $answer = (new ReportsController(self::$db, self::ACCOUNT))->hourByDay(['time_from' => '2026-03-01', 'time_to' => '2026-03-31']);
        $spent = [];
        foreach ($answer['data'] as $cell) {
            if ($cell['total_cost'] > 0) {
                $spent[$cell['day_name'] . ' ' . $cell['hour_of_day']] = $cell['total_cost'];
            }
        }
        self::assertEqualsWithDelta(['Sat 23' => 4.0, 'Sun 3' => 6.0], $spent, 1e-9);
    }

    /**
     * Every hour sells alike, but a sale comes three to four days after its click,
     * so the last days' clicks have none in yet. Read as recorded,
     * those weekdays look a quarter worse and their bids go down; counted as
     * the share of their sales already in (the delay measured on older
     * clicks), they read like every other day and nothing moves. With no
     * window, the report reads the last 28 whole days.
     */
    public function testSalesStillToComeDoNotMakeTheLastDaysLookWorse(): void
    {
        $zone = new \DateTimeZone('America/New_York');
        $now = (new \DateTimeImmutable('2026-11-12 15:20', $zone))->getTimestamp();
        // The delay, measured on clicks 30 to 120 days old: three to four
        // days, spread evenly over the fourth day.
        for ($i = 0; $i < 240; $i++) {
            self::sale(self::ACCOUNT, $now - 40 * 86400 - $i * 3600, 3 * 86400 + ($i % 24) * 3600 + 1800);
        }
        // The last 28 whole days: 400 clicks an hour, $400, a sale in ten
        // clicks ($10 a sale), coming in the same way.
        [$from, $to] = HourByDayAnswer::defaultWindow('America/New_York', $now);
        for ($t = $from; $t < $to; $t += 3600) {
            $in = (int) round(40 * min(1.0, max(0.0, ($now - $t - 1800 - 3 * 86400) / 86400)));
            self::click(self::ACCOUNT, $t + 1800, 400.0, $in, 10.0 * $in, 400);
        }

        $answer = (new ReportsController(self::$db, self::ACCOUNT))->hourByDay([], $now);
        self::assertSame(['from' => $from, 'to' => $to, 'defaulted' => true], $answer['window']);
        self::assertTrue($answer['fitted']);
        self::assertSame('measured', $answer['late_sales']['curve']);
        // 57 hours (Monday 15:00 on) with none in yet, the 23 before them
        // partly in.
        self::assertSame(80, $answer['late_sales']['hours_adjusted']);
        self::assertEqualsWithDelta(0.75, $answer['late_sales']['least_arrived'], 0.01);
        foreach ($answer['data'] as $cell) {
            if (in_array($cell['day_name'], ['Tue', 'Wed'], true)) {
                self::assertEqualsWithDelta(0.75, $cell['share_arrived'], 0.01, 'three of four weeks in');
            } elseif (!in_array($cell['day_name'], ['Sun', 'Mon'], true)) {
                self::assertGreaterThanOrEqual(0.995, $cell['share_arrived']);
            }
        }
        foreach ($answer['data'] as $cell) {
            $at = $cell['day_name'] . ' ' . $cell['hour_of_day'];
            self::assertSame(0, $cell['bid_adjust'], $at);
            self::assertFalse($cell['off'], $at);
            self::assertEqualsWithDelta(10.0, $cell['estimate'], 1.0, "$at: \$400 for forty sales");
        }

        // The same cells read as recorded: the short days look worse.
        $rows = [];
        foreach ($answer['data'] as $cell) {
            $rows[$cell['day_of_week']][$cell['hour_of_day']] = [
                'x' => $cell['total_cost'], 'c' => (float) $cell['total_leads'], 'v' => $cell['total_income'],
            ];
        }
        $recorded = HourByDayModel::fit(array_values($rows), HourByDayMetric::Cpa, null);
        $lowered = 0;
        foreach ($recorded['grid'] as $row) {
            foreach ($row as $cell) {
                $lowered += $cell['adj'] < 0 ? 1 : 0;
            }
        }
        self::assertGreaterThan(24, $lowered, 'without the sales to come, the last days\' bids go down');
    }

    /**
     * With no delay measured on the account (no sale on the clicks 30 to 120
     * days old), a preset delay would credit an account whose sales come at
     * once with sales that never come, so the hours are read as recorded and
     * the answer says the delay is the preset's.
     */
    public function testWithNoDelayMeasuredTheHoursAreReadAsRecorded(): void
    {
        $zone = new \DateTimeZone('America/New_York');
        $now = (new \DateTimeImmutable('2026-11-12 15:20', $zone))->getTimestamp();
        [$from, $to] = HourByDayAnswer::defaultWindow('America/New_York', $now);
        for ($t = $from; $t < $to; $t += 3600) {
            self::click(self::ACCOUNT, $t + 1800, 400.0, 40, 400.0, 400);
        }

        $answer = (new ReportsController(self::$db, self::ACCOUNT))->hourByDay([], $now);
        self::assertSame('preset', $answer['late_sales']['curve']);
        self::assertSame(0, $answer['late_sales']['hours_adjusted']);
        foreach ($answer['data'] as $cell) {
            self::assertSame(1.0, (float) $cell['share_arrived']);
            self::assertEqualsWithDelta(10.0, $cell['estimate'], 0.5, 'every hour as recorded');
            self::assertSame(0, $cell['bid_adjust']);
        }
    }
}
