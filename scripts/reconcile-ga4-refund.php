<?php

declare(strict_types=1);

use Prosper202\Database\Connection;
use Prosper202\Destinations\Ga4Destination;
use Prosper202\Destinations\Ga4RefundJournal;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

[, $account, $delivery, $action, $receipt] = array_pad($argv, 5, '');
$initialize = $argc === 2 && $account === 'initialize';
if (!$initialize && (!ctype_digit($account) || !ctype_digit($delivery) || min((int) $account, (int) $delivery) < 1
    || !(($action === 'show' && $argc === 4) || (in_array($action, ['confirmed', 'unsent'], true) && $argc === 5)))) {
    fwrite(STDERR, "Usage: php scripts/reconcile-ga4-refund.php initialize | ACCOUNT DELIVERY (show|confirmed RECEIPT|unsent RECEIPT)\n");
    exit(2);
}

require dirname(__DIR__) . '/202-config/connect.php';
try {
    $conn = new Connection($db);
    $journal = new Ga4RefundJournal($conn);
    if ($initialize) {
        $journal->initialize();
        echo "GA4 refund journal initialized.\n";
        exit(0);
    }
    if ($action === 'show') {
        echo json_encode($journal->inspect((int) $account, (int) $delivery), JSON_THROW_ON_ERROR) . PHP_EOL;
        exit(0);
    }
    $journal->reconcile((int) $account, (int) $delivery, $receipt, $action === 'confirmed');
    echo $action === 'confirmed' ? "Recorded as sent.\n" : "Pending normal delivery checks.\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Reconciliation failed. Check the receipt, delivery and shared journal.' . PHP_EOL);
    exit(1);
}
