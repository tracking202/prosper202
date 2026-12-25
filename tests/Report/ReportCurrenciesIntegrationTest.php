<?php

declare(strict_types=1);

namespace Tests\Report;

use Api\V3\Controllers\PlatformClaimsController;
use Api\V3\Controllers\ReportsController;
use PHPUnit\Framework\TestCase;
use Prosper202\Conversion\Ledger\MatchMethod;
use Prosper202\Conversion\Ledger\RevenueCurrencies;
use Prosper202\Conversion\MysqlConversionRepository;
use Prosper202\Database\Connection;
use Prosper202\DataEngine\ClickCurrencies;
use Prosper202\DataEngine\ShowRows;
use Prosper202\Report\ReviewPlan\AccountReports;
use Prosper202\Report\ReviewPlan\PlanSuggestion;

/**
 * A REST report never adds amounts of two currencies, on a real server: each
 * row's money is in the account's currency, what it earned in another is
 * listed beside it, and its clicks, leads and cost count once whatever it
 * earned in. An account with one currency runs the statements it always did.
 *
 * Skips unless a scratch database is configured (P202_TEST_DB_*).
 *
 * @group integration
 */
final class ReportCurrenciesIntegrationTest extends TestCase
{
    use CurrencySplitFixture;
    use ScratchReportDatabase;

    private const array WINDOW = ['time_from' => '1772409600', 'time_to' => '1773014399'];

    private const array ALPHA = [
        ['currency' => 'GBP', 'conversions' => 1, 'amount' => 3.0],
        ['currency' => 'USD', 'conversions' => 2, 'amount' => 27.0],
        ['currency' => null, 'conversions' => 1, 'amount' => 4.0],
    ];
    private const array BETA = [['currency' => 'USD', 'conversions' => 1, 'amount' => 0.0]];
    private const array GAMMA = [['currency' => 'USD', 'conversions' => 1, 'amount' => 9.0]];
    private const array ALL = [
        ['currency' => 'GBP', 'conversions' => 1, 'amount' => 3.0],
        ['currency' => 'USD', 'conversions' => 4, 'amount' => 36.0],
        ['currency' => null, 'conversions' => 1, 'amount' => 4.0],
    ];

    public static function setUpBeforeClass(): void
    {
        // Before connectScratch(), whose stand-in for _mysqli_query() it would meet.
        if (!function_exists('_mysqli_query')) {
            require_once dirname(__DIR__, 2) . '/202-config/functions.php';
            require_once dirname(__DIR__, 2) . '/202-config/functions-tracking202.php';
        }
        if (self::connectScratch()) {
            self::seedCurrencies();
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::clearCurrencies();
            self::$db->close();
            self::$db = null;
        }
    }

    protected function setUp(): void
    {
        self::requireScratch();
    }

    private static function reports(int $user = self::EURO): ReportsController
    {
        return new ReportsController(self::$db, $user);
    }

    /** @param array<string, mixed> $row */
    private static function figures(array $row): array
    {
        return array_intersect_key($row, array_flip(['total_clicks', 'total_click_throughs', 'total_leads', 'total_income', 'total_cost',
            'total_net', 'epc', 'roi', 'cpa', 'currency', 'other_currencies']));
    }

    private const array ALPHA_ROW = ['total_clicks' => 4, 'total_click_throughs' => 4, 'total_leads' => 4, 'total_income' => 15.0,
        'total_cost' => 4.0, 'total_net' => null, 'epc' => null, 'roi' => null, 'cpa' => 1.0, 'currency' => 'EUR',
        'other_currencies' => self::ALPHA];
    /** A sale and its refund in USD come to nothing, so the row's profit is the account's own. */
    private const array BETA_ROW = ['total_clicks' => 2, 'total_click_throughs' => 2, 'total_leads' => 1, 'total_income' => 0.0,
        'total_cost' => 2.0, 'total_net' => -2.0, 'epc' => 0.0, 'roi' => -100.0, 'cpa' => 2.0, 'currency' => 'EUR',
        'other_currencies' => self::BETA];
    private const array GAMMA_ROW = ['total_clicks' => 2, 'total_click_throughs' => 2, 'total_leads' => 2, 'total_income' => 30.0,
        'total_cost' => 2.0, 'total_net' => null, 'epc' => null, 'roi' => null, 'cpa' => 1.0, 'currency' => 'EUR',
        'other_currencies' => self::GAMMA];
    private const array WHOLE = ['total_clicks' => 8, 'total_click_throughs' => 8, 'total_leads' => 7, 'total_income' => 45.0,
        'total_cost' => 8.0, 'total_net' => null, 'epc' => null, 'roi' => null];

