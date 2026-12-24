<?php

declare(strict_types=1);

// An answer to a landing page's questions for visitors from an AI ad
// (Prosper202\Click\AiStepAnswer), posted by the page's script:
//   proof         the pageview's proof for choices made on the page
//   variable      c1, c2, c3 or c4: the question it answers
//   answer        the answer, as the owner wrote it
//   p202_consent  1 when the visitor said yes
// Answer: 204 once recorded, and, logged, when it is refused (a customer's
// page shows no error for it); 422 naming a field the script does not send;
// 503 when it could not be recorded.

use Api\V3\Apps\Android\InstallTokenKey;
use Api\V3\Apps\PublicIntake;
use Prosper202\Click\AiStepAnswer;
use Prosper202\Click\PageUpdate;
use Prosper202\Database\Connection;
use Prosper202\Http\EuropeanVisitor;
use Prosper202\Http\VisitorIp;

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
PublicIntake::preflight(AiStepAnswer::BODY_LIMIT, ['POST']);
// At file scope: the DB constructor reads its settings through `global`,
// and the rate limiter's store is scoped by the database those settings name.
require_once $root . '/202-config.php';
PublicIntake::rateLimit('ai-step', 120, 60);

$body = PublicIntake::readBody(AiStepAnswer::BODY_LIMIT);
if (strlen($body) > AiStepAnswer::BODY_LIMIT) {
    \Api\V3\Bootstrap::errorResponse('Request body too large', 413);
    exit;
}
parse_str($body, $fields);
$parsed = AiStepAnswer::parse($fields);
if (is_string($parsed)) {
    \Api\V3\Bootstrap::errorResponse('The answer is invalid: ' . $parsed, 422);
    exit;
}
try {
    $db = PublicIntake::database();
    $key = InstallTokenKey::load($db);
    if ($key === null) {
        throw new RuntimeException('installation token key is missing');
    }
    $refused = (new AiStepAnswer(new Connection($db)))->save(
        $parsed,
        $_SERVER,
        static fn (): bool => EuropeanVisitor::mayBe(VisitorIp::fromServer($_SERVER)),
        time(),
        $key
    );
} catch (Throwable $error) {
    error_log('p202 AI ad step: an answer could not be recorded: ' . PageUpdate::failureText($error));
    http_response_code(503);
    exit;
}
if ($refused !== null) {
    error_log('p202 AI ad step: an answer was refused: ' . $refused);
}
http_response_code(204);
