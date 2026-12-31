<?php

/**
 * One delivery run of DeliveryRunsAtOnceIntegrationTest: DestinationQueue::sendDue()
 * with a stand-in for the platform, in a process of its own so two can overlap.
 *
 * argv: <milliseconds to stay inside each last check, right after the destination is locked>
 * env:  P202_TEST_DB_HOST/PORT/USER/PASS/NAME
 * It prints "ready", waits for a line on stdin, runs, and prints
 * {"result": <sendDue()'s counts or null>, "error": <what ended the run or null>, "events": ["<pixel> <event id>" handed over]}
 */

declare(strict_types=1);

// A checkout served as the web root serves tests/ too (TestScriptsAreNotServedTest).
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../../../vendor/autoload.php';

use Prosper202\Attribution\WebhookGuard;
use Prosper202\Attribution\WebhookSender;
use Prosper202\Database\Connection;
use Prosper202\Destinations\DestinationQueue;
use Prosper202\Destinations\DestinationStore;
use Prosper202\Destinations\OpenAiAdsDestination;

$pause = (int) ($argv[1] ?? 0);
mysqli_report(MYSQLI_REPORT_STRICT);
$db = mysqli_connect(
    (string) getenv('P202_TEST_DB_HOST'),
    (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
    (string) (getenv('P202_TEST_DB_PASS') ?: ''),
    (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
    (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
);
$db->query("SET SESSION sql_mode='STRICT_TRANS_TABLES'");
$conn = new Connection($db);

$events = [];
$transport = static function (array $options) use (&$events): array {
    parse_str((string) parse_url((string) $options[CURLOPT_URL], PHP_URL_QUERY), $query);
    $events[] = $query['pid'] . ' ' . json_decode((string) $options[CURLOPT_POSTFIELDS], true)['events'][0]['id'];

    return ['status' => 200, 'error' => null, 'primary_ip' => '203.0.113.10', 'location' => null, 'body' => '{}'];
};
$sender = new WebhookSender(new WebhookGuard(static fn (string $host): array => ['203.0.113.10'], '203.0.113.0/24'), $transport);
$store = new DestinationStore($conn, [OpenAiAdsDestination::TYPE => new OpenAiAdsDestination($sender)]);
// The region check runs right after the destination is locked, so waiting in it makes two runs overlap there.
$queue = new DestinationQueue($conn, $store, static function (string $ip) use ($conn, $pause): bool {
    if ($pause > 0 && $conn->inTransaction()) {
        usleep($pause * 1000);
    }

    return false;
});

echo "ready\n";
fgets(STDIN);
$result = null;
$error = null;
try {
    $result = $queue->sendDue(200, 15);
} catch (\Throwable $e) {
    $error = get_class($e) . ': ' . $e->getMessage();
}
echo json_encode(['result' => $result, 'error' => $error, 'events' => $events], JSON_THROW_ON_ERROR), "\n";