    public function testTheSummaryAddsOnlyTheAccountsCurrencyAndCountsEachClickOnce(): void
    {
        $answer = self::reports()->summary(self::WINDOW);

        self::assertSame(self::WHOLE, array_intersect_key($answer['data'], self::WHOLE));
        self::assertSame('EUR', $answer['data']['currency']);
        self::assertArrayNotHasKey('other_currencies', $answer['data']);
        self::assertSame(self::ALL, $answer['other_currencies']);
        self::assertSame(0.0, $answer['data']['total_refund_amount'], 'the refund was in USD');
        self::assertSame([['currency' => 'USD', 'amount' => 8.0]], $answer['data']['other_refund_amounts']);
    }

    public function testEveryRowStatesItsCurrencyAndWhatItEarnedInOthers(): void
    {
        $answer = self::reports()->breakdown(self::WINDOW + ['breakdown' => 'campaign', 'sort' => 'total_income']);
        self::assertSame(['Gamma', 'Alpha', 'Beta'], array_column($answer['data'], 'name'));
        self::assertEquals([self::GAMMA_ROW, self::ALPHA_ROW, self::BETA_ROW], array_map(self::figures(...), $answer['data']));
        self::assertSame(self::ALL, $answer['other_currencies']);
        foreach ($answer['data'] as $row) {
            self::assertSame([], preg_grep('/^other_(amount|conversions)_/', array_keys($row)), 'the query\'s own columns');
        }

        $sources = self::reports()->breakdown(self::WINDOW + ['breakdown' => 'ppc_network'])['data'];
        self::assertCount(1, $sources);
        self::assertSame(self::WHOLE, array_intersect_key($sources[0], self::WHOLE));
        self::assertSame(self::ALL, $sources[0]['other_currencies']);
    }

    /** A row whose profit is in no one currency is after every row that has one, whichever way the list runs. */
    public function testARowWithoutAProfitSortsLastEitherWay(): void
    {
        foreach (['total_net', 'epc', 'roi'] as $sort) {
            foreach (['ASC', 'DESC'] as $dir) {
                $order = ['sort' => $sort, 'sort_dir' => $dir];
                $rows = self::reports()->breakdown(self::WINDOW + $order + ['breakdown' => 'campaign'])['data'];
                self::assertSame(['Beta', 'Alpha', 'Gamma'], array_column($rows, 'name'), "breakdown $sort $dir");
                $groups = self::reports()->groups(self::WINDOW + $order + ['by' => 'campaign'])['data'];
                self::assertSame(['Beta', 'Alpha', 'Gamma'], array_column($groups, 'name'), "groups $sort $dir");
                $hours = self::reports()->daypart(self::WINDOW + $order)['data'];
                $nulls = array_keys(array_filter($hours, static fn (array $h): bool => $h[$sort] === null));
                self::assertNotSame([], $nulls);
                self::assertSame(range(24 - count($nulls), 23), $nulls, "daypart $sort $dir");
            }
        }
    }

    public function testGroupsAndTheirTotalsKeepCurrenciesApartAtEveryLevel(): void
    {
        $answer = self::reports()->groups(self::WINDOW + ['by' => 'ppc_network,campaign']);
        self::assertSame(self::WHOLE, array_intersect_key($answer['totals'], self::WHOLE));
        self::assertSame(self::ALL, $answer['totals']['other_currencies']);
        self::assertCount(1, $answer['data']);
        self::assertSame(self::WHOLE, array_intersect_key($answer['data'][0], self::WHOLE));
        self::assertSame(self::ALL, $answer['data'][0]['other_currencies']);
        self::assertEquals(
            [self::ALPHA_ROW, self::BETA_ROW, self::GAMMA_ROW],
            array_map(self::figures(...), $answer['data'][0]['children'])
        );
        self::assertSame(self::ALL, $answer['other_currencies']);
    }

