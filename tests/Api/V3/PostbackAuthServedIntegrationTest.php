<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\SetupCodeController;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\DataSeeder;

/**
 * The postback token and signing secret through api/v3/index.php itself,
 * served by `php -S` over the scratch database, with real API keys: a key
 * that may only read conversions is given neither credential (they record
 * and reverse conversions), nothing is minted for it, and its postback code
 * comes without the token; a key with conversions:write gets both. A
 * rotation sent again under its Idempotency-Key answers the first rotation
 * instead of making another, and the recorded answer keeps no credential.
 *
 * @group integration
 */
final class PostbackAuthServedIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 3971;
    /** The account whose postbacks USER may not reach. */
    private const OTHER = 3972;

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
            self::$db = null; // no config for the served tree: skipped, as without a database

            return;
        }
        self::seed();

        self::$state = sys_get_temp_dir() . '/p202-served-state-' . bin2hex(random_bytes(6));
        mkdir(self::$state, 0700);
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($probe, false);
        $port = (int) substr($name, strrpos($name, ':') + 1);
        fclose($probe);
        self::$log = (string) tempnam(sys_get_temp_dir(), 'p202srv');
        $env = getenv();
        $env['P202_SERVER_STATE_DIR'] = self::$state;
        self::$server = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' . self::$log,
                '-S', "127.0.0.1:$port", '-t', $root],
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
        self::q('DELETE FROM 202_postback_auth WHERE user_id = ' . self::USER);
        self::forgetPostbacks();
    }

    private static function forgetPostbacks(): void
    {
        foreach (['202_saved_postbacks', '202_integration_secrets', '202_integration_secret_events', '202_inbound_log'] as $table) {
            self::q("DELETE FROM $table WHERE user_id IN (" . self::USER . ', ' . self::OTHER . ')');
        }
    }

    private static function cleanUp(): void
    {
        self::forgetPostbacks();
        self::q('DELETE FROM 202_api_keys WHERE user_id = ' . self::USER);
        self::q('DELETE FROM 202_user_role WHERE user_id = ' . self::USER);
        self::q('DELETE FROM 202_users_pref WHERE user_id = ' . self::USER);
        self::q('DELETE FROM 202_users WHERE user_id = ' . self::USER);
        self::q('DELETE FROM 202_postback_auth WHERE user_id = ' . self::USER);
    }

    private static function seed(): void
    {
        self::cleanUp();
        $seeder = new DataSeeder(self::requireScratch());
        $seeder->seedRoles();
        $seeder->seedPermissions();
        $seeder->seedRolePermissions();
        self::user(self::USER);
        self::q('INSERT INTO 202_users_pref SET user_id = ' . self::USER);
        self::q('INSERT INTO 202_user_role (user_id, role_id) VALUES (' . self::USER . ', 1)');
        foreach (['read' => 'read', 'conversions_read' => 'conversions:read', 'write' => 'conversions:write'] as $name => $scope) {
            $key = bin2hex(random_bytes(32));
            self::q('INSERT INTO 202_api_keys (user_id, api_key, scope, created_at) VALUES (' . self::USER . ', '
                . self::str($key) . ', ' . self::str($scope) . ', ' . time() . ')');
            self::$keys[$name] = $key;
        }
    }

    /**
     * @param array<string, mixed>|null $body
     * @param list<string> $headers
     * @return array{0: int, 1: array<string, mixed>, 2: string} status, decoded body, raw body
     */
    private static function request(string $method, string $path, string $key, ?array $body = null, array $headers = []): array
    {
        $ch = curl_init(self::$base . '/api/v3' . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json', 'Authorization: Bearer ' . $key], $headers)]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, (string) json_encode($body));
        }
        $raw = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $decoded = json_decode($raw, true);

        return [$status, is_array($decoded) ? $decoded : [], $raw];
    }

    private function context(string $raw): string
    {
        return $raw . "\nserver log:\n" . (string) @file_get_contents(self::$log);
    }

    private static function stored(): ?string
    {
        $row = self::$db->query('SELECT token_sealed FROM 202_postback_auth WHERE user_id = ' . self::USER)->fetch_row();

        return $row === null ? null : (string) $row[0];
    }

    public function testAKeyThatMayOnlyReadConversionsIsGivenNoCredential(): void
    {
        foreach (['read' => 'conversions:write', 'conversions_read' => 'conversions:write'] as $name => $scope) {
            [$status, $body, $raw] = self::request('GET', '/conversions/postback-auth', self::$keys[$name]);
            self::assertSame(403, $status, $name . ': ' . $this->context($raw));
            self::assertSame('insufficient_scope', $body['code'] ?? null, $raw);
            self::assertSame($scope, $body['required_scope'] ?? null, $raw);
            foreach ([['PUT', '/conversions/postback-auth', ['mode' => 'off']], ['POST', '/conversions/postback-auth/rotate', []]] as [$method, $path, $payload]) {
                [$status, , $raw] = self::request($method, $path, self::$keys[$name], $payload);
                self::assertSame(403, $status, "$name $method $path: $raw");
            }

            [$status, $body, $raw] = self::request('GET', '/conversions/postback-code?subid=%7Baff_sub%7D', self::$keys[$name]);
            self::assertSame(200, $status, $name . ': ' . $this->context($raw));
            self::assertNull($body['data']['postback_token'], $raw);
            self::assertSame(SetupCodeController::TOKEN_WITHHELD, $body['data']['postback_token_withheld']);
            self::assertStringNotContainsString('p202_token=', $raw);
            self::assertNull(self::stored(), "$name: nothing was minted");
        }

        // Once the account has credentials, they are still withheld.
        [$status, $body, $raw] = self::request('GET', '/conversions/postback-auth', self::$keys['write']);
        self::assertSame(200, $status, $this->context($raw));
        $token = (string) $body['data']['token'];
        $secret = (string) $body['data']['signing_secret'];
        self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $token);
        foreach (['read', 'conversions_read'] as $name) {
            [, , $raw] = self::request('GET', '/conversions/postback-code', self::$keys[$name]);
            self::assertStringNotContainsString($token, $raw, $name);
            self::assertStringNotContainsString($secret, $raw, $name);
        }
    }

    public function testAKeyThatMayWriteConversionsGetsTheTokenInItsUrls(): void
    {
        [$status, $body, $raw] = self::request('GET', '/conversions/postback-code?subid=%7Baff_sub%7D', self::$keys['write']);
        self::assertSame(200, $status, $this->context($raw));
        $token = (string) $body['data']['postback_token'];
        self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $token, $raw);
        self::assertNull($body['data']['postback_token_withheld']);
        self::assertStringEndsWith('gpb.php?amount=&subid={aff_sub}&p202_token=' . $token, $body['data']['simple']['postback_url']);
        [$status, $body, $raw] = self::request('GET', '/conversions/postback-auth', self::$keys['write']);
        self::assertSame(200, $status, $this->context($raw));
        self::assertSame($token, $body['data']['token']);
    }

    public function testARotationSentAgainUnderItsIdempotencyKeyIsNotMadeTwice(): void
    {
        [, $start] = self::request('GET', '/conversions/postback-auth', self::$keys['write']);
        $original = (string) $start['data']['token'];
        $idempotency = ['Idempotency-Key: rotate-' . bin2hex(random_bytes(6))];
        $body = ['credential' => 'token', 'grace_hours' => 0];

        [$status, $first, $raw] = self::request('POST', '/conversions/postback-auth/rotate', self::$keys['write'], $body, $idempotency);
        self::assertSame(200, $status, $this->context($raw));
        $rotated = (string) $first['data']['token'];
        self::assertNotSame($original, $rotated);
        $sealed = self::stored();

        [$status, $again, $raw] = self::request('POST', '/conversions/postback-auth/rotate', self::$keys['write'], $body, $idempotency);
        self::assertSame(200, $status, $this->context($raw));
        self::assertTrue($again['idempotent_replay'] ?? null, $raw);
        self::assertSame($rotated, $again['data']['token'], 'the first rotation\'s token, not a second one');
        self::assertSame($first['data']['token_created_at'], $again['data']['token_created_at']);
        self::assertSame($sealed, self::stored(), 'nothing was written again');

        exec('grep -rl ' . escapeshellarg($rotated) . ' ' . escapeshellarg(self::$state) . ' 2>/dev/null', $found);
        self::assertSame([], $found, 'the recorded answer keeps no credential');

        [$status, $other, $raw] = self::request('POST', '/conversions/postback-auth/rotate', self::$keys['write'], $body,
            ['Idempotency-Key: rotate-' . bin2hex(random_bytes(6))]);
        self::assertSame(200, $status, $raw);
        self::assertNotSame($rotated, $other['data']['token'], 'a new key rotates again');
    }

    public function testARotationReplacesCredentialsWhoseKeyWasLost(): void
    {
        [, $start] = self::request('GET', '/conversions/postback-auth', self::$keys['write']);
        $key = (string) self::$db->query("SELECT secret_value FROM 202_deployment_secrets WHERE secret_name = 'postback_token'")->fetch_row()[0];
        self::q("DELETE FROM 202_deployment_secrets WHERE secret_name = 'postback_token'");
        try {
            [$status, $body, $raw] = self::request('POST', '/conversions/postback-auth/rotate', self::$keys['write'], ['grace_hours' => 24]);
            self::assertSame(200, $status, $this->context($raw));
            self::assertSame(['token', 'signing_secret'], $body['data']['recovered']['credentials'], $raw);
            self::assertTrue($body['data']['recovered']['key_recreated']);
            self::assertStringContainsString('stopped working', $body['data']['recovered']['message']);
            self::assertNull($body['data']['previous_token_valid_until'], 'an old token that cannot be read is not kept');
            self::assertNotSame($start['data']['signing_secret'], $body['data']['signing_secret']);
        } finally {
            self::q("DELETE FROM 202_deployment_secrets WHERE secret_name = 'postback_token'");
            self::q("INSERT INTO 202_deployment_secrets SET secret_name = 'postback_token', secret_value = " . self::str($key)
                . ', created_at = 0');
        }
    }

    // ── saved postbacks ──────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function made(string $name, ?string $mode = null): array
    {
        [$status, $body, $raw] = self::request('POST', '/conversions/postbacks', self::$keys['write'], ['name' => $name] + ($mode === null ? [] : ['mode' => $mode]));
        self::assertSame(201, $status, $this->context($raw));

        return $body['data'];
    }

    public function testASavedPostbackIsMadeReadChangedRotatedAndDeleted(): void
    {
        $key = self::$keys['write'];
        self::request('PUT', '/conversions/postback-auth', $key, ['mode' => 'signed']);
        $one = $this->made('Network one');
        self::assertSame(['Network one', 'signed', false], [$one['name'], $one['mode'], $one['mode_set_individually']], 'the account\'s mode');
        self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $one['token']);
        $two = $this->made('Network two', 'token');
        self::assertTrue($two['mode_set_individually']);

        [, $list, $raw] = self::request('GET', '/conversions/postbacks', $key);
        self::assertSame([$one['postback_id'], $two['postback_id']], array_column($list['data'], 'postback_id'));
        foreach ([$one, $two] as $p) {
            self::assertStringNotContainsString($p['token'], $raw, 'the list carries no credential');
            self::assertStringNotContainsString($p['signing_secret'], $raw);
        }

        $path = '/conversions/postbacks/' . $one['postback_id'];
        [$status, $body, $raw] = self::request('POST', $path . '/rotate', $key, ['credential' => 'signing_secret', 'grace_hours' => 2]);
        self::assertSame(200, $status, $this->context($raw));
        self::assertNotSame($one['signing_secret'], $body['data']['signing_secret']);
        self::assertSame($one['token'], $body['data']['token'], 'the token is not touched');
        self::assertIsInt($body['data']['previous_signing_secret_valid_until']);
        self::assertSame($two, self::request('GET', '/conversions/postbacks/' . $two['postback_id'], $key)[1]['data'], 'nor the other postback');

        [$status, $body, $raw] = self::request('PUT', $path, $key, ['name' => 'Renamed', 'mode' => 'off']);
        self::assertSame(200, $status, $this->context($raw));
        self::assertSame(['Renamed', 'off', true], [$body['data']['name'], $body['data']['mode'], $body['data']['mode_set_individually']]);

        [$status, $body, $raw] = self::request('GET', '/conversions/postback-code?postback_id=' . $one['postback_id'], $key);
        self::assertSame(200, $status, $this->context($raw));
        self::assertStringEndsWith('gpb.php?amount=&subid=&p202_postback=' . $one['public_id'] . '&p202_token=' . $one['token'], $body['data']['simple']['postback_url']);
        self::assertSame(['off', $one['postback_id']], [$body['data']['postback_auth_mode'], $body['data']['postback_id']]);

        [$status, $body, $raw] = self::request('DELETE', $path . '?dry_run=1', $key);
        self::assertSame([200, 'Renamed'], [$status, $body['data']['record']['name'] ?? null], $this->context($raw));
        self::assertSame(200, self::request('GET', $path, $key)[0], 'a preview removes nothing');
        self::assertContains(self::request('DELETE', $path, $key)[0], [200, 204]);
        foreach ([['GET', $path], ['DELETE', $path], ['PUT', $path], ['POST', $path . '/rotate'], ['GET', $path . '/readiness']] as [$method, $gone]) {
            self::assertSame(404, self::request($method, $gone, $key, $method === 'PUT' ? ['name' => 'x'] : null)[0], "$method $gone");
        }
    }

    public function testSavedPostbacksAskForConversionsWriteAndTheAccountsOwn(): void
    {
        $one = $this->made('Mine');
        $theirs = (new \Prosper202\Conversion\PostbackAuth\SavedPostbackStore(new \Prosper202\Database\Connection(self::$db)))
            ->create(self::OTHER, 'Theirs', null, null, 'page', time());
        $path = '/conversions/postbacks';
        $routes = [['GET', '', null], ['POST', '', ['name' => 'x']], ['POST', '/apply-mode', []], ['GET', '/%d', null], ['PUT', '/%d', ['name' => 'x']],
            ['DELETE', '/%d', null], ['DELETE', '/%d?dry_run=1', null], ['GET', '/%d/readiness', null], ['POST', '/%d/rotate', []]];
        foreach ($routes as [$method, $route, $body]) {
            foreach (['read', 'conversions_read'] as $name) {
                [$status, $answer, $raw] = self::request($method, $path . sprintf($route, $one['postback_id']), self::$keys[$name], $body);
                self::assertSame([403, 'conversions:write'], [$status, $answer['required_scope'] ?? null], "$name $method $route: $raw");
            }
            if (str_contains($route, '%d')) {
                [$status, , $raw] = self::request($method, $path . sprintf($route, $theirs->id), self::$keys['write'], $body);
                self::assertSame(404, $status, "$method $route of another account: $raw");
                self::assertStringNotContainsString('Theirs', $raw);
            }
        }
        [$status, $answer] = self::request('GET', '/conversions/postback-code?postback_id=' . $theirs->id, self::$keys['write']);
        self::assertSame(422, $status);
        self::assertArrayHasKey('postback_id', $answer['field_errors'] ?? $answer['errors'] ?? []);
        self::assertSame(422, self::request('GET', '/conversions/postback-code?postback_id=' . $one['postback_id'], self::$keys['read'])[0]);
        $headers = ['X-P202-Skip-Initialization: 1'];
        $code = '/conversions/postback-code?postback_id=';
        $mine = $code . $one['postback_id'];
        self::assertSame(422, self::request('GET', $code . $theirs->id, self::$keys['write'], null, $headers)[0]);
        self::assertSame(422, self::request('GET', $mine, self::$keys['read'], null, $headers)[0]);
        [$status, $body] = self::request('GET', $mine, self::$keys['write'], null, $headers);
        self::assertSame(200, $status);
        self::assertSame($one['token'], $body['data']['postback_token']);
        self::assertSame(422, self::request('POST', $path . '/apply-mode', self::$keys['write'], ['override_ids' => [$theirs->id]])[0]);

        // The page's permission too: a role without it is refused with the scope.
        $role = (int) self::$db->query("SELECT role_id FROM 202_roles WHERE role_id NOT IN (SELECT rp.role_id FROM 202_role_permission rp"
            . " INNER JOIN 202_permissions p ON p.permission_id = rp.permission_id WHERE p.permission_description = 'access_to_api_integrations') ORDER BY role_id LIMIT 1")->fetch_row()[0];
        self::assertGreaterThan(0, $role);
        self::q('UPDATE 202_user_role SET role_id = ' . $role . ' WHERE user_id = ' . self::USER);
        try {
            foreach ($routes as [$method, $route, $body]) {
                [$status, $answer, $raw] = self::request($method, $path . sprintf($route, $one['postback_id']), self::$keys['write'], $body);
                self::assertSame(403, $status, "$method $route: $raw");
                self::assertStringContainsString('access_to_api_integrations', $raw);
            }
        } finally {
            self::q('UPDATE 202_user_role SET role_id = 1 WHERE user_id = ' . self::USER);
        }
    }

    public function testMalformedBodiesAreRefusedByField(): void
    {
        $one = $this->made('One');
        $path = '/conversions/postbacks';
        $id = '/' . $one['postback_id'];
        foreach ([
            ['POST', '', [], 'name'], ['POST', '', ['name' => 5], 'name'], ['POST', '', ['name' => ' '], 'name'], ['POST', '', ['name' => 'ONE'], 'name'],
            ['POST', '', ['name' => 'x', 'mode' => null], 'mode'], ['POST', '', ['name' => 'x', 'mode' => 'Token'], 'mode'], ['POST', '', ['name' => 'x', 'token' => 'y'], 'token'],
            ['PUT', $id, [], 'name'], ['PUT', $id, ['name' => null], 'name'], ['PUT', $id, ['public_id' => 'x'], 'public_id'],
            ['POST', $id . '/rotate', ['credential' => 'secret'], 'credential'], ['POST', $id . '/rotate', ['grace_hours' => '1'], 'grace_hours'],
            ['POST', '/apply-mode', ['override_ids' => null], 'override_ids'], ['POST', '/apply-mode', ['override_ids' => ['1']], 'override_ids'],
            ['POST', '/apply-mode', ['overide_ids' => [1]], 'overide_ids'],
        ] as [$method, $route, $body, $field]) {
            [$status, $answer, $raw] = self::request($method, $path . $route, self::$keys['write'], $body);
            self::assertSame(422, $status, $this->context($raw));
            self::assertArrayHasKey($field, $answer['field_errors'] ?? $answer['errors'] ?? [], $raw);
        }
        self::assertSame(422, self::request('POST', $path . '?dry_run=1', self::$keys['write'], ['name' => 'x'])[0], 'a create has no preview');
        self::assertSame(422, self::request('GET', '/conversions/inbound-log?postback_id=x', self::$keys['write'])[0]);
        self::assertSame(['One'], array_column(self::request('GET', $path, self::$keys['write'])[1]['data'], 'name'), 'nothing was made or changed');
    }

    public function testApplyToAllPreviewsThenChangesOnlyWhatFollowsTheAccount(): void
    {
        $key = self::$keys['write'];
        $follows = $this->made('Follows');
        $own = $this->made('Own', 'off');
        self::request('PUT', '/conversions/postback-auth', $key, ['mode' => 'signed']);
        $path = '/conversions/postbacks/apply-mode';
        foreach ([['?dry_run=1', 'token'], ['', 'signed']] as [$query, $after]) {
            [$status, $body, $raw] = self::request('POST', $path . $query, $key, []);
            self::assertSame(200, $status, $this->context($raw));
            self::assertSame([$query !== '', 'signed'], [$body['data']['dry_run'], $body['data']['mode']]);
            self::assertSame([[$follows['postback_id']], [$own['postback_id']]],
                [array_column($body['data']['changed'], 'postback_id'), array_column($body['data']['left_alone'], 'postback_id')]);
            self::assertSame([$after, 'off'], array_column(self::request('GET', '/conversions/postbacks', $key)[1]['data'], 'mode'));
        }
        self::request('POST', $path, $key, ['override_ids' => [$own['postback_id']]]);
        self::assertSame(['signed', 'signed'], array_column(self::request('GET', '/conversions/postbacks', $key)[1]['data'], 'mode'));
    }

    public function testModeAccountTakesTheAccountsModeAgain(): void
    {
        $key = self::$keys['write'];
        $account = self::request('GET', '/conversions/postback-auth', $key)[1]['data']['mode'];
        $other = $account === 'off' ? 'signed' : 'off';
        foreach ([$this->made('Made so', 'account'), $this->made('Own', $other)] as $i => $one) {
            self::assertSame($i === 0 ? [$account, false] : [$other, true], [$one['mode'], $one['mode_set_individually']]);
            [$status, $body, $raw] = self::request('PUT', '/conversions/postbacks/' . $one['postback_id'], $key, ['mode' => 'account']);
            self::assertSame(200, $status, $raw);
            self::assertSame([$account, false], [$body['data']['mode'], $body['data']['mode_set_individually']]);
        }
        self::assertSame(422, self::request('PUT', '/conversions/postback-auth', $key, ['mode' => 'account'])[0], 'the account has no other to follow');
    }

    public function testACreateSentAgainUnderItsIdempotencyKeyMakesOneAndKeepsNoCredential(): void
    {
        $idempotency = ['Idempotency-Key: create-' . bin2hex(random_bytes(6))];
        [$status, $first, $raw] = self::request('POST', '/conversions/postbacks', self::$keys['write'], ['name' => 'Once'], $idempotency);
        self::assertSame(201, $status, $this->context($raw));
        [$status, $again, $raw] = self::request('POST', '/conversions/postbacks', self::$keys['write'], ['name' => 'Once'], $idempotency);
        self::assertSame([201, true], [$status, $again['idempotent_replay'] ?? null], $raw);
        self::assertSame($first['data'], $again['data']);
        self::assertCount(1, self::request('GET', '/conversions/postbacks', self::$keys['write'])[1]['data']);
        foreach (['token', 'signing_secret'] as $credential) {
            exec('grep -rl ' . escapeshellarg($first['data'][$credential]) . ' ' . escapeshellarg(self::$state) . ' 2>/dev/null', $found);
            self::assertSame([], $found, 'the recorded answer keeps no ' . $credential);
        }
    }
}
