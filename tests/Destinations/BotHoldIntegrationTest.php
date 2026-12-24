<?php

declare(strict_types=1);

namespace Tests\Destinations;

use Api\V3\Controllers\DestinationsController;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Prosper202\Attribution\WebhookGuard;
use Prosper202\Attribution\WebhookSender;
use Prosper202\Click\ClickDeletion;
use Prosper202\Click\ClickRetention;
use Prosper202\Click\LatestVisit;
use Prosper202\Click\MysqlClickRepository;
use Prosper202\Conversion\BotHold;
use Prosper202\Conversion\Ledger\ConfirmedBy;
use Prosper202\Conversion\Ledger\MatchMethod;
use Prosper202\Conversion\MysqlConversionRepository;
use Prosper202\Conversion\PostbackAuth\PostbackAuthStore;
use Prosper202\Conversion\PostbackAuth\PostbackSignature;
use Prosper202\Database\Connection;
use Prosper202\Database\InstallId;
use Prosper202\Destinations\DestinationQueue;
use Prosper202\Destinations\DestinationStore;
use Prosper202\Destinations\Ga4Destination;
use Prosper202\Destinations\Ga4RefundJournal;
use Prosper202\Goals\GoalDefinition;
use Prosper202\Goals\GoalScope;
use Prosper202\Goals\MysqlGoalRepository;
use Prosper202\Update\SubidBatch;
use Tests\Support\ScratchDir;

/**
 * A conversion on a click that looks like a bot, from the request to the ad
 * platform: the real gpx.php, upx.php, px.php, gpb.php and pb.php record it
 * (each in a process of its own), and the worker sends it through a stubbed
 * transport or holds it back.
 *
 * @group integration
 */
