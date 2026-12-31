<?php

declare(strict_types=1);

namespace Tests\Ltv;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Database\SchemaInstaller;
use Prosper202\Identity\IdentityGraph;
use Prosper202\Identity\IdentityKeys;
use Prosper202\Identity\IdentitySignal;
use Prosper202\Identity\SignalType;
use Prosper202\Ltv\CompanyConflictException;
use Prosper202\Ltv\MysqlCompanyRepository;
use Prosper202\Ltv\MysqlCustomerCrmRepository;
use Prosper202\Ltv\MysqlCustomerFieldRepository;
use Prosper202\Ltv\MysqlCustomerRepository;

/**
 * End-to-end verification of the LTV pipeline against a REAL MySQL/MariaDB
 * database — the unit tests use fakes and cannot exercise real insert_id
 * paths, the ON DUPLICATE KEY convergence, unique-key races, or multi-
 * statement flows whose intermediate reads matter (attach/detach, sweeps).
 *
 * Skips automatically unless a test database is configured via env:
 *   P202_TEST_DB_HOST, P202_TEST_DB_PORT, P202_TEST_DB_USER,
 *   P202_TEST_DB_PASS, P202_TEST_DB_NAME
 *
 * @group integration
 */
final class LtvDatabaseIntegrationTest extends TestCase
{
    private static ?\mysqli $db = null;
    private static ?Connection $conn = null;

