<?php

declare(strict_types=1);

namespace Tests\Connect;

use Api\V3\Support\AiConnect;
use Api\V3\Support\AppSignIn;
use Api\V3\Support\ServerStateStore;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Database\DataSeeder;
use Prosper202\User\ApiKeyStore;
use Prosper202\User\PasswordChange;
use Prosper202\User\SessionGeneration;
use Tests\Support\ScratchDir;

/**
 * An app signing in, over HTTP: the checkout served by `php -S` over the
 * scratch database, a browser (curl with a cookie jar signed in through
 * 202-login.php) on the approval page, and a scripted app
 * (tests/fixtures/app-sign-in/stand-in-app.php) in its own process, listening
 * on this computer for the code. What a leaked or tampered link could try is
 * sent the same way.
 *
 * Needs a 202-config.php naming the scratch database (the server reads it)
 * and P202_TEST_DB_*.
 *
 * @group integration
 */
final class AppSignInServedIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const ADMIN = 4611;
    private const MANAGER = 4612;
    private const PASSWORD = 'app-sign-in-pw-1';
    private const LICENCE_KEY = 'app-sign-in-licence';
    private const UA = 'Mozilla/5.0 (app sign-in test)';
    private const VERIFIER = 'vvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvv';
    private const REDIRECT = 'http://127.0.0.1:49152/callback';
    private const HOSTED = 'https://app.prosper202.com/callback';
    /** What a TLS proxy on this machine adds: the server then knows it was reached over https. */
    private const OVER_HTTPS = ['X-Forwarded-Proto: https'];

    /** @var resource|null */
    private static $server = null;
    private static string $base = '';
    private static string $dir = '';
    /** @var list<string>|null 202_version as this class found it, put back after */
    private static ?array $versions = null;

    public static function setUpBeforeClass(): void
    {
        $root = dirname(__DIR__, 2);
        if (!is_file($root . '/202-config.php') || !self::connectScratch()) {
            self::$db = null;

            return;
        }
        require_once $root . '/202-config/version.php';
        $found = self::$db->query('SELECT version FROM 202_version');
        self::$versions = array_column($found instanceof \mysqli_result ? $found->fetch_all(MYSQLI_ASSOC) : [], 'version');
        self::q('DELETE FROM 202_version');
        self::row('202_version', ['version' => PROSPER202_VERSION]);
        $seeder = new DataSeeder(self::requireScratch());
        $seeder->seedRoles();
        $seeder->seedPermissions();
        $seeder->seedRolePermissions();

        self::$dir = sys_get_temp_dir() . '/p202-app-sign-in-' . bin2hex(random_bytes(6));
        foreach ([self::$dir, self::$dir . '/sessions', self::$dir . '/state'] as $made) {
            if (!mkdir($made, 0700)) {
                throw new \RuntimeException('could not create ' . $made);
            }
        }
        // Nothing the pages send leaves this machine: an egress proxy that cannot be read refuses every request.
        $offline = self::$dir . '/offline.php';
        file_put_contents($offline, "<?php define('P202_EGRESS_PROXY', 'none: a test server sends nothing out');\n");
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($probe, false);
        $port = (int) substr($name, strrpos($name, ':') + 1);
        fclose($probe);
        $env = getenv();
        $env['P202_SERVER_STATE_DIR'] = self::$dir . '/state';
        $env['P202_TRUSTED_PROXIES'] = '127.0.0.1';
        self::$server = proc_open(
            [PHP_BINARY, '-d', 'auto_prepend_file=' . $offline, '-d', 'display_errors=0', '-d', 'log_errors=1',
                '-d', 'error_log=' . self::$dir . '/server.log', '-d', 'session.save_path=' . self::$dir . '/sessions',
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
        ScratchDir::remove(self::$dir);
        if (self::$db !== null) {
            self::cleanUp();
            if (self::$versions !== null) {
                self::q('DELETE FROM 202_version');
                foreach (self::$versions as $version) {
                    self::row('202_version', ['version' => $version]);
                }
            }
            self::$db->close();
            self::$db = null;
        }
    }

    protected function setUp(): void
    {
        if (self::$db === null || !is_resource(self::$server)) {
            self::markTestSkipped('Needs a 202-config.php naming the scratch database, and P202_TEST_DB_*.');
        }
        // Each case starts with no approval pending and no failed exchange counted.
        ScratchDir::clear(self::$dir . '/state');
        self::cleanUp();
        foreach ([self::ADMIN => 2, self::MANAGER => 3] as $user => $role) {
            self::q("INSERT INTO 202_users SET user_id = $user, user_name = " . self::str(self::nameOf($user)) . ','
                . " user_email = 'appsignin$user@example.com', user_dash_email = '',"
                . ' user_pass = ' . self::str(password_hash(self::PASSWORD, PASSWORD_DEFAULT)) . ','
                . " user_timezone = 'UTC', user_time_register = 0, install_hash = '', user_hash = '',"
                . " secret_key = REPEAT('k', 48), p202_customer_api_key = " . self::str(self::LICENCE_KEY));
            self::row('202_users_pref', ['user_id' => $user]);
            self::row('202_user_role', ['user_id' => $user, 'role_id' => $role]);
        }
        self::q('INSERT INTO 202_licence_answers (key_sha256, valid_yes, valid_at)'
            . ' VALUES (SHA2(' . self::str(self::LICENCE_KEY) . ', 256), 1, UNIX_TIMESTAMP() - 60)');
    }

    private static function nameOf(int $user): string
    {
        return 'appsignin' . $user;
    }

    private static function cleanUp(): void
    {
        foreach ([self::ADMIN, self::MANAGER] as $user) {
            foreach (['202_aff_networks', '202_api_keys', '202_auth_keys', '202_user_role', '202_users_pref', '202_users'] as $table) {
                self::q("DELETE FROM $table WHERE user_id = $user");
            }
            self::q('DELETE FROM 202_users_log WHERE user_name = ' . self::str(self::nameOf($user)));
        }
        self::q('DELETE FROM 202_licence_answers WHERE key_sha256 = SHA2(' . self::str(self::LICENCE_KEY) . ', 256)');
    }

    // ── The browser, the API and the app ────────────────────────────────

    /**
     * @param list<string> $headers
     * @param array<string, mixed>|null $form
     * @return array{status: int, headers: string, location: string, body: string, json: mixed}
     */
    private static function call(string $method, string $url, string $jar = '', ?array $form = null, ?string $body = null, array $headers = []): array
    {
        $ch = curl_init(str_starts_with($url, 'http') ? $url : self::$base . $url);
        $options = [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_USERAGENT => self::UA, CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*'];
        if ($jar !== '') {
            $options += [CURLOPT_COOKIEFILE => $jar, CURLOPT_COOKIEJAR => $jar];
        }
        if ($form !== null) {
            $options[CURLOPT_POSTFIELDS] = http_build_query($form);
        } elseif ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
            $headers[] = 'Content-Type: application/json';
        }
        curl_setopt_array($ch, $options + [CURLOPT_HTTPHEADER => $headers]);
        $raw = curl_exec($ch);
        self::assertIsString($raw, 'nothing answered ' . $url . ': ' . curl_error($ch) . self::log());
        $size = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $answer = [
            'status' => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE),
            'headers' => substr($raw, 0, $size),
            'location' => preg_match('/^Location:\s*(.*?)\r?$/mi', substr($raw, 0, $size), $m) === 1 ? $m[1] : '',
            'body' => substr($raw, $size),
            'json' => json_decode(substr($raw, $size), true),
        ];
        curl_close($ch);

        return $answer;
    }

    /** @param array<string, mixed>|null $body */
    private static function api(string $method, string $path, string $key, ?array $body = null): array
    {
        $sent = $body === null ? null : (string) json_encode($body);

        return self::call($method, '/api/v3' . $path, '', null, $sent, $key === '' ? [] : ['Authorization: Bearer ' . $key]);
    }

    private static function log(): string
    {
        return "\nserver log:\n" . (string) @file_get_contents(self::$dir . '/server.log');
    }

    /** A cookie jar signed in through 202-login.php, its key confirmed as the pages' licence gate keeps it. */
    private static function signIn(int $user): string
    {
        $jar = self::$dir . '/jar-' . bin2hex(random_bytes(4));
        $page = self::call('GET', '/202-login.php', $jar)['body'];
        self::assertSame(1, preg_match('/name="token" value="([^"]+)"/', $page, $m), 'the sign-in form carries a token');
        $in = self::call('POST', '/202-login.php', $jar, ['token' => $m[1], 'user_name' => self::nameOf($user), 'user_pass' => self::PASSWORD]);
        self::assertSame(302, $in['status'], 'the sign-in redirects into the app' . self::log());
        self::assertSame(1, preg_match('/\tPHPSESSID\t([A-Za-z0-9,-]+)$/m', (string) file_get_contents($jar), $id));
        self::assertFileExists(self::$dir . '/sessions/sess_' . $id[1]);
        file_put_contents(self::$dir . '/sessions/sess_' . $id[1], 'valid_key|b:1;', FILE_APPEND);

        return $jar;
    }

    /** @return array{0: resource, 1: array<int, resource>, 2: string} the app's process, its pipes, and the link it opens */
    private static function startApp(string $client, string $device, string $host = '127.0.0.1'): array
    {
        $app = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/fixtures/app-sign-in/stand-in-app.php', self::$base, $client, $device, $host],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        self::assertIsResource($app);
        $line = json_decode((string) fgets($pipes[1]), true);
        self::assertIsString($line['open'] ?? null, 'the app opens a link: ' . json_encode($line) . self::log());

        return [$app, $pipes, $line['open']];
    }

    /** What the app ended with: {"signed_in": …} or {"refused": …}. */
    private static function appResult(array $app): array
    {
        $line = json_decode((string) fgets($app[1][1]), true);
        $errors = stream_get_contents($app[1][2]);
        array_map('fclose', $app[1]);
        proc_close($app[0]);
        self::assertIsArray($line, 'the app said how it ended: ' . $errors);

        return $line;
    }

    /**
     * The approval form's fields as the page drew them.
     *
     * @return array<string, string>
     */
    private static function form(string $html): array
    {
        preg_match_all('/<input type="hidden" name="([^"]+)" value="([^"]*)">/', $html, $m);

        return array_map(
            static fn (string $v): string => html_entity_decode($v, ENT_QUOTES, 'UTF-8'),
            array_combine($m[1], $m[2])
        );
    }

    /** The whole sign-in as a person does it. */
    private static function signAppIn(string $jar, string $access, string $client = 'Prosper202 Desktop', string $device = "Dan's MacBook", string $host = '127.0.0.1'): array
    {
        $app = self::startApp($client, $device, $host);
        $page = self::call('GET', $app[2], $jar);
        self::assertSame(200, $page['status'], $page['body']);
        $answer = self::call('POST', $app[2], $jar, self::form($page['body']) + ['access' => $access, 'decision' => 'allow']);
        self::assertSame(303, $answer['status'], $answer['body'] . self::log());
        self::assertStringContainsString('Signed in.', self::call('GET', $answer['location'])['body']);
        $result = self::appResult($app);
        self::assertArrayHasKey('signed_in', $result, json_encode($result) . self::log());

        return $result['signed_in'];
    }

    /** @param array<string, mixed> $changes */
    private static function link(array $changes = []): array
    {
        return array_filter($changes + [
            'redirect_uri' => self::REDIRECT,
            'state' => str_repeat('s', 43),
            'code_challenge' => self::challenge(self::VERIFIER),
            'code_challenge_method' => 'S256',
            'client_name' => 'Prosper202 Desktop',
            'device_name' => 'Test computer',
            'install' => self::$base . '/',
        ], static fn (mixed $v): bool => $v !== null);
    }

    /**
     * A sign-in to the app Tracking202 hosts, which is given an https address.
     *
     * @param array<string, mixed> $changes
     */
    private static function hostedLink(array $changes = []): array
    {
        return self::link($changes + [
            'redirect_uri' => self::HOSTED,
            'client_name' => 'Prosper202',
            'device_name' => 'Chrome on a Mac',
            'install' => self::overHttps() . '/',
        ]);
    }

    private static function overHttps(): string
    {
        return 'https' . substr(self::$base, strlen('http'));
    }

    private static function challenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    /** A code approved by hand, for the exchanges an app would not send. */
    private static function code(string $jar, string $access = 'full', array $changes = []): string
    {
        $url = '/202-account/connect-app.php?' . http_build_query(self::link($changes));
        $form = self::form(self::call('GET', $url, $jar)['body']);
        $answer = self::call('POST', $url, $jar, $form + ['access' => $access, 'decision' => 'allow']);
        self::assertSame(303, $answer['status'], $answer['body'] . self::log());
        parse_str((string) parse_url($answer['location'], PHP_URL_QUERY), $query);
        self::assertSame(1, preg_match('/^[A-Za-z0-9_-]{43}$/', (string) ($query['code'] ?? '')));

        return $query['code'];
    }

    /** @param array<string, mixed> $changes */
    private static function exchange(string $code, array $changes = [], string $query = ''): array
    {
        return self::api('POST', '/connect/app/token' . $query, '', $changes + [
            'code' => $code, 'code_verifier' => self::VERIFIER, 'redirect_uri' => self::REDIRECT,
        ]);
    }

    private static function keys(int $user): int
    {
        return (int) self::$db->query("SELECT COUNT(*) FROM 202_api_keys WHERE user_id = $user")->fetch_row()[0];
    }

    /** The approvals waiting to be exchanged, as the server keeps them. */
    private static function pending(): string
    {
        $files = glob(self::$dir . '/state/*/tokens/connect.json') ?: [];

        return $files === [] ? '' : (string) file_get_contents($files[0]);
    }

    // ── The sign-in ─────────────────────────────────────────────────────

    /** @dataProvider listenHosts */
    public function testATypedAddressBecomesAKeyWithOneApprovalAndSigningTheDeviceOutEndsIt(string $host): void
    {
        if ($host === '[::1]' && @stream_socket_server('tcp://[::1]:0') === false) {
            self::markTestSkipped('This machine has no IPv6 loopback.');
        }
        $jar = self::signIn(self::ADMIN);
        $got = self::signAppIn($jar, 'full', 'Prosper202 Desktop', "Dan's MacBook", $host);
        self::assertSame(['full', '*', "Dan's MacBook"], [$got['access'], $got['scope'], $got['device_name']]);
        self::assertSame(['user_id' => self::ADMIN, 'user_name' => self::nameOf(self::ADMIN)], $got['user']);

        // The person's own key: their role on every API version, and no more.
        $key = $got['api_key'];
        $me = self::api('GET', '/me', $key);
        self::assertSame([200, self::ADMIN], [$me['status'], $me['json']['data']['user']['user_id'] ?? null], $me['body']);
        self::assertSame(200, self::api('GET', '/users', $key)['status'], 'an Admin reads the users');
        self::assertSame(200, self::call('GET', '/api/v1/campaigns/?apikey=' . $key)['status']);
        self::assertStringNotContainsString('Unauthorized', self::call('GET', '/api/v2/reports/?apikey=' . $key)['body']);

        // Stored as any key is, hashed, and named for its device.
        $row = self::$db->query('SELECT * FROM 202_api_keys WHERE user_id = ' . self::ADMIN)->fetch_assoc();
        self::assertSame([ApiKeyStore::hash($key), null, "Prosper202 Desktop on Dan's MacBook", "Dan's MacBook", null], [
            $row['key_hash'], $row['scope'], $row['label'], $row['device_name'], $row['watcher_token'],
        ]);
        self::assertStringNotContainsString($key, implode(' ', $row));
        self::assertStringNotContainsString($key, self::pending());

        // Account › API keys: this one is a device, and is signed out, not replaced.
        $page = self::call('GET', '/202-account/account.php', $jar)['body'];
        self::assertStringContainsString('Sign out this device…', $page);
        self::assertStringContainsString('signed-in device', $page);
        self::assertStringNotContainsString('name="replace_rest_api_key"', $page);
        self::assertSame(1, preg_match('/name="token" value="([^"]+)"/', $page, $token));
        $out = self::call('POST', '/202-account/account.php', $jar, [
            'remove_rest_api_key' => '1', 'api_key_ref' => ApiKeyStore::hash($key), 'token' => $token[1],
        ]);
        self::assertSame(303, $out['status']);
        self::assertSame(0, self::keys(self::ADMIN));
        self::assertSame(401, self::api('GET', '/me', $key)['status'], 'the signed-out device is refused');
        self::assertSame(401, self::call('GET', '/api/v1/campaigns/?apikey=' . $key)['status']);
        self::assertStringContainsString('Unauthorized', self::call('GET', '/api/v2/reports/?apikey=' . $key)['body']);
    }

    /** @return array<string, array{string}> */
    public static function listenHosts(): array
    {
        return ['IPv4 loopback' => ['127.0.0.1'], 'IPv6 loopback' => ['[::1]']];
    }

    public function testReadOnlyChangesNothingAndCannotMakeABroaderKey(): void
    {
        $key = self::signAppIn(self::signIn(self::ADMIN), 'read')['api_key'];
        self::assertSame(200, self::api('GET', '/campaigns', $key)['status']);
        self::assertSame(403, self::api('POST', '/aff-networks', $key, ['aff_network_name' => 'no'])['status']);
        foreach ([null, ['scope' => '*'], ['scope' => 'read']] as $body) {
            self::assertSame(403, self::api('POST', '/users/' . self::ADMIN . '/api-keys', $key, $body ?? [])['status']);
        }
        self::assertSame(1, self::keys(self::ADMIN));
        self::assertStringContainsString('scoped', self::call('GET', '/api/v2/reports/?apikey=' . $key)['body'], 'the old APIs know no scopes');

        // The app signs itself out.
        self::assertSame(200, self::api('POST', '/connect/revoke', $key)['status']);
        self::assertSame(0, self::keys(self::ADMIN));
        self::assertSame(401, self::api('GET', '/me', $key)['status']);
    }

    public function testCancellingTellsTheAppAndMakesNothing(): void
    {
        $jar = self::signIn(self::ADMIN);
        $app = self::startApp('Prosper202 Desktop', 'Test computer');
        $form = self::form(self::call('GET', $app[2], $jar)['body']);
        $answer = self::call('POST', $app[2], $jar, $form + ['decision' => 'deny']);
        self::assertSame(303, $answer['status']);
        self::assertStringNotContainsString('code=', $answer['location']);
        self::call('GET', $answer['location']);
        self::assertSame(['refused' => 'access_denied'], self::appResult($app));
        self::assertSame(0, self::keys(self::ADMIN));
        self::assertSame('', self::pending());
    }

    // ── The app Tracking202 hosts ───────────────────────────────────────

    /** Its browser part is never followed: what the page sends it is read from the redirect. */
    public function testAnApprovalForTheHostedAppSaysWhoGetsTheKeyAndSendsTheCodeToItsOneAddress(): void
    {
        $jar = self::signIn(self::ADMIN);
        $url = '/202-account/connect-app.php?' . http_build_query(self::hostedLink(['access' => 'full']));
        $page = self::call('GET', $url, $jar, null, null, self::OVER_HTTPS);
        self::assertSame([200, ''], [$page['status'], $page['location']], $page['body'] . self::log());
        $text = (string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($page['body']), ENT_QUOTES, 'UTF-8'));
        self::assertStringContainsString("calls itself \u{201C}Prosper202\u{201D}, on a device it calls \u{201C}Chrome on a Mac\u{201D}", $text);
        self::assertStringContainsString('sign in to this Prosper202 (' . self::overHttps() . '/) as ' . self::nameOf(self::ADMIN), $text);
        self::assertStringContainsString("this page cannot check them. Allowing it gives access to the Prosper202 app that Tracking202"
            . " hosts at app.prosper202.com, not to an app on this computer. Tracking202's servers will hold the API key", $text);
        self::assertStringContainsString('only if you started signing in at app.prosper202.com yourself, just now.', $text);
        self::assertStringNotContainsString('from that app on this computer', $text);
        self::assertMatchesRegularExpression('/^X-Frame-Options: DENY\r?$/mi', $page['headers']);
        self::assertMatchesRegularExpression('/^Referrer-Policy: no-referrer\r?$/mi', $page['headers']);
        self::assertSame(2, preg_match_all('/<input [^>]*type="radio" name="access"[^>]*>/', $page['body'], $radios));
        self::assertStringNotContainsString('checked', implode('', $radios[0]));
        $form = self::form($page['body']);

        // Neither without the session's token nor without a choice of access.
        foreach ([[['token' => 'x'], 'p202-flash'], [['access' => null], 'Choose what the app may do.']] as [$changes, $says]) {
            $refused = self::call('POST', $url, $jar, $changes + $form + ['access' => 'read', 'decision' => 'allow'], null, self::OVER_HTTPS);
            self::assertSame([200, ''], [$refused['status'], $refused['location']], $says);
            self::assertStringContainsString($says, $refused['body']);
        }
        self::assertSame('', self::pending());

        $denied = self::call('POST', $url, $jar, $form + ['decision' => 'deny'], null, self::OVER_HTTPS);
        $iss = '&iss=' . urlencode(self::overHttps() . '/');
        self::assertSame([303, self::HOSTED . '?error=access_denied&state=' . str_repeat('s', 43) . $iss], [$denied['status'], $denied['location']]);
        self::assertSame('', self::pending());

        $allowed = self::call('POST', $url, $jar, $form + ['access' => 'read', 'decision' => 'allow'], null, self::OVER_HTTPS);
        self::assertSame(303, $allowed['status'], $allowed['body'] . self::log());
        self::assertSame(1, preg_match(
            '#^' . preg_quote(self::HOSTED . '?code=', '#') . '([A-Za-z0-9_-]{43})&state=s{43}' . preg_quote($iss, '#') . '$#D',
            $allowed['location'],
            $m
        ), $allowed['location']);

        $got = self::exchange($m[1], ['redirect_uri' => self::HOSTED]);
        self::assertSame([200, 'read', 'read', 'Chrome on a Mac'], [
            $got['status'], $got['json']['data']['access'] ?? null, $got['json']['data']['scope'] ?? null, $got['json']['data']['device_name'] ?? null,
        ], $got['body'] . self::log());
        $key = $got['json']['data']['api_key'];
        self::assertSame(400, self::exchange($m[1], ['redirect_uri' => self::HOSTED])['status'], 'a code works once');
        self::assertSame(200, self::api('GET', '/campaigns', $key)['status']);
        self::assertSame(403, self::api('POST', '/aff-networks', $key, ['aff_network_name' => 'no'])['status']);

        // Account › API keys says whose servers hold it, and ends it.
        $row = self::$db->query('SELECT label, device_name FROM 202_api_keys WHERE user_id = ' . self::ADMIN)->fetch_row();
        self::assertSame(['Prosper202 on Chrome on a Mac via app.prosper202.com', 'Chrome on a Mac'], $row);
        $account = self::call('GET', '/202-account/account.php', $jar)['body'];
        self::assertStringContainsString('<bdi>Prosper202 on Chrome on a Mac via app.prosper202.com</bdi>', $account);
        self::assertStringContainsString('Sign out this device…', $account);
        self::assertSame(1, preg_match('/name="token" value="([^"]+)"/', $account, $token));
        self::call('POST', '/202-account/account.php', $jar, [
            'remove_rest_api_key' => '1', 'api_key_ref' => ApiKeyStore::hash($key), 'token' => $token[1],
        ]);
        self::assertSame(401, self::api('GET', '/me', $key)['status'], 'Tracking202\'s servers hold a key that no longer works');
    }

    public function testNothingThatIsNearlyTheHostedAppsAddressIsAccepted(): void
    {
        $jar = self::signIn(self::ADMIN);
        $token = self::form(self::call('GET', '/202-account/connect-app.php?' . http_build_query(self::hostedLink()), $jar)['body'])['token'];
        foreach (AppSignInTest::notTheHostedCallback() as $what => [$redirect]) {
            $link = self::hostedLink(['redirect_uri' => $redirect]);
            $answers = [self::call('GET', '/202-account/connect-app.php?' . http_build_query($link), $jar)];
            foreach (['allow', 'deny'] as $decision) {
                $answers[] = self::call('POST', '/202-account/connect-app.php', $jar, $link + ['token' => $token, 'access' => 'full', 'decision' => $decision]);
            }
            foreach ($answers as $answer) {
                self::assertSame([400, ''], [$answer['status'], $answer['location']], $what);
                self::assertStringContainsString('This link would send the sign-in somewhere other than an app on this computer', $answer['body'], $what);
                self::assertStringNotContainsString('<form', $answer['body'], $what);
            }
        }
        self::assertSame('', self::pending());
    }

    /** The app uses the address its link names, so that one has to be https; this computer's own apps take either. */
    public function testTheHostedAppIsRefusedAnHttpInstallThatALoopbackAppMaySignInTo(): void
    {
        $jar = self::signIn(self::ADMIN);
        $http = ['install' => self::$base . '/'];
        $token = self::form(self::call('GET', '/202-account/connect-app.php?' . http_build_query(self::link($http)), $jar)['body'])['token'] ?? '';
        self::assertNotSame('', $token, 'the same install is offered to an app on this computer');

        $says = 'This link is for ' . self::$base . '/, and the app Tracking202 hosts at app.prosper202.com can sign in only to an https address';
        $url = '/202-account/connect-app.php?' . http_build_query(self::hostedLink($http));
        $answers = [self::call('GET', $url, $jar)];
        foreach (['allow', 'deny'] as $decision) {
            $answers[] = self::call('POST', $url, $jar, self::hostedLink($http) + ['token' => $token, 'access' => 'full', 'decision' => $decision]);
        }
        foreach ($answers as $answer) {
            self::assertSame([400, ''], [$answer['status'], $answer['location']]);
            self::assertStringContainsString($says, $answer['body']);
            self::assertStringNotContainsString('<form', $answer['body']);
        }
        self::assertSame('', self::pending());

        // Behind a TLS proxy that does not say so, the install sees itself as http; its address is still https.
        $page = self::call('GET', '/202-account/connect-app.php?' . http_build_query(self::hostedLink()), $jar);
        self::assertSame(200, $page['status'], $page['body']);
        self::assertStringContainsString('name="decision"', $page['body']);
    }

    /** @dataProvider approvedForTheOther */
    public function testACodeApprovedForOneKindOfAddressIsRefusedWithTheOther(string $approved, string $sent): void
    {
        $code = self::code(self::signIn(self::ADMIN), 'full', $approved === self::HOSTED ? self::hostedLink() : []);
        $refused = self::exchange($code, ['redirect_uri' => $sent]);
        self::assertSame([400, 'invalid_grant'], [$refused['status'], $refused['json']['code'] ?? null], $refused['body']);
        self::assertStringContainsString('redirect_uri is not the one that was approved', $refused['json']['message']);
        self::assertSame(400, self::exchange($code, ['redirect_uri' => $approved])['status'], 'a code tried is a code spent');
        self::assertSame(0, self::keys(self::ADMIN));
    }

    /** @return array<string, array{string, string}> */
    public static function approvedForTheOther(): array
    {
        return [
            'the hosted app\'s, by an app on a computer' => [self::HOSTED, self::REDIRECT],
            'an app\'s on this computer, by the hosted one' => [self::REDIRECT, self::HOSTED],
        ];
    }

    // ── The approval page ───────────────────────────────────────────────

    public function testThePageCannotBeFramedAndPreselectsNothingWhateverTheLinkAsks(): void
    {
        $jar = self::signIn(self::ADMIN);
        $url = '/202-account/connect-app.php?' . http_build_query(self::link(['access' => 'full', 'scope' => '*', 'decision' => 'allow']));
        $page = self::call('GET', $url, $jar);
        self::assertSame(200, $page['status']);
        self::assertMatchesRegularExpression('/^X-Frame-Options: DENY\r?$/mi', $page['headers']);
        self::assertMatchesRegularExpression("/^Content-Security-Policy: frame-ancestors 'none'\r?$/mi", $page['headers']);
        self::assertMatchesRegularExpression('/^Referrer-Policy: no-referrer\r?$/mi', $page['headers']);
        self::assertMatchesRegularExpression('/^Cache-Control: no-store\r?$/mi', $page['headers']);
        self::assertSame(2, preg_match_all('/<input [^>]*type="radio" name="access"[^>]*>/', $page['body'], $radios));
        self::assertStringNotContainsString('checked', implode('', $radios[0]));
        self::assertStringContainsString(self::$base . '/', strip_tags($page['body']), 'the install is named');
        self::assertSame('', self::pending(), 'a link alone approves nothing');

        // Allow with no choice, or one this page does not offer, is refused here.
        foreach ([null, '', 'write', '*', ['full'], 'FULL'] as $access) {
            $refused = self::call('POST', $url, $jar, self::form($page['body']) + ['access' => $access, 'decision' => 'allow']);
            self::assertSame([200, ''], [$refused['status'], $refused['location']], json_encode($access));
            self::assertStringContainsString('Choose what the app may do.', $refused['body']);
        }
        self::assertSame('', self::pending());
    }

    public function testAnApprovalNeedsTheSessionsToken(): void
    {
        $jar = self::signIn(self::ADMIN);
        $url = '/202-account/connect-app.php?' . http_build_query(self::link());
        $form = self::form(self::call('GET', $url, $jar)['body']);
        foreach ([null, '', 'x' . $form['token'], str_repeat('0', 32)] as $token) {
            foreach (['allow', 'deny'] as $decision) {
                $answer = self::call('POST', $url, $jar, ['token' => $token, 'access' => 'full', 'decision' => $decision] + $form);
                self::assertSame([200, ''], [$answer['status'], $answer['location']], $decision . ' ' . json_encode($token));
                self::assertStringContainsString('p202-flash', $answer['body']);
            }
        }
        // Signed out, the page sends the browser to sign in and offers nothing.
        $out = self::call('POST', $url, '', ['access' => 'full', 'decision' => 'allow'] + $form);
        self::assertStringContainsString('202-login.php?redirect=', $out['location']);
        self::assertSame('', self::pending());
    }

    /** @dataProvider unusableRedirects */
    public function testACodeIsNeverSentAnywhereElse(mixed $redirect): void
    {
        $jar = self::signIn(self::ADMIN);
        $token = self::form(self::call('GET', '/202-account/connect-app.php?' . http_build_query(self::link()), $jar)['body'])['token'];
        $link = self::link(['redirect_uri' => $redirect]);
        $page = self::call('GET', '/202-account/connect-app.php?' . http_build_query($link), $jar);
        self::assertSame([400, ''], [$page['status'], $page['location']]);
        self::assertStringContainsString('This link would send the sign-in somewhere other than an app on this computer', $page['body']);
        self::assertStringNotContainsString('<form', $page['body']);
        foreach (['allow', 'deny'] as $decision) {
            $answer = self::call('POST', '/202-account/connect-app.php', $jar, $link + ['token' => $token, 'access' => 'full', 'decision' => $decision]);
            self::assertSame([400, ''], [$answer['status'], $answer['location']], $decision);
        }
        self::assertSame('', self::pending());
    }

    /** @return iterable<string, array{mixed}> */
    public static function unusableRedirects(): iterable
    {
        yield 'none' => [null];
        yield 'a web address' => ['https://evil.example/callback'];
        yield 'a workers.dev shell' => ['https://p202.someone.workers.dev/callback'];
        yield 'localhost, a name' => ['http://localhost:49152/callback'];
        yield 'another loopback address' => ['http://127.0.0.2:49152/callback'];
        yield 'a decimal loopback' => ['http://2130706433:49152/callback'];
        yield 'a private scheme' => ['p202://callback'];
        yield 'https on loopback' => ['https://127.0.0.1:49152/callback'];
        yield 'no port' => ['http://127.0.0.1/callback'];
        yield 'port 0' => ['http://127.0.0.1:0/callback'];
        yield 'port past 65535' => ['http://127.0.0.1:65536/callback'];
        yield 'credentials before another host' => ['http://127.0.0.1:49152@evil.example/callback'];
        yield 'loopback as a name\'s start' => ['http://127.0.0.1.evil.example:49152/callback'];
        yield 'another path' => ['http://127.0.0.1:49152/other'];
        yield 'a longer path' => ['http://127.0.0.1:49152/callback/../x'];
        yield 'a query' => ['http://127.0.0.1:49152/callback?next=https://evil.example'];
        yield 'a fragment' => ['http://127.0.0.1:49152/callback#x'];
        yield 'a line break' => ["http://127.0.0.1:49152/callback\r\nSet-Cookie: a=b"];
        yield 'a trailing line break' => ["http://127.0.0.1:49152/callback\n"];
        yield 'upper-case scheme' => ['HTTP://127.0.0.1:49152/callback'];
        yield 'an unbracketed ::1' => ['http://::1:49152/callback'];
        yield 'a mapped address' => ['http://[::ffff:127.0.0.1]:49152/callback'];
        yield 'a list' => [['http://127.0.0.1:49152/callback']];
    }

    /** @dataProvider brokenLinks */
    public function testALinkThatDoesNotSayWhatItIsOffersNothing(array $changes, string $says): void
    {
        $jar = self::signIn(self::ADMIN);
        $page = self::call('GET', '/202-account/connect-app.php?' . http_build_query(self::link($changes)), $jar);
        self::assertSame([400, ''], [$page['status'], $page['location']]);
        self::assertStringContainsString($says, html_entity_decode($page['body'], ENT_QUOTES));
        self::assertStringNotContainsString('<form', $page['body']);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function brokenLinks(): iterable
    {
        yield 'no state' => [['state' => null], '(state)'];
        yield 'a short state' => [['state' => 'abc'], '(state)'];
        yield 'plain PKCE' => [['code_challenge_method' => 'plain'], '(code_challenge)'];
        yield 'no PKCE' => [['code_challenge' => null], '(code_challenge)'];
        yield 'another install' => [['install' => 'https://other.example/'], 'This sign-in link was made for https://other.example/'];
        yield 'no install' => [['install' => null], '(install)'];
        yield 'no app' => [['client_name' => null], '(client_name)'];
        yield 'an app named as an AI connection' => [['client_name' => 'ai: Claude'], 'cannot start with "AI:"'];
        yield 'an app name too long' => [['client_name' => str_repeat('a', 33)], '(client_name)'];
        yield 'no device' => [['device_name' => null], '(device_name)'];
        yield 'a blank device' => [['device_name' => "\u{00A0}\u{3000}"], '(device_name)'];
        yield 'a device too long' => [['device_name' => str_repeat('é', 65)], '(device_name)'];
        yield 'a device too long once written out' => [['device_name' => str_repeat("\u{200B}", 9)], '(device_name)'];
        yield 'a device that is not text' => [['device_name' => "\xff\xfe"], '(device_name)'];
    }

    public function testTheDevicesNameIsShownAsTextWithHiddenCharactersWrittenOut(): void
    {
        $jar = self::signIn(self::ADMIN);
        $sent = "<b>Mac</b>\u{202E}\u{200B}\n\u{3164}é";
        $shown = '<b>Mac</b>[U+202E][U+200B][U+000A][U+3164]é';
        $escaped = htmlspecialchars($shown, ENT_QUOTES);
        $page = self::call('GET', '/202-account/connect-app.php?' . http_build_query(self::link(['device_name' => $sent])), $jar)['body'];
        self::assertStringContainsString('&ldquo;<bdi>' . $escaped . '</bdi>&rdquo;', $page);
        self::assertStringNotContainsString('<b>Mac', $page);

        $got = self::signAppIn($jar, 'read', 'Prosper202 Desktop', $sent);
        self::assertSame($shown, $got['device_name'], 'the app is told what the install calls it');
        $page = self::call('GET', '/202-account/account.php', $jar)['body'];
        self::assertStringContainsString('<bdi>Prosper202 Desktop on ' . $escaped . '</bdi>', $page);
        self::assertStringNotContainsString('<b>Mac', $page);
    }

    /**
     * The connection's character set is the server's: a name it cannot carry
     * costs the characters, never the sign-in.
     *
     * @dataProvider connectionCharsets
     */
    public function testTheLongestNamesAreStoredWholeOrWithAsLittleLostAsTheConnectionAllows(
        string $charset,
        string $client,
        string $device,
        string $storedClient,
        string $storedDevice
    ): void {
        $db = new \mysqli(
            (string) getenv('P202_TEST_DB_HOST'),
            (string) getenv('P202_TEST_DB_USER'),
            (string) getenv('P202_TEST_DB_PASS'),
            (string) getenv('P202_TEST_DB_NAME'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
        self::assertTrue($db->set_charset($charset));
        $db->query(self::$strict);
        $store = new ServerStateStore(self::$dir . '/state');
        $request = AppSignIn::readRequest(self::link(['client_name' => $client, 'device_name' => $device]));
        self::assertIsArray($request);
        $code = AppSignIn::approve($store, self::ADMIN, 0, 'read', $request);
        [$status, $body] = AppSignIn::exchange($db, $store, [
            'code' => $code, 'code_verifier' => self::VERIFIER, 'redirect_uri' => self::REDIRECT,
        ]);
        self::assertSame([200, $storedDevice], [$status, $body['data']['device_name'] ?? null], 'the app is told the name as stored');
        // Read as the pages read it, over a connection like the one that wrote it.
        $rows = $db->query('SELECT label, device_name FROM 202_api_keys WHERE user_id = ' . self::ADMIN)->fetch_all();
        self::assertSame([[$storedClient . ' on ' . $storedDevice, $storedDevice]], $rows);
        $db->close();
    }

    /** @return iterable<string, array{string, string, string, string, string}> */
    public static function connectionCharsets(): iterable
    {
        $client = str_repeat('Ж', AppSignIn::CLIENT_LENGTH);
        $laptops = str_repeat("\u{1F4BB}", ApiKeyStore::DEVICE_LENGTH);
        yield 'utf8mb4 holds any name' => ['utf8mb4', $client, $laptops, $client, $laptops];
        yield 'utf8 loses only four-byte characters' => ['utf8', $client, "Ж \u{1F4BB}", $client, 'Ж ?'];
        yield 'latin1 keeps a name whose bytes fit' => ['latin1', 'Desktop', "Dan\u{2019}s Mac", 'Desktop', "Dan\u{2019}s Mac"];
        yield 'latin1 loses the letters of one that does not' => ['latin1', 'Desktop', str_repeat('Ж', 60) . ' Mac', 'Desktop', str_repeat('?', 60) . ' Mac'];
    }

    public function testARoleThatCannotMakeKeysCannotSignAnAppIn(): void
    {
        $jar = self::signIn(self::MANAGER);
        $url = '/202-account/connect-app.php?' . http_build_query(self::link());
        $page = self::call('GET', $url, $jar);
        self::assertSame(403, $page['status']);
        self::assertStringContainsString('which your role cannot do', $page['body']);
        self::assertStringNotContainsString('name="decision"', $page['body']);
        $token = self::form(self::call('GET', '/202-account/account.php', $jar)['body'])['token'];
        $answer = self::call('POST', $url, $jar, self::link() + ['token' => $token, 'access' => 'full', 'decision' => 'allow']);
        self::assertSame([403, ''], [$answer['status'], $answer['location']]);
        self::assertSame('', self::pending());
    }

    // ── The exchange ────────────────────────────────────────────────────

    public function testACodeWorksOnceAndIsStoredHashed(): void
    {
        $code = self::code(self::signIn(self::ADMIN));
        self::assertStringContainsString(AppSignIn::codeHash($code), self::pending());
        self::assertStringNotContainsString($code, self::pending());
        self::assertSame(200, self::exchange($code)['status']);
        $again = self::exchange($code);
        self::assertSame([400, 'invalid_grant'], [$again['status'], $again['json']['code']]);
        self::assertSame(1, self::keys(self::ADMIN));
    }

    /** @dataProvider wrongExchanges */
    public function testACodeIsWorthNothingWithoutItsVerifierAndRedirectAndIsSpentByTheTry(array $changes, string $says): void
    {
        $code = self::code(self::signIn(self::ADMIN));
        $refused = self::exchange($code, $changes);
        self::assertSame([400, 'invalid_grant'], [$refused['status'], $refused['json']['code']], $refused['body']);
        self::assertStringContainsString($says, $refused['json']['message']);
        self::assertSame(400, self::exchange($code)['status'], 'a code tried is a code spent');
        self::assertSame(0, self::keys(self::ADMIN));
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function wrongExchanges(): iterable
    {
        yield 'another verifier' => [['code_verifier' => str_repeat('w', 50)], 'verifier does not match'];
        yield 'another port' => [['redirect_uri' => 'http://127.0.0.1:49153/callback'], 'redirect_uri is not the one'];
        yield 'the other loopback' => [['redirect_uri' => 'http://[::1]:49152/callback'], 'redirect_uri is not the one'];
    }

    public function testAnExchangeThatCannotBeReadLeavesTheCodeGood(): void
    {
        $code = self::code(self::signIn(self::ADMIN));
        foreach ([['redirect_uri' => null], ['redirect_uri' => 'https://evil.example/callback'], ['code_verifier' => 'short'], ['code_verifier' => ['x']]] as $changes) {
            $refused = self::exchange($code, $changes);
            self::assertSame([400, 'invalid_request'], [$refused['status'], $refused['json']['code']], json_encode($changes));
        }
        self::assertSame(422, self::exchange($code, ['access' => 'full'])['status'], 'an unknown field is refused');
        self::assertSame(422, self::exchange($code, [], '?dry_run=1')['status']);
        self::assertSame(422, self::exchange($code, [], '?staged=1')['status']);
        self::assertSame(0, self::keys(self::ADMIN));
        self::assertSame(200, self::exchange($code)['status']);
    }

    public function testACodeExpires(): void
    {
        $code = self::code(self::signIn(self::ADMIN));
        $file = (glob(self::$dir . '/state/*/tokens/connect.json') ?: [''])[0];
        $state = json_decode((string) file_get_contents($file), true);
        $left = $state['items'][AppSignIn::codeHash($code)]['expires_at'] - time();
        self::assertGreaterThan(AppSignIn::CODE_TTL - 30, $left);
        self::assertLessThanOrEqual(120, $left, 'two minutes at most');
        $state['items'][AppSignIn::codeHash($code)]['expires_at'] = time() - 1;
        file_put_contents($file, json_encode($state));
        self::assertSame([400, 'invalid_grant'], [($r = self::exchange($code))['status'], $r['json']['code']]);
        self::assertSame(0, self::keys(self::ADMIN));
    }

    /** @dataProvider changesSinceTheApproval */
    public function testAnApprovalEndsWithTheSessionOrTheRightThatGaveIt(callable $change, string $says): void
    {
        $code = self::code(self::signIn(self::ADMIN));
        $change(self::$db);
        $refused = self::exchange($code);
        self::assertSame([400, 'invalid_grant'], [$refused['status'], $refused['json']['code']], $refused['body'] . self::log());
        self::assertStringContainsString($says, $refused['json']['message']);
        self::assertSame(0, self::keys(self::ADMIN));
    }

    /** @return iterable<string, array{callable(\mysqli): void, string}> */
    public static function changesSinceTheApproval(): iterable
    {
        $set = static fn (string $what): callable => static function (\mysqli $db) use ($what): void {
            $db->query('UPDATE 202_users SET ' . $what . ' WHERE user_id = ' . self::ADMIN);
        };
        yield 'switched off' => [$set('user_active = 0'), 'can no longer sign in'];
        yield 'removed' => [$set('user_deleted = 1'), 'can no longer sign in'];
        yield 'a new password' => [static function (\mysqli $db): void {
            PasswordChange::store(new Connection($db), self::ADMIN, password_hash('another-pw', PASSWORD_DEFAULT));
        }, 'was signed out since'];
        yield 'switched off and on again' => [static function (\mysqli $db): void {
            SessionGeneration::bump(new Connection($db), self::ADMIN);
        }, 'was signed out since'];
        yield 'a role that cannot make keys' => [static function (\mysqli $db): void {
            $db->query('UPDATE 202_user_role SET role_id = 3 WHERE user_id = ' . self::ADMIN);
        }, 'can no longer make an API key'];
    }

    public function testAnAppsCodeAndAnAiConnectionsAreNotInterchangeable(): void
    {
        $jar = self::signIn(self::ADMIN);
        $code = self::code($jar);
        $asAi = self::api('POST', '/connect/token', '', ['code' => $code, 'code_verifier' => self::VERIFIER]);
        self::assertSame([400, 'invalid_grant'], [$asAi['status'], $asAi['json']['code']], $asAi['body']);
        self::assertSame(200, self::exchange($code)['status'], 'and it was not spent by the try');

        $dirs = glob(self::$dir . '/state/*', GLOB_ONLYDIR) ?: [];
        self::assertCount(1, $dirs);
        $scope = (string) AiConnect::scopeFor('read');
        $aiCode = AiConnect::approve(new ServerStateStore($dirs[0]), self::ADMIN, $scope, self::challenge(self::VERIFIER), 'Claude', 'https://track.example.com/');
        $asApp = self::exchange($aiCode);
        self::assertSame([400, 'invalid_grant'], [$asApp['status'], $asApp['json']['code']]);
        // The connection is made as before, and is an AI connection's key, not a device's.
        $ai = self::api('POST', '/connect/token', '', ['code' => $aiCode, 'code_verifier' => self::VERIFIER]);
        self::assertSame([200, $scope, 'read'], [$ai['status'], $ai['json']['data']['scope'] ?? null, $ai['json']['data']['access'] ?? null], $ai['body']);
        $row = self::$db->query("SELECT label, device_name FROM 202_api_keys WHERE scope = '$scope' AND user_id = " . self::ADMIN)->fetch_row();
        self::assertSame(['AI: Claude via mcp.prosper202.com', null], $row);
    }

    public function testJunkIsRefusedByItsOwnBudgetAndALiveApprovalIsNot(): void
    {
        $code = self::code(self::signIn(self::ADMIN));
        $junk = static fn (): array => self::exchange(rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='));
        for ($i = 0; $i < AiConnect::FAILURE_BUDGET; $i++) {
            self::assertSame(400, $junk()['status'], "exchange $i");
        }
        $over = $junk();
        self::assertSame(429, $over['status'], $over['body']);
        self::assertMatchesRegularExpression('/^Retry-After: [1-9][0-9]*\r?$/mi', $over['headers']);
        $ai = self::api('POST', '/connect/token', '', ['code' => str_repeat('j', 43), 'code_verifier' => self::VERIFIER]);
        self::assertSame(400, $ai['status'], 'the MCP server\'s exchanges are not held to this budget');
        self::assertSame(200, self::exchange($code)['status']);
    }

    // ── The key afterwards ──────────────────────────────────────────────

    public function testADevicesKeyEndsWhenTheUsersOtherKeysDoAndFollowsTheirRole(): void
    {
        $jar = self::signIn(self::ADMIN);
        $device = self::signAppIn($jar, 'full')['api_key'];
        $plain = bin2hex(random_bytes(32));
        ApiKeyStore::insert(self::$db, self::ADMIN, $plain, null, 'By hand', time());
        $both = static fn (string $path = '/me'): array => [self::api('GET', $path, $device)['status'], self::api('GET', $path, $plain)['status']];
        self::assertSame([200, 200], $both('/users'));

        self::q('UPDATE 202_user_role SET role_id = 3 WHERE user_id = ' . self::ADMIN);
        self::assertSame([403, 403], $both('/users'), 'a role taken away is taken from the device');
        self::q('UPDATE 202_user_role SET role_id = 2 WHERE user_id = ' . self::ADMIN);

        self::q('UPDATE 202_users SET user_active = 0 WHERE user_id = ' . self::ADMIN);
        self::assertSame([401, 401], $both());
        self::assertSame([401, 401], array_map(
            static fn (string $key): int => self::call('GET', '/api/v1/campaigns/?apikey=' . $key)['status'],
            [$device, $plain]
        ));
        self::q('UPDATE 202_users SET user_active = 1 WHERE user_id = ' . self::ADMIN);
        PasswordChange::store(new Connection(self::$db), self::ADMIN, password_hash('another-pw', PASSWORD_DEFAULT));
        self::assertSame([200, 200], $both(), 'a new password ends sessions, not keys: neither key is ended by it');
    }

    public function testTheApiListsTheDeviceAndRefusesToReplaceItsKey(): void
    {
        $key = self::signAppIn(self::signIn(self::ADMIN), 'full')['api_key'];
        ApiKeyStore::insert(self::$db, self::ADMIN, bin2hex(random_bytes(32)), null, 'By hand', time());
        $list = self::api('GET', '/users/' . self::ADMIN . '/api-keys', $key);
        $devices = array_column($list['json']['data'], 'device_name', 'label');
        self::assertSame(["Prosper202 Desktop on Dan's MacBook" => "Dan's MacBook", 'By hand' => null], $devices, $list['body']);

        $refused = self::api('POST', '/users/' . self::ADMIN . '/api-keys/replace', $key, ['api_key' => $key]);
        self::assertSame(409, $refused['status'], $refused['body']);
        self::assertStringContainsString('signing in from its app again', $refused['json']['message']);
        self::assertSame(2, self::keys(self::ADMIN));
        self::assertSame(204, self::api('DELETE', '/users/' . self::ADMIN . '/api-keys/' . $key, $key)['status']);
        self::assertSame(401, self::api('GET', '/me', $key)['status']);
    }

    public function testAnotherUsersDeviceIsNotSignedOut(): void
    {
        $key = self::signAppIn(self::signIn(self::ADMIN), 'full')['api_key'];
        self::q('UPDATE 202_user_role SET role_id = 2 WHERE user_id = ' . self::MANAGER);
        $jar = self::signIn(self::MANAGER);
        $page = self::call('GET', '/202-account/account.php', $jar)['body'];
        self::assertStringNotContainsString('signed-in device', $page);
        self::assertSame(1, preg_match('/name="token" value="([^"]+)"/', $page, $token));
        self::call('POST', '/202-account/account.php', $jar, [
            'remove_rest_api_key' => '1', 'api_key_ref' => ApiKeyStore::hash($key), 'token' => $token[1],
        ]);
        self::assertSame(200, self::api('GET', '/me', $key)['status']);
    }

    public function testDiscoveryLeavesTheAiConnectionsAnswerAsItWas(): void
    {
        self::assertSame('{"data":{"connect":1}}', preg_replace('/\s+/', '', self::api('GET', '/connect', '')['body']));
        $offer = self::api('GET', '/connect/app', '');
        self::assertSame(['app_sign_in' => 1, 'approval_path' => '202-account/connect-app.php'], $offer['json']['data']);
        self::assertFileExists(dirname(__DIR__, 2) . '/' . $offer['json']['data']['approval_path']);
    }
}
