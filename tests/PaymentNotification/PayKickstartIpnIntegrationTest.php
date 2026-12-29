<?php

declare(strict_types=1);

namespace Tests\PaymentNotification;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\ClickRecord;
use Prosper202\Click\MysqlClickRepository;
use Prosper202\Conversion\Ledger\DedupeKey;
use Prosper202\Conversion\MysqlConversionRepository;
use Prosper202\Database\Connection;
use Prosper202\Integrations\Registry;
use Prosper202\PaymentNotification\CurrencyMismatch;
use Prosper202\PaymentNotification\HeldNotifications;
use Prosper202\PaymentNotification\HeldReplay;
use Prosper202\PaymentNotification\InboundRequest;
use Prosper202\PaymentNotification\Notification;
use Prosper202\PaymentNotification\NotificationKind;
use Prosper202\PaymentNotification\Outcome;
use Prosper202\PaymentNotification\OutcomeKind;
use Prosper202\PaymentNotification\PayKickstart\PayKickstartAdapter;
use Prosper202\PaymentNotification\PayKickstart\PayKickstartKeys;
use Prosper202\PaymentNotification\Processor;
use Prosper202\PaymentNotification\ProviderAdapter;
use Prosper202\PaymentNotification\Receiver;
use Prosper202\PaymentNotification\Response;
use Prosper202\PaymentNotification\Verification;

/**
 * PayKickstart's product IPN end to end on a real server: the keys read
 * from 202_users_pref, the signature, the processor and the real
 * conversion writer (p202RecordLegacyConversion()), and the rows it leaves.
 * The endpoint itself is three lines around Receiver; the live pass posts to
 * it (see the pull request).
 *
 * @group integration
 */
