<?php

declare(strict_types=1);

namespace Tests\Ltv;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Database\SchemaInstaller;
use Prosper202\Ltv\LtvConflictException;
use Prosper202\Ltv\LtvCurrencies;
use Prosper202\Ltv\LtvQuery;
use Prosper202\Ltv\MysqlCompanyRepository;
use Prosper202\Ltv\MysqlCustomerCrmRepository;
use Prosper202\Ltv\MysqlCustomerFieldRepository;
use Prosper202\Ltv\MysqlCustomerRepository;
use Prosper202\Ltv\MysqlEngagementRepository;
use Prosper202\Ltv\MysqlLtvRepository;
use Prosper202\Ltv\MysqlRecommendationRepository;
use Prosper202\Ltv\MysqlSubscriptionRepository;
use Prosper202\Ltv\RevenueReconciliation;

/**
 * An EUR account whose customers paid in EUR and USD: no LTV read adds one to
 * the other, and an account with one currency reads what it read.
 *
 * @group integration
 */
final class LtvCurrenciesIntegrationTest extends TestCase
{
    private const USER = 6071;
    private const TABLES = ['202_revenue_receipts', '202_revenue_events', '202_revenue_line_items', '202_products', '202_subscriptions', '202_customers', '202_companies'];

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
        self::$db?->query('DELETE FROM 202_conversion_logs WHERE user_id = ' . self::USER);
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

    /** @return array<string, \Closure(Connection): array<mixed>> every LTV read of money, by name */
    private static function readers(): array
    {
        $query = new LtvQuery(self::USER);
        $ltv = static fn (Connection $c): MysqlLtvRepository => new MysqlLtvRepository($c);
        $customers = static fn (Connection $c): MysqlCustomerRepository => new MysqlCustomerRepository($c);

        return [
            'summary' => static fn (Connection $c): array => $ltv($c)->summary($query),
            'customers' => static fn (Connection $c): array => $ltv($c)->customers($query, 'total_revenue', 'DESC', 10, 0),
            'breakdown by campaign' => static fn (Connection $c): array => $ltv($c)->breakdown($query, 'campaign', 10, 0),
            'breakdown by product' => static fn (Connection $c): array => $ltv($c)->breakdown($query, 'product', 10, 0),
            'cohorts' => static fn (Connection $c): array => $ltv($c)->cohorts(self::USER, 2),
            'mrr' => static fn (Connection $c): array => $ltv($c)->mrr(self::USER),
            'prediction' => static fn (Connection $c): array => $ltv($c)->predict($query, 'campaign'),
            'customer' => static fn (Connection $c): array => (new MysqlCustomerCrmRepository($c, $customers($c), new MysqlCustomerFieldRepository($c)))->get(self::USER, 607101),
            'companies' => static fn (Connection $c): array => (new MysqlCompanyRepository($c))->listWithRollups(self::USER),
            'companies by engagement' => static fn (Connection $c): array => (new MysqlEngagementRepository($c))->abmBreakdown(self::USER),
            'contacts of a company' => static fn (Connection $c): array => (new MysqlEngagementRepository($c))->abmCompanyDetail(self::USER, 'Acme'),
            'billing export review' => static fn (Connection $c): array => (new RevenueReconciliation($c, self::USER))->preview(self::export()),
            'subscriptions' => static fn (Connection $c): array => (new MysqlSubscriptionRepository($c, $customers($c)))->listForUser(self::USER),
            'offer averages' => static fn (Connection $c): array => (new \ReflectionMethod(MysqlRecommendationRepository::class, 'campaignBaselines'))
                ->invoke(new MysqlRecommendationRepository($c), self::USER, [607180]),
        ];
    }

    /** @return iterable<string, array{string, string}> */
    public static function readsInParts(): iterable
    {
        foreach (array_keys(self::readers()) as $reader) {
            yield "$reader, one currency until the sale" => [$reader, 'EUR'];
            yield "$reader, two before it" => [$reader, 'USD'];
        }
    }