    /**
     * The levels that split a click by its conversions split its money by
     * each conversion's own currency: click 3's EUR sale has a profit beside
     * its USD and GBP ones, which have none and sort last either way.
     */
    public function testALevelThatSplitsAClickKeepsEachConversionsCurrency(): void
    {
        $mixed = ['a2' => ['USD', 20.0], 'a4' => ['USD', 7.0], 'a5' => ['GBP', 3.0], 'a6' => [null, 4.0], 'c2' => ['USD', 9.0]];
        foreach (['DESC' => ['c1', 'a1', 'a3', 'b1'], 'ASC' => ['b1', 'a3', 'a1', 'c1']] as $dir => $known) {
            $answer = self::reports()->breakdown(self::WINDOW + ['breakdown' => 'transaction', 'sort' => 'total_net', 'sort_dir' => $dir]);
            self::assertSame([...$known, ...array_keys($mixed)], array_column($answer['data'], 'name'), $dir);
            $rows = array_column($answer['data'], null, 'name');
            self::assertSame([29.0, 9.0, 5.0, -1.0], array_map(static fn (string $n): ?float => $rows[$n]['total_net'], ['c1', 'a1', 'a3', 'b1']));
            foreach ($mixed as $name => [$currency, $amount]) {
                self::assertSame([0.0, null, null, null], [$rows[$name]['total_income'], $rows[$name]['total_net'], $rows[$name]['epc'], $rows[$name]['roi']], $name);
                self::assertSame([['currency' => $currency, 'conversions' => 1, 'amount' => $amount]], $rows[$name]['other_currencies']);
            }
            self::assertSame([['currency' => 'USD', 'conversions' => 1, 'amount' => 0.0]], $rows['b1']['other_currencies'], 'refunded in full');
            self::assertArrayNotHasKey('other_currencies', $rows['a3']);
            self::assertSame(self::ALL, $answer['other_currencies']);
        }

        $answer = self::reports()->groups(self::WINDOW + ['by' => 'campaign,match_method,transaction']);
        self::assertSame(self::WHOLE, array_intersect_key($answer['totals'], self::WHOLE));
        self::assertSame(self::ALL, $answer['totals']['other_currencies']);
        self::assertEquals([self::ALPHA_ROW, self::BETA_ROW, self::GAMMA_ROW], array_map(self::figures(...), $answer['data']));
        $alpha = array_column(array_merge(...array_column($answer['data'][0]['children'], 'children')), null, 'name');
        self::assertSame([5.0, null], [$alpha['a3']['total_net'], $alpha['a4']['total_net']]);
    }

    /** The campaign overview's rows are the breakdown's, and a campaign with no clicks is among those with a profit. */
    public function testTheCampaignOverviewStatesWhatTheBreakdownDoes(): void
    {
        self::row('202_aff_campaigns', ['aff_campaign_id' => self::EURO * 10 + 3, 'user_id' => self::EURO, 'aff_network_id' => 0,
            'aff_campaign_name' => 'Idle', 'aff_campaign_url' => 'https://x.example', 'aff_campaign_payout' => 1,
            'aff_campaign_foreign_payout' => 0, 'aff_campaign_time' => 0, 'aff_campaign_currency' => 'EUR']);
        $campaigns = new \Api\V3\Controllers\CampaignsController(self::$db, self::EURO);
        foreach (['DESC' => ['Idle', 'Beta', 'Gamma', 'Alpha'], 'ASC' => ['Beta', 'Idle', 'Alpha', 'Gamma']] as $dir => $names) {
            $answer = $campaigns->overview(self::WINDOW + ['sort' => 'total_net', 'sort_dir' => $dir]);
            self::assertSame($names, array_column($answer['data'], 'aff_campaign_name'), $dir);
            $rows = array_column($answer['data'], null, 'aff_campaign_name');
            self::assertEquals([self::ALPHA_ROW, self::BETA_ROW, self::GAMMA_ROW], array_map(self::figures(...), [$rows['Alpha'], $rows['Beta'], $rows['Gamma']]));
            self::assertSame([0, 0.0, 'EUR'], [$rows['Idle']['total_clicks'], $rows['Idle']['total_net'], $rows['Idle']['currency']]);
            self::assertSame([], preg_grep('/^other_(amount|conversions)_/', array_keys($rows['Alpha'])));
            self::assertSame(['EUR', self::ALL], [$answer['currency'], $answer['other_currencies']]);
        }
        // The first statement gives campaigns their public ids, before the snapshot.
        self::assertASaleMeanwhileIsNoPartOf(self::EURO, 'GBP', static fn (\mysqli $db): array =>
            (new \Api\V3\Controllers\CampaignsController($db, self::EURO))->overview(self::WINDOW + ['sort' => 'total_income']), 2);
        self::q('DELETE FROM 202_aff_campaigns WHERE aff_campaign_id = ' . (self::EURO * 10 + 3));
    }

