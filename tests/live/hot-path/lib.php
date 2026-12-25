<?php

declare(strict_types=1);

/**
 * What replay.php, kill.php and latency.php share: a code tree copied into the
 * work directory, installed on its own scratch database and served there, and
 * the requests sent to it. tests/live/hot-path.sh runs all three.
 */

namespace HotPath;

// A checkout served as the web root serves tests/ too (TestScriptsAreNotServedTest).
if (\PHP_SAPI !== 'cli') {
    \http_response_code(404);
    exit;
}

// What is started here inherits this process's environment: a server that takes one request at a time, and no proxy.
foreach (['PHP_CLI_SERVER_WORKERS', 'http_proxy', 'https_proxy'] as $unwanted) {
    putenv($unwanted);
}

/** Every tree starts at this second (2026-01-05 08:00:00 UTC, a Monday) when its clock is the shim's. */
const EPOCH = 1_767_600_000;

/** Click ids start here: long enough that no other number in a response is one. */
const FIRST_CLICK_ID = 5_000_001;

/** The host every request names, so both trees build the same links whatever port they are served on. */
const HOST = 'track.example';

const JOURNAL = 'p202_hp_journal';

/** Not run, or not answerable: never read as "no difference". */
final class CannotRun extends \RuntimeException
{
}

function say(string $line): void
{
    fwrite(STDOUT, $line . "\n");
}

/** @return array{host: string, port: int, user: string, pass: string, prefix: string} */
function database(): array
{
    return [
        'host' => getenv('P202_DB_HOST') ?: '127.0.0.1',
        'port' => (int) (getenv('P202_DB_PORT') ?: 3306),
        'user' => getenv('P202_DB_USER') ?: 'root',
        'pass' => (string) getenv('P202_DB_PASS'),
        'prefix' => getenv('P202_DB') ?: 'p202_hotpath_test',
    ];
}

function connect(?string $name = null): \mysqli
{
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $d = database();
    $db = new \mysqli($d['host'], $d['user'], $d['pass'], (string) $name, $d['port']);
    $db->set_charset('utf8mb4');
    $db->query("SET SESSION sql_mode = ''");

    return $db;
}

/** One run at a time on these databases: a second would drop the first one's. Holds for as long as the result is kept. */
function claim(): \mysqli
{
    $db = connect();
    if ((int) $db->query("SELECT GET_LOCK('" . md5('hot-path ' . database()['prefix']) . "', 0)")->fetch_row()[0] !== 1) {
        throw new CannotRun('another run is using ' . database()['prefix'] . '_*: wait for it, or set P202_DB to another scratch name');
    }

    return $db;
}

/**
 * @param list<string> $command
 * @param array<string, string> $env beside this process's own
 */
function run(array $command, ?string $cwd = null, array $env = []): string
{
    $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, $env + getenv());
    if ($process === false) {
        throw new CannotRun('could not start ' . $command[0]);
    }
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    if (proc_close($process) !== 0) {
        throw new CannotRun(implode(' ', array_slice($command, 0, 4)) . ' failed: ' . trim($err . $out));
    }

    return $out;
}

/** The clock and the random stream of one tree's processes (shim.c). */
final class Clock
{
    public static function library(string $work): string
    {
        $library = "$work/shim.so";
        if (!is_file($library)) {
            if (PHP_OS_FAMILY !== 'Linux') {
                throw new CannotRun('the replay freezes the clock with LD_PRELOAD, which needs Linux');
            }
            run([getenv('CC') ?: 'cc', '-shared', '-fPIC', '-O2', '-o', $library, __DIR__ . '/shim.c', '-ldl']);
        }

        return $library;
    }

    public function __construct(private readonly string $file)
    {
        file_put_contents($file, pack('QQ', EPOCH, 1));
    }

    public function set(int $now, int $seed): void
    {
        // Written in place: the processes have the file mapped.
        $handle = fopen($this->file, 'r+');
        if ($handle === false || fwrite($handle, pack('QQ', $now, $seed)) !== 16 || !fclose($handle)) {
            throw new CannotRun('could not set the clock in ' . $this->file);
        }
    }
}

/** One copy of the code, its database and its servers. */
final class Tree
{
    /** What the served code needs none of, so it is not copied. */
    private const LEFT_OUT = ['tests', 'go-cli', 'sdk', 'docs', 'documentation', '.git', '.github', '.claude'];
    public const ALLOWED = 'tests/live/hot-path/allowed-differences.txt';

