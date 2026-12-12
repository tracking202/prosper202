<?php

declare(strict_types=1);

namespace Tests\Bids;

use Api\V3\Controllers\BidsController;
use Api\V3\Controllers\ConversionsController;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\ValidationException;
use Api\V3\Support\BidReport;
use PHPUnit\Framework\TestCase;
use Prosper202\Bids\BidEngine;
use Prosper202\Bids\CampaignEconomics;
use Prosper202\Bids\Evidence;
use Prosper202\Conversion\Ledger\MysqlConversionLedger;
use Prosper202\Database\Connection;
use Prosper202\Database\SchemaInstaller;
use Prosper202\DataEngine\ClickRollupSql;
use Prosper202\Ltv\MysqlCustomerRepository;
use Prosper202\Ltv\MysqlSubscriptionRepository;

/**
 * A campaign's economics and target bids against a real server: the
 * economics are stored and read for the owner's live campaign only, PATCH
 * changes what it names and null clears a figure, and the bids take each
 * figure from the request, the saved economics, the campaign's own traffic
 * and customers, or a default, in that order, and say which.
 *
 * Skips unless a scratch database is configured (P202_TEST_DB_HOST,
 * P202_TEST_DB_PORT, P202_TEST_DB_USER, P202_TEST_DB_PASS, P202_TEST_DB_NAME);
 * it installs the schema there and writes users 6401 and 6402's rows.
 *
 * @group integration
 */
final class BidReportIntegrationTest extends TestCase
{
    private const USER = 6401;
    private const OTHER = 6402;
    private const CLICK_BASE = 64010000;

    private static ?\mysqli $db = null;
    private static int $sold = 7000;
    private static int $traffic = 0;
    private static int $quiet = 0;
    private static int $customersCampaign = 0;
    private static int $others = 0;
    private static int $deleted = 0;
    private static int $incomeOnly = 0;
    private static int $churnCampaign = 0;
    private static int $social = 0;

