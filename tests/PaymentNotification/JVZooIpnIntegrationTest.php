<?php

declare(strict_types=1);

namespace Tests\PaymentNotification;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\ClickRecord;
use Prosper202\Click\MysqlClickRepository;
use Prosper202\Conversion\MysqlConversionRepository;
use Prosper202\Database\Connection;
use Prosper202\Database\PrereleaseRepair;
use Prosper202\PaymentNotification\InboundRequest;
use Prosper202\PaymentNotification\JVZoo\JVZooAdapter;
use Prosper202\PaymentNotification\JVZoo\JVZooKey;
use Prosper202\PaymentNotification\JVZoo\JVZooRole;
use Prosper202\PaymentNotification\JVZoo\RolelessTraffic;
use Prosper202\PaymentNotification\Outcome;
use Prosper202\PaymentNotification\OutcomeKind;
use Prosper202\PaymentNotification\Receiver;
use Prosper202\PaymentNotification\Response;

/**
 * JVZoo's JVZIPN end to end on a real server: the key read from
 * 202_users_pref, the cverify, the processor and the real conversion writer
 * (p202RecordLegacyConversion()), and the rows it leaves, for an affiliate's
 * URL and a vendor's. The endpoint itself is a few lines around Receiver;
 * the live pass posts to it (see the pull request).
 *
 * @group integration
 */
