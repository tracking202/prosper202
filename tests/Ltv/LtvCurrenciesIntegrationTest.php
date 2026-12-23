<?php

declare(strict_types=1);

namespace Tests\Ltv;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Database\SchemaInstaller;
use Prosper202\Ltv\LtvCurrencies;
use Prosper202\Ltv\LtvQuery;
use Prosper202\Ltv\MysqlCompanyRepository;
use Prosper202\Ltv\MysqlCustomerCrmRepository;
use Prosper202\Ltv\MysqlCustomerFieldRepository;
use Prosper202\Ltv\MysqlCustomerRepository;
use Prosper202\Ltv\MysqlEngagementRepository;
use Prosper202\Ltv\MysqlLtvRepository;
use Prosper202\Ltv\MysqlSubscriptionRepository;

/**
 * An EUR account whose customers paid in EUR and USD: no LTV read adds one to
 * the other, and an account with one currency reads what it read.
 *
 * @group integration
 */
final class LtvCurrenciesIntegrationTest extends TestCase
{
    private const USER = 6071;
    private const TABLES = ['202_revenue_events', '202_revenue_line_items', '202_products', '202_subscriptions', '202_customers', '202_companies'];

    private static ?\mysqli $db = null;
    private Connection $conn;
    private int $event = 0;
    private int $now;

    public static function setUpBeforeClass(): void
    {
        $host = getenv('P202_TEST_DB_HOST');
        if ($host === false || $host === '') {
            return;
        }
        if (!function_exists('_mysqli_query')) {
            eval('function _mysqli_query($dbOrSql, $sql = null) { return $sql === null ? null : $dbOrSql->query($sql); }');
        }
        mysqli_report(MYSQLI_REPORT_STRICT | MYSQLI_REPORT_ERROR);
        $db = mysqli_connect($host, (string) getenv('P202_TEST_DB_USER'), (string) getenv('P202_TEST_DB_PASS'),
            (string) getenv('P202_TEST_DB_NAME'), (int) (getenv('P202_TEST_DB_PORT') ?: 3306));
        $db->query("SET SESSION sql_mode=''");
        (new SchemaInstaller($db))->install();
        self::$db = $db;
    }

    public static function tearDownAfterClass(): void
    {
        self::$db?->close();
        self::$db = null;
    }

    protected function setUp(): void
    {
        if (self::$db === null) {
            self::markTestSkipped('No test database configured (P202_TEST_DB_HOST).');
        }
        $this->clear();
        $this->conn = new Connection(self::$db);
        $this->now = time() - 3600;
        self::$db->query('INSERT INTO 202_users_pref SET user_id = ' . self::USER . ", user_account_currency = 'EUR'");
    }

    protected function tearDown(): void
    {
        $this->clear();
    }

    private function clear(): void
    {
        foreach ([...self::TABLES, '202_users_pref'] as $table) {
            self::$db?->query("DELETE FROM $table WHERE user_id = " . self::USER);
        }
        self::$db?->query('DELETE FROM 202_clicks WHERE user_id = ' . self::USER);
        self::$db?->query('DELETE FROM 202_aff_campaigns WHERE user_id = ' . self::USER);
        self::$db?->query('DELETE FROM 202_click_latest_visits WHERE click_id BETWEEN 607101 AND 607103');
    }

