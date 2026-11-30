<?php

declare(strict_types=1);

/*
 * LTV-13, a counterexample: the ledger key of a subscription's renewal or
 * refund is not injective in (which field it came from, its value).
 *
 * MysqlSubscriptionRepository::recordEvent() keys an event
 *   sub:<id>:<type>:key:<idempotency_key>     from an idempotency_key, and
 *   sub:<id>:<type>:<transaction_id>          from a transaction_id,
 * so the transaction id "key:abc" and the idempotency key "abc" are one key
 * (as are "keyh:<sha256>" / "txnh:<sha256>" and a long key or id). The second
 * event finds the first, is compared with it (RevenueReplay), differs in its
 * transaction_id, and is refused 422: nothing is dropped unseen, but a
 * renewal that is a different payment cannot be recorded under its own id.
 *
 * Run against a scratch database (it truncates the LTV tables):
 *   P202_TEST_DB_HOST=127.0.0.1 P202_TEST_DB_USER=… P202_TEST_DB_PASS=… \
 *   P202_TEST_DB_NAME=<scratch> php tests/proofs/ltv/subscription_key_collision.php
 * Exit 1 while the counterexample stands. CI does not run this.
 */

require dirname(__DIR__, 3) . '/vendor/autoload.php';

use Prosper202\Database\Connection;
use Prosper202\Database\SchemaInstaller;
use Prosper202\Ltv\LtvInputException;
use Prosper202\Ltv\MysqlCustomerRepository;
use Prosper202\Ltv\MysqlSubscriptionRepository;

if (!function_exists('_mysqli_query')) {
    function _mysqli_query($dbOrSql, $sql = null)
    {
        return $sql === null ? null : $dbOrSql->query($sql);
    }
}
$name = (string) getenv('P202_TEST_DB_NAME');
if (getenv('P202_TEST_DB_HOST') === false || !str_ends_with($name, '_test')) {
    fwrite(STDERR, "Set P202_TEST_DB_* to a scratch database whose name ends _test.\n");
    exit(2);
}
mysqli_report(MYSQLI_REPORT_STRICT);
$db = mysqli_connect((string) getenv('P202_TEST_DB_HOST'), (string) getenv('P202_TEST_DB_USER'),
    (string) getenv('P202_TEST_DB_PASS'), $name, (int) (getenv('P202_TEST_DB_PORT') ?: 3306));
$db->query("SET SESSION sql_mode=''");
(new SchemaInstaller($db))->install();
foreach (['202_customers', '202_customer_aliases', '202_subscriptions', '202_revenue_events'] as $table) {
    $db->query('TRUNCATE TABLE ' . $table);
}
$conn = new Connection($db);
$subscriptions = new MysqlSubscriptionRepository($conn, new MysqlCustomerRepository($conn));
$subscriptions->upsert(1, ['external_sub_id' => 'S1', 'amount' => 30, 'customer_ref' => 'ann']);

$first = $subscriptions->recordEvent(1, 'S1', 'renewal', ['idempotency_key' => 'abc']);
echo 'renewal with idempotency_key "abc": event ' . $first['eventId'] . "\n";
$stands = false;
try {
    $second = $subscriptions->recordEvent(1, 'S1', 'renewal', ['transaction_id' => 'key:abc']);
    echo 'renewal with transaction_id "key:abc": event ' . $second['eventId']
        . ($second['inserted'] ? " (its own)\n" : " (answered as the first: a renewal dropped)\n");
    $stands = !$second['inserted'];
} catch (LtvInputException $e) {
    echo 'renewal with transaction_id "key:abc": refused: ' . $e->getMessage() . "\n";
    $stands = true;
}
$row = $db->query("SELECT COUNT(*) FROM 202_revenue_events WHERE event_type = 'renewal'")->fetch_row();
echo 'renewals in the ledger: ' . $row[0] . " (two different payments were sent)\n";
echo $stands ? "COUNTEREXAMPLE: two different (field, value) pairs share a ledger key.\n" : "Holds.\n";
exit($stands ? 1 : 0);
