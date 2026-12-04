<?php

declare(strict_types=1);

/**
 * The payback model's simulation study: before (the report as measured)
 * against after (the learned model) on simulated books with known truth.
 *
 *   P202_TEST_DB_HOST=... P202_TEST_DB_NAME=<scratch> php tests/Ltv/Payback/Simulation/run.php \
 *       --set=development|holdout [--kinds=steady,falling] [--seeds=1,2] [--new-source] [--out=file.json]
 *
 * It truncates the LTV, click and traffic source tables of the database it
 * is pointed at: use a scratch database only.
 */

use Tests\Ltv\Payback\Simulation\BookSimulator;
use Tests\Ltv\Payback\Simulation\Scenarios;
use Tests\Ltv\Payback\Simulation\SimulationHarness;
use Tests\Ltv\Payback\Simulation\SimulationReport;

require __DIR__ . '/../../../../vendor/autoload.php';
if (!function_exists('_mysqli_query')) {
    eval('function _mysqli_query($dbOrSql, $sql = null) { return $sql === null ? null : $dbOrSql->query($sql); }');
}
require_once __DIR__ . '/../../../../202-config/static-endpoint-helpers.php';

$opts = getopt('', ['set:', 'kinds:', 'seeds:', 'new-source', 'out:', 'no-early']);
$set = $opts['set'] ?? 'development';
$spec = json_decode((string) file_get_contents(__DIR__ . '/../../../fixtures/payback-learning/holdout.json'), true, 16, JSON_THROW_ON_ERROR);
$kinds = isset($opts['kinds']) ? explode(',', (string) $opts['kinds']) : $spec['kinds'];
$seeds = isset($opts['seeds']) ? array_map('intval', explode(',', (string) $opts['seeds']))
    : ($set === 'holdout' ? $spec['seeds'] : $spec['development_seeds']);
if ($set === 'holdout') {
    $hash = hash_file('sha256', __DIR__ . '/../../../fixtures/payback-learning/holdout.json');
    fwrite(STDERR, "holdout.json sha256 $hash\n");
}

mysqli_report(MYSQLI_REPORT_STRICT);
$db = mysqli_connect(
    (string) getenv('P202_TEST_DB_HOST'),
    (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
    (string) (getenv('P202_TEST_DB_PASS') ?: ''),
    (string) getenv('P202_TEST_DB_NAME'),
    (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
);
$db->query("SET SESSION sql_mode=''");
(new Prosper202\Database\SchemaInstaller($db))->install();

$results = [];
$options = isset($opts['no-early']) ? ['early' => false] : [];
if (isset($opts['new-source'])) {
    $newSeeds = isset($opts['seeds']) ? $seeds : ($set === 'holdout' ? $spec['new_source']['seeds'] : $spec['development_seeds']);
    foreach ($newSeeds as $seed) {
        foreach ($spec['new_source']['since_days'] as $days) {
            $config = Scenarios::make('new_source', $seed);
            $config['sources'][4]['since_days'] = $days;
            $book = BookSimulator::simulate($config);
            SimulationHarness::load($db, $book);
            foreach ([true, false] as $early) {
                $run = SimulationHarness::run($db, $book, ['early' => $early]);
                foreach ($run['rows'] as $row) {
                    if ($row['source'] === 5) {
                        $results[] = $row + ['since_days' => $days, 'early' => $early];
                    }
                }
            }
            fwrite(STDERR, sprintf("new_source seed %d day %d done\n", $seed, $days));
        }
    }
} else {
    foreach ($kinds as $kind) {
        foreach ($seeds as $seed) {
            $book = BookSimulator::simulate(Scenarios::make($kind, $seed));
            SimulationHarness::load($db, $book);
            $run = SimulationHarness::run($db, $book, $options);
            foreach ($run['rows'] as $row) {
                $results[] = $row + ['fit_seconds' => $run['seconds'],
                    'curve' => $run['model']['subscriptions']['curve']['chosen'] ?? null];
            }
            fwrite(STDERR, sprintf("%s seed %d: %d customers, fit %.1fs, curve %s\n", $kind, $seed,
                count($book['customers']), $run['seconds'], $run['model']['subscriptions']['curve']['chosen'] ?? '-'));
        }
    }
}
if (isset($opts['out'])) {
    file_put_contents((string) $opts['out'], json_encode($results, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
}
echo SimulationReport::table($results, isset($opts['new-source']));
