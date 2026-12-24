<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use PHPUnit\Framework\TestCase;
use Prosper202\AgentGuard\Policy;
use Prosper202\Database\DataSeeder;
use Tests\Support\ScratchDir;

/**
 * POST /campaigns/setup through api/v3/index.php itself, served by `php -S`:
 * one request that writes five kinds of record is held to what each kind's own
 * POST is held to, the key's scopes and the AI agent limits, whether it is
 * sent, proposed or approved.
 *
 * Skips without a scratch database or a 202-config.php for the served tree.
 *
 * @group integration
 */
final class CampaignSetupServedIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const int USER = 6197;
    private const array TABLES = ['202_aff_networks', '202_ppc_networks', '202_ppc_accounts', '202_aff_campaigns', '202_landing_pages', '202_trackers'];

    /** Each key's scope; a label starting "AI: " is a connected assistant, which the limits hold. */
    private const array KEYS = [
        'ai' => ['AI: Claude', null],
        'plain' => ['script', null],
        'proposer' => ['proposer', 'read,stage'],
        'campaigns-proposer' => ['campaigns proposer', 'read,campaigns:stage'],
        'campaigns-writer' => ['campaigns writer', 'read,campaigns:write'],
        'setup-writer' => ['setup writer', 'read,campaigns:write,aff-networks:write,ppc-networks:write,ppc-accounts:write,trackers:write'],
        'campaigns-reader' => ['campaigns reader', 'campaigns:read'],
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
        self::$state = sys_get_temp_dir() . '/p202-setup-served-' . bin2hex(random_bytes(6));
        mkdir(self::$state, 0700);
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($probe, false);
        $port = (int) substr($name, strrpos($name, ':') + 1);
        fclose($probe);
        self::$log = (string) tempnam(sys_get_temp_dir(), 'p202srv');
        $env = getenv();
        $env['P202_SERVER_STATE_DIR'] = self::$state;
        self::$server = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' . self::$log, '-S', "127.0.0.1:$port", '-t', $root],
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
        if (self::$log !== '') {
            @unlink(self::$log);
        }
        ScratchDir::remove(self::$state);
        if (self::$db !== null) {
            self::cleanUp();
            self::$db->close();
            self::$db = null;
        }
    }

    protected function setUp(): void
    {
        self::requireScratch();
        self::q('DELETE v FROM 202_ppc_network_variables v JOIN 202_ppc_networks n ON n.ppc_network_id = v.ppc_network_id WHERE n.user_id = ' . self::USER);
        foreach (['202_agent_guard', '202_agent_guard_log', '202_postback_auth', ...self::TABLES] as $table) {
            self::q("DELETE FROM $table WHERE user_id = " . self::USER);
        }
    }

    private static function cleanUp(): void
    {
        self::q('DELETE v FROM 202_ppc_network_variables v JOIN 202_ppc_networks n ON n.ppc_network_id = v.ppc_network_id WHERE n.user_id = ' . self::USER);
        foreach (['202_agent_guard', '202_agent_guard_log', '202_postback_auth', '202_api_keys', '202_user_role', '202_users_pref', ...self::TABLES, '202_users'] as $table) {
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
        foreach (self::KEYS as $name => [$label, $scope]) {
            $key = bin2hex(random_bytes(32));
            self::q('INSERT INTO 202_api_keys (user_id, api_key, scope, label, created_at) VALUES (' . self::USER . ', '
                . self::str($key) . ', ' . ($scope === null ? 'NULL' : self::str($scope)) . ', ' . self::str($label) . ', ' . time() . ')');
            self::$keys[$name] = $key;
        }
    }

    /** @return array{0: int, 1: array<string, mixed>, 2: string} status, body, and the raw body with the server's log */
    private static function request(string $method, string $path, string $key, ?array $body = null, string ...$headers): array
    {
        $ch = curl_init(self::$base . '/api/v3' . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*',
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . self::$keys[$key], ...$headers]]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, (string) json_encode($body));
        }
        $raw = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $decoded = json_decode($raw, true);

        return [$status, is_array($decoded) ? $decoded : [], $raw . "\nserver log:\n" . (string) @file_get_contents(self::$log)];
    }

    /** @param array<string, string> $actions the policy's action for a tool of one area (`trackers.write`) */
    private static function limits(array $actions): void
    {
        $policy = Policy::starting('USD');
        $policy['mode'] = 'enforce';
        foreach ($actions as $tool => $action) {
            $policy['tools'][$tool] = ['kind' => 'other', 'action' => $action];
        }
        [$status, , $raw] = self::request('PUT', '/agent-guard', 'plain', ['enabled' => true, 'applies_to' => 'ai_connections', 'policy' => $policy]);
        self::assertSame(200, $status, $raw);
    }

    /** @return array<string, mixed> */
    private static function body(): array
    {
        return [
            'aff_network' => ['aff_network_name' => 'New category'],
            'campaign' => ['aff_campaign_name' => 'New offer', 'aff_campaign_url' => 'https://offer.example/?s=[[subid]]', 'aff_campaign_payout' => 12.5],
            'landing_page' => ['landing_page_nickname' => 'New page', 'landing_page_url' => 'https://lp.example/a'],
        ];
    }

    private static function records(): int
    {
        $count = 0;
        foreach (self::TABLES as $table) {
            $count += (int) self::$db->query("SELECT COUNT(*) FROM $table WHERE user_id = " . self::USER)->fetch_row()[0];
        }

        return $count;
    }

    /** @return list<array<string, mixed>> the limits' log, oldest first */
    private static function decisions(): array
    {
        [$status, $body, $raw] = self::request('GET', '/agent-guard/log?limit=50', 'plain');
        self::assertSame(200, $status, $raw);

        return array_reverse($body['data']);
    }

    /** @return array<string, array{string}> */
    public static function parts(): array
    {
        return ['the category' => ['aff-networks'], 'the offer' => ['campaigns'], 'the landing page' => ['landing-pages'], 'the tracker' => ['trackers']];
    }

    /** @dataProvider parts */
    public function testAnAgentRefusedOneKindOfRecordCannotMakeItThroughASetup(string $area): void
    {
        self::limits([$area . '.write' => 'deny']);

        foreach (['', '?staged=1'] as $query) {
            [$status, $body, $raw] = self::request('POST', '/campaigns/setup' . $query, 'ai', self::body());
            self::assertSame([403, 'guard_denied'], [$status, $body['code'] ?? null], $raw);
        }
        self::assertSame(0, self::records());
        foreach (self::decisions() as $entry) {
            self::assertFalse((bool) $entry['executed'], 'nothing was made, so nothing counts as a change: ' . json_encode($entry));
        }

        self::limits([]);
        [$status, , $raw] = self::request('POST', '/campaigns/setup', 'ai', self::body());
        self::assertSame(201, $status, $raw);
        self::assertSame(4, self::records());
        [$status, , $raw] = self::request('POST', '/campaigns/setup', 'ai', self::body());
        self::assertSame(201, $status, 'the limits\' lock was given back: ' . $raw);
    }

    public function testAnAgentCannotApplyASetupWithARecordItMustAskFor(): void
    {
        self::limits(['trackers.write' => 'ask']);

        [$status, $body, $raw] = self::request('POST', '/campaigns/setup', 'ai', self::body());
        self::assertSame([403, 'guard_ask'], [$status, $body['code'] ?? null], $raw);
        [$status, $body, $raw] = self::request('POST', '/campaigns/setup?staged=1', 'ai', self::body());
        self::assertSame(202, $status, $raw);
        $apply = '/staged-changes/' . rawurlencode((string) $body['data']['change_id']) . '/apply';
        [$status, $body, $raw] = self::request('POST', $apply, 'ai');
        self::assertSame([403, 'guard_ask'], [$status, $body['code'] ?? null], $raw);
        self::assertSame(0, self::records());

        [$status, , $raw] = self::request('POST', $apply, 'plain');
        self::assertSame(200, $status, $raw);
        self::assertSame(4, self::records());
    }

    public function testAProposeOnlyKeysProposalCarriesThePreviewAndABadOneIsRefused(): void
    {
        [$status, $body, $raw] = self::request('POST', '/campaigns/setup?staged=1', 'proposer', self::body());
        self::assertSame(202, $status, $raw);
        self::assertSame(['aff_network', 'campaign', 'landing_page', 'tracker'], $body['data']['preview']['would_create'] ?? null, $raw);

        $bad = self::body();
        $bad['landing_page']['landing_page_url'] = '';
        [$status, $body, $raw] = self::request('POST', '/campaigns/setup?staged=1', 'proposer', $bad);
        self::assertSame(422, $status, $raw);
        self::assertArrayHasKey('landing_page.landing_page_url', $body['field_errors'] ?? [], $raw);
        self::assertSame(0, self::records());
    }

    public function testAKeyForOneKindOfRecordNeitherMakesNorProposesNorApprovesTheOthers(): void
    {
        [$status, , $raw] = self::request('POST', '/campaigns/setup', 'campaigns-writer', self::body());
        self::assertSame(403, $status, $raw);
        self::assertStringContainsString("requires 'aff-networks:write'", $raw);
        [$status, , $raw] = self::request('POST', '/campaigns/setup?staged=1', 'campaigns-proposer', self::body());
        self::assertSame(403, $status, $raw);
        self::assertStringContainsString("requires 'aff-networks:stage'", $raw);

        [$status, $body, $raw] = self::request('POST', '/campaigns/setup?staged=1', 'proposer', self::body());
        self::assertSame(202, $status, $raw);
        [$status, , $raw] = self::request('POST', '/staged-changes/' . rawurlencode((string) $body['data']['change_id']) . '/apply', 'campaigns-writer');
        self::assertSame(403, $status, $raw);
        self::assertStringContainsString("requires 'aff-networks:write'", $raw);
        self::assertSame(0, self::records());
    }

    /** @return array<string, mixed> */
    private static function templated(): array
    {
        return ['template' => ['source' => 'google', 'network' => 'mylead'],
            'campaign' => ['aff_campaign_name' => 'New offer', 'aff_campaign_url' => 'https://offer.example/x', 'aff_campaign_payout' => 12.5]];
    }

    private const string POSTBACK = 'gpb.php?amount=[payout_decimal]&subid=[ml_sub1]&txid=[transaction_id]';

    private static function storedTokens(): int
    {
        return (int) self::$db->query('SELECT COUNT(*) FROM 202_postback_auth WHERE token_sealed IS NOT NULL AND user_id = ' . self::USER)->fetch_row()[0];
    }

    /** Everything the server keeps in files: idempotency records, proposals, the change feed. */
    private static function kept(): string
    {
        $all = '';
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::$state, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $all .= (string) file_get_contents((string) $file);
        }

        return $all;
    }

    public function testTheTemplatesCarryThePostbackTokenOnlyForAKeyThatMayWriteConversions(): void
    {
        [$status, $body, $raw] = self::request('GET', '/setup/templates', 'setup-writer');
        self::assertSame(200, $status, $raw);
        self::assertStringNotContainsString('p202_token=', $raw);
        self::assertStringEndsWith(self::POSTBACK, array_column($body['data']['networks'], 'postback_url', 'key')['mylead']);
        self::assertStringContainsString('conversions:write', $body['data']['postback_urls_incomplete']);
        self::assertSame(0, self::storedTokens(), 'a read makes no token either');

        [$status, $body, $raw] = self::request('GET', '/setup/templates', 'plain');
        self::assertSame(200, $status, $raw);
        self::assertMatchesRegularExpression('/&p202_token=[0-9a-f]{32}$/', $body['data']['networks'][0]['postback_url']);
        self::assertNull($body['data']['postback_urls_incomplete']);

        [$status, , $raw] = self::request('GET', '/setup/templates', 'campaigns-reader');
        self::assertSame(403, $status, $raw);
        self::assertStringContainsString("requires 'setup:read'", $raw);
        self::assertSame(422, self::request('GET', '/setup/templates?source=google', 'plain')[0]);
    }

    public function testATemplatedSetupAnswersThePostbackUrlAndKeepsNoTokenInItsIdempotencyRecord(): void
    {
        $key = 'Idempotency-Key: ' . bin2hex(random_bytes(8));
        [$status, $first, $raw] = self::request('POST', '/campaigns/setup', 'plain', self::templated(), $key);
        self::assertSame(201, $status, $raw);
        self::assertSame(['aff_network', 'ppc_network', 'ppc_account', 'campaign', 'tracker'], $first['data']['created'], $raw);
        self::assertStringContainsString('&campaign_id={campaignid}', $first['data']['link']['direct_url']);
        self::assertMatchesRegularExpression('#' . preg_quote(self::POSTBACK, '#') . '&p202_token=[0-9a-f]{32}$#', $first['data']['postback']['url']);

        [$status, $again, $raw] = self::request('POST', '/campaigns/setup', 'plain', self::templated(), $key);
        self::assertSame(201, $status, $raw);
        self::assertTrue($again['idempotent_replay'] ?? false, $raw);
        self::assertSame($first['data'], $again['data'], 'the replay answers the URL too');
        self::assertSame(5, self::records());

        $kept = self::kept();
        self::assertStringContainsString('ml_sub1', $kept, 'the record is where this looks');
        self::assertStringNotContainsString(substr($first['data']['postback']['url'], -32), $kept);
    }

    public function testAKeyThatMayNotWriteConversionsMakesTheCampaignWithoutTheToken(): void
    {
        foreach (['?dry_run=1' => 200, '' => 201] as $query => $expected) {
            [$status, $body, $raw] = self::request('POST', '/campaigns/setup' . $query, 'setup-writer', self::templated());
            self::assertSame($expected, $status, $raw);
            self::assertStringEndsWith(self::POSTBACK, $body['data']['postback']['url']);
            self::assertNotNull($body['data']['postback']['incomplete']);
        }
        self::assertSame(0, self::storedTokens());
    }

    public function testAProposalNeverHoldsNorAnswersTheToken(): void
    {
        self::request('GET', '/setup/templates', 'plain');
        self::assertSame(1, self::storedTokens());
        [$status, $body, $raw] = self::request('POST', '/campaigns/setup?staged=1', 'plain', self::templated());
        self::assertSame(202, $status, $raw);
        self::assertStringNotContainsString('p202_token', $raw);
        self::assertStringEndsWith(self::POSTBACK, $body['data']['preview']['postback']['url'], $raw);
        [$status, , $raw] = self::request('POST', '/staged-changes/' . rawurlencode((string) $body['data']['change_id']) . '/apply', 'plain');
        self::assertSame(200, $status, $raw);
        self::assertStringContainsString('proposed and then approved', $raw);
        self::assertStringNotContainsString('p202_token=', $raw . self::kept());
        self::assertSame(5, self::records());
    }

    public function testATemplatesPartsAreHeldToTheirOwnScopesAndLimits(): void
    {
        self::limits(['ppc-networks.write' => 'deny']);
        [$status, $body, $raw] = self::request('POST', '/campaigns/setup', 'ai', self::templated());
        self::assertSame([403, 'guard_denied'], [$status, $body['code'] ?? null], $raw);
        [$status, , $raw] = self::request('POST', '/campaigns/setup', 'campaigns-writer', ['template' => ['source' => 'google'], 'campaign' => 1]);
        self::assertSame(403, $status, $raw);
        self::assertStringContainsString("requires 'ppc-networks:write'", $raw);
        self::assertSame(0, self::records());
    }

    /** A Campaign manager adds variables in Setup › Traffic Sources and through POST /ppc-networks/{id}/variables, so also here. */
    public function testACampaignManagerMaySendVariablesOfItsOwn(): void
    {
        self::q('UPDATE 202_user_role SET role_id = 3 WHERE user_id = ' . self::USER);
        try {
            $own = ['ppc_network' => ['variables' => [['name' => 'a', 'parameter' => 'a', 'placeholder' => '{a}']]]] + self::templated();
            foreach (['?dry_run=1' => 200, '?staged=1' => 202] as $query => $expected) {
                [$status, , $raw] = self::request('POST', '/campaigns/setup' . $query, 'plain', $own);
                self::assertSame($expected, $status, $query . $raw);
            }
            self::assertSame(0, self::records());
            [$status, $body, $raw] = self::request('POST', '/campaigns/setup', 'plain', $own);
            self::assertSame(201, $status, $raw);
            self::assertSame(['{a}'], array_column($body['data']['ppc_network']['variables'], 'placeholder'), $raw);
        } finally {
            self::q('UPDATE 202_user_role SET role_id = 1 WHERE user_id = ' . self::USER);
        }
    }
}
