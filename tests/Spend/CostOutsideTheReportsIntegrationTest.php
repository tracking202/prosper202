<?php

declare(strict_types=1);

namespace Tests\Spend;

use Api\V3\Controllers\AttributionController;
use Api\V3\Controllers\DestinationsController;
use Api\V3\Controllers\LtvController;
use Api\V3\Controllers\ReportsController;
use PHPUnit\Framework\TestCase;
use Prosper202\Attribution\AttributionReports;
use Prosper202\Attribution\ModelType;
use Prosper202\DataEngine\ClickCurrencies;
use Prosper202\DataEngine\ClickRollupSql;
use Prosper202\Report\RollupDirty;
use Tests\Attribution\Support\AttributionDatabase;
use Tracking202\Report\RotatorBreakdown;

/**
 * What reads cost from 202_clicks rather than the report rows, against the
 * campaign report's for the same window: Overview › Rotator Breakdown, the
 * attribution breakdown (from its rollup and in full) and LTV's spend. A
 * click the spend ledger has billed costs its share there too, and with no
 * ledger row in the window each is the typed CPC, as before.
 *
 * Seven clicks, rolled up by the real rollup: in one hour, four on campaign 1
 * and one on campaign 2 carry the billed ad, one on campaign 2 carries none;
 * hours later, one on campaign 1 carries the ad where nothing is billed yet.
 *
 * @group integration
 */
final class CostOutsideTheReportsIntegrationTest extends TestCase
{
    use AttributionDatabase {
        setUp as private databaseSetUp;
    }

    private const EXTRA_RESET = [
        '202_dataengine', '202_spend_ledger', '202_ppc_networks', '202_ppc_network_variables', '202_custom_variables',
        '202_variable_sets2', '202_clicks_variable', '202_clicks_rotator', '202_rotators', '202_rotator_rules',
        '202_customers', '202_revenue_events', '202_users_pref', '202_landing_pages', '202_clicks_tracking', '202_destinations',
    ];
    /** Each campaign's cost: four fifths of 10.00 and a later 0.30; the last fifth and 0.25. */
    private const BILLED = ['1' => 8.30, '2' => 2.25];
    /** The same clicks at their CPCs. */
    private const TYPED = ['1' => 0.30, '2' => 0.65];

    private int $hour;

