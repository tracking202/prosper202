<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\CampaignsController;
use Api\V3\Controllers\ReportsController;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\SchemaInstaller;

/**
 * GET /campaigns/overview: every live campaign the list answers, each with
 * the figures the campaign breakdown answers for the same window, and 0s for
 * a campaign with no clicks in it.
 *
 * Skips unless a scratch database is configured (P202_TEST_DB_*); it installs
 * the schema there and writes users 6031 and 6032's rows.
 *
 * @group integration
 */
final class CampaignOverviewIntegrationTest extends TestCase
{
    private const int ME = 6031;
    private const int OTHER = 6032;
    private const int NOW_ISH = 1_790_000_000;

    private const array METRICS = [
        'total_clicks', 'total_click_throughs', 'total_leads', 'total_income', 'total_cost', 'total_net',
        'epc', 'avg_cpc', 'conv_rate', 'roi', 'cpa',
    ];

    private static ?\mysqli $db = null;

    /** @var array<string, int> campaign name => id */
    private static array $ids = [];
    private static int $clickId = 640000;

    public static function setUpBeforeClass(): void
    {
        $host = getenv('P202_TEST_DB_HOST');
        if ($host === false || $host === '') {
            return;
        }
        if (!function_exists('_mysqli_query')) {
            eval('function _mysqli_query($dbOrSql, $sql = null) { return $sql === null ? null : $dbOrSql->query($sql); }');
        }
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        self::$db = new \mysqli(
            $host,
            (string) getenv('P202_TEST_DB_USER'),
            (string) getenv('P202_TEST_DB_PASS'),
            (string) getenv('P202_TEST_DB_NAME'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
        self::$db->query("SET SESSION sql_mode=''");
        (new SchemaInstaller(self::$db))->install();
        self::cleanUp();

        foreach (['beta' => 7, 'alpha' => 7, 'quiet' => 8, 'old only' => 8, 'removed' => 7, '50% off' => 9] as $name => $network) {
            self::$ids[$name] = self::campaign(self::ME, $name, $network);
        }
        self::$ids['theirs'] = self::campaign(self::OTHER, 'theirs', 7);
        self::$db->query('UPDATE 202_aff_campaigns SET aff_campaign_deleted = 1 WHERE aff_campaign_id = ' . self::$ids['removed']);

        // clicks, click_out, leads, income, cost
        self::row(self::ME, 'beta', [1, 1, 1, '4.00000', '0.25000']);
        self::row(self::ME, 'beta', [2, 2, 0, '0', '0.25000']);
        self::row(self::ME, 'beta', [5, 1, 1, '9.00000', '1.00000'], filtered: 1);
        self::row(self::ME, 'alpha', [6, 3, 0, '0', '3.00000']);
        self::row(self::ME, '50% off', [1, 0, 0, null, null]);
        self::row(self::ME, 'removed', [3, 3, 1, '8.00000', '1.00000']);
        self::row(self::ME, 'old only', [4, 4, 2, '20.00000', '1.00000'], time: self::NOW_ISH - 90 * 86400);
        self::row(self::OTHER, 'theirs', [9, 9, 9, '99.00000', '1.00000']);
        // A click that names another account's campaign is not that campaign's.
        self::row(self::OTHER, 'beta', [50, 50, 50, '500.00000', '1.00000']);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
            self::$db->close();
        }
        self::$db = null;
        self::$ids = [];
    }

    protected function setUp(): void
    {
        if (self::$db === null) {
            self::markTestSkipped('No test database configured (P202_TEST_DB_HOST).');
        }
    }

    private static function cleanUp(): void
    {
        foreach (['202_dataengine', '202_aff_campaigns'] as $table) {
            self::$db->query("DELETE FROM $table WHERE user_id IN (" . self::ME . ', ' . self::OTHER . ')');
        }
    }

    private static function campaign(int $user, string $name, int $network): int
    {
        self::$db->query("INSERT INTO 202_aff_campaigns SET user_id = $user, aff_network_id = $network, aff_campaign_name = '$name',"
            . " aff_campaign_url = 'https://overview.example', aff_campaign_payout = 1, aff_campaign_foreign_payout = 0, aff_campaign_time = 0");

        return (int) self::$db->insert_id;
    }

    /** @param array{int, int, int, ?string, ?string} $figures */
    private static function row(int $user, string $campaign, array $figures, int $filtered = 0, int $time = self::NOW_ISH): void
    {
        [$clicks, $out, $leads, $income, $cost] = $figures;
        self::$db->query('INSERT INTO 202_dataengine SET user_id = ' . $user . ', click_id = ' . ++self::$clickId . ", click_time = $time"
            . ', aff_campaign_id = ' . self::$ids[$campaign] . ', ppc_account_id = 0, landing_page_id = 0,'
            . " click_filtered = $filtered, click_lead = $leads, payout = 0, clicks = $clicks, click_out = $out, leads = $leads,"
            . ' income = ' . ($income ?? 'NULL') . ', cost = ' . ($cost ?? 'NULL'));
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private static function overview(array $params = []): array
    {
        return (new CampaignsController(self::$db, self::ME))->overview($params + self::window());
    }

    /** @return array{time_from: string, time_to: string} */
    private static function window(): array
    {
        return ['time_from' => (string) (self::NOW_ISH - 86400), 'time_to' => (string) (self::NOW_ISH + 86400)];
    }

    /**
     * @param array<string, mixed> $answer
     * @return list<string>
     */
    private static function names(array $answer): array
    {
        return array_column($answer['data'], 'aff_campaign_name');
    }

    public function testEveryLiveCampaignIsListedWithTheBreakdownsFiguresOrZeros(): void
    {
        $withClicks = [];
        foreach (['all', 'real', 'filtered', 'leads'] as $show) {
            $rows = array_column(self::overview(['show' => $show])['data'], null, 'aff_campaign_id');
            $mine = array_diff_key(self::$ids, ['removed' => 1, 'theirs' => 1]);
            self::assertEqualsCanonicalizing(array_values($mine), array_keys($rows), $show);

            $breakdown = array_column(
                (new ReportsController(self::$db, self::ME))->breakdown(self::window() + ['breakdown' => 'campaign', 'show' => $show])['data'],
                null,
                'id'
            );
            unset($breakdown[self::$ids['removed']]);
            foreach ($rows as $id => $row) {
                $figures = array_intersect_key($row, array_flip(self::METRICS));
                if (isset($breakdown[$id])) {
                    self::assertSame(array_intersect_key($breakdown[$id], $figures), $figures, "$show: {$row['aff_campaign_name']}");
                    unset($breakdown[$id]);
                    $withClicks[$show][] = $row['aff_campaign_name'];
                } else {
                    self::assertSame(self::METRICS, array_keys($figures));
                    self::assertEquals(0, array_sum(array_map(abs(...), $figures)), "$show: {$row['aff_campaign_name']} has no clicks");
                    self::assertSame(0, $figures['total_clicks']);
                }
            }
            self::assertSame([], $breakdown, "$show: the breakdown has no campaign the overview leaves out");
        }
        self::assertEqualsCanonicalizing(['beta', 'alpha', '50% off'], $withClicks['all']);
        self::assertSame(['beta'], $withClicks['filtered']);
    }

    public function testARepeatVisitsSaleCountsWhereTheBreakdownCountsIt(): void
    {
        self::row(self::ME, 'quiet', [1, 1, 0, '0', '0.50000']);
        $real = self::$clickId;
        self::row(self::ME, 'quiet', [1, 1, 1, '6.00000', '0.50000'], filtered: 1);
        $repeat = self::$clickId;
        try {
            foreach ([[$real, 0, 0, 1, '6.00000'], [$repeat, 1, 1, 0, '0']] as [$click, $isRepeat, $has, $leads, $income]) {
                self::$db->query("INSERT INTO 202_repeat_visit_outcomes SET click_id = $click, user_id = " . self::ME . ', click_time = ' . self::NOW_ISH
                    . ", counted_click_id = $real, is_repeat = $isRepeat, has_outcomes = $has, leads = $leads, income = $income");
            }
            foreach (['real' => 6.0, 'filtered' => 0.0, 'all' => 6.0] as $show => $income) {
                $row = array_column(self::overview(['show' => $show])['data'], null, 'aff_campaign_id')[self::$ids['quiet']];
                $breakdown = array_column((new ReportsController(self::$db, self::ME))
                    ->breakdown(self::window() + ['breakdown' => 'campaign', 'show' => $show])['data'], null, 'id')[self::$ids['quiet']];
                self::assertSame($income, $row['total_income'], $show);
                self::assertSame(array_intersect_key($breakdown, array_flip(self::METRICS)), array_intersect_key($row, array_flip(self::METRICS)), $show);
            }
        } finally {
            self::$db->query("DELETE FROM 202_repeat_visit_outcomes WHERE click_id IN ($real, $repeat)");
            self::$db->query("DELETE FROM 202_dataengine WHERE click_id IN ($real, $repeat)");
        }
    }

    public function testARowIsTheListsRecordWithTheFiguresAdded(): void
    {
        $list = (new CampaignsController(self::$db, self::ME))->list(['filter' => ['aff_campaign_id' => (string) self::$ids['beta']]])['data'];
        $row = self::overview(['filter' => ['aff_campaign_id' => (string) self::$ids['beta']]])['data'][0];
        self::assertSame([...self::METRICS, 'currency'], array_keys(array_diff_key($row, $list[0])));
        $shared = array_intersect_key($row, $list[0]);
        self::assertSame(array_intersect_key($list[0], $shared), $shared, 'the record and its etag are the list\'s');
        self::assertArrayHasKey('etag', $shared);
        self::assertSame(8, $row['total_clicks']);
        self::assertSame(13.0, $row['total_income']);
    }

    public function testItTakesTheListsSearchFiltersAndSort(): void
    {
        self::assertSame(['50% off'], self::names(self::overview(['q' => '0%'])));
        self::assertSame(['50% OFF'], array_map('strtoupper', self::names(self::overview(['q' => 'OFF']))));
        self::assertEqualsCanonicalizing(['quiet', 'old only', '50% off'], self::names(self::overview(['filter' => ['aff_network_id' => '8,9']])));
        self::assertSame(
            ['50% off', 'alpha', 'beta', 'old only', 'quiet'],
            self::names(self::overview(['sort' => 'aff_campaign_name']))
        );
        self::assertSame(self::names((new CampaignsController(self::$db, self::ME))->list([])), self::names(self::overview()), 'the list\'s own order');
    }

    public function testItSortsByAFigureWithTheCampaignsWithoutClicksAsZero(): void
    {
        self::assertSame(
            ['beta', 'alpha', '50% off', 'old only', 'quiet'],
            self::names(self::overview(['sort' => 'total_clicks', 'sort_dir' => 'desc']))
        );
        // alpha lost 3.00; the campaigns with no clicks (a net of 0) come between it and beta.
        $net = self::names(self::overview(['sort' => 'total_net']));
        self::assertSame('alpha', $net[0]);
        self::assertSame('beta', $net[4]);
    }

    public function testItPagesWithoutRepeatingOrSkippingACampaign(): void
    {
        $seen = [];
        for ($offset = 0; $offset < 6; $offset += 2) {
            $page = self::overview(['sort' => 'total_leads', 'limit' => '2', 'offset' => (string) $offset]);
            self::assertSame($offset < 4, $page['truncated']);
            self::assertSame(['total' => 5, 'limit' => 2, 'offset' => $offset], $page['pagination']);
            array_push($seen, ...self::names($page));
        }
        self::assertCount(5, $seen);
        self::assertCount(5, array_unique($seen));
    }

    public function testItSaysWhatItsMoneyIsInAsTheBreakdownDoes(): void
    {
        $breakdown = (new ReportsController(self::$db, self::ME))->breakdown(self::window());
        $overview = self::overview();
        self::assertSame($breakdown['currency'], $overview['currency']);
        self::assertSame($breakdown['other_currencies'], $overview['other_currencies']);
    }

    public function testBilledSpendIsACampaignsCostAsInTheBreakdown(): void
    {
        $hour = intdiv(self::NOW_ISH, 3600) * 3600;
        self::$db->query('INSERT INTO 202_ppc_networks SET ppc_network_id = 640900, user_id = ' . self::ME
            . ", ppc_network_name = 'ads', ppc_network_platform = 'chatgpt_ads', ppc_network_time = 0");
        self::$db->query("INSERT INTO 202_ppc_network_variables SET ppc_variable_id = 640900, ppc_network_id = 640900,"
            . " name = 'ad_id', parameter = 'ad_id', placeholder = '{ad_id}'");
        self::$db->query("INSERT INTO 202_custom_variables SET custom_variable_id = 640900, ppc_variable_id = 640900, variable = 'ad_A'");
        self::$db->query("INSERT INTO 202_variable_sets2 SET variable_set_id = 640900, variables = '640900'");
        self::$db->query('INSERT INTO 202_spend_ledger SET user_id = ' . self::ME . ", platform = 'openai_ads',"
            . " account_ref = 'a', ad_ref = 'ad_A', hour_start = $hour, spend = 3, currency = 'USD', created_at = 0, updated_at = 0");
        self::row(self::ME, 'quiet', [1, 1, 0, '0', '0.10000'], time: $hour + 60);
        self::$db->query("UPDATE 202_dataengine SET ppc_network_id = 640900, variable_set_id = '640900' WHERE click_id = " . self::$clickId);
        try {
            $breakdown = (new ReportsController(self::$db, self::ME))->breakdown(self::window());
            $overview = self::overview();
            self::assertSame(3.0, array_column($overview['data'], 'total_cost', 'aff_campaign_name')['quiet'], 'the 3.00 billed, not the click\'s 0.10');
            self::assertSame(3.0, array_column($breakdown['data'], 'total_cost', 'name')['quiet']);
            self::assertArrayHasKey('spend_ledger', $breakdown);
            self::assertSame($breakdown['spend_ledger'], $overview['spend_ledger']);
        } finally {
            self::$db->query('DELETE FROM 202_dataengine WHERE click_id = ' . self::$clickId);
            self::$db->query('DELETE FROM 202_spend_ledger WHERE user_id = ' . self::ME);
            self::$db->query('DELETE FROM 202_variable_sets2 WHERE variable_set_id = 640900');
            self::$db->query('DELETE FROM 202_custom_variables WHERE custom_variable_id = 640900');
            self::$db->query('DELETE FROM 202_ppc_network_variables WHERE ppc_network_id = 640900');
            self::$db->query('DELETE FROM 202_ppc_networks WHERE ppc_network_id = 640900');
        }
    }

    /**
     * @dataProvider refusals
     * @param array<string, mixed> $params
     */
    public function testAParameterItCannotApplyIsRefusedByName(array $params, string $field): void
    {
        try {
            self::overview($params);
            self::fail('Answered ' . json_encode($params));
        } catch (ValidationException $e) {
            self::assertArrayHasKey($field, $e->toArray()['field_errors'] ?? []);
        }
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function refusals(): array
    {
        return [
            // The list filters by it; a report's filter would narrow the figures and not the rows.
            'a report filter' => [['aff_campaign_id' => '1'], 'aff_campaign_id'],
            'a typo' => [['perod' => 'today'], 'perod'],
            'a list cursor' => [['cursor' => 'x'], 'cursor'],
            'an unknown sort' => [['sort' => 'clicks'], 'sort'],
            'an unknown field' => [['filter' => ['aff_campaign_nam' => 'x']], 'filter[aff_campaign_nam]'],
            'a page too large' => [['limit' => '501'], 'limit'],
            'an unknown show' => [['show' => 'reel'], 'show'],
        ];
    }
}
