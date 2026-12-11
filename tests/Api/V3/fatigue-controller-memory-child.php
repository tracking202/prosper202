<?php

declare(strict_types=1);

// Run by FatigueReportIntegrationTest under a low memory_limit: the report of
// account $argv[1] over [$argv[2], $argv[3]] by utm_content, on the scratch
// database the P202_TEST_DB_* variables name. Prints one line of JSON: the
// limit, the peak, the seconds and the ads answered.

if (\PHP_SAPI !== 'cli') {
    \http_response_code(404);
    exit;
}

require dirname(__DIR__, 3) . '/vendor/autoload.php';

if (!function_exists('_mysqli_query')) {
    function _mysqli_query($dbOrSql, $sql = null)
    {
        return $sql === null ? null : $dbOrSql->query($sql);
    }
}

mysqli_report(MYSQLI_REPORT_STRICT);
$db = mysqli_connect(
    (string) getenv('P202_TEST_DB_HOST'),
    (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
    (string) (getenv('P202_TEST_DB_PASS') ?: ''),
    (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
    (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
);
$db->query("SET SESSION sql_mode='ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,"
    . "ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
$started = microtime(true);
// Exercise more than one read batch at the memory ceiling. The report's
// production ad-day cap is covered separately by the parent suite.
$controller = new Api\V3\Controllers\FatigueController($db, (int) $argv[1], adDaysMax: 40000);
$report = $controller->fatigue([
    'time_from' => $argv[2],
    'time_to' => $argv[3],
    'by' => 'utm_content',
]);
echo json_encode([
    'limit' => ini_get('memory_limit'),
    'peak_mb' => round(memory_get_peak_usage() / 1048576, 1),
    'seconds' => round(microtime(true) - $started, 2),
    'ads' => count($report['data']),
    'judged' => $report['summary']['judged'],
]), "\n";
