<?php

declare(strict_types=1);

namespace Tests\Setup;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\DataSeeder;
use Tests\Api\V3\RolePermissionTest;

/**
 * Who may read, add, change and remove a traffic source's custom variables:
 * every seeded role, on Setup › Traffic Sources, the endpoint its dialog
 * posts to, and /api/v3, served by `php -S` over the scratch database and
 * signed in as a person signs in. The dialog posts the whole list, so a
 * variable left out of it is one removed.
 *
 * Needs a 202-config.php naming the scratch database and P202_TEST_DB_*.
 *
 * @group integration
 */
final class SourceVariablesRolesServedIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 4310;
    private const NAME = 'varroles4310';
    private const PASSWORD = 'source-variables-pw';
    private const LICENCE_KEY = 'source-variables-licence';
    private const SOURCE = 431001;
    private const NEEDS_REMOVE = "'remove_traffic_source' permission";
    private const NEEDS_SETUP = "'access_to_setup_section' permission";

    /** @var resource|null */
    private static $server = null;
    private static string $base = '';
    private static string $dir = '';
    private static string $key = '';
    /** @var list<string>|null */
    private static ?array $versions = null;
    private string $jar = '';
    private string $token = '';
    /** @var list<int> */
    private array $ids = [];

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

        self::$dir = sys_get_temp_dir() . '/p202-variable-roles-' . bin2hex(random_bytes(6));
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
        self::$server = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' . self::$dir . '/server.log',
                '-d', 'session.save_path=' . self::$dir . '/sessions', '-S', "127.0.0.1:$port", '-t', $root],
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
        if (self::$dir !== '') {
            exec('rm -rf ' . escapeshellarg(self::$dir));
        }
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
        self::cleanUp();
        self::q('INSERT INTO 202_users SET user_id = ' . self::USER . ', user_name = ' . self::str(self::NAME) . ','
            . " user_email = 'varroles@example.com', user_dash_email = '',"
            . ' user_pass = ' . self::str(password_hash(self::PASSWORD, PASSWORD_DEFAULT)) . ','
            . " user_timezone = 'UTC', user_time_register = 0, install_hash = '', user_hash = '',"
            . " secret_key = REPEAT('k', 48), p202_customer_api_key = " . self::str(self::LICENCE_KEY));
        self::row('202_users_pref', ['user_id' => self::USER]);
        self::q('INSERT INTO 202_licence_answers (key_sha256, valid_yes, valid_at)'
            . ' VALUES (SHA2(' . self::str(self::LICENCE_KEY) . ', 256), 1, UNIX_TIMESTAMP() - 60)');
        self::$key = bin2hex(random_bytes(32));
        self::q('INSERT INTO 202_api_keys (user_id, api_key, scope, label, created_at) VALUES ('
            . self::USER . ', ' . self::str(self::$key) . ', NULL, NULL, ' . time() . ')');
        self::row('202_ppc_networks', ['ppc_network_id' => self::SOURCE, 'user_id' => self::USER,
            'ppc_network_name' => 'Role Source', 'ppc_network_time' => time()]);
    }

    private static function cleanUp(): void
    {
        self::q('DELETE FROM 202_ppc_network_variables WHERE ppc_network_id = ' . self::SOURCE);
        foreach (['202_ppc_networks', '202_api_keys', '202_auth_keys', '202_user_role', '202_users_pref', '202_users'] as $table) {
            self::q("DELETE FROM $table WHERE user_id = " . self::USER);
        }
        self::q('DELETE FROM 202_users_log WHERE user_name = ' . self::str(self::NAME));
        self::q('DELETE FROM 202_licence_answers WHERE key_sha256 = SHA2(' . self::str(self::LICENCE_KEY) . ', 256)');
    }

    /**
     * @param list<string> $headers
     * @return array{0: int, 1: string}
     */
    private function call(string $method, string $path, array $headers = [], ?string $body = null, string $jar = ''): array
    {
        $ch = curl_init(self::$base . $path);
        $options = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (variable roles test)', CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*'];
        if ($jar !== '') {
            $options[CURLOPT_COOKIEFILE] = $jar;
            $options[CURLOPT_COOKIEJAR] = $jar;
        }
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($ch, $options);
        $raw = curl_exec($ch);
        self::assertIsString($raw, 'the server answered nothing: ' . curl_error($ch));
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        return [$status, $raw];
    }

    /** @return array{0: int, 1: string} the API's answer to the user's key */
    private function api(string $method, string $path, ?array $body = null): array
    {
        return $this->call($method, '/api/v3/ppc-networks/' . self::SOURCE . '/variables' . $path,
            ['Authorization: Bearer ' . self::$key, 'Content-Type: application/json'],
            $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR));
    }

    /** @return array{0: int, 1: string} the dialog's endpoint's answer to the signed-in session */
    private function dialog(array $post): array
    {
        return $this->call('POST', '/tracking202/ajax/custom_variables.php', [],
            http_build_query($post + ['ppc_network_id' => self::SOURCE, 'token' => $this->token]), $this->jar);
    }

    /** The user in $role, signed in through 202-login.php, with two saved variables. */
    private function as(int $role): void
    {
        self::row('202_user_role', ['user_id' => self::USER, 'role_id' => $role]);
        $this->jar = self::$dir . '/jar-' . bin2hex(random_bytes(4));
        [, $page] = $this->call('GET', '/202-login.php', [], null, $this->jar);
        self::assertSame(1, preg_match('/name="token" value="([^"]+)"/', $page, $m), 'the sign-in form carries a token');
        [$status] = $this->call('POST', '/202-login.php', [],
            http_build_query(['token' => $m[1], 'user_name' => self::NAME, 'user_pass' => self::PASSWORD]), $this->jar);
        self::assertSame(302, $status, 'the sign-in redirects into the app');
        [$status, $me] = $this->call('GET', '/api/v3/me', [], null, $this->jar);
        self::assertSame(200, $status, $me);
        $this->token = (string) json_decode($me, true)['data']['auth']['csrf_token'];
        self::assertNotSame('', $this->token);
        // The licence gate as it stands in a browser whose key was confirmed: the
        // session remembers it, and no page asks the licence service.
        self::assertSame(1, preg_match('/\tPHPSESSID\t([A-Za-z0-9,-]+)/', (string) file_get_contents($this->jar), $m));
        self::assertNotFalse(file_put_contents(self::$dir . '/sessions/sess_' . $m[1], 'valid_key|b:1;', FILE_APPEND));

        $this->ids = [];
        foreach (['Ad id' => 'adid', 'Set id' => 'setid'] as $name => $parameter) {
            $this->ids[] = self::insert('INSERT INTO 202_ppc_network_variables SET ppc_network_id = ' . self::SOURCE
                . ', name = ' . self::str($name) . ", parameter = '$parameter', placeholder = '{{$parameter}}'");
        }
    }

    /** @return list<string> the source's live variables */
    private static function live(): array
    {
        $found = self::$db->query("SELECT CONCAT(name, '|', parameter, '|', placeholder) AS v FROM 202_ppc_network_variables"
            . ' WHERE ppc_network_id = ' . self::SOURCE . ' AND deleted = 0 ORDER BY ppc_variable_id');
        self::assertInstanceOf(\mysqli_result::class, $found);

        return array_column($found->fetch_all(MYSQLI_ASSOC), 'v');
    }

    /** @return array<string, string> */
    private static function posted(int|string $id, string $name, string $parameter): array
    {
        return ['id' => (string) $id, 'name' => $name, 'parameter' => $parameter, 'placeholder' => '{' . $parameter . '}'];
    }

    /** @return array<string, array{int, bool, bool}> */
    public static function roles(): array
    {
        $rows = [];
        foreach (RolePermissionTest::SOURCE_VARIABLES as $id => [$name, $write, $remove]) {
            $rows[$name] = [$id, $write, $remove];
        }

        return $rows;
    }

    private const SAVED = ['Ad id|adid|{adid}', 'Set id|setid|{setid}'];

    /** @dataProvider roles */
    public function testTheApi(int $role, bool $write, bool $remove): void
    {
        $this->as($role);
        [$first, $second] = $this->ids;

        [$status, $body] = $this->api('GET', '');
        self::assertSame($write ? 200 : 403, $status, $body);
        [$status, $body] = $this->api('POST', '', ['name' => 'New', 'parameter' => 'new', 'placeholder' => '{new}']);
        self::assertSame($write ? 201 : 403, $status, $body);
        if (!$write) {
            self::assertStringContainsString(self::NEEDS_SETUP, $body);
        }
        [$status, $body] = $this->api('PUT', "/$first", ['name' => 'Ad']);
        self::assertSame($write ? 200 : 403, $status, $body);
        $now = $write ? ['Ad|adid|{adid}', 'Set id|setid|{setid}', 'New|new|{new}'] : self::SAVED;
        self::assertSame($now, self::live());

        foreach (['name', 'parameter', 'placeholder'] as $field) {
            [$status, $body] = $this->api('PUT', "/$second", [$field => ' ']);
            self::assertSame($write ? 422 : 403, $status, "a blank $field: $body");
        }
        self::assertSame($now, self::live());

        foreach (['?dry_run=1' => 200, '?staged=1' => 202, '' => 204] as $query => $done) {
            [$status, $body] = $this->api('DELETE', "/$second$query");
            self::assertSame($remove ? $done : 403, $status, "DELETE $query: $body");
            if (!$remove) {
                self::assertStringContainsString(self::NEEDS_REMOVE, $body);
            }
        }
        self::assertSame($remove ? [$now[0], $now[2]] : $now, self::live());
    }

    /** @dataProvider roles */
    public function testThePageAndItsDialog(int $role, bool $write, bool $remove): void
    {
        $this->as($role);
        [$first, $second] = $this->ids;

        [$status, $page] = $this->call('GET', '/tracking202/setup/ppc_accounts.php', [], null, $this->jar);
        if ($write) {
            self::assertSame(200, $status);
            self::assertSame(1, substr_count($page, 'data-bs-target="#variables-modal"'), 'the source has its variables button');
            self::assertStringContainsString('id="variables-form" data-can-remove="' . ($remove ? '1' : '0') . '"', $page);
            self::assertSame($remove ? 0 : 1, substr_count($page, 'A Super user or Admin removes one.'));
            self::assertSame($remove ? 1 : 0, substr_count($page, 'name="delete_ppc_network_id"'), 'removing the source is offered to the same roles');
        } else {
            self::assertStringNotContainsString('variables-modal', $page);
            self::assertStringNotContainsString('Ad id', $page);
        }

        // Add one, change one.
        [$status, $body] = $this->dialog(['post_vars' => 1, 'vars' => [
            self::posted($first, 'Ad', 'ad'), self::posted($second, 'Set id', 'setid'), self::posted('false', 'New', 'new')]]);
        if (!$write) {
            self::assertSame(403, $status);
            self::assertStringContainsString(self::NEEDS_SETUP, $body);
            self::assertSame(self::SAVED, self::live());
            [$status] = $this->dialog(['delete_vars' => 1]);
            self::assertSame(403, $status);
            self::assertSame(self::SAVED, self::live());

            return;
        }
        self::assertSame([200, 'DONE!'], [$status, $body]);
        $now = ['Ad|ad|{ad}', 'Set id|setid|{setid}', 'New|new|{new}'];
        self::assertSame($now, self::live());
        $third = self::insert('INSERT INTO 202_ppc_network_variables SET ppc_network_id = ' . self::SOURCE
            . ", name = 'Late', parameter = 'late', placeholder = '{late}'");
        $now[] = 'Late|late|{late}';
        $new = $third - 1;

        // No role blanks one: spaces, an empty field, a field left out, a list for a field.
        $rest = [self::posted($second, 'Set id', 'setid'), self::posted($new, 'New', 'new'), self::posted($third, 'Late', 'late')];
        foreach ([['name' => ' '], ['parameter' => ''], ['placeholder' => null], ['name' => ['x']]] as $change) {
            $blank = array_filter(array_merge(self::posted($first, 'Changed', 'changed'), $change), static fn ($v): bool => $v !== null);
            [$status, $body] = $this->dialog(['post_vars' => 1, 'vars' => [...$rest, $blank]]);
            self::assertSame(400, $status, json_encode($change) . " $body");
            self::assertStringContainsString("Fill in every variable's name", $body);
            self::assertSame($now, self::live(), 'nothing of the list was written');
        }
        // Nor names one that is not there: another source's id, one that is not an id, one twice.
        foreach (['999999999', $first . 'abc', '0', (string) $second] as $id) {
            [$status, $body] = $this->dialog(['post_vars' => 1, 'vars' => [...$rest, self::posted($first, 'Changed', 'changed'), self::posted($id, 'Odd', 'odd')]]);
            self::assertSame(409, $status, "$id: $body");
            self::assertSame($now, self::live());
        }

        // Left out, replaced by a new row, and all cleared.
        $removals = [
            'left out' => [$rest, ['Set id|setid|{setid}', 'New|new|{new}', 'Late|late|{late}']],
            'replaced' => [[...array_slice($rest, 0, 2), self::posted('false', 'Ad', 'ad')], ['Set id|setid|{setid}', 'New|new|{new}', 'Ad|ad|{ad}']],
        ];
        foreach ($removals as $how => [$vars, $after]) {
            [$status, $body] = $this->dialog(['post_vars' => 1, 'vars' => $vars]);
            if ($remove) {
                self::assertSame([200, 'DONE!'], [$status, $body], $how);
                self::assertSame($after, self::live(), $how);
            } else {
                self::assertSame(403, $status, "$how: $body");
                self::assertStringContainsString(self::NEEDS_REMOVE, $body);
                self::assertStringContainsString('leaves out: Ad', $body, 'the variable is named');
                self::assertSame($now, self::live(), "$how: nothing was written");
            }
        }
        [$status, $body] = $this->dialog(['delete_vars' => 1]);
        self::assertSame($remove ? 200 : 403, $status, $body);
        self::assertSame($remove ? [] : $now, self::live());
        if (!$remove) {
            self::assertStringContainsString(self::NEEDS_REMOVE, $body);
        }
    }
}