final class PayKickstartIpnIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const ACCOUNT = 990401;
    private const OTHER = 990402;
    private const SHARING = 990403;
    /** An account deleted in Account › Users, whose preferences row still holds its keys. */
    private const DELETED = 990404;
    private const CLICK = 99040101;
    private const OTHER_CLICK = 99040111;
    private const SHARING_CLICK = 99040121;
    private const DELETED_CLICK = 99040131;
    private const CAMPAIGN = 990461;
    private const OTHER_CAMPAIGN = 990462;
    private const SHARING_CAMPAIGN = 990463;
    private const DELETED_CAMPAIGN = 990464;

    private const KEY_1 = 'campaign-one-KEY-0001';
    private const KEY_2 = 'campaign-two-KEY-0002';
    private const OTHER_KEY = 'other-account-KEY-77';

    /** When this test's notifications happened, unless one says otherwise: one value, so a retry repeats it. */
    private static int $now = 0;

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
        $campaigns = [
            self::ACCOUNT => self::CAMPAIGN,
            self::OTHER => self::OTHER_CAMPAIGN,
            self::SHARING => self::SHARING_CAMPAIGN,
            self::DELETED => self::DELETED_CAMPAIGN,
        ];
        foreach ($campaigns as $user => $campaign) {
            self::user($user);
            self::q("INSERT INTO 202_users_pref SET user_id = $user, user_account_currency = 'USD'");
            self::q("INSERT INTO 202_aff_campaigns SET aff_campaign_id = $campaign, user_id = $user,"
                . " aff_network_id = 1, aff_campaign_name = 'pk$campaign',"
                . " aff_campaign_url = 'https://app.paykickstart.com/checkout/1?subid=[[subid]]',"
                . ' aff_campaign_payout = 30, aff_campaign_time = 1, aff_campaign_foreign_payout = 30,'
                . " payout_mode = 'accumulate'");
        }
        self::q('UPDATE 202_users SET user_deleted = 1 WHERE user_id = ' . self::DELETED);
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
        self::$now = time();
        $db = self::requireScratch();
        foreach (self::CLICK_TABLES as $table) {
            self::q("DELETE FROM $table WHERE click_id BETWEEN " . self::CLICK . ' AND ' . (self::CLICK + 99));
        }
        self::q('DELETE FROM 202_conversion_logs WHERE click_id BETWEEN ' . self::CLICK . ' AND ' . (self::CLICK + 99));
        self::q('DELETE FROM 202_provider_receipt_claims WHERE click_id BETWEEN ' . self::CLICK . ' AND ' . (self::CLICK + 99));
        self::keys(self::ACCOUNT, self::KEY_1 . "\n" . self::KEY_2);
        self::keys(self::OTHER, self::OTHER_KEY);
        self::keys(self::SHARING, null);
        self::keys(self::DELETED, null);
        $repo = new MysqlClickRepository(new Connection($db));
        foreach (
            [self::CLICK => [self::ACCOUNT, self::CAMPAIGN], self::OTHER_CLICK => [self::OTHER, self::OTHER_CAMPAIGN],
            self::SHARING_CLICK => [self::SHARING, self::SHARING_CAMPAIGN],
            self::DELETED_CLICK => [self::DELETED, self::DELETED_CAMPAIGN]] as $click => [$user, $campaign]
        ) {
            $repo->recordClick(new ClickRecord(
                clickId: $click,
                userId: $user,
                clickTime: time() - 600,
                affCampaignId: $campaign,
                clickPayout: '30.00',
                recordsCampaignRows: false,
            ));
        }
        $this->log = (string) tempnam(sys_get_temp_dir(), 'p202-pk-log');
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
        foreach ([...self::CLICK_TABLES, '202_conversion_logs'] as $table) {
            self::q("DELETE FROM $table WHERE click_id $range");
        }
        $users = self::ACCOUNT . ', ' . self::OTHER . ', ' . self::SHARING . ', ' . self::DELETED;
        self::q("DELETE FROM 202_aff_campaigns WHERE user_id IN ($users)");
        self::q("DELETE FROM 202_users_pref WHERE user_id IN ($users)");
        self::q("DELETE FROM 202_users WHERE user_id IN ($users)");
    }

    private static function keys(int $user, ?string $keys): void
    {
        $value = $keys === null ? 'NULL' : self::str($keys);
        self::q('UPDATE 202_users_pref SET ' . PayKickstartKeys::COLUMN . ' = ' . $value . " WHERE user_id = $user");
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function fields(array $overrides = []): array
    {
        return $overrides + [
            'event' => 'sales', 'mode' => 'live', 'payment_processor' => 'stripe', 'is_rebill' => '0',
            'amount' => '47.00',
            'quantity' => '1', 'buyer_first_name' => 'Ruggero', 'buyer_email' => 'buyer@example.com',
            'transaction_id' => 'PK-TX-0001', 'invoice_id' => 'PK-INV-0001', 'transaction_time' => (string) self::$now,
            'product_id' => '2354', 'campaign_id' => '215', 'custom_subid' => (string) self::CLICK,
            'affiliate_commission_amount' => '0', 'licenses' => ['LIC-1', 'LIC-2'],
        ];
    }

    /** @param array<string, mixed> $fields */
    private function post(array $fields, string $key): Outcome
    {
        return $this->deliver(PayKickstartAdapterTest::signed($fields, $key));
    }

    /** @param array<array-key, mixed> $body */
    private function deliver(array $body, string $method = 'POST'): Outcome
    {
        $type = 'application/x-www-form-urlencoded';
        $request = new InboundRequest($method, $type, $body, '203.0.113.9', '203.0.113.9', 'PayKickstart IPN');

        return (new Receiver(new PayKickstartAdapter(), self::requireScratch()))->receive($request);
    }

    private static function recordClick(int $click, int $time): void
    {
        (new MysqlClickRepository(new Connection(self::requireScratch())))->recordClick(new ClickRecord(
            clickId: $click,
            userId: self::ACCOUNT,
            clickTime: $time,
            affCampaignId: self::CAMPAIGN,
            clickPayout: '30.00',
            recordsCampaignRows: false,
        ));
    }

    /** @return list<array{int, string}> each row's conv_time and amount, in order */
    private static function datedRows(int $click): array
    {
        $result = self::requireScratch()->query(
            'SELECT conv_time, click_payout FROM 202_conversion_logs WHERE click_id = ' . $click . ' ORDER BY conv_id'
        );
        self::assertInstanceOf(\mysqli_result::class, $result);

        return array_map(
            static fn (array $r): array => [(int) $r[0], (string) $r[1]],
            $result->fetch_all(MYSQLI_NUM)
        );
    }

    private static function conversionRepository(): MysqlConversionRepository
    {
        return new MysqlConversionRepository(new Connection(self::requireScratch()));
    }

    /** @return list<array<string, string|null>> */
    private static function conversions(): array
    {
        $result = self::requireScratch()->query('SELECT click_id, user_id, transaction_id, click_payout, source,'
            . ' pixel_type, reverses_conv_id, deleted, ip FROM 202_conversion_logs WHERE click_id BETWEEN '
            . self::CLICK . ' AND ' . (self::CLICK + 99) . ' ORDER BY conv_id');
        self::assertInstanceOf(\mysqli_result::class, $result);

        return $result->fetch_all(MYSQLI_ASSOC);
    }

    /** @return list<string> */
    private static function conversionIds(): array
    {
        $result = self::requireScratch()->query('SELECT conv_id FROM 202_conversion_logs WHERE click_id = '
            . self::CLICK . ' ORDER BY conv_id');
        self::assertInstanceOf(\mysqli_result::class, $result);

        return array_column($result->fetch_all(MYSQLI_ASSOC), 'conv_id');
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
        $refused = $this->post(self::fields(['custom_subid' => 'not-a-click']), self::KEY_1);
        self::assertOutcome(OutcomeKind::MALFORMED, 400, $refused);

        self::assertStringContainsString('PayKickstart notification from 203.0.113.9: malformed (400), sales,'
            . ' transaction PK-TX-0001: custom_subid is "not-a-click"', (string) file_get_contents($this->log));
        $logged = self::requireScratch()->query('SELECT outcome, transaction_id FROM 202_inbound_log WHERE user_id = '
            . self::ACCOUNT . ' ORDER BY inbound_id');
        self::assertInstanceOf(\mysqli_result::class, $logged);
        self::assertSame([['malformed', 'PK-TX-0001']], $logged->fetch_all(MYSQLI_NUM));
    }

    public function testASaleIsRecordedOnItsClickUnderItsTransactionIdAtItsAmount(): void
    {
        $outcome = $this->post(self::fields(), self::KEY_2);

        self::assertOutcome(OutcomeKind::RECORDED, 200, $outcome);
        self::assertSame('Recorded transaction PK-TX-0001 on click ' . self::CLICK . ' at 47.00.', $outcome->message);
        self::assertSame(self::ACCOUNT, $outcome->accountId);
        self::assertSame([[
            'click_id' => (string) self::CLICK, 'user_id' => (string) self::ACCOUNT, 'transaction_id' => 'PK-TX-0001',
            'click_payout' => '47.00000', 'source' => 'paykickstart', 'pixel_type' => '2', 'reverses_conv_id' => null,
            'deleted' => '0', 'ip' => '203.0.113.9',
        ]], self::conversions());

        $log = (string) file_get_contents($this->log);
        self::assertStringContainsString('PayKickstart notification: recorded (200), sales (sale), click ' . self::CLICK
            . ', transaction PK-TX-0001, account ' . self::ACCOUNT, $log);
        foreach (['buyer@example.com', 'Ruggero', self::KEY_1, self::KEY_2] as $private) {
            self::assertStringNotContainsString($private, $log);
        }
    }

    public function testAReplayIsADuplicateAndAnotherAmountUnderItsIdIsRefused(): void
    {
        $this->post(self::fields(), self::KEY_1);

        self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->post(self::fields(), self::KEY_1));
        $changed = $this->post(self::fields(['amount' => '48.00']), self::KEY_1);
        self::assertOutcome(OutcomeKind::CONFLICT, 409, $changed);
        self::assertSame('Transaction PK-TX-0001 is already recorded on click ' . self::CLICK
            . ' at 47; this notification states 48.00. Nothing was changed.', $changed->message);
        self::assertCount(1, self::conversions());
    }

    public function testARebillIsAnotherSaleOnTheClick(): void
    {
        $this->post(self::fields(), self::KEY_1);
        $rebill = ['is_rebill' => '1', 'transaction_id' => 'PK-TX-0002', 'amount' => '9'];
        $outcome = $this->post(self::fields($rebill), self::KEY_1);

        self::assertOutcome(OutcomeKind::RECORDED, 200, $outcome);
        self::assertSame(['47.00000', '9.00000'], array_column(self::conversions(), 'click_payout'));
        // subscription-payment fires for the same transaction: not recorded twice.
        $payment = $this->post(self::fields(['event' => 'subscription-payment'] + $rebill), self::KEY_1);
        self::assertOutcome(OutcomeKind::IGNORED, 200, $payment);
        self::assertCount(2, self::conversions());
    }

    public function testARefundReversesTheSaleItNamesOnce(): void
    {
        $this->post(self::fields(), self::KEY_1);
        $sale = (int) self::conversionIds()[0];

        $refund = $this->post(self::fields(['event' => 'refund', 'amount' => '']), self::KEY_1);
        self::assertOutcome(OutcomeKind::REVERSED, 200, $refund);
        self::assertSame(
            'Reversed transaction PK-TX-0001 on click ' . self::CLICK . ' by its full amount.',
            $refund->message
        );
        $rows = self::conversions();
        self::assertCount(2, $rows);
        self::assertSame(
            ['-47.00000', (string) $sale, 'paykickstart'],
            [$rows[1]['click_payout'], $rows[1]['reverses_conv_id'], $rows[1]['source']]
        );

        $again = $this->post(self::fields(['event' => 'refund', 'amount' => '']), self::KEY_1);
        self::assertOutcome(OutcomeKind::DUPLICATE, 200, $again);
        self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->post(self::fields(['event' => 'refund']), self::KEY_1));
        // The same notification (its transaction_time) stating another amount is refused (CLAUDE.md #15).
        $second = $this->post(self::fields(['event' => 'refund', 'amount' => '10.00']), self::KEY_1);
        self::assertOutcome(OutcomeKind::CONFLICT, 409, $second);
        self::assertSame('Transaction PK-TX-0001 on click ' . self::CLICK . ' is already reversed by 47 in conversion '
            . self::conversionIds()[1] . ', recorded for this refund; this refund states 10.00. Nothing was changed.',
            $second->message);
        self::assertCount(2, self::conversions());
    }

    public function testAPartialRefundTakesBackItsAmount(): void
    {
        $this->post(self::fields(), self::KEY_1);

        $partial = $this->post(self::fields(['event' => 'refund', 'amount' => '-10.5']), self::KEY_1);
        self::assertOutcome(OutcomeKind::REVERSED, 200, $partial);
        self::assertSame(['47.00000', '-10.50000'], array_column(self::conversions(), 'click_payout'));

        // The same partial refund again, however its amount is spelled.
        foreach (['-10.5', '10.50', '10.50000'] as $amount) {
            $again = $this->post(self::fields(['event' => 'refund', 'amount' => $amount]), self::KEY_1);
            self::assertOutcome(OutcomeKind::DUPLICATE, 200, $again);
        }
        self::assertCount(2, self::conversions());
    }

    /** A refund stating more than its sale takes back the sale, never the click below 0, and says both amounts. */
    public function testARefundOfMoreThanTheSaleTakesBackTheWholeSale(): void
    {
        $this->post(self::fields(), self::KEY_1);

        $refund = $this->post(self::fields(['event' => 'refund', 'amount' => '60.00']), self::KEY_1);
        self::assertOutcome(OutcomeKind::REVERSED, 200, $refund);
        self::assertSame('Reversed transaction PK-TX-0001 on click ' . self::CLICK . ' by 47, the whole sale: this'
            . ' refund states 60.00, more than the sale recorded.', $refund->message);
        self::assertSame(['47.00000', '-47.00000'], array_column(self::conversions(), 'click_payout'));

        // The same refund again is that refund; one of the sale's amount is too, as it takes the same.
        foreach (['60.00', '47'] as $amount) {
            $again = $this->post(self::fields(['event' => 'refund', 'amount' => $amount]), self::KEY_1);
            self::assertOutcome(OutcomeKind::DUPLICATE, 200, $again);
        }
        self::assertCount(2, self::conversions());
    }

    /**
     * A full refund at a partial one's transaction_time is that notification
     * stating another amount, refused naming what is still credited; at
     * another time it is a later refund and takes back the rest (T4PZ).
     */
    public function testCappedRefundStillDeduplicatesAfterDeletingAnEarlierRefund(): void
    {
        $this->post(self::fields(), self::KEY_1);
        $first = self::fields(['event' => 'refund', 'amount' => '20', 'transaction_time' => (string) (self::$now + 1)]);
        $later = self::fields(['event' => 'refund', 'amount' => '30', 'transaction_time' => (string) (self::$now + 2)]);
        self::assertOutcome(OutcomeKind::REVERSED, 200, $this->post($first, self::KEY_1));
        self::assertOutcome(OutcomeKind::REVERSED, 200, $this->post($later, self::KEY_1));
        self::assertSame(['47.00000', '-20.00000', '-27.00000'], array_column(self::conversions(), 'click_payout'));
        self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->post($later, self::KEY_1));
        $reversal = (int) self::conversionIds()[1];
        self::conversionRepository()->softDelete($reversal, self::ACCOUNT);
        foreach (['35', ''] as $changed) {
            $conflict = $this->post(['amount' => $changed] + $later, self::KEY_1);
            self::assertOutcome(OutcomeKind::CONFLICT, 409, $conflict);
            self::assertStringContainsString('20 of its 47 is still credited', $conflict->message);
        }
        self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->post(['amount' => '30.00'] + $later, self::KEY_1));
        self::assertSame(['47.00000', '-20.00000', '-27.00000'], array_column(self::conversions(), 'click_payout'));
        self::assertSame(['0', '1', '0'], array_column(self::conversions(), 'deleted'));
    }

    public function testCappedRefundRetryDoesNotRebookADeletedRefund(): void
    {
        $this->post(self::fields(), self::KEY_1);
        $first = self::fields(['event' => 'refund', 'amount' => '20', 'transaction_time' => (string) (self::$now + 1)]);
        $later = self::fields(['event' => 'refund', 'amount' => '30', 'transaction_time' => (string) (self::$now + 2)]);
        self::assertOutcome(OutcomeKind::REVERSED, 200, $this->post($first, self::KEY_1));
        self::assertOutcome(OutcomeKind::REVERSED, 200, $this->post($later, self::KEY_1));
        $reversals = self::conversionIds();
        self::conversionRepository()->softDelete((int) $reversals[1], self::ACCOUNT);
        self::conversionRepository()->softDelete((int) $reversals[2], self::ACCOUNT);
        self::assertSame(['0', '1', '1'], array_column(self::conversions(), 'deleted'));
        self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->post($later, self::KEY_1));
        self::assertSame(
            [['47.00000', '0'], ['-20.00000', '1'], ['-27.00000', '1']],
            array_map(static fn (array $r): array => [$r['click_payout'], $r['deleted']], self::conversions())
        );

        $replacement = ['amount' => '35'] + $later;
        self::assertOutcome(OutcomeKind::REVERSED, 200, $this->post($replacement, self::KEY_1));
        $rerendered = ['amount' => '35.00', 'buyer_email' => 'changed@example.com'] + $replacement;
        self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->post($rerendered, self::KEY_2));
        self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->post($later, self::KEY_1));
        $replacementId = (int) self::conversionIds()[3];
        foreach (['27', ''] as $changed) {
            $conflict = $this->post(['amount' => $changed] + $later, self::KEY_1);
            self::assertOutcome(OutcomeKind::CONFLICT, 409, $conflict);
            self::assertSame($replacementId, $conflict->conversionId);
            self::assertStringContainsString('12 of its 47 is still credited', $conflict->message);
        }
        self::assertSame(
            [['47.00000', '0'], ['-20.00000', '1'], ['-27.00000', '1'], ['-35.00000', '0']],
            array_map(static fn (array $r): array => [$r['click_payout'], $r['deleted']], self::conversions())
        );
        $atAnotherTime = ['amount' => '', 'transaction_time' => (string) (self::$now + 3)] + $later;
        self::assertOutcome(OutcomeKind::REVERSED, 200, $this->post($atAnotherTime, self::KEY_1));
        self::assertSame(['47.00000', '-20.00000', '-27.00000', '-35.00000', '-12.00000'],
            array_column(self::conversions(), 'click_payout'));
    }

    public function testOlderCappedRefundStillDeduplicatesWithALivePredecessor(): void
    {
        $this->post(self::fields(), self::KEY_1);
        $first = self::fields(['event' => 'refund', 'amount' => '20', 'transaction_time' => (string) (self::$now + 1)]);
        $later = self::fields(['event' => 'refund', 'amount' => '30', 'transaction_time' => (string) (self::$now + 2)]);
        self::assertOutcome(OutcomeKind::REVERSED, 200, $this->post($first, self::KEY_1));
        self::assertOutcome(OutcomeKind::REVERSED, 200, $this->post($later, self::KEY_1));
        $reversal = (int) self::conversionIds()[2];
        // A refund recorded before this upgrade has neither amount snapshot.
        self::q('UPDATE 202_conversion_logs SET reversal_cap = NULL, reversal_requested = NULL WHERE conv_id = ' . $reversal);
        self::conversionRepository()->softDelete($reversal, self::ACCOUNT);

        self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->post($later, self::KEY_1));
        self::assertSame(
            [['47.00000', '0'], ['-20.00000', '0'], ['-27.00000', '1']],
            array_map(static fn (array $r): array => [$r['click_payout'], $r['deleted']], self::conversions())
        );
    }

    public function testAFullRefundAfterAPartialOneTakesBackWhatIsStillCredited(): void
    {
        $this->post(self::fields(), self::KEY_1);
        $this->post(self::fields(['event' => 'refund', 'amount' => '10.50']), self::KEY_1);
        $reversal = self::conversionIds()[1];

        // No amount, and 0, each state a full refund: not the reversal on file.
        foreach (['', '0', '0.00'] as $amount) {
            $full = $this->post(self::fields(['event' => 'refund', 'amount' => $amount]), self::KEY_1);
            self::assertOutcome(OutcomeKind::CONFLICT, 409, $full);
            self::assertSame('Transaction PK-TX-0001 on click ' . self::CLICK . ' is already reversed by 10.5 in'
                . ' conversion ' . $reversal . ', recorded for this refund, and 36.5 of its 47 is still credited; this'
                . ' refund states its full amount, 47. Nothing was changed.', $full->message);
        }
        $fields = self::fields(['event' => 'refund']);
        unset($fields['amount']);
        self::assertOutcome(OutcomeKind::CONFLICT, 409, $this->post($fields, self::KEY_1));
        self::assertSame(['47.00000', '-10.50000'], array_column(self::conversions(), 'click_payout'));

        $later = self::fields(['event' => 'refund', 'amount' => '', 'transaction_time' => (string) (self::$now + 60)]);
        $rest = $this->post($later, self::KEY_1);
        self::assertOutcome(OutcomeKind::REVERSED, 200, $rest);
        // Its time is after the test's clock, so the answer goes on to say how it was dated.
        self::assertStringStartsWith('Reversed transaction PK-TX-0001 on click ' . self::CLICK . ' by 36.5, all that'
            . ' was left of the sale.', $rest->message);
        self::assertSame(['47.00000', '-10.50000', '-36.50000'], array_column(self::conversions(), 'click_payout'));
        self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->post($later, self::KEY_1));
        self::assertCount(3, self::conversions());
    }

    public function testARefundOfTheWholeSaleIsAFullRefundHoweverItIsStated(): void
    {
        $this->post(self::fields(), self::KEY_1);
        $this->post(self::fields(['event' => 'refund', 'amount' => '47']), self::KEY_1);

        foreach (['', '0', '47.00'] as $amount) {
            $full = $this->post(self::fields(['event' => 'refund', 'amount' => $amount]), self::KEY_1);
            self::assertOutcome(OutcomeKind::DUPLICATE, 200, $full);
        }
        $partial = $this->post(self::fields(['event' => 'refund', 'amount' => '5']), self::KEY_1);
        self::assertOutcome(OutcomeKind::CONFLICT, 409, $partial);
        self::assertSame('Transaction PK-TX-0001 on click ' . self::CLICK . ' is already reversed by 47 in conversion '
            . self::conversionIds()[1] . ', recorded for this refund; this refund states 5. Nothing was changed.',
            $partial->message);
        self::assertSame(['47.00000', '-47.00000'], array_column(self::conversions(), 'click_payout'));
    }

    /** A sale on file that a refund took back is not counted, so stating it again is no duplicate. */
    public function testASaleSentAgainAfterItsRefundIsRefusedNamingTheReversalToDelete(): void
    {
        $this->post(self::fields(), self::KEY_1);
        $this->post(self::fields(['event' => 'refund', 'amount' => '']), self::KEY_1);
        $reversal = (int) self::conversionIds()[1];

        $again = $this->post(self::fields(), self::KEY_1);
        self::assertOutcome(OutcomeKind::CONFLICT, 409, $again);
        self::assertSame('Transaction PK-TX-0001 on click ' . self::CLICK . ' is recorded and reversed by conversion '
            . $reversal . '; this sales states the sale again. Nothing was changed: if the refund was undone, delete'
            . ' conversion ' . $reversal . ' to count the sale.', $again->message);
        self::assertCount(2, self::conversions());

        self::conversionRepository()->softDelete($reversal, self::ACCOUNT);
        self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->post(self::fields(), self::KEY_1));
    }

    /**
     * The reversal of a refund is deleted (the refund was undone): a later
     * refund of the sale reverses it again, while the deleted one's own
     * refund, sent again unchanged, still changes nothing.
     */
    public function testARefundAfterItsReversalWasDeletedReversesTheSaleAgain(): void
    {
        $this->post(self::fields(), self::KEY_1);
        $first = self::fields(['event' => 'refund', 'amount' => '', 'transaction_time' => '1792000000']);
        $this->post($first, self::KEY_1);
        $deleted = (int) self::conversionIds()[1];
        self::conversionRepository()->softDelete($deleted, self::ACCOUNT);

        $retry = $this->post($first, self::KEY_1);
        self::assertOutcome(OutcomeKind::DUPLICATE, 200, $retry);
        self::assertSame('Transaction PK-TX-0001 on click ' . self::CLICK . ' was reversed by conversion ' . $deleted
            . ', since deleted; this refund is that refund sent again, so nothing was changed.', $retry->message);

        $second = self::fields(['event' => 'refund', 'amount' => '', 'transaction_time' => '1792086400']);
        $refund = $this->post($second, self::KEY_1);
        self::assertOutcome(OutcomeKind::REVERSED, 200, $refund);
        self::assertSame(
            [['47.00000', '0'], ['-47.00000', '1'], ['-47.00000', '0']],
            array_map(static fn (array $r): array => [$r['click_payout'], $r['deleted']], self::conversions())
        );

        // Each of the two, sent again, is a duplicate; another refund finds nothing left to take back.
        self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->post($second, self::KEY_1));
        self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->post($first, self::KEY_1));
        $partial = $this->post(self::fields(['event' => 'refund', 'amount' => '5']), self::KEY_1);
        self::assertOutcome(OutcomeKind::CONFLICT, 409, $partial);
        self::assertCount(3, self::conversions());
    }

    /**
     * PayKickstart retries a delivery for days: a late notification is dated
     * when the payment or refund happened, not when it arrived.
     */
    public function testALateNotificationIsDatedWhenItHappened(): void
    {
        $click = self::CLICK + 5;
        self::recordClick($click, time() - 5 * 86400);
        $sold = time() - 3 * 86400;
        $refunded = time() - 2 * 86400;
        $late = ['custom_subid' => (string) $click, 'transaction_id' => 'PK-LATE-0001'];

        $sale = $this->post(self::fields(['transaction_time' => (string) $sold] + $late), self::KEY_1);
        self::assertOutcome(OutcomeKind::RECORDED, 200, $sale);
        self::assertSame('Recorded transaction PK-LATE-0001 on click ' . $click . ' at 47.00.', $sale->message);
        $refund = $this->post(
            self::fields(['event' => 'refund', 'amount' => '', 'transaction_time' => (string) $refunded] + $late),
            self::KEY_1
        );
        self::assertOutcome(OutcomeKind::REVERSED, 200, $refund);
        self::assertSame([[$sold, '47.00000'], [$refunded, '-47.00000']], self::datedRows($click));

        // A refund that states a time after the click but before its sale is dated at the sale.
        $second = ['custom_subid' => (string) $click, 'transaction_id' => 'PK-LATE-0002'];
        $this->post(self::fields(['amount' => '9', 'transaction_time' => (string) $sold] + $second), self::KEY_1);
        $early = $this->post(self::fields(
            ['event' => 'refund', 'amount' => '', 'transaction_time' => (string) ($sold - 86400)] + $second
        ), self::KEY_1);
        self::assertOutcome(OutcomeKind::REVERSED, 200, $early);
        self::assertStringEndsWith(', is before the sale.', $early->message);
        self::assertSame([$sold, '-9.00000'], self::datedRows($click)[3]);

        // The time is signed: one changed after signing verifies with no key.
        $signed = PayKickstartAdapterTest::signed(
            self::fields(['transaction_time' => (string) $sold] + $late),
            self::KEY_1
        );
        $moved = $this->deliver(['transaction_time' => (string) ($sold - 86400)] + $signed);
        self::assertOutcome(OutcomeKind::UNVERIFIED, 403, $moved);
    }

    /**
     * A time before the click a sale credits, or before the sale a refund
     * takes back, or ahead of this server's clock, is held to them and the
     * answer says so: the payment happened, and only a clock disagrees.
     */
    public function testATimeOutsideTheClickAndItsArrivalIsHeldToThemSayingSo(): void
    {
        $result = self::requireScratch()->query('SELECT click_time FROM 202_clicks WHERE click_id = ' . self::CLICK);
        self::assertInstanceOf(\mysqli_result::class, $result);
        $clickTime = (int) $result->fetch_row()[0];
        $early = $clickTime - 86400;
        $sale = $this->post(self::fields(['transaction_time' => (string) $early]), self::KEY_1);
        self::assertOutcome(OutcomeKind::RECORDED, 200, $sale);
        self::assertSame('Recorded transaction PK-TX-0001 on click ' . self::CLICK . ' at 47.00. Dated at the click, '
            . gmdate('Y-m-d\\TH:i:s\\Z', $clickTime) . ': the time it states, ' . gmdate('Y-m-d\\TH:i:s\\Z', $early)
            . ', is before the click.', $sale->message);

        $refund = $this->post(
            self::fields(['event' => 'refund', 'amount' => '5', 'transaction_time' => (string) $early]),
            self::KEY_1
        );
        self::assertOutcome(OutcomeKind::REVERSED, 200, $refund);
        self::assertStringEndsWith('Dated at the sale, ' . gmdate('Y-m-d\\TH:i:s\\Z', $clickTime) . ': the time it'
            . ' states, ' . gmdate('Y-m-d\\TH:i:s\\Z', $early) . ', is before the sale.', $refund->message);

        $before = time();
        $ahead = $this->post(
            self::fields(['transaction_id' => 'PK-TX-AHEAD', 'transaction_time' => (string) ($before + 86400)]),
            self::KEY_1
        );
        $after = time();
        self::assertOutcome(OutcomeKind::RECORDED, 200, $ahead);
        self::assertStringContainsString(', is later than this server\'s clock.', $ahead->message);
        $rows = self::datedRows(self::CLICK);
        self::assertSame([[$clickTime, '47.00000'], [$clickTime, '-5.00000']], array_slice($rows, 0, 2));
        self::assertGreaterThanOrEqual($before, $rows[2][0]);
        self::assertLessThanOrEqual($after, $rows[2][0]);
    }

    public function testARefundOfASaleNotOnFileIsA404SayingSo(): void
    {
        $refund = $this->post(self::fields(['event' => 'refund', 'transaction_id' => 'PK-TX-NEVER']), self::KEY_1);

        self::assertOutcome(OutcomeKind::NOTHING_TO_REVERSE, 404, $refund);
        self::assertSame('There is no conversion with transaction id "PK-TX-NEVER" on click ' . self::CLICK
            . ' to reverse. Nothing was changed.', $refund->message);
        self::assertSame([], self::conversions());
    }

    public function testNothingIsWrittenForANotificationNoStoredKeyVerifies(): void
    {
        $forged = $this->post(self::fields(), 'a-key-nobody-stored');
        self::assertOutcome(OutcomeKind::UNVERIFIED, 403, $forged);

        $signed = PayKickstartAdapterTest::signed(self::fields(), self::KEY_1);
        $tampered = $this->deliver(['amount' => '4700.00'] + $signed);
        self::assertOutcome(OutcomeKind::UNVERIFIED, 403, $tampered);
        self::assertSame($forged->message, $tampered->message);

        unset($signed['hash']);
        self::assertOutcome(OutcomeKind::UNVERIFIED, 403, $this->deliver($signed));
        $get = $this->deliver(PayKickstartAdapterTest::signed(self::fields(), self::KEY_1), 'GET');
        self::assertOutcome(OutcomeKind::METHOD_NOT_ALLOWED, 405, $get);
        self::assertSame([], self::conversions());
        self::assertStringContainsString(
            'PayKickstart notification from 203.0.113.9: unverified (403)',
            (string) file_get_contents($this->log)
        );
    }

    public function testAnotherAccountsClickReadsAsNoClick(): void
    {
        // The other account's key, on this account's click; and this
        // account's key on the other account's click.
        $foreign = $this->post(self::fields(), self::OTHER_KEY);
        self::assertOutcome(OutcomeKind::UNKNOWN_CLICK, 404, $foreign);
        $reverse = $this->post(self::fields(['custom_subid' => (string) self::OTHER_CLICK]), self::KEY_1);
        self::assertOutcome(OutcomeKind::UNKNOWN_CLICK, 404, $reverse);
        $missing = $this->post(self::fields(['custom_subid' => (string) (self::CLICK + 98)]), self::KEY_1);
        self::assertOutcome(OutcomeKind::UNKNOWN_CLICK, 404, $missing);
        self::assertSame(
            str_replace((string) self::OTHER_CLICK, 'N', $reverse->message),
            str_replace((string) (self::CLICK + 98), 'N', $missing->message),
            'a click of another account answers as one that does not exist'
        );
        // A refund too.
        $refund = $this->post(self::fields(['event' => 'refund']), self::OTHER_KEY);
        self::assertOutcome(OutcomeKind::UNKNOWN_CLICK, 404, $refund);
        self::assertSame([], self::conversions());
    }

    public function testAccountsSharingACampaignKeyTheClickDecides(): void
    {
        self::keys(self::SHARING, self::KEY_1);

        $theirClick = ['custom_subid' => (string) self::SHARING_CLICK, 'transaction_id' => 'PK-TX-S1'];
        $theirs = $this->post(self::fields($theirClick), self::KEY_1);
        $ours = $this->post(self::fields(['transaction_id' => 'PK-TX-S2']), self::KEY_1);

        self::assertOutcome(OutcomeKind::RECORDED, 200, $theirs);
        self::assertSame(self::SHARING, $theirs->accountId);
        self::assertOutcome(OutcomeKind::RECORDED, 200, $ours);
        self::assertSame(self::ACCOUNT, $ours->accountId);
        self::assertSame(
            [(string) self::SHARING, (string) self::ACCOUNT],
            array_column(self::conversions(), 'user_id')
        );
    }

    /**
     * Two accounts storing one key (K4SH): each sale is credited to the
     * account whose click it names, whether that account's keys are read
     * first or last, and a refund reverses it there; a click of an account
     * that does not store the key is no click of either, said in the plural
     * without naming them, and the server log names both.
     */
    public function testAKeyTwoAccountsStoreCreditsTheClicksOwnerWhicheverIsReadFirst(): void
    {
        self::keys(self::SHARING, 'sharing-own-KEY-0003' . "\n" . self::KEY_2);

        // ACCOUNT (990401) is read before SHARING (990403); the key is each one's second.
        $first = $this->post(self::fields(['transaction_id' => 'PK-TX-K1']), self::KEY_2);
        $last = $this->post(self::fields(['custom_subid' => (string) self::SHARING_CLICK,
            'transaction_id' => 'PK-TX-K2']), self::KEY_2);
        self::assertOutcome(OutcomeKind::RECORDED, 200, $first);
        self::assertSame(self::ACCOUNT, $first->accountId);
        self::assertOutcome(OutcomeKind::RECORDED, 200, $last);
        self::assertSame(self::SHARING, $last->accountId);

        $refund = $this->post(self::fields(['event' => 'refund', 'custom_subid' => (string) self::SHARING_CLICK,
            'transaction_id' => 'PK-TX-K2']), self::KEY_2);
        self::assertOutcome(OutcomeKind::REVERSED, 200, $refund);
        self::assertSame(self::SHARING, $refund->accountId);

        $neither = $this->post(self::fields(['custom_subid' => (string) self::OTHER_CLICK,
            'transaction_id' => 'PK-TX-K3']), self::KEY_2);
        self::assertOutcome(OutcomeKind::UNKNOWN_CLICK, 404, $neither);
        self::assertNull($neither->accountId);
        self::assertSame(
            'There is no click ' . self::OTHER_CLICK . ' in any of the 2 accounts whose secret verified this'
            . ' notification (each stores that secret, and the click decides which of them a sale is credited to);'
            . ' nothing was recorded. The click is the notification\'s custom_subid, which the checkout link\'s'
            . ' subid=[[subid]] carries when the buyer comes through a tracker of one of those accounts.',
            $neither->message
        );
        self::assertDoesNotMatchRegularExpression(
            '/\b(' . self::ACCOUNT . '|' . self::SHARING . ')\b/',
            $neither->message
        );
        self::assertStringContainsString('PayKickstart notification: unknown_click (404), verified by the stored'
            . ' secret of accounts ' . self::ACCOUNT . ', ' . self::SHARING . ', sales (sale), click '
            . self::OTHER_CLICK, (string) file_get_contents($this->log));

        self::assertSame(
            [[(string) self::CLICK, (string) self::ACCOUNT], [(string) self::SHARING_CLICK, (string) self::SHARING],
                [(string) self::SHARING_CLICK, (string) self::SHARING]],
            array_map(static fn (array $r): array => [$r['click_id'], $r['user_id']], self::conversions())
        );
    }

    /**
     * A deleted account owns no key: one it still stores verifies nothing,
     * its clicks are credited by no one's, and an account that stores the
     * same key now is the only one it verifies. An account switched off in
     * Account › Users still owns its keys.
     */
    public function testADeletedAccountsStoredKeyVerifiesNothing(): void
    {
        self::keys(self::DELETED, self::KEY_1 . "\n" . 'deleted-account-KEY-9');

        $ours = $this->post(self::fields(['transaction_id' => 'PK-TX-D1']), self::KEY_1);
        self::assertOutcome(OutcomeKind::RECORDED, 200, $ours);
        self::assertSame(self::ACCOUNT, $ours->accountId);

        $deletedClick = ['custom_subid' => (string) self::DELETED_CLICK, 'transaction_id' => 'PK-TX-D2'];
        self::assertOutcome(OutcomeKind::UNKNOWN_CLICK, 404, $this->post(self::fields($deletedClick), self::KEY_1));
        $onlyDeleted = $this->post(self::fields($deletedClick), 'deleted-account-KEY-9');
        self::assertOutcome(OutcomeKind::UNVERIFIED, 403, $onlyDeleted);
        self::assertSame([[(string) self::CLICK, (string) self::ACCOUNT]], array_map(
            static fn (array $r): array => [$r['click_id'], $r['user_id']],
            self::conversions()
        ));

        self::keys(self::SHARING, self::OTHER_KEY . '-off');
        self::q('UPDATE 202_users SET user_active = 0 WHERE user_id = ' . self::SHARING);
        try {
            $off = $this->post(self::fields(['custom_subid' => (string) self::SHARING_CLICK,
                'transaction_id' => 'PK-TX-D3']), self::OTHER_KEY . '-off');
        } finally {
            self::q('UPDATE 202_users SET user_active = 1 WHERE user_id = ' . self::SHARING);
        }
        self::assertOutcome(OutcomeKind::RECORDED, 200, $off);
        self::assertSame(self::SHARING, $off->accountId);
    }

    public function testTestModeOtherEventsAndASaleWithNoClickRecordNothing(): void
    {
        self::assertOutcome(OutcomeKind::TEST, 200, $this->post(self::fields(['mode' => 'test']), self::KEY_1));
        $created = $this->post(self::fields(['event' => 'subscription-created']), self::KEY_1);
        self::assertOutcome(OutcomeKind::IGNORED, 200, $created);
        $noClick = $this->post(self::fields(['custom_subid' => '']), self::KEY_1);
        self::assertOutcome(OutcomeKind::NO_CLICK, 200, $noClick);
        self::assertSame(
            'Verified. The sales notification of transaction PK-TX-0001 carries no custom_subid (the checkout link'
            . ' had no subid=[[subid]]), so it names no click and nothing was recorded.',
            $noClick->message
        );
        self::assertOutcome(OutcomeKind::MALFORMED, 400, $this->post(self::fields(['amount' => '47,00']), self::KEY_1));
        self::assertSame([], self::conversions());
    }

    /**
     * The answers about the click name PayKickstart's field and the checkout
     * link's variable, and no other provider's (ClickAnswersAreWordedByTheProviderTest).
     */
    public function testNoClickAndAnUnknownClickAreAnsweredInPayKickstartsNames(): void
    {
        $missing = (string) (self::CLICK + 98);
        $other = (string) self::OTHER_CLICK;
        $refund = ['event' => 'refund'];
        $cases = [
            'a sale with no click' => [[], '', OutcomeKind::NO_CLICK, 200],
            'a refund with no click' => [$refund, '', OutcomeKind::NO_CLICK, 200],
            'a sale on a click that is not there' => [[], $missing, OutcomeKind::UNKNOWN_CLICK, 404],
            'a sale on another account\'s click' => [[], $other, OutcomeKind::UNKNOWN_CLICK, 404],
            'a refund on a click that is not there' => [$refund, $missing, OutcomeKind::UNKNOWN_CLICK, 404],
        ];
        $answers = [];
        foreach ($cases as $what => [$overrides, $click, $kind, $status]) {
            $outcome = $this->post(self::fields(['custom_subid' => $click] + $overrides), self::KEY_1);
            self::assertOutcome($kind, $status, $outcome);
            ClickAnswersAreWordedByTheProviderTest::assertNamesOnlyItsOwnField(
                new PayKickstartAdapter(),
                $outcome->message
            );
            $answers[$what] = $outcome->message;
        }

        self::assertSame(
            'Verified. The refund notification of transaction PK-TX-0001 carries no custom_subid (the checkout link'
            . ' had no subid=[[subid]]), so it names no click and there is no sale to reverse.',
            $answers['a refund with no click']
        );
        self::assertSame(
            'There is no click ' . $missing . ' in the account whose secret verified this notification;'
            . ' nothing was recorded. The click is the notification\'s custom_subid, which the checkout link\'s'
            . ' subid=[[subid]] carries when the buyer comes through a tracker of that account.',
            $answers['a sale on a click that is not there']
        );
        self::assertSame(
            str_replace((string) self::OTHER_CLICK, 'N', $answers['a sale on another account\'s click']),
            str_replace($missing, 'N', $answers['a sale on a click that is not there']),
            'a click of another account answers as one that does not exist'
        );
        self::assertSame([], self::conversions());
        self::assertStringContainsString('PayKickstart notification: no_click (200), sales (sale), transaction'
            . ' PK-TX-0001, account ' . self::ACCOUNT . ': Verified.', (string) file_get_contents($this->log));
    }

    public function testAStoredEntryThatIsNotAKeyVerifiesNothing(): void
    {
        self::keys(self::ACCOUNT, "short\n" . self::KEY_2);

        self::assertOutcome(OutcomeKind::UNVERIFIED, 403, $this->post(self::fields(), 'short'));
        self::assertOutcome(OutcomeKind::RECORDED, 200, $this->post(self::fields(), self::KEY_2));
        self::assertStringContainsString(
            'account ' . self::ACCOUNT . ' has 1 stored IPN secret key(s) that are not keys',
            (string) file_get_contents($this->log)
        );
    }

    /**
     * The files deployed, the upgrade not run: the keys' column is not there
     * yet, and the answer names the upgrade rather than a bare failure.
     */
    public function testAFailureWhileTheUpgradeIsPendingNamesTheUpgrade(): void
    {
        $versions = array_column(
            self::requireScratch()->query('SELECT version FROM 202_version')->fetch_all(MYSQLI_ASSOC),
            'version'
        );
        self::q('DELETE FROM 202_version');
        self::q("INSERT INTO 202_version SET version = '1.9.78'");
        self::q('ALTER TABLE 202_users_pref CHANGE paykickstart_ipn_secret_keys pk_keys_not_yet text DEFAULT NULL');
        try {
            $outcome = $this->post(self::fields(), self::KEY_1);
        } finally {
            self::q('ALTER TABLE 202_users_pref CHANGE pk_keys_not_yet paykickstart_ipn_secret_keys text DEFAULT NULL');
            self::q('DELETE FROM 202_version');
            foreach ($versions as $version) {
                self::q('INSERT INTO 202_version SET version = ' . self::str((string) $version));
            }
        }

        self::assertOutcome(OutcomeKind::UPGRADE_PENDING, 503, $outcome);
        self::assertStringStartsWith(
            'Nothing was recorded: the database needs an upgrade: its schema is version 1.9.78',
            $outcome->message
        );
        self::assertSame([], self::conversions());
        // Once the schema is this code's, the same failure is a plain one.
        self::q('ALTER TABLE 202_users_pref CHANGE paykickstart_ipn_secret_keys pk_keys_not_yet text DEFAULT NULL');
        try {
            $outcome = $this->post(self::fields(), self::KEY_1);
        } finally {
            self::q('ALTER TABLE 202_users_pref CHANGE pk_keys_not_yet paykickstart_ipn_secret_keys text DEFAULT NULL');
        }
        self::assertOutcome(OutcomeKind::FAILED, 500, $outcome);
    }

    /** No adapter sends a currency yet; the processor refuses one it would have to convert. */
    /** A refund with an id of its own (no PayKickstart refund has one) is told from another by that id. */
    /**
     * A refund carries no id of its own, so a second refund of a sale partly
     * reversed, at another transaction_time, is another refund: recorded,
     * never a 200 duplicate that loses it (T4PZ). The first one sent again is
     * that refund however it is rendered: another spelling of its amount,
     * other buyer details, signed with another key.
     */
    public function testASecondRefundOfTheSameAmountAtAnotherTimeIsAnotherPartialRefund(): void
    {
        $this->post(self::fields(), self::KEY_1);
        $first = self::fields(
            ['event' => 'refund', 'amount' => '-10.00', 'transaction_time' => (string) (self::$now + 60)]
        );
        self::assertOutcome(OutcomeKind::REVERSED, 200, $this->post($first, self::KEY_1));

        $second = self::fields(
            ['event' => 'refund', 'amount' => '-10.00', 'transaction_time' => (string) (self::$now + 120)]
        );
        $outcome = $this->post($second, self::KEY_1);
        self::assertOutcome(OutcomeKind::REVERSED, 200, $outcome);
        // Its time is after the test's clock, so the answer goes on to say how it was dated.
        self::assertStringStartsWith('Reversed transaction PK-TX-0001 on click ' . self::CLICK . ' by 10.00.', $outcome->message);
        self::assertSame(['47.00000', '-10.00000', '-10.00000'], array_column(self::conversions(), 'click_payout'));

        $rendered = ['amount' => '10', 'buyer_email' => 'changed@example.com', 'licenses' => 'LIC-1'] + $first;
        self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->post($rendered, self::KEY_2));
        self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->post($first, self::KEY_1));
        self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->post($second, self::KEY_1));
        self::assertCount(3, self::conversions());
    }

    /**
     * 1.9.79 keyed a refund by its whole body. One recorded then and sent
     * again after the upgrade is still that refund, while its reversal stands
     * and after it was deleted; another refund still meets the one on file.
     */
    public function testARefundKeyedByItsBodyBeforeTheUpgradeIsStillThatRefund(): void
    {
        $this->post(self::fields(), self::KEY_1);
        $sale = (int) self::conversionIds()[0];
        $first = PayKickstartAdapterTest::signed(
            self::fields(['event' => 'refund', 'amount' => '', 'transaction_time' => (string) (self::$now + 60)]),
            self::KEY_1
        );
        self::assertOutcome(OutcomeKind::REVERSED, 200, $this->deliver($first));
        $reversal = (int) self::conversionIds()[1];
        // As 1.9.79 wrote it.
        $legacy = DedupeKey::reversal($sale, 'body:' . Processor::bodyFingerprint($first));
        self::q("UPDATE 202_conversion_logs SET dedupe_key = '" . $legacy . "' WHERE conv_id = " . $reversal);

        self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->deliver($first));
        $another = self::fields(
            ['event' => 'refund', 'amount' => '', 'transaction_time' => (string) (self::$now + 120)]
        );
        self::assertOutcome(OutcomeKind::CONFLICT, 409, $this->post($another, self::KEY_1));

        self::conversionRepository()->softDelete($reversal, self::ACCOUNT);
        $again = $this->deliver($first);
        self::assertOutcome(OutcomeKind::DUPLICATE, 200, $again);
        self::assertSame('Transaction PK-TX-0001 on click ' . self::CLICK . ' was reversed by conversion ' . $reversal
            . ', since deleted; this refund is that refund sent again, so nothing was changed.', $again->message);
        self::assertCount(2, self::conversions(), 'the deleted reversal\'s refund sent again reverses nothing');
    }

    /**
     * A refund at the time of a reversal since deleted, but taking back
     * another amount, is a later refund (that refund sent again repeats its
     * amount): it reverses the sale again, as before 1.9.80. That one sent
     * again is then a duplicate of its own.
     */
    public function testAnotherAmountAtTheTimeOfADeletedReversalReversesTheSaleAgain(): void
    {
        $this->post(self::fields(), self::KEY_1);
        $at = (string) (self::$now + 60);
        $first = self::fields(['event' => 'refund', 'amount' => '10.00', 'transaction_time' => $at]);
        $this->post($first, self::KEY_1);
        $deleted = (int) self::conversionIds()[1];
        self::conversionRepository()->softDelete($deleted, self::ACCOUNT);

        self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->post($first, self::KEY_1));
        $later = self::fields(['event' => 'refund', 'amount' => '20.00', 'transaction_time' => $at]);
        self::assertOutcome(OutcomeKind::REVERSED, 200, $this->post($later, self::KEY_1));
        self::assertSame(
            [['47.00000', '0'], ['-10.00000', '1'], ['-20.00000', '0']],
            array_map(static fn (array $r): array => [$r['click_payout'], $r['deleted']], self::conversions())
        );
        self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->post($later, self::KEY_1));
        self::assertCount(3, self::conversions());

        $previousReplacement = (int) self::conversionIds()[2];
        $this->conversionRepository()->softDelete($previousReplacement, self::ACCOUNT);
        $replacement = ['amount' => '25.00'] + $later;
        self::assertOutcome(OutcomeKind::REVERSED, 200, $this->post($replacement, self::KEY_1));
        $retry = $this->post($later, self::KEY_1);
        self::assertOutcome(OutcomeKind::DUPLICATE, 200, $retry);
        self::assertSame($previousReplacement, $retry->conversionId);
        self::assertCount(4, self::conversions());
    }

    public function testRerenderedSameTimeRefundReplacesOnlyOnce(): void
    {
        $this->post(self::fields(), self::KEY_1);
        $at = (string) (self::$now + 60);
        $first = self::fields(['event' => 'refund', 'amount' => '10.00', 'transaction_time' => $at]);
        $later = self::fields(['event' => 'refund', 'amount' => '20.00', 'transaction_time' => $at]);
        self::assertOutcome(OutcomeKind::REVERSED, 200, $this->post($first, self::KEY_1));
        self::conversionRepository()->softDelete((int) self::conversionIds()[1], self::ACCOUNT);
        self::assertOutcome(OutcomeKind::REVERSED, 200, $this->post($later, self::KEY_1));
        self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->post($later, self::KEY_1));
        $rerendered = ['amount' => '20', 'buyer_email' => 'changed@example.com', 'licenses' => 'LIC-2'] + $later;
        $retry = $this->post($rerendered, self::KEY_2);
        self::assertSame([
            OutcomeKind::DUPLICATE, ['47.00000', '-10.00000', '-20.00000'],
        ], [$retry->kind, array_column(self::conversions(), 'click_payout')]);
    }

    public function testARefundWithAnIdOfItsOwnIsToldApartByIt(): void
    {
        $processor = new Processor(self::requireScratch());
        $verified = new Verification([self::ACCOUNT => 0]);
        $send = fn (Notification $n): Outcome => $processor->process(
            $n,
            $verified,
            new PayKickstartAdapter(),
            new InboundRequest('POST', '', ['sent' => (string) microtime(true)], '203.0.113.9', '203.0.113.9', 'test')
        );
        $refund = static fn (string $id, ?string $amount = null): Notification => new Notification(
            NotificationKind::REFUND,
            'refund',
            $id,
            'PK-OWN-1',
            $amount,
            null,
            self::CLICK
        );

        $send(new Notification(NotificationKind::SALE, 'sales', 'PK-OWN-1', null, '47', null, self::CLICK));
        self::assertOutcome(OutcomeKind::REVERSED, 200, $send($refund('RF-1')));
        self::assertOutcome(OutcomeKind::DUPLICATE, 200, $send($refund('RF-1')));
        $other = $send($refund('RF-2'));
        self::assertOutcome(OutcomeKind::CONFLICT, 409, $other);
        self::assertStringContainsString('is already reversed in full', $other->message);

        $deleted = (int) self::conversionIds()[1];
        self::conversionRepository()->softDelete($deleted, self::ACCOUNT);
        self::assertOutcome(OutcomeKind::DUPLICATE, 200, $send($refund('RF-1')));
        $changed = $send($refund('RF-1', '5'));
        self::assertOutcome(OutcomeKind::CONFLICT, 409, $changed);
        self::assertSame(
            'Transaction PK-OWN-1 on click ' . self::CLICK . ' was reversed by 47 in conversion ' . $deleted
            . ', since deleted, under this refund\'s id; this refund states 5. Nothing was changed.',
            $changed->message
        );
        self::assertOutcome(OutcomeKind::REVERSED, 200, $send($refund('RF-2')));
        self::assertSame(['47.00000', '-47.00000', '-47.00000'], array_column(self::conversions(), 'click_payout'));
    }

    public function testAnAmountInAnotherCurrencyIsRefused(): void
    {
        $processor = new Processor(self::requireScratch());
        $request = new InboundRequest('POST', '', [], '203.0.113.9', '203.0.113.9', 'test');
        $sale = static fn (string $currency): Notification => new Notification(
            NotificationKind::SALE,
            'sales',
            'PK-CUR-' . $currency,
            null,
            '10',
            $currency,
            self::CLICK
        );

        $verified = new Verification([self::ACCOUNT => 0]);
        $eur = $processor->process($sale('EUR'), $verified, new PayKickstartAdapter(), $request);
        self::assertOutcome(OutcomeKind::CURRENCY_MISMATCH, 422, $eur);
        self::assertSame(
            'The amount is in EUR and this account counts in USD; Prosper202 does not convert it, so nothing was'
            . ' recorded. It is held: if this account sells in EUR, set Account > Personal Settings > Account'
            . ' currency to EUR, then record the held notifications on Account > API integrations > PayKickstart.',
            $eur->message
        );
        self::assertSame([], self::conversions());
        $usd = $processor->process($sale('usd'), $verified, new PayKickstartAdapter(), $request);
        self::assertOutcome(OutcomeKind::RECORDED, 200, $usd);
    }

    /**
     * A sale refused for its currency is held, once however often it is
     * sent, and recorded through the processor once the account counts in
     * that currency: on its click, at its amount, dated when it happened,
     * once however often Record is pressed. One the processor refuses, as
     * it would arriving now, is held no longer and the answer says why.
     */
    public function testASaleHeldForItsCurrencyIsRecordedOnceTheAccountCountsInIt(): void
    {
        $db = self::requireScratch();
        $heldRows = '202_held_payment_notifications WHERE user_id IN (' . self::ACCOUNT . ', ' . self::OTHER . ')';
        self::q('DELETE FROM ' . $heldRows);
        $pk = new PayKickstartAdapter();
        $processor = new Processor($db);
        $held = new HeldNotifications($db);
        $replay = new HeldReplay($db);
        $request = new InboundRequest('POST', '', ['transaction_id' => 'x'], '203.0.113.9', '203.0.113.9', 'test');
        $when = self::$now - 300;
        $sale = static fn (string $id, string $amount, int $click = self::CLICK): Notification
            => new Notification(NotificationKind::SALE, 'sales', $id, null, $amount, 'EUR', $click, $when);
        $mine = new Verification([self::ACCOUNT => 0]);
        try {
            foreach ([$sale('PK-HELD-1', '10'), $sale('PK-HELD-1', '10'), $sale('PK-HELD-2', '20.50')] as $n) {
                self::assertOutcome(OutcomeKind::CURRENCY_MISMATCH, 422, $processor->process($n, $mine, $pk, $request));
            }
            // The same transaction stating another amount is another notification, and is kept as one.
            $processor->process($sale('PK-HELD-1', '11'), $mine, $pk, $request);
            $theirs = new Verification([self::OTHER => 0]);
            $processor->process($sale('PK-OTHER-1', '5', self::OTHER_CLICK), $theirs, $pk, $request);
            self::assertSame([], self::conversions());
            self::assertSame(['paykickstart' => ['EUR' => 3]], array_map(
                static fn (array $by): array => array_map(static fn (array $c): int => $c['count'], $by),
                $held->counts(self::ACCOUNT)
            ));
            self::assertSame(
                ['recordable' => 0, 'waiting' => 3, 'waiting_currencies' => ['EUR']],
                CurrencyMismatch::held($held->counts(self::ACCOUNT), 'paykickstart', 'USD')
            );

            // Still counting in USD, Record records nothing and keeps them.
            self::assertSame(0, $replay->replay(self::ACCOUNT, 'paykickstart')['recorded']);
            self::assertSame(3, $held->counts(self::ACCOUNT)['paykickstart']['EUR']['count']);

            self::q("UPDATE 202_users_pref SET user_account_currency = 'EUR' WHERE user_id = " . self::ACCOUNT);
            self::assertSame(
                ['recordable' => 3, 'waiting' => 0, 'waiting_currencies' => []],
                CurrencyMismatch::held($held->counts(self::ACCOUNT), 'paykickstart', 'eur ')
            );
            $done = $replay->replay(self::ACCOUNT, 'paykickstart');
            self::assertSame([2, 0, 1, 0], [$done['recorded'], $done['on_file'], $done['refused'], $done['left']]);
            $onFile = 'PK-HELD-1 is already recorded on click ' . self::CLICK . ' at 10';
            self::assertStringContainsString($onFile, $done['first_refusal']);
            $rows = self::conversions();
            self::assertSame(['PK-HELD-1', 'PK-HELD-2'], array_column($rows, 'transaction_id'));
            self::assertSame([10.0, 20.5], array_map('floatval', array_column($rows, 'click_payout')));
            self::assertSame([(string) self::ACCOUNT, (string) self::ACCOUNT], array_column($rows, 'user_id'));
            self::assertSame(['paykickstart', 'paykickstart'], array_column($rows, 'source'));
            self::assertSame([$when, $when], array_column(self::datedRows(self::CLICK), 0));

            // Pressed again: nothing more is written or held; the other account's is untouched.
            $again = $replay->replay(self::ACCOUNT, 'paykickstart');
            unset($again['first_refusal']);
            self::assertSame(['recorded' => 0, 'on_file' => 0, 'refused' => 0, 'failed' => 0, 'left' => 0], $again);
            self::assertCount(2, self::conversions());
            self::assertSame([], $held->counts(self::ACCOUNT));
            self::assertSame(1, $held->counts(self::OTHER)['paykickstart']['EUR']['count']);
            // The sale sent again by PayKickstart now is the one on file.
            $sentAgain = $processor->process($sale('PK-HELD-1', '10'), $mine, $pk, $request);
            self::assertOutcome(OutcomeKind::DUPLICATE, 200, $sentAgain);
        } finally {
            self::q("UPDATE 202_users_pref SET user_account_currency = 'USD' WHERE user_id = " . self::ACCOUNT);
            self::q('DELETE FROM ' . $heldRows);
        }
    }

    /**
     * A refund held for its currency reverses its sale when it is recorded,
     * under the key its own request gave it: PayKickstart sending that
     * refund again afterwards is a duplicate, not a second reversal.
     */
    public function testARefundHeldForItsCurrencyReversesItsSaleUnderItsOwnKey(): void
    {
        $db = self::requireScratch();
        self::q('DELETE FROM 202_held_payment_notifications WHERE user_id = ' . self::ACCOUNT);
        $processor = new Processor($db);
        $mine = new Verification([self::ACCOUNT => 0]);
        $fields = ['transaction_id' => 'PK-RF-1', 'transaction_time' => '1700000000'];
        $request = new InboundRequest('POST', '', $fields, '203.0.113.9', '203.0.113.9', 'test');
        $sale = new Notification(NotificationKind::SALE, 'sales', 'PK-RF-1', null, '30', 'EUR', self::CLICK);
        $refund = new Notification(NotificationKind::REFUND, 'refund', null, 'PK-RF-1', '30', 'EUR', self::CLICK);
        try {
            $processor->process($sale, $mine, new PayKickstartAdapter(), $request);
            $processor->process($refund, $mine, new PayKickstartAdapter(), $request);
            self::assertSame([], self::conversions());
            self::q("UPDATE 202_users_pref SET user_account_currency = 'EUR' WHERE user_id = " . self::ACCOUNT);
            $done = (new HeldReplay($db))->replay(self::ACCOUNT, 'paykickstart');
            self::assertSame(2, $done['recorded'], $done['first_refusal']);
            self::assertSame([0, 0], [$done['on_file'], $done['refused']]);
            $rows = self::conversions();
            self::assertCount(2, $rows);
            self::assertNull($rows[0]['reverses_conv_id']);
            self::assertNotNull($rows[1]['reverses_conv_id']);
            self::assertSame([], (new HeldNotifications($db))->counts(self::ACCOUNT));

            $sentAgain = $processor->process($refund, $mine, new PayKickstartAdapter(), $request);
            self::assertOutcome(OutcomeKind::DUPLICATE, 200, $sentAgain);
            self::assertCount(2, self::conversions());
        } finally {
            self::q("UPDATE 202_users_pref SET user_account_currency = 'USD' WHERE user_id = " . self::ACCOUNT);
            self::q('DELETE FROM 202_held_payment_notifications WHERE user_id = ' . self::ACCOUNT);
        }
    }

    /**
     * A refund is recorded after the sale it takes back, and waits while
     * that sale is still held: a sale that failed once, or that another
     * request holds, does not let its refund go first and be dropped.
     */
    public function testAHeldRefundWaitsForItsHeldSale(): void
    {
        $db = self::requireScratch();
        $heldRows = '202_held_payment_notifications WHERE user_id = ' . self::ACCOUNT;
        self::q('DELETE FROM ' . $heldRows);
        $processor = new Processor($db);
        $held = new HeldNotifications($db);
        $mine = new Verification([self::ACCOUNT => 0]);
        $fields = ['transaction_id' => 'PK-WAIT-1', 'transaction_time' => '1700000000'];
        $request = new InboundRequest('POST', '', $fields, '203.0.113.9', '203.0.113.9', 'test');
        $sale = new Notification(NotificationKind::SALE, 'sales', 'PK-WAIT-1', null, '30', 'EUR', self::CLICK);
        $refund = new Notification(NotificationKind::REFUND, 'refund', null, 'PK-WAIT-1', '30', 'EUR', self::CLICK);
        try {
            $processor->process($sale, $mine, new PayKickstartAdapter(), $request);
            $processor->process($refund, $mine, new PayKickstartAdapter(), $request);
            $ids = array_column(self::heldRows(), 'held_id');
            self::assertCount(2, $ids);
            self::q("UPDATE 202_users_pref SET user_account_currency = 'EUR' WHERE user_id = " . self::ACCOUNT);

            // Another request has the sale: the refund is not recorded, and stays held.
            self::assertTrue($held->claim(self::ACCOUNT, (int) $ids[0], self::$now));
            $done = (new HeldReplay($db))->replay(self::ACCOUNT, 'paykickstart', self::$now);
            self::assertSame([0, 0, 1], [$done['recorded'], $done['refused'], $done['failed']], $done['first_refusal']);
            self::assertSame([], self::conversions());
            self::assertCount(2, self::heldRows());

            // The sale failed once and was given back: it is still recorded before its refund.
            $held->release(self::ACCOUNT, (int) $ids[0], 'It could not be recorded just now.', self::$now);
            $done = (new HeldReplay($db))->replay(self::ACCOUNT, 'paykickstart', self::$now);
            self::assertSame([2, 0, 0], [$done['recorded'], $done['refused'], $done['failed']], $done['first_refusal']);
            $rows = self::conversions();
            self::assertNull($rows[0]['reverses_conv_id']);
            self::assertNotNull($rows[1]['reverses_conv_id']);
            self::assertSame([], self::heldRows());
        } finally {
            self::q("UPDATE 202_users_pref SET user_account_currency = 'USD' WHERE user_id = " . self::ACCOUNT);
            self::q('DELETE FROM ' . $heldRows);
        }
    }

    /** @return iterable<string, array{bool, ?int, ?string}> */
    public static function refundsOfAHeldSale(): iterable
    {
        yield 'the currency was changed first' => [true, self::CLICK, 'EUR'];
        yield 'the currency is changed later' => [false, self::CLICK, 'EUR'];
        yield 'the refund names no click' => [true, null, 'EUR'];
        yield 'the refund states no currency' => [true, self::CLICK, null];
    }

    /**
     * A refund of a sale that is still held is held with it, also once the
     * account counts in its currency, and is recorded once, after the sale.
     *
     * @dataProvider refundsOfAHeldSale
     */
    public function testARefundOfAHeldSaleIsHeldWithItAndRecordedOnceAfterIt(bool $switched, ?int $click, ?string $currency): void
    {
        $db = self::requireScratch();
        $heldRows = '202_held_payment_notifications WHERE user_id = ' . self::ACCOUNT;
        self::q('DELETE FROM ' . $heldRows);
        $processor = new Processor($db);
        $mine = new Verification([self::ACCOUNT => 0]);
        $pk = new PayKickstartAdapter();
        $at = static fn (int $time): InboundRequest => new InboundRequest('POST', '',
            ['transaction_id' => 'PK-HELD-1', 'transaction_time' => (string) $time], '203.0.113.9', '203.0.113.9', 'test');
        $sale = new Notification(NotificationKind::SALE, 'sales', 'PK-HELD-1', null, '30', 'EUR', self::CLICK);
        $refund = new Notification(NotificationKind::REFUND, 'refund', 'PK-HELD-1', 'PK-HELD-1', '10', $currency, $click);
        try {
            $processor->process($sale, $mine, $pk, $at(1700000000));
            if ($switched) {
                self::q("UPDATE 202_users_pref SET user_account_currency = 'EUR' WHERE user_id = " . self::ACCOUNT);
            }
            // Two partial refunds, told apart by their times, and the second sent again.
            foreach ([1700000001, 1700000002, 1700000002] as $time) {
                $answer = $processor->process($refund, $mine, $pk, $at($time));
                self::assertOutcome(OutcomeKind::CURRENCY_MISMATCH, 422, $answer);
                self::assertStringContainsString('is held', $answer->message);
            }
            self::assertSame([], self::conversions());
            self::assertSame(['sale', 'refund', 'refund'], array_column(self::heldRows(), 'kind'));
            self::q("UPDATE 202_users_pref SET user_account_currency = 'EUR' WHERE user_id = " . self::ACCOUNT);

            $done = (new HeldReplay($db))->replay(self::ACCOUNT, 'paykickstart');
            self::assertSame([3, 0, 0, 0, 0], [$done['recorded'], $done['on_file'], $done['refused'], $done['failed'], $done['left']],
                $done['first_refusal']);
            self::assertSame(['30.00000', '-10.00000', '-10.00000'], array_column(self::conversions(), 'click_payout'));
            self::assertSame([], self::heldRows());

            $again = (new HeldReplay($db))->replay(self::ACCOUNT, 'paykickstart');
            self::assertSame([0, 0, 0, 0], [$again['recorded'], $again['on_file'], $again['refused'], $again['failed']]);
            if ($click !== null) {
                self::assertOutcome(OutcomeKind::DUPLICATE, 200, $processor->process($refund, $mine, $pk, $at(1700000002)));
            }
            self::assertCount(3, self::conversions());
        } finally {
            self::q("UPDATE 202_users_pref SET user_account_currency = 'USD' WHERE user_id = " . self::ACCOUNT);
            self::q('DELETE FROM ' . $heldRows);
        }
    }

    /**
     * A held refund whose account changes currency while it is being
     * recorded stays the one row it was, so it is recorded once.
     */
    public function testAHeldRefundRefusedAgainWhileItIsRecordedIsNotHeldTwice(): void
    {
        $db = self::requireScratch();
        $heldRows = '202_held_payment_notifications WHERE user_id = ' . self::ACCOUNT;
        self::q('DELETE FROM ' . $heldRows);
        $fields = ['transaction_id' => 'PK-ONE-1', 'transaction_time' => '1700000001'];
        $refund = new Notification(NotificationKind::REFUND, 'refund', 'PK-ONE-1', 'PK-ONE-1', '10', 'EUR', self::CLICK);
        $mine = new Verification([self::ACCOUNT => 0]);
        try {
            $arrived = new InboundRequest('POST', '', $fields, '203.0.113.9', '203.0.113.9', 'test');
            (new Processor($db))->process($refund, $mine, new PayKickstartAdapter(), $arrived);
            $row = self::heldRows()[0];
            $replayed = new InboundRequest('POST', '', [], heldKeys: [
                'notification' => $row['notification_key'], 'body' => $row['body_key'], 'uniquely_verified' => true,
            ]);
            $answer = (new Processor($db))->process($refund, $mine, new PayKickstartAdapter(), $replayed);
            self::assertOutcome(OutcomeKind::CURRENCY_MISMATCH, 422, $answer);
            self::assertCount(1, self::heldRows());
        } finally {
            self::q('DELETE FROM ' . $heldRows);
        }
    }

    /**
     * Two refunds of one sale that state the same amount are two
     * notifications (PayKickstart tells them apart by their time), and each
     * is held; the same one sent again is the row already held.
     */
    public function testTwoRefundsOfOneSaleAtOneAmountAreHeldApart(): void
    {
        $db = self::requireScratch();
        $heldRows = '202_held_payment_notifications WHERE user_id = ' . self::ACCOUNT;
        self::q('DELETE FROM ' . $heldRows);
        $processor = new Processor($db);
        $mine = new Verification([self::ACCOUNT => 0]);
        $at = static fn (string $time): InboundRequest => new InboundRequest(
            'POST',
            '',
            ['transaction_id' => 'PK-TWO-1', 'transaction_time' => $time],
            '203.0.113.9',
            '203.0.113.9',
            'test'
        );
        $sale = new Notification(NotificationKind::SALE, 'sales', 'PK-TWO-1', null, '30', 'EUR', self::CLICK);
        $refund = new Notification(NotificationKind::REFUND, 'refund', null, 'PK-TWO-1', '10', 'EUR', self::CLICK);
        try {
            $processor->process($sale, $mine, new PayKickstartAdapter(), $at('1700000000'));
            $processor->process($refund, $mine, new PayKickstartAdapter(), $at('1700000001'));
            $processor->process($refund, $mine, new PayKickstartAdapter(), $at('1700000999'));
            $processor->process($refund, $mine, new PayKickstartAdapter(), $at('1700000999'));
            $rows = self::heldRows();
            self::assertSame(['sale', 'refund', 'refund'], array_column($rows, 'kind'));
            self::assertNotSame($rows[1]['notification_key'], $rows[2]['notification_key']);
        } finally {
            self::q('DELETE FROM ' . $heldRows);
        }
    }

    /**
     * A notification is held only in a currency an account can count in,
     * and for HeldNotifications::KEEP_SECONDS; and one whose currency the
     * account stopped counting in while it was being recorded stays held.
     */
    public function testWhatIsHeldIsBoundedAndARowTheAccountNoLongerCountsInStaysHeld(): void
    {
        $db = self::requireScratch();
        $heldRows = '202_held_payment_notifications WHERE user_id = ' . self::ACCOUNT;
        self::q('DELETE FROM ' . $heldRows);
        $processor = new Processor($db);
        $held = new HeldNotifications($db);
        $mine = new Verification([self::ACCOUNT => 0]);
        $request = new InboundRequest('POST', '', ['transaction_id' => 'x'], '203.0.113.9', '203.0.113.9', 'test');
        $sale = static fn (string $id, string $currency): Notification
            => new Notification(NotificationKind::SALE, 'sales', $id, null, '10', $currency, self::CLICK);
        try {
            $unknown = $processor->process($sale('PK-XXX-1', 'XXX'), $mine, new PayKickstartAdapter(), $request);
            self::assertOutcome(OutcomeKind::CURRENCY_MISMATCH, 422, $unknown);
            $notHeld = 'XXX is not a currency an account can count in, so it is not held';
            self::assertStringContainsString($notHeld, $unknown->message);
            self::assertStringNotContainsString('Account currency to XXX', $unknown->message);
            self::assertSame([], self::heldRows());

            $processor->process($sale('PK-OLD-1', 'EUR'), $mine, new PayKickstartAdapter(), $request);
            $processor->process($sale('PK-NEW-1', 'EUR'), $mine, new PayKickstartAdapter(), $request);
            $old = self::$now - HeldNotifications::KEEP_SECONDS - 60;
            self::q("UPDATE 202_held_payment_notifications SET received_at = $old WHERE transaction_id = 'PK-OLD-1'");
            self::assertSame(1, $held->prune(self::$now));
            self::assertSame(['PK-NEW-1'], array_column(self::heldRows(), 'transaction_id'));

            // The account's currency changes between the row being taken and its being recorded.
            self::q("UPDATE 202_users_pref SET user_account_currency = 'EUR' WHERE user_id = " . self::ACCOUNT);
            $flip = 'CREATE TRIGGER uo_payments_flip BEFORE UPDATE ON 202_held_payment_notifications FOR EACH ROW'
                . " UPDATE 202_users_pref SET user_account_currency = 'GBP' WHERE user_id = NEW.user_id";
            if ($db->query($flip) !== true) {
                self::markTestSkipped('This database user cannot create a trigger: ' . $db->error);
            }
            $done = (new HeldReplay($db))->replay(self::ACCOUNT, 'paykickstart', self::$now);
            self::assertSame([0, 0, 1], [$done['recorded'], $done['refused'], $done['failed']], $done['first_refusal']);
            self::assertSame(['PK-NEW-1'], array_column(self::heldRows(), 'transaction_id'));
            self::assertSame([], self::conversions());
        } finally {
            $db->query('DROP TRIGGER IF EXISTS uo_payments_flip');
            self::q("UPDATE 202_users_pref SET user_account_currency = 'USD' WHERE user_id = " . self::ACCOUNT);
            self::q('DELETE FROM ' . $heldRows);
        }
    }

    /** @return iterable<string, array{string}> the providers whose notifications are held (Registry::holding()) */
    public static function holdingProviders(): iterable
    {
        foreach (Registry::holding() as $source) {
            yield $source => [$source];
        }
    }

    /**
     * A sale of 8800101 and a refund of it, as the provider's adapter reads
     * them: Shopify gives a refund its own id, the others the sale's.
     *
     * @return array{ProviderAdapter, \Closure(string, string): Notification, \Closure(string, string): Notification}
     */
    private static function heldPair(string $source): array
    {
        $provider = HeldReplay::provider($source, self::requireScratch());
        self::assertNotNull($provider);
        $refundId = $source === 'shopify' ? '7700101' : '8800101';

        return [
            $provider,
            static fn (string $amount, string $currency): Notification
                => new Notification(NotificationKind::SALE, 'sale', '8800101', null, $amount, $currency, self::CLICK),
            static fn (string $amount, string $currency): Notification
                => new Notification(NotificationKind::REFUND, 'refund', $refundId, '8800101', $amount, $currency, self::CLICK),
        ];
    }

    private static function countIn(string $currency): void
    {
        self::q("UPDATE 202_users_pref SET user_account_currency = '$currency' WHERE user_id = " . self::ACCOUNT);
    }

    /**
     * One transaction held in two currencies: its refund follows the copy in
     * its own currency, and does not wait for the other one.
     *
     * @dataProvider holdingProviders
     */
    public function testAHeldRefundWaitsOnlyForTheSaleInItsOwnCurrency(string $source): void
    {
        $db = self::requireScratch();
        $heldRows = '202_held_payment_notifications WHERE user_id = ' . self::ACCOUNT;
        self::q('DELETE FROM ' . $heldRows);
        [$provider, $sale, $refund] = self::heldPair($source);
        $mine = new Verification([self::ACCOUNT => 0]);
        $request = new InboundRequest('POST', '', ['transaction_id' => '8800101'], '203.0.113.9', '203.0.113.9', 'test');
        try {
            foreach ([$sale('30', 'EUR'), $sale('33', 'GBP'), $refund('33', 'GBP')] as $n) {
                self::assertOutcome(OutcomeKind::CURRENCY_MISMATCH, 422, (new Processor($db))->process($n, $mine, $provider, $request));
            }
            self::countIn('GBP');
            $done = (new HeldReplay($db))->replay(self::ACCOUNT, $source);
            self::assertSame([2, 0, 0, 0], [$done['recorded'], $done['refused'], $done['failed'], $done['left']], $done['first_refusal']);
            self::assertSame(['33.00000', '-33.00000'], array_column(self::conversions(), 'click_payout'));
            self::assertSame(['sale'], array_column(self::heldRows(), 'kind'), 'the other copy is held still');

            $again = (new HeldReplay($db))->replay(self::ACCOUNT, $source);
            self::assertSame([0, 0, 0], [$again['recorded'], $again['refused'], $again['failed']]);
            // The other copy is the transaction on file at another amount: refused, and nothing is counted twice.
            self::countIn('EUR');
            $other = (new HeldReplay($db))->replay(self::ACCOUNT, $source);
            self::assertSame([0, 1, 0], [$other['recorded'], $other['refused'], $other['failed']]);
            self::assertCount(2, self::conversions());
        } finally {
            self::countIn('USD');
            self::q('DELETE FROM ' . $heldRows);
        }
    }

    /**
     * A refund held in another currency than its only held sale is not
     * dropped when it is reached first: it stays held.
     *
     * @dataProvider holdingProviders
     */
    public function testAHeldRefundWhoseSaleIsHeldInAnotherCurrencyStaysHeld(string $source): void
    {
        $db = self::requireScratch();
        $heldRows = '202_held_payment_notifications WHERE user_id = ' . self::ACCOUNT;
        self::q('DELETE FROM ' . $heldRows);
        [$provider, $sale, $refund] = self::heldPair($source);
        $mine = new Verification([self::ACCOUNT => 0]);
        $request = new InboundRequest('POST', '', ['transaction_id' => '8800101'], '203.0.113.9', '203.0.113.9', 'test');
        try {
            foreach ([$refund('33', 'GBP'), $sale('30', 'EUR')] as $n) {
                (new Processor($db))->process($n, $mine, $provider, $request);
            }
            self::countIn('GBP');
            $done = (new HeldReplay($db))->replay(self::ACCOUNT, $source);
            self::assertSame([0, 0, 1], [$done['recorded'], $done['refused'], $done['failed']], $done['first_refusal']);
            self::assertSame(['refund', 'sale'], array_column(self::heldRows(), 'kind'));
            self::assertSame([], self::conversions());
        } finally {
            self::countIn('USD');
            self::q('DELETE FROM ' . $heldRows);
        }
    }

    /**
     * A notification the database could not hold is answered as a failure,
     * so that the provider sends it again, and is then held and recorded.
     *
     * @dataProvider holdingProviders
     */
    public function testWhatTheDatabaseCouldNotHoldIsAnsweredAsAFailureAndHeldWhenSentAgain(string $source): void
    {
        $db = self::requireScratch();
        $heldRows = '202_held_payment_notifications WHERE user_id = ' . self::ACCOUNT;
        self::q('DELETE FROM ' . $heldRows);
        [$provider, $sale, $refund] = self::heldPair($source);
        $mine = new Verification([self::ACCOUNT => 0]);
        $request = new InboundRequest('POST', '', ['transaction_id' => '8800101'], '203.0.113.9', '203.0.113.9', 'test');
        $send = static fn (Notification $n): Outcome => (new Processor($db))->process($n, $mine, $provider, $request);
        $failing = 'CREATE TRIGGER uo_payments_nohold BEFORE INSERT ON 202_held_payment_notifications FOR EACH ROW'
            . " SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture: not held'";
        try {
            // The sale in another currency, then its refund once the account counts in that currency.
            foreach ([$sale('30', 'EUR'), $refund('30', 'EUR')] as $n) {
                self::q($failing);
                $failed = $send($n);
                self::assertOutcome(OutcomeKind::FAILED, 500, $failed);
                self::assertStringContainsString('Send it again', $failed->message);
                self::assertSame(self::ACCOUNT, $failed->accountId);
                self::q('DROP TRIGGER uo_payments_nohold');
                self::assertOutcome(OutcomeKind::CURRENCY_MISMATCH, 422, $send($n));
                self::countIn('EUR');
            }
            self::assertSame(['sale', 'refund'], array_column(self::heldRows(), 'kind'));
            $done = (new HeldReplay($db))->replay(self::ACCOUNT, $source);
            self::assertSame([2, 0, 0], [$done['recorded'], $done['refused'], $done['failed']], $done['first_refusal']);
            self::assertSame(['30.00000', '-30.00000'], array_column(self::conversions(), 'click_payout'));
        } finally {
            $db->query('DROP TRIGGER IF EXISTS uo_payments_nohold');
            self::countIn('USD');
            self::q('DELETE FROM ' . $heldRows);
        }
    }

    /** An account that holds all it can is no failure to retry: the answer says what to do, as before. */
    public function testARefundPastWhatAnAccountHoldsIsRefusedAndNotAFailure(): void
    {
        $db = self::requireScratch();
        $heldRows = '202_held_payment_notifications WHERE user_id = ' . self::ACCOUNT;
        self::q('DELETE FROM ' . $heldRows);
        [$provider, $sale, $refund] = self::heldPair('paykickstart');
        $mine = new Verification([self::ACCOUNT => 0]);
        $request = new InboundRequest('POST', '', ['transaction_id' => '8800101'], '203.0.113.9', '203.0.113.9', 'test');
        try {
            (new Processor($db))->process($sale('30', 'EUR'), $mine, $provider, $request);
            $rows = [];
            for ($i = 1; $i < HeldNotifications::KEEP_PER_ACCOUNT; $i++) {
                $key = hash('sha256', 'full-' . $i);
                $rows[] = '(' . self::ACCOUNT . ", 'zaxaa', 'sale', 'EUR', " . self::CLICK . ', ' . self::$now . ", '$key', '$key')";
            }
            self::q('INSERT INTO 202_held_payment_notifications (user_id, source, kind, currency, click_id, received_at, body_key, dedupe)'
                . ' VALUES ' . implode(', ', $rows));
            self::countIn('EUR');
            $answer = (new Processor($db))->process($refund('30', 'EUR'), $mine, $provider, $request);
            self::assertOutcome(OutcomeKind::CURRENCY_MISMATCH, 422, $answer);
            self::assertStringContainsString('could not be held', $answer->message);
        } finally {
            self::countIn('USD');
            self::q('DELETE FROM ' . $heldRows);
        }
    }

    /**
     * The server log names the event and the transaction as sent, but for an
     * email or IP address in one, as the inbound log keeps them.
     */
    public function testTheServerLogNamesNoAddressSentAsAnEventOrATransaction(): void
    {
        $db = self::requireScratch();
        $this->post(self::fields(['event' => 'refund', 'transaction_id' => 'pat@contoso.example']), self::KEY_1);
        $this->post(self::fields(['event' => 'pat@contoso.example']), self::KEY_1);
        $this->post(self::fields(['event' => 'left from 198.51.100.7']), self::KEY_1);
        self::q('CREATE TRIGGER uo_payments_norow BEFORE INSERT ON 202_conversion_logs FOR EACH ROW'
            . " SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture: pat@contoso.example is not a row'");
        try {
            self::assertOutcome(OutcomeKind::FAILED, 500, $this->post(self::fields(), self::KEY_1));
        } finally {
            $db->query('DROP TRIGGER IF EXISTS uo_payments_norow');
        }
        $this->post(self::fields(['event' => 'subscription-payment']), self::KEY_1);

        $log = (string) file_get_contents($this->log);
        self::assertStringNotContainsString('contoso', $log);
        self::assertStringNotContainsString('198.51.100.7', $log);
        self::assertStringContainsString('refund (refund), click ' . self::CLICK . ', transaction [redacted], account '
            . self::ACCOUNT, $log);
        self::assertStringContainsString('[redacted] (ignored)', $log);
        self::assertStringContainsString('left from [redacted] (ignored)', $log);
        self::assertStringContainsString('could not be recorded: ', $log);
        self::assertStringContainsString('fixture: [redacted] is not a row', $log);
        self::assertStringContainsString('subscription-payment (ignored)', $log);
        self::assertStringContainsString('transaction PK-TX-0001', $log);
    }

    /** A held notification refused for good is named in the server log without an address its transaction holds. */
    public function testTheServerLogNamesNoAddressOfAHeldTransactionItRefuses(): void
    {
        $db = self::requireScratch();
        $heldRows = '202_held_payment_notifications WHERE user_id = ' . self::ACCOUNT;
        self::q('DELETE FROM ' . $heldRows);
        $request = new InboundRequest('POST', '', ['transaction_id' => 'x'], '203.0.113.9', '203.0.113.9', 'test');
        try {
            foreach (['10', '11'] as $amount) {
                (new Processor($db))->process(
                    new Notification(NotificationKind::SALE, 'sales', 'pat@contoso.example', null, $amount, 'EUR', self::CLICK),
                    new Verification([self::ACCOUNT => 0]),
                    new PayKickstartAdapter(),
                    $request
                );
            }
            self::countIn('EUR');
            self::assertSame(1, (new HeldReplay($db))->replay(self::ACCOUNT, 'paykickstart')['refused']);
            $log = (string) file_get_contents($this->log);
            self::assertStringContainsString('Transaction [redacted] is already recorded on click ' . self::CLICK, $log);
            self::assertStringNotContainsString('contoso', $log);
        } finally {
            self::countIn('USD');
            self::q('DELETE FROM ' . $heldRows);
        }
    }

    /** @return list<array<string, string|null>> the account's held rows, in the order they arrived */
    private static function heldRows(): array
    {
        $result = self::requireScratch()->query('SELECT held_id, kind, transaction_id, notification_key, body_key'
            . ' FROM 202_held_payment_notifications WHERE user_id = ' . self::ACCOUNT . ' ORDER BY held_id');
        self::assertInstanceOf(\mysqli_result::class, $result);

        return $result->fetch_all(MYSQLI_ASSOC);
    }
}
