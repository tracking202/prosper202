<?php

declare(strict_types=1);

namespace Tests\PaymentNotification;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\ClickRecord;
use Prosper202\Click\MysqlClickRepository;
use Prosper202\Conversion\Ledger\MatchMethod;
use Prosper202\Conversion\Ledger\MysqlConversionLedger;
use Prosper202\Conversion\MysqlConversionRepository;
use Prosper202\Database\Connection;
use Prosper202\Ltv\WebhookDispatcher;
use Prosper202\PaymentNotification\ClickBank\ClickBankAdapter;
use Prosper202\PaymentNotification\InboundRequest;
use Prosper202\PaymentNotification\Outcome;
use Prosper202\PaymentNotification\OutcomeKind;
use Prosper202\PaymentNotification\Receiver;
use Prosper202\PaymentNotification\Response;

/**
 * ClickBank's INS end to end on a real server, for more than one account:
 * each account's key read from 202_users_pref.cb_key, the decryption, the
 * processor and the real conversion writer, and the rows they leave.
 * cb202.php is the Receiver and a Slack notice; the live pass posts to it.
 *
 * @group integration
 */
final class ClickBankInsIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const FIRST = 991001;
    private const SECOND = 991002;
    private const SHARING = 991003;
    private const EUROS = 991004;
    /** An account deleted in Account › Users, whose preferences row still holds its key. */
    private const DELETED = 991006;
    private const CLICK = 99100101;
    private const SECOND_CLICK = 99100111;
    private const SHARING_CLICK = 99100121;
    private const EUROS_CLICK = 99100131;
    private const DELETED_CLICK = 99100151;

    private const FIRST_KEY = 'FIRSTACCOUNT0001';
    private const SECOND_KEY = 'SECONDACCOUNT001';
    private const EUROS_KEY = 'EUROACCOUNT00001';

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
        $currencies = [
            self::FIRST => 'USD', self::SECOND => 'USD', self::SHARING => 'USD', self::EUROS => 'EUR',
            self::DELETED => 'USD',
        ];
        foreach ($currencies as $user => $currency) {
            self::user($user);
            self::q("INSERT INTO 202_users_pref SET user_id = $user, user_account_currency = '$currency'");
            self::q("INSERT INTO 202_aff_campaigns SET aff_campaign_id = $user, user_id = $user, aff_network_id = 1,"
                . " aff_campaign_name = 'cb$user',"
                . " aff_campaign_url = 'https://x.vendor.hop.clickbank.net/?tid=[[subid]]',"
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
        $db = self::requireScratch();
        foreach (self::CLICK_TABLES as $table) {
            self::q("DELETE FROM $table WHERE click_id BETWEEN " . self::CLICK . ' AND ' . (self::CLICK + 99));
        }
        self::q('DELETE FROM 202_conversion_logs WHERE click_id BETWEEN ' . self::CLICK . ' AND ' . (self::CLICK + 99));
        self::q('DELETE FROM 202_provider_receipt_claims WHERE click_id BETWEEN ' . self::CLICK . ' AND ' . (self::CLICK + 99));
        self::key(self::FIRST, self::FIRST_KEY);
        self::key(self::SECOND, self::SECOND_KEY);
        self::key(self::SHARING, null);
        self::key(self::EUROS, self::EUROS_KEY);
        self::key(self::DELETED, null);
        self::q('UPDATE 202_users_pref SET cb_verified = 0 WHERE user_id IN (' . self::users() . ')');
        $repo = new MysqlClickRepository(new Connection($db));
        $clicks = [
            self::CLICK => self::FIRST, self::SECOND_CLICK => self::SECOND, self::SHARING_CLICK => self::SHARING,
            self::EUROS_CLICK => self::EUROS, self::DELETED_CLICK => self::DELETED,
        ];
        foreach ($clicks as $click => $user) {
            $repo->recordClick(new ClickRecord(
                clickId: $click,
                userId: $user,
                clickTime: time() - 600,
                affCampaignId: $user,
                clickPayout: '30.00',
                recordsCampaignRows: false,
            ));
        }
        $this->log = (string) tempnam(sys_get_temp_dir(), 'p202-cb-log');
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

    private static function users(): string
    {
        return implode(', ', [self::FIRST, self::SECOND, self::SHARING, self::EUROS]);
    }

    private static function cleanUp(): void
    {
        $range = 'BETWEEN ' . self::CLICK . ' AND ' . (self::CLICK + 99);
        self::q('DELETE FROM 202_attribution_pending WHERE conv_id IN'
            . " (SELECT conv_id FROM 202_conversion_logs WHERE click_id $range)");
        foreach ([...self::CLICK_TABLES, '202_conversion_logs'] as $table) {
            self::q("DELETE FROM $table WHERE click_id $range");
        }
        $users = self::users() . ', ' . self::DELETED;
        self::q("DELETE FROM 202_aff_campaigns WHERE user_id IN ($users)");
        self::q("DELETE FROM 202_users_pref WHERE user_id IN ($users)");
        self::q("DELETE FROM 202_users WHERE user_id IN ($users)");
    }

    private static function key(int $user, ?string $key): void
    {
        $value = $key === null ? 'NULL' : self::str($key);
        self::q("UPDATE 202_users_pref SET cb_key = $value WHERE user_id = $user");
    }

    /** One default sale time per test, so a retry posted a second later is the same order. */
    private ?int $soldAt = null;

    /** @param array<string, mixed> $overrides */
    private function post(array $overrides, string $key): Outcome
    {
        $this->soldAt ??= time() - 60;
        $order = ClickBankAdapterTest::sale($overrides + [
            'trackingCodes' => [(string) self::CLICK],
            'transactionTime' => self::stated($this->soldAt),
        ]);

        return $this->deliver(ClickBankAdapterTest::body($order, $key));
    }

    /** A Unix time as ClickBank states it, in a zone of its own. */
    private static function stated(int $time): string
    {
        return (new \DateTimeImmutable('@' . $time))->setTimezone(new \DateTimeZone('-06:00'))->format('Y-m-d\TH:i:sP');
    }

    private function deliver(string $body, string $method = 'POST'): Outcome
    {
        $peer = '203.0.113.9';
        $request = new InboundRequest($method, 'application/json', [], $peer, $peer, 'ClickBank', $body);

        return (new Receiver(new ClickBankAdapter(), self::requireScratch()))->receive($request);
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

    /** @return array<int, string> */
    private static function verifiedFlags(): array
    {
        $result = self::requireScratch()->query('SELECT user_id, cb_verified FROM 202_users_pref WHERE user_id IN ('
            . self::users() . ') ORDER BY user_id');
        self::assertInstanceOf(\mysqli_result::class, $result);

        return array_column($result->fetch_all(MYSQLI_ASSOC), 'cb_verified', 'user_id');
    }

    private static function assertOutcome(OutcomeKind $kind, int $status, Outcome $outcome): void
    {
        self::assertSame($kind, $outcome->kind, $outcome->message);
        self::assertSame($status, Response::status($outcome->kind));
    }

    /** A refusal inside parse() logs the type and receipt it read, as the Processor's answers do. */
    public function testARefusalLogsTheTypeAndReceiptItCouldRead(): void
    {
        self::q('DELETE FROM 202_inbound_log WHERE user_id = ' . self::FIRST);
        $refused = $this->post(['receipt' => 'REFUSED1', 'trackingCodes' => ['not-a-click']], self::FIRST_KEY);
        self::assertOutcome(OutcomeKind::MALFORMED, 400, $refused);

        self::assertStringContainsString('ClickBank notification from 203.0.113.9: malformed (400), SALE, transaction'
            . ' REFUSED1: The first tracking code is "not-a-click"', (string) file_get_contents($this->log));
        $logged = self::requireScratch()->query('SELECT outcome, transaction_id FROM 202_inbound_log WHERE user_id = '
            . self::FIRST . ' ORDER BY inbound_id');
        self::assertInstanceOf(\mysqli_result::class, $logged);
        self::assertSame([['malformed', 'REFUSED1']], $logged->fetch_all(MYSQLI_NUM));
    }

    public function testEachAccountsSaleIsRecordedWithItsOwnKey(): void
    {
        $first = $this->post([], self::FIRST_KEY);
        $second = $this->post(['receipt' => 'SECONDR1', 'trackingCodes' => [(string) self::SECOND_CLICK],
            'totalAccountAmount' => 12.5], self::SECOND_KEY);

        self::assertOutcome(OutcomeKind::RECORDED, 200, $first);
        self::assertSame('Recorded transaction CWOGBZLN on click ' . self::CLICK . ' at 37.62.', $first->message);
        self::assertSame(self::FIRST, $first->accountId);
        self::assertOutcome(OutcomeKind::RECORDED, 200, $second);
        self::assertSame(self::SECOND, $second->accountId);
        self::assertSame([
            [
                'click_id' => (string) self::CLICK, 'user_id' => (string) self::FIRST, 'transaction_id' => 'CWOGBZLN',
                'click_payout' => '37.62000', 'source' => 'clickbank', 'pixel_type' => '2', 'reverses_conv_id' => null,
                'deleted' => '0', 'ip' => '203.0.113.9',
            ],
            [
                'click_id' => (string) self::SECOND_CLICK, 'user_id' => (string) self::SECOND,
                'transaction_id' => 'SECONDR1', 'click_payout' => '12.50000', 'source' => 'clickbank',
                'pixel_type' => '2', 'reverses_conv_id' => null, 'deleted' => '0', 'ip' => '203.0.113.9',
            ],
        ], self::conversions());

        $log = (string) file_get_contents($this->log);
        self::assertStringContainsString('ClickBank notification: recorded (200), SALE (sale), click ' . self::CLICK
            . ', transaction CWOGBZLN, account ' . self::FIRST, $log);
        self::assertStringContainsString('ClickBank notification: recorded (200), SALE (sale), click '
            . self::SECOND_CLICK . ', transaction SECONDR1, account ' . self::SECOND, $log);
        foreach (['buyer@example.com', 'Test Guy', self::FIRST_KEY, self::SECOND_KEY] as $private) {
            self::assertStringNotContainsString($private, $log);
        }
    }

    /** A notification ClickBank sent late is dated when the sale happened, read with its offset. */
    public function testASaleIsDatedWhenClickBankSaysItHappened(): void
    {
        $clickTime = (int) self::scalar(
            'SELECT click_time FROM 202_clicks WHERE click_id = ' . self::CLICK . ' LIMIT 1'
        );

        $stated = $this->post(['transactionTime' => self::stated($clickTime + 120)], self::FIRST_KEY);
        self::assertOutcome(OutcomeKind::RECORDED, 200, $stated);
        self::assertSame(
            (string) ($clickTime + 120),
            self::scalar("SELECT conv_time FROM 202_conversion_logs WHERE transaction_id = 'CWOGBZLN'")
        );

        $before = time();
        $order = ClickBankAdapterTest::sale(['receipt' => 'NOTIMEGIVEN', 'trackingCodes' => [(string) self::CLICK]]);
        unset($order['transactionTime']);
        $untimed = $this->deliver(ClickBankAdapterTest::body($order, self::FIRST_KEY));
        self::assertOutcome(OutcomeKind::RECORDED, 200, $untimed);
        $arrived = (int) self::scalar("SELECT conv_time FROM 202_conversion_logs WHERE transaction_id = 'NOTIMEGIVEN'");
        self::assertGreaterThanOrEqual($before, $arrived, 'no time stated: dated on arrival');

        $badTime = ['receipt' => 'BADTIME1', 'transactionTime' => '2026-13-01T00:00:00-06:00'];
        $bad = $this->post($badTime, self::FIRST_KEY);
        self::assertOutcome(OutcomeKind::MALFORMED, 400, $bad);
        self::assertStringStartsWith('transactionTime is "2026-13-01T00:00:00-06:00"', $bad->message);
        self::assertCount(2, self::conversions());
    }

    private static function scalar(string $sql): ?string
    {
        $result = self::requireScratch()->query($sql);
        self::assertInstanceOf(\mysqli_result::class, $result);
        $row = $result->fetch_row();

        return $row === null || $row[0] === null ? null : (string) $row[0];
    }

    public function testOneAccountsKeyOnAnotherAccountsClickReadsAsNoClick(): void
    {
        $foreign = $this->post(['trackingCodes' => [(string) self::SECOND_CLICK]], self::FIRST_KEY);
        $missing = $this->post(['trackingCodes' => [(string) (self::CLICK + 98)]], self::FIRST_KEY);

        self::assertOutcome(OutcomeKind::UNKNOWN_CLICK, 404, $foreign);
        self::assertOutcome(OutcomeKind::UNKNOWN_CLICK, 404, $missing);
        self::assertSame(
            str_replace((string) self::SECOND_CLICK, 'N', $foreign->message),
            str_replace((string) (self::CLICK + 98), 'N', $missing->message),
            'a click of another account answers as one that does not exist'
        );
        self::assertOutcome(OutcomeKind::UNKNOWN_CLICK, 404, $this->post([], self::SECOND_KEY));
        self::assertSame([], self::conversions());
    }

    public function testATestMarksOnlyTheAccountWhoseKeyDecryptsItVerified(): void
    {
        $test = $this->post(['transactionType' => 'TEST', 'receipt' => '********'], self::SECOND_KEY);

        self::assertOutcome(OutcomeKind::TEST, 200, $test);
        self::assertSame(self::SECOND, $test->accountId);
        self::assertSame(
            [self::FIRST => '0', self::SECOND => '1', self::SHARING => '0', self::EUROS => '0'],
            self::verifiedFlags()
        );
        self::assertSame([], self::conversions());
        self::assertStringContainsString(
            'ClickBank notification: test (200), TEST (test), account ' . self::SECOND,
            (string) file_get_contents($this->log)
        );
    }

    public function testATestThatCannotBeMarkedVerifiedFailsSoClickBankShowsIt(): void
    {
        self::q('ALTER TABLE 202_users_pref CHANGE cb_verified cb_verified_gone tinyint(1) NOT NULL DEFAULT 0');
        try {
            $test = $this->post(['transactionType' => 'TEST'], self::FIRST_KEY);
        } finally {
            self::q('ALTER TABLE 202_users_pref CHANGE cb_verified_gone cb_verified tinyint(1) NOT NULL DEFAULT 0');
        }

        self::assertOutcome(OutcomeKind::FAILED, 500, $test);
        self::assertStringContainsString('could not mark the key verified', $test->message);
        self::assertStringContainsString(
            'ClickBank notification: the TEST verified for account ' . self::FIRST
            . ', which could not be marked verified',
            (string) file_get_contents($this->log)
        );
    }

    public function testAKeyTwoAccountsStoreIsRefusedAndRecordsNothing(): void
    {
        self::key(self::SHARING, self::FIRST_KEY);

        $sale = $this->post([], self::FIRST_KEY);
        $test = $this->post(['transactionType' => 'TEST'], self::FIRST_KEY);

        self::assertOutcome(OutcomeKind::AMBIGUOUS_ACCOUNT, 409, $sale);
        self::assertOutcome(OutcomeKind::AMBIGUOUS_ACCOUNT, 409, $test);
        self::assertSame([], self::conversions());
        self::assertSame(
            [self::FIRST => '0', self::SECOND => '0', self::SHARING => '0', self::EUROS => '0'],
            self::verifiedFlags()
        );
        $log = (string) file_get_contents($this->log);
        self::assertStringContainsString('ClickBank notification: accounts ' . self::FIRST . ', ' . self::SHARING
            . ' store the secret key it decrypts with, so it is refused', $log);
        self::assertStringContainsString('ClickBank notification from 203.0.113.9: ambiguous_account (409)', $log);
        // The other account's own key is not affected.
        $second = $this->post(['trackingCodes' => [(string) self::SECOND_CLICK]], self::SECOND_KEY);
        self::assertOutcome(OutcomeKind::RECORDED, 200, $second);
    }

    /**
     * A deleted account owns no key: the live account that stores its key
     * now is the only one the key names (a notification was refused as a key
     * two accounts store, with nothing in the UI to clear the deleted
     * account's copy), and a key only it stores decrypts nothing. An account
     * switched off in Account › Users still owns its key.
     */
    public function testADeletedAccountsStoredKeyIsNoSecondAccount(): void
    {
        self::key(self::DELETED, self::FIRST_KEY);

        $sale = $this->post([], self::FIRST_KEY);
        self::assertOutcome(OutcomeKind::RECORDED, 200, $sale);
        self::assertSame(self::FIRST, $sale->accountId);
        self::assertOutcome(OutcomeKind::TEST, 200, $this->post(['transactionType' => 'TEST'], self::FIRST_KEY));
        self::assertSame('1', self::verifiedFlags()[self::FIRST]);
        self::assertSame('0', (string) self::scalar(
            'SELECT cb_verified FROM 202_users_pref WHERE user_id = ' . self::DELETED
        ));

        self::key(self::DELETED, 'DELETEDACCOUNT01');
        $onlyDeleted = ['trackingCodes' => [(string) self::DELETED_CLICK], 'receipt' => 'DELETEDR1'];
        self::assertOutcome(OutcomeKind::UNVERIFIED, 403, $this->post($onlyDeleted, 'DELETEDACCOUNT01'));
        self::assertSame(
            [[(string) self::CLICK, (string) self::FIRST]],
            array_map(static fn (array $r): array => [$r['click_id'], $r['user_id']], self::conversions())
        );

        self::q('UPDATE 202_users SET user_active = 0 WHERE user_id = ' . self::SECOND);
        try {
            $off = $this->post(
                ['trackingCodes' => [(string) self::SECOND_CLICK], 'receipt' => 'SECONDOFF'],
                self::SECOND_KEY
            );
        } finally {
            self::q('UPDATE 202_users SET user_active = 1 WHERE user_id = ' . self::SECOND);
        }
        self::assertOutcome(OutcomeKind::RECORDED, 200, $off);
        self::assertSame(self::SECOND, $off->accountId);
    }

    public function testAReplayIsADuplicateAndAnotherAmountUnderItsReceiptIsRefused(): void
    {
        $this->post([], self::FIRST_KEY);

        self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->post([], self::FIRST_KEY));
        self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->post(['totalAccountAmount' => 37.62], self::FIRST_KEY));
        $changed = $this->post(['totalAccountAmount' => '40.00'], self::FIRST_KEY);
        self::assertOutcome(OutcomeKind::CONFLICT, 409, $changed);
        self::assertSame('Transaction CWOGBZLN is already recorded on click ' . self::CLICK
            . ' at 37.62; this notification states 40.00. Nothing was changed.', $changed->message);
        self::assertCount(1, self::conversions());
    }

    public function testWhatNoStoredKeyDecryptsIsRefusedAndWritesNothing(): void
    {
        $stranger = $this->post([], 'NOBODYSTORESTHIS');
        self::assertOutcome(OutcomeKind::UNVERIFIED, 403, $stranger);
        self::assertSame('The notification\'s encryption does not verify with any ClickBank secret key stored in'
            . ' Prosper202 (Account > API integrations > ClickBank); nothing was recorded.', $stranger->message);

        // The key a sharing account would hold, before it holds it.
        self::assertOutcome(OutcomeKind::UNVERIFIED, 403, $this->post(
            ['trackingCodes' => [(string) self::SHARING_CLICK]],
            'SHARINGACCOUNT01'
        ));
        $get = $this->deliver(ClickBankAdapterTest::body(ClickBankAdapterTest::sale(), self::FIRST_KEY), 'GET');
        self::assertOutcome(OutcomeKind::METHOD_NOT_ALLOWED, 405, $get);
        self::assertOutcome(OutcomeKind::MALFORMED, 400, $this->deliver('{"notification":"x"}'));
        self::assertSame([], self::conversions());
        self::assertStringContainsString(
            'ClickBank notification from 203.0.113.9: unverified (403)',
            (string) file_get_contents($this->log)
        );
    }

    public function testAKeyStoredWithSpaceAroundItStillDecrypts(): void
    {
        self::key(self::FIRST, '  ' . self::FIRST_KEY . "\n");

        self::assertOutcome(OutcomeKind::RECORDED, 200, $this->post([], self::FIRST_KEY));
    }

    public function testASaleWithNoTrackingCodeRecordsNothingAndSaysWhy(): void
    {
        $outcome = $this->post(['trackingCodes' => []], self::FIRST_KEY);

        self::assertOutcome(OutcomeKind::NO_CLICK, 200, $outcome);
        self::assertSame('Verified. The SALE notification of transaction CWOGBZLN carries no tracking code or'
            . ' extclid (the HopLink had no tid=[[subid]] or extclid=[[subid]]), so it names no click and nothing was'
            . ' recorded.', $outcome->message);
        self::assertSame([], self::conversions());
        self::assertStringContainsString(
            'ClickBank notification: no_click (200), SALE (sale), transaction CWOGBZLN: Verified. The SALE',
            (string) file_get_contents($this->log)
        );
        self::assertOutcome(
            OutcomeKind::MALFORMED,
            400,
            $this->post(['trackingCodes' => [self::CLICK . '.9']], self::FIRST_KEY)
        );
    }

    /**
     * ClickBank's amounts are USD. An account that counts in another currency
     * records them as stated, as 1.9.56 did, and the answer says so.
     */
    public function testProviderCurrencySurvivesAChangeBetweenSaleAndReceipt(): void
    {
        $user = self::FIRST;
        $time = time();
        self::q("INSERT INTO 202_ltv_webhooks SET user_id=$user, webhook_secret='fake',
            webhook_url='https://maxx.example.test/hooks', created_at=1, updated_at=1");
        $hook = self::requireScratch()->insert_id;
        try {
            self::q("INSERT INTO 202_currency_changes SET user_id=$user, changed_at=" . ($time - 240)
                . ", from_currency='EUR', to_currency='USD', kind='change'");
            foreach (['EARLYUSD' => $time - 360, 'LATEUSD' => $time - 60] as $receipt => $at) {
                self::assertOutcome(OutcomeKind::RECORDED, 200, $this->post([
                    'receipt' => $receipt, 'transactionTime' => self::stated($at),
                ], self::FIRST_KEY));
            }
            $events = self::requireScratch()->query("SELECT payload FROM 202_ltv_webhook_deliveries
                WHERE webhook_id=$hook ORDER BY delivery_id")->fetch_all(MYSQLI_ASSOC);
            self::assertCount(2, $events);
            foreach ($events as $i => $event) {
                $sale = json_decode($event['payload'], true, 512, JSON_THROW_ON_ERROR)['data']['payload'];
                self::assertSame('USD', $sale['currency']);
                self::assertSame(37.62, $sale['payout']);
                self::assertSame($i === 1, $sale['paid_order']);
            }
        } finally {
            self::q("DELETE FROM 202_currency_changes WHERE user_id=$user AND changed_at=" . ($time - 240));
            self::q("DELETE FROM 202_ltv_webhook_deliveries WHERE webhook_id=$hook");
            self::q("DELETE FROM 202_ltv_webhooks WHERE webhook_id=$hook");
        }
    }

    public function testAnUnconvertedUsdSaleCannotRewardAEuroExperimentInEitherOrder(): void
    {
        $user = self::EUROS;
        $url = 'https://maxx.example.test/hooks';
        self::q("INSERT INTO 202_ltv_webhooks SET user_id=$user, webhook_secret='fake',
            webhook_url='$url',created_at=1,updated_at=1");
        $webhook = self::requireScratch()->insert_id;
        $state = json_encode(['webhook_id' => $webhook, 'config' => [
            'paid_confirmation_v1' => true, 'hook_url' => $url, 'enabled_events' => ['*'],
        ]], JSON_THROW_ON_ERROR);
        try {
            self::q("UPDATE 202_users_pref SET lpo_status='active', lpo_bridge_config=" . self::str($state)
                . " WHERE user_id=$user");
            foreach (['GENFIRST', 'PROFIRST'] as $receipt) {
                $postback = static fn () => p202RecordLegacyConversion(self::requireScratch(), self::EUROS_CLICK, 2,
                    MatchMethod::CLICK_ID, ['user_id' => $user, 'source' => 'postback', 'transaction_id' => $receipt,
                        'use_pixel_payout' => true, 'payout' => '37.62']);
                if ($receipt === 'GENFIRST') {
                    self::assertTrue($postback()['recorded']);
                }
                $provider = $this->post(['receipt' => $receipt, 'trackingCodes' => [(string) self::EUROS_CLICK]], self::EUROS_KEY);
                self::assertOutcome($receipt === 'GENFIRST' ? OutcomeKind::DUPLICATE : OutcomeKind::RECORDED, 200, $provider);
                self::assertSame('duplicate', $postback()['reason']);
            }
            self::assertCount(2, self::conversions());
            $events = self::requireScratch()->query("SELECT event_name, payload FROM 202_ltv_webhook_deliveries
                WHERE webhook_id=$webhook")->fetch_all(MYSQLI_ASSOC);
            self::assertSame(['conversion.recorded', 'conversion.recorded'], array_column($events, 'event_name'));
            foreach ($events as $event) {
                $sale = json_decode($event['payload'], true, 512, JSON_THROW_ON_ERROR)['data']['payload'];
                self::assertSame('USD', $sale['currency']);
                self::assertFalse($sale['paid_order']);
            }
        } finally {
            self::q("DELETE FROM 202_ltv_webhook_deliveries WHERE webhook_id=$webhook");
            self::q("DELETE FROM 202_ltv_webhooks WHERE webhook_id=$webhook");
            self::q("UPDATE 202_users_pref SET lpo_status=DEFAULT, lpo_bridge_config=DEFAULT WHERE user_id=$user");
        }
    }

    public function testAnAccountThatCountsInAnotherCurrencyRecordsTheUsdAmountAndIsToldSo(): void
    {
        $outcome = $this->post(['trackingCodes' => [(string) self::EUROS_CLICK]], self::EUROS_KEY);

        self::assertOutcome(OutcomeKind::RECORDED, 200, $outcome);
        self::assertStringEndsWith(' at 37.62. The amount is in USD and this account counts in EUR; Prosper202 does'
            . ' not convert it, so it stands as stated.', $outcome->message);
        self::assertSame(
            [[(string) self::EUROS_CLICK, '37.62000']],
            array_map(static fn (array $r): array => [$r['click_id'], $r['click_payout']], self::conversions())
        );
        self::assertStringContainsString('this account counts in EUR', (string) file_get_contents($this->log));

        $refund = $this->post(
            ['trackingCodes' => [(string) self::EUROS_CLICK], 'transactionType' => 'RFND', 'totalAccountAmount' => '-10.00'],
            self::EUROS_KEY
        );
        self::assertOutcome(OutcomeKind::REVERSED, 200, $refund);
        self::assertStringEndsWith('so it stands as stated.', $refund->message);
    }

    /**
     * The USD amount of an account that counts in euros is recorded as USD,
     * its refund with it, and every reader says so: the click's breakdown,
     * the conversions API, what the reports' totals hold in another
     * currency, and the offline conversion file's line.
     */
    public function testAUsdAmountOnAnAccountThatCountsInEurosIsRecordedAndShownAsUsd(): void
    {
        $db = self::requireScratch();
        $conn = new Connection($db);
        self::assertOutcome(OutcomeKind::RECORDED, 200, $this->post(['trackingCodes' => [(string) self::EUROS_CLICK]], self::EUROS_KEY));
        self::assertOutcome(OutcomeKind::REVERSED, 200, $this->post(
            ['trackingCodes' => [(string) self::EUROS_CLICK], 'transactionType' => 'RFND', 'totalAccountAmount' => '-10.00'],
            self::EUROS_KEY
        ));

        $rows = $db->query('SELECT conv_id, click_payout, currency, stated_amount, stated_currency FROM 202_conversion_logs'
            . ' WHERE click_id = ' . self::EUROS_CLICK . ' ORDER BY conv_id')->fetch_all(MYSQLI_ASSOC);
        self::assertSame(
            [['37.62000', 'USD', null, null], ['-10.00000', 'USD', null, null]],
            array_map(static fn (array $r): array => [$r['click_payout'], $r['currency'], $r['stated_amount'], $r['stated_currency']], $rows),
            'as sent, in the currency ClickBank states, and the refund in its sale\'s'
        );

        $breakdown = (new \Prosper202\Conversion\Ledger\ClickBreakdown($conn))->forClick(self::EUROS_CLICK, self::EUROS);
        self::assertSame(['USD', 'USD'], array_column($breakdown['rows'], 'currency'));
        self::assertSame(['USD', false], [$breakdown['click']['value_currency'], $breakdown['click']['mixed_currencies']]);

        $api = (new \Api\V3\Controllers\ConversionsController($db, self::EUROS))->get((int) $rows[0]['conv_id'])['data'];
        self::assertSame(['USD', 37.62], [$api['currency'], $api['click_payout']]);

        self::assertSame(
            [['currency' => 'USD', 'conversions' => 1, 'amount' => '27.62000']],
            \Prosper202\Conversion\Ledger\RevenueCurrencies::others($conn, self::EUROS, 'EUR', null, null),
            'the reports\' notice: one conversion, net of its refund, in USD on an account that counts in EUR'
        );
        $summary = (new \Api\V3\Controllers\ReportsController($db, self::EUROS))->summary([]);
        self::assertSame('EUR', $summary['data']['currency']);
        self::assertSame([['currency' => 'USD', 'conversions' => 1, 'amount' => 27.62]], $summary['other_currencies']);

        // The offline file, read once the click is old enough for the platforms to take it.
        self::q('DELETE FROM 202_google WHERE click_id = ' . self::EUROS_CLICK);
        self::q('INSERT INTO 202_google SET click_id = ' . self::EUROS_CLICK . ", gclid = 'EAIaIQ_clickbank', gbraid = '', wbraid = '',"
            . " ttclid = '', msclkid = '', fbclid = '', utm_source_id = 0, utm_medium_id = 0, utm_campaign_id = 0, utm_term_id = 0, utm_content_id = 0");
        $later = time() + 7 * 3600;
        (new \Prosper202\OfflineConversion\ConversionNames($conn))->save(self::EUROS, [
            \Prosper202\OfflineConversion\ConversionNames::GOOGLE => [0 => 'Sale'],
        ], $later);
        [$handle, $file] = \Prosper202\OfflineConversion\OfflineFile::write(
            $conn,
            self::EUROS,
            new \Prosper202\OfflineConversion\ExportOptions(\Prosper202\OfflineConversion\Format::GOOGLE, 30, $later)
        );
        rewind($handle);
        $lines = explode("\r\n", trim((string) stream_get_contents($handle)));
        fclose($handle);
        try {
            self::assertCount(2, $lines, 'the header and the sale');
            self::assertSame(['27.62', 'USD'], array_slice(explode(',', $lines[1]), 5, 2), 'the value net of the refund, in USD');
            self::assertSame('EUR', $file->currency, 'the summary states the account\'s currency now');
        } finally {
            self::q('DELETE FROM 202_google WHERE click_id = ' . self::EUROS_CLICK);
            self::q('DELETE FROM 202_offline_conversion_names WHERE user_id = ' . self::EUROS);
        }
    }

    /**
     * 1.9.56 credited a ClickBank sale on the click alone and wrote no row
     * under its receipt. A refund of it takes its amount back from the value
     * the click carried over, once per receipt and never below 0.
     */
    public function testARefundOfASaleCreditedBeforeTheUpgradeTakesItBackFromTheCarriedValue(): void
    {
        self::q("UPDATE 202_clicks SET click_lead = 1, click_payout = '47.00' WHERE click_id = " . self::CLICK);
        $refund = [
            'transactionType' => 'RFND', 'receipt' => 'OLDSALE1', 'totalAccountAmount' => '-30.00',
            'transactionTime' => self::stated(time()),
        ];

        $outcome = $this->post($refund, self::FIRST_KEY);
        self::assertOutcome(OutcomeKind::REVERSED, 200, $outcome);
        self::assertSame('Reversed transaction OLDSALE1 on click ' . self::CLICK . ' by 30.00, from the value the'
            . ' click carried from before the upgrade (no sale under OLDSALE1 was recorded since).', $outcome->message);
        $rows = self::conversions();
        self::assertSame(
            [['legacy_baseline', null, '47.00000'], ['clickbank', 'OLDSALE1', '-30.00000']],
            array_map(static fn (array $r): array => [$r['source'], $r['transaction_id'], $r['click_payout']], $rows)
        );
        self::assertSame(self::conversionIds()[0], $rows[1]['reverses_conv_id']);
        self::assertSame('17.00000', self::clickPayout());

        // ClickBank's retry is the same refund; another reversal of that receipt is refused.
        self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->post(['attemptCount' => 2] + $refund, self::FIRST_KEY));
        $chargeback = $this->post(['transactionType' => 'CGBK'] + $refund, self::FIRST_KEY);
        self::assertOutcome(OutcomeKind::CONFLICT, 409, $chargeback);
        self::assertStringContainsString('was already taken back from the value click', $chargeback->message);

        // Another pre-upgrade receipt takes back at most what is left.
        $rebill = $this->post(['receipt' => 'OLDBILL1', 'totalAccountAmount' => '-20.00'] + $refund, self::FIRST_KEY);
        self::assertOutcome(OutcomeKind::REVERSED, 200, $rebill);
        self::assertStringContainsString('by 17, all that was left of it: this RFND states 20.00', $rebill->message);
        self::assertSame('0.00000', self::clickPayout());
        // Its retry, once nothing is left, is still that refund, not one with nothing to reverse.
        $retry = $this->post(['attemptCount' => 2, 'receipt' => 'OLDBILL1', 'totalAccountAmount' => '-20.00'] + $refund, self::FIRST_KEY);
        self::assertOutcome(OutcomeKind::DUPLICATE, 200, $retry);
        $more = $this->post(['receipt' => 'OLDBILL2', 'totalAccountAmount' => '-5.00'] + $refund, self::FIRST_KEY);
        self::assertOutcome(OutcomeKind::NOTHING_TO_REVERSE, 404, $more);
        self::assertStringContainsString('Nothing is left of the value click', $more->message);
        self::assertCount(3, self::conversions());
    }

    /** A click 1.9.56 left below 0 carried nothing over: a refund naming no sale takes nothing from a later sale. */
    public function testARefundNamingNoSaleTakesNothingFromAClickCarriedOverBelowZero(): void
    {
        self::q("UPDATE 202_clicks SET click_lead = 1, click_payout = '-10.00' WHERE click_id = " . self::CLICK);
        self::assertOutcome(
            OutcomeKind::RECORDED,
            200,
            $this->post(['receipt' => 'NEWSALE1', 'totalAccountAmount' => '30.00'], self::FIRST_KEY)
        );
        $before = self::clickPayout();

        $refund = $this->post([
            'transactionType' => 'RFND', 'receipt' => 'OLDSALE1', 'totalAccountAmount' => '-10.00',
            'transactionTime' => self::stated(time()),
        ], self::FIRST_KEY);
        self::assertOutcome(OutcomeKind::NOTHING_TO_REVERSE, 404, $refund);
        self::assertStringContainsString('Nothing is left of the value click', $refund->message);
        self::assertSame($before, self::clickPayout());
        self::assertCount(2, self::conversions());
    }

    /** A baseline whose superseded reason is empty is live, as the reports count it. */
    public function testARefundTakesBackFromABaselineWhoseSupersededReasonIsEmpty(): void
    {
        self::q("UPDATE 202_clicks SET click_lead = 1, click_payout = '47.00' WHERE click_id = " . self::CLICK);
        $refund = [
            'transactionType' => 'RFND', 'receipt' => 'OLDSALE1', 'totalAccountAmount' => '-10.00',
            'transactionTime' => self::stated(time()),
        ];
        self::assertOutcome(OutcomeKind::REVERSED, 200, $this->post($refund, self::FIRST_KEY));
        self::q("UPDATE 202_conversion_logs SET superseded_reason = '' WHERE click_id = " . self::CLICK
            . " AND source = 'legacy_baseline'");

        $second = $this->post(['receipt' => 'OLDSALE2'] + $refund, self::FIRST_KEY);
        self::assertOutcome(OutcomeKind::REVERSED, 200, $second);
        self::assertSame('27.00000', self::clickPayout());
    }

    /** Only a value carried from before the upgrade is taken back from: a click the ledger valued is not. */
    public function testARefundNamingNoSaleOnAClickTheLedgerValuedStillFindsNothing(): void
    {
        $this->post(['trackingCodes' => [(string) self::SECOND_CLICK], 'receipt' => 'SECONDR1'], self::SECOND_KEY);
        $missing = $this->post(
            ['trackingCodes' => [(string) self::SECOND_CLICK], 'transactionType' => 'RFND', 'receipt' => 'NEVERSOLD',
                'totalAccountAmount' => '-5.00'],
            self::SECOND_KEY
        );
        self::assertOutcome(OutcomeKind::NOTHING_TO_REVERSE, 404, $missing);
        self::assertCount(1, self::conversions());
    }

    public function testOtherTransactionTypesAreAcknowledgedAndLogged(): void
    {
        $this->post([], self::FIRST_KEY);
        foreach (['CANCEL-REBILL', 'UNCANCEL-REBILL', 'ABANDONED_ORDER'] as $type) {
            $outcome = $this->post(['transactionType' => $type], self::FIRST_KEY);
            self::assertOutcome(OutcomeKind::IGNORED, 200, $outcome);
            self::assertSame(self::FIRST, $outcome->accountId);
            self::assertStringContainsString(
                'ClickBank notification: ignored (200), ' . $type . ' (ignored), account ' . self::FIRST,
                (string) file_get_contents($this->log)
            );
        }
        self::assertSame(['37.62000'], array_column(self::conversions(), 'click_payout'));
    }

    /**
     * A product change can refund part of the last payment, and no article
     * says whether its SUBSCRIPTION-CHG or a refund carries that money: it
     * records nothing, and its answer, which Setup › Inbound Log keeps, says
     * what it stated, whatever that is.
     */
    public function testAProductChangeRecordsNothingAndItsAnswerSaysWhatItStated(): void
    {
        self::q('DELETE FROM 202_inbound_log WHERE user_id = ' . self::FIRST);
        $this->post([], self::FIRST_KEY);
        $note = ' A product change can refund part of the last payment, and no ClickBank article says whether this'
            . ' notification or a refund carries it, so nothing was taken back.';
        $cases = [
            ['-4.95', 'It states a totalAccountAmount of -4.95 under receipt CWOGBZLN.'],
            [-4.95, 'It states a totalAccountAmount of -4.95 under receipt CWOGBZLN.'],
            [null, 'It states no totalAccountAmount under receipt CWOGBZLN.'],
            ['about five', 'It states a totalAccountAmount of about five under receipt CWOGBZLN.'],
        ];
        foreach ($cases as [$amount, $stated]) {
            $order = ClickBankAdapterTest::sale([
                'transactionType' => 'SUBSCRIPTION-CHG', 'trackingCodes' => [(string) self::CLICK],
                'totalAccountAmount' => $amount,
            ]);
            if ($amount === null) {
                unset($order['totalAccountAmount']);
            }
            $outcome = $this->deliver(ClickBankAdapterTest::body($order, self::FIRST_KEY));
            self::assertOutcome(OutcomeKind::IGNORED, 200, $outcome);
            self::assertSame('Verified. Prosper202 records sales and refunds; a SUBSCRIPTION-CHG notification records'
                . ' nothing. ' . $stated . $note, $outcome->message);
            $logged = self::requireScratch()->query('SELECT outcome, reason, transaction_id FROM 202_inbound_log'
                . ' WHERE user_id = ' . self::FIRST . ' ORDER BY inbound_id DESC LIMIT 1');
            self::assertInstanceOf(\mysqli_result::class, $logged);
            self::assertSame(
                ['outcome' => 'ignored', 'reason' => $outcome->message, 'transaction_id' => 'CWOGBZLN'],
                $logged->fetch_assoc()
            );
        }
        self::assertSame(['37.62000'], array_column(self::conversions(), 'click_payout'));
        self::assertSame('37.62000', self::clickPayout());
    }

    public function testATestVersionOfAnotherTypeIsATest(): void
    {
        $outcome = $this->post(['transactionType' => 'TEST_SALE'], self::FIRST_KEY);

        self::assertOutcome(OutcomeKind::TEST, 200, $outcome);
        self::assertSame([], self::conversions());
        self::assertSame('1', self::verifiedFlags()[self::FIRST]);
    }

    public function testATypeClickBankDoesNotListIsRefusedByName(): void
    {
        $outcome = $this->post(['transactionType' => 'RFND-RB'], self::FIRST_KEY);

        self::assertOutcome(OutcomeKind::MALFORMED, 400, $outcome);
        self::assertSame('transactionType is "RFND-RB", which ClickBank\'s Instant Notification Service article does'
            . ' not list; nothing was recorded.', $outcome->message);
        self::assertSame([], self::conversions());
    }

    public function testARebillIsAnotherConversionUnderItsOwnReceipt(): void
    {
        $this->post([], self::FIRST_KEY);
        $rebill = ['transactionType' => 'BILL', 'receipt' => 'CWOGBZLN-0001', 'totalAccountAmount' => '9.95'];

        $outcome = $this->post($rebill, self::FIRST_KEY);
        self::assertOutcome(OutcomeKind::RECORDED, 200, $outcome);
        self::assertSame('Recorded transaction CWOGBZLN-0001 on click ' . self::CLICK . ' at 9.95.', $outcome->message);
        self::assertOutcome(OutcomeKind::RECORDED, 200, $this->post(
            ['receipt' => 'CWOGBZLN-0002', 'totalAccountAmount' => 9.95] + $rebill,
            self::FIRST_KEY
        ));
        self::assertSame(
            [['CWOGBZLN', '37.62000'], ['CWOGBZLN-0001', '9.95000'], ['CWOGBZLN-0002', '9.95000']],
            array_map(static fn (array $r): array => [$r['transaction_id'], $r['click_payout']], self::conversions())
        );
        self::assertSame(['clickbank'], array_values(array_unique(array_column(self::conversions(), 'source'))));
        // The campaign adds conversions up: the click is worth the sale and both rebills.
        self::assertSame('57.52000', self::clickPayout());

        self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->post($rebill, self::FIRST_KEY));
        $changed = $this->post(['totalAccountAmount' => '19.95'] + $rebill, self::FIRST_KEY);
        self::assertOutcome(OutcomeKind::CONFLICT, 409, $changed);
        self::assertCount(3, self::conversions());
        self::assertStringContainsString(
            'ClickBank notification: recorded (200), BILL (rebill), click ' . self::CLICK
            . ', transaction CWOGBZLN-0001, account ' . self::FIRST,
            (string) file_get_contents($this->log)
        );
    }

    public function testARefundReversesTheConversionItsReceiptNamesAndNothingIsLeftAfterIt(): void
    {
        $this->post([], self::FIRST_KEY);
        $sale = self::conversions()[0];
        $refund = [
            'transactionType' => 'RFND', 'totalAccountAmount' => '-37.62', 'transactionTime' => self::stated(time()),
        ];

        $outcome = $this->post($refund, self::FIRST_KEY);
        self::assertOutcome(OutcomeKind::REVERSED, 200, $outcome);
        self::assertSame('Reversed transaction CWOGBZLN on click ' . self::CLICK . ' by 37.62.', $outcome->message);
        $rows = self::conversions();
        self::assertCount(2, $rows);
        self::assertSame(
            ['CWOGBZLN', '-37.62000', 'clickbank', (string) self::FIRST],
            [$rows[1]['transaction_id'], $rows[1]['click_payout'], $rows[1]['source'], $rows[1]['user_id']]
        );
        self::assertNotNull($rows[1]['reverses_conv_id']);
        self::assertSame('0.00000', self::clickPayout());

        // The same refund again: ClickBank's retries of it, its order with the attempt count raised.
        foreach ([2, 3] as $attempt) {
            $again = $this->post(['attemptCount' => $attempt] + $refund, self::FIRST_KEY);
            self::assertOutcome(OutcomeKind::DUPLICATE, 200, $again);
        }
        // Any other reversal of the sale, a chargeback of the same amount included, is refused:
        // nothing of the sale is left to take back.
        $saleId = (int) self::conversionIds()[0];
        $chargeback = $this->post(['transactionType' => 'CGBK'] + $refund, self::FIRST_KEY);
        self::assertOutcome(OutcomeKind::CONFLICT, 409, $chargeback);
        $other = $this->post(['totalAccountAmount' => '-10.00'] + $refund, self::FIRST_KEY);
        self::assertOutcome(OutcomeKind::CONFLICT, 409, $other);
        self::assertSame('Conversion ' . $saleId . ' (transaction id "CWOGBZLN") is already reversed in full; nothing'
            . ' of it is left to take back. Nothing was changed.', $other->message);
        self::assertCount(2, self::conversions());
        self::assertSame($sale['transaction_id'], self::conversions()[1]['transaction_id']);
    }

    /** A refund stating more than its sale takes back the sale, never the click below 0, and says both amounts. */
    public function testARefundOfMoreThanTheSaleTakesBackTheWholeSale(): void
    {
        $this->post([], self::FIRST_KEY);
        // Its time fixed, so a retry a second later is the same notification.
        $refund = ['transactionType' => 'RFND', 'totalAccountAmount' => '-50.00', 'transactionTime' => self::stated(time())];

        $outcome = $this->post($refund, self::FIRST_KEY);
        self::assertOutcome(OutcomeKind::REVERSED, 200, $outcome);
        self::assertSame('Reversed transaction CWOGBZLN on click ' . self::CLICK . ' by 37.62, the whole sale: this'
            . ' RFND states 50.00, more than the sale recorded.', $outcome->message);
        self::assertSame(['37.62000', '-37.62000'], array_column(self::conversions(), 'click_payout'));
        self::assertSame('0.00000', self::clickPayout());
        // ClickBank's retry of it is that refund.
        $again = $this->post(['attemptCount' => 2] + $refund, self::FIRST_KEY);
        self::assertOutcome(OutcomeKind::DUPLICATE, 200, $again);
        self::assertCount(2, self::conversions());
    }

    /**
     * A refund that reads its sale while the sale is still being written:
     * this test holds the click's lock with the sale written and not yet
     * committed, the refund runs in a child process and reads no sale, and
     * the sale commits once the server shows the child waiting on the lock.
     * Capped before the lock, by what the refund had read, it took back all
     * of its 50.00 and left the click at -12.38 (R4CE).
     */
    public function testARefundArrivingWithItsSaleNeverTakesTheClickBelowZero(): void
    {
        self::requireScratch();
        $refund = ClickBankAdapterTest::body(ClickBankAdapterTest::sale([
            'transactionType' => 'RFND', 'totalAccountAmount' => '-50.00',
            'trackingCodes' => [(string) self::CLICK], 'transactionTime' => self::stated(time()),
        ]), self::FIRST_KEY);
        $bodyFile = (string) tempnam(sys_get_temp_dir(), 'p202-cb-refund');
        file_put_contents($bodyFile, $refund);

        $holder = new \mysqli(
            (string) getenv('P202_TEST_DB_HOST'),
            (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: ''),
            (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
        $holder->query("SET SESSION sql_mode='STRICT_TRANS_TABLES'");
        $conn = new Connection($holder);
        $child = null;
        try {
            $conn->transaction(function () use ($conn, $bodyFile, &$child): void {
                self::assertNotNull((new MysqlConversionLedger($conn))->lockClick(self::CLICK));
                (new MysqlConversionRepository($conn))->recordInTransaction(self::FIRST, [
                    'click_id' => self::CLICK, 'transaction_id' => 'CWOGBZLN', 'payout' => '37.62',
                    'source' => 'clickbank', 'pixel_type' => 2, 'conv_time' => time() - 60,
                ], MatchMethod::CLICK_ID);
                $child = self::waitingNotification($bodyFile);
            });
        } finally {
            $holder->close();
        }
        [$proc, $pipes] = $child;
        $out = trim((string) stream_get_contents($pipes[1]));
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($proc);
        @unlink($bodyFile);
        self::assertSame(0, $exit, "exit $exit\n$out$err");
        $outcome = json_decode($out, true, 3, JSON_THROW_ON_ERROR);

        self::assertSame(OutcomeKind::REVERSED->name, $outcome['kind'], $outcome['message']);
        self::assertSame('Reversed transaction CWOGBZLN on click ' . self::CLICK . ' by 37.62, the whole sale: this'
            . ' RFND states 50.00, more than the sale recorded.', $outcome['message']);
        self::assertSame(['37.62000', '-37.62000'], array_column(self::conversions(), 'click_payout'));
        self::assertSame('0.00000', self::clickPayout());
    }

    /** @return array{resource, array<int, resource>} the child delivering $bodyFile, once it waits on a lock */
    private static function waitingNotification(string $bodyFile): array
    {
        $proc = proc_open(
            [
                PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_log=',
                __DIR__ . '/fixtures/clickbank-notification-runner.php', $bodyFile,
            ],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        self::assertIsResource($proc);
        $thread = trim((string) fgets($pipes[1]));
        self::assertMatchesRegularExpression('/\A[1-9][0-9]*\z/', $thread, 'the runner names its connection');
        $deadline = microtime(true) + 15;
        do {
            $waiting = self::requireScratch()->query('SELECT COUNT(*) FROM information_schema.INNODB_TRX'
                . " WHERE trx_mysql_thread_id = $thread AND trx_state = 'LOCK WAIT'");
            self::assertInstanceOf(\mysqli_result::class, $waiting);
            if ((int) $waiting->fetch_row()[0] === 1) {
                return [$proc, $pipes];
            }
            // The server refreshes INNODB_TRX only once it has gone 0.1s unread.
            usleep(250000);
        } while (microtime(true) < $deadline);
        self::fail("The refund on connection $thread never waited for a lock: "
            . stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]));
    }

    public function testARefundIsDatedWhenClickBankSaysItHappened(): void
    {
        $clickTime = (int) self::scalar(
            'SELECT click_time FROM 202_clicks WHERE click_id = ' . self::CLICK . ' LIMIT 1'
        );
        $this->post(['transactionTime' => self::stated($clickTime + 60)], self::FIRST_KEY);

        $refund = $this->post([
            'transactionType' => 'RFND', 'totalAccountAmount' => '-37.62',
            'transactionTime' => self::stated($clickTime + 120),
        ], self::FIRST_KEY);
        self::assertOutcome(OutcomeKind::REVERSED, 200, $refund);
        $times = self::requireScratch()->query('SELECT conv_time FROM 202_conversion_logs WHERE click_id = '
            . self::CLICK . ' ORDER BY conv_id');
        self::assertInstanceOf(\mysqli_result::class, $times);
        self::assertSame(
            [(string) ($clickTime + 60), (string) ($clickTime + 120)],
            array_column($times->fetch_all(MYSQLI_ASSOC), 'conv_time')
        );
        $bad = $this->post(['transactionType' => 'CGBK', 'transactionTime' => '20261301T000000-0600'], self::FIRST_KEY);
        self::assertOutcome(OutcomeKind::MALFORMED, 400, $bad);
    }

    public function testAPartialRefundTakesBackWhatTheAccountLost(): void
    {
        $this->post([], self::FIRST_KEY);

        $partial = $this->post(['transactionType' => 'RFND', 'totalAccountAmount' => '-10.00'], self::FIRST_KEY);
        self::assertOutcome(OutcomeKind::REVERSED, 200, $partial);
        self::assertSame(['37.62000', '-10.00000'], array_column(self::conversions(), 'click_payout'));
        self::assertSame('27.62000', self::clickPayout());
        // A refund afterwards stating no amount takes back what is still credited.
        $rest = $this->post(['transactionType' => 'RFND', 'totalAccountAmount' => '0'], self::FIRST_KEY);
        self::assertOutcome(OutcomeKind::REVERSED, 200, $rest);
        self::assertSame('Reversed transaction CWOGBZLN on click ' . self::CLICK . ' by 27.62, all that was left of'
            . ' the sale.', $rest->message);
        self::assertSame(['37.62000', '-10.00000', '-27.62000'], array_column(self::conversions(), 'click_payout'));
        self::assertSame('0.00000', self::clickPayout());
        self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->post(
            ['transactionType' => 'RFND', 'totalAccountAmount' => '0', 'attemptCount' => 2],
            self::FIRST_KEY
        ));
    }

    /**
     * ClickBank's retry of a notification is its order again, so a refund
     * whose order differs from the one a standing reversal came from is
     * another refund, whatever it states: a second partial refund of the
     * same amount is recorded, not answered 200 as the first one sent again
     * while the account lost it too (T4PZ).
     */
    public function testAnotherRefundOfTheSameAmountIsAnotherPartialRefund(): void
    {
        $this->post([], self::FIRST_KEY);
        // After the sale, so the answers carry no dating note.
        $at = time();
        $first = [
            'transactionType' => 'RFND', 'totalAccountAmount' => '-10.00', 'transactionTime' => self::stated($at - 50),
        ];
        $later = ['transactionTime' => self::stated($at - 40)] + $first;
        self::assertOutcome(OutcomeKind::REVERSED, 200, $this->post($first, self::FIRST_KEY));

        $second = $this->post($later, self::FIRST_KEY);
        self::assertOutcome(OutcomeKind::REVERSED, 200, $second);
        self::assertSame('Reversed transaction CWOGBZLN on click ' . self::CLICK . ' by 10.00.', $second->message);
        $chargeback = $this->post(['transactionType' => 'CGBK'] + $first, self::FIRST_KEY);
        self::assertOutcome(OutcomeKind::REVERSED, 200, $chargeback);

        // ClickBank's own retry of each is still that refund.
        foreach ([$first, $later, ['transactionType' => 'CGBK'] + $first] as $sent) {
            self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->post(['attemptCount' => 2] + $sent, self::FIRST_KEY));
        }
        self::assertSame(
            ['37.62000', '-10.00000', '-10.00000', '-10.00000'],
            array_column(self::conversions(), 'click_payout')
        );
        self::assertSame('7.62000', self::clickPayout());
    }

    /**
     * Two partial refunds, then a third stating more than is left: the third
     * takes back what is left, is answered 200 naming both amounts (the log
     * keeps them), and a retry of each is that refund (T4PZ, 3E5N).
     */
    public function testTwoPartialRefundsThenOneOverWhatIsLeftTakesBackOnlyTheRest(): void
    {
        $this->post([], self::FIRST_KEY);
        // After the sale, so the answers carry no dating note.
        $at = time();
        $refunds = [
            ['transactionType' => 'RFND', 'totalAccountAmount' => '-10.00', 'transactionTime' => self::stated($at - 50)],
            ['transactionType' => 'RFND', 'totalAccountAmount' => '-15.00', 'transactionTime' => self::stated($at - 40)],
            ['transactionType' => 'RFND', 'totalAccountAmount' => '-20.00', 'transactionTime' => self::stated($at - 30)],
        ];

        self::assertOutcome(OutcomeKind::REVERSED, 200, $this->post($refunds[0], self::FIRST_KEY));
        self::assertSame('27.62000', self::clickPayout());
        self::assertOutcome(OutcomeKind::REVERSED, 200, $this->post($refunds[1], self::FIRST_KEY));
        self::assertSame('12.62000', self::clickPayout());
        $third = $this->post($refunds[2], self::FIRST_KEY);
        self::assertOutcome(OutcomeKind::REVERSED, 200, $third);
        self::assertSame('Reversed transaction CWOGBZLN on click ' . self::CLICK . ' by 12.62, all that was left of'
            . ' the sale: this RFND states 20.00.', $third->message);
        self::assertSame(
            ['37.62000', '-10.00000', '-15.00000', '-12.62000'],
            array_column(self::conversions(), 'click_payout')
        );
        self::assertSame('0.00000', self::clickPayout());
        self::assertStringContainsString(
            'ClickBank notification: reversed (200), RFND (refund), click ' . self::CLICK . ', transaction CWOGBZLN,'
            . ' account ' . self::FIRST . ', conversion ' . (int) self::conversionIds()[3] . ': Reversed transaction'
            . ' CWOGBZLN on click ' . self::CLICK . ' by 12.62, all that was left of the sale: this RFND states 20.00.',
            (string) file_get_contents($this->log)
        );

        foreach ($refunds as $sent) {
            self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->post(['attemptCount' => 2] + $sent, self::FIRST_KEY));
        }
        $fourth = $this->post(
            ['transactionType' => 'RFND', 'totalAccountAmount' => '-1.00', 'transactionTime' => self::stated($at - 20)],
            self::FIRST_KEY
        );
        self::assertOutcome(OutcomeKind::CONFLICT, 409, $fourth);
        self::assertStringContainsString('is already reversed in full', $fourth->message);
        self::assertCount(4, self::conversions());
        self::assertSame('0.00000', self::clickPayout());
    }

    public function testAChargebackAndAReturnedEcheckReverseTheWholeSaleWhenTheyStateNoAmount(): void
    {
        $this->post([], self::FIRST_KEY);
        $this->post(['receipt' => 'SECONDSL', 'totalAccountAmount' => '20.00'], self::FIRST_KEY);

        $chargeback = $this->post(['transactionType' => 'CGBK', 'totalAccountAmount' => '0.00'], self::FIRST_KEY);
        self::assertOutcome(OutcomeKind::REVERSED, 200, $chargeback);
        self::assertSame(
            'Reversed transaction CWOGBZLN on click ' . self::CLICK . ' by its full amount.',
            $chargeback->message
        );
        $bounced = ClickBankAdapterTest::sale(
            ['transactionType' => 'INSF', 'receipt' => 'SECONDSL', 'trackingCodes' => [(string) self::CLICK]]
        );
        unset($bounced['totalAccountAmount']);
        $insf = $this->deliver(ClickBankAdapterTest::body($bounced, self::FIRST_KEY));
        self::assertOutcome(OutcomeKind::REVERSED, 200, $insf);
        self::assertSame(
            ['37.62000', '20.00000', '-37.62000', '-20.00000'],
            array_column(self::conversions(), 'click_payout')
        );
        self::assertSame('0.00000', self::clickPayout());
        self::assertStringContainsString(
            'ClickBank notification: reversed (200), INSF (chargeback), click ' . self::CLICK
            . ', transaction SECONDSL, account ' . self::FIRST,
            (string) file_get_contents($this->log)
        );
    }

    public function testARefundOfARebillTakesBackOnlyTheRebill(): void
    {
        $this->post([], self::FIRST_KEY);
        $rebill = ['transactionType' => 'BILL', 'receipt' => 'CWOGBZLN-0001', 'totalAccountAmount' => '9.95'];
        $this->post($rebill, self::FIRST_KEY);

        $refund = $this->post(
            ['transactionType' => 'RFND', 'receipt' => 'CWOGBZLN-0001', 'totalAccountAmount' => '-9.95'],
            self::FIRST_KEY
        );
        self::assertOutcome(OutcomeKind::REVERSED, 200, $refund);
        self::assertSame(['37.62000', '9.95000', '-9.95000'], array_column(self::conversions(), 'click_payout'));
        self::assertSame('37.62000', self::clickPayout());
    }

    /** A sale a refund took back is not counted, so the SALE sent again is no duplicate. */
    public function testASaleSentAgainAfterItsRefundIsRefusedNamingTheReversalToDelete(): void
    {
        $this->post([], self::FIRST_KEY);
        $this->post(['transactionType' => 'RFND', 'totalAccountAmount' => '-37.62'], self::FIRST_KEY);
        $reversal = (int) self::conversionIds()[1];

        $again = $this->post(['attemptCount' => 2], self::FIRST_KEY);
        self::assertOutcome(OutcomeKind::CONFLICT, 409, $again);
        self::assertSame('Transaction CWOGBZLN on click ' . self::CLICK . ' is recorded and reversed by conversion '
            . $reversal . '; this SALE states the sale again. Nothing was changed: if the refund was undone, delete'
            . ' conversion ' . $reversal . ' to count the sale.', $again->message);

        self::conversionRepository()->softDelete($reversal, self::FIRST);
        self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->post([], self::FIRST_KEY));
    }

    /**
     * A reversal deleted (the refund undone): the same refund, however often
     * ClickBank sends it again, changes nothing, and a later chargeback of
     * the sale reverses it again. ClickBank's order is not its form fields,
     * so the adapter says what one notification is: the order without the
     * attempt count, which a retry raises.
     */
    public function testAReversalAfterTheOneOnFileWasDeletedReversesTheSaleAgain(): void
    {
        $this->post([], self::FIRST_KEY);
        $refund = [
            'transactionType' => 'RFND', 'totalAccountAmount' => '-37.62',
            'transactionTime' => '2026-10-24T09:00:00-06:00',
        ];
        $this->post($refund, self::FIRST_KEY);
        $deleted = (int) self::conversionIds()[1];
        self::conversionRepository()->softDelete($deleted, self::FIRST);

        $retry = $this->post(['attemptCount' => 2] + $refund, self::FIRST_KEY);
        self::assertOutcome(OutcomeKind::DUPLICATE, 200, $retry);
        self::assertSame('Transaction CWOGBZLN on click ' . self::CLICK . ' was reversed by conversion ' . $deleted
            . ', since deleted; this RFND is that refund sent again, so nothing was changed.', $retry->message);

        $chargeback = [
            'transactionType' => 'CGBK', 'totalAccountAmount' => '-37.62',
            'transactionTime' => '2026-11-02T09:00:00-06:00',
        ];
        self::assertOutcome(OutcomeKind::REVERSED, 200, $this->post($chargeback, self::FIRST_KEY));
        self::assertSame(
            [['37.62000', '0'], ['-37.62000', '1'], ['-37.62000', '0']],
            array_map(static fn (array $r): array => [$r['click_payout'], $r['deleted']], self::conversions())
        );
        $chargebackAgain = $this->post(['attemptCount' => 3] + $chargeback, self::FIRST_KEY);
        self::assertOutcome(OutcomeKind::DUPLICATE, 200, $chargebackAgain);
        self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->post($refund, self::FIRST_KEY));
        self::assertCount(3, self::conversions());
    }

    public function testAReversalOfNothingOnFileOrOfAnotherAccountsClickWritesNothing(): void
    {
        $missing = $this->post(['transactionType' => 'RFND', 'receipt' => 'NEVERSOLD'], self::FIRST_KEY);
        self::assertOutcome(OutcomeKind::NOTHING_TO_REVERSE, 404, $missing);
        self::assertSame('There is no conversion with transaction id "NEVERSOLD" on click ' . self::CLICK
            . ' to reverse. Nothing was changed.', $missing->message);

        $this->post(['trackingCodes' => [(string) self::SECOND_CLICK], 'receipt' => 'SECONDR1'], self::SECOND_KEY);
        $foreign = $this->post(
            ['transactionType' => 'CGBK', 'receipt' => 'SECONDR1', 'trackingCodes' => [(string) self::SECOND_CLICK]],
            self::FIRST_KEY
        );
        self::assertOutcome(OutcomeKind::UNKNOWN_CLICK, 404, $foreign);
        self::assertSame(['37.62000'], array_column(self::conversions(), 'click_payout'));

        $noClick = $this->post(['transactionType' => 'RFND', 'trackingCodes' => []], self::FIRST_KEY);
        self::assertOutcome(OutcomeKind::NO_CLICK, 200, $noClick);
        self::assertCount(1, self::conversions());
    }

    /**
     * No article says a refund carries the order's tracking codes, so one that
     * names no click takes back the ClickBank sale under its receipt in the
     * account whose key decrypted it (FindsReversedSalesByTransactionId).
     */
    public function testAReversalWithNoTrackingCodeTakesBackTheSaleUnderItsReceipt(): void
    {
        $this->post([], self::FIRST_KEY);
        $this->post(['receipt' => 'SECONDSL', 'totalAccountAmount' => '20.00'], self::FIRST_KEY);
        $refund = [
            'transactionType' => 'RFND', 'trackingCodes' => [], 'totalAccountAmount' => '-37.62',
            'transactionTime' => self::stated(time()),
        ];

        $outcome = $this->post($refund, self::FIRST_KEY);
        self::assertOutcome(OutcomeKind::REVERSED, 200, $outcome);
        self::assertSame('Reversed transaction CWOGBZLN on click ' . self::CLICK . ' by 37.62.', $outcome->message);
        self::assertSame(self::FIRST, $outcome->accountId);
        self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->post(['attemptCount' => 2] + $refund, self::FIRST_KEY));

        $bounced = ClickBankAdapterTest::sale(
            ['transactionType' => 'INSF', 'receipt' => 'SECONDSL', 'trackingCodes' => []]
        );
        unset($bounced['totalAccountAmount']);
        self::assertOutcome(
            OutcomeKind::REVERSED,
            200,
            $this->deliver(ClickBankAdapterTest::body($bounced, self::FIRST_KEY))
        );
        self::assertSame(
            ['37.62000', '20.00000', '-37.62000', '-20.00000'],
            array_column(self::conversions(), 'click_payout')
        );
        self::assertSame('0.00000', self::clickPayout());
    }

    public function testAReversalWithNoTrackingCodeFindsAVerifiedGenericSale(): void
    {
        $sale = p202RecordLegacyConversion(self::requireScratch(), self::CLICK, 2, MatchMethod::CLICK_ID, [
            'user_id' => self::FIRST, 'source' => 'postback', 'transaction_id' => 'CWOGBZLN',
            'use_pixel_payout' => true, 'payout' => '37.62',
        ]);
        self::assertTrue($sale['recorded']);
        $refund = [
            'transactionType' => 'RFND', 'trackingCodes' => [], 'totalAccountAmount' => '-37.62',
            'transactionTime' => self::stated(time()),
        ];
        self::assertOutcome(OutcomeKind::NO_CLICK, 200, $this->post($refund, self::FIRST_KEY));
        self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->post([], self::FIRST_KEY));
        self::assertOutcome(OutcomeKind::REVERSED, 200, $this->post($refund, self::FIRST_KEY));
        self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->post(['attemptCount' => 2] + $refund, self::FIRST_KEY));
        self::assertSame(['postback', 'clickbank'], array_column(self::conversions(), 'source'));
        self::assertSame(['37.62000', '-37.62000'], array_column(self::conversions(), 'click_payout'));
        self::assertSame('0.00000', self::clickPayout());
    }

    public static function mixedRowArrivals(): iterable
    {
        yield 'provider sale before refund' => [false];
        yield 'refund before provider sale' => [true];
        yield 'postback reversal after provider sale' => [false, true];
    }

    /** @dataProvider mixedRowArrivals */
    public function testAMixedRowsRefundReversesTheClaimedPostbackAndSuppressesItsPaidConfirmation(
        bool $refundFirst,
        bool $postback = false
    ): void {
        $db = self::requireScratch();
        $user = self::FIRST;
        $url = 'https://maxx.example.test/hooks';
        self::q("INSERT INTO 202_ltv_webhooks SET user_id=$user, webhook_secret='fake',
            webhook_url='$url', created_at=1, updated_at=1");
        $hook = $db->insert_id;
        $state = json_encode(['webhook_id' => $hook, 'config' => [
            'paid_confirmation_v1' => true, 'hook_url' => $url, 'enabled_events' => ['*'],
        ]], JSON_THROW_ON_ERROR);
        try {
            self::q("UPDATE 202_users_pref SET lpo_status='active', lpo_bridge_config=" . self::str($state)
                . " WHERE user_id=$user");
            $lead = self::conversionRepository()->record($user, [
                'click_id' => self::CLICK, 'source' => 'goal', 'transaction_id' => 'CWOGBZLN',
                'payout' => '3.00', 'dedupe_key' => 'goal:fixture-paid-lead',
            ], MatchMethod::CLICK_ID);
            $sale = p202RecordLegacyConversion($db, self::CLICK, 2, MatchMethod::CLICK_ID, [
                'user_id' => $user, 'source' => 'postback', 'transaction_id' => 'CWOGBZLN',
                'use_pixel_payout' => true, 'payout' => '37.62',
            ]);
            self::assertGreaterThan(0, $lead['convId']);
            self::assertTrue($sale['recorded']);
            $refund = ['transactionType' => 'RFND', 'totalAccountAmount' => '-37.62'];
            if ($refundFirst) {
                self::assertOutcome(OutcomeKind::REVERSED, 200, $this->post($refund, self::FIRST_KEY));
                self::assertOutcome(OutcomeKind::CONFLICT, 409, $this->post([], self::FIRST_KEY));
            } else {
                self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->post([], self::FIRST_KEY));
                $paid = $db->query("SELECT payload FROM 202_ltv_webhook_deliveries WHERE webhook_id=$hook
                    AND event_name='conversion.paid_confirmed'")->fetch_all(MYSQLI_ASSOC);
                self::assertCount(1, $paid);
                self::assertSame((int) $sale['conv_id'], json_decode($paid[0]['payload'], true, 512, JSON_THROW_ON_ERROR)['data']['payload']['conv_id']);
                if ($postback) {
                    $undo = static fn () => self::conversionRepository()->record($user, [
                        'click_id' => self::CLICK, 'source' => 'postback', 'transaction_id' => 'CWOGBZLN',
                        'reversal' => true, 'payout' => '-37.62',
                    ], MatchMethod::CLICK_ID);
                    $undo();
                    $undo();
                } else {
                    $refund['trackingCodes'] = [];
                    self::assertOutcome(OutcomeKind::REVERSED, 200, $this->post($refund, self::FIRST_KEY));
                }
            }
            if (!$postback) {
                self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->post(['attemptCount' => 2] + $refund, self::FIRST_KEY));
            }
            $rows = self::conversions();
            self::assertSame(['3.00000', '37.62000', '-37.62000'], array_column($rows, 'click_payout'));
            self::assertSame((int) $sale['conv_id'], (int) $rows[2]['reverses_conv_id']);
            self::assertSame('3.00000', self::clickPayout());
            $sent = [];
            WebhookDispatcher::runExclusive(new Connection($db), time() + 10, static function (array $row) use (&$sent, $hook): array {
                if ((int) $row['webhook_id'] === $hook) {
                    $sent[] = [$row['event_name'], json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR)['data']['payload']['payout']];
                }
                return [true, 204, ''];
            });
            self::assertEquals([['conversion.recorded', 3], ['conversion.recorded', 37.62], ['conversion.recorded', -37.62]], $sent,
                'the goal, the sale and its refund, and no paid confirmation');
        } finally {
            self::q("DELETE FROM 202_ltv_webhook_deliveries WHERE webhook_id=$hook");
            self::q("DELETE FROM 202_ltv_webhooks WHERE webhook_id=$hook");
            self::q("UPDATE 202_users_pref SET lpo_status=DEFAULT, lpo_bridge_config=DEFAULT WHERE user_id=$user");
        }
    }

    /**
     * The sale a reversal with no tracking code takes back is a live ClickBank
     * sale of the account whose key decrypted it; any other answers no_click,
     * and a receipt on two clicks answers which one it cannot say.
     */
    public function testAReversalWithNoTrackingCodeFindsOnlyAVerifiedAccountsLiveClickBankSale(): void
    {
        $chargeback = ['transactionType' => 'CGBK', 'trackingCodes' => [], 'totalAccountAmount' => '-37.62'];
        $this->post(['trackingCodes' => [(string) self::SECOND_CLICK], 'receipt' => 'SECONDR1'], self::SECOND_KEY);
        $foreign = $this->post(['receipt' => 'SECONDR1'] + $chargeback, self::FIRST_KEY);
        self::assertOutcome(OutcomeKind::NO_CLICK, 200, $foreign);
        self::assertSame('Verified. The CGBK notification of transaction SECONDR1 carries no tracking code or extclid'
            . ' (the HopLink had no tid=[[subid]] or extclid=[[subid]]), so it names no click and there is no'
            . ' ClickBank sale under it to reverse in the account whose secret key verified it.', $foreign->message);

        $this->post(['receipt' => 'DELETED1'], self::FIRST_KEY);
        self::conversionRepository()->softDelete((int) self::conversionIds()[0], self::FIRST);
        $deleted = $this->post(['receipt' => 'DELETED1'] + $chargeback, self::FIRST_KEY);
        self::assertOutcome(OutcomeKind::NO_CLICK, 200, $deleted);

        self::assertTrue(p202RecordLegacyConversion(self::requireScratch(), self::CLICK, 2, MatchMethod::CLICK_ID, [
            'user_id' => self::FIRST, 'source' => 'postback', 'transaction_id' => 'POSTBK01',
            'use_pixel_payout' => true, 'payout' => '37.62',
        ])['recorded']);
        $postback = $this->post(['receipt' => 'POSTBK01'] + $chargeback, self::FIRST_KEY);
        self::assertOutcome(OutcomeKind::NO_CLICK, 200, $postback);

        $other = self::CLICK + 1;
        (new MysqlClickRepository(new Connection(self::requireScratch())))->recordClick(new ClickRecord(
            clickId: $other,
            userId: self::FIRST,
            clickTime: time() - 600,
            affCampaignId: self::FIRST,
            clickPayout: '30.00',
            recordsCampaignRows: false,
        ));
        $this->post([], self::FIRST_KEY);
        // Old ledgers could carry the same receipt on two clicks. Refunds must still refuse that ambiguity.
        self::assertTrue(p202RecordLegacyConversion(self::requireScratch(), $other, 2, \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID, [
            'user_id' => self::FIRST, 'source' => 'clickbank', 'transaction_id' => 'CWOGBZLN',
            'use_pixel_payout' => true, 'payout' => '37.62', 'currency' => 'USD',
        ])['recorded']);
        $twice = $this->post($chargeback, self::FIRST_KEY);
        self::assertOutcome(OutcomeKind::CONFLICT, 409, $twice);
        self::assertSame('Transaction CWOGBZLN is recorded on more than one click, and this CGBK names none, so it'
            . ' cannot say which sale it takes back; nothing was recorded.', $twice->message);

        $rows = self::conversions();
        self::assertSame([], array_values(array_filter(array_column($rows, 'reverses_conv_id'))));
        self::assertCount(5, $rows);
    }

    /**
     * The answers about the click name ClickBank's tracking code, extclid and
     * the HopLink's variables, and no other provider's (ClickAnswersAreWordedByTheProviderTest).
     */
    public function testNoClickAndAnUnknownClickAreAnsweredInClickBanksNames(): void
    {
        $missing = (string) (self::CLICK + 98);
        $other = (string) self::SECOND_CLICK;
        $cases = [
            'a sale with no click' => ['SALE', [], OutcomeKind::NO_CLICK, 200],
            'a refund with no click' => ['RFND', [], OutcomeKind::NO_CLICK, 200],
            'a sale on a click that is not there' => ['SALE', [$missing], OutcomeKind::UNKNOWN_CLICK, 404],
            'a sale on another account\'s click' => ['SALE', [$other], OutcomeKind::UNKNOWN_CLICK, 404],
            'a rebill on a click that is not there' => ['BILL', [$missing], OutcomeKind::UNKNOWN_CLICK, 404],
            'a chargeback on a click that is not there' => ['CGBK', [$missing], OutcomeKind::UNKNOWN_CLICK, 404],
        ];
        $answers = [];
        foreach ($cases as $what => [$type, $codes, $kind, $status]) {
            $outcome = $this->post(['transactionType' => $type, 'trackingCodes' => $codes], self::FIRST_KEY);
            self::assertOutcome($kind, $status, $outcome);
            ClickAnswersAreWordedByTheProviderTest::assertNamesOnlyItsOwnField(
                new ClickBankAdapter(),
                $outcome->message
            );
            $answers[$what] = $outcome->message;
        }
        $extclid = $this->post(
            ['trackingCodes' => [], 'affiliateTrackingParameters' => ['extclid' => $missing]],
            self::FIRST_KEY
        );
        self::assertOutcome(OutcomeKind::UNKNOWN_CLICK, 404, $extclid);

        self::assertSame(
            'Verified. The RFND notification of transaction CWOGBZLN carries no tracking code or extclid (the HopLink'
            . ' had no tid=[[subid]] or extclid=[[subid]]), so it names no click and there is no ClickBank sale under'
            . ' it to reverse in the account whose secret key verified it.',
            $answers['a refund with no click']
        );
        self::assertSame('There is no click ' . $missing . ' in the account whose secret key verified this'
            . ' notification; nothing was recorded. The click is the notification\'s tracking code or extclid, which'
            . ' the HopLink\'s tid=[[subid]] or extclid=[[subid]] carries when the buyer comes through a tracker of'
            . ' that account.', $answers['a sale on a click that is not there']);
        self::assertSame($answers['a sale on a click that is not there'], $extclid->message);
        self::assertSame(
            str_replace((string) self::SECOND_CLICK, 'N', $answers['a sale on another account\'s click']),
            str_replace($missing, 'N', $answers['a sale on a click that is not there']),
            'a click of another account answers as one that does not exist'
        );
        self::assertSame([], self::conversions());
    }

    private static function conversionRepository(): MysqlConversionRepository
    {
        return new MysqlConversionRepository(new Connection(self::requireScratch()));
    }

    /** @return list<string> */
    private static function conversionIds(): array
    {
        $result = self::requireScratch()->query('SELECT conv_id FROM 202_conversion_logs WHERE click_id = '
            . self::CLICK . ' ORDER BY conv_id');
        self::assertInstanceOf(\mysqli_result::class, $result);

        return array_column($result->fetch_all(MYSQLI_ASSOC), 'conv_id');
    }

    private static function clickPayout(): string
    {
        $result = self::requireScratch()->query('SELECT click_payout FROM 202_clicks WHERE click_id = ' . self::CLICK
            . ' ORDER BY click_time DESC LIMIT 1');
        self::assertInstanceOf(\mysqli_result::class, $result);

        return (string) ($result->fetch_assoc()['click_payout'] ?? '');
    }
}
