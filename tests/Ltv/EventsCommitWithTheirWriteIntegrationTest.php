<?php

declare(strict_types=1);

namespace Tests\Ltv;

use Api\V3\Controllers\LtvController;
use PHPUnit\Framework\TestCase;
use Prosper202\Conversion\Ledger\MatchMethod;
use Prosper202\Conversion\MysqlConversionRepository;
use Prosper202\Database\Connection;
use Prosper202\Ltv\MysqlEngagementRepository;
use Prosper202\Ltv\MysqlWebhookRepository;
use Tests\Extension\ExtensionApiRecord;
use Tests\Report\ScratchReportDatabase;

/**
 * An event is queued in the transaction of the write it is about: a process
 * that dies between the two loses neither alone. Shown by an insert into the
 * queue that ends the transaction, as a deadlock does: the write is gone too.
 * Every other failure to queue is the event's own, and the write stands; a
 * wait for a lock that ran out is one, since it undoes its statement only.
 *
 * @group integration
 */
final class EventsCommitWithTheirWriteIntegrationTest extends TestCase
{
    use ScratchReportDatabase;

    private const USER = 990805;
    private const CLICK = 99080501;

    private string $log = '';
    private string $logBefore = '';

    public static function setUpBeforeClass(): void
    {
        self::connectScratch();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::clear();
            self::q('DELETE FROM 202_users WHERE user_id = ' . self::USER);
            self::$db->close();
            self::$db = null;
        }
    }

    protected function setUp(): void
    {
        self::requireScratch();
        self::clear();
        self::q('DELETE FROM 202_users WHERE user_id = ' . self::USER);
        self::user(self::USER);
        self::row('202_ltv_webhooks', ['user_id' => self::USER, 'webhook_url' => 'https://hooks.example/p202',
            'webhook_secret' => 'whsec_a', 'subscribed_events' => '', 'status' => 'active', 'created_at' => 1, 'updated_at' => 1]);
        self::q('DELETE FROM 202_users_pref WHERE user_id = ' . self::USER);
        self::row('202_users_pref', ['user_id' => self::USER,
            'lpo_bridge_config' => '{"webhook_id":3,"config":{"enabled_events":["*"]}}']);
        self::row('202_clicks', ['click_id' => self::CLICK, 'user_id' => self::USER, 'aff_campaign_id' => 1,
            'landing_page_id' => 0, 'ppc_account_id' => 0, 'click_cpc' => '0', 'click_payout' => '5', 'click_lead' => 0,
            'click_filtered' => 0, 'click_bot' => 0, 'click_alp' => 0, 'click_time' => time() - 60]);
        $this->log = (string) tempnam(sys_get_temp_dir(), 'p202-events-log');
        $this->logBefore = (string) ini_get('error_log');
        ini_set('error_log', $this->log);
    }

    protected function tearDown(): void
    {
        if ($this->log !== '') {
            ini_set('error_log', $this->logBefore);
            unlink($this->log);
        }
        if (self::$db !== null) {
            self::q('DROP TRIGGER IF EXISTS p202_test_refuse_delivery');
        }
    }

    private static function clear(): void
    {
        self::q('DROP TRIGGER IF EXISTS p202_test_refuse_delivery');
        foreach (['202_ltv_webhooks', '202_outbox', '202_customers', '202_customer_aliases', '202_subscriptions', '202_revenue_events',
            '202_engagement_events', '202_clicks', '202_conversion_logs', '202_users_pref'] as $table) {
            self::q("DELETE FROM $table WHERE user_id = " . self::USER);
        }
    }

    /** @dataProvider writes */
    public function testAnEventAndItsWriteCommitTogether(string $write, string $event, string $table): void
    {
        $this->prepare($write);
        $before = self::rows($table);
        self::q("CREATE TRIGGER p202_test_refuse_delivery BEFORE INSERT ON 202_outbox FOR EACH ROW
            SIGNAL SQLSTATE '40001' SET MYSQL_ERRNO = 1213, MESSAGE_TEXT = 'Deadlock found by the test'");
        $failed = null;
        try {
            $this->write($write);
        } catch (\Throwable $e) {
            $failed = $e;
        }
        self::assertNotNull($failed, 'a lost transaction is not answered as a write');
        self::assertSame($before, self::rows($table), 'the write went with its event');
        self::assertSame([], self::queued());

        self::q('DROP TRIGGER p202_test_refuse_delivery');
        $this->write($write);
        self::assertNotSame($before, self::rows($table));
        self::assertSame([$event], self::queued(), 'once, however often it was tried');
    }

    /** @dataProvider writes */
    public function testAnEventThatCannotBeQueuedLeavesItsWrite(string $write, string $event, string $table): void
    {
        $this->prepare($write);
        $before = self::rows($table);
        self::q("CREATE TRIGGER p202_test_refuse_delivery BEFORE INSERT ON 202_outbox FOR EACH ROW
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'delivery refused by the test'");
        $this->write($write);

        self::assertNotSame($before, self::rows($table));
        self::assertSame([], self::queued());
        self::assertStringContainsString($event . ' was not queued', (string) file_get_contents($this->log));
    }

    /** Another session holds the queue where this account's events go: the sale is kept without its event. */
    public function testASaleOutlivesALockWaitOnTheQueue(): void
    {
        $db = self::requireScratch();
        self::assertSame('0', $db->query('SELECT @@innodb_rollback_on_timeout')->fetch_row()[0], 'the default this rests on');
        $other = self::session();
        $other->query('BEGIN');
        $other->query('SELECT delivery_id FROM 202_outbox WHERE user_id = ' . self::USER . ' FOR UPDATE');
        self::q('SET SESSION innodb_lock_wait_timeout = 1');
        try {
            $this->write('conversion');
        } finally {
            self::q('SET SESSION innodb_lock_wait_timeout = DEFAULT');
            $other->query('ROLLBACK');
            $other->close();
        }

        self::assertCount(1, self::rows('202_conversion_logs'));
        self::assertSame('1', self::rows('202_clicks')[0]['click_lead'], 'and the rest of its transaction');
        self::assertSame([], self::queued());
        self::assertMatchesRegularExpression('/conversion\.recorded was not queued: .*Lock wait timeout/', (string) file_get_contents($this->log));
    }

    /** With innodb_rollback_on_timeout the server ends the transaction: the write is not answered as kept. */
    public function testALockWaitThatTookTheTransactionIsPassedOn(): void
    {
        $db = self::requireScratch();
        $conn = new Connection($db);
        $before = self::rows('202_users_pref');
        $passed = null;
        try {
            $conn->transaction(function () use ($conn, $db): void {
                self::q("UPDATE 202_users_pref SET lpo_bridge_config = '' WHERE user_id = " . self::USER);
                (new MysqlWebhookRepository($conn))->beside('customer.updated', static function () use ($db): void {
                    $db->query('ROLLBACK');
                    throw new \mysqli_sql_exception('Lock wait timeout exceeded; try restarting transaction', 1205);
                });
                // With no transaction left this would commit by itself.
                self::q("UPDATE 202_users_pref SET lpo_bridge_config = 'after' WHERE user_id = " . self::USER);
            });
        } catch (\Throwable $e) {
            $passed = $e;
        }

        self::assertNotNull($passed, 'the write is gone, so it is not answered as made');
        self::assertSame($before, self::rows('202_users_pref'), 'and nothing is written after it was lost');
    }

    private static function session(): \mysqli
    {
        return new \mysqli((string) getenv('P202_TEST_DB_HOST'), (string) getenv('P202_TEST_DB_USER'), (string) getenv('P202_TEST_DB_PASS'),
            (string) getenv('P202_TEST_DB_NAME'), (int) (getenv('P202_TEST_DB_PORT') ?: 3306));
    }

    /** @return array<string, array{string, string, string}> */
    public static function writes(): array
    {
        return [
            'a customer' => ['customer', 'customer.updated', '202_customers'],
            'a customer update' => ['patch', 'customer.updated', '202_customers'],
            'a merge' => ['merge', 'customer.updated', '202_customers'],
            'an erasure' => ['erase', 'customer.updated', '202_customers'],
            'revenue' => ['revenue', 'revenue.recorded', '202_revenue_events'],
            'a subscription' => ['subscription', 'subscription.changed', '202_subscriptions'],
            'a cancellation' => ['cancel', 'subscription.changed', '202_subscriptions'],
            'a conversion' => ['conversion', 'conversion.recorded', '202_conversion_logs'],
            'an engagement event' => ['engagement', 'engagement.recorded', '202_engagement_events'],
        ];
    }

    private function prepare(string $write): void
    {
        $api = $this->api();
        if ($write !== 'customer' && $write !== 'conversion') {
            $api->upsertCustomer(['customer_ref' => 'one', 'first_name' => 'One']);
            $api->upsertCustomer(['customer_ref' => 'two', 'first_name' => 'Two']);
        }
        if ($write === 'cancel') {
            $api->upsertSubscription(['external_sub_id' => 'sub-1', 'amount' => 10, 'customer_id' => self::customer('One')]);
        }
        self::q('DELETE FROM 202_outbox WHERE user_id = ' . self::USER);
    }

    private function write(string $write): void
    {
        $api = $this->api();
        $conn = new Connection(self::requireScratch());
        match ($write) {
            'customer' => $api->upsertCustomer(['customer_ref' => 'three', 'first_name' => 'Three']),
            'patch' => $api->patchCustomer(self::customer('One'), ['last_name' => 'Changed']),
            'merge' => $api->mergeCustomer(self::customer('One'), ['source_customer_id' => self::customer('Two')]),
            'erase' => $api->deleteCustomer(self::customer('One')),
            'revenue' => $api->recordRevenue(['customer_ref' => 'one', 'event_type' => 'purchase', 'amount' => 5]),
            'subscription' => $api->upsertSubscription(['external_sub_id' => 'sub-1', 'amount' => 10, 'customer_ref' => 'one']),
            'cancel' => $api->subscriptionEvent('sub-1', ['event_type' => 'cancel']),
            'conversion' => (new MysqlConversionRepository($conn))->record(self::USER, ['click_id' => self::CLICK,
                'payout' => '19.90', 'transaction_id' => 'ORD-1', 'source' => 'api'], MatchMethod::CLICK_ID),
            'engagement' => (new MysqlEngagementRepository($conn))->recordEvent(self::USER, self::customer('One'), 'pricing_viewed'),
            default => throw new \LogicException($write),
        };
    }

    private function api(): LtvController
    {
        return new LtvController(self::requireScratch(), self::USER);
    }

    private static function customer(string $name): int
    {
        return (int) self::requireScratch()->query('SELECT customer_id FROM 202_customers WHERE user_id = ' . self::USER
            . ' AND first_name = ' . self::str($name))->fetch_row()[0];
    }

    /** @return list<array<string, string|null>> */
    private static function rows(string $table): array
    {
        return self::requireScratch()->query("SELECT * FROM $table WHERE user_id = " . self::USER . ' ORDER BY 1')->fetch_all(MYSQLI_ASSOC);
    }

    /** @return list<string> */
    private static function queued(): array
    {
        $rows = self::requireScratch()->query('SELECT event_name, payload FROM 202_outbox WHERE user_id = ' . self::USER
            . ' ORDER BY delivery_id')->fetch_all(MYSQLI_ASSOC);
        foreach ($rows as $row) {
            ExtensionApiRecord::assertEvent((string) $row['event_name'], (string) $row['payload']);
        }

        return array_column($rows, 'event_name');
    }
}
