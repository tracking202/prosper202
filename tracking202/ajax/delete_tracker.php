<?php
declare(strict_types=1);
include_once(substr(__DIR__, 0,-17) . '/202-config/connect.php');

AUTH::require_user();
AUTH::require_permissions('access_to_setup_section');

$slack = false;
$queries = new \Prosper202\Database\PageQueries($db);
$user_row = $queries->row('SELECT user_name AS username FROM 202_users WHERE user_id = ?', 'i', [(int) $_SESSION['user_own_id']]);

$slack = Slack::forAccount($db, (int) ($_SESSION['user_id'] ?? 0)) ?? false;

if ($_SERVER['REQUEST_METHOD'] == 'POST' && $userObj->hasPermission("remove_tracker")) {

	// Deleting a tracker is a write, and every other Setup write asks for the
	// session token (error pattern #5); this one did not until U4. The page
	// posts through jQuery, whose prefilter attaches the token.
	if (!AUTH::check_csrf_token()) {
		http_response_code(403);
		die('Invalid token, please reload the page and try again.');
	}

	if (!isset($_POST['tracker_id'])) {
		die("Error: No tracker ID provided");
	}
	// An id read exactly, and deleted only when the tracker is the account's:
	// the list removes the row on a 200, so a delete that matched nothing
	// (another account's tracker, one already gone, `12abc` read as 12)
	// must not answer like one that removed it.
	$trackerId = \Prosper202\Http\PostedId::read($_POST['tracker_id']);
	$trackerUserId = (int) $_SESSION['user_id'];
	$row = null;
	$deleted = 0;
	if ($trackerId !== null) {
		try {
			if ($slack) {
				$row = $queries->row('SELECT landing_page_id, rotator_id, aff_campaign_id FROM 202_trackers WHERE tracker_id = ? AND user_id = ?', 'ii', [$trackerId, $trackerUserId]);
			}
			$deleted = $queries->write('DELETE FROM 202_trackers WHERE tracker_id = ? AND user_id = ?', 'ii', [$trackerId, $trackerUserId]);
		} catch (\Prosper202\Database\Exceptions\QueryException | \mysqli_sql_exception $e) {
			// The list removes the row when this answers 200; a delete that did
			// not happen must not look like one that did (#173, #1).
			error_log('delete_tracker.php: the tracker was not deleted: ' . $e->getMessage());
			http_response_code(500);
			die('The tracker could not be deleted. Reload the page and try again.');
		}
	}
	if ($deleted !== 1) {
		http_response_code(404);
		die('it was not found on this account');
	}

	if ($slack) {
		$type = 'Unknown';
		if ($row && !$row['landing_page_id'] && !$row['rotator_id'] && $row['aff_campaign_id']) {
			$type = 'Direct Link';
		} else if ($row && $row['landing_page_id'] && !$row['rotator_id'] && $row['aff_campaign_id']) {
			$type = 'Simple Landing Page';
		} else if ($row && $row['landing_page_id'] && !$row['rotator_id'] && !$row['aff_campaign_id']) {
			$type = 'Advance Landing Page';
		} else if ($row && !$row['landing_page_id'] && $row['rotator_id'] && !$row['aff_campaign_id']) {
			$type = 'Smart Redirector';
		}

		$slack->push('tracking_link_deleted', ['type' => $type, 'id' => (string) $trackerId, 'user' => $user_row['username']]);
	}

}