    /** Every report over time: the rows' own currencies add up to the window's, and so do their clicks and cost. */
    public function testRowsOverTimeAddUpToTheWindowInEachCurrency(): void
    {
        $answers = [
            'timeseries' => self::reports()->timeseries(self::WINDOW + ['interval' => 'day']),
            'grouped timeseries' => self::reports()->timeseries(self::WINDOW + ['interval' => 'day', 'group_by' => 'campaign']),
            'daypart' => self::reports()->daypart(self::WINDOW),
            'weekpart' => self::reports()->weekpart(self::WINDOW),
        ];
        foreach ($answers as $name => $answer) {
            $sum = ['total_clicks' => 0, 'total_leads' => 0, 'total_income' => 0.0, 'total_cost' => 0.0];
            $others = [];
            foreach ($answer['data'] as $row) {
                self::assertSame('EUR', $row['currency'], $name);
                foreach (array_keys($sum) as $field) {
                    $sum[$field] += $row[$field];
                }
                $mixed = false;
                foreach ($row['other_currencies'] ?? [] as $o) {
                    $key = $o['currency'] ?? 'none';
                    $others[$key] = [($others[$key][0] ?? 0) + $o['conversions'], ($others[$key][1] ?? 0.0) + $o['amount']];
                    $mixed = $mixed || $o['amount'] !== 0.0;
                }
                self::assertSame($mixed, $row['total_net'] === null, $name);
            }
            self::assertSame(['total_clicks' => 8, 'total_leads' => 7, 'total_income' => 45.0, 'total_cost' => 8.0], $sum, $name);
            ksort($others);
            self::assertSame(['GBP' => [1, 3.0], 'USD' => [4, 36.0], 'none' => [1, 4.0]], $others, $name);
            self::assertSame(self::ALL, $answer['other_currencies'], $name);
        }
    }

    /** A filtered report lists what its own clicks earned, never the rest of the account's. */
    public function testAFilterNarrowsTheOtherCurrenciesWithTheReport(): void
    {
        $gamma = self::WINDOW + ['aff_campaign_id' => (string) (self::EURO * 10 + 2)];
        foreach ([self::reports()->summary($gamma), self::reports()->breakdown($gamma), self::reports()->daypart($gamma)] as $answer) {
            self::assertSame(self::GAMMA, $answer['other_currencies']);
        }
        $quiet = ['time_from' => (string) (self::FROM + 500000), 'time_to' => (string) self::TO];
        $answer = self::reports()->breakdown($quiet);
        self::assertSame([[], []], [$answer['data'], $answer['other_currencies']]);
    }

    /** The account's earlier sales, sold before its first day's click here, are in a report with no window. */
    public function testWithNoWindowEveryClickIsSplit(): void
    {
        $answer = self::reports()->summary([]);
        self::assertSame(45.0, $answer['data']['total_income']);
        self::assertSame(['currency' => 'USD', 'conversions' => 5, 'amount' => 1036.0], $answer['other_currencies'][1]);
    }

    /** Relabelled by its owner, a sale moves currency in the next report: nothing keeps a copy of the split. */
    public function testAChangedCurrencyIsRightAtOnce(): void
    {
        $sale = ' WHERE click_id = ' . (self::FIRST + 2);
        self::q("UPDATE 202_conversion_logs SET currency = 'EUR'" . $sale);
        try {
            $answer = self::reports()->summary(self::WINDOW);
            self::assertSame(65.0, $answer['data']['total_income']);
            self::assertSame(16.0, $answer['other_currencies'][1]['amount']);
        } finally {
            self::q("UPDATE 202_conversion_logs SET currency = 'USD'" . $sale);
        }
    }

    /** A row in another currency that does not count (superseded, rejected) splits nothing. */
    public function testAnUncountedAmountIsNoCurrencyOfTheReport(): void
    {
        $conn = new Connection(self::$db);
        self::assertNotNull(ClickCurrencies::forReport($conn, self::EURO, 'EUR', self::FROM, self::TO, ShowRows::plain()));
        self::q('UPDATE 202_conversion_logs SET deleted = 1 WHERE user_id = ' . self::EURO . " AND currency <> 'EUR'");
        try {
            self::assertNull(ClickCurrencies::forReport($conn, self::EURO, 'EUR', self::FROM, self::TO, ShowRows::plain()));
        } finally {
            self::q('UPDATE 202_conversion_logs SET deleted = 0 WHERE user_id = ' . self::EURO . " AND currency <> 'EUR'");
        }
    }