    /**
     * Ann: EUR 100 and USD 30, EUR 10 refunded, a EUR 20 and a USD 5
     * subscription, and a canceled USD 3 one. Bob: EUR 40. Cy: USD 8, refunded. Ann and Cy are Acme's.
     * Each came by a click that cost 2; their rollups hold every currency, as
     * the writers keep them.
     */
    private function scenario(string $dollars = 'USD'): void
    {
        $u = self::USER;
        self::$db->query("INSERT INTO 202_companies SET company_id = 607190, user_id = $u, name = 'Acme', created_at = 1, updated_at = 1");
        self::$db->query("INSERT INTO 202_aff_campaigns SET aff_campaign_id = 607180, user_id = $u, aff_network_id = 1, aff_campaign_name = 'Offer',
            aff_campaign_url = 'http://x', aff_campaign_payout = 1, aff_campaign_time = 1, aff_campaign_foreign_payout = 1");
        self::$db->query("INSERT INTO 202_products SET product_id = 607170, user_id = $u, external_product_id = 'p', name = 'Book', created_at = 1, updated_at = 1");
        foreach ([[607101, 'Ann', 'Acme', 2, 120, 10, 25, 2], [607102, 'Bob', null, 1, 40, 0, 0, 0], [607103, 'Cy', 'Acme', 1, 0, 8, 0, 0]] as [$id, $name, $company, $orders, $revenue, $refunded, $mrr, $subs]) {
            self::$db->query("INSERT INTO 202_clicks SET click_id = $id, user_id = $u, aff_campaign_id = 607180, ppc_account_id = 0, click_cpc = 2,
                click_payout = 0, click_lead = 0, click_filtered = 0, click_bot = 0, click_time = {$this->now}");
            self::$db->query("INSERT INTO 202_customers SET customer_id = $id, user_id = $u, primary_ref = '$name', first_name = '$name',
                company = " . ($company === null ? 'NULL' : "'$company'") . ', company_id = ' . ($company === null ? 'NULL' : 607190) . ",
                first_seen_time = {$this->now}, last_activity_time = {$this->now}, first_click_id = $id, order_count = $orders, total_revenue = $revenue,
                refunded_amount = $refunded, mrr = $mrr, active_subscription_count = $subs, status = 'active', created_at = 1, updated_at = 1");
        }
        $this->paid(607101, 'purchase', '100', 'EUR', true);
        $this->paid(607101, 'purchase', '30', $dollars, true);
        $this->paid(607101, 'refund', '-10', 'EUR');
        $this->paid(607102, 'purchase', '40', 'EUR');
        $this->paid(607103, 'purchase', '8', $dollars);
        $this->paid(607103, 'refund', '-8', $dollars);
        foreach ([['a', 20, 'EUR', 'active'], ['b', 5, $dollars, 'active'], ['c', 3, $dollars, 'canceled']] as [$ref, $mrr, $currency, $status]) {
            self::$db->query("INSERT INTO 202_subscriptions SET user_id = $u, customer_id = 607101, external_sub_id = '$ref', amount = $mrr, currency = '$currency',
                status = '$status', mrr = $mrr, started_at = 1, current_period_start = 1, current_period_end = 2, created_at = 1, updated_at = 1");
        }
    }

    private function paid(int $customer, string $type, string $amount, string $currency, bool $product = false): void
    {
        $id = 607200 + ++$this->event;
        self::$db->query('INSERT INTO 202_revenue_events SET event_id = ' . $id . ', user_id = ' . self::USER . ", customer_id = $customer, event_type = '$type',
            amount = $amount, currency = '$currency', occurred_at = {$this->now}, source = 'api', created_at = 1");
        if ($product) {
            self::$db->query('INSERT INTO 202_revenue_line_items SET user_id = ' . self::USER . ", event_id = $id, product_id = 607170, quantity = 1, amount = $amount, created_at = 1");
        }
    }

    /** @return array{currency: ?string, total_revenue: float, refunded_amount: float, mrr: float} */
    private static function usd(float $revenue, float $refunded, float $mrr): array
    {
        return ['currency' => 'USD', 'total_revenue' => $revenue, 'refunded_amount' => $refunded, 'mrr' => $mrr];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function only(array $row, string ...$keys): array
    {
        return array_replace(array_flip($keys), array_intersect_key($row, array_flip($keys)));
    }

    public function testTheSummaryAndEveryBreakdownKeepCurrenciesApart(): void
    {
        $this->scenario();
        $ltv = new MysqlLtvRepository($this->conn);
        $query = new LtvQuery(self::USER, $this->now - 60, $this->now + 60);
        $keys = ['customers', 'total_orders', 'total_revenue', 'mrr', 'avg_ltv', 'aov', 'currency', 'other_currencies'];
        $all = [3, 4, 130.0, 20.0, null, null, 'EUR', [self::usd(30.0, 8.0, 5.0)]];
        $summary = $ltv->summary($query);
        self::assertSame($all, array_values(self::only($summary, ...$keys)));
        self::assertSame(10.0, $summary['refunded_amount']);

        [$offer] = $ltv->breakdown($query, 'campaign', 10, 0);
        self::assertSame($all, array_values(self::only($offer, ...$keys)));
        self::assertSame([6.0, 2.0, null], [$offer['spend'], $offer['cac'], $offer['ltv_cac']], 'each click is paid for once');

        [$book] = $ltv->breakdown($query, 'product', 10, 0);
        self::assertSame([1, 2, 100.0, null, null], [$book['customers'], $book['orders'], $book['total_revenue'], $book['aov'], $book['avg_revenue_per_customer']]);
        self::assertSame([30.0, 'USD'], [$book['other_currencies'][0]['total_revenue'], $book['other_currencies'][0]['currency']]);

        [$cohort] = $ltv->cohorts(self::USER, 2);
        self::assertSame([130.0, 130.0, null], [$cohort['m0'], $cohort['total_revenue'], $cohort['ltv_per_customer']]);
        self::assertSame([['currency' => 'USD', 'total_revenue' => 30.0]], $cohort['other_currencies']);

        $mrr = $ltv->mrr(self::USER);
        self::assertSame([20.0, 240.0, 2, [['currency' => 'USD', 'mrr' => 5.0]]], [$mrr['mrr'], $mrr['arr'], $mrr['active_subscriptions'], $mrr['other_currencies']]);

        $predicted = $ltv->predict($query);
        self::assertSame([null, null, null], [$predicted['predicted_ltv_per_customer'], $predicted['predicted_subscriber_pool_value'], $predicted['inputs']['aov']]);
        self::assertContains('not_projected_across_currencies', $predicted['caps_applied']);
    }

    public function testEachCustomerCompanyAndSubscriptionStatesItsCurrencies(): void
    {
        $this->scenario();
        $ltv = new MysqlLtvRepository($this->conn);
        $keys = ['total_revenue', 'refunded_amount', 'mrr', 'currency', 'other_currencies'];
        $ann = [90.0, 10.0, 20.0, 'EUR', [self::usd(30.0, 0.0, 5.0)]];
        $list = $ltv->customers(new LtvQuery(self::USER), 'total_revenue', 'DESC', 10, 0);
        self::assertSame(['Ann', 'Bob', 'Cy'], array_column($list['rows'], 'primary_ref'));
        self::assertSame($ann, array_values(self::only($list['rows'][0], ...$keys)));
        self::assertArrayNotHasKey('other_currencies', $list['rows'][1]);
        self::assertSame([0.0, 0.0, [self::usd(0.0, 8.0, 0.0)]], [$list['rows'][2]['total_revenue'], $list['rows'][2]['refunded_amount'], $list['rows'][2]['other_currencies']]);

        $crm = (new MysqlCustomerCrmRepository($this->conn, new MysqlCustomerRepository($this->conn), new MysqlCustomerFieldRepository($this->conn)))->get(self::USER, 607101);
        self::assertSame($ann, array_values(self::only($crm, ...$keys)));

        $acme = [90.0, 20.0, 'EUR', [self::usd(30.0, 8.0, 5.0)]];
        $companies = (new MysqlCompanyRepository($this->conn))->listWithRollups(self::USER)['rows'];
        self::assertSame($acme, array_values(self::only($companies[0], 'total_revenue', 'mrr', 'currency', 'other_currencies')));
        $engagement = new MysqlEngagementRepository($this->conn);
        [$abm] = $engagement->abmBreakdown(self::USER);
        self::assertSame($acme, array_values(self::only($abm, 'total_revenue', 'mrr', 'currency', 'other_currencies')));
        self::assertArrayNotHasKey('first_contact', $abm);
        $contacts = array_column($engagement->abmCompanyDetail(self::USER, 'Acme'), null, 'first_name');
        self::assertSame([90.0, [self::usd(30.0, 0.0, 5.0)]], [$contacts['Ann']['total_revenue'], $contacts['Ann']['other_currencies']]);

        $subs = (new MysqlSubscriptionRepository($this->conn, new MysqlCustomerRepository($this->conn)))->listForUser(self::USER)['rows'];
        foreach ($subs as $sub) {
            self::assertSame([90.0, 'EUR', [['currency' => 'USD', 'total_revenue' => 30.0]]],
                [$sub['customer_ltv'], $sub['customer_ltv_currency'], $sub['customer_ltv_other_currencies']]);
        }
        self::assertEqualsCanonicalizing(['EUR', 'USD', 'USD'], array_column($subs, 'currency'));
    }

    /** One currency: the stored rollups as they are, and only `currency` more. */
    public function testAnAccountWithOneCurrencyReadsWhatItRead(): void
    {
        $this->scenario('EUR');
        $ltv = new MysqlLtvRepository($this->conn);
        $summary = $ltv->summary(new LtvQuery(self::USER));
        self::assertSame([160.0, 40.0, 25.0, 'EUR'], [$summary['total_revenue'], $summary['aov'], $summary['mrr'], $summary['currency']]);
        self::assertArrayNotHasKey('other_currencies', $summary);
        self::assertSame([120.0, 40.0, 0.0], array_column($ltv->customers(new LtvQuery(self::USER), 'total_revenue', 'DESC', 10, 0)['rows'], 'total_revenue'));
        $predicted = $ltv->predict(new LtvQuery(self::USER));
        self::assertNotContains('not_projected_across_currencies', $predicted['caps_applied']);
        self::assertGreaterThan(0.0, $predicted['predicted_ltv_per_customer']);
    }

    /** Another account's dollars are no part of this one's answer. */
    public function testOnlyTheAccountsOwnRowsDecide(): void
    {
        $this->scenario('EUR');
        self::$db->query("INSERT INTO 202_revenue_events SET user_id = 6072, customer_id = 607101, event_type = 'purchase', amount = 9, currency = 'USD',
            occurred_at = 1, source = 'api', created_at = 1");
        try {
            self::assertFalse(LtvCurrencies::of($this->conn, self::USER)->mixed());
            self::assertArrayNotHasKey('other_currencies', (new MysqlLtvRepository($this->conn))->summary(new LtvQuery(self::USER)));
        } finally {
            self::$db->query('DELETE FROM 202_revenue_events WHERE user_id = 6072');
        }
    }
}
