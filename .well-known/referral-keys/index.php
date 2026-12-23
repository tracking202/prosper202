<?php

declare(strict_types=1);

/** This install's public referral keys (Api\V3\Support\PublicReferral::keys()). */

header('X-Content-Type-Options: nosniff');
$p202ReferralRoot = dirname(__DIR__, 2);
if (!file_exists($p202ReferralRoot . '/202-config.php') || !file_exists($p202ReferralRoot . '/vendor/autoload.php')) {
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    echo '{"error":true,"message":"Service unavailable","status":503}';
    exit;
}
require_once $p202ReferralRoot . '/vendor/autoload.php';
\Api\V3\Apps\PublicIntake::preflight(0, ['GET']);
// At file scope: DB reads the credentials through `global`.
require_once $p202ReferralRoot . '/202-config.php';
\Api\V3\Support\PublicReferral::keys();
