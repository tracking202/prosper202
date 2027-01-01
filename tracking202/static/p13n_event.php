<?php

declare(strict_types=1);

/**
 * Public site-event beacon for manual ABM instrumentation.
 *
 * POST token=<personalization token>&event=<slug>. The token — a random
 * 256-bit bearer capability minted only for recognized customers — proves
 * "this browser belongs to customer X" without exposing any enumerable id;
 * sealing does not matter here because recording an event is a write, not a
 * data read. Any token inside its 30-day replay window may record events.
 *
 * A visitor who refused has nothing recorded: the request carries it
 * (Global Privacy Control, p202_consent), or the token's click was refused.
 *
 * Always responds `{}` (unknown token / bad event / refusal / rate limit / error are
 * indistinguishable — no oracle, and instrumentation must never break a
 * page). Event names are normalized to a strict slug; junk is dropped.
 */

header('Content-Type: application/json');
header('Cache-Control: no-cache, no-store, max-age=0, must-revalidate');
header('Pragma: no-cache');
header('Access-Control-Allow-Origin: *');

include_once(substr(__DIR__, 0, -19) . '/202-config/connect2.php');

$emptyResponse = static function (): never {
    echo '{}';
    exit;
};

$token = isset($_POST['token']) && is_scalar($_POST['token']) ? trim((string) $_POST['token']) : '';
$eventName = isset($_POST['event']) && is_scalar($_POST['event']) ? trim((string) $_POST['event']) : '';
if ($token === '' || $eventName === '' || \Prosper202\Identity\RequestSignals::refused($_SERVER, $_GET, $_POST)) {
    $emptyResponse();
}

// Per-peer fixed-window rate limit (fail-open; tokens are unguessable and
// events are low-sensitivity writes).
try {
    $stateStore = \Api\V3\Support\ServerStateStore::forInstall($db);
    // softIpRateLimit() keys on the client VisitorIp names (REMOTE_ADDR, or
    // the client a listed trusted proxy saw), never a header a flooder
    // chooses per request, and prunes stale buckets.
    $retryAfter = $stateStore->softIpRateLimit('p13n_event', 120, 60);
    if ($retryAfter !== null) {
        // Same `{}` as every other outcome: no 429 and no Retry-After, so
        // the beacon never becomes an oracle.
        $emptyResponse();
    }
} catch (\Throwable $rateError) {
    error_log('p13n_event: rate limiter unavailable: ' . $rateError->getMessage());
}

try {
    $conn = new \Prosper202\Database\Connection($db);
    $tokens = new \Prosper202\Ltv\MysqlPersonalizationRepository($conn);

    $resolved = $tokens->customerForToken($token, time());
    // The visitor may have refused on the page of the click the token was
    // minted for (consent.php) and still run a script that asks nothing.
    if (
        $resolved !== null
        && !($resolved['clickId'] !== null && \Prosper202\Identity\ConsentRefusal::stands($conn, $resolved['clickId']))
    ) {
        // Optional numeric value for depth metrics (seconds on page, scroll
        // or video percentage). Non-numeric input means no value, never junk.
        $eventValue = isset($_POST['value']) && is_numeric($_POST['value'])
            ? (float) $_POST['value']
            : null;

        $engagement = new \Prosper202\Ltv\MysqlEngagementRepository($conn);
        $engagement->recordEvent(
            $resolved['userId'],
            $resolved['customerId'],
            $eventName,
            'site',
            $resolved['clickId'],
            null,
            $eventValue
        );
    }
} catch (\Throwable $e) {
    // Includes invalid event names — dropped, uniform response, no PII logged.
    error_log('p13n_event: ' . $e->getMessage());
}

echo '{}';
