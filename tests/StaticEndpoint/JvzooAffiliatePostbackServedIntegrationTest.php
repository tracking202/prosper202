<?php

declare(strict_types=1);

namespace Tests\StaticEndpoint;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\ClickRecord;
use Prosper202\Click\MysqlClickRepository;
use Prosper202\Conversion\PostbackAuth\PostbackAuthMode;
use Prosper202\Conversion\PostbackAuth\PostbackAuthStore;
use Prosper202\Database\Connection;
use Prosper202\PaymentNotification\InboundRequest;
use Prosper202\PaymentNotification\JVZoo\JVZooAdapter;
use Prosper202\PaymentNotification\JVZoo\JVZooKey;
use Prosper202\PaymentNotification\JVZoo\JVZooRole;
use Prosper202\PaymentNotification\Receiver;
use Prosper202\Setup\PostbackCode;
use Tests\PaymentNotification\JVZooAdapterTest;

/**
 * JVZoo's affiliate server-to-server postback: the URL the JVZoo card hands
 * out, its placeholders filled as JVZoo documents them, called on gpb.php as
 * the web server runs it, on an account that requires its token.
 *
 * @group integration
 */
final class JvzooAffiliatePostbackServedIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 990821;
    private const CAMPAIGN = 9082101;
    private const CLICK = 99082111;
    private const KEY = 'jvzipn-S2S-key-1';
    private const TABLES = [
        '202_clicks', '202_clicks_spy', '202_clicks_advance', '202_clicks_tracking', '202_clicks_rotator',
        '202_clicks_record', '202_clicks_site', '202_attribution_rollup_dirty_clicks', '202_dataengine',
        '202_click_latest_visits', '202_conversion_logs', '202_provider_receipt_claims',
    ];

    private static string $token = '';

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        require_once __DIR__ . '/../../202-config/static-endpoint-helpers.php';
        self::cleanUp();
        self::user(self::USER);
        self::q('INSERT INTO 202_users_pref SET user_id = ' . self::USER . ", user_account_currency = 'USD', "
            . JVZooKey::COLUMN . ' = ' . self::str(self::KEY));
        self::q('INSERT INTO 202_aff_campaigns SET aff_campaign_id = ' . self::CAMPAIGN . ', user_id = ' . self::USER
            . ", aff_network_id = 1, aff_campaign_name = 'jvz s2s', aff_campaign_url ="
            . " 'https://www.jvzoo.com/c/17/414851/?tid=[[subid]]', aff_campaign_payout = 30, aff_campaign_time = 1,"
            . " aff_campaign_foreign_payout = 30, payout_mode = 'accumulate'");
        $store = new PostbackAuthStore(new Connection(self::$db));
        self::$token = (string) $store->ensureCredentials(self::USER, time())->token;
        self::q("UPDATE 202_postback_auth SET auth_mode = '" . PostbackAuthMode::TOKEN->value . "' WHERE user_id = " . self::USER);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
        }
    }

    protected function setUp(): void
    {
        $db = self::requireScratch();
        self::clearClick();
        (new MysqlClickRepository(new Connection($db)))->recordClick(new ClickRecord(
            clickId: self::CLICK,
            userId: self::USER,
            clickTime: time() - 600,
            affCampaignId: self::CAMPAIGN,
            clickPayout: '30.00',
            recordsCampaignRows: false,
        ));
    }

    private static function clearClick(): void
    {
        self::q('DELETE FROM 202_attribution_pending WHERE conv_id IN'
            . ' (SELECT conv_id FROM 202_conversion_logs WHERE click_id = ' . self::CLICK . ')');
        foreach (self::TABLES as $table) {
            self::q("DELETE FROM $table WHERE click_id = " . self::CLICK);
        }
    }

    private static function cleanUp(): void
    {
        self::clearClick();
        foreach (['202_aff_campaigns', '202_postback_auth', '202_users_pref', '202_users'] as $table) {
            self::q("DELETE FROM $table WHERE user_id = " . self::USER);
        }
    }

    public function testASaleIsRecordedOnceAtTheCommissionUnderJvzoosTransactionId(): void
    {
        for ($i = 0; $i < 2; $i++) {
            self::assertContains(self::postback('SALE', '15.99')[0], [200, 202]);
        }

        self::assertSame([['TXN_123456789', '15.99000', 'postback', false]], self::rows(), 'sent twice, recorded once');
        self::assertSame(['15.99000', '1'], self::click());
    }

    /** @return array<string, array{0: string}> what {affiliate_amount} may be on a refund: JVZoo does not say */
    public static function refundAmounts(): array
    {
        return ['the commission' => ['15.99'], 'negative' => ['-15.99'], 'zero' => ['0'], 'zero to the cent' => ['0.00'], 'empty' => ['']];
    }

    /** @dataProvider refundAmounts */
    public function testARefundTakesBackTheWholeSaleOnceWhateverItsAmount(string $amount): void
    {
        self::postback('SALE', '15.99');
        for ($i = 0; $i < 2; $i++) {
            [$status, $body] = self::postback('RFND', $amount);
            self::assertContains($status, [200, 202], $body);
        }

        self::assertSame(
            [['TXN_123456789', '15.99000', 'postback', false], ['TXN_123456789', '-15.99000', 'postback', true]],
            self::rows()
        );
        self::assertSame('0.00000', self::click()[0]);
    }

    public function testARefundThatNamesNoSaleHereRecordsNothingAndSaysSo(): void
    {
        self::postback('SALE', '15.99');
        [$status, $body] = self::postback('RFND', '15.99', 'TXN_OTHER');

        self::assertSame(404, $status);
        self::assertStringContainsString('There is no conversion with transaction id', $body);
        self::assertCount(1, self::rows());
    }

    public function testTheUrlWithoutItsTokenIsRefused(): void
    {
        self::assertSame(403, self::postback('SALE', '15.99', 'TXN_123456789', '')[0]);
        self::assertSame([], self::rows());
    }

    /** One sale when JVZoo gives both reports one id, whichever comes first; its refund, sent by both, once. */
    public function testJvzipnAndThePostbackUnderOneTransactionIdAreOneSale(): void
    {
        foreach ([['ipn', 'postback'], ['postback', 'ipn']] as $order) {
            $this->setUp();
            foreach (['SALE', 'RFND'] as $type) {
                foreach ($order as $path) {
                    $path === 'ipn' ? self::ipn($type, '5CA16795AA047184W') : self::postback($type, '15.99', '5CA16795AA047184W');
                }
                $counts = array_count_values(array_map(static fn (array $row): string => $row[3] ? 'reversal' : 'sale', self::rows()));
                self::assertSame($type === 'SALE' ? ['sale' => 1] : ['sale' => 1, 'reversal' => 1], $counts, implode(' then ', $order));
                self::assertSame($type === 'SALE' ? '15.99000' : '0.00000', self::click()[0], implode(' then ', $order));
            }
        }
    }

    /** Why the card says to use one of the two: under two ids nothing here can tell that they are one sale. */
    public function testJvzipnAndThePostbackUnderTwoTransactionIdsAreTwoSales(): void
    {
        self::ipn('SALE', '5CA16795AA047184W');
        self::postback('SALE', '15.99');

        self::assertCount(2, self::rows());
        self::assertSame('31.98000', self::click()[0]);
    }

    private static function ipn(string $type, string $receipt): void
    {
        $fields = JVZooAdapterTest::signed(JVZooAdapterTest::sale([
            'caffitid' => (string) self::CLICK, 'ctransaction' => $type, 'ctransreceipt' => $receipt,
            'ctransamount' => '15.99', 'ctranstime' => (string) time(),
        ]), self::KEY);
        (new Receiver(new JVZooAdapter(JVZooRole::AFFILIATE), self::requireScratch()))->receive(new InboundRequest(
            'POST', 'application/x-www-form-urlencoded', $fields, '203.0.113.9', '203.0.113.9', 'JVZoo IPN'
        ));
    }

    /** @return list<array{0: string, 1: string, 2: string, 3: bool}> transaction id, amount, source, whether it is a reversal */
    private static function rows(): array
    {
        $result = self::requireScratch()->query('SELECT transaction_id, click_payout, source, reverses_conv_id'
            . ' FROM 202_conversion_logs WHERE deleted = 0 AND click_id = ' . self::CLICK . ' ORDER BY conv_id');
        self::assertInstanceOf(\mysqli_result::class, $result);

        return array_map(
            static fn (array $r): array => [(string) $r[0], (string) $r[1], (string) $r[2], $r[3] !== null],
            $result->fetch_all()
        );
    }

    /** @return array{0: string, 1: string} the click's value and whether it is a lead */
    private static function click(): array
    {
        $result = self::requireScratch()->query('SELECT click_payout, click_lead FROM 202_clicks WHERE click_id = ' . self::CLICK);
        self::assertInstanceOf(\mysqli_result::class, $result);
        $row = $result->fetch_row();

        return [(string) $row[0], (string) $row[1]];
    }

    /** @return array{0: int, 1: string} */
    private static function postback(string $type, string $amount, string $id = 'TXN_123456789', ?string $token = null): array
    {
        $url = strtr(PostbackCode::jvzooAffiliate('https://track.example.com/tracking202/static/', $token ?? self::$token), [
            '{affiliate_amount}' => $amount, '{tid}' => (string) self::CLICK, '{transaction_id}' => $id, '{transaction_type}' => $type,
        ]);
        self::assertStringNotContainsString('{', $url, 'every placeholder is one filled here');
        self::assertStringStartsWith('https://track.example.com/tracking202/static/gpb.php?', $url);
        $proc = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_log=', __DIR__ . '/fixtures/postback-endpoint-runner.php', 'gpb'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            ['P202_TEST_QUERY' => (string) parse_url($url, PHP_URL_QUERY)] + getenv()
        );
        self::assertIsResource($proc);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        self::assertNotSame(2, proc_close($proc), "the runner could not set up: $err");
        if (preg_match('/\ASTATUS (\d{3})\n(.*)\z/s', $out, $m) !== 1) {
            self::fail("the runner printed no status:\n$out\n$err");
        }

        return [(int) $m[1], $m[2]];
    }
}
