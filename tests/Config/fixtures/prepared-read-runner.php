<?php

/**
 * The click path's prepared reads (functions-shared.php's p202PreparedRow()
 * and p202PreparedRows()) beside the unprepared ones they replaced, on the
 * scratch database with a cache that keeps what it is given. A process of its
 * own: the file's functions are global names other suites stand in for.
 *
 * Prints one JSON object; PreparedReadIntegrationTest says what it holds.
 *
 * env: P202_TEST_DB_HOST/PORT/USER/PASS/NAME
 */

declare(strict_types=1);

// A checkout served as the web root serves tests/ too (TestScriptsAreNotServedTest).
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('P202_CLICK_PATH', true);
$root = dirname(__DIR__, 3);
require $root . '/vendor/autoload.php';
require $root . '/202-config/mysql-error-args.php';
require $root . '/202-config/functions-shared.php';

$GLOBALS['memcache'] = new class {
    /** @var array<string, array{mixed, int}> */
    public array $kept = [];

    public function get(string $key): mixed
    {
        return $this->kept[$key][0] ?? false;
    }

    public function set(string $key, mixed $value, int $expiration): bool
    {
        $this->kept[$key] = [$value, $expiration];

        return true;
    }
};
$GLOBALS['whatCache'] = 'memcached';
$GLOBALS['memcacheWorking'] = true;
$_SERVER['HTTP_HOST'] = 'track.example';

mysqli_report(MYSQLI_REPORT_STRICT);
$db = mysqli_connect(
    (string) (getenv('P202_TEST_DB_HOST') ?: '127.0.0.1'),
    (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
    (string) (getenv('P202_TEST_DB_PASS') ?: ''),
    (string) getenv('P202_TEST_DB_NAME'),
    (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
);
$GLOBALS['db'] = $db;
$run = static function (string $sql) use ($db): void {
    if ($db->query($sql) === false) {
        throw new RuntimeException($db->error . ' in ' . $sql);
    }
};
// The column types the click path's statements select.
$run('CREATE TEMPORARY TABLE p202_prepared_read (id BIGINT UNSIGNED PRIMARY KEY, grp INT, tiny TINYINT(1),
    cost DECIMAL(9,5), name VARCHAR(40), body TEXT, picked ENUM(\'0\', \'1\'), at DATETIME, none INT NULL)');
$run("INSERT INTO p202_prepared_read VALUES
    (1, 7, 1, 0.37000, 'one', 'O''Brien é', '1', '2026-12-01 10:00:00', NULL),
    (2, 7, 0, 12.5, '', '', '0', '2026-12-02 10:00:00', NULL),
    (18446744073709551615, 8, 1, 0, '08', '1e3', '1', '2026-12-03 10:00:00', 5)");

systemHash();
$installId = count($GLOBALS['memcache']->kept); // the install's id, which every key names
$columns = 'id, grp, tiny, cost, name, body, picked, at, none, cost > 1 AS dear, COUNT(*) OVER () AS n';
$out = [
    'row' => p202PreparedRow($db, "SELECT $columns FROM p202_prepared_read WHERE grp = ? ORDER BY id LIMIT 1", [7], 0),
    'row_query' => memcache_mysql_fetch_assoc($db, "SELECT $columns FROM p202_prepared_read WHERE grp = '7' ORDER BY id LIMIT 1", 0),
    'rows' => p202PreparedRows($db, "SELECT $columns FROM p202_prepared_read WHERE grp > ? ORDER BY id", [1], 0),
    'rows_query' => foreach_memcache_mysql_fetch_assoc($db, "SELECT $columns FROM p202_prepared_read WHERE grp > '1' ORDER BY id", 0),
    'no_row' => p202PreparedRow($db, 'SELECT id FROM p202_prepared_read WHERE grp = ?', [9], 0),
    'no_rows' => p202PreparedRows($db, 'SELECT id FROM p202_prepared_read WHERE grp = ?', [9], 0),
    'uncached' => count($GLOBALS['memcache']->kept) - $installId,
];

// Cached: each id its own answer, a missing row kept, and the read is not made again.
$before = $GLOBALS['memcache']->kept;
$name = 'SELECT name FROM p202_prepared_read WHERE id = ? AND grp = ?';
$list = 'SELECT name FROM p202_prepared_read WHERE grp = ? ORDER BY id';
$read = static fn (): array => [
    p202PreparedRow($db, $name, [1, 7]),
    p202PreparedRow($db, $name, [2, 7]),
    p202PreparedRow($db, $name, [17, 7]),
    p202PreparedRows($db, $list, [7]),
];
$out['cached'] = $read();
$out['minutes'] = array_map(static fn (array $entry): int => intdiv($entry[1], 60), array_values(array_diff_key($GLOBALS['memcache']->kept, $before)));
$run("UPDATE p202_prepared_read SET name = 'changed'");
$out['cached_again'] = $read();
$GLOBALS['memcacheWorking'] = false;
$out['cache_down'] = $read();

$failures = [
    'prepare' => static fn (): ?array => p202PreparedRow($db, 'SELECT nothing FROM p202_prepared_read WHERE id = ?', [1]),
    'execute' => static fn (): array => p202PreparedRows($db, 'SELECT (SELECT id FROM p202_prepared_read_two) FROM p202_prepared_read WHERE id = ?', [1]),
];
$run('CREATE TEMPORARY TABLE p202_prepared_read_two (id INT)');
$run('INSERT INTO p202_prepared_read_two VALUES (1), (2)');
foreach ($failures as $what => $fails) {
    try {
        $out[$what] = $fails();
    } catch (\Throwable $e) {
        $out[$what] = [$e::class, $e->getMessage()];
    }
}
echo json_encode($out, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