    /**
     * Ann pays USD 500 and starts a USD 50 subscription between two
     * statements of one read: neither is in any of its figures. Read apart,
     * the account's currencies did not name the dollars and the sums after
     * them held 500 more euros.
     *
     * @dataProvider readsInParts
     */
    public function testASaleRecordedWhileTheReadRunsIsInNoneOfIt(string $reader, string $second): void
    {
        $this->scenario($second);
        $this->sale(1, '60', 'EUR');
        $read = self::readers()[$reader];
        $before = $read($this->conn);
        $seen = $this->withASaleBeforeEachStatement($read);
        self::assertGreaterThan(2, count($seen), 'the read is of several statements');
        unset($seen[1]); // The snapshot is taken at the first.
        foreach ($seen as $n => $answer) {
            self::assertSame($before, $answer, "a sale before statement $n");
        }
        self::assertSame($before, $read($this->conn));
    }

    /**
     * Where no snapshot can be taken (a caller's own transaction that reads
     * each statement's moment), a sum and what is taken from it are still of
     * one: they come from one statement.
     *
     * @testWith ["customer"]
     *           ["subscriptions"]
     */
    public function testAStoredSumAndWhatIsTakenFromItAreOneStatement(string $reader): void
    {
        $this->scenario();
        $seen = $this->withASaleBeforeEachStatement(static function (Connection $c) use ($reader): array {
            $db = $c->writeConnection();
            $db->query('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $db->begin_transaction();
            try {
                return self::readers()[$reader]($c);
            } finally {
                $db->rollback();
            }
        });
        $dollars = [];
        foreach ($seen as $n => $answer) {
            $row = $reader === 'customer' ? $answer : $answer['rows'][0];
            [$own, $others] = $reader === 'customer' ? [$row['total_revenue'], $row['other_currencies']] : [$row['customer_ltv'], $row['customer_ltv_other_currencies']];
            self::assertSame(90.0, $own, "a dollar sale before statement $n");
            $dollars[] = $others[0]['total_revenue'];
        }
        self::assertSame([30.0, 530.0], array_values(array_unique(array_reverse($dollars))), 'the sale is seen, and said in dollars');
    }

    /**
     * @param \Closure(Connection): array<mixed> $read
     * @return array<int, array<mixed>> the read's answer with the sale recorded before its nth statement, by n
     */
    private function withASaleBeforeEachStatement(\Closure $read): array
    {
        $seen = [];
        for ($n = 1; $n < 60; $n++) {
            $sold = false;
            $db = new class (function () use (&$sold): void {
                $sold = true;
                self::$db->begin_transaction();
                $this->sale(2, '500', 'USD');
                self::$db->query('INSERT INTO 202_subscriptions SET user_id = ' . self::USER . ", customer_id = 607101, external_sub_id = 'mid', amount = 50, currency = 'USD',
                    status = 'active', mrr = 50, started_at = 1, current_period_start = 1, current_period_end = 2, created_at = 1, updated_at = 1");
                self::$db->query('UPDATE 202_customers SET mrr = mrr + 50, active_subscription_count = active_subscription_count + 1 WHERE customer_id = 607101');
                self::$db->commit();
            }, $n) extends \mysqli {
                public function __construct(private \Closure $write, private int $before)
                {
                    parent::__construct((string) getenv('P202_TEST_DB_HOST'), (string) getenv('P202_TEST_DB_USER'), (string) getenv('P202_TEST_DB_PASS'),
                        (string) getenv('P202_TEST_DB_NAME'), (int) (getenv('P202_TEST_DB_PORT') ?: 3306));
                    parent::query("SET SESSION sql_mode = ''");
                }

                public function prepare(string $query): \mysqli_stmt|false
                {
                    if (--$this->before === 0) {
                        ($this->write)();
                    }

                    return parent::prepare($query);
                }
            };
            try {
                $answer = $read(new Connection($db));
            } finally {
                $db->close();
                if ($sold) {
                    self::$db->query('DELETE FROM 202_revenue_events WHERE event_id = 607902');
                    self::$db->query('DELETE FROM 202_revenue_line_items WHERE event_id = 607902');
                    self::$db->query('DELETE FROM 202_conversion_logs WHERE conv_id = 607902');
                    self::$db->query("DELETE FROM 202_subscriptions WHERE external_sub_id = 'mid' AND user_id = " . self::USER);
                    self::$db->query('UPDATE 202_customers SET total_revenue = total_revenue - 500, order_count = order_count - 1, mrr = mrr - 50,
                        active_subscription_count = active_subscription_count - 1 WHERE customer_id = 607101');
                }
            }
            if (!$sold) {
                return $seen;
            }
            $seen[$n] = $answer;
        }
        self::fail('the read never ended');
    }

    /** Ann buys the Book by a conversion, and her rollup holds it, as the writers keep it. */
    private function sale(int $n, string $amount, string $currency): void
    {
        $id = 607900 + $n;
        $u = self::USER;
        self::$db->query("INSERT INTO 202_conversion_logs SET conv_id = $id, click_id = 607101, user_id = $u, campaign_id = 607180, transaction_id = 't$n', dedupe_key = 't$n', click_payout = $amount,
            currency = '$currency', payable = 1, deleted = 0, source = 'postback', conv_time = {$this->now}, click_time = {$this->now}");
        self::$db->query("INSERT INTO 202_revenue_events SET event_id = $id, user_id = $u, customer_id = 607101, event_type = 'purchase', amount = $amount, currency = '$currency',
            occurred_at = {$this->now}, source = 'conversion', conv_id = $id, created_at = 1");
        self::$db->query("INSERT INTO 202_revenue_line_items SET user_id = $u, event_id = $id, product_id = 607170, quantity = 1, amount = $amount, created_at = 1");
        self::$db->query("UPDATE 202_customers SET total_revenue = total_revenue + $amount, order_count = order_count + 1 WHERE customer_id = 607101");
    }

    /**
     * The list pages as it always did: newest change first and, where two
     * changed together, the later subscription; every filter, page size and
     * count; with a customer's sums counted once however many of their
     * subscriptions the page holds, dates that are not set, and a customer
     * whose row is gone.
     *
     * @testWith ["EUR"]
     *           ["USD"]
     */
    public function testTheSubscriptionListKeepsItsOrderItsPagesAndItsCounts(string $second): void
    {
        $this->scenario($second);
        $u = self::USER;
        foreach ([[607102, 'active', 5, 'NULL'], [607101, 'active', 5, 'NULL'], [607199, 'trialing', 5, 7], [607101, 'canceled', 9, 8], [607103, 'active', 1, 'NULL']] as $i => [$customer, $status, $updated, $canceled]) {
            self::$db->query("INSERT INTO 202_subscriptions SET user_id = $u, customer_id = $customer, external_sub_id = 'p$i', amount = 1, currency = 'EUR', status = '$status', mrr = 0,
                started_at = 1, current_period_start = 1, current_period_end = 0, canceled_at = $canceled, created_at = 1, updated_at = $updated");
        }
        $list = new MysqlSubscriptionRepository($this->conn, new MysqlCustomerRepository($this->conn));
        foreach (['', 'active', 'canceled', 'trialing', 'paused'] as $status) {
            $where = "s.user_id = $u" . ($status === '' ? '' : " AND s.status = '$status'");
            $plain = self::$db->query("SELECT s.external_sub_id, s.customer_id, s.current_period_end, s.canceled_at, c.first_name FROM 202_subscriptions s
                LEFT JOIN 202_customers c ON c.customer_id = s.customer_id AND c.user_id = s.user_id
                WHERE $where ORDER BY s.updated_at DESC, s.subscription_id DESC")->fetch_all(MYSQLI_ASSOC);
            $columns = array_flip(['external_sub_id', 'customer_id', 'current_period_end', 'canceled_at', 'first_name']);
            foreach ([1, 2, 3, 50] as $limit) {
                for ($offset = 0; $offset <= count($plain); $offset += $limit) {
                    $page = $list->listForUser(self::USER, $status === '' ? null : $status, $limit, $offset);
                    self::assertSame(count($plain), $page['total']);
                    self::assertEquals(array_slice($plain, $offset, $limit), array_map(static fn (array $r): array => array_replace($columns, array_intersect_key($r, $columns)), $page['rows']), "$status $limit+$offset");
                }
            }
        }
        $keys = ['subscription_id', 'external_sub_id', 'plan_name', 'amount', 'currency', 'billing_interval', 'billing_interval_count', 'status', 'mrr', 'started_at',
            'current_period_end', 'canceled_at', 'customer_id', 'first_name', 'last_name', 'email', 'company', 'customer_ltv', 'customer_ltv_currency'];
        foreach ($list->listForUser(self::USER)['rows'] as $row) {
            $paid = $second === 'EUR' ? [] : [['currency' => 'USD', 'total_revenue' => 30.0]];
            [$ltv, $others] = match ((int) $row['customer_id']) {
                607101 => [$second === 'EUR' ? 120.0 : 90.0, $paid],
                607102 => [40.0, []],
                607103 => [0.0, []],
                default => [null, []],
            };
            self::assertSame([$ltv, $others], [$row['customer_ltv'], $row['customer_ltv_other_currencies'] ?? []]);
            self::assertSame($others === [] ? $keys : [...$keys, 'customer_ltv_other_currencies'], array_keys($row));
        }
    }

    /** @return array<string, mixed> Ann with a payment to import, and Bob */
    private static function export(): array
    {
        return ['version' => 1, 'profiles' => [
            ['customer_id' => 607101, 'events' => [
                ['transaction_id' => 'old-1', 'event_type' => 'purchase', 'amount' => '7.00', 'currency' => 'EUR', 'occurred_at' => 1700000000],
            ]],
            ['customer_id' => 607102, 'events' => []],
            ['customer_id' => 607199, 'events' => []],
        ]];
    }

    /** The review's MRR is the customer's page's, from its preview to its stored receipt. */
    public function testTheReviewOfABillingExportKeepsMrrApart(): void
    {
        $this->scenario();
        $review = new RevenueReconciliation($this->conn, self::USER);
        $preview = $review->preview(self::export());
        $applied = $review->apply($preview['batch_id'], self::export(), 50);
        self::assertTrue($applied['complete']);
        foreach (['preview' => $preview, 'apply' => $applied, 'receipt' => $review->receipt($preview['batch_id'])] as $step => $answer) {
            [$ann, $bob, $none] = $answer['profiles'];
            // As the API sends them: a stored receipt's 20.0 reads back as 20.
            self::assertSame('[20,"EUR",[{"currency":"USD","mrr":5}]]', json_encode([$ann['mrr'], $ann['currency'], $ann['other_currencies']]), $step);
            self::assertSame('[0,"EUR"]', json_encode([$bob['mrr'], $bob['currency']]), $step);
            self::assertArrayNotHasKey('other_currencies', $bob, $step);
            self::assertSame(['status' => 'hold', 'reason' => 'customer missing or merged'], $none, $step);
        }
    }

    /** Dollars that came in after the approval are not what was approved. */
    public function testAnApprovalOfAnotherMrrIsRefused(): void
    {
        $this->scenario();
        $review = new RevenueReconciliation($this->conn, self::USER);
        $batch = $review->preview(self::export())['batch_id'];
        self::$db->query('UPDATE 202_subscriptions SET mrr = 6 WHERE external_sub_id = \'b\' AND user_id = ' . self::USER);
        self::$db->query('UPDATE 202_customers SET mrr = mrr + 1 WHERE customer_id = 607101');
        $this->expectException(LtvConflictException::class);
        $this->expectExceptionMessage('The export or customer ledger changed. Preview again.');
        $review->apply($batch, self::export(), 50);
    }

    /** One currency: the stored MRR as it is, and `currency` alone more. */
    public function testAReviewInOneCurrencyIsWhatItWas(): void
    {
        $this->scenario('EUR');
        $answer = (new RevenueReconciliation($this->conn, self::USER))->preview(self::export());
        $matched = fn (int $id, float $mrr, int $paid): array => ['status' => 'matched', 'customer_id' => $id, 'mrr' => $mrr, 'currency' => 'EUR',
            'contacts' => ['saved' => null, 'account' => null, 'billing' => null, 'action' => 'preserve'],
            'signup_at' => null, 'first_payment_at' => $paid, 'first_tracked_visit_at' => $this->now];
        self::assertSame(
            [$matched(607101, 25.0, 1700000000), $matched(607102, 0.0, $this->now), ['status' => 'hold', 'reason' => 'customer missing or merged']],
            $answer['profiles']
        );
        self::assertSame([['missing_payment', 7.0, 'EUR']], array_map(static fn (array $r): array => [$r['status'], $r['amount'], $r['currency']], $answer['rows']));
        self::assertSame(1, $answer['outstanding']);
    }

    public function testACustomerOfAnotherAccountIsNone(): void
    {
        $this->scenario();
        $crm = new MysqlCustomerCrmRepository($this->conn, new MysqlCustomerRepository($this->conn), new MysqlCustomerFieldRepository($this->conn));
        self::assertNull($crm->get(self::USER + 1, 607101));
        self::assertNull($crm->get(self::USER, 607199));
    }
}