    public readonly string $dir;
    public readonly string $database;
    public readonly string $log;
    /** @var array<string, true> */
    private static array $readBack = [];
    private ?string $clockFile = null;
    private ?\mysqli $db = null;

    /** @var array<int, array{process: resource, port: int}> */
    private array $servers = [];

    public function __construct(private readonly string $work, public readonly string $name)
    {
        $this->dir = "$work/$name";
        $this->database = database()['prefix'] . '_' . $name;
        $this->log = "$work/$name.log";
    }

    /** $from is a directory, its uncommitted work included, or a commit of the repository at $repo. */
    public function copyCode(string $from, string $repo): self
    {
        run(['rm', '-rf', $this->dir, ...self::beside($this->dir)]);
        mkdir($this->dir, 0777, true);
        $keep = static fn (string $path): bool => $path !== ''
            && ($path === self::ALLOWED || !in_array(explode('/', $path)[0], self::LEFT_OUT, true));
        $list = "$this->dir.files";
        if (is_dir($from)) {
            $from = (string) realpath($from);
            $files = self::filesOf($from, $keep);
            file_put_contents($list, implode("\0", $files));
            run(['sh', '-c', 'tar -C "$1" --null -T "$2" -cf - | tar -C "$3" -xf -', 'sh', $from, $list, $this->dir]);
        } else {
            $files = array_filter(explode("\0", run(['git', '-C', $repo, 'ls-tree', '-rz', '--name-only', $from])), $keep);
            file_put_contents("$list.tar", '');
            run(['git', '-C', $repo, 'archive', '-o', "$list.tar", $from]);
            file_put_contents($list, implode("\0", $files));
            run(['tar', '-C', $this->dir, '--null', '-T', $list, '-xf', "$list.tar"]);
            unlink("$list.tar");
        }
        unlink($list);
        // Never a link: composer finds the classes from where its files are.
        $vendor = is_dir($from) && is_dir("$from/vendor") ? "$from/vendor" : "$repo/vendor";
        if (!is_dir("$this->dir/vendor")) {
            if (!is_dir($vendor)) {
                throw new CannotRun("no vendor/ in $repo: run composer install");
            }
            run(['cp', '-a', $vendor, "$this->dir/vendor"]);
        }
        $this->writeConfig();
        self::noteReadBackIds($this->dir);

        return $this;
    }

    /**
     * @param \Closure(string): bool $keep
     * @return array<string> the paths in a working directory, uncommitted ones included
     */
    private static function filesOf(string $from, \Closure $keep): array
    {
        $files = is_dir("$from/.git") || is_file("$from/.git")
            ? array_filter(explode("\0", run(['git', '-C', $from, 'ls-files', '-zco', '--exclude-standard'])), $keep)
            : array_diff((array) scandir($from), ['.', '..', '202-config.php', ...self::LEFT_OUT]);

        // A file deleted and not yet committed is still listed.
        return array_filter($files, static fn (string $f): bool => file_exists("$from/$f"));
    }

    /** The id columns an upsert in either copy reads back with LAST_INSERT_ID(column). */
    private static function noteReadBackIds(string $dir): void
    {
        // grep's 1 is "none", which is an answer; anything above it is not.
        $found = run(['sh', '-c', 'grep -rhoiE --include="*.php" "$1" "$2" || [ $? -eq 1 ]', 'sh',
            'LAST_INSERT_ID\(\s*`?\w+`?\s*\)', "$dir/202-config"]);
        preg_match_all('/\(\s*`?(\w+)/', $found, $m);
        self::$readBack += array_fill_keys($m[1], true);
    }

    /** @return list<string> what a tree's servers leave outside its code */
    private static function beside(string $dir): array
    {
        return ["$dir.log", "$dir.access", "$dir.state", "$dir.tmp", "$dir.clock"];
    }