    /** The answers built on the reports: none reads the account's part of the revenue as all of it. */
    public function testNoAnswerJudgesPartOfTheRevenueAsAllOfIt(): void
    {
        $now = self::TO + 40 * 86400;
        $hours = static fn (int $user, string $metric): array => self::reports($user)->hourByDay(self::WINDOW + ['metric' => $metric], $now);
        $answer = $hours(self::EURO, 'roas');
        self::assertFalse($answer['fitted']);
        self::assertStringContainsString("Part of this window's revenue is in another currency (", $answer['not_fitted_reason']);
        self::assertStringNotContainsString('another currency', json_encode([$hours(self::EURO, 'cpa'), $hours(self::PLAIN, 'roas')], JSON_THROW_ON_ERROR));

        $claims = static fn (int $user): array => (new PlatformClaimsController(self::$db, $user))
            ->claims(self::WINDOW + ['claimed_conversions' => "$user:9", 'claimed_revenue' => "$user:90"])['data'][0];
        $euro = $claims(self::EURO);
        self::assertSame([null, null, 7], [$euro['revenue_over_claim'], $euro['roas_tracked'], $euro['tracked_conversions'] - 2]);
        self::assertSame([7.2, 6.25], [$claims(self::PLAIN)['revenue_over_claim'], $claims(self::PLAIN)['roas_tracked']]);

        $late = static fn (int $user): array => self::reports($user)->lateSales(['days' => '7'], self::TO)['data']['totals'];
        self::assertSame([45.0, null, null], [$late(self::EURO)['total_income'], $late(self::EURO)['roi_seen'], $late(self::EURO)['roi_expected']]);
        self::assertSame(525.0, $late(self::PLAIN)['roi_seen']);

        $plan = static fn (int $user): array => PlanSuggestion::fill(
            ['mode' => 'roas', 'budget' => null, 'aov' => null, 'sales' => null],
            new AccountReports(self::$db, $user),
            self::TO + 1,
            new \DateTimeZone('UTC')
        )[0];
        self::assertSame([null, 12.5], [$plan(self::EURO)['aov'], $plan(self::PLAIN)['aov']]);
    }

    /** A sale in another currency refunded in full stays in the list at 0: every profit is known, and is judged. */
    public function testASaleRefundedInFullLeavesEveryAnswerItsRevenue(): void
    {
        $repo = new MysqlConversionRepository(new Connection(self::$db));
        try {
            foreach ([[], ['reversal' => true]] as $kind) {
                $repo->record(self::PLAIN, ['click_id' => self::FIRST + 21, 'source' => 'postback', 'transaction_id' => 'p2', 'payout' => '8',
                    'currency' => 'GBP'] + $kind, MatchMethod::CLICK_ID);
            }
            // Recording rolled the click up again, without the source the fixture gave its row.
            self::q('UPDATE 202_dataengine SET ppc_network_id = user_id WHERE user_id = ' . self::PLAIN);
            $summary = self::reports(self::PLAIN)->summary(self::WINDOW);
            self::assertSame([['currency' => 'GBP', 'conversions' => 1, 'amount' => 0.0]], $summary['other_currencies']);
            self::assertSame(10.5, $summary['data']['total_net']);

            $claim = (new PlatformClaimsController(self::$db, self::PLAIN))
                ->claims(self::WINDOW + ['claimed_conversions' => self::PLAIN . ':9', 'claimed_revenue' => self::PLAIN . ':90'])['data'][0];
            self::assertSame([7.2, 6.25], [$claim['revenue_over_claim'], $claim['roas_tracked']]);

            $answers = PlanSuggestion::fill(['mode' => 'roas', 'budget' => null, 'aov' => null, 'sales' => null],
                new AccountReports(self::$db, self::PLAIN), self::TO + 1, new \DateTimeZone('UTC'))[0];
            self::assertSame(6.25, $answers['aov'], '12.50 over two sales, as after a refund in the account\'s own currency');

            $waste = self::reports(self::PLAIN)->waste(self::WINDOW + ['breakdown' => 'campaign']);
            self::assertCount(2, $waste['data']);
            self::assertSame('', RevenueCurrencies::chartNote(self::$db, self::PLAIN, self::FROM, self::TO));
        } finally {
            self::seedCurrencies();
        }
    }

