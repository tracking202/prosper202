<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\DataSeeder;
use Tests\Support\ScratchDir;

/**
 * The agents' kill switch from end to end, as an account that never saved
 * any limits meets it: `php -S` over the scratch database, the install
 * pointed at the stand-in Advertiser API, and the cron job's part run in a
 * process of its own. An assistant's change that spends waits for a person,
 * what it did change is paused when the switch goes on (by hand, or because
 * the figures tripped it), and what the platform did not answer for is
 * paused by the cron job.
 *
 * @group integration
 */
final class AgentKillSwitchServedIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 3973;
    private const AD_KEY = 'sk-ads-live-kill-switch-served-01';

    /** @var resource|null */
    private static $server = null;
    /** @var resource|null */
    private static $openAi = null;
    private static string $base = '';
    private static string $openAiOrigin = '';
    private static string $tls = '';
    private static string $state = '';
    private static string $log = '';
    /** @var array<string, string> 'ai': made by connecting an assistant; 'plain': the owner's own, which the limits do not hold */
    private static array $keys = [];
    private static ?string $stored = null;
    private static int $connection = 0;
    /** @var array<string, string> what the server and the cron job run with */
    private static array $env = [];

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
        require_once $root . '/202-config/version.php';
        $version = self::$db->query('SELECT version FROM 202_version');
        self::assertInstanceOf(\mysqli_result::class, $version, self::$db->error);
        $row = $version->fetch_row();
        self::$stored = is_array($row) ? (string) $row[0] : null;
        if (self::$stored === null) {
            self::q('INSERT INTO 202_version (version) VALUES (' . self::str(PROSPER202_VERSION) . ')');
        }
        self::seed();

        $unique = getmypid() . '-' . bin2hex(random_bytes(3));
        self::$tls = sys_get_temp_dir() . '/p202-fake-openai-kill-' . $unique;
        $command = ['python3', dirname(__DIR__, 2) . '/fixtures/openai-ads/fake_openai_ads.py', '--port', '0',
            '--tls-dir', self::$tls, '--api-key', self::AD_KEY];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process) || preg_match('/^READY (\d+)/', (string) fgets($pipes[1]), $m) !== 1) {
            return;
        }
        self::$openAi = $process;
        self::$openAiOrigin = 'https://127.0.0.1:' . $m[1];

        self::$state = sys_get_temp_dir() . '/p202-kill-state-' . $unique;
        mkdir(self::$state, 0700);
        self::$log = (string) tempnam(sys_get_temp_dir(), 'p202srv');
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($probe, false);
        $port = (int) substr($name, strrpos($name, ':') + 1);
        fclose($probe);
        self::$env = [
            'P202_OPENAI_ADS_ENDPOINT' => self::$openAiOrigin,
            'P202_OPENAI_ADS_CA_FILE' => self::$tls . '/cert.pem',
            'P202_SERVER_STATE_DIR' => self::$state,
        ] + getenv();
        $server = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' . self::$log,
                '-S', "127.0.0.1:$port", '-t', $root],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            // Workers: the switch goes on while another request is answered.
            ['PHP_CLI_SERVER_WORKERS' => '4'] + self::$env + getenv()
        );
        self::assertIsResource($server);
        self::$server = $server;
        for ($i = 0; $i < 50; $i++) {
            $socket = @fsockopen('127.0.0.1', $port);
            if ($socket !== false) {
                fclose($socket);
                break;
            }
            usleep(100000);
        }
        self::$base = "http://127.0.0.1:$port";
        [$status, $body] = self::call('plain', 'POST', '/ad-connections', ['api_key' => self::AD_KEY]);
        self::assertSame(201, $status, (string) json_encode($body) . "\n" . (string) @file_get_contents(self::$log));
        self::$connection = (int) $body['data']['connection_id'];
    }

    public static function tearDownAfterClass(): void
    {
        foreach ([self::$server, self::$openAi] as $process) {
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
        }
        self::$server = self::$openAi = null;
        // Only the directories setUpBeforeClass made: one that stopped before
        // making them left '' here, and '/{,.}[!.]*' unlinked the /bin, /lib,
        // /sbin and /.dockerenv of a container this ran in as root.
        if (self::$tls !== '' && str_starts_with(self::$tls, sys_get_temp_dir() . '/p202-')) {
            foreach (['cert.pem', 'key.pem'] as $file) {
                @unlink(self::$tls . '/' . $file);
            }
            @rmdir(self::$tls);
        }
        ScratchDir::remove(self::$state);
        @unlink(self::$log);
        if (self::$db !== null) {
            self::q(self::$stored !== null
                ? 'UPDATE 202_version SET version = ' . self::str(self::$stored)
                : 'DELETE FROM 202_version');
            self::cleanUp();
            self::$db->close();
            self::$db = null;
        }
    }

    protected function setUp(): void
    {
        self::requireScratch();
        if (self::$openAi === null) {
            self::markTestSkipped('The fake Advertiser API did not start (python3 and openssl are needed).');
        }
        self::control('reset');
        foreach (['202_agent_guard', '202_agent_guard_log', '202_agent_guard_pauses', '202_spend_ledger', '202_conversion_logs'] as $table) {
            self::q("DELETE FROM $table WHERE user_id = " . self::USER);
        }
    }

    private static function cleanUp(): void
    {
        foreach (
            ['202_agent_guard', '202_agent_guard_log', '202_agent_guard_pauses', '202_spend_ledger', '202_conversion_logs',
            '202_ad_connections', '202_api_keys', '202_user_role', '202_users_pref', '202_users'] as $table
        ) {
            self::q("DELETE FROM $table WHERE user_id = " . self::USER);
        }
    }

    private static function seed(): void
    {
        self::cleanUp();
        self::user(self::USER);
        self::q('INSERT INTO 202_users_pref SET user_id = ' . self::USER . ", user_account_currency = 'USD'");
        $seeder = new DataSeeder(self::requireScratch());
        $seeder->seedRoles();
        $seeder->seedPermissions();
        $seeder->seedRolePermissions();
        self::q('INSERT INTO 202_user_role (user_id, role_id) VALUES (' . self::USER . ', 1)');
        foreach (['ai' => 'AI: Claude', 'plain' => 'the owner'] as $name => $label) {
            self::$keys[$name] = bin2hex(random_bytes(32));
            self::q('INSERT INTO 202_api_keys (user_id, api_key, created_at, scope, label) VALUES (' . self::USER . ', '
                . self::str(self::$keys[$name]) . ', ' . time() . ", '*', " . self::str($label) . ')');
        }
    }

    /** @return array<string, mixed> */
    private static function control(string $what, string $method = 'POST', array $body = []): array
    {
        $context = stream_context_create([
            'http' => ['method' => $method, 'header' => 'Content-Type: application/json', 'content' => $method === 'POST' ? (string) json_encode((object) $body) : ''],
            'ssl' => ['cafile' => self::$tls . '/cert.pem', 'verify_peer' => true],
        ]);
        $answer = file_get_contents(self::$openAiOrigin . '/control/' . $what, false, $context);
        self::assertNotFalse($answer);

        return (array) json_decode((string) $answer, true);
    }

    /**
     * @param array<string, mixed>|null $body
     * @return array{0: int, 1: array<string, mixed>, 2: string}
     */
    private static function call(string $access, string $method, string $path, ?array $body = null): array
    {
        $ch = self::request($access, $method, $path, $body);

        return self::answered($ch, (string) curl_exec($ch));
    }

    /**
     * The owner's POST to $path, and what $meanwhile does while the platform
     * keeps it waiting: what both answered.
     *
     * @param callable(): mixed $meanwhile
     * @return array{0: array{0: int, 1: array<string, mixed>, 2: string}, 1: mixed}
     */
    private static function during(string $path, string $atThePlatform, callable $meanwhile): array
    {
        self::control('slow', 'POST', ['path' => $atThePlatform, 'seconds' => 2]);
        $ch = self::request('plain', 'POST', $path, []);
        $multi = curl_multi_init();
        curl_multi_add_handle($multi, $ch);
        $running = 1;
        for ($until = microtime(true) + 10, $waiting = 0; $waiting === 0 && $running > 0 && microtime(true) < $until; usleep(20000)) {
            curl_multi_exec($multi, $running);
            $waiting = self::control('requests', 'GET')['waiting'];
        }
        self::assertSame([1, 1], [$waiting, $running], 'the write did not get to the platform');
        $did = $meanwhile();
        while ($running > 0) {
            self::assertSame(CURLM_OK, curl_multi_exec($multi, $running));
            curl_multi_select($multi, 0.1);
        }
        $raw = (string) curl_multi_getcontent($ch);
        curl_multi_remove_handle($multi, $ch);
        curl_multi_close($multi);

        return [self::answered($ch, $raw), $did];
    }

    /** @param array<string, mixed>|null $body */
    private static function request(string $access, string $method, string $path, ?array $body): \CurlHandle
    {
        $ch = curl_init(self::$base . '/api/v3' . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . self::$keys[$access], 'Content-Type: application/json']]
            + ($body !== null ? [CURLOPT_POSTFIELDS => (string) json_encode((object) $body)] : []));

        return $ch;
    }

    /** @return array{0: int, 1: array<string, mixed>, 2: string} */
    private static function answered(\CurlHandle $ch, string $raw): array
    {
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $decoded = json_decode($raw, true);
        self::assertIsArray($decoded, $raw . "\nserver log:\n" . (string) @file_get_contents(self::$log));

        return [$status, $decoded, $raw];
    }

    /** @return list<array<string, mixed>> */
    private static function sentToOpenAi(): array
    {
        return array_values(array_filter((array) self::control('requests', 'GET')['requests'], static fn (mixed $r): bool => is_array($r)));
    }

    /** @return array<string, string> the campaigns' statuses at the platform */
    private static function atThePlatform(): array
    {
        [$status, $body, $raw] = self::call('plain', 'GET', '/ad-connections/' . self::$connection . '/campaigns');
        self::assertSame(200, $status, $raw);

        return array_column($body['data'], 'status', 'id');
    }

    /** @return list<string> "METHOD path" of every write sent to the platform */
    private static function writesSent(): array
    {
        return array_values(array_map(
            static fn (array $r): string => $r['method'] . ' ' . $r['path'],
            array_filter(self::sentToOpenAi(), static fn (array $r): bool => $r['method'] !== 'GET')
        ));
    }

    /** What the cron job's minute does (FinishAgentPauses()), in a process of its own; the job itself writes its lock beside the code. */
    private static function theCronJobsMinute(): string
    {
        $root = dirname(__DIR__, 3);
        $process = proc_open(
            [PHP_BINARY, '-d', 'log_errors=1', '-d', 'error_log=' . self::$log, '-r',
                'require $argv[1] . "/202-config/connect.php"; \Api\V3\Support\AgentPauses::runDue(DB::getInstance()->getConnection()); echo "ran";', $root],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            $root,
            self::$env + getenv()
        );
        self::assertIsResource($process);
        $out = (string) stream_get_contents($pipes[1]);
        proc_close($process);
        self::assertSame('ran', $out);

        return "server log:\n" . (string) @file_get_contents(self::$log);
    }

    public function testTheCronJobRunsItEveryMinute(): void
    {
        $body = static function (string $function): string {
            $code = (string) file_get_contents(dirname(__DIR__, 3) . '/202-cronjobs/index.php');
            $code = implode('', array_map(
                static fn (array|string $t): string => is_array($t) ? (in_array($t[0], [T_COMMENT, T_DOC_COMMENT, T_WHITESPACE], true) ? ' ' : $t[1]) : $t,
                token_get_all($code)
            ));
            self::assertSame(1, preg_match('/function ' . $function . '\(\)[^{]*(\{(?:[^{}]++|(?1))*\})/', $code, $m), $function);

            return $m[1];
        };
        self::assertSame(1, substr_count($body('RunSecondsCronjob'), ' FinishAgentPauses();'));
        self::assertSame(1, substr_count($body('FinishAgentPauses'), '\Api\V3\Support\AgentPauses::runDue(getDatabaseConnection());'));
    }

    public function testAnAssistantsSpendWaitsForAPersonAndTheSwitchPausesWhatItChanged(): void
    {
        $campaigns = '/ad-connections/' . self::$connection . '/campaigns/';
        self::assertSame(['cmpn_101' => 'active', 'cmpn_102' => 'paused'], self::atThePlatform());

        // Nothing was ever saved: turning a campaign on waits for a person, and is not sent.
        [$status, $body, $raw] = self::call('ai', 'POST', $campaigns . 'cmpn_102/activate', []);
        self::assertSame([403, 'guard_ask', 'new_spend'], [$status, $body['code'] ?? null, $body['details']['reasons'][0]['code'] ?? null], $raw);
        self::assertSame([], self::writesSent());
        [$status, $body, $raw] = self::call('ai', 'POST', $campaigns . 'cmpn_102/activate?staged=1', []);
        self::assertSame(202, $status, $raw);
        self::assertArrayNotHasKey('agent', $body['data'], $raw);
        [$status, $body, $raw] = self::call('plain', 'POST', '/staged-changes/' . rawurlencode((string) $body['data']['change_id']) . '/apply', []);
        self::assertSame(200, $status, $raw);
        self::assertSame(['cmpn_101' => 'active', 'cmpn_102' => 'active'], self::atThePlatform(), 'the person said yes');

        // What spends nothing more runs.
        [$status, , $raw] = self::call('ai', 'POST', $campaigns . 'cmpn_101/template', ['template' => 'a={ad_id}']);
        self::assertSame(200, $status, $raw);
        [$status, $body, $raw] = self::call('plain', 'GET', '/agent-guard/log');
        self::assertSame([['approved', true], ['staged', false], ['direct', false]], array_map(static fn (array $e): array => [$e['source'], $e['executed']], array_slice(array_values(array_filter(
            $body['data'],
            static fn (array $e): bool => $e['tool'] === 'ad_campaign_activate'
        )), 0, 3)), $raw);

        // The agent itself cannot touch the switch.
        [$status, , $raw] = self::call('ai', 'POST', '/agent-guard/kill', []);
        self::assertSame(403, $status, $raw);

        // The platform is down as the switch goes on.
        self::control('answer', 'POST', ['status' => 503, 'body' => '{"error":{"message":"down"}}']);
        [$status, $body, $raw] = self::call('plain', 'POST', '/agent-guard/kill', []);
        self::assertSame([200, true, true, 2], [$status, $body['data']['killed'], $body['data']['pauses']['listed'], $body['data']['pauses']['counts']['pending']], $raw);
        self::control('answer', 'POST', ['status' => 200, 'body' => '', 'path' => '/none']);
        [$status, $body, $raw] = self::call('ai', 'POST', $campaigns . 'cmpn_101/template', ['template' => 'b={ad_id}']);
        self::assertSame([403, 'guard_denied', 'kill_manual'], [$status, $body['code'] ?? null, $body['details']['reasons'][0]['code'] ?? null], $raw);

        self::theCronJobsMinute();
        self::assertSame(['cmpn_101' => 'active', 'cmpn_102' => 'active'], self::atThePlatform(), 'a minute has not passed');
        self::q('UPDATE 202_agent_guard_pauses SET next_try_at = ' . time() . ' WHERE user_id = ' . self::USER);
        $said = self::theCronJobsMinute();
        self::assertSame(['cmpn_101' => 'paused', 'cmpn_102' => 'paused'], self::atThePlatform(), $said);
        [, $body, $raw] = self::call('plain', 'GET', '/agent-guard');
        self::assertSame([2, 0], [$body['data']['pauses']['counts']['paused'], $body['data']['pauses']['counts']['pending']], $raw);
        self::assertSame(['AI: Claude'], array_values(array_unique(array_column($body['data']['pauses']['items'], 'agent'))), $raw);

        $before = self::writesSent();
        [$status, $body, $raw] = self::call('plain', 'POST', '/agent-guard/reset', []);
        self::assertSame([200, false], [$status, $body['data']['killed']], $raw);
        self::assertSame([['cmpn_101' => 'paused', 'cmpn_102' => 'paused'], $before], [self::atThePlatform(), self::writesSent()], 'a reset turns nothing back on');
        self::assertSame([], array_filter($before, static fn (string $w): bool => str_starts_with($w, 'DELETE')));
        [$status, , $raw] = self::call('ai', 'POST', $campaigns . 'cmpn_101/template', ['template' => 'b={ad_id}']);
        self::assertSame(200, $status, $raw);
    }

    /** Applied by a person and not taken by the platform: nothing changed, so there is nothing of it to pause. */
    public function testAnApprovedChangeThatFailedIsNotPaused(): void
    {
        [$status, $body, $raw] = self::call('ai', 'POST', '/ad-connections/' . self::$connection . '/campaigns/cmpn_102/activate?staged=1', []);
        self::assertSame(202, $status, $raw);
        self::control('answer', 'POST', ['status' => 400, 'body' => '{"error":{"message":"no payment method"}}', 'path' => '/v1/campaigns/cmpn_102/activate']);
        [$status, , $raw] = self::call('plain', 'POST', '/staged-changes/' . rawurlencode((string) $body['data']['change_id']) . '/apply', []);
        self::assertGreaterThanOrEqual(400, $status, $raw);
        self::assertStringContainsString('no payment method', $raw);
        self::control('answer', 'POST', ['status' => 200, 'body' => '', 'path' => '/none']);
        [, $body, $raw] = self::call('plain', 'GET', '/agent-guard/log');
        self::assertSame([['approved', false], ['staged', false]], array_map(static fn (array $e): array => [$e['source'], $e['executed']], $body['data']), $raw);
        [$status, $body, $raw] = self::call('plain', 'POST', '/agent-guard/kill', []);
        self::assertSame([200, true, []], [$status, $body['data']['pauses']['listed'], $body['data']['pauses']['items']], $raw);
    }

    /** @return list<array{0: string, 1: bool, 2: ?string}> source, whether it ran and the note, newest first */
    private static function logged(): array
    {
        [$status, $body, $raw] = self::call('plain', 'GET', '/agent-guard/log');
        self::assertSame(200, $status, $raw);

        return array_map(static fn (array $e): array => [$e['source'], $e['executed'], $e['note']], $body['data']);
    }

    /** With the limits off nothing waits, and the switch still knows what the assistants changed, and stops them. */
    public function testTheSwitchStopsAssistantsWithTheLimitsOff(): void
    {
        $campaigns = '/ad-connections/' . self::$connection . '/campaigns/';
        [, $body] = self::call('plain', 'GET', '/agent-guard');
        [$status, , $raw] = self::call('plain', 'PUT', '/agent-guard', ['enabled' => false, 'applies_to' => 'ai_connections', 'policy' => $body['data']['policy']]);
        self::assertSame(200, $status, $raw);

        [$status, , $raw] = self::call('ai', 'POST', $campaigns . 'cmpn_102/activate', []);
        self::assertSame(200, $status, $raw);
        [$status, $body, $raw] = self::call('ai', 'POST', $campaigns . 'cmpn_101/template?staged=1', ['template' => 'a={ad_id}']);
        self::assertSame(202, $status, $raw);
        [$status, , $raw] = self::call('plain', 'POST', '/staged-changes/' . rawurlencode((string) $body['data']['change_id']) . '/apply', []);
        self::assertSame(200, $status, $raw);
        // Already so: the platform is not written to, and it is nobody's change.
        [$status, $body, $raw] = self::call('ai', 'POST', $campaigns . 'cmpn_102/activate', []);
        self::assertSame([200, true], [$status, $body['data']['unchanged'] ?? null], $raw);
        [$status, $body, $raw] = self::call('ai', 'POST', $campaigns . 'cmpn_102/activate?staged=1', []);
        self::assertSame(202, $status, $raw);
        [$status, , $raw] = self::call('plain', 'POST', '/staged-changes/' . rawurlencode((string) $body['data']['change_id']) . '/apply', []);
        self::assertSame(200, $status, $raw);
        // Not reached before anything was sent.
        self::control('answer', 'POST', ['status' => 503, 'body' => '{"error":{"message":"down"}}']);
        [$status, , $raw] = self::call('ai', 'POST', $campaigns . 'cmpn_102/activate', []);
        self::assertSame(503, $status, $raw);
        self::control('answer', 'POST', ['status' => 200, 'body' => '', 'path' => '/none']);
        $logged = self::logged();
        self::assertStringStartsWith('did not run: ', (string) $logged[0][2]);
        $logged[0][2] = null;
        self::assertSame([
            ['direct', false, null],
            ['approved', false, 'changed nothing: it was already so'],
            ['direct', false, 'changed nothing: it was already so'],
            ['approved', true, 'proposed by the agent, applied by a person'],
            ['direct', true, 'the limits are off'],
        ], $logged);

        [$status, $body, $raw] = self::call('plain', 'POST', '/agent-guard/kill', []);
        self::assertSame([200, false, true, 2], [$status, $body['data']['enabled'], $body['data']['killed'], $body['data']['pauses']['counts']['paused']], $raw);
        self::assertSame(['cmpn_101' => 'paused', 'cmpn_102' => 'paused'], self::atThePlatform());
        [$status, $body, $raw] = self::call('ai', 'POST', $campaigns . 'cmpn_102/activate', []);
        self::assertSame([403, 'guard_denied'], [$status, $body['code'] ?? null], $raw);
        [$status, , $raw] = self::call('ai', 'POST', '/agent-guard/reset', []);
        self::assertSame(403, $status, 'it cannot let itself go: ' . $raw);
    }

    /** The switch went on a while ago, so an apply that starts now knew it. */
    private static function switchedOnEarlier(): void
    {
        foreach (['202_agent_guard', '202_agent_guard_pauses'] as $table) {
            self::q("UPDATE $table SET killed_at = killed_at - 5 WHERE user_id = " . self::USER);
        }
    }

    /** Turned on by a person with the switch on, by hand or by applying a proposal: the cron job does not pause it a minute later. */
    public function testWhatAPersonTurnsOnWhileItIsOnStaysOn(): void
    {
        $campaigns = '/ad-connections/' . self::$connection . '/campaigns/';
        [, $body] = self::call('plain', 'GET', '/agent-guard');
        [$status, , $raw] = self::call('plain', 'PUT', '/agent-guard', ['enabled' => false, 'applies_to' => 'ai_connections', 'policy' => $body['data']['policy']]);
        self::assertSame(200, $status, $raw);
        [$status, , $raw] = self::call('ai', 'POST', $campaigns . 'cmpn_102/activate', []);
        self::assertSame(200, $status, $raw);
        [$status, , $raw] = self::call('ai', 'POST', $campaigns . 'cmpn_101/template', ['template' => 'a={ad_id}']);
        self::assertSame(200, $status, $raw);
        [$status, $proposed, $raw] = self::call('ai', 'POST', $campaigns . 'cmpn_102/activate?staged=1', []);
        self::assertSame(202, $status, $raw);
        $apply = '/staged-changes/' . rawurlencode((string) $proposed['data']['change_id']) . '/apply';

        self::control('answer', 'POST', ['status' => 503, 'body' => '{"error":{"message":"down"}}']);
        $states = static function (): array {
            [, $body, $raw] = self::call('plain', 'GET', '/agent-guard');
            self::assertIsArray($body['data']['pauses'], $raw);
            $by = array_column($body['data']['pauses']['items'], 'status', 'object_id');
            ksort($by);

            return $by;
        };
        [$status, , $raw] = self::call('plain', 'POST', '/agent-guard/kill', []);
        self::assertSame([200, ['cmpn_101' => 'pending', 'cmpn_102' => 'pending']], [$status, $states()], $raw);
        self::switchedOnEarlier();
        // A preview turns nothing on, and neither does a write the platform was never sent.
        [$status, , $raw] = self::call('plain', 'POST', $campaigns . 'cmpn_101/activate', []);
        self::assertSame(503, $status, $raw);
        self::control('answer', 'POST', ['status' => 200, 'body' => '', 'path' => '/none']);
        [$status, , $raw] = self::call('plain', 'POST', $campaigns . 'cmpn_101/activate?dry_run=1', []);
        self::assertSame(200, $status, $raw);
        self::assertSame(['cmpn_101' => 'pending', 'cmpn_102' => 'pending'], $states());

        [$status, , $raw] = self::call('plain', 'POST', $apply, []);
        self::assertSame(200, $status, $raw);
        self::assertSame(['cmpn_101' => 'pending', 'cmpn_102' => 'cancelled'], $states());
        self::assertSame(['approved', false, 'proposed by the agent, applied by a person while the kill switch was on; changed nothing: it was already so'], self::logged()[0]);
        // The answer is lost, so it may be on; then the same with an answer.
        [$status, , $raw] = self::call('plain', 'POST', $campaigns . 'cmpn_101/pause', []);
        self::assertSame(200, $status, $raw);
        self::control('answer', 'POST', ['status' => 503, 'body' => '{"error":{"message":"lost"}}', 'path' => '/v1/campaigns/cmpn_101/activate']);
        [$status, , $raw] = self::call('plain', 'POST', $campaigns . 'cmpn_101/activate', []);
        self::assertGreaterThanOrEqual(500, $status, $raw);
        self::assertSame(['cmpn_101' => 'cancelled', 'cmpn_102' => 'cancelled'], $states());
        self::control('answer', 'POST', ['status' => 200, 'body' => '', 'path' => '/none']);
        self::q("UPDATE 202_agent_guard_pauses SET status = 'pending' WHERE object_id = 'cmpn_101' AND user_id = " . self::USER);
        [$status, , $raw] = self::call('plain', 'POST', $campaigns . 'cmpn_101/activate', []);
        self::assertSame(200, $status, $raw);
        self::assertSame(['cmpn_101' => 'cancelled', 'cmpn_102' => 'cancelled'], $states());
        self::q('UPDATE 202_agent_guard_pauses SET next_try_at = 1 WHERE status = \'pending\' AND user_id = ' . self::USER);
        $said = self::theCronJobsMinute();
        self::assertSame(['cmpn_101' => 'active', 'cmpn_102' => 'active'], self::atThePlatform(), $said);
    }

    /** The switch goes on while the platform still has the write that turns something on: that did not know of it, and does not stay on. */
    public function testATurnOnTheSwitchOvertakesIsPaused(): void
    {
        $campaigns = '/ad-connections/' . self::$connection . '/campaigns/';
        $kill = static fn (): array => self::call('plain', 'POST', '/agent-guard/kill', []);
        [$status, $body, $raw] = self::call('ai', 'POST', $campaigns . 'cmpn_102/activate?staged=1', []);
        self::assertSame(202, $status, $raw);
        [$applied, $killed] = self::during('/staged-changes/' . rawurlencode((string) $body['data']['change_id']) . '/apply', '/v1/campaigns/cmpn_102/activate', $kill);
        self::assertSame([200, 200], [$applied[0], $killed[0]], $applied[2] . $killed[2]);
        self::assertSame(['cmpn_102' => 'paused'], array_column($killed[1]['data']['pauses']['items'], 'status', 'object_id'), $killed[2]);
        self::assertSame(['cmpn_101' => 'active', 'cmpn_102' => 'paused'], self::atThePlatform());

        // The owner's own turn-on holds nothing up: the switch finds it paused, then it goes on, and the cron job pauses it.
        self::control('reset');
        [$status, , $raw] = self::call('plain', 'POST', '/agent-guard/reset', []);
        self::assertSame(200, $status, $raw);
        [$turnedOn, $killed] = self::during($campaigns . 'cmpn_102/activate', '/v1/campaigns/cmpn_102/activate', $kill);
        self::assertSame([200, 200], [$turnedOn[0], $killed[0]], $turnedOn[2] . $killed[2]);
        self::assertSame(['cmpn_102' => 'paused'], array_column($killed[1]['data']['pauses']['items'], 'status', 'object_id'), $killed[2]);
        self::assertSame(['cmpn_101' => 'active', 'cmpn_102' => 'active'], self::atThePlatform());
        $said = self::theCronJobsMinute();
        self::assertSame(['cmpn_101' => 'active', 'cmpn_102' => 'paused'], self::atThePlatform(), $said);
    }

    /** The cron job is pausing something as the owner turns it on: the owner's comes second, and stands. */
    public function testATurnOnWaitsForThePauseUnderWay(): void
    {
        $campaigns = '/ad-connections/' . self::$connection . '/campaigns/';
        [$status, , $raw] = self::call('ai', 'POST', $campaigns . 'cmpn_101/template', ['template' => 'a={ad_id}']);
        self::assertSame(200, $status, $raw);
        self::control('answer', 'POST', ['status' => 503, 'body' => '{"error":{"message":"down"}}']);
        [$status, $body, $raw] = self::call('plain', 'POST', '/agent-guard/kill', []);
        self::assertSame([200, 1], [$status, $body['data']['pauses']['counts']['pending']], $raw);
        self::switchedOnEarlier();
        self::control('answer', 'POST', ['status' => 200, 'body' => '', 'path' => '/none']);
        self::q('UPDATE 202_agent_guard_pauses SET next_try_at = 1 WHERE user_id = ' . self::USER);
        // The request that turns the switch on again goes on with the pause, as the cron job does.
        [$paused, $turnedOn] = self::during('/agent-guard/kill', '/v1/campaigns/cmpn_101/pause', static fn (): array => self::call('plain', 'POST', $campaigns . 'cmpn_101/activate', []));
        self::assertSame([200, 200, null], [$paused[0], $turnedOn[0], $turnedOn[1]['data']['unchanged'] ?? null], $paused[2] . $turnedOn[2]);
        $said = self::theCronJobsMinute();
        self::assertSame(['cmpn_101' => 'active', 'cmpn_102' => 'paused'], self::atThePlatform(), $said);
    }

    /** An assistant's proposal a person applies with the switch on, whose answer from the platform is lost: still the person's. */
    public function testAnApplyWhoseAnswerWasLostStaysThePersons(): void
    {
        $campaigns = '/ad-connections/' . self::$connection . '/campaigns/';
        $changes = [];
        foreach (['cmpn_101', 'cmpn_102'] as $id) {
            [$status, $body, $raw] = self::call('ai', 'POST', $campaigns . $id . '/activate?staged=1', []);
            self::assertSame(202, $status, $raw);
            $changes[$id] = '/staged-changes/' . rawurlencode((string) $body['data']['change_id']) . '/apply';
        }
        [$status, , $raw] = self::call('plain', 'POST', $changes['cmpn_102'], []);
        self::assertSame(200, $status, $raw);
        self::control('answer', 'POST', ['status' => 503, 'body' => '{"error":{"message":"down"}}']);
        [$status, $body, $raw] = self::call('plain', 'POST', '/agent-guard/kill', []);
        self::assertSame([200, 1], [$status, $body['data']['pauses']['counts']['pending']], $raw);
        self::switchedOnEarlier();
        self::control('answer', 'POST', ['status' => 200, 'body' => '', 'path' => '/none']);
        // Paused at the platform meanwhile; the proposal turns it on again and the answer is lost.
        [$status, , $raw] = self::call('plain', 'POST', $campaigns . 'cmpn_102/pause', []);
        self::assertSame(200, $status, $raw);
        [$status, $body, $raw] = self::call('ai', 'GET', '/agent-guard');
        self::assertSame(200, $status, $raw);
        self::q('UPDATE 202_agent_guard SET killed = 0 WHERE user_id = ' . self::USER);
        [$status, $body, $raw] = self::call('ai', 'POST', $campaigns . 'cmpn_102/activate?staged=1', []);
        self::q('UPDATE 202_agent_guard SET killed = 1 WHERE user_id = ' . self::USER);
        self::assertSame(202, $status, $raw);
        self::control('answer', 'POST', ['status' => 503, 'body' => '{"error":{"message":"lost"}}', 'path' => '/v1/campaigns/cmpn_102/activate']);
        [$status, , $raw] = self::call('plain', 'POST', '/staged-changes/' . rawurlencode((string) $body['data']['change_id']) . '/apply', []);
        self::assertGreaterThanOrEqual(500, $status, $raw);
        self::control('answer', 'POST', ['status' => 200, 'body' => '', 'path' => '/none']);
        $logged = self::logged()[0];
        self::assertSame(['approved', true], [$logged[0], $logged[1]]);
        self::assertStringStartsWith('proposed by the agent, applied by a person while the kill switch was on; not confirmed: ', (string) $logged[2]);
        [, $body, $raw] = self::call('plain', 'GET', '/agent-guard');
        self::assertSame([0, 1], [$body['data']['pauses']['counts']['pending'], $body['data']['pauses']['counts']['cancelled']], $raw);
    }

    /** The figures trip the switch on an agent's own write, which is refused, and the same request pauses what it changed before. */
    public function testATripPausesToo(): void
    {
        $campaigns = '/ad-connections/' . self::$connection . '/campaigns/';
        [, $body, $raw] = self::call('plain', 'GET', '/agent-guard');
        $policy = $body['data']['policy'];
        $policy['kill_switch'] = ['target_cpa' => 40, 'cpa_multiple' => 1, 'hours' => 6] + $policy['kill_switch'];
        [$status, , $raw] = self::call('plain', 'PUT', '/agent-guard', ['enabled' => true, 'applies_to' => 'ai_connections', 'policy' => $policy]);
        self::assertSame(200, $status, $raw);
        [$status, , $raw] = self::call('ai', 'POST', $campaigns . 'cmpn_101/template', ['template' => 'a={ad_id}']);
        self::assertSame(200, $status, $raw);

        // Forty sales over the last months measure the delay; then hours of spend with none.
        $now = time();
        $hour = $now - $now % 3600;
        for ($i = 0; $i < 40; $i++) {
            $click = $now - 31 * 86400 - $i * 37 * 3600;
            self::q('INSERT INTO 202_conversion_logs SET click_id = ' . (397300 + $i) . ', user_id = ' . self::USER . ", campaign_id = 0, click_payout = 30, click_time = $click, conv_time = "
                . ($click + 600 + ($i % 4) * 3600) . ", time_difference = '', ip = '', pixel_type = 0, user_agent = '', deleted = 0, source = 'pixel', payable = 1, dedupe_key = 'kill-$i', currency = 'USD'");
        }
        for ($i = 0; $i <= 12; $i++) {
            self::q('INSERT INTO 202_spend_ledger (user_id, platform, account_ref, campaign_ref, ad_ref, hour_start, spend, currency, created_at, updated_at)'
                . ' VALUES (' . self::USER . ", 'chatgpt_ads', 'acct', 'cmp', 'ad$i', " . ($hour - $i * 3600) . ", 100, 'USD', $hour, $hour)");
        }
        [$status, $body, $raw] = self::call('ai', 'POST', $campaigns . 'cmpn_102/template', ['template' => 'a={ad_id}']);
        self::assertSame([403, 'guard_denied', 'kill_cpa'], [$status, $body['code'] ?? null, $body['details']['reasons'][0]['code'] ?? null], $raw);
        self::assertSame(['cmpn_101' => 'paused', 'cmpn_102' => 'paused'], self::atThePlatform(), (string) @file_get_contents(self::$log));
        [, $body, $raw] = self::call('plain', 'GET', '/agent-guard');
        self::assertSame([true, 'guard: kill_cpa', ['cmpn_101']], [$body['data']['killed'], $body['data']['killed_by'], array_column($body['data']['pauses']['items'], 'object_id')], $raw);
    }
}
