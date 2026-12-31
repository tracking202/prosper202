<?php

declare(strict_types=1);

/**
 * One of the processes SalesAtOnceIntegrationTest records sales from:
 *
 *   php sales-at-once.php START FIRST_CLICK SALES sale|payment|renewal
 *
 * One each fifth of a second from START, numbered from FIRST_CLICK on, each
 * for a customer of its own: a conversion of the click so numbered, a payment
 * posted to /ltv/revenue, or a renewal of the subscription "sub-<number>".
 * Prints one line for one that failed.
 */

// A checkout served as the web root serves tests/ too (TestScriptsAreNotServedTest).
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__, 3) . '/vendor/autoload.php';

use Api\V3\Controllers\LtvController;
use Prosper202\Conversion\Ledger\MatchMethod;
use Prosper202\Conversion\MysqlConversionRepository;
use Prosper202\Database\Connection;

function _mysqli_query($dbOrSql, $sql = null)
{
    return $sql === null ? null : $dbOrSql->query($sql);
}
class DataEngine
{
    public function setDirtyHour($id): void
    {
    }
}

[, $start, $first, $sales, $kind] = $argv;
mysqli_report(MYSQLI_REPORT_STRICT);
$db = mysqli_connect(
    (string) getenv('P202_TEST_DB_HOST'),
    (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
    (string) (getenv('P202_TEST_DB_PASS') ?: ''),
    (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
    (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
);
$user = (int) getenv('P202_TEST_SALES_USER');
$repo = new MysqlConversionRepository(new Connection($db));
$ltv = new LtvController($db, $user);
$record = match ($kind) {
    'sale' => static fn (int $n): array => $repo->record($user, [
        'click_id' => $n, 'source' => 'postback', 'transaction_id' => "SALE-$n", 'payout' => '5',
        'customer_ref' => "buyer-$n", 'customer_ref_type' => 'custom',
    ], MatchMethod::CLICK_ID),
    'payment' => static fn (int $n): array => $ltv->recordRevenue([
        'customer_ref' => "buyer-$n", 'customer_ref_type' => 'custom', 'event_type' => 'purchase', 'amount' => 5,
        'transaction_id' => "SALE-$n", 'idempotency_key' => "delivery-$n",
    ]),
    // An id that sorts after the key a renewal is stored under (sub:…): the lock then covers where the next one goes.
    'renewal' => static fn (int $n): array => $ltv->subscriptionEvent("sub-$n", ['event_type' => 'renewal', 'transaction_id' => "txn_$n"]),
};
for ($i = 0; $i < (int) $sales; $i++) {
    $click = (int) $first + $i;
    usleep((int) max(0, ((float) $start + $i / 5 - microtime(true)) * 1e6));
    try {
        $record($click);
    } catch (Throwable $e) {
        echo "$click: ", $e->getMessage(), ' ', $e->getPrevious()?->getMessage(), "\n";
    }
}
