<?php

declare(strict_types=1);

namespace Tests\PaymentNotification;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\ClickRecord;
use Prosper202\Click\MysqlClickRepository;
use Prosper202\Conversion\Ledger\MatchMethod;
use Prosper202\Conversion\MysqlConversionRepository;
use Prosper202\Database\Connection;
use Prosper202\Database\Tables\ConversionTables;
use Prosper202\Ltv\WebhookDispatcher;
use Prosper202\PaymentNotification\HeldNotifications;
use Prosper202\PaymentNotification\HeldReplay;
use Prosper202\PaymentNotification\InboundRequest;
use Prosper202\PaymentNotification\Outcome;
use Prosper202\PaymentNotification\OutcomeKind;
use Prosper202\PaymentNotification\Receiver;
use Prosper202\PaymentNotification\Response;
use Prosper202\PaymentNotification\Shopify\ShopifyAdapter;
use Prosper202\PaymentNotification\Shopify\ShopifyWebhookSecret;
use Prosper202\PaymentNotification\Shopify\RefundSettlementStore;
use Prosper202\PaymentNotification\Shopify\SettlementCoordinator;
use Prosper202\PaymentNotification\Verification;
use Tests\Support\ScratchDir;

/**
 * Shopify's order webhooks end to end on a real server: the secret read
 * from 202_users_pref, the signature, the processor and the real conversion
 * writer, and the rows they leave. Bodies are Shopify-shaped demo data
 * (ShopifyAdapterTest::order()/refund()).
 *
 * @group integration
 */
