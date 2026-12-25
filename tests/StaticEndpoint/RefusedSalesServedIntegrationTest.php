<?php

declare(strict_types=1);

namespace Tests\StaticEndpoint;

use Api\V3\Controllers\RefusedSalesController;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Prosper202\Conversion\Ledger\ConversionSource;
use Prosper202\Conversion\RefusedSales;
use Prosper202\Click\LatestVisit;
use Prosper202\Database\Connection;
use Prosper202\Goals\GoalDefinition;
use Prosper202\Goals\GoalScope;
use Prosper202\Goals\MysqlGoalRepository;

/**
 * A conversion pixel (gpx.php, upx.php, px.php) loaded by a visitor who
 * refuses tracking and naming no click itself: no click is credited, not the
 * one a cookie names either, and the sale is one more in its campaign's and
 * day's count (Prosper202\Conversion\RefusedSales), which
 * GET /reports/refused-sales answers. Through the real files on the scratch
 * database, served by `php -S`.
 *
 * @group integration
 */
final class RefusedSalesServedIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 6631;
    private const OTHER = 6632;
    private const CAMPAIGN = 6631;
    private const GOAL_CAMPAIGN = 6632;
    private const OTHER_CAMPAIGN = 6633;
    private const PUBLIC = 100000;
    private const CLICK = 66310001;
    private const PAYOUT = 3.0;
    private const REFUSES = ['Sec-GPC: 1'];

    /** @var resource|null */
    private static $server = null;
    private static string $base = '';
    private static string $log = '';

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        $root = dirname(__DIR__, 2);
        if (!is_file($root . '/202-config.php')) {
            self::$db = null;

            return;
        }
        self::seed();
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($probe, false);
        $port = (int) substr($name, strrpos($name, ':') + 1);
        fclose($probe);
        self::$log = (string) tempnam(sys_get_temp_dir(), 'p202srv');
        self::$server = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' . self::$log,
                '-S', "127.0.0.1:$port", '-t', $root],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
        );
        self::$base = "http://127.0.0.1:$port";
        for ($i = 0; $i < 50; $i++) {
            $socket = @fsockopen('127.0.0.1', $port);
            if ($socket !== false) {
                fclose($socket);
                break;
            }
            usleep(100000);
        }
        // What PHP says as it starts (a JIT it cannot use) is no request's.
        file_put_contents(self::$log, '');
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
        if (self::$log !== '') {
            @unlink(self::$log);
        }
        if (self::$db !== null) {
            self::cleanUp();
            self::$db->close();
            self::$db = null;
        }
    }

    protected function setUp(): void
    {
        if (self::$db === null) {
            self::markTestSkipped('No test database or served config (P202_TEST_DB_HOST, 202-config.php).');
        }
        self::forget();
    }

    /** What the requests of one test wrote. */
    private static function forget(): void
    {
        $users = self::USER . ', ' . self::OTHER;
        self::q('DELETE FROM 202_notification_pending WHERE conv_id IN'
            . " (SELECT conv_id FROM 202_conversion_logs WHERE user_id IN ($users))");
        foreach (['202_conversion_logs', '202_refused_sales', '202_inbound_log', '202_goal_events', '202_goal_progress', '202_goal_outcomes'] as $table) {
            self::q("DELETE FROM $table WHERE user_id IN ($users)");
        }
        self::q('DELETE FROM 202_click_consent_refusals WHERE click_id = ' . self::CLICK);
        self::q('UPDATE 202_clicks SET click_lead = 0, click_payout = 3 WHERE click_id = ' . self::CLICK);
    }

    private static function cleanUp(): void
    {
        self::forget();
        $users = self::USER . ', ' . self::OTHER;
        foreach (['202_clicks', '202_clicks_spy', '202_clicks_tracking', '202_click_latest_visits'] as $table) {
            self::q("DELETE FROM $table WHERE click_id = " . self::CLICK);
        }
        self::q("DELETE FROM 202_goal_versions WHERE goal_id IN (SELECT goal_id FROM 202_goals WHERE user_id IN ($users))");
        foreach (['202_campaign_goals', '202_goals', '202_postback_auth', '202_users_pref', '202_aff_campaigns', '202_users'] as $table) {
            self::q("DELETE FROM $table WHERE user_id IN ($users)");
        }
    }

    private static function seed(): void
    {
        self::cleanUp();
        foreach ([self::USER, self::OTHER] as $user) {
            self::user($user);
            // The same-IP fallback on: a refusal must stop that guess too.
            self::q("INSERT INTO 202_users_pref SET user_id = $user, user_pref_privacy = 'disabled',"
                . " user_account_currency = 'USD', user_pref_same_ip_fallback = 1");
            self::postbackAuthOff($user);
        }
        $campaigns = [self::CAMPAIGN => self::USER, self::GOAL_CAMPAIGN => self::USER, self::OTHER_CAMPAIGN => self::OTHER];
        foreach ($campaigns as $campaign => $user) {
            self::row('202_aff_campaigns', [
                'aff_campaign_id' => $campaign, 'aff_campaign_id_public' => $campaign + self::PUBLIC,
                'user_id' => $user, 'aff_network_id' => 0, 'aff_campaign_name' => "Offer $campaign",
                'aff_campaign_url' => 'https://shop.example/', 'aff_campaign_payout' => self::PAYOUT,
                'aff_campaign_foreign_payout' => self::PAYOUT, 'aff_campaign_time' => time(),
            ]);
        }
        $columns = 'click_id = ' . self::CLICK . ', user_id = ' . self::USER . ', aff_campaign_id = ' . self::CAMPAIGN
            . ', ppc_account_id = 0, click_cpc = 0.25, click_payout = 3, click_lead = 0, click_time = ' . (time() - 600);
        self::q("INSERT INTO 202_clicks SET $columns");
        self::q("INSERT INTO 202_clicks_spy SET $columns");
        self::q('INSERT INTO 202_clicks_tracking SET click_id = ' . self::CLICK . ', c1_id = 0, c2_id = 0, c3_id = 0, c4_id = 0');
        $conn = new Connection(self::$db);
        LatestVisit::refresh($conn, self::CLICK);
        $goals = new MysqlGoalRepository($conn);
        $since = time() - 3600;
        $goal = $goals->create(self::USER, GoalScope::CAMPAIGN, self::GOAL_CAMPAIGN, GoalDefinition::parse([
            'name' => 'Purchase', 'trigger' => ['event' => 'purchase'], 'value' => ['type' => 'fixed', 'amount' => '2'],
        ]), $since);
        $goals->attach(self::USER, self::GOAL_CAMPAIGN, $goal, null, true, $since);
    }

    /**
     * @param list<string> $headers
     * @return array{0: int, 1: string} status and body
     */
    private static function get(string $path, array $headers): array
    {
        $ch = curl_init(self::$base . '/tracking202/static/' . $path);
        self::assertNotFalse($ch);
        self::assertTrue(curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_PROXY => '',
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => $headers,
        ]));
        $body = (string) curl_exec($ch);

        return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $body];
    }

    /** @return list<array<string, string|null>> */
    private static function rows(string $sql): array
    {
        $result = self::$db->query($sql);
        self::assertInstanceOf(\mysqli_result::class, $result, (string) self::$db->error);

        return $result->fetch_all(MYSQLI_ASSOC);
    }

    /** @return list<array{0: int, 1: int, 2: int, 3: float}> campaign, sales, without_amount, amount of the account's rows */
    private static function counted(int $user = self::USER): array
    {
        return array_map(
            static fn (array $row): array => [(int) $row['aff_campaign_id'], (int) $row['sales'], (int) $row['without_amount'], (float) $row['amount']],
            self::rows("SELECT * FROM 202_refused_sales WHERE user_id = $user ORDER BY aff_campaign_id, currency")
        );
    }

    private static function conversions(): int
    {
        return (int) self::rows('SELECT COUNT(*) AS n FROM 202_conversion_logs WHERE user_id = ' . self::USER)[0]['n'];
    }

    private static function clickRefusals(): int
    {
        return (int) self::rows('SELECT COUNT(*) AS n FROM 202_click_consent_refusals WHERE click_id = ' . self::CLICK)[0]['n'];
    }

    /** The newest inbound log row the pixel left. */
    private static function logged(string $endpoint): array
    {
        $rows = self::rows("SELECT outcome, reason, user_id, click_id, conversion_id, transaction_id, fields FROM 202_inbound_log WHERE endpoint = '$endpoint' ORDER BY inbound_id DESC LIMIT 1");
        self::assertCount(1, $rows, "the $endpoint request is logged" . self::serverLog());

        return $rows[0];
    }

    private static function serverLog(): string
    {
        return "\nserver log:\n" . (string) @file_get_contents(self::$log);
    }

    /** @return iterable<string, array{0: string, 1: string, 2: float}> endpoint, request, what the sale is worth */
    public static function pixels(): iterable
    {
        yield 'gpx with an amount' => ['gpx', 'gpx.php?cid=' . self::CAMPAIGN . '&amount=12.50&txid=A1', 12.5];
        yield 'gpx without one' => ['gpx', 'gpx.php?cid=' . self::CAMPAIGN, self::PAYOUT];
        yield 'upx with an amount' => ['upx', 'upx.php?cid=' . self::CAMPAIGN . '&amount=12.50&txid=A1', 12.5];
        yield 'upx without one' => ['upx', 'upx.php?cid=' . self::CAMPAIGN, self::PAYOUT];
        yield 'px' => ['px', 'px.php?acip=' . (self::CAMPAIGN + self::PUBLIC), self::PAYOUT];
    }

    /** @dataProvider pixels */
    public function testARefusedVisitorsSaleIsCountedAndCreditedToNoClick(string $endpoint, string $request, float $worth): void
    {
        $refusals = [
            'Global Privacy Control' => [$request, self::REFUSES],
            'with the click\'s cookie' => [$request, ['Cookie: tracking202subid=' . self::CLICK, ...self::REFUSES]],
            'p202_consent=0' => [$request . '&p202_consent=0', []],
            'the opt-out cookie' => [$request, ['Cookie: p202optout=1; tracking202subid=' . self::CLICK]],
        ];
        $sales = 0;
        foreach ($refusals as $how => [$path, $headers]) {
            [$status, $body] = self::get($path, $headers);
            self::assertSame(200, $status, "$how: $body" . self::serverLog());
            $sales++;
            self::assertSame([[self::CAMPAIGN, $sales, 0, $sales * $worth]], self::counted(), $how . self::serverLog());
            self::assertSame(0, self::conversions(), "$how: no click is credited");
            $logged = self::logged($endpoint);
            self::assertSame(['counted', (string) self::USER, null, null], [$logged['outcome'], $logged['user_id'], $logged['click_id'], $logged['conversion_id']], "$how: {$logged['reason']}");
            self::assertNull($logged['transaction_id'], $how);
            self::assertStringNotContainsString('A1', (string) $logged['fields'], "$how: the order number is not kept");
            self::assertStringContainsString((string) self::CAMPAIGN, (string) $logged['fields'], "$how: the campaign is");
            self::assertSame(str_contains(implode($headers), 'tracking202subid') ? 1 : 0, self::clickRefusals(), "$how: a click its cookie names is refused from then on");
            self::q('DELETE FROM 202_click_consent_refusals WHERE click_id = ' . self::CLICK);
        }
        self::assertSame('', trim((string) preg_replace('/^.*(?:Accepted|Closing|\[\d+\]: (?:GET|POST)).*$/m', '', (string) file_get_contents(self::$log))));
    }

    /** @dataProvider pixels */
    public function testAVisitorWhoDidNotRefuseIsCreditedAsBeforeAndNotCounted(string $endpoint, string $request, float $worth): void
    {
        [$status, $body] = self::get($request, ['Cookie: tracking202subid=' . self::CLICK]);
        self::assertSame(200, $status, $body);
        self::assertSame([], self::counted());
        self::assertSame(
            [['click_id' => (string) self::CLICK, 'consent_withheld' => '0']],
            self::rows('SELECT click_id, consent_withheld FROM 202_conversion_logs WHERE user_id = ' . self::USER),
            self::serverLog()
        );
        self::assertSame(
            $endpoint === 'px' || $worth === self::PAYOUT ? self::PAYOUT : $worth,
            (float) self::rows('SELECT click_payout FROM 202_conversion_logs WHERE user_id = ' . self::USER)[0]['click_payout']
        );
    }

    /** A pixel that names the click itself keeps recording there, marked. */
    public function testAPixelThatNamesTheClickRecordsTheSaleOnIt(): void
    {
        foreach (['gpx', 'upx'] as $endpoint) {
            self::forget();
            [$status, $body] = self::get("$endpoint.php?subid=" . self::CLICK . '&cid=' . self::CAMPAIGN . '&amount=9', self::REFUSES);
            self::assertSame(200, $status, $body);
            self::assertSame([], self::counted(), $endpoint);
            self::assertSame(
                [['click_id' => (string) self::CLICK, 'consent_withheld' => '1']],
                self::rows('SELECT click_id, consent_withheld FROM 202_conversion_logs WHERE user_id = ' . self::USER),
                $endpoint . self::serverLog()
            );
        }
    }

    /** @return iterable<string, array{0: string, 1: int, 2: string}> the query, upx's status and the logged outcome */
    public static function notCounted(): iterable
    {
        $campaign = 'cid=' . self::CAMPAIGN;
        yield 'no campaign on an install with several accounts' => ['amount=5', 404, 'no_click'];
        yield 'a campaign nobody has' => ['cid=999999&amount=5', 404, 'no_click'];
        yield 'an amount that does not read' => ["$campaign&amount=12,50", 422, 'invalid_amount'];
        yield 'an amount no conversion can hold' => ["$campaign&amount=1234567", 422, 'amount_out_of_range'];
        yield 'a refund' => ["$campaign&amount=-5", 404, 'no_click'];
        yield 'an event no goal pays for' => ['cid=' . self::GOAL_CAMPAIGN . '&event=signup&event_id=e1', 404, 'no_click'];
    }

    /** @dataProvider notCounted */
    public function testWhatIsNotASaleOfAnAccountIsRefusedByNameAndNotCounted(string $query, int $status, string $outcome): void
    {
        foreach (['gpx', 'upx'] as $endpoint) {
            [$answered, $body] = self::get("$endpoint.php?$query", self::REFUSES);
            self::assertSame($endpoint === 'upx' ? $status : 200, $answered, "$endpoint: $body" . self::serverLog());
            self::assertSame($outcome, self::rows("SELECT outcome FROM 202_inbound_log WHERE endpoint = '$endpoint' ORDER BY inbound_id DESC LIMIT 1")[0]['outcome'], $endpoint);
        }
        self::assertSame([], self::counted());
        self::assertSame([], self::counted(self::OTHER));
    }

    public function testAnEventIsWorthTheGoalItReaches(): void
    {
        self::get('gpx.php?cid=' . self::GOAL_CAMPAIGN . '&event=purchase&event_id=e1&amount=40', self::REFUSES);
        self::assertSame([[self::GOAL_CAMPAIGN, 1, 0, 2.0]], self::counted(), self::serverLog());
        self::assertSame([], self::rows('SELECT * FROM 202_goal_events WHERE user_id = ' . self::USER), 'the event itself is not kept');
    }

    public function testAnAccountThatAsksForATokenCountsNoneWithout(): void
    {
        self::q("UPDATE 202_postback_auth SET auth_mode = 'token', token_required_from = NULL WHERE user_id = " . self::USER);
        try {
            foreach (['gpx.php?cid=' . self::CAMPAIGN, 'upx.php?cid=' . self::CAMPAIGN, 'px.php?acip=' . (self::CAMPAIGN + self::PUBLIC)] as $request) {
                [$status, $body] = self::get($request, self::REFUSES);
                self::assertSame([], self::counted(), "$request answered $status: $body");
                self::assertSame('unauthenticated', self::logged(substr($request, 0, (int) strpos($request, '.')))['outcome'], $request);
            }
        } finally {
            self::postbackAuthOff(self::USER);
        }
    }

    public function testTheReportAnswersTheAccountsOwnCountsByItsDays(): void
    {
        self::q("UPDATE 202_users SET user_timezone = 'Pacific/Auckland' WHERE user_id = " . self::USER);
        foreach (
            [
            [self::USER, '2026-12-22', self::CAMPAIGN, 'USD', 2, 0, 20],
            [self::USER, '2026-12-23', self::CAMPAIGN, 'USD', 1, 0, 7.5],
            [self::USER, '2026-12-23', 0, 'USD', 3, 3, 0],
            [self::USER, '2026-12-23', self::OTHER_CAMPAIGN, 'EUR', 1, 0, 4],
            [self::OTHER, '2026-12-23', self::OTHER_CAMPAIGN, 'USD', 50, 0, 500],
            ] as [$user, $day, $campaign, $currency, $sales, $without, $amount]
        ) {
            self::q("INSERT INTO 202_refused_sales VALUES ($user, '$day', $campaign, '$currency', $sales, $without, $amount)");
        }
        $report = new RefusedSalesController(self::$db, self::USER);

        $all = $report->refusedSales([]);
        self::assertSame([
            ['day' => '2026-12-23', 'aff_campaign_id' => null, 'aff_campaign_name' => null, 'currency' => 'USD', 'sales' => 3, 'without_amount' => 3, 'amount' => 0.0],
            ['day' => '2026-12-23', 'aff_campaign_id' => self::CAMPAIGN, 'aff_campaign_name' => 'Offer ' . self::CAMPAIGN, 'currency' => 'USD', 'sales' => 1, 'without_amount' => 0, 'amount' => 7.5],
            // Another account's campaign has no name here (CLAUDE.md #27).
            ['day' => '2026-12-23', 'aff_campaign_id' => self::OTHER_CAMPAIGN, 'aff_campaign_name' => null, 'currency' => 'EUR', 'sales' => 1, 'without_amount' => 0, 'amount' => 4.0],
            ['day' => '2026-12-22', 'aff_campaign_id' => self::CAMPAIGN, 'aff_campaign_name' => 'Offer ' . self::CAMPAIGN, 'currency' => 'USD', 'sales' => 2, 'without_amount' => 0, 'amount' => 20.0],
        ], $all['data']);
        self::assertSame([
            ['currency' => 'USD', 'sales' => 6, 'without_amount' => 3, 'amount' => 27.5],
            ['currency' => 'EUR', 'sales' => 1, 'without_amount' => 0, 'amount' => 4.0],
        ], $all['totals']);
        self::assertSame(['from_day' => null, 'to_day' => null, 'timezone' => 'Pacific/Auckland'], $all['window']);

        // 12:00 UTC on the 22nd is the 23rd in Auckland.
        $noon = (string) (new \DateTimeImmutable('2026-12-22T12:00:00Z'))->getTimestamp();
        $late = $report->refusedSales(['time_from' => $noon, 'aff_campaign_id' => (string) self::CAMPAIGN]);
        self::assertSame(['2026-12-23'], array_column($late['data'], 'day'));
        self::assertSame([1], array_column($late['totals'], 'sales'));

        $cut = $report->refusedSales(['limit' => '2']);
        self::assertSame([2, true, 6], [count($cut['data']), $cut['truncated'], $cut['totals'][0]['sales']]);
        self::assertFalse($report->refusedSales(['limit' => '4'])['truncated']);

        foreach (['ppc_network_id' => '3', 'limit' => '0', 'time_from' => 'soon', 'aff_campaign_id' => '12abc'] as $name => $value) {
            try {
                $report->refusedSales([$name => $value]);
                self::fail("$name=$value was answered");
            } catch (ValidationException $refused) {
                self::assertArrayHasKey($name, $refused->getFieldErrors());
            }
        }
    }

    /** An install with one account needs no cid on its pixel: such a sale has no campaign to take an amount from. */
    public function testASaleWithNoAmountAndNoCampaignIsCountedAsOne(): void
    {
        $counts = new RefusedSales(new Connection(self::requireScratch()));
        $now = time();
        foreach ([null, '4.50', null] as $amount) {
            $sales = $counts->reported(self::USER, RefusedSales::NO_CAMPAIGN, [], $amount, '', ConversionSource::PIXEL, $now);
            self::assertCount(1, $sales);
            $counts->add(self::USER, RefusedSales::NO_CAMPAIGN, $sales[0]['units'], $sales[0]['currency'], $now);
        }
        self::assertSame(
            [['currency' => 'USD', 'sales' => 3, 'without_amount' => 2, 'amount' => 4.5]],
            $counts->totals(self::USER, '1970-01-01', '9999-12-31', [])
        );
        self::assertSame([], $counts->reported(self::USER, RefusedSales::NO_CAMPAIGN, [], '-1', '', ConversionSource::PIXEL, $now), 'a refund');
    }
}
