<?php

declare(strict_types=1);
include_once(substr(__DIR__, 0, -18) . '/202-config/connect.php');

AUTH::require_user();

if (!$userObj->hasPermission("access_to_setup_section")) {
	header('location: ' . get_absolute_url() . 'tracking202/');
	die();
}

// Initialize variables to prevent undefined variable warnings
$error = [];
$html = [];
$mysql = [];
$selected = [];
$add_success = false;
$delete_success = false;
$editing = false;
$copying = false;
$append = '';
$aff_campaign_row = [];
$aff_network_row = [];
$landing_page_row = [];
$url = [];


$slack = false;
$mysql['user_id'] = $db->real_escape_string((string)$_SESSION['user_own_id']);
$mysql['user_own_id'] = $db->real_escape_string((string)$_SESSION['user_own_id']);
$user_sql = "SELECT 2u.user_name as username FROM 202_users AS 2u WHERE 2u.user_id = '" . $mysql['user_own_id'] . "'";
$user_results = $db->query($user_sql);
if ($user_results === false) {
    record_mysql_error($user_sql);
}
$user_row = p202FetchRow($user_results, $user_sql);

$slack = Slack::forAccount($db, (int) ($_SESSION['user_id'] ?? 0)) ?? false;

if (!empty($_GET['edit_landing_page_id'])) {
	$editing = true;
}

if (!empty($_GET['copy_landing_page_id'])) {
	$copying = true;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' && !$editing && !$copying && !empty($_GET['aff_campaign_id'])) {
	$requestedCampaignId = filter_input(INPUT_GET, 'aff_campaign_id', FILTER_VALIDATE_INT);
	if ($requestedCampaignId) {
		$mysql['user_id'] = $db->real_escape_string((string)$_SESSION['user_id']);
		$mysql['aff_campaign_id'] = $db->real_escape_string((string)$requestedCampaignId);
		$campaignSql = "SELECT aff_campaign_id FROM 202_aff_campaigns WHERE aff_campaign_id='" . $mysql['aff_campaign_id'] . "' AND user_id='" . $mysql['user_id'] . "' AND aff_campaign_deleted='0'";
		$campaignResult = $db->query($campaignSql) or record_mysql_error($campaignSql);
		if ($campaignResult->num_rows > 0) {
			$html['aff_campaign_id'] = htmlentities((string)$requestedCampaignId, ENT_QUOTES, 'UTF-8');
		} else {
			unset($mysql['aff_campaign_id']);
		}
	}
}

