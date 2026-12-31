<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use PHPUnit\Framework\TestCase;
use Prosper202\AgentGuard\Policy;
use Prosper202\Database\DataSeeder;

/**
 * The AI agent limits through api/v3/index.php itself, served by `php -S`
 * over the scratch database: a key made by connecting an AI assistant is
 * held on a real write, a staged write and the apply of one, and cannot
 * change the limits; a plain key and the check are not held.
 *
 * Skips without a scratch database or a 202-config.php for the served tree.
 *
 * @group integration
 */
final class AgentGuardServedIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 6193;

    /** @var resource|null */
    private static $server = null;
    private static string $base = '';
    private static string $log = '';
    private static string $state = '';
    private static string $prepend = '';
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
        self::$state = sys_get_temp_dir() . '/p202-guard-served-' . bin2hex(random_bytes(6));
        mkdir(self::$state, 0700);
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($probe, false);
        $port = (int) substr($name, strrpos($name, ':') + 1);
        fclose($probe);
        self::$log = (string) tempnam(sys_get_temp_dir(), 'p202srv');
        // `php -S` answers 501 to a method in lower case, which Apache hands
        // PHP as sent; the header stands in for that spelling.
        self::$prepend = (string) tempnam(sys_get_temp_dir(), 'p202method');
        file_put_contents(self::$prepend, '<?php if (isset($_SERVER[\'HTTP_X_P202_TEST_METHOD\'])) { $_SERVER[\'REQUEST_METHOD\'] = $_SERVER[\'HTTP_X_P202_TEST_METHOD\']; }');
        $env = getenv();
        $env['P202_SERVER_STATE_DIR'] = self::$state;
        self::$server = proc_open(
            // opcache on, as a served install runs: file_update_protection=0,
            // or a file changed in the last 2 seconds is left unoptimized.
            [PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' . self::$log,
                '-d', 'opcache.enable=1', '-d', 'opcache.enable_cli=1', '-d', 'opcache.file_update_protection=0',
                '-d', 'auto_prepend_file=' . self::$prepend, '-S', "127.0.0.1:$port", '-t', $root],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            $env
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
        foreach ([self::$log, self::$prepend] as $file) {
            if ($file !== '') {
                @unlink($file);
            }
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
        // Each test reads the log from empty.
        foreach (['202_agent_guard', '202_agent_guard_log'] as $table) {
            self::q("DELETE FROM $table WHERE user_id = " . self::USER);
        }
    }

    private static function cleanUp(): void
    {
        foreach (['202_agent_guard', '202_agent_guard_log', '202_agent_guard_pauses', '202_api_keys', '202_user_role', '202_users_pref', '202_ppc_networks', '202_users'] as $table) {
            self::q("DELETE FROM $table WHERE user_id = " . self::USER);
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
        self::q('INSERT INTO 202_users_pref SET user_id = ' . self::USER . ", user_account_currency = 'USD'");
        self::q('INSERT INTO 202_user_role (user_id, role_id) VALUES (' . self::USER . ', 1)');
        foreach (['ai' => 'AI: Claude', 'plain' => 'reporting script'] as $name => $label) {
            $key = bin2hex(random_bytes(32));
            self::q('INSERT INTO 202_api_keys (user_id, api_key, scope, label, created_at) VALUES (' . self::USER . ', '
                . self::str($key) . ', NULL, ' . self::str($label) . ', ' . time() . ')');
            self::$keys[$name] = $key;
        }
    }

    /** @return array{0: int, 1: array<string, mixed>, 2: string} */
    private static function request(string $method, string $path, string $key, ?array $body = null): array
    {
        $ch = curl_init(self::$base . '/api/v3' . $path);
        $headers = ['Content-Type: application/json', 'Authorization: Bearer ' . $key];
        if ($method !== strtoupper($method)) {
            $headers[] = 'X-P202-Test-Method: ' . $method;
        }
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*',
            CURLOPT_HTTPHEADER => $headers]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, (string) json_encode($body));
        }
        $raw = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $decoded = json_decode($raw, true);

        return [$status, is_array($decoded) ? $decoded : [], $raw];
    }

    private function serverLog(): string
    {
        return "\nserver log:\n" . (string) @file_get_contents(self::$log);
    }

    private function save(string $mode): void
    {
        $policy = Policy::starting('USD');
        $policy['mode'] = $mode;
        $policy['tools'][Policy::DELETE_TOOL]['action'] = 'ask';
        [$status, , $raw] = self::request('PUT', '/agent-guard', self::$keys['plain'], ['enabled' => true, 'applies_to' => 'ai_connections', 'policy' => $policy]);
        self::assertSame(200, $status, 'a key the limits do not hold may change them: ' . $raw . $this->serverLog());
    }

    private static function sources(): int
    {
        return (int) self::$db->query('SELECT COUNT(*) FROM 202_ppc_networks WHERE user_id = ' . self::USER . ' AND ppc_network_deleted = 0')->fetch_row()[0];
    }

    public function testGeoBidRouteRequiresAPersonOnlyForACoveredApply(): void
    {
        $this->save('enforce');
        // No destination is configured for this ID. The covered apply must
        // stop at the guard; a preview and a plain key can reach the lookup.
        $path = '/destinations/999999/google-ads/geo-bids';
        $request = ['campaign_id' => '123', 'plan' => str_repeat('a', 16), 'all_traffic_sources' => true];
        [$status, $body, $raw] = self::request('POST', $path, self::$keys['ai'], $request);
        self::assertSame([403, 'guard_ask', 'google_ads_geo_bids'], [
            $status, $body['code'] ?? null, $body['details']['tool'] ?? null,
        ], $raw . $this->serverLog());

        [$status, , $raw] = self::request('POST', $path . '?dry_run=1', self::$keys['ai'], $request);
        self::assertSame(404, $status, $raw . $this->serverLog());
        [$status, , $raw] = self::request('POST', $path, self::$keys['plain'], $request);
        self::assertSame(404, $status, $raw . $this->serverLog());
    }

    public function testAnAiConnectionsWritesMeetTheLimitsAndAPlainKeysDoNot(): void
    {
        self::requireScratch();
        $this->save('dry_run');
        [$status, $body, $raw] = self::request('POST', '/ppc-networks', self::$keys['ai'], ['ppc_network_name' => 'Held source']);
        self::assertSame([403, 'guard_dry_run', 'allow'], [$status, $body['code'] ?? null, $body['details']['decision'] ?? null], $raw . $this->serverLog());
        self::assertSame(0, self::sources(), 'a dry run writes nothing');

        $this->save('enforce');
        [$status, $body, $raw] = self::request('POST', '/ppc-networks', self::$keys['ai'], ['ppc_network_name' => 'Held source']);
        self::assertSame(201, $status, $raw . $this->serverLog());
        $id = (int) $body['data']['ppc_network_id'];

        [$status, $body, $raw] = self::request('DELETE', '/ppc-networks/' . $id, self::$keys['ai']);
        self::assertSame([403, 'person_approval_required'], [$status, $body['code'] ?? null], 'a delete waits for a person before the limits are asked: ' . $raw);
        self::assertStringContainsString('staged=1', (string) $body['message']);
        self::assertSame(1, self::sources());

        [$status, $body, $raw] = self::request('DELETE', '/ppc-networks/' . $id . '?staged=1', self::$keys['ai']);
        self::assertSame(202, $status, $raw . $this->serverLog());
        $change = (string) ($body['data']['change_id'] ?? '');
        self::assertNotSame('', $change, $raw);

        [$status, $body, $raw] = self::request('POST', '/staged-changes/' . rawurlencode($change) . '/apply', self::$keys['ai']);
        self::assertSame([403, 'person_approval_required'], [$status, $body['code'] ?? null], 'a held key cannot approve its own proposal: ' . $raw . $this->serverLog());
        self::assertSame(1, self::sources());
        [$status, , $raw] = self::request('POST', '/staged-changes/' . rawurlencode($change) . '/apply', self::$keys['plain']);
        self::assertSame(200, $status, 'a key the limits do not hold applies it: ' . $raw . $this->serverLog());
        self::assertSame(0, self::sources());

        [$status, $body, $raw] = self::request('PUT', '/agent-guard', self::$keys['ai'], ['enabled' => false, 'applies_to' => 'ai_connections', 'policy' => Policy::starting('USD')]);
        self::assertSame([403, 'forbidden'], [$status, $body['code'] ?? null], $raw);
        [$status, , $raw] = self::request('POST', '/agent-guard/kill', self::$keys['ai'], []);
        self::assertSame(403, $status, $raw);

        [$status, $body, $raw] = self::request('POST', '/agent-guard/check', self::$keys['ai'], ['tool' => 'delete']);
        self::assertSame([200, 'ask'], [$status, $body['data']['decision'] ?? null], 'a held key may ask a check: ' . $raw . $this->serverLog());

        [$status, $body, $raw] = self::request('GET', '/agent-guard/log?limit=20', self::$keys['ai']);
        self::assertSame(200, $status, $raw);
        $sources = array_column($body['data'], 'source');
        self::assertSame(['check', 'approved', 'staged', 'direct', 'direct'], $sources, $raw);
        self::assertSame('AI: Claude', $body['data'][0]['agent']);

        [$status, $body, $raw] = self::request('POST', '/ppc-networks', self::$keys['plain'], ['ppc_network_name' => 'Unheld source']);
        self::assertSame(201, $status, $raw);
        [$status, , $raw] = self::request('DELETE', '/ppc-networks/' . (int) $body['data']['ppc_network_id'], self::$keys['plain']);
        self::assertContains($status, [200, 204], $raw);
        self::assertCount(5, self::request('GET', '/agent-guard/log?limit=20', self::$keys['plain'])[1]['data'], 'nothing the plain key did of its own was logged');
    }

    public function testAdGroupWritesAreGuardedAndTheirPreviewsStayReadOnly(): void
    {
        self::requireScratch();
        $this->save('enforce');
        // The scratch account has no ad connection, so none of these
        // requests can reach a provider even if the guard lets one through.
        $target = '/ad-connections/96001/ad-groups/adgrp_7/target';
        $create = '/ad-connections/96001/campaigns/cmpn_7/ad-groups';
        $spec = ['name' => 'Budget trips', 'hints' => ['budget trips'], 'theme' => 'budget', 'like_ad_group' => 'adgrp_7'];
        [$status, $body, $raw] = self::request('POST', $target, self::$keys['ai'], ['target' => '40.50']);
        self::assertSame([403, 'guard_ask', 'unknown_current'], [
            $status, $body['code'] ?? null, $body['details']['reasons'][0]['code'] ?? null,
        ], $raw . $this->serverLog());

        [$status, $body, $raw] = self::request('POST', $create, self::$keys['ai'], $spec + ['status' => 'active']);
        self::assertSame([403, 'guard_ask', 'new_spend'], [
            $status, $body['code'] ?? null, $body['details']['reasons'][0]['code'] ?? null,
        ], $raw . $this->serverLog());

        foreach ([[$create, $spec + ['status' => 'paused']], [$target . '?dry_run=1', ['target' => '40.50']],
            [$create . '?dry_run=1', $spec + ['status' => 'active']]] as [$path, $payload]) {
            [$status, , $raw] = self::request('POST', $path, self::$keys['ai'], $payload);
            self::assertSame(404, $status, $raw . $this->serverLog());
        }

        [$status, $body, $raw] = self::request('GET', '/agent-guard/log?limit=20', self::$keys['plain']);
        self::assertSame(200, $status, $raw);
        self::assertSame(['setup_change', 'ad_group_activate', Policy::AD_GROUP_TARGET_TOOL], array_column($body['data'], 'tool'), $raw);
        self::assertSame([false, false, false], array_column($body['data'], 'executed'), $raw);
    }

    public function testAMethodSpelledInLowerCaseIsHeldAsTheSameMethod(): void
    {
        self::requireScratch();
        $this->save('enforce');
        [$status, $body, $raw] = self::request('POST', '/ppc-networks', self::$keys['plain'], ['ppc_network_name' => 'Lower-case source']);
        self::assertSame(201, $status, $raw . $this->serverLog());
        $id = (int) $body['data']['ppc_network_id'];
        $before = self::sources();

        [$status, $body, $raw] = self::request('delete', '/ppc-networks/' . $id, self::$keys['ai']);
        self::assertSame([403, 'person_approval_required'], [$status, $body['code'] ?? null], 'a delete in lower case waits as DELETE does: ' . $raw . $this->serverLog());
        self::assertSame($before, self::sources());

        [$status, $body, $raw] = self::request('delete', '/ppc-networks/' . $id . '?staged=1', self::$keys['ai']);
        self::assertSame(202, $status, 'staged=1 on a delete in lower case is a proposal: ' . $raw . $this->serverLog());
        self::assertNotSame('', (string) ($body['data']['change_id'] ?? ''), $raw);
        self::assertSame($before, self::sources());

        [$status, , $raw] = self::request('DELETE', '/ppc-networks/' . $id, self::$keys['plain']);
        self::assertContains($status, [200, 204], $raw);
    }

    public function testACheckWithoutTheCurrentBudgetAsksWithOpcacheOn(): void
    {
        self::requireScratch();
        $policy = Policy::starting('USD');
        $policy['approval']['any_increase'] = false;
        $policy['tools']['g.set_budget'] = ['kind' => 'budget', 'action' => 'check', 'campaign_arg' => 'campaign_id', 'value_arg' => 'amount'];
        [$status, , $raw] = self::request('PUT', '/agent-guard', self::$keys['plain'], ['enabled' => true, 'applies_to' => 'ai_connections', 'policy' => $policy]);
        self::assertSame(200, $status, $raw . $this->serverLog());

        foreach ([[], ['budgets' => ['c2' => 5]]] as $given) {
            [$status, $body, $raw] = self::request('POST', '/agent-guard/check', self::$keys['ai'], ['tool' => 'g.set_budget', 'args' => ['campaign_id' => 'c1', 'amount' => 100000]] + $given);
            self::assertSame(200, $status, $raw . $this->serverLog());
            self::assertSame(['ask', false, ['unknown_current']], [$body['data']['decision'], $body['data']['may_run'], array_column($body['data']['reasons'], 'code')], $raw);
        }
        [$status, $body, $raw] = self::request('POST', '/agent-guard/check', self::$keys['ai'], ['tool' => 'g.set_budget', 'args' => ['campaign_id' => 'c1', 'amount' => 100000], 'budgets' => ['c1' => 50]]);
        self::assertSame(['ask', ['step_too_big']], [$body['data']['decision'] ?? null, array_column($body['data']['reasons'] ?? [], 'code')], $raw);
    }
}
