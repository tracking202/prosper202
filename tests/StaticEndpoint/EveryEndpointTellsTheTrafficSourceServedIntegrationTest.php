<?php

declare(strict_types=1);

namespace Tests\StaticEndpoint;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\ClickRecord;
use Prosper202\Click\MysqlClickRepository;
use Prosper202\Database\Connection;

/**
 * Each conversion endpoint, as the web server runs it
 * (fixtures/postback-endpoint-runner.php), queues the traffic source's server
 * postback with the conversion it records, and gpb.php is what the others are
 * compared with: one per conversion, none for a repeat or a reversal, none
 * for a click no traffic source account sent, withheld where the visitor
 * refused consent.
 *
 * @group integration
 */
final class EveryEndpointTellsTheTrafficSourceServedIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 990421;
    private const CAMPAIGN = 9042101;
    private const PPC = 9042171;
    private const CLICK = 99042111;
    private const PIXEL = 'https://ads.example/pb?s=[[subid]]&p=[[payout]]';
    private const SENT = 'https://ads.example/pb?s=99042111&p=';

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        self::cleanUp();
        self::user(self::USER);
        self::postbackAuthOff(self::USER);
        self::q('INSERT INTO 202_aff_campaigns SET aff_campaign_id = ' . self::CAMPAIGN . ', aff_campaign_id_public = '
            . self::CAMPAIGN . ', user_id = ' . self::USER . ", aff_network_id = 0, aff_campaign_name = 'tx4z',"
            . " aff_campaign_url = 'https://shop.example/?s=[[subid]]', aff_campaign_payout = 5.00,"
            . " aff_campaign_foreign_payout = 5.00, aff_campaign_time = 0, payout_mode = 'accumulate'");
        self::row('202_ppc_accounts', ['ppc_account_id' => self::PPC, 'user_id' => self::USER, 'ppc_network_id' => 0,
            'ppc_account_name' => 'tx4z', 'ppc_account_time' => time()]);
        self::row('202_ppc_account_pixels', ['ppc_account_id' => self::PPC, 'pixel_type_id' => 4, 'pixel_code' => self::PIXEL]);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
        }
    }

    /** @return array<string, array{0: string}> */
    public static function endpoints(): array
    {
        return ['gpb' => ['gpb'], 'upx' => ['upx'], 'pb' => ['pb'], 'gpx' => ['gpx'], 'px' => ['px']];
    }

    /** @dataProvider endpoints */
    public function testAConversionIsQueuedOnceAndARepeatQueuesNothing(string $endpoint): void
    {
        self::click(self::PPC);
        self::send($endpoint);
        self::assertSame([1, [['pending', self::SENT . '5.00']]], self::kept(), 'the conversion and its postback');
        self::send($endpoint);
        self::assertSame([1, [['pending', self::SENT . '5.00']]], self::kept(), 'the page loaded again');
    }

    /** px.php reads no transaction id. */
    public function testARepeatedTransactionIdQueuesNothingAndAnotherOneQueuesItsOwn(): void
    {
        foreach (['gpb', 'upx', 'pb', 'gpx'] as $endpoint) {
            self::click(self::PPC);
            foreach (['T-1', 'T-1', 'T-2', 'T-2'] as $i => $tx) {
                self::send($endpoint, '&txid=' . $tx);
                self::assertSame(array_fill(0, $i < 2 ? 1 : 2, ['pending', self::SENT . '5.00']), self::kept()[1], "$endpoint, request $i");
            }
        }
    }

    public function testAReversalQueuesNothing(): void
    {
        foreach (['gpb' => '&status=reversed', 'pb' => '&status=reversed', 'upx' => '&amount=-5', 'gpx' => '&amount=-5'] as $endpoint => $reversal) {
            self::click(self::PPC);
            self::send($endpoint, '&txid=T-1');
            self::send($endpoint, '&txid=T-1' . $reversal);
            self::assertSame([2, [['pending', self::SENT . '5.00']]], self::kept(), "$endpoint: the reversal is on file and announces nothing");
        }
    }

    /** @dataProvider endpoints */
    public function testAFilteredClickThatConvertsIsAnnounced(string $endpoint): void
    {
        self::click(self::PPC);
        foreach (['202_clicks', '202_clicks_spy'] as $table) {
            self::q("UPDATE $table SET click_filtered = 1 WHERE click_id = " . self::CLICK);
        }
        self::send($endpoint);
        self::assertSame([1, [['pending', self::SENT . '5.00']]], self::kept());
        self::assertSame('0', (string) self::$db->query('SELECT click_filtered FROM 202_clicks WHERE click_id = ' . self::CLICK)->fetch_row()[0]);
    }

    /** @dataProvider endpoints */
    public function testAClickNoTrafficSourceSentQueuesNothing(string $endpoint): void
    {
        self::click(0);
        self::send($endpoint);
        self::assertSame([1, []], self::kept());
    }

    /** @dataProvider endpoints */
    public function testARefusedConsentIsWithheld(string $endpoint): void
    {
        self::click(self::PPC);
        self::send($endpoint, '&p202_consent=0');
        // px.php names its click by cookie alone, and a refusing visitor's cookie credits none (RefusedSales).
        self::assertSame(
            $endpoint === 'px' ? [0, []] : [1, ['withheld']],
            [self::kept()[0], array_column(self::kept()[1], 0)],
            'refused by the request'
        );

        self::click(self::PPC);
        self::q('INSERT INTO 202_click_consent_refusals SET click_id = ' . self::CLICK . ', refused_at = ' . time());
        self::send($endpoint);
        self::assertSame([1, ['withheld']], [self::kept()[0], array_column(self::kept()[1], 0)], 'refused on the click before');
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /** The click again, with nothing recorded on it, sent by $ppc (0: by none). */
    private static function click(int $ppc): void
    {
        $db = self::requireScratch();
        self::clearClick();
        (new MysqlClickRepository(new Connection($db)))->recordClick(new ClickRecord(
            clickId: self::CLICK,
            userId: self::USER,
            clickTime: time() - 600,
            affCampaignId: self::CAMPAIGN,
            clickPayout: '5.00',
            recordsCampaignRows: false,
            ppcAccountId: $ppc,
        ));
    }

    /** @return array{0: int, 1: list<array{0: string, 1: string}>} the click's conversion rows, and its queued postbacks' [status, url] */
    private static function kept(): array
    {
        $rows = self::$db->query('SELECT n.status, n.url FROM 202_notification_pending n JOIN 202_conversion_logs c USING (conv_id)'
            . ' WHERE c.click_id = ' . self::CLICK . " AND n.kind = 'reached' ORDER BY n.notification_id")->fetch_all(MYSQLI_NUM);

        return [(int) self::$db->query('SELECT COUNT(*) FROM 202_conversion_logs WHERE click_id = ' . self::CLICK)->fetch_row()[0], $rows];
    }

    private static function send(string $endpoint, string $query = ''): void
    {
        $names = ['pb' => 'acip=' . self::CAMPAIGN . '&subid=' . self::CLICK, 'px' => 'acip=' . self::CAMPAIGN][$endpoint]
            ?? 'subid=' . self::CLICK;
        $env = ['P202_TEST_QUERY' => $names . $query, 'P202_TEST_COOKIES' => json_encode(
            $endpoint === 'px' ? ['tracking202subid' => (string) self::CLICK] : new \stdClass(),
            JSON_THROW_ON_ERROR
        )] + getenv();
        $proc = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_log=', __DIR__ . '/fixtures/postback-endpoint-runner.php', $endpoint],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        self::assertIsResource($proc);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertNotSame(2, proc_close($proc), "the runner could not set up: $err");
        self::assertMatchesRegularExpression('/\ASTATUS 20[02]\n/', $out, "$endpoint: $err");
    }

    private static function clearClick(): void
    {
        $click = self::CLICK;
        foreach (['202_notification_pending', '202_attribution_pending'] as $table) {
            self::q("DELETE FROM $table WHERE conv_id IN (SELECT conv_id FROM 202_conversion_logs WHERE click_id = $click)");
        }
        foreach (['202_conversion_logs', '202_clicks', '202_clicks_spy', '202_clicks_advance', '202_clicks_tracking', '202_clicks_rotator',
            '202_clicks_record', '202_clicks_site', '202_attribution_rollup_dirty_clicks', '202_dataengine', '202_click_latest_visits',
            '202_click_consent_refusals'] as $table) {
            self::q("DELETE FROM $table WHERE click_id = $click");
        }
    }

    private static function cleanUp(): void
    {
        self::clearClick();
        self::q('DELETE FROM 202_ppc_account_pixels WHERE ppc_account_id = ' . self::PPC);
        foreach (['202_ppc_accounts', '202_aff_campaigns', '202_postback_auth', '202_revenue_events', '202_dirty_hours', '202_inbound_log', '202_users'] as $table) {
            self::q("DELETE FROM $table WHERE user_id = " . self::USER);
        }
    }
}
