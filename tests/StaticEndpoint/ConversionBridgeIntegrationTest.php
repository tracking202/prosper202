<?php

declare(strict_types=1);

namespace Tests\StaticEndpoint;

use PHPUnit\Framework\TestCase;
use Prosper202\Bridge\EventBridge;
use Prosper202\Database\Connection;
use Prosper202\Database\SchemaInstaller;
use Prosper202\Identity\ConsentRefusal;
use Prosper202\Ltv\MysqlWebhookRepository;
use Prosper202\Ltv\WebhookDispatcher;

/**
 * End-to-end verification of the conversion.recorded bridge emit (E.3)
 * against a REAL MySQL/MariaDB database: the emit rides
 * p202RecordConversion()'s post-commit block, so replay idempotency and the
 * subscribe-all ('') wildcard matching can only be proven with the actual
 * transactional writer and delivery queue.
 *
 * Skips automatically unless a test database is configured via env:
 *   P202_TEST_DB_HOST, P202_TEST_DB_PORT, P202_TEST_DB_USER,
 *   P202_TEST_DB_PASS, P202_TEST_DB_NAME
 *
 * @group integration
 */
final class ConversionBridgeIntegrationTest extends TestCase
{
    private const INSTALL_HASH = 'ih-bridge-test';
    private const BY_ID = \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID;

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
            '202_aff_campaigns', '202_conversion_logs', '202_clicks', '202_clicks_spy', '202_clicks_tracking',
            '202_customers', '202_revenue_events', '202_revenue_line_items',
            '202_ltv_webhooks', '202_outbox', '202_ltv_webhook_deliveries', '202_users',
            '202_users_pref', '202_click_consent_refusals',
        ] as $table) {
            self::$db->query('TRUNCATE TABLE ' . $table);
        }
        self::$db->query("INSERT INTO 202_users SET user_id=1, user_name='bridge-test', user_pass='x', install_hash='" . self::INSTALL_HASH . "'");
    }

    private function insertClick(int $clickId, float $payout = 10.0): void
    {
        $db = self::$db;
        $db->query("INSERT INTO 202_clicks SET click_id=$clickId, user_id=1, aff_campaign_id=7, click_payout=$payout, click_cpc=0, click_lead=0, click_time=1700000000");
        $db->query("INSERT INTO 202_clicks_spy SET click_id=$clickId, user_id=1, aff_campaign_id=7, click_payout=$payout, click_cpc=0, click_lead=0, click_time=1700000000");
    }

    /** @return array<string, mixed> */
    private function log(int $clickId): array
    {
        return [
            'click_id' => $clickId, 'campaign_id' => '7', 'user_id' => '1',
            'click_time' => 1700000000, 'conv_time' => 1700000100,
            'time_difference' => '0 days, 0 hours, 1 min and 40 sec',
            'ip' => '203.0.113.9', 'pixel_type' => 3,
            'user_agent' => 'BridgeIntegrationTest/1.0', 'click_payout' => '10.0',
            'once_per_click' => false,
        ];
    }

    /** @return list<array<string, mixed>> */
    private function deliveries(): array
    {
        $rows = [];
        $res = self::$db->query('SELECT *, endpoint_id AS webhook_id FROM 202_outbox ORDER BY delivery_id ASC');
        if ($res instanceof \mysqli_result) {
            while ($row = $res->fetch_assoc()) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    private function subscribeWildcard(int $userId = 1): int
    {
        $created = (new MysqlWebhookRepository(self::$conn))
            ->create($userId, 'https://8.8.8.8/v1/hooks/p202?site=pk_live_test', ['*']);

        return $created['webhookId'];
    }

    public function testNewConversionQueuesExactlyOneVersionedEnvelopeDelivery(): void
    {
        $webhookId = $this->subscribeWildcard();

        // create(['*']) must have stored the '' subscribe-all sentinel.
        $hook = self::$db->query('SELECT subscribed_events FROM 202_ltv_webhooks WHERE webhook_id=' . $webhookId)->fetch_assoc();
        self::assertSame('', $hook['subscribed_events']);

        $this->insertClick(9000);
        $result = p202RecordConversion(self::$db, $this->log(9000), \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID, '', true, '10.0', 'TX-1');
        self::assertFalse($result['duplicate']);

        $deliveries = $this->deliveries();
        self::assertCount(1, $deliveries, 'exactly one delivery row per new conversion');
        self::assertSame('conversion.recorded', $deliveries[0]['event_name']);
        self::assertSame($webhookId, (int) $deliveries[0]['webhook_id']);
        self::assertSame(1, (int) $deliveries[0]['user_id']);
        self::assertSame('pending', $deliveries[0]['status']);

        $body = (string) $deliveries[0]['payload'];
        $wire = json_decode($body, true);
        self::assertSame('conversion.recorded', $wire['event'], 'wire body keeps the dispatcher contract {event, occurred_at, data}');
        self::assertIsInt($wire['occurred_at']);

        $envelope = $wire['data'];
        self::assertSame(EventBridge::BRIDGE_VERSION, $envelope['bridge_version']);
        self::assertSame(self::INSTALL_HASH, $envelope['install']['install_hash']);
        self::assertSame(1, $envelope['install']['user_id']);
        self::assertIsString($envelope['install']['p202_version']);
        self::assertStringContainsString('"ext":{}', $body, 'ext must be a JSON object even when empty');

        $payload = $envelope['payload'];
        self::assertSame('9000:TX-1', $payload['idempotency_key']);
        self::assertSame(9000, $payload['click_id']);
        self::assertSame('TX-1', $payload['transaction_id']);
        self::assertSame((int) $result['conv_id'], $payload['conv_id']);
        self::assertSame(7, $payload['campaign_id']);
        self::assertFalse($payload['paid_order']);
        self::assertSame(10.0, (float) $payload['payout']);
        self::assertSame(1700000100, $payload['conv_time']);
        self::assertSame(1700000000, $payload['click_time']);
        self::assertSame(3, $payload['pixel_type']);
        self::assertSame('203.0.113.9', $payload['ip']);
        self::assertFalse($payload['consent_withheld']);
    }

    public function testPurchaseSignalRequiresAnExplicitPaidOrder(): void
    {
        $this->subscribeWildcard();
        $repo = new \Prosper202\Conversion\MysqlConversionRepository(self::$conn);
        $cases = [
            ['goal', 'lead', 20, 'lead', false, false],
            ['goal', 'add_to_cart', 10, 'cart', false, false],
            ['goal', 'purchase', 0, 'free', false, false],
            ['goal', 'purchase', 18, 'estimate', true, false],
            ['goal', 'purchase', 18, '', false, false],
            ['goal', 'purchase', 18, 'commission', false, false],
            ['goal', 'Purchase', 18, 'paid', false, true],
            ['goal', 'order_paid', 18, 'paid-again', false, true],
            ['shopify', '', 18, 'order', false, false],
            ['api', 'purchase', 18, 'manual', false, false],
        ];
        foreach ($cases as $i => [$source, $event, $amount, $tx, $default, $expected]) {
            $id = 9700 + $i;
            $this->insertClick($id);
            $repo->record(1, [
                'click_id' => $id, 'transaction_id' => $tx, 'payout' => $amount,
                'source' => $source, 'event_name' => $event, 'payout_defaulted' => $default,
                'goal_paid_revenue' => $source === 'goal' && $tx !== 'commission',
            ], \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID);
            $records = $this->deliveries();
            self::assertCount($i + 1, $records);
            $payload = json_decode($records[$i]['payload'], true, 512, JSON_THROW_ON_ERROR)['data']['payload'];
            self::assertSame($expected, $payload['paid_order'], $source . '/' . $event . '/' . $tx);
            self::assertSame(7, $payload['campaign_id']);
        }
    }

    private function pairWebhook(int $webhookId): void
    {
        $config = self::$db->real_escape_string(json_encode(['webhook_id' => $webhookId], JSON_THROW_ON_ERROR));
        self::assertTrue(self::$db->query(
            "INSERT INTO 202_users_pref SET user_id = 1, lpo_status = 'active', lpo_bridge_config = '$config'"
        ));
    }

    /** Every field of a conversion the paired Maxx webhook is sent: a new one is listed once Maxx reads it. */
    private const SENT_TO_MAXX = [
        'idempotency_key', 'click_id', 'transaction_id', 'conv_id', 'campaign_id', 'payout', 'currency',
        'conv_time', 'click_time', 'consent_withheld', 'paid_order',
    ];

    public function testThePairedMaxxWebhookIsSentTheConversionWithoutTheVisitorsIp(): void
    {
        $paired = $this->subscribeWildcard();
        $other = $this->subscribeWildcard();
        $this->pairWebhook($paired);
        $this->insertClick(9500);
        $result = p202RecordConversion(self::$db, $this->log(9500), self::BY_ID, '', true, '10.0', 'TX/CONSENTED-é');
        $queued = $this->deliveries();
        self::assertCount(2, $queued);
        $asQueued = $queued[0]['payload'];
        self::assertStringContainsString('"transaction_id":"TX\\/CONSENTED-\\u00e9"', $asQueued);
        self::assertSame($asQueued, $queued[1]['payload'], 'one body is queued for every webhook');
        $withheld = ',"pixel_type":3,"ip":"203.0.113.9"';
        self::assertStringContainsString($withheld, $asQueued);

        $sent = [];
        $send = static function (array $delivery) use (&$sent): array {
            $sent[(int) $delivery['webhook_id']] = $delivery;

            return [true, 204, ''];
        };
        $report = WebhookDispatcher::runExclusive(self::$conn, time() + 10, $send);
        self::assertNotNull($report);
        self::assertSame(2, $report['delivered']);
        self::assertEqualsCanonicalizing([$paired, $other], array_keys($sent));

        $body = $sent[$paired]['payload'];
        $payload = json_decode($body, true, 512, JSON_THROW_ON_ERROR)['data']['payload'];
        self::assertEqualsCanonicalizing(self::SENT_TO_MAXX, array_keys($payload), 'the fields Maxx is sent');
        self::assertSame((int) $result['conv_id'], $payload['conv_id']);
        self::assertSame(9500, $payload['click_id']);
        self::assertFalse($payload['paid_order'], 'a postback alone is not a confirmed payment');
        self::assertFalse($payload['consent_withheld']);
        self::assertSame(str_replace($withheld, '', $asQueued), $body, 'nothing else of the body changes');
        self::assertStringContainsString('"ext":{}', $body);
        self::assertContains(
            'X-P202-Signature: ' . MysqlWebhookRepository::signature($body, (string) $sent[$paired]['webhook_secret']),
            WebhookDispatcher::headers($sent[$paired]),
            'the signature is of the body that is sent'
        );
        self::assertSame(
            MysqlWebhookRepository::messageId($queued[0]),
            MysqlWebhookRepository::messageId($sent[$paired])
        );

        self::assertSame($asQueued, $sent[$other]['payload'], 'another webhook is sent the event as it was queued');
        foreach ($this->deliveries() as $delivery) {
            self::assertSame('delivered', $delivery['status']);
            self::assertSame($asQueued, $delivery['payload'], 'the queued row keeps its body');
        }
    }

    public function testAMaxxDeliveryQueuedWithoutTheWithheldFieldsIsSentAsQueued(): void
    {
        $paired = $this->subscribeWildcard();
        $this->pairWebhook($paired);
        $this->insertClick(9502);
        p202RecordConversion(self::$db, $this->log(9502), self::BY_ID, '', true, '10.0', 'TX-ALREADY-LEAN');
        $lean = str_replace(',"pixel_type":3,"ip":"203.0.113.9"', '', $this->deliveries()[0]['payload']);
        self::assertTrue(self::$db->query(
            "UPDATE 202_outbox SET payload = '" . self::$db->real_escape_string($lean) . "'"
        ));
        self::assertSame(1, self::$db->affected_rows);

        $sent = [];
        $send = static function (array $delivery) use (&$sent): array {
            $sent[] = $delivery['payload'];

            return [true, 204, ''];
        };
        WebhookDispatcher::runExclusive(self::$conn, time() + 10, $send);
        self::assertSame([$lean], $sent);
    }

    public function testARefusedConversionKeepsItsLedgerRowAndSuppressesOnlyThePairedWebhook(): void
    {
        $paired = $this->subscribeWildcard();
        $generic = $this->subscribeWildcard();
        $this->pairWebhook($paired);
        $this->insertClick(9501);
        $data = $this->log(9501);
        $data['consent_withheld'] = true;
        $result = p202RecordConversion(
            self::$db, $data, \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID,
            '', true, '10.0', 'TX-REFUSED'
        );
        self::assertGreaterThan(0, $result['conv_id']);
        $queued = $this->deliveries();
        self::assertCount(2, $queued);
        self::assertTrue(json_decode($queued[0]['payload'], true, 512, JSON_THROW_ON_ERROR)['data']['payload']['consent_withheld']);
        $sent = [];
        WebhookDispatcher::runExclusive(self::$conn, time() + 10, static function (array $delivery) use (&$sent): array {
            $sent[] = (int) $delivery['webhook_id'];

            return [true, 204, ''];
        });
        self::assertSame([$generic], $sent);
        $deliveries = [];
        foreach ($this->deliveries() as $delivery) {
            $deliveries[(int) $delivery['webhook_id']] = $delivery;
        }
        self::assertSame('failed', $deliveries[$paired]['status']);
        self::assertSame(0, (int) $deliveries[$paired]['attempts']);
        self::assertNull($deliveries[$paired]['last_status_code']);
        self::assertStringStartsWith('consent withheld:', $deliveries[$paired]['last_response_body']);
        self::assertSame('delivered', $deliveries[$generic]['status']);
        $row = self::$db->query('SELECT consent_withheld FROM 202_conversion_logs WHERE conv_id=' . (int) $result['conv_id']);
        self::assertInstanceOf(\mysqli_result::class, $row);
        self::assertSame(1, (int) $row->fetch_assoc()['consent_withheld']);
        $hook = self::$db->query('SELECT status FROM 202_ltv_webhooks WHERE webhook_id=' . $paired);
        self::assertInstanceOf(\mysqli_result::class, $hook);
        self::assertSame('active', $hook->fetch_assoc()['status']);
    }

    public function testARefusedReplaySuppressesTheAlreadyQueuedConsentedConversion(): void
    {
        $this->pairWebhook($this->subscribeWildcard());
        $this->insertClick(9502);
        $first = p202RecordConversion(
            self::$db, $this->log(9502), \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID,
            '', true, '10.0', 'TX-WITHDRAWN'
        );
        $original = $this->deliveries();
        self::assertFalse(json_decode($original[0]['payload'], true, 512, JSON_THROW_ON_ERROR)['data']['payload']['consent_withheld']);
        $data = $this->log(9502);
        $data['consent_withheld'] = true;
        $replay = p202RecordConversion(
            self::$db, $data, \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID,
            '', true, '10.0', 'TX-WITHDRAWN'
        );
        self::assertTrue($replay['duplicate']);
        self::assertSame($first['conv_id'], $replay['conv_id']);
        self::assertCount(1, $this->deliveries());
        $sent = 0;
        $report = WebhookDispatcher::runExclusive(self::$conn, time() + 10, static function (array $delivery) use (&$sent): array {
            $sent++;

            return [true, 204, ''];
        });
        self::assertNotNull($report);
        self::assertSame(0, $report['delivered']);
        self::assertSame(0, $sent);
        $delivery = $this->deliveries()[0];
        self::assertSame($original[0]['payload'], $delivery['payload']);
        self::assertSame('failed', $delivery['status']);
        self::assertSame(0, (int) $delivery['attempts']);
        self::assertStringStartsWith('consent withheld:', $delivery['last_response_body']);
    }

    public function testAnEarlierVisitRefusalIsCarriedIntoTheConversionEnvelope(): void
    {
        $this->subscribeWildcard();
        $this->insertClick(9503);
        ConsentRefusal::record(self::$conn, 9503, time());
        p202RecordConversion(
            self::$db, $this->log(9503), \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID,
            '', true, '10.0', 'TX-REFUSED-VISIT'
        );

        self::assertTrue(json_decode($this->deliveries()[0]['payload'], true, 512, JSON_THROW_ON_ERROR)['data']['payload']['consent_withheld']);
    }

    public function testALaterVisitRefusalSuppressesAnOldEnvelopeWithoutAConsentMarker(): void
    {
        $this->pairWebhook($this->subscribeWildcard());
        $this->insertClick(9504);
        p202RecordConversion(
            self::$db, $this->log(9504), \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID,
            '', true, '10.0', 'TX-OLD-ENVELOPE'
        );
        $queued = $this->deliveries()[0];
        $body = json_decode($queued['payload'], true, 512, JSON_THROW_ON_ERROR);
        unset($body['data']['payload']['consent_withheld']);
        $json = self::$db->real_escape_string(json_encode($body, JSON_THROW_ON_ERROR));
        self::assertTrue(self::$db->query("UPDATE 202_outbox SET payload = '$json'"
            . ' WHERE user_id = 1 AND delivery_id = ' . (int) $queued['delivery_id']));
        ConsentRefusal::record(self::$conn, 9504, time());
        $sent = 0;
        WebhookDispatcher::runExclusive(self::$conn, time() + 10, static function (array $delivery) use (&$sent): array {
            $sent++;

            return [true, 204, ''];
        });

        self::assertSame(0, $sent);
        self::assertSame('failed', $this->deliveries()[0]['status']);
        self::assertSame(0, (int) $this->deliveries()[0]['attempts']);
    }

    public function testDisconnectAndRepairAfterClaimDoesNotRemoveThePairedConsentGuard(): void
    {
        $paired = $this->subscribeWildcard();
        $this->pairWebhook($paired);
        $this->insertClick(9505);
        p202RecordConversion(
            self::$db, $this->log(9505), \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID,
            '', true, '10.0', 'TX-PAIRING-CHANGED'
        );
        ConsentRefusal::record(self::$conn, 9505, time());
        $changed = false;
        $sent = 0;
        $clock = function () use ($paired, &$changed): int {
            $claimed = $this->deliveries()[0] ?? null;
            // The run reads the clock before the claim too.
            if (!$changed && (int) ($claimed['lease_until'] ?? 0) > time()) {
                $changed = true;
                self::assertSame('pending', $claimed['status']);
                (new MysqlWebhookRepository(self::$conn))->delete(1, $paired);
                $replacement = $this->subscribeWildcard();
                $config = self::$db->real_escape_string(json_encode(['webhook_id' => $replacement], JSON_THROW_ON_ERROR));
                self::assertTrue(self::$db->query("UPDATE 202_users_pref SET lpo_bridge_config = '$config' WHERE user_id = 1"));
            }

            return time();
        };
        WebhookDispatcher::runExclusive(self::$conn, time() + 10, static function (array $delivery) use (&$sent): array {
            $sent++;

            return [true, 204, ''];
        }, $clock);

        self::assertTrue($changed);
        self::assertSame(0, $sent);
        self::assertCount(0, $this->deliveries());
    }

    public function testAnUnreadablePairingLeavesTheDeliveryUnclaimedForRetry(): void
    {
        $this->pairWebhook($this->subscribeWildcard());
        $this->insertClick(9506);
        p202RecordConversion(
            self::$db, $this->log(9506), \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID,
            '', true, '10.0', 'TX-PAIRING-UNREADABLE'
        );
        self::assertTrue(self::$db->query("UPDATE 202_users_pref SET lpo_bridge_config = 'not-json' WHERE user_id = 1"));
        $before = $this->deliveries()[0];
        $sent = 0;
        WebhookDispatcher::runExclusive(self::$conn, time() + 10, static function (array $delivery) use (&$sent): array {
            $sent++;

            return [true, 204, ''];
        });

        self::assertSame(0, $sent);
        $after = $this->deliveries()[0];
        self::assertSame('pending', $after['status']);
        self::assertSame(0, (int) $after['attempts']);
        self::assertSame($before['next_attempt_at'], $after['next_attempt_at']);
    }

    public function testAConsentReadFailureDoesNotConsumeAnAttemptOrDisableTheWebhook(): void
    {
        $webhook = $this->subscribeWildcard();
        $this->pairWebhook($webhook);
        $this->insertClick(9507);
        p202RecordConversion(
            self::$db, $this->log(9507), \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID,
            '', true, '10.0', 'TX-CONSENT-READ-FAILED'
        );
        $sent = 0;
        $failure = null;
        self::assertTrue(self::$db->query(
            'RENAME TABLE 202_click_consent_refusals TO 202_click_consent_refusals_dispatch_test'
        ));
        try {
            WebhookDispatcher::runExclusive(self::$conn, time() + 10, static function (array $delivery) use (&$sent): array {
                $sent++;

                return [true, 204, ''];
            });
        } catch (\Throwable $e) {
            $failure = $e;
        } finally {
            self::assertTrue(self::$db->query(
                'RENAME TABLE 202_click_consent_refusals_dispatch_test TO 202_click_consent_refusals'
            ));
        }

        self::assertNotNull($failure);
        self::assertStringContainsString('202_click_consent_refusals', $failure->getMessage());
        self::assertSame(0, $sent);
        $after = $this->deliveries()[0];
        self::assertSame('pending', $after['status']);
        self::assertSame(0, (int) $after['attempts']);
        self::assertGreaterThan(time(), (int) $after['lease_until'], 'still claimed: tried again once the lease is over');
        $hook = self::$db->query('SELECT status FROM 202_ltv_webhooks WHERE webhook_id = ' . $webhook);
        self::assertInstanceOf(\mysqli_result::class, $hook);
        self::assertSame('active', $hook->fetch_assoc()['status']);
    }

    public function testDuplicateReplayDoesNotQueueASecondDelivery(): void
    {
        $this->subscribeWildcard();
        $this->insertClick(9100);

        $first = p202RecordConversion(self::$db, $this->log(9100), \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID, '', true, '10.0', 'TX-DUP');
        $replay = p202RecordConversion(self::$db, $this->log(9100), \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID, '', true, '10.0', 'TX-DUP');

        self::assertFalse($first['duplicate']);
        self::assertTrue($replay['duplicate']);
        self::assertCount(1, $this->deliveries(), 'a replayed postback must not re-emit');
    }

    public function testBlankTransactionIdsGetPerConversionIdempotencyKeys(): void
    {
        $this->subscribeWildcard();
        $this->insertClick(9400);

        // Blank txids are stored as distinct NULL rows (no dedupe SELECT runs),
        // so two REAL conversions on one click are legitimate — their bridge
        // events must not collapse onto a shared "<clickId>:" key.
        $first = p202RecordConversion(self::$db, $this->log(9400), \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID, '', true, '10.0', '');
        $second = p202RecordConversion(self::$db, $this->log(9400), \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID, '', true, '10.0', '');

        self::assertFalse($first['duplicate']);
        self::assertFalse($second['duplicate']);

        $deliveries = $this->deliveries();
        self::assertCount(2, $deliveries, 'each blank-txid conversion emits its own delivery');

        $keys = [];
        foreach ($deliveries as $row) {
            $payload = json_decode((string) $row['payload'], true)['data']['payload'];
            self::assertSame('', $payload['transaction_id']);
            self::assertSame('9400:conv:' . $payload['conv_id'], $payload['idempotency_key'], 'blank txid keys by conversion row id');
            $keys[] = $payload['idempotency_key'];
        }
        self::assertCount(2, array_unique($keys), 'distinct conversions carry distinct idempotency keys');
    }

    /** @param array<string, mixed> $data */
    private function record(array $data): array
    {
        return (new \Prosper202\Conversion\MysqlConversionRepository(self::$conn))
            ->record(1, $data, self::BY_ID);
    }

    public function testASaleIsBridgedOnceAndItsRefundIsNot(): void
    {
        $this->subscribeWildcard();
        $this->insertClick(9600);
        $sale = p202RecordConversion(self::$db, $this->log(9600), self::BY_ID, '', true, '10.0', 'TX-REFUNDED');
        self::assertCount(1, $this->deliveries());

        $refund = $this->record(
            ['click_id' => 9600, 'transaction_id' => 'TX-REFUNDED', 'reversal' => true, 'payout' => '-10.0']
        );

        self::assertFalse($refund['duplicate']);
        self::assertSame((int) $sale['conv_id'], $refund['reversesConvId'], 'the refund row was written');
        self::assertSame(-10.0, $refund['payout']);
        $deliveries = $this->deliveries();
        self::assertCount(1, $deliveries, 'a refund is never sent as conversion.recorded');
        $bridged = json_decode((string) $deliveries[0]['payload'], true)['data']['payload'];
        self::assertSame((int) $sale['conv_id'], $bridged['conv_id']);
    }

    public function testANegativeAmountThatReversesNothingIsNotBridged(): void
    {
        $this->subscribeWildcard();
        $this->insertClick(9601);

        $unmatched = $this->record(['click_id' => 9601, 'transaction_id' => 'TX-NO-SALE', 'payout' => '-4.0']);
        $idless = $this->record(['click_id' => 9601, 'payout' => '-3.0']);

        foreach ([$unmatched, $idless] as $row) {
            self::assertFalse($row['duplicate']);
            self::assertGreaterThan(0, $row['convId'], 'the negative row was written');
            self::assertNull($row['reversesConvId']);
            self::assertLessThan(0, $row['payout']);
        }
        self::assertCount(0, $this->deliveries());
    }

    public function testPositiveAndZeroPayoutConversionsAreStillBridged(): void
    {
        $this->subscribeWildcard();
        $this->insertClick(9602);

        p202RecordConversion(self::$db, $this->log(9602), self::BY_ID, '', true, '10.0', 'TX-POSITIVE');
        $zero = $this->record(['click_id' => 9602, 'transaction_id' => 'TX-ZERO', 'payout' => '0']);
        self::assertSame(0.0, $zero['payout']);

        $payouts = [];
        foreach ($this->deliveries() as $row) {
            $payload = json_decode((string) $row['payload'], true)['data']['payload'];
            $payouts[$payload['transaction_id']] = (float) $payload['payout'];
        }
        self::assertSame(['TX-POSITIVE' => 10.0, 'TX-ZERO' => 0.0], $payouts);
    }

    public function testNoSubscriberMeansNoDeliveryRow(): void
    {
        $this->insertClick(9200);
        $result = p202RecordConversion(self::$db, $this->log(9200), \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID, '', true, '10.0', 'TX-2');

        self::assertFalse($result['duplicate']);
        self::assertGreaterThan(0, $result['conv_id'], 'the conversion itself must still record');
        self::assertCount(0, $this->deliveries());
    }

    public function testOtherUsersSubscriptionDoesNotReceiveTheEvent(): void
    {
        $this->subscribeWildcard(2); // a different tenant's wildcard endpoint
        $this->insertClick(9300);

        p202RecordConversion(self::$db, $this->log(9300), \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID, '', true, '10.0', 'TX-3');

        self::assertCount(0, $this->deliveries(), 'enqueue is tenant-scoped even for wildcard endpoints');
    }
}
