<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\ChannelMixController;
use Api\V3\Controllers\ReportsController;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\SchemaInstaller;

/**
 * GET /reports/channel-mix on a real server (CLAUDE.md #9): the weeks are the
 * account's own complete weeks in its timezone, read through the reports' own
 * weekly series by traffic source; this week, the weeks before the window and
 * another account's clicks are left out; a report filter narrows the weeks;
 * a grouped read that comes back cut short is read again in halves to the
 * same answer; and the last weeks still collecting sales are held back by
 * the account's own delay from click to sale.
 *
 * Skips unless a scratch database is configured (P202_TEST_DB_HOST,
 * P202_TEST_DB_PORT, P202_TEST_DB_USER, P202_TEST_DB_PASS, P202_TEST_DB_NAME);
 * it installs the schema there and writes users 6501 and 6502's rows.
 *
 * @group integration
 */
final class ChannelMixIntegrationTest extends TestCase
{
    private const USER = 6501;
    private const OTHER = 6502;
    private const ZONE = 'America/New_York';
    private const WEEKS = 30;
    private const RERUNS = 30;

    private static ?\mysqli $db = null;

    /** @var array<string, int> */
    private static array $networks = [];

    private static int $now = 0;

    /** @var array<string, float> what was written, by what it adds to */
    private static array $sums = [];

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
        foreach ([self::USER, self::OTHER] as $u) {
            self::$db->query("DELETE FROM 202_conversion_logs WHERE user_id = $u");
            self::$db->query("DELETE FROM 202_users_pref WHERE user_id = $u");
            self::$db->query("DELETE FROM 202_dataengine WHERE user_id = $u");
            self::$db->query("DELETE FROM 202_ppc_networks WHERE user_id = $u");
            self::$db->query("DELETE FROM 202_users WHERE user_id = $u");
        }
        self::$networks = [];
        self::$sums = [];
    }

    private static function local(string $at): int
    {
        return (new \DateTimeImmutable($at, new \DateTimeZone(self::ZONE)))->getTimestamp();
    }

    private static function seed(): void
    {
        self::cleanUp();
        foreach ([self::USER, self::OTHER] as $u) {
            self::q("INSERT INTO 202_users SET user_id = $u, user_name = 'mix$u', user_email = 'mix$u@example.com',"
                . " user_dash_email = '', user_pass = 'x', user_timezone = '" . self::ZONE . "',"
                . " user_time_register = 0, install_hash = '', user_hash = ''");
            self::q("INSERT INTO 202_users_pref SET user_id = $u, user_account_currency = 'USD'");
        }
        $sources = [
            'search' => [self::USER, 'Search'],
            'social' => [self::USER, 'Social'],
            'theirs' => [self::OTHER, 'Search'],
        ];
        foreach ($sources as $key => [$u, $name]) {
            self::q("INSERT INTO 202_ppc_networks SET user_id = $u, ppc_network_name = '$name', ppc_network_time = 0");
            self::$networks[$key] = (int) self::$db->insert_id;
        }

        // Wednesday December 2nd 2026, 10am in New York: this week began Monday the 30th.
        self::$now = self::local('2026-12-02 10:00:00');
        $click = 0;
        $row = static function (
            int $user,
            int $network,
            int $account,
            int $time,
            float $cost,
            float $income
        ) use (&$click): void {
            $click++;
            $leads = $income > 0 ? 1 : 0;
            self::q("INSERT INTO 202_dataengine SET user_id = $user, click_id = " . (650100 + $click)
                . ", click_time = $time, ppc_account_id = $account, ppc_network_id = $network,"
                . ' keyword_id = 0, clicks = 1,'
                . ' landing_page_id = 0, ip_id = 0, click_referer_site_url_id = 0, device_id = 0, c1_id = 0,'
                . ' utm_source_id = 0, rotator_id = 0, rule_id = 0,'
                . " click_out = 1, leads = $leads, click_lead = $leads, click_filtered = 0, click_bot = 0,"
                . " payout = 0, income = $income, cost = $cost");
        };
        $add = static function (string $key, float $v): void {
            self::$sums[$key] = (self::$sums[$key] ?? 0.0) + $v;
        };
        // Tuesday noon of each of the 30 weeks before this one: Search on account 1, Social on account 2,
        // sales that follow both, and a no-source sale with no spend.
        $first = new \DateTimeImmutable('2026-05-05 12:00:00', new \DateTimeZone(self::ZONE));
        for ($i = 0; $i < self::WEEKS; $i++) {
            $t = $first->modify("+$i weeks")->getTimestamp();
            $search = 200.0 + 120.0 * (($i * 7) % 5);
            $social = 150.0 + 90.0 * (($i * 3) % 4);
            $row(self::USER, self::$networks['search'], 1, $t, $search, round(1.8 * $search, 2));
            $row(self::USER, self::$networks['social'], 2, $t, $social, round(0.6 * $social, 2));
            $row(self::USER, 0, 3, $t, 0.0, 400.0 + 10 * $i);
            $row(self::OTHER, self::$networks['theirs'], 9, $t, 999.0, 5000.0);
            $add('search_spend', $search);
            $add('search_income', round(1.8 * $search, 2));
            $add('social_spend', $social);
            $add('social_income', round(0.6 * $social, 2));
            $add('none_income', 400.0 + 10 * $i);
        }
        // 11:30pm on Sunday November 29th in New York (4:30am Monday in UTC) is the last week's.
        $row(self::USER, self::$networks['search'], 1, self::local('2026-11-29 23:30:00'), 50.0, 120.0);
        $add('search_spend', 50.0);
        $add('search_income', 120.0);
        // This week's, and the week before the window's, are not read.
        $row(self::USER, self::$networks['search'], 1, self::local('2026-11-30 00:30:00'), 9999.0, 9999.0);
        $row(self::USER, self::$networks['search'], 1, self::local('2026-05-03 12:00:00'), 7777.0, 7777.0);
        self::recordRevenue();
    }

    private static function recordRevenue(): void
    {
        $accounts = self::USER . ', ' . self::OTHER;
        self::q("INSERT INTO 202_conversion_logs
            (click_id, user_id, campaign_id, click_payout, click_time, conv_time, time_difference,
             pixel_type, user_agent, dedupe_key, currency)
            SELECT click_id, user_id, 0, income, click_time, click_time + 600, '', 0, '', 'channel-mix-revenue', 'USD'
              FROM 202_dataengine WHERE user_id IN ($accounts) AND income <> 0");
    }

    /** @return array<string, mixed> */
    private function mix(array $params, int $user = self::USER, ?ReportsController $reports = null): array
    {
        $answer = (new ChannelMixController(self::$db, $user, $reports, self::$now, self::RERUNS))
            ->channelMix($params + ['weeks' => (string) self::WEEKS]);
        self::assertIsArray($answer['other_currencies']);

        return $answer['data'];
    }

    /** @return array<string, array<string, mixed>> */
    private static function byName(array $a): array
    {
        return array_column($a['channels'], null, 'name');
    }

    public function testTheWeeksAreTheAccountsOwnCompleteWeeksBeforeThisOne(): void
    {
        $a = $this->mix([]);
        self::assertSame('modelled', $a['state'], (string) $a['reason']);
        self::assertSame(self::ZONE, $a['timezone']);
        self::assertSame(['asked' => 30, 'used' => 30, 'held_back' => 0, 'from' => '2026-05-04', 'to' => '2026-11-29'],
            $a['weeks']);
        self::assertSame('2026-W19', $a['weekly'][0]['week']);
        self::assertSame('2026-W48', $a['weekly'][29]['week']);

        $c = self::byName($a);
        self::assertSame(['Search', 'Social'], array_keys($c));
        self::assertSame(self::$networks['search'], $c['Search']['ppc_network_id']);
        // Every Search click in the window, the Sunday-night one included; not this week's, not May 3rd's.
        self::assertEqualsWithDelta(self::$sums['search_spend'], $c['Search']['spend'], 0.01);
        self::assertEqualsWithDelta(self::$sums['search_income'], $c['Search']['tracked_sales'], 0.01);
        self::assertEqualsWithDelta(self::$sums['social_spend'], $c['Social']['spend'], 0.01);
        self::assertEqualsWithDelta(self::$sums['social_income'], $c['Social']['tracked_sales'], 0.01);

        // Total sales are every source's, the one with no spend included, and nothing of the other account's.
        $total = self::$sums['search_income'] + self::$sums['social_income'] + self::$sums['none_income'];
        self::assertEqualsWithDelta($total, $a['sales']['total'], 0.01);
        self::assertEqualsWithDelta($total, array_sum(array_column($a['weekly'], 'sales')), 0.05);
        $last = 1.8 * (200.0 + 120.0 * ((29 * 7) % 5)) + 0.6 * (150.0 + 90.0 * ((29 * 3) % 4)) + 690.0 + 120.0;
        self::assertEqualsWithDelta($last, $a['weekly'][29]['sales'], 0.05);
        self::assertStringContainsString('1 traffic source had sales but no spend', implode(' ', $a['notes']));
        self::assertNotEmpty($a['currency']);
    }

    public function testAReportFilterNarrowsTheWeeks(): void
    {
        $a = $this->mix(['ppc_account_id' => '1']);
        self::assertSame(['Search'], array_column($a['channels'], 'name'));
        // The delay is measured on Search's sales alone, a third as many: leaning more on the preset, it holds
        // back the last week, Search's $120 on Sunday night and its sale on the Tuesday before.
        self::assertSame(1, $a['weeks']['held_back']);
        $last = round(1.8 * (200.0 + 120.0 * ((29 * 7) % 5)), 2) + 120.0;
        self::assertEqualsWithDelta(self::$sums['search_income'] - $last, $a['sales']['total'], 0.01);
    }

    /**
     * The other account's sales come ten minutes after the click as well, but
     * its delay is measured on its own sales alone, a third as many, so the
     * curve leans more on the `days` preset and its last week, under 95% in,
     * is left out, and the answer says so. Its spend a week now is still read
     * from it.
     */
    public function testTheOtherAccountSeesOnlyItsOwnAndItsYoungWeeksAreHeldBack(): void
    {
        $a = $this->mix([], self::OTHER);
        self::assertSame(['Search'], array_column($a['channels'], 'name'));
        self::assertSame(self::$networks['theirs'], $a['channels'][0]['ppc_network_id']);
        self::assertSame(['asked' => 30, 'used' => 29, 'held_back' => 1, 'from' => '2026-05-04', 'to' => '2026-11-22'],
            $a['weeks']);
        self::assertEqualsWithDelta(29 * 999.0, $a['channels'][0]['spend'], 0.01);
        self::assertEqualsWithDelta(29 * 5000.0, $a['sales']['total'], 0.01);
        self::assertEqualsWithDelta(999.0, $a['channels'][0]['weekly_spend'], 0.01);
        self::assertStringContainsString(', starting 2026-11-23, is left out', implode(' ', $a['notes']));
    }

    public function testFewerWeeksThanTheModelNeedsSaySo(): void
    {
        $a = (new ChannelMixController(self::$db, self::USER, null, self::local('2026-06-03 10:00:00'), self::RERUNS))
            ->channelMix(['weeks' => '20'])['data'];
        self::assertSame('too_few_weeks', $a['state']);
        // May 3rd's click (the week of April 27th) and the four weeks after it, less the last two, whose
        // sales are not all in: May 3rd's click has no measured sale behind it, so the preset delay holds.
        self::assertStringContainsString('there are 3', (string) $a['reason']);
    }

    public function testAGroupedReadCutShortIsReadAgainInHalvesToTheSameAnswer(): void
    {
        $cutting = new class (self::$db, self::USER) extends ReportsController {
            /** @var list<int> */
            public array $spans = [];

            public function timeseries(array $params): array
            {
                if (isset($params['group_by'])) {
                    $weeks = (int) round(((int) $params['time_to'] + 1 - (int) $params['time_from']) / 604800);
                    $this->spans[] = $weeks;
                    if ($weeks > 4) {
                        return ['data' => [], 'truncated' => true];
                    }
                }

                return parent::timeseries($params);
            }
        };
        $plain = $this->mix([]);
        $halved = $this->mix([], self::USER, $cutting);
        self::assertSame($plain['channels'], $halved['channels']);
        self::assertSame($plain['weekly'], $halved['weekly']);
        self::assertSame(30, array_sum(array_filter($cutting->spans, static fn (int $w): bool => $w <= 4)));
        self::assertContains(26, $cutting->spans, 'the first run asked for 26 weeks');
    }

    /**
     * @dataProvider offsetIncome
     * @param array<int, string> $amounts
     */
    public function testOffsettingClickRevenueRemainsObservedAndHasNoBudgetPlan(array $amounts, bool $sameSource): void
    {
        self::$db->begin_transaction();
        try {
            self::q('UPDATE 202_dataengine SET income = 0 WHERE user_id = ' . self::USER);
            if ($sameSource) {
                $search = self::$networks['search'];
                self::q("UPDATE 202_dataengine SET ppc_network_id = $search, ppc_account_id = 1 WHERE click_id = 650102");
            }
            foreach ($amounts as $clickId => $amount) {
                self::q("UPDATE 202_dataengine SET income = $amount WHERE click_id = $clickId");
            }

            self::q('DELETE FROM 202_conversion_logs WHERE user_id IN (' . self::USER . ', ' . self::OTHER . ')');
            self::recordRevenue();
            foreach ([[], ['sales' => 'revenue']] as $options) {
                $report = $this->mix($options);
                self::assertSame('revenue', $report['sales']['measure']);
                self::assertSame(0.0, $report['sales']['total']);
                self::assertSame('unfitted', $report['state']);
                self::assertStringContainsString('Net tracked revenue is zero or negative', $report['reason']);
                self::assertNull($report['plan']);
            }
        } finally {
            self::$db->rollback();
        }
    }

    /** @return array<string, array{array<int, string>, bool}> */
    public static function offsetIncome(): array
    {
        return [
            'same week, different sources' => [[650101 => '25.25', 650102 => '-25.25'], false],
            'same week, one source' => [[650101 => '25.25', 650102 => '-25.25'], true],
            'cent amounts across three weeks' => [[650101 => '0.10', 650105 => '0.20', 650109 => '-0.30'], false],
        ];
    }

    public function testMixedRevenueWithholdsMoneyButKeepsScopedVerifiedRevenueAndConversions(): void
    {
        $user = self::USER;
        self::$db->begin_transaction();
        try {
            self::q("UPDATE 202_users_pref SET user_account_currency = 'EUR' WHERE user_id = $user");
            self::q("UPDATE 202_conversion_logs SET currency = 'EUR'
                     WHERE user_id = $user AND click_id IN (
                        SELECT click_id FROM 202_dataengine WHERE user_id = $user AND ppc_account_id <> 1
                     )");

            foreach ([[], ['sales' => 'revenue']] as $options) {
                $mixed = $this->mix($options + ['margin' => '50']);
                self::assertSame('EUR', $mixed['currency']);
                self::assertSame('revenue', $mixed['sales']['measure']);
                self::assertNull($mixed['sales']['total']);
                self::assertSame('unfitted', $mixed['state']);
                self::assertStringContainsString('could not be verified', $mixed['reason']);
                self::assertNull($mixed['fit']);
                self::assertNull($mixed['plan']);
                self::assertNull($mixed['break_even']);
            }

            $scoped = $this->mix(['ppc_account_id' => '2']);
            self::assertSame('revenue', $scoped['sales']['measure']);
            // The last week, still collecting sales, is held back.
            self::assertSame(1, $scoped['weeks']['held_back']);
            $last = round(0.6 * (150.0 + 90.0 * ((29 * 3) % 4)), 2);
            self::assertEqualsWithDelta(self::$sums['social_income'] - $last, $scoped['sales']['total'], 0.01);

            $conversions = $this->mix(['sales' => 'conversions']);
            self::assertSame('conversions', $conversions['sales']['measure']);
            self::assertSame(91.0, $conversions['sales']['total']);
        } finally {
            self::$db->rollback();
        }
    }

    public function testATrafficSourceFilterIsRefusedNotIgnored(): void
    {
        $this->expectException(ValidationException::class);
        $this->mix(['ppc_network_id' => (string) self::$networks['search']]);
    }
}
