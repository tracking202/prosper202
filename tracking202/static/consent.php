<?php

declare(strict_types=1);

// A visitor's consent choice made on a landing page after its pageview was
// recorded (Prosper202\Consent\ConsentIntake), posted by the page's script
// with the proof the pageview's record request gave it:
//   proof      that proof (PurLinkProof::CONSENT)
//   choice     granted, refused or withdrawn
//   source     banner, page, tcf, consent_mode or consent_mode_ads
//   notice     the banner wording's hash, for source=banner
//   p202lpid, cust, cust_type, cust_sig  the signals a yes links
// Answer: 204 once applied; 422 naming a field the script does not send;
// 204, logged, for a proof that is invalid, expired or no longer names its
// click (a customer's page shows no error for it); 503 when it could not be
// applied.

use Api\V3\Apps\Android\InstallTokenKey;
use Api\V3\Apps\PublicIntake;
use Prosper202\Click\PageUpdate;
use Prosper202\Consent\ConsentIntake;
use Prosper202\Database\Connection;

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}
$root = dirname(__DIR__, 2);
if (!is_file($root . '/202-config.php') || !is_file($root . '/vendor/autoload.php')) {
    http_response_code(503);
    exit;
}
require_once $root . '/vendor/autoload.php';
PublicIntake::preflight(ConsentIntake::BODY_LIMIT, ['POST']);
// At file scope: the DB constructor reads its settings through `global`,
// and the rate limiter's store is scoped by the database those settings name.
require_once $root . '/202-config.php';
PublicIntake::rateLimit('web-consent', 600, 60);

$body = PublicIntake::readBody(ConsentIntake::BODY_LIMIT);
if (strlen($body) > ConsentIntake::BODY_LIMIT) {
    \Api\V3\Bootstrap::errorResponse('Request body too large', 413);
    exit;
}
parse_str($body, $fields);
$parsed = ConsentIntake::parse($fields);
if (is_string($parsed)) {
    \Api\V3\Bootstrap::errorResponse('The consent choice is invalid: ' . $parsed, 422);
    exit;
}
try {
    $db = PublicIntake::database();
    $key = InstallTokenKey::load($db);
    if ($key === null) {
        throw new RuntimeException('installation token key is missing');
    }
    $result = (new ConsentIntake(new Connection($db)))->apply($parsed, time(), $key);
} catch (Throwable $error) {
    error_log('p202 consent: a ' . $parsed['choice'] . ' choice could not be applied: '
        . PageUpdate::failureText($error));
    http_response_code(503);
    exit;
}
if ($result === 'refused') {
    error_log('p202 consent: a choice was refused: the proof is invalid, expired'
        . ' or no longer names its click on its page');
}
http_response_code(204);