    protected function setUp(): void
    {
        $this->databaseSetUp();
        $this->resetExtra();
        $this->hour = intdiv(time(), 3600) * 3600 - 2 * 86400;
        $h = $this->hour;

        self::fixture("UPDATE 202_users SET user_timezone = 'UTC' WHERE user_id = 1");
        self::fixture("INSERT INTO 202_users_pref SET user_id = 1, user_account_currency = 'USD'");
        self::fixture("INSERT INTO 202_ppc_networks SET ppc_network_id = 5, user_id = 1, ppc_network_name = 'ChatGPT Ads', ppc_network_platform = 'chatgpt_ads', ppc_network_time = 0");
        self::fixture("INSERT INTO 202_ppc_accounts SET ppc_account_id = 50, user_id = 1, ppc_network_id = 5, ppc_account_name = 'Main', ppc_account_time = 0");
        self::fixture("INSERT INTO 202_ppc_network_variables SET ppc_variable_id = 5, ppc_network_id = 5, name = 'ad_id', parameter = 'ad_id', placeholder = '{ad_id}'");
        self::fixture("INSERT INTO 202_custom_variables SET custom_variable_id = 7, ppc_variable_id = 5, variable = 'ad_spring'");
        self::fixture("INSERT INTO 202_variable_sets2 SET variable_set_id = 7, variables = '7'");
        self::fixture("INSERT INTO 202_rotators SET id = 9, public_id = 9, user_id = 1, name = 'Offers'");
        self::fixture("INSERT INTO 202_rotator_rules SET id = 91, rotator_id = 9, rule_name = 'Mobile', status = 1");
        self::fixture("INSERT INTO 202_landing_pages SET landing_page_id = 3, user_id = 1, aff_campaign_id = 1, landing_page_nickname = 'Pricing', landing_page_url = 'https://shop.example.com/pricing', landing_page_time = 1");
        $this->campaign(1);
        $this->campaign(2);
        // click => [campaign, time, CPC, carries the ad]
        $clicks = [
            1 => [1, $h + 60, '0', true], 2 => [1, $h + 120, '0', true], 3 => [1, $h + 180, '0', true],
            4 => [1, $h + 240, '0', true], 5 => [2, $h + 300, '0.40', true], 6 => [2, $h + 360, '0.25', false],
            7 => [1, $h + 5 * 3600, '0.30', true],
        ];
        foreach ($clicks as $id => [$campaign, $time, $cpc, $ad]) {
            $this->click($id, $campaign, $time, $cpc, 50);
            $this->visit($id, $time, self::cookie('visitor' . $id));
            if ($ad) {
                self::fixture("INSERT INTO 202_clicks_variable SET click_id = $id, variable_set_id = 7");
            }
            self::fixture("INSERT INTO 202_clicks_rotator SET click_id = $id, rotator_id = 9, rule_id = " . ($campaign === 1 ? 91 : 0) . ', rule_redirect_id = 0');
            self::fixture("INSERT INTO 202_customers SET user_id = 1, primary_ref = 'customer$id', first_click_id = $id, total_revenue = 20, order_count = 1,"
                . " first_seen_time = $time, last_activity_time = $time, created_at = $time, updated_at = $time");
        }
        self::fixture('UPDATE 202_clicks SET landing_page_id = 3 WHERE aff_campaign_id = 1');
        $this->convert(1, '40.00', 'order-1', $h + 600);
        $this->convert(5, '12.00', 'order-2', $h + 700);
        self::fixture(ClickRollupSql::insertSelect('202_dataengine', '2c.user_id = 1'));
        $this->work();
    }

    protected function tearDown(): void
    {
        if (self::$db) {
            $this->resetExtra();
        }
    }

    private function resetExtra(): void
    {
        foreach (self::EXTRA_RESET as $table) {
            self::fixture("DELETE FROM $table");
        }
    }

    private function bill(string $spend = '10.00'): void
    {
        self::fixture("INSERT INTO 202_spend_ledger SET user_id = 1, platform = 'openai_ads', account_ref = 'adacct_demo', ad_ref = 'ad_spring',"
            . " hour_start = {$this->hour}, spend = $spend, currency = 'USD', created_at = 0, updated_at = 0");
    }

    /** @return array{time_from: string, time_to: string} */
    private function window(): array
    {
        return ['time_from' => (string) ($this->hour - 3600), 'time_to' => (string) ($this->hour + 86400)];
    }

    /** @return array<string, float> the campaign report's cost by campaign */
    private function reported(string $by = 'campaign'): array
    {
        $rows = (new ReportsController(self::$db, 1))->breakdown($this->window() + ['breakdown' => $by])['data'];

        return self::costs(array_column($rows, 'total_cost', 'id'));
    }

    /**
     * What an answer says of the spend ledger, less the currency these name with it.
     *
     * @param array<string, mixed> $answer
     * @return array<string, mixed>
     */
    private static function note(array $answer): array
    {
        return array_diff_key($answer['spend_ledger'] ?? [], ['currency' => true]);
    }

    /** @param array<int|string, mixed> $costs @return array<string, float> by key, in key order */
    private static function costs(array $costs): array
    {
        ksort($costs);

        return array_map(static fn (mixed $c): float => round((float) $c, 5), $costs);
    }

