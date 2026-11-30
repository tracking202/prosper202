<?php

declare(strict_types=1);

/**
 * API-09's counterexample: a walk of GET /changes/{entity} that pauses while
 * more changes are written than the feed keeps (5,000) resumes past changes
 * it never read, and nothing in the answer says so.
 *
 *   php tests/proofs/api/change_feed_retention.php
 *
 * Needs no database. Runs the real ServerStateStore in a directory of its
 * own; the first 4,998 changes are written into its file directly, in the
 * shape recordChange() writes, to keep the run short. Exits 1 while the gap
 * is silent. CI does not run it.
 */

// A checkout served as the web root serves tests/ too (TestScriptsAreNotServedTest).
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__, 3) . '/vendor/autoload.php';

use Api\V3\Support\ServerStateStore;

$dir = sys_get_temp_dir() . '/p202-proof-feed-' . bin2hex(random_bytes(4));
mkdir($dir, 0700, true);
$store = new ServerStateStore($dir);
foreach ([1, 2, 3] as $id) {
    $store->recordChange('campaigns', 'update', ['aff_campaign_id' => $id], 1);
}
$first = $store->listChanges('campaigns', null, 2, 3600);
$read = array_column($first['data'], 'seq');

// 5,001 more changes while the reader is away: 4,998 written into the file, three through the store.
$file = $dir . '/changes/campaigns.json';
$state = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
$template = $state['items'][2];
for ($seq = 4; $seq <= 5001; $seq++) {
    $state['items'][] = ['seq' => $seq, 'record' => ['aff_campaign_id' => $seq]] + $template;
}
$state['next_seq'] = 5002;
file_put_contents($file, json_encode($state, JSON_THROW_ON_ERROR));
foreach ([5002, 5003, 5004] as $id) {
    $store->recordChange('campaigns', 'update', ['aff_campaign_id' => $id], 1);
}

$second = $store->listChanges('campaigns', $first['cursor'], 2, 3600);
$resumed = array_column($second['data'], 'seq');
echo 'page one read changes ' . implode(', ', $read) . "; its cursor resumes at change 3\n";
echo 'page two, read after 5,001 more changes, answers changes ' . implode(', ', $resumed) . "\n";
echo 'keys of the answer: ' . implode(', ', array_keys($second)) . "\n";
$silent = $resumed[0] !== 3;
echo $silent
    ? "BROKEN: change 3 was never answered, and the answer carries nothing that says changes were dropped.\n"
    : "The walk resumed at change 3.\n";

exec('rm -rf ' . escapeshellarg($dir));
exit($silent ? 1 : 0);
