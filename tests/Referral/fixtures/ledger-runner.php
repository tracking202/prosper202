<?php

declare(strict_types=1);

/** One process beside others at the same ledger: `seal` runs it, `click` writes clicks and their tokens' records. */

use Prosper202\Database\Connection;
use Prosper202\Referral\EventLedger;
use Prosper202\Referral\LinkTokens;
use Prosper202\Referral\ReferralKeys;

// A checkout served as the web root serves tests/ too (TestScriptsAreNotServedTest).
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__, 3) . '/vendor/autoload.php';

[, $what, $user, $now, $first, $count] = $argv;
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli(getenv('P202_TEST_DB_HOST'), getenv('P202_TEST_DB_USER'), getenv('P202_TEST_DB_PASS'), getenv('P202_TEST_DB_NAME'), (int) getenv('P202_TEST_DB_PORT'));
$conn = new Connection($db);
if ($what === 'seal') {
    $ledger = new EventLedger($conn, new ReferralKeys($conn));
    for ($round = 0; $round < (int) $count; $round++) {
        $ledger->run((int) $now + 60, static fn (): int => (int) $now);
    }
} else {
    for ($id = (int) $first; $id < (int) $first + (int) $count; $id++) {
        $conn->transaction(static function () use ($db, $conn, $id, $user, $now): void {
            $at = (int) $now - 1000;
            $db->query("INSERT INTO 202_clicks SET click_id = $id, user_id = " . (int) $user . ", aff_campaign_id = 7, ppc_account_id = 3,"
                . " click_cpc = 0.1, click_payout = 40, click_time = $at");
            $db->query("INSERT INTO 202_click_latest_visits SET click_id = $id, click_time = $at");
            if (LinkTokens::forStoredClick($conn, '[[t202ref]]', (int) $user, $id) === '[[t202ref]]') {
                throw new RuntimeException("click $id got no token");
            }
        });
    }
}
echo 'done';
