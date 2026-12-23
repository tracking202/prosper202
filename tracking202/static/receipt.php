<?php

declare(strict_types=1);

/** Where a merchant POSTs a signed receipt or arrival acknowledgement (Api\V3\Support\PublicReferral::receipt()). */

header('X-Content-Type-Options: nosniff');
$p202ReferralRoot = dirname(__DIR__, 2);
if (!file_exists($p202ReferralRoot . '/202-config.php') || !file_exists($p202ReferralRoot . '/vendor/autoload.php')) {
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    echo '{"error":true,"message":"Service unavailable","status":503}';
    exit;
}
require_once $p202ReferralRoot . '/vendor/autoload.php';
\Api\V3\Apps\PublicIntake::preflight(\Prosper202\Referral\MerchantDocuments::MAX_BYTES, ['POST']);
// At file scope: DB reads the credentials through `global`.
require_once $p202ReferralRoot . '/202-config.php';
\Api\V3\Support\PublicReferral::receipt();
