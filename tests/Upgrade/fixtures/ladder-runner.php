<?php

/**
 * Runs the upgrade ladder (UPGRADE::upgrade_databases()) against the scratch
 * database, in a process of its own: functions-upgrade.php loads the full
 * DataEngine, and the ladder reads the connection from `global $db` and the
 * DB class, which 202-config.php declares. Here DB is a stand-in that hands
 * back the scratch connection.
 *
 * With --fill-click-ad-ids it runs only that part of the 1.9.80 step and
 * returns what it answered and how many rows the server read for it.
 *
 * env:  P202_TEST_DB_HOST/PORT/USER/PASS/NAME, and P202_TEST_COLLATION for the connection's, which is
 *       otherwise the server's, as on an install
 * Prints "RETURNED <json>" when the ladder returns and "THREW <class>:
 * <message>" when it throws; what the ladder logs goes to stderr.
 */

declare(strict_types=1);

// A checkout served as the web root serves tests/ too (TestScriptsAreNotServedTest).
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__, 3);
require $root . '/vendor/autoload.php';
require $root . '/202-config/mysql-error-args.php';

$dbName = (string) getenv('P202_TEST_DB_NAME');
if ($dbName === '') {
    fwrite(STDERR, "P202_TEST_DB_NAME is required\n");
    exit(2);
}

mysqli_report(MYSQLI_REPORT_STRICT);
$db = mysqli_connect(
    (string) (getenv('P202_TEST_DB_HOST') ?: '127.0.0.1'),
    (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
    (string) (getenv('P202_TEST_DB_PASS') ?: ''),
    $dbName,
    (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
);
if (!$db instanceof mysqli) {
    fwrite(STDERR, "could not connect to the scratch database\n");
    exit(2);
}

$collation = (string) getenv('P202_TEST_COLLATION');
if ($collation !== '') {
    $db->query("SET collation_connection = '" . $db->real_escape_string($collation) . "'");
}

$stand_in = new class {
    public static ?mysqli $connection = null;

    public static function getInstance(): self
    {
        return new self();
    }

    public function getConnection(): ?mysqli
    {
        return self::$connection;
    }
};
$stand_in::$connection = $db;
class_alias($stand_in::class, 'DB');
$GLOBALS['db'] = $db;
$_SESSION = ['user_timezone' => 'UTC'];

// Of functions-tracking202.php, which the upgrade page loads: the 1.9.5 step's registration with the
// hosted cron service, never made from a test, and the 1.9.47 step's ids for the users the database has.
function callAutoCron(string $endpoint): ?array
{
    return null;
}
function createPublisherIds(): void
{
    $users = $GLOBALS['db']->query("SELECT 1 FROM 202_users WHERE TRIM(COALESCE(user_public_publisher_id, '')) = ''");
    if (!$users instanceof mysqli_result || $users->num_rows > 0) {
        throw new LogicException('the ladder runner makes no publisher ids');
    }
}

require $root . '/202-config/version.php';
require $root . '/202-config/functions-upgrade.php';

try {
    if (($argv[1] ?? '') === '--needed') {
        require_once $root . '/202-config/functions.php';
        echo 'RETURNED ' . json_encode(upgrade_needed());
    } elseif (($argv[1] ?? '') === '--fill-click-ad-ids') {
        $rowsRead = static fn (): int => (int) array_sum(array_column(
            $db->query("SHOW SESSION STATUS LIKE 'Handler_read%'")->fetch_all(MYSQLI_ASSOC),
            'Value'
        ));
        $before = $rowsRead();
        $filled = _upgrade_fill_click_ad_ids();
        echo 'RETURNED ' . json_encode(['filled' => $filled, 'read' => $rowsRead() - $before]);
    } else {
        echo 'RETURNED ' . json_encode(UPGRADE::upgrade_databases(time()));
    }
} catch (Throwable $e) {
    echo 'THREW ' . get_class($e) . ': ' . $e->getMessage();
}
