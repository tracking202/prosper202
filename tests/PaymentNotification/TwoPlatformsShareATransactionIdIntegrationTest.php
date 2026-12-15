<?php

declare(strict_types=1);

namespace Tests\PaymentNotification;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\ClickRecord;
use Prosper202\Click\MysqlClickRepository;
use Prosper202\Conversion\Ledger\ConversionSource;
use Prosper202\Conversion\Ledger\MatchMethod;
use Prosper202\Database\Connection;
use Prosper202\PaymentNotification\InboundRequest;
use Prosper202\PaymentNotification\JVZoo\JVZooAdapter;
use Prosper202\PaymentNotification\JVZoo\JVZooKey;
use Prosper202\PaymentNotification\JVZoo\JVZooRole;
use Prosper202\PaymentNotification\Outcome;
use Prosper202\PaymentNotification\OutcomeKind;
use Prosper202\PaymentNotification\Receiver;
use Prosper202\PaymentNotification\ProviderReceipt;
use Prosper202\PaymentNotification\Zaxaa\ZaxaaAdapter;
use Prosper202\PaymentNotification\Zaxaa\ZaxaaSignature;

/**
 * Two payment platforms' sales on one click under the same transaction id
 * (X5TX): a Zaxaa ZPN and a JVZoo JVZIPN, through the receivers and the real
 * writer. Each platform's sale is its own, a retry of either is that sale's
 * duplicate, and each refund takes back its own platform's sale; a
 * platform's notification and a postback for the same sale are still one
 * sale. Before, the second platform's sale was the first's duplicate (the
 * same amount, dropped) or a conflict (another), and its refund took back
 * the first platform's sale.
 *
 * @group integration
 */
final class TwoPlatformsShareATransactionIdIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const ACCOUNT = 991501;
    private const CLICK = 99150101;
    private const SECOND_CLICK = 99150102;
    private const CAMPAIGN = 991561;
    private const ZAXAA_KEY = 'zaxaa-X5TX-sig-1';
    private const JVZOO_KEY = 'jvzipn-X5TX-key-1';
    /** A receipt both platforms' formats accept. */
    private const RECEIPT = 'AB12345678CD';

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
        self::user(self::ACCOUNT);
        self::q('INSERT INTO 202_users_pref SET user_id = ' . self::ACCOUNT . ", user_account_currency = 'USD',"
            . ' ' . ZaxaaSignature::COLUMN . ' = ' . self::str(self::ZAXAA_KEY) . ','
            . ' ' . JVZooKey::COLUMN . ' = ' . self::str(self::JVZOO_KEY) . ','
            . ' ' . JVZooRole::ROLELESS_COLUMN . " = 'affiliate'");
        self::q('INSERT INTO 202_aff_campaigns SET aff_campaign_id = ' . self::CAMPAIGN . ', user_id = ' . self::ACCOUNT . ','
            . " aff_network_id = 1, aff_campaign_name = 'x5tx', aff_campaign_url = 'https://example.com/?s=[[subid]]',"
            . " aff_campaign_payout = 30, aff_campaign_time = 1, aff_campaign_foreign_payout = 30, payout_mode = 'accumulate'");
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
        self::clearClicks();
        foreach ([self::CLICK, self::SECOND_CLICK] as $click) {
            (new MysqlClickRepository(new Connection($db)))->recordClick(new ClickRecord(
                clickId: $click,
                userId: self::ACCOUNT,
                clickTime: time() - 600,
                affCampaignId: self::CAMPAIGN,
                clickPayout: '30.00',
                recordsCampaignRows: false,
            ));
        }
        $this->log = (string) tempnam(sys_get_temp_dir(), 'p202-x5tx-log');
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

    public function testEachPlatformsSaleIsItsOwnAndARetryOfEitherIsItsDuplicate(): void
    {
        self::assertOutcome(OutcomeKind::RECORDED, $this->zaxaa('SALE', '47.00'));
        self::assertOutcome(OutcomeKind::RECORDED, $this->jvzoo('SALE', '47.00'));

        self::assertOutcome(OutcomeKind::DUPLICATE, $this->zaxaa('SALE', '47.00'));
        self::assertOutcome(OutcomeKind::DUPLICATE, $this->jvzoo('SALE', '47.00'));
        // Each is compared with its own sale: another amount is refused naming it.
        $changed = $this->jvzoo('SALE', '50.00');
        self::assertOutcome(OutcomeKind::CONFLICT, $changed);
        self::assertStringContainsString('at 47; this notification states 50.00', $changed->message);

        self::assertSame([
            ['source' => 'zaxaa', 'dedupe_key' => 'tx:' . self::RECEIPT, 'click_payout' => '47.00000', 'reverses' => null],
            ['source' => 'jvzoo', 'dedupe_key' => 'ptx:jvzoo:' . self::RECEIPT, 'click_payout' => '47.00000', 'reverses' => null],
        ], array_map(static function (array $row): array {
            unset($row['conv_id']);

            return $row;
        }, self::rows()));
        self::assertSame('94.00000', self::clickPayout());
    }

    public function testASecondPlatformsSaleOfAnotherAmountIsRecorded(): void
    {
        self::assertOutcome(OutcomeKind::RECORDED, $this->jvzoo('SALE', '47.00'));
        self::assertOutcome(OutcomeKind::RECORDED, $this->zaxaa('SALE', '30.00'));

        self::assertSame(['47.00000', '30.00000'], array_column(self::rows(), 'click_payout'));
        self::assertSame(['tx:' . self::RECEIPT, 'ptx:zaxaa:' . self::RECEIPT], array_column(self::rows(), 'dedupe_key'));
    }

    public function testEachRefundTakesBackItsOwnPlatformsSale(): void
    {
        $this->zaxaa('SALE', '47.00');
        $this->jvzoo('SALE', '30.00');
        [$zaxaaSale, $jvzooSale] = array_column(self::rows(), 'conv_id');

        self::assertOutcome(OutcomeKind::REVERSED, $this->jvzoo('RFND', '-30.00'));
        $rows = self::rows();
        self::assertSame($jvzooSale, $rows[2]['reverses']);
        self::assertSame(['jvzoo', '-30.00000'], [$rows[2]['source'], $rows[2]['click_payout']]);
        self::assertSame('47.00000', self::clickPayout());
        self::assertOutcome(OutcomeKind::DUPLICATE, $this->jvzoo('RFND', '-30.00'));

        self::assertOutcome(OutcomeKind::REVERSED, $this->zaxaa('REFUND', '47.00'));
        $rows = self::rows();
        self::assertSame($zaxaaSale, $rows[3]['reverses']);
        self::assertSame(['zaxaa', '-47.00000'], [$rows[3]['source'], $rows[3]['click_payout']]);
        self::assertSame('0.00000', self::clickPayout());
    }

    /** A refund stating more than its sale is capped at its own platform's sale, not the other's. */
    public function testARefundIsCappedAtItsOwnPlatformsSale(): void
    {
        $this->jvzoo('SALE', '47.00');
        $this->zaxaa('SALE', '30.00');

        $refund = $this->zaxaa('REFUND', '40.00');
        self::assertOutcome(OutcomeKind::REVERSED, $refund);
        self::assertStringContainsString('by 30, the whole sale: this REFUND states 40.00', $refund->message);
        self::assertSame('-30.00000', self::rows()[2]['click_payout']);
        self::assertSame('47.00000', self::clickPayout());
    }

    /** The first platform's refund, sent before the second platform's sale, still names its own. */
    public function testARefundOfTheSecondPlatformsSaleLeavesTheFirstStanding(): void
    {
        $this->zaxaa('SALE', '47.00');
        $this->jvzoo('SALE', '47.00');
        self::assertOutcome(OutcomeKind::REVERSED, $this->jvzoo('RFND', '-47.00'));
        // The Zaxaa sale is not reversed, so its own refund still takes it back.
        self::assertOutcome(OutcomeKind::REVERSED, $this->zaxaa('REFUND', '47.00'));
        self::assertSame('0.00000', self::clickPayout());
        self::assertCount(4, self::rows());
    }

    /** A platform's notification and a postback for its sale are still one sale. */
    public function testAPostbackAfterTheNotificationIsItsDuplicate(): void
    {
        self::assertOutcome(OutcomeKind::RECORDED, $this->jvzoo('SALE', '47.00'));
        self::assertSame('duplicate', self::postback('47.00')['reason']);
        self::assertCount(1, self::rows());
    }

    public function testANotificationAfterThePostbackIsItsDuplicateAndItsRefundTakesItBack(): void
    {
        self::assertTrue(self::postback('47.00')['recorded']);
        self::assertOutcome(OutcomeKind::DUPLICATE, $this->zaxaa('SALE', '47.00'));
        // Its refund takes back the postback's row, the sale it merged with.
        self::assertOutcome(OutcomeKind::REVERSED, $this->zaxaa('REFUND', '47.00'));

        $rows = self::rows();
        self::assertSame(['postback', 'zaxaa'], array_column($rows, 'source'));
        self::assertSame($rows[0]['conv_id'], $rows[1]['reverses']);
    }

    private function pair(bool $enabled = true): int
    {
        $url = 'https://maxx.example.test/hooks';
        foreach ([$url, 'https://ordinary.example.test/'] as $i => $target) {
            self::q('INSERT INTO 202_ltv_webhooks SET user_id=' . self::ACCOUNT . ", webhook_secret='fake',
                webhook_url='$target',created_at=1,updated_at=1");
            if (!$i) {
                $hook = self::requireScratch()->insert_id;
            }
        }
        $config = ['hook_url' => $url, 'enabled_events' => ['*']];
        if ($enabled) {
            $config['paid_confirmation_v1'] = true;
        }
        $state = json_encode(['webhook_id' => $hook, 'config' => $config], JSON_THROW_ON_ERROR);
        self::q("UPDATE 202_users_pref SET lpo_status='active',lpo_bridge_config=" . self::str($state)
            . ' WHERE user_id=' . self::ACCOUNT);
        return $hook;
    }

    private function deliveries(): array
    {
        return self::requireScratch()->query('SELECT webhook_id, event_name, payload FROM 202_ltv_webhook_deliveries
            WHERE user_id=' . self::ACCOUNT . ' ORDER BY delivery_id')->fetch_all(MYSQLI_ASSOC);
    }

    private function dispatch(): array
    {
        $sent = [];
        \Prosper202\Ltv\WebhookDispatcher::runExclusive(new Connection(self::requireScratch()), time() + 10,
            static function (array $row) use (&$sent): array {
                if ((int) $row['user_id'] === self::ACCOUNT) {
                    $sent[] = $row['event_name'];
                }
                return [true, 204, ''];
            });
        return $sent;
    }

    public function testVerifiedProviderConfirmsAnAlreadyDeliveredGenericOrderOnlyToMaxx(): void
    {
        $hook = $this->pair();
        self::assertTrue(self::postback('47.00')['recorded']);
        self::assertSame(['conversion.recorded', 'conversion.recorded'], $this->dispatch());
        self::assertOutcome(OutcomeKind::CONFLICT, $this->zaxaa('SALE', '48.00'));
        self::assertCount(2, $this->deliveries());
        self::assertOutcome(OutcomeKind::DUPLICATE, $this->zaxaa('SALE', '47.00'));
        self::assertOutcome(OutcomeKind::DUPLICATE, $this->zaxaa('SALE', '47.00'));
        self::assertCount(1, self::rows());
        $queued = $this->deliveries();
        self::assertCount(3, $queued, (string) file_get_contents($this->log));
        self::assertSame($hook, (int) $queued[2]['webhook_id']);
        $first = json_decode($queued[0]['payload'], true);
        $second = json_decode($queued[2]['payload'], true);
        self::assertNotSame($first['id'], $second['id']);
        self::assertFalse($first['data']['payload']['paid_order']);
        self::assertTrue($second['data']['payload']['paid_order']);
        foreach (['idempotency_key', 'transaction_id', 'campaign_id', 'click_id', 'conv_id'] as $key) {
            self::assertSame($first['data']['payload'][$key], $second['data']['payload'][$key]);
        }
        self::assertSame(['conversion.paid_confirmed'], $this->dispatch());
        self::assertOutcome(OutcomeKind::DUPLICATE, $this->zaxaa('SALE', '47.00'));
        self::assertCount(3, $this->deliveries());
    }

    public function testOneReceiptCannotConfirmTwoGenericSalesOnDifferentClicks(): void
    {
        $this->pair();
        self::assertTrue(self::postback('47.00')['recorded']);
        self::assertTrue(self::postback('47.00', click: self::SECOND_CLICK)['recorded']);
        self::assertOutcome(OutcomeKind::DUPLICATE, $this->zaxaa('SALE', '47.00'));
        self::assertOutcome(OutcomeKind::DUPLICATE, $this->zaxaa('SALE', '47.00'));
        self::assertOutcome(OutcomeKind::CONFLICT, $this->zaxaa('SALE', '47.00', self::SECOND_CLICK));
        self::assertSame(1, count(array_filter($this->dispatch(), static fn ($event) => $event === 'conversion.paid_confirmed')));
        $rows = self::$db->query('SELECT source, maxx_paid_confirmed FROM 202_conversion_logs WHERE user_id = ' . self::ACCOUNT
            . ' ORDER BY click_id')->fetch_all(MYSQLI_ASSOC);
        self::assertSame(['postback', 'postback'], array_column($rows, 'source'));
        self::assertSame([1, 2], array_map('intval', array_column($rows, 'maxx_paid_confirmed')));

        // Another provider really did make a distinct payment with its own receipt.
        self::assertOutcome(OutcomeKind::DUPLICATE, $this->jvzoo('SALE', '47.00', click: self::SECOND_CLICK));
        self::assertSame(['conversion.paid_confirmed'], $this->dispatch());
    }

    public function testProviderFirstReceiptCannotConfirmAGenericSaleOnAnotherClick(): void
    {
        $this->pair();
        self::assertOutcome(OutcomeKind::RECORDED, $this->jvzoo('SALE', '47.00'));
        self::assertTrue(self::postback('47.00', click: self::SECOND_CLICK)['recorded']);
        self::assertOutcome(OutcomeKind::CONFLICT, $this->jvzoo('SALE', '47.00', click: self::SECOND_CLICK));
        self::assertNotContains('conversion.paid_confirmed', $this->dispatch());

        // The pre-upgrade ledger's provider sale also establishes ownership.
        self::q('DELETE FROM 202_provider_receipt_claims WHERE user_id = ' . self::ACCOUNT);
        self::assertOutcome(OutcomeKind::CONFLICT, $this->jvzoo('SALE', '47.00', click: self::SECOND_CLICK));
        self::assertOutcome(OutcomeKind::DUPLICATE, $this->jvzoo('SALE', '47.00'));
        self::assertSame([], $this->dispatch());
    }

    public function testGenericFirstReceiptCannotRecordAProviderSaleOnAnotherClick(): void
    {
        $this->pair();
        self::assertTrue(self::postback('47.00')['recorded']);
        self::assertOutcome(OutcomeKind::DUPLICATE, $this->jvzoo('SALE', '47.00'));
        self::assertOutcome(OutcomeKind::CONFLICT, $this->jvzoo('SALE', '47.00', click: self::SECOND_CLICK));
        self::assertSame(1, (int) self::$db->query('SELECT COUNT(*) FROM 202_conversion_logs WHERE user_id = ' . self::ACCOUNT)->fetch_row()[0]);
        self::assertSame(['postback'], array_column(self::rows(), 'source'));
    }

    public function testAValidGenericPaymentOwnsTheReceiptWithoutAPairedMaxxReceiver(): void
    {
        self::assertTrue(self::postback('47.00')['recorded']);
        self::assertOutcome(OutcomeKind::DUPLICATE, $this->jvzoo('SALE', '47.00'));
        $this->pair();
        self::assertOutcome(OutcomeKind::CONFLICT, $this->jvzoo('SALE', '47.00', click: self::SECOND_CLICK));
        self::assertSame(['postback'], array_column(self::rows(), 'source'));
        self::assertSame([], $this->dispatch());
    }

    public function testAConcurrentConfirmationWaitsForReceiptOwnershipAcrossClickLocks(): void
    {
        $this->pair();
        $first = self::postback('47.00');
        self::assertTrue($first['recorded']);
        self::assertTrue(self::postback('47.00', click: self::SECOND_CLICK)['recorded']);
        $holder = new \mysqli(
            (string) getenv('P202_TEST_DB_HOST'),
            (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: ''),
            (string) getenv('P202_TEST_DB_NAME'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
        $conn = new Connection($holder);
        $child = null;
        $pipes = [];
        try {
            (new \Prosper202\Conversion\Ledger\MysqlConversionLedger($conn))->clickTransaction(self::CLICK, self::ACCOUNT,
                static function (?array $visit) use ($conn, $first, &$child, &$pipes): void {
                    self::assertNotNull($visit);
                    (new ProviderReceipt(ConversionSource::JVZOO, self::RECEIPT, null))->claim($conn, self::ACCOUNT, self::CLICK, $first['conv_id']);
                    $child = proc_open([PHP_BINARY, __DIR__ . '/fixtures/receipt-notification-runner.php'],
                        [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
                    self::assertIsResource($child);
                    $fields = JVZooAdapterTest::sale([
                        'ctransaction' => 'SALE', 'caffitid' => (string) self::SECOND_CLICK, 'ctransreceipt' => self::RECEIPT,
                        'ctransamount' => '47.00', 'ctranstime' => (string) time(),
                    ]);
                    fwrite($pipes[0], json_encode(JVZooAdapterTest::signed($fields, self::JVZOO_KEY), JSON_THROW_ON_ERROR));
                    fclose($pipes[0]);

                    stream_set_timeout($pipes[1], 8);
                    $thread = trim((string) fgets($pipes[1]));
                    self::assertMatchesRegularExpression('/\A[1-9][0-9]*\z/', $thread);
                    $deadline = microtime(true) + 8;
                    do {
                        $waiting = self::$db->query('SELECT COUNT(*) FROM information_schema.INNODB_TRX'
                            . " WHERE trx_mysql_thread_id = $thread AND trx_state = 'LOCK WAIT'");
                        if ((int) $waiting->fetch_row()[0] === 1) {
                            return;
                        }
                        usleep(250000);
                    } while (microtime(true) < $deadline);
                    self::fail('The second provider notification did not wait for the other click’s receipt claim.');
                });
            self::assertSame('CONFLICT', trim((string) fgets($pipes[1])));
            self::assertNotContains('conversion.paid_confirmed', $this->dispatch());
        } finally {
            $holder->close();
            if (is_resource($child)) {
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($child);
            }
        }
    }

    public function testEnablingConfirmationCannotRecreditAnEarlierSale(): void
    {
        $hook = $this->pair(false);
        self::assertTrue(self::postback('47.00')['recorded']);
        self::assertCount(2, $this->dispatch());
        $state = json_encode(['webhook_id' => $hook, 'config' => [
            'hook_url' => 'https://maxx.example.test/hooks', 'enabled_events' => ['*'], 'paid_confirmation_v1' => true,
        ]], JSON_THROW_ON_ERROR);
        self::q('UPDATE 202_users_pref SET lpo_bridge_config=' . self::str($state) . ' WHERE user_id=' . self::ACCOUNT);
        self::assertOutcome(OutcomeKind::DUPLICATE, $this->zaxaa('SALE', '47.00'));
        self::assertSame([], $this->dispatch());
        self::assertCount(1, self::rows());
    }

    public function testDisconnectAfterVisitReadStopsConfirmation(): void
    {
        $other = new \mysqli(
            (string) getenv('P202_TEST_DB_HOST'),
            (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: ''),
            (string) getenv('P202_TEST_DB_NAME'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
        try {
            $hook = $this->pair();
            self::assertTrue(self::postback('47.00')['recorded']);
            self::assertCount(2, $this->dispatch());
            self::assertOutcome(OutcomeKind::DUPLICATE, $this->zaxaa('SALE', '47.00'));
            $delivery = $this->deliveries()[2] + ['user_id' => self::ACCOUNT, 'webhook_url' => 'https://maxx.example.test/hooks'];
            $id = (int) self::rows()[0]['conv_id'];
            foreach (['pairing', 'hook'] as $withdraw) {
                $conn = new Connection(self::requireScratch());
                (new \Prosper202\Conversion\Ledger\MysqlConversionLedger($conn))->clickTransaction(
                    self::CLICK, self::ACCOUNT,
                    static function (?array $visit) use ($conn, $other, $withdraw, $delivery, $hook, $id): void {
                        self::assertNotNull($visit);
                        $other->query($withdraw === 'pairing'
                            ? "UPDATE 202_users_pref SET lpo_status='inactive' WHERE user_id=" . self::ACCOUNT
                            : "UPDATE 202_ltv_webhooks SET subscribed_events='conversion.recorded' WHERE webhook_id=$hook");
                        self::assertSame(1, $other->affected_rows);
                        self::assertFalse(\Prosper202\Bridge\PaidConfirmation::canSend($conn, $delivery, $id, self::CLICK));
                    }
                );
                self::q("UPDATE 202_users_pref SET lpo_status='active' WHERE user_id=" . self::ACCOUNT);
            }
            self::assertSame([], $this->dispatch());
        } finally {
            $other->close();
        }
    }

    public function testVerifiedFirstNeedsNoConfirmation(): void
    {
        $this->pair();
        self::assertOutcome(OutcomeKind::RECORDED, $this->zaxaa('SALE', '47.00'));
        self::assertSame('duplicate', self::postback('47.00')['reason']);
        self::assertOutcome(OutcomeKind::DUPLICATE, $this->zaxaa('SALE', '47.00'));
        self::assertCount(2, $this->deliveries());
        self::assertTrue(json_decode($this->deliveries()[0]['payload'], true)['data']['payload']['paid_order']);
    }

    public function testWildcardAloneDoesNotEnableConfirmation(): void
    {
        $this->pair(false);
        self::postback('47.00');
        self::assertOutcome(OutcomeKind::DUPLICATE, $this->zaxaa('SALE', '47.00'));
        self::assertCount(2, $this->deliveries());
    }

    public function testARefundCancelsPendingConfirmation(): void
    {
        $this->pair();
        self::postback('47.00');
        $this->zaxaa('SALE', '47.00');
        self::assertCount(3, $this->deliveries());
        self::assertOutcome(OutcomeKind::REVERSED, $this->zaxaa('REFUND', '47.00'));
        self::assertNotContains('conversion.paid_confirmed', $this->dispatch());
        self::assertOutcome(OutcomeKind::CONFLICT, $this->zaxaa('SALE', '47.00'));
    }

    public function testRefusalAfterEnqueueStopsBothMaxxDeliveries(): void
    {
        $this->pair();
        self::postback('47.00');
        $this->zaxaa('SALE', '47.00');
        self::assertCount(3, $this->deliveries());
        self::q('UPDATE 202_conversion_logs SET consent_withheld=1 WHERE click_id=' . self::CLICK);
        self::assertSame(['conversion.recorded'], $this->dispatch());
    }

    public function testHistoricalProviderUnitAfterAccountCurrencyChanges(): void
    {
        $this->pair();
        $eventTime = time() - 300;
        self::assertTrue(self::postback('47.00', $eventTime)['recorded']);
        self::assertSame(['conversion.recorded', 'conversion.recorded'], $this->dispatch());

        require_once __DIR__ . '/../../202-config/functions-account-ui.php';
        \p202_account_save_currency(new Connection(self::requireScratch()), self::ACCOUNT, 'EUR', 'USD',
            static fn (string $currency, string $payout): array => ['exchange_payout' => (float) $payout * .9]);
        self::assertOutcome(OutcomeKind::DUPLICATE, $this->jvzoo('SALE', '47.00', $eventTime));
        self::assertCount(1, self::rows());
        self::assertSame(['conversion.paid_confirmed'], $this->dispatch());
    }

    public function testLegacyProviderCreditCannotOutliveBanditSharedMarkers(): void
    {
        $this->pair();
        $eventTime = time() - 31 * 86400;
        self::q('UPDATE 202_clicks SET click_time=' . ($eventTime - 60) . ' WHERE user_id=' . self::ACCOUNT . ' AND click_id=' . self::CLICK);
        self::assertTrue(self::postback('47.00', $eventTime)['recorded']);
        self::assertSame(['conversion.recorded', 'conversion.recorded'], $this->dispatch());
        self::assertOutcome(OutcomeKind::DUPLICATE, $this->zaxaa('SALE', '47.00'));
        self::assertCount(1, self::rows());
        self::assertSame([], $this->dispatch());
    }

    private function zaxaa(string $type, string $amount, int $click = self::CLICK): Outcome
    {
        $fields = ZaxaaAdapterTest::sale([
            'trans_type' => $type, 'trans_receipt' => self::RECEIPT, 'trans_amount' => $amount,
            'trans_date' => gmdate('Y-m-d H:i:s') . ' UTC',
        ]);
        $fields['products'][0]['custom'] = (string) $click;
        $fields['products'][0]['amount'] = $amount;
        $body = ZaxaaAdapterTest::signed($fields, self::ZAXAA_KEY);
        $request = new InboundRequest('POST', 'application/x-www-form-urlencoded', $body, '203.0.113.9', '203.0.113.9', 'Zaxaa ZPN');

        return (new Receiver(new ZaxaaAdapter(), self::requireScratch()))->receive($request);
    }

    private function jvzoo(string $type, string $amount, ?int $time = null, int $click = self::CLICK): Outcome
    {
        $fields = JVZooAdapterTest::sale([
            'ctransaction' => $type, 'caffitid' => (string) $click, 'ctransreceipt' => self::RECEIPT,
            'ctransamount' => $amount, 'ctranstime' => (string) ($time ?? time()),
        ]);
        $body = JVZooAdapterTest::signed($fields, self::JVZOO_KEY);
        $request = new InboundRequest('POST', 'application/x-www-form-urlencoded', $body, '203.0.113.9', '203.0.113.9', 'JVZoo IPN');

        return (new Receiver(new JVZooAdapter(JVZooRole::AFFILIATE), self::requireScratch()))->receive($request);
    }

    /**
     * A network's postback for the sale: names the id, no platform.
     *
     * @return array<string, mixed>
     */
    private static function postback(string $amount, ?int $time = null, int $click = self::CLICK): array
    {
        return p202RecordLegacyConversion(self::requireScratch(), $click, 2, MatchMethod::CLICK_ID, [
            'user_id' => self::ACCOUNT, 'source' => 'postback', 'transaction_id' => self::RECEIPT,
            'use_pixel_payout' => true, 'payout' => $amount,
        ] + ($time === null ? [] : ['conv_time' => $time]));
    }

    /** @return list<array<string, string|null>> */
    private static function rows(): array
    {
        $result = self::requireScratch()->query('SELECT conv_id, source, dedupe_key, click_payout,'
            . ' reverses_conv_id AS reverses FROM 202_conversion_logs WHERE click_id = ' . self::CLICK . ' ORDER BY conv_id');
        self::assertInstanceOf(\mysqli_result::class, $result);
        return $result->fetch_all(MYSQLI_ASSOC);
    }

    private static function clickPayout(): string
    {
        $result = self::requireScratch()->query('SELECT click_payout FROM 202_clicks WHERE click_id = ' . self::CLICK
            . ' ORDER BY click_time DESC LIMIT 1');
        self::assertInstanceOf(\mysqli_result::class, $result);

        return (string) $result->fetch_row()[0];
    }

    private static function assertOutcome(OutcomeKind $kind, Outcome $outcome): void
    {
        self::assertSame($kind, $outcome->kind, $outcome->message);
    }

    private static function clearClicks(): void
    {
        $clicks = self::CLICK . ', ' . self::SECOND_CLICK;
        self::q("DELETE FROM 202_attribution_pending WHERE conv_id IN (SELECT conv_id FROM 202_conversion_logs WHERE click_id IN ($clicks))");
        self::q('DELETE FROM 202_ltv_webhook_deliveries WHERE user_id=' . self::ACCOUNT);
        self::q('DELETE FROM 202_ltv_webhooks WHERE user_id=' . self::ACCOUNT);
        self::q('DELETE FROM 202_currency_changes WHERE user_id=' . self::ACCOUNT);
        self::q("UPDATE 202_users_pref SET lpo_status='inactive', lpo_bridge_config=NULL, user_account_currency='USD' WHERE user_id=" . self::ACCOUNT);
        self::q("DELETE FROM 202_conversion_logs WHERE click_id IN ($clicks)");
        self::q("DELETE FROM 202_provider_receipt_claims WHERE user_id = " . self::ACCOUNT);
        foreach (self::CLICK_TABLES as $table) {
            self::q("DELETE FROM $table WHERE click_id IN ($clicks)");
        }
    }

    private static function cleanUp(): void
    {
        self::clearClicks();
        self::q('DELETE FROM 202_aff_campaigns WHERE user_id = ' . self::ACCOUNT);
        self::q('DELETE FROM 202_users_pref WHERE user_id = ' . self::ACCOUNT);
        self::q('DELETE FROM 202_users WHERE user_id = ' . self::ACCOUNT);
    }
}
