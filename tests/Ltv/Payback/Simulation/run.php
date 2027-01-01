<?php

declare(strict_types=1);

/**
 * The payback model's simulation study: before (the report as measured)
 * against after (the learned model) on simulated books with known truth.
 *
 *   P202_TEST_DB_HOST=... P202_TEST_DB_NAME=<scratch> php tests/Ltv/Payback/Simulation/run.php \
 *       --set=development|holdout [--spec=holdout-v3.json] [--kinds=steady,falling] [--seeds=1,2] [--young] [--out=file.json]
 *
 * --young runs each young-source kind (the spec's young.kinds, or --kinds)
 * with its young source begun each of young.since_days ago, and scores
 * that source alone, with and without the first-week signals.
 *
 * It truncates the LTV, click and traffic source tables of the database it
 * is pointed at: use a scratch database only.
 */

use Tests\Ltv\Payback\Simulation\BookSimulator;
use Tests\Ltv\Payback\Simulation\Scenarios;
use Tests\Ltv\Payback\Simulation\SimulationHarness;
use Tests\Ltv\Payback\Simulation\SimulationReport;

// A checkout served as the web root serves tests/ too (TestScriptsAreNotServedTest).
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../../../../vendor/autoload.php';
if (!function_exists('_mysqli_query')) {
    eval('function _mysqli_query($dbOrSql, $sql = null) { return $sql === null ? null : $dbOrSql->query($sql); }');
}
require_once __DIR__ . '/../../../../202-config/static-endpoint-helpers.php';

$opts = getopt('', ['set:', 'kinds:', 'seeds:', 'days:', 'young', 'new-source', 'out:', 'no-early', 'spec:']);
$set = $opts['set'] ?? 'development';
$specFile = __DIR__ . '/../../../fixtures/payback-learning/' . ($opts['spec'] ?? 'holdout-v3.json');
$spec = json_decode((string) file_get_contents($specFile), true, 16, JSON_THROW_ON_ERROR);
// Older specs name the young-source set new_source.
$youngSpec = $spec['young'] ?? ['kinds' => ['new_source']] + $spec['new_source'];
$youngRun = isset($opts['young']) || isset($opts['new-source']);
$kinds = isset($opts['kinds']) ? explode(',', (string) $opts['kinds']) : ($youngRun ? $youngSpec['kinds'] : $spec['kinds']);
$seeds = isset($opts['seeds']) ? array_map('intval', explode(',', (string) $opts['seeds']))
    : ($set === 'holdout' ? $spec['seeds'] : $spec['development_seeds']);
if ($set === 'holdout') {
    fwrite(STDERR, basename($specFile) . ' sha256 ' . hash_file('sha256', $specFile) . "\n");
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
if ($youngRun) {
    $newSeeds = isset($opts['seeds']) ? $seeds : ($set === 'holdout' ? $youngSpec['seeds']
        : ($spec['development_young_seeds'] ?? $spec['development_new_source_seeds'] ?? $spec['development_seeds']));
    foreach ($kinds as $kind) {
        foreach ($newSeeds as $seed) {
            $since = isset($opts['days']) ? array_map('intval', explode(',', (string) $opts['days']))
                : $youngSpec['since_days'];
            foreach ($since as $days) {
                $config = Scenarios::make($kind, $seed);
                $young = null;
                foreach ($config['sources'] as $k => $source) {
                    if ($source['young']) {
                        $young = $source['id'];
                        $config['sources'][$k]['since_days'] = $days;
                    }
                }
                if ($young === null) {
                    throw new RuntimeException("$kind has no young source");
                }
                $book = BookSimulator::simulate($config);
                SimulationHarness::load($db, $book);
                foreach ([true, false] as $early) {
                    $run = SimulationHarness::run($db, $book, ['early' => $early]);
                    foreach ($run['rows'] as $row) {
                        if ($row['source'] === $young) {
                            $results[] = $row + ['since_days' => $days, 'early' => $early];
                        }
                    }
                }
                fwrite(STDERR, sprintf("%s seed %d day %d done\n", $kind, $seed, $days));
            }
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
echo SimulationReport::table($results, $youngRun);
