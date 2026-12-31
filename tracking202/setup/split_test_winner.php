<?php

declare(strict_types=1);

include_once(substr(__DIR__, 0, -18) . '/202-config/connect.php');

use Api\V3\Controllers\SplitTestWinnerController;
use Api\V3\Exception\ConflictException;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\ValidationException;
use Prosper202\Http\PostedId;

/*
 * "Send everyone to the winner" on Setup › Landing Pages and Setup ›
 * Redirector: SplitTestWinnerController decides, as it does for POST
 * /api/v3/…/split-test/winner. Answers with the page it came from.
 */

AUTH::require_user();
AUTH::require_permissions('access_to_setup_section');
AUTH::set_timezone($_SESSION['user_timezone'] ?? date_default_timezone_get());

require_once __DIR__ . '/_includes/setup_ui.php';
require_once __DIR__ . '/_includes/split_test_ui.php';

$pageId = PostedId::read($_POST['landing_page_id'] ?? null);
$rotatorId = PostedId::read($_POST['rotator_id'] ?? null);
$ruleId = PostedId::read($_POST['rule_id'] ?? null);
$from = $_POST['time_from'] ?? null;
$back = get_absolute_url() . 'tracking202/setup/';
$about = $pageId !== null ? 'page ' . $pageId : 'rule ' . $rotatorId . ' ' . $ruleId;
$flash = ['bad', 'That form has expired. Read the split test again; nothing was changed.'];
if ($_SERVER['REQUEST_METHOD'] === 'POST' && AUTH::check_csrf_token()) {
    $tests = new SplitTestWinnerController($db, (int) $_SESSION['user_id']);
    $figures = $userObj->hasPermission('access_to_campaign_data');
    $sent = ['winner' => $_POST['winner'] ?? null, 'state' => $_POST['state'] ?? null];
    try {
        if ($pageId !== null) {
            $answer = $tests->landingPage($pageId, $sent, false, $figures);
        } elseif ($rotatorId !== null && $ruleId !== null) {
            $answer = $tests->rotatorRule($rotatorId, $ruleId, $sent + ($from === null ? [] : ['time_from' => $from]), false, $figures);
        } else {
            throw new NotFoundException('Split test not found');
        }
        // The form sent twice: the first answer lists the weights as they were, and is the one to show.
        $first = $_SESSION['p202_split_winner_flash'] ?? null;
        $flash = $answer['data']['changed'] === false && is_array($first) && [$first[0] ?? null, $first[2] ?? null] === ['ok', $about]
            ? $first
            : ['ok', $answer['data']['message'], $about];
    } catch (ConflictException $e) {
        $flash = ['warn', $e->getMessage()];
    } catch (NotFoundException | ValidationException) {
        $flash = ['bad', 'That split test was not found on this account. Nothing was changed.'];
    } catch (\Throwable $e) {
        error_log('split_test_winner.php: account ' . (int) $_SESSION['user_id'] . ': ' . $e->getMessage());
        $flash = ['bad', 'The database refused the change just now. Check the weights below before you try again.'];
    }
}
$_SESSION['p202_split_winner_flash'] = $flash;
$query = $pageId !== null
    ? 'landing_pages.php?edit_landing_page_id=' . $pageId
    : 'rotator.php' . ($rotatorId === null ? '' : '?' . http_build_query(['rotator_id' => $rotatorId]
        + ($ruleId === null ? [] : ['split_rule' => $ruleId])
        + (is_string($from) && p202_split_day($from) === [$from, null] && $from !== '' ? ['split_from' => $from] : [])));
header('location: ' . $back . $query, true, 303);
exit;
