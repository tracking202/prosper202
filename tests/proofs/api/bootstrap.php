<?php

declare(strict_types=1);

/**
 * Shared set-up of the reproductions in this directory: the scratch database
 * named by P202_TEST_DB_* with the schema installed, and a state directory of
 * the run's own. Never point these at a live instance's database.
 */

// A checkout served as the web root serves tests/ too (TestScriptsAreNotServedTest).
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__, 3) . '/vendor/autoload.php';

if (!function_exists('_mysqli_query')) {
    eval('function _mysqli_query($dbOrSql, $sql = null) { return $sql === null ? null : $dbOrSql->query($sql); }');
}

function proofDatabase(): mysqli
{
    $host = getenv('P202_TEST_DB_HOST');
    if ($host === false || $host === '') {
        fwrite(STDERR, "Set P202_TEST_DB_HOST, _PORT, _USER, _PASS and _NAME to a scratch database.\n");
        exit(2);
    }
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $db = mysqli_connect(
        $host,
        (string) getenv('P202_TEST_DB_USER'),
        (string) getenv('P202_TEST_DB_PASS'),
        (string) getenv('P202_TEST_DB_NAME'),
        (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
    );
    $db->query("SET SESSION sql_mode=''");
    (new Prosper202\Database\SchemaInstaller($db))->install();
    $db->query("SET SESSION sql_mode='STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");

    return $db;
}

function proofStateDir(): string
{
    $dir = sys_get_temp_dir() . '/p202-proof-api-' . bin2hex(random_bytes(4));
    mkdir($dir, 0700, true);
    putenv('P202_SERVER_STATE_DIR=' . $dir);

    return $dir;
}