    public function testTheRotatorPageCostsItsClicksAsTheApiDoes(): void
    {
        require_once dirname(__DIR__, 2) . '/tracking202/Report/RotatorBreakdown.php';
        [$from, $to] = array_map('intval', array_values($this->window()));
        foreach ([[self::TYPED, false], [self::BILLED, true]] as [$cost, $billed]) {
            if ($billed) {
                $this->bill();
            }
            $page = new RotatorBreakdown(self::$db);
            $rotator = $page->rotators(1, $from, $to, 'all')[0];
            $api = (new ReportsController(self::$db, 1))->rotatorStats(9, $this->window());

            self::assertEqualsWithDelta($cost['1'], $rotator['rules'][0]['figures']['cost'], 1e-5);
            self::assertEqualsWithDelta($cost['2'], $rotator['default']['cost'], 1e-5);
            self::assertEqualsWithDelta($api['data']['totals']['total_cost'], $rotator['totals']['cost'], 1e-5);
            self::assertEqualsWithDelta($api['data']['rules'][0]['total_cost'], $rotator['rules'][0]['figures']['cost'], 1e-5);
            self::assertSame(7, $rotator['totals']['clicks']);
        }
        self::assertNotSame([], self::note($api));
        self::assertSame(self::note($api), self::note(['spend_ledger' => $page->spendLedger('UTC')]));
        $page->rotators(1, $from - 86400, $from - 1, 'all');
        self::assertNull($page->spendLedger('UTC'), 'nothing is billed in that window');
    }

    /** Billed spend and income in a second currency are two joins of one read, with staged figures and with derived tables. */
    public function testTheRotatorPageCostsAWindowWithASecondCurrency(): void
    {
        require_once dirname(__DIR__, 2) . '/tracking202/Report/RotatorBreakdown.php';
        self::fixture("UPDATE 202_conversion_logs SET currency = 'EUR' WHERE click_id = 5");
        $this->bill();
        [$from, $to] = array_map('intval', array_values($this->window()));
        $unstaged = new class ((string) getenv('P202_TEST_DB_HOST'), (string) getenv('P202_TEST_DB_USER'), (string) getenv('P202_TEST_DB_PASS'), (string) getenv('P202_TEST_DB_NAME'), (int) (getenv('P202_TEST_DB_PORT') ?: 3306)) extends \mysqli {
            public int $derived = 0;

            public function prepare(string $query): \mysqli_stmt|false
            {
                if (str_contains($query, 'AS counted') && !str_contains($query, 'p202_ledger_')) {
                    $this->derived++;
                }

                return parent::prepare(str_replace('ENGINE=MyISAM', 'ENGINE=InnoDB', $query));
            }
        };
        $was = ini_set('error_log', '/dev/null');
        try {
            foreach (['staged' => self::$db, 'derived' => $unstaged] as $how => $db) {
                $page = new RotatorBreakdown($db);
                $rotator = $page->rotators(1, $from, $to, 'all')[0];
                $mobile = $rotator['rules'][0]['figures'];
                $default = $rotator['default'];

                self::assertEqualsWithDelta(self::BILLED['1'], $mobile['cost'], 1e-5, $how);
                self::assertEqualsWithDelta(self::BILLED['2'], $default['cost'], 1e-5, $how);
                self::assertSame([40.0, 0.0], [$mobile['income'], $default['income']], $how);
                self::assertSame([], ClickCurrencies::others($mobile['others']), $how);
                self::assertSame([['EUR', 12.0]], array_map(
                    static fn (array $o): array => [$o['currency'], (float) $o['amount']],
                    ClickCurrencies::others($default['others'])
                ), $how);
                self::assertSame([7, 2], [$rotator['totals']['clicks'], $rotator['totals']['leads']], $how);
                self::assertNotNull($page->spendLedger('UTC'), $how);
            }
            self::assertSame(1, $unstaged->derived, 'the second read joined the derived tables');
        } finally {
            ini_set('error_log', (string) $was);
            $unstaged->close();
        }
    }