    private function writeConfig(): void
    {
        $d = database();
        $quote = static fn (string $v): string => addcslashes($v, "\\'");
        $config = strtr((string) file_get_contents("$this->dir/202-config-sample.php"), [
            'putyourdbnamehere' => $quote($this->database),
            'usernamehere' => $quote($d['user']),
            'yourpasswordhere' => $quote($d['pass']),
            'localhosthere' => $quote($d['host'] . ':' . $d['port']),
            'localhostreplica' => $quote($d['host'] . ':' . $d['port']),
            'localhostmemcache' => '127.0.0.1',
        ]);
        // The session's clock is PHP's: the shim's in a replay, the server's own otherwise.
        // The base may be a version from before the pages chose the connection's class.
        $config = preg_replace(
            '/\$this->_connection = new (?:mysqli|\$class)\(\$dbhost, \$dbuser, \$dbpass, \$dbname\);/',
            "$0\n                if (getenv('P202_SHIM')) { \$this->_connection->query('SET timestamp = ' . time()); }",
            $config,
            -1,
            $connects
        );
        if ($connects !== 1) {
            throw new CannotRun("202-config-sample.php of $this->name connects in another way than this knows");
        }
        file_put_contents("$this->dir/202-config.php", $config);
    }

    public function freeze(): Clock
    {
        $this->clockFile = "$this->dir.clock";

        return new Clock($this->clockFile);
    }

    /** A new database with this tree's own schema, the shared seed, and (unless told not to) the journal. */
    public function install(bool $journal = true): self
    {
        run(['rm', '-rf', "$this->dir.log", "$this->dir.state", "$this->dir.tmp"]);
        $admin = connect();
        $admin->query("DROP DATABASE IF EXISTS `$this->database`");
        $admin->query("CREATE DATABASE `$this->database`");
        $admin->close();
        run([PHP_BINARY, __DIR__ . '/install-schema.php', $this->dir], $this->dir, $this->environment());
        $this->db = null;
        Traffic::seed($this->db());
        if ($journal) {
            $this->journalEveryWrite();
        }

        return $this;
    }

    public function db(): \mysqli
    {
        return $this->db ??= connect($this->database);
    }

    /** @return array<string, list<array{name: string, type: string}>> every table's columns, in order */
    public function columns(): array
    {
        $rows = $this->db()->query('SELECT TABLE_NAME, COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS'
            . ' WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME, ORDINAL_POSITION')->fetch_all();
        $tables = [];
        foreach ($rows as [$table, $column, $type]) {
            if ($table !== JOURNAL) {
                $tables[$table][] = ['name' => $column, 'type' => $type];
            }
        }

        return $tables;
    }

    /** @return array<string, string> table => the column that numbers its rows */
    public function numbered(): array
    {
        return array_column($this->db()->query('SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS'
            . " WHERE TABLE_SCHEMA = DATABASE() AND EXTRA LIKE '%auto_increment%' AND TABLE_NAME <> '" . JOURNAL . "'")->fetch_all(), 1, 0);
    }

    /** Gives a table's next row this number. A table only the other tree has is no matter. */
    public function numberFrom(string $table, int $next): void
    {
        if (isset($this->columns()[$table])) {
            $this->db()->query("ALTER TABLE `$table` AUTO_INCREMENT = $next");
        }
    }

    /**
     * Triggers on every table that copy each row written into the journal,
     * with the connection that wrote it. They run in the writer's transaction,
     * so what it rolls back leaves no trace, and no list of tables can miss
     * one. On MySQL (not MariaDB) any UPDATE trigger costs an upsert its
     * LAST_INSERT_ID(id), so there an update of a table whose id is read back
     * that way is seen only when the whole tables are compared at the end.
     */
    private function journalEveryWrite(): void
    {
        $db = $this->db();
        $unseen = [];
        if (!str_contains($db->server_info, 'MariaDB')) {
            foreach ($db->query('SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS'
                . " WHERE TABLE_SCHEMA = DATABASE() AND EXTRA LIKE '%auto_increment%'") as $row) {
                $unseen[$row['TABLE_NAME']] = isset(self::$readBack[$row['COLUMN_NAME']]);
            }
        }
        $db->query('CREATE TABLE ' . JOURNAL . ' (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, conn BIGINT UNSIGNED,'
            . ' tbl VARCHAR(64), old_row LONGTEXT, new_row LONGTEXT) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        foreach ($this->columns() as $table => $columns) {
            $image = static function (string $row) use ($columns): string {
                $pairs = [];
                foreach ($columns as $c) {
                    $value = "$row.`{$c['name']}`";
                    $pairs[] = "'{$c['name']}', " . (preg_match('/binary|blob|bit/', $c['type'])
                        ? "HEX($value)" : "CONVERT($value USING utf8mb4)");
                }

                return 'JSON_OBJECT(' . implode(', ', $pairs) . ')';
            };
            foreach (['INSERT' => ['NULL', $image('NEW')], 'UPDATE' => [$image('OLD'), $image('NEW')],
                'DELETE' => [$image('OLD'), 'NULL']] as $event => [$old, $new]) {
                if ($event === 'UPDATE' && ($unseen[$table] ?? false)) {
                    continue;
                }
                $db->query("CREATE TRIGGER `p202_hp_{$event}_$table` AFTER $event ON `$table` FOR EACH ROW"
                    . ' INSERT INTO ' . JOURNAL . " (conn, tbl, old_row, new_row) VALUES (CONNECTION_ID(), '$table', $old, $new)");
            }
        }
    }

