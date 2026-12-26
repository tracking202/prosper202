<?php

declare(strict_types=1);

/**
 * Landing-page personalization redemption endpoint (public, like the other
 * static pixel/postback endpoints).
 *
 * Contract: POST with `token` in the body — GET is rejected, because a token
 * in a query string lands in web-server / proxy / CDN / browser-history logs
 * and it is a 30-day bearer capability (the bundled LP snippet has always
 * POSTed). Responds with the personalization payload as JSON, or `{}` — and
 * `{}` looks identical for GET delivery / unknown token / expired token / a refusal /
 * disabled feature / rate limit / internal error, so the endpoint is not an
 * oracle. Tokens are random 256-bit bearer capabilities; on first use the
 * payload is sealed and replays return the sealed snapshot only (see
 * MysqlPersonalizationRepository).
 *
 * No PII is ever logged here.
 */

header('Content-Type: application/json');
header('Cache-Control: no-cache, no-store, max-age=0, must-revalidate');
header('Pragma: no-cache');
// Landing pages live on their own domains and call this endpoint cross-origin
// via XHR. A wildcard is safe here: the posted token IS the capability — no
// cookies or credentialed state are used to authorize the response.
header('Access-Control-Allow-Origin: *');

include_once(substr(__DIR__, 0, -19) . '/202-config/connect2.php');

$emptyResponse = static function (): never {
    echo '{}';
    exit;
};

// Body-only delivery: a token in a GET query string would be captured by
// ordinary request logging, and it's the full replay capability.
$token = isset($_POST['token']) && is_scalar($_POST['token']) ? trim((string) $_POST['token']) : '';
if ($token === '' || \Prosper202\Identity\RequestSignals::refused($_SERVER, $_GET, $_POST)) {
    $emptyResponse();
}

// Per-peer fixed-window rate limit. Fail-open: a broken limiter must not take
// personalization down, and the tokens themselves are unguessable.
try {
    $stateStore = \Api\V3\Support\ServerStateStore::forInstall($db);
    // softIpRateLimit() keys on the client VisitorIp names (REMOTE_ADDR, or
    // the client a listed trusted proxy saw), never a header a flooder
    // chooses per request, and prunes stale buckets.
    $retryAfter = $stateStore->softIpRateLimit('p13n', 60, 60);
    if ($retryAfter !== null) {
        // The same `{}` as every other outcome — deliberately no 429 and no
        // Retry-After, which would make the endpoint an oracle (unlike the
        // attribution receiver, whose devices need a retry schedule).
        $emptyResponse();
    }
} catch (\Throwable $rateError) {
    error_log('p13n: rate limiter unavailable: ' . $rateError->getMessage());
}

try {
    $conn = new \Prosper202\Database\Connection($db);
    $repo = new \Prosper202\Ltv\MysqlPersonalizationRepository($conn);
    // As p13n_event.php: refused on the page of the token's click, whatever this request says.
    $clickId = $repo->customerForToken($token, time())['clickId'] ?? null;
    if ($clickId !== null && \Prosper202\Identity\ConsentRefusal::stands($conn, $clickId)) {
        $emptyResponse();
    }
    $payload = $repo->redeem($token, time(), (string) ($_SERVER['HTTP_ORIGIN'] ?? ''));
} catch (\Throwable $e) {
    error_log('p13n: redeem failed: ' . $e->getMessage());
    $emptyResponse();
}

$encoded = json_encode((object) $payload, JSON_UNESCAPED_UNICODE);
echo $encoded !== false ? $encoded : '{}';
