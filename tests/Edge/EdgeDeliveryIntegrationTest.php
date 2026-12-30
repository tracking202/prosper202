<?php

declare(strict_types=1);

namespace Tests\Edge;

use Api\V3\Controllers\InboundLogController;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Prosper202\Click\ClickId;
use Prosper202\Click\ClickRecord;
use Prosper202\Click\MysqlClickRepository;
use Prosper202\Database\Connection;
use Prosper202\Edge\EdgeKeys;
use Prosper202\InboundLog\InboundLog;

/**
 * The conversions an edge accepted from the network and this install did not
 * record: gpb.php, in a process of its own as the web server runs it, answers
 * a postback the edge passes on, and GET /conversions/undelivered says why.
 *
 * Needs a 202-config.php (connect2.php's DB class lives there) and P202_TEST_DB_*.
 *
 * @group integration
 */
final class EdgeDeliveryIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 5601;
    private const OTHER = 5602;
    private const CAMPAIGN = 5611;
    private const CLICK = ClickId::EDGE_FIRST + 560001;

    private static string $key = '';

    public static function setUpBeforeClass(): void
    {
        if (!is_file(dirname(__DIR__, 2) . '/202-config.php')) {
            self::markTestSkipped('No 202-config.php: connect2.php would exit before gpb.php ran.');
        }
        if (!self::connectScratch()) {
            return;
        }
        self::cleanUp();
        foreach ([self::USER, self::OTHER] as $user) {
            self::user($user);
            self::q("INSERT INTO 202_users_pref SET user_id = $user, user_account_currency = 'USD'");
        }
        self::postbackAuthOff(self::USER);
        self::q('INSERT INTO 202_aff_campaigns SET aff_campaign_id = ' . self::CAMPAIGN . ', user_id = ' . self::USER
            . ", aff_network_id = 0, aff_campaign_name = 'Edge offer', aff_campaign_url = 'https://offer.example/?s=[[subid]]',"
            . " aff_campaign_payout = 20, aff_campaign_time = 1, aff_campaign_foreign_payout = 20, payout_mode = 'accumulate'");
        (new MysqlClickRepository(new Connection(self::$db)))->recordClick(new ClickRecord(
            clickId: self::CLICK,
            userId: self::USER,
            clickTime: time() - 600,
            affCampaignId: self::CAMPAIGN,
            clickPayout: '20.00',
            recordsCampaignRows: false,
        ));
        self::$key = (new EdgeKeys(new Connection(self::$db)))->issue(self::USER, time())['key'];
    }

    protected function setUp(): void
    {
        self::requireScratch();
        self::clearConversions();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            (new EdgeKeys(new Connection(self::$db)))->revokeAll(time());
            self::cleanUp();
            self::$db->close();
            self::$db = null;
        }
    }

    private static function clearConversions(): void
    {
        self::q('DELETE FROM 202_attribution_pending WHERE conv_id IN (SELECT conv_id FROM 202_conversion_logs WHERE click_id = ' . self::CLICK . ')');
        self::q('DELETE FROM 202_conversion_logs WHERE click_id = ' . self::CLICK);
        self::q('DELETE FROM 202_inbound_log WHERE user_id IN (0, ' . self::USER . ', ' . self::OTHER . ')');
        self::q('DELETE FROM 202_inbound_log_prune WHERE user_id IN (' . self::USER . ', ' . self::OTHER . ')');
        self::q('DELETE FROM 202_edge_deliveries');
    }

    private static function cleanUp(): void
    {
        self::clearConversions();
        foreach (\Prosper202\Click\ClickRetention::TABLES as $table) {
            self::q("DELETE FROM $table WHERE click_id = " . self::CLICK);
        }
        self::q('DELETE FROM 202_aff_campaigns WHERE aff_campaign_id = ' . self::CAMPAIGN);
        foreach (['202_attribution_rollup_dirty_clicks', '202_postback_auth', '202_notification_pending', '202_users_pref', '202_users'] as $table) {
            self::q("DELETE FROM $table WHERE user_id IN (" . self::USER . ', ' . self::OTHER . ')');
        }
    }

    /**
     * @param array<string, string> $get
     * @param array<string, string> $headers beside the edge's key
     */
    private static function passedOn(array $get, array $headers, ?string $key = null): int
    {
        $env = ['P202_TEST_GET' => (string) json_encode($get), 'HTTP_X_P202_EDGE_KEY' => $key ?? self::$key] + $headers + getenv();
        $proc = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_log=', dirname(__DIR__) . '/StaticEndpoint/fixtures/gpb-runner.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $env
        );
        self::assertIsResource($proc);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        self::assertSame(0, proc_close($proc), $err . $out);
        self::assertStringNotContainsString(EdgeKeys::PREFIX, $err . $out, 'the key is in no answer and no log line');

        return (int) explode("\n", $out, 2)[0];
    }

    private static function one(string $sql): string
    {
        return (string) (self::requireScratch()->query($sql)->fetch_row()[0] ?? '');
    }

    /** @return array<string, string> */
    private static function delivery(string $id, ?int $at = null): array
    {
        return ['HTTP_X_P202_EDGE_DELIVERY' => $id, 'HTTP_X_P202_EDGE_ACCEPTED_AT' => (string) ($at ?? time() - 40)];
    }

    /** @return array<string, string> */
    private static function sale(string $transaction, array $fields = []): array
    {
        return $fields + ['subid' => (string) self::CLICK, 'amount' => '20.00', 'txid' => $transaction];
    }

    /** @return array{data: list<array<string, mixed>>, next_before: int|null, complete: bool} */
    private static function undelivered(int $user = self::USER, bool $admin = false, array $params = []): array
    {
        return (new InboundLogController(self::requireScratch(), $user, $admin))->undelivered($params);
    }

    /** @return list<string> */
    private static function outcomes(): array
    {
        return array_column(self::undelivered()['data'], 'outcome');
    }

    public function testAReversalRefusedAfterTheEdgeAcceptedItIsListedWithItsReasonAndItsRequest(): void
    {
        $at = time() - 90;
        self::passedOn(self::sale('ORD-1'), self::delivery('d-1'));
        self::assertSame([], self::undelivered()['data'], 'a sale that was recorded is not listed');

        self::passedOn(self::sale('ORD-1', ['status' => 'reversed']), self::delivery('d-1r'));
        self::assertSame([], self::undelivered()['data'], 'nor a reversal that was');
        // The network reverses it once more.
        self::passedOn(self::sale('ORD-1', ['status' => 'reversed']), self::delivery('d-2', $at));
        self::passedOn(self::sale('ORD-404', ['status' => 'reversed']), self::delivery('d-3'));

        $listed = self::undelivered();
        self::assertTrue($listed['complete']);
        self::assertSame(['d-3', 'd-2'], array_map(static fn (array $r): string => $r['edge']['delivery_id'], $listed['data']));
        $row = $listed['data'][1];
        self::assertSame($at, $row['edge']['accepted_at']);
        self::assertSame(self::CLICK, $row['click_id']);
        self::assertSame('duplicate', $row['outcome'], $row['reason']);
        self::assertStringContainsString('to reverse', $listed['data'][0]['reason']);
        self::assertStringContainsString('before=' . ($row['inbound_id'] + 1) . '#request-' . $row['inbound_id'], $row['log_page']);
        $log = (new InboundLog(self::requireScratch()))->list(self::USER, false, ['before' => $row['inbound_id'] + 1], 1);
        self::assertSame([$row['inbound_id'], $row['reason']], [$log[0]['inbound_id'], $log[0]['reason']], 'the page it names opens at the request');

        self::assertSame([], self::undelivered(self::OTHER)['data'], 'another account is shown none of it');
    }

    public function testASaleAlreadyOnFileIsListedUnlessItIsTheSameDeliverySentAgain(): void
    {
        self::passedOn(self::sale('ORD-2'), self::delivery('d-4'));
        self::passedOn(self::sale('ORD-2'), self::delivery('d-4'));
        self::assertSame([], self::outcomes(), 'the edge sent it again, and it is recorded');

        self::passedOn(self::sale('ORD-2'), self::delivery('d-5'));
        self::assertSame(['duplicate'], self::outcomes(), 'the network sent the sale a second time');
    }

    public function testADeliveryThatIsRecordedLaterIsNoLongerListed(): void
    {
        $unknown = ['subid' => (string) (self::CLICK + 1)];
        self::passedOn(self::sale('ORD-3', $unknown), self::delivery('d-6'));
        self::assertSame([], self::outcomes(), 'no account could be found, so only an admin sees it');
        self::assertCount(1, self::undelivered(self::OTHER, true)['data']);

        // Its click has come since, and the edge sends it again.
        self::passedOn(self::sale('ORD-3'), self::delivery('d-6'));
        self::assertSame([], self::undelivered(self::OTHER, true)['data']);
        self::assertSame('1', self::one("SELECT settled FROM 202_edge_deliveries WHERE delivery_id = 'd-6'"));
    }

    public function testOneRecordedFromTheLogIsNotListedAgainWhenTheEdgeSendsItOnceMore(): void
    {
        self::q("UPDATE 202_postback_auth SET auth_mode = 'token' WHERE user_id = " . self::USER);
        self::passedOn(self::sale('ORD-5'), self::delivery('d-11'));
        self::postbackAuthOff(self::USER);
        $refused = self::undelivered()['data'];
        self::assertSame(['unauthenticated'], array_column($refused, 'outcome'));

        $done = (new InboundLogController(self::requireScratch(), self::USER, false))->recordNow($refused[0]['inbound_id']);
        self::assertSame('recorded', $done['data']['status'], (string) json_encode($done));
        self::assertSame([], self::outcomes());
        self::passedOn(self::sale('ORD-5'), self::delivery('d-11'));

        self::assertSame('duplicate', self::one('SELECT outcome FROM 202_inbound_log ORDER BY inbound_id DESC LIMIT 1'));
        self::assertSame([], self::outcomes());
    }

    public function testOnlyAWorkingKeyMarksARequestAsTheEdges(): void
    {
        $wrong = EdgeKeys::PREFIX . str_repeat('0', 64);
        self::passedOn(self::sale('ORD-404', ['status' => 'reversed']), self::delivery('d-7'), $wrong);
        self::passedOn(self::sale('ORD-404', ['status' => 'reversed']), self::delivery('d-7'), '');
        self::passedOn(self::sale('ORD-404', ['status' => 'reversed']), self::delivery('not an id'));

        self::assertSame('0', self::one('SELECT COUNT(*) FROM 202_edge_deliveries'));
        self::assertSame('3', self::one('SELECT COUNT(*) FROM 202_inbound_log WHERE user_id = ' . self::USER), 'each is logged as any other');
        $fields = self::one('SELECT GROUP_CONCAT(fields) FROM 202_inbound_log WHERE user_id = ' . self::USER);
        self::assertStringNotContainsString(EdgeKeys::PREFIX, (string) $fields);
    }

    public function testTheNoteGoesWithTheRequestAndAPageIsBounded(): void
    {
        foreach (['d-8', 'd-9', 'd-10'] as $id) {
            self::passedOn(self::sale('ORD-404', ['status' => 'reversed']), self::delivery($id, time() + 9999));
        }
        $first = self::undelivered(params: ['limit' => '2']);
        self::assertCount(2, $first['data']);
        self::assertLessThanOrEqual(time(), $first['data'][0]['edge']['accepted_at'], 'an acceptance is not put in the future');
        $rest = self::undelivered(params: ['limit' => '2', 'before' => (string) $first['next_before']]);
        self::assertSame(['d-8'], array_map(static fn (array $r): string => $r['edge']['delivery_id'], $rest['data']));
        self::assertNull($rest['next_before']);

        self::q('DELETE FROM 202_inbound_log WHERE inbound_id = ' . $rest['data'][0]['inbound_id']);
        (new InboundLog(self::requireScratch()))->prune();
        self::assertSame('2', self::one('SELECT COUNT(*) FROM 202_edge_deliveries'));

        $this->expectException(ValidationException::class);
        self::undelivered(params: ['outcome' => 'refused']);
    }
}
