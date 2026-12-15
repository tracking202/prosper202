<?php

/**
 * The other side of a deadlock, for WebhookDispatchIntegrationTest: in one
 * transaction, updates deliveries 2 to <last>, prints `holding`, waits until
 * another session waits for a lock, then updates delivery 1, waits a third
 * of a second and commits. Prints `committed`, or the failure.
 *
 * argv: <last delivery id>
 * env: P202_TEST_DB_HOST/PORT/USER/PASS/NAME
 */

declare(strict_types=1);

// A checkout served as the web root serves tests/ too (TestScriptsAreNotServedTest).
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$last = (int) ($argv[1] ?? 0);

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    $db = new mysqli(
        (string) getenv('P202_TEST_DB_HOST'),
        (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
        (string) (getenv('P202_TEST_DB_PASS') ?: ''),
        (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
        (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
    );
    if (!$db->begin_transaction()) {
        throw new RuntimeException('could not begin');
    }
    // Many rows changed, so InnoDB rolls back the other side, the lighter one.
    $db->query("UPDATE 202_ltv_webhook_deliveries SET updated_at = updated_at + 1
        WHERE delivery_id BETWEEN 2 AND $last");
    echo "holding\n";
    $waitUntil = microtime(true) + 20;
    do {
        usleep(20000);
        $waiting = $db->query("SELECT COUNT(*) FROM information_schema.INNODB_TRX WHERE trx_state = 'LOCK WAIT'");
        $row = $waiting instanceof mysqli_result ? $waiting->fetch_row() : null;
    } while ((int) ($row[0] ?? 0) === 0 && microtime(true) < $waitUntil);
    $db->query('UPDATE 202_ltv_webhook_deliveries SET updated_at = updated_at + 1 WHERE delivery_id = 1');
    usleep(330000);
    if (!$db->commit()) {
        throw new RuntimeException('could not commit');
    }
    echo "committed\n";
} catch (Throwable $e) {
    echo 'failed: ', $e::class, ': ', $e->getMessage(), "\n";
    exit(1);
}