    public static function setUpBeforeClass(): void
    {
        $host = getenv('P202_TEST_DB_HOST');
        if ($host === false || $host === '') {
            return; // no DB configured; individual tests will skip
        }

        if (!function_exists('_mysqli_query')) {
            eval('function _mysqli_query($dbOrSql, $sql = null) { return $sql === null ? null : $dbOrSql->query($sql); }');
        }
        if (!class_exists('DataEngine', false)) {
            eval('class DataEngine { public function setDirtyHour($id) {} public function getSummary($s,$e,$p,$u=1,$up=false,$n=false){ return ""; } }');
        }

        require_once __DIR__ . '/../../202-config/static-endpoint-helpers.php';

        // Match production error mode (connect2.php) so behaviour is realistic.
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
        self::$conn = new Connection($db);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db) {
            self::$db->close();
            self::$db = null;
            self::$conn = null;
        }
    }

    protected function setUp(): void
    {
        if (!self::$db) {
            self::markTestSkipped('No test database configured (set P202_TEST_DB_HOST).');
        }
        foreach ([
            '202_conversion_logs', '202_clicks', '202_clicks_spy', '202_clicks_tracking',
            '202_customers', '202_customer_aliases', '202_customer_fields', '202_customer_field_values',
            '202_revenue_receipts', '202_revenue_events', '202_revenue_line_items', '202_products', '202_subscriptions',
            '202_companies', '202_personalization_tokens', '202_engagement_events',
            '202_offer_transitions', '202_offer_recommendations', '202_aff_campaigns',
            '202_offer_pools', '202_offer_exposures', '202_offer_tests', '202_offer_decisions',
        ] as $table) {
            self::$db->query('TRUNCATE TABLE ' . $table);
        }
    }

    private function insertClick(int $clickId, float $payout = 10.0, float $cpc = 0.0, int $campaignId = 7): void
    {
        $db = self::$db;
        $db->query("INSERT INTO 202_clicks SET click_id=$clickId, user_id=1, aff_campaign_id=$campaignId, click_payout=$payout, click_cpc=$cpc, click_lead=0, click_time=1700000000");
        $db->query("INSERT INTO 202_clicks_spy SET click_id=$clickId, user_id=1, aff_campaign_id=$campaignId, click_payout=$payout, click_cpc=$cpc, click_lead=0, click_time=1700000000");
    }

    /** @return array<string, mixed> */
    private function log(int $clickId): array
    {
        return [
            'click_id' => $clickId, 'campaign_id' => '7', 'user_id' => '1',
            'click_time' => 1700000000, 'conv_time' => 1700000100,
            'time_difference' => '0 days, 0 hours, 1 min and 40 sec',
            'ip' => '203.0.113.9', 'pixel_type' => 3,
            'user_agent' => 'LtvIntegrationTest/1.0', 'click_payout' => '10.0',
            'once_per_click' => false,
        ];
    }

    /** @return array<string, mixed>|null */
    private function row(string $sql): ?array
    {
        $res = self::$db->query($sql);

        return $res instanceof \mysqli_result ? ($res->fetch_assoc() ?: null) : null;
    }

    private function scalar(string $sql): mixed
    {
        $row = $this->row($sql);

        return $row !== null ? reset($row) : null;
    }

    public function testConversionWithCustomerBuildsFullLedgerPipeline(): void
    {
        $this->insertClick(2000);

        $result = p202RecordConversion(self::$db, $this->log(2000), \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID, '', true, '10.0', 'ORD-LTV-1', [
            'customer_ref' => 'cust-100',
            'customer_ref_type' => 'merchant_id',
            'customer_crm' => ['first_name' => 'Jane', 'email' => 'jane@acme.com', 'company' => 'Acme  Corp'],
        ], [
            ['sku' => 'SKU-1', 'name' => 'Widget', 'quantity' => 2, 'unit_price' => 5.0, 'amount' => 10.0],
        ]);

        self::assertFalse($result['duplicate']);
        self::assertGreaterThan(0, $result['conv_id']);

        // Customer created with CRM data and a canonicalized company string.
        $customer = $this->row("SELECT * FROM 202_customers WHERE primary_ref='cust-100'");
        self::assertNotNull($customer, 'a customer must be created from the ref');
        self::assertSame('Jane', $customer['first_name']);
        self::assertSame('Acme Corp', $customer['company'], 'company string is stored canonical (whitespace collapsed)');
        self::assertNotNull($customer['company_id'], 'ingest must stamp the company entity at creation');
        self::assertSame(1, (int) $customer['order_count']);
        self::assertSame(10.0, (float) $customer['total_revenue']);

        // The company entity exists and matches the stamp.
        $company = $this->row('SELECT * FROM 202_companies WHERE company_id=' . (int) $customer['company_id']);
        self::assertNotNull($company);
        self::assertSame('Acme Corp', $company['name']);

        // Alias, ledger event (keyed to the conversion), line item, click stamp.
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM 202_customer_aliases WHERE alias_type='merchant_id' AND alias_value='cust-100'"));
        $event = $this->row('SELECT * FROM 202_revenue_events WHERE conv_id=' . (int) $result['conv_id']);
        self::assertNotNull($event, 'exactly one ledger event per conversion');
        self::assertSame(10.0, (float) $event['amount']);
        self::assertSame('conversion', $event['source']);
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM 202_revenue_line_items WHERE event_id=' . (int) $event['event_id']));
        self::assertSame((int) $customer['customer_id'], (int) $this->scalar('SELECT customer_id FROM 202_clicks_tracking WHERE click_id=2000'));
    }

    public function testReplayAndSubidReuseKeepLedgerConsistent(): void
    {
        $this->insertClick(2000);
        $customer = ['customer_ref' => 'cust-200', 'customer_ref_type' => 'custom'];

        $first = p202RecordConversion(self::$db, $this->log(2000), \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID, '', true, '10.0', 'ORD-A', $customer, []);
        // Exact replay: no new conversion, no new ledger event, rollups unchanged.
        $replay = p202RecordConversion(self::$db, $this->log(2000), \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID, '', true, '10.0', 'ORD-A', $customer, []);
        self::assertTrue($replay['duplicate']);
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM 202_revenue_events'));

        // A second purchase on the same subid WITHOUT a customer ref resolves
        // through the cached click link to the same customer. The ledger
        // amount comes from the log's payout.
        $secondLog = $this->log(2000);
        $secondLog['click_payout'] = '15.0';
        $second = p202RecordConversion(self::$db, $secondLog, \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID, '', true, '15.0', 'ORD-B', [], []);
        self::assertFalse($second['duplicate']);
        self::assertNotSame((int) $first['conv_id'], (int) $second['conv_id']);

        $row = $this->row("SELECT customer_id, order_count, total_revenue FROM 202_customers WHERE primary_ref='cust-200'");
        self::assertSame(2, (int) $row['order_count']);
        self::assertSame(25.0, (float) $row['total_revenue']);
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM 202_customers'), 'no second customer may appear');
    }

    public function testStrictCompanyCreateConflictsAndOdkuConverges(): void
    {
        $companies = new MysqlCompanyRepository(self::$conn);

        // ODKU convergence: name variants land on one row (real LAST_INSERT_ID).
        $a = $companies->resolveOrCreate(1, 'Acme  Corp');
        $b = $companies->resolveOrCreate(1, 'ACME CORP');
        self::assertGreaterThan(0, $a);
        self::assertSame($a, $b, 'normalized-name variants must converge on one company');

        // Strict create: existing name is a typed conflict.
        try {
            $companies->create(1, 'acme corp');
            self::fail('create() must conflict with the existing company');
        } catch (CompanyConflictException) {
            $this->addToAssertionCount(1);
        }

        // Single-INSERT create carries the domain.
        $withDomain = $companies->create(1, 'Initech', 'INITECH.com');
        self::assertSame('initech.com', $this->scalar('SELECT domain FROM 202_companies WHERE company_id=' . $withDomain));
    }

    public function testDetachMarkerLifecycleAgainstRealRows(): void
    {
        $companies = new MysqlCompanyRepository(self::$conn);
        $customers = new MysqlCustomerRepository(self::$conn);
        $crm = new MysqlCustomerCrmRepository(self::$conn, $customers, new MysqlCustomerFieldRepository(self::$conn));

        $companyId = $companies->create(1, 'Acme Corp', 'acme.com');

        // Fresh customer with a matching email domain auto-attaches on create.
        $autoId = $crm->upsert(1, ['customer_ref' => 'auto-1', 'email' => 'amy@acme.com']);
        $auto = $this->row('SELECT company, company_id FROM 202_customers WHERE customer_id=' . $autoId);
        self::assertSame($companyId, (int) $auto['company_id'], 'domain auto-attach must fire for a pristine customer');
        self::assertSame('Acme Corp', $auto['company'], 'the entity name is stamped, not a caller string');

        // Explicit detach writes the marker...
        $crm->upsert(1, ['customer_id' => $autoId, 'company' => '']);
        $detached = $this->row('SELECT company, company_id FROM 202_customers WHERE customer_id=' . $autoId);
        self::assertNull($detached['company_id']);
        self::assertSame('', $detached['company'], "explicit detach records the '' marker");

        // ...and a later email-bearing sync must NOT re-attach.
        $crm->upsert(1, ['customer_id' => $autoId, 'email' => 'amy@acme.com', 'first_name' => 'Amy']);
        self::assertNull($this->scalar('SELECT company_id FROM 202_customers WHERE customer_id=' . $autoId), 'detach must survive recurring syncs');

        // A pristine customer without company data stays NULL (still eligible).
        $pristineId = $crm->upsert(1, ['customer_ref' => 'pristine-1', 'first_name' => 'Bo']);
        self::assertNull($this->scalar('SELECT company FROM 202_customers WHERE customer_id=' . $pristineId));
    }

    public function testLinkSweepReconcileAndDeleteGuards(): void
    {
        $companies = new MysqlCompanyRepository(self::$conn);
        $companyId = $companies->create(1, 'Acme Corp');

        // Legacy-style row: an unstamped uncanonical string. It must block
        // deletion (uncanonical or not) BEFORE any attached rows exist, so
        // the stray guard specifically is what fires.
        self::$db->query("INSERT INTO 202_customers SET user_id=1, primary_ref='legacy-1', company='Acme  Corp', first_seen_time=1, last_activity_time=1, created_at=1, updated_at=1");
        try {
            $companies->delete(1, $companyId);
            self::fail('delete must be blocked by pending unstamped customers');
        } catch (\PHPUnit\Framework\AssertionFailedError $failed) {
            // A failed assertion is the test's verdict, never the error this catch is for.
            throw $failed;
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('pending entity linking', $e->getMessage());
        }

        // Sweep links the legacy row onto the SAME entity with the entity name.
        $linked = $companies->linkUnlinkedCustomers(1);
        self::assertSame(1, $linked);
        $legacy = $this->row("SELECT company, company_id FROM 202_customers WHERE primary_ref='legacy-1'");
        self::assertSame($companyId, (int) $legacy['company_id']);
        self::assertSame('Acme Corp', $legacy['company']);

        // A stamped row whose string drifted from the entity name is repaired
        // by the converge pass.
        self::$db->query("INSERT INTO 202_customers SET user_id=1, primary_ref='drift-1', company='ACME  CORP', company_id=$companyId, first_seen_time=1, last_activity_time=1, created_at=1, updated_at=1");
        self::assertSame(1, $companies->reconcileAttachedStrings());
        self::assertSame('Acme Corp', $this->scalar("SELECT company FROM 202_customers WHERE primary_ref='drift-1'"));

        // Now deletion is blocked by ATTACHED customers with the right message.
        try {
            $companies->delete(1, $companyId);
            self::fail('delete must be blocked by attached customers');
        } catch (\PHPUnit\Framework\AssertionFailedError $failed) {
            // A failed assertion is the test's verdict, never the error this catch is for.
            throw $failed;
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('attached customer', $e->getMessage());
        }
    }

    public function testCustomerMergeMovesLedgerAndFreesCompany(): void
    {
        $this->insertClick(3000);
        $this->insertClick(3001);
        p202RecordConversion(self::$db, $this->log(3000), \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID, '', true, '10.0', 'M-1', ['customer_ref' => 'merge-src', 'customer_crm' => ['company' => 'Solo Inc']], []);
        $dstLog = $this->log(3001);
        $dstLog['click_payout'] = '20.0';
        p202RecordConversion(self::$db, $dstLog, \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID, '', true, '20.0', 'M-2', ['customer_ref' => 'merge-dst'], []);

        $srcId = (int) $this->scalar("SELECT customer_id FROM 202_customers WHERE primary_ref='merge-src'");
        $dstId = (int) $this->scalar("SELECT customer_id FROM 202_customers WHERE primary_ref='merge-dst'");
        $companyId = (int) $this->scalar("SELECT company_id FROM 202_customers WHERE customer_id=$srcId");
        self::assertGreaterThan(0, $companyId);

        // Engagement history and personalization tokens must follow the merge.
        self::$db->query("INSERT INTO 202_engagement_events SET user_id=1, customer_id=$srcId, event_name='pricing_viewed', source='api', occurred_at=1700000000, created_at=1700000000");
        self::$db->query("INSERT INTO 202_personalization_tokens SET token_hash=UNHEX(SHA2('t',256)), user_id=1, customer_id=$srcId, created_at=1700000000, first_use_deadline=1700003600, replay_until=1702592000");

        // Pin acquisition/recency so the propagation is deterministic: the
        // SOURCE was acquired first and was active most recently.
        self::$db->query("UPDATE 202_customers SET first_seen_time=1600000000, first_click_id=3000, last_activity_time=1710000000 WHERE customer_id=$srcId");
        self::$db->query("UPDATE 202_customers SET first_seen_time=1650000000, first_click_id=3001, last_activity_time=1705000000 WHERE customer_id=$dstId");

        $customers = new MysqlCustomerRepository(self::$conn);
        $crm = new MysqlCustomerCrmRepository(self::$conn, $customers, new MysqlCustomerFieldRepository(self::$conn));
        $crm->merge(1, $srcId, $dstId);

        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM 202_engagement_events WHERE customer_id=$dstId"), 'engagement history follows the merge');
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM 202_personalization_tokens WHERE customer_id=$dstId"), 'personalization tokens follow the merge');

        // The target inherits the earliest acquisition (click + time) and the
        // freshest activity, so merged revenue attributes to the real
        // acquisition campaign/cohort and recency stays live.
        $dstAcq = $this->row("SELECT first_seen_time, first_click_id, last_activity_time FROM 202_customers WHERE customer_id=$dstId");
        self::assertSame(1600000000, (int) $dstAcq['first_seen_time'], 'earliest acquisition time wins');
        self::assertSame(3000, (int) $dstAcq['first_click_id'], 'acquisition click follows the earlier first-seen');
        self::assertSame(1710000000, (int) $dstAcq['last_activity_time'], 'freshest activity wins');

        // Ledger re-parented, target reconciled from the ledger, source zeroed
        // and detached — so its (now empty) company is deletable.
        self::assertSame(2, (int) $this->scalar("SELECT COUNT(*) FROM 202_revenue_events WHERE customer_id=$dstId"));
        $dst = $this->row("SELECT order_count, total_revenue FROM 202_customers WHERE customer_id=$dstId");
        self::assertSame(2, (int) $dst['order_count']);
        self::assertSame(30.0, (float) $dst['total_revenue']);
        $src = $this->row("SELECT merged_into_customer_id, company_id, total_revenue FROM 202_customers WHERE customer_id=$srcId");
        self::assertSame($dstId, (int) $src['merged_into_customer_id']);
        self::assertNull($src['company_id']);

        (new MysqlCompanyRepository(self::$conn))->delete(1, $companyId);
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM 202_companies WHERE company_id=$companyId"));
    }

    public function testSubscriptionReassignmentReconcilesBothOwners(): void
    {
        $customers = new MysqlCustomerRepository(self::$conn);
        $crm = new MysqlCustomerCrmRepository(self::$conn, $customers, new MysqlCustomerFieldRepository(self::$conn));
        $subs = new \Prosper202\Ltv\MysqlSubscriptionRepository(self::$conn, $customers);

        $aId = $crm->upsert(1, ['customer_ref' => 'sub-owner-a']);
        $bId = $crm->upsert(1, ['customer_ref' => 'sub-owner-b']);

        $subs->upsert(1, ['external_sub_id' => 'SUB-1', 'amount' => 30.0, 'customer_id' => $aId]);
        self::assertSame(30.0, (float) $this->scalar("SELECT mrr FROM 202_customers WHERE customer_id=$aId"));

        // Reassign the same subscription to customer B: A must not keep the
        // moved MRR until a maintenance sweep happens by.
        $subs->upsert(1, ['external_sub_id' => 'SUB-1', 'amount' => 30.0, 'customer_id' => $bId]);
        $a = $this->row("SELECT mrr, active_subscription_count FROM 202_customers WHERE customer_id=$aId");
        $b = $this->row("SELECT mrr, active_subscription_count FROM 202_customers WHERE customer_id=$bId");
        self::assertSame(0.0, (float) $a['mrr'], 'previous owner is reconciled immediately');
        self::assertSame(0, (int) $a['active_subscription_count']);
        self::assertSame(30.0, (float) $b['mrr']);
        self::assertSame(1, (int) $b['active_subscription_count']);
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM 202_subscriptions'), 'still one subscription');
    }

    /**
     * POST /ltv/subscriptions answers snake_case ids, the v3 convention; it
     * answered only subscriptionId and customerId, which a client written
     * to that convention read as null. The
     * camelCase keys stay, deprecated, until 1.9.85.
     */
    public function testASubscriptionUpsertAnswersItsIdsInSnakeCase(): void
    {
        $ltv = new \Api\V3\Controllers\LtvController(self::$db, 1);
        $customer = (int) $ltv->upsertCustomer(['customer_ref' => 'snake-ids'])['data']['customer_id'];
        $answer = $ltv->upsertSubscription(['customer_id' => $customer, 'external_sub_id' => 'SUB-SNAKE', 'amount' => 19])['data'];
        $id = (int) $this->scalar("SELECT subscription_id FROM 202_subscriptions WHERE external_sub_id = 'SUB-SNAKE'");

        self::assertSame(
            ['subscription_id' => $id, 'customer_id' => $customer, 'subscriptionId' => $id, 'customerId' => $customer],
            $answer
        );
    }

    public function testCustomerDetailEventsCarrySubscriptionPlanName(): void
    {
        $customers = new MysqlCustomerRepository(self::$conn);
        $crm = new MysqlCustomerCrmRepository(self::$conn, $customers, new MysqlCustomerFieldRepository(self::$conn));
        $subs = new \Prosper202\Ltv\MysqlSubscriptionRepository(self::$conn, $customers);

        $customerId = $crm->upsert(1, ['customer_ref' => 'plan-name-1']);
        $subs->upsert(1, ['external_sub_id' => 'SUB-PLAN', 'plan_name' => 'Scale Plan (Monthly)', 'amount' => 299.0, 'customer_id' => $customerId]);
        $subscriptionId = (int) $this->scalar("SELECT subscription_id FROM 202_subscriptions WHERE external_sub_id='SUB-PLAN'");

        // A renewal from the subscription and a direct one-off purchase.
        $customers->insertRevenueEvent(1, $customerId, [
            'event_type' => 'renewal', 'amount' => 299.0, 'currency' => 'USD',
            'occurred_at' => 1700000200, 'source' => 'subscription',
            'subscription_id' => $subscriptionId, 'idempotency_key' => 'plan-renewal-1',
        ], 1700000200);
        $customers->insertRevenueEvent(1, $customerId, [
            'event_type' => 'purchase', 'amount' => 10.0, 'currency' => 'USD',
            'occurred_at' => 1700000100, 'source' => 'api', 'idempotency_key' => 'plan-direct-1',
        ], 1700000100);

        $events = $crm->get(1, $customerId)['recent_events'];
        self::assertCount(2, $events);
        self::assertSame('Scale Plan (Monthly)', $events[0]['plan_name'], 'subscription-sourced events resolve their plan');
        self::assertNull($events[1]['plan_name'], 'direct purchases keep flowing with a NULL plan');
    }

    public function testWebhookDeliveryClaimPreventsDoubleSend(): void
    {
        self::$db->query('TRUNCATE TABLE 202_ltv_webhooks');
        self::$db->query('TRUNCATE TABLE 202_delivery_receivers');
        self::$db->query('TRUNCATE TABLE 202_outbox');
        self::$db->query("INSERT INTO 202_outbox
            SET channel='webhook', message_id='msg_1', endpoint_id=1, user_id=1, event_name='revenue.recorded', payload='{}',
                status='pending', attempts=0, next_attempt_at=1700000000, created_at=1700000000, updated_at=1700000000");
        $deliveryId = (int) $this->scalar('SELECT delivery_id FROM 202_outbox LIMIT 1');

        $repo = new \Prosper202\Delivery\Outbox(self::$conn);

        // First worker wins the claim; an overlapping worker must lose it.
        self::assertSame(1700000400, $repo->claim(1, $deliveryId, 1700000100));
        self::assertNull($repo->claim(1, $deliveryId, 1700000100), 'second claim within the window must lose');

        // After the claim window lapses (crashed worker), it is claimable again.
        self::assertSame(1700000701, $repo->claim(1, $deliveryId, 1700000100 + 301));
    }

    public function testNegativePayoutConversionLedgersAsAdjustment(): void
    {
        $this->insertClick(5000);
        $this->insertClick(5001);
        $log = $this->log(5000);
        $log['click_payout'] = '-7.5';
        p202RecordConversion(self::$db, $log, \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID, '', true, '-7.5', 'NEG-1', ['customer_ref' => 'neg-1'], []);

        $event = $this->row("SELECT conv_id, event_type, amount FROM 202_revenue_events WHERE event_type='adjustment' LIMIT 1");
        self::assertNotNull($event, 'a negative payout must not ledger as a purchase');
        self::assertSame(-7.5, (float) $event['amount']);
        $c = $this->row("SELECT customer_id, order_count, total_revenue FROM 202_customers WHERE primary_ref='neg-1'");
        self::assertSame(0, (int) $c['order_count'], 'negative money never counts an order');
        self::assertSame(-7.5, (float) $c['total_revenue']);
        $customerId = (int) $c['customer_id'];

        // A real purchase for the same customer, then void the negative
        // conversion: its 'void-nc:' marker must not subtract the real order
        // — neither on the immediate path nor when reconciled from scratch.
        p202RecordConversion(self::$db, $this->log(5001), \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID, '', true, '10.0', 'NEG-REAL', ['customer_ref' => 'neg-1'], []);
        $customers = new MysqlCustomerRepository(self::$conn);
        $crm = new MysqlCustomerCrmRepository(self::$conn, $customers, new MysqlCustomerFieldRepository(self::$conn));
        (new \Prosper202\Conversion\MysqlConversionRepository(self::$conn))->softDelete((int) $event['conv_id'], 1);

        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM 202_revenue_events WHERE external_ref LIKE 'void-nc:conv:%'"), 'a non-order void carries the void-nc marker');
        self::assertSame(1, (int) $this->scalar("SELECT order_count FROM 202_customers WHERE customer_id=$customerId"), 'the real order survives the void');

        $crm->reconcileCustomer(1, $customerId, 1700001000);
        $after = $this->row("SELECT order_count, total_revenue FROM 202_customers WHERE customer_id=$customerId");
        self::assertSame(1, (int) $after['order_count'], 'ledger reconcile must agree with the live path');
        self::assertSame(10.0, (float) $after['total_revenue'], 'the voided negative payout nets out');
    }

    public function testSoftDeleteNetsLineItemsOutOfProductRevenue(): void
    {
        $this->insertClick(5100);
        $res = p202RecordConversion(self::$db, $this->log(5100), \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID, '', true, '10.0', 'DEL-1', ['customer_ref' => 'del-1'], [
            ['sku' => 'SKU-D', 'name' => 'Widget', 'quantity' => 2, 'unit_price' => 5.0, 'amount' => 10.0],
        ]);
        $convId = (int) $res['conv_id'];

        $repo = new \Prosper202\Conversion\MysqlConversionRepository(self::$conn);
        $repo->softDelete($convId, 1);

        $c = $this->row("SELECT order_count, total_revenue FROM 202_customers WHERE primary_ref='del-1'");
        self::assertSame(0, (int) $c['order_count']);
        self::assertSame(0.0, (float) $c['total_revenue']);
        // The void event carries mirrored negated items (amount AND
        // quantity), so product revenue and units net to zero exactly like
        // the customer totals.
        self::assertSame(2, (int) $this->scalar('SELECT COUNT(*) FROM 202_revenue_line_items'));
        self::assertSame(0.0, (float) $this->scalar('SELECT COALESCE(SUM(amount),0) FROM 202_revenue_line_items'));
        self::assertSame(0.0, (float) $this->scalar('SELECT COALESCE(SUM(quantity),0) FROM 202_revenue_line_items'));

        // The product report agrees: units/revenue netted, and the void
        // event is not counted as another order.
        $breakdown = (new \Prosper202\Ltv\MysqlLtvRepository(self::$conn))->breakdown(new \Prosper202\Ltv\LtvQuery(1), 'product', 50, 0);
        self::assertCount(1, $breakdown);
        self::assertSame(1, (int) $breakdown[0]['orders'], 'the void adjustment is not an order');
        self::assertSame(0.0, (float) $breakdown[0]['units']);
        self::assertSame(0.0, (float) $breakdown[0]['total_revenue']);

        // Idempotent: a second delete adds nothing.
        $repo->softDelete($convId, 1);
        self::assertSame(2, (int) $this->scalar('SELECT COUNT(*) FROM 202_revenue_line_items'));
    }

    /**
     * A caller's idempotency key is compared exactly: `Order-A` and
     * `order-a` are two requests. Under the table's case-insensitive
     * collation the second was a replay of the first and its revenue was
     * dropped (CLAUDE.md #17).
     */
    public function testIdempotencyKeysThatDifferOnlyInCaseAreTwoEvents(): void
    {
        $customers = new MysqlCustomerRepository(self::$conn);
        $customerId = $customers->resolveOrCreateByAlias(1, 'custom', 'case-keys', [], null, 1700000000);
        $event = static fn (string $key, float $amount): array => [
            'event_type' => 'purchase', 'amount' => $amount, 'currency' => 'USD',
            'occurred_at' => 1700000000, 'source' => 'api', 'idempotency_key' => $key,
        ];

        $upper = $customers->insertRevenueEvent(1, $customerId, $event('Order-A', 10.0), 1700000000);
        $lower = $customers->insertRevenueEvent(1, $customerId, $event('order-a', 7.0), 1700000000);

        self::assertTrue($upper['inserted']);
        self::assertTrue($lower['inserted'], 'order-a is not a replay of Order-A');
        self::assertNotSame($upper['eventId'], $lower['eventId']);
        $found = $customers->findEventByIdempotencyKey(1, 'order-a');
        self::assertNotNull($found);
        self::assertSame(
            ['event_id' => $lower['eventId'], 'customer_id' => $customerId, 'amount' => '7.00000'],
            array_intersect_key($found, ['event_id' => true, 'customer_id' => true, 'amount' => true])
        );
        self::assertSame(17.0, (float) $this->scalar("SELECT SUM(amount) FROM 202_revenue_events WHERE user_id=1 AND idempotency_key IN ('Order-A', 'order-a')"));

        $replay = $customers->insertRevenueEvent(1, $customerId, $event('order-a', 7.0), 1700000000);
        self::assertFalse($replay['inserted'], 'each still deduplicates against itself');
        self::assertSame($lower['eventId'], $replay['eventId']);
    }

    /** External ids the merchant or billing system chose are compared exactly, like idempotency keys. */
    public function testExternalIdsThatDifferOnlyInCaseAreTwoRecords(): void
    {
        $customers = new MysqlCustomerRepository(self::$conn);
        $customerId = $customers->resolveOrCreateByAlias(1, 'custom', 'case-ext', [], null, 1700000000);
        $subs = new \Prosper202\Ltv\MysqlSubscriptionRepository(self::$conn, $customers);

        $upper = $subs->upsert(1, ['external_sub_id' => 'sub_Ab1', 'amount' => 30.0, 'customer_id' => $customerId]);
        $lower = $subs->upsert(1, ['external_sub_id' => 'sub_ab1', 'amount' => 10.0, 'customer_id' => $customerId]);
        self::assertNotSame($upper['subscriptionId'], $lower['subscriptionId'], 'sub_ab1 is not an update of sub_Ab1');
        self::assertSame(2, (int) $this->scalar("SELECT COUNT(*) FROM 202_subscriptions WHERE user_id=1 AND external_sub_id IN ('sub_Ab1', 'sub_ab1')"));
        self::assertSame($lower['subscriptionId'], $subs->upsert(1, ['external_sub_id' => 'sub_ab1', 'amount' => 12.0, 'customer_id' => $customerId])['subscriptionId'], 'and each still upserts itself');

        $a = $customers->upsertProduct(1, ['external_product_id' => 'Var-9'], 'USD', 1700000000);
        $b = $customers->upsertProduct(1, ['external_product_id' => 'var-9'], 'USD', 1700000000);
        self::assertNotSame($a, $b, 'var-9 is not Var-9');
        self::assertSame($b, $customers->upsertProduct(1, ['external_product_id' => 'var-9'], 'USD', 1700000000));
    }

    public function testRefundLineItemsStoreNegativeAmounts(): void
    {
        $customers = new MysqlCustomerRepository(self::$conn);
        $customerId = $customers->resolveOrCreateByAlias(1, 'custom', 'refund-items', [], null, 1700000000);

        $event = $customers->insertRevenueEvent(1, $customerId, [
            'event_type' => 'refund', 'amount' => -12.0, 'currency' => 'USD',
            'occurred_at' => 1700000000, 'source' => 'api', 'idempotency_key' => 'ref-li-1',
        ], 1700000000);
        // The caller sent the item POSITIVE (unit price x quantity) — the
        // event's negative amount decides the stored sign of amount AND
        // quantity, so unit sums net like revenue sums.
        $customers->insertLineItems(1, $event['eventId'], [
            ['sku' => 'SKU-R', 'name' => 'Widget', 'quantity' => 1, 'unit_price' => 12.0, 'amount' => 12.0],
        ], 'USD', 1700000000, -12.0);

        self::assertSame(-12.0, (float) $this->scalar('SELECT SUM(amount) FROM 202_revenue_line_items WHERE event_id=' . (int) $event['eventId']));
        self::assertSame(-1.0, (float) $this->scalar('SELECT SUM(quantity) FROM 202_revenue_line_items WHERE event_id=' . (int) $event['eventId']));
    }

    public function testTrialSubscriptionGainsMrrOnFirstRenewal(): void
    {
        $customers = new MysqlCustomerRepository(self::$conn);
        $crm = new MysqlCustomerCrmRepository(self::$conn, $customers, new MysqlCustomerFieldRepository(self::$conn));
        $subs = new \Prosper202\Ltv\MysqlSubscriptionRepository(self::$conn, $customers);

        $customerId = $crm->upsert(1, ['customer_ref' => 'trial-1']);
        $subs->upsert(1, ['external_sub_id' => 'SUB-TRIAL', 'amount' => 30.0, 'status' => 'trialing', 'customer_id' => $customerId]);
        self::assertSame(0.0, (float) $this->scalar("SELECT mrr FROM 202_subscriptions WHERE external_sub_id='SUB-TRIAL'"), 'trials carry no MRR');

        // First paid renewal converts the trial: active AND carrying MRR.
        $first = $subs->recordEvent(1, 'SUB-TRIAL', 'renewal', ['idempotency_key' => 'trial-renew-1']);
        self::assertTrue($first['inserted']);
        self::assertTrue($first['changed']);
        $row = $this->row("SELECT status, mrr FROM 202_subscriptions WHERE external_sub_id='SUB-TRIAL'");
        self::assertSame('active', $row['status']);
        self::assertSame(30.0, (float) $row['mrr'], 'conversion from trial must set the recurring figure');
        self::assertSame(30.0, (float) $this->scalar("SELECT mrr FROM 202_customers WHERE customer_id=$customerId"), 'customer rollup sees the converted MRR');

        // A billing-system retry of the same renewal is an idempotent no-op
        // and must report changed=false so no webhook re-fires.
        $replay = $subs->recordEvent(1, 'SUB-TRIAL', 'renewal', ['idempotency_key' => 'trial-renew-1']);
        self::assertFalse($replay['inserted']);
        self::assertFalse($replay['changed'], 'a replayed renewal changes nothing downstream');
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM 202_revenue_events WHERE subscription_id IS NOT NULL"), 'one ledger event for one renewal');

        // Same for cancel: the first one changes state, the repeat does not.
        $cancel = $subs->recordEvent(1, 'SUB-TRIAL', 'cancel', []);
        self::assertTrue($cancel['changed']);
        $again = $subs->recordEvent(1, 'SUB-TRIAL', 'cancel', []);
        self::assertFalse($again['changed'], 'a repeat cancel is a no-op');
    }

    public function testSubscriptionIdempotencyKeysAreScopedPerSubscriptionAndEvent(): void
    {
        $customers = new MysqlCustomerRepository(self::$conn);
        $crm = new MysqlCustomerCrmRepository(self::$conn, $customers, new MysqlCustomerFieldRepository(self::$conn));
        $subs = new \Prosper202\Ltv\MysqlSubscriptionRepository(self::$conn, $customers);

        $customerId = $crm->upsert(1, ['customer_ref' => 'scoped-key-1']);

        // The account already spent this key on the /ltv/revenue surface
        // (stored verbatim, account-wide uniqueness on (user_id, key)).
        $customers->insertRevenueEvent(1, $customerId, [
            'event_type' => 'one_time', 'amount' => 5.0, 'currency' => 'USD',
            'occurred_at' => 1700000000, 'source' => 'api', 'idempotency_key' => 'shared-key-1',
        ], 1700000000);

        $subs->upsert(1, ['external_sub_id' => 'SUB-SCOPED', 'amount' => 20.0, 'status' => 'active', 'customer_id' => $customerId]);

        // A renewal reusing the same caller key must NOT read as a replay of
        // the unrelated revenue event: the period advances and MRR flows.
        $renewal = $subs->recordEvent(1, 'SUB-SCOPED', 'renewal', ['idempotency_key' => 'shared-key-1']);
        self::assertTrue($renewal['inserted'], 'a revenue-surface key must not swallow a subscription renewal');
        self::assertTrue($renewal['changed']);
        $stored = (string) $this->scalar('SELECT idempotency_key FROM 202_revenue_events WHERE event_id=' . (int) $renewal['eventId']);
        self::assertSame('sub:' . $renewal['subscriptionId'] . ':renewal:key:shared-key-1', $stored, 'caller keys are stored scoped');

        // Replaying the SAME renewal with the same key still dedupes.
        $replay = $subs->recordEvent(1, 'SUB-SCOPED', 'renewal', ['idempotency_key' => 'shared-key-1']);
        self::assertFalse($replay['inserted']);
        self::assertFalse($replay['changed']);
        self::assertSame($renewal['eventId'], $replay['eventId']);

        // A refund with the same key is a DIFFERENT event, not a replay of
        // the renewal (per-event scoping), and oversized keys hash instead of
        // overflowing the varchar(191) column.
        $refund = $subs->recordEvent(1, 'SUB-SCOPED', 'refund', ['idempotency_key' => 'shared-key-1', 'amount' => 20.0]);
        self::assertTrue($refund['inserted'], 'same key on a different event type is a new event');
        $longKey = str_repeat('k', 200);
        $long = $subs->recordEvent(1, 'SUB-SCOPED', 'renewal', ['idempotency_key' => $longKey]);
        self::assertTrue($long['inserted']);
        $storedLong = (string) $this->scalar('SELECT idempotency_key FROM 202_revenue_events WHERE event_id=' . (int) $long['eventId']);
        self::assertSame('sub:' . $long['subscriptionId'] . ':renewal:keyh:' . hash('sha256', $longKey), $storedLong);
        $longReplay = $subs->recordEvent(1, 'SUB-SCOPED', 'renewal', ['idempotency_key' => $longKey]);
        self::assertFalse($longReplay['inserted'], 'hashed long keys still dedupe deterministically');
    }

    public function testSubscriptionTransactionIdFallbackKeyHashesWhenOversized(): void
    {
        $customers = new MysqlCustomerRepository(self::$conn);
        $crm = new MysqlCustomerCrmRepository(self::$conn, $customers, new MysqlCustomerFieldRepository(self::$conn));
        $subs = new \Prosper202\Ltv\MysqlSubscriptionRepository(self::$conn, $customers);

        $customerId = $crm->upsert(1, ['customer_ref' => 'txid-fallback-1']);
        $subs->upsert(1, ['external_sub_id' => 'SUB-TXID', 'amount' => 20.0, 'status' => 'active', 'customer_id' => $customerId]);

        // No explicit idempotency_key: the transaction_id is the natural key. A
        // billing id near the ledger's 255-char transaction_id limit must not
        // overflow idempotency_key's varchar(191) and fail the renewal insert.
        $longTxn = str_repeat('T', 240);
        $renewal = $subs->recordEvent(1, 'SUB-TXID', 'renewal', ['transaction_id' => $longTxn]);
        self::assertTrue($renewal['inserted'], 'an oversized transaction id must still record the renewal');
        $stored = (string) $this->scalar('SELECT idempotency_key FROM 202_revenue_events WHERE event_id=' . (int) $renewal['eventId']);
        self::assertSame('sub:' . $renewal['subscriptionId'] . ':renewal:txnh:' . hash('sha256', $longTxn), $stored);
        self::assertTrue(strlen($stored) <= 191, 'the stored key fits the varchar(191) column');

        // The same transaction id replays deterministically (still dedupes).
        $replay = $subs->recordEvent(1, 'SUB-TXID', 'renewal', ['transaction_id' => $longTxn]);
        self::assertFalse($replay['inserted'], 'hashed transaction-id keys still dedupe');
        self::assertSame($renewal['eventId'], $replay['eventId']);

        // A short transaction id keeps the plain, un-hashed scoped format.
        $short = $subs->recordEvent(1, 'SUB-TXID', 'renewal', ['transaction_id' => 'TXN-SHORT']);
        self::assertTrue($short['inserted']);
        $storedShort = (string) $this->scalar('SELECT idempotency_key FROM 202_revenue_events WHERE event_id=' . (int) $short['eventId']);
        self::assertSame('sub:' . $short['subscriptionId'] . ':renewal:TXN-SHORT', $storedShort);
    }

    public function testRequiredCustomFieldsAreEnforcedOnCustomerSaves(): void
    {
        $customers = new MysqlCustomerRepository(self::$conn);
        $fields = new MysqlCustomerFieldRepository(self::$conn);
        $crm = new MysqlCustomerCrmRepository(self::$conn, $customers, $fields);

        $fields->create(1, ['field_key' => 'plan_tier', 'label' => 'Plan Tier', 'field_type' => 'text', 'is_required' => true]);

        // A save that omits the required field is rejected — and because the
        // whole upsert is one transaction, the freshly created customer rolls
        // back with it (no partial record).
        try {
            $crm->upsert(1, ['customer_ref' => 'req-1', 'first_name' => 'Ada']);
            self::fail('a save omitting a required custom field must be rejected');
        } catch (\PHPUnit\Framework\AssertionFailedError $failed) {
            // A failed assertion is the test's verdict, never the error this catch is for.
            throw $failed;
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('required', $e->getMessage());
        }
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM 202_customers WHERE primary_ref='req-1'"), 'rejected save leaves no partial record');

        // Supplying it succeeds and stores the value.
        $id = $crm->upsert(1, ['customer_ref' => 'req-1', 'custom_fields' => ['plan_tier' => 'gold']]);
        self::assertSame('gold', $this->scalar('SELECT value_text FROM 202_customer_field_values WHERE customer_id=' . $id));

        // A later partial update that doesn't touch the field still passes —
        // the required value is already stored.
        $crm->upsert(1, ['customer_id' => $id, 'first_name' => 'Ada']);
        self::assertSame('Ada', $this->scalar('SELECT first_name FROM 202_customers WHERE customer_id=' . $id));

        // Clearing the required field to blank is rejected (it would delete the
        // stored value), and the existing value survives the rejected save.
        try {
            $crm->upsert(1, ['customer_id' => $id, 'custom_fields' => ['plan_tier' => '']]);
            self::fail('clearing a required field must be rejected');
        } catch (\PHPUnit\Framework\AssertionFailedError $failed) {
            // A failed assertion is the test's verdict, never the error this catch is for.
            throw $failed;
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('required', $e->getMessage());
        }
        self::assertSame('gold', $this->scalar('SELECT value_text FROM 202_customer_field_values WHERE customer_id=' . $id), 'the required value survives the rejected clear');
    }

    public function testPersonalizationMintRespectsAliasType(): void
    {
        $customers = new MysqlCustomerRepository(self::$conn);
        $merchant = $customers->resolveOrCreateByAlias(1, 'merchant_id', '123', [], null, 1700000000);
        $custom = $customers->resolveOrCreateByAlias(1, 'custom', '123', [], null, 1700000000);
        self::assertNotSame($merchant, $custom, 'the same value under different types is two identities');

        $link = (new IdentityKeys(self::$conn))->forUser(1)['link'];
        $sig = static fn (string $canonical): string => \Prosper202\Identity\CustomerId::sign($link, $canonical);
        $p13n = new \Prosper202\Ltv\MysqlPersonalizationRepository(self::$conn);
        $merchantRef = ['cust' => '123', 'cust_type' => 'merchant_id'];
        self::assertSame(
            $merchant,
            $p13n->resolveVisitorCustomer(1, $merchantRef + ['cust_sig' => $sig('merchant_id:123')], 0, true)
        );
        self::assertSame(
            $custom,
            $p13n->resolveVisitorCustomer(1, ['cust' => '123', 'cust_sig' => $sig('custom:123')], 0, true),
            'untyped refs default to custom, like ingest'
        );
        self::assertNull(
            $p13n->resolveVisitorCustomer(1, ['cust' => '123', 'cust_type' => 'bogus', 'cust_sig' => $sig('custom:123')], 0, true),
            'unknown types resolve nobody'
        );
        self::assertNull($p13n->resolveVisitorCustomer(1, ['cust' => '123'], 0, true), 'an unsigned ref resolves nobody');
        self::assertNull(
            $p13n->resolveVisitorCustomer(1, $merchantRef + ['cust_sig' => $sig('custom:123')], 0, true),
            'a signature of the custom id does not vouch for the merchant id'
        );
    }

    /**
     * Erasing a customer reaches the identity graph (plan §7.2): the signal
     * the customer's id became, and every observation of it, are gone, so the
     * id no longer maps to a visitor key; the merge it caused keeps its row
     * (the worker's re-queue) but loses the hash. Another customer's signal,
     * and a signal of another kind, are untouched.
     */
    public function testEraseRemovesTheCustomersIdentitySignals(): void
    {
        foreach (['signals', 'observations', 'merges', 'keys'] as $table) {
            self::$db->query('TRUNCATE TABLE 202_identity_' . $table);
        }
        $customers = new MysqlCustomerRepository(self::$conn);
        $erased = $customers->resolveOrCreateByAlias(1, 'merchant_id', 'm-100', [], null, 1700000000);
        $customers->addAlias(1, $erased, 'email_md5', str_repeat('ab', 16), 1700000000);
        $kept = $customers->resolveOrCreateByAlias(1, 'merchant_id', 'm-200', [], null, 1700000000);

        $hashKey = (new IdentityKeys(self::$conn))->forUser(1)['hash'];
        $hash = static fn (string $canonical, SignalType $type = SignalType::CUSTOMER): string
            => IdentityGraph::hash($hashKey, new IdentitySignal($type, $canonical));
        $signals = [
            'erased-merchant' => $hash('merchant_id:m-100'),
            'erased-email' => $hash('email_md5:' . str_repeat('ab', 16)),
            'kept' => $hash('merchant_id:m-200'),
        ];
        $cookie = $hash('merchant_id:m-100', SignalType::VISITOR_COOKIE);
        $clickId = 9100;
        foreach ($signals + ['cookie' => $cookie] as $name => $h) {
            $type = $name === 'cookie' ? 'vid' : 'cust';
            self::$db->query(
                'INSERT INTO 202_identity_signals (user_id, signal_type, signal_hash, visitor_key, merges, created_at)'
                . " VALUES (1, '$type', '$h', 5, 0, 1700000000)"
            );
            self::$db->query(
                'INSERT INTO 202_identity_observations (click_id, signal_type, signal_hash, observed_at)'
                . ' VALUES (' . ($clickId++) . ", '$type', '$h', 1700000000)"
            );
        }
        self::$db->query(
            'INSERT INTO 202_identity_merges'
            . ' (user_id, from_key, into_key, click_id, signal_type, signal_hash, merged_at)'
            . " VALUES (1, 6, 5, 9100, 'cust', '{$signals['erased-merchant']}', 1700000000)"
        );

        $crm = new MysqlCustomerCrmRepository($conn = self::$conn, $customers, new MysqlCustomerFieldRepository($conn));
        $crm->erase(1, $erased);

        $count = fn (string $table, string $where): string
            => (string) $this->scalar("SELECT COUNT(*) FROM $table WHERE $where");
        foreach (['erased-merchant', 'erased-email'] as $name) {
            $h = $signals[$name];
            self::assertSame('0', $count('202_identity_signals', "signal_hash = '$h'"), "the $name signal is gone");
            self::assertSame('0', $count('202_identity_observations', "signal_hash = '$h'"), "its observations too");
        }
        $merge = $this->row('SELECT signal_hash, requeued_at FROM 202_identity_merges WHERE click_id = 9100');
        self::assertSame('erased', $merge['signal_hash'] ?? null, 'the merge row stays, without the hash');
        self::assertIsArray($merge, 'the merge row is still there');
        self::assertArrayHasKey('requeued_at', $merge);
        self::assertNull($merge['requeued_at'], 'and its re-queue is still pending');
        $signal = static fn (string $h): string => "signal_hash = '$h'";
        self::assertSame('1', $count('202_identity_signals', $signal($signals['kept'])), 'the other customer stays');
        self::assertSame('1', $count('202_identity_signals', $signal($cookie)), 'another kind of signal stays');
        self::assertSame('2', $count('202_identity_observations', '1'), 'only the erased observations went');
        self::assertSame('0', $count('202_customer_aliases', "customer_id = $erased"), 'the aliases are gone too');
        self::assertSame('1', $count('202_customer_aliases', "customer_id = $kept"));
    }

    /**
     * The DELETE previews (`?dry_run=1` on the /ltv deletes) read through
     * the same repositories the deletes write through. Each preview's answer
     * is checked here against what its delete then actually does, on real
     * rows: the counts it reports are the rows that go (or stay), and a
     * refusal it reports is the delete's own.
     */
    public function testDeletePreviewsReportWhatTheDeletesThenDo(): void
    {
        foreach (['202_ltv_webhooks', '202_outbox', '202_ltv_webhook_deliveries'] as $table) {
            self::$db->query('TRUNCATE TABLE ' . $table);
        }
        $customers = new MysqlCustomerRepository(self::$conn);
        $fields = new MysqlCustomerFieldRepository(self::$conn);
        $crm = new MysqlCustomerCrmRepository(self::$conn, $customers, $fields);
        $fields->create(1, ['field_key' => 'plan', 'field_type' => 'text']);

        // Customer erasure: what goes and what stays, per table.
        $id = $crm->upsert(1, ['customer_ref' => 'preview-1', 'email' => 'p@example.com', 'custom_fields' => ['plan' => 'pro']]);
        $customers->addAlias(1, $id, 'esp_id', 'E-1', 1700000000);
        $other = $crm->upsert(1, ['customer_ref' => 'preview-2', 'custom_fields' => ['plan' => 'free']]);
        $customers->insertRevenueEvent(1, $id, ['event_type' => 'purchase', 'amount' => 10.0, 'currency' => 'USD', 'occurred_at' => 1700000000, 'source' => 'api'], 1700000000);
        self::$db->query("INSERT INTO 202_personalization_tokens SET token_hash=UNHEX(SHA2('preview',256)), user_id=1, customer_id=$id, created_at=1700000000, first_use_deadline=1700003600, replay_until=1702592000");

        $preview = [];
        foreach ($crm->erasurePreview(1, $id) as $row) {
            $preview[$row['resource']] = [$row['action'], $row['count']];
        }
        self::assertSame([
            'offer-decisions' => ['delete', 0],
            'customer-aliases' => ['delete', 2],
            'personalization-tokens' => ['delete', 1],
            'customer-field-values' => ['delete', 1],
            'engagement-events' => ['delete', 0],
            'revenue-events' => ['kept', 1],
            'subscriptions' => ['kept', 0],
        ], $preview);
        $crm->erase(1, $id);
        $count = fn (string $table, int $customer): int
            => (int) $this->scalar("SELECT COUNT(*) FROM $table WHERE customer_id = $customer AND user_id = 1");
        self::assertSame(0, $count('202_customer_aliases', $id));
        self::assertSame(0, $count('202_personalization_tokens', $id));
        self::assertSame(0, $count('202_customer_field_values', $id));
        self::assertSame(1, $count('202_revenue_events', $id), 'the money the preview said stays, stays');
        self::assertSame(1, $count('202_customer_field_values', $other), 'another customer is untouched');

        // Alias lookup is scoped like deleteAlias(): another customer's
        // alias id is not found through this customer.
        $otherAlias = (int) $this->scalar("SELECT alias_id FROM 202_customer_aliases WHERE customer_id = $other");
        self::assertNull($customers->findAlias(1, $id, $otherAlias));
        self::assertSame('preview-2', $customers->findAlias(1, $other, $otherAlias)['alias_value'] ?? null);

        // Company: the preview's refusal is the delete's refusal.
        $companies = new MysqlCompanyRepository(self::$conn);
        $busy = $companies->create(1, 'Busy Co');
        $crm->upsert(1, ['customer_id' => $other, 'company' => 'Busy Co']);
        $refusal = $companies->deleteRefusal(1, $busy, 'Busy Co');
        self::assertNotNull($refusal);
        try {
            $companies->delete(1, $busy);
            self::fail('a company with a customer attached must not delete');
        } catch (\PHPUnit\Framework\AssertionFailedError $failed) {
            // A failed assertion is the test's verdict, never the error this catch is for.
            throw $failed;
        } catch (\RuntimeException $e) {
            self::assertSame($refusal, $e->getMessage(), 'the preview reports the delete\'s own refusal');
        }
        $empty = $companies->create(1, 'Empty Co');
        self::assertNull($companies->deleteRefusal(1, $empty, 'Empty Co'));
        $companies->delete(1, $empty);
        self::assertNull($companies->get(1, $empty));

        // Field: the values it counts are the values the delete removes.
        $plan = $fields->findByKey(1, 'plan');
        self::assertNotNull($plan);
        $fieldId = (int) $plan['field_id'];
        self::assertSame('plan', $fields->get(1, $fieldId)['field_key'] ?? null);
        self::assertNull($fields->get(2, $fieldId), 'another account does not see it');
        self::assertSame(1, $fields->valueCount(1, $fieldId), 'the erased customer\'s value is already gone');
        $fields->delete(1, $fieldId);
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM 202_customer_field_values WHERE field_id = $fieldId"));

        // Webhook: never the secret, and the deliveries it counts go with it.
        $webhooks = new \Prosper202\Ltv\MysqlWebhookRepository(self::$conn);
        $hook = $webhooks->create(1, 'https://hooks.example.com/p', ['revenue.recorded'])['webhookId'];
        $webhooks->enqueue(1, 'revenue.recorded', ['event_id' => 1]);
        $webhooks->enqueue(1, 'revenue.recorded', ['event_id' => 2]);
        $row = $webhooks->get(1, $hook);
        self::assertIsArray($row);
        self::assertArrayNotHasKey('webhook_secret', $row);
        self::assertSame(['pending' => 2], $webhooks->deliveryCounts(1, $hook));
        $webhooks->delete(1, $hook);
        self::assertNull($webhooks->get(1, $hook));
        self::assertSame([], $webhooks->deliveryCounts(1, $hook));
    }

    /** An account whose identity keys were never minted erases without minting them. */
    public function testEraseMintsNoIdentityKeys(): void
    {
        self::$db->query('TRUNCATE TABLE 202_identity_keys');
        $customers = new MysqlCustomerRepository(self::$conn);
        $id = $customers->resolveOrCreateByAlias(1, 'custom', 'nobody', [], null, 1700000000);
        $fields = new MysqlCustomerFieldRepository(self::$conn);
        (new MysqlCustomerCrmRepository(self::$conn, $customers, $fields))->erase(1, $id);
        self::assertSame('0', (string) $this->scalar('SELECT COUNT(*) FROM 202_identity_keys'));
    }

    public function testCompanyDomainIsUniquePerAccountAndMergeInheritsSafely(): void
    {
        $companies = new MysqlCompanyRepository(self::$conn);

        // Merge-picker search: matches name or domain, excludes the target id.
        $acme = $companies->create(1, 'Acme Widgets', 'acme.example.com');
        $other = $companies->create(1, 'Widget World');
        $found = $companies->search(1, 'widget', $other, 8);
        self::assertCount(1, $found, 'the merge target itself is excluded');
        self::assertSame($acme, (int) $found[0]['company_id']);
        $byDomain = $companies->search(1, 'acme.example', 0, 8);
        self::assertSame($acme, (int) $byDomain[0]['company_id'], 'domain matches too');

        // The invariant lives in the schema, not just the preflight checks.
        $idx = $this->row("SHOW INDEX FROM 202_companies WHERE Key_name='uniq_user_domain'");
        self::assertNotNull($idx, 'uniq_user_domain key must exist');
        self::assertSame(0, (int) $idx['Non_unique']);

        $withDomain = $companies->create(1, 'Domain Co', 'unique-dom.example.com');
        try {
            $companies->create(1, 'Other Co', 'unique-dom.example.com');
            self::fail('a second company may not claim the same domain');
        } catch (\PHPUnit\Framework\AssertionFailedError $failed) {
            // A failed assertion is the test's verdict, never the error this catch is for.
            throw $failed;
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('already belongs', $e->getMessage());
        }

        // Merge into a domain-less target: the source row must be deleted
        // BEFORE the target inherits its domain, or the unique key fires.
        $target = $companies->create(1, 'Target Co');
        $companies->merge(1, $withDomain, $target);
        self::assertSame('unique-dom.example.com', $this->scalar('SELECT domain FROM 202_companies WHERE company_id=' . $target));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM 202_companies WHERE company_id=' . $withDomain));
    }

    public function testProductBreakdownHonorsCustomFieldFilters(): void
    {
        $this->insertClick(5200);
        $this->insertClick(5201);
        p202RecordConversion(self::$db, $this->log(5200), \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID, '', true, '10.0', 'CF-A', ['customer_ref' => 'cf-a'], [
            ['sku' => 'SKU-CF', 'name' => 'Widget', 'quantity' => 1, 'unit_price' => 10.0, 'amount' => 10.0],
        ]);
        $logB = $this->log(5201);
        $logB['click_payout'] = '20.0';
        p202RecordConversion(self::$db, $logB, \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID, '', true, '20.0', 'CF-B', ['customer_ref' => 'cf-b'], [
            ['sku' => 'SKU-CF', 'name' => 'Widget', 'quantity' => 2, 'unit_price' => 10.0, 'amount' => 20.0],
        ]);

        $fields = new MysqlCustomerFieldRepository(self::$conn);
        $fieldId = $fields->create(1, ['field_key' => 'tier', 'label' => 'Tier', 'field_type' => 'number']);
        $field = $fields->findByKey(1, 'tier');
        $customerA = (int) $this->scalar("SELECT customer_id FROM 202_customers WHERE primary_ref='cf-a'");
        $fields->setValue(1, $customerA, $field, 5);

        $ltv = new \Prosper202\Ltv\MysqlLtvRepository(self::$conn);
        $filtered = $ltv->breakdown(new \Prosper202\Ltv\LtvQuery(1, null, null, [
            ['fieldId' => $fieldId, 'column' => 'value_number', 'op' => '=', 'value' => 5],
        ]), 'product', 50, 0);

        self::assertCount(1, $filtered);
        self::assertSame(10.0, (float) $filtered[0]['total_revenue'], "only the cohort customer's items count");
        self::assertSame(1, (int) $filtered[0]['customers']);

        // Unfiltered still sees both buyers.
        $all = $ltv->breakdown(new \Prosper202\Ltv\LtvQuery(1), 'product', 50, 0);
        self::assertSame(30.0, (float) $all[0]['total_revenue']);
        self::assertSame(2, (int) $all[0]['customers']);
    }

    public function testApiFilterValuesCoerceByFieldType(): void
    {
        $customers = new MysqlCustomerRepository(self::$conn);
        $crm = new MysqlCustomerCrmRepository(self::$conn, $customers, new MysqlCustomerFieldRepository(self::$conn));
        $fields = new MysqlCustomerFieldRepository(self::$conn);

        $fields->create(1, ['field_key' => 'signup', 'label' => 'Signup', 'field_type' => 'date']);
        $fields->create(1, ['field_key' => 'vip', 'label' => 'VIP', 'field_type' => 'boolean']);
        $signup = $fields->findByKey(1, 'signup');
        $vip = $fields->findByKey(1, 'vip');

        $early = $crm->upsert(1, ['customer_ref' => 'coerce-early']);
        $late = $crm->upsert(1, ['customer_ref' => 'coerce-late']);
        $fields->setValue(1, $early, $signup, '2025-03-01');
        $fields->setValue(1, $late, $signup, '2026-06-15');
        $fields->setValue(1, $late, $vip, 'true');

        // Through the REAL controller: a date string filter must compare as a
        // Unix timestamp (a blind float cast would read '2026-01-01' as 2026
        // and match everyone), and 'true' must compare as the stored 1.0.
        $controller = new \Api\V3\Controllers\LtvController(self::$db, 1);
        $filtered = $controller->summary(['cf.signup.min' => '2026-01-01']);
        self::assertSame(1, (int) $filtered['data']['customers'], 'only the 2026 signup matches');

        $vips = $controller->summary(['cf.vip' => 'true']);
        self::assertSame(1, (int) $vips['data']['customers'], "'true' must match the stored boolean 1.0");

        try {
            $controller->summary(['cf.vip' => 'maybe']);
            self::fail('an unparseable boolean filter must be rejected, not silently coerced');
        } catch (\Api\V3\Exception\ValidationException) {
            $this->addToAssertionCount(1);
        }
    }

    public function testConversionApiMapsLtvValidationErrorsToClientCodes(): void
    {
        $this->insertClick(6000);
        self::$db->query("INSERT INTO 202_clicks_tracking SET click_id=6000, c1_id=0, c2_id=0, c3_id=0, c4_id=0");
        $controller = new \Api\V3\Controllers\ConversionsController(self::$db, 1);

        // Client-correctable payloads get 422/404, not 500.
        try {
            $controller->create(['click_id' => 6000, 'transaction_id' => 'T-BADTYPE',
                'customer_ref' => 'x-1', 'customer_ref_type' => 'nonsense']);
            self::fail('unknown customer_ref_type must be a validation error');
        } catch (\Api\V3\Exception\ValidationException $e) {
            self::assertStringContainsString('customer_ref_type', $e->getMessage());
        }

        try {
            $controller->create(['click_id' => 6000, 'transaction_id' => 'T-FOREIGN', 'customer_id' => 999999]);
            self::fail('a foreign customer_id must be a 404');
        } catch (\Api\V3\Exception\NotFoundException) {
            $this->addToAssertionCount(1);
        }

        // Neither rejected attempt may leave a conversion behind.
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM 202_conversion_logs'));
    }

    public function testRejectedRevenuePayloadRollsBackFreshIdentity(): void
    {
        $controller = new \Api\V3\Controllers\LtvController(self::$db, 1);

        // A brand-new customer_ref with a malformed line item: the request
        // must fail AND the just-created customer/alias must roll back with
        // it — no orphan zero-revenue records.
        try {
            $controller->recordRevenue([
                'customer_ref' => 'orphan-check-1',
                'amount' => 25.0,
                'items' => [['sku' => 'SKU-O', 'name' => 'Widget', 'quantity' => 0, 'unit_price' => 25.0]],
            ]);
            self::fail('a non-positive line-item quantity must be rejected');
        } catch (\Api\V3\Exception\ValidationException) {
            $this->addToAssertionCount(1);
        }

        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM 202_customers'), 'identity creation must roll back with the rejected write');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM 202_customer_aliases'));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM 202_revenue_events'));

        // The happy path still creates everything.
        $ok = $controller->recordRevenue(['customer_ref' => 'orphan-check-1', 'amount' => 25.0, 'idempotency_key' => 'ok-1']);
        self::assertSame(201, $ok['_status']);
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM 202_customers'));
    }

    public function testIdempotentReplayDoesNotMintNewIdentity(): void
    {
        $controller = new \Api\V3\Controllers\LtvController(self::$db, 1);
        $first = $controller->recordRevenue(['customer_ref' => 'idem-a', 'amount' => 10.0, 'idempotency_key' => 'IDEM-1']);
        self::assertSame(201, $first['_status']);

        // The same request again is a replay: the original event and owner.
        $replay = $controller->recordRevenue(
            ['customer_ref' => 'idem-a', 'amount' => 10.0, 'idempotency_key' => 'IDEM-1']
        );
        self::assertSame(200, $replay['_status']);
        self::assertTrue($replay['data']['duplicate']);
        self::assertSame($first['data']['event_id'], $replay['data']['event_id']);
        self::assertSame($first['data']['customer_id'], $replay['data']['customer_id'], 'the ORIGINAL owner is reported');

        // Same key, a DIFFERENT brand-new ref: a different request, refused
        // before anything resolves, so no customer is created for it.
        try {
            $controller->recordRevenue(['customer_ref' => 'idem-b', 'amount' => 10.0, 'idempotency_key' => 'IDEM-1']);
            self::fail('a key reused for another customer must be refused');
        } catch (\Api\V3\Exception\ValidationException $e) {
            self::assertArrayHasKey('idempotency_key', $e->getFieldErrors());
            self::assertStringContainsString('customer', $e->getMessage());
        }
        $customers = (int) $this->scalar('SELECT COUNT(*) FROM 202_customers');
        self::assertSame(1, $customers, 'a refused replay must not mint identity');
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM 202_revenue_events'));
    }

    public function testConcurrentIdempotencyRaceLoserRollsBackIdentity(): void
    {
        $customers = new MysqlCustomerRepository(self::$conn);
        $winnerId = $customers->resolveOrCreateByAlias(1, 'custom', 'race-winner', [], null, 1700000000);

        // The loser carries a BRAND-NEW ref: precheck misses (winner is
        // uncommitted), identity gets resolved, the insert blocks, loses,
        // and the whole transaction must roll back. Its body is not the
        // winner's (another customer, another amount), so it is refused
        // rather than answered with the winner's event.
        $controller = new \Api\V3\Controllers\LtvController(self::$db, 1);
        $refused = null;
        $this->whileAnotherProcessHoldsAnEvent($winnerId, 'RACE-1', function () use ($controller, &$refused): void {
            try {
                $controller->recordRevenue(
                    ['customer_ref' => 'race-loser', 'amount' => 5.0, 'idempotency_key' => 'RACE-1']
                );
            } catch (\Api\V3\Exception\ValidationException $e) {
                $refused = $e;
            }
        });

        self::assertNotNull($refused, 'the loser of the race sent a different request: it is refused');
        self::assertArrayHasKey('idempotency_key', $refused->getFieldErrors());
        self::assertStringContainsString('amount', $refused->getMessage());
        $count = fn (string $sql): int => (int) $this->scalar($sql);
        self::assertSame(
            0,
            $count("SELECT COUNT(*) FROM 202_customers WHERE primary_ref = 'race-loser'"),
            'the losing identity must roll back'
        );
        self::assertSame(0, $count("SELECT COUNT(*) FROM 202_customer_aliases WHERE alias_value = 'race-loser'"));
        self::assertSame(1, $count("SELECT COUNT(*) FROM 202_revenue_events WHERE idempotency_key = 'RACE-1'"));
    }

    /** The loser of the race sent the winner's request: a replay, answered with the winner's event. */
    public function testConcurrentIdempotencyRaceLoserWithTheSameRequestReplays(): void
    {
        $customers = new MysqlCustomerRepository(self::$conn);
        $winnerId = $customers->resolveOrCreateByAlias(1, 'custom', 'race-winner', [], null, 1700000000);

        $controller = new \Api\V3\Controllers\LtvController(self::$db, 1);
        $result = null;
        $this->whileAnotherProcessHoldsAnEvent($winnerId, 'RACE-2', function () use ($controller, &$result): void {
            $result = $controller->recordRevenue(
                ['customer_ref' => 'race-winner', 'amount' => 20.0, 'idempotency_key' => 'RACE-2']
            );
        });

        self::assertIsArray($result);
        self::assertSame(200, $result['_status']);
        self::assertTrue($result['data']['duplicate']);
        self::assertSame($winnerId, $result['data']['customer_id'], 'the loser must report the winner as the owner');
        $events = (int) $this->scalar("SELECT COUNT(*) FROM 202_revenue_events WHERE idempotency_key = 'RACE-2'");
        self::assertSame(1, $events);
    }

    public function testConcurrentOrdinaryPurchasesRetryAfterCheckingForAnImportedEvent(): void
    {
        $customers = new MysqlCustomerRepository(self::$conn);
        $customerIds = [
            $customers->resolveOrCreateByAlias(1, 'custom', 'concurrent-buyer-a', [], null, 1700000000),
            $customers->resolveOrCreateByAlias(1, 'custom', 'concurrent-buyer-b', [], null, 1700000000),
        ];
        $script = tempnam(sys_get_temp_dir(), 'p202-revenue-retry');
        self::assertNotFalse($script);
        $child = <<<'CHILD'
<?php
require $argv[1];
mysqli_report(MYSQLI_REPORT_STRICT);
$db = new class extends mysqli {
    public string $marker;
    public string $peerMarker;
    private bool $atInsert = false;

    public function prepare(string $query): mysqli_stmt|false
    {
        if (!$this->atInsert && str_starts_with($query, 'INSERT INTO 202_revenue_events')) {
            $this->atInsert = true;
            // Both ordinary purchases have passed the lookup. Synchronize
            // before either INSERT so a retry does not require flaky timing.
            touch($this->marker);
            $deadline = microtime(true) + 5;
            while (!is_file($this->peerMarker)) {
                if (microtime(true) >= $deadline) {
                    throw new RuntimeException('The other purchase did not reach its ledger insert.');
                }
                usleep(10000);
            }
        }
        return parent::prepare($query);
    }
};
$db->marker = $argv[0] . '.' . $argv[2];
$db->peerMarker = $argv[0] . '.' . $argv[3];
$db->real_connect(
    (string) getenv('P202_TEST_DB_HOST'),
    (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
    (string) (getenv('P202_TEST_DB_PASS') ?: ''),
    (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
    (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
);
$db->query('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
$db->query('SET SESSION innodb_lock_wait_timeout=5');
$id = (int) $argv[2];
$result = (new \Api\V3\Controllers\LtvController($db, 1))->recordRevenue([
    'customer_id' => $id,
    'transaction_id' => 'order-' . $id,
    'idempotency_key' => 'delivery-' . $id,
    'event_type' => 'purchase',
    'amount' => 12,
    'currency' => 'USD',
    'occurred_at' => 1700000000,
]);
echo json_encode($result, JSON_THROW_ON_ERROR);
CHILD;
        file_put_contents($script, $child);
        $workers = [];
        try {
            foreach ($customerIds as $index => $customerId) {
                $process = proc_open(
                    [PHP_BINARY, $script, dirname(__DIR__, 2) . '/vendor/autoload.php',
                        (string) $customerId, (string) $customerIds[1 - $index]],
                    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                    $pipes
                );
                self::assertIsResource($process);
                $workers[] = [$process, $pipes];
            }
            foreach ($workers as $index => [$process, $pipes]) {
                $body = stream_get_contents($pipes[1]);
                $diagnostic = stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                $status = proc_close($process);
                unset($workers[$index]);
                self::assertSame(0, $status, $diagnostic);
                $purchase = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
                self::assertSame(201, $purchase['_status']);
                self::assertSame($customerIds[$index], $purchase['data']['customer_id']);
            }
            self::assertSame(2, (int) $this->scalar("SELECT COUNT(*) FROM 202_revenue_events WHERE user_id = 1 AND source = 'api'"));
            self::assertSame(24.0, (float) $this->scalar('SELECT SUM(total_revenue) FROM 202_customers WHERE user_id = 1'));
        } finally {
            foreach ($workers as [$process, $pipes]) {
                proc_terminate($process);
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($process);
            }
            foreach ($customerIds as $customerId) {
                @unlink($script . '.' . $customerId);
            }
            @unlink($script);
        }
    }

    /**
     * Run $loser while a second PROCESS plays the concurrent winner: it
     * inserts a 20.00 purchase under $key for $winnerId and holds its
     * transaction open, so the loser's precheck can't see the row while the
     * unique-key insert must wait behind its lock — the only ordering that
     * reaches the lost-race branch.
     */
    private function whileAnotherProcessHoldsAnEvent(int $winnerId, string $key, callable $loser): void
    {
        $this->whileAnotherProcessHoldsLock("INSERT INTO 202_revenue_events
            (user_id, customer_id, event_type, amount, currency, occurred_at, source, idempotency_key, created_at)
            VALUES (1, $winnerId, 'purchase', 20, 'USD', 1700000000, 'api', '$key', 1700000000)", $loser);
    }

    private function whileAnotherProcessHoldsLock(string $queries, callable $loser): void
    {
        $script = tempnam(sys_get_temp_dir(), 'p202race');
        $marker = $script . '.lock';
        $child = <<<'CHILD'
<?php
mysqli_report(MYSQLI_REPORT_STRICT);
$db = mysqli_connect(
    (string) getenv('P202_TEST_DB_HOST'),
    (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
    (string) (getenv('P202_TEST_DB_PASS') ?: ''),
    (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
    (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
);
$db->query("SET SESSION sql_mode=''");
$db->begin_transaction();
foreach (explode(';', QUERIES) as $sql) {
    $db->query($sql);
}
touch($argv[1]); // signal the parent: the row lock is held
usleep(1500000); // hold it long enough for the loser to block on the key
$db->commit();
CHILD;
        file_put_contents($script, str_replace('QUERIES', var_export($queries, true), $child));

        $proc = proc_open(PHP_BINARY . ' ' . escapeshellarg($script) . ' ' . escapeshellarg($marker), [], $pipes);
        if ($proc === false) {
            self::fail('failed to spawn the winner process');
        }
        $deadline = microtime(true) + 5.0;
        while (!file_exists($marker) && microtime(true) < $deadline) {
            usleep(20000);
        }
        if (!file_exists($marker)) {
            self::fail('the winner process never took the row lock');
        }

        try {
            $loser();
        } finally {
            proc_close($proc);
            @unlink($script);
            @unlink($marker);
        }
    }

    /**
     * An idempotency key makes a retry safe; it does not make a different
     * event under the same key the first one. Each request below differs
     * from the recorded one in one thing and is refused naming the key,
     * with nothing written; the ones that state the same event replay it.
     */
    public function testRevenueKeyReplaysOnlyTheSameRequest(): void
    {
        $controller = new \Api\V3\Controllers\LtvController(self::$db, 1);
        $otherCustomer = (new MysqlCustomerRepository(self::$conn))
            ->resolveOrCreateByAlias(1, 'custom', 'rr-other', [], null, 1700000000);
        $original = [
            'customer_ref' => 'rr-a', 'amount' => 10.0, 'idempotency_key' => 'RR-1', 'external_ref' => 'order-1',
            'occurred_at' => 1700000000, 'currency' => 'USD',
            'items' => [['sku' => 'SKU-R', 'name' => 'Widget', 'quantity' => 2, 'unit_price' => 5.0]],
            'customer_crm' => ['first_name' => 'Ada'],
        ];
        $first = $controller->recordRevenue($original);
        self::assertSame(201, $first['_status']);
        $eventId = $first['data']['event_id'];
        $customerId = $first['data']['customer_id'];

        $same = [
            'the same body' => $original,
            'the amount as a string with zeros' => ['amount' => '10.000'] + $original,
            'currency left out (the account\'s)' => array_diff_key($original, ['currency' => true]),
            'occurred_at left out (now)' => array_diff_key($original, ['occurred_at' => true]),
            'customer_crm left out (it describes a customer the write creates)' =>
                array_diff_key($original, ['customer_crm' => true]),
            'the customer by its id' =>
                ['customer_id' => $customerId] + array_diff_key($original, ['customer_ref' => true]),
            'quantity as a string' => [
                'items' => [['sku' => 'SKU-R', 'name' => 'Widget', 'quantity' => '2', 'unit_price' => 5.0]],
            ] + $original,
        ];
        foreach ($same as $case => $body) {
            $replay = $controller->recordRevenue($body);
            self::assertSame(200, $replay['_status'], $case);
            self::assertTrue($replay['data']['duplicate'], $case);
            self::assertSame($eventId, $replay['data']['event_id'], $case);
            self::assertSame($customerId, $replay['data']['customer_id'], $case);
        }

        $different = [
            'amount' => ['amount' => 99.5] + $original,
            'event_type' => ['event_type' => 'one_time'] + $original,
            'customer' => ['customer_ref' => 'rr-b'] + $original,
            'customer by id' => ['customer_id' => $otherCustomer] + array_diff_key($original, ['customer_ref' => true]),
            'items' =>
                ['items' => [['sku' => 'SKU-R', 'name' => 'Widget', 'quantity' => 3, 'unit_price' => 5.0]]] + $original,
            'items left out' => array_diff_key($original, ['items' => true]),
            'external_ref' => ['external_ref' => 'order-2'] + $original,
            'external_ref left out' => array_diff_key($original, ['external_ref' => true]),
            'transaction_id' => ['transaction_id' => 'ch_9'] + $original,
            'occurred_at' => ['occurred_at' => 1700000001] + $original,
        ];
        foreach ($different as $case => $body) {
            try {
                $controller->recordRevenue($body);
                self::fail($case . ': a different request under a used key must be refused');
            } catch (\Api\V3\Exception\ValidationException $e) {
                $errors = $e->getFieldErrors();
                self::assertArrayHasKey('idempotency_key', $errors, $case);
                self::assertStringContainsString('revenue event ' . $eventId, $errors['idempotency_key'], $case);
                self::assertStringContainsString(explode(' ', $case)[0], $e->getMessage(), $case);
            }
        }

        $count = fn (string $sql): int => (int) $this->scalar($sql);
        self::assertSame(1, $count('SELECT COUNT(*) FROM 202_revenue_events'), 'nothing was recorded');
        self::assertSame(1, $count('SELECT COUNT(*) FROM 202_revenue_line_items'));
        self::assertSame(
            10.0,
            (float) $this->scalar('SELECT amount FROM 202_revenue_events WHERE event_id = ' . (int) $eventId)
        );
        self::assertSame(
            0,
            $count("SELECT COUNT(*) FROM 202_customer_aliases WHERE alias_value = 'rr-b'"),
            'no customer was created'
        );
        self::assertSame(
            10.0,
            (float) $this->scalar('SELECT total_revenue FROM 202_customers WHERE customer_id = ' . (int) $customerId)
        );
    }

    /** A renewal's key (its idempotency_key, else its transaction id) replays only the same renewal. */
    public function testSubscriptionEventKeyReplaysOnlyTheSameEvent(): void
    {
        $customers = new MysqlCustomerRepository(self::$conn);
        $crm = new MysqlCustomerCrmRepository(self::$conn, $customers, new MysqlCustomerFieldRepository(self::$conn));
        $subs = new \Prosper202\Ltv\MysqlSubscriptionRepository(self::$conn, $customers);
        $customerId = $crm->upsert(1, ['customer_ref' => 'sub-rr']);
        $subs->upsert(
            1,
            ['external_sub_id' => 'SUB-RR', 'amount' => 25.0, 'status' => 'active', 'customer_id' => $customerId]
        );
        $events = fn (): int => (int) $this->scalar(
            "SELECT COUNT(*) FROM 202_revenue_events WHERE source = 'subscription'"
        );
        $renewal = ['idempotency_key' => 'inv-1', 'amount' => 25.0, 'occurred_at' => 1700000100];

        $first = $subs->recordEvent(1, 'SUB-RR', 'renewal', $renewal);
        self::assertTrue($first['inserted']);
        $replay = $subs->recordEvent(1, 'SUB-RR', 'renewal', $renewal);
        self::assertFalse($replay['inserted']);
        self::assertSame($first['eventId'], $replay['eventId']);
        $omitted = $subs->recordEvent(1, 'SUB-RR', 'renewal', ['idempotency_key' => 'inv-1']);
        self::assertFalse($omitted['inserted'], 'left out, the amount and time are not compared');

        $different = [
            'amount' => ['idempotency_key' => 'inv-1', 'amount' => 30.0],
            'occurred_at' => ['idempotency_key' => 'inv-1', 'occurred_at' => 1700000200],
            'transaction_id' => ['idempotency_key' => 'inv-1', 'transaction_id' => 'ch_1'],
        ];
        foreach ($different as $case => $payload) {
            try {
                $subs->recordEvent(1, 'SUB-RR', 'renewal', $payload);
                self::fail($case . ': a different renewal under a used key must be refused');
            } catch (\Prosper202\Ltv\LtvInputException $e) {
                self::assertSame('idempotency_key', $e->field, $case);
                self::assertStringContainsString($case, $e->getMessage(), $case);
            }
        }

        $byTransaction = $subs->recordEvent(1, 'SUB-RR', 'renewal', ['transaction_id' => 'ch_2', 'amount' => 25.0]);
        self::assertTrue($byTransaction['inserted']);
        try {
            $subs->recordEvent(1, 'SUB-RR', 'renewal', ['transaction_id' => 'ch_2', 'amount' => 30.0]);
            self::fail('a different renewal under a used transaction id must be refused');
        } catch (\Prosper202\Ltv\LtvInputException $e) {
            self::assertSame('transaction_id', $e->field);
        }

        self::assertSame(2, $events(), 'nothing was recorded for the refused renewals');
    }

    /**
     * A transaction id locates a recorded conversion; a request carrying it
     * is that sale again only when what it states is what was recorded.
     */
    public function testConversionDuplicateReplaysOnlyTheSameSale(): void
    {
        $this->insertClick(6100);
        self::$db->query('INSERT INTO 202_clicks_tracking SET click_id=6100, c1_id=0, c2_id=0, c3_id=0, c4_id=0');
        $controller = new \Api\V3\Controllers\ConversionsController(self::$db, 1);
        $original = [
            'click_id' => 6100, 'transaction_id' => 'TX-RR', 'payout' => 10, 'conv_time' => 1700000100,
            'customer_ref' => 'cv-a', 'items' => [['sku' => 'SKU-C', 'quantity' => 1, 'unit_price' => 10.0]],
        ];
        $first = $controller->create($original);
        self::assertArrayNotHasKey('duplicate', $first);
        $convId = (int) $this->scalar('SELECT conv_id FROM 202_conversion_logs WHERE click_id = 6100');

        $same = [
            'the same body' => $original,
            'the payout as text' => ['payout' => '10.00'] + $original,
            'payout left out' => array_diff_key($original, ['payout' => true]),
            'conv_time left out' => array_diff_key($original, ['conv_time' => true]),
        ];
        foreach ($same as $case => $body) {
            $again = $controller->create($body);
            self::assertTrue($again['duplicate'] ?? false, $case);
        }

        $different = [
            'payout' => ['payout' => 20] + $original,
            'customer' => ['customer_ref' => 'cv-b'] + $original,
            'items' => ['items' => [['sku' => 'SKU-C', 'quantity' => 2, 'unit_price' => 10.0]]] + $original,
            'conv_time' => ['conv_time' => 1700000200] + $original,
        ];
        foreach ($different as $case => $body) {
            try {
                $controller->create($body);
                self::fail($case . ': a different sale under a recorded transaction id must be refused');
            } catch (\Api\V3\Exception\ValidationException $e) {
                $errors = $e->getFieldErrors();
                self::assertArrayHasKey('transaction_id', $errors, $case);
                self::assertStringContainsString('conversion ' . $convId, $errors['transaction_id'], $case);
                self::assertStringContainsString($case, $e->getMessage(), $case);
            }
        }

        // The repository refuses an unknown type on a new conversion; a
        // duplicate never reaches it, and the comparison refuses it the same.
        try {
            $controller->create(['customer_ref_type' => 'nonsense'] + $original);
            self::fail('an unknown customer_ref_type on a duplicate must be refused, as on a new conversion');
        } catch (\Api\V3\Exception\ValidationException $e) {
            self::assertArrayHasKey('customer_ref_type', $e->getFieldErrors());
        }

        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM 202_conversion_logs'), 'nothing was recorded');
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM 202_revenue_line_items'));
        $aliases = (int) $this->scalar("SELECT COUNT(*) FROM 202_customer_aliases WHERE alias_value = 'cv-b'");
        self::assertSame(0, $aliases);
    }

    public function testRejectedCustomerUpsertRollsBackFreshIdentity(): void
    {
        $crm = new MysqlCustomerCrmRepository(self::$conn, new MysqlCustomerRepository(self::$conn), new MysqlCustomerFieldRepository(self::$conn));

        // An invalid email is validated AFTER identity resolution — the
        // freshly created customer/alias must roll back with the rejection.
        try {
            $crm->upsert(1, ['customer_ref' => 'atomic-1', 'email' => 'not-an-email']);
            self::fail('invalid email must be rejected');
        } catch (\PHPUnit\Framework\AssertionFailedError $failed) {
            // A failed assertion is the test's verdict, never the error this catch is for.
            throw $failed;
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('email', $e->getMessage());
        }
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM 202_customers WHERE primary_ref = 'atomic-1'"), 'rejected upsert must not leave a partial customer');
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM 202_customer_aliases WHERE alias_value = 'atomic-1'"));

        // Same for an unknown custom field, which is processed last.
        try {
            $crm->upsert(1, ['customer_ref' => 'atomic-2', 'custom_fields' => ['no_such_field' => 1]]);
            self::fail('unknown custom field must be rejected');
        } catch (\PHPUnit\Framework\AssertionFailedError $failed) {
            // A failed assertion is the test's verdict, never the error this catch is for.
            throw $failed;
        } catch (\RuntimeException) {
            $this->addToAssertionCount(1);
        }
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM 202_customers WHERE primary_ref = 'atomic-2'"));

        // The same ref then succeeds cleanly on a valid payload.
        $id = $crm->upsert(1, ['customer_ref' => 'atomic-1', 'email' => 'jane@example.com']);
        self::assertGreaterThan(0, $id);
        self::assertSame('jane@example.com', (string) $this->scalar("SELECT email FROM 202_customers WHERE customer_id = $id"));
    }

    public function testReservedIdempotencyPrefixesRejectedOnApiSurfaces(): void
    {
        // /ltv/revenue: a caller must not be able to pre-claim the key a
        // future soft-delete void will use — that would swallow the
        // compensating adjustment and leave deleted revenue in LTV totals.
        $controller = new \Api\V3\Controllers\LtvController(self::$db, 1);
        try {
            $controller->recordRevenue(['customer_ref' => 'reserved-1', 'amount' => 5.0, 'idempotency_key' => 'void:conv:77']);
            self::fail('reserved key must be rejected');
        } catch (\Api\V3\Exception\ValidationException $e) {
            self::assertStringContainsString('reserved', $e->getMessage());
        }
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM 202_customers'), 'rejected before identity resolution');

        // Subscription events take caller keys too — same guard.
        $customers = new MysqlCustomerRepository(self::$conn);
        $subs = new \Prosper202\Ltv\MysqlSubscriptionRepository(self::$conn, $customers);
        $cid = $customers->resolveOrCreateByAlias(1, 'custom', 'reserved-sub', [], null, 1700000000);
        $subs->upsert(1, ['external_sub_id' => 'SUB-RSV', 'amount' => 10.0, 'customer_id' => $cid]);
        try {
            $subs->recordEvent(1, 'SUB-RSV', 'renewal', ['idempotency_key' => 'backfill:conv:3']);
            self::fail('reserved key must be rejected on subscription events too');
        } catch (\PHPUnit\Framework\AssertionFailedError $failed) {
            // A failed assertion is the test's verdict, never the error this catch is for.
            throw $failed;
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('reserved', $e->getMessage());
        }
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM 202_revenue_events'), 'no renewal was recorded');
    }

    public function testAliasTypesNormalizeOnEveryResolutionPath(): void
    {
        $customers = new MysqlCustomerRepository(self::$conn);

        // Case variants of an allowlisted type converge on one customer and
        // one canonical stored type — a literal 'Merchant_ID' row would be
        // unreachable by conversion and personalization lookups.
        $a = $customers->resolveOrCreateByAlias(1, 'Merchant_ID', 'norm-1', [], null, 1700000000);
        $b = $customers->resolveOrCreateByAlias(1, 'merchant_id', 'norm-1', [], null, 1700000000);
        self::assertSame($a, $b, 'case variants must resolve to the same customer');
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM 202_customer_aliases WHERE alias_value = 'norm-1'"));
        self::assertSame('merchant_id', (string) $this->scalar("SELECT alias_type FROM 202_customer_aliases WHERE alias_value = 'norm-1'"));

        // Unsupported types are rejected before any identity is minted.
        try {
            $customers->resolveOrCreateByAlias(1, 'nonsense', 'norm-2', [], null, 1700000000);
            self::fail('unsupported alias type must be rejected');
        } catch (\PHPUnit\Framework\AssertionFailedError $failed) {
            // A failed assertion is the test's verdict, never the error this catch is for.
            throw $failed;
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('customer_ref_type', $e->getMessage());
        }
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM 202_customers WHERE primary_ref = 'norm-2'"), 'a rejected type must not mint identity');

        // Email digests are case-insensitive hex: the same md5 uppercased by
        // an ESP and lowercased by a pixel must converge on ONE customer,
        // stored in canonical lowercase.
        $md5Upper = strtoupper(md5('person@example.com'));
        $c = $customers->resolveOrCreateByAlias(1, 'email_md5', $md5Upper, [], null, 1700000000);
        $d = $customers->resolveOrCreateByAlias(1, 'email_md5', strtolower($md5Upper), [], null, 1700000000);
        self::assertSame($c, $d, 'digest case variants must resolve to the same customer');
        self::assertSame(strtolower($md5Upper), (string) $this->scalar(
            "SELECT alias_value FROM 202_customer_aliases WHERE alias_type = 'email_md5'"
        ), 'digests are stored lowercased');

        // addAlias applies the same canonical form: an uppercase sha256 added
        // by hand matches a later lowercase resolution.
        $sha = strtoupper(hash('sha256', 'person@example.com'));
        $customers->addAlias(1, $c, 'email_sha256', $sha, 1700000000);
        self::assertSame($c, $customers->resolveOrCreateByAlias(1, 'email_sha256', strtolower($sha), [], null, 1700000000));

        // Malformed digests are rejected explicitly — not stored as an
        // identity that nothing can ever match again.
        try {
            $customers->resolveOrCreateByAlias(1, 'email_md5', 'not-a-digest', [], null, 1700000000);
            self::fail('malformed email_md5 must be rejected');
        } catch (\PHPUnit\Framework\AssertionFailedError $failed) {
            // A failed assertion is the test's verdict, never the error this catch is for.
            throw $failed;
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('hex digest', $e->getMessage());
        }
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM 202_customers WHERE primary_ref = 'not-a-digest'"));
    }

    public function testCacSegmentsSearchAndCohortsEndToEnd(): void
    {
        self::$db->query("INSERT INTO 202_aff_campaigns SET aff_campaign_id=7, user_id=1,
            aff_campaign_name='Offer A', aff_campaign_url='https://example.com/a'");

        // Four \$2.50 clicks on campaign 7; two convert into customers.
        $this->insertClick(8000, 20.0, 2.5);
        $this->insertClick(8001, 10.0, 2.5);
        $this->insertClick(8002, 0.0, 2.5);
        $this->insertClick(8003, 0.0, 2.5);
        $log = $this->log(8000);
        $log['click_payout'] = '20.0';
        p202RecordConversion(self::$db, $log, \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID, '', true, '20.0', 'CAC-1', [
            'customer_ref' => 'cac-1', 'customer_crm' => ['first_name' => 'Jane', 'last_name' => 'Doe'],
        ], []);
        p202RecordConversion(self::$db, $this->log(8001), \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID, '', true, '10.0', 'CAC-2', ['customer_ref' => 'cac-2'], []);

        $ltv = new \Prosper202\Ltv\MysqlLtvRepository(self::$conn);

        // LTV:CAC — $10 ad spend acquired 2 customers worth $30 lifetime:
        // CAC $5, 3.0x return per ad dollar.
        $rows = $ltv->breakdown(new \Prosper202\Ltv\LtvQuery(1), 'campaign', 50, 0);
        self::assertCount(1, $rows);
        self::assertSame(10.0, (float) $rows[0]['spend']);
        self::assertSame(5.0, (float) $rows[0]['cac']);
        self::assertSame(3.0, (float) $rows[0]['ltv_cac']);

        // Search matches name (also ref/email/company); misses return empty.
        $found = $ltv->customers(new \Prosper202\Ltv\LtvQuery(1), 'total_revenue', 'DESC', 50, 0, 'jane');
        self::assertSame(1, $found['total']);
        self::assertSame('cac-1', $found['rows'][0]['primary_ref']);
        self::assertSame(0, $ltv->customers(new \Prosper202\Ltv\LtvQuery(1), 'total_revenue', 'DESC', 50, 0, 'zzz-nobody')['total']);

        // Segments: one active subscriber, one past-due (= at risk).
        $customers = new MysqlCustomerRepository(self::$conn);
        $subs = new \Prosper202\Ltv\MysqlSubscriptionRepository(self::$conn, $customers);
        $c1 = (int) $this->scalar("SELECT customer_id FROM 202_customers WHERE primary_ref='cac-1'");
        $c2 = (int) $this->scalar("SELECT customer_id FROM 202_customers WHERE primary_ref='cac-2'");
        $subs->upsert(1, ['external_sub_id' => 'SEG-ACTIVE', 'amount' => 30.0, 'customer_id' => $c1]);
        $subs->upsert(1, ['external_sub_id' => 'SEG-DUE', 'amount' => 20.0, 'status' => 'past_due', 'customer_id' => $c2]);

        self::assertSame(1, $ltv->customers(new \Prosper202\Ltv\LtvQuery(1), 'total_revenue', 'DESC', 50, 0, null, 'subscribers')['total']);
        $atRisk = $ltv->customers(new \Prosper202\Ltv\LtvQuery(1), 'total_revenue', 'DESC', 50, 0, null, 'at_risk');
        self::assertSame(1, $atRisk['total']);
        self::assertSame('cac-2', $atRisk['rows'][0]['primary_ref']);
        self::assertSame(0, $ltv->customers(new \Prosper202\Ltv\LtvQuery(1), 'total_revenue', 'DESC', 50, 0, null, 'repeat')['total']);

        // Cohorts: both acquired Nov 2023; $30 lands in month 0, a later $15
        // repeat purchase 40 days on lands in month 1.
        self::$db->query('UPDATE 202_customers SET first_seen_time=1700000000');
        $customers->insertRevenueEvent(1, $c1, [
            'event_type' => 'purchase', 'amount' => 15.0, 'currency' => 'USD',
            'occurred_at' => 1700000100 + 40 * 86400, 'source' => 'api', 'idempotency_key' => 'cohort-m1',
        ], 1700000100);
        $cohorts = $ltv->cohorts(1, 6, 1702000000);
        self::assertCount(1, $cohorts);
        self::assertSame('2023-11', $cohorts[0]['cohort_month']);
        self::assertSame(2, (int) $cohorts[0]['customers']);
        self::assertSame(30.0, (float) $cohorts[0]['m0']);
        self::assertSame(15.0, (float) $cohorts[0]['m1']);
        self::assertSame(45.0, (float) $cohorts[0]['total_revenue']);
        self::assertSame(22.5, (float) $cohorts[0]['ltv_per_customer']);
    }

    /**
     * A cohort is a calendar month of the account's zone, and the window
     * starts at that zone's first of the month. 03:00 UTC on 1 November is
     * 23:00 on 31 October in New York: the window used to start at date()'s
     * midnight and the grouping to use the database session's zone, so a New
     * York account counted this customer in November.
     */
    public function testCohortMonthsAreTheAccountsCalendarMonths(): void
    {
        $this->insertClick(8100);
        p202RecordConversion(self::$db, $this->log(8100), \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID, '', true, '12.0', 'TZ-1', ['customer_ref' => 'tz-1'], []);
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM 202_revenue_events'), 'the conversion recorded its revenue');
        self::$db->query('UPDATE 202_customers SET first_seen_time = ' . gmmktime(3, 0, 0, 11, 1, 2023));
        // 00:00 on 1 November in New York, an hour after it was first seen there.
        self::$db->query('UPDATE 202_revenue_events SET occurred_at = ' . gmmktime(4, 0, 0, 11, 1, 2023));
        $ltv = new \Prosper202\Ltv\MysqlLtvRepository(self::$conn);
        $now = gmmktime(12, 0, 0, 12, 10, 2023);

        $utc = $ltv->cohorts(1, 2, $now, 'UTC');
        self::assertSame(['2023-11'], array_column($utc, 'cohort_month'), 'in UTC the customer arrived in November');
        self::assertSame(12.0, (float) $utc[0]['m0']);

        self::assertSame([], $ltv->cohorts(1, 2, $now, 'America/New_York'), 'in New York October is outside November and December');
        $ny = $ltv->cohorts(1, 3, $now, 'America/New_York');
        self::assertSame(['2023-10'], array_column($ny, 'cohort_month'), 'and is its own cohort when the window reaches it');
        self::assertSame(12.0, $ny[0]['m0'], 'bought within the month it arrived, on its wall clock');
        self::assertSame([1, 12.0, 0.0, 12.0], [$ny[0]['customers'], $ny[0]['total_revenue'], $ny[0]['m5_plus'], $ny[0]['ltv_per_customer']], 'numbers, not DECIMAL strings');
    }

    /**
     * The fields of an LTV answer that hold text, the caller's own or a
     * name, which may be all digits.
     */
    private const LTV_TEXT_FIELDS = [
        'primary_ref', 'first_name', 'last_name', 'email', 'phone', 'company', 'address_line1', 'address_line2',
        'city', 'region', 'postal_code', 'country', 'status', 'alias_type', 'alias_value', 'external_sub_id',
        'plan_name', 'currency', 'billing_interval', 'event_type', 'source', 'external_ref', 'transaction_id', 'refund_of',
        'sku', 'product_name', 'event_name', 'campaign_name', 'landing_page', 'name', 'url', 'basis',
        'dry_run', 'action', 'resource', 'mode', 'effect',
        'top_campaign_name', 'top_event_name', 'external_product_id', 'domain', 'normalized_name', 'webhook_url',
        'subscribed_events', 'webhook_status', 'last_response_body', 'field_key', 'label', 'field_type', 'provider',
        'cohort_month', 'timezone', 'breakdown', 'refused', 'fallback_reason',
    ];

    /**
     * Values typed by something other than the column: a custom field's by
     * its field, a select field's choices (text), an integration's config
     * (stored as sent).
     */
    private const LTV_FREE_FORM_FIELDS = ['custom_fields', 'options', 'config'];

    /**
     * Every customer read answers money as numbers and counts as integers,
     * as GET /ltv/summary has since 1.9.77. GET /ltv/customers and
     * /ltv/customers/{id} (its subscriptions, revenue events and line items)
     * answered mysqli's DECIMAL strings ("54.12500", a quantity of "1.500"),
     * and the engagement SUM()'s "1" for conversions, so one field read as
     * a number from one endpoint and as text from another. Through the
     * controller, on a real server: the types are the server's, which a fake
     * connection would only repeat. Each answer is walked whole, so a
     * DECIMAL column added later is seen as well as the ones named here.
     */
    public function testCustomerReadsServeNumbers(): void
    {
        [$ltv, $id] = $this->seedCustomerReads();
        $answers = [
            'summary' => $ltv->summary([]),
            'customers' => $ltv->customers([]),
            'customer' => $ltv->customerDetail($id),
            'engagement' => $ltv->customerEngagement($id, []),
            'next-offer' => $ltv->customerNextOffer($id),
            'erase preview' => $ltv->deleteCustomerPreview($id),
        ];
        foreach ($answers as $read => $answer) {
            self::assertNoNumericText($answer, $read);
        }

        $rollups = [54.125, 5.0, 29.99, 2, 1];
        $of = static fn (array $c, string $orders, string $subs): array
            => [$c['total_revenue'], $c['refunded_amount'], $c['mrr'], $c[$orders], $c[$subs]];
        $summary = $answers['summary']['data'];
        self::assertSame($rollups, $of($summary, 'total_orders', 'active_subscriptions'), 'the summary');
        $customers = [
            'list row' => $answers['customers']['data'][0],
            'detail' => $answers['customer']['data'],
            'erase preview' => $answers['erase preview']['data']['record'],
        ];
        foreach ($customers as $read => $customer) {
            self::assertSame($rollups, $of($customer, 'order_count', 'active_subscription_count'), $read);
            self::assertSame('0042', $customer['primary_ref'], "$read: text stays text");
        }

        $detail = $answers['customer']['data'];
        self::assertSame(['5551234', '02134'], [$detail['phone'], $detail['postal_code']]);
        self::assertSame(42.5, $detail['custom_fields']['score']);
        self::assertSame('98765', $detail['aliases'][1]['alias_value']);
        $sub = $detail['subscriptions'][0];
        self::assertSame(
            ['7002', 29.99, 29.99, 1],
            [$sub['external_sub_id'], $sub['amount'], $sub['mrr'], $sub['billing_interval_count']]
        );
        self::assertSame([-5.0, 10.125, 49.0], array_column($detail['recent_events'], 'amount'));
        self::assertSame('1001', $detail['recent_events'][2]['transaction_id']);
        $items = array_merge(...array_column($detail['recent_events'], 'items'));
        self::assertSame(
            [['ADDON', 1.5, null, 10.125], ['7001', 2.0, 24.5, 49.0]],
            array_map(
                static fn (array $i): array => [$i['sku'], $i['quantity'], $i['unit_price'], $i['amount']],
                $items
            ),
            'a quantity is a measure (1.5), and a unit price never sent stays null'
        );

        $engagement = $answers['engagement']['data'];
        self::assertSame([[7, 1, 1]], array_map(
            static fn (array $b): array => [$b['campaign_id'], $b['clicks'], $b['conversions']],
            $engagement['browsing']
        ));
        self::assertSame([['signed_up', null], ['scroll_depth', 75.0]], array_map(
            static fn (array $e): array => [$e['event_name'], $e['event_value']],
            $engagement['events']
        ), 'an event with no value stays null');

        $offer = $answers['next-offer']['data'];
        self::assertSame(
            [7, 'engagement', 1],
            [$offer['campaign_id'], $offer['why']['basis'], $offer['why']['clicks']]
        );
    }

    /**
     * GET /ltv/customers?updated_since= answers the customers whose row was
     * written since that time, through the writes that change what the list
     * shows: a revenue event (the totals) and a CRM update. It used to be
     * dropped, and every customer came back as though filtered.
     */
    public function testUpdatedSinceListsTheCustomersWrittenSinceThen(): void
    {
        $ltv = new \Api\V3\Controllers\LtvController(self::$db, 1);
        $ids = [];
        foreach (['quiet', 'buyer', 'renamed'] as $ref) {
            $ids[$ref] = (int) $ltv->upsertCustomer(['customer_ref' => $ref])['data']['customer_id'];
        }
        self::$db->query('UPDATE 202_customers SET updated_at = 1000000000');
        $since = time();
        $ltv->recordRevenue(['customer_id' => $ids['buyer'], 'amount' => 20, 'idempotency_key' => 'since-1']);
        $ltv->patchCustomer($ids['renamed'], ['first_name' => 'Rena']);

        $listed = static function (array $answer): array {
            $ids = array_map('intval', array_column($answer['data'], 'customer_id'));
            sort($ids);

            return $ids;
        };
        $changed = $ltv->customers(['updated_since' => (string) $since]);
        self::assertSame([$ids['buyer'], $ids['renamed']], $listed($changed));
        self::assertSame(2, $changed['pagination']['total'], 'the total counts the same rows');
        self::assertCount(3, $ltv->customers([])['data'], 'without it, every customer');
        self::assertSame([], $listed($ltv->customers(['updated_since' => (string) ($since + 3600)])));
    }

    /**
     * docs/openapi.yaml's customer schemas name every key the answers carry,
     * each with the JSON type it is served as, and no key they do not carry.
     * A customer with no custom field value answered custom_fields as [], a
     * list, where one with a value answered an object.
     */
    public function testCustomerAnswersHaveTheSpecsKeysAndTypes(): void
    {
        [$ltv, $id] = $this->seedCustomerReads();
        $plain = (int) $ltv->upsertCustomer(['customer_ref' => '0043'])['data']['customer_id'];
        $schemas = self::specSchemas();

        foreach ($ltv->customers([])['data'] as $row) {
            self::assertMatchesSchema($schemas, 'LtvCustomer', $row, 'GET /ltv/customers');
        }
        $plainDetail = $ltv->customerDetail($plain)['data'];
        self::assertMatchesSchema($schemas, 'LtvCustomerDetail', $plainDetail, 'a customer with no custom field value');
        $detail = $ltv->customerDetail($id)['data'];
        self::assertMatchesSchema($schemas, 'LtvCustomerDetail', $detail, 'GET /ltv/customers/{id}');
        $rows = [
            'LtvCustomerAlias' => $detail['aliases'],
            'LtvCustomerSubscription' => $detail['subscriptions'],
            'LtvCustomerRevenueEvent' => $detail['recent_events'],
            'LtvCustomerLineItem' => array_merge(...array_column($detail['recent_events'], 'items')),
        ];
        $engagement = $ltv->customerEngagement($id, [])['data'];
        self::assertMatchesSchema($schemas, 'LtvCustomerEngagement', $engagement, 'GET /ltv/customers/{id}/engagement');
        $rows['LtvBrowsedCampaign'] = $engagement['browsing'];
        $rows['LtvEngagementEvent'] = $engagement['events'];
        foreach ($rows as $schema => $list) {
            self::assertNotSame([], $list, "$schema has a row to compare");
            foreach ($list as $row) {
                self::assertMatchesSchema($schemas, $schema, $row, $schema);
            }
        }
    }

    /**
     * One customer with every part the customer reads answer: a number
     * custom field, an alias, two sales with line items (one line with no
     * unit price, a fractional quantity), a refund, a subscription, two
     * engagement events (one with no value) and a converted click on
     * campaign 7. Its references, phone, postal code and one sku are all
     * digits, as a caller's may be.
     *
     * @return array{0: \Api\V3\Controllers\LtvController, 1: int}
     */
    private function seedCustomerReads(): array
    {
        self::$db->query("INSERT INTO 202_aff_campaigns SET aff_campaign_id=7, user_id=1,
            aff_campaign_name='Offer A', aff_campaign_url='https://example.com/a'");
        $ltv = new \Api\V3\Controllers\LtvController(self::$db, 1);
        $ltv->createField(['field_key' => 'score', 'field_type' => 'number']);
        $id = (int) $ltv->upsertCustomer([
            'customer_ref' => '0042', 'phone' => '5551234', 'postal_code' => '02134',
            'aliases' => [['type' => 'esp_id', 'value' => '98765']], 'custom_fields' => ['score' => 42.5],
        ])['data']['customer_id'];
        $ltv->recordRevenue([
            'customer_id' => $id, 'amount' => 49, 'idempotency_key' => 'num-1', 'transaction_id' => '1001',
            'items' => [['sku' => '7001', 'quantity' => 2, 'unit_price' => 24.5]],
        ]);
        $ltv->recordRevenue([
            'customer_id' => $id, 'amount' => 10.125, 'idempotency_key' => 'num-2',
            'items' => [['sku' => 'ADDON', 'quantity' => 1.5, 'amount' => 10.125]],
        ]);
        $ltv->recordRevenue([
            'customer_id' => $id, 'amount' => -5, 'event_type' => 'refund', 'idempotency_key' => 'num-3',
        ]);
        $ltv->upsertSubscription([
            'customer_id' => $id, 'external_sub_id' => '7002', 'plan_name' => 'Pro', 'amount' => 29.99,
        ]);
        $ltv->recordEngagementEvent(['customer_id' => $id, 'event' => 'scroll_depth', 'value' => 75]);
        $ltv->recordEngagementEvent(['customer_id' => $id, 'event' => 'signed_up']);
        self::$db->query('INSERT INTO 202_clicks SET click_id=9700, user_id=1, aff_campaign_id=7, click_payout=12.5,
            click_cpc=0.25, click_lead=1, click_time=UNIX_TIMESTAMP() - 600');
        self::$db->query("INSERT INTO 202_clicks_tracking SET click_id=9700, c1_id=0, c2_id=0, c3_id=0, c4_id=0,
            customer_id=$id");

        return [$ltv, $id];
    }

    /**
     * Every /ltv read answers money and measures as JSON numbers and counts
     * and times as integers, as the customer reads above do. The rest of
     * /ltv answered mysqli's text: GET /ltv/subscriptions a subscription's
     * amount ("29.99000") where the customer detail answered 29.99, the
     * breakdowns every amount and their order counts ("4"), the products a
     * price, the companies and ABM reads their money, averages and times.
     * The reads are the router's own list, so a GET route added to the
     * group fails here until it is held to the same.
     */
    public function testEveryLtvReadServesNumbers(): void
    {
        $seed = $this->seedEveryRead();
        $answers = [];
        foreach (self::everyLtvRead($seed) as $label => [$route, $read]) {
            $answers[$label] = $read();
            self::assertNoNumericText($answers[$label], $label);
        }

        $first = static fn (string $label): array => $answers[$label]['data'][0];
        $sub = $first('GET /ltv/subscriptions');
        self::assertSame([29.99, 29.99, 54.125, 1], [$sub['amount'], $sub['mrr'], $sub['customer_ltv'], $sub['billing_interval_count']]);
        self::assertSame('7002', $sub['external_sub_id'], 'text stays text');

        // The click-acquired customer: $20 on one order, $0.25 a click.
        $acquisition = static fn (array $r): array => [
            $r['customers'], $r['total_revenue'], $r['avg_ltv'], $r['total_orders'], $r['aov'], $r['repeat_rate'],
            $r['mrr'], $r['spend'], $r['cac'], $r['ltv_cac'],
        ];
        self::assertSame([1, 20.0, 20.0, 1, 20.0, 0.0, 0.0, 0.5, 0.5, 40.0], $acquisition($first('GET /ltv/breakdown?by=campaign')));
        $byAccount = $first('GET /ltv/breakdown?by=ppc_account');
        self::assertSame([1, 20.0, 20.0, 1, 20.0, 0.0, 0.0, 0.25, 0.25, 80.0], $acquisition($byAccount));
        self::assertSame('4455', $byAccount['name'], 'a name of digits stays text');
        self::assertSame([['7001', 1, 1, 2.0, 49.0, 49.0, 49.0, 0.0], ['ADDON', 1, 1, 1.5, 10.125, 10.125, 10.125, 0.0]], array_map(
            static fn (array $r): array => [
                $r['sku'], $r['customers'], $r['orders'], $r['units'], $r['total_revenue'], $r['avg_revenue_per_customer'],
                $r['aov'], $r['repeat_rate'],
            ],
            $answers['GET /ltv/breakdown?by=product']['data']
        ), 'units is a measure (1.5)');

        self::assertSame([12.5, null, null], array_column($answers['GET /ltv/products']['data'], 'price'), 'a product with no price stays null');
        self::assertSame(12.5, $answers['PATCH /ltv/products/{id}']['data']['price']);
        self::assertSame(12.5, $answers['DELETE /ltv/products/{id}?dry_run=1']['data']['record']['price']);

        $rollup = static fn (array $r): array => [$r['contacts'], $r['order_count'], $r['total_revenue'], $r['mrr']];
        [$acme, $beta] = $answers['GET /ltv/companies']['data'];
        self::assertSame([1, 1, 20.0, 0.0], $rollup($acme));
        self::assertGreaterThan(0, $acme['last_activity_time']);
        self::assertSame([0, 0, 0.0, 0.0, 0], [...$rollup($beta), $beta['last_activity_time']], 'a company with no customer');

        $account = $first('GET /ltv/abm');
        self::assertSame(['Acme', 1, 20.0, 0.0, 1, 1, 30.0, 0.0], [
            $account['company'], $account['contacts'], $account['total_revenue'], $account['mrr'],
            $account['engagements'], $account['custom_events'], $account['avg_time_on_page'], $account['avg_scroll_depth'],
        ]);
        $contact = $first('GET /ltv/abm/company');
        self::assertSame([1, 20.0, 0.0, 1, 30.0], [
            $contact['order_count'], $contact['total_revenue'], $contact['mrr'], $contact['engagements'], $contact['avg_time_on_page'],
        ]);
        self::assertIsInt($contact['last_activity'], 'a time is an integer (GREATEST() answered text)');
        self::assertGreaterThan(0, $contact['last_activity']);

        $fields = array_column($answers['GET /ltv/fields']['data'], 'options', 'field_key');
        self::assertSame(['10', '20'], $fields['tier'], "a select field's choices stay text");
        self::assertSame(['plan' => '7'], $answers['GET /ltv/integrations']['data'][0]['config'], 'a config is as sent');
    }

    /**
     * docs/openapi.yaml types every /ltv read: each one's 200 answer refers
     * to a components schema, and the answer has that schema's keys, each of
     * the JSON type it gives, into every schema it refers to. Until 1.9.79
     * all but the customer reads were `additionalProperties: true`, and
     * GET /ltv/abm's list was documented as an object.
     */
    public function testEveryLtvAnswerHasTheSpecsKeysAndTypes(): void
    {
        $seed = $this->seedEveryRead();
        $schemas = self::specSchemas();
        foreach (self::everyLtvRead($seed) as $label => [$route, $read, $schema, $shape]) {
            [$method, $path] = explode(' ', (string) preg_replace('/\?.*/', '', $route), 2);
            if ($shape !== 'record') {
                // A dry run's answer is documented by its description alone, as every DELETE's is.
                self::assertStringContainsString(
                    "#/components/schemas/$schema",
                    self::specOperation($path, strtolower($method)),
                    "$label: docs/openapi.yaml's 200 answer for $method $path refers to $schema"
                );
            }
            $data = $read()['data'];
            $rows = match ($shape) {
                'list' => $data,
                'record' => [$data['record']],
                default => [$data],
            };
            self::assertNotSame([], $rows, "$label has a row to compare");
            foreach ($rows as $i => $row) {
                self::assertIsArray($row, "$label: a $schema");
                self::assertMatchesSchema($schemas, $schema, $row, "$label.$i");
            }
        }
    }

    /**
     * Every /ltv read and the writes that answer a record the reads list,
     * by label: [route, the answer, the schema of its data, and whether the
     * data is that schema, a list of it, or a dry run's record]. The GET
     * routes are held to the router's /ltv read group.
     *
     * @param array{ltv: \Api\V3\Controllers\LtvController, customer: int, product: int, company: int, webhook: int} $seed
     * @return array<string, array{0: string, 1: callable(): array<string, mixed>, 2: string, 3: string}>
     */
    private static function everyLtvRead(array $seed): array
    {
        ['ltv' => $ltv, 'customer' => $id, 'product' => $product, 'company' => $company, 'webhook' => $webhook] = $seed;
        $tests = new \Api\V3\Controllers\OfferTestsController(self::$db, 1);
        $approval = str_repeat('a', 64);
        // A published test keeps its versioned goal even after the campaign drops it.
        $snapshot = json_encode([
            'account' => $tests->discover([])['data']['account'],
            'pool' => 'studio', 'pool_revision' => 1, 'campaign' => 8,
            'site' => 'studio', 'experiment' => 'example', 'version' => 1, 'section' => 'hero',
            'primary' => 'net_revenue', 'attribution_hours' => 168, 'observation_days' => 90,
            'goals' => [['id' => 3, 'version' => 1, 'role' => 'conversion']],
            'page' => [
                'status' => 'running', 'control' => 'control', 'variants' => ['control', 'team'],
                'section_config' => ['key' => 'hero', 'variants' => [
                    ['key' => 'control', 'control' => true], ['key' => 'team'],
                ]],
            ],
            'offer' => ['campaign' => 8, 'priority' => 90],
            'url' => 'https://studio.example/team', 'revision' => 1,
        ], JSON_THROW_ON_ERROR);
        self::$db->query("INSERT INTO 202_offer_tests SET user_id=1,approval='$approval',pool='studio',campaign_id=8,
            experiment='example',revision=1,active=1,snapshot='$snapshot',published_at=UNIX_TIMESTAMP()");
        $reads = [
            'GET /ltv/offer-tests' => [fn () => $tests->discover([]), 'OfferTestDiscovery', 'object'],
            'GET /ltv/offer-tests/report' => [fn () => $tests->report(['approval' => $approval]), 'OfferTestReport', 'object'],
            'GET /ltv/offer-pools' => [fn () => $ltv->offerPools(), 'LtvOfferPools', 'object'],
            'GET /ltv/summary' => [fn () => $ltv->summary([]), 'LtvSummary', 'object'],
            'GET /ltv/customers' => [fn () => $ltv->customers([]), 'LtvCustomer', 'list'],
            'GET /ltv/customers/{id}' => [fn () => $ltv->customerDetail($id), 'LtvCustomerDetail', 'object'],
            'GET /ltv/customers/{id}/ledger' => [fn () => $ltv->ledger($id, []), 'LtvLedgerPage', 'object'],
            'GET /ltv/revenue/receipts/{batch}' => [
                fn () => $ltv->reconciliationReceipt($seed['batch']), 'LtvRevenueReviewData', 'object',
            ],
            'GET /ltv/revenue/missing-references' => [fn () => $ltv->missingReferences([]), 'LtvMissingReferences', 'object'],
            'GET /ltv/revenue/{id}/references' => [
                fn () => $ltv->revenueReferences((int) self::$db->query(
                    'SELECT MIN(event_id) FROM 202_revenue_events WHERE user_id = 1'
                )->fetch_row()[0]),
                'LtvRevenueReferences', 'object',
            ],
            'GET /ltv/customers/{id}/engagement' => [fn () => $ltv->customerEngagement($id, []), 'LtvCustomerEngagement', 'object'],
            'GET /ltv/customers/{id}/next-offer' => [fn () => $ltv->customerNextOffer($id), 'LtvNextOffer', 'object'],
            'GET /ltv/abm' => [fn () => $ltv->abm([]), 'LtvAbmAccount', 'list'],
            'GET /ltv/abm/company' => [fn () => $ltv->abmCompany(['name' => 'Acme']), 'LtvAbmContact', 'list'],
            'GET /ltv/breakdown?by=campaign' => [fn () => $ltv->breakdown([]), 'LtvAcquisitionBreakdownRow', 'list'],
            'GET /ltv/breakdown?by=ppc_account' => [fn () => $ltv->breakdown(['by' => 'ppc_account']), 'LtvAcquisitionBreakdownRow', 'list'],
            'GET /ltv/breakdown?by=landing_page' => [fn () => $ltv->breakdown(['by' => 'landing_page']), 'LtvAcquisitionBreakdownRow', 'list'],
            'GET /ltv/breakdown?by=product' => [fn () => $ltv->breakdown(['by' => 'product']), 'LtvProductBreakdownRow', 'list'],
            'GET /ltv/cohorts' => [fn () => $ltv->cohorts([]), 'LtvCohort', 'list'],
            'GET /ltv/mrr' => [fn () => $ltv->mrr(), 'LtvMrr', 'object'],
            'GET /ltv/predict' => [fn () => $ltv->predict([]), 'LtvPrediction', 'object'],
            'GET /ltv/predict?by=campaign' => [fn () => $ltv->predict(['by' => 'campaign']), 'LtvPredictionByGroup', 'object'],
            'GET /ltv/predict?by=product' => [fn () => $ltv->predict(['by' => 'product']), 'LtvPredictionByGroup', 'object'],
            'GET /ltv/products' => [fn () => $ltv->products([]), 'LtvProduct', 'list'],
            'GET /ltv/companies' => [fn () => $ltv->listCompanies([]), 'LtvCompanyRollup', 'list'],
            'GET /ltv/subscriptions' => [fn () => $ltv->listSubscriptions([]), 'LtvSubscription', 'list'],
            'GET /ltv/fields' => [fn () => $ltv->fieldsList(), 'LtvField', 'list'],
            'GET /ltv/webhooks' => [fn () => $ltv->listWebhooks(), 'LtvWebhook', 'list'],
            'GET /ltv/webhooks/{id}/deliveries' => [fn () => $ltv->webhookDeliveries($webhook, []), 'LtvWebhookDelivery', 'list'],
            'GET /ltv/integrations' => [fn () => $ltv->listIntegrations(), 'LtvIntegration', 'list'],
            'PATCH /ltv/products/{id}' => [fn () => $ltv->updateProduct($product, ['name' => 'Priced']), 'LtvProduct', 'object'],
            'DELETE /ltv/products/{id}?dry_run=1' => [fn () => $ltv->deleteProductPreview($product), 'LtvProduct', 'record'],
            'PATCH /ltv/companies/{id}' => [fn () => $ltv->patchCompany($company, ['name' => 'Acme']), 'LtvCompany', 'object'],
            'DELETE /ltv/companies/{id}?dry_run=1' => [fn () => $ltv->deleteCompanyPreview($company), 'LtvCompany', 'record'],
        ];

        $covered = [];
        foreach (array_keys($reads) as $label) {
            if (str_starts_with($label, 'GET ')) {
                $covered[] = preg_replace('/^GET |\?.*$/', '', $label);
            }
        }
        $covered = array_values(array_unique($covered));
        sort($covered);
        self::assertSame(self::ltvReadRoutes(), $covered, "every GET in api/v3/index.php's /ltv group is read here");

        $everyRead = [];
        foreach ($reads as $label => [$read, $schema, $shape]) {
            $everyRead[$label] = [$label, $read, $schema, $shape];
        }

        return $everyRead;
    }

    /**
     * The GET routes api/v3/index.php registers in its /ltv groups, with the
     * prefix: /ltv/customers/{id} as written there.
     *
     * @return list<string>
     */
    private static function ltvReadRoutes(): array
    {
        $index = (string) file_get_contents(dirname(__DIR__, 2) . '/api/v3/index.php');
        $routes = [];
        foreach (explode('$router->group(', $index) as $group) {
            if (!str_starts_with($group, "'/ltv',")) {
                continue;
            }
            preg_match_all('/\$r->get\(\s*\'([^\']+)\'/', $group, $gets);
            foreach ($gets[1] as $path) {
                $routes[] = '/ltv' . $path;
            }
        }
        sort($routes);
        self::assertContains('/ltv/summary', $routes, 'the /ltv read group is found in api/v3/index.php');

        return $routes;
    }

    /** One operation of a path in docs/openapi.yaml, as text: from `  $path:` its `    $method:` up to the next. */
    private static function specOperation(string $path, string $method): string
    {
        $spec = (string) file_get_contents(dirname(__DIR__, 2) . '/docs/openapi.yaml');
        $start = strpos($spec, "\n  $path:\n");
        self::assertNotFalse($start, "$path is in docs/openapi.yaml");
        $end = strpos($spec, "\n  /", $start + 1);
        $block = substr($spec, $start, $end === false ? null : $end - $start);
        $op = strpos($block, "\n    $method:\n");
        self::assertNotFalse($op, "$path has a $method operation");
        $next = preg_match('/\n    (get|post|put|patch|delete):\n/', $block, $m, PREG_OFFSET_CAPTURE, $op + 1) === 1
            ? $m[0][1]
            : strlen($block);

        return substr($block, $op, $next - $op);
    }

    /**
     * seedCustomerReads(), and what the rest of /ltv reads: a customer
     * acquired by a click on campaign 7 through traffic source account 3
     * (named "4455") and landing page 4, at a company with an engagement
     * event; a second company with no customer; a priced product; a select
     * field whose choices are digits; a webhook with a delivery; an
     * integration.
     *
     * @return array{ltv: \Api\V3\Controllers\LtvController, customer: int, product: int, company: int, webhook: int}
     */
    private function seedEveryRead(): array
    {
        [$ltv, $id] = $this->seedCustomerReads();
        $db = self::$db;
        foreach (['202_ppc_accounts', '202_landing_pages', '202_ltv_webhooks', '202_outbox', '202_ltv_webhook_deliveries', '202_ltv_integrations'] as $table) {
            $db->query('TRUNCATE TABLE ' . $table);
        }
        $db->query("INSERT INTO 202_ppc_accounts SET ppc_account_id=3, user_id=1, ppc_account_name='4455'");
        $db->query("INSERT INTO 202_landing_pages SET landing_page_id=4, user_id=1, landing_page_url='https://lp.example.com/',
            landing_page_nickname='LP'");
        foreach (['202_clicks', '202_clicks_spy'] as $table) {
            $db->query("INSERT INTO $table SET click_id=9701, user_id=1, aff_campaign_id=7, ppc_account_id=3, landing_page_id=4,
                click_payout=20, click_cpc=0.25, click_lead=0, click_time=1700000000");
        }
        $log = $this->log(9701);
        $log['click_payout'] = '20.0';
        p202RecordConversion($db, $log, \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID, '', true, '20.0', 'EVERY-1', [
            'customer_ref' => '0044', 'customer_crm' => ['company' => 'Acme'],
        ], []);
        $acquired = (int) $this->scalar("SELECT customer_id FROM 202_customers WHERE primary_ref = '0044'");
        $ltv->recordEngagementEvent(['customer_id' => $acquired, 'event' => 'time_on_page', 'value' => 30]);
        $ltv->createCompany(['name' => 'Beta']);
        $company = (int) $this->scalar("SELECT company_id FROM 202_companies WHERE name = 'Acme'");
        $product = (int) $ltv->upsertProduct(['external_product_id' => '7003', 'name' => 'Priced', 'price' => 12.5])['data']['product_id'];
        $ltv->createField(['field_key' => 'tier', 'field_type' => 'select', 'options' => ['10', '20']]);
        $db->query("INSERT INTO 202_ltv_webhooks SET webhook_id=5, user_id=1, webhook_url='https://hooks.example.com/ltv',
            webhook_secret='s', subscribed_events='', status='active', created_at=1, updated_at=1");
        $db->query("INSERT INTO 202_outbox SET channel='webhook', message_id='msg_5', endpoint_id=5, user_id=1, event_name='revenue.recorded',
            payload='{}', status='failed', attempts=6, next_attempt_at=0, last_status_code=500, last_response_body='502',
            created_at=1, updated_at=1");
        $ltv->createIntegration(['provider' => 'stripe', 'name' => '123', 'config' => ['plan' => '7']]);

        // Match the saved order so reading a receipt leaves the other totals unchanged.
        $order = $ltv->ledger($id, ['transaction_id' => '1001'])['data']['events'][0];
        $input = ['export' => ['version' => 1, 'profiles' => [[
            'customer_id' => $id, 'customer_ref' => '0042',
            'events' => [array_intersect_key($order, array_flip([
                'transaction_id', 'event_type', 'amount', 'currency', 'occurred_at',
            ]))],
        ]]]];
        $review = $ltv->previewReconciliation($input)['data'];
        self::assertSame('matched', $review['rows'][0]['status']);
        $ltv->applyReconciliation(['batch_id' => $review['batch_id']] + $input);

        return ['batch' => $review['batch_id'], 'ltv' => $ltv, 'customer' => $id, 'product' => $product, 'company' => $company, 'webhook' => 5];
    }

    /**
     * Each components schema of docs/openapi.yaml whose properties are
     * written one to a line in flow style (`name: {type: number, ...}`), by
     * name: each property's type, whether it is nullable and the schema it
     * refers to (`{$ref: ...}`, or an array's `items: {$ref: ...}`), with an
     * allOf's referenced schema folded in, and its `required: [...]` list
     * when it gives one. Read as text, as LedgerReadsOpenApiTest reads the
     * spec: no YAML library ships with the project.
     *
     * @return array<string, array{properties: array<string, array{0: string, 1: bool, 2: ?string}>, required: ?list<string>}>
     */
    private static function specSchemas(): array
    {
        $spec = (string) file_get_contents(dirname(__DIR__, 2) . '/docs/openapi.yaml');
        $components = substr($spec, (int) strpos($spec, "\ncomponents:\n"));
        $blocks = preg_split('/\n(?=    [A-Za-z]\w*:\n)/', $components) ?: [];
        $schemas = [];
        $allOf = [];
        $refPattern = '\$ref: \'#\/components\/schemas\/(\w+)\'';
        foreach ($blocks as $block) {
            if (preg_match('/^    (\w+):\n/', $block, $name) !== 1) {
                continue;
            }
            $schemas[$name[1]] = ['properties' => [], 'required' => null];
            preg_match_all('/^ {8,10}(\w+): \{type: (\w+)(.*)\}$/m', $block, $props, PREG_SET_ORDER);
            foreach ($props as [, $property, $type, $rest]) {
                $items = preg_match('/items: \{' . $refPattern . '\}/', $rest, $item) === 1 ? $item[1] : null;
                $schemas[$name[1]]['properties'][$property] = [$type, str_contains($rest, 'nullable: true'), $items];
            }
            preg_match_all('/^ {8,10}(\w+): \{' . $refPattern . '\}$/m', $block, $refs, PREG_SET_ORDER);
            foreach ($refs as [, $property, $ref]) {
                $schemas[$name[1]]['properties'][$property] = ['object', false, $ref];
            }
            if (preg_match('/^      required: \[(.*)\]$/m', $block, $required) === 1) {
                $schemas[$name[1]]['required'] = array_map('trim', explode(',', $required[1]));
            }
            if (preg_match('/^      allOf:\n      - ' . $refPattern . '$/m', $block, $ref) === 1) {
                $allOf[$name[1]] = $ref[1];
            }
        }
        foreach ($allOf as $schema => $base) {
            $schemas[$schema]['properties'] = ($schemas[$base]['properties'] ?? []) + $schemas[$schema]['properties'];
        }

        return $schemas;
    }

    /**
     * $row has the keys $schema documents, each of the JSON type it gives,
     * and so on into each schema a property refers to. A schema with a
     * `required` list may leave out the keys it does not name.
     *
     * @param array<string, array{properties: array<string, array{0: string, 1: bool, 2: ?string}>, required: ?list<string>}> $schemas
     * @param array<string, mixed> $row
     */
    private static function assertMatchesSchema(array $schemas, string $schema, array $row, string $where): void
    {
        self::assertArrayHasKey($schema, $schemas, "$schema is in docs/openapi.yaml with its properties");
        self::assertNotSame([], $schemas[$schema]['properties'], "$schema has its properties in flow style");
        $properties = $schemas[$schema]['properties'];
        $documented = array_keys($properties);
        $served = array_keys($row);
        sort($documented);
        sort($served);
        $required = $schemas[$schema]['required'];
        if ($required === null) {
            self::assertSame($documented, $served, "$where: the keys $schema documents are the keys served");
        } else {
            self::assertSame([], array_values(array_diff($served, $documented)), "$where: keys $schema does not document");
            self::assertSame([], array_values(array_diff($required, $served)), "$where: keys $schema requires");
        }
        foreach ($properties as $property => [$type, $nullable, $ref]) {
            if (!array_key_exists($property, $row)) {
                continue;
            }
            $value = $row[$property];
            if ($value === null) {
                self::assertTrue($nullable, "$where: $property is null, which $schema does not say it may be");
                continue;
            }
            // A list or an object as JSON writes it: PHP's [] is a list.
            $json = (string) json_encode($value);
            $is = match ($type) {
                'integer' => is_int($value),
                'number' => is_float($value) || is_int($value),
                'string' => is_string($value),
                'boolean' => is_bool($value),
                'array' => str_starts_with($json, '['),
                'object' => str_starts_with($json, '{'),
                default => false,
            };
            self::assertTrue($is, "$where: $property is " . get_debug_type($value) . " $json, $schema says $type");
            if ($ref !== null && is_array($value)) {
                foreach ($type === 'array' ? $value : [$value] as $i => $item) {
                    self::assertIsArray($item, "$where.$property: $ref is an object");
                    self::assertMatchesSchema($schemas, $ref, $item, $type === 'array' ? "$where.$property.$i" : "$where.$property");
                }
            }
        }
    }

    /** A numeric string anywhere in $value but a text field (or a free-form one, LTV_FREE_FORM_FIELDS). */
    private static function assertNoNumericText(mixed $value, string $path): void
    {
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                if (!in_array($key, self::LTV_FREE_FORM_FIELDS, true)) {
                    self::assertNoNumericText($item, $path . '.' . $key);
                }
            }

            return;
        }
        $field = substr($path, (int) strrpos($path, '.') + 1);
        if (is_string($value) && is_numeric($value) && !in_array($field, self::LTV_TEXT_FIELDS, true)) {
            self::fail("$path is the string \"$value\": money is a JSON number, and a count or a time an integer");
        }
    }

    public function testNextOfferRebuildAndScoringEndToEnd(): void
    {
        foreach ([[7, 'Offer A'], [8, 'Offer B'], [9, 'Offer C'], [10, 'Offer D']] as [$id, $name]) {
            self::$db->query("INSERT INTO 202_aff_campaigns SET aff_campaign_id={$id}, user_id=1,
                aff_campaign_name='{$name}', aff_campaign_url='https://example.com/offer-{$id}'");
        }

        // Purchase journeys (each conversion takes its click's campaign):
        //  c1: A then B            (A->B adjacent)
        //  c2: A then C then B     (A->C and C->B adjacent, A->B eventual)
        //  c3: A then D, D voided  (deleted sales must leave no transitions)
        $buy = function (int $clickId, string $ref, int $campaignId, int $convTime, string $tx): int {
            $this->insertClick($clickId, 10.0, 0.0, $campaignId);
            $log = $this->log($clickId);
            $log['conv_time'] = $convTime;
            $result = p202RecordConversion(self::$db, $log, \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID, '', true, '10.0', $tx, ['customer_ref' => $ref], []);

            return (int) $result['conv_id'];
        };
        $buy(7000, 'no-c1', 7, 1700000100, 'NO-1');
        $buy(7001, 'no-c1', 8, 1700000200, 'NO-2');
        $buy(7002, 'no-c2', 7, 1700000100, 'NO-3');
        $buy(7003, 'no-c2', 9, 1700000200, 'NO-4');
        $buy(7004, 'no-c2', 8, 1700000300, 'NO-5');
        $buy(7005, 'no-c3', 7, 1700000100, 'NO-6');
        $voidedConv = $buy(7006, 'no-c3', 10, 1700000200, 'NO-7');
        (new \Prosper202\Conversion\MysqlConversionRepository(self::$conn))->softDelete($voidedConv, 1);

        $repo = new \Prosper202\Ltv\MysqlRecommendationRepository(self::$conn);
        self::assertGreaterThan(0, $repo->rebuildTransitions(1, 1700001000));

        // A->B: c1 direct + c2 eventual (C sits between); everyone bought A.
        $ab = $this->row('SELECT * FROM 202_offer_transitions WHERE from_campaign_id=7 AND to_campaign_id=8');
        self::assertSame(2, (int) $ab['transition_count']);
        self::assertSame(1, (int) $ab['adjacent_count'], "c2's A->B went through C — eventual, not adjacent");
        self::assertSame(3, (int) $ab['from_customers']);
        self::assertSame(1700000300, (int) $ab['last_seen_at']);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM 202_offer_transitions WHERE to_campaign_id=10'), 'voided sales feed no transitions');

        // c3 converted only on A (their D purchase was voided): both B and C
        // qualify; B wins on blended confidence x lift x value.
        $customerId = (int) $this->scalar("SELECT customer_id FROM 202_customers WHERE primary_ref='no-c3'");
        $offer = $repo->nextOffer(1, $customerId, 1700001000);
        self::assertNotNull($offer);
        self::assertSame(8, $offer['campaign_id']);
        self::assertSame('Offer B', $offer['name']);
        self::assertSame('https://example.com/offer-8', $offer['url']);
        self::assertSame('transition', $offer['why']['basis']);
        self::assertSame(1, $offer['why']['direct_transitions']);
        self::assertSame(1, $offer['why']['eventual_transitions']);
        self::assertSame([7], $offer['why']['based_on_campaigns']);
        self::assertSame('expected_value', $offer['why']['ranked_by'], 'purchases carry amounts, so ranking is by expected value');
        self::assertSame(10.0, (float) $offer['why']['avg_order_value']);

        // A customer who bought everything transitionable falls back to the
        // account's top campaign minus their history — here: nothing new.
        $c2 = (int) $this->scalar("SELECT customer_id FROM 202_customers WHERE primary_ref='no-c2'");
        $fallback = $repo->nextOffer(1, $c2, 1700001000);
        self::assertNull($fallback, 'c2 already bought A, B and C — nothing left to suggest');
    }

    public function testNextOfferColdStartTiersForCustomersWithoutConversionHistory(): void
    {
        self::$db->query("INSERT INTO 202_aff_campaigns SET aff_campaign_id=7, user_id=1,
            aff_campaign_name='Offer A', aff_campaign_url='https://example.com/a'");

        $customers = new MysqlCustomerRepository(self::$conn);
        $crm = new MysqlCustomerCrmRepository(self::$conn, $customers, new MysqlCustomerFieldRepository(self::$conn));
        $recs = new \Prosper202\Ltv\MysqlRecommendationRepository(self::$conn);

        // The majority case: revenue arrives via API/subscriptions, so there
        // is no conversion-linked history — but the customer's stamped clicks
        // show live interest in campaign 7.
        $browser = $crm->upsert(1, ['customer_ref' => 'cold-browser']);
        $this->insertClick(9100, 0.0);
        self::$db->query("INSERT INTO 202_clicks_tracking SET click_id=9100, c1_id=0, c2_id=0, c3_id=0, c4_id=0, customer_id=$browser");

        $offer = $recs->nextOffer(1, $browser, 1700000100);
        self::assertNotNull($offer);
        self::assertSame(7, $offer['campaign_id']);
        self::assertSame('engagement', $offer['why']['basis'] ?? null, 'their own browsing beats the account average');

        $subscriptions = new \Prosper202\Ltv\MysqlSubscriptionRepository(self::$conn, $customers);
        $subscriptions->upsert(1, ['external_sub_id' => 'active-browser', 'amount' => 10.0,
            'status' => 'active', 'customer_id' => $browser, 'started_at' => 1699990000]);
        $offer = $recs->nextOffer(1, $browser, 1700000100);
        self::assertSame(7, $offer['campaign_id'] ?? null);
        self::assertSame('engagement', $offer['why']['basis'] ?? null);

        // No signal at all -> the account's top campaign of the RECENT window.
        // Campaign 9 has MORE recent conversion rows, but they are negative-
        // payout corrections — they must neither rank nor qualify it.
        $blank = $crm->upsert(1, ['customer_ref' => 'cold-blank']);
        self::$db->query('INSERT INTO 202_conversion_logs SET click_id=9101, user_id=1, click_payout=10, campaign_id=7, conv_time=1700000000, deleted=0');
        self::$db->query("INSERT INTO 202_aff_campaigns SET aff_campaign_id=9, user_id=1,
            aff_campaign_name='Refund Trap', aff_campaign_url='https://example.com/9'");
        self::$db->query('INSERT INTO 202_conversion_logs SET click_id=9102, user_id=1, campaign_id=9, conv_time=1700000050, deleted=0, click_payout=-10');
        self::$db->query('INSERT INTO 202_conversion_logs SET click_id=9103, user_id=1, campaign_id=9, conv_time=1700000060, deleted=0, click_payout=-10');
        $offer = $recs->nextOffer(1, $blank, 1700000100);
        self::assertNotNull($offer);
        self::assertSame(7, $offer['campaign_id'], 'corrections-only campaigns never win the fallback');
        self::assertSame('account_top_recent', $offer['why']['basis'] ?? null);

        // ...but never a stale one: when every conversion predates the
        // window, the honest answer is null ("not enough data"), not a
        // retired campaign.
        self::assertNull($recs->nextOffer(1, $blank, 1700000100 + 200 * 86400), 'no recent signal means no suggestion');

        // Deleted campaigns are invisible to every tier, browsing included.
        self::$db->query('UPDATE 202_aff_campaigns SET aff_campaign_deleted=1 WHERE aff_campaign_id=7');
        self::assertNull($recs->nextOffer(1, $browser, 1700000100), 'a deleted campaign must never be suggested');
    }

    public function testTheBeaconStampsAndMintsOnlyForASignedRef(): void
    {
        $now = time();
        self::$db->query('INSERT IGNORE INTO 202_users_pref SET user_id=1');
        self::$db->query("UPDATE 202_users_pref SET user_ltv_personalization_fields='first_name' WHERE user_id=1");

        try {
            $customers = new MysqlCustomerRepository(self::$conn);
            $cid = $customers->resolveOrCreateByAlias(1, 'custom', 'beacon-1', [], null, $now);
            $link = (new IdentityKeys(self::$conn))->forUser(1)['link'];
            $sign = static fn (string $canonical): string => \Prosper202\Identity\CustomerId::sign($link, $canonical);
            $stamped = fn (int $click): int => (int) $this->scalar(
                "SELECT COUNT(*) FROM 202_clicks_tracking WHERE click_id=$click AND customer_id=$cid"
            );
            $tokens = fn (): int => (int) $this->scalar(
                "SELECT COUNT(*) FROM 202_personalization_tokens WHERE customer_id=$cid"
            );

            $refs = [
                9401 => ['cust' => 'beacon-1'],
                9402 => ['cust' => 'beacon-1', 'cust_sig' => str_repeat('0', 64)],
                9403 => ['cust' => 'beacon-1', 'cust_sig' => $sign('custom:beacon-2')],
            ];
            foreach ($refs as $click => $get) {
                $js = p202MintPersonalizationCookieJs(self::$db, 1, $get, $click);
                self::assertSame('', $js, "click $click: no token");
                self::assertSame(0, $stamped($click), "click $click: the visit is not stamped as the customer's");
            }
            self::assertSame(0, $tokens());

            $signed = ['cust' => 'beacon-1', 'cust_sig' => $sign('custom:beacon-1')];
            $js = p202MintPersonalizationCookieJs(self::$db, 1, $signed, 9404);
            self::assertStringContainsString("createCookie('tracking202p13n'", $js, 'a signed ref still personalizes');
            self::assertSame(1, $stamped(9404));
            self::assertSame(1, $tokens());
        } finally {
            self::$db->query("UPDATE 202_users_pref SET user_ltv_personalization_fields='' WHERE user_id=1");
        }
    }

    public function testSealWinnerRecordsExactlyOneImpression(): void
    {
        $now = time();
        self::$db->query("INSERT INTO 202_aff_campaigns SET aff_campaign_id=7, user_id=1,
            aff_campaign_name='Offer A', aff_campaign_url='https://example.com/a'");
        self::$db->query('INSERT INTO 202_conversion_logs SET click_id=9300, user_id=1, click_payout=10, campaign_id=7, conv_time=' . ($now - 86400) . ', deleted=0');
        self::$db->query('INSERT IGNORE INTO 202_users_pref SET user_id=1');
        self::$db->query("UPDATE 202_users_pref SET user_ltv_personalization_fields='rec:next_offer' WHERE user_id=1");

        try {
            $customers = new MysqlCustomerRepository(self::$conn);
            $cid = $customers->resolveOrCreateByAlias(1, 'custom', 'seal-imp-1', [], null, $now);
            $p13n = new \Prosper202\Ltv\MysqlPersonalizationRepository(self::$conn);
            $token = $p13n->mint(1, $cid, 0, $now);

            // Winning the seal records the impression — once.
            $payload = $p13n->redeem($token, $now);
            self::assertSame('Offer A', $payload['next_offer_name'] ?? null);
            self::assertSame(1, (int) $this->scalar("SELECT COALESCE(SUM(times_shown), 0) FROM 202_offer_recommendations WHERE customer_id=$cid"));

            // Sealed replays render the same snapshot without counting again.
            $replay = $p13n->redeem($token, $now + 60);
            self::assertSame('Offer A', $replay['next_offer_name'] ?? null);
            self::assertSame(1, (int) $this->scalar("SELECT COALESCE(SUM(times_shown), 0) FROM 202_offer_recommendations WHERE customer_id=$cid"), 'replays never add impressions');

            // Operator revocation wins over replay: clearing the allowlist
            // (personalization off) goes dark immediately; restoring it
            // brings the sealed snapshot back.
            self::$db->query("UPDATE 202_users_pref SET user_ltv_personalization_fields='' WHERE user_id=1");
            self::assertSame([], $p13n->redeem($token, $now + 120), 'turning personalization off revokes sealed snapshots');
            self::$db->query("UPDATE 202_users_pref SET user_ltv_personalization_fields='rec:next_offer' WHERE user_id=1");
            $restored = $p13n->redeem($token, $now + 180);
            self::assertSame('Offer A', $restored['next_offer_name'] ?? null, 're-enabling restores the sealed replay');

            // The winner's sealed token is usable; garbage is not.
            self::assertTrue($p13n->tokenIsUsable($token, $now + 200));
            self::assertFalse($p13n->tokenIsUsable(str_repeat('x', 43), $now + 200));
        } finally {
            self::$db->query("UPDATE 202_users_pref SET user_ltv_personalization_fields='' WHERE user_id=1");
        }
    }

    public function testRecommendationFatigueLifecycleEndToEnd(): void
    {
        foreach ([[7, 'Offer A'], [8, 'Offer B']] as [$id, $name]) {
            self::$db->query("INSERT INTO 202_aff_campaigns SET aff_campaign_id=$id, user_id=1,
                aff_campaign_name='$name', aff_campaign_url='https://example.com/$id'");
        }

        $now = 1700000000 + 40 * 86400;
        $customers = new MysqlCustomerRepository(self::$conn);
        $crm = new MysqlCustomerCrmRepository(self::$conn, $customers, new MysqlCustomerFieldRepository(self::$conn));
        $recs = new \Prosper202\Ltv\MysqlRecommendationRepository(self::$conn);

        // The customer browses campaign 7 (stamped click) but never buys.
        $cid = $crm->upsert(1, ['customer_ref' => 'fat-1']);
        $this->insertClick(9200, 0.0);
        self::$db->query("INSERT INTO 202_clicks_tracking SET click_id=9200, c1_id=0, c2_id=0, c3_id=0, c4_id=0, customer_id=$cid");
        // Campaign 8 converts recently, so the account fallback has a target.
        self::$db->query('INSERT INTO 202_conversion_logs SET click_id=9209, user_id=1, click_payout=10, campaign_id=8, conv_time=' . ($now - 10 * 86400) . ', deleted=0');

        $offer = $recs->nextOffer(1, $cid, $now);
        self::assertSame(7, $offer['campaign_id'] ?? null, 'browsing interest picks campaign 7');

        // Shown on three visits, first 25 days ago: default fatigue (3, 21)
        // abandons it and the runner-up (recent account top) takes over.
        foreach ([25, 24, 23] as $daysAgo) {
            $recs->recordImpression(1, $cid, 7, 'lp', 'engagement', $now - $daysAgo * 86400);
        }
        self::assertSame(3, (int) $this->scalar("SELECT times_shown FROM 202_offer_recommendations WHERE customer_id=$cid AND campaign_id=7 AND surface='lp'"));

        $offer = $recs->nextOffer(1, $cid, $now);
        self::assertSame(8, $offer['campaign_id'] ?? null, 'the fatigued offer is abandoned for the runner-up');
        self::assertSame('account_top_recent', $offer['why']['basis'] ?? null);
        self::assertSame([7], $offer['why']['suppressed_campaigns'] ?? null);

        // A fresh click on campaign 7 AFTER it was last shown resets fatigue.
        $freshTime = $now - 86400;
        self::$db->query("INSERT INTO 202_clicks SET click_id=9201, user_id=1, aff_campaign_id=7, click_payout=0, click_cpc=0, click_lead=0, click_time=$freshTime");
        self::$db->query("INSERT INTO 202_clicks_spy SET click_id=9201, user_id=1, aff_campaign_id=7, click_payout=0, click_cpc=0, click_lead=0, click_time=$freshTime");
        self::$db->query("INSERT INTO 202_clicks_tracking SET click_id=9201, c1_id=0, c2_id=0, c3_id=0, c4_id=0, customer_id=$cid");
        $offer = $recs->nextOffer(1, $cid, $now);
        self::assertSame(7, $offer['campaign_id'] ?? null, 'fresh engagement lifts the suppression');
        self::assertSame('engagement', $offer['why']['basis'] ?? null);

        // API surface: an external sender logs the delivery explicitly.
        $controller = new \Api\V3\Controllers\LtvController(self::$db, 1);
        $logged = $controller->recordNextOfferImpression($cid, []);
        self::assertSame(201, $logged['_status']);
        self::assertSame(7, $logged['data']['campaign_id']);
        self::assertSame(1, (int) $this->scalar("SELECT times_shown FROM 202_offer_recommendations WHERE customer_id=$cid AND campaign_id=7 AND surface='api'"));

        // They finally buy campaign 7: the maintenance join stamps the
        // conversion onto the decision log (the reward signal), and
        // the campaign leaves fatigue consideration for good.
        $log = $this->log(9201);
        $log['click_time'] = $freshTime;
        $log['conv_time'] = $freshTime + 100; // after first_shown_at — the reward window
        p202RecordConversion(self::$db, $log, \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID, '', true, '25.0', 'FAT-1', ['customer_ref' => 'fat-1'], []);
        self::assertGreaterThan(0, $recs->stampRecommendationConversions(1));
        self::assertNotNull($this->scalar("SELECT converted_at FROM 202_offer_recommendations WHERE customer_id=$cid AND campaign_id=7 AND surface='lp'"));

        // Fatigue disabled by pref: campaign 7 is the account-top tie-winner
        // for a signal-less customer, and it carries 3 stale impressions —
        // with fatigue on it would be suppressed; with the pref at 0 it wins.
        self::$db->query('INSERT IGNORE INTO 202_users_pref SET user_id=1');
        self::$db->query("UPDATE 202_users_pref SET user_ltv_rec_fatigue='0' WHERE user_id=1");
        try {
            $cid2 = $crm->upsert(1, ['customer_ref' => 'fat-2']);
            foreach ([25, 24, 23] as $daysAgo) {
                $recs->recordImpression(1, $cid2, 7, 'lp', 'account_top_recent', $now - $daysAgo * 86400);
            }
            $offer = $recs->nextOffer(1, $cid2, $now);
            self::assertSame(7, $offer['campaign_id'] ?? null, 'pref 0 disables fatigue entirely');
            self::assertFalse(isset($offer['why']['suppressed_campaigns']), 'nothing is suppressed when fatigue is off');
        } finally {
            self::$db->query("UPDATE 202_users_pref SET user_ltv_rec_fatigue='' WHERE user_id=1");
        }
    }

    public function testCanceledSubscriptionInsertCountsTowardChurn(): void
    {
        $customers = new MysqlCustomerRepository(self::$conn);
        $crm = new MysqlCustomerCrmRepository(self::$conn, $customers, new MysqlCustomerFieldRepository(self::$conn));
        $subs = new \Prosper202\Ltv\MysqlSubscriptionRepository(self::$conn, $customers);
        $customerId = $crm->upsert(1, ['customer_ref' => 'import-cancel']);

        // A first-time import of an ALREADY-canceled subscription must stamp
        // canceled_at, or the trailing-churn window never sees it.
        $subs->upsert(1, ['external_sub_id' => 'SUB-CANCELED', 'amount' => 20.0, 'status' => 'canceled', 'customer_id' => $customerId]);
        self::assertNotNull($this->scalar("SELECT canceled_at FROM 202_subscriptions WHERE external_sub_id='SUB-CANCELED'"));

        $mrr = (new \Prosper202\Ltv\MysqlLtvRepository(self::$conn))->mrr(1);
        self::assertSame(1, (int) $mrr['churn_inputs']['canceled_in_window']);
    }

    /** A paid account with no campaign attribution and a second, unrelated business. */
    private function offerPoolFixture(bool $subscriber = true): array
    {
        $cid = (new MysqlCustomerRepository(self::$conn))->resolveOrCreateByAlias(1, 'custom', 'pool-test', [], null, time());
        foreach ([7 => 'Starter', 8 => 'Team', 9 => 'Visit', 10 => 'Addon', 11 => 'Extra'] as $id => $name) {
            $domain = $id === 9 ? 'shop' : 'studio';
            self::$db->query("INSERT INTO 202_aff_campaigns SET aff_campaign_id=$id, user_id=1,
                aff_campaign_name='$name', aff_campaign_url='https://$domain.example/$id'");
        }
        if ($subscriber) {
            self::$db->query("INSERT INTO 202_subscriptions SET customer_id=$cid, user_id=1,
                external_sub_id='sub-test', plan_name='Unlimited', status='active', mrr=0");
        }
        self::$db->query("INSERT INTO 202_products SET product_id=21, user_id=1, external_product_id='addon', sku='X1'");
        $policy = [
            'pools' => [
                ['id' => 'studio', 'name' => 'Studio', 'domains' => ['studio.example'], 'limit' => 1, 'days' => 7],
                ['id' => 'shop', 'name' => 'Shop', 'campaigns' => [9], 'mode' => 'manual'],
            ],
            'offers' => [
                ['campaign' => 7, 'priority' => 100, 'plan' => 'Unlimited'],
                ['campaign' => 8, 'priority' => 50, 'kind' => 'upgrade', 'requires' => ['plan:Unlimited']],
                ['campaign' => 9, 'priority' => 99],
                ['campaign' => 10, 'priority' => 10, 'product' => 21],
                ['campaign' => 11, 'kind' => 'context'],
            ],
        ];

        return [new \Api\V3\Controllers\LtvController(self::$db, 1), $cid, $policy];
    }

    public function testOfferPoolCohortHasExplanationsAndMatchesPublicationWithoutExposures(): void
    {
        [$api, $cid, $policy] = $this->offerPoolFixture();
        $customers = new MysqlCustomerRepository(self::$conn);
        $other = $customers->resolveOrCreateByAlias(1, 'custom', 'other-person', [], null, time());
        $customers->resolveOrCreateByAlias(2, 'custom', 'unrelated', [], null, time());
        self::$db->query("INSERT INTO 202_conversion_logs SET click_id=9011, user_id=1,
            click_payout=10, campaign_id=9, conv_time=UNIX_TIMESTAMP(), deleted=0");
        self::assertNull($api->customerNextOffer($cid)['data']);
        $page = $api->compareOfferPools(['policy' => $policy, 'limit' => 1])['data'];
        $first = $page['customers'][0];
        self::assertSame($cid, $first['customer_id']);
        self::assertSame($cid, $page['next_after']);
        self::assertNull($first['before']['campaign_id']);
        self::assertStringContainsString('Subscription', $first['before']['reason']);
        self::assertSame(8, $first['after']['campaign_id']);
        self::assertSame(0, $first['after']['evidence']['visited_campaigns']);
        self::assertGreaterThan(0, $first['after']['evidence']['owned_signals']);
        $exclusions = array_column($first['after']['excluded'], 'reason', 'campaign_id');
        self::assertStringContainsString('subscribed', $exclusions[7]);
        self::assertStringNotContainsString('https://', json_encode($page, JSON_THROW_ON_ERROR));
        $next = ['after' => $cid, 'revision' => 0, 'policy' => $policy];
        $last = $api->compareOfferPools($next)['data'];
        self::assertSame([$other], array_column($last['customers'], 'customer_id'));
        self::assertNull($last['next_after']);
        $all = $api->compareOfferPools(['policy' => $policy])['data'];
        self::assertSame(2, $all['changed']);
        self::assertSame(1, $all['distribution']['before'][9]);
        self::assertSame(1, $all['distribution']['after'][8]);
        self::assertSame(1, $all['distribution']['after']['none']);
        self::assertSame(0, $api->offerPools()['data']['revision']);
        $api->saveOfferPools(['revision' => 0, 'policy' => $policy]);
        $saved = $api->compareOfferPools([])['data'];
        self::assertSame(0, $saved['changed']);
        foreach ($all['customers'] as $row) {
            $live = $api->customerNextOffer($row['customer_id'])['data'];
            self::assertSame($row['after']['campaign_id'], $live['campaign_id'] ?? null);
        }
        $paused = $policy;
        $paused['pools'][0]['paused'] = true;
        $preview = $api->compareOfferPools(['policy' => $paused])['data'];
        self::assertSame(1, $preview['changed']);
        self::assertNull($preview['customers'][0]['after']['campaign_id']);
        self::assertSame(0, (int) self::$db->query('SELECT COUNT(*) FROM 202_offer_exposures')->fetch_row()[0]);
        $this->expectException(\Api\V3\Exception\ConflictException::class);
        $api->compareOfferPools($next);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testOfferPoolCohortComparesTwoPoliciesUnderWebWorkerMemoryLimit(): void
    {
        ini_set('memory_limit', '128M');
        $now = time();
        $api = new \Api\V3\Controllers\LtvController(self::$db, 1);
        $customers = new MysqlCustomerRepository(self::$conn);
        $cohort = [];
        foreach ([900001, 900002, 900003] as $click) {
            self::$db->query("INSERT INTO 202_clicks SET click_id=$click, user_id=1,
                aff_campaign_id=10001, click_time=$now");
            $cohort[] = $customers->resolveOrCreateByAlias(1, 'custom', "cohort-$click", [], $click, $now);
        }

        // Populate a full qualifying catalog without retaining the seed rows in PHP.
        self::$db->query('CREATE TEMPORARY TABLE cohort_campaigns (id INT NOT NULL PRIMARY KEY)');
        for ($first = 10001; $first <= 70000; $first += 1000) {
            $values = array_map(static fn (int $id): string => "($id)", range($first, $first + 999));
            self::$db->query('INSERT INTO cohort_campaigns (id) VALUES ' . implode(',', $values));
        }
        self::$db->query("INSERT INTO 202_aff_campaigns (aff_campaign_id, user_id, aff_campaign_name, aff_campaign_url)
            SELECT id, 1, CONCAT('Studio campaign ', id), CONCAT('https://studio.example/', id) FROM cohort_campaigns");
        self::$db->query("INSERT INTO 202_customers
            (customer_id, user_id, primary_ref, first_seen_time, last_activity_time, created_at, updated_at)
            SELECT id, 1, CONCAT('buyer-', id), $now, $now, $now, $now FROM cohort_campaigns");
        self::$db->query("INSERT INTO 202_conversion_logs
            (conv_id, click_id, campaign_id, user_id, click_payout, click_time, conv_time,
             time_difference, pixel_type, user_agent, customer_id, source, dedupe_key, currency)
            SELECT id, id, id, 1, 20, $now, $now, '', 3, '', id, 'postback', 'purchase', 'USD' FROM cohort_campaigns");
        self::$db->query("INSERT INTO 202_revenue_events
            (user_id, customer_id, event_type, amount, currency, occurred_at, source, conv_id, click_id, created_at)
            SELECT 1, id, 'purchase', 20, 'USD', $now, 'conversion', id, id, $now FROM cohort_campaigns");
        self::$db->query('DROP TEMPORARY TABLE cohort_campaigns');

        $policy = ['pools' => [
            ['id' => 'studio', 'name' => 'Studio', 'domains' => ['studio.example'], 'limit' => 3],
        ], 'offers' => []];
        $api->saveOfferPools(['revision' => 0, 'policy' => $policy]);
        $policy['pools'][0]['limit'] = 4;
        $request = ['policy' => $policy, 'revision' => 1, 'limit' => 2];
        $page = $api->compareOfferPools($request)['data'];
        self::assertSame(array_slice($cohort, 0, 2), array_column($page['customers'], 'customer_id'));
        self::assertSame($cohort[1], $page['next_after']);
        self::assertSame(1, $page['revision']);
        self::assertSame(2, $page['count']);
        self::assertSame(0, $page['changed']);
        foreach (['before', 'after'] as $side) {
            self::assertSame(['none' => 0, 10001 => 2], $page['distribution'][$side]);
            foreach ($page['customers'] as $row) {
                self::assertSame(10001, $row[$side]['campaign_id']);
                self::assertSame(1, $row[$side]['evidence']['buyers']);
                self::assertSame([], $row[$side]['excluded']);
            }
        }
        self::assertSame(3, $api->offerPools()['data']['policy']['pools'][0]['limit']);

        self::$db->query("UPDATE 202_aff_campaigns
            SET aff_campaign_name=RPAD(aff_campaign_name, 50, 'x'), aff_campaign_url=RPAD(aff_campaign_url, 229, 'x')");
        self::$db->query("UPDATE 202_aff_campaigns SET aff_campaign_url=CONCAT(aff_campaign_url,'x')
            WHERE aff_campaign_id <= 47216");
        $wide = $api->compareOfferPools($request)['data'];
        unset($wide['as_of'], $page['as_of']);
        self::assertSame($page, $wide);

        self::$db->query("INSERT INTO 202_offer_transitions
            (user_id, from_campaign_id, to_campaign_id, transition_count, from_customers, last_seen_at)
            SELECT 1, 10002, aff_campaign_id, 1, 50000, $now FROM 202_aff_campaigns WHERE aff_campaign_id <> 10002");
        $dense = $api->compareOfferPools(['after' => 10001, 'limit' => 1] + $request)['data'];
        self::assertSame(10002, $dense['next_after']);
        foreach (['before', 'after'] as $side) {
            self::assertSame(10001, $dense['customers'][0][$side]['campaign_id']);
            self::assertSame(1, $dense['customers'][0][$side]['evidence']['follow_on']);
            self::assertSame(1, $dense['customers'][0][$side]['excluded_count']);
        }

        self::$db->query("UPDATE 202_aff_campaigns SET aff_campaign_url=RPAD(aff_campaign_url, 350, 'x')");
        try {
            $api->compareOfferPools($request);
            self::fail('The full cohort must be refused when campaign text exceeds the comparison budget.');
        } catch (\Api\V3\Exception\ValidationException $e) {
            self::assertStringContainsString('16 MiB', $e->getFieldErrors()['policy']);
        }

        self::$db->query("UPDATE 202_aff_campaigns SET aff_campaign_url='https://studio.example/'");
        self::$db->query("INSERT INTO 202_aff_campaigns
            (aff_campaign_id, user_id, aff_campaign_name, aff_campaign_url)
            SELECT aff_campaign_id+100000, user_id, aff_campaign_name, aff_campaign_url
            FROM 202_aff_campaigns ORDER BY aff_campaign_id LIMIT 1");
        try {
            $api->compareOfferPools(['revision' => 1, 'limit' => 2]);
            self::fail('The full cohort must be refused when its campaign count exceeds the comparison budget.');
        } catch (\Api\V3\Exception\ValidationException $e) {
            self::assertStringContainsString('60,000 live campaigns', $e->getFieldErrors()['policy']);
        }
        self::assertSame(1, (int) $this->scalar('SELECT revision FROM 202_offer_pools WHERE user_id=1'));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM 202_offer_exposures'));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM 202_offer_recommendations'));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testOfferPoolCohortKeepsDenseSmallCatalogEvidenceUnderWebWorkerMemoryLimit(): void
    {
        ini_set('memory_limit', '128M');
        $now = time();
        $api = new \Api\V3\Controllers\LtvController(self::$db, 1);
        $customer = (new MysqlCustomerRepository(self::$conn))->resolveOrCreateByAlias(1, 'custom', 'bookstore', [], null, $now);
        self::$db->query('CREATE TEMPORARY TABLE cohort_books (id INT NOT NULL PRIMARY KEY)');
        $values = array_map(static fn (int $id): string => "($id)", range(10001, 10821));
        self::$db->query('INSERT INTO cohort_books (id) VALUES ' . implode(',', $values));
        self::$db->query("INSERT INTO 202_aff_campaigns (aff_campaign_id, user_id, aff_campaign_name, aff_campaign_url)
            SELECT id, 1, CONCAT('Book ', id), CONCAT('https://books.example/', id) FROM cohort_books");
        self::$db->query("INSERT INTO 202_conversion_logs
            (conv_id, click_id, campaign_id, user_id, click_payout, click_time, conv_time,
             time_difference, pixel_type, user_agent, customer_id, source, dedupe_key, currency)
            SELECT id, id, id, 1, 20, $now, $now, '', 3, '', $customer, 'postback', 'purchase', 'USD'
            FROM cohort_books WHERE id < 10821");
        self::$db->query("INSERT INTO 202_revenue_events
            (user_id, customer_id, event_type, amount, currency, occurred_at, source, conv_id, click_id, created_at)
            SELECT 1, $customer, 'purchase', 20, 'USD', $now, 'conversion', id, id, $now
            FROM cohort_books WHERE id < 10821");
        // A separate temporary copy keeps this cross join compatible with MySQL 8.
        self::$db->query('CREATE TEMPORARY TABLE cohort_book_destinations AS SELECT id FROM cohort_books');
        self::$db->query("INSERT INTO 202_offer_transitions
            (user_id, from_campaign_id, to_campaign_id, transition_count, from_customers, last_seen_at)
            SELECT 1, a.id, b.id, 1, 50000, $now
            FROM cohort_books a JOIN cohort_book_destinations b ON a.id < b.id");
        self::$db->query('DROP TEMPORARY TABLE cohort_book_destinations, cohort_books');

        $policy = ['pools' => [
            ['id' => 'books', 'name' => 'Books', 'domains' => ['books.example']],
            ['id' => 'one-book', 'name' => 'One book', 'campaigns' => [10002]],
        ], 'offers' => []];
        $api->saveOfferPools(['revision' => 0, 'policy' => $policy]);
        self::assertNull($api->customerNextOffer($customer)['data']);
        array_pop($policy['pools']);
        $page = $api->compareOfferPools(['policy' => $policy, 'revision' => 1, 'limit' => 1])['data'];
        self::assertSame(1, $page['count']);
        self::assertSame(1, $page['changed']);
        $row = $page['customers'][0];
        self::assertSame($customer, $row['customer_id']);
        self::assertSame(2, $row['before']['evidence']['matching_pools']);
        self::assertNull($row['before']['campaign_id']);
        self::assertSame(821, $row['before']['excluded_count']);
        self::assertSame(10821, $row['after']['campaign_id']);
        self::assertSame(820, $row['after']['evidence']['follow_on']);
        self::assertSame(820, $row['after']['excluded_count']);
        foreach (['before', 'after'] as $side) {
            self::assertSame(range(10001, 10008), array_column($row[$side]['excluded'], 'campaign_id'));
        }
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM 202_offer_exposures'));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM 202_offer_recommendations'));
    }

    /**
     * Every comparison cap is reached at once: the full catalog with long hosts, a
     * sale and a delivery per campaign, a transition to every destination, and a
     * customer history at the row cap with wide values, on both sides of a draft.
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testOfferPoolCohortFitsEveryComparisonCapAtOnceUnderWebWorkerMemoryLimit(): void
    {
        ini_set('memory_limit', '128M');
        $now = time();
        $api = new \Api\V3\Controllers\LtvController(self::$db, 1);
        $target = (new MysqlCustomerRepository(self::$conn))
            ->resolveOrCreateByAlias(1, 'custom', 'wide-history', [], null, $now);
        $host = str_repeat('a', 50) . '.' . str_repeat('b', 50) . '.' . str_repeat('c', 50) . '.studio.example';
        self::$db->query('CREATE TEMPORARY TABLE cap_campaigns (id INT NOT NULL PRIMARY KEY)');
        for ($first = 10001; $first <= 70000; $first += 1000) {
            $values = array_map(static fn (int $id): string => "($id)", range($first, $first + 999));
            self::$db->query('INSERT INTO cap_campaigns (id) VALUES ' . implode(',', $values));
        }
        self::$db->query("INSERT INTO 202_aff_campaigns (aff_campaign_id, user_id, aff_campaign_name, aff_campaign_url)
            SELECT id, 1, RPAD(CONCAT('Studio campaign ', id), 50, 'x'),
                RPAD(CONCAT('https://$host/', id, '/'), 229, 'x')
            FROM cap_campaigns");
        self::assertSame(16740000, (int) $this->scalar('SELECT SUM(OCTET_LENGTH(aff_campaign_name)
            + OCTET_LENGTH(aff_campaign_url)) FROM 202_aff_campaigns WHERE user_id=1'));
        self::$db->query("INSERT INTO 202_customers
            (customer_id, user_id, primary_ref, first_seen_time, last_activity_time, created_at, updated_at)
            SELECT id, 1, CONCAT('buyer-', id), $now, $now, $now, $now FROM cap_campaigns");
        self::$db->query("INSERT INTO 202_conversion_logs
            (conv_id, click_id, campaign_id, user_id, click_payout, click_time, conv_time,
             time_difference, pixel_type, user_agent, customer_id, source, dedupe_key, currency)
            SELECT id, id, id, 1, 20, $now, $now, '', 3, '', id, 'postback', 'purchase', 'USD' FROM cap_campaigns");
        // MySQL cannot open a temporary table twice in one statement.
        self::$db->query("INSERT INTO 202_conversion_logs
            (conv_id, click_id, campaign_id, user_id, click_payout, click_time, conv_time,
             time_difference, pixel_type, user_agent, customer_id, source, dedupe_key, currency)
            SELECT id + 100000, id + 100000, id, 1, 20, $now, $now, '', 3, '', $target, 'postback', 'purchase', 'USD'
            FROM cap_campaigns WHERE id <= 16000");
        self::$db->query("INSERT INTO 202_revenue_events
            (user_id, customer_id, event_type, amount, currency, occurred_at, source, conv_id, click_id, created_at)
            SELECT 1, customer_id, 'purchase', 20, 'USD', $now, 'conversion', conv_id, click_id, $now
            FROM 202_conversion_logs WHERE user_id = 1");
        self::$db->query("INSERT INTO 202_subscriptions (user_id, customer_id, external_sub_id, plan_name, status)
            SELECT 1, $target, CONCAT('wide-', id), RPAD(CONCAT('Plan ', id, ' '), 255, 'p'), 'active'
            FROM cap_campaigns WHERE id <= 16000");
        self::$db->query("INSERT INTO 202_offer_exposures (user_id, customer_id, pool, campaign_id, shown_at)
            SELECT 1, $target, 'studio', id, $now - 60 FROM cap_campaigns");
        self::$db->query("INSERT INTO 202_offer_transitions
            (user_id, from_campaign_id, to_campaign_id, transition_count, from_customers, last_seen_at)
            SELECT 1, 10001, id, 1, 50000, $now FROM cap_campaigns WHERE id <> 10001");
        self::$db->query('DROP TEMPORARY TABLE cap_campaigns');

        $policy = [
            'pools' => [['id' => 'studio', 'name' => 'Studio', 'domains' => [$host], 'limit' => 3]],
            'offers' => [],
        ];
        $api->saveOfferPools(['revision' => 0, 'policy' => $policy]);
        $policy['pools'][0]['limit'] = 4;
        gc_collect_cycles();
        memory_reset_peak_usage();
        $page = $api->compareOfferPools(['policy' => $policy, 'revision' => 1, 'limit' => 1])['data'];
        $peak = memory_get_peak_usage();
        self::assertLessThan(96 * 1024 * 1024, $peak, 'The comparison must keep a quarter of a 128 MiB worker free.');
        $row = $page['customers'][0];
        self::assertSame($target, $row['customer_id']);
        foreach (['before', 'after'] as $side) {
            self::assertSame(6000, $row[$side]['evidence']['paid_campaigns']);
            self::assertSame(16001, $row[$side]['campaign_id']);
            self::assertSame(1, $row[$side]['evidence']['impressions']);
            self::assertSame(6000, $row[$side]['excluded_count']);
        }

        // A history under the row cap is still refused once its text passes the byte cap.
        self::$db->query("DELETE FROM 202_revenue_events WHERE customer_id = $target");
        self::$db->query("INSERT INTO 202_subscriptions (user_id, customer_id, external_sub_id, plan_name, status)
            SELECT 1, $target, CONCAT('wider-', aff_campaign_id),
                RPAD(CONCAT('Plan ', aff_campaign_id, ' '), 255, 'p'), 'active'
            FROM 202_aff_campaigns WHERE aff_campaign_id BETWEEN 20001 AND 23000");
        try {
            $api->compareOfferPools(['revision' => 1, 'limit' => 1]);
            self::fail('A history over the byte cap must be refused, not truncated.');
        } catch (\Api\V3\Exception\ValidationException $e) {
            self::assertStringContainsString('2 MiB of evidence text', $e->getFieldErrors()['after']);
            self::assertStringContainsString("after=$target", $e->getFieldErrors()['after']);
        }
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM 202_offer_recommendations'));
    }

    public function testOfferPoolCohortDeclinesAnOversizedCustomerHistoryWithACursorHint(): void
    {
        $now = time();
        $customers = new MysqlCustomerRepository(self::$conn);
        $large = $customers->resolveOrCreateByAlias(1, 'custom', 'large-history', [], null, $now);
        $next = $customers->resolveOrCreateByAlias(1, 'custom', 'next-customer', [], null, $now);
        $api = new \Api\V3\Controllers\LtvController(self::$db, 1);
        for ($first = 1; $first <= 12000; $first += 1000) {
            $values = array_map(
                static fn (int $id): string => "(1,$large,'large-$id','Plan $id','trialing')",
                range($first, $first + 999)
            );
            self::$db->query('INSERT INTO 202_subscriptions (user_id, customer_id, external_sub_id, plan_name, status)
                VALUES ' . implode(',', $values));
        }
        $atLimit = $api->compareOfferPools(['limit' => 1])['data']['customers'][0];
        self::assertSame(12000, $atLimit['before']['evidence']['owned_signals']);
        self::$db->query("INSERT INTO 202_subscriptions SET user_id=1, customer_id=$large, external_sub_id='large-12001',
            plan_name='Plan 12001', status='trialing'");
        try {
            $api->compareOfferPools(['limit' => 1]);
            self::fail('A truncation would silently remove customer evidence.');
        } catch (\Api\V3\Exception\ValidationException $e) {
            self::assertStringContainsString("after=$large", $e->getFieldErrors()['after']);
        }
        $page = $api->compareOfferPools(['after' => $large, 'revision' => 0, 'limit' => 1])['data'];
        self::assertSame([$next], array_column($page['customers'], 'customer_id'));
    }

    public function testOfferPoolCohortCountsOnlyDeliveriesInEachSourcesRollingWindow(): void
    {
        [$api, $customer, $policy] = $this->offerPoolFixture();
        $now = time();
        $past = $now - 8 * 86400;
        self::$db->query("INSERT INTO 202_offer_exposures (user_id,customer_id,pool,campaign_id,shown_at) VALUES
            (1,$customer,'studio',8,$now),(1,$customer,'studio',8,$past),(1,$customer,'shop',8,$now)");
        $api->saveOfferPools(['revision' => 0, 'policy' => $policy]);
        $policy['pools'][0]['limit'] = 2;
        $row = $api->compareOfferPools(['policy' => $policy])['data']['customers'][0];
        $reasons = array_column($row['before']['excluded'], 'reason', 'campaign_id');
        self::assertSame('Frequency limit reached (1 deliveries)', $reasons[8]);
        self::assertSame(8, $row['after']['campaign_id']);
        self::assertSame(1, $row['after']['evidence']['impressions']);
        self::assertSame(3, (int) $this->scalar('SELECT COUNT(*) FROM 202_offer_exposures'));
    }

    public function testOfferPoolCohortKeepsOneSnapshotOnReadCommittedConnections(): void
    {
        [$api, , $policy] = $this->offerPoolFixture();
        $writer = new \mysqli(
            (string) getenv('P202_TEST_DB_HOST'),
            (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: ''),
            (string) getenv('P202_TEST_DB_NAME'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
        self::$db->query('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        try {
            self::$conn->transaction(function () use ($writer): void {
                $sql = 'SELECT COUNT(*) FROM 202_aff_campaigns WHERE user_id=1';
                $count = (int) $this->scalar($sql);
                $writer->query("INSERT INTO 202_aff_campaigns SET aff_campaign_id=12, user_id=1,
                    aff_campaign_name='New campaign', aff_campaign_url='https://studio.example/12'");
                self::assertSame($count, (int) $this->scalar($sql));
            }, consistentRead: true);
            $page = $api->compareOfferPools(['policy' => $policy])['data'];
            self::assertSame(8, $page['customers'][0]['after']['campaign_id']);
        } finally {
            self::$db->query('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $writer->close();
        }
    }

    public function testOfferPoolCohortValidatesDraftReferencesAgainstTheAccountCatalog(): void
    {
        [$api, , $policy] = $this->offerPoolFixture();
        self::$db->query("INSERT INTO 202_products SET product_id=22, user_id=2, external_product_id='outside'");
        $foreignProduct = $policy;
        $foreignProduct['offers'][3]['product'] = 22;
        foreach ([
            [null, 'Supply pools and offers'],
            [$foreignProduct, 'unavailable in this account'],
        ] as [$draft, $expected]) {
            try {
                $api->compareOfferPools(['policy' => $draft]);
                self::fail('The cohort accepts only drafts with valid account references.');
            } catch (\Api\V3\Exception\ValidationException $e) {
                self::assertStringContainsString($expected, $e->getFieldErrors()['policy']);
            }
        }
    }

    public function testOfferPoolCohortSeparatesVisitEvidenceFromLegacySelection(): void
    {
        $now = time();
        $oldVisit = $now - 91 * 86400;
        $customers = new MysqlCustomerRepository(self::$conn);
        self::$db->query("INSERT INTO 202_clicks (click_id,user_id,aff_campaign_id,click_time)
            VALUES (101,1,0,$now),(102,1,7,$oldVisit)");
        self::$db->query("INSERT INTO 202_aff_campaigns SET aff_campaign_id=7, user_id=1,
            aff_campaign_name='Studio', aff_campaign_url='https://studio.example/7'");
        $campaignless = $customers->resolveOrCreateByAlias(1, 'custom', 'campaignless', [], 101, $now);
        $subscriber = $customers->resolveOrCreateByAlias(1, 'custom', 'old-visit', [], 102, $now);
        self::$db->query("INSERT INTO 202_subscriptions SET customer_id=$subscriber, user_id=1,
            external_sub_id='old-visit-test', plan_name='Studio', status='trialing', mrr=0");
        $api = new \Api\V3\Controllers\LtvController(self::$db, 1);
        $rows = array_column($api->compareOfferPools([])['data']['customers'], 'before', 'customer_id');

        self::assertNull($rows[$campaignless]['campaign_id']);
        self::assertNull($rows[$campaignless]['evidence']['legacy_selection']);
        self::assertSame(0, $rows[$campaignless]['evidence']['visited_campaigns']);
        self::assertSame(7, $rows[$subscriber]['campaign_id']);
        self::assertSame(0, $rows[$subscriber]['evidence']['visited_campaigns']);
        self::assertSame(90, $rows[$subscriber]['evidence']['pool_visit_window_days']);
        self::assertSame([
            'basis' => 'engagement', 'window_days' => null, 'last_engaged_at' => $oldVisit,
        ], $rows[$subscriber]['evidence']['legacy_selection']);
    }

    public function testOfferPoolCohortReportsPoolChangesWhenBothSidesHaveNoOffer(): void
    {
        [$api, $cid, $policy] = $this->offerPoolFixture();
        $policy['pools'][0]['paused'] = true;
        $api->saveOfferPools(['revision' => 0, 'policy' => $policy]);
        $policy['pools'][0]['id'] = 'studio-renamed';
        $page = $api->compareOfferPools(['policy' => $policy])['data'];
        self::assertSame(1, $page['changed']);
        self::assertSame(1, $page['distribution']['before']['none']);
        self::assertSame(1, $page['distribution']['after']['none']);
        $row = $page['customers'][0];
        self::assertSame($cid, $row['customer_id']);
        self::assertTrue($row['changed']);
        self::assertNull($row['before']['campaign_id']);
        self::assertNull($row['after']['campaign_id']);
        self::assertSame('studio', $row['before']['pool']);
        self::assertSame('studio-renamed', $row['after']['pool']);
    }

    public function testOfferPoolReadOnMergedCustomerHasNoOffer(): void
    {
        [$api, $target, $policy] = $this->offerPoolFixture();
        $api->saveOfferPools(['revision' => 0, 'policy' => $policy]);
        $customers = new MysqlCustomerRepository(self::$conn);
        $source = $customers->resolveOrCreateByAlias(1, 'custom', 'merged-pool-customer', [], null, time());
        $crm = new MysqlCustomerCrmRepository(self::$conn, $customers, new MysqlCustomerFieldRepository(self::$conn));
        $crm->merge(1, $source, $target);

        self::assertSame($target, (int) $crm->get(1, $source)['merged_into_customer_id']);
        $reads = [fn () => $api->customerNextOffer($source), fn () => $api->previewOfferPools(['customer_id' => $source])];
        foreach ($reads as $read) {
            try {
                $read();
                self::fail('A merged customer cannot receive a recommendation');
            } catch (\Api\V3\Exception\NotFoundException $e) {
                self::assertSame(404, $e->getHttpStatus());
            }
        }
        self::assertSame(8, $api->customerNextOffer($target)['data']['campaign_id']);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM 202_offer_exposures'));
    }

    public function testOfferPoolOverlappingCatalogIsBoundedAndCanBeInspectedOnePoolAtATime(): void
    {
        [$api, $cid] = $this->offerPoolFixture();
        $policy = ['pools' => [], 'offers' => []];
        foreach (range(1, 80) as $n) {
            $policy['pools'][] = ['id' => "brand$n", 'name' => "Brand $n", 'domains' => ['catalog.example'], 'mode' => 'manual'];
        }
        $rows = [];
        foreach (range(1000, 2499) as $id) {
            $rows[] = "($id, 1, 'Plan $id', 'https://catalog.example/$id')";
            $policy['offers'][] = ['campaign' => $id, 'priority' => 10];
        }
        self::$db->query('INSERT INTO 202_aff_campaigns (aff_campaign_id, user_id, aff_campaign_name, aff_campaign_url) VALUES '
            . implode(',', $rows));
        $this->insertClick(150, 0, 0, 1000);
        self::$db->query('UPDATE 202_clicks SET click_time=UNIX_TIMESTAMP() WHERE click_id=150');
        self::$db->query("INSERT INTO 202_clicks_tracking SET click_id=150, customer_id=$cid");
        $api->saveOfferPools(['revision' => 0, 'policy' => $policy]);
        self::assertNull($api->customerNextOffer($cid)['data']);
        $preview = $api->previewOfferPools(['customer_id' => $cid])['data'];
        self::assertCount(80, $preview['decisions']);
        self::assertLessThan(2000000, strlen(json_encode($preview, JSON_THROW_ON_ERROR)));
        $first = $preview['decisions'][0];
        self::assertSame(1499, $first['alternatives_total']);
        self::assertSame(10, count($first['alternatives']));
        $scoped = $api->previewOfferPools(['customer_id' => $cid, 'pool' => 'brand1'])['data']['decisions'][0];
        self::assertSame($first['offer'], $scoped['offer']);
        self::assertCount(1499, $scoped['alternatives']);
        // Only the visited campaign has evidence in automatic mode. The cohort
        // must count every exclusion even though it returns just eight examples.
        foreach ($policy['pools'] as $index => $pool) {
            $policy['pools'][$index]['mode'] = 'automatic';
        }
        $comparison = $api->compareOfferPools(['policy' => $policy, 'limit' => 1])['data']['customers'][0];
        self::assertSame($cid, $comparison['customer_id']);
        self::assertNull($comparison['after']['campaign_id']);
        self::assertSame(80, $comparison['after']['evidence']['matching_pools']);
        self::assertSame(80 * 1499, $comparison['after']['excluded_count']);
        self::assertCount(8, $comparison['after']['excluded']);
        self::assertSame(0, $comparison['before']['excluded_count']);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM 202_offer_exposures'));
    }

    public function testOfferPoolMergeCombinesTheSameCampaignAndSurfaceWithoutLosingDeliveries(): void
    {
        [, $target] = $this->offerPoolFixture();
        $customers = new MysqlCustomerRepository(self::$conn);
        $source = $customers->resolveOrCreateByAlias(1, 'custom', 'another-buyer', [], null, time());
        $recs = new \Prosper202\Ltv\MysqlRecommendationRepository(self::$conn);
        self::$conn->transaction(static function () use ($recs, $target, $source): void {
            $recs->recordImpression(1, $target, 8, 'api', 'prior', 200, 'studio');
            $recs->recordImpression(1, $source, 8, 'api', 'older', 100, 'studio');
            $recs->recordImpression(1, $source, 8, 'api', 'latest', 300, 'studio');
            $recs->recordImpression(1, $source, 8, 'lp', 'site', 400, 'studio');
        });
        self::$db->query("UPDATE 202_offer_recommendations SET converted_at=350 WHERE customer_id=$source AND surface='api'");
        $crm = new MysqlCustomerCrmRepository(self::$conn, $customers, new MysqlCustomerFieldRepository(self::$conn));
        $crm->merge(1, $source, $target);
        self::assertSame(4, (int) $this->scalar("SELECT COUNT(*) FROM 202_offer_exposures WHERE customer_id=$target"));
        self::assertSame(4, (int) $this->scalar("SELECT SUM(times_shown) FROM 202_offer_recommendations WHERE customer_id=$target"));
        $row = self::$db->query("SELECT times_shown, first_shown_at, last_shown_at, converted_at, basis
            FROM 202_offer_recommendations WHERE customer_id=$target AND surface='api'")->fetch_row();
        self::assertSame(['3', '100', '300', '350', 'latest'], array_map('strval', $row));
    }

    public function testOfferPoolDraftPublishImpressionAndExpiry(): void
    {
        [$api, $cid, $policy] = $this->offerPoolFixture();
        $get = $api->offerPools()['data'];
        self::assertSame(0, $get['revision']);
        self::assertSame(['Unlimited'], $get['catalog']['plans']);
        self::assertSame(21, $get['catalog']['products'][0]['id']);
        $draft = $api->previewOfferPools(['customer_id' => $cid, 'policy' => $policy])['data'];
        self::assertSame(['studio'], array_column($draft['decisions'], 'pool'));
        $decision = $draft['decisions'][0];
        self::assertSame(8, $decision['offer']['campaign_id']);
        self::assertSame([10], array_column($decision['alternatives'], 'campaign_id'));
        self::assertEqualsCanonicalizing([7, 11], array_column($decision['excluded'], 'campaign_id'));
        self::assertSame(0, $api->offerPools()['data']['revision']);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM 202_offer_recommendations'));
        $published = $api->saveOfferPools(['revision' => 0, 'policy' => $draft['policy']])['data'];
        self::assertSame(1, $published['revision']);
        self::assertSame($draft['policy'], $published['policy']);
        foreach ([0, 5] as $revision) {
            try {
                $api->saveOfferPools(['revision' => $revision, 'policy' => ['pools' => [], 'offers' => []]]);
                self::fail('A stale save replaced the policy');
            } catch (\Api\V3\Exception\ConflictException) {
                self::assertSame(1, $api->offerPools()['data']['revision']);
            }
        }
        self::assertSame(8, $api->customerNextOffer($cid)['data']['campaign_id']);
        self::assertNull($api->customerNextOffer($cid, ['pool' => 'missing'])['data']);
        self::assertSame(9, $api->customerNextOffer($cid, ['pool' => 'shop'])['data']['campaign_id']);
        foreach ([['campaign_id' => 9], ['campaign_id' => 7], ['pool' => 'missing'], ['pool' => []]] as $invalid) {
            try {
                $api->recordNextOfferImpression($cid, $invalid);
                self::fail('An ineligible impression was recorded');
            } catch (\Api\V3\Exception\ValidationException) {
                self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM 202_offer_exposures'));
            }
        }
        self::assertSame(8, $api->recordNextOfferImpression($cid, ['pool' => 'studio'])['data']['campaign_id']);
        self::assertSame(10, $api->customerNextOffer($cid)['data']['campaign_id']);
        self::$db->query('UPDATE 202_offer_exposures SET shown_at=shown_at-7*86400');
        self::assertSame(8, $api->customerNextOffer($cid)['data']['campaign_id']);
        $api->saveOfferPools(['revision' => 1, 'policy' => ['pools' => [], 'offers' => []]]);
        self::assertNull($api->customerNextOffer($cid)['data']);
        self::assertSame(2, $api->offerPools()['data']['revision']);
    }

    public function testOfferPoolDeliveryWaitsForTheLastSlotInBothChannels(): void
    {
        [$api, $cid, $policy] = $this->offerPoolFixture();
        $policy['pools'][1]['limit'] = 1;
        $api->saveOfferPools(['revision' => 0, 'policy' => $policy]);
        $lock = "SELECT customer_id FROM 202_customers WHERE user_id=1 AND customer_id=$cid FOR UPDATE;
                 INSERT INTO 202_offer_exposures SET user_id=1,customer_id=$cid,shown_at=UNIX_TIMESTAMP(),";
        $this->whileAnotherProcessHoldsLock($lock . "pool='studio',campaign_id=8", function () use ($api, $cid): void {
            try {
                $api->recordNextOfferImpression($cid, ['campaign_id' => 8, 'pool' => 'studio']);
                self::fail('A waiting API caller reused a slot taken by another delivery');
            } catch (\Api\V3\Exception\ValidationException) {
                self::assertSame(10, $api->customerNextOffer($cid, ['pool' => 'studio'])['data']['campaign_id']);
            }
        });
        $this->insertClick(150, 0, 0, 9);
        self::$db->query('INSERT IGNORE INTO 202_users_pref SET user_id=1');
        self::$db->query("UPDATE 202_users_pref SET user_ltv_personalization_fields='rec:next_offer' WHERE user_id=1");
        try {
            $repo = new \Prosper202\Ltv\MysqlPersonalizationRepository(self::$conn);
            $token = $repo->mint(1, $cid, 150, time());
            self::assertSame(9, $api->customerNextOffer($cid, ['pool' => 'shop'])['data']['campaign_id']);
            $this->whileAnotherProcessHoldsLock($lock . "pool='shop',campaign_id=9", function () use ($repo, $token): void {
                self::assertSame([], $repo->redeem($token, time(), 'https://shop.example'));
            });
            self::assertSame(2, (int) $this->scalar('SELECT COUNT(*) FROM 202_offer_exposures'));
        } finally {
            self::$db->query("UPDATE 202_users_pref SET user_ltv_personalization_fields='' WHERE user_id=1");
        }
    }

    public function testOfferPoolSiteScopedSealsAndAmbiguousCustomer(): void
    {
        [$api, $cid, $policy] = $this->offerPoolFixture();
        $policy['pools'][1]['limit'] = 1;
        $api->saveOfferPools(['revision' => 0, 'policy' => $policy]);
        $this->insertClick(150, 0, 0, 9);
        self::$db->query('UPDATE 202_clicks SET click_time=UNIX_TIMESTAMP() WHERE click_id=150');
        self::$db->query("INSERT INTO 202_clicks_tracking SET click_id=150, customer_id=$cid");
        self::assertNull($api->customerNextOffer($cid)['data']);
        self::assertCount(2, $api->previewOfferPools(['customer_id' => $cid])['data']['decisions']);
        self::$db->query('INSERT IGNORE INTO 202_users_pref SET user_id=1');
        self::$db->query("UPDATE 202_users_pref SET user_ltv_personalization_fields='rec:next_offer' WHERE user_id=1");
        try {
            $repo = new \Prosper202\Ltv\MysqlPersonalizationRepository(self::$conn);
            $token = $repo->mint(1, $cid, 150, time());
            $offer = $repo->redeem($token, time(), 'https://shop.example');
            self::assertSame(['next_offer_name' => 'Visit', 'next_offer_url' => 'https://shop.example/9'], $offer);
            self::assertSame($offer, $repo->redeem($token, time(), 'https://shop.example'));
            $later = $repo->mint(1, $cid, 150, time());
            self::assertSame([], $repo->redeem($later, time(), 'https://shop.example'));
            self::assertNull($api->customerNextOffer($cid, ['pool' => 'shop'])['data']);
            self::assertSame([], $repo->redeem($token, time(), 'https://studio.example'));
            self::assertSame([], $repo->redeem($repo->mint(1, $cid, 150, time()), time(), 'https://studio.example'));
            self::assertSame([], $repo->redeem($repo->mint(1, $cid, 0, time()), time(), 'https://shop.example'));
            $policy['pools'][1]['paused'] = true;
            $api->saveOfferPools(['revision' => 1, 'policy' => $policy]);
            self::assertSame([], $repo->redeem($token, time(), 'https://shop.example'));
            self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM 202_offer_exposures'));
        } finally {
            self::$db->query("UPDATE 202_users_pref SET user_ltv_personalization_fields='' WHERE user_id=1");
        }
    }

    public function testOfferPoolLedgerOwnershipAndSubscriptionChanges(): void
    {
        [$api, $cid, $policy] = $this->offerPoolFixture();
        $api->saveOfferPools(['revision' => 0, 'policy' => $policy]);
        foreach (['canceled', 'paused', 'trialing', 'past_due'] as $status) {
            self::$db->query("UPDATE 202_subscriptions SET status='$status' WHERE user_id=1");
            self::assertSame(10, $api->customerNextOffer($cid)['data']['campaign_id'], $status);
        }
        self::$db->query("INSERT INTO 202_revenue_events SET user_id=1, customer_id=$cid,
            event_type='one_time', amount=15, source='api', occurred_at=UNIX_TIMESTAMP()");
        $event = self::$db->insert_id;
        self::$db->query("INSERT INTO 202_revenue_line_items SET user_id=1, event_id=$event, product_id=21, amount=15");
        self::assertNull($api->customerNextOffer($cid)['data']);
        self::$db->query("UPDATE 202_revenue_events SET event_type='chargeback', amount=-15");
        self::assertNull($api->customerNextOffer($cid)['data']);
        self::$db->query("UPDATE 202_subscriptions SET status='active' WHERE user_id=1");
        self::assertSame(8, $api->customerNextOffer($cid)['data']['campaign_id']);
        self::$db->query('UPDATE 202_aff_campaigns SET aff_campaign_deleted=1 WHERE aff_campaign_id=8');
        self::assertNull($api->customerNextOffer($cid)['data']);
    }

    public function testClickRetentionKeepsPreLedgerBuyerHistory(): void
    {
        [$api, $buyer, $policy] = $this->offerPoolFixture();
        $customers = new MysqlCustomerRepository(self::$conn);
        $nonLead = $customers->resolveOrCreateByAlias(1, 'custom', 'old-non-lead', [], null, time());
        $unrelated = $customers->resolveOrCreateByAlias(1, 'custom', 'future-buyer', [], null, time());
        $policy['pools'][0]['mode'] = 'automatic';
        $policy['offers'] = [['campaign' => 8]];
        $existingOrder = static function (int $click, int $customer, int $amount): void {
            self::$db->query("INSERT INTO 202_conversion_logs SET user_id=1, campaign_id=8, click_id=$click,
                payable=1, click_payout=$amount, source='postback', currency='USD',
                superseded_reason='pre_ledger', conv_time=UNIX_TIMESTAMP()");
            $conversion = self::$db->insert_id;
            self::$db->query("INSERT INTO 202_revenue_events SET user_id=1, customer_id=$customer, event_type='purchase',
                amount=$amount, currency='USD', source='import', conv_id=$conversion, click_id=$click,
                occurred_at=UNIX_TIMESTAMP()");
        };

        // One click still has only the legacy cache, one has carried its
        // value into the ledger, and a third was known to be a non-lead.
        foreach ([3290, 3291, 3292] as $click) {
            $this->insertClick($click, 50, 0, 8);
        }
        self::$db->query('UPDATE 202_clicks SET click_lead=1 WHERE click_id IN (3290,3291)');
        self::$db->query('INSERT INTO 202_clicks SET user_id=1, click_id=3290, aff_campaign_id=8,
            click_payout=50, click_lead=0, click_time=1699999999');
        // An old re-click may lack the first visit's lead flag.
        self::$db->query("INSERT INTO 202_clicks SET click_id=3290, user_id=1, aff_campaign_id=8,
            click_payout=50, click_cpc=0, click_lead=0, click_time=1700000001");
        $existingOrder(3290, $buyer, 40);
        $existingOrder(3291, $buyer, 60);
        $existingOrder(3292, $nonLead, 100);
        $ledger = new \Prosper202\Conversion\Ledger\MysqlConversionLedger(self::$conn);
        self::assertNotNull($ledger->clickTransaction(3291, 1, static fn () => $ledger->ensureManaged(3291, 1)));

        $preview = static fn (int $customer): array => $api->previewOfferPools([
            'customer_id' => $customer, 'policy' => $policy, 'pool' => 'studio',
        ])['data']['decisions'][0];
        $assertHistory = static function () use ($preview, $buyer, $unrelated, $nonLead): void {
            self::assertStringStartsWith('Already owned', $preview($buyer)['excluded'][0]['reason'] ?? '');
            $offer = $preview($unrelated)['offer'];
            self::assertSame(8, $offer['campaign_id']);
            self::assertSame(1, $offer['why']['buyers']);
            self::assertSame(50.0, $offer['why']['estimated_profit']);
            self::assertSame(8, $preview($nonLead)['offer']['campaign_id']);
        };
        $assertHistory();
        self::assertNull($api->customerNextOffer($buyer)['data']);
        self::assertSame(8, $api->customerNextOffer($nonLead)['data']['campaign_id']);

        $retention = new \Prosper202\Click\ClickRetention(self::$conn);
        self::assertSame(5, $retention->deleteClicks([3290, 3291, 3292])['202_clicks']);
        self::assertSame(3, (int) $this->scalar('SELECT COUNT(*) FROM 202_revenue_events'));
        $assertHistory();
        self::assertNull($api->customerNextOffer($buyer)['data']);
        self::assertSame(8, $api->customerNextOffer($nonLead)['data']['campaign_id']);

        $api->saveOfferPools(['revision' => 0, 'policy' => $policy]);
        $blocked = false;
        try {
            $api->recordNextOfferImpression($buyer, ['campaign_id' => 8, 'pool' => 'studio']);
        } catch (\Api\V3\Exception\ValidationException) {
            $blocked = true;
        }
        self::assertTrue($blocked);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM 202_offer_exposures'));

        // Imports that outlived the click before the new retention run
        // have no cache to consult, but still have purchase evidence.
        $existingOrder(3293, $unrelated, 30);
        self::assertNull($api->customerNextOffer($unrelated, ['pool' => 'studio'])['data']);
    }

    public static function legacyRevenueImportOrders(): iterable
    {
        yield 'import before retention' => [true];
        yield 'import after retention' => [false];
    }

    /** @dataProvider legacyRevenueImportOrders */
    public function testLateRevenueImportDoesNotRestoreAnExpiredNonLead(bool $importFirst): void
    {
        [$api, $customer, $policy] = $this->offerPoolFixture(subscriber: false);
        $customers = new MysqlCustomerRepository(self::$conn);
        $control = $customers->resolveOrCreateByAlias(1, 'custom', 'historic-buyer', [], null, time());
        $now = time();
        $oldOrderAt = $now - 120;
        $this->insertClick(3294, 50, 0, 8);
        $legacy = static function (int $click, int $buyer) use ($oldOrderAt): int {
            self::$db->query("INSERT INTO 202_conversion_logs SET user_id=1, campaign_id=8, click_id=$click,
                customer_id=$buyer, payable=1, click_payout=50, source='postback', currency='USD',
                superseded_reason='pre_ledger', conv_time=$oldOrderAt");

            return self::$db->insert_id;
        };
        $nonLead = $legacy(3294, $customer);
        // The installation already had a purchase whose original lead had expired.
        $genuine = $legacy(3295, $control);
        $import = static function (int $conversion, int $click, int $buyer) use ($customers, $oldOrderAt, $now): void {
            // The resumed LTV backfill starts with the conversion already
            // linked to its customer and appends this missing purchase event.
            $event = $customers->insertRevenueEvent(1, $buyer, [
                'event_type' => 'purchase', 'amount' => 50, 'currency' => 'USD', 'source' => 'import',
                'conv_id' => $conversion, 'click_id' => $click, 'occurred_at' => $oldOrderAt,
                'idempotency_key' => 'backfill:conv:' . $conversion,
            ], $now);
            self::assertTrue($event['inserted']);
            $customers->applyEventToRollups(1, $buyer, 'purchase', 50, $oldOrderAt, $now);
        };
        $import($genuine, 3295, $control);
        if ($importFirst) {
            $import($nonLead, 3294, $customer);
        }
        $retention = new \Prosper202\Click\ClickRetention(self::$conn);
        self::assertSame(1, $retention->deleteClicks([3294])['202_clicks']);
        if (!$importFirst) {
            $import($nonLead, 3294, $customer);
        }
        self::assertSame(8, $api->customerNextOffer($customer)['data']['campaign_id'] ?? null);

        $writer = new \Prosper202\Conversion\MysqlConversionRepository(self::$conn);
        $method = \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID;
        foreach ([3296 => 'pool-test', 3297 => 'historic-buyer'] as $click => $ref) {
            $this->insertClick($click, 0, 0, 10);
            $sale = $writer->record(1, [
                'click_id' => $click, 'transaction_id' => 'later-order-' . $click, 'customer_ref' => $ref,
                'conv_time' => $now - 30, 'payout' => '25.00',
            ], $method);
            self::assertSame($ref === 'pool-test' ? $customer : $control, $sale['customerId']);
        }
        self::assertSame(8, $api->customerNextOffer($customer)['data']['campaign_id'] ?? null);
        $recommender = new \Prosper202\Ltv\MysqlRecommendationRepository(self::$conn);
        self::assertSame(1, $recommender->rebuildTransitions(1, $now));
        self::assertSame([
            'from_campaign_id' => 8, 'to_campaign_id' => 10, 'transition_count' => 1,
        ], array_map('intval', $this->row('SELECT from_campaign_id, to_campaign_id, transition_count FROM 202_offer_transitions')));

        $policy['pools'][0]['mode'] = 'manual';
        $policy['offers'] = [
            ['campaign' => 8, 'priority' => 50],
            ['campaign' => 11, 'kind' => 'upgrade', 'requires' => ['campaign:8'], 'priority' => 10],
        ];
        $preview = static fn (int $buyer): array => $api->previewOfferPools([
            'customer_id' => $buyer, 'policy' => $policy, 'pool' => 'studio',
        ])['data']['decisions'][0];
        self::assertSame('Missing active prerequisite campaign:8',
            array_column($preview($customer)['excluded'], 'reason', 'campaign_id')[11] ?? null);
        self::assertSame(11, $preview($control)['offer']['campaign_id'] ?? null);
        $api->saveOfferPools(['revision' => 0, 'policy' => $policy]);
        self::assertSame(8, $api->customerNextOffer($customer, ['pool' => 'studio'])['data']['campaign_id'] ?? null);
        self::assertSame(11, $api->customerNextOffer($control, ['pool' => 'studio'])['data']['campaign_id'] ?? null);
    }

    public function testOfferPoolUpgradedBuyerKeepsOriginalOrderAndRefunds(): void
    {
        [$api, $cid, $policy] = $this->offerPoolFixture();
        $this->insertClick(3210, 50, 0, 8);
        self::$db->query("UPDATE 202_clicks SET click_lead=1 WHERE click_id=3210");
        self::$db->query("INSERT INTO 202_conversion_logs SET user_id=1, campaign_id=8, click_id=3210, payable=1,
            transaction_id='OLD-1', click_payout=50, conv_time=UNIX_TIMESTAMP(), source='postback',
            dedupe_key='tx:OLD-1', superseded_reason='pre_ledger'");
        $conv = self::$db->insert_id;
        self::$db->query("INSERT INTO 202_revenue_events SET user_id=1, customer_id=$cid, event_type='purchase',
            amount=50, source='import', conv_id=$conv, transaction_id='OLD-1', click_id=3210, occurred_at=UNIX_TIMESTAMP()");
        $draft = ['customer_id' => $cid, 'policy' => $policy, 'pool' => 'studio'];
        $excluded = static function () use ($api, $draft): array {
            $out = $api->previewOfferPools($draft)['data']['decisions'][0];
            return array_column($out['excluded'], 'reason', 'campaign_id');
        };
        self::assertStringStartsWith('Already owned', $excluded()[8]);
        self::assertNull($api->customerNextOffer($cid)['data']);
        $writer = new \Prosper202\Conversion\MysqlConversionRepository(self::$conn);
        $other = (new MysqlCustomerRepository(self::$conn))->resolveOrCreateByAlias(1, 'custom', 'other', [], null, time());
        $auto = $policy;
        $auto['pools'][0]['mode'] = 'automatic';
        unset($auto['offers'][1]['requires'], $auto['offers'][1]['kind']);
        foreach (['one' => '-10', 'two' => '-40'] as $ref => $amount) {
            $result = $writer->record(1, ['click_id' => 3210, 'transaction_id' => 'OLD-1', 'customer_ref' => 'pool-test',
                'reversal' => true, 'reverses_partially' => true, 'reversal_ref' => $ref, 'payout' => $amount], \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID);
            self::assertSame($conv, $result['reversesConvId']);
            self::assertSame('Suppressed after refund', $excluded()[8]);
            $view = $api->previewOfferPools(['customer_id' => $other, 'policy' => $auto, 'pool' => 'studio']);
            $offer = $view['data']['decisions'][0]['offer'];
            self::assertSame($ref === 'one' ? 40.0 : null, $offer['why']['estimated_profit'] ?? null);
            self::assertNull($api->customerNextOffer($cid)['data']);
        }
        $api->saveOfferPools(['revision' => 0, 'policy' => $policy]);
        try {
            $api->recordNextOfferImpression($cid, ['campaign_id' => 8, 'pool' => 'studio']);
            self::fail('Old purchase was delivered again');
        } catch (\Api\V3\Exception\ValidationException) {
            self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM 202_offer_exposures'));
        }
        self::$db->query("UPDATE 202_conversion_logs SET deleted=1 WHERE source='legacy_baseline'");
        self::assertSame(8, $api->customerNextOffer($cid)['data']['campaign_id']);
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function linkedRefundCustomers(): iterable
    {
        yield 'original buyer' => [[]];
        yield 'different refund customer' => [['customer_ref' => 'refund-processor-customer']];
    }

    /** @dataProvider linkedRefundCustomers */
    public function testOfferPoolNetsOnlyLinkedReversalsFromTheConversionWriter(array $refundCustomer): void
    {
        [$api, $cid, $policy] = $this->offerPoolFixture();
        $policy['pools'][0]['mode'] = 'automatic';
        $api->saveOfferPools(['revision' => 0, 'policy' => $policy]);
        $writer = new \Prosper202\Conversion\MysqlConversionRepository(self::$conn);
        $method = \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID;
        $this->insertClick(3210, 0, 0, 8);
        $base = ['click_id' => 3210, 'customer_ref' => 'pool-buyer', 'transaction_id' => 'order'];
        $sale = $writer->record(1, $base + ['payout' => '50.00'], $method);
        self::assertTrue($sale['clickFound']);
        self::assertSame(50.0, $api->customerNextOffer($cid)['data']['why']['estimated_profit']);
        $this->insertClick(3211, 0, 0, 8);
        $other = $writer->record(1, ['click_id' => 3211, 'transaction_id' => 'other', 'payout' => '-50'] + $base, $method);
        self::assertNull($other['reversesConvId']);
        self::assertSame(50.0, $api->customerNextOffer($cid)['data']['why']['estimated_profit']);

        $partial = $writer->record(1, $refundCustomer + $base + ['reversal' => true, 'reversal_ref' => 'one', 'payout' => '-10'], $method);
        self::assertSame($sale['convId'], $partial['reversesConvId']);
        self::assertSame($refundCustomer === [], $sale['customerId'] === $partial['customerId']);
        $offer = $api->customerNextOffer($cid)['data'];
        self::assertSame(1, $offer['why']['buyers']);
        self::assertSame(40.0, $offer['why']['estimated_profit']);

        $writer->softDelete((int) $partial['convId'], 1);
        self::assertSame(50.0, $api->customerNextOffer($cid)['data']['why']['estimated_profit']);
        $full = $writer->record(1, $refundCustomer + $base + ['reversal' => true, 'reversal_ref' => 'two', 'payout' => '-50'], $method);
        self::assertSame($sale['convId'], $full['reversesConvId']);
        self::assertNull($api->customerNextOffer($cid)['data']);
        $buyer = $api->previewOfferPools(['customer_id' => $sale['customerId'], 'pool' => 'studio']);
        $excluded = array_column($buyer['data']['decisions'][0]['excluded'], 'reason', 'campaign_id');
        self::assertSame('Suppressed after refund', $excluded[8]);
        if ($refundCustomer !== []) {
            $recipient = $api->previewOfferPools(['customer_id' => $full['customerId'], 'pool' => 'studio']);
            $excluded = array_column($recipient['data']['decisions'][0]['excluded'], 'reason', 'campaign_id');
            self::assertNotSame('Suppressed after refund', $excluded[8] ?? null);
        }
    }

    /** @dataProvider linkedRefundCustomers */
    public function testOfferPoolUpgradeNeedsAStillOwnedLineItem(array $refundCustomer): void
    {
        [$api, , $policy] = $this->offerPoolFixture();
        $policy['offers'][1]['requires'] = ['sku:Starter'];
        $policy['offers'][0] = ['campaign' => 7, 'kind' => 'context'];
        $policy['offers'][3] = ['campaign' => 10, 'priority' => 20, 'sku' => 'Starter'];
        $api->saveOfferPools(['revision' => 0, 'policy' => $policy]);
        $writer = new \Prosper202\Conversion\MysqlConversionRepository(self::$conn);
        $method = \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID;
        $buy = function (int $click) use ($writer, $method): array {
            $this->insertClick($click, 0, 0, 7);
            $order = ['click_id' => $click, 'transaction_id' => "basket-$click", 'customer_ref' => 'basket-owner',
                'reverses_partially' => true];
            $sale = $writer->record(1, $order + ['payout' => '50'], $method);
            $event = (int) $this->scalar('SELECT event_id FROM 202_revenue_events WHERE conv_id=' . $sale['convId']);
            foreach (['Starter', 'Guide'] as $sku) {
                self::$db->query("INSERT INTO 202_revenue_line_items SET user_id=1,event_id=$event,sku='$sku',amount=25");
            }

            return [$order, $sale['customerId']];
        };
        [$order, $customer] = $buy(3230);
        $next = static fn () => $api->customerNextOffer($customer)['data']['campaign_id'] ?? null;
        self::assertSame(8, $next());
        $writer->record(1, $refundCustomer + $order + ['reversal' => true, 'reversal_ref' => 'a', 'payout' => '-30'], $method);
        self::assertSame(8, $next());
        $writer->record(1, $refundCustomer + $order + ['reversal' => true, 'reversal_ref' => 'b', 'payout' => '-20'], $method);
        self::assertNull($next());
        $view = $api->previewOfferPools(['customer_id' => $customer, 'pool' => 'studio']);
        self::assertNull($view['data']['decisions'][0]['offer']);
        $excluded = array_column($view['data']['decisions'][0]['excluded'], 'reason', 'campaign_id');
        self::assertSame('Suppressed after refund', $excluded[10]);
        try {
            $api->recordNextOfferImpression($customer, ['campaign_id' => 10, 'pool' => 'studio']);
            self::fail('A fully returned item must not be pitched again');
        } catch (\Api\V3\Exception\ValidationException) {
            self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM 202_offer_exposures'));
        }
        try {
            $api->recordNextOfferImpression($customer, ['campaign_id' => 8, 'pool' => 'studio']);
            self::fail('A fully returned prerequisite must not authorize delivery');
        } catch (\Api\V3\Exception\ValidationException) {
            self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM 202_offer_exposures'));
        }
        $buy(3231);
        self::assertSame(8, $next());
    }

    public function testOfferPoolUsesTheSkuSoldBeforeACatalogRename(): void
    {
        [$api, $cid, $policy] = $this->offerPoolFixture();
        $policy['offers'][1]['requires'] = ['sku:Next'];
        $policy['offers'][3]['kind'] = 'context';
        self::$db->query("INSERT INTO 202_revenue_events SET user_id=1,customer_id=$cid,event_type='purchase',
            amount=40,source='api',occurred_at=UNIX_TIMESTAMP()");
        $event = self::$db->insert_id;
        self::$db->query("INSERT INTO 202_revenue_line_items SET user_id=1,event_id=$event,product_id=21,sku='X1',amount=40");
        self::$db->query("UPDATE 202_products SET sku='Next' WHERE user_id=1 AND product_id=21");
        $offer = static fn($rules) => $api->previewOfferPools(['customer_id' => $cid, 'policy' => $rules,
            'pool' => 'studio'])['data']['decisions'][0]['offer'];
        self::assertNull($offer($policy));
        $policy['offers'][1]['requires'] = ['sku:X1', 'product:21'];
        self::assertSame(8, $offer($policy)['campaign_id']);
    }

    public function testOfferPoolRefundFollowsOriginalOrderAfterCampaignChanges(): void
    {
        [$api, $cid, $policy] = $this->offerPoolFixture();
        $policy['pools'][0]['mode'] = 'automatic';
        $api->saveOfferPools(['revision' => 0, 'policy' => $policy]);
        $writer = new \Prosper202\Conversion\MysqlConversionRepository(self::$conn);
        $method = \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID;
        $this->insertClick(3270, 0, 0, 8);
        $this->insertClick(3271, 0, 0, 10);
        $base = ['click_id' => 3270, 'customer_ref' => 'pool-buyer', 'transaction_id' => 'first-order', 'reverses_partially' => true];
        $sale = $writer->record(1, $base + ['payout' => '50.00'], $method);
        $other = $writer->record(1, ['click_id' => 3271, 'transaction_id' => 'independent', 'payout' => '12.00'] + $base, $method);
        self::assertSame($sale['customerId'], $other['customerId']);
        self::$db->query('INSERT INTO 202_clicks SET click_id=3270, user_id=1, aff_campaign_id=10, click_time=1700002000, click_lead=1, click_payout=50');
        self::$db->query('REPLACE INTO 202_click_latest_visits SET click_id=3270, click_time=1700002000');
        $first = $writer->record(1, $base + ['reversal' => true, 'reversal_ref' => 'one', 'payout' => '-10'], $method);
        self::assertSame($sale['convId'], $first['reversesConvId']);
        self::assertSame(10, (int) $this->scalar('SELECT campaign_id FROM 202_conversion_logs WHERE conv_id=' . $first['convId']));
        self::assertSame(40.0, $api->customerNextOffer($cid)['data']['why']['estimated_profit']);
        $writer->record(1, $base + ['reversal' => true, 'reversal_ref' => 'two', 'payout' => '-40'], $method);
        $offer = $api->customerNextOffer($cid)['data'];
        self::assertSame(10, $offer['campaign_id']);
        self::assertSame(12.0, $offer['why']['estimated_profit']);
        $buyer = $api->previewOfferPools(['customer_id' => $sale['customerId'], 'pool' => 'studio']);
        $excluded = array_column($buyer['data']['decisions'][0]['excluded'], 'reason', 'campaign_id');
        self::assertSame('Suppressed after refund', $excluded[8]);
        self::assertNotSame('Suppressed after refund', $excluded[10] ?? null);
    }

    public function testOfferPoolReversalOfOlderSalePreservesCurrentSalesEvidence(): void
    {
        [$api, $cid, $policy] = $this->offerPoolFixture();
        $policy['pools'][0]['mode'] = 'automatic';
        $api->saveOfferPools(['revision' => 0, 'policy' => $policy]);
        $writer = new \Prosper202\Conversion\MysqlConversionRepository(self::$conn);
        $method = \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID;
        $this->insertClick(3210, 0, 0, 8);
        $this->insertClick(3211, 0, 0, 8);
        $old = ['click_id' => 3210, 'customer_ref' => 'pool-buyer', 'transaction_id' => 'old-order'];
        $current = ['click_id' => 3211, 'customer_ref' => 'pool-buyer', 'transaction_id' => 'new-order'];
        $oldSale = $writer->record(1, $old + ['payout' => '60.00', 'conv_time' => time() - 181 * 86400], $method);
        $currentSale = $writer->record(1, $current + ['payout' => '50.00'], $method);
        self::assertSame($oldSale['customerId'], $currentSale['customerId']);
        self::assertSame(50.0, $api->customerNextOffer($cid)['data']['why']['estimated_profit']);

        $refund = $writer->record(1, $old + ['reversal' => true, 'reversal_ref' => 'old-refund', 'payout' => '-60'], $method);
        self::assertSame($oldSale['convId'], $refund['reversesConvId']);
        $offer = $api->customerNextOffer($cid)['data'];
        self::assertSame(8, $offer['campaign_id']);
        self::assertSame(1, $offer['why']['buyers']);
        self::assertSame(50.0, $offer['why']['estimated_profit']);
    }

    public function testAutomaticOfferSelectionMatchesEnrollmentBetweenRebuilds(): void
    {
        [$api, $cid, $draft] = $this->offerPoolFixture();
        $draft['pools'][0]['mode'] = 'automatic';
        $api->saveOfferPools(['revision' => 0, 'policy' => $draft]);
        $pools = new \Prosper202\Ltv\MysqlOfferPoolRepository(self::$conn);
        $policy = $pools->current(1)['policy'];
        $maintenance = new \Prosper202\Ltv\MysqlRecommendationRepository(self::$conn);
        $at = time() - 120;
        $buy = self::offerTransitionWriter();
        $buy($cid, 7, $at - 100);
        $buy(777, 7, $at - 90);
        foreach ([778, 779, 780] as $buyer) {
            $buy($buyer, 8, $at - 60);
        }
        $maintenance->rebuildTransitions(1, $at - 30);
        $next = static fn () => $api->customerNextOffer($cid, ['pool' => 'studio'])['data']['campaign_id'];
        self::assertSame(8, $next());
        $buy(777, 10, $at - 1);
        foreach (['stale', 'rebuilt'] as $phase) {
            $enrolled = $pools->decisions(1, $cid, $policy, $at, 'studio', beforeAssignment: true)['studio']['offer'];
            self::assertSame(10, $enrolled['campaign_id']);
            self::assertSame(1, $enrolled['why']['follow_on']);
            self::assertSame(10, $next(), $phase);
            $view = $api->previewOfferPools(['customer_id' => $cid, 'pool' => 'studio']);
            self::assertSame(10, $view['data']['decisions'][0]['offer']['campaign_id'], $phase);
            if ($phase === 'stale') {
                $maintenance->rebuildTransitions(1, $at + 30);
            }
        }
    }

    private static function offerTransitionWriter(): \Closure
    {
        return static function (int $buyer, int $campaign, int $when): void {
            static $click = 7000;
            ++$click;
            self::$db->query("INSERT INTO 202_conversion_logs SET user_id=1, campaign_id=$campaign,
                click_id=$click, payable=1, click_payout=10, conv_time=$when");
            $conv = self::$db->insert_id;
            self::$db->query("INSERT INTO 202_revenue_events SET user_id=1, customer_id=$buyer,
                event_type='purchase', amount=10, currency='USD', source='conversion', conv_id=$conv, occurred_at=$when");
        };
    }

    public function testOfferPoolDelayedAssignmentUsesHistoricalTransitions(): void
    {
        [$api, $cid, $draft] = $this->offerPoolFixture();
        $draft['pools'][0]['mode'] = 'automatic';
        $api->saveOfferPools(['revision' => 0, 'policy' => $draft]);
        $pools = new \Prosper202\Ltv\MysqlOfferPoolRepository(self::$conn);
        $policy = $pools->current(1)['policy'];
        $maintenance = new \Prosper202\Ltv\MysqlRecommendationRepository(self::$conn);
        $at = time() - 120;
        $buy = self::offerTransitionWriter();
        $rank = static fn (bool $assigned): array => $pools->decisions(
            1, $cid, $policy, $at, 'studio', beforeAssignment: $assigned
        )['studio']['offer'];
        foreach ([$cid, 777, 778, 779] as $buyer) {
            $buy($buyer, 7, $at - 100);
        }
        $buy(777, 8, $at - 1);
        $maintenance->rebuildTransitions(1, $at - 1);
        $before = $rank(true);
        self::assertSame(8, $before['campaign_id']);
        self::assertSame(1, $before['why']['follow_on']);
        $buy(778, 8, $at);
        $buy(779, 8, $at + 40);
        $buy(780, 7, $at + 40);
        $maintenance->rebuildTransitions(1, $at + 90);
        self::assertSame(2, $rank(false)['why']['follow_on'], 'ordinary selection includes its own second but no future sales');
        self::assertSame(3, (int) $this->scalar('SELECT transition_count FROM 202_offer_transitions WHERE from_campaign_id=7 AND to_campaign_id=8'));
        self::assertSame($before, $rank(true), 'later purchases may change neither support nor its denominator');
    }

    public function testOfferPoolAssignmentCannotLearnFromItsOwnSecond(): void
    {
        [$api, $cid, $draft] = $this->offerPoolFixture();
        $draft['pools'][0]['mode'] = 'automatic';
        $api->saveOfferPools(['revision' => 0, 'policy' => $draft]);
        $pools = new \Prosper202\Ltv\MysqlOfferPoolRepository(self::$conn);
        $policy = $pools->current(1)['policy'];
        $at = time() - 120;
        $winner = static fn (bool $assigned): int => $pools->decisions(
            1, $cid, $policy, $at, 'studio', beforeAssignment: $assigned
        )['studio']['offer']['campaign_id'];
        $start = $at - 180 * 86400;
        self::$db->query("INSERT INTO 202_conversion_logs SET user_id=1, campaign_id=8, click_id=201,
            payable=1, click_payout=10, conv_time=$start");
        $conv = self::$db->insert_id;
        self::$db->query("INSERT INTO 202_revenue_events SET user_id=1, customer_id=777, event_type='purchase',
            amount=10, currency='USD', source='conversion', conv_id=$conv, occurred_at=$start");
        self::assertSame(8, $winner(true), 'the start of the 180-day sales window is inclusive');
        self::$db->query("INSERT INTO 202_conversion_logs SET user_id=1, campaign_id=10, click_id=202,
            payable=1, click_payout=50, conv_time=$at");
        $conv = self::$db->insert_id;
        self::$db->query("INSERT INTO 202_revenue_events SET user_id=1, customer_id=778, event_type='purchase',
            amount=50, currency='USD', source='conversion', conv_id=$conv, occurred_at=$at");
        $event = self::$db->insert_id;
        foreach (['attributed', 'itemized'] as $kind) {
            if ($kind === 'itemized') {
                self::$db->query("UPDATE 202_revenue_events SET conv_id=NULL, source='api' WHERE event_id=$event");
                self::$db->query("INSERT INTO 202_revenue_line_items SET user_id=1, event_id=$event,
                    product_id=21, sku='X1', amount=50");
            }
            foreach ([-1 => 10, 0 => 8, 1 => 8] as $delta => $expected) {
                $when = $at + $delta;
                self::$db->query("UPDATE 202_revenue_events SET occurred_at=$when WHERE event_id=$event");
                self::assertSame($expected, $winner(true), "$kind at assignment offset $delta");
                self::assertSame($delta > 0 ? 8 : 10, $winner(false), "$kind in ordinary preview");
            }
        }
    }

    public function testOfferPoolComparesValueOnlyAcrossCommonCurrencies(): void
    {
        [$api, $cid, $policy] = $this->offerPoolFixture();
        $policy['pools'][0]['mode'] = 'automatic';
        $api->saveOfferPools(['revision' => 0, 'policy' => $policy]);
        $sale = static function (int $campaign, int $amount, string $currency): void {
            static $click = 0;
            ++$click;
            self::assertTrue(self::$db->query("INSERT INTO 202_conversion_logs SET user_id=1, campaign_id=$campaign,
                click_id=$click, payable=1, click_payout=$amount, conv_time=UNIX_TIMESTAMP()"));
            $conv = self::$db->insert_id;
            $type = $amount < 0 ? 'refund' : 'purchase';
            self::assertTrue(self::$db->query("INSERT INTO 202_revenue_events SET user_id=1, customer_id=777,
                event_type='$type', amount=$amount, currency='$currency', source='conversion', conv_id=$conv,
                occurred_at=UNIX_TIMESTAMP()"));
        };
        $sale(8, 50, 'USD');
        $sale(8, 0, 'JPY');
        self::assertSame(50.0, $api->customerNextOffer($cid)['data']['why']['estimated_profit']);
        $sale(10, 5000, 'JPY');
        $decision = $api->previewOfferPools(['customer_id' => $cid])['data']['decisions'][0];
        $offer = $decision['offer'];
        self::assertSame(8, $offer['campaign_id']);
        self::assertSame($offer['why']['score'], $decision['alternatives'][0]['why']['score']);
        self::assertNull($offer['why']['estimated_profit']);
        self::assertNull($offer['why']['currency']);
        self::$db->query("UPDATE 202_revenue_events SET currency='USD' WHERE user_id=1");
        $offer = $api->customerNextOffer($cid)['data'];
        self::assertSame(10, $offer['campaign_id']);
        self::assertSame(5000.0, $offer['why']['estimated_profit']);
        self::assertSame('USD', $offer['why']['currency']);
        $sale(8, -9999, 'JPY');
        self::assertSame(8, $api->customerNextOffer($cid)['data']['campaign_id']);
        $sale(8, 10000, 'JPY');
        self::assertSame(1, $api->customerNextOffer($cid)['data']['why']['buyers']);
        $sale(8, -50, 'USD');
        $sale(8, -1, 'JPY');
        self::assertSame(10, $api->customerNextOffer($cid)['data']['campaign_id']);
        // Two unstamped rows do not establish a common unit for a sale and a refund.
        $sale(8, 10, '');
        $sale(8, -10, '');
        $offer = $api->customerNextOffer($cid)['data'];
        self::assertSame(8, $offer['campaign_id']);
        self::assertSame(1, $offer['why']['buyers']);
        self::assertNull($offer['why']['estimated_profit']);
    }

    public function testOfferPoolLearnsFromUnattributedItemsWithoutDoubleCounting(): void
    {
        [$api, $cid, $policy] = $this->offerPoolFixture();
        $policy['pools'][0]['mode'] = 'automatic';
        $policy['offers'][3]['margin'] = 50;
        $policy['offers'][3]['sku'] = 'X1';
        $api->saveOfferPools(['revision' => 0, 'policy' => $policy]);
        self::$db->query("INSERT INTO 202_conversion_logs SET user_id=1, campaign_id=10, click_id=222,
            payable=1, click_payout=0, conv_time=UNIX_TIMESTAMP()");
        $conv = self::$db->insert_id;
        self::$db->query("INSERT INTO 202_revenue_events SET user_id=1, customer_id=778, event_type='purchase',
            amount=0, currency='JPY', source='conversion', conv_id=$conv, occurred_at=UNIX_TIMESTAMP()");
        foreach (['purchase' => 40, 'refund' => -10] as $type => $amount) {
            self::$db->query("INSERT INTO 202_revenue_events SET user_id=1, customer_id=777, event_type='$type',
                amount=$amount, source='api', occurred_at=UNIX_TIMESTAMP()");
            $event = self::$db->insert_id;
            self::$db->query("INSERT INTO 202_revenue_line_items SET user_id=1, event_id=$event,
                product_id=21, sku='X1', amount=$amount");
        }
        $offer = $api->customerNextOffer($cid)['data'];
        self::assertSame(10, $offer['campaign_id']);
        self::assertSame(1, $offer['why']['buyers']);
        self::assertSame(15.0, $offer['why']['estimated_profit']);
        self::assertSame('USD', $offer['why']['currency']);
        self::$db->query("INSERT INTO 202_revenue_events SET user_id=1,customer_id=779,event_type='refund',
            amount=-40,source='api',occurred_at=UNIX_TIMESTAMP()");
        $event = self::$db->insert_id;
        self::$db->query("INSERT INTO 202_revenue_line_items SET user_id=1,event_id=$event,product_id=21,sku='X1',amount=-40");
        self::assertSame(15.0, $api->customerNextOffer($cid)['data']['why']['estimated_profit']);
        self::$db->query("UPDATE 202_revenue_events SET currency='JPY', amount=-1000 WHERE event_type='refund'");
        self::$db->query("UPDATE 202_revenue_line_items SET amount=-1000 WHERE amount < 0");
        $mixed = $api->customerNextOffer($cid)['data'];
        self::assertSame(1, $mixed['why']['buyers']);
        self::assertNull($mixed['why']['estimated_profit']);
        $policy['offers'][3]['product'] = 0;
        $policy['offers'][3]['sku'] = 'x1';
        $api->saveOfferPools(['revision' => 1, 'policy' => $policy]);
        self::assertNull($api->customerNextOffer($cid)['data']);
        $policy['offers'][3]['sku'] = 'X1';
        $api->saveOfferPools(['revision' => 2, 'policy' => $policy]);
        self::assertSame(10, $api->customerNextOffer($cid)['data']['campaign_id']);
    }

    public function testOfferPoolRejectsForeignReferencesAndNoncommercialGoals(): void
    {
        [$api, $cid, $policy] = $this->offerPoolFixture();
        self::$db->query("INSERT INTO 202_aff_campaigns SET aff_campaign_id=99, user_id=2, aff_campaign_name='Other'");
        self::$db->query("INSERT INTO 202_products SET user_id=2, product_id=98, external_product_id='foreign'");
        foreach ([['campaign' => 99], ['campaign' => 8, 'product' => 98], ['campaign' => 7, 'requires' => ['product:98']]] as $bad) {
            try {
                $api->saveOfferPools(['revision' => 0, 'policy' => ['pools' => [], 'offers' => [$bad]]]);
                self::fail('Saved a foreign reference');
            } catch (\Api\V3\Exception\ValidationException) {
                self::assertSame(0, $api->offerPools()['data']['revision']);
            }
        }
        self::$db->query("INSERT INTO 202_conversion_logs SET user_id=1, campaign_id=8, click_id=1, payable=0,
            click_payout=50, conv_time=UNIX_TIMESTAMP()");
        $conv = self::$db->insert_id;
        self::$db->query("INSERT INTO 202_revenue_events SET user_id=1, customer_id=777, event_type='purchase',
            amount=50, source='conversion', conv_id=$conv, occurred_at=UNIX_TIMESTAMP()");
        self::assertNull($api->customerNextOffer($cid)['data']);
        $policy['pools'][0]['mode'] = 'automatic';
        $api->saveOfferPools(['revision' => 0, 'policy' => $policy]);
        self::assertNull($api->customerNextOffer($cid)['data']);
        self::$db->query("UPDATE 202_conversion_logs SET payable=1 WHERE conv_id=$conv");
        $offer = $api->customerNextOffer($cid)['data'];
        self::assertSame(8, $offer['campaign_id']);
        self::assertSame('pool_sales', $offer['why']['basis']);
    }

    public function testReconciliationNineProfilesResumeAfterCommitAndLateDelivery(): void
    {
        $repo = new MysqlCustomerRepository(self::$conn);
        $api = new \Api\V3\Controllers\LtvController(self::$db, 1);
        $profiles = [];
        foreach ([97, 8, 8, 8, 8, 8, 8, 5, 1] as $i => $count) {
            $ref = "buyer-$i";
            $id = $repo->resolveOrCreateByAlias(1, 'custom', $ref, ['email' => "edited$i@example.org"], null, time());
            $events = [];
            for ($j = 0; $j < $count; ++$j) {
                $events[] = ['transaction_id' => "sale-$i-$j", 'amount' => '10.00', 'currency' => 'USD',
                    'occurred_at' => 1700000000 + 100 * $i + $j, 'event_type' => $j ? 'one_time' : 'purchase'];
            }
            if ($i < 8) {
                array_unshift($events, ['transaction_id' => "refund-$i", 'event_type' => 'refund',
                    'amount' => '3.25', 'currency' => 'USD', 'occurred_at' => 1700010000, 'refund_of' => "sale-$i-0"]);
            }
            $profiles[] = ['customer_id' => $id, 'customer_ref' => $i === 8 ? 'buyer-0' : $ref,
                'account_email' => "account$i@example.org", 'billing_email' => "billing$i@example.org",
                'signup_at' => 1600000000, 'events' => $events];
        }
        $first = $profiles[0]['customer_id'];
        self::$db->query("UPDATE 202_customers SET mrr=30 WHERE customer_id=$first");
        $payment = fn(int $index) => ['customer_id' => $first, 'idempotency_key' => "sale-0-$index"]
            + $profiles[0]['events'][$index + 1];
        $api->recordRevenue($payment(0));
        $body = ['export' => ['version' => 1, 'profiles' => $profiles]];
        $preview = $api->previewReconciliation($body)['data'];
        $counts = array_count_values(array_column($preview['rows'], 'status'));
        self::assertSame(149, $counts['missing_payment']);
        self::assertSame(8, $counts['missing_refund']);
        self::assertSame(1, $counts['matched']);
        self::assertSame(1, $counts['hold']);
        $profile = $preview['profiles'][0];
        self::assertSame(1600000000, $profile['signup_at']);
        self::assertSame(1700000000, $profile['first_payment_at']);
        self::assertNull($profile['first_tracked_visit_at']);
        self::assertSame('edited0@example.org', $profile['contacts']['saved']);
        self::assertCount(1, $api->ledger($first, [])['data']['events']);
        $batch = ['batch_id' => $preview['batch_id']];
        $api->applyReconciliation($batch + $body + ['limit' => 2]);
        unset($api); // lose the first response
        $other = new \Api\V3\Controllers\LtvController(self::$db, 1);
        $receipt = $other->reconciliationReceipt($batch['batch_id'])['data'];
        self::assertSame(155, $receipt['outstanding']);
        self::assertArrayNotHasKey('contacts', $receipt['profiles'][0]);
        $other->recordRevenue($payment(42));
        for ($step = 0; $step < 4 && !$receipt['complete']; ++$step) {
            $receipt = $other->applyReconciliation($batch)['data'];
        }
        self::assertTrue($receipt['complete']);
        self::assertSame(156, array_count_values(array_column($receipt['rows'], 'status'))['recorded']);
        self::assertEquals($receipt, $other->applyReconciliation($batch + $body)['data']);
        $event = $other->recordRevenue($payment(4))['data'];
        $delivery = ['idempotency_key' => 'provider-delivery-99'] + $payment(4);
        self::assertSame($event, $other->recordRevenue($delivery)['data']);
        unset($delivery['idempotency_key']);
        self::assertSame($event, $other->recordRevenue($delivery)['data']);
        $lateRefund = ['customer_id' => $first, 'transaction_id' => 'refund-0', 'external_ref' => 'sale-0-0',
            'event_type' => 'refund', 'amount' => 3.25, 'currency' => 'USD', 'occurred_at' => 1700010000];
        self::assertTrue($other->recordRevenue(['idempotency_key' => 'return-delivery'] + $lateRefund)['data']['duplicate']);
        foreach ([['amount' => '20'], ['customer_ref' => 'never-create'], ['currency' => 'CAD']] as $diff) {
            $changed = $diff + $delivery;
            if (isset($diff['customer_ref'])) {
                unset($changed['customer_id']);
            }
            try {
                $other->recordRevenue(['idempotency_key' => 'provider-retry'] + $changed);
                self::fail('A new delivery ID cannot overwrite or duplicate a reconciled payment');
            } catch (\Api\V3\Exception\ValidationException $error) {
                self::assertStringContainsString(isset($diff['currency']) ? 'currency CAD' : 'imported event', $error->getMessage());
            }
        }
        self::assertSame(0, $other->previewReconciliation($body)['data']['outstanding']);
        $ids = [];
        $cursor = 0;
        do {
            $page = $other->ledger($first, ['limit' => '20', 'after' => $cursor])['data'];
            array_push($ids, ...array_column($page['events'], 'event_id'));
            $cursor = $page['next_after'];
        } while ($cursor !== null && count($ids) < 110);
        self::assertCount(98, $ids);
        self::assertCount(98, array_unique($ids));
        $refund = $other->ledger($first, ['transaction_id' => 'refund-0'])['data']['events'];
        self::assertCount(1, $refund);
        self::assertSame('sale-0-0', $refund[0]['external_ref']);
        self::assertSame(-3.25, (float) $refund[0]['amount']);
        self::assertNull($refund[0]['click_id']);
        self::assertNull($refund[0]['conv_id']);
        self::assertSame([], $other->ledger($first, ['transaction_id' => 'REFUND-0'])['data']['events']);
        $row = self::$db->query("SELECT total_revenue,mrr,email FROM 202_customers WHERE customer_id=$first")->fetch_assoc();
        self::assertSame(966.75, (float) $row['total_revenue']);
        self::assertSame(30.0, (float) $row['mrr']);
        self::assertSame('edited0@example.org', $row['email']);
    }

    public function testReconciliationDoesNotRefundConflictingPaymentAfterResume(): void
    {
        $repo = new MysqlCustomerRepository(self::$conn);
        $api = new \Api\V3\Controllers\LtvController(self::$db, 1);
        $customer = $repo->resolveOrCreateByAlias(1, 'custom', 'resume-disputed-payment', [], null, time());
        $first = [
            'event_type' => 'purchase', 'transaction_id' => 'independent-first-purchase',
            'amount' => 20, 'currency' => 'USD', 'occurred_at' => 1700000000,
        ];
        $disputed = [
            'transaction_id' => 'reported-second-purchase', 'amount' => 100, 'occurred_at' => 1700000001,
        ] + $first;
        $refund = [
            'event_type' => 'refund', 'transaction_id' => 'reported-second-purchase-refund',
            'refund_of' => $disputed['transaction_id'], 'amount' => 10, 'occurred_at' => 1700000002,
        ] + $first;
        $body = ['export' => ['version' => 1, 'profiles' => [['customer_id' => $customer,
            'events' => [$first, $disputed, $refund],
        ]]]];
        $preview = $api->previewReconciliation($body)['data'];
        self::assertSame(['missing_payment', 'missing_payment', 'missing_refund'], array_column($preview['rows'], 'status'));
        self::assertArrayNotHasKey('approved_payment', $preview['rows'][2]);
        $batch = ['batch_id' => $preview['batch_id']];
        $firstReceipt = $api->applyReconciliation($batch + $body + ['limit' => 1])['data'];
        self::assertSame(2, $firstReceipt['outstanding']);
        $api->recordRevenue([
            'customer_id' => $customer, 'idempotency_key' => $disputed['transaction_id'], 'amount' => 200,
        ] + $disputed);
        $newPreview = $api->previewReconciliation($body)['data'];
        self::assertSame(['matched', 'conflict', 'hold'], array_column($newPreview['rows'], 'status'));
        $paymentReceipt = $api->applyReconciliation($batch + ['limit' => 1])['data'];
        self::assertSame(1, $paymentReceipt['outstanding']);
        self::assertSame('conflict', $paymentReceipt['rows'][1]['status']);
        $finalReceipt = $api->applyReconciliation($batch)['data'];
        self::assertSame(['recorded', 'conflict', 'hold'], array_column($finalReceipt['rows'], 'status'));
        self::assertSame([], $api->ledger($customer, ['transaction_id' => $refund['transaction_id']])['data']['events']);
    }

    public function testReconciliationDoesNotRefundAVoidedConversionAfterResume(): void
    {
        $this->insertClick(5100);
        $sale = p202RecordConversion(self::$db, $this->log(5100), \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID,
            '', true, '10.0', 'ORD-VOID', ['customer_ref' => 'void-sale']);
        $api = new \Api\V3\Controllers\LtvController(self::$db, 1);
        $customer = (int) $this->scalar("SELECT customer_id FROM 202_customers WHERE primary_ref='void-sale'");
        $body = ['export' => ['version' => 1, 'profiles' => [['customer_id' => $customer, 'events' => [
            [
                'event_type' => 'one_time', 'transaction_id' => 'unrelated-payment',
                'amount' => 20, 'currency' => 'USD', 'occurred_at' => 1700000101,
            ],
            [
                'event_type' => 'refund', 'transaction_id' => 'void-return', 'refund_of' => 'ORD-VOID',
                'amount' => 10, 'currency' => 'USD', 'occurred_at' => 1700000102,
            ],
        ]]]]];
        $preview = $api->previewReconciliation($body)['data'];
        self::assertSame(['missing_payment', 'missing_refund'], array_column($preview['rows'], 'status'));
        $batch = ['batch_id' => $preview['batch_id']];
        $api->applyReconciliation($batch + $body + ['limit' => 1]);
        (new \Prosper202\Conversion\MysqlConversionRepository(self::$conn))->softDelete((int) $sale['conv_id'], 1);
        $final = $api->applyReconciliation($batch)['data'];
        self::assertSame(['recorded', 'hold'], array_column($final['rows'], 'status'));
        self::assertSame('hold', $api->previewReconciliation($body)['data']['rows'][1]['status']);
        self::assertSame(20.0, (float) $this->scalar("SELECT total_revenue FROM 202_customers WHERE customer_id=$customer"));
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM 202_revenue_events WHERE transaction_id='void-return'"));
    }

    public function testReconciliationCannotDoubleBookALateSubscriptionDelivery(): void
    {
        $repo = new MysqlCustomerRepository(self::$conn);
        $api = new \Api\V3\Controllers\LtvController(self::$db, 1);
        $customer = $repo->resolveOrCreateByAlias(1, 'custom', 'late-sub', [], null, time());
        $subs = new \Prosper202\Ltv\MysqlSubscriptionRepository(self::$conn, $repo);
        $subs->upsert(1, ['external_sub_id' => 'monthly', 'amount' => 30.0, 'status' => 'trialing', 'customer_id' => $customer]);
        $renewal = ['event_type' => 'renewal', 'transaction_id' => 'historical',
            'amount' => 30, 'currency' => 'USD', 'occurred_at' => 1700000100];
        $body = ['export' => ['version' => 1, 'profiles' => [['customer_id' => $customer, 'events' => [$renewal]]]]];
        $batch = $api->previewReconciliation($body)['data']['batch_id'];
        $api->applyReconciliation(['batch_id' => $batch] + $body);
        $period = $this->scalar("SELECT current_period_end FROM 202_subscriptions WHERE external_sub_id='monthly'");
        foreach ([$renewal, ['idempotency_key' => 'retry'] + $renewal, ['idempotency_key' => 'historical']] as $delivery) {
            try {
                $subs->recordEvent(1, 'monthly', 'renewal', $delivery);
                self::fail('accepted subscription delivery of an imported renewal');
            } catch (\Prosper202\Ltv\LtvConflictException) {
                self::assertSame($period, $this->scalar("SELECT current_period_end FROM 202_subscriptions WHERE external_sub_id='monthly'"));
                self::assertSame(30.0, (float) $this->scalar("SELECT total_revenue FROM 202_customers WHERE customer_id=$customer"));
            }
        }
        self::assertTrue($subs->recordEvent(1, 'monthly', 'renewal', ['transaction_id' => 'next'] + $renewal)['inserted']);
        $refund = ['event_type' => 'refund', 'transaction_id' => 'next-refund', 'refund_of' => 'next',
            'amount' => 30, 'currency' => 'USD', 'occurred_at' => 1700000200];
        $body['export']['profiles'][0]['events'] = [$refund];
        self::assertSame('hold', $api->previewReconciliation($body)['data']['rows'][0]['status']);
        self::assertTrue($subs->recordEvent(1, 'monthly', 'refund', $refund)['inserted']);
        self::assertSame(30.0, (float) $this->scalar("SELECT total_revenue FROM 202_customers WHERE customer_id=$customer"));
    }

    public function testReconciliationKeepsRefundBoundToExistingApprovedPayment(): void
    {
        $repo = new MysqlCustomerRepository(self::$conn);
        $api = new \Api\V3\Controllers\LtvController(self::$db, 1);
        $customer = $repo->resolveOrCreateByAlias(1, 'custom', 'resume-listed-refund', [], null, time());
        $sale = [
            'customer_id' => $customer, 'event_type' => 'purchase', 'transaction_id' => 'existing-purchase',
            'idempotency_key' => 'existing-purchase', 'amount' => 100, 'currency' => 'USD', 'occurred_at' => 1700000000,
        ];
        $api->recordRevenue($sale);
        $previewEvents = [
            [
                'event_type' => 'one_time', 'transaction_id' => 'unrelated-payment',
                'amount' => 20, 'currency' => 'USD', 'occurred_at' => 1700000001,
            ],
            [
                'event_type' => 'refund', 'transaction_id' => 'existing-purchase-return', 'refund_of' => $sale['transaction_id'],
                'amount' => 10, 'currency' => 'USD', 'occurred_at' => 1700000002,
            ],
        ];
        $body = ['export' => ['version' => 1, 'profiles' => [['customer_id' => $customer, 'events' => $previewEvents]]]];
        $preview = $api->previewReconciliation($body)['data'];
        self::assertSame(['missing_payment', 'missing_refund'], array_column($preview['rows'], 'status'));
        $batch = ['batch_id' => $preview['batch_id']];
        $api->applyReconciliation($batch + $body + ['limit' => 1]);
        // Simulate a ledger correction after approval while retaining the ordinary billing reference.
        self::$db->query("UPDATE 202_revenue_events SET amount = 200 WHERE transaction_id = 'existing-purchase'");
        $finalReceipt = $api->applyReconciliation($batch)['data'];
        self::assertSame(['recorded', 'hold'], array_column($finalReceipt['rows'], 'status'));
        self::assertSame([], $api->ledger($customer, ['transaction_id' => 'existing-purchase-return'])['data']['events']);
    }

    /** #36: the locking lookup by reference takes its own index, not every event of the account. */
    public function testReconciliationLookupLeavesOtherRevenueWritesOfTheAccountFree(): void
    {
        foreach ([100, 200, 300] as $n) {
            self::$db->query("INSERT INTO 202_revenue_events (user_id, customer_id, event_type, amount, currency,
                occurred_at, source, transaction_id, idempotency_key, created_at)
                VALUES (1, 1, 'purchase', 10, 'USD', 1700000000, 'api', 'ORD-$n', 'k-$n', 1700000000)");
        }
        $other = mysqli_connect(
            (string) getenv('P202_TEST_DB_HOST'),
            (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: ''),
            (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
        self::assertTrue($other->query('SET SESSION innodb_lock_wait_timeout = 2'));
        $lookup = new \ReflectionMethod(\Prosper202\Ltv\RevenueReconciliation::class, 'occurrences');
        $recon = new \Prosper202\Ltv\RevenueReconciliation(self::$conn, 1);
        try {
            self::$conn->transaction(function () use ($lookup, $recon, $other): void {
                self::assertSame([], $lookup->invoke($recon, 'ORD-150', true));
                self::assertSame([], $lookup->invoke($recon, 'ord-100', true), 'transaction IDs compare exactly');
                self::assertCount(1, $lookup->invoke($recon, 'k-300', true), 'a delivery ID finds its event');
                // k-150, not k-250: MariaDB also holds the gap before the row a key finds, k-200 to k-300 here.
                self::assertTrue($other->query("INSERT INTO 202_revenue_events (user_id, customer_id, event_type,
                    amount, currency, occurred_at, source, transaction_id, idempotency_key, created_at)
                    VALUES (1, 2, 'purchase', 5, 'USD', 1700000001, 'api', 'ORD-250', 'k-150', 1700000001)"));
            });
        } finally {
            $other->close();
        }
        self::assertSame(4, (int) self::$db->query('SELECT COUNT(*) FROM 202_revenue_events')->fetch_row()[0]);
    }

    /** Two sales at once deadlocked: each locked the gap it found no import in, and inserted into the other's. */
    public function testLookingForAnImportThatIsNotThereLocksNothing(): void
    {
        $sale = "INSERT INTO 202_revenue_events (user_id, customer_id, event_type, amount, currency, occurred_at,
            source, transaction_id, idempotency_key, created_at) VALUES (1, 1, 'purchase', 5, 'USD', 1700000001, ";
        $other = mysqli_connect(
            (string) getenv('P202_TEST_DB_HOST'),
            (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: ''),
            (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
        self::assertTrue($other->query('SET SESSION innodb_lock_wait_timeout = 1'));
        $customers = new MysqlCustomerRepository(self::$conn);
        $tries = 0;
        try {
            $work = function () use ($customers, $other, $sale, &$tries): ?array {
                $import = $customers->importedPayment(1, 'ORD-1');
                if (++$tries > 1) {
                    return $import;
                }
                self::assertNull($import);
                self::assertTrue($other->query($sale . "'api', 'ORD-2', 'k-2', 1700000001)"), 'another sale is not held up');
                self::assertTrue($other->query($sale . "'import', 'ORD-1', 'ORD-1', 1700000001)"));
                $customers->retryIfImported(1, 'ORD-1');
                self::fail('an import that arrived after the first look runs the transaction again');
            };
            $found = Connection::retryLockErrors(fn (): ?array => self::$conn->transaction($work), timeoutTries: 1);
        } finally {
            $other->close();
        }
        self::assertSame([2, 'ORD-1'], [$tries, $found['transaction_id'] ?? null]);
    }

    /** The key's collation pads: an import's id with a space after it is found by the key, and is not the import's. */
    public function testAPaymentWhoseIdOnlyCollatesAsAnImportsIsRecorded(): void
    {
        $customers = new MysqlCustomerRepository(self::$conn);
        $customer = $customers->resolveOrCreateByAlias(1, 'custom', 'buyer', [], null, 1700000000);
        $customers->insertRevenueEvent(1, $customer, ['event_type' => 'purchase', 'amount' => 5, 'currency' => 'USD',
            'occurred_at' => 1700000000, 'source' => 'import', 'transaction_id' => 'ORD-1', 'idempotency_key' => 'ORD-1'], 1700000000);
        $answer = (new \Api\V3\Controllers\LtvController(self::$db, 1))->recordRevenue([
            'customer_id' => $customer, 'transaction_id' => 'ORD-1 ', 'amount' => 5, 'occurred_at' => 1700000000,
        ]);
        self::assertSame([201, false], [$answer['_status'], $answer['data']['duplicate']]);
    }

    /** Two sales of a customer first seen now: the one that lost the race for the customer was not recorded. */
    public function testASaleThatLosesTheRaceForANewCustomerIsRecordedForTheWinners(): void
    {
        $this->insertClick(2000);
        $this->whileAnotherProcessHoldsLock(
            "INSERT INTO 202_customers SET customer_id = 900, user_id = 1, primary_ref = 'new-buyer', created_at = 1, updated_at = 1;"
            . "INSERT INTO 202_customer_aliases SET user_id = 1, customer_id = 900, alias_type = 'custom', alias_value = 'new-buyer',"
            . " alias_hash = UNHEX(SHA2('new-buyer', 256)), created_at = 1",
            fn (): array => p202RecordConversion(self::$db, $this->log(2000), \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID,
                '', true, '10.0', 'ORD-1', ['customer_ref' => 'new-buyer', 'customer_ref_type' => 'custom'], [])
        );
        self::assertSame(['900'], array_column(self::$db->query('SELECT customer_id FROM 202_conversion_logs')->fetch_all(MYSQLI_ASSOC), 'customer_id'));
        self::assertSame([['900', '1']], self::$db->query('SELECT customer_id, order_count FROM 202_customers')->fetch_all());
    }

    /** A deadlock on the click's 202_clicks_spy row undid the sale, was logged, and the sale was answered as recorded. */
    public function testASaleThatDeadlocksOnTheSpyRowIsRecorded(): void
    {
        $this->insertClick(2000);
        $db = new class extends \mysqli {
            public int $deadlocks = 0;

            public function prepare(string $query): \mysqli_stmt|false
            {
                if (str_starts_with($query, 'UPDATE 202_clicks_spy SET click_filtered') && $this->deadlocks++ === 0) {
                    parent::query('ROLLBACK'); // as the server does
                    throw new \Prosper202\Database\Exceptions\QueryException('Deadlock found [errno 1213]');
                }

                return parent::prepare($query);
            }
        };
        $db->real_connect((string) getenv('P202_TEST_DB_HOST'), (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: ''), (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306));
        $db->query("SET SESSION sql_mode=''");
        $answer = p202RecordConversion($db, $this->log(2000), \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID, '', true, '10.0', 'ORD-1', [], []);
        $db->close();
        self::assertSame([[(string) $answer['conv_id'], 'ORD-1']],
            self::$db->query('SELECT conv_id, transaction_id FROM 202_conversion_logs')->fetch_all());
        self::assertSame('1', $this->scalar('SELECT click_lead FROM 202_clicks WHERE click_id = 2000'));
    }

    public function testLedgerLooksUpAnExactUnicodeTransactionAtTheColumnLimit(): void
    {
        $repo = new MysqlCustomerRepository(self::$conn);
        $api = new \Api\V3\Controllers\LtvController(self::$db, 1);
        $id = $repo->resolveOrCreateByAlias(1, 'custom', 'unicode', [], null, time());
        $reference = str_repeat('é', 254) . 'A';
        $repo->insertRevenueEvent(1, $id, [
            'event_type' => 'purchase', 'source' => 'api', 'amount' => '2.00',
            'currency' => 'USD', 'occurred_at' => 1700000000, 'transaction_id' => $reference,
        ], time());
        $lookup = static fn(string $tx): array => $api->ledger($id, ['transaction_id' => $tx])['data']['events'];
        self::assertSame([$reference], array_column($lookup($reference), 'transaction_id'));
        self::assertSame([], $lookup(strtolower($reference)));
        $this->expectException(\Api\V3\Exception\ValidationException::class);
        $lookup($reference . 'x');
    }

    public static function reconciledAmounts(): array
    {
        return [
            [0.00001, '0.00001'], ['0.00001', '0.00001'], [0.0001, '0.00010'],
            [123456789.12345, '123456789.12345'], [123456789.123456, null],
            ['123456789.123456', null], [0.000001, null], [0, null], [1e9, null],
        ];
    }

    /** @dataProvider reconciledAmounts */
    public function testReconciliationDecimalPrecision(int|float|string $amount, ?string $expected): void
    {
        $repo = new MysqlCustomerRepository(self::$conn);
        $api = new \Api\V3\Controllers\LtvController(self::$db, 1);
        $id = $repo->resolveOrCreateByAlias(1, 'custom', 'decimals', [], null, time());
        $body = ['export' => ['version' => 1, 'profiles' => [['customer_id' => $id, 'events' => [[
            'event_type' => 'purchase', 'transaction_id' => 'decimal-sale',
            'amount' => $amount, 'currency' => 'USD', 'occurred_at' => 1700000000,
        ]]]]]];
        try {
            $plan = $api->previewReconciliation($body)['data'];
        } catch (\Api\V3\Exception\ValidationException $e) {
            self::assertNull($expected, $e->getMessage());
            self::assertSame([], $api->ledger($id, [])['data']['events']);
            return;
        }
        self::assertNotNull($expected, 'Approval offered for an invalid amount');
        $api->applyReconciliation(['batch_id' => $plan['batch_id']] + $body);
        self::assertSame($expected, $this->scalar("SELECT amount FROM 202_revenue_events WHERE customer_id=$id"));
    }

    public function testReconciliationExplicitCustomerLinkStampsTheCustomerWithoutCountingTwice(): void
    {
        $this->insertClick(5100);
        $api = new \Api\V3\Controllers\LtvController(self::$db, 1);
        $id = (new MysqlCustomerRepository(self::$conn))->resolveOrCreateByAlias(1, 'custom', 'sync-order', [], null, time());
        $sale = ['event_type' => 'purchase', 'transaction_id' => 'sync-1',
            'amount' => 30, 'currency' => 'USD', 'occurred_at' => 1700000100];
        $body = ['export' => ['version' => 1, 'profiles' => [['customer_id' => $id, 'events' => [$sale]]]]];
        $api->applyReconciliation(['batch_id' => $api->previewReconciliation($body)['data']['batch_id']] + $body);
        self::$db->query("UPDATE 202_customers SET updated_at=1700000100 WHERE customer_id=$id");
        $start = time();
        $writer = new \Prosper202\Conversion\MysqlConversionRepository(self::$conn);
        $result = $writer->record(1, ['click_id' => 5100, 'transaction_id' => 'sync-1', 'payout' => '30',
            'customer_id' => $id, 'conv_time' => 1700000100], \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID);
        $row = $this->row("SELECT updated_at, total_revenue, order_count FROM 202_customers WHERE customer_id=$id");
        self::assertGreaterThanOrEqual($start, (int) $row['updated_at']);
        self::assertSame(30.0, (float) $row['total_revenue']);
        self::assertSame(1, (int) $row['order_count']);
        self::assertSame($result['convId'], (int) $this->scalar("SELECT conv_id FROM 202_revenue_events WHERE customer_id=$id"));
    }

    public function testReconciliationLateConversionLinksTheImportedPurchaseOnlyOnce(): void
    {
        $this->insertClick(5100);
        $api = new \Api\V3\Controllers\LtvController(self::$db, 1);
        $repo = new MysqlCustomerRepository(self::$conn);
        $id = $repo->resolveOrCreateByAlias(1, 'custom', 'late-order', [], null, time());
        $sale = ['event_type' => 'purchase', 'transaction_id' => 'late-1',
            'amount' => 30, 'currency' => 'USD', 'occurred_at' => 1700000100];
        $body = ['export' => ['version' => 1, 'profiles' => [['customer_id' => $id, 'events' => [$sale]]]]];
        $batch = ['batch_id' => $api->previewReconciliation($body)['data']['batch_id']];
        $api->applyReconciliation($batch + $body);
        $api->applyReconciliation($batch);
        $retry = $sale + ['customer_id' => $id];
        $keys = [[], ['idempotency_key' => 'late-1'], ['idempotency_key' => 'delivery-late']];
        foreach ($keys as $key) {
            self::assertTrue($api->recordRevenue($retry + $key)['data']['duplicate']);
        }
        $items = [['sku' => 'sale-item', 'name' => 'Widget', 'quantity' => 1, 'unit_price' => 30.0]];
        $record = fn(string $tx): array => p202RecordConversion(self::$db, $this->log(5100),
            \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID, '', true, '30.0', $tx, [
                'customer_ref' => 'late-order', 'customer_ref_type' => 'custom',
            ], $items);
        $result = $record('late-1');
        $record('late-1');
        foreach ($keys as $key) {
            self::assertTrue($api->recordRevenue($retry + $key)['data']['duplicate']);
            self::assertTrue($api->recordRevenue($retry + $key + ['items' => $items])['data']['duplicate']);
            foreach ([['items' => []], ['items' => [['sku' => 'different'] + $items[0]]], ['amount' => 31]] as $change) {
                try {
                    $api->recordRevenue($change + $retry + $key);
                    self::fail('A changed replay should not be acknowledged.');
                } catch (\Api\V3\Exception\ValidationException $e) {
                    self::assertStringContainsString((string) array_key_first($change), implode(' ', $e->getFieldErrors()));
                }
            }
        }
        $totals = fn(): array => $this->row("SELECT order_count, total_revenue FROM 202_customers WHERE customer_id=$id");
        self::assertSame(1, (int) $totals()['order_count']);
        self::assertSame(30.0, (float) $totals()['total_revenue']);
        self::assertSame('matched', $api->previewReconciliation($body)['data']['rows'][0]['status']);
        $record('late-2');
        $body['export']['profiles'][0]['events'][0]['transaction_id'] = 'late-2';
        self::assertSame('matched', $api->previewReconciliation($body)['data']['rows'][0]['status']);
        self::assertSame(60.0, (float) $totals()['total_revenue']);
        $writer = new \Prosper202\Conversion\MysqlConversionRepository(self::$conn);
        $writer->softDelete((int) $result['conv_id'], 1);
        $writer->softDelete((int) $result['conv_id'], 1);
        self::assertSame(1, (int) $totals()['order_count']);
        self::assertSame(30.0, (float) $totals()['total_revenue']);
    }

    public function testReconciliationValidatesSignupBeforeHoldingAnUnmatchedProfile(): void
    {
        $api = new \Api\V3\Controllers\LtvController(self::$db, 1);
        $repo = new MysqlCustomerRepository(self::$conn);
        $id = $repo->resolveOrCreateByAlias(1, 'custom', 'valid', [], null, time());
        $body = ['export' => ['version' => 1, 'profiles' => [
            ['events' => []],
            ['customer_id' => $id, 'events' => [['event_type' => 'purchase', 'transaction_id' => 'p',
                'amount' => 30, 'currency' => 'USD', 'occurred_at' => 1700000100]]],
        ]]];
        self::assertSame('hold', $api->previewReconciliation($body)['data']['profiles'][0]['status']);
        foreach ([[], ['customer_ref' => 'unknown'], ['customer_id' => $id + 10]] as $identity) {
            $body['export']['profiles'][0] = $identity + ['events' => [], 'signup_at' => -1];
            try {
                $api->previewReconciliation($body);
                self::fail('An invalid signup date must invalidate the entire export.');
            } catch (\Api\V3\Exception\ValidationException $e) {
                self::assertSame([], $api->ledger($id, [])['data']['events']);
            }
        }
    }

    public static function importedRefunds(): iterable
    {
        yield 'API refund before imported purchase' => [true, 7.0, true, true];
        yield 'full API refund before imported purchase' => [true, 30.0, true, true];
        foreach ([true, false] as $before) {
            foreach ([30, 9.12345] as $amount) {
                yield ($before ? 'before' : 'after') . ' link ' . $amount => [$before, $amount, false];
                yield ($before ? 'before' : 'after') . ' API refund ' . $amount => [$before, $amount, true];
            }
        }
    }

    /** @dataProvider importedRefunds */
    public function testReconciliationVoidOnlySubtractsUnrefundedRevenue(bool $before, float $amount, bool $viaApi, bool $refundFirst = false): void
    {
        $this->insertClick(5100);
        $api = new \Api\V3\Controllers\LtvController(self::$db, 1);
        $repo = new MysqlCustomerRepository(self::$conn);
        $id = $repo->resolveOrCreateByAlias(1, 'custom', 'late-order', [], null, time());
        $sale = ['event_type' => 'purchase', 'transaction_id' => 'late-1',
            'amount' => 30, 'currency' => 'USD', 'occurred_at' => 1700000100];
        $refund = ['event_type' => 'refund', 'transaction_id' => 'ret-1', 'refund_of' => 'late-1',
            'amount' => $amount, 'currency' => 'USD', 'occurred_at' => 1700000101];
        $body = ['export' => ['version' => 1, 'profiles' => [['customer_id' => $id, 'events' => [$sale, $refund]]]]];
        $deliver = static function () use ($viaApi, $api, $refund, $id): void {
            if ($viaApi) {
                unset($refund['refund_of']);
                $api->recordRevenue($refund + ['customer_id' => $id, 'external_ref' => 'late-1',
                    'idempotency_key' => 'provider-delivery']);
            }
        };
        if ($refundFirst) {
            $deliver();
        }
        $batch = ['batch_id' => $api->previewReconciliation($body)['data']['batch_id']];
        $api->applyReconciliation($batch + $body + ['limit' => 1]);
        if ($before) {
            if (!$refundFirst) {
                $deliver();
            }
            $api->applyReconciliation($batch);
        }
        $writer = new \Prosper202\Conversion\MysqlConversionRepository(self::$conn);
        $method = \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID;
        $base = ['click_id' => 5100, 'transaction_id' => 'late-1',
            'customer_ref' => 'late-order', 'customer_ref_type' => 'custom'];
        $result = $writer->record(1, $base + ['payout' => '30'], $method);
        if (!$before) {
            $deliver();
        }
        $receipt = $api->applyReconciliation($batch)['data'];
        self::assertSame(['recorded', $viaApi ? 'matched' : 'recorded'], array_column($receipt['rows'], 'status'));
        $totals = fn(): array => $this->row("SELECT order_count, total_revenue, refunded_amount FROM 202_customers WHERE customer_id=$id");
        self::assertEqualsWithDelta(30 - $amount, (float) $totals()['total_revenue'], 0.000001);
        try {
            $writer->record(1, $base + ['reversal' => true, 'payout' => '-30'], $method);
            self::fail('A network replay must not refund the imported amount again.');
        } catch (\Prosper202\Conversion\Ledger\ReversalException $e) {
            self::assertSame(\Prosper202\Conversion\Ledger\ReversalException::CONFLICT, $e->kind);
        }
        $writer->softDelete($result['convId'], 1);
        $writer->softDelete($result['convId'], 1);
        self::assertSame(0.0, (float) $totals()['total_revenue']);
        self::assertSame(0, (int) $totals()['order_count']);
        self::assertSame($amount, (float) $totals()['refunded_amount']);
        self::assertSame(0.0, (float) $this->scalar("SELECT SUM(amount) FROM 202_revenue_events WHERE customer_id=$id"));
    }

    public function testReconciliationRejectsLateNegativeDeliveryUsingEitherImportedKey(): void
    {
        $this->insertClick(5100);
        $api = new \Api\V3\Controllers\LtvController(self::$db, 1);
        $repo = new MysqlCustomerRepository(self::$conn);
        $id = $repo->resolveOrCreateByAlias(1, 'custom', 'late-order', [], null, time());
        $sale = ['event_type' => 'purchase', 'transaction_id' => 'sale',
            'amount' => 42, 'currency' => 'USD', 'occurred_at' => 1700000100];
        $refund = ['event_type' => 'refund', 'transaction_id' => 'refund', 'refund_of' => 'sale',
            'amount' => 9, 'currency' => 'USD', 'occurred_at' => 1700000101];
        $body = ['export' => ['version' => 1, 'profiles' => [['customer_id' => $id, 'events' => [$sale, $refund]]]]];
        $batch = ['batch_id' => $api->previewReconciliation($body)['data']['batch_id']];
        $api->applyReconciliation($batch + $body + ['limit' => 1]);
        $api->applyReconciliation($batch);
        $writer = new \Prosper202\Conversion\MysqlConversionRepository(self::$conn);
        $method = \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID;
        $base = ['click_id' => 5100, 'payout' => '-9', 'customer_ref' => 'late-order', 'customer_ref_type' => 'custom'];
        foreach (['refund', 'sale'] as $tx) {
            try {
                $writer->record(1, $base + ['transaction_id' => $tx], $method);
                self::fail('A correction cannot reuse an imported payment or refund ID.');
            } catch (\Prosper202\Conversion\Ledger\LedgerIntegrityException $e) {
                self::assertSame(33.0, (float) $this->scalar("SELECT total_revenue FROM 202_customers WHERE customer_id=$id"));
                self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM 202_conversion_logs WHERE click_id=5100"));
            }
        }
        $writer->record(1, $base + ['transaction_id' => 'other'], $method);
        $writer->record(1, $base + ['transaction_id' => 'other'], $method);
        self::assertSame(24.0, (float) $this->scalar("SELECT total_revenue FROM 202_customers WHERE customer_id=$id"));
        self::assertSame(3, (int) $this->scalar("SELECT COUNT(*) FROM 202_revenue_events WHERE customer_id=$id"));
    }

    public function testReconciliationFirstPaymentIsSharedByResolvedCustomer(): void
    {
        $api = new \Api\V3\Controllers\LtvController(self::$db, 1);
        $repo = new MysqlCustomerRepository(self::$conn);
        $id = $repo->resolveOrCreateByAlias(1, 'custom', 'shared', [], null, time());
        $other = $repo->resolveOrCreateByAlias(1, 'custom', 'neighbor', [], null, time());
        $payment = static fn(string $tx, int $time): array => ['event_type' => 'purchase',
            'transaction_id' => $tx, 'amount' => 15, 'currency' => 'USD', 'occurred_at' => $time];
        $api->recordRevenue(['customer_id' => $other, 'idempotency_key' => 'prior'] + $payment('prior', 1700000000));
        $body = ['export' => ['version' => 1, 'profiles' => [
            ['customer_id' => $id, 'events' => [$payment('later', 1700000200)]],
            ['customer_ref' => 'shared', 'events' => [$payment('first', 1700000100)]],
            ['customer_id' => $id, 'events' => []],
            ['customer_id' => $other, 'events' => [$payment('neighbor-sale', 1700000300)]],
            ['customer_ref' => 'unknown', 'events' => [$payment('held', 1600000000)]],
        ]]];
        $check = static function (array $result): void {
            self::assertSame([1700000100, 1700000100, 1700000100, 1700000000],
                array_column($result['profiles'], 'first_payment_at'));
            self::assertSame('hold', $result['profiles'][4]['status']);
        };
        $preview = $api->previewReconciliation($body)['data'];
        $check($preview);
        $batch = ['batch_id' => $preview['batch_id']];
        $check($api->applyReconciliation($batch + $body + ['limit' => 1])['data']);
        $check($api->applyReconciliation($batch)['data']);
        $check($api->reconciliationReceipt($preview['batch_id'])['data']);
        $check($api->previewReconciliation($body)['data']);
    }

    public function testReconciliationHoldsDisputedRefundsInEitherOrder(): void
    {
        $api = new \Api\V3\Controllers\LtvController(self::$db, 1);
        $repo = new MysqlCustomerRepository(self::$conn);
        $id = $repo->resolveOrCreateByAlias(1, 'custom', 'split-return', [], null, time());
        $api->recordRevenue(['customer_id' => $id, 'transaction_id' => 'prior', 'idempotency_key' => 'payment',
            'event_type' => 'purchase', 'amount' => 10, 'currency' => 'USD', 'occurred_at' => 1700000100]);
        $refund = ['transaction_id' => 'return', 'refund_of' => 'prior', 'event_type' => 'refund',
            'amount' => 6, 'currency' => 'USD', 'occurred_at' => 1700000200];
        $dispute = ['transaction_id' => 'prior', 'refund_of' => 'another'] + $refund;
        $export = static fn(array $events): array =>
            ['export' => ['version' => 1, 'profiles' => [['customer_id' => $id, 'events' => $events]]]];
        foreach ([[$dispute, $refund], [$refund, $dispute]] as $events) {
            $body = $export($events);
            $preview = $api->previewReconciliation($body)['data'];
            $receipt = $api->applyReconciliation(['batch_id' => $preview['batch_id']] + $body)['data'];
            foreach ([$preview, $receipt] as $result) {
                $status = array_column($result['rows'], 'status', 'transaction_id');
                self::assertSame('conflict', $status['prior']);
                self::assertSame('hold', $status['return']);
            }
            self::assertSame(10.0, (float) $this->scalar("SELECT total_revenue FROM 202_customers WHERE customer_id=$id"));
        }
        $valid = $export([$refund]);
        $api->applyReconciliation(['batch_id' => $api->previewReconciliation($valid)['data']['batch_id']] + $valid);
        self::assertSame(4.0, (float) $this->scalar("SELECT total_revenue FROM 202_customers WHERE customer_id=$id"));
    }

    public function testShopifyRefundAfterReconciliation(): void
    {
        $this->insertClick(5100);
        $api = new \Api\V3\Controllers\LtvController(self::$db, 1);
        $writer = new \Prosper202\Conversion\MysqlConversionRepository(self::$conn);
        $method = \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID;
        $sale = ['source' => 'shopify', 'transaction_id' => 'order71', 'click_id' => 5100,
            'customer_ref' => 'shop-buyer', 'customer_ref_type' => 'custom'];
        $writer->record(1, $sale + ['payout' => '40', 'conv_time' => 1700000100], $method);
        $id = (int) $this->scalar("SELECT customer_id FROM 202_customers WHERE primary_ref='shop-buyer'");
        $refund = ['event_type' => 'refund', 'transaction_id' => 'return71', 'refund_of' => 'order71',
            'amount' => 40, 'currency' => 'USD', 'occurred_at' => time()];
        $body = ['export' => ['version' => 1, 'profiles' => [['customer_id' => $id, 'events' => [$refund]]]]];
        $batch = ['batch_id' => $api->previewReconciliation($body)['data']['batch_id']];
        self::assertSame('recorded', $api->applyReconciliation($batch + $body)['data']['rows'][0]['status']);
        $total = fn(): float => (float) $this->scalar("SELECT total_revenue FROM 202_customers WHERE customer_id=$id");
        self::assertSame(0.0, $total());
        try {
            $writer->record(1, $sale + ['reversal' => true, 'payout' => '-40', 'reversal_ref' => 'r71'], $method);
            self::assertSame(0.0, $total());
            self::fail('Shopify must flag a refund already imported against this purchase.');
        } catch (\Prosper202\Conversion\Ledger\ReversalException $e) {
            self::assertSame(\Prosper202\Conversion\Ledger\ReversalException::CONFLICT, $e->kind);
        }
        self::assertSame(0.0, $total());
        self::assertSame(2, (int) $this->scalar("SELECT COUNT(*) FROM 202_revenue_events WHERE customer_id=$id"));

        // A different purchase still accepts partial refunds and deduplicates retries.
        $this->insertClick(5101);
        $other = ['click_id' => 5101, 'transaction_id' => 'order72'] + $sale;
        $writer->record(1, $other + ['payout' => '40'], $method);
        $partial = $other + ['reversal' => true, 'payout' => '-10', 'reversal_ref' => 'r72'];
        $writer->record(1, $partial, $method);
        self::assertTrue($writer->record(1, $partial, $method)['duplicate']);
        self::assertSame(30.0, $total());
        $writer->record(1, ['reversal_ref' => 'r73'] + $partial, $method);
        self::assertSame(20.0, $total());
    }

    public static function duplicateReferenceVoidOrders(): iterable
    {
        yield 'original first' => [false, 'order71'];
        yield 'later first' => [true, 'order71'];
        yield 'distinct receipt' => [true, 'order72'];
    }

    /** @dataProvider duplicateReferenceVoidOrders */
    public function testReconciliationVoidKeepsTheRefundOnTheOriginalSale(bool $laterFirst, string $second): void
    {
        $this->insertClick(5100);
        $this->insertClick(5101);
        $api = new \Api\V3\Controllers\LtvController(self::$db, 1);
        $writer = new \Prosper202\Conversion\MysqlConversionRepository(self::$conn);
        $method = \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID;
        $sale = ['payout' => '50', 'customer_ref' => 'repeat-buyer', 'customer_ref_type' => 'custom',
            'conv_time' => 1700000100];
        $original = $writer->record(1, $sale + ['click_id' => 5100, 'transaction_id' => 'order71'], $method);
        $id = (int) $this->scalar("SELECT customer_id FROM 202_customers WHERE primary_ref='repeat-buyer'");
        $refund = ['event_type' => 'refund', 'transaction_id' => 'ret71', 'refund_of' => 'order71',
            'amount' => 15, 'currency' => 'USD', 'occurred_at' => time()];
        $body = ['export' => ['version' => 1, 'profiles' => [['customer_id' => $id, 'events' => [$refund]]]]];
        $result = $api->applyReconciliation(['batch_id' => $api->previewReconciliation($body)['data']['batch_id']] + $body);
        self::assertSame('recorded', $result['data']['rows'][0]['status']);
        $later = $writer->record(1, $sale + ['click_id' => 5101, 'transaction_id' => $second], $method);
        $total = fn(): float => (float) $this->scalar("SELECT total_revenue FROM 202_customers WHERE customer_id=$id");
        self::assertSame(85.0, $total());
        $writer->softDelete(($laterFirst ? $later : $original)['convId'], 1);
        self::assertSame($laterFirst ? 35.0 : 50.0, $total());
        $writer->softDelete(($laterFirst ? $original : $later)['convId'], 1);
        self::assertSame(0.0, $total());
        self::assertSame(0, (int) $this->scalar("SELECT order_count FROM 202_customers WHERE customer_id=$id"));
        self::assertSame(0.0, (float) $this->scalar("SELECT SUM(amount) FROM 202_revenue_events WHERE customer_id=$id"));
    }

    public function testReconciliationVoidHoldsAnAmbiguousApiDebit(): void
    {
        $writer = new \Prosper202\Conversion\MysqlConversionRepository(self::$conn);
        $ids = [];
        foreach ([5100, 5101] as $click) {
            $this->insertClick($click);
            $ids[] = $writer->record(1, ['click_id' => $click, 'payout' => '50', 'transaction_id' => 'same',
                'customer_ref' => 'shared-order', 'customer_ref_type' => 'custom'],
                \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID)['convId'];
        }
        $id = (int) $this->scalar("SELECT customer_id FROM 202_customers WHERE primary_ref='shared-order'");
        $api = new \Api\V3\Controllers\LtvController(self::$db, 1);
        $api->recordRevenue(['customer_id' => $id, 'external_ref' => 'same', 'transaction_id' => 'dispute',
            'event_type' => 'chargeback', 'amount' => 15, 'currency' => 'USD', 'occurred_at' => time()]);
        foreach ($ids as $convId) {
            try {
                $writer->softDelete($convId, 1);
                self::fail('The debit could belong to either payment.');
            } catch (\Prosper202\Conversion\Ledger\LedgerIntegrityException $e) {
                self::assertStringContainsString('Several payments', $e->getMessage());
            }
            self::assertSame(0, (int) $this->scalar("SELECT deleted FROM 202_conversion_logs WHERE conv_id=$convId"));
            self::assertSame(85.0, (float) $this->scalar("SELECT total_revenue FROM 202_customers WHERE customer_id=$id"));
            self::assertSame(2, (int) $this->scalar("SELECT order_count FROM 202_customers WHERE customer_id=$id"));
        }
    }

    public function testReconciliationVoidAccountsForAllLinkedDebits(): void
    {
        $this->insertClick(5100);
        $api = new \Api\V3\Controllers\LtvController(self::$db, 1);
        $repo = new MysqlCustomerRepository(self::$conn);
        $id = $repo->resolveOrCreateByAlias(1, 'custom', 'disputed', [], null, time());
        $sale = ['event_type' => 'purchase', 'transaction_id' => 'sale',
            'amount' => 80, 'currency' => 'USD', 'occurred_at' => 1700000100];
        $refund = ['event_type' => 'refund', 'transaction_id' => 'return', 'refund_of' => 'sale',
            'amount' => 10, 'currency' => 'USD', 'occurred_at' => 1700000200];
        $body = ['export' => ['version' => 1, 'profiles' => [['customer_id' => $id, 'events' => [$sale, $refund]]]]];
        $api->applyReconciliation(['batch_id' => $api->previewReconciliation($body)['data']['batch_id']] + $body);
        foreach ([['chargeback', 'sale', 20], ['adjustment', 'sale', -5], ['refund', 'Sale', 2]] as [$kind, $ref, $amount]) {
            $api->recordRevenue(['customer_id' => $id, 'external_ref' => $ref, 'transaction_id' => 'api-' . $kind,
                'event_type' => $kind, 'amount' => $amount, 'currency' => 'USD', 'occurred_at' => 1700000300]);
        }
        $writer = new \Prosper202\Conversion\MysqlConversionRepository(self::$conn);
        $result = $writer->record(1, ['click_id' => 5100, 'transaction_id' => 'sale', 'payout' => '80',
            'customer_ref' => 'disputed', 'customer_ref_type' => 'custom'], \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID);
        $writer->softDelete($result['convId'], 1);
        $writer->softDelete($result['convId'], 1);
        // Only the unrelated, case-distinct refund remains in the total.
        self::assertSame(-2.0, (float) $this->scalar("SELECT total_revenue FROM 202_customers WHERE customer_id=$id"));
        self::assertSame(-2.0, (float) $this->scalar("SELECT SUM(amount) FROM 202_revenue_events WHERE customer_id=$id"));
        self::assertSame(0, (int) $this->scalar("SELECT order_count FROM 202_customers WHERE customer_id=$id"));
    }

    public static function refundOriginCases(): iterable
    {
        yield 'unrelated subscription' => [true, 'R9', 'missing_refund'];
        yield 'same subscription receipt' => [true, 'R8', 'hold'];
        yield 'existing purchase debit' => [false, 'R9', 'hold'];
        yield 'same purchase receipt' => [false, 'R8', 'matched'];
    }

    /** @dataProvider refundOriginCases */
    public function testReconciliationSeparatesSubscriptionAndPurchaseRefunds(bool $subscription, string $tx, string $want): void
    {
        $repo = new MysqlCustomerRepository(self::$conn);
        $api = new \Api\V3\Controllers\LtvController(self::$db, 1);
        $id = $repo->resolveOrCreateByAlias(1, 'custom', 'buyer-789', [], null, time());
        $api->recordRevenue(['customer_id' => $id, 'transaction_id' => '789', 'event_type' => 'purchase',
            'amount' => 40, 'currency' => 'USD', 'occurred_at' => 1700000100]);
        $refund = ['event_type' => 'refund', 'transaction_id' => 'R8', 'amount' => 35,
            'currency' => 'USD', 'occurred_at' => 1700000200];
        if ($subscription) {
            $subs = new \Prosper202\Ltv\MysqlSubscriptionRepository(self::$conn, $repo);
            $subs->upsert(1, ['external_sub_id' => '789', 'amount' => 35.0, 'status' => 'active', 'customer_id' => $id]);
            self::assertTrue($subs->recordEvent(1, '789', 'refund', $refund)['inserted']);
        } else {
            $api->recordRevenue($refund + ['customer_id' => $id, 'external_ref' => '789']);
        }
        $event = ['transaction_id' => $tx, 'refund_of' => '789'] + $refund;
        $body = ['export' => ['version' => 1, 'profiles' => [['customer_id' => $id, 'events' => [$event]]]]];
        $preview = $api->previewReconciliation($body)['data'];
        self::assertSame($want, $preview['rows'][0]['status']);
        $applied = $api->applyReconciliation(['batch_id' => $preview['batch_id']] + $body)['data'];
        self::assertSame($want === 'missing_refund' ? 'recorded' : $want, $applied['rows'][0]['status']);
        self::assertSame($want === 'missing_refund' ? -30.0 : 5.0,
            (float) $this->scalar("SELECT total_revenue FROM 202_customers WHERE customer_id=$id"));
    }

    public static function delayedDeliveryKeys(): iterable
    {
        yield 'ordinary key before preview' => ['inv77', false];
        yield 'long key before preview' => [str_repeat('Q', 191), false];
        yield 'ordinary key before resume' => ['inv77', true];
        yield 'long key before resume' => [str_repeat('Q', 191), true];
    }

    /** @dataProvider delayedDeliveryKeys */
    public function testDelayedSubscriptionKeyPreventsDoubleBooking(string $key, bool $resume): void
    {
        $repo = new MysqlCustomerRepository(self::$conn);
        $api = new \Api\V3\Controllers\LtvController(self::$db, 1);
        $id = $repo->resolveOrCreateByAlias(1, 'custom', 'late-renewal', [], null, time());
        $subs = new \Prosper202\Ltv\MysqlSubscriptionRepository(self::$conn, $repo);
        $subs->upsert(1, ['external_sub_id' => 'annual', 'amount' => 17.0, 'status' => 'active', 'customer_id' => $id]);
        $renewal = ['event_type' => 'renewal', 'amount' => 17, 'currency' => 'USD',
            'transaction_id' => $key, 'occurred_at' => time() - 60];
        $events = $resume ? [['transaction_id' => 'prior', 'amount' => 3, 'occurred_at' => time() - 120] + $renewal] : [];
        $events[] = $renewal;
        $body = ['export' => ['version' => 1, 'profiles' => [['customer_id' => $id, 'events' => $events]]]];
        if ($resume) {
            $batch = ['batch_id' => $api->previewReconciliation($body)['data']['batch_id']];
            $api->applyReconciliation($batch + $body + ['limit' => 1]);
        }
        self::assertTrue($subs->recordEvent(1, 'annual', 'renewal', ['idempotency_key' => $key])['inserted']);
        if (!$resume) {
            $preview = $api->previewReconciliation($body)['data'];
            self::assertSame('hold', $preview['rows'][0]['status']);
            $batch = ['batch_id' => $preview['batch_id']];
        }
        $receipt = $api->applyReconciliation($batch + $body)['data'];
        self::assertSame('hold', $receipt['rows'][(int) $resume]['status']);
        self::assertSame($resume ? 20.0 : 17.0, (float) $this->scalar("SELECT total_revenue FROM 202_customers WHERE customer_id=$id"));
        self::assertSame($resume ? 2 : 1, (int) $this->scalar("SELECT order_count FROM 202_customers WHERE customer_id=$id"));
    }

    public static function unrelatedImportOrder(): iterable
    {
        yield 'import before first delivery' => [true, true];
        yield 'import between delivery and retry' => [false, true];
        yield 'import before key-only delivery' => [true, false];
        yield 'import between key-only delivery and retry' => [false, false];
    }

    /** @dataProvider unrelatedImportOrder */
    public function testReconciliationUnrelatedImportPreservesSubscriptionDelivery(bool $importFirst, bool $withTransaction): void
    {
        $repo = new MysqlCustomerRepository(self::$conn);
        $api = new \Api\V3\Controllers\LtvController(self::$db, 1);
        $a = $repo->resolveOrCreateByAlias(1, 'custom', 'a', [], null, time());
        $b = $repo->resolveOrCreateByAlias(1, 'custom', 'b', [], null, time());
        $subs = new \Prosper202\Ltv\MysqlSubscriptionRepository(self::$conn, $repo);
        $subs->upsert(1, ['external_sub_id' => 'subA', 'amount' => 17.0, 'status' => 'active', 'customer_id' => $a]);
        $delivery = ['transaction_id' => 'renew-A', 'idempotency_key' => '42', 'amount' => 17, 'currency' => 'USD'];
        if (!$withTransaction) {
            unset($delivery['transaction_id']);
        }
        $body = ['export' => ['version' => 1, 'profiles' => [['customer_id' => $b, 'events' => [[
            'event_type' => 'purchase', 'transaction_id' => '42', 'amount' => 8,
            'currency' => 'USD', 'occurred_at' => 1700000100,
        ]]]]]];
        $import = static function () use ($api, $body): void {
            $receipt = $api->applyReconciliation(['batch_id' => $api->previewReconciliation($body)['data']['batch_id']] + $body);
            self::assertSame('recorded', $receipt['data']['rows'][0]['status']);
        };
        if ($importFirst) {
            $import();
        }
        $first = $subs->recordEvent(1, 'subA', 'renewal', $delivery);
        $period = $this->scalar("SELECT current_period_end FROM 202_subscriptions WHERE external_sub_id='subA'");
        self::assertTrue($first['inserted']);
        if (!$importFirst) {
            $import();
        }
        self::assertSame(8.0, (float) $this->scalar("SELECT total_revenue FROM 202_customers WHERE customer_id=$b"));
        $again = $subs->recordEvent(1, 'subA', 'renewal', $delivery);
        self::assertFalse($again['inserted']);
        self::assertSame($first['eventId'], $again['eventId']);
        self::assertSame($period, $this->scalar("SELECT current_period_end FROM 202_subscriptions WHERE external_sub_id='subA'"));
        self::assertSame(17.0, (float) $this->scalar("SELECT total_revenue FROM 202_customers WHERE customer_id=$a"));
    }

    public function testReconciliationConflictsAndRefusesChangedApprovals(): void
    {
        $repo = new MysqlCustomerRepository(self::$conn);
        $api = new \Api\V3\Controllers\LtvController(self::$db, 1);
        $id = $repo->resolveOrCreateByAlias(1, 'custom', 'review', [], null, time());
        $event = ['event_type' => 'purchase', 'transaction_id' => 'paid-1',
            'amount' => 10, 'currency' => 'USD', 'occurred_at' => 1700000000];
        $refund = ['event_type' => 'refund', 'refund_of' => 'paid-1', 'amount' => 6,
            'transaction_id' => 'return-1', 'occurred_at' => 1700000001] + $event;
        $input = static fn(array $events) => ['export' => ['version' => 1, 'profiles' => [[
            'customer_id' => $id, 'customer_ref' => 'review', 'events' => $events,
        ]]]];
        $body = $input([$event, $refund, ['transaction_id' => 'return-2'] + $refund]);
        $plan = $api->previewReconciliation($body)['data'];
        self::assertSame(['missing_payment', 'missing_refund', 'hold'], array_column($plan['rows'], 'status'));
        $batch = ['batch_id' => $plan['batch_id']];
        try {
            $api->applyReconciliation($batch + $input([$event]));
            self::fail('Changed batch accepted');
        } catch (\Api\V3\Exception\ConflictException) {
            self::assertSame([], $api->ledger($id, [])['data']['events']);
        }
        $api->applyReconciliation($batch + $body + ['limit' => 1]);
        $change = ['amount' => '11'] + $event;
        $test = $api->previewReconciliation($input([$change, $refund]))['data'];
        self::assertSame(['conflict', 'hold'], array_column($test['rows'], 'status'));
        $test = $api->previewReconciliation($input([$event, $event]))['data'];
        self::assertSame(['conflict', 'conflict'], array_column($test['rows'], 'status'));
        self::$db->query("DELETE FROM 202_customer_aliases WHERE customer_id=$id");
        $result = $api->applyReconciliation($batch)['data'];
        self::assertSame('hold', $result['rows'][1]['status']);
        self::assertCount(1, $api->ledger($id, [])['data']['events']);
    }
}
