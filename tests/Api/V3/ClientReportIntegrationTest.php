<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\ReportsController;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Tests\Report\ScratchReportDatabase;

/**
 * GET /reports/client against a real server: the window and the one before
 * it in the account's zone, each campaign's totals named by its own account,
 * the days of the window with a quiet day as zeros, and the window refusals
 * said as this report's own.
 *
 * Skips unless a scratch database is configured (P202_TEST_DB_*); writes
 * users 8730 through 8732.
 *
 * @group integration
 */
final class ClientReportIntegrationTest extends TestCase
{
    use ScratchReportDatabase;

    private const USER = 8730;
    private const OTHER = 8731;
    private const FIRST_CLICK = 87300001;
    private const ZONE = 'America/New_York';
    /** 2026-12-02 12:00 in New York: last month is November. */
    private const NOW = 1796230800;

    /** @var array<string, int> */
    private static array $ids = [];

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        self::cleanUp();
        self::user(self::USER, self::ZONE);
        self::user(self::OTHER);
        $campaign = static fn (int $user, string $name): int => self::insert('INSERT INTO 202_aff_campaigns SET'
            . " user_id = $user, aff_network_id = 0, aff_campaign_name = " . self::str($name) . ','
            . " aff_campaign_url = 'https://x.example', aff_campaign_payout = 1, aff_campaign_foreign_payout = 0,"
            . ' aff_campaign_time = 0');
        self::$ids = ['search' => $campaign(self::USER, 'Search'), 'social' => $campaign(self::USER, 'Social'),
            'theirs' => $campaign(self::OTHER, 'Theirs')];
        $zone = new \DateTimeZone(self::ZONE);
        $n = 0;
        $click = static function (int $user, string $at, int $campaign, string $cost, int $lead) use ($zone, &$n): void {
            $time = (new \DateTimeImmutable($at, $zone))->getTimestamp();
            self::q("INSERT INTO 202_dataengine SET user_id = $user, click_id = " . (self::FIRST_CLICK + $n++)
                . ", click_time = $time, aff_campaign_id = $campaign, ppc_account_id = 0, ppc_network_id = 0,"
                . ' landing_page_id = 0, keyword_id = 0, ip_id = 0, click_referer_site_url_id = 0, device_id = 0,'
                . " click_filtered = 0, click_bot = 0, click_lead = $lead, clicks = 1, click_out = 1, leads = $lead,"
                . " payout = 0, income = 0, cost = $cost");
        };
        // October: 10 clicks on Search, 2 leads. November: 10 on Search with 6
        // leads, 4 on Social with none; one at 23:30 on Nov 30 in New York,
        // which is December 1 in UTC. The other account's click is in November.
        for ($d = 1; $d <= 10; ++$d) {
            $click(self::USER, sprintf('2026-10-%02d 12:00', $d), self::$ids['search'], '2.00000', $d <= 2 ? 1 : 0);
            $click(self::USER, sprintf('2026-11-%02d 12:00', $d), self::$ids['search'], '2.00000', $d <= 6 ? 1 : 0);
        }
        for ($d = 11; $d <= 13; ++$d) {
            $click(self::USER, sprintf('2026-11-%02d 12:00', $d), self::$ids['social'], '5.00000', 0);
        }
        $click(self::USER, '2026-11-30 23:30', self::$ids['social'], '5.00000', 0);
        $click(self::OTHER, '2026-11-15 12:00', self::$ids['theirs'], '99.00000', 1);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
            self::$db->close();
            self::$db = null;
        }
    }

    private static function cleanUp(): void
    {
        foreach ([self::USER, self::OTHER] as $u) {
            foreach (['202_conversion_logs', '202_dataengine', '202_aff_campaigns', '202_users'] as $table) {
                self::q("DELETE FROM $table WHERE user_id = $u");
            }
        }
    }

    protected function setUp(): void
    {
        self::requireScratch();
    }

    private function report(array $params): array
    {
        return (new ReportsController(self::$db, self::USER))->clientReport($params, self::NOW);
    }

    public function testLastMonthIsNovemberInTheAccountsZoneAgainstOctober(): void
    {
        $answer = $this->report(['period' => 'lastmonth', 'client' => 'Acme', 'conversion_word' => 'lead', 'html' => '1']);
        $r = $answer['data'];

        self::assertSame('November 2026', $r['period_label']);
        self::assertSame('October 2026', $r['previous_label']);
        self::assertSame(self::ZONE, $answer['timezone']);
        $f = array_column($r['figures'], null, 'metric');
        self::assertSame([40.0, 6.0, 14.0], [$f['cost']['value'], $f['conv']['value'], $f['clicks']['value']],
            'the 23:30 click on Nov 30 is November\'s; the other account\'s is no one\'s here');
        self::assertSame([20.0, 2.0], [$f['cost']['previous'], $f['conv']['previous']]);
        self::assertSame('Acme', $answer['client']);
        self::assertNull($answer['prepared_by']);
        self::assertStringStartsWith("Acme: Ad performance report, November 2026\n", $answer['text']);
        self::assertStringContainsString('<title>Acme: Ad performance report, November 2026</title>', $answer['html']);
        self::assertSame(['Search', 'Social'], array_column($r['campaigns'], 'name'), 'Search spent $20, Social $20: the tie goes by spend before, then name');
        self::assertFalse($answer['campaigns_truncated']);
    }

    public function testDatesNameTheSameWindowAndTheOneBeforeIsAsLong(): void
    {
        $answer = $this->report(['time_from' => '2026-11-01', 'time_to' => '2026-11-30']);

        self::assertSame('November 2026', $answer['data']['period_label']);
        self::assertSame('Oct 2 to 31, 2026', $answer['data']['previous_label'], 'thirty days before');
        self::assertArrayNotHasKey('html', $answer, 'html only when asked for');
        self::assertSame(30 * 86400 - 1, $answer['window']['time_to'] - $answer['window']['time_from'] - 3600,
            'November in New York is 30 days and an hour, the hour the clocks went back');
    }

    public function testClientReportUsesSummaryTotalsWithoutReadingVisitorTables(): void
    {
        $db = new class (
            (string) getenv('P202_TEST_DB_HOST'),
            (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: ''),
            (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        ) extends \mysqli {
            /** @var list<string> */
            public array $prepared = [];

            public function prepare(string $query): \mysqli_stmt|false
            {
                $this->prepared[] = $query;

                return parent::prepare($query);
            }
        };
        try {
            $controller = new ReportsController($db, self::USER);
            $params = ['time_from' => '2026-11-01', 'time_to' => '2026-11-30'];
            $answer = $controller->clientReport($params, self::NOW);
            $sql = implode("\n", $db->prepared);
            foreach (['202_clicks_visitor', '202_identity_visitors'] as $table) {
                self::assertStringNotContainsString($table, $sql);
            }

            $summary = $controller->summary($params);
            $figures = array_column($answer['data']['figures'], 'value', 'metric');
            foreach (['cost' => 'total_cost', 'clicks' => 'total_clicks', 'conv' => 'total_leads'] as $name => $field) {
                self::assertSame((float) $summary['data'][$field], $figures[$name]);
            }
            self::assertArrayHasKey('unique_visitors', $summary['data']);
            self::assertSame($summary['unmatched_conversions'], $answer['unmatched_conversions']);
        } finally {
            $db->close();
        }
    }

    public function testAWindowThatEndsAfterNowIsComparedWithAsManyDaysBefore(): void
    {
        // Nov 5 at 12:00: November so far is Nov 1 to 5, against Oct 2 to Oct 6 at 12:00.
        $now = (new \DateTimeImmutable('2026-11-05 12:00', new \DateTimeZone(self::ZONE)))->getTimestamp();
        $answer = (new ReportsController(self::$db, self::USER))->clientReport(['time_from' => '2026-11-01', 'time_to' => '2026-11-30'], $now);
        $r = $answer['data'];

        self::assertSame('November 2026 (so far)', $r['period_label']);
        self::assertSame('Oct 2 to 6, 2026', $r['previous_label']);
        $f = array_column($r['figures'], null, 'metric');
        self::assertSame([10.0, 1.0], [$f['cost']['previous'], $f['conv']['previous']], 'five days against five, not against thirty');

        $named = $this->report(['period' => 'thismonth']);
        self::assertStringEndsWith('(so far)', $named['data']['period_label'], 'a named period that ends now is so far too');
    }

    public function testAWindowWithoutTwoEndsIsRefusedAsThisReportsOwnNeed(): void
    {
        foreach ([['period' => 'alltime'], ['time_from' => '2026-11-01']] as $params) {
            try {
                $this->report($params);
                self::fail('accepted ' . json_encode($params));
            } catch (ValidationException $refused) {
                self::assertArrayNotHasKey('compare', $refused->getFieldErrors(), json_encode($params));
            }
        }
    }

    public function testAReportFilteredToOneCampaignNamesNoOtherCampaignsRevenue(): void
    {
        $zone = new \DateTimeZone(self::ZONE);
        $sale = static function (int $click, int $campaign, string $at, string $amount, string $currency) use ($zone): void {
            $time = (new \DateTimeImmutable($at, $zone))->getTimestamp();
            self::q('INSERT INTO 202_conversion_logs SET user_id = ' . self::USER . ", click_id = $click, campaign_id = $campaign,"
                . " click_payout = $amount, click_time = $time, conv_time = $time, time_difference = '', pixel_type = 0,"
                . " user_agent = '', source = 'postback', dedupe_key = 'tx:$click', currency = '$currency', currency_basis = 1");
        };
        // Search's Nov 1 click sold in GBP, Social's Nov 11 click in EUR; the account counts in USD.
        $sale(self::FIRST_CLICK + 1, self::$ids['search'], '2026-11-01 12:30', '55.00000', 'GBP');
        $sale(self::FIRST_CLICK + 20, self::$ids['social'], '2026-11-11 12:30', '777.00000', 'EUR');
        try {
            $note = static fn (array $answer): string => implode(' ', array_filter(
                $answer['data']['worth_knowing'],
                static fn (string $s): bool => str_contains($s, 'Current period: Not all revenue')
            ));
            $search = $this->report(['period' => 'lastmonth', 'aff_campaign_id' => (string) self::$ids['search']]);
            self::assertSame([['currency' => 'GBP', 'conversions' => 1, 'amount' => 55.0]], $search['other_currencies']);
            self::assertSame('cpa', $search['data']['goal']);
            self::assertNull($search['data']['campaigns'][0]['total_income']);
            self::assertNull($search['data']['campaigns'][0]['roas']);
            self::assertStringContainsString('GBP 55.00 (1 conversion)', $note($search));
            self::assertStringNotContainsString('EUR', $search['text'], 'Social\'s sale is not Search\'s client\'s to read');

            $social = $this->report(['period' => 'lastmonth', 'aff_campaign_id' => (string) self::$ids['social']]);
            self::assertSame([['currency' => 'EUR', 'conversions' => 1, 'amount' => 777.0]], $social['other_currencies']);
            self::assertStringNotContainsString('GBP', $social['text']);

            $both = $this->report(['period' => 'lastmonth']);
            self::assertSame(['EUR', 'GBP'], array_column($both['other_currencies'], 'currency'), 'unfiltered, the account\'s as before');
            self::assertSame([], $this->report(['period' => 'lastmonth', 'aff_campaign_id' => '999999'])['other_currencies']);
        } finally {
            self::q('DELETE FROM 202_conversion_logs WHERE user_id = ' . self::USER);
        }
    }

    public function testPriorForeignRevenueIsWithheldWhileCurrentRevenueAndVolumeComparisonsRemain(): void
    {
        $october = self::FIRST_CLICK;
        $november = $october + 1;
        $user = self::USER;
        self::$db->begin_transaction();
        try {
            self::q("UPDATE 202_dataengine SET income = 55 WHERE user_id = $user AND click_id IN ($october, $november)");
            self::q("INSERT INTO 202_conversion_logs
                (user_id, click_id, campaign_id, click_payout, click_time, conv_time, time_difference,
                    pixel_type, user_agent, source, dedupe_key, currency, currency_basis)
                SELECT user_id, click_id, aff_campaign_id, 55, click_time, click_time, '',
                    0, '', 'postback', CONCAT('currency:', click_id), IF(click_id = $october, 'GBP', 'USD'), 1
                FROM 202_dataengine WHERE user_id = $user AND click_id IN ($october, $november)");
            $params = ['period' => 'lastmonth', 'goal' => 'roas', 'html' => '1'];
            $search = $this->report($params + ['aff_campaign_id' => (string) self::$ids['search']]);

            self::assertSame([], $search['other_currencies']);
            self::assertSame([['currency' => 'GBP', 'conversions' => 1, 'amount' => 55.0]], $search['previous_other_currencies']);
            $figures = array_column($search['data']['figures'], null, 'metric');
            self::assertSame(55.0, $figures['value']['value']);
            foreach (['value', 'roas', 'aov'] as $metric) {
                self::assertNull($figures[$metric]['previous']);
                self::assertNull($figures[$metric]['change_pct']);
                self::assertNull($figures[$metric]['change']);
            }
            self::assertSame(6.0, $figures['conv']['value']);
            self::assertSame(2.0, $figures['conv']['previous']);
            self::assertStringContainsString('Comparison period: Not all revenue is in USD', $search['text']);
            self::assertStringContainsString('GBP 55.00', $search['html']);
            self::assertStringNotContainsString('return on ad spend held', strtolower($search['text']));

            $social = $this->report($params + ['aff_campaign_id' => (string) self::$ids['social']]);
            self::assertSame([], $social['previous_other_currencies']);
            self::assertStringNotContainsString('GBP', $social['text']);
        } finally {
            self::$db->rollback();
        }
    }

    public function testTruncatedCampaignBreakdownsKeepAccountTotalsWithoutGuessingCampaignChanges(): void
    {
        $user = 8732;
        self::user($user, 'UTC');
        $previousDay = strtotime('2026-10-15 UTC');
        $currentDay = strtotime('2026-11-15 UTC');
        $click = 87320001;
        $rows = [];
        try {
            // The unchanged campaign was outside October's top 500 by spend.
            // The actual growth came from a campaign omitted from both lists.
            for ($i = 0; $i < 502; ++$i) {
                $name = match ($i) {
                    500 => 'Unchanged',
                    501 => 'Actual growth',
                    default => "Campaign $i",
                };
                $campaign = self::insert('INSERT INTO 202_aff_campaigns SET'
                    . " user_id = $user, aff_network_id = 0, aff_campaign_name = " . self::str($name) . ','
                    . " aff_campaign_url = 'https://x.example', aff_campaign_payout = 1, aff_campaign_foreign_payout = 0,"
                    . ' aff_campaign_time = 0');
                $periods = [
                    [$previousDay, $i < 500 ? 10 : 1, $i === 500 ? 100 : 0],
                    [$currentDay, $i === 500 ? 1200 : ($i < 500 ? 10 : 1), $i >= 500 ? 100 : 0],
                ];
                foreach ($periods as [$time, $cost, $leads]) {
                    $rows[] = "($user," . $click++ . ",$time,$campaign,0,0,0,0,0,0,0,0,0,1,1,$leads,0,0,$cost)";
                }
            }
            self::q('INSERT INTO 202_dataengine (user_id, click_id, click_time, aff_campaign_id, ppc_account_id, ppc_network_id,'
                . ' landing_page_id, keyword_id, ip_id, click_referer_site_url_id, device_id, click_filtered, click_bot,'
                . ' clicks, click_out, leads, payout, income, cost) VALUES ' . implode(',', $rows));

            $answer = (new ReportsController(self::$db, $user))->clientReport(['period' => 'lastmonth', 'html' => '1'], self::NOW);
            $report = $answer['data'];
            self::assertTrue($answer['campaigns_truncated']);
            self::assertTrue($report['compared']);
            $figures = array_column($report['figures'], null, 'metric');
            self::assertSame(200.0, $figures['conv']['value']);
            self::assertSame(100.0, $figures['conv']['previous']);
            $campaigns = $report['campaigns'];
            self::assertSame('Unchanged', $campaigns[0]['name']);
            self::assertSame(100, $campaigns[0]['total_leads']);
            self::assertNull($campaigns[0]['previous_cost']);
            self::assertNull($campaigns[0]['previous_leads']);
            self::assertSame(10.0, $campaigns[1]['previous_cost']);
            self::assertSame(0, $campaigns[1]['previous_leads']);
            $why = implode(' ', $report['why']);
            self::assertStringNotContainsString('accounts for', $why);
            self::assertStringNotContainsString('Spend moved toward', $why);
            self::assertStringNotContainsString('New this period', $why);
            self::assertStringNotContainsString('No longer running', $why);
            self::assertStringContainsString('The campaign breakdown is incomplete', $answer['text']);
            self::assertStringContainsString('The campaign breakdown is incomplete', $answer['html']);
        } finally {
            foreach (['202_dataengine', '202_aff_campaigns', '202_users'] as $table) {
                self::q("DELETE FROM $table WHERE user_id = $user");
            }
        }
    }

    public function testNoWindowIsLastMonthWhole(): void
    {
        $answer = $this->report([]);

        self::assertSame('November 2026', $answer['data']['period_label']);
        self::assertSame('October 2026', $answer['data']['previous_label']);
    }

    public function testShowRealLeavesFilteredClicksOutAndSaysSo(): void
    {
        $time = (new \DateTimeImmutable('2026-11-20 12:00', new \DateTimeZone(self::ZONE)))->getTimestamp();
        self::q('INSERT INTO 202_dataengine SET user_id = ' . self::USER . ', click_id = ' . (self::FIRST_CLICK + 900)
            . ", click_time = $time, aff_campaign_id = " . self::$ids['search']
            . ', ppc_account_id = 0, ppc_network_id = 0,'
            . ' landing_page_id = 0, keyword_id = 0, ip_id = 0, click_referer_site_url_id = 0, device_id = 0,'
            . ' click_filtered = 1, click_bot = 1, click_lead = 0, clicks = 1, click_out = 1, leads = 0,'
            . " payout = 0, income = 0, cost = '7.00000'");
        try {
            $cost = static fn (array $answer): float
                => array_column($answer['data']['figures'], null, 'metric')['cost']['value'];
            $all = $this->report(['period' => 'lastmonth']);
            $real = $this->report(['period' => 'lastmonth', 'show' => 'real']);

            self::assertSame(47.0, $cost($all), 'every click, the filtered one too');
            self::assertSame('all', $all['data']['clicks_counted']);
            self::assertSame(
                40.0,
                $cost($real),
                'the filtered click and its cost left out, as the Overview does under Show: real'
            );
            self::assertSame('real', $real['data']['clicks_counted']);
            self::assertStringContainsString('Counts real clicks only', $real['text']);
        } finally {
            self::q('DELETE FROM 202_dataengine WHERE click_id = ' . (self::FIRST_CLICK + 900));
        }

        foreach (['leads', 'filtered', 'real,leads'] as $show) {
            try {
                $this->report(['period' => 'lastmonth', 'show' => $show]);
                self::fail("accepted show=$show");
            } catch (ValidationException $refused) {
                self::assertArrayHasKey('show', $refused->getFieldErrors(), $show);
            }
        }
    }

    public function testAWindowWhoseSalesAreStillComingIsNotFinal(): void
    {
        // Nov 8 at 12:00: November so far holds clicks from today back to
        // a week ago, most of whose sales are still to come by the preset
        // curve (no sale here has a conversion log to measure one on);
        // October 1 to 8 is more than 30 days old and complete.
        $now = (new \DateTimeImmutable('2026-11-08 12:00', new \DateTimeZone(self::ZONE)))->getTimestamp();
        $answer = (new ReportsController(self::$db, self::USER))->clientReport(['period' => 'thismonth'], $now);
        $r = $answer['data'];

        self::assertFalse($r['late_sales']['complete']);
        self::assertLessThan(0.8, $r['late_sales']['share_arrived']);
        self::assertGreaterThan(0.5, $r['late_sales']['share_arrived']);
        self::assertSame(1.0, $r['late_sales']['previous_share_arrived']);
        $conv = array_column($r['figures'], null, 'metric')['conv'];
        self::assertTrue($conv['not_final']);
        self::assertSame(6.0, $conv['recorded']);
        self::assertSame(8.0, $conv['value'], 'about 9.4 expected, no more than one per click of the 8');
        self::assertSame(0, $answer['late_sales']['measured_sales']);
        self::assertSame('days', $answer['late_sales']['fallback_curve']);
        self::assertStringContainsString('not final', $answer['text']);

        $controller = new ReportsController(self::$db, self::USER);
        $long = $controller->clientReport(['period' => 'lastmonth'], self::NOW + 60 * 86400);
        self::assertNull($long['late_sales'], 'both windows are past the horizon: no late-sales read at all');
        self::assertTrue($long['data']['late_sales']['complete']);
    }

    public function testAnUnknownParameterIsRefusedByName(): void
    {
        try {
            $this->report(['period' => 'lastmonth', 'clinet' => 'Acme']);
            self::fail('accepted a misspelt parameter');
        } catch (ValidationException $refused) {
            self::assertArrayHasKey('clinet', $refused->getFieldErrors());
        }
    }
}