    /**
     * What was written since $after, moved past.
     *
     * @return list<array{conn: int, table: string, old: ?array<string, ?string>, new: ?array<string, ?string>}>
     */
    public function journalSince(int &$after): array
    {
        $result = $this->db()->query('SELECT id, conn, tbl, old_row, new_row FROM ' . JOURNAL . " WHERE id > $after ORDER BY id");
        $written = [];
        foreach ($result as $row) {
            $after = (int) $row['id'];
            $written[] = [
                'conn' => (int) $row['conn'],
                'table' => $row['tbl'],
                'old' => $row['old_row'] === null ? null : json_decode($row['old_row'], true, 512, JSON_THROW_ON_ERROR),
                'new' => $row['new_row'] === null ? null : json_decode($row['new_row'], true, 512, JSON_THROW_ON_ERROR),
            ];
        }

        return $written;
    }

    /** @return array<string, string> the tree's own variables, beside this process's */
    public function environment(): array
    {
        foreach (['tmp', 'state'] as $made) {
            if (!is_dir("$this->dir.$made")) {
                mkdir("$this->dir.$made", 0700);
            }
        }
        $env = [
            'TMPDIR' => "$this->dir.tmp", 'P202_SERVER_STATE_DIR' => "$this->dir.state",
            'P202_TRUSTED_PROXIES' => '127.0.0.1', 'TZ' => 'UTC',
        ];
        if ($this->clockFile !== null) {
            $env = ['LD_PRELOAD' => Clock::library($this->work), 'P202_SHIM' => $this->clockFile] + $env;
        }

        return $env;
    }

    /**
     * One `php -S` process, which takes one request at a time: a second one
     * needs a second server. Answers its number.
     */
    public function serve(?int $number = null): int
    {
        $number ??= count($this->servers);
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
        $process = proc_open(
            // Killed by the kernel if this process ends without stopping it (an uncaught failure, a TERM).
            ['setpriv', '--pdeathsig', 'KILL', PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', "error_log=$this->log", '-d', 'memory_limit=128M',
                '-d', 'opcache.enable_cli=1', '-d', 'opcache.validate_timestamps=0',
                // Every file is newer than the shim's clock, which reads as just written.
                '-d', 'opcache.file_update_protection=0',
                '-S', "127.0.0.1:$port", '-t', $this->dir],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', "$this->dir.access", 'a']],
            $pipes,
            $this->dir,
            $this->environment() + getenv()
        );
        if ($process === false) {
            throw new CannotRun("could not serve $this->name");
        }
        $this->servers[$number] = ['process' => $process, 'port' => $port];
        for ($i = 0; $i < 100; $i++) {
            $socket = @fsockopen('127.0.0.1', $port);
            if ($socket !== false) {
                fclose($socket);

                return $number;
            }
            usleep(50_000);
        }
        throw new CannotRun("$this->name does not answer on port $port: " . $this->tail("$this->dir.access"));
    }

    public function port(int $server = 0): int
    {
        return $this->servers[$server]['port'];
    }

    /** SIGKILL: no shutdown function, no rollback sent, the connection dropped by the kernel. */
    public function kill(int $server): void
    {
        proc_terminate($this->servers[$server]['process'], 9);
        proc_close($this->servers[$server]['process']);
        unset($this->servers[$server]);
    }

    public function tail(string $file, int $bytes = 1500): string
    {
        return substr((string) @file_get_contents($file), -$bytes);
    }

