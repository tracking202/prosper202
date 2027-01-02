<?php

/**
 * Compare what a plan said an upgrade would leave with what it left
 * (Tests\Upgrade\PlanDiff).
 *
 *   php tests/live/plan-diff.php <schema-before.json> <upgraded-db>
 *
 * The first is what `bin/p202-upgrade-plan --save-schema` kept before the
 * upgrade. Connection from P202_DB_HOST (127.0.0.1), P202_DB_PORT (3306),
 * P202_DB_USER (root), P202_DB_PASS (empty).
 *
 * Exit 0: the same. Exit 1: they differ (each difference printed). Exit 2:
 * something could not be read.
 */

declare(strict_types=1);

// A checkout served as the web root serves tests/ too (TestScriptsAreNotServedTest).
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Prosper202\Database\Migration\LiveSchema;
use Prosper202\Database\Migration\Planner;
use Prosper202\Database\Migration\Target;
use Tests\Upgrade\PlanDiff;

if ($argc !== 3) {
    fwrite(STDERR, "usage: php tests/live/plan-diff.php <schema-before.json> <upgraded-db>\n");
    exit(2);
}

try {
    $before = LiveSchema::fromArray(json_decode((string) file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR));
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $db = new mysqli(
        getenv('P202_DB_HOST') ?: '127.0.0.1',
        getenv('P202_DB_USER') ?: 'root',
        (string) getenv('P202_DB_PASS'),
        $argv[2],
        (int) (getenv('P202_DB_PORT') ?: 3306)
    );
    $planned = Planner::outcome($before, Target::onDisk());
    $changed = count(PlanDiff::of($before->tables, $planned));
    $found = PlanDiff::of($planned, LiveSchema::read($db)->tables);
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
    exit(2);
}
// A plan of nothing would agree with an upgrade of nothing.
if ($changed === 0) {
    fwrite(STDERR, "the plan changed nothing\n");
    exit(2);
}
echo $changed . " parts of the schema were to change\n";
foreach ($found as $one) {
    echo $one . "\n";
}
exit($found === [] ? 0 : 1);
