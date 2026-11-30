<?php

/**
 * ROTATOR-22 of documentation/invariants/rotator.md, run against the real
 * controller and sync engine: a redirector synced to a target where its
 * public id is taken is created again by every sync.
 *
 * Source and target are two accounts of one scratch database, as in
 * SyncRotatorRulesIntegrationTest, without that test's step of giving both
 * redirectors one public id by hand. Needs the schema installed in the
 * database P202_TEST_DB_* names (any `@group integration` test installs it).
 *
 * Run: P202_TEST_DB_HOST=… P202_TEST_DB_NAME=… php tests/proofs/rotator/public-id-taken.php
 *
 * It prints what the code does; CI does not run it.
 */

declare(strict_types=1);

// A checkout served as the web root serves tests/ too (TestScriptsAreNotServedTest).
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__, 3) . '/vendor/autoload.php';

use Api\V3\Controllers\RotatorsController;
use Api\V3\Support\RemoteApiClient;
use Api\V3\Support\ServerStateStore;
use Api\V3\Support\SyncEngine;
use Tests\Support\RotatorControllerRemoteApiClient;

const SOURCE = 5561;
const TARGET = 5562;

function _mysqli_query(\mysqli $db, string $sql): \mysqli_result|bool
{
    return $db->query($sql);
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new \mysqli(
    (string) getenv('P202_TEST_DB_HOST'),
    (string) getenv('P202_TEST_DB_USER'),
    (string) getenv('P202_TEST_DB_PASS'),
    (string) getenv('P202_TEST_DB_NAME'),
    (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
);
$clean = static function () use ($db): void {
    foreach ([SOURCE, TARGET] as $user) {
        $db->query('DELETE rr FROM 202_rotator_rules_redirects rr JOIN 202_rotator_rules r ON r.id = rr.rule_id'
            . " JOIN 202_rotators ro ON ro.id = r.rotator_id WHERE ro.user_id = $user");
        $db->query("DELETE c FROM 202_rotator_rules_criteria c JOIN 202_rotators ro ON ro.id = c.rotator_id WHERE ro.user_id = $user");
        $db->query("DELETE r FROM 202_rotator_rules r JOIN 202_rotators ro ON ro.id = r.rotator_id WHERE ro.user_id = $user");
        $db->query("DELETE FROM 202_rotators WHERE user_id = $user");
    }
};
$clean();

$made = (new RotatorsController($db, SOURCE))->create(['name' => 'one', 'default_url' => 'https://default.example/', 'rules' => [[
    'rule_name' => 'everyone',
    'criteria' => [['type' => 'country', 'statement' => 'is', 'value' => 'ALL']],
    'redirects' => [['redirect_url' => 'https://offer.example/']],
]]]);
echo 'The source holds one redirector, public id ', $made['data']['public_id'], ".\n";

$state = sys_get_temp_dir() . '/p202-public-id-taken-' . getmypid();
$profile = ['url' => 'http://unused.example', 'api_key' => 'key'];
for ($run = 1; $run <= 3; $run++) {
    $engine = new class (
        new ServerStateStore($state),
        new RotatorControllerRemoteApiClient($db, SOURCE),
        new RotatorControllerRemoteApiClient($db, TARGET)
    ) extends SyncEngine {
        public function __construct(ServerStateStore $store, private readonly RemoteApiClient $from, private readonly RemoteApiClient $to)
        {
            parent::__construct($store);
        }

        protected function buildClients(array $sourceProfile, array $targetProfile): array
        {
            return [$this->from, $this->to];
        }
    };
    $result = $engine->execute($profile, $profile, 'rotators', ['force_update' => true])['results']['rotators'];
    $held = $db->query('SELECT COUNT(*) AS n FROM 202_rotators WHERE user_id = ' . TARGET)->fetch_assoc()['n'];
    printf("sync %d: created=%d skipped=%d failed=%d; the target holds %d redirector(s)\n", $run, $result['created'], $result['skipped'], $result['failed'], $held);
}
$clean();
