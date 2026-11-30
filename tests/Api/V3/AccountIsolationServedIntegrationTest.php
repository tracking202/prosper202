<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\DataSeeder;

/**
 * No GET route of the v3 API answers one account with another account's rows
 * (documentation/invariants/auth.md, AUTH-12).
 *
 * Every GET registration in api/v3/index.php (read from its tokens,
 * ReadsRouteRegistrations) is requested through `php -S` over a real
 * database, by three keys: the owner of the data, an Admin of another
 * account and a Campaign manager of another account. The owner's account
 * holds one row in every table of the schema, every text column carrying a
 * marker and every id column the same id, so a route's `{id}` names the
 * owner's row whatever the route reads; the other accounts hold nothing.
 *
 * A response to another account that carries the marker, the owner's user
 * id or name is a leak. The owner's own requests say which routes can show
 * the marker at all: a route that shows the owner nothing proves nothing
 * about anybody else, and the count of routes that do is asserted.
 *
 * What an Admin is given of another account on purpose is listed in
 * ADMIN_READS, each with why.
 *
 * Not seen: a row with no text column and no user id in the answer, a route
 * that needs a query parameter to select rows, and every write.
 *
 * @group integration
 */
final class AccountIsolationServedIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;
    use ReadsRouteRegistrations;

    private const OWNER = 995041;
    private const ADMIN = 995042;
    private const MANAGER = 995043;
    private const ROW_ID = 8300411;
    private const MARKER = 'zqxowner9950';

    /**
     * Routes on which an Admin of another account reads the owner's rows by
     * design. A path as registered => why.
     */
    private const ADMIN_READS = [
        '/users' => 'Account > Users lists every user of the install to an Admin',
        '/users/{id}' => 'an Admin reads a user it may manage (requireSelfOrAdmin)',
        '/system/errors' => 'the install\'s database error log has no owner; Settings shows it to an Admin',
        '/system/login-log' => 'the install\'s sign-in log is every user\'s; Settings shows it to an Admin',
    ];

    /** The query strings another account asks each route with. */
    private const ASKED_WITH = [
        '',
        '?user_id=' . self::OWNER,
        '?aff_campaign_id=' . self::ROW_ID,
        '?click_id=' . self::ROW_ID,
        '?ppc_account_id=' . self::ROW_ID . '&aff_network_id=' . self::ROW_ID,
    ];

    /** The resources of index.php's $crudMap. */
    private const CRUD = [
        'campaigns', 'aff-networks', 'ppc-networks', 'ppc-accounts', 'trackers', 'landing-pages', 'text-ads',
        'forecast-events',
    ];

    /** Tables the fixture leaves alone: the install\'s own, and the accounts it makes itself. */
    private const NOT_FILLED = [
        '202_users', '202_users_pref', '202_api_keys', '202_user_role', '202_roles', '202_permissions',
        '202_role_permission', '202_version',
    ];

    /** @var resource|null */
    private static $server = null;
    private static string $base = '';
    private static string $log = '';
    private static string $state = '';
    /** @var array<string, string> */
    private static array $keys = [];
    /** @var list<string> */
    private static array $filled = [];
    /** @var array<string, string> table => the column its fixture row is found by */
    private static array $cleanup = [];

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

        self::$state = sys_get_temp_dir() . '/p202-isolation-' . bin2hex(random_bytes(6));
        mkdir(self::$state, 0700);
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($probe, false);
        $port = (int) substr($name, strrpos($name, ':') + 1);
        fclose($probe);
        self::$log = (string) tempnam(sys_get_temp_dir(), 'p202srv');
        $env = getenv();
        $env['P202_SERVER_STATE_DIR'] = self::$state;
        $env['PHP_CLI_SERVER_WORKERS'] = '2';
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

    private static function cleanUp(): void
    {
        self::$db->query('SET FOREIGN_KEY_CHECKS = 0');
        foreach (self::$cleanup as $table => $column) {
            self::$db->query("DELETE FROM `$table` WHERE `$column` = "
                . ($column === 'user_id' ? self::OWNER : self::ROW_ID));
        }
        foreach ([self::OWNER, self::ADMIN, self::MANAGER] as $user) {
            foreach (['202_api_keys', '202_user_role', '202_users_pref', '202_users'] as $table) {
                self::$db->query("DELETE FROM $table WHERE user_id = $user");
            }
        }
        self::$db->query('SET FOREIGN_KEY_CHECKS = 1');
    }

    private static function seed(): void
    {
        $db = self::requireScratch();
        self::fixtureTables();
        self::cleanUp();
        $seeder = new DataSeeder($db);
        $seeder->seedRoles();
        $seeder->seedPermissions();
        $seeder->seedRolePermissions();
        foreach ([self::OWNER => 2, self::ADMIN => 2, self::MANAGER => 3] as $user => $role) {
            self::user($user);
            self::q("UPDATE 202_users SET install_hash = 'isolation-install' WHERE user_id = $user");
            self::q('INSERT INTO 202_users_pref SET user_id = ' . $user);
            self::q("INSERT INTO 202_user_role (user_id, role_id) VALUES ($user, $role)");
        }
        self::q("UPDATE 202_users SET user_name = '" . self::MARKER . "name', user_email = '" . self::MARKER
            . "@example.com' WHERE user_id = " . self::OWNER);
        foreach (['owner' => self::OWNER, 'admin' => self::ADMIN, 'manager' => self::MANAGER] as $name => $user) {
            $key = bin2hex(random_bytes(32));
            self::q("INSERT INTO 202_api_keys (user_id, api_key, scope, label, created_at) VALUES ($user, "
                . self::str($key) . ', NULL, NULL, ' . time() . ')');
            self::$keys[$name] = $key;
        }
        self::fill();
    }

    /** Which tables get a fixture row, and the column it is removed by. */
    private static function fixtureTables(): void
    {
        $columns = self::$db->query('SELECT c.TABLE_NAME, c.COLUMN_NAME, c.COLUMN_KEY FROM information_schema.COLUMNS c'
            . ' JOIN information_schema.TABLES t ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME'
            . " WHERE c.TABLE_SCHEMA = DATABASE() AND t.TABLE_TYPE = 'BASE TABLE' ORDER BY c.TABLE_NAME, c.ORDINAL_POSITION");
        self::assertInstanceOf(\mysqli_result::class, $columns);
        $by = [];
        foreach ($columns as $column) {
            $by[(string) $column['TABLE_NAME']][(string) $column['COLUMN_NAME']] = (string) $column['COLUMN_KEY'];
        }
        self::$cleanup = [];
        foreach ($by as $table => $cols) {
            if (in_array($table, self::NOT_FILLED, true)) {
                continue;
            }
            if (isset($cols['user_id'])) {
                self::$cleanup[$table] = 'user_id';
                continue;
            }
            foreach ($cols as $name => $key) {
                if ($key === 'PRI' && str_ends_with($name, '_id')) {
                    self::$cleanup[$table] = $name;
                    break;
                }
            }
        }
    }

    /** One row of the owner's in every fixture table: the marker in each text column, ROW_ID in each id column. */
    private static function fill(): void
    {
        $db = self::$db;
        $db->query("SET SESSION sql_mode = ''");
        $db->query('SET FOREIGN_KEY_CHECKS = 0');
        $now = time();
        self::$filled = [];
        foreach (array_keys(self::$cleanup) as $table) {
            $columns = $db->query('SELECT COLUMN_NAME, DATA_TYPE, COLUMN_TYPE, CHARACTER_MAXIMUM_LENGTH, EXTRA'
                . " FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$table'"
                . ' ORDER BY ORDINAL_POSITION');
            $set = [];
            foreach ($columns as $c) {
                $name = (string) $c['COLUMN_NAME'];
                $type = strtolower((string) $c['DATA_TYPE']);
                $small = in_array($type, ['tinyint', 'smallint'], true);
                if (str_contains((string) $c['EXTRA'], 'GENERATED')) {
                    continue;
                }
                if ($name === 'user_id') {
                    $value = (string) self::OWNER;
                } elseif (in_array($type, ['tinyint', 'smallint', 'mediumint', 'int', 'bigint'], true)) {
                    if (str_ends_with($name, '_id') || str_contains((string) $c['EXTRA'], 'auto_increment')) {
                        if ($small && $name === self::$cleanup[$table]) {
                            // A row that could not be found again by ROW_ID is not made.
                            continue 2;
                        }
                        if ($small) {
                            continue;
                        }
                        $value = (string) self::ROW_ID;
                    } elseif (preg_match('/delet|archiv|remov|disabl|hidden|revok|ended|ends_at|expire|filtered|bot/', $name) === 1) {
                        $value = '0';
                    } elseif (preg_match('/time|_at$|date|created|updated|stamp/', $name) === 1 && !$small) {
                        $value = (string) $now;
                    } else {
                        $value = '1';
                    }
                } elseif (in_array($type, ['decimal', 'float', 'double'], true)) {
                    $value = '1';
                } elseif (in_array($type, ['date', 'datetime', 'timestamp'], true)) {
                    $value = 'NOW()';
                } elseif ($type === 'enum' || $type === 'set') {
                    preg_match("/'((?:[^']|'')*)'/", (string) $c['COLUMN_TYPE'], $first);
                    $value = self::str(str_replace("''", "'", $first[1] ?? ''));
                } elseif ($type === 'json') {
                    $value = self::str('{"marker":"' . self::MARKER . '"}');
                } else {
                    $max = (int) ($c['CHARACTER_MAXIMUM_LENGTH'] ?? 0);
                    $value = self::str($max > 0 && $max < strlen(self::MARKER) ? substr(self::MARKER, 0, $max) : self::MARKER);
                }
                $set[] = "`$name` = $value";
            }
            if ($db->query("INSERT IGNORE INTO `$table` SET " . implode(', ', $set)) !== false && $db->affected_rows > 0) {
                self::$filled[] = $table;
            }
        }
        $db->query('SET FOREIGN_KEY_CHECKS = 1');
        $db->query(self::$strict);
    }

    /** @return array{0: int, 1: string} */
    private static function get(string $path, string $key): array
    {
        $ch = curl_init(self::$base . '/api/v3' . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $key]]);
        $raw = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        return [$status, $raw];
    }

    /** Whether an answer carries anything of the owner's. */
    private static function showsTheOwner(string $raw): bool
    {
        return stripos($raw, self::MARKER) !== false
            || preg_match('/"user_id"\s*:\s*"?' . self::OWNER . '\b/', $raw) === 1;
    }

    /** @return list<string> every GET path of the main router, as registered */
    private function getPaths(): array
    {
        $paths = [];
        foreach ($this->registrations(self::indexSource()) as $route) {
            if ($route['router'] !== '$router' || $route['method'] !== 'GET') {
                continue;
            }
            // The CRUD loop registers one path per resource.
            foreach (str_contains($route['path'], '{crud}') ? self::CRUD : [''] as $resource) {
                $paths[] = str_replace('{crud}', $resource, $route['path']);
            }
        }
        $paths = array_values(array_unique($paths));
        sort($paths);

        return $paths;
    }

    public function testNoGetRouteAnswersAnotherAccountWithTheOwnersRows(): void
    {
        self::requireScratch();
        self::assertGreaterThan(80, count(self::$filled), 'the fixture filled too few tables to prove anything');
        $paths = $this->getPaths();
        self::assertGreaterThan(150, count($paths));

        $shown = [];
        $leaks = [];
        $byDesign = [];
        $failed = [];
        $statuses = ['owner' => [], 'admin' => [], 'manager' => []];
        foreach ($paths as $registered) {
            $isUserRoute = str_starts_with($registered, '/users');
            $path = (string) preg_replace_callback(
                '/\{([A-Za-z]+)\}/',
                static fn (array $m): string => (string) ($isUserRoute && $m[1] === 'id' ? self::OWNER : self::ROW_ID),
                $registered
            );
            foreach (['owner', 'admin', 'manager'] as $who) {
                // Asked plainly, and naming the owner's account and rows in the filters a list may take.
                foreach ($who === 'owner' ? [''] : self::ASKED_WITH as $query) {
                    [$status, $raw] = self::get($path . $query, self::$keys[$who]);
                    self::assertNotSame(0, $status, "no answer for $path$query");
                    if ($query === '') {
                        $statuses[$who][$status] = ($statuses[$who][$status] ?? 0) + 1;
                    }
                    if ($status >= 500) {
                        $failed[] = "$who $registered$query";
                    }
                    if (!self::showsTheOwner($raw)) {
                        continue;
                    }
                    if ($who === 'owner') {
                        $shown[] = $registered;
                    } elseif ($who === 'admin' && isset(self::ADMIN_READS[$registered])) {
                        $byDesign[$registered] = true;
                    } else {
                        $leaks[] = "$who GET $registered$query ($status): " . substr($raw, 0, 300);
                    }
                }
            }
        }
        if (getenv('P202_ISOLATION_REPORT') === '1') {
            fwrite(STDERR, "\nfilled " . count(self::$filled) . ' tables; ' . count($paths) . ' GET routes; the owner is shown its rows on '
                . count($shown) . "\nstatuses: " . json_encode($statuses) . "\nshown: " . implode(' ', $shown) . "\n5xx: " . implode(', ', $failed) . "\n");
        }

        self::assertSame([], $leaks, implode("\n", $leaks));
        // The probe can see: the owner reads its own rows on these many routes.
        self::assertGreaterThanOrEqual(40, count($shown), implode(' ', $shown));
        // The list only shrinks: an entry the Admin was not shown the owner on is taken out.
        self::assertSame(array_keys(self::ADMIN_READS), array_keys(array_intersect_key(self::ADMIN_READS, $byDesign)));
    }
}