    public function stop(): void
    {
        foreach (array_keys($this->servers) as $server) {
            $this->kill($server);
        }
        $this->db?->close();
        $this->db = null;
        $admin = connect();
        $admin->query("DROP DATABASE IF EXISTS `$this->database`");
        $admin->close();
    }
}

/** An answer: what the visitor's side of the connection saw, and when. */
final class Answer
{
    public int $status = 0;
    /** @var list<array{string, string}> */
    public array $headers = [];
    public string $body = '';
    /** Seconds to the first byte, and to the end of the script. */
    public float $first = 0.0;
    public float $total = 0.0;

    public static function parse(string $raw): self
    {
        $answer = new self();
        [$head, $answer->body] = explode("\r\n\r\n", $raw, 2) + ['', ''];
        $lines = explode("\r\n", $head);
        $answer->status = (int) (explode(' ', (string) array_shift($lines))[1] ?? 0);
        foreach ($lines as $line) {
            [$name, $value] = explode(':', $line, 2) + ['', ''];
            $answer->headers[] = [strtolower($name), trim($value)];
        }

        return $answer;
    }

    public function header(string $name): string
    {
        foreach ($this->headers as [$found, $value]) {
            if ($found === $name) {
                return $value;
            }
        }

        return '';
    }

    /** @return array<string, string> cookie name => the rest of its Set-Cookie line */
    public function cookies(): array
    {
        $cookies = [];
        foreach ($this->headers as [$name, $value]) {
            if ($name === 'set-cookie') {
                [$cookie, $rest] = explode('=', $value, 2) + ['', ''];
                $cookies[$cookie] = $rest;
            }
        }

        return $cookies;
    }
}

/** Requests in flight together, over plain sockets: nothing between the harness and PHP rewrites a byte. */
final class Flight
{
    /** @var array<int|string, resource> */
    private array $open = [];
    /** @var array<int|string, string> */
    private array $raw = [];
    /** @var array<int|string, Answer|null> null: the connection ended with no answer */
    public array $answers = [];
    /** @var array<int|string, float> */
    private array $sent = [];
    /** @var array<int|string, float> */
    private array $first = [];

    public function send(int|string $key, int $port, string $request): void
    {
        $this->sent[$key] = hrtime(true) / 1e9;
        $socket = stream_socket_client("tcp://127.0.0.1:$port", $code, $error, 10);
        if ($socket === false || fwrite($socket, $request) !== strlen($request)) {
            throw new CannotRun("could not send a request to port $port: $error");
        }
        stream_set_blocking($socket, false);
        $this->open[$key] = $socket;
        $this->raw[$key] = '';
    }

    /** Reads what arrives until every request is answered, or for $seconds. True when none is left. */
    public function wait(float $seconds): bool
    {
        $until = hrtime(true) / 1e9 + $seconds;
        while ($this->open !== [] && ($left = $until - hrtime(true) / 1e9) > 0) {
            $read = $this->open;
            $none = [];
            if ((int) stream_select($read, $none, $none, (int) $left, (int) (($left - (int) $left) * 1e6)) === 0) {
                break;
            }
            foreach ($read as $key => $socket) {
                $chunk = fread($socket, 65536);
                $now = hrtime(true) / 1e9;
                if ($chunk !== false && $chunk !== '') {
                    $this->first[$key] ??= $now;
                    $this->raw[$key] .= $chunk;
                } elseif (feof($socket)) {
                    fclose($socket);
                    unset($this->open[$key]);
                    $answer = $this->raw[$key] === '' ? null : Answer::parse($this->raw[$key]);
                    if ($answer !== null) {
                        $answer->first = $this->first[$key] - $this->sent[$key];
                        $answer->total = $now - $this->sent[$key];
                    }
                    $this->answers[$key] = $answer;
                }
            }
        }

        return $this->open === [];
    }
}

/** A request as the socket carries it. */
function wire(string $method, string $target, array $headers, string $body = ''): string
{
    $lines = ["$method $target HTTP/1.1", 'Host: ' . HOST];
    foreach ($headers as $name => $value) {
        $lines[] = "$name: $value";
    }
    if ($body !== '') {
        $lines[] = 'Content-Length: ' . strlen($body);
    }
    $lines[] = 'Connection: close';

    return implode("\r\n", $lines) . "\r\n\r\n" . $body;
}