    /** The profile the messaging sync sends has no currency beside its figures, so it sends none that adds two. */
    public function testTheSyncedProfileAddsNoCurrencyToAnother(): void
    {
        require_once dirname(__DIR__, 2) . '/202-config/Messaging/OfferProfile.class.php';
        $of = static function (int $user): array {
            $mode = (string) (self::$db->query('SELECT @@SESSION.sql_mode')->fetch_row()[0] ?? '');
            self::q("SET SESSION sql_mode = ''"); // as the app's connection has it
            try {
                $profile = \OfferProfile::compute(self::$db, $user, self::TO);
            } finally {
                self::q("SET SESSION sql_mode = '$mode'");
            }
            self::assertNull(\OfferProfile::lastComputeFailed());

            return $profile;
        };
        $split = $of(self::EURO);
        // The 30 days hold the click before the window too.
        self::assertSame([9, 8, null, null, 9.0], [$split['clicks_30d'], $split['conversions_30d'], $split['income_30d'], $split['net_30d'], $split['cost_30d']]);
        $offers = array_column($split['offers'], null, 'name');
        self::assertSame(['Alpha', 'Beta', 'Gamma'], array_keys($offers));
        self::assertArrayNotHasKey('epc', $offers['Alpha']);
        self::assertSame(0.0, $offers['Beta']['epc'], 'a refunded sale leaves nothing unconverted');
        self::assertArrayNotHasKey('epc', $offers['Gamma']);

        $plain = $of(self::PLAIN);
        self::assertSame([12.5, 10.5], [$plain['income_30d'], $plain['net_30d']]);
        self::assertSame(12.5, array_column($plain['offers'], 'epc', 'name')['Alpha']);
    }

    public function testAnAccountWithOneCurrencyIsAnsweredAsBefore(): void
    {
        $conn = new Connection(self::$db);
        self::assertNull(ClickCurrencies::forReport($conn, self::PLAIN, 'USD', self::FROM, self::TO, ShowRows::plain()));
        self::assertNull(ClickCurrencies::forReport($conn, self::PLAIN, 'USD', null, null, ShowRows::plain()));

        $row = self::reports(self::PLAIN)->breakdown(self::WINDOW + ['breakdown' => 'campaign', 'sort' => 'total_income'])['data'][0];
        self::assertSame([12.5, 11.5, 1150.0, 'USD'], [$row['total_income'], $row['total_net'], $row['roi'], $row['currency']]);
        self::assertArrayNotHasKey('other_currencies', $row);
        self::assertSame([], self::reports(self::PLAIN)->summary(self::WINDOW)['other_currencies']);
        self::assertArrayNotHasKey('other_refund_amounts', self::reports(self::PLAIN)->summary(self::WINDOW)['data']);
    }

    /** @return array<string, array{0: string, 1: \Closure(ReportsController): array<string, mixed>}> */
    public static function reportsReadInParts(): array
    {
        $now = self::TO + 86400;
        $all = [];
        foreach (['another currency' => 'GBP', 'the account\'s first other currency' => 'EUR'] as $which => $currency) {
            foreach ([
                'summary' => static fn (ReportsController $r): array => $r->summary(self::WINDOW),
                'breakdown' => static fn (ReportsController $r): array => $r->breakdown(self::WINDOW + ['breakdown' => 'campaign']),
                'groups' => static fn (ReportsController $r): array => $r->groups(self::WINDOW + ['by' => 'campaign']),
                'timeseries' => static fn (ReportsController $r): array => $r->timeseries(self::WINDOW + ['interval' => 'day']),
                'daypart' => static fn (ReportsController $r): array => $r->daypart(self::WINDOW),
                'client report' => static fn (ReportsController $r): array => $r->clientReport(self::WINDOW, $now),
                'late sales' => static fn (ReportsController $r): array => $r->lateSales(['days' => '7'], $now),
                'weekpart' => static fn (ReportsController $r): array => $r->weekpart(self::WINDOW),
                'hour by day' => static fn (ReportsController $r): array => $r->hourByDay(self::WINDOW, $now),
                'pacing days' => static fn (ReportsController $r): array => $r->pacingDays(self::WINDOW + ['interval' => 'day']),
            ] as $name => $report) {
                $all["$name, $which"] = [$currency, $report];
            }
        }

        return $all;
    }