final class ShopifyWebhookIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const ACCOUNT = 991101;
    private const OTHER = 991102;
    private const CLICK = 99110101;
    private const OTHER_CLICK = 99110111;
    private const CAMPAIGN = 991161;
    private const OTHER_CAMPAIGN = 991162;

    private const SECRET = 'demo-store-webhook-secret-0001';
    private const OTHER_SECRET = 'other-store-webhook-secret-002';

    private const CLICK_TABLES = [
        '202_clicks', '202_clicks_spy', '202_clicks_advance', '202_clicks_tracking', '202_clicks_rotator',
        '202_clicks_record', '202_clicks_site', '202_attribution_rollup_dirty_clicks', '202_dataengine',
        '202_click_latest_visits',
    ];

    private string $log = '';
    private string $previousLog = '';

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        require_once __DIR__ . '/../../202-config/static-endpoint-helpers.php';
        self::cleanUp();
        foreach ([self::ACCOUNT => self::CAMPAIGN, self::OTHER => self::OTHER_CAMPAIGN] as $user => $campaign) {
            self::user($user);
            self::q("INSERT INTO 202_users_pref SET user_id = $user, user_account_currency = 'USD'");
            self::q("INSERT INTO 202_aff_campaigns SET aff_campaign_id = $campaign, user_id = $user,"
                . " aff_network_id = 1, aff_campaign_name = 'shop$campaign',"
                . " aff_campaign_url = 'https://demo-coffee.example/products/beans',"
                . ' aff_campaign_payout = 0, aff_campaign_time = 1, aff_campaign_foreign_payout = 0,'
                . " payout_mode = 'accumulate'");
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
            self::$db->close();
            self::$db = null;
        }
    }

    protected function setUp(): void
    {
        $db = self::requireScratch();
        self::q('DELETE FROM 202_shopify_pending_refunds WHERE user_id IN (' . self::ACCOUNT . ', ' . self::OTHER . ')');
        self::q('DELETE FROM 202_shopify_refund_transactions WHERE user_id IN (' . self::ACCOUNT . ', ' . self::OTHER . ')');
        foreach (['202_ltv_webhook_deliveries', '202_ltv_webhooks'] as $table) {
            self::q("DELETE FROM $table WHERE user_id IN (" . self::ACCOUNT . ', ' . self::OTHER . ')');
        }
        $range = 'BETWEEN ' . self::CLICK . ' AND ' . (self::CLICK + 99);
        foreach ([...self::CLICK_TABLES, '202_conversion_logs', '202_provider_receipt_claims'] as $table) {
            self::q("DELETE FROM $table WHERE click_id $range");
        }
        self::secret(self::ACCOUNT, self::SECRET);
        self::secret(self::OTHER, self::OTHER_SECRET);
        $repo = new MysqlClickRepository(new Connection($db));
        foreach ([self::CLICK => [self::ACCOUNT, self::CAMPAIGN], self::OTHER_CLICK => [self::OTHER, self::OTHER_CAMPAIGN]]
            as $click => [$user, $campaign]) {
            $repo->recordClick(new ClickRecord(
                clickId: $click,
                userId: $user,
                clickTime: strtotime('2026-11-01T14:00:00Z'),
                affCampaignId: $campaign,
                clickPayout: '0',
                recordsCampaignRows: false,
            ));
        }
        $this->log = (string) tempnam(sys_get_temp_dir(), 'p202-shopify-log');
        $this->previousLog = (string) ini_get('error_log');
        ini_set('error_log', $this->log);
    }

    protected function tearDown(): void
    {
        if ($this->log !== '') {
            ini_set('error_log', $this->previousLog);
            @unlink($this->log);
        }
    }

    private static function cleanUp(): void
    {
        $range = 'BETWEEN ' . self::CLICK . ' AND ' . (self::CLICK + 99);
        self::q('DELETE FROM 202_attribution_pending WHERE conv_id IN'
            . " (SELECT conv_id FROM 202_conversion_logs WHERE click_id $range)");
        foreach ([...self::CLICK_TABLES, '202_conversion_logs', '202_provider_receipt_claims'] as $table) {
            self::q("DELETE FROM $table WHERE click_id $range");
        }
        $users = self::ACCOUNT . ', ' . self::OTHER;
        self::q("DELETE FROM 202_shopify_pending_refunds WHERE user_id IN ($users)");
        self::q("DELETE FROM 202_shopify_refund_transactions WHERE user_id IN ($users)");
        self::q("DELETE FROM 202_ltv_webhook_deliveries WHERE user_id IN ($users)");
        self::q("DELETE FROM 202_ltv_webhooks WHERE user_id IN ($users)");
        self::q("DELETE FROM 202_aff_campaigns WHERE user_id IN ($users)");
        self::q("DELETE FROM 202_users_pref WHERE user_id IN ($users)");
        self::q("DELETE FROM 202_integration_secrets WHERE user_id IN ($users)");
        self::q("DELETE FROM 202_users WHERE user_id IN ($users)");
    }

    private static function secret(int $user, ?string $secret): void
    {
        \Tests\Support\StoredShopifySecret::set(self::$db, $user, $secret);
    }

    /** @param array<string, mixed> $overrides */
    private static function order(array $overrides = [], int $click = self::CLICK): array
    {
        return $overrides + ShopifyAdapterTest::order(['line_items' => [[
            'id' => 13001, 'title' => 'Single-origin coffee beans, 1 kg', 'quantity' => 1, 'price' => '54.00',
            'properties' => [['name' => 't202subid', 'value' => (string) $click]],
        ]]]);
    }

    /** @param array<string, mixed> $body */
    private function deliver(string $topic, array $body, ?string $secret = self::SECRET): Outcome
    {
        return $this->receive(ShopifyAdapterTest::webhook($topic, $body, $secret));
    }

    private function receive(InboundRequest $request): Outcome
    {
        return $this->answer($request)[0];
    }

    /**
     * The outcome and the status Shopify is sent, at a given time.
     *
     * @return array{0: Outcome, 1: int}
     */
    private function answer(InboundRequest $request, ?int $now = null): array
    {
        $db = self::requireScratch();
        $receiver = new Receiver(new ShopifyAdapter($db, $now), $db);
        $outcome = $receiver->receive($request);

        return [$outcome, $receiver->status($outcome)];
    }

    private static function recordClick(int $click): void
    {
        (new MysqlClickRepository(new Connection(self::requireScratch())))->recordClick(new ClickRecord(
            clickId: $click,
            userId: self::ACCOUNT,
            clickTime: strtotime('2026-11-01T14:00:00Z'),
            affCampaignId: self::CAMPAIGN,
            clickPayout: '0',
            recordsCampaignRows: false,
        ));
    }

    /** @return list<array<string, string|null>> */
    private static function conversions(): array
    {
        $result = self::requireScratch()->query('SELECT click_id, user_id, transaction_id, click_payout, source,'
            . ' pixel_type, reverses_conv_id, conv_time FROM 202_conversion_logs WHERE click_id BETWEEN '
            . self::CLICK . ' AND ' . (self::CLICK + 99) . ' ORDER BY conv_id');
        self::assertInstanceOf(\mysqli_result::class, $result);

        return $result->fetch_all(MYSQLI_ASSOC);
    }

    private static function assertOutcome(OutcomeKind $kind, int $status, Outcome $outcome): void
    {
        self::assertSame($kind, $outcome->kind, $outcome->message);
        self::assertSame($status, Response::status($outcome->kind));
    }

    /** A refusal inside parse() logs the type and receipt it read, as the Processor's answers do. */
    public function testARefusalLogsTheTypeAndReceiptItCouldRead(): void
    {
        self::q('DELETE FROM 202_inbound_log WHERE user_id = ' . self::ACCOUNT);
        $order = self::order();
        $order['line_items'][0]['properties'][0]['value'] = 'not-a-click';
        [$refused, $status] = $this->answer(ShopifyAdapterTest::webhook('orders/paid', $order));
        self::assertSame([OutcomeKind::MALFORMED, 200], [$refused->kind, $status], $refused->message);

        $id = (string) $order['id'];
        $line = 'Shopify notification from 203.0.113.9: malformed (200), orders/paid,'
            . ' transaction ' . $id . ': The t202subid line item property is "not-a-click"';
        self::assertStringContainsString($line, (string) file_get_contents($this->log));
        $sql = 'SELECT outcome, transaction_id FROM 202_inbound_log WHERE user_id = ' . self::ACCOUNT
            . ' ORDER BY inbound_id';
        $logged = self::requireScratch()->query($sql);
        self::assertInstanceOf(\mysqli_result::class, $logged);
        self::assertSame([['malformed', $id]], $logged->fetch_all(MYSQLI_NUM));
    }

    public function testAPaidOrderIsRecordedOnItsClickUnderItsOrderIdAtItsTotal(): void
    {
        $outcome = $this->deliver('orders/paid', self::order());

        self::assertOutcome(OutcomeKind::RECORDED, 200, $outcome);
        self::assertSame(self::ACCOUNT, $outcome->accountId);
        self::assertSame([[
            'click_id' => (string) self::CLICK, 'user_id' => (string) self::ACCOUNT,
            'transaction_id' => '5550001234567', 'click_payout' => '59.00000', 'source' => 'shopify',
            'pixel_type' => '2', 'reverses_conv_id' => null,
            'conv_time' => (string) strtotime('2026-11-01T15:15:02Z'),
        ]], self::conversions());

        $log = (string) file_get_contents($this->log);
        self::assertStringContainsString('Shopify notification: recorded (200), orders/paid (sale), click ' . self::CLICK
            . ', transaction 5550001234567, account ' . self::ACCOUNT, $log);
        foreach (['buyer@example.com', self::SECRET] as $private) {
            self::assertStringNotContainsString($private, $log);
        }
    }

    public function testOrderCreationAndPaymentCountTheOrderOnce(): void
    {
        self::assertOutcome(OutcomeKind::RECORDED, 200, $this->deliver('orders/create', self::order()));
        self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->deliver('orders/paid', self::order()));
        self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->deliver('orders/paid', self::order()));
        self::assertCount(1, self::conversions());
    }

    public function testABadSignatureIsRefusedAndRecordsNothing(): void
    {
        $outcome = $this->deliver('orders/paid', self::order(), 'an-attacker-guessed-secret');

        self::assertOutcome(OutcomeKind::UNVERIFIED, 403, $outcome);
        self::assertSame([], self::conversions());
        self::assertStringContainsString('Shopify notification from 203.0.113.9: unverified (403)',
            (string) file_get_contents($this->log));

        $unsigned = $this->deliver('orders/paid', self::order(), null);
        self::assertOutcome(OutcomeKind::UNVERIFIED, 403, $unsigned);
        self::assertSame([], self::conversions());
    }

    public function testWithNoSecretStoredTheRefusalSaysSoInTheLog(): void
    {
        self::secret(self::ACCOUNT, null);
        self::secret(self::OTHER, 'not a usable secret');

        $outcome = $this->deliver('orders/paid', self::order());

        self::assertOutcome(OutcomeKind::UNVERIFIED, 403, $outcome);
        self::assertSame([], self::conversions());
        $log = (string) file_get_contents($this->log);
        self::assertStringContainsString('No Prosper202 account stores a Shopify webhook secret', $log);
        self::assertStringContainsString('account ' . self::OTHER . '\'s stored webhook secret is not a secret', $log);
    }

    /**
     * A secret replaced with an overlap (Account › API integrations): a
     * webhook signed with the old one still lands until the overlap ends,
     * and is then refused as unverified.
     */
    public function testTheSecretARotationReplacedVerifiesUntilItsOverlapEnds(): void
    {
        $now = time();
        (new \Prosper202\Security\IntegrationSecretStore(new Connection(self::requireScratch())))->put(
            self::ACCOUNT,
            ShopifyWebhookSecret::NAME,
            'demo-store-rotated-secret-0002',
            600,
            self::ACCOUNT,
            'page',
            $now
        );
        $old = ShopifyAdapterTest::webhook('orders/paid', self::order(), self::SECRET);

        [$late] = $this->answer($old, $now + 600);
        self::assertOutcome(OutcomeKind::UNVERIFIED, 403, $late);
        [$outcome] = $this->answer($old, $now + 599);
        self::assertOutcome(OutcomeKind::RECORDED, 200, $outcome);
        self::assertSame(self::ACCOUNT, $outcome->accountId);
        self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->deliver('orders/paid', self::order(), 'demo-store-rotated-secret-0002'));
    }

    /**
     * A stored secret that cannot be opened is not "no secret": a webhook no
     * other secret verifies is a failure Shopify retries (500), the log
     * names the account and the key, and nothing is recorded.
     */
    public function testASecretThatCannotBeOpenedIsAFailureToRetryNotUnverified(): void
    {
        self::q("UPDATE 202_integration_secrets SET key_id = 'external:00000000deadbeef' WHERE user_id = " . self::ACCOUNT);
        try {
            $outcome = $this->deliver('orders/paid', self::order());
        } finally {
            // Left in place, it would refuse every later save under the database's key, as it should.
            self::q('DELETE FROM 202_integration_secrets WHERE user_id = ' . self::ACCOUNT);
        }

        self::assertOutcome(OutcomeKind::FAILED, 500, $outcome);
        self::assertSame([], self::conversions());
        $log = (string) file_get_contents($this->log);
        self::assertStringContainsString('The stored shopify_webhook_secret of account ' . self::ACCOUNT . ' cannot be opened', $log);
        self::assertStringContainsString('external:00000000deadbeef', $log);
    }

    /** Before the 1.9.81 upgrade has moved the secrets, a webhook is answered as the pending upgrade, never unverified. */
    public function testBeforeTheUpgradeMovesTheSecretsAWebhookIsAnsweredAsPending(): void
    {
        $db = self::requireScratch();
        $versions = $db->query('SELECT version FROM 202_version')->fetch_all(MYSQLI_NUM);
        self::q('DELETE FROM 202_version');
        self::q("INSERT INTO 202_version SET version = '1.9.80'");
        try {
            $outcome = $this->deliver('orders/paid', self::order());
        } finally {
            self::q('DELETE FROM 202_version');
            foreach ($versions as [$version]) {
                self::q('INSERT INTO 202_version SET version = ' . self::str((string) $version));
            }
        }
        self::assertOutcome(OutcomeKind::UPGRADE_PENDING, 503, $outcome);
        self::assertSame([], self::conversions());
    }

    public function testAnotherAccountsClickReadsAsNoClick(): void
    {
        $outcome = $this->deliver('orders/paid', self::order([], self::OTHER_CLICK));

        self::assertOutcome(OutcomeKind::UNKNOWN_CLICK, 404, $outcome);
        self::assertSame([], self::conversions());
    }

    public function testAnOrderNamingNoClickRecordsNothing(): void
    {
        $order = self::order(['line_items' => [['id' => 1, 'properties' => []]]]);

        self::assertOutcome(OutcomeKind::NO_CLICK, 200, $this->deliver('orders/paid', $order));
        self::assertSame([], self::conversions());
    }

    public function testATestOrderRecordsNothing(): void
    {
        self::assertOutcome(OutcomeKind::TEST, 200, $this->deliver('orders/create', self::order(['test' => true])));
        self::assertSame([], self::conversions());
    }

    public function testARefundReversesTheOrderByWhatWasReturned(): void
    {
        $this->deliver('orders/paid', self::order());
        $sale = self::conversions()[0];

        $outcome = $this->deliver('refunds/create', ShopifyAdapterTest::refund([
            'refund_line_items' => [['id' => 1, 'line_item' => self::order()['line_items'][0]]],
        ]));

        self::assertOutcome(OutcomeKind::REVERSED, 200, $outcome);
        $rows = self::conversions();
        self::assertCount(2, $rows);
        self::assertSame(['-20.00000', 'shopify', '5550001234567'],
            [$rows[1]['click_payout'], $rows[1]['source'], $rows[1]['transaction_id']]);
        self::assertNotNull($rows[1]['reverses_conv_id']);
        self::assertSame('59.00000', $sale['click_payout']);

        // Shopify's retry of the same refund.
        self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->deliver('refunds/create', ShopifyAdapterTest::refund([
            'refund_line_items' => [['id' => 1, 'line_item' => self::order()['line_items'][0]]],
        ])));
        self::assertCount(2, self::conversions());
    }

    public function testARefundWithoutLineItemsFindsTheOrdersClick(): void
    {
        $this->deliver('orders/paid', self::order());

        $outcome = $this->deliver('refunds/create', ShopifyAdapterTest::refund(['refund_line_items' => []]));

        self::assertOutcome(OutcomeKind::REVERSED, 200, $outcome);
        self::assertSame(['59.00000', '-20.00000'], array_column(self::conversions(), 'click_payout'));
    }

    public static function paidConfirmationRefundTimings(): iterable
    {
        yield 'before its first delivery' => [false];
        yield 'after the delivery will retry' => [true];
    }

    /** @dataProvider paidConfirmationRefundTimings */
    public function testARefundFindsTheVerifiedGenericOrderAndStopsPaidConfirmation(bool $failedOnce): void
    {
        $db = self::requireScratch();
        $now = time();
        $url = 'https://maxx.example.test/hooks';
        self::q('INSERT INTO 202_ltv_webhooks SET user_id=' . self::ACCOUNT . ", webhook_secret='fake',
            webhook_url='$url',created_at=1,updated_at=1");
        $config = ['webhook_id' => $db->insert_id, 'config' => [
            'hook_url' => $url, 'enabled_events' => ['*'], 'paid_confirmation_v1' => true,
        ]];
        self::q("UPDATE 202_users_pref SET lpo_status='active', lpo_bridge_config="
            . self::str(json_encode($config, JSON_THROW_ON_ERROR)) . ' WHERE user_id=' . self::ACCOUNT);
        try {
            $order = self::order();
            $record = p202RecordLegacyConversion($db, self::CLICK, 2, MatchMethod::CLICK_ID, [
                'user_id' => self::ACCOUNT, 'source' => 'postback', 'transaction_id' => (string) $order['id'],
                'use_pixel_payout' => true, 'payout' => '59.00',
            ]);
            self::assertTrue($record['recorded']);
            self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->deliver('orders/paid', $order));
            $pending = $db->query("SELECT COUNT(*) FROM 202_ltv_webhook_deliveries WHERE event_name='conversion.paid_confirmed' AND user_id=" . self::ACCOUNT);
            self::assertSame(1, (int) $pending->fetch_row()[0]);
            $attempts = 0;
            $send = static function (array $row) use (&$attempts): array {
                if ($row['event_name'] === 'conversion.paid_confirmed') {
                    ++$attempts;
                    return [false, 503, 'The fixture is temporarily unavailable.'];
                }
                return [true, 204, ''];
            };
            if ($failedOnce) {
                WebhookDispatcher::runExclusive(new Connection($db), $now + 10, $send);
                self::assertSame(1, $attempts);
            }

            $refund = ShopifyAdapterTest::refund([
                'refund_line_items' => [],
                'transactions' => [['id' => 77001, 'kind' => 'refund', 'status' => 'success', 'amount' => '59.00', 'currency' => 'USD']],
            ]);
            self::assertOutcome(OutcomeKind::REVERSED, 200, $this->deliver('refunds/create', $refund));
            $rows = self::conversions();
            self::assertSame(['postback', 'shopify'], array_column($rows, 'source'));
            self::assertSame(['59.00000', '-59.00000'], array_column($rows, 'click_payout'));
            self::assertSame((int) $record['conv_id'], (int) $rows[1]['reverses_conv_id']);
            WebhookDispatcher::runExclusive(new Connection($db), $now + 86400, $send);
            self::assertSame((int) $failedOnce, $attempts, 'the refunded sale cannot earn a paid confirmation');
        } finally {
            self::q("UPDATE 202_users_pref SET lpo_status='inactive',lpo_bridge_config=NULL WHERE user_id=" . self::ACCOUNT);
        }
    }

    /** @return iterable<string, array{bool, string}> */
    public static function paidSettlementFailures(): iterable
    {
        yield 'full direct refund' => [false, '59.00'];
        yield 'full generic refund' => [true, '59.00'];
        yield 'partial direct refund' => [false, '12.00'];
        yield 'partial generic refund' => [true, '12.00'];
    }

    /** @dataProvider paidSettlementFailures */
    public function testUnwrittenShopifySettlementDefersPairedPaidDeliveryUntilProviderRetry(bool $generic, string $amount): void
    {
        $db = self::requireScratch();
        $user = self::ACCOUNT;
        $paired = $this->pairPaidOrderWebhook();
        self::q("INSERT INTO 202_ltv_webhooks SET user_id=$user, webhook_secret='fake',
            webhook_url='https://ordinary.example.test/hooks', created_at=1, updated_at=1");
        $ordinary = $db->insert_id;
        $order = self::order();
        $tx = (string) $order['id'];
        $seen = [];
        $send = static function (array $delivery) use (&$seen): array {
            $seen[(int) $delivery['webhook_id']][] = json_decode($delivery['payload'], true, 512, JSON_THROW_ON_ERROR);
            return [true, 204, ''];
        };
        try {
            if ($generic) {
                $this->recordGenericOrder($tx);
                WebhookDispatcher::runExclusive(new Connection($db), time() + 10, $send);
                self::assertFalse($seen[$paired][0]['data']['payload']['paid_order']);
            }
            $seen = [];
            $success = ['id' => 77195, 'order_id' => $tx, 'kind' => 'refund',
                'status' => 'success', 'amount' => $amount, 'currency' => 'USD'];
            $pending = ShopifyAdapterTest::refund(['refund_line_items' => [], 'transactions' => [
                ['id' => 77195, 'kind' => 'refund', 'status' => 'pending', 'amount' => $amount, 'currency' => 'USD'],
            ]]);
            self::assertSame(OutcomeKind::IGNORED, $this->deliver('order_transactions/create', $success)->kind);
            self::assertSame(OutcomeKind::IGNORED, $this->deliver('refunds/create', $pending)->kind);

            self::q("CREATE TRIGGER fixture_shopify_reversal_failure BEFORE INSERT ON 202_conversion_logs FOR EACH ROW
                BEGIN IF NEW.reverses_conv_id IS NOT NULL THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture refund cannot be written'; END IF; END");
            try {
                [$failed, $status] = $this->answer(ShopifyAdapterTest::webhook('orders/paid', $order));
                self::assertSame(OutcomeKind::FAILED, $failed->kind, $failed->message);
                self::assertSame(500, $status);
            } finally {
                self::q('DROP TRIGGER fixture_shopify_reversal_failure');
            }
            $store = new RefundSettlementStore(new Connection($db));
            $open = $store->forOrder($user, $tx);
            self::assertCount(1, $open);
            self::assertFalse($open[0]['pending']);
            self::assertSame(number_format((float) $amount, 5, '.', ''), $open[0]['amount']);
            self::assertSame(['59.00000'], array_column(self::conversions(), 'click_payout'));

            $result = WebhookDispatcher::runExclusive(new Connection($db), time() + 10, $send);
            self::assertSame(1, $result['deferred']);
            self::assertArrayNotHasKey($paired, $seen);
            $queued = $db->query("SELECT delivery_id, status, attempts, next_attempt_at FROM 202_ltv_webhook_deliveries
                WHERE webhook_id=$paired ORDER BY delivery_id DESC LIMIT 1")->fetch_assoc();
            self::assertSame('pending', $queued['status']);
            self::assertSame(0, (int) $queued['attempts']);
            self::assertGreaterThan(time(), (int) $queued['next_attempt_at']);
            if (!$generic) {
                self::assertTrue($seen[$ordinary][0]['data']['payload']['paid_order']);
            }

            self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->deliver('orders/paid', $order));
            self::assertSame([], $store->forOrder($user, $tx));
            self::assertSame(['59.00000', number_format(-(float) $amount, 5, '.', '')], array_column(self::conversions(), 'click_payout'));
            self::q('UPDATE 202_ltv_webhook_deliveries SET next_attempt_at=1 WHERE delivery_id=' . (int) $queued['delivery_id']);
            WebhookDispatcher::runExclusive(new Connection($db), time() + 10, $send);
            // The reversal the retry wrote reaches the paired webhook once, and no other.
            $isRefund = static fn (array $e): bool => array_key_exists('reverses_conv_id', $e['data']['payload']);
            $refunds = array_values(array_filter($seen[$paired], $isRefund));
            self::assertCount(1, $refunds);
            self::assertSame('conversion.recorded', $refunds[0]['event']);
            self::assertEquals(-(float) $amount, $refunds[0]['data']['payload']['payout']);
            self::assertSame($tx, $refunds[0]['data']['payload']['transaction_id']);
            self::assertSame([], array_filter($seen[$ordinary] ?? [], $isRefund));
            $sales = array_values(array_filter($seen[$paired], static fn (array $e): bool => !$isRefund($e)));
            if ($generic) {
                self::assertSame([], $sales);
                $delivery = $db->query('SELECT status, attempts, last_response_body FROM 202_ltv_webhook_deliveries
                    WHERE delivery_id=' . (int) $queued['delivery_id'])->fetch_assoc();
                self::assertSame('failed', $delivery['status']);
                self::assertSame(0, (int) $delivery['attempts']);
                self::assertStringStartsWith('paid confirmation suppressed:', $delivery['last_response_body']);
            } else {
                self::assertCount(1, $sales);
                self::assertSame('conversion.recorded', $sales[0]['event']);
                self::assertFalse($sales[0]['data']['payload']['paid_order']);
            }
        } finally {
            self::q("UPDATE 202_users_pref SET lpo_status='inactive',lpo_bridge_config=NULL WHERE user_id=$user");
        }
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function refundedOrderArrivals(): iterable
    {
        yield 'refunded status before direct sale' => [false, false];
        yield 'refunded status before generic confirmation' => [true, false];
        yield 'refunded update after a queued direct sale' => [false, true];
        yield 'refunded update after a queued generic confirmation' => [true, true];
    }

    /** @dataProvider refundedOrderArrivals */
    public function testRefundedShopifyOrderStatusDisqualifiesPaidCreditOnStaleRetries(bool $generic, bool $paidFirst): void
    {
        $db = self::requireScratch();
        $user = self::ACCOUNT;
        $paired = $this->pairPaidOrderWebhook();
        $paid = self::order();
        $refunded = ['financial_status' => 'refunded'] + $paid;
        try {
            if ($generic) {
                $this->recordGenericOrder((string) $paid['id']);
            }
            $expected = $generic ? OutcomeKind::DUPLICATE : OutcomeKind::RECORDED;
            if ($paidFirst) {
                self::assertOutcome($expected, 200, $this->deliver('orders/paid', $paid));
                $expected = OutcomeKind::DUPLICATE;
            }
            self::assertOutcome($expected, 200, $this->deliver('orders/create', $refunded));
            self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->deliver('orders/create', $refunded));
            self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->deliver('orders/paid', $paid));
            self::assertSame(['59.00000'], array_column(self::conversions(), 'click_payout'));

            $seen = [];
            WebhookDispatcher::runExclusive(new Connection($db), time() + 10, static function (array $row) use (&$seen, $paired): array {
                if ((int) $row['webhook_id'] === $paired) {
                    $seen[] = json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR);
                }
                return [true, 204, ''];
            });
            self::assertCount(1, $seen);
            self::assertSame('conversion.recorded', $seen[0]['event']);
            self::assertFalse($seen[0]['data']['payload']['paid_order']);
        } finally {
            self::q("UPDATE 202_users_pref SET lpo_status='inactive',lpo_bridge_config=NULL WHERE user_id=$user");
        }
    }

    public function testRefundedStatusSurvivesAHeldShopifyOrderAndStalePaidReplay(): void
    {
        $db = self::requireScratch();
        $user = self::ACCOUNT;
        $paid = self::order(['currency' => 'EUR']);
        $refunded = ['financial_status' => 'refunded'] + $paid;
        $hook = $this->pairPaidOrderWebhook();
        try {
            self::assertSame(OutcomeKind::CURRENCY_MISMATCH, $this->deliver('orders/paid', $paid)->kind);
            self::assertSame(OutcomeKind::CURRENCY_MISMATCH, $this->deliver('orders/create', $refunded)->kind);
            self::assertSame(OutcomeKind::CURRENCY_MISMATCH, $this->deliver('orders/paid', $paid)->kind);
            self::q("UPDATE 202_users_pref SET user_account_currency='EUR' WHERE user_id=$user");
            $done = (new HeldReplay($db))->replay($user, 'shopify');
            self::assertSame(1, $done['recorded'], $done['first_refusal']);
            self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->deliver('orders/paid', $paid));
            self::assertSame(['59.00000'], array_column(self::conversions(), 'click_payout'));
            $events = $db->query("SELECT event_name, payload FROM 202_ltv_webhook_deliveries WHERE webhook_id=$hook")->fetch_all(MYSQLI_ASSOC);
            self::assertSame(['conversion.recorded'], array_column($events, 'event_name'));
            self::assertFalse(json_decode($events[0]['payload'], true, 512, JSON_THROW_ON_ERROR)['data']['payload']['paid_order']);
        } finally {
            self::q("UPDATE 202_users_pref SET user_account_currency='USD',lpo_status='inactive',lpo_bridge_config=NULL WHERE user_id=$user");
            self::q("DELETE FROM 202_held_payment_notifications WHERE user_id=$user");
        }
    }

    private function recordGenericOrder(string $tx): void
    {
        self::assertTrue(p202RecordLegacyConversion(self::requireScratch(), self::CLICK, 2, MatchMethod::CLICK_ID, [
            'user_id' => self::ACCOUNT, 'source' => 'postback', 'transaction_id' => $tx,
            'use_pixel_payout' => true, 'payout' => '59.00',
        ])['recorded']);
    }

    private function pairPaidOrderWebhook(): int
    {
        $user = self::ACCOUNT;
        $url = 'https://maxx.example.test/hooks';
        self::q("INSERT INTO 202_ltv_webhooks SET user_id=$user, webhook_secret='fake', webhook_url='$url', created_at=1, updated_at=1");
        $hook = self::requireScratch()->insert_id;
        $config = json_encode(['webhook_id' => $hook, 'config' => [
            'hook_url' => $url, 'enabled_events' => ['*'], 'paid_confirmation_v1' => true,
        ]], JSON_THROW_ON_ERROR);
        self::q("UPDATE 202_users_pref SET lpo_status='active', lpo_bridge_config=" . self::str($config) . " WHERE user_id=$user");

        return $hook;
    }

    public function testDelayedRefundWithMixedRowsReversesTheClaimedPostbackAndSuppressesPaidConfirmation(): void
    {
        $db = self::requireScratch();
        $user = self::ACCOUNT;
        $url = 'https://maxx.example.test/hooks';
        self::q("INSERT INTO 202_ltv_webhooks SET user_id=$user, webhook_secret='fake',
            webhook_url='$url', created_at=1, updated_at=1");
        $hook = $db->insert_id;
        $config = json_encode(['webhook_id' => $hook, 'config' => [
            'hook_url' => $url, 'enabled_events' => ['*'], 'paid_confirmation_v1' => true,
        ]], JSON_THROW_ON_ERROR);
        self::q("UPDATE 202_users_pref SET lpo_status='active', lpo_bridge_config=" . self::str($config) . " WHERE user_id=$user");
        try {
            $order = self::order();
            $tx = (string) $order['id'];
            $lead = (new MysqlConversionRepository(new Connection($db)))->record($user, [
                'click_id' => self::CLICK, 'source' => 'goal', 'transaction_id' => $tx,
                'payout' => '3.00', 'dedupe_key' => 'goal:fixture-paid-lead',
            ], MatchMethod::CLICK_ID);
            $sale = p202RecordLegacyConversion($db, self::CLICK, 2, MatchMethod::CLICK_ID, [
                'user_id' => $user, 'source' => 'postback', 'transaction_id' => $tx,
                'use_pixel_payout' => true, 'payout' => '59.00',
            ]);
            self::assertGreaterThan(0, $lead['convId']);
            self::assertTrue($sale['recorded']);
            self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->deliver('orders/paid', $order));
            $paid = $db->query("SELECT payload FROM 202_ltv_webhook_deliveries WHERE webhook_id=$hook
                AND event_name='conversion.paid_confirmed'")->fetch_all(MYSQLI_ASSOC);
            self::assertCount(1, $paid);
            self::assertSame((int) $sale['conv_id'], json_decode($paid[0]['payload'], true, 512, JSON_THROW_ON_ERROR)['data']['payload']['conv_id']);

            $pending = ShopifyAdapterTest::refund(['refund_line_items' => [], 'transactions' => [
                ['id' => 77122, 'kind' => 'refund', 'status' => 'pending', 'amount' => '59.00', 'currency' => 'USD'],
            ]]);
            $success = ['id' => 77122, 'order_id' => $tx, 'kind' => 'refund',
                'status' => 'success', 'amount' => '59.00', 'currency' => 'USD'];
            self::assertSame(OutcomeKind::IGNORED, $this->deliver('refunds/create', $pending)->kind);
            self::assertSame(OutcomeKind::REVERSED, $this->deliver('order_transactions/create', $success)->kind);
            self::assertSame(OutcomeKind::IGNORED, $this->deliver('order_transactions/create', $success)->kind);
            $rows = self::conversions();
            self::assertSame(['3.00000', '59.00000', '-59.00000'], array_column($rows, 'click_payout'));
            self::assertSame((int) $sale['conv_id'], (int) $rows[2]['reverses_conv_id']);

            $sent = [];
            WebhookDispatcher::runExclusive(new Connection($db), time() + 10, static function (array $row) use (&$sent, $hook): array {
                if ((int) $row['webhook_id'] === $hook) {
                    $sent[] = [$row['event_name'], json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR)['data']['payload']['payout']];
                }
                return [true, 204, ''];
            });
            self::assertEquals([['conversion.recorded', 3], ['conversion.recorded', 59.0], ['conversion.recorded', -59.0]], $sent,
                'the goal, the sale and its refund, and no paid confirmation');
        } finally {
            self::q("UPDATE 202_users_pref SET lpo_status='inactive',lpo_bridge_config=NULL WHERE user_id=$user");
        }
    }

    /** @return iterable<string, array{bool, bool, bool}> */
    public static function directPaidRefundTimings(): iterable
    {
        yield 'unrefunded paid order' => [false, false, false];
        yield 'refund before sending' => [true, false, false];
        yield 'refund after a temporary delivery failure' => [true, true, false];
        yield 'paired queue failure recovers once' => [false, true, true];
        yield 'paired queue failure recovers before a refund' => [true, false, true];
    }

    /** @dataProvider directPaidRefundTimings */
    public function testPairedDirectPaidDeliveryRechecksRefundsWithoutChangingOrdinaryEvents(
        bool $refund,
        bool $retry,
        bool $queueFails
    ): void {
        $db = self::requireScratch();
        $user = self::ACCOUNT;
        self::q("INSERT INTO 202_ltv_webhooks SET user_id=$user, webhook_secret='fake',
            webhook_url='https://maxx.example.test/hooks', created_at=1, updated_at=1");
        $paired = $db->insert_id;
        self::q("INSERT INTO 202_ltv_webhooks SET user_id=$user, webhook_secret='fake',
            webhook_url='https://ordinary.example.test/hooks', created_at=1, updated_at=1");
        $ordinary = $db->insert_id;
        $config = json_encode(['webhook_id' => $paired, 'config' => [
            'paid_confirmation_v1' => true, 'enabled_events' => ['*'], 'hook_url' => 'https://maxx.example.test/hooks',
        ]], JSON_THROW_ON_ERROR);
        self::q("UPDATE 202_users_pref SET lpo_status='active', lpo_bridge_config=" . self::str($config) . " WHERE user_id=$user");
        try {
            $order = self::order();
            if ($queueFails) {
                self::q("CREATE TRIGGER test_direct_paid_queue BEFORE INSERT ON 202_ltv_webhook_deliveries FOR EACH ROW
                    BEGIN
                        IF NEW.webhook_id = $paired THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Fixture prevents the direct paid delivery';
                        END IF;
                    END");
                try {
                    self::assertOutcome(OutcomeKind::FAILED, 500, $this->deliver('orders/paid', $order));
                    self::assertSame([], self::conversions());
                    foreach (['202_provider_receipt_claims', '202_ltv_webhook_deliveries'] as $table) {
                        self::assertSame(0, (int) $db->query("SELECT COUNT(*) FROM $table WHERE user_id=$user")->fetch_row()[0]);
                    }
                } finally {
                    self::q('DROP TRIGGER test_direct_paid_queue');
                }
            }
            self::assertOutcome(OutcomeKind::RECORDED, 200, $this->deliver('orders/paid', $order));
            for ($attempt = 0; $attempt < 2; $attempt++) {
                self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->deliver('orders/paid', $order));
            }
            self::assertCount(1, self::conversions());
            self::assertSame(1, (int) $db->query("SELECT COUNT(*) FROM 202_provider_receipt_claims WHERE user_id=$user")->fetch_row()[0]);
            $queued = $db->query("SELECT webhook_id, event_name FROM 202_ltv_webhook_deliveries WHERE user_id=$user ORDER BY delivery_id")
                ->fetch_all(MYSQLI_ASSOC);
            self::assertSame([$paired, $ordinary], array_map('intval', array_column($queued, 'webhook_id')));
            self::assertSame(['conversion.recorded', 'conversion.recorded'], array_column($queued, 'event_name'));
            $seen = [];
            $send = static function (array $row) use (&$seen, $paired, $retry): array {
                $seen[(int) $row['webhook_id']][] = $row;
                if ($retry && (int) $row['webhook_id'] === $paired && count($seen[$paired]) === 1) {
                    return [false, 503, 'The fixture is temporarily unavailable.'];
                }

                return [true, 204, ''];
            };
            if ($retry) {
                WebhookDispatcher::runExclusive(new Connection($db), time() + 10, $send);
                self::assertCount(1, $seen[$paired]);
                self::q("UPDATE 202_ltv_webhook_deliveries SET next_attempt_at=1 WHERE webhook_id=$paired");
            }
            if ($refund) {
                self::assertOutcome(OutcomeKind::REVERSED, 200, $this->deliver('refunds/create', ShopifyAdapterTest::refund([
                    'refund_line_items' => [],
                    'transactions' => [['id' => 77002, 'kind' => 'refund', 'status' => 'success', 'amount' => '59.00', 'currency' => 'USD']],
                ])));
            }
            WebhookDispatcher::runExclusive(new Connection($db), time() + 10, $send);
            $ordinaryRow = $seen[$ordinary][0];
            $pairedRow = $seen[$paired][(int) $retry];
            foreach ([$ordinaryRow, $pairedRow] as $row) {
                self::assertSame('conversion.recorded', $row['event_name']);
                self::assertStringContainsString('"ext":{}', $row['payload']);
                $wire = json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR);
                self::assertSame(59, $wire['data']['payload']['payout']);
                $headers = \Prosper202\Ltv\DeliverySender::headers($row, 1700000000);
                $signature = \Prosper202\Webhooks\StandardWebhook::signatures(['fake'], $wire['id'], 1700000000, $row['payload']);
                self::assertContains('webhook-signature: ' . $signature, $headers);
            }
            $paid = static fn (array $row): bool => json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR)['data']['payload']['paid_order'];
            self::assertTrue($paid($ordinaryRow));
            self::assertSame(!$refund, $paid($pairedRow));
            if ($retry) {
                self::assertTrue($paid($seen[$paired][0]));
                self::assertSame(
                    json_decode($seen[$paired][0]['payload'], true)['id'],
                    json_decode($pairedRow['payload'], true)['id']
                );
            }
        } finally {
            self::q("UPDATE 202_users_pref SET lpo_status='inactive', lpo_bridge_config=NULL WHERE user_id=$user");
        }
    }

    public function testPairingDoesNotReplayAnEarlierDirectPaidOrder(): void
    {
        $db = self::requireScratch();
        $user = self::ACCOUNT;
        $order = self::order();
        self::assertOutcome(OutcomeKind::RECORDED, 200, $this->deliver('orders/paid', $order));
        $url = 'https://maxx.example.test/hooks';
        self::q("INSERT INTO 202_ltv_webhooks SET user_id=$user, webhook_secret='fake',
            webhook_url='$url', created_at=1, updated_at=1");
        $config = json_encode(['webhook_id' => $db->insert_id, 'config' => [
            'paid_confirmation_v1' => true, 'enabled_events' => ['*'], 'hook_url' => $url,
        ]], JSON_THROW_ON_ERROR);
        self::q("UPDATE 202_users_pref SET lpo_status='active', lpo_bridge_config=" . self::str($config) . " WHERE user_id=$user");
        for ($attempt = 0; $attempt < 2; $attempt++) {
            self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->deliver('orders/paid', $order));
        }
        self::assertCount(1, self::conversions());
        self::assertSame(0, (int) $db->query("SELECT COUNT(*) FROM 202_ltv_webhook_deliveries WHERE user_id=$user")->fetch_row()[0]);
    }

    /** @return iterable<string, array{string}> */
    public static function pendingRefundOwnership(): iterable
    {
        yield 'two matching orders and a shared secret' => ['ambiguous'];
        yield 'one matching order when the shared refund arrived before its terminal transaction' => ['known'];
        yield 'one matching order when the shared terminal transaction arrived first' => ['terminal-first'];
        yield 'earlier versions stored ambiguous copies' => ['legacy'];
        yield 'a distinct secret and a refund before either order' => ['distinct'];
    }

    /** @dataProvider pendingRefundOwnership */
    public function testPendingRefundIsResolvedAcrossAllVerifiedAccounts(string $match): void
    {
        if ($match !== 'distinct') {
            self::secret(self::OTHER, self::SECRET);
        }
        $order = self::order();
        $recordOrder = function (int $user, int $click) use ($order, $match): void {
            self::assertTrue(p202RecordLegacyConversion(self::requireScratch(), $click, 2, MatchMethod::CLICK_ID, [
                'user_id' => $user, 'source' => 'postback', 'transaction_id' => (string) $order['id'],
                'use_pixel_payout' => true, 'payout' => '59.00',
            ])['recorded']);
            $secret = $match === 'distinct' && $user === self::OTHER ? self::OTHER_SECRET : self::SECRET;
            self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->deliver('orders/paid', self::order(click: $click), $secret));
        };
        $pending = ShopifyAdapterTest::refund(['refund_line_items' => [], 'transactions' => [
            ['id' => 77101, 'kind' => 'refund', 'status' => 'pending', 'amount' => '59.00', 'currency' => 'USD'],
        ]]);
        $terminal = ['id' => 77101, 'order_id' => $order['id'], 'kind' => 'refund',
            'status' => 'success', 'amount' => '59.00', 'currency' => 'USD'];
        if ($match !== 'distinct') {
            $recordOrder(self::ACCOUNT, self::CLICK);
        }
        if ($match === 'terminal-first') {
            self::assertSame(OutcomeKind::IGNORED, $this->deliver('order_transactions/create', $terminal)->kind);
            $recordOrder(self::OTHER, self::OTHER_CLICK);
        }
        $ambiguous = in_array($match, ['ambiguous', 'legacy'], true);
        if ($ambiguous) {
            $recordOrder(self::OTHER, self::OTHER_CLICK);
        }
        if ($match === 'legacy') {
            $store = new RefundSettlementStore(new Connection(self::requireScratch()));
            foreach ([self::ACCOUNT, self::OTHER] as $user) {
                $store->register($user, (string) $pending['id'], (string) $order['id'], strtotime($pending['created_at']), [
                    ['id' => '77101', 'status' => 'pending', 'amount' => '59.00', 'currency' => 'USD'],
                ]);
            }
            self::assertSame(OutcomeKind::CONFLICT, $this->deliver('order_transactions/create', $terminal)->kind);
        } else {
            $expected = match ($match) {
                'ambiguous' => OutcomeKind::CONFLICT,
                'terminal-first' => OutcomeKind::REVERSED,
                default => OutcomeKind::IGNORED,
            };
            $outcome = $this->deliver('refunds/create', $pending);
            self::assertSame($expected, $outcome->kind, $outcome->message);
        }
        if ($match === 'distinct') {
            $this->deliver('order_transactions/create', $terminal);
            $recordOrder(self::ACCOUNT, self::CLICK);
        }
        if (!$ambiguous && $match !== 'terminal-first') {
            $recordOrder(self::OTHER, self::OTHER_CLICK);
        }
        $this->deliver('order_transactions/create', $terminal);
        $this->deliver('refunds/create', $pending);
        $this->deliver('order_transactions/create', $terminal);

        $reversals = array_values(array_filter(self::conversions(), static fn (array $row): bool => $row['reverses_conv_id'] !== null));
        self::assertSame($ambiguous ? [] : [(string) self::ACCOUNT], array_column($reversals, 'user_id'));
        if ($ambiguous) {
            $manual = self::requireScratch()->query('SELECT refused_reason FROM 202_shopify_pending_refunds WHERE refund_id=' . (int) $pending['id']);
            self::assertCount(2, array_filter(array_column($manual->fetch_all(MYSQLI_ASSOC), 'refused_reason')));
        }
    }

    public function testSharedRefundAndTerminalRequestRedeliveryUntilTheOrderEstablishesAnOwner(): void
    {
        self::secret(self::OTHER, self::SECRET);
        $order = self::order();
        $pending = ShopifyAdapterTest::refund(['refund_line_items' => [], 'transactions' => [
            ['id' => 77128, 'kind' => 'refund', 'status' => 'pending', 'amount' => '59.00', 'currency' => 'USD'],
        ]]);
        $success = ['id' => 77128, 'order_id' => $order['id'], 'kind' => 'refund',
            'status' => 'success', 'amount' => '59.00', 'currency' => 'USD'];
        foreach (['refunds/create' => $pending, 'order_transactions/create' => $success] as $topic => $body) {
            [$outcome, $status] = $this->answer(ShopifyAdapterTest::webhook($topic, $body));
            self::assertSame(OutcomeKind::FAILED, $outcome->kind, $outcome->message);
            self::assertSame(500, $status);
        }
        self::assertSame([], self::conversions());
        self::assertOutcome(OutcomeKind::RECORDED, 200, $this->deliver('orders/paid', $order));
        self::assertSame(OutcomeKind::IGNORED, $this->deliver('order_transactions/create', $success)->kind);
        self::assertSame(OutcomeKind::REVERSED, $this->deliver('refunds/create', $pending)->kind);
        self::assertOutcome(OutcomeKind::RECORDED, 200, $this->deliver('orders/paid', self::order(click: self::OTHER_CLICK)));
        self::assertSame(OutcomeKind::IGNORED, $this->deliver('refunds/create', $pending)->kind);
        self::assertSame(['59.00000', '-59.00000', '59.00000'], array_column(self::conversions(), 'click_payout'));
    }

    public function testAFirstSaleCannotSettleARefundCopiedBetweenSharedAccountsBeforeEitherOrder(): void
    {
        self::secret(self::OTHER, self::SECRET);
        $order = self::order();
        $refundId = '9100999';
        $transactionId = '77199';
        $orderId = (string) $order['id'];
        $store = new RefundSettlementStore(new Connection(self::requireScratch()));
        foreach ([self::ACCOUNT, self::OTHER] as $account) {
            // Earlier versions stored both callbacks in every verifying account.
            $store->register($account, $refundId, $orderId, time(), [
                ['id' => $transactionId, 'status' => 'pending', 'amount' => '59.00', 'currency' => 'USD'],
            ]);
            $store->update($account, $orderId, $transactionId, 'success', '59.00', 'USD', time());
        }
        self::assertSame([], self::conversions());
        self::assertOutcome(OutcomeKind::RECORDED, 200, $this->deliver('orders/paid', $order));
        self::assertOutcome(OutcomeKind::RECORDED, 200, $this->deliver('orders/paid', self::order(click: self::OTHER_CLICK)));
        self::assertSame(['59.00000', '59.00000'], array_column(self::conversions(), 'click_payout'));
        self::assertSame([null, null], array_column(self::conversions(), 'reverses_conv_id'));
        $review = self::requireScratch()->query("SELECT refused_reason FROM 202_shopify_pending_refunds WHERE refund_id='$refundId'");
        self::assertCount(2, array_filter(array_column($review->fetch_all(MYSQLI_ASSOC), 'refused_reason')));
    }

    public function testPendingRefundWaitsForSettlementAndRetriesAreIdempotent(): void
    {
        $this->deliver('orders/paid', self::order());
        $pending = ShopifyAdapterTest::refund(['transactions' => [
            ['id' => 71001, 'kind' => 'refund', 'status' => 'success', 'amount' => '10.00', 'currency' => 'USD'],
            ['id' => 71002, 'kind' => 'refund', 'status' => 'pending', 'amount' => '10.00', 'currency' => 'USD'],
        ]]);
        [$outcome, $status] = $this->answer(ShopifyAdapterTest::webhook('refunds/create', $pending));
        self::assertSame(OutcomeKind::IGNORED, $outcome->kind);
        self::assertSame(200, $status);
        self::assertSame(['59.00000'], array_column(self::conversions(), 'click_payout'));
        $transaction = ['id' => 71002, 'order_id' => 5550001234567, 'kind' => 'refund',
            'status' => 'success', 'amount' => '10.00', 'currency' => 'USD'];
        $this->deliver('order_transactions/create', $transaction);
        $this->deliver('order_transactions/create', $transaction);
        $this->deliver('refunds/create', $pending);
        self::assertSame(['59.00000', '-20.00000'], array_column(self::conversions(), 'click_payout'));
    }

    public function testSettlementAndRefundBeforeOrderAreReconciledOnOrderArrival(): void
    {
        $transaction = ['id' => 71002, 'order_id' => 5550001234567, 'kind' => 'refund',
            'status' => 'success', 'amount' => '10.00', 'currency' => 'USD'];
        $pending = ShopifyAdapterTest::refund(['transactions' => [
            ['id' => 71002, 'kind' => 'refund', 'status' => 'pending', 'amount' => '10.00', 'currency' => 'USD'],
        ]]);
        $this->deliver('order_transactions/create', $transaction);
        $this->deliver('refunds/create', $pending);
        self::assertSame([], self::conversions());
        $this->deliver('orders/paid', self::order());
        self::assertSame(['59.00000', '-10.00000'], array_column(self::conversions(), 'click_payout'));
    }

    public function testFailedSettlementDoesNotReverseAndUnverifiedUpdateIsIgnored(): void
    {
        $this->deliver('orders/paid', self::order());
        $pending = ShopifyAdapterTest::refund(['transactions' => [
            ['id' => 71002, 'kind' => 'refund', 'status' => 'pending', 'amount' => '10.00', 'currency' => 'USD'],
        ]]);
        $this->deliver('refunds/create', $pending);
        $transaction = ['id' => 71002, 'order_id' => 5550001234567, 'kind' => 'refund',
            'status' => 'failure', 'amount' => '10.00', 'currency' => 'USD'];
        self::assertSame(OutcomeKind::UNVERIFIED, $this->deliver('order_transactions/create', $transaction, 'wrong-secret')->kind);
        $this->deliver('order_transactions/create', $transaction);
        $this->deliver('order_transactions/create', $transaction);
        self::assertSame(['59.00000'], array_column(self::conversions(), 'click_payout'));
    }

    /** @return array<string, mixed> */
    private static function pendingRefund(int $refund, int $transaction, string $amount): array
    {
        return ShopifyAdapterTest::refund(['id' => $refund, 'refund_line_items' => [], 'transactions' => [
            ['id' => $transaction, 'kind' => 'refund', 'status' => 'pending', 'amount' => $amount, 'currency' => 'USD'],
        ]]);
    }

    /** @return array<string, mixed> */
    private static function settled(int $transaction, string $amount, string $status = 'success'): array
    {
        return ['id' => $transaction, 'order_id' => 5550001234567, 'kind' => 'refund',
            'status' => $status, 'amount' => $amount, 'currency' => 'USD'];
    }

    /** @return array{0: Outcome, 1: int} */
    private function settle(int $transaction, string $amount, string $status = 'success'): array
    {
        $body = self::settled($transaction, $amount, $status);

        return $this->answer(ShopifyAdapterTest::webhook('order_transactions/create', $body));
    }

    private function pending(int $refund, int $transaction, string $amount): Outcome
    {
        return $this->deliver('refunds/create', self::pendingRefund($refund, $transaction, $amount));
    }

    /** @return list<string> */
    private static function openRefunds(): array
    {
        $result = self::requireScratch()->query('SELECT refund_id FROM 202_shopify_pending_refunds WHERE user_id = '
            . self::ACCOUNT . ' AND completed_at IS NULL ORDER BY refund_id');
        self::assertInstanceOf(\mysqli_result::class, $result);

        return array_column($result->fetch_all(MYSQLI_ASSOC), 'refund_id');
    }

    public function testASettledPendingRefundIsAnsweredAsTheReversalItRecorded(): void
    {
        $this->deliver('orders/paid', self::order());
        $this->pending(9100001, 71002, '10.00');

        [$outcome, $status] = $this->settle(71002, '10.00');

        self::assertSame(OutcomeKind::REVERSED, $outcome->kind, $outcome->message);
        self::assertSame(200, $status);
        self::assertNotNull($outcome->conversionId);
        self::assertSame(self::ACCOUNT, $outcome->accountId);
        self::assertSame(['59.00000', '-10.00000'], array_column(self::conversions(), 'click_payout'));
        self::assertSame([], self::openRefunds());
    }

    public function testAnOrderArrivingAfterItsSettledRefundKeepsItsSaleAndNamesTheRefund(): void
    {
        $this->settle(71002, '10.00');
        $this->pending(9100001, 71002, '10.00');

        [$outcome, $status] = $this->answer(ShopifyAdapterTest::webhook('orders/paid', self::order()));

        self::assertSame(OutcomeKind::RECORDED, $outcome->kind, $outcome->message);
        self::assertSame(200, $status);
        self::assertNotNull($outcome->conversionId);
        self::assertStringContainsString('pending refund', $outcome->message);
        self::assertSame(['59.00000', '-10.00000'], array_column(self::conversions(), 'click_payout'));
    }

    public function testASettlementThatDisagreesWithItsRefundIsRefusedAloneAndTheOrderCarriesOn(): void
    {
        $this->deliver('orders/paid', self::order());
        $this->pending(9100001, 71002, '10.00');

        [$outcome, $status] = $this->settle(71002, '9.00');
        self::assertSame(OutcomeKind::CONFLICT, $outcome->kind, $outcome->message);
        self::assertSame(200, $status);
        self::assertStringContainsString('9100001', $outcome->message);
        self::assertSame([], self::openRefunds());

        // Nothing about the order is stuck behind the refused refund.
        [$replay, $status] = $this->answer(ShopifyAdapterTest::webhook('orders/paid', self::order()));
        self::assertSame(OutcomeKind::DUPLICATE, $replay->kind, $replay->message);
        self::assertSame(200, $status);
        self::assertOutcome(OutcomeKind::IGNORED, 200, $this->pending(9100005, 71005, '5.00'));
        self::assertOutcome(OutcomeKind::REVERSED, 200, $this->settle(71005, '5.00')[0]);
        self::assertSame(['59.00000', '-5.00000'], array_column(self::conversions(), 'click_payout'));
    }

    public function testARefundOrTransactionSentAgainWithOtherDetailsIsRefusedNotRetried(): void
    {
        $this->deliver('orders/paid', self::order());
        $this->pending(9100001, 71002, '10.00');

        $again = self::pendingRefund(9100001, 71002, '12.00');
        [$refund, $status] = $this->answer(ShopifyAdapterTest::webhook('refunds/create', $again));
        self::assertSame(OutcomeKind::CONFLICT, $refund->kind, $refund->message);
        self::assertSame(200, $status);
        self::assertStringContainsString('9100001', $refund->message);

        $this->settle(71002, '10.00', 'failure');
        [$transaction, $status] = $this->settle(71002, '10.00');
        self::assertSame(OutcomeKind::CONFLICT, $transaction->kind, $transaction->message);
        self::assertSame(200, $status);
        self::assertStringContainsString('71002', $transaction->message);
        self::assertSame(['59.00000'], array_column(self::conversions(), 'click_payout'));
    }

    public function testAPendingRefundRefusedForGoodIsClosedAndLaterEventsAreNotAnsweredWithIt(): void
    {
        $this->deliver('orders/paid', self::order());
        $this->deliver('refunds/create', ShopifyAdapterTest::refund(['refund_line_items' => [], 'transactions' => [
            ['id' => 77001, 'kind' => 'refund', 'status' => 'success', 'amount' => '59.00', 'currency' => 'USD'],
        ]]));
        $this->pending(9100002, 71002, '10.00');

        // Nothing remains of the sale: refused, and not asked again.
        self::assertOutcome(OutcomeKind::CONFLICT, 409, $this->settle(71002, '10.00')[0]);
        self::assertSame([], self::openRefunds());
        // The replay is answered for the sale itself, with no word of the closed refund.
        self::assertStringNotContainsString('9100002', $this->deliver('orders/paid', self::order())->message);
        self::assertOutcome(OutcomeKind::IGNORED, 200, $this->pending(9100003, 71003, '5.00'));
        self::assertSame(['59.00000', '-59.00000'], array_column(self::conversions(), 'click_payout'));
    }

    public function testATransactionStillPendingIsLeftToItsSettlement(): void
    {
        self::assertOutcome(OutcomeKind::IGNORED, 200, $this->settle(71002, '10.00', 'pending')[0]);
    }

    public function testRetriedOrderReconcilesAfterAnEarlierPartialRefund(): void
    {
        $this->deliver('orders/paid', self::order());
        $this->deliver('refunds/create', ShopifyAdapterTest::refund(['refund_line_items' => []]));
        $store = new RefundSettlementStore(new Connection(self::requireScratch()));
        $store->register(self::ACCOUNT, '9100009', '5550001234567', 0, [
            ['id' => '71009', 'status' => 'pending', 'amount' => '10.00', 'currency' => 'USD'],
        ]);
        $store->update(self::ACCOUNT, '5550001234567', '71009', 'success', '10.00', 'USD', time());
        $this->deliver('orders/paid', self::order());
        self::assertSame(['59.00000', '-20.00000', '-10.00000'], array_column(self::conversions(), 'click_payout'));
    }

    public function testMissingSettlementTablesAskForRepairAndAReplayIsSafe(): void
    {
        self::q('DROP TABLE 202_shopify_pending_refunds');
        try {
            $outcome = $this->deliver('orders/paid', self::order());
            self::assertSame(OutcomeKind::UPGRADE_PENDING, $outcome->kind, $outcome->message);
            self::assertStringContainsString('upgrade.php', $outcome->message);
        } finally {
            self::q(ConversionTables::shopifyPendingRefunds()->createStatement);
        }
        self::assertSame(OutcomeKind::DUPLICATE, $this->deliver('orders/paid', self::order())->kind);
        self::assertSame(['59.00000'], array_column(self::conversions(), 'click_payout'));
    }

    public function testWebhookVerifiedBeforeDeletionCannotRecreateRefundData(): void
    {
        $db = self::requireScratch();
        $verified = new Verification([self::ACCOUNT => 0]);
        $event = ['type' => 'transaction', 'order_id' => '5550001234567', 'id' => '71002',
            'status' => 'success', 'amount' => '10.00', 'currency' => 'USD'];
        self::q('UPDATE 202_users SET user_deleted = 1 WHERE user_id = ' . self::ACCOUNT);
        try {
            (new SettlementCoordinator($db, new ShopifyAdapter($db)))->accept(
                $event, $verified, ShopifyAdapterTest::webhook('order_transactions/create', $event)
            );
            $rows = $db->query('SELECT COUNT(*) FROM 202_shopify_refund_transactions WHERE user_id = ' . self::ACCOUNT);
            self::assertSame('0', (string) $rows->fetch_row()[0]);
        } finally {
            self::q('UPDATE 202_users SET user_deleted = 0 WHERE user_id = ' . self::ACCOUNT);
        }
    }

    public function testARefundOfAnOrderNotOnFileReversesNothing(): void
    {
        $outcome = $this->deliver('refunds/create', ShopifyAdapterTest::refund(['refund_line_items' => []]));

        self::assertOutcome(OutcomeKind::NO_CLICK, 200, $outcome);
        self::assertSame([], self::conversions());
    }

    public function testAnOrderInAnotherCurrencyIsRefused(): void
    {
        $outcome = $this->deliver('orders/paid', self::order(['currency' => 'EUR']));

        self::assertOutcome(OutcomeKind::CURRENCY_MISMATCH, 422, $outcome);
        self::assertSame([], self::conversions());
    }

    /**
     * An order and its refund, both in a currency the account does not count
     * in, are held; once it does, they are recorded in the order they
     * arrived (the sale, then its reversal under the refund's own id), once
     * however often Record is pressed, and Shopify's retry of either is a
     * duplicate.
     */
    public function testAHeldOrderAndItsHeldRefundAreRecordedOnceTheAccountCountsInTheirCurrency(): void
    {
        $db = self::requireScratch();
        $heldRows = '202_held_payment_notifications WHERE user_id = ' . self::ACCOUNT;
        self::q('DELETE FROM ' . $heldRows);
        $order = self::order(['currency' => 'EUR']);
        $refund = ShopifyAdapterTest::refund([
            'transactions' => [
                ['id' => 77001, 'kind' => 'refund', 'status' => 'success', 'amount' => '20.00', 'currency' => 'EUR'],
            ],
            'refund_line_items' => [['id' => 1, 'line_item' => self::order()['line_items'][0]]],
        ]);
        $held = new HeldNotifications($db);
        try {
            self::assertOutcome(OutcomeKind::CURRENCY_MISMATCH, 422, $this->deliver('orders/paid', $order));
            self::assertOutcome(OutcomeKind::CURRENCY_MISMATCH, 422, $this->deliver('refunds/create', $refund));
            // Shopify's retries are the rows already held.
            $this->deliver('orders/paid', $order);
            $this->deliver('refunds/create', $refund);
            self::assertSame([], self::conversions());
            self::assertSame(2, $held->counts(self::ACCOUNT)['shopify']['EUR']['count']);

            self::q("UPDATE 202_users_pref SET user_account_currency = 'EUR' WHERE user_id = " . self::ACCOUNT);
            $done = (new HeldReplay($db))->replay(self::ACCOUNT, 'shopify');
            self::assertSame(2, $done['recorded'], $done['first_refusal']);
            self::assertSame([0, 0, 0, 0], [$done['on_file'], $done['refused'], $done['failed'], $done['left']]);
            $rows = self::conversions();
            self::assertSame(['59.00000', '-20.00000'], array_column($rows, 'click_payout'));
            self::assertSame(['shopify', 'shopify'], array_column($rows, 'source'));
            self::assertNull($rows[0]['reverses_conv_id']);
            self::assertNotNull($rows[1]['reverses_conv_id']);
            self::assertSame([], $held->counts(self::ACCOUNT));

            // Pressed again, and sent again by Shopify: nothing more.
            $again = (new HeldReplay($db))->replay(self::ACCOUNT, 'shopify');
            self::assertSame([0, 0, 0], [$again['recorded'], $again['on_file'], $again['refused']]);
            self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->deliver('refunds/create', $refund));
            // The order sent again is answered as any order is after its refund, and adds nothing.
            $this->deliver('orders/paid', $order);
            self::assertCount(2, self::conversions());
            self::assertSame([], $held->counts(self::ACCOUNT));
        } finally {
            self::q("UPDATE 202_users_pref SET user_account_currency = 'USD' WHERE user_id = " . self::ACCOUNT);
            self::q('DELETE FROM ' . $heldRows);
        }
    }

    /** The account's currency changed as Personal settings changes it, its history included. */
    private static function countIn(string $from, string $to): void
    {
        $conn = new Connection(self::requireScratch());
        $conn->transaction(static function () use ($conn, $from, $to): void {
            self::q("UPDATE 202_users_pref SET user_account_currency = '$to' WHERE user_id = " . self::ACCOUNT);
            \Prosper202\User\CurrencyChange::record($conn, self::ACCOUNT, $from, $to, time());
        });
    }

    private static function forgetHeld(): void
    {
        self::q("UPDATE 202_users_pref SET user_account_currency = 'USD' WHERE user_id = " . self::ACCOUNT);
        self::q('DELETE FROM 202_currency_changes WHERE user_id = ' . self::ACCOUNT);
        self::q('DELETE FROM 202_held_payment_notifications WHERE user_id IN (' . self::ACCOUNT . ', ' . self::OTHER . ')');
    }

    /** @param list<array<string, mixed>> $items */
    private static function refundOf(array $items, ?string $currency = 'EUR'): array
    {
        return ShopifyAdapterTest::refund([
            'transactions' => [
                ['id' => 77001, 'kind' => 'refund', 'status' => 'success', 'amount' => '20.00', 'currency' => $currency],
            ],
            'refund_line_items' => array_map(static fn (array $item): array => ['id' => 1, 'line_item' => $item], $items),
        ]);
    }

    /** @return iterable<string, array{list<array<string, mixed>>, ?string, bool}> */
    public static function refundsOfAHeldOrder(): iterable
    {
        $property = static fn (int $click): array => [['name' => 't202subid', 'value' => (string) $click]];
        foreach (['before' => false, 'after' => true] as $when => $switched) {
            yield "an amount alone, $when the currency change" => [[], 'EUR', $switched];
            yield "an item with no click, $when the currency change" => [[['id' => 13009, 'properties' => []]], 'EUR', $switched];
            yield "the order's click, $when the currency change" => [
                [['id' => 13001, 'properties' => $property(self::CLICK)]], 'EUR', $switched,
            ];
            yield "another item's click, $when the currency change" => [
                [['id' => 13003, 'properties' => $property(self::CLICK + 1)]], 'EUR', $switched,
            ];
            yield "an item's click that is gone, $when the currency change" => [
                [['id' => 13003, 'properties' => $property(self::CLICK + 9)]], 'EUR', $switched,
            ];
            yield "no currency stated, $when the currency change" => [[], null, $switched];
        }
    }

    /**
     * A refund of an order that is still held is held with it, whatever it
     * names and whichever currency the account counts in by then, and is
     * recorded once, after the order.
     *
     * @dataProvider refundsOfAHeldOrder
     * @param list<array<string, mixed>> $items
     */
    public function testARefundOfAHeldOrderIsHeldWithItAndRecordedOnceAfterIt(array $items, ?string $currency, bool $switched): void
    {
        $db = self::requireScratch();
        self::forgetHeld();
        self::recordClick(self::CLICK + 1);
        $refund = self::refundOf($items, $currency);
        $held = new HeldNotifications($db);
        try {
            self::assertOutcome(OutcomeKind::CURRENCY_MISMATCH, 422, $this->deliver('orders/paid', self::order(['currency' => 'EUR'])));
            if ($switched) {
                self::countIn('USD', 'EUR');
            }
            [$answer, $status] = $this->answer(ShopifyAdapterTest::webhook('refunds/create', $refund));
            self::assertOutcome(OutcomeKind::CURRENCY_MISMATCH, 422, $answer);
            self::assertSame(200, $status);
            self::assertStringContainsString('is held', $answer->message);
            $this->deliver('refunds/create', $refund);
            self::assertSame([], self::conversions());
            self::assertSame(2, $held->counts(self::ACCOUNT)['shopify']['EUR']['count'], 'sent again, it is the row already held');
            if (!$switched) {
                self::countIn('USD', 'EUR');
            }

            $done = (new HeldReplay($db))->replay(self::ACCOUNT, 'shopify');
            self::assertSame([2, 0, 0, 0, 0], [$done['recorded'], $done['on_file'], $done['refused'], $done['failed'], $done['left']],
                $done['first_refusal']);
            $rows = self::conversions();
            self::assertSame([['59.00000', (string) self::CLICK], ['-20.00000', (string) self::CLICK]],
                array_map(static fn (array $r): array => [$r['click_payout'], $r['click_id']], $rows));
            self::assertNotNull($rows[1]['reverses_conv_id']);
            self::assertSame([], $held->counts(self::ACCOUNT));

            $again = (new HeldReplay($db))->replay(self::ACCOUNT, 'shopify');
            self::assertSame([0, 0, 0, 0], [$again['recorded'], $again['on_file'], $again['refused'], $again['failed']]);
            self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->deliver('refunds/create', $refund));
            self::assertCount(2, self::conversions());
            $settle = $db->query('SELECT COUNT(*) FROM 202_shopify_pending_refunds WHERE refused_reason IS NOT NULL AND user_id = '
                . self::ACCOUNT);
            self::assertInstanceOf(\mysqli_result::class, $settle);
            self::assertSame('0', $settle->fetch_row()[0], 'nothing is left to settle by hand');
        } finally {
            self::forgetHeld();
        }
    }

    /** A refund held before its order, naming another item's click, takes back the order's sale once that is recorded. */
    public function testARefundHeldBeforeItsOrderIsRecordedOnTheOrdersClick(): void
    {
        $db = self::requireScratch();
        self::forgetHeld();
        self::recordClick(self::CLICK + 1);
        $other = ['id' => 13003, 'properties' => [['name' => 't202subid', 'value' => (string) (self::CLICK + 1)]]];
        try {
            $this->deliver('refunds/create', self::refundOf([$other]));
            $this->deliver('orders/paid', self::order(['currency' => 'EUR']));
            self::countIn('USD', 'EUR');
            $first = (new HeldReplay($db))->replay(self::ACCOUNT, 'shopify');
            self::assertSame([1, 0, 1], [$first['recorded'], $first['refused'], $first['failed']], 'the refund waits for its order');
            $second = (new HeldReplay($db))->replay(self::ACCOUNT, 'shopify');
            self::assertSame([1, 0, 0], [$second['recorded'], $second['refused'], $second['failed']], $second['first_refusal']);
            self::assertSame([[(string) self::CLICK, '59.00000'], [(string) self::CLICK, '-20.00000']],
                array_map(static fn (array $r): array => [$r['click_id'], $r['click_payout']], self::conversions()));
        } finally {
            self::forgetHeld();
        }
    }

    /**
     * An order or a refund the database could not hold is answered 500, which
     * Shopify sends again (a 422 is answered 200, and is not), and is listed
     * nowhere as refused for good.
     */
    public function testWhatTheDatabaseCouldNotHoldIsSentAgainByShopify(): void
    {
        $db = self::requireScratch();
        self::forgetHeld();
        $order = ShopifyAdapterTest::webhook('orders/paid', self::order(['currency' => 'EUR']));
        $refund = ShopifyAdapterTest::webhook('refunds/create', self::refundOf([]));
        try {
            foreach ([$order, $refund] as $webhook) {
                self::q('CREATE TRIGGER fixture_shopify_nohold BEFORE INSERT ON 202_held_payment_notifications FOR EACH ROW'
                    . " SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture: not held'");
                [$failed, $status] = $this->answer($webhook);
                self::assertSame([OutcomeKind::FAILED, 500], [$failed->kind, $status], $failed->message);
                self::q('DROP TRIGGER fixture_shopify_nohold');
                [$held, $status] = $this->answer($webhook);
                self::assertSame([OutcomeKind::CURRENCY_MISMATCH, 200], [$held->kind, $status], $held->message);
                if ($webhook === $order) {
                    self::countIn('USD', 'EUR');
                }
            }
            $done = (new HeldReplay($db))->replay(self::ACCOUNT, 'shopify');
            self::assertSame([2, 0, 0], [$done['recorded'], $done['refused'], $done['failed']], $done['first_refusal']);
            self::assertSame(['59.00000', '-20.00000'], array_column(self::conversions(), 'click_payout'));
        } finally {
            $db->query('DROP TRIGGER IF EXISTS fixture_shopify_nohold');
            self::forgetHeld();
        }
    }

    /** A refund of an order that is held nowhere, or for another account, is answered as before and holds nothing. */
    public function testARefundNamingNoClickIsHeldOnlyWithItsOwnAccountsOrder(): void
    {
        $db = self::requireScratch();
        self::forgetHeld();
        try {
            $none = $this->deliver('refunds/create', self::refundOf([]));
            self::assertOutcome(OutcomeKind::NO_CLICK, 200, $none);
            ClickAnswersAreWordedByTheProviderTest::assertNamesOnlyItsOwnField(new ShopifyAdapter(), $none->message);
            $theirs = self::order(['currency' => 'EUR'], self::OTHER_CLICK);
            self::assertOutcome(OutcomeKind::CURRENCY_MISMATCH, 422, $this->deliver('orders/paid', $theirs, self::OTHER_SECRET));
            self::assertOutcome(OutcomeKind::NO_CLICK, 200, $this->deliver('refunds/create', self::refundOf([])));
            self::assertSame([], (new HeldNotifications($db))->counts(self::ACCOUNT));
            self::assertSame(1, (new HeldNotifications($db))->counts(self::OTHER)['shopify']['EUR']['count']);
        } finally {
            self::forgetHeld();
        }
    }

    /** A refund in another currency than its held order's would never net with it: it is listed to settle by hand, not held. */
    public function testARefundInAnotherCurrencyThanItsHeldOrderIsNotHeld(): void
    {
        $db = self::requireScratch();
        self::forgetHeld();
        try {
            $this->deliver('orders/paid', self::order(['currency' => 'EUR']));
            $refused = $this->deliver('refunds/create', self::refundOf([], 'USD'));
            self::assertOutcome(OutcomeKind::CURRENCY_MISMATCH, 422, $refused);
            self::assertStringContainsString('the sale it takes back is held in EUR', $refused->message);
            self::assertSame(['EUR' => 1], array_map(static fn (array $of): int => $of['count'],
                (new HeldNotifications($db))->counts(self::ACCOUNT)['shopify']));
            $kept = $db->query('SELECT refund_id FROM 202_shopify_pending_refunds WHERE refused_reason IS NOT NULL AND user_id = '
                . self::ACCOUNT);
            self::assertInstanceOf(\mysqli_result::class, $kept);
            self::assertSame([['9100001']], $kept->fetch_all());
        } finally {
            self::forgetHeld();
        }
    }

    /** What a refusal quotes of the request is stored and logged without an email address in it. */
    public function testAnEmailWhereTheClickIdBelongsIsKeptNowhere(): void
    {
        $db = self::requireScratch();
        self::q('DELETE FROM 202_inbound_log WHERE user_id = ' . self::ACCOUNT);
        $item = self::order()['line_items'][0];
        $item['properties'][0]['value'] = 'pat@contoso.example';
        $this->deliver('orders/paid', self::order(['line_items' => [$item]]));
        $refused = $this->deliver('refunds/create', self::refundOf([$item], 'USD'));

        self::assertOutcome(OutcomeKind::MALFORMED, 400, $refused);
        self::assertStringContainsString('"pat@contoso.example"', $refused->message, 'the store that sent it is told what it sent');
        $stored = $db->query('SELECT reason FROM 202_inbound_log WHERE user_id = ' . self::ACCOUNT
            . ' UNION ALL SELECT refused_reason FROM 202_shopify_pending_refunds WHERE user_id = ' . self::ACCOUNT);
        self::assertInstanceOf(\mysqli_result::class, $stored);
        $reasons = array_column($stored->fetch_all(), 0);
        self::assertCount(3, $reasons);
        foreach ([...$reasons, (string) file_get_contents($this->log)] as $kept) {
            self::assertStringContainsString('line item property is "[redacted]", which is not a click id', $kept);
            self::assertStringNotContainsString('contoso', $kept);
        }
    }

    public function testAnOrderPaidAtAnotherTotalIsRefusedButAcceptedByShopify(): void
    {
        $this->deliver('orders/paid', self::order());
        $changed = $this->deliver('orders/paid', self::order(['total_price' => '64.00']));

        self::assertOutcome(OutcomeKind::CONFLICT, 409, $changed);
        self::assertSame(200, (new ShopifyAdapter())->deliveryStatus($changed->kind), 'not retried until Shopify drops it');
        self::assertSame(['59.00000'], array_column(self::conversions(), 'click_payout'));
    }

    public function testAnUnpaidOrderIsLeftToItsPayment(): void
    {
        $pending = self::order(['financial_status' => 'pending']);

        self::assertOutcome(OutcomeKind::IGNORED, 200, $this->deliver('orders/create', $pending));
        self::assertSame([], self::conversions());
        self::assertOutcome(OutcomeKind::RECORDED, 200, $this->deliver('orders/paid', self::order()));
    }

    public function testMultiplePartialRefundsAndRetriesNeverExceedTheSale(): void
    {
        $this->deliver('orders/paid', self::order());
        $this->deliver('refunds/create', ShopifyAdapterTest::refund(['refund_line_items' => []]));

        [$second, $status] = $this->answer(ShopifyAdapterTest::webhook('refunds/create',
            ShopifyAdapterTest::refund(['id' => 9100002, 'refund_line_items' => []])));

        self::assertOutcome(OutcomeKind::REVERSED, 200, $second);
        self::assertSame(200, $status);
        self::assertSame(['59.00000', '-20.00000', '-20.00000'], array_column(self::conversions(), 'click_payout'));
        self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->deliver('refunds/create',
            ShopifyAdapterTest::refund(['id' => 9100002, 'refund_line_items' => []])));
        $last = $this->deliver('refunds/create', ShopifyAdapterTest::refund(['id' => 9100003, 'refund_line_items' => []]));
        self::assertOutcome(OutcomeKind::REVERSED, 200, $last);
        self::assertStringContainsString('19', $last->message);
        self::assertSame(['59.00000', '-20.00000', '-20.00000', '-19.00000'],
            array_column(self::conversions(), 'click_payout'));
        self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->deliver('refunds/create',
            ShopifyAdapterTest::refund(['id' => 9100003, 'refund_line_items' => []])));

        $db = self::requireScratch();
        $refunds = $db->query('SELECT MIN(conv_id) FROM 202_conversion_logs WHERE reverses_conv_id IS NOT NULL'
            . ' AND click_id = ' . self::CLICK . ' AND user_id = ' . self::ACCOUNT);
        self::assertInstanceOf(\mysqli_result::class, $refunds);
        (new MysqlConversionRepository(new Connection($db)))->softDelete((int) $refunds->fetch_row()[0], self::ACCOUNT);
        $lastRefund = ShopifyAdapterTest::refund(['id' => 9100003, 'refund_line_items' => []]);
        $lastRefund['transactions'][0]['amount'] = '25';
        $changed = $this->deliver('refunds/create', $lastRefund);
        self::assertOutcome(OutcomeKind::CONFLICT, 409, $changed);
        self::assertSame(200, (new ShopifyAdapter())->deliveryStatus($changed->kind));
        $lastRefund['transactions'][0]['amount'] = '20.00';
        self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->deliver('refunds/create', $lastRefund));
        self::assertSame(['59.00000', '-20.00000', '-20.00000', '-19.00000'],
            array_column(self::conversions(), 'click_payout'));
    }

    public function testTheSaleIsBridgedAndItsPartialRefundIsNotForAnOrdinaryWebhook(): void
    {
        (new \Prosper202\Ltv\MysqlWebhookRepository(new Connection(self::requireScratch())))
            ->create(self::ACCOUNT, 'https://8.8.8.8/v1/hooks/p202?site=pk_live_test', ['*']);
        $bridged = static function (): array {
            $result = self::requireScratch()->query('SELECT payload FROM 202_ltv_webhook_deliveries'
                . ' WHERE user_id = ' . self::ACCOUNT . " AND event_name = 'conversion.recorded' ORDER BY delivery_id");
            self::assertInstanceOf(\mysqli_result::class, $result);

            return array_map(
                static fn (array $r): float => (float) json_decode($r['payload'], true)['data']['payload']['payout'],
                $result->fetch_all(MYSQLI_ASSOC)
            );
        };

        self::assertOutcome(OutcomeKind::RECORDED, 200, $this->deliver('orders/paid', self::order()));
        self::assertSame([59.0], $bridged());

        $refund = $this->deliver('refunds/create', ShopifyAdapterTest::refund(['refund_line_items' => []]));
        self::assertOutcome(OutcomeKind::REVERSED, 200, $refund);
        $rows = self::conversions();
        self::assertSame(['59.00000', '-20.00000'], array_column($rows, 'click_payout'));
        self::assertNotNull($rows[1]['reverses_conv_id']);
        self::assertSame([59.0], $bridged(), 'a partial refund is never sent as conversion.recorded');
    }

    public function testEachPartialRefundReachesMaxxWithWhatTheLedgerTook(): void
    {
        $db = self::requireScratch();
        $hook = (new \Prosper202\Ltv\MysqlWebhookRepository(new Connection($db)))
            ->create(self::ACCOUNT, 'https://8.8.8.8/v1/hooks/p202?site=pk_live_test', ['*'])['webhookId'];
        self::q("UPDATE 202_users_pref SET lpo_status='active', lpo_bridge_config='{\"webhook_id\":$hook}' WHERE user_id=" . self::ACCOUNT);
        try {
            self::assertOutcome(OutcomeKind::RECORDED, 200, $this->deliver('orders/paid', self::order()));
            foreach ([1, 2, 3] as $n) {
                $notice = ShopifyAdapterTest::refund(['id' => 9100000 + $n, 'refund_line_items' => []]);
                self::assertOutcome(OutcomeKind::REVERSED, 200, $this->deliver('refunds/create', $notice));
                self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->deliver('refunds/create', $notice));
            }
            $result = $db->query('SELECT payload FROM 202_ltv_webhook_deliveries WHERE user_id = ' . self::ACCOUNT
                . " AND event_name = 'conversion.recorded' ORDER BY delivery_id");
            self::assertInstanceOf(\mysqli_result::class, $result);
            $sent = array_map(
                static fn (array $r): array => json_decode($r['payload'], true, 512, JSON_THROW_ON_ERROR)['data']['payload'],
                $result->fetch_all(MYSQLI_ASSOC)
            );
        } finally {
            self::q("UPDATE 202_users_pref SET lpo_status='inactive',lpo_bridge_config=NULL WHERE user_id=" . self::ACCOUNT);
        }

        self::assertSame([59.0, -20.0, -20.0, -19.0], array_map(static fn (array $p): float => (float) $p['payout'], $sent));
        self::assertCount(1, array_unique(array_column($sent, 'transaction_id')));
        self::assertCount(1, array_unique(array_column($sent, 'currency')));
        self::assertCount(4, array_unique(array_column($sent, 'idempotency_key')));
    }

    /**
     * Each partial refund is in the currency its sale recorded, and they net
     * to the sale, whatever the account counts in by then: a sale recorded
     * in dollars is refunded in dollars after the account moved to euros.
     * A refund stated in any other currency than its sale's is refused, and
     * nets against nothing. (A Shopify sale is never a converted amount:
     * an order in another currency than the account's is refused.)
     */
    public function testPartialRefundsAreInTheirSalesCurrencyAndNetToItAfterTheAccountsCurrencyChanged(): void
    {
        $this->deliver('orders/paid', self::order());
        self::q("UPDATE 202_users_pref SET user_account_currency = 'EUR' WHERE user_id = " . self::ACCOUNT);
        try {
            $euros = ShopifyAdapterTest::refund(['id' => 9100009, 'refund_line_items' => [], 'transactions' => [
                ['id' => 77009, 'kind' => 'refund', 'status' => 'success', 'amount' => '20.00', 'currency' => 'EUR'],
            ]]);
            $refused = $this->deliver('refunds/create', $euros);
            self::assertOutcome(OutcomeKind::CURRENCY_MISMATCH, 422, $refused);
            self::assertStringContainsString('the sale it takes back was recorded in USD', $refused->message);
            self::assertCount(1, self::conversions(), 'euros are not taken from a sale in dollars');

            $first = $this->deliver('refunds/create', ShopifyAdapterTest::refund(['refund_line_items' => []]));
            self::assertOutcome(OutcomeKind::REVERSED, 200, $first);
            self::assertStringContainsString('the currency the sale it takes back was recorded in; this account counts in EUR now', $first->message);
            self::assertOutcome(OutcomeKind::REVERSED, 200, $this->deliver('refunds/create',
                ShopifyAdapterTest::refund(['id' => 9100002, 'refund_line_items' => []])));
            self::assertOutcome(OutcomeKind::REVERSED, 200, $this->deliver('refunds/create',
                ShopifyAdapterTest::refund(['id' => 9100003, 'refund_line_items' => []])));

            $rows = self::requireScratch()->query('SELECT click_payout, currency, stated_amount FROM 202_conversion_logs'
                . ' WHERE click_id = ' . self::CLICK . ' ORDER BY conv_id')->fetch_all();
            self::assertSame(
                [['59.00000', 'USD', null], ['-20.00000', 'USD', null], ['-20.00000', 'USD', null], ['-19.00000', 'USD', null]],
                $rows,
                'every refund in its sale\'s currency, the last capped at what was left'
            );
            self::assertSame(
                [['currency' => 'USD', 'conversions' => 1, 'amount' => '0.00000']],
                \Prosper202\Conversion\Ledger\RevenueCurrencies::others(new Connection(self::requireScratch()), self::ACCOUNT, 'EUR', null, null),
                'the refunds net to the sale: the one conversion in dollars is worth nothing'
            );
            $click = (new \Prosper202\Conversion\Ledger\ClickBreakdown(new Connection(self::requireScratch())))->forClick(self::CLICK, self::ACCOUNT);
            self::assertFalse($click['click']['mixed_currencies']);
        } finally {
            self::q("UPDATE 202_users_pref SET user_account_currency = 'USD' WHERE user_id = " . self::ACCOUNT);
        }
    }

    public function testARefundOfAnOrderOnTwoClicksIsRefused(): void
    {
        $this->deliver('orders/paid', self::order());
        self::recordClick(self::CLICK + 1);
        // Refunds still refuse duplicate orders that predate receipt ownership.
        self::assertTrue(p202RecordLegacyConversion(self::requireScratch(), self::CLICK + 1, 2,
            \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID, [
                'user_id' => self::ACCOUNT, 'source' => 'shopify', 'transaction_id' => (string) self::order()['id'],
                'use_pixel_payout' => true, 'payout' => '59.00', 'currency' => 'USD',
            ])['recorded']);

        $outcome = $this->deliver('refunds/create', ShopifyAdapterTest::refund(['refund_line_items' => []]));

        self::assertOutcome(OutcomeKind::CONFLICT, 409, $outcome);
        self::assertStringContainsString('recorded on more than one click', $outcome->message);
        self::assertCount(2, self::conversions());
    }

    /**
     * A refund naming a click with no sale under its order: retried for an
     * hour (the order may be late), then accepted, so a refund of an order
     * that will never arrive does not fail until Shopify drops the webhook.
     */
    public function testARefundWhoseSaleIsNotOnFileIsRetriedOnlyWhileRecent(): void
    {
        $refund = ShopifyAdapterTest::webhook('refunds/create', ShopifyAdapterTest::refund([
            'refund_line_items' => [['id' => 1, 'line_item' => self::order()['line_items'][0]]],
        ]));
        $refundAt = strtotime('2026-11-03T14:00:01Z');

        [$recent, $retried] = $this->answer($refund, $refundAt + 120);
        self::assertOutcome(OutcomeKind::NOTHING_TO_REVERSE, 404, $recent);
        self::assertSame(404, $retried);

        [$old, $accepted] = $this->answer($refund, $refundAt + 86400);
        self::assertSame(OutcomeKind::NOTHING_TO_REVERSE, $old->kind);
        self::assertSame(200, $accepted);
        self::assertStringContainsString('Shopify notification: nothing_to_reverse (200)',
            (string) file_get_contents($this->log));
        self::assertSame([], self::conversions());
    }

    /** An order is recorded on its first click; a refund of another item carrying another click takes it back. */
    public function testARefundOfAnotherItemReversesTheOrdersSale(): void
    {
        self::recordClick(self::CLICK + 1);
        $second = ['id' => 13003, 'title' => 'Ceramic pour-over dripper', 'quantity' => 1, 'price' => '5.00',
            'properties' => [['name' => 't202subid', 'value' => (string) (self::CLICK + 1)]]];
        $order = self::order();
        $order['line_items'][] = $second;
        $this->deliver('orders/paid', $order);

        $outcome = $this->deliver('refunds/create', ShopifyAdapterTest::refund([
            'refund_line_items' => [['id' => 2, 'line_item' => $second]],
        ]));

        self::assertOutcome(OutcomeKind::REVERSED, 200, $outcome);
        self::assertSame([[(string) self::CLICK, '59.00000'], [(string) self::CLICK, '-20.00000']],
            array_map(static fn (array $r): array => [$r['click_id'], $r['click_payout']], self::conversions()));
    }

    /** Another source's conversion under the same id is not the order. */
    public function testARefundFindsOnlyTheOrdersShopifySale(): void
    {
        self::recordClick(self::CLICK + 1);
        $this->deliver('orders/paid', self::order());
        self::assertTrue(p202RecordLegacyConversion(self::requireScratch(), self::CLICK + 1, 2,
            \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID, [
                'user_id' => self::ACCOUNT, 'source' => 'postback', 'transaction_id' => (string) self::order()['id'],
                'use_pixel_payout' => true, 'payout' => '59.00', 'currency' => 'USD',
            ])['recorded']);

        $outcome = $this->deliver('refunds/create', ShopifyAdapterTest::refund(['refund_line_items' => []]));

        self::assertOutcome(OutcomeKind::REVERSED, 200, $outcome);
        self::assertSame([(string) self::CLICK, (string) (self::CLICK + 1), (string) self::CLICK],
            array_column(self::conversions(), 'click_id'));
    }

    /** gpb.php, run as the server runs it, hands a request with Shopify's headers to shopify.php. */
    public function testGpbHandsShopifyWebhooksToTheShopifyEndpoint(): void
    {
        $shopify = self::runGpb(['HTTP_X_SHOPIFY_TOPIC' => 'orders/paid', 'HTTP_X_SHOPIFY_HMAC_SHA256' => 'bm90LXNpZ25lZA==']);
        $answer = json_decode($shopify, true);
        self::assertIsArray($answer, $shopify);
        self::assertSame('unverified', $answer['outcome'] ?? null, $shopify);
        self::assertSame(403, $answer['code'] ?? null);
        self::assertStringContainsString('Shopify notification from', (string) file_get_contents($this->log) . self::$runnerErr);

        $postback = self::runGpb([]);
        self::assertStringContainsString('SubID not found', $postback, 'any other request is a postback, as before');
    }

    /**
     * shopify.php, run as the server runs it, answers a verified webhook it
     * refuses with a 200 carrying the refusal. The runner's body is empty
     * (php://input under the CLI), so the webhook signs "".
     */
    public function testTheEndpointAnswersAVerifiedRefusalWith200(): void
    {
        $out = self::runGpb([
            'HTTP_X_SHOPIFY_TOPIC' => 'orders/paid',
            'HTTP_X_SHOPIFY_HMAC_SHA256' => ShopifyAdapter::sign('', self::SECRET),
        ], 'tracking202/static/shopify.php');
        $answer = json_decode($out, true);

        self::assertIsArray($answer, $out . self::$runnerErr);
        self::assertSame(['error' => true, 'code' => 200, 'outcome' => 'malformed'],
            array_intersect_key($answer, ['error' => 1, 'code' => 1, 'outcome' => 1]));
        self::assertStringContainsString('is not a JSON object', (string) $answer['msg']);
        self::assertSame([], self::conversions());
    }

    /**
     * shopify.php and gpb.php served by `php -S` over the 202-config.php the
     * integration job writes: the signed body is the one read from
     * php://input, and the status is the one sent on the wire.
     */
    public function testTheServedEndpointsRecordWhatTheRequestBodySays(): void
    {
        $root = dirname(__DIR__, 2);
        if (!is_file($root . '/202-config.php')) {
            self::markTestSkipped('no 202-config.php for the served tree (tests/run-integration-suites.sh writes one)');
        }
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($probe);
        $name = (string) stream_socket_get_name($probe, false);
        $port = (int) substr($name, strrpos($name, ':') + 1);
        fclose($probe);
        $server = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' . $this->log,
                '-S', "127.0.0.1:$port", '-t', $root],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
        );
        self::assertIsResource($server);
        try {
            for ($i = 0; $i < 50; $i++) {
                $socket = @fsockopen('127.0.0.1', $port);
                if ($socket !== false) {
                    fclose($socket);
                    break;
                }
                usleep(100000);
            }
            $post = static function (string $page, InboundRequest $webhook) use ($port): array {
                $headers = [];
                foreach ($webhook->headers as $header => $value) {
                    $headers[] = $header . ': ' . $value;
                }
                $body = @file_get_contents("http://127.0.0.1:$port/tracking202/static/$page", false,
                    stream_context_create(['http' => ['method' => 'POST', 'ignore_errors' => true, 'timeout' => 20,
                        'header' => [...$headers, 'Content-Type: application/json'], 'content' => $webhook->body]]));
                $status = (int) (explode(' ', $http_response_header[0] ?? '')[1] ?? 0);
                $answer = json_decode((string) $body, true);
                self::assertIsArray($answer, (string) $body);

                return [$status, $answer['outcome'] ?? null];
            };

            self::assertSame([200, 'recorded'], $post('shopify.php',
                ShopifyAdapterTest::webhook('orders/paid', self::order())));
            self::assertSame([200, 'reversed'], $post('gpb.php',
                ShopifyAdapterTest::webhook('refunds/create', ShopifyAdapterTest::refund(['refund_line_items' => []]))));
            self::assertSame(['59.00000', '-20.00000'], array_column(self::conversions(), 'click_payout'));

            $pending = ShopifyAdapterTest::refund(['id' => 9100004, 'transactions' => [[
                'id' => 71004, 'kind' => 'refund', 'status' => 'pending', 'amount' => '5.00', 'currency' => 'USD',
            ]]]);
            $settled = ['id' => 71004, 'order_id' => 5550001234567, 'kind' => 'refund',
                'status' => 'success', 'amount' => '5.00', 'currency' => 'USD'];
            self::assertSame([200, 'ignored'], $post('shopify.php', ShopifyAdapterTest::webhook('refunds/create', $pending)));
            self::assertSame([200, 'reversed'], $post('shopify.php', ShopifyAdapterTest::webhook('order_transactions/create', $settled)));
            self::assertSame(['59.00000', '-20.00000', '-5.00000'], array_column(self::conversions(), 'click_payout'));

            // A refund made just now of an order not on file is retried.
            $now = gmdate('Y-m-d\TH:i:s\Z');
            self::assertSame([404, 'nothing_to_reverse'], $post('shopify.php', ShopifyAdapterTest::webhook(
                'refunds/create',
                ShopifyAdapterTest::refund(['id' => 9100009, 'order_id' => 5550009999999, 'created_at' => $now,
                    'processed_at' => $now,
                    'refund_line_items' => [['id' => 1, 'line_item' => self::order()['line_items'][0]]]])
            )));
        } finally {
            proc_terminate($server);
            proc_close($server);
        }
    }

    private static string $runnerErr = '';

    /** @param array<string, string> $server */
    private static function runGpb(array $server, string $page = 'tracking202/static/gpb.php'): string
    {
        $sessions = sys_get_temp_dir() . '/p202-shopify-gpb-' . getmypid();
        if (!is_dir($sessions) && !mkdir($sessions, 0700)) {
            throw new \RuntimeException('could not create ' . $sessions);
        }
        $env = [
            'P202_TEST_REPORT_USER' => (string) self::ACCOUNT,
            'P202_TEST_SESSION_DIR' => $sessions,
            'P202_TEST_GET' => '{}',
            'P202_TEST_POST' => (string) json_encode(['id' => '5550001234567']),
            'P202_TEST_SERVER' => (string) json_encode((object) $server),
        ] + getenv();
        $proc = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', dirname(__DIR__) . '/Setup/fixtures/page-runner.php',
                $page],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $env
        );
        self::assertIsResource($proc);
        $out = (string) stream_get_contents($pipes[1]);
        self::$runnerErr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertNotSame(2, proc_close($proc), 'the runner could not set up: ' . self::$runnerErr);
        ScratchDir::remove($sessions);

        return $out;
    }

    public function testAGetIsRefused(): void
    {
        $signed = ShopifyAdapterTest::webhook('orders/paid', self::order());
        $get = new InboundRequest('GET', '', [], '203.0.113.9', '203.0.113.9', '', $signed->body, $signed->headers);

        self::assertOutcome(OutcomeKind::METHOD_NOT_ALLOWED, 405, $this->receive($get));
    }
}
