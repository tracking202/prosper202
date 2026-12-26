<?php

declare(strict_types=1);

namespace Tests\PaymentNotification;

use PHPUnit\Framework\TestCase;
use Prosper202\Bridge\EventBridge;
use Prosper202\Bridge\PaidConfirmation;
use Prosper202\Click\ClickRecord;
use Prosper202\Click\MysqlClickRepository;
use Prosper202\Conversion\Ledger\ConversionSource;
use Prosper202\Conversion\Ledger\MatchMethod;
use Prosper202\Conversion\Ledger\RowCurrency;
use Prosper202\Database\Connection;
use Prosper202\Ltv\MysqlWebhookRepository;
use Prosper202\Ltv\WebhookDispatcher;
use Prosper202\PaymentNotification\InboundRequest;
use Prosper202\PaymentNotification\JVZoo\JVZooAdapter;
use Prosper202\PaymentNotification\JVZoo\JVZooKey;
use Prosper202\PaymentNotification\JVZoo\JVZooRole;
use Prosper202\PaymentNotification\Outcome;
use Prosper202\PaymentNotification\OutcomeKind;
use Prosper202\PaymentNotification\Receiver;
use Prosper202\PaymentNotification\ProviderReceipt;
use Prosper202\PaymentNotification\ProviderReceiptConflict;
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
    private const SHARED_ACCOUNT = 991502;
    private const SHARED_CLICK = 99150201;
    private const SHARED_CAMPAIGN = 991562;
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

    public static function sharedPostbackOwners(): iterable
    {
        yield 'JVZoo first' => [true];
        yield 'Zaxaa first' => [false];
    }

    /** @dataProvider sharedPostbackOwners */
    public function testAClaimedPostbackCannotBeTakenByAnotherProvider(bool $jvzooFirst): void
    {
        $this->pair();
        self::assertTrue(self::postback('47.00')['recorded']);
        $first = fn () => $jvzooFirst ? $this->jvzoo('SALE', '47.00') : $this->zaxaa('SALE', '47.00');
        $second = fn () => $jvzooFirst ? $this->zaxaa('SALE', '47.00') : $this->jvzoo('SALE', '47.00');
        $refund = fn () => $jvzooFirst ? $this->zaxaa('REFUND', '47.00') : $this->jvzoo('RFND', '-47.00');
        self::assertOutcome(OutcomeKind::DUPLICATE, $first());
        self::assertOutcome(OutcomeKind::NOTHING_TO_REVERSE, $refund());
        self::assertSame('47.00000', self::clickPayout());
        self::assertOutcome(OutcomeKind::RECORDED, $second());
        self::assertOutcome(OutcomeKind::DUPLICATE, $second());
        self::assertSame('94.00000', self::clickPayout());
        self::assertOutcome(OutcomeKind::REVERSED, $refund());
        self::assertOutcome(OutcomeKind::DUPLICATE, $refund());
        $rows = self::rows();
        self::assertCount(3, $rows);
        self::assertSame($rows[1]['conv_id'], $rows[2]['reverses']);
        self::assertSame('47.00000', self::clickPayout());
        self::assertContains('conversion.paid_confirmed', $this->dispatch());
    }

    /** @dataProvider sharedPostbackOwners */
    public function testTheFirstVerifiedRefundReservesItsPostbackAcrossOtherSales(bool $jvzooFirst): void
    {
        $this->pair();
        self::assertTrue(self::postback('47.00')['recorded']);
        $refund = fn () => $jvzooFirst ? $this->jvzoo('RFND', '-47.00') : $this->zaxaa('REFUND', '47.00');
        self::assertOutcome(OutcomeKind::REVERSED, $refund());
        self::assertOutcome(OutcomeKind::RECORDED, $jvzooFirst ? $this->zaxaa('SALE', '47.00') : $this->jvzoo('SALE', '47.00'));
        self::assertOutcome(OutcomeKind::CONFLICT, $jvzooFirst ? $this->jvzoo('SALE', '47.00') : $this->zaxaa('SALE', '47.00'));
        self::assertOutcome(OutcomeKind::DUPLICATE, $refund());
        $rows = self::rows();
        self::assertCount(3, $rows);
        self::assertSame($rows[0]['conv_id'], $rows[1]['reverses']);
        self::assertSame('47.00000', self::clickPayout());
        self::assertNotContains('conversion.paid_confirmed', $this->dispatch());
    }

    private function pair(bool $enabled = true, int $account = self::ACCOUNT): int
    {
        $url = 'https://maxx.example.test/hooks';
        foreach ([$url, 'https://ordinary.example.test/'] as $i => $target) {
            self::q('INSERT INTO 202_ltv_webhooks SET user_id=' . $account . ", webhook_secret='fake',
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
            . ' WHERE user_id=' . $account);
        return $hook;
    }

    private function deliveries(int $account = self::ACCOUNT): array
    {
        return self::requireScratch()->query('SELECT endpoint_id AS webhook_id, event_name, payload FROM 202_outbox
            WHERE user_id=' . $account . ' ORDER BY delivery_id')->fetch_all(MYSQLI_ASSOC);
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

    /** @return iterable<string, array{string, string, string, bool}> */
    public static function confirmationWriteFailures(): iterable
    {
        yield 'the confirmation delivery fails' => [
            'INSERT', '202_outbox', "NEW.event_name = 'conversion.paid_confirmed'", true,
        ];
        yield 'the queued state update fails after the delivery insert' => [
            'UPDATE', '202_conversion_logs', 'NEW.maxx_paid_confirmed = 1 AND OLD.maxx_paid_confirmed = 2', true,
        ];
        yield 'the durable claim fails' => [
            'INSERT', '202_provider_receipt_claims', 'NEW.user_id = ' . self::ACCOUNT, false,
        ];
    }

    /** @dataProvider confirmationWriteFailures */
    public function testTransientConfirmationFailureCanBeRetriedOnTheOriginalSale(
        string $operation,
        string $table,
        string $condition,
        bool $claimSurvives,
    ): void {
        $this->pair();
        self::assertTrue(self::postback('47.00')['recorded']);
        self::q("CREATE TRIGGER fixture_x5tx_confirmation_failure BEFORE $operation ON $table FOR EACH ROW
            BEGIN IF $condition THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The confirmation fixture cannot write'; END IF; END");
        try {
            self::assertOutcome(OutcomeKind::FAILED, $this->zaxaa('SALE', '47.00'));
            $claims = self::$db->query('SELECT COUNT(*) FROM 202_provider_receipt_claims WHERE user_id=' . self::ACCOUNT);
            self::assertSame((int) $claimSurvives, (int) $claims->fetch_row()[0]);
            self::assertSame(['conversion.recorded', 'conversion.recorded'], array_column($this->deliveries(), 'event_name'));
            self::assertOutcome($claimSurvives ? OutcomeKind::CONFLICT : OutcomeKind::FAILED,
                $this->zaxaa('SALE', '47.00', self::SECOND_CLICK));
        } finally {
            self::q('DROP TRIGGER fixture_x5tx_confirmation_failure');
        }
        if ($claimSurvives) {
            self::assertOutcome(OutcomeKind::CONFLICT, $this->zaxaa('SALE', '47.00', self::SECOND_CLICK));
        }
        self::assertOutcome(OutcomeKind::DUPLICATE, $this->zaxaa('SALE', '47.00'));
        self::assertOutcome(OutcomeKind::CONFLICT, $this->zaxaa('SALE', '47.00', self::SECOND_CLICK));
        self::assertOutcome(OutcomeKind::DUPLICATE, $this->zaxaa('SALE', '47.00'));
        self::assertSame(['conversion.recorded', 'conversion.recorded', 'conversion.paid_confirmed'], array_column($this->deliveries(), 'event_name'));
    }

    public function testAHistoricalGenericSaleReservesTheReceiptWithoutReplayCredit(): void
    {
        self::assertTrue(self::postback('47.00')['recorded']);
        self::q('UPDATE 202_conversion_logs SET currency_basis=' . RowCurrency::BASIS_UPGRADE . ' WHERE click_id=' . self::CLICK);
        $this->pair();
        self::assertOutcome(OutcomeKind::DUPLICATE, $this->jvzoo('SALE', '47.00'));
        self::assertOutcome(OutcomeKind::CONFLICT, $this->jvzoo('SALE', '47.00', click: self::SECOND_CLICK));
        self::assertSame([], $this->deliveries());
        self::assertSame(['postback'], array_column(self::rows(), 'source'));
    }

    public function testEquivalentPaymentFormatsBothKeepTheSameReceiptOwner(): void
    {
        $this->pair();
        self::assertTrue(self::postback('47.00')['recorded']);
        self::assertOutcome(OutcomeKind::DUPLICATE, $this->zaxaa('SALE', '47.00'));
        self::assertOutcome(OutcomeKind::DUPLICATE, $this->zaxaa('SALE', '47.0'));
        $aliases = self::$db->query('SELECT payment_hash, receipt_hash FROM 202_provider_payment_aliases WHERE user_id=' . self::ACCOUNT);
        $rows = $aliases->fetch_all(MYSQLI_ASSOC);
        self::assertCount(2, array_unique(array_column($rows, 'payment_hash')));
        self::assertSame([hash('sha256', self::RECEIPT)], array_values(array_unique(array_column($rows, 'receipt_hash'))));
        self::assertSame(1, count(array_filter($this->dispatch(), static fn ($event) => $event === 'conversion.paid_confirmed')));
    }

    public function testASecondSignedIdentityCannotBeBoundToAnotherReceipt(): void
    {
        $first = self::postback('47.00');
        $second = self::postback('47.00', click: self::SECOND_CLICK);
        self::assertTrue($first['recorded']);
        self::assertTrue($second['recorded']);
        $conn = new Connection(self::requireScratch());
        foreach (['fixture-payment-first', 'fixture-payment-alias'] as $identity) {
            $conn->transaction(static fn () => (new ProviderReceipt(ConversionSource::ZAXAA, self::RECEIPT, $identity))
                ->claim($conn, self::ACCOUNT, self::CLICK, $first['conv_id']));
        }

        $this->expectException(ProviderReceiptConflict::class);
        $conn->transaction(static fn () => (new ProviderReceipt(ConversionSource::ZAXAA, 'other-fixture-receipt', 'fixture-payment-alias'))
            ->claim($conn, self::ACCOUNT, self::SECOND_CLICK, $second['conv_id']));
    }

    public static function sharedCredentialArrivalOrders(): iterable
    {
        yield 'generic sale first' => [true];
        yield 'provider sale first' => [false];
    }

    /** @dataProvider sharedCredentialArrivalOrders */
    public function testSharedVerificationDoesNotEarnPaidCreditInEitherArrivalOrder(bool $genericFirst): void
    {
        try {
            self::user(self::SHARED_ACCOUNT);
            self::q('INSERT INTO 202_users_pref SET user_id=' . self::SHARED_ACCOUNT . ", user_account_currency='USD', "
                . ZaxaaSignature::COLUMN . '=' . self::str(self::ZAXAA_KEY));
            self::q('INSERT INTO 202_aff_campaigns SET aff_campaign_id=' . self::SHARED_CAMPAIGN . ', user_id=' . self::SHARED_ACCOUNT
                . ", aff_network_id=1, aff_campaign_name='shared', aff_campaign_url='https://example.test/', aff_campaign_time=1,"
                . " aff_campaign_payout=30, aff_campaign_foreign_payout=30, payout_mode='accumulate'");
            $this->pair(account: self::SHARED_ACCOUNT);
            (new MysqlClickRepository(new Connection(self::requireScratch())))->recordClick(new ClickRecord(
                clickId: self::SHARED_CLICK,
                userId: self::SHARED_ACCOUNT,
                clickTime: time() - 600,
                affCampaignId: self::SHARED_CAMPAIGN,
                clickPayout: '30.00',
                recordsCampaignRows: false,
            ));
            $this->pair();
            if ($genericFirst) {
                self::assertTrue(self::postback('47.00')['recorded']);
            }
            self::assertOutcome($genericFirst ? OutcomeKind::DUPLICATE : OutcomeKind::RECORDED, $this->zaxaa('SALE', '47.00'));
            self::assertOutcome(OutcomeKind::CONFLICT, $this->zaxaa('SALE', '47.00', self::SECOND_CLICK));
            self::assertOutcome(OutcomeKind::RECORDED, $this->zaxaa('SALE', '47.00', self::SHARED_CLICK));
            $deliveries = [...$this->deliveries(), ...$this->deliveries(self::SHARED_ACCOUNT)];
            self::assertCount(4, $deliveries);
            foreach ($deliveries as $delivery) {
                self::assertSame('conversion.recorded', $delivery['event_name']);
                self::assertFalse(json_decode($delivery['payload'], true)['data']['payload']['paid_order']);
            }
        } finally {
            self::q('DELETE FROM 202_attribution_pending WHERE conv_id IN (SELECT conv_id FROM 202_conversion_logs WHERE click_id=' . self::SHARED_CLICK . ')');
            foreach (self::CLICK_TABLES as $table) {
                self::q("DELETE FROM $table WHERE click_id=" . self::SHARED_CLICK);
            }
            foreach (['202_conversion_logs', '202_provider_receipt_claims', '202_provider_payment_aliases', '202_outbox', '202_ltv_webhook_deliveries',
                '202_ltv_webhooks', '202_aff_campaigns', '202_users_pref', '202_users'] as $table) {
                self::q("DELETE FROM $table WHERE user_id=" . self::SHARED_ACCOUNT);
            }
        }
    }

    /** @return iterable<string, array{bool}> */
    public static function concurrentReceiptClaims(): iterable
    {
        yield 'a second confirmation of an already owned receipt' => [false];
        yield 'a second claim to the same alternate storage identity' => [true];
    }

    /** @dataProvider concurrentReceiptClaims */
    public function testAConcurrentConfirmationWaitsForReceiptOwnershipAcrossClickLocks(bool $alias): void
    {
        $this->pair();
        $first = self::postback('47.00');
        $second = self::postback('47.00', click: self::SECOND_CLICK);
        self::assertTrue($first['recorded']);
        self::assertTrue($second['recorded']);
        $holder = new \mysqli(
            (string) getenv('P202_TEST_DB_HOST'),
            (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: ''),
            (string) getenv('P202_TEST_DB_NAME'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
        $conn = new Connection($holder);
        $otherReceipt = 'other-fixture-receipt';
        $sharedIdentity = 'fixture-payment-alias';
        if ($alias) {
            $conn->transaction(static function () use ($conn, $first, $second, $otherReceipt): void {
                (new ProviderReceipt(ConversionSource::ZAXAA, self::RECEIPT, 'fixture-payment-first'))
                    ->claim($conn, self::ACCOUNT, self::CLICK, $first['conv_id']);
                (new ProviderReceipt(ConversionSource::ZAXAA, $otherReceipt, 'fixture-payment-second'))
                    ->claim($conn, self::ACCOUNT, self::SECOND_CLICK, $second['conv_id']);
            });
        }
        $child = null;
        $pipes = [];
        try {
            (new \Prosper202\Conversion\Ledger\MysqlConversionLedger($conn))->clickTransaction(self::CLICK, self::ACCOUNT,
                static function (?array $visit) use ($conn, $first, $second, $alias, $otherReceipt, $sharedIdentity, &$child, &$pipes): void {
                    self::assertNotNull($visit);
                    if ($alias) {
                        (new ProviderReceipt(ConversionSource::ZAXAA, self::RECEIPT, $sharedIdentity))
                            ->claim($conn, self::ACCOUNT, self::CLICK, $first['conv_id']);
                        $input = [
                            'user' => self::ACCOUNT, 'click' => self::SECOND_CLICK, 'conversion' => $second['conv_id'],
                            'receipt' => $otherReceipt, 'identity' => $sharedIdentity,
                        ];
                    } else {
                        (new ProviderReceipt(ConversionSource::JVZOO, self::RECEIPT, null))
                            ->claim($conn, self::ACCOUNT, self::CLICK, $first['conv_id']);
                        $fields = JVZooAdapterTest::sale([
                            'ctransaction' => 'SALE', 'caffitid' => (string) self::SECOND_CLICK, 'ctransreceipt' => self::RECEIPT,
                            'ctransamount' => '47.00', 'ctranstime' => (string) time(),
                        ]);
                        $input = JVZooAdapterTest::signed($fields, self::JVZOO_KEY);
                    }
                    $child = proc_open([PHP_BINARY, __DIR__ . '/fixtures/receipt-notification-runner.php', $alias ? 'alias' : 'receipt'],
                        [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
                    self::assertIsResource($child);
                    fwrite($pipes[0], json_encode($input, JSON_THROW_ON_ERROR));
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
            if ($alias) {
                $owners = self::$db->query('SELECT receipt_hash FROM 202_provider_payment_aliases WHERE user_id=' . self::ACCOUNT
                    . ' AND payment_hash=' . self::str(hash('sha256', $sharedIdentity)))->fetch_all(MYSQLI_ASSOC);
                self::assertSame([hash('sha256', self::RECEIPT)], array_column($owners, 'receipt_hash'));
            }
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

    /** Stop the paired webhook as the dispatcher does: a delivery's last try fails, or its address answers 410. */
    private function stop(int $hook, string $status = 'dead'): void
    {
        EventBridge::emit(new Connection(self::requireScratch()), self::ACCOUNT, 'customer.updated', ['customer_id' => 1]);
        if ($status === 'dead') {
            self::q('UPDATE 202_outbox SET attempts=' . (MysqlWebhookRepository::MAX_ATTEMPTS - 1)
                . " WHERE endpoint_id=$hook AND event_name='customer.updated' AND status='pending'");
        }
        self::assertSame([['customer.updated', null, null]], $this->sentTo($hook, $status === 'dead' ? 500 : 410));
        $now = self::requireScratch()->query("SELECT status FROM 202_ltv_webhooks WHERE webhook_id=$hook")->fetch_row();
        self::assertSame([$status], $now);
    }

    private function revive(int $hook, ?int $at = null, bool $requeue = true): void
    {
        $revival = (new MysqlWebhookRepository(new Connection(self::requireScratch())))
            ->revive(self::ACCOUNT, $hook, $requeue, $at ?? time());
        self::assertTrue($revival['revived']);
    }

    /**
     * One dispatcher run: what the webhook is sent, and in which order.
     *
     * @return list<array{string, ?float, ?bool}> each event, its payout and its paid_order
     */
    private function sentTo(int $hook, int $answer = 204, ?int $at = null): array
    {
        $sent = [];
        WebhookDispatcher::runExclusive(
            new Connection(self::requireScratch()),
            ($at ?? time()) + 10,
            static function (array $row) use ($hook, $answer, &$sent): array {
                if ((int) $row['webhook_id'] !== $hook) {
                    return [true, 204, ''];
                }
                $payload = json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR)['data']['payload'];
                $sent[] = [$row['event_name'], isset($payload['payout']) ? (float) $payload['payout'] : null, $payload['paid_order'] ?? null];

                return [$answer < 300, $answer, $answer < 300 ? '' : "answered $answer"];
            },
            $at === null ? null : static fn (): int => $at
        );

        return $sent;
    }

    /** @return list<array{string, ?string}> each confirmation queued: its status and its last answer */
    private function confirmations(): array
    {
        return self::requireScratch()->query('SELECT status, last_response_body FROM 202_outbox WHERE user_id=' . self::ACCOUNT
            . " AND event_name='conversion.paid_confirmed' ORDER BY delivery_id")->fetch_all(MYSQLI_NUM);
    }

    /**
     * @dataProvider momentsOfTheStop
     * @param array<string, list<string>> $sent each step, and the events the webhook is sent after it
     */
    public function testAConfirmationWaitsForAStoppedWebhooksRevivalAndFollowsItsSale(string $status, array $sent): void
    {
        $hook = $this->pair();
        $events = [
            'other' => ['customer.updated', null, null],
            'sale' => ['conversion.recorded', 47.0, false],
            'confirmation' => ['conversion.paid_confirmed', 47.0, true],
        ];
        foreach ($sent as $step => $names) {
            match ($step) {
                'sale' => self::assertTrue(self::postback('47.00')['recorded']),
                'payment' => self::assertOutcome(OutcomeKind::DUPLICATE, $this->zaxaa('SALE', '47.00')),
                'stop' => $this->stop($hook, $status),
                'revive' => $this->revive($hook),
            };
            if ($step === 'payment' && $names === []) {
                self::assertCount(1, $this->confirmations(), 'queued');
            }
            self::assertSame(array_map(static fn (string $name): array => $events[$name], $names), $this->sentTo($hook), $step);
            if ($step === 'payment' && $names === []) {
                self::assertSame([['failed', $status === 'dead' ? MysqlWebhookRepository::HELD_REASON : MysqlWebhookRepository::OFF_REASON]],
                    $this->confirmations(), 'held');
            }
        }

        $this->stop($hook, $status);
        self::assertOutcome(OutcomeKind::DUPLICATE, $this->zaxaa('SALE', '47.00'));
        $this->revive($hook);
        self::assertSame([$events['other']], $this->sentTo($hook), 'stopped and revived again, its payment confirmed again');
        self::assertCount(1, $this->confirmations());
    }

    /** @return iterable<string, array{string, array<string, list<string>>}> */
    public static function momentsOfTheStop(): iterable
    {
        foreach (['dead' => 'its deliveries kept failing', 'disabled' => 'its address answered 410'] as $status => $why) {
            yield "$why before the sale" => [$status,
                ['stop' => [], 'sale' => [], 'payment' => [], 'revive' => ['other', 'sale', 'confirmation']]];
            yield "$why between the sale and its payment" => [$status,
                ['sale' => ['sale'], 'stop' => [], 'payment' => [], 'revive' => ['other', 'confirmation']]];
            yield "$why while the sale came, and revived before its payment" => [$status,
                ['stop' => [], 'sale' => [], 'revive' => ['other', 'sale'], 'payment' => ['confirmation']]];
        }
    }

    public function testAConfirmationWhoseWebhookStopsAgainBeforeItIsSentIsSentOnce(): void
    {
        $hook = $this->pair();
        $this->stop($hook);
        self::postback('47.00');
        $this->zaxaa('SALE', '47.00');
        self::assertSame([], $this->sentTo($hook));
        $this->revive($hook);
        self::assertCount(1, $this->sentTo($hook, 410), 'stopped again by the first of them');
        self::assertOutcome(OutcomeKind::DUPLICATE, $this->zaxaa('SALE', '47.00'));
        self::assertSame([], $this->sentTo($hook));
        $this->revive($hook);

        self::assertSame(['customer.updated', 'conversion.recorded', 'conversion.paid_confirmed'], array_column($this->sentTo($hook), 0));
        self::assertSame([], $this->sentTo($hook));
        self::assertCount(1, $this->confirmations());
    }

    /**
     * @dataProvider waysAPersonEndsIt
     * @param callable(int, MysqlWebhookRepository): mixed $end
     */
    public function testAStoppedWebhookThatWasRemovedOrSwitchedOffHoldsNoConfirmation(callable $end, bool $removed): void
    {
        $hook = $this->pair();
        $webhooks = new MysqlWebhookRepository(new Connection(self::requireScratch()));
        $this->stop($hook);
        $end($hook, $webhooks);

        self::assertTrue(self::postback('47.00')['recorded']);
        self::assertOutcome(OutcomeKind::DUPLICATE, $this->zaxaa('SALE', '47.00'));

        self::assertSame([], $this->confirmations());
        $flag = self::requireScratch()->query('SELECT maxx_paid_confirmed FROM 202_conversion_logs WHERE click_id=' . self::CLICK);
        self::assertSame(0, (int) $flag->fetch_row()[0], 'the sale awaits no payment');
        if ($removed) {
            self::assertNotContains((string) $hook, array_column($this->deliveries(), 'webhook_id'));
        }
    }

    /** @return iterable<string, array{callable(int, MysqlWebhookRepository): mixed, bool}> */
    public static function waysAPersonEndsIt(): iterable
    {
        $pref = static fn (string $set) => self::q("UPDATE 202_users_pref SET $set WHERE user_id=" . self::ACCOUNT);
        $delete = static fn (int $hook, MysqlWebhookRepository $webhooks) => $webhooks->delete(self::ACCOUNT, $hook);
        yield 'the webhook deleted' => [$delete, true];
        yield 'Maxx disconnected' => [static function (int $hook, MysqlWebhookRepository $webhooks) use ($pref, $delete): void {
            $delete($hook, $webhooks);
            $pref("lpo_status='', lpo_bridge_config=''");
        }, true];
        yield 'the connection no longer active' => [static fn () => $pref("lpo_status=''"), false];
        yield 'the webhook no longer sent confirmations' => [
            static fn (int $hook) => self::q("UPDATE 202_ltv_webhooks SET subscribed_events='conversion.recorded' WHERE webhook_id=$hook"), false];
        yield 'the webhook another account\'s' => [
            static fn (int $hook) => self::q('UPDATE 202_ltv_webhooks SET user_id=' . self::SHARED_ACCOUNT
                . " WHERE webhook_id=$hook"), false];
        foreach (['another address' => 'https://maxx.example.test/other', 'an address in other letters' => 'https://maxx.example.test/Hooks'] as $what => $url) {
            yield "the webhook moved to $what" => [
                static fn (int $hook) => self::q("UPDATE 202_ltv_webhooks SET webhook_url='$url' WHERE webhook_id=$hook"), false];
        }
    }

    public function testAWebhookRevivedForNewEventsOnlyIsNotSentTheHeldConfirmation(): void
    {
        $hook = $this->pair();
        $this->stop($hook);
        self::postback('47.00');
        $this->zaxaa('SALE', '47.00');
        self::assertSame([], $this->sentTo($hook));
        $this->revive($hook, requeue: false);

        self::assertSame([], $this->sentTo($hook));
        self::assertOutcome(OutcomeKind::DUPLICATE, $this->zaxaa('SALE', '47.00'));
        self::assertSame([], $this->sentTo($hook));
        self::assertCount(1, $this->confirmations());
    }

    public function testASaleRefundedWhileItsConfirmationIsHeldIsNotConfirmed(): void
    {
        $hook = $this->pair();
        $this->stop($hook);
        self::postback('47.00');
        $this->zaxaa('SALE', '47.00');
        self::assertSame([], $this->sentTo($hook));
        self::assertOutcome(OutcomeKind::REVERSED, $this->zaxaa('REFUND', '47.00'));
        $this->revive($hook);

        self::assertSame([
            ['customer.updated', null, null], ['conversion.recorded', 47.0, false], ['conversion.recorded', -47.0, false],
        ], $this->sentTo($hook));
        self::assertSame([['failed', 'paid confirmation suppressed: its sale, age or pairing is no longer eligible']], $this->confirmations());
    }

    /** @dataProvider agesAtTheRevival */
    public function testAConfirmationIsNotSentOnceItsSaleIsMoreThanSevenDaysOld(int $age, bool $confirmed): void
    {
        $hook = $this->pair();
        $sold = time() - 3 * 86400;
        self::q('UPDATE 202_clicks SET click_time=' . ($sold - 60) . ' WHERE user_id=' . self::ACCOUNT . ' AND click_id=' . self::CLICK);
        $this->stop($hook);
        self::assertTrue(self::postback('47.00', $sold)['recorded']);
        self::assertOutcome(OutcomeKind::DUPLICATE, $this->zaxaa('SALE', '47.00'));
        self::assertSame([], $this->sentTo($hook));
        $this->revive($hook, $sold + $age);

        self::assertSame(array_merge(['customer.updated', 'conversion.recorded'], $confirmed ? [PaidConfirmation::EVENT] : []),
            array_column($this->sentTo($hook, at: $sold + $age), 0));
        self::assertSame([$confirmed ? ['delivered', '']
            : ['failed', 'paid confirmation suppressed: its sale, age or pairing is no longer eligible']], $this->confirmations());
    }

    /** @return iterable<string, array{int, bool}> */
    public static function agesAtTheRevival(): iterable
    {
        yield 'seven days' => [7 * 86400, true];
        yield 'a second more' => [7 * 86400 + 1, false];
    }

    /**
     * The endings documentation/api/31-maxx.md lists, beside the sale too old at its sending (above).
     *
     * @dataProvider endingsOfAnUnsentConfirmation
     */
    public function testAConfirmationUnsentForSevenDaysSaysWhyAndNoRevivalSendsIt(
        ?string $stopped,
        ?int $answer,
        string $reason
    ): void {
        $hook = $this->pair();
        if ($stopped !== null) {
            $this->stop($hook, $stopped);
        }
        self::assertTrue(self::postback('47.00')['recorded']);
        if ($answer !== null) {
            self::assertSame([['conversion.recorded', 47.0, false]], $this->sentTo($hook));
        }
        self::assertOutcome(OutcomeKind::DUPLICATE, $this->zaxaa('SALE', '47.00'));
        if ($answer !== null) {
            self::q('UPDATE 202_outbox SET attempts=' . (MysqlWebhookRepository::MAX_ATTEMPTS - 1)
                . " WHERE endpoint_id=$hook AND event_name='conversion.paid_confirmed'");
            self::assertSame([['conversion.paid_confirmed', 47.0, true]], $this->sentTo($hook, $answer));
        } elseif ($stopped !== null) {
            self::assertSame([], $this->sentTo($hook));
        }

        $late = time() + WebhookDispatcher::MAX_AGE_SECONDS + 60;
        self::assertSame([], $this->sentTo($hook, at: $late));
        self::assertSame([['failed', $reason]], $this->confirmations());
        if ($stopped !== null || $answer !== null) {
            $this->revive($hook, $late);
            self::assertSame([], $this->sentTo($hook, at: $late));
            self::assertSame([['failed', $reason]], $this->confirmations(), 'revived too late');
        }
    }

    /** @return iterable<string, array{?string, ?int, string}> how it was stopped, its answer, the reason */
    public static function endingsOfAnUnsentConfirmation(): iterable
    {
        yield 'held, its deliveries kept failing' => ['dead', null, MysqlWebhookRepository::HELD_REASON];
        yield 'held, its address answered 410' => ['disabled', null, MysqlWebhookRepository::OFF_REASON];
        yield 'still waiting' => [null, null, WebhookDispatcher::EXPIRED_REASON];
        yield 'its own last try failed' => [null, 500, 'answered 500'];
        yield 'its own try answered 410' => [null, 410, 'answered 410'];
    }

    public function testAPaymentAfterARevivalForNewEventsOnlyIsConfirmedWithoutItsSale(): void
    {
        $hook = $this->pair();
        $this->stop($hook);
        self::assertTrue(self::postback('47.00')['recorded']);
        self::assertSame([], $this->sentTo($hook));
        $this->revive($hook, requeue: false);
        self::assertSame([], $this->sentTo($hook));
        self::assertOutcome(OutcomeKind::DUPLICATE, $this->zaxaa('SALE', '47.00'));

        self::assertSame([['conversion.paid_confirmed', 47.0, true]], $this->sentTo($hook));
        self::assertSame([['delivered', '']], $this->confirmations());
    }

    public function testAPlatformsOwnSaleIsQueuedOnceForAStoppedWebhook(): void
    {
        $hook = $this->pair();
        $this->stop($hook);
        self::assertOutcome(OutcomeKind::RECORDED, $this->zaxaa('SALE', '47.00'));
        self::assertSame([], $this->sentTo($hook));
        $this->revive($hook);

        self::assertSame([['customer.updated', null, null], ['conversion.recorded', 47.0, true]], $this->sentTo($hook));
        self::assertSame([], $this->confirmations());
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
        self::q('DELETE FROM 202_outbox WHERE user_id=' . self::ACCOUNT);
        self::q('DELETE FROM 202_ltv_webhooks WHERE user_id IN (' . self::ACCOUNT . ', ' . self::SHARED_ACCOUNT . ')');
        self::q('DELETE FROM 202_currency_changes WHERE user_id=' . self::ACCOUNT);
        self::q("UPDATE 202_users_pref SET lpo_status='inactive', lpo_bridge_config=NULL, user_account_currency='USD' WHERE user_id=" . self::ACCOUNT);
        self::q("DELETE FROM 202_conversion_logs WHERE click_id IN ($clicks)");
        self::q("DELETE FROM 202_provider_receipt_claims WHERE user_id = " . self::ACCOUNT);
        self::q('DELETE FROM 202_provider_payment_aliases WHERE user_id = ' . self::ACCOUNT);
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
