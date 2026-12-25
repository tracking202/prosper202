<?php

declare(strict_types=1);

namespace Tests\Support;

use Prosper202\Database\DataSeeder;

/**
 * The checkout served by `php -S` over the scratch database, with users who
 * sign in through 202-login.php and API keys, for tests that drive a page
 * and the API as a browser and an agent do. Used with ScratchReportDatabase.
 */
trait ServedInstall
{
    /** @var resource|null */
    private static $server = null;
    private static string $base = '';
    private static string $dir = '';
    /** @var list<string>|null 202_version as it was, put back after */
    private static ?array $versions = null;

    private static string $agent = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 served-install-test';
    private static string $password = 'Correct-Horse-9';
    private static string $licence = 'served-install-licence';
    /** Set before serve(): the pages' mail is kept in $dir/mail, where it is otherwise refused (offline.ini). */
    private static bool $keepsMail = false;

    private static function serve(): bool
    {
        $root = dirname(__DIR__, 2);
        if (!is_file($root . '/202-config.php') || !self::connectScratch()) {
            self::$db = null;

            return false;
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
        $seeder->seedPixelTypes();

        self::$dir = sys_get_temp_dir() . '/p202-served-' . bin2hex(random_bytes(6));
        foreach ([self::$dir, self::$dir . '/sessions', self::$dir . '/state'] as $made) {
            if (!mkdir($made, 0700)) {
                throw new \RuntimeException('could not create ' . $made);
            }
        }
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($probe, false);
        $port = (int) substr($name, strrpos($name, ':') + 1);
        fclose($probe);
        $env = getenv();
        $env['P202_SERVER_STATE_DIR'] = self::$dir . '/state';
        // Nothing the pages send leaves this machine: an egress proxy that
        // cannot be read refuses every request (Http\EgressProxy).
        $offline = self::$dir . '/offline.php';
        if (file_put_contents($offline, "<?php define('P202_EGRESS_PROXY', 'none: a test server sends nothing out');\n") === false) {
            throw new \RuntimeException('could not write ' . $offline);
        }
        // The eval instance's router, for an API path with a dot in it (an
        // extension's id); a script a router runs gets no auto_prepend_file.
        $router = self::$dir . '/router.php';
        $script = "<?php\nif (preg_match('#^/api/v3/[^?]*\\.#', (string) \$_SERVER['REQUEST_URI']) !== 1) {\n    return false;\n}\n"
            . 'require_once ' . var_export($offline, true) . ";\nreturn require "
            . var_export($root . '/tests/fixtures/agent-eval/ci/router.php', true) . ";\n";
        if (file_put_contents($router, $script) === false) {
            throw new \RuntimeException('could not write ' . $router);
        }
        $mail = self::$keepsMail ? ['-d', 'sendmail_path=cat >> ' . escapeshellarg(self::$dir . '/mail')] : [];
        self::$server = proc_open(
            [PHP_BINARY, ...$mail, '-d', 'auto_prepend_file=' . $offline, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' . self::$dir . '/server.log',
                '-d', 'memory_limit=128M', '-d', 'session.save_path=' . self::$dir . '/sessions', '-S', "127.0.0.1:$port", '-t', $root, $router],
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

        return true;
    }

    private static function stopServing(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
        if (self::$dir !== '') {
            exec('rm -rf ' . escapeshellarg(self::$dir));
        }
        if (self::$db !== null && self::$versions !== null) {
            self::q('DELETE FROM 202_version');
            foreach (self::$versions as $version) {
                self::row('202_version', ['version' => $version]);
            }
        }
    }

    private static function requireServed(): void
    {
        if (self::$db === null || !is_resource(self::$server)) {
            self::markTestSkipped('Needs a 202-config.php naming the scratch database, and P202_TEST_DB_*.');
        }
    }

    private static function served(int $userId, int $role): void
    {
        self::forget($userId);
        self::q("INSERT INTO 202_users SET user_id = $userId, user_name = 'served$userId',"
            . " user_email = 'served$userId@example.com', user_dash_email = '',"
            . ' user_pass = ' . self::str(password_hash(self::$password, PASSWORD_DEFAULT)) . ','
            . " user_timezone = 'UTC', user_time_register = 0, install_hash = '', user_hash = '',"
            . " secret_key = REPEAT('k', 48), p202_customer_api_key = " . self::str(self::$licence));
        self::row('202_users_pref', ['user_id' => $userId]);
        self::row('202_user_role', ['user_id' => $userId, 'role_id' => $role]);
        // Confirmed a minute ago, so the sign-in goes on when no answer comes.
        self::q('REPLACE INTO 202_licence_answers (key_sha256, valid_yes, valid_at)'
            . ' VALUES (SHA2(' . self::str(self::$licence) . ', 256), 1, UNIX_TIMESTAMP() - 60)');
    }

    private static function forget(int $userId): void
    {
        foreach (
            ['202_api_keys', '202_auth_keys', '202_user_role', '202_users_pref', '202_user_two_factor',
            '202_user_recovery_codes', '202_integration_secrets', '202_users'] as $table
        ) {
            self::q("DELETE FROM $table WHERE user_id = $userId");
        }
        self::q("DELETE FROM 202_users_log WHERE user_name = 'served$userId'");
        self::q('DELETE FROM 202_licence_answers WHERE key_sha256 = SHA2(' . self::str(self::$licence) . ', 256)');
    }

    private static function key(int $userId, ?string $scope, ?string $label): string
    {
        $key = bin2hex(random_bytes(32));
        \Prosper202\User\ApiKeyStore::insert(self::requireScratch(), $userId, $key, $scope, $label, time());

        return $key;
    }

    /**
     * @param list<string> $headers
     * @param array<string, string>|null $form
     * @return array{0: int, 1: array<string, mixed>|null, 2: string, 3: string} status, JSON, body, Location
     */
    private static function call(string $method, string $path, string $jar = '', array $headers = [], ?string $body = null, ?array $form = null): array
    {
        $ch = curl_init(self::$base . $path);
        $options = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_USERAGENT => self::$agent, CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*'];
        if ($jar !== '') {
            $options[CURLOPT_COOKIEFILE] = $jar;
            $options[CURLOPT_COOKIEJAR] = $jar;
        }
        if ($form !== null) {
            $options[CURLOPT_POSTFIELDS] = http_build_query($form);
        } elseif ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
            $headers[] = 'Content-Type: application/json';
        }
        $options[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($ch, $options);
        $raw = curl_exec($ch);
        self::assertIsString($raw, 'the server answered nothing: ' . curl_error($ch));
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $location = (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL);
        curl_close($ch);
        $decoded = json_decode($raw, true);

        return [$status, is_array($decoded) ? $decoded : null, $raw, $location];
    }

    /** @return array{0: int, 1: array<string, mixed>|null, 2: string, 3: string} */
    private static function api(string $method, string $path, string $key, ?array $body = null): array
    {
        return self::call(
            $method,
            '/api/v3' . $path,
            '',
            ['Authorization: Bearer ' . $key],
            $body === null ? null : (string) json_encode($body)
        );
    }

    /** A cookie jar signed in through 202-login.php; $landing is set to where the sign-in sent it. */
    private static function signIn(int $userId, string $loginQuery = '', ?string &$landing = null, string $jar = ''): string
    {
        $jar = $jar === '' ? self::$dir . '/jar-' . bin2hex(random_bytes(4)) : $jar;
        [, , $page] = self::call('GET', '/202-login.php' . $loginQuery, $jar);
        self::assertSame(1, preg_match('/name="token" value="([^"]+)"/', $page, $m), 'the sign-in form carries a token');
        $fields = ['token' => $m[1], 'user_name' => 'served' . $userId, 'user_pass' => self::$password];
        [$status, , , $landing] = self::call('POST', '/202-login.php' . $loginQuery, $jar, [], null, $fields);
        self::assertSame(302, $status, 'the sign-in redirects into the app');
        self::licenceConfirmed($jar);

        return $jar;
    }

    /** The pages' licence gate as a browser whose key the service confirmed has it (SessionSignInServedIntegrationTest). */
    private static function licenceConfirmed(string $jar): void
    {
        $id = null;
        foreach (file($jar, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $fields = explode("\t", $line);
            if (count($fields) === 7 && $fields[5] === 'PHPSESSID') {
                $id = $fields[6];
            }
        }
        self::assertIsString($id, 'the jar holds the session cookie');
        self::assertSame(1, preg_match('/^[A-Za-z0-9,-]+$/', $id), 'a session id names a file');
        $file = self::$dir . '/sessions/sess_' . $id;
        self::assertFileExists($file);
        self::assertNotFalse(file_put_contents($file, 'valid_key|b:1;', FILE_APPEND));
    }

    private static function csrf(string $jar): string
    {
        [, $body, $raw] = self::call('GET', '/api/v3/me', $jar);
        $token = $body['data']['auth']['csrf_token'] ?? null;
        self::assertIsString($token, $raw);
        self::assertNotSame('', $token);

        return $token;
    }

    private static function serverLog(): string
    {
        return "\nserver log:\n" . (string) @file_get_contents(self::$dir . '/server.log');
    }
}
