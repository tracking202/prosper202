<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Support\AiConnect;
use Api\V3\Support\LicenceProof;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\DataSeeder;
use Prosper202\User\ApiKeyStore;

/**
 * POST /connect/licence-proof through api/v3/index.php, served by `php -S`
 * over the scratch database: the proof is for the key that asks, its own
 * user and access, and the address it was approved at, and everything else
 * is refused without one.
 *
 * @group integration
 */
final class LicenceProofServedIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const SETUP_USER = 3961;
    private const VIEWER = 3962;
    private const LICENCE_KEY = 'Served-Proof-Key-0123456789';
    /** landing-pages is the area every release's connections hold; 1.9.78 had no maxx area. */
    private const SCOPE_1978 = 'reports:read,campaigns:write,trackers:write,landing-pages:write';

    /** @var resource|null */
    private static $server = null;
    private static string $base = '';
    private static string $log = '';
    private static string $state = '';
    /** @var array<string, string> */
    private static array $keys = [];
    private static bool $ownerPrefMade = false;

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
        self::seed();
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

    private static function cleanUp(): void
    {
        foreach (['202_api_keys', '202_user_role', '202_users_pref', '202_users'] as $table) {
            self::q("DELETE FROM $table WHERE user_id IN (" . self::SETUP_USER . ', ' . self::VIEWER . ')');
        }
        if (self::$ownerPrefMade) {
            self::q('DELETE FROM 202_users_pref WHERE user_id = 1');
            self::$ownerPrefMade = false;
        }
    }

    private static function seed(): void
    {
        self::cleanUp();
        $seeder = new DataSeeder(self::requireScratch());
        $seeder->seedRoles();
        $seeder->seedPermissions();
        $seeder->seedRolePermissions();
        // Role 1 opens Setup; role 5 (Campaign viewer) does not.
        foreach ([self::SETUP_USER => 1, self::VIEWER => 5] as $user => $role) {
            self::user($user);
            self::q('INSERT INTO 202_users_pref SET user_id = ' . $user);
            self::q("INSERT INTO 202_user_role (user_id, role_id) VALUES ($user, $role)");
            self::q('UPDATE 202_users SET p202_customer_api_key = ' . self::str(self::LICENCE_KEY)
                . ", install_hash = 'licence-proof-served' WHERE user_id = $user");
        }
        $owner = self::requireScratch()->query('SELECT user_id FROM 202_users_pref WHERE user_id = 1');
        self::assertInstanceOf(\mysqli_result::class, $owner);
        if ($owner->num_rows === 0) {
            self::q('INSERT INTO 202_users_pref SET user_id = 1');
            self::$ownerPrefMade = true;
        }
        $label = AiConnect::label('Claude');
        foreach ([
            'write' => [self::SETUP_USER, AiConnect::scopeFor('write'), $label],
            'propose' => [self::SETUP_USER, AiConnect::scopeFor('propose'), $label],
            'read' => [self::SETUP_USER, AiConnect::scopeFor('read'), $label],
            'old' => [self::SETUP_USER, self::SCOPE_1978, $label],
            'viewer' => [self::VIEWER, AiConnect::scopeFor('write'), $label],
            'plain' => [self::SETUP_USER, 'landing-pages:write', 'my script'],
            'full' => [self::SETUP_USER, '*', null],
        ] as $name => [$user, $scope, $keyLabel]) {
            self::$keys[$name] = bin2hex(random_bytes(32));
            ApiKeyStore::insert(self::requireScratch(), $user, self::$keys[$name], $scope, $keyLabel, time(),
                $name === 'old' ? null : self::$base . '/');
        }
    }

    /** @return array<string, mixed> a request this install answers for a key with this access */
    private static function fields(string $access = 'write'): array
    {
        return ['challenge' => str_repeat('ab', 32), 'install' => self::$base . '/', 'access' => $access,
            'connection' => str_repeat('cd', 32), 'expires_at' => time() + 120,
            'licence_key_sha256' => AiConnect::licenceKeyHash(self::LICENCE_KEY)];
    }

    /**
     * @param array<string, mixed> $body
     * @param list<string> $headers
     * @return array{0: int, 1: array<string, mixed>}
     */
    private static function ask(?string $key, array $body, array $headers = [], string $query = ''): array
    {
        $ch = curl_init(self::$base . '/api/v3/connect/licence-proof' . $query);
        $headers[] = 'Content-Type: application/json';
        if ($key !== null) {
            $headers[] = 'Authorization: Bearer ' . self::$keys[$key];
        }
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => $headers, CURLOPT_POSTFIELDS => (string) json_encode($body)]);
        $out = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $decoded = json_decode($out, true);
        self::assertIsArray($decoded, $out . (string) @file_get_contents(self::$log));

        return [$status, $decoded];
    }

    /** @param array{0: int, 1: array<string, mixed>} $answer */
    private static function assertRefused(int $status, string $reason, array $answer, string $why): void
    {
        self::assertSame([$status, $reason], [$answer[0], $answer[1]['details']['reason'] ?? null], $why . ': ' . json_encode($answer[1]));
        self::assertArrayNotHasKey('data', $answer[1], $why);
    }

    public function testAConnectionGetsTheProofForItsOwnUserAndAccess(): void
    {
        self::requireScratch();
        foreach (['write' => 'write', 'propose' => 'propose', 'read' => 'read'] as $key => $access) {
            $f = self::fields($access);
            [$status, $body] = self::ask($key, $f);
            self::assertSame(200, $status, $key . ': ' . json_encode($body) . (string) @file_get_contents(self::$log));
            self::assertSame(self::SETUP_USER, $body['data']['user_id']);
            self::assertSame(
                LicenceProof::sign(self::LICENCE_KEY, $f['challenge'], $f['install'], self::SETUP_USER, $access, $f['connection'], $f['expires_at']),
                $body['data']['proof'],
                $key
            );
            self::assertStringNotContainsStringIgnoringCase(self::LICENCE_KEY, (string) json_encode($body));
        }
    }

    public function testOnlyTheAddressTheConnectionWasApprovedAtIsSigned(): void
    {
        self::requireScratch();
        foreach (['https://other.example.com/', self::$base . '/sub/', str_replace('127.0.0.1', '127.0.0.2', self::$base) . '/'] as $install) {
            self::assertRefused(403, 'other_install', self::ask('write', ['install' => $install] + self::fields()), $install);
        }
        // The asker writes these headers, so neither is this install's address.
        foreach (['Host', 'X-Forwarded-Host'] as $header) {
            $claimed = self::ask('write', ['install' => 'https://other.example.com/'] + self::fields(), ["$header: other.example.com"]);
            self::assertRefused(403, 'other_install', $claimed, $header);
        }
        // Nor does another Host stop the proof for the address it was approved at.
        self::assertSame(200, self::ask('write', self::fields(), ['Host: other.example.com'])[0]);
    }

    public function testAConnectionApprovedBeforeTheAddressWasKeptAnswersForTheOwnersTrackingDomain(): void
    {
        self::requireScratch();
        $track = ['install' => 'https://track.example.com/'];
        $host = ['Host: track.example.com'];
        $prefs = self::requireScratch()->query('SELECT user_tracking_domain FROM 202_users_pref WHERE user_id = 1');
        self::assertInstanceOf(\mysqli_result::class, $prefs);
        $before = (string) $prefs->fetch_row()[0];
        try {
            // No domain stored: nothing but the request says where this is.
            self::q("UPDATE 202_users_pref SET user_tracking_domain = '' WHERE user_id = 1");
            self::assertRefused(403, 'no_address', self::ask('old', $track + self::fields(), $host), 'no domain');

            // The key's own user cannot name the address either.
            self::q("UPDATE 202_users_pref SET user_tracking_domain = 'track.example.com' WHERE user_id = " . self::SETUP_USER);
            self::assertRefused(403, 'no_address', self::ask('old', $track + self::fields(), $host), 'the user\'s own domain');

            self::q("UPDATE 202_users_pref SET user_tracking_domain = 'track.example.com' WHERE user_id = 1");
            $f = $track + self::fields();
            [$status, $body] = self::ask('old', $f);
            self::assertSame(200, $status, json_encode($body) . (string) @file_get_contents(self::$log));
            self::assertSame(
                LicenceProof::sign(self::LICENCE_KEY, $f['challenge'], $f['install'], self::SETUP_USER, 'write', $f['connection'], $f['expires_at']),
                $body['data']['proof']
            );
            $other = self::ask('old', ['install' => 'https://other.example.com/'] + self::fields(), ['Host: other.example.com']);
            self::assertRefused(403, 'no_address', $other, 'Host');
            // A connection that kept its address is held to it.
            self::assertRefused(403, 'other_install', self::ask('write', $f), 'the tracking domain');
        } finally {
            self::q('UPDATE 202_users_pref SET user_tracking_domain = ' . self::str($before) . ' WHERE user_id = 1');
            self::q("UPDATE 202_users_pref SET user_tracking_domain = '' WHERE user_id = " . self::SETUP_USER);
        }
    }

    public function testAnApprovalsAddressIsKeptWithItsKey(): void
    {
        $db = self::requireScratch();
        $dir = self::$state . '/exchange';
        $verifier = str_repeat('v', 50);
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        \Prosper202\License\ShellAccessCache::write(self::LICENCE_KEY, true);
        $store = new \Api\V3\Support\ServerStateStore($dir);
        $code = AiConnect::approve($store, self::SETUP_USER, (string) AiConnect::scopeFor('write'), $challenge, 'Claude', 'https://Track.example.com/p202/');
        [$status, $body] = AiConnect::exchange($db, $store, ['code' => $code, 'code_verifier' => $verifier]);
        self::assertSame(200, $status, (string) json_encode($body));

        self::$keys['approved'] = $body['data']['api_key'];
        $install = ['install' => 'https://track.example.com/p202/'];
        self::assertSame(200, self::ask('approved', $install + self::fields())[0]);
        self::assertRefused(403, 'other_install', self::ask('approved', self::fields()), 'the address it is asked at');
    }

    public function testAnAccessTheKeyWasNotApprovedWithIsRefused(): void
    {
        self::requireScratch();
        foreach ([['read', 'write'], ['read', 'propose'], ['propose', 'write'], ['write', 'read']] as [$key, $asked]) {
            self::assertRefused(403, 'other_access', self::ask($key, self::fields($asked)), "$key asking $asked");
        }
    }

    public function testAUserWithoutSetupAndAKeyThatIsNoConnectionsAreRefused(): void
    {
        self::requireScratch();
        self::assertRefused(403, 'no_setup', self::ask('viewer', self::fields()), 'a viewer');
        self::assertRefused(403, 'not_a_connection', self::ask('plain', self::fields()), 'a script\'s key');
        self::assertRefused(403, 'not_a_connection', self::ask('full', self::fields()), 'an unlabelled key');
        self::assertSame(401, self::ask(null, self::fields())[0], 'no key');
    }

    public function testAChangedOrMissingLicenceKeyIsNamed(): void
    {
        self::requireScratch();
        self::assertRefused(409, 'key_changed', self::ask('write', ['licence_key_sha256' => str_repeat('0', 64)] + self::fields()), 'changed');
        $all = self::SETUP_USER . ', ' . self::VIEWER;
        self::q("UPDATE 202_users SET p202_customer_api_key = '' WHERE user_id IN ($all)");
        try {
            self::assertRefused(409, 'no_key', self::ask('write', self::fields()), 'none');
        } finally {
            self::q('UPDATE 202_users SET p202_customer_api_key = ' . self::str(self::LICENCE_KEY) . " WHERE user_id IN ($all)");
        }
    }

    public function testMalformedFieldsAreNamedAndFlagsRefused(): void
    {
        self::requireScratch();
        foreach ([
            'challenge' => [null, 'zz', str_repeat('AB', 32), str_repeat('ab', 32) . "\n", ['x']],
            'connection' => [null, ''],
            'licence_key_sha256' => [null, 'nope'],
            'install' => [null, 'track.example.com', 'https://u:p@track.example.com/', 'https://track.example.com/?a', 5],
            'access' => [null, 'admin', true],
            'expires_at' => [null, '1800000000', 0, 1.5, true],
        ] as $field => $values) {
            foreach ($values as $value) {
                self::assertRefused(400, $field, self::ask('write', [$field => $value] + self::fields()), $field . ' ' . json_encode($value));
            }
        }
        [$status, $body] = self::ask('write', self::fields() + ['user_id' => 1]);
        self::assertSame(422, $status);
        self::assertArrayHasKey('user_id', $body['field_errors']);
        foreach (['dry_run', 'staged'] as $flag) {
            [$status, $body] = self::ask('write', self::fields(), [], "?$flag=1");
            self::assertSame([422, 'dry_run_unsupported'], [$status, $body['code']], $flag);
        }
    }
}
