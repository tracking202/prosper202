<?php

declare(strict_types=1);

/** One postback worker in a process of its own: drains until nothing is due, as the cron job does. */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__, 4);
require $root . '/vendor/autoload.php';
mysqli_report(MYSQLI_REPORT_STRICT);
$GLOBALS['db'] = $db = new mysqli(
    (string) getenv('P202_TEST_DB_HOST'),
    (string) getenv('P202_TEST_DB_USER'),
    (string) getenv('P202_TEST_DB_PASS'),
    (string) getenv('P202_TEST_DB_NAME'),
    (int) getenv('P202_TEST_DB_PORT')
);
$db->query("SET SESSION sql_mode=''");
class DataEngine
{
    public function setDirtyHour(mixed $id): void
    {
    }
}
$later = (int) (getenv('P202_TEST_LATER') ?: 0);
$worker = new \Prosper202\Conversion\PostbackQueue\PostbackWorker(
    new \Prosper202\Database\Connection($db),
    static fn (): int => time() + $later
);
fwrite(STDOUT, json_encode($worker->drain(30.0)) . "\n");
