<?php

declare(strict_types=1);

namespace Tests\StaticEndpoint;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\LatestVisit;
use Prosper202\Database\Connection;
use Prosper202\Goals\GoalDefinition;
use Prosper202\Goals\GoalScope;
use Prosper202\Goals\MysqlGoalRepository;

/**
 * The conversion pixels a visitor's browser loads (px.php, upx.php, gpx.php)
 * read Global Privacy Control as the visitor's refusal, as the click path
 * does: a conversion reported with `Sec-GPC: 1` is stored refused, refuses
 * its click, and so reaches no destination and no traffic source
 * (ConsentWithheld). Through the real files on the scratch database, served
 * by `php -S`, on clicks that never refused, so the request's own header is
 * the only refusal there is. A campaign with goals takes the event branch,
 * which reads the request on its own (WebEvents), and is held to it too.
 *
 * @group integration
 */
final class GlobalPrivacyControlOnPixelsServedIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 6611;
    private const ACCOUNT = 6611;
    private const CAMPAIGN = 6611;
    private const GOAL_CAMPAIGN = 6612;
    private const FIRST_CLICK = 66110001;
    private const LAST_CLICK = 66110020;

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
    }

    private static function cleanUp(): void
    {
        $range = 'BETWEEN ' . self::FIRST_CLICK . ' AND ' . self::LAST_CLICK;
        self::q('DELETE FROM 202_notification_pending WHERE conv_id IN'
            . " (SELECT conv_id FROM 202_conversion_logs WHERE click_id $range)");
        foreach (
            ['202_conversion_logs', '202_clicks', '202_clicks_spy', '202_clicks_tracking', '202_click_latest_visits',
                '202_click_consent_refusals'] as $table
        ) {
            self::q("DELETE FROM $table WHERE click_id $range");
        }
        foreach (['202_goal_events', '202_goal_progress', '202_goal_outcomes'] as $table) {
            self::q("DELETE FROM $table WHERE user_id = " . self::USER);
        }
        self::q('DELETE FROM 202_goal_versions WHERE goal_id IN (SELECT goal_id FROM 202_goals WHERE user_id = ' . self::USER . ')');
        foreach (['202_campaign_goals', '202_goals', '202_ppc_accounts', '202_postback_auth', '202_users_pref'] as $table) {
            self::q("DELETE FROM $table WHERE user_id = " . self::USER);
        }
        self::q('DELETE FROM 202_aff_campaigns WHERE aff_campaign_id IN (' . self::CAMPAIGN . ', ' . self::GOAL_CAMPAIGN . ')');
        self::q('DELETE FROM 202_users WHERE user_id = ' . self::USER);
    }

    private static function seed(): void
    {
        self::cleanUp();
        self::user(self::USER);
        self::q('INSERT INTO 202_users_pref SET user_id = ' . self::USER . ", user_pref_privacy = 'disabled'");
        self::postbackAuthOff(self::USER);
        foreach ([self::CAMPAIGN => 'store', self::GOAL_CAMPAIGN => 'trial'] as $campaign => $name) {
            self::row('202_aff_campaigns', [
                'aff_campaign_id' => $campaign, 'aff_campaign_id_public' => $campaign + 100000,
                'user_id' => self::USER, 'aff_network_id' => 0, 'aff_campaign_name' => $name,
                'aff_campaign_url' => 'https://shop.example/', 'aff_campaign_payout' => 3,
                'aff_campaign_foreign_payout' => 3, 'aff_campaign_time' => time(),
            ]);
        }
        self::row('202_ppc_accounts', [
            'ppc_account_id' => self::ACCOUNT, 'user_id' => self::USER, 'ppc_network_id' => 0,
            'ppc_account_name' => 'search ads', 'ppc_account_time' => time(),
        ]);
        $conn = new Connection(self::$db);
        for ($click = self::FIRST_CLICK; $click <= self::LAST_CLICK; $click++) {
            $campaign = $click >= self::FIRST_CLICK + 10 ? self::GOAL_CAMPAIGN : self::CAMPAIGN;
            $columns = "click_id = $click, user_id = " . self::USER . ", aff_campaign_id = $campaign,"
                . ' ppc_account_id = ' . self::ACCOUNT . ', click_cpc = 0.25, click_payout = 3, click_lead = 0,'
                . ' click_time = ' . (time() - 600);
            self::q("INSERT INTO 202_clicks SET $columns");
            self::q("INSERT INTO 202_clicks_spy SET $columns");
            self::q("INSERT INTO 202_clicks_tracking SET click_id = $click, c1_id = 0, c2_id = 0, c3_id = 0, c4_id = 0");
            LatestVisit::refresh($conn, $click);
        }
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
        $ch = curl_init(self::$base . $path);
        self::assertNotFalse($ch);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_PROXY => '',
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => $headers,
        ]);
        // The pixel sends its GIF before recording the sale. Wait for the
        // test server to close the response before reading the result.
        if (str_contains($path, '/tracking202/static/')) {
            curl_setopt($ch, CURLOPT_IGNORE_CONTENT_LENGTH, true);
        }
        $body = (string) curl_exec($ch);

        return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $body];
    }

    private static function scalar(string $sql): ?string
    {
        $result = self::$db->query($sql);
        self::assertInstanceOf(\mysqli_result::class, $result, (string) self::$db->error);
        $row = $result->fetch_row();

        return $row === null || $row === false ? null : (string) $row[0];
    }

    private function serverLog(): string
    {
        return "\nserver log:\n" . (string) @file_get_contents(self::$log);
    }

    /**
     * Each browser pixel, the request it is loaded with for click $click,
     * and whether the request sends Global Privacy Control.
     *
     * @return iterable<string, array{0: int, 1: string, 2: list<string>, 3: bool}>
     */
    public static function pixels(): iterable
    {
        $gpc = ['Sec-GPC: 1'];
        $c = self::FIRST_CLICK;
        $acip = self::CAMPAIGN + 100000;
        yield 'px with GPC' => [$c, "/tracking202/static/px.php?acip=$acip", ['Cookie: tracking202subid=' . $c, ...$gpc], true];
        yield 'px without' => [$c + 1, "/tracking202/static/px.php?acip=$acip", ['Cookie: tracking202subid=' . ($c + 1)], false];
        yield 'upx with GPC' => [$c + 2, '/tracking202/static/upx.php?subid=' . ($c + 2) . '&amount=3', $gpc, true];
        yield 'upx without' => [$c + 3, '/tracking202/static/upx.php?subid=' . ($c + 3) . '&amount=3', [], false];
        yield 'gpx with GPC' => [$c + 4, '/tracking202/static/gpx.php?subid=' . ($c + 4), $gpc, true];
        yield 'gpx with GPC and a yes on the URL' => [$c + 5, '/tracking202/static/gpx.php?subid=' . ($c + 5) . '&p202_consent=1', $gpc, true];
        yield 'gpx without' => [$c + 6, '/tracking202/static/gpx.php?subid=' . ($c + 6), [], false];
    }

    /**
     * @dataProvider pixels
     * @param list<string> $headers
     */
    public function testABrowserPixelReadsGlobalPrivacyControlAsARefusal(int $click, string $path, array $headers, bool $gpc): void
    {
        [$status, $body] = self::get($path, $headers);
        self::assertSame(200, $status, $body . $this->serverLog());

        $withheld = self::scalar("SELECT consent_withheld FROM 202_conversion_logs WHERE click_id = $click");
        self::assertNotNull($withheld, 'the conversion is recorded either way' . $this->serverLog());
        self::assertSame($gpc ? '1' : '0', $withheld, 'stored as the request read it');
        self::assertSame(
            $gpc ? '1' : '0',
            self::scalar("SELECT COUNT(*) FROM 202_click_consent_refusals WHERE click_id = $click"),
            'the refusal holds the click back'
        );
    }

    /** @return iterable<string, array{0: int, 1: string, 2: list<string>, 3: bool}> */
    public static function eventPixels(): iterable
    {
        $gpc = ['Sec-GPC: 1'];
        $c = self::FIRST_CLICK + 10;
        yield 'gpx event with GPC' => [$c, '/tracking202/static/gpx.php?subid=' . $c . '&event=purchase&event_id=e' . $c, $gpc, true];
        yield 'gpx event without' => [$c + 1, '/tracking202/static/gpx.php?subid=' . ($c + 1) . '&event=purchase&event_id=e' . ($c + 1), [], false];
        yield 'upx event with GPC' => [$c + 2, '/tracking202/static/upx.php?subid=' . ($c + 2) . '&event=purchase&event_id=e' . ($c + 2), $gpc, true];
        $acip = self::GOAL_CAMPAIGN + 100000;
        yield 'px event with GPC' => [$c + 3, "/tracking202/static/px.php?acip=$acip&event=purchase&event_id=e" . ($c + 3), ['Cookie: tracking202subid=' . ($c + 3), ...$gpc], true];
    }

    /**
     * @dataProvider eventPixels
     * @param list<string> $headers
     */
    public function testAnEventOnACampaignWithGoalsReadsItToo(int $click, string $path, array $headers, bool $gpc): void
    {
        [$status, $body] = self::get($path, $headers);
        self::assertSame(200, $status, $body . $this->serverLog());

        $withheld = self::scalar("SELECT consent_withheld FROM 202_goal_events WHERE user_id = " . self::USER
            . " AND subject_id = $click AND name = 'purchase'");
        self::assertNotNull($withheld, 'the event is recorded either way' . $this->serverLog());
        self::assertSame($gpc ? '1' : '0', $withheld, 'stored as the request read it');
        // The goal it reached is a conversion, and that is what a destination is handed.
        self::assertSame($gpc ? '1' : '0', self::scalar("SELECT consent_withheld FROM 202_conversion_logs WHERE click_id = $click"), 'the goal\'s conversion');
        self::assertSame(
            $gpc ? '1' : '0',
            self::scalar("SELECT COUNT(*) FROM 202_click_consent_refusals WHERE click_id = $click"),
            'the refusal holds the click back'
        );
    }
}
