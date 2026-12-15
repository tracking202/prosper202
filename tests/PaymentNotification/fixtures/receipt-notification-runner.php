<?php

declare(strict_types=1);

use Prosper202\Conversion\Ledger\ConversionSource;
use Prosper202\Database\Connection;
use Prosper202\PaymentNotification\InboundRequest;
use Prosper202\PaymentNotification\JVZoo\JVZooAdapter;
use Prosper202\PaymentNotification\JVZoo\JVZooRole;
use Prosper202\PaymentNotification\ProviderReceipt;
use Prosper202\PaymentNotification\ProviderReceiptConflict;
use Prosper202\PaymentNotification\Receiver;

// A second receiver session used only by the scratch integration test.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if (getenv('P202_TEST_DB_HOST') === false || getenv('P202_TEST_DB_NAME') === false) {
    exit(2);
}

require __DIR__ . '/../../../vendor/autoload.php';
require __DIR__ . '/../../../202-config/static-endpoint-helpers.php';

mysqli_report(MYSQLI_REPORT_STRICT);
$db = new mysqli(
    (string) getenv('P202_TEST_DB_HOST'),
    (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
    (string) (getenv('P202_TEST_DB_PASS') ?: ''),
    (string) getenv('P202_TEST_DB_NAME'),
    (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
);
$db->query('SET SESSION innodb_lock_wait_timeout = 15');
$fields = json_decode((string) stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
echo $db->thread_id, "\n";
if (($argv[1] ?? null) === 'alias') {
    // Exercise storage ownership with synthetic identities, without a provider request.
    $conn = new Connection($db);
    try {
        $conn->transaction(static fn () => (new ProviderReceipt(ConversionSource::ZAXAA, $fields['receipt'], $fields['identity']))
            ->claim($conn, $fields['user'], $fields['click'], $fields['conversion']));
        echo "CLAIMED\n";
    } catch (ProviderReceiptConflict) {
        echo "CONFLICT\n";
    }
    exit;
}

$request = new InboundRequest('POST', 'application/x-www-form-urlencoded', $fields, '203.0.113.9', '203.0.113.9', 'JVZoo IPN');
$outcome = (new Receiver(new JVZooAdapter(JVZooRole::AFFILIATE), $db))->receive($request);
echo $outcome->kind->name, "\n";
