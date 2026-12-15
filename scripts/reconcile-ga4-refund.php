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
if (!ctype_digit($account) || !ctype_digit($delivery) || min((int) $account, (int) $delivery) < 1
    || !(($action === 'show' && $argc === 4) || (in_array($action, ['confirmed', 'unsent'], true) && $argc === 5))) {
    fwrite(STDERR, "Usage: php scripts/reconcile-ga4-refund.php ACCOUNT DELIVERY show|confirmed RECEIPT|unsent RECEIPT\n");
    exit(2);
}

require dirname(__DIR__) . '/202-config/connect.php';
try {
    $conn = new Connection($db);
    if ($action === 'show') {
        $stmt = $conn->prepareWrite("SELECT conv_id, summary FROM 202_destination_deliveries
            WHERE user_id = ? AND delivery_id = ? AND kind = 'correction' AND status = 'failed' AND last_error = ?");
        $conn->bind($stmt, 'iis', [(int) $account, (int) $delivery, Ga4Destination::REFUND_HANDOFF]);
        $row = $conn->fetchOne($stmt);
        $proof = json_decode((string) ($row['summary'] ?? ''), true)['ga4_refund'] ?? null;
        if (!isset($proof['receipt'])) {
            throw new RuntimeException('No unconfirmed GA4 refund receipt for this account and delivery.');
        }
        echo json_encode(['conversion_id' => (int) $row['conv_id'], 'refund' => $proof], JSON_THROW_ON_ERROR) . PHP_EOL;
        exit(0);
    }
    (new Ga4RefundJournal($conn))->reconcile((int) $account, (int) $delivery, $receipt, $action === 'confirmed');
    echo $action === 'confirmed' ? "Recorded as sent.\n" : "Pending normal delivery checks.\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Reconciliation failed. Check the receipt, delivery and shared journal.' . PHP_EOL);
    exit(1);
}