    public static function setUpBeforeClass(): void
    {
        $host = getenv('P202_TEST_DB_HOST');
        if ($host === false || $host === '') {
            return;
        }
        if (!function_exists('_mysqli_query')) {
            eval('function _mysqli_query($dbOrSql, $sql = null) '
                . '{ return $sql === null ? null : $dbOrSql->query($sql); }');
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
        self::q('DELETE FROM 202_campaign_economics WHERE user_id IN (' . self::USER . ', ' . self::OTHER . ')');
    }

    private static function cleanUp(): void
    {
        foreach ([self::USER, self::OTHER] as $u) {
            $tables = [
                '202_dataengine', '202_aff_campaigns', '202_campaign_economics', '202_clicks', '202_customers',
                '202_subscriptions', '202_ppc_networks', '202_clicks_spy', '202_conversion_logs', '202_users_pref',
            ];
            foreach ($tables as $table) {
                self::$db->query("DELETE FROM $table WHERE user_id = $u");
            }
        }
    }

    private static function q(string $sql): int
    {
        self::assertTrue(self::$db->query($sql), self::$db->error . ' in ' . $sql);

        return (int) self::$db->insert_id;
    }

    private static function campaign(int $user, string $name, float $payout, int $deleted = 0): int
    {
        return self::q("INSERT INTO 202_aff_campaigns SET user_id = $user, aff_network_id = 0,"
            . " aff_campaign_name = '$name', aff_campaign_url = 'https://bids.example', aff_campaign_payout = $payout,"
            . " aff_campaign_foreign_payout = 0, aff_campaign_time = 0, aff_campaign_deleted = $deleted");
    }

    private static function row(
        int $user,
        int $campaign,
        int $ppcNetwork,
        int $clicks,
        int $leads,
        string $income,
        string $cost
    ): void {
        static $click = self::CLICK_BASE;
        $click++;
        $at = time() - 3600;
        self::q("INSERT INTO 202_dataengine SET user_id = $user, click_id = $click, click_time = $at"
            . ", aff_campaign_id = $campaign, ppc_network_id = $ppcNetwork, country_id = 0,"
            . ' ppc_account_id = 0, landing_page_id = 0, keyword_id = 0, ip_id = 0, click_referer_site_url_id = 0,'
            . " device_id = 0, click_filtered = 0, click_bot = 0, click_lead = $leads, payout = 0,"
            . " clicks = $clicks, click_out = $clicks, leads = $leads, income = $income, cost = $cost");
        if ($leads > 0 && (float) $income !== 0.0) {
            self::q("INSERT INTO 202_conversion_logs SET user_id = $user, click_id = $click, campaign_id = $campaign,
                click_time = $at, conv_time = $at, click_payout = $income, time_difference = '',
                user_agent = '', pixel_type = 0, currency = 'USD', dedupe_key = 'bids:fixture:$click'");
        }
    }

    /**
     * The traffic campaign: two sources, 1,000 clicks, 20 leads, 1,000 of
     * income and 500 of cost, so 2% of clicks convert, a lead is worth 50
     * and a click costs 0.50. The quiet campaign has no traffic and no
     * payout. The customers campaign has 25 subscriptions of 40 a month
     * (5 cancelled in the last 90 days) and 25 customers who each ordered
     * twice over a year. The income-only campaign has 250 of income from
     * 100 clicks and no leads. The churn campaign has 20 subscriptions active
     * and 4 past due, all 200 days old, and none cancelled.
     */
    private static function seed(): void
    {
        $u = self::USER;
        self::q("INSERT INTO 202_users_pref SET user_id = $u, user_account_currency = 'USD'");
        self::$traffic = self::campaign($u, 'bids traffic', 30);
        self::$quiet = self::campaign($u, 'bids quiet', 0);
        self::$customersCampaign = self::campaign($u, 'bids customers', 10);
        self::$others = self::campaign(self::OTHER, 'bids not yours', 30);
        self::$deleted = self::campaign($u, 'bids deleted', 30, 1);
        self::$incomeOnly = self::campaign($u, 'bids income only', 30);
        self::$churnCampaign = self::campaign($u, 'bids churn', 10);
        $network = "INSERT INTO 202_ppc_networks SET user_id = $u, ppc_network_time = 0, ppc_network_name = ";
        $search = self::q($network . "'bids search'");
        $social = self::$social = self::q($network . "'bids social'");
        self::row($u, self::$traffic, $search, 600, 18, '900.00000', '420.00000');
        self::row($u, self::$traffic, $social, 400, 2, '100.00000', '80.00000');
        self::row(self::OTHER, self::$others, 0, 1000, 500, '99999.00000', '1.00000');
        self::row($u, self::$incomeOnly, 0, 100, 0, '250.00000', '10.00000');

        $now = time();
        $year = 31557600;
        for ($n = 1; $n <= 25; $n++) {
            $click = self::CLICK_BASE + 5000 + $n;
            self::q("INSERT INTO 202_clicks SET click_id = $click, user_id = $u,"
                . ' aff_campaign_id = ' . self::$customersCampaign
                . ', ppc_account_id = 0, click_cpc = 0, click_time = ' . ($now - $year));
            $customer = self::q("INSERT INTO 202_customers SET user_id = $u, primary_ref = 'bids-$n',"
                . ' first_seen_time = ' . ($now - $year)
                . ", last_activity_time = $now, first_click_id = $click, order_count = 2,"
                . " created_at = $now, updated_at = $now");
            $status = $n <= 5 ? 'canceled' : 'active';
            self::q("INSERT INTO 202_subscriptions SET user_id = $u, customer_id = $customer,"
                . " external_sub_id = 'bids-sub-$n',"
                . " amount = 40, currency = 'USD', status = '$status', mrr = 40, started_at = " . ($now - $year)
                . ", current_period_start = $now, current_period_end = $now, canceled_at = "
                . ($status === 'canceled' ? $now - 86400 : 'NULL') . ", created_at = $now, updated_at = $now");
        }
        for ($n = 1; $n <= 24; $n++) {
            $click = self::CLICK_BASE + 6000 + $n;
            $since = $now - 200 * 86400;
            self::q("INSERT INTO 202_clicks SET click_id = $click, user_id = $u,"
                . ' aff_campaign_id = ' . self::$churnCampaign
                . ", ppc_account_id = 0, click_cpc = 0, click_time = $since");
            $customer = self::q("INSERT INTO 202_customers SET user_id = $u, primary_ref = 'bids-churn-$n',"
                . " first_seen_time = $since, last_activity_time = $now, first_click_id = $click, order_count = 1,"
                . " created_at = $now, updated_at = $now");
            $status = $n <= 4 ? 'past_due' : 'active';
            self::q("INSERT INTO 202_subscriptions SET user_id = $u, customer_id = $customer,"
                . " external_sub_id = 'bids-churn-$n', amount = 30, currency = 'USD', status = '$status', mrr = 30,"
                . " started_at = $since, current_period_start = $now, current_period_end = $now, canceled_at = NULL,"
                . " created_at = $now, updated_at = $now");
        }
    }

    private function store(): CampaignEconomics
    {
        return new CampaignEconomics(new Connection(self::$db));
    }

    /** @return array<string, mixed> */
    private function bids(array $params): array
    {
        return (new BidReport(self::$db, self::USER))->read($params + ['period' => 'alltime'])['data'];
    }

    public function testEconomicsAreStoredForTheOwnersLiveCampaignOnly(): void
    {
        $figures = array_replace(CampaignEconomics::none(), [
            'model' => 'orders', 'order_value' => 80.0,
            'platforms' => [['name' => 'Search', 'ctr_pct' => 4.5, 'converts_pct' => 100.0]],
        ]);
        $store = $this->store();

        self::assertTrue($store->save(self::USER, self::$traffic, $figures));
        self::assertSame($figures, $store->load(self::USER, self::$traffic));
        self::assertIsInt($store->updatedAt(self::USER, self::$traffic));

        self::assertFalse($store->save(self::USER, self::$others, $figures), 'another account\'s campaign');
        self::assertFalse($store->save(self::USER, self::$deleted, $figures), 'a deleted campaign');
        self::assertNull(
            $store->load(self::OTHER, self::$traffic),
            'the owner\'s figures read as none for another account'
        );
        $count = self::$db->query('SELECT COUNT(*) AS n FROM 202_campaign_economics WHERE aff_campaign_id IN ('
            . self::$others . ', ' . self::$deleted . ')');
        self::assertNotFalse($count);
        self::assertSame(0, (int) $count->fetch_assoc()['n']);

        self::assertTrue($store->save(self::USER, self::$traffic, CampaignEconomics::none()));
        self::assertNull($store->load(self::USER, self::$traffic), 'nothing given removes the row');
    }

    public function testPatchChangesWhatItNamesAndNullClears(): void
    {
        $c = new BidsController(self::$db, self::USER);
        $first = $c->updateEconomics(self::$traffic, ['order_value' => 60, 'gross_margin_pct' => 70.5])['data'];
        self::assertSame(60.0, $first['order_value']);
        self::assertSame(70.5, $first['gross_margin_pct']);
        self::assertNull($first['model']);

        $second = $c->updateEconomics(self::$traffic, ['order_value' => null, 'horizon_months' => 24])['data'];
        self::assertNull($second['order_value'], 'null clears the figure');
        self::assertSame(70.5, $second['gross_margin_pct'], 'a figure not named is kept');
        self::assertSame(24, $second['horizon_months']);
        self::assertSame($second, $c->economics(self::$traffic)['data']);

        $refused = [
            ['order_value' => '60'], ['gross_margin_pct' => 0], ['horizon_months' => 61], ['margin' => 5],
            ['platforms' => [['name' => 'X']]],
        ];
        foreach ($refused as $bad) {
            try {
                $c->updateEconomics(self::$traffic, $bad);
                self::fail('accepted ' . json_encode($bad));
            } catch (ValidationException $refused) {
                self::assertNotSame([], $refused->getFieldErrors(), json_encode($bad));
            }
        }
        self::assertSame($second, $c->economics(self::$traffic)['data'], 'a refused body changes nothing');

        $this->expectException(NotFoundException::class);
        $c->updateEconomics(self::$others, ['order_value' => 5]);
    }

    public function testAFigureFinerThanTheColumnKeepsIsRefusedAndTheRowStillReads(): void
    {
        $c = new BidsController(self::$db, self::USER);
        $kept = $c->updateEconomics(self::$traffic, ['order_value' => 60, 'monthly_churn_pct' => 5])['data'];

        $finer = [
            ['order_value' => 0.000001], ['monthly_churn_pct' => 99.999999], ['gross_margin_pct' => 0.000004],
            ['order_value' => 12.3456789],
        ];
        foreach ($finer as $bad) {
            $field = (string) array_key_first($bad);
            try {
                $c->updateEconomics(self::$traffic, $bad);
                self::fail('accepted ' . json_encode($bad));
            } catch (ValidationException $refused) {
                self::assertSame(422, $refused->getCode(), json_encode($bad));
                self::assertStringContainsString(
                    'at most 5 decimal places',
                    $refused->getFieldErrors()[$field] ?? '',
                    json_encode($bad)
                );
            }
            self::assertSame($kept, $c->economics(self::$traffic)['data'], 'the row still reads, unchanged');
            self::assertArrayHasKey('result', $this->bids(['aff_campaign_id' => (string) self::$traffic]));
        }

        $errors = [];
        CampaignEconomics::fromForm(['order_value' => '0.000001', 'monthly_churn_pct' => '99.999999'], $errors);
        self::assertStringContainsString('at most 5 decimal places', $errors['order_value'] ?? '', 'the page');
        self::assertStringContainsString('at most 5 decimal places', $errors['monthly_churn_pct'] ?? '', 'the page');

        try {
            $this->bids(['aff_campaign_id' => (string) self::$traffic, 'order_value' => '1.123456789']);
            self::fail('accepted an override of 9 decimal places');
        } catch (ValidationException $refused) {
            self::assertStringContainsString('at most 5 decimal places', $refused->getFieldErrors()['order_value']);
        }
        self::assertSame(1.5, $c->updateEconomics(self::$traffic, ['order_value' => 1.5])['data']['order_value']);
        $finest = $c->updateEconomics(self::$traffic, ['monthly_churn_pct' => 99.99999])['data'];
        self::assertSame(99.99999, $finest['monthly_churn_pct']);
        self::assertSame($finest, $c->economics(self::$traffic)['data']);
    }

    public function testAChangeWaitsForOneAlreadyUnderWayAndKeepsIt(): void
    {
        $env = static fn (string $name, string $default): string => (string) (getenv($name) ?: $default);
        $connect = static fn (): \mysqli => mysqli_connect(
            $env('P202_TEST_DB_HOST', '127.0.0.1'),
            $env('P202_TEST_DB_USER', 'root'),
            $env('P202_TEST_DB_PASS', ''),
            $env('P202_TEST_DB_NAME', 'prosper202'),
            (int) $env('P202_TEST_DB_PORT', '3306')
        );
        $quiet = self::$quiet;
        $this->store()->save(self::USER, $quiet, array_replace(CampaignEconomics::none(), ['order_value' => 10.0]));

        $other = $connect();
        $other->begin_transaction();
        $other->query("SELECT aff_campaign_id FROM 202_aff_campaigns WHERE aff_campaign_id = $quiet FOR UPDATE");
        $other->query("UPDATE 202_campaign_economics SET econ_gross_margin_pct = 40 WHERE aff_campaign_id = $quiet");

        $child = proc_open(
            [PHP_BINARY, '-r', sprintf(
                'require %s; $db = mysqli_connect(getenv("P202_TEST_DB_HOST"),'
                . ' getenv("P202_TEST_DB_USER") ?: "root", getenv("P202_TEST_DB_PASS") ?: "",'
                . ' getenv("P202_TEST_DB_NAME") ?: "prosper202", (int) (getenv("P202_TEST_DB_PORT") ?: 3306)); '
                . '$r = (new Prosper202\Bids\CampaignEconomics(new Prosper202\Database\Connection($db)))'
                . '->update(%d, %d, ["horizon_months" => 6]); echo $r === null ? "none" : "done";',
                var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true),
                self::USER,
                $quiet
            )],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        self::assertIsResource($child);
        $waiting = false;
        for ($i = 0; $i < 100 && !$waiting; $i++) {
            usleep(50000);
            $held = self::$db->query(
                "SELECT COUNT(*) AS n FROM information_schema.PROCESSLIST
                  WHERE ID <> CONNECTION_ID() AND COMMAND IN ('Query', 'Execute')
                    AND (INFO LIKE '%202_aff_campaigns%' OR INFO LIKE '%202_campaign_economics%')"
            );
            self::assertNotFalse($held);
            $waiting = (int) $held->fetch_assoc()['n'] > 0;
        }
        $other->commit();
        $other->close();
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        proc_close($child);
        self::assertTrue($waiting, 'the change did not wait for the one under way: ' . $out);
        self::assertSame('done', $out);

        $kept = $this->store()->load(self::USER, $quiet);
        self::assertSame(
            array_replace(
                CampaignEconomics::none(),
                ['order_value' => 10.0, 'horizon_months' => 6, 'gross_margin_pct' => 40.0]
            ),
            $kept,
            'the change kept the one it waited for'
        );
        self::assertNull($this->store()->update(self::OTHER, $quiet, ['horizon_months' => 7]), 'another account');
        $this->store()->save(self::USER, $quiet, CampaignEconomics::none());
    }

    public function testBidsMeasureTheCampaignAndSayWhereEachFigureCameFrom(): void
    {
        $d = $this->bids(['aff_campaign_id' => (string) self::$traffic]);

        // 20 leads in 1,000 clicks and no other campaign with sales to lean
        // on: Jeffreys' prior, and the rate taken at its 20th percentile.
        $rate = Evidence::conversionRate(20, 1000, null, null)['lower'];
        self::assertSame([], $d['problems']);
        self::assertSame(['value' => round($rate * 100, 6), 'source' => 'measured'], $d['inputs']['conv_rate_pct']);
        self::assertEqualsWithDelta(1.665, $rate * 100, 0.001, 'under the 2% measured');
        self::assertSame(2.0, $d['measured']['conv_rate_pct']);
        self::assertSame('none', $d['measured']['conversion_rate']['prior_basis']);
        self::assertSame(['value' => 50.0, 'source' => 'measured'], $d['inputs']['order_value']);
        self::assertSame(['value' => 0.0, 'source' => 'default'], $d['inputs']['refund_rate_pct'], 'no refund to apply');
        self::assertSame(['value' => 'orders', 'source' => 'default'], $d['inputs']['model']);
        self::assertSame('default', $d['inputs']['gross_margin_pct']['source']);
        self::assertSame('none', $d['platforms_source'], 'no platform CTR is assumed');
        self::assertSame([], $d['platforms']);
        self::assertSame(0.5, $d['current']['cpc']);
        self::assertSame('measured', $d['current']['source']);
        self::assertNotSame([], $d['assumptions']);
        self::assertSame(10.0, $d['result']['discount_rate_pct']);
        self::assertSame(12.0, $d['result']['repeat_half_life_months']);

        $engine = BidEngine::analyze([
            'model' => 'orders', 'price' => 50.0, 'churn' => 0.05, 'repeat' => 0.0, 'horizon' => 12,
            'margin' => 1.0, 'fees' => 0.0, 'refunds' => 0.0, 'fixed' => 0.0, 'cr' => round($rate, 8),
            'close' => 1.0, 'keep' => 0.3, 'current' => 0.5, 'platforms' => [], 'discount' => 0.1, 'halfLife' => 12.0,
        ]);
        self::assertEqualsWithDelta($engine['tgtCpc'], $d['result']['target_cpc'], 1e-6);
        self::assertEqualsWithDelta(50 * $rate * 0.7, $d['result']['target_cpc'], 1e-6, '50 × rate × 70%');
        self::assertEqualsWithDelta(50 * $rate, $d['result']['max_cpc'], 1e-6);
        self::assertSame('under_target', $d['current']['verdict'], '20 leads are enough to say');

        $sources = array_column($d['traffic_sources'], null, 'name');
        self::assertSame(['bids search', 'bids social'], array_keys($sources));
        $campaignMean = Evidence::conversionRate(20, 1000, null, null)['mean'];
        $search = Evidence::conversionRate(18, 600, $campaignMean, null)['lower'];
        self::assertEqualsWithDelta(
            35 * $search,
            $sources['bids search']['target_cpc'],
            1e-6,
            'its own 3%, shrunk toward the campaign\'s 2%, at a 35 target per customer'
        );
        self::assertLessThan(0.03, $search);
        self::assertGreaterThan(0.02, $search);
        self::assertEqualsWithDelta(0.7, $sources['bids search']['avg_cpc'], 1e-6);
        self::assertSame('under_target', $sources['bids search']['verdict']);
        self::assertSame(
            'too_few_sales',
            $sources['bids social']['verdict'],
            '2 sales in 400 clicks say too little to call 0.20 a click over or under its target'
        );
    }

    public function testPlatformAndSourceBidsCapTheConversionRateBeforeTheCloseRate(): void
    {
        $campaign = self::campaign(self::USER, 'bids high conversion', 0);
        $network = self::q('INSERT INTO 202_ppc_networks SET user_id = ' . self::USER
            . ", ppc_network_time = 0, ppc_network_name = 'bids repeat leads'");
        self::row(self::USER, $campaign, $network, 100, 150, '15000.00000', '500.00000');
        $this->store()->save(self::USER, $campaign, array_replace(CampaignEconomics::none(), [
            'order_value' => 100.0,
            'conv_rate_pct' => 80.0,
            'close_rate_pct' => 50.0,
            'platforms' => [['name' => 'Search', 'ctr_pct' => 6.0, 'converts_pct' => 200.0]],
        ]));

        try {
            $data = $this->bids(['aff_campaign_id' => (string) $campaign]);

            self::assertSame([], $data['problems']);
            self::assertSame(40.0, $data['result']['max_cpc']);
            self::assertSame(50.0, $data['platforms'][0]['max_cpc']);
            self::assertSame(35.0, $data['platforms'][0]['target_cpc']);
            self::assertSame(3000.0, $data['platforms'][0]['max_cpm']);
            self::assertSame(100, $data['traffic_sources'][0]['leads'], 'no more leads than clicks');
            self::assertSame(100.0, $data['traffic_sources'][0]['conv_rate_pct']);
            // 100 of 100 clicks, shrunk toward the 80% given and taken at its
            // 20th percentile: under 100% before the close rate halves it.
            $used = Evidence::conversionRate(100, 100, 0.8, Evidence::priorClicks([[100, 100]]))['lower'];
            self::assertEqualsWithDelta(round($used * 100, 6), $data['traffic_sources'][0]['conv_rate_used_pct'], 1e-6);
            self::assertEqualsWithDelta(100 * $used * 0.5, $data['traffic_sources'][0]['max_cpc'], 1e-5);
            self::assertEqualsWithDelta(70 * $used * 0.5, $data['traffic_sources'][0]['target_cpc'], 1e-5);
            self::assertLessThan(50.0, $data['traffic_sources'][0]['max_cpc']);
        } finally {
            // The other tests' conversion rates lean on the account's campaigns:
            // this one's 150 leads on 100 clicks is not to be among them.
            self::q('DELETE FROM 202_dataengine WHERE user_id = ' . self::USER . " AND aff_campaign_id = $campaign");
        }
    }

    public function testUnderTenSalesTheCPCIsNotJudged(): void
    {
        // The campaign's social traffic alone: 2 leads in 400 clicks.
        $d = $this->bids(['aff_campaign_id' => (string) self::$traffic, 'ppc_network_id' => (string) self::$social]);

        self::assertSame(2, $d['measured']['leads']);
        self::assertSame(
            ['value' => round(Evidence::conversionRate(2, 400, null, null)['lower'] * 100, 6), 'source' => 'measured'],
            $d['inputs']['conv_rate_pct']
        );
        self::assertSame('too_few_sales', $d['current']['verdict'], 'its 0.20 a click is neither under nor over');
        self::assertNotNull($d['result'], 'the bids are still given');
        self::assertNotSame([], array_filter(
            $d['assumptions'],
            static fn (string $a): bool => str_starts_with($a, 'Fewer than 10 leads')
        ));

        $given = $this->bids([
            'aff_campaign_id' => (string) self::$traffic, 'ppc_network_id' => (string) self::$social,
            'conv_rate_pct' => '0.5',
        ]);
        self::assertNotSame('too_few_sales', $given['current']['verdict'], 'a rate given is the owner\'s evidence');
    }

    public function testSavedFiguresBeatMeasuredAndARequestBeatsSaved(): void
    {
        $this->store()->save(
            self::USER,
            self::$traffic,
            array_replace(CampaignEconomics::none(), ['order_value' => 100.0, 'keep_profit_pct' => 50.0])
        );

        $saved = $this->bids(['aff_campaign_id' => (string) self::$traffic]);
        self::assertSame(['value' => 100.0, 'source' => 'saved'], $saved['inputs']['order_value']);
        self::assertSame(['value' => 50.0, 'source' => 'saved'], $saved['inputs']['keep_profit_pct']);
        self::assertSame('measured', $saved['inputs']['conv_rate_pct']['source']);
        self::assertEqualsWithDelta(
            100 * Evidence::conversionRate(20, 1000, null, null)['lower'] * 0.5,
            $saved['result']['target_cpc'],
            1e-6,
            '100 × the rate × 50%'
        );

        $asked = $this->bids([
            'aff_campaign_id' => (string) self::$traffic, 'order_value' => '200', 'current_cpc' => '3',
        ]);
        self::assertSame(['value' => 200.0, 'source' => 'override'], $asked['inputs']['order_value']);
        self::assertSame('saved', $asked['inputs']['keep_profit_pct']['source']);
        self::assertSame(
            ['cpc' => 3.0, 'source' => 'override'],
            array_intersect_key($asked['current'], ['cpc' => 0, 'source' => 0])
        );

        $tried = (new BidReport(self::$db, self::USER))->forCampaign(
            self::$traffic,
            ['period' => 'alltime'],
            ['gross_margin_pct' => 50.0],
            null,
            false
        )['data'];
        self::assertSame('measured', $tried['inputs']['order_value']['source'], 'a try without the saved figures');
        self::assertSame('default', $tried['inputs']['keep_profit_pct']['source']);
        self::assertSame('override', $tried['inputs']['gross_margin_pct']['source']);
    }

    public function testARefusedOverrideNamesItsParameter(): void
    {
        $refused = [
            'order_value' => '12abc', 'horizon_months' => '0', 'model' => 'yearly', 'current_cpc' => '-1',
            'margin' => '5',
        ];
        foreach ($refused as $param => $value) {
            try {
                $this->bids(['aff_campaign_id' => (string) self::$traffic, $param => $value]);
                self::fail("accepted $param=$value");
            } catch (ValidationException $refused) {
                self::assertArrayHasKey($param, $refused->getFieldErrors(), "$param=$value");
            }
        }
    }

    public function testNothingToWorkFromIsAProblemNotAZero(): void
    {
        $d = $this->bids(['aff_campaign_id' => (string) self::$quiet]);

        self::assertNull($d['result']);
        self::assertCount(2, $d['problems'], implode(' | ', $d['problems']));
        self::assertStringContainsString('give an order value', $d['problems'][0]);
        self::assertStringContainsString('give a conversion rate', $d['problems'][1]);
        self::assertNull($d['inputs']['order_value']['value']);
        self::assertNull($d['current']);
    }

    public function testCustomersGiveTheSubscriptionPriceAndChurn(): void
    {
        $d = $this->bids(['aff_campaign_id' => (string) self::$customersCampaign, 'conv_rate_pct' => '1']);

        self::assertSame(['value' => 'subscription', 'source' => 'measured'], $d['inputs']['model']);
        self::assertSame(['value' => 40.0, 'source' => 'measured'], $d['inputs']['order_value']);
        self::assertSame('measured', $d['inputs']['monthly_churn_pct']['source']);
        // 20 at risk all 90 days and 5 until yesterday: subscriber-months,
        // not a headcount, under the cancellations.
        $months = (20 * 90 + 5 * 89) * 86400 / 2629800;
        self::assertEqualsWithDelta($months, $d['measured']['subscriber_months_90d'], 0.01);
        self::assertEqualsWithDelta(
            (1 - exp(-5 / $months)) * 100,
            $d['measured']['monthly_churn_pct'],
            0.01,
            'the observed hazard'
        );
        // The other campaign's 24 subscriptions (82 subscriber-months, none
        // cancelled) are the prior's mean.
        $others = 24 * 90 * 86400 / 2629800;
        $prior = Evidence::churn(0, $others, 0.05)['mean'];
        self::assertSame('account', $d['measured']['churn']['prior_basis']);
        self::assertEqualsWithDelta(
            Evidence::churn(5, $months, $prior)['upper'] * 100,
            $d['inputs']['monthly_churn_pct']['value'],
            0.01
        );
        self::assertSame(25, $d['measured']['customers']);
        self::assertEqualsWithDelta(1.0, (float) $d['measured']['repeat_orders_per_year'], 0.05);
    }

    public function testScheduledCancellationKeepsPriceAndExposureUntilItTakesEffect(): void
    {
        $userId = self::USER;
        $at = time() + 3600;
        $params = ['aff_campaign_id' => (string) self::$customersCampaign, 'conv_rate_pct' => '1', 'horizon_months' => '2'];
        $read = static fn (int $now): array => (new BidReport(self::$db, $userId, $now))->read($params)['data'];
        $conn = new Connection(self::$db);
        $subscriptions = new MysqlSubscriptionRepository($conn, new MysqlCustomerRepository($conn));
        $sub = self::$db->query("SELECT s.subscription_id, s.updated_at AS subscription_updated, s.started_at, c.customer_id,
                c.mrr, c.active_subscription_count, c.updated_at
            FROM 202_subscriptions s JOIN 202_customers c ON c.user_id = s.user_id AND c.customer_id = s.customer_id
            WHERE s.user_id = $userId AND s.external_sub_id = 'bids-sub-25'")->fetch_assoc();
        $id = (int) $sub['subscription_id'];

        try {
            self::$db->query("UPDATE 202_subscriptions SET amount = 180, mrr = 180 WHERE subscription_id = $id");
            $control = $read($at - 1);
            $subscriptions->recordEvent($userId, 'bids-sub-25', 'cancel', ['occurred_at' => $at]);
            $before = $read($at - 1);
            $boundary = $read($at);
            self::assertSame($control['measured'], $before['measured']);
            self::assertSame($control['result'], $before['result']);
            self::assertSame(20, $before['measured']['subscriptions_active']);
            self::assertSame(5, $before['measured']['subscriptions_canceled_90d']);
            self::assertSame(['value' => 47.0, 'source' => 'measured'], $before['inputs']['order_value']);
            self::assertSame(47.0, $before['result']['first_sale_revenue']);
            // The second month: survived at the measured churn, discounted a month at 10% a year.
            $second = static fn (array $d): float => (1 - $d['inputs']['monthly_churn_pct']['value'] / 100)
                * 1.1 ** (-1 / 12);
            self::assertEqualsWithDelta(47 * (1 + $second($before)), $before['result']['lifetime_revenue'], 0.0001);
            self::assertSame(19, $boundary['measured']['subscriptions_active']);
            self::assertSame(6, $boundary['measured']['subscriptions_canceled_90d']);
            self::assertSame(['value' => 10.0, 'source' => 'payout'], $boundary['inputs']['order_value']);
            self::assertSame(10.0, $boundary['result']['first_sale_revenue']);
            self::assertEqualsWithDelta(10 * (1 + $second($boundary)), $boundary['result']['lifetime_revenue'], 0.0001);
            self::assertGreaterThan(
                $before['measured']['monthly_churn_pct'],
                $boundary['measured']['monthly_churn_pct'],
                'the cancellation counts once it takes effect'
            );
            $after = $read($at + 1);
            // Exposure runs to the observation, so a second later differs only in the last places.
            foreach (['subscriptions_active', 'subscriptions_canceled_90d', 'monthly_price', 'monthly_churn_pct'] as $metric) {
                self::assertEqualsWithDelta($boundary['measured'][$metric], $after['measured'][$metric], 1e-4);
            }
            self::assertEqualsWithDelta($boundary['result'], $after['result'], 1e-4);

            self::$db->query("UPDATE 202_subscriptions SET status = 'paused', canceled_at = NULL,
                status_before_cancel = NULL WHERE subscription_id = $id");
            $paused = $read($at - 1);
            self::assertSame(19, $paused['measured']['subscriptions_active']);
            self::assertSame(5, $paused['measured']['subscriptions_canceled_90d']);
            $subscriptions->recordEvent($userId, 'bids-sub-25', 'cancel', ['occurred_at' => $at]);
            foreach ([$at - 1, $at, $at + 1] as $observation) {
                $canceled = $read($observation);
                foreach (['subscriptions_active', 'subscriptions_canceled_90d', 'monthly_churn_pct'] as $metric) {
                    self::assertEqualsWithDelta($paused['measured'][$metric], $canceled['measured'][$metric], 1e-4, $metric);
                }
                self::assertSame($paused['inputs']['model'], $canceled['inputs']['model']);
                self::assertEqualsWithDelta($paused['result'], $canceled['result'], 1e-4);
            }

            $startsLater = $at + 60;
            self::$db->query("UPDATE 202_subscriptions SET status = 'active', started_at = $startsLater,
                canceled_at = NULL, status_before_cancel = NULL WHERE subscription_id = $id");
            $subscriptions->recordEvent($userId, 'bids-sub-25', 'cancel', ['occurred_at' => $at]);
            foreach ([$at - 1, $at, $startsLater - 1, $startsLater, $startsLater + 1] as $observation) {
                $booking = $read($observation);
                self::assertSame(19, $booking['measured']['subscriptions_active']);
                self::assertSame(5, $booking['measured']['subscriptions_canceled_90d']);
                self::assertEqualsWithDelta($paused['result'], $booking['result'], 1e-4);
            }
        } finally {
            self::$db->query("UPDATE 202_subscriptions SET amount = 40, mrr = 40, status = 'active',
                canceled_at = NULL, status_before_cancel = NULL, started_at = " . (int) $sub['started_at']
                . ', updated_at = ' . (int) $sub['subscription_updated']
                . " WHERE subscription_id = $id");
            self::$db->query('UPDATE 202_customers SET mrr = ' . (float) $sub['mrr']
                . ', active_subscription_count = ' . (int) $sub['active_subscription_count']
                . ', updated_at = ' . (int) $sub['updated_at'] . ' WHERE customer_id = ' . (int) $sub['customer_id']);
        }
    }

    public function testFreeSubscriptionsDoNotCountTowardThePaidEvidenceThreshold(): void
    {
        $now = time();
        $oldCancellation = $now - 91 * 86400;
        $userId = self::USER;
        $params = ['aff_campaign_id' => (string) self::$customersCampaign, 'conv_rate_pct' => '1'];
        $read = static fn (): array => (new BidReport(self::$db, $userId, $now))->read($params)['data'];

        self::$db->begin_transaction();
        try {
            $control = $read();
            self::assertSame(['value' => 'subscription', 'source' => 'measured'], $control['inputs']['model']);
            self::assertSame(['value' => 40.0, 'source' => 'measured'], $control['inputs']['order_value']);

            self::$db->query("UPDATE 202_subscriptions SET amount = 0, mrr = 0
                WHERE user_id = $userId AND external_sub_id = 'bids-sub-25'");
            $free = $read();
            self::assertSame(19, $free['measured']['subscriptions_active']);
            self::assertSame(40.0, $free['measured']['monthly_price']);
            self::assertSame(['value' => 'subscription', 'source' => 'measured'], $free['inputs']['model']);
            self::assertSame(['value' => 10.0, 'source' => 'payout'], $free['inputs']['order_value']);

            self::$db->query("UPDATE 202_subscriptions SET canceled_at = $oldCancellation
                WHERE user_id = $userId AND status = 'canceled'");
            $insufficient = $read();
            self::assertSame(['value' => 'orders', 'source' => 'default'], $insufficient['inputs']['model']);
            self::assertSame(['value' => 10.0, 'source' => 'payout'], $insufficient['inputs']['order_value']);
        } finally {
            self::$db->rollback();
        }
    }

    public function testFutureStartsAreExcludedFromSubscriptionMeasurements(): void
    {
        $now = time();
        $tomorrow = $now + 86400;
        $userId = self::USER;
        $params = ['aff_campaign_id' => (string) self::$customersCampaign, 'conv_rate_pct' => '1'];

        self::$db->begin_transaction();
        try {
            self::$db->query("UPDATE 202_subscriptions SET started_at = $tomorrow, mrr = 60
                WHERE user_id = $userId AND external_sub_id = 'bids-sub-25'");
            self::assertSame(1, self::$db->affected_rows);

            $current = (new BidReport(self::$db, $userId, $now))->read($params)['data']['measured'];
            self::assertSame(19, $current['subscriptions_active']);
            self::assertSame(5, $current['subscriptions_canceled_90d']);
            // Five cancellations over the months at risk, as a month's chance of cancelling.
            self::assertEqualsWithDelta(
                (1 - exp(-5 / $current['subscriber_months_90d'])) * 100,
                $current['monthly_churn_pct'],
                0.001
            );
            self::assertSame(40.0, $current['monthly_price']);

            $next = (new BidReport(self::$db, $userId, $tomorrow))->read($params)['data']['measured'];
            self::assertSame(20, $next['subscriptions_active']);
            self::assertSame(5, $next['subscriptions_canceled_90d']);
            self::assertEqualsWithDelta(
                (1 - exp(-5 / $next['subscriber_months_90d'])) * 100,
                $next['monthly_churn_pct'],
                0.001
            );
            self::assertSame(41.0, $next['monthly_price']);
        } finally {
            self::$db->rollback();
        }
    }

    public function testNoCancellationIsNotNoChurnAndPastDueIsAtRisk(): void
    {
        $d = $this->bids(['aff_campaign_id' => (string) self::$churnCampaign, 'conv_rate_pct' => '1']);

        self::assertSame(['value' => 'subscription', 'source' => 'measured'], $d['inputs']['model']);
        self::assertSame(4, $d['measured']['subscriptions_past_due']);
        self::assertEqualsWithDelta(24 * 90 * 86400 / 2629800, $d['measured']['subscriber_months_90d'], 0.01);
        self::assertSame(0.0, $d['measured']['monthly_churn_pct'], 'none cancelled in 90 days');
        self::assertSame('measured', $d['inputs']['monthly_churn_pct']['source']);
        self::assertGreaterThan(2.0, $d['inputs']['monthly_churn_pct']['value'], 'not 0%');
        self::assertLessThan(15.0, $d['inputs']['monthly_churn_pct']['value']);
        self::assertSame(['value' => 30.0, 'source' => 'measured'], $d['inputs']['order_value']);
    }

    public function testAnOrdersModelIsNotPricedAtASubscriptionsPrice(): void
    {
        $d = $this->bids([
            'aff_campaign_id' => (string) self::$customersCampaign, 'model' => 'orders', 'conv_rate_pct' => '1',
        ]);

        self::assertSame(['value' => 'orders', 'source' => 'override'], $d['inputs']['model']);
        self::assertSame(['value' => 10.0, 'source' => 'payout'], $d['inputs']['order_value'], 'no income: the payout');
        self::assertSame(40.0, $d['measured']['monthly_price'], 'still shown');
    }

    public function testIncomeWithoutLeadsIsNoPayout(): void
    {
        $d = $this->bids(['aff_campaign_id' => (string) self::$incomeOnly, 'conv_rate_pct' => '1']);

        self::assertNull($d['result']);
        self::assertSame(['value' => null, 'source' => 'default'], $d['inputs']['order_value']);
        self::assertSame(
            ['The campaign has income but no leads in this window to divide it by: give an order value.'],
            $d['problems']
        );
    }

    /**
     * A campaign whose sales go through the ledger and the rollup as a
     * conversion's do: one click per sale, each sale's refunds (amounts
     * taken back) recorded as reversals of it, the click recomputed and
     * rolled up, and $idle more clicks that did not convert.
     *
     * @param list<list<string>> $sales each sale's amount, then its refunds
     * @param ?string $repeatPurchase optional second order per click, with a $10 reversal
     */
    private static function soldCampaign(
        string $name,
        array $sales,
        int $idle,
        ?string $repeatPurchase = null,
        bool $repeatOccurredFirst = false
    ): int {
        $u = self::USER;
        $campaign = self::campaign($u, $name, 30);
        $conn = new Connection(self::$db);
        $ledger = new MysqlConversionLedger($conn);
        $at = time() - 3600;
        if ($repeatPurchase !== null) {
            self::q("UPDATE 202_aff_campaigns SET payout_mode = 'accumulate' WHERE aff_campaign_id = $campaign");
        }
        foreach ($sales as $sale) {
            $click = self::CLICK_BASE + ++self::$sold;
            $columns = "click_id = $click, user_id = $u, aff_campaign_id = $campaign, landing_page_id = 0,"
                . " ppc_account_id = 0, click_cpc = 0.10000, click_payout = 0, click_lead = 0, click_time = $at";
            self::q("INSERT INTO 202_clicks SET $columns");
            self::q("INSERT INTO 202_clicks_spy SET $columns");
            $log = static fn (string $amount, string $more, ?int $occurredAt = null): int => self::q(
                "INSERT INTO 202_conversion_logs SET click_id = $click, user_id = $u, campaign_id = $campaign,"
                . " click_payout = $amount, click_time = $at, conv_time = " . ($occurredAt ?? $at + 60) . ", time_difference = '',"
                . " pixel_type = 0, user_agent = '', currency = 'USD', source = 'postback', dedupe_key = 'bids:" . $click . ':'
                . uniqid() . "', payable = 1, deleted = 0" . $more
            );
            $sold = $log(array_shift($sale), '');
            foreach ($sale as $refund) {
                $log('-' . $refund, ", reverses_conv_id = $sold");
            }
            if ($repeatPurchase !== null) {
                $repeat = $log($repeatPurchase, '', $repeatOccurredFirst ? $at + 30 : null);
                $log('-10.00000', ", reverses_conv_id = $repeat");
                $oneYearAgo = $at - 31557600;
                self::q("INSERT INTO 202_customers SET user_id = $u, primary_ref = 'bids-repeat-$click',
                    first_seen_time = $oneYearAgo, last_activity_time = $at, first_click_id = $click,
                    order_count = 2, created_at = $oneYearAgo, updated_at = $at");
            }
            $ledger->clickTransaction(
                $click,
                $u,
                static fn () => $ledger->recompute($click, $campaign, $u)
            );
            ClickRollupSql::rollUpClick($conn, $click);
        }
        self::row($u, $campaign, 0, $idle, 0, '0.00000', '0.00000');

        return $campaign;
    }

    public function testAccumulatedRepeatOrdersDoNotIncreaseTheMeasuredFirstPayment(): void
    {
        $campaign = self::soldCampaign('bids accumulated orders', array_fill(0, 25, ['50.00000']), 975, '80.00000');
        $read = $this->bids(['aff_campaign_id' => (string) $campaign]);
        self::assertSame(120.0, $read['measured']['income_per_lead']);
        self::assertSame(130.0, $read['measured']['income_per_lead_before_refunds']);
        self::assertSame(250.0, $read['measured']['refund_amount']);
        self::assertSame(['value' => 'orders', 'source' => 'default'], $read['inputs']['model']);
        self::assertSame(['value' => 50.0, 'source' => 'measured'], $read['inputs']['order_value']);
        self::assertSame(['value' => 0.0, 'source' => 'measured'], $read['inputs']['refund_rate_pct']);
        $repeat = $read['inputs']['repeat_orders_per_year'];
        self::assertSame('measured', $repeat['source']);
        self::assertEqualsWithDelta(1.0, $repeat['value'], 0.001);
        self::assertSame(50.0, $read['result']['first_sale_revenue']);
        // Months 1 to 11, the rate halving every 12 months and each month discounted at 10% a year.
        $months = 0.0;
        for ($m = 1; $m <= 11; $m++) {
            $months += 0.5 ** ($m / 12) * 1.1 ** (-$m / 12);
        }
        self::assertEqualsWithDelta(50 * (1 + $months / 12 * $repeat['value']), $read['result']['lifetime_revenue'], 0.0001);

        $small = self::soldCampaign('bids accumulated with refunds', array_fill(0, 10, ['50.00000', '20.00000']), 390, '80.00000');
        $smallParams = ['aff_campaign_id' => (string) $small];
        $net = $this->bids($smallParams);
        self::assertSame(['value' => 0.0, 'source' => 'default'], $net['inputs']['refund_rate_pct']);
        self::assertSame(['value' => 30.0, 'source' => 'measured'], $net['inputs']['order_value']);
        $overridden = $this->bids($smallParams + ['refund_rate_pct' => '10']);
        self::assertSame(['value' => 50.0, 'source' => 'measured'], $overridden['inputs']['order_value']);
        self::assertSame(45.0, $overridden['result']['first_sale_profit']);
    }

    public function testFirstPaymentAndRefundFollowOccurrenceWhenSalesArriveOutOfOrder(): void
    {
        $campaign = self::soldCampaign('bids out of order', array_fill(0, 20, ['50.00000']), 780, '80.00000', true);
        $d = $this->bids(['aff_campaign_id' => (string) $campaign]);
        self::assertSame(['value' => 80.0, 'source' => 'measured'], $d['inputs']['order_value']);
        self::assertSame(['value' => 12.5, 'source' => 'measured'], $d['inputs']['refund_rate_pct']);
        self::assertSame(70.0, $d['result']['first_sale_profit']);
    }

    public function testABackdatedAdjustmentReconcilesIncomeWithoutBecomingTheFirstPayment(): void
    {
        $user = self::USER;
        $campaign = self::campaign($user, 'bids backdated adjustment', 30);
        self::q("UPDATE 202_aff_campaigns SET payout_mode = 'accumulate' WHERE aff_campaign_id = $campaign");
        $click = self::CLICK_BASE + ++self::$sold;
        $at = time() - 3600;
        $columns = "click_id = $click, user_id = $user, aff_campaign_id = $campaign, landing_page_id = 0,"
            . " ppc_account_id = 0, click_cpc = 0.10000, click_payout = 0, click_lead = 0, click_time = $at";
        self::q("INSERT INTO 202_clicks SET $columns");
        self::q("INSERT INTO 202_clicks_spy SET $columns");
        $api = new ConversionsController(self::$db, $user);
        $record = static function (string $id, int $payout, int $when) use ($api, $click): void {
            $api->create([
                'click_id' => $click,
                'customer_ref' => "bids-adjustment-$click",
                'transaction_id' => "bids-adjustment-$click-$id",
                'conv_time' => $when,
                'payout' => $payout,
            ]);
        };
        $conn = new Connection(self::$db);
        $read = function () use ($conn, $click, $campaign): array {
            ClickRollupSql::rollUpClick($conn, $click);

            return $this->bids(['aff_campaign_id' => (string) $campaign]);
        };

        $record('sale', 50, $at + 60);
        $first = $read();
        self::assertSame(50.0, $first['inputs']['order_value']['value'], implode(' ', $first['problems']));

        $record('adjustment', -8, $at + 10);
        $adjusted = $read();
        self::assertSame(42.0, $adjusted['measured']['income']);
        self::assertSame(['value' => 50.0, 'source' => 'measured'], $adjusted['inputs']['order_value']);
        self::assertSame(50.0, $adjusted['result']['first_sale_revenue']);

        $record('earlier-sale', 80, $at + 30);
        $earlier = $read();
        self::assertSame(122.0, $earlier['measured']['income']);
        self::assertSame(['value' => 80.0, 'source' => 'measured'], $earlier['inputs']['order_value']);
    }

    public function testMixedOrUnknownRevenueCannotSetAnAccountCurrencyBid(): void
    {
        $u = self::USER;
        $campaign = self::$traffic;
        $params = ['aff_campaign_id' => (string) $campaign];
        $sources = self::$db->query("SELECT click_id, ppc_network_id FROM 202_dataengine
            WHERE user_id = $u AND aff_campaign_id = $campaign ORDER BY click_id")->fetch_all(MYSQLI_ASSOC);
        $foreignClick = (int) $sources[1]['click_id'];
        self::$db->begin_transaction();
        try {
            foreach (['EUR', ''] as $currency) {
                self::q("UPDATE 202_conversion_logs SET currency = '$currency' WHERE user_id = $u AND click_id = $foreignClick");
                $mixed = $this->bids($params);
                self::assertNull($mixed['result']);
                self::assertNull($mixed['measured']['income']);
                self::assertSame(20, $mixed['measured']['leads']);
                self::assertStringContainsString('account currency', $mixed['problems'][0]);
                $manual = $this->bids($params + ['order_value' => '42']);
                self::assertSame(42.0, $manual['result']['first_sale_revenue']);
            }
            $usdOnly = $this->bids($params + ['ppc_network_id' => (string) $sources[0]['ppc_network_id']]);
            self::assertSame(['value' => 50.0, 'source' => 'measured'], $usdOnly['inputs']['order_value']);
            self::assertSame(900.0, $usdOnly['measured']['income']);
        } finally {
            self::$db->rollback();
        }
    }

    public function testAnExplicitlyZeroFirstSaleDoesNotUseTheCampaignPayout(): void
    {
        $campaign = self::soldCampaign('bids explicitly free first sales', array_fill(0, 10, ['0.00000']), 90);
        $params = ['aff_campaign_id' => (string) $campaign];
        $conversionOnly = $this->bids($params);
        self::assertSame(10, $conversionOnly['measured']['conversions']);
        self::assertSame(['value' => 30.0, 'source' => 'payout'], $conversionOnly['inputs']['order_value']);
        $used = $conversionOnly['inputs']['conv_rate_pct'];
        self::assertSame('measured', $used['source']);
        self::assertEqualsWithDelta(30 * $used['value'] / 100, $conversionOnly['result']['max_cpc'], 1e-5);

        $user = self::USER;
        self::q("UPDATE 202_conversion_logs SET explicit_zero_payout = 1
            WHERE user_id = $user AND campaign_id = $campaign");

        foreach (['orders', 'subscription'] as $model) {
            $free = $this->bids($params + ['model' => $model]);
            self::assertSame(10, $free['measured']['conversions']);
            self::assertSame(['value' => 0.0, 'source' => 'measured'], $free['inputs']['order_value']);
            self::assertNull($free['result']);
            self::assertSame(['Enter a price or order value above zero.'], $free['problems']);
        }

        $this->store()->save(self::USER, $campaign, array_replace(CampaignEconomics::none(), ['order_value' => 35.0]));
        $saved = $this->bids($params);
        self::assertSame(['value' => 35.0, 'source' => 'saved'], $saved['inputs']['order_value']);
        self::assertSame(35.0, $saved['result']['first_sale_revenue']);

        $manual = $this->bids($params + ['order_value' => '42']);
        self::assertSame(['value' => 42.0, 'source' => 'override'], $manual['inputs']['order_value']);
        self::assertSame(42.0, $manual['result']['first_sale_revenue']);
    }

    public function testARefundOfAnArchivedSaleReducesItsCountedLegacyBaseline(): void
    {
        $campaign = self::soldCampaign('bids legacy baseline', [['50.00000']], 40);
        $u = self::USER;
        $row = self::$db->query("SELECT click_id, click_time FROM 202_conversion_logs
            WHERE campaign_id = $campaign AND user_id = $u")->fetch_assoc();
        $click = (int) $row['click_id'];
        $at = (int) $row['click_time'];
        self::q("UPDATE 202_conversion_logs SET source = 'legacy_baseline'
            WHERE click_id = $click AND user_id = $u");
        $columns = "user_id = $u, click_id = $click, campaign_id = $campaign, click_time = $at,
            time_difference = '', user_agent = '', pixel_type = 0, currency = 'USD', source = 'postback'";
        $archived = self::q("INSERT INTO 202_conversion_logs SET $columns, click_payout = 50,
            conv_time = $at, superseded_reason = 'pre_ledger', dedupe_key = 'bids:archived'");
        self::q("INSERT INTO 202_conversion_logs SET $columns, click_payout = -10,
            conv_time = $at + 120, reverses_conv_id = $archived, dedupe_key = 'bids:archived-refund'");
        self::q("UPDATE 202_dataengine SET income = 40 WHERE click_id = $click AND user_id = $u");

        $report = $this->bids(['aff_campaign_id' => (string) $campaign]);
        self::assertSame(['value' => 40.0, 'source' => 'measured'], $report['inputs']['order_value']);
        self::assertSame(40.0, $report['result']['first_sale_profit']);
        self::assertSame(10.0, $report['measured']['refund_amount']);
    }

    /**
     * 25 sales of 100 on 1,000 clicks: four refunded in full, one by half,
     * and one by half in two refunds (7 refunds of 25 sales, 500 of 2,500
     * taken back). A click's value is its sales net of their refunds, so
     * income is 2,000 and a customer is worth 80: the order value is 100
     * before refunds, and 20% of it is refunded, taken off once. Taking it
     * off the net 80 again (64) bid 20% low; a refund rate counted in
     * refunds per sale (28%) would make it 72.
     */
    public function testRefundsComeOffTheCustomersValueOnce(): void
    {
        $sales = array_fill(0, 25, ['100.00000']);
        for ($n = 0; $n < 4; $n++) {
            $sales[$n][] = '100.00000';
        }
        $sales[4][] = '50.00000';
        $sales[5] = ['100.00000', '20.00000', '30.00000'];
        $campaign = self::soldCampaign('bids refunds', $sales, 975);

        $rolled = self::$db->query('SELECT SUM(income), SUM(leads), SUM(clicks) FROM 202_dataengine'
            . " WHERE user_id = " . self::USER . " AND aff_campaign_id = $campaign")->fetch_row();
        self::assertEqualsWithDelta(2000.0, (float) $rolled[0], 1e-6, 'the rollup writes income net of refunds');
        self::assertSame(['25', '1000'], [$rolled[1], $rolled[2]], 'a refunded sale is still a lead');

        $d = $this->bids(['aff_campaign_id' => (string) $campaign]);
        self::assertSame([], $d['problems']);
        self::assertSame(['value' => 100.0, 'source' => 'measured'], $d['inputs']['order_value']);
        self::assertSame(['value' => 20.0, 'source' => 'measured'], $d['inputs']['refund_rate_pct']);
        self::assertSame(2.5, $d['measured']['conv_rate_pct']);
        $used = $d['inputs']['conv_rate_pct'];
        self::assertSame('measured', $used['source']);
        self::assertLessThan(2.5, $used['value'], 'the measured rate, read cautiously');
        self::assertEqualsWithDelta(80.0, $d['result']['max_cpa'], 1e-6, 'what a customer brought in: 2,000 / 25');
        self::assertEqualsWithDelta(56.0, $d['result']['target_cpa'], 1e-6);
        self::assertEqualsWithDelta(80 * $used['value'] / 100, $d['result']['max_cpc'], 1e-5);
        self::assertEqualsWithDelta(56 * $used['value'] / 100, $d['result']['target_cpc'], 1e-5);
        self::assertSame(80.0, $d['measured']['income_per_lead']);
        self::assertSame(100.0, $d['measured']['income_per_lead_before_refunds']);
        self::assertSame(7, $d['measured']['refunds']);
        self::assertSame(500.0, $d['measured']['refund_amount']);
        self::assertSame(20.0, $d['measured']['refund_rate_pct']);

        $rate = $this->bids(['aff_campaign_id' => (string) $campaign, 'refund_rate_pct' => '10']);
        self::assertSame(['value' => 100.0, 'source' => 'measured'], $rate['inputs']['order_value']);
        self::assertEqualsWithDelta(90.0, $rate['result']['max_cpa'], 1e-6, 'a rate given comes off the 100 once');
        $none = $this->bids(['aff_campaign_id' => (string) $campaign, 'refund_rate_pct' => '0']);
        self::assertEqualsWithDelta(100.0, $none['result']['max_cpa'], 1e-6, 'a rate of 0 given is applied too');

        $this->store()->save(
            self::USER,
            $campaign,
            array_replace(CampaignEconomics::none(), ['refund_rate_pct' => 25.0])
        );
        $saved = $this->bids(['aff_campaign_id' => (string) $campaign]);
        self::assertSame(['value' => 100.0, 'source' => 'measured'], $saved['inputs']['order_value']);
        self::assertEqualsWithDelta(75.0, $saved['result']['max_cpa'], 1e-6, 'a saved rate comes off the 100 once');

        $priced = $this->bids(['aff_campaign_id' => (string) $campaign, 'order_value' => '120']);
        self::assertEqualsWithDelta(
            90.0,
            $priced['result']['max_cpa'],
            1e-6,
            'an order value given is a price: the saved 25% comes off it'
        );
    }

    /**
     * Ten sales of 100 on 400 clicks, two refunded: too few to measure a
     * refund rate, so none is applied, and the order value is the income
     * per lead after refunds, 80, not the 100 before them.
     */
    public function testBelowTheSampleTheOrderValueIsAfterRefunds(): void
    {
        $sales = array_fill(0, 10, ['100.00000']);
        $sales[0][] = '100.00000';
        $sales[1][] = '100.00000';
        $campaign = self::soldCampaign('bids few refunds', $sales, 390);

        $d = $this->bids(['aff_campaign_id' => (string) $campaign]);
        self::assertSame(['value' => 0.0, 'source' => 'default'], $d['inputs']['refund_rate_pct']);
        self::assertSame(['value' => 80.0, 'source' => 'measured'], $d['inputs']['order_value']);
        self::assertEqualsWithDelta(80.0, $d['result']['max_cpa'], 1e-6);
        self::assertEqualsWithDelta(80 * $d['inputs']['conv_rate_pct']['value'] / 100, $d['result']['max_cpc'], 1e-5);

        $rate = $this->bids(['aff_campaign_id' => (string) $campaign, 'refund_rate_pct' => '25']);
        self::assertSame(['value' => 100.0, 'source' => 'measured'], $rate['inputs']['order_value']);
        self::assertEqualsWithDelta(75.0, $rate['result']['max_cpa'], 1e-6);
    }

    /** The review's case: 25 sales of 100, five refunded in full, worth 2,000 / 25 = 80 a customer. */
    public function testFiveOfTwentyFiveRefundedInFullLeaveEighty(): void
    {
        $sales = array_fill(0, 25, ['100.00000']);
        for ($n = 0; $n < 5; $n++) {
            $sales[$n][] = '100.00000';
        }
        $d = $this->bids(['aff_campaign_id' => (string) self::soldCampaign('bids five refunded', $sales, 975)]);

        self::assertSame(['value' => 20.0, 'source' => 'measured'], $d['inputs']['refund_rate_pct']);
        self::assertEqualsWithDelta(80.0, $d['result']['max_cpa'], 1e-6, 'was 64: the 20% came off the net 80');
    }

    /**
     * Every sale refunded: the customers brought in nothing, so nothing is
     * bid. It is not priced at the campaign's payout (30), which stands in
     * only where there were no sales at all.
     */
    public function testEverySaleRefundedIsNotPricedAtThePayout(): void
    {
        $few = self::soldCampaign('bids few all refunded', array_fill(0, 10, ['100.00000', '100.00000']), 390);
        $d = $this->bids(['aff_campaign_id' => (string) $few]);
        self::assertSame(['value' => 0.0, 'source' => 'measured'], $d['inputs']['order_value']);
        self::assertNull($d['result']);
        self::assertSame(['Enter a price or order value above zero.'], $d['problems']);

        $many = self::soldCampaign('bids many all refunded', array_fill(0, 20, ['100.00000', '100.00000']), 780);
        $d = $this->bids(['aff_campaign_id' => (string) $many]);
        self::assertSame(['value' => 100.0, 'source' => 'measured'], $d['inputs']['order_value']);
        self::assertSame(['value' => 100.0, 'source' => 'measured'], $d['inputs']['refund_rate_pct']);
        self::assertSame(0.0, $d['result']['max_cpa']);
        self::assertSame(0.0, $d['result']['max_cpc']);
    }

    public function testAnotherAccountsCampaignIsNotFound(): void
    {
        $this->expectException(NotFoundException::class);
        $this->bids(['aff_campaign_id' => (string) self::$others]);
    }
}
