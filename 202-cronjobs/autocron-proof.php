<?php

declare(strict_types=1);

// The AutoCron service's callback while this install switches AutoCron on or
// off (Prosper202\Cron\AutoCronClient): GET ?challenge=<64 hex> is answered
// with HMAC-SHA256(nonce, challenge) for the nonce this install sent the
// service in the last minute, which shows the service that the request came
// from the server at this address. With no live nonce, or a challenge that is
// not one, 404. It answers nothing else, and the nonce never leaves here.
require_once __DIR__ . '/../202-config/connect.php';

header('Cache-Control: no-store');
header('Content-Type: text/plain; charset=utf-8');

$challenge = isset($_GET['challenge']) && is_string($_GET['challenge']) ? $_GET['challenge'] : null;
if (!\Prosper202\Cron\MysqlAutoCronKeyStore::isHex64($challenge)) {
    http_response_code(404);
    exit;
}

try {
    $nonce = (new \Prosper202\Cron\MysqlAutoCronKeyStore(DB::getInstance()->getConnection()))->liveNonce(time());
} catch (\Throwable $e) {
    error_log('AutoCron proof: ' . $e->getMessage());
    http_response_code(500);
    exit;
}

$answer = \Prosper202\Cron\AutoCronProof::answer($nonce, $challenge);
if ($answer === null) {
    http_response_code(404);
    exit;
}
echo $answer, "\n";