if ($_SERVER['REQUEST_METHOD'] == 'POST') {

	// Require a valid session token for this state-changing request.
	if (!AUTH::check_csrf_token()) {
		$error['token'] = '<div class="error">Invalid or expired form token. Please reload the page and try again.</div>';
	}

	if ((!isset($_POST['landing_page_type'])) || (($_POST['landing_page_type'] != '0') and ($_POST['landing_page_type'] != '1'))) {
		$error['landing_page_type'] = '<div class="error">What type of landing page is this?</div>';
	}

	//if this is a simple landing page
	if (isset($_POST['landing_page_type']) && $_POST['landing_page_type'] == '0') {
		$aff_campaign_id = isset($_POST['aff_campaign_id']) ? trim($_POST['aff_campaign_id']) : '';
		if (empty($aff_campaign_id)) {
			$error['aff_campaign_id'] = '<div class="error">What campaign is this landing page for?</div>';
		}
	}

	$landing_page_nickname = isset($_POST['landing_page_nickname']) ? trim((string) $_POST['landing_page_nickname']) : '';
	if (empty($landing_page_nickname)) {
		$error['landing_page_nickname'] = '<div class="error">Give this landing page a nickname</div>';
	}
    $tooLong = \Prosper202\Setup\FieldLength::refusal('landing_page_nickname', $landing_page_nickname, 'The nickname');
    if ($tooLong !== null) {
        $error['landing_page_nickname'] = '<div class="error">'
            . htmlspecialchars($tooLong, ENT_QUOTES, 'UTF-8') . '</div>';
    }

	// A URL typed without its scheme (lp.example.com/x) is saved with https://, as the API saves it, and the page says so.
	$schemeAdded = false;
	foreach (['landing_page_url', 'leave_behind_page_url'] as $urlField) {
		if (is_string($_POST[$urlField] ?? null)) {
			$typedUrl = trim($_POST[$urlField]);
			$_POST[$urlField] = \Prosper202\Http\HttpUrlPrefix::complete($typedUrl);
			$schemeAdded = $schemeAdded || $_POST[$urlField] !== $typedUrl;
		}
	}
	if (is_string($_POST['leave_behind_page_url'] ?? null) && mb_strlen($_POST['leave_behind_page_url']) > 255) {
		$error['leave_behind_page_url'] = '<div class="error">The leave-behind URL can be at most 255 characters.</div>';
	}

	$landing_page_url = isset($_POST['landing_page_url']) ? trim((string) $_POST['landing_page_url']) : '';
	if (mb_strlen($landing_page_url) > 255) {
		$error['landing_page_url'] = '<div class="error">The landing page URL can be at most 255 characters.</div>';
	}
	if (empty($landing_page_url)) {
		$error['landing_page_url'] = '<div class="error">What is the URL of your landing page?</div>';
	}

	// The API holds landing_page_url to the same rule ('format' => 'http_url').
	if (isset($_POST['landing_page_url']) && !empty($_POST['landing_page_url']) && !\Prosper202\Http\HttpUrlPrefix::accepts((string) $_POST['landing_page_url'])) {
		if (!isset($error['landing_page_url'])) {
			$error['landing_page_url'] = '';
		}
		$error['landing_page_url'] .= '<div class="error">Your Landing Page URL must start with http:// or https://</div>';
	}

	//if this is a simple landing page
	if (isset($_POST['landing_page_type']) && $_POST['landing_page_type'] == '0') {
		//check to see if they are the owners of this category
		$mysql['aff_campaign_id'] = $db->real_escape_string((string)($_POST['aff_campaign_id'] ?? ''));
		$mysql['user_id'] = $db->real_escape_string((string)$_SESSION['user_id']);
		$aff_campaign_sql = "SELECT * FROM `202_aff_campaigns` WHERE `user_id`='" . $mysql['user_id'] . "' AND `aff_campaign_id`='" . $mysql['aff_campaign_id'] . "'";
		$aff_campaign_result = $db->query($aff_campaign_sql) or record_mysql_error($aff_campaign_sql);
		if ($aff_campaign_result->num_rows == 0) {
			$error['wrong_user'] = '<div class="error">You are not authorized to add a landing page to another users campaign</div>';
		} else {
			$aff_campaign_row = $aff_campaign_result->fetch_assoc();
		}
	}

	//if editing, check to make sure the own the campaign they are editing
	if ($editing == true) {
		$mysql['landing_page_id'] = $db->real_escape_string((string)($_POST['landing_page_id'] ?? ''));
		$mysql['user_id'] = $db->real_escape_string((string)$_SESSION['user_id']);
		$landing_page_sql = "SELECT * FROM 202_landing_pages LEFT JOIN 202_aff_campaigns USING (aff_campaign_id, user_id) WHERE 202_landing_pages.user_id='" . $mysql['user_id'] . "' AND landing_page_id='" . $mysql['landing_page_id'] . "'";
		$landing_page_result = $db->query($landing_page_sql) or record_mysql_error($landing_page_sql);
		if ($landing_page_result->num_rows == 0) {
			if (!isset($error['wrong_user'])) {
				$error['wrong_user'] = '';
			}
			$error['wrong_user'] .= '<div class="error">You are not authorized to modify another users campaign</div>';
		} else {
			$landing_page_row = $landing_page_result->fetch_assoc();
		}
	}

	// The ids and the type the save writes, read exactly: "12abc" is no campaign and no page.
	$postedType = is_string($_POST['landing_page_type'] ?? null) ? $_POST['landing_page_type'] : '';
	$postedCampaignId = \Prosper202\Http\PostedId::read($_POST['aff_campaign_id'] ?? null);
	$postedPageId = \Prosper202\Http\PostedId::read($_POST['landing_page_id'] ?? null);
	if ($postedType === '0' && $postedCampaignId === null && !isset($error['aff_campaign_id'])) {
		$error['aff_campaign_id'] = '<div class="error">What campaign is this landing page for?</div>';
	}
	if ($editing == true && $postedPageId === null && !isset($error['wrong_user'])) {
		$error['wrong_user'] = '<div class="error">You are not authorized to modify another users campaign</div>';
	}

	// Bot202 Facebook Pixel Assistant: a simple page's settings, refused here before anything is saved.
	$fbpaSettings = \Prosper202\Setup\FacebookPixelAssistantSettings::fromForm(
		($_POST['landing_page_type'] ?? '') === '0' ? $_POST : [],
		$error
	);
	// The ChatGPT Ads pixel switch: a simple page's, refused here before anything is saved.
	$openAiPixel = \Prosper202\Setup\OpenAiPixelSettings::fromForm(
		($_POST['landing_page_type'] ?? '') === '0' ? $_POST : [],
		$error
	);
	// The page's split test, refused here too, and saved with the page.
	$splitTest = \Prosper202\Setup\LandingPageSplitTest::fromForm($_POST, $error);
	// What the page asks and says to visitors from an AI ad, the same way.
	$aiStep = \Prosper202\Setup\LandingPageAiStep::fromForm($_POST, $error, $splitTest['status'] === 1);

	$savedId = 0;
	$saveCampaignId = 0;
	$saveUserId = (int) $_SESSION['user_id'];
	if (!$error) {
		// One statement for the page and, for a new one, its public id, in one transaction:
		// prepared, and a failure is said on the page with nothing written.
		$saveType = (int) $postedType;
		$saveCampaignId = $saveType === 0 ? (int) $postedCampaignId : 0;
		$saveLeaveBehind = isset($_SESSION['user_mods_lb']) && $_SESSION['user_mods_lb'] == '1';
		$saveValues = [$saveCampaignId, $landing_page_nickname, $landing_page_url];
		$saveTypes = 'iss';
		$saveSet = '`aff_campaign_id` = ?, `landing_page_nickname` = ?, `landing_page_url` = ?';
		if ($saveLeaveBehind) {
			$saveSet .= ', `leave_behind_page_url` = ?';
			$saveValues[] = is_string($_POST['leave_behind_page_url'] ?? null) ? $_POST['leave_behind_page_url'] : '';
			$saveTypes .= 's';
		}
		$saveSet .= ', `landing_page_type` = ?, `landing_page_time` = ?';
		array_push($saveValues, $saveType, time());
		$saveTypes .= 'ii';
		$saveConn = new \Prosper202\Database\Connection($db);
		try {
			// An advanced page is not made simple while text ads or trackers use it (AdvancedPageMadeSimple;
			// PUT /landing-pages refuses it too): the page is locked and its uses read in its transaction.
			$save = static function () use (
				$saveConn,
				$editing,
				$postedPageId,
				$saveUserId,
				$saveSet,
				$saveTypes,
				$saveValues,
				$saveType,
				$splitTest,
				$aiStep
			): array {
				$splitStore = new \Prosper202\Setup\LandingPageSplitTest($saveConn);
				$aiStepStore = new \Prosper202\Setup\LandingPageAiStep($saveConn);
				if ($editing) {
					if ($saveType === 0) {
						$refusal = \Prosper202\Setup\AdvancedPageMadeSimple::setupPageRefusal(
							(new \Prosper202\Setup\AdvancedPageMadeSimple($saveConn))
								->uses($saveUserId, (int) $postedPageId)
						);
						if ($refusal !== null) {
							return [0, $refusal];
						}
					}
					\Prosper202\Rotator\RuleSplitTime::withAddressWrite($saveConn, $saveUserId, \Prosper202\Rotator\RuleSplitTime::PAGE, [(int) $postedPageId],
						static function () use ($saveConn, $saveSet, $saveTypes, $saveValues, $postedPageId, $saveUserId): void {
							$stmt = $saveConn->prepareWrite('UPDATE `202_landing_pages` SET ' . $saveSet . ' WHERE `landing_page_id` = ? AND `user_id` = ?');
							$saveConn->bind($stmt, $saveTypes . 'ii', [...$saveValues, (int) $postedPageId, $saveUserId]);
							$saveConn->executeUpdate($stmt);
						});
					$splitStore->save($saveUserId, (int) $postedPageId, $splitTest);
					$aiStepStore->save($saveUserId, (int) $postedPageId, $aiStep);

					return [(int) $postedPageId, null];
				}
				$stmt = $saveConn->prepareWrite('INSERT INTO `202_landing_pages` SET ' . $saveSet . ', `user_id` = ?');
				$saveConn->bind($stmt, $saveTypes . 'i', [...$saveValues, $saveUserId]);
				$newId = $saveConn->executeInsert($stmt);
				// A new page's public id, which its code carries (lpip=): a digit, the id, a digit.
				$public = $saveConn->prepareWrite('UPDATE `202_landing_pages` SET `landing_page_id_public` = ? WHERE `landing_page_id` = ? AND `user_id` = ?');
				$saveConn->bind($public, 'iii', [(int) (random_int(1, 9) . $newId . random_int(1, 9)), $newId, $saveUserId]);
				$saveConn->executeUpdate($public);
				$splitStore->save($saveUserId, $newId, $splitTest);
				$aiStepStore->save($saveUserId, $newId, $aiStep);

				return [$newId, null];
			};
			[$savedId, $madeSimpleRefusal] = $saveConn->transaction($save);
			if ($madeSimpleRefusal !== null) {
				$error['landing_page_type'] = '<div class="error">'
					. htmlspecialchars($madeSimpleRefusal, ENT_QUOTES, 'UTF-8') . '</div>';
			}
		} catch (\Throwable $saveFailure) {
			error_log('landing_pages.php: the landing page could not be saved: ' . $saveFailure->getMessage());
			$error['save'] = '<div class="error">The landing page could not be saved, and nothing was changed. Try again.</div>';
		}
	}

	if (!$error) {
		$mysql['landing_page_id'] = (string) $savedId;
		$mysql['aff_campaign_id'] = (string) $saveCampaignId;
		$mysql['user_id'] = (string) $saveUserId;
		$landing_page_row['landing_page_id'] = $savedId;
		$add_success = true;

		if ($editing == true) {
			if ($slack) {
				$lp_type = 'advanced'; // Default value
				if (isset($_POST['landing_page_type']) && $_POST['landing_page_type'] == '0') {
					if (isset($landing_page_row['aff_campaign_id'], $_POST['aff_campaign_id']) && $landing_page_row['aff_campaign_id'] != $_POST['aff_campaign_id']) {
						$slack->push('simple_landing_page_campaign_changed', ['name' => $_POST['landing_page_nickname'] ?? '', 'old_campaign' => $landing_page_row['aff_campaign_name'] ?? '', 'new_campaign' => $aff_campaign_row['aff_campaign_name'] ?? '', 'user' => $user_row['username'] ?? '']);
					}

					$lp_type = 'simple';
				} else if (isset($_POST['landing_page_type']) && $_POST['landing_page_type'] == '1') {
					$lp_type = 'advanced';
				}

				if (isset($landing_page_row['landing_page_nickname'], $_POST['landing_page_nickname']) && $landing_page_row['landing_page_nickname'] != $_POST['landing_page_nickname']) {
					$slack->push($lp_type . '_landing_page_name_changed', ['name' => $_POST['landing_page_nickname'] ?? '', 'old_name' => $landing_page_row['landing_page_nickname'] ?? '', 'new_name' => $_POST['landing_page_nickname'] ?? '', 'user' => $user_row['username'] ?? '']);
				}

				if (isset($landing_page_row['landing_page_url'], $_POST['landing_page_url']) && $landing_page_row['landing_page_url'] != $_POST['landing_page_url']) {
					$slack->push($lp_type . '_landing_page_url_changed', ['name' => $_POST['landing_page_nickname'] ?? '', 'old_url' => $landing_page_row['landing_page_url'] ?? '', 'new_url' => $_POST['landing_page_url'] ?? '', 'user' => $user_row['username'] ?? '']);
				}
			}
			header('location: ' . get_absolute_url() . 'tracking202/setup/landing_pages.php');
		} else {
			if ($slack) {
				if (isset($_POST['landing_page_type']) && $_POST['landing_page_type'] == '0') {
					$slack->push('simple_landing_page_created', ['name' => $_POST['landing_page_nickname'] ?? '', 'user' => $user_row['username'] ?? '']);
				} else if (isset($_POST['landing_page_type']) && $_POST['landing_page_type'] == '1') {
					$slack->push('advanced_landing_page_created', ['name' => $_POST['landing_page_nickname'] ?? '', 'user' => $user_row['username'] ?? '']);
				}
			}
		}

		// The page's Bot202 Facebook Pixel Assistant settings; an advanced page never runs it.
		$fbpaStore = new \Prosper202\Setup\FacebookPixelAssistantSettings(new \Prosper202\Database\Connection($db));
		if (($_POST['landing_page_type'] ?? '') === '0') {
			$fbpaStore->save((int) $_SESSION['user_id'], (int) $mysql['landing_page_id'], $fbpaSettings);
		} else {
			$fbpaStore->switchOff((int) $_SESSION['user_id'], (int) $mysql['landing_page_id']);
		}
		$openAiStore = new \Prosper202\Setup\OpenAiPixelSettings(new \Prosper202\Database\Connection($db));
		if (($_POST['landing_page_type'] ?? '') === '0') {
			$openAiStore->save((int) $_SESSION['user_id'], (int) $mysql['landing_page_id'], $openAiPixel);
		} else {
			$openAiStore->switchOff((int) $_SESSION['user_id'], (int) $mysql['landing_page_id']);
		}

		// Landing Page Optimizer (segments-v2 G10): flag this user's dimension
		// snapshot dirty; the hourly cron pushes it. DB-only — no HTTP here.
		\Prosper202\Lpo\DimensionSync::markDirty($db, (int) ($_SESSION['user_id'] ?? 0));
	}
}