    public function testAttributionCostsADimensionsClicksAsTheCampaignReportDoes(): void
    {
        [$from, $to] = array_map('intval', array_values($this->window()));
        $model = $this->defaultModelId();
        foreach ([[self::TYPED, false], [self::BILLED, true]] as [$cost, $billed]) {
            if ($billed) {
                $this->bill();
            }
            $api = new AttributionController(self::$db, 1);
            foreach (AttributionReports::cohorts() as $cohort) {
                $answer = $api->breakdown($this->window() + ['group_by' => 'campaign', 'cohort' => $cohort]);
                $rows = array_column($answer['data'], null, 'key');
                self::assertSame($cost, self::costs(array_column($answer['data'], 'cost', 'key')), $cohort);
                self::assertSame($this->reported(), self::costs(array_column($answer['data'], 'cost', 'key')), $cohort);
                self::assertSame(['5', '2'], [(string) $rows['1']['clicks'], (string) $rows['2']['clicks']]);
                self::assertMatchesRegularExpression('/^\d+\.\d{5}$/D', $rows['1']['cost'], 'an exact decimal, as every amount here');
                self::assertEqualsWithDelta((40 - $cost['1']) / $cost['1'] * 100, $rows['1']['roi'], 0.01);
                $report = (new ReportsController(self::$db, 1))->breakdown($this->window() + ['breakdown' => 'campaign']);
                self::assertSame(self::note($report), self::note($answer));
                self::assertSame($billed, isset($answer['spend_ledger']));
            }

            // From the rollup and in full: one answer, by every dimension.
            $rolled = new AttributionReports($this->conn);
            foreach (AttributionReports::dimensions() as $dimension) {
                $full = (new AttributionReports($this->conn, false))->breakdownAll(1, null, null, $model, $dimension, $from, $to);
                self::assertSame($full, $rolled->breakdownAll(1, null, null, $model, $dimension, $from, $to), $dimension);
                self::assertGreaterThan(0, $rolled->lastServedHours(), "$dimension is read from the rollup where it can be");
                self::assertEqualsWithDelta(array_sum($cost), array_sum(array_column($full['rows'], 'cost')), 1e-5, $dimension);
            }
        }
    }

    /** The spend ledger's cost and the revenue apart by currency are one row's, from the rollup and in full. */
    public function testAttributionCostsARowCreditedInAnotherCurrency(): void
    {
        [$from, $to] = array_map('intval', array_values($this->window()));
        $this->conn->transaction(function (): void {
            RollupDirty::conversionCurrencies($this->conn, 1, [$this->hour + 700]);
            self::fixture("UPDATE 202_conversion_logs SET currency = 'EUR' WHERE click_id = 5");
        });
        $this->work();
        $this->bill();
        $rolled = new AttributionReports($this->conn);
        $answer = $rolled->breakdownAll(1, null, null, $this->defaultModelId(), 'campaign', $from, $to);

        self::assertGreaterThan(0, $rolled->lastServedHours());
        self::assertSame($answer, (new AttributionReports($this->conn, false))->breakdownAll(1, null, null, $this->defaultModelId(), 'campaign', $from, $to));
        self::assertSame(self::BILLED, self::costs(array_column($answer['rows'], 'cost', 'key')));
        $rows = array_column($answer['rows'], null, 'key');
        self::assertSame(['40.00000', '0.00000'], [$rows['1']['attributed_revenue'], $rows['2']['attributed_revenue']]);
        self::assertArrayNotHasKey('other_currencies', $rows['1']);
        self::assertSame([['currency' => 'EUR', 'attributed_conversions' => '1.00000000', 'attributed_revenue' => '12.00000']], $rows['2']['other_currencies']);
        self::assertNull($rows['2']['roi']);
        self::assertSame('USD', $rolled->spendLedger('UTC')['currency']);
    }