    /**
     * A sale recorded between two statements of one report is in none of its
     * figures: read on its own, the split did not know the sale's currency
     * and the sum after it added the sale as the account's money.
     *
     * @dataProvider reportsReadInParts
     * @param \Closure(ReportsController): array<string, mixed> $report
     */
    public function testASaleRecordedWhileAReportIsReadIsInNoneOfIt(string $currency, \Closure $report): void
    {
        $user = $currency === 'EUR' ? self::PLAIN : self::EURO;
        self::assertASaleMeanwhileIsNoPartOf($user, $currency, static fn (\mysqli $db): array => $report(new ReportsController($db, $user)));
    }

    /**
     * The same of what reads the clicks without the API: the usage profile,
     * the pixel's value, the rotators and the v1/v2 reports.
     *
     * @testWith ["usage profile"]
     *           ["pixel value"]
     *           ["rotators"]
     *           ["legacy report"]
     *           ["report page"]
     *           ["account overview"]
     *           ["chart"]
     *           ["group overview"]
     */
    public function testASaleRecordedMeanwhileIsInNoFigureReadOutsideTheApi(string $reader): void
    {
        require_once dirname(__DIR__, 2) . '/api/legacy/functions.php';
        require_once dirname(__DIR__, 2) . '/202-config/Messaging/OfferProfile.class.php';
        require_once dirname(__DIR__, 2) . '/202-config/class-dataengine.php';
        require_once dirname(__DIR__, 2) . '/202-config/ReportSummaryForm.class.php';
        if (!class_exists('DB', false)) {
            eval('class DB { public static $conn; public static function getInstance() { return new self(); } public function getConnection() { return self::$conn; } }');
        }
        $user = self::PLAIN;
        $_SESSION = ['user_own_id' => $user, 'user_id' => $user, 'publisher' => true];
        $page = static fn (\Closure $read): \Closure => static function (\mysqli $db) use ($read): array {
            $db->query("SET SESSION sql_mode = ''");
            \DB::$conn = $GLOBALS['db'] = $db;

            return $read($db);
        };
        self::row('202_rotators', ['id' => $user, 'user_id' => $user, 'name' => 'R', 'public_id' => $user, 'default_url' => 'https://x.example']);
        foreach ([20, 21] as $n) {
            self::row('202_clicks_rotator', ['click_id' => self::FIRST + $n, 'rotator_id' => $user, 'rule_id' => 0, 'rule_redirect_id' => 0]);
        }
        try {
            self::assertASaleMeanwhileIsNoPartOf($user, 'EUR', match ($reader) {
                'usage profile' => static function (\mysqli $db) use ($user): array {
                    $db->query("SET SESSION sql_mode = ''");
                    $profile = array_diff_key(\OfferProfile::compute($db, $user, self::TO), ['ltv' => 1]);

                    return $profile + ['failed' => \OfferProfile::lastComputeFailed()];
                },
                'pixel value' => static fn (\mysqli $db): array => (new \ReflectionMethod(\Prosper202\Click\FacebookPixelAssistantScript::class, 'dynamicEpv'))
                    ->invoke(null, new Connection($db), $user, 0, null, self::TO),
                'rotators' => static fn (\mysqli $db): array => (new \Tracking202\Report\RotatorBreakdown($db))->rotators($user, self::FROM, self::TO, 'all'),
                'legacy report' => $page(static fn (\mysqli $db): array => legacy_api_report($db, 'landing_pages', 'landing_page_id', 'landing_page', $user, self::FROM, self::TO)),
                'report page' => $page(static fn (): array => (new \DataEngine())->getReportData('breakdown', self::FROM, self::TO, false)),
                'account overview' => $page(static function (): array {
                    $engine = new \DataEngine();
                    $engine->prepareAccountOverview(self::FROM, self::TO);

                    return $engine->getReportData('campaignOverview', self::FROM, self::TO, false);
                }),
                'chart' => $page(static fn (): array => (new \DataEngine())->getChart(self::FROM, self::TO, [
                    ['campaign_id' => '0', 'value_type' => 'income'], ['campaign_id' => '0', 'value_type' => 'net'],
                ], 'days', 'M d', returnRanges(new \DateTime('@' . self::FROM), new \DateTime('@' . self::TO), 'days'))),
                'group overview' => $page(static function () use ($user): array {
                    $form = new \ReportSummaryForm();
                    $form->setDetails([\ReportBasicForm::DETAIL_LEVEL_CAMPAIGN]);
                    $form->setStartTime(self::FROM);
                    $form->setEndTime(self::TO);

                    $none = array_fill_keys(['user_pref_ppc_network_id', 'user_pref_ppc_account_id', 'user_pref_aff_network_id', 'user_pref_aff_campaign_id',
                        'user_pref_text_ad_id', 'user_pref_method_of_promotion', 'user_pref_landing_page_id', 'user_pref_country_id', 'user_pref_region_id',
                        'user_pref_isp_id', 'user_pref_device_id', 'user_pref_browser_id', 'user_pref_platform_id', 'user_pref_publisher_id', 'user_pref_referer',
                        'user_pref_keyword', 'user_pref_ip', 'user_pref_subid'], '');

                    return $form->runQuery($user, ['user_pref_show' => 'all'] + $none)->fetch_all(MYSQLI_ASSOC);
                }),
            }, $reader === 'pixel value' ? 3 : 1, // The pixel reads the account's currency code on its own, then asks for the ledger's columns, which reads nothing.
                $reader === 'account overview');
        } finally {
            self::q("DELETE FROM 202_rotators WHERE id = $user");
            self::q("DELETE FROM 202_clicks_rotator WHERE rotator_id = $user");
        }
    }