if (isset($_GET['delete_landing_page_id'])) {

	// Require a valid session token for this state-changing request.
	if (!AUTH::csrf_token_matches($_GET['token'] ?? null)) {
		header('location: ' . get_absolute_url() . 'tracking202/setup/landing_pages.php');
		die();
	}

	if ($userObj->hasPermission("remove_landing_page")) {
		// Removed only when it is the account's, still there and named by no
		// text ad or tracker; anything else says so rather than redirecting
		// to "Removed".
		$deleteRefusal = \Prosper202\Setup\LandingPageDelete::fromSetupPage($db, (int) $_SESSION['user_id'], $_GET['delete_landing_page_id']);
		$delete_success = $deleteRefusal === null;

		if ($delete_success === true) {
			// Landing Page Optimizer (segments-v2 G10): deletes change the
			// synced snapshot too (buildSnapshot omits deleted rows) — flag
			// dirty so the hourly cron re-pushes. DB-only — no HTTP here.
			\Prosper202\Lpo\DimensionSync::markDirty($db, (int) ($_SESSION['user_id'] ?? 0));

			if ($slack) {
				if (isset($_GET['delete_landing_page_type']) && $_GET['delete_landing_page_type'] == '0') {
					$slack->push('simple_landing_page_deleted', ['name' => $_GET['delete_landing_page_name'] ?? '', 'user' => $user_row['username'] ?? '']);
				} else if (isset($_GET['delete_landing_page_type']) && $_GET['delete_landing_page_type'] == '1') {
					$slack->push('advanced_landing_page_deleted', ['name' => $_GET['delete_landing_page_name'] ?? '', 'user' => $user_row['username'] ?? '']);
				}
			}
		} else {
			$error['delete_landing_page'] = $deleteRefusal;
		}
	} else {
		header('location: ' . get_absolute_url() . 'tracking202/setup/landing_pages.php');
	}
}

if ((isset($_GET['edit_landing_page_id']) || isset($_GET['copy_landing_page_id'])) and ($_SERVER['REQUEST_METHOD'] != 'POST')) {

	$mysql['user_id'] = $db->real_escape_string((string)$_SESSION['user_id']);

	if (!empty($_GET['edit_landing_page_id'])) {
		$mysql['landing_page_id'] = $db->real_escape_string((string)$_GET['edit_landing_page_id']);
		$append = "";
	} else if (!empty($_GET['copy_landing_page_id'])) {
		$mysql['landing_page_id'] = $db->real_escape_string((string)$_GET['copy_landing_page_id']);
		$append = " (Copy)";
	}


	$landing_page_sql = "SELECT * 
                         FROM   `202_landing_pages`
                         WHERE  `landing_page_id`='" . $mysql['landing_page_id'] . "'
						 AND    `user_id`='" . $mysql['user_id'] . "'";
	$landing_page_result = $db->query($landing_page_sql) or record_mysql_error($landing_page_sql);
	$landing_page_row = $landing_page_result->fetch_assoc() ?? [];

	$mysql['aff_campaign_id'] = $db->real_escape_string((string) ($landing_page_row['aff_campaign_id'] ?? ''));
	$html['aff_campaign_id'] = htmlentities((string)($landing_page_row['aff_campaign_id'] ?? ''), ENT_QUOTES, 'UTF-8');
	$html['landing_page_id'] = htmlentities((string)($_GET['edit_landing_page_id'] ?? ''), ENT_QUOTES, 'UTF-8');
	$selected['pixel_id'] = htmlentities((string)($landing_page_row['landing_page_id'] ?? ''), ENT_QUOTES, 'UTF-8');
	$html['landing_page_type'] = htmlentities((string)($landing_page_row['landing_page_type'] ?? ''), ENT_QUOTES, 'UTF-8');
	$html['landing_page_nickname'] = htmlentities((string)($landing_page_row['landing_page_nickname'] ?? ''), ENT_QUOTES, 'UTF-8') . $append;
	$html['landing_page_url'] = htmlentities((string)($landing_page_row['landing_page_url'] ?? ''), ENT_QUOTES, 'UTF-8');
	$html['leave_behind_page_url'] = htmlentities((string)($landing_page_row['leave_behind_page_url'] ?? ''), ENT_QUOTES, 'UTF-8');
} elseif (($_SERVER['REQUEST_METHOD'] == 'POST') and ($add_success != true)) {

	$mysql['aff_campaign_id'] = $db->real_escape_string((string)($_POST['aff_campaign_id'] ?? ''));
	$html['aff_network_id'] = htmlentities((string)($_POST['aff_network_id'] ?? ''), ENT_QUOTES, 'UTF-8');
	$html['aff_campaign_id'] = htmlentities((string)($_POST['aff_campaign_id'] ?? ''), ENT_QUOTES, 'UTF-8');
	$html['landing_page_type'] = htmlentities((string)($_POST['landing_page_type'] ?? ''), ENT_QUOTES, 'UTF-8');
	$html['landing_page_id'] = htmlentities((string)($_POST['landing_page_id'] ?? ''), ENT_QUOTES, 'UTF-8');
	$html['landing_page_nickname'] = htmlentities((string)($_POST['landing_page_nickname'] ?? ''), ENT_QUOTES, 'UTF-8');
	$html['landing_page_url'] = htmlentities((string)($_POST['landing_page_url'] ?? ''), ENT_QUOTES, 'UTF-8');
	$html['leave_behind_page_url'] = htmlentities((string)($_POST['leave_behind_page_url'] ?? ''), ENT_QUOTES, 'UTF-8');
}

if ((($editing == true) or ($add_success != true)) and (isset($mysql['aff_campaign_id']) && $mysql['aff_campaign_id'])) {
	//now grab the category id, per that campaign id: each only
	//when it is this account's (CLAUDE.md #27). The campaign id can be one a
	//landing page saved before 229df10 names, of another account.
	$aff_campaign_sql = "SELECT * FROM `202_aff_campaigns` WHERE `aff_campaign_id`='" . $mysql['aff_campaign_id'] . "' AND `user_id`='" . $mysql['user_id'] . "'";
	$aff_campaign_result = $db->query($aff_campaign_sql) or record_mysql_error($aff_campaign_sql);
	$aff_campaign_row = $aff_campaign_result->fetch_assoc();

	$mysql['aff_network_id'] = $db->real_escape_string($aff_campaign_row['aff_network_id'] ?? '');
	$aff_network_sql = "SELECT * FROM `202_aff_networks` WHERE `aff_network_id`='" . $mysql['aff_network_id'] . "' AND `user_id`='" . $mysql['user_id'] . "'";
	$aff_network_result = $db->query($aff_network_sql) or record_mysql_error($aff_network_sql);
	$aff_network_row = $aff_network_result->fetch_assoc();

	$html['aff_network_id'] = htmlentities((string)($aff_network_row['aff_network_id'] ?? ''), ENT_QUOTES, 'UTF-8');
}

// Post-redirect-get: a saved or removed landing page answers with a redirect,
// so a reload cannot submit the form (or the remove link) a second time.
if ($_SERVER['REQUEST_METHOD'] == 'POST' && $add_success == true) {
	header('location: ' . get_absolute_url() . 'tracking202/setup/landing_pages.php?' . ($editing ? 'saved=1' : 'added=1')
		. (($schemeAdded ?? false) ? '&https=1' : ''));
	exit;
}
if ($delete_success == true) {
	header('location: ' . get_absolute_url() . 'tracking202/setup/landing_pages.php?deleted=1');
	exit;
}

require_once __DIR__ . '/_includes/setup_ui.php';
require_once __DIR__ . '/_includes/split_test_ui.php';

$base = get_absolute_url();
$self = $base . 'tracking202/setup/landing_pages.php';
$token = (string) ($_SESSION['token'] ?? '');
$uid = $db->real_escape_string((string) $_SESSION['user_id']);
$canRemove = $userObj->hasPermission("remove_landing_page");
$leaveBehind = isset($_SESSION['user_mods_lb']) && $_SESSION['user_mods_lb'] == '1';
$campaignOptions = p202_setup_campaign_options($db, (int) $_SESSION['user_id']);