    public function testDestinationAttributionExplainsBilledAndProvisionalClickCosts(): void
    {
        self::fixture("UPDATE 202_users SET user_timezone = 'America/New_York' WHERE user_id = 1");
        self::fixture("INSERT INTO 202_destinations SET destination_id = 9, user_id = 1, type = 'openai_ads',
            name = 'Store', settings = JSON_OBJECT('event_type', 'order_created'),
            credentials = '', created_at = 1, updated_at = 1");
        $this->addModel('Linear', ModelType::LINEAR);
        $this->work();
        $api = new DestinationsController(self::$db, 1);
        $read = static fn (): array => $api->strategy(9, ['parts' => 'attribution'])['data']['attribution'];

        $typed = $read();
        self::assertSame('0.95000', $typed['sources'][0]['cost']);
        self::assertArrayNotHasKey('spend_ledger', $typed);
        $this->bill();
        self::fixture("INSERT INTO 202_spend_ledger SET user_id = 1, platform = 'openai_ads',
            account_ref = 'adacct_demo', ad_ref = 'ad_foreign', hour_start = {$this->hour},
            spend = 90, currency = 'EUR', created_at = 0, updated_at = 0");
        $billed = $read();
        self::assertSame('10.55000', $billed['sources'][0]['cost']);
        self::assertSame(7, $billed['sources'][0]['clicks']);
        self::assertArrayHasKey('spend_ledger', $billed);
        $ledger = $billed['spend_ledger'];
        self::assertSame('USD', $ledger['currency']);
        self::assertSame(1, $ledger['other_currency_rows']);
        self::assertStringContainsString('America/New_York', $ledger['note']);
        $comparison = (new AttributionController(self::$db, 1))->breakdown(
            $this->window() + ['group_by' => 'traffic_source']
        );
        self::assertSame($comparison['spend_ledger'], $ledger);
    }

    public function testLtvSpendIsTheCampaignReportsCost(): void
    {
        foreach ([[self::TYPED, false], [self::BILLED, true]] as [$cost, $billed]) {
            if ($billed) {
                $this->bill();
            }
            $ltv = new LtvController(self::$db, 1);
            $answer = $ltv->breakdown($this->window() + ['by' => 'campaign']);
            self::assertSame($cost, self::costs(array_column($answer['data'], 'spend', 'id')));
            self::assertSame($this->reported(), self::costs(array_column($answer['data'], 'spend', 'id')));
            $rows = array_column($answer['data'], null, 'id');
            self::assertEqualsWithDelta($cost['1'] / 5, $rows[1]['cac'], 1e-4);
            self::assertEqualsWithDelta(100 / $cost['1'], $rows[1]['ltv_cac'], 1e-3);
            self::assertSame($billed, isset($answer['spend_ledger']));

            foreach (['ppc_account' => array_sum($cost), 'landing_page' => $cost['1']] as $by => $spend) {
                self::assertEqualsWithDelta($spend, $ltv->breakdown($this->window() + ['by' => $by])['data'][0]['spend'], 1e-5, $by);
            }
            self::assertArrayNotHasKey('spend_ledger', $ltv->breakdown($this->window() + ['by' => 'product']), 'products have no spend');
        }
    }

    /** The spend ledger's cost beside revenue in another currency: the spend and CAC stand, LTV:CAC is not known. */
    public function testLtvSpendStandsBesideRevenueInAnotherCurrency(): void
    {
        self::fixture("INSERT INTO 202_revenue_events (user_id, customer_id, event_type, amount, currency, occurred_at, source, created_at)
            SELECT 1, customer_id, 'purchase', 8, 'EUR', {$this->hour}, 'api', {$this->hour} FROM 202_customers WHERE primary_ref = 'customer5'");
        $this->bill();
        $answer = (new LtvController(self::$db, 1))->breakdown($this->window() + ['by' => 'campaign']);

        self::assertSame(self::BILLED, self::costs(array_column($answer['data'], 'spend', 'id')));
        $rows = array_column($answer['data'], null, 'id');
        self::assertEqualsWithDelta(100 / self::BILLED['1'], $rows[1]['ltv_cac'], 1e-3);
        self::assertArrayNotHasKey('other_currencies', $rows[1]);
        self::assertSame([32.0, null], [$rows[2]['total_revenue'], $rows[2]['ltv_cac']]);
        self::assertEqualsWithDelta(self::BILLED['2'] / 2, $rows[2]['cac'], 1e-4);
        self::assertSame([['EUR', 8.0]], array_map(static fn (array $o): array => [$o['currency'], $o['total_revenue']], $rows[2]['other_currencies']));
        self::assertSame($rows[2]['currency'], $answer['spend_ledger']['currency']);
    }
}
