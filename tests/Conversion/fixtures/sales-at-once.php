<?php

declare(strict_types=1);

/**
 * One of the processes SalesAtOnceIntegrationTest records sales from:
 *
 *   php sales-at-once.php START FIRST_CLICK SALES
 *
 * One sale each fifth of a second from START, on the clicks from FIRST_CLICK
 * on, each for a customer of its own. Prints one line for a sale that failed.
 */

// A checkout served as the web root serves tests/ too (TestScriptsAreNotServedTest).
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__, 3) . '/vendor/autoload.php';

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

[, $start, $first, $sales] = $argv;
mysqli_report(MYSQLI_REPORT_STRICT);
$db = mysqli_connect(
    (string) getenv('P202_TEST_DB_HOST'),
    (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
    (string) (getenv('P202_TEST_DB_PASS') ?: ''),
    (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
    (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
);
$repo = new MysqlConversionRepository(new Connection($db));
for ($i = 0; $i < (int) $sales; $i++) {
    $click = (int) $first + $i;
    usleep((int) max(0, ((float) $start + $i / 5 - microtime(true)) * 1e6));
    try {
        $repo->record((int) getenv('P202_TEST_SALES_USER'), [
            'click_id' => $click, 'source' => 'postback', 'transaction_id' => "SALE-$click", 'payout' => '5',
            'customer_ref' => "buyer-$click", 'customer_ref_type' => 'custom',
        ], MatchMethod::CLICK_ID);
    } catch (Throwable $e) {
        echo "click $click: ", $e->getMessage(), "\n";
    }
}