// What the form shows: what was just refused, the page being edited or
// copied, or a new page (for a campaign named in the link, when it is one).
$posted = $_SERVER['REQUEST_METHOD'] == 'POST';
$row = !$posted && ($editing || $copying) && is_array($landing_page_row) ? $landing_page_row : [];
$source = $posted ? $_POST : $row;
$value = static fn (string $name): string => (string) ($source[$name] ?? '');
$form = [
	'landing_page_id' => $posted ? $value('landing_page_id') : ($editing ? (string) ($row['landing_page_id'] ?? '') : ''),
	'landing_page_type' => $value('landing_page_type') === '1' ? '1' : '0',
	'aff_campaign_id' => $source !== [] ? $value('aff_campaign_id') : html_entity_decode((string) ($html['aff_campaign_id'] ?? ''), ENT_QUOTES, 'UTF-8'),
	'landing_page_nickname' => $value('landing_page_nickname') . (!$posted && $copying && $row !== [] ? ' (Copy)' : ''),
	'landing_page_url' => $value('landing_page_url'),
	'leave_behind_page_url' => $value('leave_behind_page_url'),
];
// The Bot202 Facebook Pixel Assistant's settings: as posted, or the edited or copied page's.
$fbpaForm = \Prosper202\Setup\FacebookPixelAssistantSettings::defaults();
if ($posted) {
	$fbpaIgnored = [];
	$fbpaForm = \Prosper202\Setup\FacebookPixelAssistantSettings::fromForm($_POST, $fbpaIgnored);
} elseif ($row !== []) {
	$fbpaForm = (new \Prosper202\Setup\FacebookPixelAssistantSettings(new \Prosper202\Database\Connection($db)))
		->load((int) $_SESSION['user_id'], (int) ($row['landing_page_id'] ?? 0)) ?? $fbpaForm;
}
// The ChatGPT Ads pixel switch: as posted, or the edited or copied page's.
$openAiForm = \Prosper202\Setup\OpenAiPixelSettings::defaults();
if ($posted) {
	$openAiIgnored = [];
	$openAiForm = \Prosper202\Setup\OpenAiPixelSettings::fromForm($_POST, $openAiIgnored);
} elseif ($row !== []) {
	$openAiForm = (new \Prosper202\Setup\OpenAiPixelSettings(new \Prosper202\Database\Connection($db)))
		->load((int) $_SESSION['user_id'], (int) ($row['landing_page_id'] ?? 0)) ?? $openAiForm;
}
// The split test: as posted (its lines as typed), or the edited or copied page's.
$splitForm = \Prosper202\Setup\LandingPageSplitTest::defaults();
$splitText = '';
if ($posted) {
	$splitIgnored = [];
	$splitForm = \Prosper202\Setup\LandingPageSplitTest::fromForm($_POST, $splitIgnored);
	$splitText = is_string($_POST['split_variants'] ?? null) ? $_POST['split_variants'] : '';
} elseif ($row !== []) {
	try {
		$splitLoaded = (new \Prosper202\Setup\LandingPageSplitTest(new \Prosper202\Database\Connection($db)))
			->load((int) $_SESSION['user_id'], (int) ($row['landing_page_id'] ?? 0));
	} catch (\Throwable $splitLoadError) {
		error_log('landing_pages.php: the split test of landing page ' . (int) ($row['landing_page_id'] ?? 0)
			. ' could not be read: ' . $splitLoadError->getMessage());
		$splitLoaded = null;
		$error['split_load'] = 'This page\'s split test could not be read, so its fields below show none. Saving the page replaces it with what they hold.';
	}
	if ($splitLoaded !== null) {
		$splitForm = $splitLoaded;
		$splitText = \Prosper202\Setup\LandingPageSplitTest::formText($splitLoaded['variants']);
	}
}
// The step for AI ad visitors: as posted (its lines as typed), or the edited or copied page's.
$aiStepForm = \Prosper202\Setup\LandingPageAiStep::formValues(\Prosper202\Setup\LandingPageAiStep::defaults());
if ($posted) {
	foreach ($aiStepForm as $aiStepField => $aiStepDefault) {
		$aiStepForm[$aiStepField] = is_string($_POST[$aiStepField] ?? null) ? $_POST[$aiStepField] : $aiStepDefault;
	}
} elseif ($row !== []) {
	try {
		$aiStepLoaded = (new \Prosper202\Setup\LandingPageAiStep(new \Prosper202\Database\Connection($db)))
			->load((int) $_SESSION['user_id'], (int) ($row['landing_page_id'] ?? 0));
		if ($aiStepLoaded !== null) {
			$aiStepForm = \Prosper202\Setup\LandingPageAiStep::formValues($aiStepLoaded);
		}
	} catch (\Throwable $aiStepLoadError) {
		error_log('landing_pages.php: the AI ad step of landing page ' . (int) ($row['landing_page_id'] ?? 0)
			. ' could not be read: ' . $aiStepLoadError->getMessage());
		$error['ai_step_load'] = 'This page\'s questions and wording for AI ad visitors could not be read, so their fields below show none. Saving the page replaces them with what they hold.';
	}
}
$aiStepFields = array_keys($aiStepForm);
$aiStepOpen = $aiStepForm['ai_step_status'] === '1' || isset($error['ai_step_load']) || array_intersect_key($error, $aiStepForm) !== [];
// What the edited page's split test has found so far, from its real clicks
// (GET /landing-pages/{id}/split-test's answer). Counts show as '?' to a
// role without campaign data, as the reports show them.
$splitResults = null;
$splitResultsError = false;
$splitFigures = $userObj->hasPermission('access_to_campaign_data');
if ($editing && !$posted && isset($splitLoaded) && $splitLoaded !== null && $splitLoaded['variants'] !== []) {
	try {
		AUTH::set_timezone($_SESSION['user_timezone'] ?? date_default_timezone_get());
		$splitResults = \Api\V3\Controllers\SplitTestsController::asSeenBy(
			(new \Api\V3\Controllers\SplitTestsController($db, (int) $_SESSION['user_id']))->landingPage((int) ($row['landing_page_id'] ?? 0), []),
			$splitFigures
		)['data'];
	} catch (\Throwable $splitResultsFailure) {
		error_log('landing_pages.php: the split test results of landing page ' . (int) ($row['landing_page_id'] ?? 0)
			. ' could not be read: ' . $splitResultsFailure->getMessage());
		$splitResultsError = true;
	}
}
// The same test read as a price test (GET /landing-pages/{id}/price-test),
// shown once every variant has sold and the variants sell at prices further
// apart than their average sales vary by (prices_differ): what each one's
// buyers paid, net of refunds, per visitor.
$priceResults = null;
$priceResultsError = false;
if ($splitResults !== null) {
	try {
		$priceAnswer = \Api\V3\Controllers\PriceTestsController::asSeenBy(
			(new \Api\V3\Controllers\PriceTestsController($db, (int) $_SESSION['user_id']))->landingPage((int) ($row['landing_page_id'] ?? 0), []),
			$splitFigures
		)['data'];
		if ($priceAnswer['money_note'] !== null || $priceAnswer['prices_differ'] === true) {
			$priceResults = $priceAnswer;
		}
	} catch (\Throwable $priceResultsFailure) {
		error_log('landing_pages.php: the price test of landing page ' . (int) ($row['landing_page_id'] ?? 0)
			. ' could not be read: ' . $priceResultsFailure->getMessage());
		$priceResultsError = true;
	}
}
// No chance shows while the call is held: the summary gives none either.
$splitVerdict = $splitResultsError ? null : ($splitResults['analysis']['verdict'] ?? null);
$splitHeld = ($splitVerdict['held'] ?? null) !== null;
$fbpaOptions = static function (array $lookup): array {
	$options = [];
	foreach ($lookup as $id => [, $description]) {
		$options[(string) $id] = $description;
	}
	return $options;
};
$editId = $editing ? (int) ($_GET['edit_landing_page_id'] ?? 0) : 0;
$action = $self . ($editing ? '?edit_landing_page_id=' . $editId : ($copying ? '?copy_landing_page_id=' . (int) ($_GET['copy_landing_page_id'] ?? 0) : ''));

// Landing Page Optimizer deeplink: paired installs jump to the hosted create
// page with context params; unpaired ones land on the pairing panel.
// connect.php sends an install whose schema predates lpo_status to the
// upgrade before this page runs, so a failed read is an error, not "unpaired".
$lpo_sql = "SELECT u.install_hash, up.lpo_status FROM 202_users AS u INNER JOIN 202_users_pref AS up ON (up.user_id = u.user_id) WHERE u.user_id = '" . $uid . "'";
$lpo_result = $db->query($lpo_sql);
if ($lpo_result === false) {
    record_mysql_error($lpo_sql);
}
$lpo_row = p202FetchRow($lpo_result, $lpo_sql);
$lpo_install_hash = trim((string) ($lpo_row['install_hash'] ?? ''));
// a pairing is only deeplinkable with a real install hash — a blank one
// would emit install= and break the hosted page, so treat it as unpaired
$lpo_paired = (string) ($lpo_row['lpo_status'] ?? '') === 'active' && $lpo_install_hash !== '';
$lpo_create_base = \Prosper202\Lpo\PairingClient::saasBaseUrl() . '/api/customers/experiments/create';
$optimizeLink = static function (array $page) use ($lpo_paired, $lpo_create_base, $lpo_install_hash, $base): string {
	if ($lpo_paired) {
		return '<a class="p202-list__action" href="' . p202_setup_e($lpo_create_base . '?lp=' . urlencode((string) ($page['landing_page_url'] ?? '')) . '&install=' . urlencode($lpo_install_hash)) . '" target="_blank" rel="noopener">optimize</a>';
	}
	return '<a class="p202-list__action" href="' . p202_setup_e($base . '202-account/api-integrations.php#lpo') . '">optimize</a>';
};