final class JVZooIpnIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const ACCOUNT = 991301;
    private const OTHER = 991302;
    private const SHARING = 991303;
    /** An account deleted in Account › Users, whose preferences row still holds its key. */
    private const DELETED = 991305;
    private const CLICK = 99130101;
    private const SECOND_CLICK = 99130102;
    private const OTHER_CLICK = 99130111;
    private const SHARING_CLICK = 99130121;
    private const DELETED_CLICK = 99130141;
    private const CAMPAIGN = 991361;
    private const OTHER_CAMPAIGN = 991362;
    private const SHARING_CAMPAIGN = 991363;
    private const DELETED_CAMPAIGN = 991365;

    private const KEY = 'jvzipn-ACCOUNT-key-1';
    private const OTHER_KEY = 'jvzipn-OTHER-key-77';

    private const RECEIPT = '5CA16795AA047184W';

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
                . " aff_network_id = 1, aff_campaign_name = 'jvz$campaign',"
                . " aff_campaign_url = 'https://www.jvzoo.com/c/17/414851/?tid=[[subid]]',"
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
        self::q('DELETE FROM 202_attribution_pending WHERE conv_id IN (SELECT conv_id FROM 202_conversion_logs'
            . ' WHERE click_id BETWEEN ' . self::CLICK . ' AND ' . (self::CLICK + 99) . ')');
        self::q('DELETE FROM 202_conversion_logs WHERE click_id BETWEEN ' . self::CLICK . ' AND ' . (self::CLICK + 99));
        self::q('DELETE FROM 202_provider_receipt_claims WHERE click_id BETWEEN ' . self::CLICK . ' AND ' . (self::CLICK + 99));
        self::key(self::ACCOUNT, self::KEY);
        self::key(self::OTHER, self::OTHER_KEY);
        self::key(self::SHARING, null);
        self::key(self::DELETED, null);
        self::q('UPDATE 202_users_pref SET ' . JVZooRole::ROLELESS_COLUMN . " = 'affiliate' WHERE user_id IN ("
            . self::ACCOUNT . ', ' . self::OTHER . ', ' . self::SHARING . ', ' . self::DELETED . ')');
        $repo = new MysqlClickRepository(new Connection($db));
        $clicks = [
            self::CLICK => [self::ACCOUNT, self::CAMPAIGN],
            self::SECOND_CLICK => [self::ACCOUNT, self::CAMPAIGN],
            self::OTHER_CLICK => [self::OTHER, self::OTHER_CAMPAIGN],
            self::SHARING_CLICK => [self::SHARING, self::SHARING_CAMPAIGN],
            self::DELETED_CLICK => [self::DELETED, self::DELETED_CAMPAIGN],
        ];
        foreach ($clicks as $click => [$user, $campaign]) {
            $repo->recordClick(new ClickRecord(
                clickId: $click,
                userId: $user,
                clickTime: time() - 600,
                affCampaignId: $campaign,
                clickPayout: '30.00',
                recordsCampaignRows: false,
            ));
        }
        $this->log = (string) tempnam(sys_get_temp_dir(), 'p202-jvz-log');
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

    private static function key(int $user, ?string $key): void
    {
        $value = $key === null ? 'NULL' : self::str($key);
        self::q('UPDATE 202_users_pref SET ' . JVZooKey::COLUMN . ' = ' . $value . " WHERE user_id = $user");
    }

    /**
     * An affiliate's notification on CLICK, every JVZIPN field present.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function fields(array $overrides = []): array
    {
        return JVZooAdapterTest::sale($overrides + [
            'caffitid' => (string) self::CLICK, 'ctransreceipt' => self::RECEIPT, 'ctranstime' => (string) time(),
        ]);
    }

    /** @param array<string, mixed> $fields */
    private function post(array $fields, string $key, ?JVZooRole $role = JVZooRole::AFFILIATE): Outcome
    {
        return $this->deliver(JVZooAdapterTest::signed($fields, $key), $role);
    }

    /** @param array<array-key, mixed> $body */
    private function deliver(array $body, ?JVZooRole $role = JVZooRole::AFFILIATE, string $method = 'POST'): Outcome
    {
        $type = 'application/x-www-form-urlencoded';
        $request = new InboundRequest($method, $type, $body, '203.0.113.9', '203.0.113.9', 'JVZoo IPN');

        return (new Receiver(new JVZooAdapter($role), self::requireScratch()))->receive($request);
    }

    /** @return list<array<string, string|null>> */
    private static function conversions(): array
    {
        $result = self::requireScratch()->query('SELECT conv_id, click_id, user_id, transaction_id, click_payout,'
            . ' source, pixel_type, reverses_conv_id, deleted, ip FROM 202_conversion_logs WHERE click_id BETWEEN '
            . self::CLICK . ' AND ' . (self::CLICK + 99) . ' ORDER BY conv_id');
        self::assertInstanceOf(\mysqli_result::class, $result);

        return $result->fetch_all(MYSQLI_ASSOC);
    }

    private static function assertOutcome(OutcomeKind $kind, int $status, Outcome $outcome): void
    {
        self::assertSame($kind, $outcome->kind, $outcome->message);
        self::assertSame($status, Response::status($outcome->kind));
    }

    public function testAnAffiliatesSaleIsRecordedOnTheTidsClickUnderItsReceiptAtItsAmount(): void
    {
        $outcome = $this->post(self::fields(['cvendthru' => 'subid=' . self::SECOND_CLICK]), self::KEY);

        self::assertOutcome(OutcomeKind::RECORDED, 200, $outcome);
        self::assertSame(
            'Recorded transaction ' . self::RECEIPT . ' on click ' . self::CLICK . ' at 47.00.',
            $outcome->message
        );
        self::assertSame(self::ACCOUNT, $outcome->accountId);
        $row = self::conversions()[0];
        unset($row['conv_id']);
        self::assertSame([
            'click_id' => (string) self::CLICK, 'user_id' => (string) self::ACCOUNT, 'transaction_id' => self::RECEIPT,
            'click_payout' => '47.00000', 'source' => 'jvzoo', 'pixel_type' => '2', 'reverses_conv_id' => null,
            'deleted' => '0', 'ip' => '203.0.113.9',
        ], $row);
        self::assertCount(1, self::conversions(), 'the vendor\'s subid is not the affiliate\'s click');

        $log = (string) file_get_contents($this->log);
        self::assertStringContainsString('JVZoo notification: recorded (200), SALE (sale), click ' . self::CLICK
            . ', transaction ' . self::RECEIPT . ', account ' . self::ACCOUNT, $log);
        foreach (['buyer@example.com', 'Joe Buyer', self::KEY] as $private) {
            self::assertStringNotContainsString($private, $log);
        }
    }

    /**
     * The JVZIPN URL 1.9.56 showed names no role, and 1.9.56 read it as the
     * affiliate's: a signed sale there records on caffitid's click, never on
     * the buy link's subid; one no stored key signs is refused (403).
     * jvzoo.php runs in a process of its own.
     */
    public function testASignedSaleAtTheUrlWithNoRoleIsRecordedOnTheTidsClick(): void
    {
        $sale = self::fields(['cvendthru' => 'subid=' . self::SECOND_CLICK]);
        foreach (['absent' => [], 'empty' => ['role' => '']] as $case => $get) {
            [$status, $body, $log] = self::jvzoo($get, JVZooAdapterTest::signed($sale, 'WRONGKEY-' . self::KEY));
            self::assertSame(403, $status, $case . ': ' . $body);
            self::assertStringContainsString('JVZoo notification from 203.0.113.7: unverified (403)', $log, $case);
            self::assertSame([], self::conversions(), $case);
        }

        [$status, $body] = self::jvzoo([], JVZooAdapterTest::signed($sale, self::KEY));
        self::assertSame(200, $status, $body);
        self::assertStringContainsString('Recorded transaction ' . self::RECEIPT . ' on click ' . self::CLICK, $body);
        [$status, $body] = self::jvzoo(['role' => ''], JVZooAdapterTest::signed($sale, self::KEY));
        self::assertSame(200, $status, $body);
        self::assertSame([(string) self::CLICK], array_column(self::conversions(), 'click_id'), 'once, on caffitid');

        // A role that is neither is still refused.
        $other = JVZooAdapterTest::signed(self::fields(['ctransreceipt' => 'OTHER-1']), self::KEY);
        [$status, $body] = self::jvzoo(['role' => ['vendor']], $other);
        self::assertSame(400, $status, $body);
        self::assertStringContainsString('This URL\'s role is neither affiliate nor vendor.', $body);
        self::assertCount(1, self::conversions());
    }

    /**
     * Posts to tracking202/static/jvzoo.php through the static-endpoint runner.
     *
     * @param array<string, mixed> $get
     * @param array<string, string> $post
     * @return array{int, string, string} status, body and what it logged
     */
    private static function jvzoo(array $get, array $post): array
    {
        if (!is_file(dirname(__DIR__, 2) . '/202-config.php')) {
            self::markTestSkipped('No 202-config.php: tests/run-integration-suites.sh writes one.');
        }
        $env = getenv();
        $env['P202_TEST_SCRIPT'] = 'jvzoo.php';
        $env['P202_TEST_GET'] = json_encode((object) $get, JSON_THROW_ON_ERROR);
        $env['P202_TEST_POST'] = json_encode((object) $post, JSON_THROW_ON_ERROR);
        $runner = dirname(__DIR__) . '/StaticEndpoint/fixtures/gpb-runner.php';
        $proc = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_log=', $runner],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $env
        );
        self::assertIsResource($proc);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($proc), "the runner failed: $err\n$out");
        [$status, $body] = explode("\n", $out, 2) + [1 => ''];

        return [(int) $status, $body, $err];
    }

    /**
     * A vendor still on the 1.9.56 URL who chose "vendor" for it on Account >
     * API integrations: a signed vendor-shaped SALE there records on the buy
     * link's subid. With the choice left at affiliate it is refused (400).
     */
    public function testAVendorWhoChoseVendorForTheUrlWithNoRoleHasTheSaleRecordedOnTheSubidsClick(): void
    {
        $sale = JVZooAdapterTest::signed(self::fields(['caffitid' => '', 'cvendthru' => 'subid=' . self::CLICK]), self::KEY);

        [$status, $body] = self::jvzoo([], $sale);
        self::assertSame(400, $status, $body);
        self::assertStringContainsString('for the 1.9.56 URL on Account > API integrations > JVZoo', $body);
        self::assertSame([], self::conversions());

        self::q('UPDATE 202_users_pref SET ' . JVZooRole::ROLELESS_COLUMN . " = 'vendor' WHERE user_id = " . self::ACCOUNT);
        [$status, $body] = self::jvzoo([], $sale);
        self::assertSame(200, $status, $body);
        self::assertStringContainsString('Recorded transaction ' . self::RECEIPT . ' on click ' . self::CLICK, $body);
        self::assertSame([(string) self::CLICK], array_column(self::conversions(), 'click_id'));
        self::assertSame((string) self::ACCOUNT, self::conversions()[0]['user_id']);

        // ?role=affiliate ignores the setting: no caffitid there is no click, as before.
        $again = JVZooAdapterTest::signed(self::fields(['caffitid' => '', 'cvendthru' => 'subid=' . self::SECOND_CLICK,
            'ctransreceipt' => 'R-AFF-1']), self::KEY);
        [$status, $body] = self::jvzoo(['role' => 'affiliate'], $again);
        self::assertSame(200, $status, $body);
        self::assertStringContainsString('carries no caffitid', $body);
        self::assertCount(1, self::conversions());
    }

    /**
     * A vendor still on the 1.9.56 URL who has chosen nothing: a sale no
     * affiliate referred is recorded on the buy link's subid, the answer
     * says how it was read, and the JVZoo card's counts (RolelessTraffic)
     * see it and the affiliate-referred sale that recorded nothing.
     */
    public function testAVendorsSaleThatNamesNoAffiliateIsRecordedAtTheUrlWithNoRoleAndCounted(): void
    {
        self::q('DELETE FROM 202_inbound_log WHERE user_id = ' . self::ACCOUNT);
        $direct = JVZooAdapterTest::signed(self::fields(['caffitid' => '', 'ctransaffiliate' => '',
            'cvendthru' => 'subid=' . self::CLICK]), self::KEY);
        [$status, $body] = self::jvzoo([], $direct);
        self::assertSame(200, $status, $body);
        self::assertStringContainsString('Recorded transaction ' . self::RECEIPT . ' on click ' . self::CLICK, $body);
        self::assertStringContainsString('read it as a vendor\'s, since it names no affiliate', $body);
        self::assertSame([(string) self::CLICK], array_column(self::conversions(), 'click_id'));
        self::assertSame((string) self::ACCOUNT, self::conversions()[0]['user_id']);

        // One an affiliate referred carries no tid of this account's: refused, as chosen (affiliate).
        $referred = JVZooAdapterTest::signed(self::fields([
            'caffitid' => '', 'cvendthru' => 'subid=' . self::SECOND_CLICK, 'ctransreceipt' => 'R-REFERRED-1',
        ]), self::KEY);
        [$status, $body] = self::jvzoo([], $referred);
        self::assertSame(400, $status, $body);
        self::assertCount(1, self::conversions());
        // A test, and a sale at the URL that names its role, are not the 1.9.56 URL's money.
        self::jvzoo([], JVZooAdapterTest::signed(self::fields(['ctransaction' => 'TEST']), self::KEY));
        self::jvzoo(['role' => 'vendor'], $referred);

        $log = new \Prosper202\InboundLog\InboundLog(self::requireScratch());
        $traffic = RolelessTraffic::recent($log, self::ACCOUNT, time() - 3600);
        self::assertSame([1, 1, 0, 0, 0], [$traffic->vendorNoAffiliate, $traffic->refused, $traffic->asAffiliate,
            $traffic->asVendor, $traffic->conflict]);
        self::assertTrue($traffic->inUse());
        self::assertTrue($traffic->looksLikeAVendor());
        $rows = $log->list(self::ACCOUNT, false, ['endpoint' => 'jvzoo', 'outcome' => 'recorded']);
        self::assertSame('vendor_no_affiliate', $rows[count($rows) - 1]['fields'][JVZooAdapter::ROLELESS_LOG_FIELD]);

        // Older than the window, or another account's: not counted.
        self::assertFalse(RolelessTraffic::recent($log, self::ACCOUNT, time() + 60)->inUse());
        self::assertFalse(RolelessTraffic::recent($log, self::OTHER, 0)->inUse());
    }

    /**
     * The card reads the newest RolelessTraffic::READ JVZoo requests: when
     * they do not reach back to the window's start, the counts say they are
     * at least these, and the 1.9.56 URL reads as in use.
     */
    public function testCountsThatDoNotReachBackTheWholeWindowSayTheyAreAtLeast(): void
    {
        self::q('DELETE FROM 202_inbound_log WHERE user_id = ' . self::ACCOUNT);
        $log = new \Prosper202\InboundLog\InboundLog(self::requireScratch());
        $now = time();
        try {
            $noRole = [JVZooAdapter::ROLELESS_LOG_FIELD => JVZooAdapter::READ_VENDOR_NO_AFFILIATE];
            $entry = static fn (array $fields): \Prosper202\InboundLog\Entry => new \Prosper202\InboundLog\Entry(
                'jvzoo',
                'POST',
                200,
                'recorded',
                'Recorded.',
                self::ACCOUNT,
                fields: $fields
            );
            self::assertTrue($log->append($entry($noRole), $now - 500));
            for ($i = 1; $i < RolelessTraffic::READ; $i++) {
                self::assertTrue($log->append($entry([]), $now - 400));
            }
            $all = RolelessTraffic::recent($log, self::ACCOUNT, $now - 3600);
            self::assertSame([1, false], [$all->vendorNoAffiliate, $all->more], 'the read reached every request');

            // One more request with a role pushes the 1.9.56 one out of the read.
            self::assertTrue($log->append($entry([]), $now - 300));
            $cut = RolelessTraffic::recent($log, self::ACCOUNT, $now - 3600);
            self::assertSame([0, true], [$cut->vendorNoAffiliate, $cut->more]);
            self::assertTrue($cut->inUse());
            // A window the read does reach the start of is whole.
            self::assertFalse(RolelessTraffic::recent($log, self::ACCOUNT, $now - 350)->more);
        } finally {
            self::q('DELETE FROM 202_inbound_log WHERE user_id = ' . self::ACCOUNT);
        }
    }

    /** Two accounts holding one key that read the 1.9.56 URL differently: refused, nothing recorded. */
    public function testAccountsSharingAKeyThatReadTheUrlWithNoRoleDifferentlyAreRefused(): void
    {
        self::key(self::SHARING, self::KEY);
        self::q('UPDATE 202_users_pref SET ' . JVZooRole::ROLELESS_COLUMN . " = 'vendor' WHERE user_id = " . self::SHARING);
        $sale = JVZooAdapterTest::signed(self::fields(['caffitid' => '', 'cvendthru' => 'subid=' . self::SHARING_CLICK]), self::KEY);
        [$status, $body] = self::jvzoo([], $sale);
        self::assertSame(400, $status, $body);
        self::assertStringContainsString('more than one account', $body);
        self::assertSame([], self::conversions());
    }

    public function testAVendorsSaleIsRecordedOnTheBuyLinksSubidNeverOnTheAffiliatesTid(): void
    {
        // An affiliate's tid that happens to name one of the vendor's clicks.
        $fields = self::fields(['caffitid' => (string) self::SECOND_CLICK, 'cvendthru' => 'subid=' . self::CLICK]);
        $outcome = $this->post($fields, self::KEY, JVZooRole::VENDOR);

        self::assertOutcome(OutcomeKind::RECORDED, 200, $outcome);
        self::assertSame([(string) self::CLICK], array_column(self::conversions(), 'click_id'));
        // Without the vendor's subid, the affiliate's tid credits nothing.
        $tidOnly = self::fields(['caffitid' => (string) self::SECOND_CLICK, 'ctransreceipt' => 'R2']);
        $noSubid = $this->post($tidOnly, self::KEY, JVZooRole::VENDOR);
        self::assertOutcome(OutcomeKind::NO_CLICK, 200, $noSubid);
        self::assertCount(1, self::conversions());
    }

    public function testAReplayIsADuplicateAndAnotherAmountUnderItsReceiptIsRefused(): void
    {
        $this->post(self::fields(), self::KEY);

        self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->post(self::fields(), self::KEY));
        $changed = $this->post(self::fields(['ctransamount' => '48.00']), self::KEY);
        self::assertOutcome(OutcomeKind::CONFLICT, 409, $changed);
        self::assertSame('Transaction ' . self::RECEIPT . ' is already recorded on click ' . self::CLICK
            . ' at 47; this notification states 48.00. Nothing was changed.', $changed->message);
        self::assertCount(1, self::conversions());
    }

    public function testARebillIsAnotherSaleUnderItsOwnReceipt(): void
    {
        $this->post(self::fields(), self::KEY);
        $bill = ['ctransaction' => 'BILL', 'cprodtype' => 'RECURRING', 'ctransreceipt' => self::RECEIPT . '-B002',
            'ctransamount' => '10.00'];

        self::assertOutcome(OutcomeKind::RECORDED, 200, $this->post(self::fields($bill), self::KEY));
        self::assertSame(['47.00000', '10.00000'], array_column(self::conversions(), 'click_payout'));
        self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->post(self::fields($bill), self::KEY));
    }

    public function testARefundReversesTheWholeSaleItsReceiptNamesOnce(): void
    {
        $this->post(self::fields(), self::KEY);
        $sale = self::conversions()[0]['conv_id'];

        // JVZoo refunds a payment whole: whatever amount the refund states.
        $refund = $this->post(self::fields(['ctransaction' => 'RFND', 'ctransamount' => '-47.00']), self::KEY);
        self::assertOutcome(OutcomeKind::REVERSED, 200, $refund);
        self::assertSame('Reversed transaction ' . self::RECEIPT . ' on click ' . self::CLICK
            . ' by its full amount.', $refund->message);
        $rows = self::conversions();
        self::assertCount(2, $rows);
        self::assertSame(
            ['-47.00000', $sale, 'jvzoo'],
            [$rows[1]['click_payout'], $rows[1]['reverses_conv_id'], $rows[1]['source']]
        );

        $again = $this->post(self::fields(['ctransaction' => 'RFND']), self::KEY);
        self::assertOutcome(OutcomeKind::DUPLICATE, 200, $again);
        // A chargeback after the refund takes back what the refund took.
        $chargeback = $this->post(self::fields(['ctransaction' => 'CGBK']), self::KEY);
        self::assertOutcome(OutcomeKind::DUPLICATE, 200, $chargeback);
        self::assertCount(2, self::conversions());
    }

    /** A refund stating more than its sale still takes back only the sale: JVZoo's amount is never read. */
    public function testARefundOfMoreThanTheSaleTakesBackTheWholeSale(): void
    {
        $this->post(self::fields(), self::KEY);

        $refund = $this->post(self::fields(['ctransaction' => 'RFND', 'ctransamount' => '-60.00']), self::KEY);
        self::assertOutcome(OutcomeKind::REVERSED, 200, $refund);
        self::assertSame(['47.00000', '-47.00000'], array_column(self::conversions(), 'click_payout'));
    }

    public function testAChargebackAndAnEcheckChargebackReverseTheirSales(): void
    {
        $this->post(self::fields(), self::KEY);
        $this->post(self::fields(['ctransreceipt' => 'ECHECK0001', 'ctransamount' => '20.00']), self::KEY);

        $chargeback = $this->post(self::fields(['ctransaction' => 'CGBK']), self::KEY);
        self::assertOutcome(OutcomeKind::REVERSED, 200, $chargeback);
        $insf = $this->post(self::fields(['ctransaction' => 'INSF', 'ctransreceipt' => 'ECHECK0001']), self::KEY);
        self::assertOutcome(OutcomeKind::REVERSED, 200, $insf);
        self::assertSame(
            ['47.00000', '20.00000', '-47.00000', '-20.00000'],
            array_column(self::conversions(), 'click_payout')
        );
    }

    public function testARefundOfASaleNotOnFileIsA404SayingSo(): void
    {
        $refund = $this->post(self::fields(['ctransaction' => 'RFND', 'ctransreceipt' => 'NEVER0001']), self::KEY);

        self::assertOutcome(OutcomeKind::NOTHING_TO_REVERSE, 404, $refund);
        self::assertSame('There is no conversion with transaction id "NEVER0001" on click ' . self::CLICK
            . ' to reverse. Nothing was changed.', $refund->message);
        self::assertSame([], self::conversions());
    }

    /**
     * JVZoo sends RFND, then SALE again under the receipt, when a refund is
     * undone. Once the reversal is deleted the sale counts, the first refund
     * sent again unchanged is that refund, and a refund sent later reverses
     * the sale again.
     */
    public function testASaleSentAgainAfterItsRefundIsNotAnsweredAsADuplicate(): void
    {
        $this->post(self::fields(), self::KEY);
        $at = time();
        $refund = self::fields(['ctransaction' => 'RFND', 'ctranstime' => (string) $at]);
        self::assertOutcome(OutcomeKind::REVERSED, 200, $this->post($refund, self::KEY));
        $reversal = (int) self::conversions()[1]['conv_id'];

        $again = $this->post(self::fields(), self::KEY);
        self::assertOutcome(OutcomeKind::CONFLICT, 409, $again);
        self::assertSame('Transaction ' . self::RECEIPT . ' on click ' . self::CLICK . ' is recorded and reversed by'
            . ' conversion ' . $reversal . '; this SALE states the sale again. Nothing was changed: if the refund was'
            . ' undone, delete conversion ' . $reversal . ' to count the sale.', $again->message);
        self::assertCount(2, self::conversions());

        (new MysqlConversionRepository(new Connection(self::requireScratch())))->softDelete($reversal, self::ACCOUNT);
        self::assertOutcome(OutcomeKind::DUPLICATE, 200, $this->post(self::fields(), self::KEY));

        $resent = $this->post($refund, self::KEY);
        self::assertOutcome(OutcomeKind::DUPLICATE, 200, $resent);
        self::assertStringContainsString('since deleted; this RFND is that refund sent again', $resent->message);
        $later = $this->post(['ctranstime' => (string) ($at - 1)] + $refund, self::KEY);
        self::assertOutcome(OutcomeKind::REVERSED, 200, $later);
        self::assertSame(
            [['47.00000', '0'], ['-47.00000', '1'], ['-47.00000', '0']],
            array_map(static fn (array $r): array => [$r['click_payout'], $r['deleted']], self::conversions())
        );
    }

    /**
     * JVZoo resends a notification hourly for 72 hours: a late one is dated
     * by ctranstime, when the payment or refund happened, held to the click
     * for a sale and to the sale for a refund.
     */
    public function testALateNotificationIsDatedByItsCtranstime(): void
    {
        $click = self::CLICK + 5;
        (new MysqlClickRepository(new Connection(self::requireScratch())))->recordClick(new ClickRecord(
            clickId: $click,
            userId: self::ACCOUNT,
            clickTime: time() - 5 * 86400,
            affCampaignId: self::CAMPAIGN,
            clickPayout: '30.00',
            recordsCampaignRows: false,
        ));
        $sold = time() - 3 * 86400;
        $refunded = time() - 2 * 86400;
        $late = ['caffitid' => (string) $click, 'ctransreceipt' => 'LATE0001'];

        $sale = $this->post(self::fields(['ctranstime' => (string) $sold] + $late), self::KEY);
        self::assertOutcome(OutcomeKind::RECORDED, 200, $sale);
        self::assertSame('Recorded transaction LATE0001 on click ' . $click . ' at 47.00.', $sale->message);
        $refund = $this->post(
            self::fields(['ctransaction' => 'RFND', 'ctranstime' => (string) $refunded] + $late),
            self::KEY
        );
        self::assertOutcome(OutcomeKind::REVERSED, 200, $refund);

        // A chargeback stating a time before its sale is dated at the sale.
        $second = ['caffitid' => (string) $click, 'ctransreceipt' => 'LATE0002'];
        $this->post(self::fields(['ctransamount' => '9.00', 'ctranstime' => (string) $sold] + $second), self::KEY);
        $early = $this->post(
            self::fields(['ctransaction' => 'CGBK', 'ctranstime' => (string) ($sold - 86400)] + $second),
            self::KEY
        );
        self::assertOutcome(OutcomeKind::REVERSED, 200, $early);
        self::assertStringEndsWith(', is before the sale.', $early->message);

        $result = self::requireScratch()->query('SELECT conv_time, click_payout FROM 202_conversion_logs'
            . ' WHERE click_id = ' . $click . ' ORDER BY conv_id');
        self::assertInstanceOf(\mysqli_result::class, $result);
        self::assertSame(
            [[(string) $sold, '47.00000'], [(string) $refunded, '-47.00000'], [(string) $sold, '9.00000'],
                [(string) $sold, '-9.00000']],
            array_map(static fn (array $r): array => [(string) $r[0], (string) $r[1]], $result->fetch_all())
        );

        // The time is signed: one changed after signing verifies with no key.
        $signed = JVZooAdapterTest::signed(self::fields(['ctranstime' => (string) $sold] + $late), self::KEY);
        $moved = $this->deliver(['ctranstime' => (string) ($sold - 86400)] + $signed);
        self::assertOutcome(OutcomeKind::UNVERIFIED, 403, $moved);
        $unreadable = $this->post(self::fields(['ctranstime' => '2026-10-23'] + $late), self::KEY);
        self::assertOutcome(OutcomeKind::MALFORMED, 400, $unreadable);
    }

    public function testNothingIsWrittenForANotificationTheStoredKeyDoesNotVerify(): void
    {
        $forged = $this->post(self::fields(), 'a-key-nobody-stored');
        self::assertOutcome(OutcomeKind::UNVERIFIED, 403, $forged);
        self::assertStringStartsWith(
            'The notification\'s cverify does not verify with any JVZoo secret key',
            $forged->message,
            'the 403 names the field JVZoo signs with'
        );

        $signed = JVZooAdapterTest::signed(self::fields(), self::KEY);
        $tampered = $this->deliver(['ctransamount' => '4700.00'] + $signed);
        self::assertOutcome(OutcomeKind::UNVERIFIED, 403, $tampered);
        self::assertSame($forged->message, $tampered->message);
        $moved = $this->deliver(['caffitid' => (string) self::SECOND_CLICK] + $signed);
        self::assertOutcome(OutcomeKind::UNVERIFIED, 403, $moved);

        unset($signed['cverify']);
        self::assertOutcome(OutcomeKind::UNVERIFIED, 403, $this->deliver($signed));
        $get = $this->deliver(JVZooAdapterTest::signed(self::fields(), self::KEY), JVZooRole::AFFILIATE, 'GET');
        self::assertOutcome(OutcomeKind::METHOD_NOT_ALLOWED, 405, $get);
        self::assertSame([], self::conversions());
        self::assertStringContainsString(
            'JVZoo notification from 203.0.113.9: unverified (403)',
            (string) file_get_contents($this->log)
        );
    }

    public function testAnotherAccountsClickReadsAsNoClick(): void
    {
        // The other account's key on this account's click, and this
        // account's key on the other account's click.
        $foreign = $this->post(self::fields(), self::OTHER_KEY);
        self::assertOutcome(OutcomeKind::UNKNOWN_CLICK, 404, $foreign);
        $reverse = $this->post(self::fields(['caffitid' => (string) self::OTHER_CLICK]), self::KEY);
        self::assertOutcome(OutcomeKind::UNKNOWN_CLICK, 404, $reverse);
        $missing = $this->post(self::fields(['caffitid' => (string) (self::CLICK + 98)]), self::KEY);
        self::assertOutcome(OutcomeKind::UNKNOWN_CLICK, 404, $missing);
        self::assertSame(
            str_replace((string) self::OTHER_CLICK, 'N', $reverse->message),
            str_replace((string) (self::CLICK + 98), 'N', $missing->message),
            'a click of another account answers as one that does not exist'
        );
        $vendorFields = self::fields(['cvendthru' => 'subid=' . self::OTHER_CLICK]);
        $vendor = $this->post($vendorFields, self::KEY, JVZooRole::VENDOR);
        self::assertOutcome(OutcomeKind::UNKNOWN_CLICK, 404, $vendor);
        $refund = $this->post(self::fields(['ctransaction' => 'RFND']), self::OTHER_KEY);
        self::assertOutcome(OutcomeKind::UNKNOWN_CLICK, 404, $refund);
        self::assertSame([], self::conversions());
    }

    public function testAccountsSharingAJvzooKeyTheClickDecides(): void
    {
        self::key(self::SHARING, self::KEY);

        $theirClick = ['caffitid' => (string) self::SHARING_CLICK, 'ctransreceipt' => 'S1'];
        $theirs = $this->post(self::fields($theirClick), self::KEY);
        $ours = $this->post(self::fields(['ctransreceipt' => 'S2']), self::KEY);

        self::assertOutcome(OutcomeKind::RECORDED, 200, $theirs);
        self::assertSame(self::SHARING, $theirs->accountId);
        self::assertOutcome(OutcomeKind::RECORDED, 200, $ours);
        self::assertSame(self::ACCOUNT, $ours->accountId);
    }

    /**
     * Two accounts storing one key (K4SH), through the endpoint itself: a
     * sale is credited to the account whose click it names, the one whose
     * key is read last included, and its refund reverses it there; a click
     * of an account that does not store the key is no click of either, said
     * in the plural without naming them, and the server log names both.
     */
    public function testAKeyTwoAccountsStoreCreditsTheClicksOwnerAtTheEndpoint(): void
    {
        self::key(self::SHARING, self::KEY);
        $sale = ['caffitid' => (string) self::SHARING_CLICK, 'ctransreceipt' => 'K4SH-S1'];

        $signed = JVZooAdapterTest::signed(self::fields($sale), self::KEY);
        [$status, $body] = self::jvzoo(['role' => 'affiliate'], $signed);
        self::assertSame(200, $status, $body);
        [$status, $body] = self::jvzoo(['role' => 'affiliate'], JVZooAdapterTest::signed(
            self::fields(['ctransaction' => 'RFND'] + $sale),
            self::KEY
        ));
        self::assertSame(200, $status, $body);
        self::assertSame('reversed', json_decode($body, true, 4, JSON_THROW_ON_ERROR)['outcome']);

        [$status, $body, $logged] = self::jvzoo(['role' => 'affiliate'], JVZooAdapterTest::signed(self::fields([
            'caffitid' => (string) self::OTHER_CLICK, 'ctransreceipt' => 'K4SH-S2',
        ]), self::KEY));
        self::assertSame(404, $status, $body);
        $answer = json_decode($body, true, 4, JSON_THROW_ON_ERROR);
        self::assertSame('unknown_click', $answer['outcome']);
        self::assertSame(
            'There is no click ' . self::OTHER_CLICK . ' in any of the 2 accounts whose secret verified this'
            . ' notification (each stores that secret, and the click decides which of them a sale is credited to);'
            . ' nothing was recorded. The click is the notification\'s caffitid, which the JVZoo affiliate link\'s'
            . ' ?tid=[[subid]] carries when the buyer comes through a tracker of one of those accounts.',
            $answer['msg']
        );
        self::assertDoesNotMatchRegularExpression(
            '/\b(' . self::ACCOUNT . '|' . self::SHARING . ')\b/',
            $answer['msg']
        );
        self::assertStringContainsString('JVZoo notification: unknown_click (404), verified by the stored secret of'
            . ' accounts ' . self::ACCOUNT . ', ' . self::SHARING . ', SALE (sale), click ' . self::OTHER_CLICK,
            $logged
        );

        self::assertSame(
            [[(string) self::SHARING_CLICK, (string) self::SHARING, 'K4SH-S1'],
                [(string) self::SHARING_CLICK, (string) self::SHARING, 'K4SH-S1']],
            array_map(
                static fn (array $r): array => [$r['click_id'], $r['user_id'], $r['transaction_id']],
                self::conversions()
            )
        );
    }

    /**
     * A deleted account owns no key: one it still stores verifies nothing,
     * its clicks are credited by no one's, and an account that stores the
     * same key now is the only one it verifies. An account switched off in
     * Account › Users still owns its key.
     */
    public function testADeletedAccountsStoredKeyVerifiesNothing(): void
    {
        self::key(self::DELETED, self::KEY);

        $ours = $this->post(self::fields(['ctransreceipt' => 'D1']), self::KEY);
        self::assertOutcome(OutcomeKind::RECORDED, 200, $ours);
        self::assertSame(self::ACCOUNT, $ours->accountId);

        $deletedClick = ['caffitid' => (string) self::DELETED_CLICK, 'ctransreceipt' => 'D2'];
        self::assertOutcome(OutcomeKind::UNKNOWN_CLICK, 404, $this->post(self::fields($deletedClick), self::KEY));
        self::key(self::DELETED, 'jvzipn-DELETED-key-9');
        $onlyDeleted = $this->post(self::fields($deletedClick), 'jvzipn-DELETED-key-9');
        self::assertOutcome(OutcomeKind::UNVERIFIED, 403, $onlyDeleted);
        self::assertSame(
            [[(string) self::CLICK, (string) self::ACCOUNT]],
            array_map(static fn (array $r): array => [$r['click_id'], $r['user_id']], self::conversions())
        );

        self::q('UPDATE 202_users SET user_active = 0 WHERE user_id = ' . self::OTHER);
        try {
            $off = $this->post(
                self::fields(['caffitid' => (string) self::OTHER_CLICK, 'ctransreceipt' => 'D3']),
                self::OTHER_KEY
            );
        } finally {
            self::q('UPDATE 202_users SET user_active = 1 WHERE user_id = ' . self::OTHER);
        }
        self::assertOutcome(OutcomeKind::RECORDED, 200, $off);
        self::assertSame(self::OTHER, $off->accountId);
    }

    public function testTypesThatMoveNoMoneyANotificationWithNoClickAndAUrlWithNoRoleRecordNothing(): void
    {
        $nothing = [
            'CANCEL-REBILL' => OutcomeKind::IGNORED, 'UNCANCEL-REBILL' => OutcomeKind::IGNORED,
            'TEST' => OutcomeKind::TEST,
        ];
        foreach ($nothing as $type => $kind) {
            self::assertOutcome($kind, 200, $this->post(self::fields(['ctransaction' => $type]), self::KEY));
        }
        $noClick = $this->post(self::fields(['caffitid' => '']), self::KEY);
        self::assertOutcome(OutcomeKind::NO_CLICK, 200, $noClick);
        self::assertSame(
            'Verified. The SALE notification of transaction ' . self::RECEIPT . ' carries no caffitid (the JVZoo'
            . ' affiliate link had no ?tid=[[subid]]), so it names no click and nothing was recorded.',
            $noClick->message
        );
        self::assertOutcome(OutcomeKind::MALFORMED, 400, $this->post(self::fields(), self::KEY, null));
        $pennies = $this->post(self::fields(['ctransamount' => '4700']), self::KEY);
        self::assertOutcome(OutcomeKind::MALFORMED, 400, $pennies);
        self::assertSame([], self::conversions());
    }

    /**
     * The answers about the click name the role's field and its link's
     * variable, and no other provider's or role's (ClickAnswersAreWordedByTheProviderTest).
     */
    public function testNoClickAndAnUnknownClickAreAnsweredInTheRolesNames(): void
    {
        $missing = (string) (self::CLICK + 98);
        $other = (string) self::OTHER_CLICK;
        $roles = [
            'affiliate' => [JVZooRole::AFFILIATE, static fn (string $click): array => ['caffitid' => $click]],
            'vendor' => [JVZooRole::VENDOR, static fn (string $click): array => [
                'caffitid' => (string) self::CLICK,
                'cvendthru' => $click === '' ? 'utm=fb' : 'subid=' . $click,
            ]],
        ];
        $answers = [];
        foreach ($roles as $label => [$role, $click]) {
            $cases = [
                'a sale with no click' => ['SALE', '', OutcomeKind::NO_CLICK, 200],
                'a refund with no click' => ['RFND', '', OutcomeKind::NO_CLICK, 200],
                'a sale on a click that is not there' => ['SALE', $missing, OutcomeKind::UNKNOWN_CLICK, 404],
                'a sale on another account\'s click' => ['SALE', $other, OutcomeKind::UNKNOWN_CLICK, 404],
                'a chargeback on a click that is not there' => ['CGBK', $missing, OutcomeKind::UNKNOWN_CLICK, 404],
            ];
            foreach ($cases as $what => [$type, $clickId, $kind, $status]) {
                $outcome = $this->post(self::fields(['ctransaction' => $type] + $click($clickId)), self::KEY, $role);
                self::assertOutcome($kind, $status, $outcome);
                ClickAnswersAreWordedByTheProviderTest::assertNamesOnlyItsOwnField(
                    new JVZooAdapter($role),
                    $outcome->message
                );
                $answers[$label . ': ' . $what] = $outcome->message;
            }
        }

        self::assertSame(
            'Verified. The SALE notification of transaction ' . self::RECEIPT . ' carries no subid in cvendthru'
            . ' (the buy link had no ?subid=[[subid]]), so it names no click and nothing was recorded.',
            $answers['vendor: a sale with no click']
        );
        self::assertSame(
            'Verified. The RFND notification of transaction ' . self::RECEIPT . ' carries no caffitid (the JVZoo'
            . ' affiliate link had no ?tid=[[subid]]), so it names no click and there is no sale to reverse.',
            $answers['affiliate: a refund with no click']
        );
        self::assertSame(
            'There is no click ' . $missing . ' in the account whose secret verified this notification;'
            . ' nothing was recorded. The click is the notification\'s caffitid, which the JVZoo affiliate link\'s'
            . ' ?tid=[[subid]] carries when the buyer comes through a tracker of that account.',
            $answers['affiliate: a sale on a click that is not there']
        );
        self::assertSame(
            'There is no click ' . $missing . ' in the account whose secret verified this notification;'
            . ' nothing was recorded. The click is the notification\'s subid in cvendthru, which the buy link\'s'
            . ' ?subid=[[subid]] carries when the buyer comes through a tracker of that account.',
            $answers['vendor: a sale on a click that is not there']
        );
        foreach (['affiliate', 'vendor'] as $label) {
            self::assertSame(
                str_replace((string) self::OTHER_CLICK, 'N', $answers[$label . ': a sale on another account\'s click']),
                str_replace($missing, 'N', $answers[$label . ': a sale on a click that is not there']),
                'a click of another account answers as one that does not exist'
            );
        }
        self::assertSame([], self::conversions());
        self::assertStringContainsString('JVZoo notification: no_click (200), SALE (sale), transaction '
            . self::RECEIPT . ', account ' . self::ACCOUNT . ': Verified.', (string) file_get_contents($this->log));
    }

    /** A refusal inside parse() logs the type and receipt it read, as the Processor's answers do. */
    public function testARefusalLogsTheTypeAndReceiptItCouldRead(): void
    {
        self::q('DELETE FROM 202_inbound_log WHERE user_id = ' . self::ACCOUNT);
        $refused = $this->post(self::fields(['caffitid' => 'not-a-click']), self::KEY);
        self::assertOutcome(OutcomeKind::NO_CLICK, 200, $refused);

        $line = 'JVZoo notification from 203.0.113.9: no_click (200), SALE, transaction '
            . self::RECEIPT . ': Verified. The SALE of receipt ' . self::RECEIPT . ' carries tid "not-a-click"';
        self::assertStringContainsString($line, (string) file_get_contents($this->log));
        self::assertSame([['no_click', self::RECEIPT]], self::inboundLog());
        self::assertStringNotContainsString(self::KEY, (string) file_get_contents($this->log));

        // One verify() refuses is not the seller's to read: only its address is logged.
        $unsigned = JVZooAdapterTest::signed(self::fields(), self::KEY);
        unset($unsigned['cverify']);
        self::assertOutcome(OutcomeKind::UNVERIFIED, 403, $this->deliver($unsigned));
        self::assertStringContainsString('JVZoo notification from 203.0.113.9: unverified (403): The notification'
            . ' carries no cverify', (string) file_get_contents($this->log));
    }

    /** @return list<array{string, ?string}> the account's inbound log rows: outcome, transaction id */
    private static function inboundLog(): array
    {
        $result = self::requireScratch()->query('SELECT outcome, transaction_id FROM 202_inbound_log WHERE user_id = '
            . self::ACCOUNT . ' ORDER BY inbound_id');
        self::assertInstanceOf(\mysqli_result::class, $result);

        return $result->fetch_all(MYSQLI_NUM);
    }

    public function testAStoredEntryThatIsNotAKeyVerifiesNothing(): void
    {
        self::key(self::ACCOUNT, "jvzipn-ACCOUNT\nkey-1");

        self::assertOutcome(OutcomeKind::UNVERIFIED, 403, $this->post(self::fields(), "jvzipn-ACCOUNT\nkey-1"));
        self::assertStringContainsString(
            'account ' . self::ACCOUNT . '\'s stored JVZIPN secret key is not a key',
            (string) file_get_contents($this->log)
        );
        // Stored with spaces around it, it is the key it was (the page and the API trim).
        self::key(self::ACCOUNT, ' ' . self::KEY . ' ');
        self::assertOutcome(OutcomeKind::RECORDED, 200, $this->post(self::fields(), self::KEY));
    }

    /**
     * The files deployed and the upgrade not run: JVZoo needs nothing 1.9.79
     * adds, but any failure while the schema is behind names the upgrade
     * (here the key's column made unreadable), as the Receiver answers it.
     */
    public function testAFailureWhileTheUpgradeIsPendingNamesTheUpgrade(): void
    {
        $versions = array_column(
            self::requireScratch()->query('SELECT version FROM 202_version')->fetch_all(MYSQLI_ASSOC),
            'version'
        );
        self::q('DELETE FROM 202_version');
        self::q("INSERT INTO 202_version SET version = '1.9.78'");
        self::q('ALTER TABLE 202_users_pref CHANGE jvzoo_ipn_secret_key jvzoo_key_gone varchar(250) DEFAULT NULL');
        try {
            $outcome = $this->post(self::fields(), self::KEY);
        } finally {
            self::q('ALTER TABLE 202_users_pref CHANGE jvzoo_key_gone jvzoo_ipn_secret_key varchar(250) DEFAULT NULL');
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
        // Stamped by an earlier build of this version, then finished by this one.
        self::q('ALTER TABLE 202_users_pref CHANGE jvzoo_ipn_secret_key jvzoo_key_gone varchar(250) DEFAULT NULL');
        self::q('DELETE FROM 202_schema_repairs');
        self::q('DELETE FROM 202_version');
        self::q('INSERT INTO 202_version SET version = ' . self::str(PROSPER202_VERSION));
        try {
            $unfinished = $this->post(self::fields(), self::KEY);
        } finally {
            PrereleaseRepair::record(self::requireScratch());
        }
        try {
            $outcome = $this->post(self::fields(), self::KEY);
        } finally {
            self::q('ALTER TABLE 202_users_pref CHANGE jvzoo_key_gone jvzoo_ipn_secret_key varchar(250) DEFAULT NULL');
            self::q('DELETE FROM 202_version');
            foreach ($versions as $version) {
                self::q('INSERT INTO 202_version SET version = ' . self::str((string) $version));
            }
        }
        self::assertOutcome(OutcomeKind::UPGRADE_PENDING, 503, $unfinished);
        self::assertStringStartsWith('Nothing was recorded: the database needs an upgrade: an earlier build of version ', $unfinished->message);
        self::assertOutcome(OutcomeKind::FAILED, 500, $outcome);
    }
}
