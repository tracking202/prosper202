<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Support\TrackingCheckLimit;
use PHPUnit\Framework\TestCase;
use Prosper202\AgentGuard\Policy;
use Prosper202\Database\DataSeeder;
use Prosper202\Setup\TestAccount;

/**
 * POST /setup/tracking-check through api/v3/index.php, served by `php -S`
 * with workers over the scratch database: the check's own requests reach the
 * real redirect and postback endpoints, its records reach no answer the
 * operator's account gets and nothing that sends, and the key's scopes and
 * the AI agent limits hold it for every kind of record it writes.
 *
 * Skips without a scratch database or a 202-config.php for the served tree.
 *
 * @group integration
 */
final class TrackingCheckServedIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 6241;
    private const TEST_ACCOUNT = TestAccount::BASE + self::USER;

    /**
     * The documented reads left out of the before-and-after comparison, and
     * why. Every other GET with no path parameter must answer the same after
     * a check.
     */
    private const NOT_COMPARED = [
        '/audit' => 'the log of what was done: a check is, and the first makes the test account\'s link',
        '/audit/verify' => 'counts the same log',
        '/connect' => 'the browser page of the AI connection, not JSON',
        '/system/db-stats' => 'counts every row of the install, whoever owns it',
        '/system/diagnostics' => 'counts every row of the install, and says when it was made',
        '/system/info' => 'counts every row of the install, whoever owns it',
        '/system/partitions' => 'estimates the rows of the install\'s tables, whoever owns them',
        '/maxx/sites' => 'asks the Maxx service',
        '/maxx/experiments' => 'asks the Maxx service',
        '/system/isp-lookup' => 'asks a service outside the install',
        '/setup/tracking-check' => 'answers the last check; the test reads its other parts itself',
    ];

    /** Tables something is sent from. A check adds a row to none. */
    private const OUTGOING = [
        '202_notification_pending', '202_destination_deliveries', '202_ltv_webhook_deliveries', '202_outbox',
    ];

    /** @var resource|null */
    private static $server = null;
    private static string $base = '';
    private static string $log = '';
    private static string $state = '';
    /** @var array<string, string> */
    private static array $keys = [];

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        $root = dirname(__DIR__, 3);
        if (!is_file($root . '/202-config.php')) {
            self::$db = null;

            return;
        }
        self::seed();
        self::$state = sys_get_temp_dir() . '/p202-check-served-' . bin2hex(random_bytes(6));
        mkdir(self::$state, 0700);
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($probe, false);
        $port = (int) substr($name, strrpos($name, ':') + 1);
        fclose($probe);
        self::$log = (string) tempnam(sys_get_temp_dir(), 'p202srv');
        self::$server = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' . self::$log,
                '-S', "127.0.0.1:$port", '-t', $root],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            // Workers: the check calls the server that is answering it.
            array_merge(getenv(), ['PHP_CLI_SERVER_WORKERS' => '4', 'P202_SERVER_STATE_DIR' => self::$state])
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
        if (self::$state !== '') {
            exec('rm -rf ' . escapeshellarg(self::$state));
        }
        if (self::$db !== null) {
            self::cleanUp();
            self::$db->close();
            self::$db = null;
        }
    }

    protected function setUp(): void
    {
        self::requireScratch();
        self::q('DELETE FROM 202_agent_guard WHERE user_id = ' . self::USER);
        self::q('DELETE FROM 202_agent_guard_log WHERE user_id = ' . self::USER);
        self::q('DELETE FROM 202_postback_auth WHERE user_id = ' . self::USER);
        // The account's count of checks this minute.
        exec('find ' . escapeshellarg(self::$state) . ' -path "*rate_limits*" -name "tracking-check*" -delete');
    }

    private static function cleanUp(): void
    {
        foreach (['202_agent_guard', '202_agent_guard_log', '202_api_keys', '202_user_role', '202_users_pref', '202_users',
            '202_setup_checks', '202_postback_auth', '202_saved_postbacks', '202_integration_secrets', '202_integration_secret_events'] as $table) {
            self::q("DELETE FROM $table WHERE user_id = " . self::USER);
        }
        foreach (['202_clicks', '202_conversion_logs', '202_inbound_log', '202_trackers', '202_aff_campaigns', '202_aff_networks'] as $table) {
            self::q("DELETE FROM $table WHERE user_id IN (" . self::USER . ', ' . self::TEST_ACCOUNT . ')');
        }
    }

    private static function seed(): void
    {
        self::cleanUp();
        $seeder = new DataSeeder(self::requireScratch());
        $seeder->seedRoles();
        $seeder->seedPermissions();
        $seeder->seedRolePermissions();
        self::user(self::USER);
        self::q('INSERT INTO 202_users_pref SET user_id = ' . self::USER . ", user_account_currency = 'USD', user_pref_click_id_params = 'aff_sub3'");
        // The Super user's settings, which the install-wide reads need (/system/retention).
        self::q('INSERT IGNORE INTO 202_users_pref SET user_id = 1');
        self::q('INSERT INTO 202_user_role (user_id, role_id) VALUES (' . self::USER . ', 1)');
        $areas = 'setup:write,aff-networks:write,campaigns:write,trackers:write,clicks:write,conversions:write';
        foreach (['plain' => ['reporting script', null], 'ai' => ['AI: Claude', null], 'narrow' => ['narrow', 'setup:write'],
            'areas' => ['areas', $areas], 'reader' => ['reader', 'setup:read'],
            'readers' => ['readers', 'setup:read,ppc-accounts:read,campaigns:read,trackers:read,clicks:read,conversions:read']] as $name => [$label, $scope]) {
            $key = bin2hex(random_bytes(32));
            self::q('INSERT INTO 202_api_keys (user_id, api_key, scope, label, created_at) VALUES (' . self::USER . ', '
                . self::str($key) . ', ' . ($scope === null ? 'NULL' : self::str($scope)) . ', ' . self::str($label) . ', ' . time() . ')');
            self::$keys[$name] = $key;
        }
    }

    /** @return array{0: int, 1: array<string, mixed>, 2: string} */
    private static function request(string $method, string $path, string $key, ?array $body = null): array
    {
        $ch = curl_init(self::$base . '/api/v3' . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*',
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $key]]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, (string) json_encode($body === [] ? new \stdClass() : $body));
        }
        $raw = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $decoded = json_decode($raw, true);

        return [$status, is_array($decoded) ? $decoded : [], $raw];
    }

    private static function rowsIn(string $table, string $where = '1'): int
    {
        return (int) self::$db->query("SELECT COUNT(*) FROM $table WHERE $where")->fetch_row()[0];
    }

    private function serverLog(): string
    {
        return "\nserver log:\n" . (string) @file_get_contents(self::$log);
    }

    /** @return array<string, array{0: int, 1: string}> path => status and answer, for every documented GET with no path parameter */
    private function reads(): array
    {
        $spec = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/openapi.yaml');
        self::assertGreaterThan(100, preg_match_all('#^  (/[^{}:\s]*):\n((?:    .*\n|\n)*)#m', $spec, $paths, PREG_SET_ORDER));
        $answers = [];
        foreach ($paths as [, $path, $block]) {
            if (isset(self::NOT_COMPARED[$path]) || !preg_match('/^    get:/m', $block)) {
                continue;
            }
            [$status, , $raw] = self::request('GET', $path, self::$keys['plain']);
            self::assertLessThan(500, $status, $path . ': ' . $raw . $this->serverLog());
            // The moments a read answers with (its window, "as of") move on their own.
            $answers[$path] = [$status, (string) preg_replace(['/(?<![0-9])1[789][0-9]{8}(?![0-9])/', '/20[0-9]{2}-[0-9]{2}-[0-9]{2}[T ][0-9:]{8}/'], 'T', $raw)];
        }
        self::assertGreaterThan(90, count($answers));

        return $answers;
    }

    /** @return array<string, array{0: string}> */
    public static function modes(): array
    {
        return ['off' => ['off'], 'token' => ['token'], 'signed' => ['signed']];
    }

    /** @dataProvider modes */
    public function testACheckRecordsAClickAndItsConversionAndNoReportShowsThem(string $mode): void
    {
        self::requireScratch();
        self::q('INSERT INTO 202_postback_auth SET user_id = ' . self::USER . ', auth_mode = ' . self::str($mode) . ', updated_at = ' . time());
        // Its first read makes the account's token, which /integrations then tells of.
        self::assertSame(200, self::request('GET', '/conversions/postback-auth', self::$keys['plain'])[0]);
        $reads = $this->reads();
        $outgoing = array_map(self::rowsIn(...), self::OUTGOING);
        $clicks = self::rowsIn('202_clicks', 'user_id = ' . self::USER);

        [$status, $body, $raw] = self::request('POST', '/setup/tracking-check', self::$keys['plain'], []);
        self::assertSame(200, $status, $raw . $this->serverLog());
        $check = $body['data'];
        self::assertSame('passed', $check['status'], $raw . $this->serverLog());
        foreach ($this->reads() as $path => $answer) {
            self::assertSame($reads[$path], $answer, 'a check changed what the account reads at ' . $path);
        }
        self::assertSame(['passed', 'passed', 'passed', 'passed'], array_column($check['steps'], 'status'), $raw);
        self::assertSame('this_server', $check['reached_by']);
        $evidence = $check['evidence'];
        self::assertSame([$mode, false, true, self::TEST_ACCOUNT], [$evidence['postback_auth_mode'], $evidence['signed'], $evidence['test_data'], $evidence['test_account_id']], $raw);
        self::assertSame(1, self::rowsIn('202_conversion_logs', 'conv_id = ' . (int) $evidence['conversion_id'] . ' AND click_id = '
            . (int) $evidence['click_id'] . ' AND user_id = ' . self::TEST_ACCOUNT . ' AND deleted = 0'), $raw);

        self::assertStringNotContainsString('p202 conversion on click', $this->serverLog(), 'a check that passed leaves nothing in the error log');
        self::assertSame($outgoing, array_map(self::rowsIn(...), self::OUTGOING), 'a check queued something to send');
        self::assertSame($clicks, self::rowsIn('202_clicks', 'user_id = ' . self::USER));

        [$status, $body, $raw] = self::request('GET', '/setup/tracking-check', self::$keys['plain']);
        self::assertSame(200, $status, $raw . $this->serverLog());
        self::assertSame($check, $body['data']['last_check']);
        $byId = array_column($body['data']['checks'], null, 'id');
        self::assertSame(['waiting', 'waiting', 'waiting', 'ok'], [
            $byId['click']['status'], $byId['postback']['status'], $byId['conversion']['status'], $byId['test']['status'],
        ], $raw);
    }

    public function testProgressCountsATestConversionAsATestAndNeedsEveryReadScope(): void
    {
        self::requireScratch();
        self::q('INSERT INTO 202_postback_auth SET user_id = ' . self::USER . ", auth_mode = 'off', updated_at = " . time());
        self::q('DELETE FROM 202_conversion_logs WHERE user_id = ' . self::TEST_ACCOUNT);
        self::request('POST', '/setup/tracking-check', self::$keys['plain'], []);
        [, $body, $raw] = self::request('GET', '/setup/progress', self::$keys['readers']);
        self::assertSame(0, $body['data']['done'] ?? null, 'the install\'s own check tries no network\'s URL: ' . $raw);
        [, $body, $raw] = self::request('POST', '/setup/tracking-check', self::$keys['plain'], ['url' => self::$base . '/tracking202/static/gpb.php?subid={s}&txid={t}']);
        self::assertSame('passed', $body['data']['status'] ?? null, $raw . $this->serverLog());
        [$status, $body, $raw] = self::request('GET', '/setup/progress', self::$keys['readers']);
        self::assertSame(200, $status, $raw . $this->serverLog());
        self::assertSame([1, 5, 'traffic_source', false, false], array_map(static fn (string $k): mixed => $body['data'][$k], ['done', 'total', 'next', 'complete', 'activated']), $raw);
        self::assertSame(['conversion', true, 'test'], [$body['data']['steps'][4]['id'], $body['data']['steps'][4]['done'], $body['data']['steps'][4]['from']]);
        self::assertSame('UTC', $body['data']['settings']['timezone']);
        foreach (['reader', 'narrow'] as $key) {
            [$status, $body, $raw] = self::request('GET', '/setup/progress', self::$keys[$key]);
            self::assertSame([403, 'insufficient_scope'], [$status, $body['code'] ?? null], $raw);
        }
        [$status, , $raw] = self::request('GET', '/setup/progress?period=today', self::$keys['plain']);
        self::assertSame(422, $status, $raw);

        self::q("SET SESSION sql_mode = ''");
        self::q('INSERT INTO 202_trackers SET user_id = ' . self::USER . ', tracker_id_public = 4711');
        self::q(self::$strict);
        [, $body, $raw] = self::request('GET', '/setup/progress', self::$keys['plain']);
        self::assertStringContainsString('/tracking202/redirect/dl.php?t202id=4711', (string) $body['data']['steps'][2]['url'], $raw . $this->serverLog());
        self::q('DELETE FROM 202_trackers WHERE user_id = ' . self::USER);
    }

    /** A tracker outlives its campaign, and its redirect still answers. */
    public function testProgressNeverHandsOutTheLinkOfACampaignThatWasRemoved(): void
    {
        self::requireScratch();
        $make = static function (string $path, array $body, string $id): int {
            [$status, $answer, $raw] = self::request('POST', $path, self::$keys['plain'], $body);
            self::assertSame(201, $status, $raw);

            return (int) $answer['data'][$id];
        };
        $category = $make('/aff-networks', ['aff_network_name' => 'Shops'], 'aff_network_id');
        $campaign = static fn (string $name, string $url): int => $make(
            '/campaigns',
            ['aff_network_id' => $category, 'aff_campaign_name' => $name, 'aff_campaign_url' => $url, 'aff_campaign_payout' => 10],
            'aff_campaign_id'
        );
        $link = static function (): array {
            [$status, $body, $raw] = self::request('GET', '/setup/progress', self::$keys['plain']);
            self::assertSame(200, $status, $raw);
            $step = $body['data']['steps'][2];

            return [$step['done'], $step['tracker_id'], $step['url']];
        };

        $old = $campaign('Old shop', 'https://old.example/');
        $oldLink = $make('/trackers', ['aff_campaign_id' => $old], 'tracker_id');
        self::assertSame([true, $oldLink], array_slice($link(), 0, 2));
        [$status, , $raw] = self::request('DELETE', '/campaigns/' . $old, self::$keys['plain']);
        self::assertSame(204, $status, $raw);
        $new = $campaign('New shop', 'https://new.example/');
        self::assertSame([false, null, null], $link());

        $newLink = $make('/trackers', ['aff_campaign_id' => $new], 'tracker_id');
        [$done, $tracker, $url] = $link();
        self::assertSame([true, $newLink], [$done, $tracker]);
        $ch = curl_init(self::$base . '/tracking202/redirect/dl.php?' . (string) parse_url((string) $url, PHP_URL_QUERY));
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*']);
        curl_exec($ch);
        self::assertStringStartsWith('https://new.example/', (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL), $this->serverLog());
        foreach (['202_trackers', '202_aff_campaigns', '202_aff_networks', '202_clicks'] as $table) {
            self::q("DELETE FROM $table WHERE user_id = " . self::USER);
        }
    }

    public function testATestCampaignSomeoneBrokeIsMadeAgain(): void
    {
        self::requireScratch();
        [$status, , $raw] = self::request('POST', '/setup/tracking-check', self::$keys['plain'], []);
        self::assertSame(200, $status, $raw);
        // The link still there, its campaign gone: dl.php has nowhere to send the click.
        self::q('UPDATE 202_trackers SET aff_campaign_id = 0 WHERE user_id = ' . self::TEST_ACCOUNT);
        [$status, $body, $raw] = self::request('POST', '/setup/tracking-check', self::$keys['plain'], []);
        self::assertSame([200, 'passed'], [$status, $body['data']['status'] ?? null], 'a broken fixture is made again: ' . $raw . $this->serverLog());
    }

    /** @return array<string, array{0: string, 1: string, 2: string, 3: ?string, 4: ?float, 5: string}> mode, URL ({root}, {token}), overall, failed step, amount, a word the answer holds */
    public static function pastedUrls(): array
    {
        return [
            'the network\'s postback' => ['token', '{root}gpb.php?amount={payout}&subid={aff_sub}&txid=#tx#&p202_token={token}', 'passed', null, 1.0, 'recorded'],
            'macros with a hash, and no transaction id' => ['off', '{root}gpb.php?amount=#pay#&subid=#s2#', 'passed', null, 1.0, 'converts once'],
            'no amount' => ['off', '{root}gpb.php?amount=&sid=xxC1xx&txid={tx}', 'passed', null, 0.0, 'campaign\'s payout'],
            'a fixed amount' => ['off', '{root}gpb.php?amount=12.50&subid={s}&txid={tx}', 'passed', null, 12.5, 'worth 12.50'],
            'an amount with a currency sign' => ['off', '{root}gpb.php?amount=$25&subid={s}&txid={tx}', 'failed', 'postback', null, 'amount=$25 is not a plain number'],
            'a decimal comma' => ['off', '{root}gpx.php?amount=1,50&subid={s}', 'failed', 'postback', null, 'amount=1,50 is not a plain number'],
            'a currency after the number' => ['off', '{root}upx.php?amount=25USD&subid={s}', 'failed', 'postback', null, 'amount=25USD is not a plain number'],
            'a currency before the macro' => ['off', '{root}gpb.php?amount=USD{payout}&subid={s}', 'failed', 'postback', null, 'arrives as USD1.00'],
            'an ad click id and an empty SubID' => ['token', '{root}gpb.php?amount=25&subid=&gclid={aff_sub3}&txid={tx}&p202_token={token}', 'passed', null, 25.0, 'the ad click id in gclid'],
            'an ad click id and no SubID' => ['off', '{root}gpb.php?amount=25&fbclid={aff_sub3}', 'passed', null, 25.0, 'the ad click id in fbclid'],
            'an ad click id beside our own token' => ['off', '{root}gpb.php?amount=25&subid=[[subid]]&msclkid={aff_sub3}', 'passed', null, 25.0, 'the ad click id in msclkid'],
            'an ad click id in a parameter the account lists' => ['off', '{root}gpb.php?amount=25&subid=&aff_sub3={aff_sub3}', 'passed', null, 25.0, 'your settings list'],
            'an image pixel tag that relies on the cookie' => ['off', '<img height="1" width="1" src="{root}gpx.php?amount=3&amp;subid=" />', 'passed', null, 3.0, 'relies on the cookie'],
            'the universal pixel' => ['token', '{root}upx.php?amount={payout}&subid={aff_sub}&p202_token={token}', 'passed', null, 1.0, 'recorded'],
            'a postback without its token' => ['token', '{root}gpb.php?amount={payout}&subid={aff_sub}', 'failed', 'postback', null, 'HTTP 403'],
            'a wrong token' => ['token', '{root}gpb.php?amount={payout}&subid={aff_sub}&p202_token=wrong', 'failed', 'postback', null, 'HTTP 403'],
            'a pixel without its token answers its image, and records nothing' => ['token', '{root}gpx.php?amount={payout}&subid={aff_sub}', 'failed', 'postback', null, 'token'],
            'an account that takes signatures only' => ['signed', '{root}gpb.php?amount={payout}&subid={aff_sub}&p202_token={token}', 'failed', 'postback', null, 'HTTP 403'],
            'another host' => ['off', 'https://tracker.example.net/tracking202/static/gpb.php?amount=5&subid={s}&event=signup', 'passed', null, 5.0, 'This URL goes to tracker.example.net, and the one in Setup'],
            'our own tokens for the amount and the transaction id' => ['off', '{root}gpb.php?amount=[[payout]]&subid={s}&txid=[[transactionid]]', 'failed', 'conversion', 0.0, 'which your network does not fill'],
            'an old token while none is asked for' => ['off', '{root}gpb.php?amount=5&subid={s}&p202_token=old', 'passed', null, 5.0, 'is not your postback token'],
            'no token while none is asked for' => ['off', '{root}gpb.php?amount=5&subid={s}', 'passed', null, 5.0, 'carries no postback token'],
        ];
    }

    /** @dataProvider pastedUrls */
    public function testAPastedUrlIsFilledAsTheNetworkWouldAndSentToThisInstall(string $mode, string $url, string $status, ?string $step, ?float $amount, string $says): void
    {
        self::requireScratch();
        self::q('INSERT INTO 202_postback_auth SET user_id = ' . self::USER . ', auth_mode = ' . self::str($mode) . ', updated_at = ' . time());
        [, $code] = self::request('GET', '/conversions/postback-code', self::$keys['plain']);
        self::assertSame(1, preg_match('/p202_token=([\w.~-]+)/', (string) json_encode($code, JSON_UNESCAPED_SLASHES), $m));
        $outgoing = array_map(self::rowsIn(...), self::OUTGOING);
        $stored = self::rowsIn('202_setup_checks');
        $url = strtr($url, ['{root}' => 'https://t.example.com/tracking202/static/', '{token}' => $m[1]]);

        [$http, $body, $raw] = self::request('POST', '/setup/tracking-check', self::$keys['plain'], ['url' => $url]);
        self::assertSame(200, $http, $raw . $this->serverLog());
        $check = $body['data'];
        self::assertSame($status, $check['status'], $raw . $this->serverLog());
        if ($step !== null) {
            self::assertSame($step, $check['failed_step'], $raw);
        }
        self::assertStringContainsString($says, $raw);
        self::assertStringNotContainsString($m[1], $raw, 'the answer repeats no credential');
        $evidence = $check['evidence'];
        self::assertSame($amount, $evidence['conversion_amount'] === null ? null : (float) $evidence['conversion_amount'], $raw);
        self::assertSame($amount === null ? 0 : 1, self::rowsIn('202_conversion_logs', 'user_id = ' . self::TEST_ACCOUNT . ' AND deleted = 0 AND click_id = ' . (int) $evidence['click_id']));
        self::assertNotNull($check['url']['received'], $raw);
        self::assertSame($outgoing, array_map(self::rowsIn(...), self::OUTGOING), 'a test queued something to send');
        self::assertSame($stored, self::rowsIn('202_setup_checks'), 'a URL\'s test is not the install\'s check');
    }

    /** A URL naming a saved postback is held to that one's mode and token, whatever the account's setting asks for. */
    public function testAUrlThatNamesASavedPostbackIsHeldToIt(): void
    {
        self::requireScratch();
        self::q('INSERT INTO 202_postback_auth SET user_id = ' . self::USER . ", auth_mode = 'off', updated_at = " . time());
        $made = [];
        foreach (['token', 'off', 'gone', 'gone off'] as $name) {
            [$http, $body, $raw] = self::request('POST', '/conversions/postbacks', self::$keys['plain'], ['name' => $name, 'mode' => str_ends_with($name, 'off') ? 'off' : 'token']);
            self::assertSame(201, $http, $raw . $this->serverLog());
            [, $code] = self::request('GET', '/conversions/postback-code?postback_id=' . $body['data']['postback_id'], self::$keys['plain']);
            self::assertSame(1, preg_match('/p202_postback=([0-9a-f]{24})&p202_token=([\w.~-]+)/', (string) json_encode($code, JSON_UNESCAPED_SLASHES), $m), (string) json_encode($code));
            $made[$name] = ['id' => (int) $body['data']['postback_id'], 'public' => $m[1], 'token' => $m[2]];
        }
        foreach (['gone', 'gone off'] as $name) {
            self::assertSame(204, self::request('DELETE', '/conversions/postbacks/' . $made[$name]['id'], self::$keys['plain'])[0]);
        }
        $other = str_repeat('a', 24);
        foreach ([
            'its own token' => [$made['token']['public'], $made['token']['token'], 'passed', null, 'token', 'token', 'is in the ledger'],
            'its own token, where the account takes signatures only' => [$made['token']['public'], $made['token']['token'], 'passed', null, 'token', 'token', 'is in the ledger'],
            'another postback\'s token' => [$made['token']['public'], $made['off']['token'], 'failed', 'postback', 'token', 'invalid', 'HTTP 403'],
            'no token' => [$made['token']['public'], '', 'failed', 'postback', 'token', 'none', 'HTTP 403'],
            'an old token while it asks for none' => [$made['off']['public'], 'old', 'passed', null, 'off', 'invalid', 'is not this saved postback'],
            'a deleted one' => [$made['gone']['public'], $made['gone']['token'], 'failed', 'postback', 'token', 'invalid', 'was deleted'],
            'a deleted one that asked for no token' => [$made['gone off']['public'], '', 'failed', 'postback', 'off', 'invalid', 'was deleted'],
            'one that is not the account\'s' => [$other, 'old', 'failed', 'postback', null, 'invalid', 'names no saved postback'],
            'a name that is no id' => ['{id}', 'old', 'failed', 'url', null, null, 'is not a saved postback'],
        ] as $case => [$public, $token, $status, $step, $mode, $presented, $says]) {
            self::q("UPDATE 202_postback_auth SET auth_mode = '" . (str_contains($case, 'signatures only') ? 'signed' : 'off') . "' WHERE user_id = " . self::USER);
            exec('find ' . escapeshellarg(self::$state) . ' -path "*rate_limits*" -name "tracking-check*" -delete');
            [$http, $body, $raw] = self::request('POST', '/setup/tracking-check', self::$keys['plain'], ['url' => 'https://t.example.com/tracking202/static/gpb.php?amount={payout}'
                . '&subid={s}&txid={t}&p202_postback=' . $public . ($token === '' ? '' : '&p202_token=' . $token)]);
            self::assertSame(200, $http, $case . ': ' . $raw . $this->serverLog());
            $check = $body['data'];
            self::assertSame([$status, $step, $mode, $presented], [
                $check['status'], $check['failed_step'], $check['evidence']['postback_auth_mode'], $check['evidence']['postback_presented'],
            ], $case . ': ' . $raw . $this->serverLog());
            self::assertStringContainsString($says, $raw, $case);
            self::assertNotContains('p202_postback', $check['url']['not_sent'], $case);
            self::assertTrue($status === 'passed' || !str_contains($raw, 'It works because'), $case . ': ' . $raw);
            self::assertSame($status === 'passed' ? 1.0 : null, $check['evidence']['conversion_amount'] === null ? null : (float) $check['evidence']['conversion_amount'], $case);
        }
    }

    public function testAUrlThatCannotBeTestedIsNamedAndNothingRuns(): void
    {
        self::requireScratch();
        $before = self::rowsIn('202_clicks', 'user_id = ' . self::TEST_ACCOUNT);
        foreach ([
            'http://169.254.169.254/latest/meta-data/', 'file:///etc/passwd', 'https://t.example.com/tracking202/static/../../202-config.php',
            'https://t.example.com/tracking202/static/shopify.php?subid={s}', 'https://t.example.com/tracking202/static/gpb.php?subid={s}&p202_sig=1', '', 5, null,
        ] as $url) {
            [$http, $body, $raw] = self::request('POST', '/setup/tracking-check', self::$keys['plain'], ['url' => $url]);
            self::assertSame(422, $http, json_encode($url) . ': ' . $raw . $this->serverLog());
            self::assertArrayHasKey('url', $body['field_errors'] ?? [], $raw);
        }
        // More often than a check may run: one that records nothing is not counted.
        for ($i = 0; $i <= TrackingCheckLimit::PER_ACCOUNT; $i++) {
            [$http, $body, $raw] = self::request('POST', '/setup/tracking-check', self::$keys['plain'], ['url' => 'https://t.example.com/tracking202/static/gpb.php?subid=&amount=1']);
            self::assertSame(200, $http, $raw . $this->serverLog());
        }
        self::assertSame(['failed', 'url', ['failed', 'skipped', 'skipped', 'skipped', 'skipped']], [
            $body['data']['status'], $body['data']['failed_step'], array_column($body['data']['steps'], 'status'),
        ], $raw);
        // Another path on the host Setup's own URLs name.
        [$http, $body, $raw] = self::request('POST', '/setup/tracking-check', self::$keys['plain'], ['url' => self::$base . '/old/tracking202/static/gpb.php?subid={s}']);
        self::assertSame([200, 'failed', 'url'], [$http, $body['data']['status'] ?? null, $body['data']['failed_step'] ?? null], $raw . $this->serverLog());
        self::assertStringContainsString('this install is at /tracking202/static/gpb.php', $raw);
        self::assertSame($before, self::rowsIn('202_clicks', 'user_id = ' . self::TEST_ACCOUNT));
    }

    public function testTheKeyNeedsEveryKindOfRecordTheCheckWrites(): void
    {
        self::requireScratch();
        $before = self::rowsIn('202_clicks', 'user_id = ' . self::TEST_ACCOUNT);
        foreach (['narrow', 'reader'] as $key) {
            [$status, $body, $raw] = self::request('POST', '/setup/tracking-check', self::$keys[$key], []);
            self::assertSame([403, 'insufficient_scope'], [$status, $body['code'] ?? null], $raw . $this->serverLog());
            [$status, $body, $raw] = self::request('GET', '/setup/tracking-check', self::$keys[$key]);
            self::assertSame([403, 'insufficient_scope'], [$status, $body['code'] ?? null], $raw);
        }
        self::assertSame($before, self::rowsIn('202_clicks', 'user_id = ' . self::TEST_ACCOUNT));
        [$status, , $raw] = self::request('POST', '/setup/tracking-check', self::$keys['areas'], []);
        self::assertSame(200, $status, $raw . $this->serverLog());
    }

    public function testTheAgentLimitsHoldTheCheckForEveryKindOfRecord(): void
    {
        self::requireScratch();
        $policy = Policy::starting('USD');
        $policy['mode'] = 'enforce';
        foreach (['aff-networks', 'campaigns', 'trackers', 'clicks', 'conversions', 'setup'] as $area) {
            $held = $policy;
            $held['tools'][$area . '.write'] = ['kind' => 'other', 'action' => 'deny'];
            [$status, , $raw] = self::request('PUT', '/agent-guard', self::$keys['plain'], ['enabled' => true, 'applies_to' => 'ai_connections', 'policy' => $held]);
            self::assertSame(200, $status, $raw . $this->serverLog());
            $before = self::rowsIn('202_clicks', 'user_id = ' . self::TEST_ACCOUNT);
            [$status, , $raw] = self::request('POST', '/setup/tracking-check', self::$keys['ai'], []);
            self::assertSame(403, $status, "$area denied: $raw" . $this->serverLog());
            self::assertStringContainsString($area . '.write', $raw);
            self::assertSame($before, self::rowsIn('202_clicks', 'user_id = ' . self::TEST_ACCOUNT), "$area denied, and the check ran");
            self::assertSame(0, self::rowsIn('202_agent_guard_log', 'user_id = ' . self::USER . ' AND executed = 1'), "$area denied, and an earlier area reads as executed");
        }
    }

    public function testItCannotBeStagedOrPreviewedAndTakesNoFields(): void
    {
        self::requireScratch();
        $before = self::rowsIn('202_clicks', 'user_id = ' . self::TEST_ACCOUNT);
        foreach (['?staged=1', '?dry_run=1', '?subid=1'] as $query) {
            [$status, , $raw] = self::request('POST', '/setup/tracking-check' . $query, self::$keys['plain'], []);
            self::assertSame(422, $status, $query . ': ' . $raw . $this->serverLog());
        }
        [$status, $body, $raw] = self::request('POST', '/setup/tracking-check', self::$keys['plain'], ['url' => 'http://127.0.0.1/']);
        self::assertSame(422, $status, $raw);
        self::assertStringContainsString('url', $raw);
        self::assertSame($before, self::rowsIn('202_clicks', 'user_id = ' . self::TEST_ACCOUNT));
    }

    public function testACheckWhileAnotherRunsIsRefusedAndNotStored(): void
    {
        self::requireScratch();
        $stored = self::rowsIn('202_setup_checks');
        $before = self::rowsIn('202_clicks', 'user_id = ' . self::TEST_ACCOUNT);
        $held = \Prosper202\Setup\TrackingCheck\CheckTurn::take(new \Prosper202\Database\Connection(self::$db), static function (): array {
            return self::request('POST', '/setup/tracking-check', self::$keys['plain'], []);
        });
        self::assertSame(409, $held[0], $held[2] . $this->serverLog());
        self::assertStringContainsString('one at a time', $held[2]);
        self::assertSame([$stored, $before], [self::rowsIn('202_setup_checks'), self::rowsIn('202_clicks', 'user_id = ' . self::TEST_ACCOUNT)]);
        [$status, , $raw] = self::request('POST', '/setup/tracking-check', self::$keys['plain'], []);
        self::assertSame(200, $status, $raw . $this->serverLog());
    }

    /** The networks hold the token: a check that made another would cut them all off. */
    public function testATokenThatCannotBeReadIsNotReplaced(): void
    {
        self::requireScratch();
        self::q('INSERT INTO 202_postback_auth SET user_id = ' . self::USER . ", auth_mode = 'token', updated_at = " . time());
        self::request('GET', '/conversions/postback-code', self::$keys['plain']);
        self::q("UPDATE 202_postback_auth SET token_sealed = 'v1.unreadable' WHERE user_id = " . self::USER);
        $stored = self::$db->query('SELECT * FROM 202_postback_auth WHERE user_id = ' . self::USER)->fetch_assoc();
        [$status, $body, $raw] = self::request('POST', '/setup/tracking-check', self::$keys['plain'], []);
        self::assertSame([200, 'failed', 'postback'], [$status, $body['data']['status'], $body['data']['failed_step']], $raw . $this->serverLog());
        self::assertStringContainsString('cannot be read', $body['data']['steps'][2]['message']);
        [$status, $body, $raw] = self::request('POST', '/setup/tracking-check', self::$keys['plain'], ['url' => self::$base . '/tracking202/static/gpb.php?subid={s}&p202_token=old']);
        self::assertSame([200, 'failed', 'postback'], [$status, $body['data']['status'], $body['data']['failed_step']], $raw . $this->serverLog());
        self::assertSame($stored, self::$db->query('SELECT * FROM 202_postback_auth WHERE user_id = ' . self::USER)->fetch_assoc());
    }

    public function testTheSeventhCheckInAMinuteIsRefused(): void
    {
        self::requireScratch();
        $statuses = [];
        for ($i = 0; $i < 7; $i++) {
            $statuses[] = self::request('POST', '/setup/tracking-check', self::$keys['plain'], [])[0];
        }
        self::assertSame(429, end($statuses), implode(',', $statuses) . $this->serverLog());
    }
}