$advancedPages = p202_setup_rows($db, "SELECT * FROM `202_landing_pages` WHERE `user_id`='" . $uid . "' AND landing_page_type='1' AND landing_page_deleted='0' ORDER BY landing_page_nickname ASC");
$simplePagesByCampaign = [];
foreach (p202_setup_rows($db, "SELECT landing_page_id, landing_page_nickname, landing_page_url, aff_campaign_id FROM `202_landing_pages` WHERE `user_id`='" . $uid . "' AND `landing_page_deleted`='0' AND landing_page_type='0' ORDER BY landing_page_nickname ASC") as $page) {
	$simplePagesByCampaign[(int) $page['aff_campaign_id']][] = $page;
}

// What each page's last code check found; a page with none for its present URL is checked as the list loads.
$codeChecks = (new \Prosper202\Setup\LandingPageCheckStore(new \Prosper202\Database\Connection($db)))->forAccount((int) $_SESSION['user_id']);
$pageItem = static function (array $page, bool $advanced) use ($self, $token, $canRemove, $editId, $optimizeLink, $codeChecks): string {
	$id = (int) $page['landing_page_id'];
	$name = (string) $page['landing_page_nickname'];
	$out = '<li class="p202-list__item' . ($editId === $id ? ' is-active' : '') . '" data-p202-filter-text="' . p202_setup_e($name) . '">'
		. '<span class="p202-list__name">' . p202_setup_e($name) . '</span>'
		. '<span class="p202-list__actions">'
		. '<a class="p202-list__action" href="' . p202_setup_e($self . '?edit_landing_page_id=' . $id) . '">edit</a>'
		. '<a class="p202-list__action" href="' . p202_setup_e($self . '?copy_landing_page_id=' . $id) . '">copy</a>'
		. '<a class="p202-list__action" href="#" role="button" data-p202-lp-check-now="' . $id . '" title="Fetch the page and look for its code again">check code</a>'
		. ($advanced ? $optimizeLink($page) : '');
	if ($canRemove) {
		$out .= p202_setup_remove_form($self, [
			'delete_landing_page_id' => $id,
			'delete_landing_page_name' => $name,
			'delete_landing_page_type' => $advanced ? '1' : '0',
			'token' => $token,
		], 'Remove the landing page "' . $name . '"? Clicks already tracked keep their history.');
	}
	return $out . '</span><span class="p202-list__meta">' . p202_setup_lp_check_pill($id, $codeChecks[$id] ?? null)
		. ' ' . p202_setup_e($page['landing_page_url'] ?? '') . '</span></li>';
};

template_top('Landing Page Setup'); ?>

<div class="p202-page-header">
	<div class="p202-page-header__icon"><i class="bi bi-file-earmark"></i></div>
	<div class="p202-page-header__text">
		<h1 class="p202-page-header__title">Landing Pages</h1>
		<p class="p202-page-header__desc">The pages you send clicks to before an offer: a simple page promotes one campaign, an advanced page several.</p>
		<?php if (($edgeDelay = p202_edge_delay($db)) !== '') { ?><p class="p202-page-header__desc"><?php echo p202_setup_e($edgeDelay); ?></p><?php } ?>
	</div>
</div>

<?php
echo p202_setup_query_flashes([
	'added' => 'Landing page added. Install its code from Get LP Code.',
	'saved' => 'Landing page saved.',
	'deleted' => 'Landing page removed. Clicks already tracked keep their history.',
], $_GET);
echo p202_split_winner_flash();
if (isset($_GET['https']) && (string) $_GET['https'] === '1') {
	echo p202_flash('info', 'The URL was typed without http:// or https://, so it was saved with https://. If the page is served over plain http, edit it and write http://.');
}
if ($error) {
	echo p202_setup_error_flashes($error, ['landing_page_type', 'aff_campaign_id', 'landing_page_nickname', 'landing_page_url', 'leave_behind_page_url', 'fbpa_content_name', 'fbpa_content_type', 'fbpa_outbound_clicks', 'split_status', 'split_overwrite_c4', 'split_variants', ...$aiStepFields]);
}
?>

