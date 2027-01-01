<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Support\AiConnect;
use PHPUnit\Framework\TestCase;
use Prosper202\AgentGuard\Policy;
use Prosper202\Database\DataSeeder;
use Prosper202\Setup\ChatGptAdsSource;
use Tests\Support\ScratchDir;

/**
 * ChatGPT Ads connections and campaigns as api/v3/index.php serves them, to the keys an AI connection holds:
 * `php -S` over the scratch database, the install pointed at the stand-in Advertiser API
 * (tests/fixtures/openai-ads/fake_openai_ads.py). What a hosted assistant reads of a connection (never its key),
 * the key routes refused to it (AdConnectionKeyAccess), a check that needs write, a proposal that carries what it
 * would change, a template preview that sends nothing, and an agent's bid changes held to the AI agent limits.
 *
 * @group integration
 */
final class AdCampaignsServedIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 3972;
    private const AD_KEY = 'sk-ads-live-campaigns-served-01';

    /** @var resource|null */
    private static $server = null;
    /** @var resource|null */
    private static $openAi = null;
    private static string $base = '';
    private static string $openAiOrigin = '';
    private static string $tls = '';
    private static string $state = '';
    private static string $log = '';
    /** @var array<string, string> api key by access ('full', AiConnect's read, propose, write, and 'agent': an AI connection's) */
    private static array $keys = [];
    private static ?string $stored = null;
    private static int $connection = 0;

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
        self::$tls = sys_get_temp_dir() . '/p202-fake-openai-campaigns-' . $unique;
        $command = ['python3', dirname(__DIR__, 2) . '/fixtures/openai-ads/fake_openai_ads.py', '--port', '0',
            '--tls-dir', self::$tls, '--api-key', self::AD_KEY];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process) || preg_match('/^READY (\d+)/', (string) fgets($pipes[1]), $m) !== 1) {
            return;
        }
        self::$openAi = $process;
        self::$openAiOrigin = 'https://127.0.0.1:' . $m[1];

        self::$state = sys_get_temp_dir() . '/p202-campaigns-state-' . $unique;
        mkdir(self::$state, 0700);
        self::$log = (string) tempnam(sys_get_temp_dir(), 'p202srv');
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($probe, false);
        $port = (int) substr($name, strrpos($name, ':') + 1);
        fclose($probe);
        $env = [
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
            $env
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
        [$status, $body] = self::call('full', 'POST', '/ad-connections', ['api_key' => self::AD_KEY]);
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
    }

    private static function cleanUp(): void
    {
        foreach (['202_agent_guard', '202_agent_guard_log', '202_ad_connections'] as $table) {
            self::q("DELETE FROM $table WHERE user_id = " . self::USER);
        }
        self::q('DELETE FROM 202_api_keys WHERE user_id = ' . self::USER);
        self::q('DELETE FROM 202_user_role WHERE user_id = ' . self::USER);
        self::q('DELETE FROM 202_users_pref WHERE user_id = ' . self::USER);
        self::q('DELETE FROM 202_users WHERE user_id = ' . self::USER);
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
        foreach (['full' => '*', 'agent' => '*'] + array_combine(AiConnect::ACCESSES, array_map(static fn (string $a): string => (string) AiConnect::scopeFor($a), AiConnect::ACCESSES)) as $access => $scope) {
            self::$keys[$access] = bin2hex(random_bytes(32));
            self::q('INSERT INTO 202_api_keys (user_id, api_key, created_at, scope, label) VALUES (' . self::USER . ', '
                . self::str(self::$keys[$access]) . ', ' . time() . ', ' . self::str($scope) . ', ' . ($access === 'agent' ? "'AI: Claude'" : 'NULL') . ')');
        }
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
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
        $ch = curl_init(self::$base . '/api/v3' . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . self::$keys[$access], 'Content-Type: application/json']]
            + ($body !== null ? [CURLOPT_POSTFIELDS => (string) json_encode((object) $body)] : []));
        $raw = (string) curl_exec($ch);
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

    /** A hosted assistant (an AI connection's read key) lists the connections: what it needs, never a key. */
    public function testAHostedAssistantListsTheConnectionsAndNoKey(): void
    {
        [$status, $body, $raw] = self::call('read', 'GET', '/ad-connections');
        self::assertSame(200, $status, $raw);
        $found = array_values(array_filter($body['data'], static fn (array $c): bool => $c['connection_id'] === self::$connection));
        self::assertCount(1, $found, $raw);
        self::assertSame(['Northwind Outfitters', 'USD', 'America/New_York', 'connected'],
            [$found[0]['account']['name'] ?? null, $found[0]['account']['currency'] ?? null, $found[0]['account']['timezone'] ?? null, $found[0]['status'] ?? null], $raw);
        self::assertStringNotContainsString(self::AD_KEY, $raw);
        self::assertStringNotContainsString('capi-', $raw, 'nor a Conversions API key');
        self::assertArrayNotHasKey('credentials', $found[0]);
    }

    /** An AI connection's key, even with write, never reaches the connection's key: connect, replace, delete, setup. */
    public function testTheKeyRoutesRefuseAnAiConnectionsKey(): void
    {
        $id = self::$connection;
        foreach ([['POST', '/ad-connections', ['api_key' => self::AD_KEY]], ['PATCH', "/ad-connections/$id", ['api_key' => self::AD_KEY]],
            ['DELETE', "/ad-connections/$id", null], ['POST', "/ad-connections/$id/setup", []]] as [$method, $path, $body]) {
            [$status, $answer, $raw] = self::call('write', $method, $path, $body);
            self::assertSame(403, $status, "$method $path: $raw");
            self::assertStringContainsString('full access or write scope', (string) $answer['message'], "$method $path");
        }
        self::assertSame(1, (int) self::$db->query('SELECT COUNT(*) FROM 202_ad_connections WHERE deleted_at IS NULL AND user_id = ' . self::USER)->fetch_row()[0]);
    }

    /** A check records OpenAI's answer on the connection: a read key may not make it. */
    public function testACheckNeedsWrite(): void
    {
        [$status, , $raw] = self::call('read', 'POST', '/ad-connections/' . self::$connection . '/check');
        self::assertSame(403, $status, $raw);
        [$status, , $raw] = self::call('write', 'POST', '/ad-connections/' . self::$connection . '/check');
        self::assertSame(200, $status, $raw);
    }

    /** A propose-only key proposes a pause; the proposal shows the campaign and what would change; nothing is sent. */
    public function testAProposedPauseCarriesWhatItWouldChange(): void
    {
        [$status, $body, $raw] = self::call('propose', 'POST', '/ad-connections/' . self::$connection . '/campaigns/cmpn_101/pause?staged=1', []);
        self::assertSame(202, $status, $raw);
        $preview = $body['data']['preview'] ?? $body['preview'] ?? null;
        self::assertIsArray($preview, 'the proposal carries a preview: ' . $raw);
        self::assertSame(['Spring sale', ['from' => 'active', 'to' => 'paused']], [$preview['record']['name'] ?? null, $preview['change']['status'] ?? null], $raw);
        self::assertSame([], array_values(array_filter(self::sentToOpenAi(), static fn (array $r): bool => $r['method'] === 'POST')), 'nothing sent to OpenAI');
    }

    public function testProposingHintsNeedsTheExpectedListButPreviewingDoesNot(): void
    {
        $path = '/ad-connections/' . self::$connection . '/ad-groups/adgrp_201/hints';
        $spec = ['hints' => ['trail shoes']];
        [$status, $body, $raw] = self::call('full', 'POST', $path . '?dry_run=1', $spec);
        self::assertSame(200, $status, $raw);
        $expected = $body['data']['expected'] ?? $body['expected'] ?? null;
        self::assertSame([], $expected, $raw);
        foreach ([$spec, $spec + ['expected' => null]] as $missing) {
            [$status, , $raw] = self::call('propose', 'POST', $path . '?staged=1', $missing);
            self::assertSame(422, $status, $raw);
            self::assertStringContainsString('expected', $raw);
        }
        [$status, , $raw] = self::call('propose', 'POST', $path . '?staged=1', $spec + ['expected' => $expected]);
        self::assertSame(202, $status, $raw);
        self::assertSame([], self::writtenAtOpenAi());
    }

    /** @return list<string> the paths written at OpenAI so far */
    private static function writtenAtOpenAi(): array
    {
        return array_column(array_filter(self::sentToOpenAi(), static fn (array $r): bool => $r['method'] === 'POST'), 'path');
    }

    /**
     * An agent's bid change, and its ad group that starts active, reach OpenAI only as far as the limits allow: one
     * they do not list gets default_action, one within the step runs, one over it asks, sent directly or applied.
     */
    public function testAnAgentsBidsAreHeldToTheLimitsBeforeOpenAiIsAsked(): void
    {
        $connection = '/ad-connections/' . self::$connection;
        $target = $connection . '/ad-groups/adgrp_201/target';
        $create = $connection . '/campaigns/cmpn_101/ad-groups';
        $spec = ['name' => 'Trail shoes', 'hints' => ['trail shoes'], 'theme' => 'trail', 'like_ad_group' => 'adgrp_201', 'status' => 'active'];
        [$status, , $raw] = self::call('full', 'POST', $target, ['target' => '30', 'switch_strategy' => true]);
        self::assertSame(200, $status, 'a key the limits do not hold sets the bid: ' . $raw);
        $before = self::writtenAtOpenAi();
        self::assertSame(['/v1/ad_groups/adgrp_201'], $before);

        $save = static function (string $default): void {
            $policy = array_replace(Policy::starting('USD'), ['mode' => 'enforce', 'default_action' => $default, 'approval' => ['any_increase' => false, 'new_spend' => false],
                'steps' => ['max_bid_change_pct' => 15, 'cooldown_hours' => 0], 'anomaly' => ['spend_multiple' => 0],
                'tools' => ['ad_group_pause' => ['kind' => 'pause', 'action' => 'check', 'campaign_arg' => 'object_id']]]);
            [$status, , $raw] = self::call('full', 'PUT', '/agent-guard', ['enabled' => true, 'applies_to' => 'ai_connections', 'policy' => $policy]);
            self::assertSame(200, $status, $raw);
        };
        $check = ['tool' => Policy::AD_GROUP_TARGET_TOOL, 'args' => ['object_id' => 'adgrp_201', 'target_micros' => 33_000_000], 'bids' => ['adgrp_201' => 30]];
        foreach (['deny' => 'guard_denied', 'ask' => 'guard_ask'] as $default => $code) {
            $save($default);
            foreach ([[$target, ['target' => '33']], [$create, $spec], [$create, $spec + ['target' => '33']]] as [$path, $body]) {
                [$status, $answer, $raw] = self::call('agent', 'POST', $path, $body);
                self::assertSame([403, $code, 'unknown_tool'], [$status, $answer['code'] ?? null, $answer['details']['reasons'][0]['code'] ?? null], "$default $path: $raw");
                [$status, , $raw] = self::call('agent', 'POST', $path . '?staged=1', $body);
                self::assertSame($default === 'deny' ? 403 : 202, $status, "$default $path staged: $raw");
            }
            [, $answer, $raw] = self::call('agent', 'POST', '/agent-guard/check', $check);
            self::assertSame([$default, false], [$answer['data']['decision'] ?? null, $answer['data']['may_run'] ?? null], $raw);
        }
        self::assertSame($before, self::writtenAtOpenAi(), 'nothing an agent sent reached OpenAI');

        $save('allow');
        [, $answer, $raw] = self::call('agent', 'POST', '/agent-guard/check', $check);
        self::assertSame(['allow', true], [$answer['data']['decision'] ?? null, $answer['data']['may_run'] ?? null], $raw);
        [$status, $answer, $raw] = self::call('agent', 'POST', $target, ['target' => '33']);
        self::assertSame([200, 33_000_000], [$status, $answer['data']['record']['bidding_config']['target_micros'] ?? null], $raw);
        [$status, $answer, $raw] = self::call('agent', 'POST', $create, $spec + ['target' => '35']);
        self::assertSame([200, true, 'active', 35_000_000], [$status, $answer['data']['verified'] ?? null, $answer['data']['record']['status'] ?? null,
            $answer['data']['record']['bidding_config']['target_micros'] ?? null], $raw);
        $ran = self::writtenAtOpenAi();
        self::assertSame([...$before, '/v1/ad_groups/adgrp_201', '/v1/ad_groups'], $ran);

        [$status, $answer, $raw] = self::call('agent', 'POST', $create . '?staged=1', $spec + ['target' => '66']);
        self::assertSame(202, $status, $raw);
        $apply = '/staged-changes/' . rawurlencode((string) $answer['data']['change_id']) . '/apply';
        foreach ([[$target, ['target' => '66']], [$create, $spec + ['target' => '66']], [$create, ['status' => 'paused', 'target' => '66'] + $spec], [$apply, []]] as [$path, $body]) {
            [$status, $answer, $raw] = self::call('agent', 'POST', $path, $body);
            self::assertSame([403, 'guard_ask', ['step_too_big']], [$status, $answer['code'] ?? null, array_column($answer['details']['reasons'] ?? [], 'code')], "$path: $raw");
        }
        self::assertSame($ran, self::writtenAtOpenAi(), 'no bid over the step reached OpenAI');
        [, $answer, $raw] = self::call('full', 'GET', '/agent-guard/log?limit=5');
        self::assertEquals(array_fill(0, 4, [33, 66, 100]), array_map(static fn (array $e): array => [$e['from'], $e['to'], $e['change_pct']], array_slice($answer['data'], 0, 4)), $raw);
        [$status, $answer, $raw] = self::call('full', 'POST', $apply, []);
        self::assertSame([200, 66_000_000], [$status, $answer['data']['result']['record']['bidding_config']['target_micros'] ?? null], 'a person applies it: ' . $raw);
    }

    /**
     * What an agent copies, puts aside, proposes or gets no answer for does not raise a bid past the limits either:
     * its new ad groups count as changed, and a bid is judged from the one its source has when it goes live.
     */
    public function testAnAgentsCopiesAndProposalsRaiseNoBidPastTheLimits(): void
    {
        $connection = '/ad-connections/' . self::$connection;
        $target = static fn (string $id): string => "$connection/ad-groups/$id/target";
        $create = $connection . '/campaigns/cmpn_101/ad-groups';
        $spec = ['name' => 'Trail shoes', 'hints' => ['trail shoes'], 'theme' => 'trail', 'like_ad_group' => 'adgrp_201'];
        $person = static function (string $micros) use ($target): void {
            [$status, , $raw] = self::call('full', 'POST', $target('adgrp_201'), ['target' => $micros, 'switch_strategy' => true]);
            self::assertSame(200, $status, $raw);
        };
        $made = static function (array $body) use ($create): string {
            [$status, $answer, $raw] = self::call('agent', 'POST', $create, $body);
            self::assertSame(200, $status, $raw);

            return (string) $answer['data']['id'];
        };
        $staged = static function (string $path, array $body): string {
            [$status, $answer, $raw] = self::call('agent', 'POST', $path . '?staged=1', $body);
            self::assertSame(202, $status, $raw);

            return '/staged-changes/' . rawurlencode((string) $answer['data']['change_id']) . '/apply';
        };
        $asks = static function (string $code, string $path, array $body = []): void {
            [$status, $answer, $raw] = self::call('agent', 'POST', $path, $body);
            self::assertSame([403, 'guard_ask', [$code]], [$status, $answer['code'] ?? null, array_column($answer['details']['reasons'] ?? [], 'code')], "$path: $raw");
        };
        self::q('DELETE FROM 202_agent_guard_log WHERE user_id = ' . self::USER);
        $person('30');
        $policy = array_replace(Policy::starting('USD'), ['mode' => 'enforce', 'approval' => ['any_increase' => false, 'new_spend' => false], 'anomaly' => ['spend_multiple' => 0]]);
        [$status, , $raw] = self::call('full', 'PUT', '/agent-guard', ['enabled' => true, 'applies_to' => 'ai_connections', 'policy' => $policy]);
        self::assertSame(200, $status, $raw);

        // A chain of paused copies, each a step above the last.
        $first = $made(['target' => '34.50'] + $spec);
        $plain = $made(['name' => 'Trail shoes, a plain copy', 'like_ad_group' => $first] + $spec);
        foreach ([$first, $plain] as $id) {
            $higher = ['name' => 'Trail shoes, higher', 'like_ad_group' => $id, 'target' => '39.67'] + $spec;
            $asks('cooldown', $create, $higher);
            $asks('cooldown', $staged($create, $higher));
            $asks('cooldown', $target($id), ['target' => '39.67']);
            $asks('cooldown', "$connection/ad-groups/$id/activate");
        }

        // Another campaign's ad group is not copied, so the higher bid does not start again there. Nothing was made or counted.
        [, $before] = self::call('full', 'GET', '/agent-guard');
        [$status, $answer, $raw] = self::call('agent', 'POST', $connection . '/campaigns/cmpn_102/ad-groups', ['like_ad_group' => $first] + $spec);
        self::assertSame([422, ['like_ad_group']], [$status, array_keys($answer['field_errors'] ?? [])], $raw);
        [, $after] = self::call('full', 'GET', '/agent-guard');
        self::assertSame([2, 2], [$before['data']['status']['changes_24h'] ?? null, $after['data']['status']['changes_24h'] ?? null]);

        // Proposed at 30, applied after a person lowered the source to 5; the same sent directly.
        $apply = $staged($create, ['status' => 'active'] + $spec);
        $unchanged = $staged($create, ['name' => 'Trail shoes, proposed', 'status' => 'paused'] + $spec);
        $before = self::writtenAtOpenAi();
        [$status, $answer, $raw] = self::call('agent', 'POST', $unchanged, []);
        self::assertSame([200, 30_000_000], [$status, $answer['data']['result']['record']['bidding_config']['target_micros'] ?? null], $raw);
        $asks('cooldown', $target((string) $answer['data']['result']['id']), ['target' => '34.50']);
        $person('5');
        $asks('step_too_big', $apply);
        $asks('step_too_big', $create, ['status' => 'active', 'target' => '30'] + $spec);
        [, $answer, $raw] = self::call('full', 'GET', '/agent-guard/log?limit=2');
        self::assertEquals([[5, 30, 500], [5, 30, 500]], array_map(static fn (array $e): array => [$e['from'], $e['to'], $e['change_pct']], $answer['data']), $raw);

        // A copy put aside and turned on, or copied live, once the cooldown is over.
        self::q('UPDATE 202_agent_guard_log SET created_ms = created_ms - 90000000 WHERE user_id = ' . self::USER);
        foreach ([$first, $plain] as $id) {
            $asks('step_too_big', "$connection/ad-groups/$id/activate");
            $asks('step_too_big', $staged("$connection/ad-groups/$id/activate", []));
            $asks('step_too_big', $create, ['status' => 'active', 'like_ad_group' => $id] + $spec);
        }
        self::assertSame([...$before, '/v1/ad_groups', '/v1/ad_groups/adgrp_201'], self::writtenAtOpenAi(), 'only the unchanged proposal and the person\'s bid reached OpenAI');
        $person('30');
        [$status, $answer, $raw] = self::call('agent', 'POST', "$connection/ad-groups/$first/activate", []);
        self::assertSame([200, 'active'], [$status, $answer['data']['record']['status'] ?? null], 'the source allows it again: ' . $raw);

        // A create that landed and whose answer was lost: its id is unknown, so any raise may be that one's.
        self::q('DELETE FROM 202_agent_guard_log WHERE user_id = ' . self::USER);
        self::control('answer', 'POST', ['status' => 503, 'body' => '{}', 'path' => '/v1/ad_groups', 'lost' => 'POST']);
        $lost = ['name' => 'Trail shoes, lost', 'target' => '34.50'] + $spec;
        [$status, $answer, $raw] = self::call('agent', 'POST', $create, $lost);
        self::assertSame([502, 'unconfirmed'], [$status, $answer['details']['reason'] ?? null], $raw);
        $asks('state_unknown', $target($plain), ['target' => '35']);
        $made($lost);
        [, $answer, $raw] = self::call('full', 'GET', '/agent-guard');
        self::assertSame(2, $answer['data']['status']['changes_24h'] ?? null, $raw);
    }

    /** A template preview reads and sends nothing; the push says what it replaced. */
    public function testATemplatePreviewSendsNothing(): void
    {
        $path = '/ad-connections/' . self::$connection . '/campaigns/cmpn_101/template';
        [$status, $body, $raw] = self::call('full', 'POST', $path . '?dry_run=1', ['template' => 'a={ad_id}']);
        self::assertSame(200, $status, $raw);
        self::assertSame(['from' => null, 'to' => 'a={ad_id}'], $body['data']['change']['query_string_template'] ?? null, $raw);
        self::assertSame([], array_values(array_filter(self::sentToOpenAi(), static fn (array $r): bool => $r['method'] === 'POST')), 'a preview sends nothing');

        [$status, $body, $raw] = self::call('full', 'POST', $path, ['template' => 'a={ad_id}']);
        self::assertSame(200, $status, $raw);
        self::assertArrayHasKey('query_string_template', $body['data']['previous'] ?? [], $raw);
        self::assertSame(['a={ad_id}', null], [$body['data']['record']['query_string_template'] ?? false, $body['data']['previous']['query_string_template']], $raw);
    }

    /**
     * OpenAI adds oppref to the ad's URL itself and answers 400 to a template that sets it (the stand-in does too):
     * such a template is a 422 naming template, with nothing sent, and the generic one, sent with none given, is taken.
     */
    public function testATemplateSettingOpprefIs422AndTheGenericOneIsTaken(): void
    {
        $path = '/ad-connections/' . self::$connection . '/campaigns/cmpn_102/template';
        $before = count(self::sentToOpenAi());
        [$status, $body, $raw] = self::call('full', 'POST', $path, ['template' => 'utm_source=chatgpt&oppref={oppref}']);
        self::assertSame(422, $status, $raw);
        self::assertStringContainsString('OpenAI adds its click id (oppref)', (string) ($body['field_errors']['template'] ?? ''), $raw);
        self::assertCount($before, self::sentToOpenAi(), 'nothing reached OpenAI');

        [$status, $body, $raw] = self::call('full', 'POST', $path, []);
        self::assertSame(200, $status, $raw);
        self::assertSame(ChatGptAdsSource::TEMPLATE, $body['data']['record']['query_string_template'] ?? null, $raw);
    }
}