final class BotHoldIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 990401;
    private const CAMPAIGN = 9904011;
    private const CLICK = 99040100;
    private const HELD = 'withheld: bot check: ';

    private static int $nextClick = self::CLICK;
    private static string $token = '';
    private static string $secret = '';

    /** @var list<array<string, mixed>> events the stubbed platform was sent */
    private array $sent = [];
    /** @var list<string> their names */
    private array $names = [];
    private int $destination = 0;

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        self::cleanUp();
        self::user(self::USER);
        self::q('INSERT INTO 202_users_pref SET user_id = ' . self::USER . ", user_pref_privacy = 'disabled', user_account_currency = 'USD'");
        self::q('INSERT INTO 202_aff_campaigns SET aff_campaign_id = ' . self::CAMPAIGN . ', aff_campaign_id_public = ' . self::CAMPAIGN
            . ', user_id = ' . self::USER . ", aff_network_id = 0, aff_campaign_name = 'bot hold', aff_campaign_url = 'https://shop.example/',"
            . " aff_campaign_payout = 5.00, aff_campaign_foreign_payout = 5.00, aff_campaign_time = 0, payout_mode = 'accumulate'");
        $auth = (new PostbackAuthStore(new Connection(self::$db)))->ensureCredentials(self::USER, time());
        self::$token = (string) $auth->token;
        self::$secret = (string) $auth->secret;
        // Off is the mode an upgraded account is in: a pixel with no token still records.
        self::postbackAuthOff(self::USER);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
        }
    }

    protected function setUp(): void
    {
        self::requireScratch();
        self::q('DELETE FROM 202_destination_deliveries WHERE user_id = ' . self::USER);
        self::q('DELETE FROM 202_destinations WHERE user_id = ' . self::USER);
        $this->sent = $this->names = [];
        $this->destination = (int) $this->store()->create(self::USER, Ga4Destination::TYPE, 'GA4', ['measurement_id' => 'G-ABC123'], ['api_secret' => 'Sx9-secretAPIvalue'], time())['destination_id'];
    }

    private static function cleanUp(): void
    {
        $range = 'click_id BETWEEN ' . self::CLICK . ' AND ' . (self::CLICK + 9999);
        self::q("DELETE FROM 202_attribution_pending WHERE conv_id IN (SELECT conv_id FROM 202_conversion_logs WHERE $range)");
        foreach (['202_clicks', '202_clicks_spy', '202_clicks_tracking', '202_clicks_advance', '202_click_latest_visits', '202_conversion_logs',
            '202_dataengine', '202_clicks_filter_reason', '202_click_consent_refusals', '202_consent_records'] as $table) {
            self::q("DELETE FROM $table WHERE $range");
        }
        foreach (['202_destination_deliveries', '202_destinations', '202_goal_events', '202_goal_outcomes', '202_campaign_goals', '202_goals', '202_aff_campaigns',
            '202_postback_auth', '202_revenue_events', '202_dirty_hours', '202_currency_changes', '202_users_pref', '202_users'] as $table) {
            self::q("DELETE FROM $table WHERE user_id = " . self::USER);
        }
    }

    private function store(): DestinationStore
    {
        $guard = new WebhookGuard(static fn (string $host): array => ['203.0.113.10'], '203.0.113.0/24');
        $transport = function (array $options): array {
            $event = json_decode((string) $options[CURLOPT_POSTFIELDS], true)['events'][0];
            $this->names[] = $event['name'];
            $this->sent[] = $event['params'];

            return ['status' => 204, 'error' => null, 'primary_ip' => '203.0.113.10', 'location' => null, 'body' => ''];
        };

        return new DestinationStore(new Connection(self::$db), [Ga4Destination::TYPE => new Ga4Destination(new WebhookSender($guard, $transport))]);
    }

    private function clickDeletion(): ClickDeletion
    {
        $conn = new Connection(self::$db);

        return new ClickDeletion($conn, new MysqlConversionRepository($conn), new ClickRetention($conn));
    }

    private function work(bool $mayBeEuropean = false): void
    {
        $this->queue($mayBeEuropean)->sendDue(50, 20, time() + 1);
    }

    private function queue(bool $mayBeEuropean): DestinationQueue
    {
        return new DestinationQueue(new Connection(self::$db), $this->store(), static fn (string $ip): bool => $mayBeEuropean);
    }

    /** A click as the click path left it: flags, and why it was filtered when that was recorded. */
    private static function click(int $filtered = 0, int $bot = 0, ?string $reason = null): int
    {
        $click = self::$nextClick++;
        $columns = "click_id = $click, user_id = " . self::USER . ', aff_campaign_id = ' . self::CAMPAIGN . ', landing_page_id = 0, ppc_account_id = 0,'
            . " click_cpc = 0.10, click_payout = 5.00, click_lead = 0, click_filtered = $filtered, click_bot = $bot, click_time = " . (time() - 600);
        self::q("INSERT INTO 202_clicks SET $columns, rotator_id = 0, rule_id = 0");
        self::q("INSERT INTO 202_clicks_spy SET $columns");
        self::q("INSERT INTO 202_clicks_tracking SET click_id = $click, c1_id = 0, c2_id = 0, c3_id = 0, c4_id = 0");
        LatestVisit::refresh(new Connection(self::$db), $click);
        if ($reason !== null) {
            self::q("INSERT INTO 202_clicks_filter_reason SET click_id = $click, filter_reason = '$reason', entry_id = 0");
        }

        return $click;
    }

    /** @param array<string, string> $cookies */
    private static function hit(string $endpoint, string $query, array $cookies = []): void
    {
        $env = getenv();
        $env['P202_TEST_QUERY'] = $query;
        $env['P202_TEST_COOKIES'] = json_encode((object) $cookies, JSON_THROW_ON_ERROR);
        $proc = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_log=', dirname(__DIR__) . '/StaticEndpoint/fixtures/postback-endpoint-runner.php', $endpoint],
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
        self::assertSame(0, proc_close($proc), $out . $err);
        self::assertMatchesRegularExpression('/\ASTATUS 20\d\n/', $out, $err);
    }

    /** @return array<string, string|null> */
    private static function one(string $sql): array
    {
        $result = self::$db->query($sql);
        self::assertInstanceOf(\mysqli_result::class, $result, self::$db->error);
        $row = $result->fetch_assoc();
        self::assertIsArray($row, $sql);

        return $row;
    }

    /** @return array{0: string, 1: string} the delivery's status and reason */
    private function delivery(int $click): array
    {
        $row = self::one('SELECT q.status, q.last_error FROM 202_destination_deliveries q JOIN 202_conversion_logs cl ON cl.conv_id = q.conv_id'
            . " WHERE cl.click_id = $click AND q.destination_id = " . $this->destination);

        return [(string) $row['status'], (string) $row['last_error']];
    }

    private function assertHeld(int $click, string $why = ''): void
    {
        [$status, $error] = $this->delivery($click);
        self::assertSame('withheld', $status, $error);
        self::assertStringStartsWith(self::HELD, $error);
        self::assertLessThan(255, strlen($error), 'the log keeps the whole sentence');
        self::assertStringContainsString($why, $error);
        self::assertSame([], $this->sent, 'nothing went to the platform');
    }

    private function deliveryId(int $click): int
    {
        return (int) self::one('SELECT q.delivery_id FROM 202_destination_deliveries q JOIN 202_conversion_logs cl ON cl.conv_id = q.conv_id'
            . " WHERE cl.click_id = $click")['delivery_id'];
    }

    /** @return iterable<string, array{0: string, 1: int, 2: int, 3: ?string, 4: string}> */
    public static function heldPixels(): iterable
    {
        yield 'the bot detector, global pixel' => ['gpx', 1, 1, null, 'recorded as a bot'];
        yield 'a crawler\'s range, universal pixel' => ['upx', 1, 0, 'crawler_range', 'crawler'];
        yield 'a fraud score, campaign pixel' => ['px', 1, 0, 'fraud_score', 'fraud'];
        yield 'filtered for a reason nothing recorded' => ['gpx', 1, 0, null, 'nothing on record says why'];
    }

    /** @dataProvider heldPixels */
    public function testAPixelOnABotOrFraudClickIsHeldAndItsRevenueStillCounts(string $endpoint, int $filtered, int $bot, ?string $reason, string $why): void
    {
        $click = self::click($filtered, $bot, $reason);
        // The token is in the page the pixel is loaded from, so carrying it proves nothing.
        $query = 'amount=7&txid=T' . $click . '&p202_token=' . self::$token;
        $endpoint === 'px'
            ? self::hit('px', 'acip=' . self::CAMPAIGN . '&' . $query, ['tracking202subid' => (string) $click])
            : self::hit($endpoint, "subid=$click&" . $query);
        $this->work();
        $this->assertHeld($click, $why);
        self::assertSame('none', self::one("SELECT confirmed_by FROM 202_conversion_logs WHERE click_id = $click")['confirmed_by']);

        // The click counts in reports, with its sale; the verdict stays where it was recorded.
        self::assertSame(
            ['click_filtered' => '0', 'click_bot' => (string) $bot, 'click_lead' => '1', 'click_payout' => $endpoint === 'px' ? '5.00000' : '7.00000'],
            self::one("SELECT click_filtered, click_bot, click_lead, click_payout FROM 202_clicks WHERE click_id = $click")
        );
        self::assertSame('0', self::one("SELECT click_filtered FROM 202_clicks_spy WHERE click_id = $click")['click_filtered']);
        if ($bot === 0) {
            self::assertSame($reason ?? 'not_recorded', self::one("SELECT filter_reason FROM 202_clicks_filter_reason WHERE click_id = $click")['filter_reason']);
        }

        // Another check of it finds the same: the flag the conversion cleared was not the verdict.
        self::assertSame(1, (new DestinationQueue(new Connection(self::$db), $this->store()))->resend(self::USER, $this->destination, null, 'withheld', time())['queued'] ?? null);
        $this->work();
        $this->assertHeld($click, $why);
    }

    public function testAPixelOnAClickThatIsNotABotIsSent(): void
    {
        $clicks = [self::click()];
        foreach (['repeat_visit', 'sign_in_address', 'filter_list'] as $reason) {
            $clicks[] = self::click(1, 0, $reason);
        }
        foreach ($clicks as $click) {
            self::hit('gpx', "subid=$click&amount=7&txid=T$click");
        }
        $this->work();
        foreach ($clicks as $click) {
            self::assertSame(['sent', ''], $this->delivery($click));
        }
        self::assertCount(count($clicks), $this->sent);
    }

    public function testAnAuthenticatedPostbackOnABotClickIsSentAndAnUnauthenticatedOneIsNot(): void
    {
        $byToken = self::click(1, 1);
        $signed = self::click(1, 0, 'fraud_score');
        $byPb = self::click(1, 1);
        self::hit('gpb', "subid=$byToken&amount=7&txid=A&p202_token=" . self::$token);
        self::hit('gpb', PostbackSignature::signedQuery('gpb', ['subid' => (string) $signed, 'amount' => '8', 'txid' => 'B'], self::$secret, time()));
        self::hit('pb', 'acip=' . self::CAMPAIGN . "&subid=$byPb&amount=9&txid=C&p202_token=" . self::$token);
        $this->work();
        foreach ([$byToken => 'token', $signed => 'signature', $byPb => 'token'] as $click => $by) {
            self::assertSame(['sent', ''], $this->delivery($click), $by);
            self::assertSame($by, self::one("SELECT confirmed_by FROM 202_conversion_logs WHERE click_id = $click")['confirmed_by']);
        }

        $this->sent = [];
        $none = self::click(1, 1);
        self::hit('gpb', "subid=$none&amount=7&txid=D");
        $wrong = self::click(1, 1);
        self::hit('gpb', "subid=$wrong&amount=7&txid=E&p202_token=" . str_repeat('0', strlen(self::$token)));
        $this->work();
        $this->assertHeld($none, 'no valid token');
        $this->assertHeld($wrong, 'no valid token');
    }

    public function testAnAuthenticatedReportOfTheSameSaleConfirmsIt(): void
    {
        $click = self::click(1, 1);
        self::hit('gpx', "subid=$click&amount=7&txid=O1");
        $this->work();
        $this->assertHeld($click);

        // Another amount is not the sale the pixel reported.
        self::hit('gpb', "subid=$click&amount=2&txid=O1&p202_token=" . self::$token);
        $this->work();
        $this->assertHeld($click);

        self::hit('gpb', "subid=$click&amount=7&txid=O1&p202_token=" . self::$token);
        $this->work();
        self::assertSame(['sent', ''], $this->delivery($click));
        self::assertCount(1, $this->sent);

        // Without an order number: the click's one conversion.
        $this->sent = [];
        $idless = self::click(1, 1);
        self::hit('gpx', "subid=$idless&amount=7");
        $this->work();
        $this->assertHeld($idless);
        self::hit('gpb', "subid=$idless&amount=7&p202_token=" . self::$token);
        $this->work();
        self::assertSame(['sent', ''], $this->delivery($idless));
        self::assertSame('1', self::one("SELECT COUNT(*) AS n FROM 202_conversion_logs WHERE click_id = $idless")['n'], 'confirmed, not recorded twice');

        // A later pixel takes nothing back.
        self::hit('gpx', "subid=$click&amount=7&txid=O1");
        self::assertSame('token', self::one("SELECT confirmed_by FROM 202_conversion_logs WHERE click_id = $click")['confirmed_by']);
    }

    public function testAConfirmationWhileTheWorkerIsHoldingTheSaleBackIsNotLost(): void
    {
        $click = self::click(1, 1);
        self::hit('gpx', "subid=$click&amount=7&txid=W1");
        // Confirmed after the worker's check and before its write.
        self::q('CREATE TRIGGER p202_bot_hold_race BEFORE UPDATE ON 202_destination_deliveries FOR EACH ROW'
            . " UPDATE 202_conversion_logs SET confirmed_by = 'token' WHERE NEW.status = 'withheld' AND conv_id = NEW.conv_id");
        try {
            $this->work();
        } finally {
            self::q('DROP TRIGGER p202_bot_hold_race');
        }
        self::assertSame('pending', $this->delivery($click)[0]);
        $this->work();
        self::assertSame(['sent', ''], $this->delivery($click));
    }

    /** Each hold is lifted by its own act: a yes says nothing of a bot, and a real sale nothing of consent. */
    public function testAPossiblyEuropeanVisitorsSaleOnABotClickNeedsBothTheirYesAndConfirmation(): void
    {
        foreach (['yes first', 'confirmed first'] as $n => $order) {
            $this->sent = [];
            $click = self::click(1, 1);
            self::hit('gpx', "subid=$click&amount=7&txid=B$n");
            $this->work(true);
            $this->assertHeld($click);
            $yes = function () use ($click): int {
                self::q("INSERT INTO 202_consent_records SET user_id = " . self::USER . ", click_id = $click, landing_page_id = 1,"
                    . " choice = 'granted', source = 'page', created_at = " . time());

                return $this->queue(true)->releaseHeldForYes(self::USER, $click, time());
            };
            $real = fn (): bool => BotHold::callReal(new Connection(self::$db), self::USER, $this->destination, $this->deliveryId($click), time());
            if ($order === 'yes first') {
                self::assertSame(0, $yes(), 'a yes does not release what the bot check holds');
                $this->work(true);
                $this->assertHeld($click);
                self::assertTrue($real());
            } else {
                self::assertTrue($real());
                $this->work(true);
                self::assertSame(['withheld', DestinationQueue::NO_RECORDED_YES], $this->delivery($click));
                self::assertSame([], $this->sent, $order);
                self::assertSame(1, $yes());
            }
            $this->work(true);
            self::assertSame(['sent', ''], $this->delivery($click), $order);
            self::assertCount(1, $this->sent, $order);
        }
    }

    public function testTheOperatorSendsAHeldOne(): void
    {
        $click = self::click(1, 1);
        self::hit('gpx', "subid=$click&amount=7&txid=R1");
        $this->work();
        $this->assertHeld($click);
        $id = $this->deliveryId($click);
        $controller = new DestinationsController(self::$db, self::USER);

        foreach ([['status' => 'withheld', 'real_sale' => true], ['delivery_id' => $id, 'real_sale' => 'true']] as $body) {
            try {
                $controller->resend($this->destination, $body);
                self::fail('accepted ' . json_encode($body));
            } catch (ValidationException $e) {
                self::assertArrayHasKey('real_sale', $e->getFieldErrors());
            }
        }
        // Without it the delivery is checked again, and held again.
        self::assertSame(1, $controller->resend($this->destination, ['delivery_id' => $id])['data']['queued']);
        $this->work();
        $this->assertHeld($click);

        self::assertSame(1, $controller->resend($this->destination, ['delivery_id' => $id, 'real_sale' => true])['data']['queued']);
        $this->work();
        self::assertSame(['sent', ''], $this->delivery($click));
        self::assertCount(1, $this->sent);
        self::assertSame('operator', self::one("SELECT confirmed_by FROM 202_conversion_logs WHERE click_id = $click")['confirmed_by']);

        // It is sent now, so there is nothing to say real_sale of.
        $this->expectException(ValidationException::class);
        $controller->resend($this->destination, ['delivery_id' => $id, 'real_sale' => true]);
    }

    public function testAHeldSalesRefundWaitsForTheSaleAndGoesAfterIt(): void
    {
        // GA4's refund journal, on a volume of this test's own.
        InstallId::ensure(self::$db);
        $volume = sys_get_temp_dir() . '/p202-bot-hold-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($volume . '/ga4-refunds', 0700, true));
        $before = getenv('P202_SERVER_STATE_DIR');
        putenv('P202_SERVER_STATE_DIR=' . $volume);
        try {
            (new Ga4RefundJournal(new Connection(self::$db)))->initialize();
            $click = self::click(1, 1);
            self::hit('gpx', "subid=$click&amount=7&txid=RF1");
            $this->work();
            $this->assertHeld($click);
            $id = $this->deliveryId($click);
            // The refund's own row, by whoever may send one.
            (new MysqlConversionRepository(new Connection(self::$db)))->record(self::USER, ['click_id' => $click, 'payout' => '-2.00', 'transaction_id' => 'RF1',
                'reversal' => true, 'source' => 'api', 'confirmed_by' => ConfirmedBy::ACCOUNT], MatchMethod::CLICK_ID);
            $this->work();
            self::assertSame([], $this->names, 'no refund of a sale the platform was never told of');
            self::assertSame('none', self::one("SELECT confirmed_by FROM 202_conversion_logs WHERE click_id = $click AND reverses_conv_id IS NULL")['confirmed_by'],
                'a refund does not confirm its sale');

            (new DestinationsController(self::$db, self::USER))->resend($this->destination, ['delivery_id' => $id, 'real_sale' => true]);
            $this->work();
            $this->work();
            self::assertSame(['purchase', 'refund'], $this->names);
            self::assertSame([7.0, 2.0], array_map(static fn (array $p): float => (float) $p['value'], $this->sent));
        } finally {
            putenv($before === false ? 'P202_SERVER_STATE_DIR' : 'P202_SERVER_STATE_DIR=' . $before);
            ScratchDir::remove($volume);
        }
    }

    public function testADeletedClicksHeldSaleIsNeverSent(): void
    {
        $click = self::click(1, 1);
        self::hit('gpx', "subid=$click&amount=7&txid=DC1");
        $this->work();
        $this->assertHeld($click);
        $id = $this->deliveryId($click);
        self::assertSame(1, $this->clickDeletion()->delete(self::USER, [$click])['clicks_deleted']);

        $controller = new DestinationsController(self::$db, self::USER);
        try {
            $controller->resend($this->destination, ['delivery_id' => $id, 'real_sale' => true]);
            self::fail('a deleted click\'s sale was called real');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('real_sale', $e->getFieldErrors());
        }
        $controller->resend($this->destination, ['delivery_id' => $id]);
        $this->work();
        self::assertSame('cancelled', self::one("SELECT status FROM 202_destination_deliveries WHERE delivery_id = $id")['status']);
        self::assertSame([], $this->sent);
    }

    public function testAnUploadedSaleOnABotClickIsSentAndNotFraudSendsAHeldOne(): void
    {
        $uploaded = self::click(1, 1);
        $unread = self::click(1);
        (new SubidBatch(new Connection(self::$db)))->mark(self::USER, ["$uploaded, 7", "$unread, 7"], null, new \DateTimeZone('UTC'));
        $this->work();
        foreach ([$uploaded, $unread] as $click) {
            self::assertSame(['sent', ''], $this->delivery($click));
        }
        self::assertSame('not_recorded', self::one("SELECT filter_reason FROM 202_clicks_filter_reason WHERE click_id = $unread")['filter_reason']);

        // An uploaded line for a sale a pixel reported confirms that one.
        $this->sent = [];
        $piped = self::click(1, 1);
        self::hit('gpx', "subid=$piped&amount=7");
        $this->work();
        $this->assertHeld($piped);
        (new SubidBatch(new Connection(self::$db)))->mark(self::USER, ["$piped"], null, new \DateTimeZone('UTC'));
        $this->work();
        self::assertSame(['sent', ''], $this->delivery($piped));

        $this->sent = [];
        $fraud = self::click(1, 0, 'fraud_score');
        self::hit('gpx', "subid=$fraud&amount=7&txid=F1");
        $this->work();
        $this->assertHeld($fraud);
        self::assertTrue((new MysqlClickRepository(new Connection(self::$db)))->unfilterFraud(self::USER, $fraud));
        $this->work();
        self::assertSame(['sent', ''], $this->delivery($fraud));
    }

    /** A goal's conversion carries what its event's request proved, and an authenticated repeat of the event confirms it. */
    public function testAGoalReachedByAPixelOnABotClickIsHeld(): void
    {
        $goals = new MysqlGoalRepository(new Connection(self::$db));
        $goal = $goals->create(self::USER, GoalScope::CAMPAIGN, self::CAMPAIGN, GoalDefinition::parse(
            ['name' => 'Sign up', 'trigger' => ['event' => 'signup'], 'value' => ['type' => 'fixed', 'amount' => '1.5']]
        ), time() - 3600);
        $goals->attach(self::USER, self::CAMPAIGN, $goal, null, true, time() - 3600);
        $click = self::click(1, 1);
        self::hit('upx', "subid=$click&event=signup&event_id=E1");
        $this->work();
        $this->assertHeld($click);
        self::assertSame('none', self::one('SELECT confirmed_by FROM 202_goal_events WHERE user_id = ' . self::USER)['confirmed_by']);

        self::hit('gpb', "subid=$click&event=signup&event_id=E1&p202_token=" . self::$token);
        self::assertSame('token', self::one('SELECT confirmed_by FROM 202_goal_events WHERE user_id = ' . self::USER)['confirmed_by']);
        $this->work();
        self::assertSame(['sent', ''], $this->delivery($click));
    }
}