<div class="row g-4">
	<div class="col-12 col-lg-6">
		<section class="p202-panel" id="landing-page-form">
			<div class="p202-panel__head">
				<h2 class="p202-panel__title"><?php echo $editing ? 'Edit landing page' : ($copying ? 'Copy landing page' : 'Add a landing page'); ?></h2>
				<p class="p202-panel__sub">Optional: direct links need no landing page.</p>
			</div>
			<div class="p202-panel__body">
				<form method="post" action="<?php echo p202_setup_e($action); ?>">
					<?php echo p202_setup_token_field($token); ?>
					<input type="hidden" name="landing_page_id" value="<?php echo p202_setup_e($form['landing_page_id']); ?>">
					<fieldset class="mb-3">
						<legend class="form-label">Type</legend>
						<div class="form-check">
							<input class="form-check-input" type="radio" name="landing_page_type" id="landing_page_type1" value="0"<?php echo $form['landing_page_type'] === '0' ? ' checked' : ''; ?>>
							<label class="form-check-label" for="landing_page_type1">Simple: one offer on the page</label>
						</div>
						<div class="form-check">
							<input class="form-check-input" type="radio" name="landing_page_type" id="landing_page_type2" value="1"<?php echo $form['landing_page_type'] === '1' ? ' checked' : ''; ?>>
							<label class="form-check-label" for="landing_page_type2">Advanced: several offers on the page</label>
						</div>
						<?php echo p202_setup_feedback($error, 'landing_page_type'); ?>
					</fieldset>

					<div class="mb-3" data-p202-show-when="landing_page_type=0" data-p202-disable-hidden<?php echo $form['landing_page_type'] === '1' ? ' hidden' : ''; ?>>
						<label class="form-label" for="aff_campaign_id">Campaign</label>
						<select class="form-select<?php echo p202_setup_invalid($error, 'aff_campaign_id'); ?>" id="aff_campaign_id" name="aff_campaign_id" required<?php echo $form['landing_page_type'] === '1' ? ' disabled' : ''; ?>>
							<?php echo p202_setup_options($campaignOptions, $form['aff_campaign_id'] !== '' ? $form['aff_campaign_id'] : p202_setup_only_option($campaignOptions), $campaignOptions === [] ? 'No campaigns yet' : 'Choose the campaign this page promotes'); ?>
						</select>
						<?php if ($campaignOptions === []) { ?>
							<div class="form-text">A simple landing page promotes one campaign. <a href="<?php echo p202_setup_e($base . 'tracking202/setup/aff_campaigns.php'); ?>">Add a campaign</a> first.</div>
						<?php } ?>
						<?php echo p202_setup_feedback($error, 'aff_campaign_id'); ?>
					</div>
					<div data-p202-show-when="landing_page_type=1" data-p202-disable-hidden<?php echo $form['landing_page_type'] === '1' ? '' : ' hidden'; ?>>
						<?php // An advanced page belongs to no one campaign. ?>
						<input type="hidden" name="aff_campaign_id" value="0"<?php echo $form['landing_page_type'] === '1' ? '' : ' disabled'; ?>>
					</div>

					<div class="mb-3">
						<label class="form-label" for="landing_page_nickname">Nickname</label>
						<input type="text" class="form-control<?php echo p202_setup_invalid($error, 'landing_page_nickname'); ?>" id="landing_page_nickname" name="landing_page_nickname" value="<?php echo p202_setup_e($form['landing_page_nickname']); ?>" maxlength="<?php echo \Prosper202\Setup\FieldLength::of('landing_page_nickname'); ?>" required>
						<?php echo p202_setup_feedback($error, 'landing_page_nickname'); ?>
					</div>

					<div class="mb-3">
						<label class="form-label" for="landing_page_url">Landing page URL</label>
						<textarea class="form-control font-monospace<?php echo p202_setup_invalid($error, 'landing_page_url'); ?>" id="landing_page_url" name="landing_page_url" rows="3" placeholder="https://" required><?php echo p202_setup_e($form['landing_page_url']); ?></textarea>
						<?php echo p202_setup_feedback($error, 'landing_page_url'); ?>
						<?php echo p202_setup_placeholders('landing_page_url', 'setup-landing-pages-placeholders'); ?>
					</div>

					<details class="p202-disclosure mb-3" data-p202-show-when="landing_page_type=0" data-p202-disable-hidden<?php echo $form['landing_page_type'] === '1' ? ' hidden' : ''; ?><?php echo $fbpaForm['status'] === 1 || isset($error['fbpa_content_name']) || isset($error['fbpa_content_type']) || isset($error['fbpa_outbound_clicks']) ? ' open' : ''; ?>>
						<summary>Bot202 Facebook Pixel Assistant <span class="p202-disclosure__hint">Meta Pixel events</span></summary>
						<div class="p202-disclosure__body">
							<div class="form-text mb-2">Fires your Meta Pixel on this page (PageView and ViewContent) and on clicks out to the offer, for visits from a traffic source with a "Bot202 Facebook Pixel Assistant" pixel holding your Pixel ID. Not for a visitor your privacy setting holds back.</div>
							<input type="hidden" name="fbpa_status" value="0"<?php echo $form['landing_page_type'] === '1' ? ' disabled' : ''; ?>>
							<div class="form-check form-switch mb-2">
								<input class="form-check-input" type="checkbox" role="switch" id="fbpa_status" name="fbpa_status" value="1"<?php echo $fbpaForm['status'] === 1 ? ' checked' : ''; ?><?php echo $form['landing_page_type'] === '1' ? ' disabled' : ''; ?>>
								<label class="form-check-label" for="fbpa_status">Fire the Meta Pixel on this page</label>
							</div>
							<input type="hidden" name="fbpa_dynamic_epv" value="0"<?php echo $form['landing_page_type'] === '1' ? ' disabled' : ''; ?>>
							<div class="form-check form-switch mb-3">
								<input class="form-check-input" type="checkbox" role="switch" id="fbpa_dynamic_epv" name="fbpa_dynamic_epv" value="1"<?php echo $fbpaForm['dynamic_epv'] === 1 ? ' checked' : ''; ?><?php echo $form['landing_page_type'] === '1' ? ' disabled' : ''; ?>>
								<label class="form-check-label" for="fbpa_dynamic_epv">Dynamic EPV: give outbound clicks the traffic source's earnings per click over the last 7 days as their value</label> <div class="form-text">Worked out by the cron job each hour. Clicks go out without a value until it has run, or when some of the earnings are in another currency.</div>
							</div>
							<label class="form-label" for="fbpa_content_name">Content name</label>
							<input type="text" class="form-control mb-3<?php echo p202_setup_invalid($error, 'fbpa_content_name'); ?>" id="fbpa_content_name" name="fbpa_content_name" value="<?php echo p202_setup_e($fbpaForm['content_name']); ?>" maxlength="<?php echo \Prosper202\Setup\FacebookPixelAssistantSettings::CONTENT_NAME_MAX; ?>"<?php echo $form['landing_page_type'] === '1' ? ' disabled' : ''; ?>>
							<?php echo p202_setup_feedback($error, 'fbpa_content_name'); ?>
							<label class="form-label" for="fbpa_content_type">Content type</label>
							<select class="form-select mb-3<?php echo p202_setup_invalid($error, 'fbpa_content_type'); ?>" id="fbpa_content_type" name="fbpa_content_type"<?php echo $form['landing_page_type'] === '1' ? ' disabled' : ''; ?>>
								<?php echo p202_setup_options($fbpaOptions(\Prosper202\Setup\FacebookPixelAssistantSettings::CONTENT_TYPES), (string) $fbpaForm['content_type'], 'None', '0'); ?>
							</select>
							<?php echo p202_setup_feedback($error, 'fbpa_content_type'); ?>
							<label class="form-label" for="fbpa_outbound_clicks">Outbound clicks</label>
							<select class="form-select<?php echo p202_setup_invalid($error, 'fbpa_outbound_clicks'); ?>" id="fbpa_outbound_clicks" name="fbpa_outbound_clicks"<?php echo $form['landing_page_type'] === '1' ? ' disabled' : ''; ?>>
								<?php echo p202_setup_options($fbpaOptions(\Prosper202\Setup\FacebookPixelAssistantSettings::CLICK_EVENTS), (string) $fbpaForm['outbound_clicks'], 'Not tracked', '0'); ?>
							</select>
							<?php echo p202_setup_feedback($error, 'fbpa_outbound_clicks'); ?>
						</div>
					</details>

					<details class="p202-disclosure mb-3" data-p202-show-when="landing_page_type=0" data-p202-disable-hidden<?php echo $form['landing_page_type'] === '1' ? ' hidden' : ''; ?><?php echo $openAiForm['status'] === 1 || isset($error['openai_pixel_status']) ? ' open' : ''; ?>>
						<summary>ChatGPT Ads pixel <span class="p202-disclosure__hint">OpenAI's browser pixel</span></summary>
						<div class="p202-disclosure__body">
							<div class="form-text mb-2">Loads OpenAI's ChatGPT Ads pixel on this page for visits from a traffic source with a "ChatGPT Ads Pixel" pixel holding your pixel id, and sends its browser reference with the conversions a ChatGPT Ads destination sends. Not for a visitor your privacy setting holds back, nor one who refused tracking on the page.</div>
							<input type="hidden" name="openai_pixel_status" value="0"<?php echo $form['landing_page_type'] === '1' ? ' disabled' : ''; ?>>
							<div class="form-check form-switch">
								<input class="form-check-input<?php echo p202_setup_invalid($error, 'openai_pixel_status'); ?>" type="checkbox" role="switch" id="openai_pixel_status" name="openai_pixel_status" value="1"<?php echo $openAiForm['status'] === 1 ? ' checked' : ''; ?><?php echo $form['landing_page_type'] === '1' ? ' disabled' : ''; ?>>
								<label class="form-check-label" for="openai_pixel_status">Load the ChatGPT Ads pixel on this page</label>
							</div>
							<?php echo p202_setup_feedback($error, 'openai_pixel_status'); ?>
						</div>
					</details>

					<?php if ($splitVerdict !== null) { ?>
						<p class="mb-2"><strong>Split test:</strong> <?php echo p202_setup_e($splitVerdict['summary']); ?> <a href="#split-results">See the variants</a></p>
					<?php } ?>
					<details class="p202-disclosure mb-3"<?php echo $splitForm['status'] === 1 || ($splitResults['analysis'] ?? null) !== null || isset($error['split_status']) || isset($error['split_overwrite_c4']) || isset($error['split_variants']) || isset($error['split_load']) ? ' open' : ''; ?>>
						<summary>Split test <span class="p202-disclosure__hint">a variant per visitor, reported as C4</span></summary>
						<div class="p202-disclosure__body">
							<div class="form-text mb-2">Shows each visitor one variant, picked by weight and kept for their next visits, and records it as the click's C4, so any report grouped by C4 compares the variants. Your page reads it as <code>window.t202Variant</code>, as <code>&lt;html data-p202-variant&gt;</code>, or in an element with <code>t202attribute="t202Variant"</code>.</div>
							<input type="hidden" name="split_status" value="0">
							<div class="form-check form-switch mb-2">
								<input class="form-check-input<?php echo p202_setup_invalid($error, 'split_status'); ?>" type="checkbox" role="switch" id="split_status" name="split_status" value="1"<?php echo $splitForm['status'] === 1 ? ' checked' : ''; ?>>
								<label class="form-check-label" for="split_status">Run the split test on this page</label>
							</div>
							<?php echo p202_setup_feedback($error, 'split_status'); ?>
							<label class="form-label" for="split_variants">Variants</label>
							<textarea class="form-control font-monospace<?php echo p202_setup_invalid($error, 'split_variants'); ?>" id="split_variants" name="split_variants" rows="3" placeholder="headline-a 50&#10;headline-b 50"><?php echo p202_setup_e($splitText); ?></textarea>
							<?php echo p202_setup_feedback($error, 'split_variants'); ?>
							<div class="form-text mb-3">One a line: a name (letters, digits, dots, dashes or underscores), then its weight. A weight left out is 1; a weight of 0 shows the variant to no one.</div>
							<input type="hidden" name="split_overwrite_c4" value="0">
							<div class="form-check form-switch">
								<input class="form-check-input<?php echo p202_setup_invalid($error, 'split_overwrite_c4'); ?>" type="checkbox" role="switch" id="split_overwrite_c4" name="split_overwrite_c4" value="1"<?php echo $splitForm['overwrite_c4'] === 1 ? ' checked' : ''; ?>>
								<label class="form-check-label" for="split_overwrite_c4">Replace a C4 the visit already has (from the traffic source's link or the page)</label>
							</div>
							<?php echo p202_setup_feedback($error, 'split_overwrite_c4'); ?>
							<?php if ($splitResultsError) { ?>
								<p class="form-text mt-3 mb-0">This test's results could not be read just now.</p>
							<?php } elseif ($splitResults !== null) {
								$splitAnalysis = $splitResults['analysis'];
								$splitRows = [];
								foreach ($splitAnalysis['versions'] ?? [] as $splitVersion) {
									$splitRows[$splitVersion['name']] = $splitVersion;
								}
								$splitCount = static fn (?int $n): string => $n === null ? '?' : number_format($n);
								$splitPct = static fn (?float $x, int $p = 1): string => $x === null ? '–' : number_format($x * 100, $p) . '%';
							?>
								<h3 class="h6 mt-4 mb-2" id="split-results">Results so far</h3>
								<?php echo p202_split_lines($splitResults), p202_split_winner_button($splitResults, 'split-winner-form'); ?>
								<div class="p202-table-wrap">
									<table class="table p202-table" aria-describedby="split-results">
										<thead><tr><th>Variant</th><th class="num">Profit per visitor</th><th class="num">Weight</th><th class="num">Visitors</th><th class="num">Conversions</th><th class="num">Conv. rate</th><th class="num">Chance best</th><th class="num">Expected loss</th></tr></thead>
										<tbody>
											<?php foreach ($splitResults['versions'] as $splitVersion) {
												$splitRow = $splitRows[$splitVersion['name']] ?? null;
											?>
												<tr>
													<td><?php echo p202_setup_e($splitVersion['name']); ?></td>
													<td class="num"><?php echo p202_split_profit($splitVersion, $splitResults['profit']['currency']); ?></td>
													<td class="num"><?php echo (int) $splitVersion['weight']; ?></td>
													<td class="num"><?php echo $splitCount($splitVersion['visitors']); ?></td>
													<td class="num"><?php echo $splitCount($splitVersion['conversions']); ?></td>
													<td class="num"><?php echo $splitPct(\Api\V3\Controllers\SplitTestsController::shownRate($splitVersion, $splitRow), 2); ?></td>
													<td class="num"><?php echo $splitHeld ? '–' : (($splitRow['chance_best'] ?? null) !== null && $splitRow['chance_best'] > 0.999 ? '&gt;99.9%' : $splitPct($splitRow['chance_best'] ?? null)); ?></td>
													<td class="num"><?php echo $splitHeld ? '–' : $splitPct($splitRow['expected_loss'] ?? null, 3); ?></td>
												</tr>
											<?php } ?>
										</tbody>
									</table>
								</div>
								<div class="form-text">From this page's real clicks<?php echo $splitResults['counted_from'] !== null ? ' since its variants or weights were last set, ' . p202_setup_e(date('M j, Y', $splitResults['counted_from'])) : ', all time'; ?><?php echo $splitResults['first_click_at'] !== null ? ' (first click ' . p202_setup_e(date('M j, Y', $splitResults['first_click_at'])) . ')' : ''; ?>. Conversions are clicks that converted and kept a sale: a sale refunded in full does not count. Profit is what the clicks earned less what they cost, as your reports show both.<?php echo $splitHeld ? ' Chances show once the test has run a week and has the conversions to call it.' : ''; ?> Expected loss is the conversion rate you would give up, on average, by keeping a variant that is not the best, as a share of the control's rate (of all variants' rate while the control has no conversions). A variant with weight 0 is listed but not compared.<?php echo !$splitFigures && $splitAnalysis !== null && ($splitAnalysis['versions'][0]['chance_best'] ?? null) === null ? ' Rates and chances show here once the test has the results to call it.' : ''; ?></div>
							<?php } ?>
							<?php if ($priceResultsError) { ?>
								<p class="form-text mt-3 mb-0">This test's prices could not be compared just now.</p>
							<?php } elseif (($priceResults['money_note'] ?? null) !== null) { ?>
								<p class="form-text mt-3 mb-0"><?php echo p202_setup_e($priceResults['money_note']); ?></p>
							<?php } elseif ($priceResults !== null && $priceResults['analysis'] === null) { ?>
							    <h3 class="h6 mt-4 mb-2" id="price-results">Observed average sale prices</h3>
							    <ul class="list-unstyled mb-2">
							        <?php foreach ($priceResults['versions'] as $priceVersion) {
							            if (!$priceVersion['tested'] || $priceVersion['price'] === null) {
							                continue;
							            } ?>
							            <li><?php echo p202_setup_e($priceVersion['name']); ?>: <?php echo p202_setup_e(dollar_format((float) $priceVersion['price'], $priceResults['currency'])); ?></li>
							        <?php } ?>
							    </ul>
							    <p class="form-text">To compare fixed prices, use <code>p202 landing-page price-test <?php echo (int) $row['landing_page_id']; ?> --prices</code>.</p>
							<?php } elseif ($priceResults !== null) {
								$priceAnalysis = $priceResults['analysis'];
								// No chance shows while the call is held: the summary gives none either.
								$priceHeld = ($priceAnalysis['verdict']['held'] ?? null) !== null;
								$priceMoney = static fn (int|float|null $x): string => $x === null ? '–' : p202_setup_e(dollar_format((float) $x, $priceResults['currency'], $x > 0 && $x < 0.01));
							?>
								<h3 class="h6 mt-4 mb-2" id="price-results">Which price wins</h3>
								<p class="mb-2"><?php echo p202_setup_e($priceAnalysis['verdict']['summary']); ?></p>
								<div class="p202-table-wrap">
									<table class="table p202-table" aria-describedby="price-results">
										<thead><tr><th>Variant</th><th class="num">Price</th><th class="num">Buyers</th><?php if ($priceResults['refunds_tracked']) { ?><th class="num">Refunds</th><?php } ?><th class="num">Per visitor</th><th class="num">Chance best</th><th class="num">Expected loss</th></tr></thead>
										<tbody>
											<?php foreach ($priceAnalysis['prices'] as $priceRow) { ?>
												<tr>
													<td><?php echo p202_setup_e($priceRow['name']); ?></td>
													<td class="num"><?php echo $priceMoney($priceRow['price']); ?></td>
													<td class="num"><?php echo $splitCount($priceRow['buyers']); ?></td>
													<?php if ($priceResults['refunds_tracked']) { ?><td class="num"><?php echo $splitCount($priceRow['refunds']); ?></td><?php } ?>
													<td class="num"><?php echo $priceMoney($priceRow['revenue_per_visitor']); ?></td>
													<td class="num"><?php echo $priceHeld ? '–' : ($priceRow['chance_best'] !== null && $priceRow['chance_best'] > 0.999 ? '&gt;99.9%' : $splitPct($priceRow['chance_best'])); ?></td>
													<td class="num"><?php echo $priceMoney($priceRow['expected_loss']); ?></td>
												</tr>
											<?php } ?>
										</tbody>
									</table>
								</div>
								<?php if ($priceAnalysis['few_sales'] !== []) { ?>
									<p class="form-text mb-1">Under <?php echo (int) \Prosper202\Stats\PriceTestAnalysis::FEW_SALES; ?> buyers so far: <?php echo p202_setup_e(implode(', ', $priceAnalysis['few_sales'])); ?>. A price with few buyers can read very differently after its next few sales.</p>
								<?php } ?>
								<?php if ($splitFigures && \Prosper202\DataEngine\ClickCurrencies::hasMoney($priceResults['other_currencies'])) { ?>
									<p class="form-text mb-1"><?php echo p202_setup_e(\Prosper202\Conversion\Ledger\RevenueCurrencies::sentence(array_map(static fn (array $o): array => ['amount' => (string) $o['amount']] + $o, $priceResults['other_currencies']), $priceResults['currency'])); ?></p>
								<?php } ?>
								<div class="form-text">A variant's price is what its buyers paid on average. Per visitor is what a visitor is worth at that price once refunds come off. Expected loss is what you would give up per visitor, on average, by keeping a price that is not the best.<?php echo $priceHeld ? ' Chances show once the test has run a week and its prices have ' . (int) \Prosper202\Stats\SplitTestAnalysis::MIN_CONVERSIONS . ' buyers each between them.' : ''; ?> To state the prices, take off a cost per sale or judge it by country, use <code>p202 landing-page price-test</code>.<?php echo !$splitFigures && $priceAnalysis['verdict']['pick'] === null ? ' What each price earns per visitor shows here once the test has the buyers to call it.' : ''; ?></div>
							<?php } ?>
						</div>
					</details>

					<details class="p202-disclosure mb-3"<?php echo $aiStepOpen ? ' open' : ''; ?>>
						<summary>ChatGPT and AI ad visitors <span class="p202-disclosure__hint">a short question, and wording that matches the ad</span></summary>
						<div class="p202-disclosure__body">
							<div class="form-text mb-2">Shown only to visitors from a ChatGPT Ads tracker, or from a link that names an AI assistant as a paid source. Everyone else sees your page as it is. OpenAI reports no search terms, so ask what you would have learned from them.</div>
							<input type="hidden" name="ai_step_status" value="0">
							<div class="form-check form-switch mb-3">
								<input class="form-check-input<?php echo p202_setup_invalid($error, 'ai_step_status'); ?>" type="checkbox" role="switch" id="ai_step_status" name="ai_step_status" value="1"<?php echo $aiStepForm['ai_step_status'] === '1' ? ' checked' : ''; ?>>
								<label class="form-check-label" for="ai_step_status">Show these to AI ad visitors on this page</label>
							</div>
							<?php echo p202_setup_feedback($error, 'ai_step_status'); ?>
							<?php
							// The first question, then the others closed until one is written.
							for ($aiStepN = 1; $aiStepN <= \Prosper202\Setup\LandingPageAiStep::MAX_QUESTIONS; $aiStepN++) {
								$aiStepAsk = 'ai_step_question_' . $aiStepN;
								$aiStepAnswers = 'ai_step_answers_' . $aiStepN;
								$aiStepVariable = 'ai_step_variable_' . $aiStepN;
								if ($aiStepN > 1) {
									$aiStepShown = $aiStepForm[$aiStepAsk] . $aiStepForm[$aiStepAnswers] !== '' || isset($error[$aiStepAsk]) || isset($error[$aiStepAnswers]) || isset($error[$aiStepVariable]); ?>
								<details class="p202-disclosure mb-3"<?php echo $aiStepShown ? ' open' : ''; ?>>
									<summary>Question <?php echo $aiStepN; ?> <span class="p202-disclosure__hint">optional</span></summary>
									<div class="p202-disclosure__body">
								<?php } ?>
							<label class="form-label" for="<?php echo $aiStepAsk; ?>">Question</label>
							<input type="text" class="form-control<?php echo p202_setup_invalid($error, $aiStepAsk); ?>" id="<?php echo $aiStepAsk; ?>" name="<?php echo $aiStepAsk; ?>" value="<?php echo p202_setup_e($aiStepForm[$aiStepAsk]); ?>" maxlength="<?php echo \Prosper202\Setup\LandingPageAiStep::QUESTION_MAX; ?>"<?php echo $aiStepN === 1 ? ' placeholder="What are you looking for today?"' : ''; ?>>
							<?php echo p202_setup_feedback($error, $aiStepAsk); ?>
							<label class="form-label mt-3" for="<?php echo $aiStepAnswers; ?>">Answers</label>
							<textarea class="form-control<?php echo p202_setup_invalid($error, $aiStepAnswers); ?>" id="<?php echo $aiStepAnswers; ?>" name="<?php echo $aiStepAnswers; ?>" rows="3"<?php echo $aiStepN === 1 ? ' placeholder="Compare prices&#10;Find a gift"' : ''; ?>><?php echo p202_setup_e($aiStepForm[$aiStepAnswers]); ?></textarea>
							<?php echo p202_setup_feedback($error, $aiStepAnswers); ?>
							<div class="form-text">One a line, 2 to <?php echo \Prosper202\Setup\LandingPageAiStep::MAX_ANSWERS; ?>, each at most <?php echo \Prosper202\Setup\LandingPageAiStep::ANSWER_MAX; ?> characters.</div>
							<label class="form-label mt-3" for="<?php echo $aiStepVariable; ?>">Record the answer in</label>
							<select class="form-select mb-3<?php echo p202_setup_invalid($error, $aiStepVariable); ?>" id="<?php echo $aiStepVariable; ?>" name="<?php echo $aiStepVariable; ?>">
								<?php echo p202_setup_options(\Prosper202\Setup\LandingPageAiStep::VARIABLES, $aiStepForm[$aiStepVariable]); ?>
							</select>
							<?php echo p202_setup_feedback($error, $aiStepVariable); ?>
								<?php if ($aiStepN > 1) { ?>
									</div>
								</details>
								<?php }
							} ?>
							<div class="form-text mb-3">Any report grouped by that variable shows the answers. A visit that already has a value there is not asked.</div>
							<label class="form-label" for="ai_step_thanks">After the last answer</label>
							<input type="text" class="form-control<?php echo p202_setup_invalid($error, 'ai_step_thanks'); ?>" id="ai_step_thanks" name="ai_step_thanks" value="<?php echo p202_setup_e($aiStepForm['ai_step_thanks']); ?>" maxlength="<?php echo \Prosper202\Setup\LandingPageAiStep::QUESTION_MAX; ?>">
							<?php echo p202_setup_feedback($error, 'ai_step_thanks'); ?>
							<label class="form-label mt-3" for="ai_step_themes">Wording by ad theme</label>
							<textarea class="form-control<?php echo p202_setup_invalid($error, 'ai_step_themes'); ?>" id="ai_step_themes" name="ai_step_themes" rows="4" placeholder="gifts: Gifts that arrive by Friday&#10;gifts.button: See the gifts"><?php echo p202_setup_e($aiStepForm['ai_step_themes']); ?></textarea>
							<?php echo p202_setup_feedback($error, 'ai_step_themes'); ?>
							<div class="form-text">One a line: the theme the ad's link names in <code><?php echo \Prosper202\Setup\LandingPageAiStep::THEME_PARAM; ?>=</code>, a colon, and the wording for the element your page marks <code>data-p202-theme-text</code>. For a second element, mark it <code>data-p202-theme-text="button"</code> and write <code>gifts.button:</code>. A theme not listed leaves the page's own wording.</div>
						</div>
					</details>

					<?php if ($leaveBehind) { ?>
						<details class="p202-disclosure mb-3" data-p202-remember="setup-landing-pages-advanced"<?php echo $form['leave_behind_page_url'] !== '' ? ' open' : ''; ?>>
							<summary>Advanced <span class="p202-disclosure__hint">leave-behind page</span></summary>
							<div class="p202-disclosure__body">
								<label class="form-label" for="leave_behind_page_url">Leave-behind URL</label>
								<textarea class="form-control font-monospace<?php echo p202_setup_invalid($error, 'leave_behind_page_url'); ?>" id="leave_behind_page_url" name="leave_behind_page_url" rows="2" placeholder="https://"><?php echo p202_setup_e($form['leave_behind_page_url']); ?></textarea>
								<?php echo p202_setup_feedback($error, 'leave_behind_page_url'); ?>
								<div class="form-text">None by default. A page loaded behind the offer once a visitor clicks out of your landing page.</div>
							</div>
						</details>
					<?php } ?>

					<div class="p202-form-actions">
						<?php if ($editing || $copying) { ?>
							<a class="btn btn-link" href="<?php echo p202_setup_e($self); ?>">Cancel</a>
						<?php } ?>
						<button type="submit" class="btn btn-primary" id="addedLp"><?php echo $editing ? 'Save changes' : 'Add landing page'; ?></button>
					</div>
				</form>
				<?php if ($splitResults !== null) {
					echo p202_split_winner_form($splitResults, 'split-winner-form', $base . 'tracking202/setup/split_test_winner.php', $token, ['landing_page_id' => $editId]);
				} ?>
			</div>
		</section>
	</div>

	<div class="col-12 col-lg-6">
		<section class="p202-panel mb-4">
			<div class="p202-panel__head">
				<h2 class="p202-panel__title">Advanced landing pages</h2>
				<span class="p202-pill p202-pill--accent"><?php echo count($advancedPages); ?></span>
				<?php if (count($advancedPages) > 5) { ?>
					<div class="p202-panel__aside"><?php echo p202_setup_list_filter('advanced-page-list', 'Filter…'); ?></div>
				<?php } ?>
			</div>
			<div class="p202-panel__body">
				<?php if ($advancedPages === []) { ?>
					<p class="text-body-secondary mb-0">None yet. Choose Advanced when one page promotes several offers.</p>
				<?php } else { ?>
					<ul class="p202-list" id="advanced-page-list">
						<?php foreach ($advancedPages as $page) {
							echo $pageItem($page, true);
						} ?>
					</ul>
				<?php } ?>
			</div>
		</section>

		<section class="p202-panel">
			<div class="p202-panel__head">
				<h2 class="p202-panel__title">Simple landing pages</h2>
				<span class="p202-pill p202-pill--accent"><?php echo array_sum(array_map('count', $simplePagesByCampaign)); ?></span>
			</div>
			<div class="p202-panel__body">
				<?php if ($simplePagesByCampaign === []) { ?>
					<div class="p202-empty">
						<i class="bi bi-file-earmark p202-empty__icon"></i>
						<strong class="p202-empty__title">No simple landing pages yet</strong>
						<div>Add the page a campaign's clicks land on, and it is listed here under its campaign.</div>
						<div class="p202-empty__action"><a class="btn btn-secondary btn-sm" href="#landing_page_nickname">Add a landing page</a></div>
					</div>
				<?php } else { ?>
					<ul class="p202-list">
						<?php foreach ($campaignOptions as $group) {
							$groupCampaigns = array_filter($group['options'], static fn ($campaignId): bool => isset($simplePagesByCampaign[(int) $campaignId]), ARRAY_FILTER_USE_KEY);
							if ($groupCampaigns === []) {
								continue;
							} ?>
							<li class="p202-list__item">
								<span class="p202-list__name"><?php echo p202_setup_e($group['label']); ?></span>
								<ul class="p202-list__children">
									<?php foreach ($groupCampaigns as $campaignId => $campaign) { ?>
										<li class="p202-list__item">
											<span class="p202-list__name"><?php echo p202_setup_e($campaign['label']); ?></span>
											<ul class="p202-list__children">
												<?php foreach ($simplePagesByCampaign[(int) $campaignId] as $page) {
													echo $pageItem($page, false);
												} ?>
											</ul>
										</li>
									<?php } ?>
								</ul>
							</li>
						<?php } ?>
					</ul>
				<?php } ?>
			</div>
		</section>
	</div>
</div>

<span hidden data-p202-lp-check-url="<?php echo p202_setup_e($base . 'tracking202/ajax/check_landing_code.php'); ?>"></span>
<?php echo p202_setup_script_tag($base); ?>
<?php template_bottom();
