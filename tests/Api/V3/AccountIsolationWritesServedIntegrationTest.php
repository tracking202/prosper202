<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\DataSeeder;
use Tests\Support\OpenApiBlocks;

/**
 * No write route of the v3 API lets one account change another account's
 * rows, and none answers a record of another account otherwise than a record
 * that does not exist (documentation/invariants/auth.md, AUTH-25).
 *
 * Every POST, PUT, PATCH and DELETE registration on the main router of
 * api/v3/index.php (read from its tokens, ReadsRouteRegistrations; the CRUD
 * loop once per resource) is requested through `php -S` over a real
 * database, by an Admin and a Campaign manager of other accounts. The owner's
 * account holds one row in every table of the schema, every text column
 * carrying a marker and every id column the same id, so a route's `{id}` (and
 * a string key, as the marker) names the owner's row whatever the route
 * writes. Each route is asked twice with each of two bodies, `{}` and one
 * built from the operation's request schema in docs/openapi.yaml (an `_id`
 * field the owner's id, an `_ids` list of it, a string the marker, a number
 * 1): once naming the owner's records and once naming records that do not
 * exist, path and body alike.
 *
 *  - Nothing of the owner's changes: every row of the owner's, read as a
 *    checksum of each fixture table's rows, is the same after the request.
 *  - The answer naming the owner's records is the answer naming none: the
 *    same status and the same error code. A different answer tells the
 *    other account the record exists.
 *
 * What an Admin may change of another account on purpose is listed in
 * ADMIN_WRITES, each with why. The preview, stage and write-preview routers
 * (`?dry_run=1`, `--staged`) run the same handlers and are not asked here.
 *
 * Not seen: a write whose body needs a value the schema does not suggest to
 * reach the owner's row (the bodies are generic), a row of a table with
 * neither user_id nor an id primary key, and server state outside the
 * database.
 *
 * @group integration
 */
final class AccountIsolationWritesServedIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;
    use ReadsRouteRegistrations;

    private const OWNER = 995051;
    private const ADMIN = 995052;
    private const MANAGER = 995053;
    private const ROW_ID = 8300511;
    private const MISSING_ID = 8300599;
    private const MARKER = 'zqxowner9951';
    private const MISSING_KEY = 'zqxnobody9951';

    /**
     * Routes on which an Admin of another account changes the owner's rows,
     * or answers the owner's records apart from missing ones, by design.
     * Method and path as registered => why.
     */
    private const ADMIN_WRITES = [
        'PUT /users/{id}' => self::ADMIN_SEES_USERS,
        'DELETE /users/{id}/api-keys/{keyId}' => self::ADMIN_SEES_USERS,
        'DELETE /users/{id}/click-filter/entries/{entryId}' => self::ADMIN_SEES_USERS,
        'DELETE /users/{id}/roles/{roleId}' => self::ADMIN_SEES_USERS,
        'POST /users/{id}/api-keys' => self::ADMIN_SEES_USERS,
        'POST /users/{id}/api-keys/replace' => self::ADMIN_SEES_USERS,
        'POST /users/{id}/click-filter/entries' => self::ADMIN_SEES_USERS,
        'POST /users/{id}/identity-key/rotate' => self::ADMIN_SEES_USERS,
        'POST /users/{id}/roles' => self::ADMIN_SEES_USERS,
        'PUT /users/{id}/click-filter' => self::ADMIN_SEES_USERS,
        'PUT /users/{id}/click-filter/entries/{entryId}' => self::ADMIN_SEES_USERS,
        'PUT /users/{id}/preferences' => self::ADMIN_SEES_USERS,
    ];

    /**
     * Why an Admin is answered 403, not 404, for a user it may not change:
     * GET /users lists every user of the install to an Admin, so the user's
     * existence is no secret, and the refusal names the permission it lacks
     * (the owner is an Admin, whom only add_edit_delete_admin changes, AUTH-09).
     * Nothing of the owner's changes: the first assertion still holds.
     */
    private const ADMIN_SEES_USERS = 'an Admin reads every user (GET /users); changing an Admin is refused as forbidden, AUTH-09';

    /** The resources of index.php's $crudMap. */
    private const CRUD = [
        'campaigns', 'aff-networks', 'ppc-networks', 'ppc-accounts', 'trackers', 'landing-pages', 'text-ads',
        'forecast-events',
    ];

    /** Tables the fixture leaves alone: the install's own, and the accounts it makes itself. */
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
    /** @var array<string, string> table => the column its fixture row is found by */
    private static array $cleanup = [];
    private static string $snapshotSql = '';
    private static ?int $filledAt = null;
    /** @var list<string> the fixture's statements, made once */
    private static array $inserts = [];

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

        self::$state = sys_get_temp_dir() . '/p202-isolation-w-' . bin2hex(random_bytes(6));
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
            $ids = $column === 'user_id'
                ? implode(', ', [self::OWNER, self::ADMIN, self::MANAGER])
                : self::ROW_ID . ', ' . self::MISSING_ID;
            self::$db->query("DELETE FROM `$table` WHERE `$column` IN ($ids)");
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
        if (self::$snapshotSql === '') {
            self::fixtureTables();
        }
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

    /** Which tables get a fixture row, the column it is found by, and the checksum of the owner's rows. */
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
        $parts = [];
        foreach ($by as $table => $cols) {
            if (in_array($table, self::NOT_FILLED, true)) {
                continue;
            }
            $found = null;
            if (isset($cols['user_id'])) {
                $found = 'user_id';
            } else {
                foreach ($cols as $name => $key) {
                    if ($key === 'PRI' && str_ends_with($name, '_id')) {
                        $found = $name;
                        break;
                    }
                }
            }
            if ($found === null) {
                continue;
            }
            self::$cleanup[$table] = $found;
            $row = implode(', ', array_map(static fn (string $c): string => "IFNULL(`$c`, '\\\\N')", array_keys($cols)));
            $owner = $found === 'user_id' ? self::OWNER : self::ROW_ID;
            $parts[] = "SELECT '$table' AS t, COUNT(*) AS n, IFNULL(BIT_XOR(CRC32(CONCAT_WS('|', $row))), 0) AS h"
                . " FROM `$table` WHERE `$found` = $owner";
        }
        self::$snapshotSql = implode(' UNION ALL ', $parts);
    }

    /** One row of the owner's in every fixture table: the marker in each text column, ROW_ID in each id column. */
    private static function fill(): void
    {
        $db = self::$db;
        $db->query("SET SESSION sql_mode = ''");
        $db->query('SET FOREIGN_KEY_CHECKS = 0');
        // One time for every fill, so a fixture made again is the same rows.
        $now = self::$filledAt ??= time();
        if (self::$inserts !== []) {
            foreach (self::$inserts as $insert) {
                $db->query($insert);
            }
            $db->query('SET FOREIGN_KEY_CHECKS = 1');
            $db->query(self::$strict);

            return;
        }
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
                    $value = "FROM_UNIXTIME($now)";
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
            self::$inserts[] = "INSERT IGNORE INTO `$table` SET " . implode(', ', $set);
            $db->query(end(self::$inserts));
        }
        $db->query('SET FOREIGN_KEY_CHECKS = 1');
        $db->query(self::$strict);
    }

    /** @return array<string, string> table => the owner's rows' count and checksum */
    private static function snapshot(): array
    {
        $result = self::$db->query(self::$snapshotSql);
        self::assertInstanceOf(\mysqli_result::class, $result, (string) self::$db->error);
        $out = [];
        foreach ($result as $row) {
            $out[(string) $row['t']] = $row['n'] . ':' . $row['h'];
        }

        return $out;
    }

    /** @return array{0: int, 1: string} */
    private static function send(string $method, string $path, ?array $body, string $key): array
    {
        $ch = curl_init(self::$base . '/api/v3' . $path);
        $headers = ['Authorization: Bearer ' . $key];
        $options = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CUSTOMREQUEST => $method];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            $options[CURLOPT_POSTFIELDS] = json_encode($body === [] ? new \stdClass() : $body);
        }
        $options[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($ch, $options);
        $raw = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        return [$status, $raw];
    }

    /** The status and the error code of an answer, which a missing record and another account's must share. */
    private static function verdict(int $status, string $raw): string
    {
        $decoded = json_decode($raw, true);
        $code = is_array($decoded) ? ($decoded['error']['code'] ?? $decoded['code'] ?? $decoded['error'] ?? '') : '';

        return $status . ' ' . (is_string($code) ? $code : json_encode($code));
    }

    /**
     * A body from the operation's request schema, naming the owner's records
     * ($id, $key) or nobody's; null when the spec has no body to read.
     *
     * @param list<string> $lines docs/openapi.yaml
     * @return array<string, mixed>|null
     */
    private static function schemaBody(OpenApiBlocks $spec, array $lines, string $method, string $path, int $id, string $key): ?array
    {
        $specPath = (string) preg_replace('/\{[A-Za-z]+\}/', '{id}', $path);
        $properties = null;
        foreach ([$path, $specPath] as $candidate) {
            try {
                $properties = $spec->requestProperties(strtolower($method), $candidate);
                break;
            } catch (\RuntimeException) {
                $properties = null;
            }
        }
        if ($properties === null || $properties === []) {
            return null;
        }
        $body = [];
        foreach ($properties as $name => $property) {
            $indent = strlen($property['text']) - strlen(ltrim($property['text']));
            $type = 'string';
            for ($i = $property['line'] + 1; $i < count($lines); $i++) {
                $text = $lines[$i];
                if (trim($text) === '') {
                    continue;
                }
                if (strlen($text) - strlen(ltrim($text)) <= $indent) {
                    break;
                }
                if (preg_match('/^\s*type:\s*\[?\s*(\w+)/', $text, $m) === 1) {
                    $type = $m[1];
                    break;
                }
            }
            $body[$name] = match (true) {
                str_ends_with($name, '_ids') => [$id],
                str_ends_with($name, '_id') || $name === 'id' => $id,
                str_ends_with($name, '_key') || $name === 'key' => $key,
                $type === 'integer', $type === 'number' => 1,
                $type === 'boolean' => false,
                $type === 'array' => [],
                $type === 'object' => new \stdClass(),
                default => self::MARKER . 'w',
            };
        }

        return $body;
    }

    /** @return list<array{string, string}> every write of the main router, as [method, path] */
    private function writeRoutes(): array
    {
        $routes = [];
        foreach ($this->registrations(self::indexSource()) as $route) {
            if ($route['router'] !== '$router' || !in_array($route['method'], ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
                continue;
            }
            foreach (str_contains($route['path'], '{crud}') ? self::CRUD : [''] as $resource) {
                $routes[$route['method'] . ' ' . str_replace('{crud}', $resource, $route['path'])] = [
                    $route['method'],
                    str_replace('{crud}', $resource, $route['path']),
                ];
            }
        }
        ksort($routes);

        return array_values($routes);
    }

    public function testNoWriteRouteChangesOrRevealsAnotherAccountsRows(): void
    {
        self::requireScratch();
        $routes = $this->writeRoutes();
        self::assertGreaterThan(150, count($routes));
        $spec = new OpenApiBlocks();
        $lines = (array) file(dirname(__DIR__, 3) . '/docs/openapi.yaml', FILE_IGNORE_NEW_LINES);

        $changed = [];
        $told = [];
        $byDesign = [];
        $failed = [];
        $changeable = [];
        $adminAsked = [];
        $asked = 0;
        $before = self::snapshot();
        self::assertGreaterThan(80, count(array_filter($before, static fn (string $s): bool => !str_starts_with($s, '0:'))),
            'the fixture filled too few tables to prove anything');
        foreach ($routes as [$method, $registered]) {
            $isUserRoute = str_starts_with($registered, '/users');
            $owners = static fn (string $path): string => (string) preg_replace_callback(
                '/\{([A-Za-z]+)\}/',
                static fn (array $m): string => in_array($m[1], ['key', 'siteKey', 'ref'], true)
                    ? self::MARKER
                    : (string) ($isUserRoute && $m[1] === 'id' ? self::OWNER : self::ROW_ID),
                $path
            );
            $nobodys = static fn (string $path): string => (string) preg_replace_callback(
                '/\{([A-Za-z]+)\}/',
                static fn (array $m): string => in_array($m[1], ['key', 'siteKey', 'ref'], true)
                    ? self::MISSING_KEY
                    : (string) self::MISSING_ID,
                $path
            );
            $bodies = [
                'empty' => [$method === 'DELETE' ? null : [], $method === 'DELETE' ? null : []],
                'schema' => [
                    self::schemaBody($spec, $lines, $method, $registered, self::ROW_ID, self::MARKER),
                    self::schemaBody($spec, $lines, $method, $registered, self::MISSING_ID, self::MISSING_KEY),
                ],
            ];
            if ($bodies['schema'][0] === null) {
                unset($bodies['schema']);
            }
            // The probe can see: the owner's own write changes its rows on these routes.
            foreach ($bodies as $kind => [$ownersBody]) {
                [$status] = self::send($method, $owners($registered), $ownersBody, self::$keys['owner']);
                if (array_diff_assoc(self::snapshot(), $before) !== []) {
                    $changeable["$method $registered"] = true;
                    self::cleanUp();
                    self::seed();
                    $before = self::snapshot();
                }
            }
            foreach (['admin', 'manager'] as $who) {
                if ($who === 'admin') {
                    $adminAsked["$method $registered"] = true;
                }
                foreach ($bodies as $kind => [$ownersBody, $nobodysBody]) {
                    $asked++;
                    $label = "$who $method $registered ($kind body)";
                    [$status, $raw] = self::send($method, $owners($registered), $ownersBody, self::$keys[$who]);
                    self::assertNotSame(0, $status, "no answer: $label");
                    $after = self::snapshot();
                    $diff = array_keys(array_diff_assoc($after, $before));
                    if ($diff !== []) {
                        if ($who === 'admin' && isset(self::ADMIN_WRITES["$method $registered"])) {
                            $byDesign["$method $registered"] = true;
                        } else {
                            $changed[] = "$label ($status) changed the owner's " . implode(', ', $diff) . ': ' . substr($raw, 0, 200);
                        }
                        // Put the owner back for the routes after this one; a row the
                        // write left elsewhere can keep one from being made again,
                        // so the comparison starts afresh.
                        self::cleanUp();
                        self::seed();
                        $before = self::snapshot();
                    }
                    if ($status >= 500) {
                        $failed[] = "$label: $status";
                    }
                    if ($owners($registered) === $nobodys($registered) && $ownersBody == $nobodysBody) {
                        // The same request twice names nobody's records: nothing to tell apart.
                        continue;
                    }
                    [$missingStatus, $missingRaw] = self::send($method, $nobodys($registered), $nobodysBody, self::$keys[$who]);
                    $theirs = self::verdict($status, $raw);
                    $nobody = self::verdict($missingStatus, $missingRaw);
                    if ($theirs !== $nobody) {
                        if ($who === 'admin' && isset(self::ADMIN_WRITES["$method $registered"])) {
                            $byDesign["$method $registered"] = true;
                        } else {
                            $told[] = "$label: the owner's record answers $theirs, a missing one $nobody: " . substr($raw, 0, 160);
                        }
                    }
                }
            }
        }
        if (getenv('P202_ISOLATION_REPORT') === '1') {
            fwrite(STDERR, "\n" . count($routes) . " write routes, $asked asks; the owner changes its rows on "
                . count($changeable) . ":\n  " . implode("\n  ", array_keys($changeable)) . "\n5xx:\n  " . implode("\n  ", $failed) . "\n");
        }

        self::assertGreaterThanOrEqual(30, count($changeable), 'the owner changes its own rows on too few routes for the probe to see');
        self::assertSame([], $changed, "Another account's write changed the owner's rows:\n" . implode("\n", $changed));
        self::assertSame([], $told, "Another account's write answered the owner's record apart from a missing one:\n" . implode("\n", $told));
        // The list only shrinks: an entry the Admin asked and was not answered apart is taken out.
        $askedByAdmin = array_intersect_key(self::ADMIN_WRITES, $adminAsked);
        self::assertSame(array_keys($askedByAdmin), array_keys(array_intersect_key($askedByAdmin, $byDesign)));
    }
}
