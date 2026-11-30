<?php

declare(strict_types=1);

/**
 * Two reproductions of a check made before a write and not held until it
 * (documentation/invariants/api.md, API-17 and API-19). Each forces one
 * schedule of two requests on the real controller code: the second request
 * runs whole at the point the first has made its check and not yet written.
 *
 *   P202_TEST_DB_HOST=127.0.0.1 P202_TEST_DB_PORT=3306 P202_TEST_DB_USER=… \
 *   P202_TEST_DB_PASS=… P202_TEST_DB_NAME=<scratch> php tests/proofs/api/write_races.php
 *
 * Exits 1 while either invariant is broken. API-19 was broken and is fixed
 * (BulkUpsertKeyIsClaimedIntegrationTest holds it); API-17 is broken today.
 * CI does not run this script.
 * Writes user 7104's traffic sources in the scratch database.
 */

// A checkout served as the web root serves tests/ too (TestScriptsAreNotServedTest).
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/bootstrap.php';

use Api\V3\Controllers\PpcNetworksController;
use Api\V3\RequestContext;

/** A traffic-source controller that runs $between once, after its checks and before its row write. */
final class InterleavedSources extends PpcNetworksController
{
    public ?Closure $between = null;

    #[\Override]
    protected function writeRow(?array $current, array $clean, callable $write): mixed
    {
        if ($this->between !== null) {
            $between = $this->between;
            $this->between = null;
            $between();
        }

        return $write();
    }
}

const USER = 7104;
$db = proofDatabase();
$second = proofDatabase(); // the other request's own connection
proofStateDir();
$db->query('DELETE FROM 202_ppc_networks WHERE user_id = ' . USER);
$broken = 0;

// ── API-17: of two updates sent with one If-Match, at most one is accepted ──
RequestContext::reset();
$record = (new InterleavedSources($db, USER))->create(['ppc_network_name' => 'v0'])['data'];
$id = (int) $record['ppc_network_id'];
RequestContext::setHeaders(['If-Match' => $record['etag']]);
$answers = [];
$first = new InterleavedSources($db, USER);
$first->between = static function () use ($second, $id, &$answers): void {
    $answers['B'] = (new InterleavedSources($second, USER))->update($id, ['ppc_network_name' => 'B'])['data']['ppc_network_name'];
};
$answers['A'] = $first->update($id, ['ppc_network_name' => 'A'])['data']['ppc_network_name'];
RequestContext::reset();
$stored = (new PpcNetworksController($db, USER))->get($id)['data']['ppc_network_name'];
echo "API-17 If-Match: both requests carried If-Match {$record['etag']}\n";
echo "  request B (ran between A's check and A's write) was answered 200 with name '{$answers['B']}'\n";
echo "  request A was answered 200 with name '{$answers['A']}'\n";
echo "  the record now holds '$stored'\n";
if (count($answers) === 2) {
    echo "  BROKEN: two writes were accepted on one version; B's accepted write is gone.\n";
    $broken++;
}

// ── API-19: one Idempotency-Key and one body run a bulk-upsert at most once ──
RequestContext::reset();
RequestContext::setHeaders(['Idempotency-Key' => 'proof-' . bin2hex(random_bytes(4))]);
$body = ['rows' => [['ppc_network_name' => 'bulk once']]];
$replays = [];
$first = new InterleavedSources($db, USER);
$first->between = static function () use ($second, $body, &$replays): void {
    try {
        $replays['B'] = (new InterleavedSources($second, USER))->bulkUpsert($body);
    } catch (Api\V3\HttpException $e) {
        $replays['B'] = ['refused' => $e->getHttpStatus() . ' ' . $e->errorCode()];
    }
};
$replays['A'] = $first->bulkUpsert($body);
RequestContext::reset();
$rows = (int) $db->query("SELECT COUNT(*) FROM 202_ppc_networks WHERE user_id = " . USER . " AND ppc_network_name = 'bulk once'")->fetch_row()[0];
echo "API-19 bulk-upsert: two requests with one Idempotency-Key and one body\n";
foreach ($replays as $name => $answer) {
    echo "  request $name: " . (isset($answer['refused'])
        ? 'refused, ' . $answer['refused']
        : "created {$answer['summary']['created']}, idempotent_replay " . var_export($answer['idempotent_replay'], true)) . "\n";
}
echo "  rows named 'bulk once': $rows\n";
if ($rows !== 1) {
    echo "  BROKEN: the batch was stored $rows times under one key.\n";
    $broken++;
}

$db->query('DELETE FROM 202_ppc_networks WHERE user_id = ' . USER);
exit($broken === 0 ? 0 : 1);