    /** A transaction begun on the handle itself is joined: beginning another would commit it. */
    public function testAReportInsideACallersOwnTransactionLeavesItOpen(): void
    {
        $before = self::reports()->summary(self::WINDOW);
        $click = self::FIRST + 4;
        self::$db->begin_transaction();
        try {
            self::q("UPDATE 202_dataengine SET cost = cost + 7 WHERE click_id = $click");
            $inside = self::reports()->summary(self::WINDOW);
        } finally {
            self::$db->rollback();
        }
        self::assertSame($before['data']['total_cost'] + 7.0, $inside['data']['total_cost']);
        self::assertSame($before, self::reports()->summary(self::WINDOW), 'the rollback undid the write');
    }

    /** The split adds up to what the ledger says of the period, currency by currency. */
    public function testTheSplitIsTheLedgersOwn(): void
    {
        $conn = new Connection(self::$db);
        $rows = RevenueCurrencies::othersOfReportRows(
            $conn,
            self::EURO,
            'EUR',
            ['de.user_id = ?', 'de.click_time >= ?', 'de.click_time <= ?'],
            [self::EURO, self::FROM, self::TO],
            'iii'
        );
        self::assertSame(self::ALL, RevenueCurrencies::forAnswer($rows));
    }

    /** GET /api/v1/reports and /api/v2/reports, whose rows are the clicks' own. */
    public function testTheLegacyApiAddsNoCurrencyToAnother(): void
    {
        $report = static function (int $user): array {
            $command = implode(' ', array_map('escapeshellarg', [PHP_BINARY, __DIR__ . '/fixtures/legacy-report-runner.php', 'landing_pages',
                'landing_page_id', 'landing_page_nickname', (string) $user, (string) (self::FROM - 1), (string) (self::TO + 1)]));
            exec($command . ' 2>&1', $out, $code);
            self::assertSame(0, $code, implode("\n", $out));

            return json_decode(implode("\n", $out), true, 32, JSON_THROW_ON_ERROR);
        };
        $euro = $report(self::EURO);
        $others = [
            ['currency' => 'GBP', 'conversions' => 1, 'amount' => '3.00000'],
            ['currency' => 'USD', 'conversions' => 4, 'amount' => '36.00000'],
            ['currency' => null, 'conversions' => 1, 'amount' => '4.00000'],
        ];
        foreach ([$euro['landing_pages'][0], $euro['totals']] as $row) {
            self::assertSame(['8', '$45.00', '$8.00', null, null, null, null], [(string) $row['clicks'], $row['income'], $row['cost'], $row['net'], $row['roi'], $row['epc'], $row['payout']]);
            self::assertSame($others, $row['other_currencies']);
        }
        $plain = $report(self::PLAIN);
        self::assertSame('$10.50', $plain['totals']['net']);
        self::assertArrayNotHasKey('other_currencies', $plain['totals'] + $plain['landing_pages'][0]);
    }
}
