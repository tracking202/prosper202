<?php

declare(strict_types=1);
include_once(str_repeat('../', 2) . '202-config/connect.php');

AUTH::require_user();
AUTH::require_permissions('access_to_setup_section');

// Help's "Run a test": Prosper202\Setup\TrackingCheck, answered as HTML.
if (!AUTH::check_csrf_token()) {
    http_response_code(403);
    die('Invalid token, please reload the page and try again.');
}
$userId = (int) $_SESSION['user_id'];
// The check calls this server back; the session is not held for it.
session_write_close();

try {
    $answer = (new \Api\V3\Controllers\TrackingCheckController($db, $userId))->run([], new \Api\V3\Support\TrackingCheckLimit(
        \Api\V3\Support\ServerStateStore::forInstall($db),
        $userId
    ));
} catch (\Api\V3\Exception\TooManyRequestsException | \Api\V3\Exception\ConflictException $e) {
    die(p202_flash('warn', $e->getMessage()));
}
echo \Prosper202\Setup\TrackingCheck\HealthPanel::check($answer['data']);
