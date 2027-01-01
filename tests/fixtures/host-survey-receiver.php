<?php

declare(strict_types=1);

/*
 * A stand-in for the hosting survey's receiver: appends each request to the
 * file P202_SURVEY_LOG names, one JSON line each, and answers as ?answer=
 * says ({"ok":true} without one).
 *
 *   P202_SURVEY_LOG=/tmp/survey.log php -S 127.0.0.1:8790 tests/fixtures/host-survey-receiver.php
 *   HOST_SURVEY_API_URL=http://127.0.0.1:8790/api/v3/host-survey
 */

if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    exit;
}
$log = (string) getenv('P202_SURVEY_LOG');
if ($log === '') {
    http_response_code(500);
    exit;
}
file_put_contents($log, json_encode([
    'method' => $_SERVER['REQUEST_METHOD'],
    'uri' => $_SERVER['REQUEST_URI'],
    'headers' => getallheaders(),
    'body' => (string) file_get_contents('php://input'),
], JSON_THROW_ON_ERROR) . "\n", FILE_APPEND);
$answer = $_GET['answer'] ?? '';
if ($answer === 'html') {
    echo '<html>welcome</html>';
    exit;
}
if ($answer === 'redirect') {
    header('Location: /elsewhere', true, 302);
    exit;
}
header('Content-Type: application/json');
if (in_array($answer, ['422', '503'], true)) {
    http_response_code((int) $answer);
}
echo json_encode(['ok' => $answer === '']);
