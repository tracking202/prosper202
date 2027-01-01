<?php

declare(strict_types=1);

/**
 * Setup › Redirector: one rule's split test, read from its real clicks (GET
 * /rotators/{id}/rules/{ruleId}/split-test's answer) and drawn into its panel
 * once the page has, posted with the session's token (202-js/p202-setup.js, data-p202-split-results).
 */

include_once(substr(__DIR__, 0, -17) . '/202-config/connect.php');

use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\ValidationException;
use Prosper202\Http\PostedId;

AUTH::require_user();
AUTH::require_permissions('access_to_setup_section');
if (!AUTH::check_csrf_token()) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    die('This page is out of date. Reload it.');
}
AUTH::set_timezone($_SESSION['user_timezone'] ?? date_default_timezone_get());

require_once dirname(__DIR__) . '/setup/_includes/setup_ui.php';
require_once dirname(__DIR__) . '/setup/_includes/split_test_ui.php';

header('Cache-Control: no-store');
$refuse = static function (int $status, string $why): never {
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    die($why);
};

$rotatorId = PostedId::read($_GET['rotator_id'] ?? null);
$ruleId = PostedId::read($_GET['rule_id'] ?? null);
[$day, $notADay] = p202_split_day($_GET['split_from'] ?? null);
if ($notADay !== null) {
    $refuse(422, $notADay);
}
$gone = 'This rule was changed after the page was opened. Reload the page.';
if ($rotatorId === null || $ruleId === null) {
    $refuse(404, $gone);
}
$userId = (int) $_SESSION['user_id'];
$token = (string) ($_SESSION['token'] ?? '');
$figures = $userObj->hasPermission('access_to_campaign_data');
// The reading can take a second on a busy rule; the session is not held for it.
session_write_close();

try {
    $data = \Api\V3\Controllers\SplitTestsController::asSeenBy(
        (new \Api\V3\Controllers\SplitTestsController($db, $userId))
            ->rotatorRule($rotatorId, $ruleId, $day === '' ? [] : ['time_from' => $day]),
        $figures
    )['data'];
} catch (NotFoundException) {
    $refuse(404, $gone);
} catch (ValidationException) {
    $refuse(422, 'That is not a day to count from. Choose another, or leave it empty.');
} catch (\Throwable $failure) {
    error_log('split_test.php: the split test of rule ' . $ruleId . ' could not be read: ' . $failure->getMessage());
    $refuse(500, 'This rule\'s results could not be read just now.');
}
echo p202_split_rule_results($data, $rotatorId, $ruleId, $day, get_absolute_url() . 'tracking202/setup/split_test_winner.php', $token);
