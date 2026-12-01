<?php
declare(strict_types=1);
include_once(substr(__DIR__, 0,-17) . '/202-config/connect.php');

AUTH::require_user();
AUTH::require_permissions('access_to_setup_section');

// validate session token before any state change
if (!AUTH::check_csrf_token()) {
	http_response_code(403);
	die('Invalid token');
}

$slack = false;
$mysql['user_id'] = $db->real_escape_string((string)$_SESSION['user_id']);
$mysql['user_own_id'] = $db->real_escape_string((string)$_SESSION['user_own_id']);
$user_sql = "SELECT 2u.user_name as username FROM 202_users AS 2u WHERE 2u.user_id = '".$mysql['user_own_id']."'";
$user_results = $db->query($user_sql);
if ($user_results === false) {
    record_mysql_error($user_sql);
}
$user_row = p202FetchRow($user_results, $user_sql);

$slack = Slack::forAccount($db, (int) ($_SESSION['user_id'] ?? 0)) ?? false;

// Initialize variables to prevent undefined variable warnings
$error = [];
$html = [];

// The answer is markup for Setup › Get Links (v2): a refusal is a danger
// flash and stops here; a warning is a warning flash above the link. The
// sentences are the ones this endpoint always said.
require_once dirname(__DIR__) . '/setup/_includes/setup_ui.php';

//check variables
	// A direct link or simple landing page needs its campaign. This check
	// read `!empty($_POST['tracker_type'])`, which is false for '0', so it
	// never ran and a link to no campaign was stored; it runs now.
	if ((string) ($_POST['tracker_type'] ?? '') === '0') {

		if(empty($_POST['aff_network_id'])) { $error['aff_network_id'] = 'You have not selected an affiliate network.'; }
		if(empty($_POST['aff_campaign_id'])) { $error['aff_campaign_id'] = 'You have not selected an affiliate campaign.'; }
		if(empty($_POST['method_of_promotion'])) { $error['method_of_promotion'] = 'You have to select your method of promoting this affiliate link.'; }

		if (!empty($error)) {
			foreach ($error as $sentence) {
				echo p202_flash('bad', $sentence);
			}
			die();
		}

	} else if(!empty($_POST['tracker_type']) && $_POST['tracker_type'] == 2) {
		if(empty($_POST['tracker_rotator'])) { die(p202_flash('bad', 'You have not selected rotator.')); }
	}

	//but we'll allow them to choose the following options, can make a tracker link without but they will be notified
	if (isset($_POST['tracker_type']) && $_POST['tracker_type'] != 2) {
		if(!isset($_POST['click_cloaking'])) { $error['click_cloaking'] = 'This tracking link is not attached to any cloaking preference, are you sure you want to do this?'; }
	}


	if (!empty($_POST['ppc_network_id']) and empty($_POST['ppc_account_id'])) {
		die(p202_flash('bad', 'You have a traffic source selected, but no account for it. To track a traffic source, choose one of its accounts; add one on Traffic Sources if it has none.'));
	}
	if(empty($_POST['ppc_network_id'])) { $error['ppc_network_id'] = 'This tracking link is not attached to any traffic source, are you sure you want to do this?'; }
	if(empty($_POST['ppc_account_id'])) { $error['ppc_account_id'] = 'This tracking link is not attached to any traffic source account, are you sure you want to do this?'; }
	if((!isset($_POST['cpc_dollars']) || !is_numeric($_POST['cpc_dollars'])) or (!isset($_POST['cpc_cents']) || !is_numeric($_POST['cpc_cents']))) { $error['cpc'] = 'This tracking link does not have its CPC set, are you sure you want to do this?'; }

// The form offers these three, as the API takes; none sent is its default, the campaign's.
if (!in_array($_POST['click_cloaking'] ?? '-1', ['-1', '0', '1'], true)) {
    die(p202_flash('bad', 'Choose the cloaking for this link: as the campaign sets it, off, or on.'));
}

	//if they do a landing page, make sure they have one
	if (!empty($_POST['method_of_promotion']) && $_POST['method_of_promotion'] == 'landingpage') {
		if (empty($_POST['landing_page_id'])) {
			die(p202_flash('bad', 'You have not selected a landing page to use.'));
		}
	}

	// Every id this link stores, or reads a name or a setting from, must be
	// this account's. The lookups below and the INSERT took them as posted,
	// so another account's campaign, source, account, ad or redirector could
	// be attached to a tracker here and its names read back through this
	// account's Slack notices (#164, #173). Checked before anything is
	// written or deleted, as the sibling code endpoints check theirs.
	$owned = [
		'aff_network_id' => ['202_aff_networks', 'aff_network_id', 'aff_network_deleted', 'That campaign category'],
		'aff_campaign_id' => ['202_aff_campaigns', 'aff_campaign_id', 'aff_campaign_deleted', 'That campaign'],
		'landing_page_id' => ['202_landing_pages', 'landing_page_id', 'landing_page_deleted', 'That landing page'],
		'text_ad_id' => ['202_text_ads', 'text_ad_id', 'text_ad_deleted', 'That text ad'],
		'ppc_network_id' => ['202_ppc_networks', 'ppc_network_id', 'ppc_network_deleted', 'That traffic source'],
		'ppc_account_id' => ['202_ppc_accounts', 'ppc_account_id', 'ppc_account_deleted', 'That traffic source account'],
		'tracker_rotator' => ['202_rotators', 'id', null, 'That redirector'],
	];
	$ownedRows = [];
	// Read from the primary; Connection throws on a failed prepare, execute
	// or fetch, so a failure is an error page, never "not yours" (#1).
	$ownedConn = new \Prosper202\Database\Connection($db);
	foreach ($owned as $field => [$table, $column, $deletedColumn, $what]) {
		$raw = $_POST[$field] ?? '';
		if (!is_string($raw)) {
			die(p202_flash('bad', $what . ' was sent more than once.'));
		}
		if ($raw === '' || $raw === '0') {
			continue;
		}
		if (preg_match('/^[1-9]\d{0,9}$/D', $raw) !== 1) {
			die(p202_flash('bad', $what . ' is not one of yours, or it was removed.'));
		}
		$ownedSql = 'SELECT * FROM `' . $table . '` WHERE `' . $column . '` = ? AND `user_id` = ?'
			. ($deletedColumn !== null ? ' AND COALESCE(`' . $deletedColumn . '`, 0) = 0' : '') . ' LIMIT 1';
		$ownedStmt = $ownedConn->prepareWrite($ownedSql);
		$ownedConn->bind($ownedStmt, 'ii', [(int) $raw, (int) $_SESSION['user_id']]);
		$ownedRow = $ownedConn->fetchOne($ownedStmt);
		if ($ownedRow === null) {
			die(p202_flash('bad', $what . ' is not one of yours, or it was removed.'));
		}
		$ownedRows[$field] = $ownedRow;
	}
	// An account is chosen under its source: one from another source would
	// be stored with the posted source's variables in its link.
	if (isset($ownedRows['ppc_account_id'], $ownedRows['ppc_network_id'])
		&& (string) $ownedRows['ppc_account_id']['ppc_network_id'] !== (string) $ownedRows['ppc_network_id']['ppc_network_id']) {
		die(p202_flash('bad', 'That traffic source account belongs to a different traffic source.'));
	}
	if (isset($ownedRows['aff_campaign_id'], $ownedRows['aff_network_id'])
		&& (string) $ownedRows['aff_campaign_id']['aff_network_id'] !== (string) $ownedRows['aff_network_id']['aff_network_id']) {
		die(p202_flash('bad', 'That campaign belongs to a different category.'));
	}

	// A publisher link (t202pubid) names a publisher this account may credit,
	// re-checked here: the posted user id is a claim. Not stored on the
	// tracker: making the link grants the publisher to the account's links
	// (202_publisher_grants, in the link's transaction below), and a click
	// credits only a publisher its link's account granted (PublisherCredit).
	$publisherParam = '';
	$linkPublisher = null;
	$rawPublisher = $_POST['publisher_id'] ?? '';
	if (!is_string($rawPublisher)) {
		die(p202_flash('bad', 'That publisher was sent more than once.'));
	}
	if ($rawPublisher !== '' && $rawPublisher !== '0') {
		$linkPublisher = preg_match('/^[1-9]\d{0,9}$/D', $rawPublisher) === 1
			? (new \Prosper202\Click\PublisherCredit($ownedConn))->grantableById((int) $_SESSION['user_id'], (int) $rawPublisher)
			: null;
		if ($linkPublisher === null) {
			die(p202_flash('bad', 'That publisher cannot be credited on your links: it needs the Publisher role, and to be switched on, in User management.'));
		}
		$publisherParam = '&' . \Prosper202\Click\PublisherCredit::PARAMETER . '=' . rawurlencode($linkPublisher['public_id']);
	}

    // The link an edit replaces, by its public id read exactly and compared as
    // a number: compared as text, `12abc` named link 12, which was deleted and
    // written again from this form. An edit of anything but one of this
    // account's links is refused; it made a new link and said the edited one
    // was updated.
    $get_tracker_result = null;
    $get_tracker_row = null;
    if (isset($_POST['edit_tracker']) && $_POST['edit_tracker']) {
        $editTrackerId = \Prosper202\Click\PublicId::parse($_POST['tracker_id'] ?? null);
        if ($editTrackerId === null) {
            die(p202_flash('bad', 'That tracking link is not one of yours, or it was removed.'));
        }
        // The tracker's names, for the Slack notices below: each only when
        // it is the tracker's own account's (CLAUDE.md #27). A tracker saved
        // before 229df10 can name another account's campaign, source or
        // redirector; that name is not this account's to announce.
        $get_tracker_sql = "SELECT
							tracker_id, 
							tracker_id_public,
							202_trackers.aff_campaign_id,
							text_ad_id,
							ppc_account_id,
							aff_network_name,
							aff_campaign_name,
							landing_page_nickname,
							202_trackers.landing_page_id,
							rotator_id,
							text_ad_name,
							ppc_network_name,
							ppc_account_name,
							click_cloaking,
							click_cpc,
							click_cpa,
							name 
							FROM 202_trackers
							LEFT JOIN 202_aff_campaigns USING (aff_campaign_id, user_id)
							LEFT JOIN 202_aff_networks USING (aff_network_id, user_id)
							LEFT JOIN 202_text_ads USING (text_ad_id, user_id)
							LEFT JOIN 202_ppc_accounts USING (ppc_account_id, user_id)
							LEFT JOIN 202_ppc_networks USING (ppc_network_id, user_id)
							LEFT JOIN 202_landing_pages ON (202_trackers.landing_page_id = 202_landing_pages.landing_page_id AND 202_landing_pages.user_id = 202_trackers.user_id) 
							LEFT JOIN 202_rotators ON (202_trackers.rotator_id = 202_rotators.id AND 202_rotators.user_id = 202_trackers.user_id)
							WHERE 202_trackers.tracker_id_public = " . $editTrackerId . " AND 202_trackers.user_id = '".$mysql['user_id']."'";

        $get_tracker_result = $db->query($get_tracker_sql);
        if (!$get_tracker_result) {
            record_mysql_error($get_tracker_sql);
        }
        $get_tracker_row = $get_tracker_result->fetch_assoc();
        if ($get_tracker_row === false) {
            record_mysql_error($get_tracker_sql);
        }
        if ($get_tracker_row === null) {
            die(p202_flash('bad', 'That tracking link is not one of yours, or it was removed.'));
        }
    }

//echo the warnings: the link is still made
	foreach (['text_ad_id', 'ppc_network_id', 'ppc_account_id', 'cpc', 'click_cloaking', 'cloaking_url'] as $warning) {
		if (isset($error[$warning])) {
			echo p202_flash('warn', $error[$warning]);
		}
	}

//show tracking code

	$input_landing_page_id = $db->real_escape_string((string)($_POST['landing_page_id'] ?? '0'));
	$landing_page_sql = "SELECT * FROM `202_landing_pages` WHERE `landing_page_id`='".$input_landing_page_id."' AND `user_id`='".$mysql['user_id']."'";
	$landing_page_result = $db->query($landing_page_sql) or record_mysql_error($landing_page_sql);
	$landing_page_row = $landing_page_result->fetch_assoc();
	
	if (isset($_POST['cost_type']) && $_POST['cost_type'] == 'cpc') {
		$click_cpc = ($_POST['cpc_dollars'] ?? '0') . '.' . ($_POST['cpc_cents'] ?? '00');
		$mysql['click_cpc'] = $db->real_escape_string($click_cpc);
		$cost_sql = "`click_cpc`='".$mysql['click_cpc']."',";
	} else if (isset($_POST['cost_type']) && $_POST['cost_type'] == 'cpa') {
		$click_cpa = ($_POST['cpa_dollars'] ?? '0') . '.' . ($_POST['cpa_cents'] ?? '00');
		$mysql['click_cpa'] = $db->real_escape_string($click_cpa);
		$cost_sql = "`click_cpa`='".$mysql['click_cpa']."',";
	}

	$mysql['user_id'] = $db->real_escape_string((string)$_SESSION['user_id']);
	$mysql['aff_campaign_id'] = $db->real_escape_string((string)($_POST['aff_campaign_id'] ?? '0'));
	$mysql['text_ad_id'] = $db->real_escape_string((string)($_POST['text_ad_id'] ?? '0'));
	$mysql['ppc_network_id'] = $db->real_escape_string((string)($_POST['ppc_network_id'] ?? '0')); 
	$mysql['ppc_account_id'] = $db->real_escape_string((string)($_POST['ppc_account_id'] ?? '0')); 
	$mysql['click_cloaking'] = $db->real_escape_string((string)($_POST['click_cloaking'] ?? '-1')); 
	$mysql['landing_page_id'] = $db->real_escape_string((string)($landing_page_row['landing_page_id'] ?? '0'));
	$mysql['rotator_id'] = $db->real_escape_string((string)($_POST['tracker_rotator'] ?? '0'));
	$mysql['tracker_time'] = time();

    // The traffic source's variables, for the link: read before anything is
    // written, so a failed read leaves no link saved that the answer cannot show.
    $get_variables = "SELECT * FROM 202_ppc_network_variables"
        . " WHERE ppc_network_id = '".$mysql['ppc_network_id']."' AND deleted = 0";
    $get_variables_result = $db->query($get_variables);
    if ($get_variables_result === false) {
        record_mysql_error($get_variables);
    }
    // And the link's base, the one GET /trackers/{id}/url builds the same
    // link on: https unless the tracking domain is saved with http://, or
    // saved without a scheme and this request came over plain HTTP.
    $storedDomain = p202StoredTrackingDomain();
    $linkBase = p202TrackingBaseForResponse($storedDomain);

    // An edit updates the tracker in place, so its tracker_id (the id the API
    // and CLI hold) survives; a new link is inserted and given its public id.
    //
    // A failed statement inside goes to record_mysql_error($db, ...), which rolls
    // the transaction back and exits (it is `never`); a failed begin or commit is
    // Connection's QueryException, caught below, after its rollback.

    // Set only for a cost type.
    $cost_sql ??= '';
    try {
        $trackerConn = new \Prosper202\Database\Connection($db);
        [$tracker_row, $tracker_id_public] = $trackerConn->transaction(static function () use (
            $db,
            $mysql,
            $cost_sql,
            $get_tracker_result,
            $get_tracker_row,
            $linkPublisher,
            $trackerConn
        ): array {
            // Written with the link, after it: a link refused below grants nothing.
            $grant = static function () use ($linkPublisher, $trackerConn): void {
                if ($linkPublisher !== null) {
                    (new \Prosper202\Click\PublisherCredit($trackerConn))
                        ->grant((int) $_SESSION['user_id'], $linkPublisher['user_id'], time());
                }
            };
            if (isset($get_tracker_result) && $get_tracker_result->num_rows > 0) {
                $edit_tracker_id = $db->real_escape_string((string)$get_tracker_row['tracker_id']);
                // Lock the row first: a link removed since it was read is refused, not recreated.
                $lock_sql = "SELECT `tracker_id` FROM `202_trackers`
                            WHERE `tracker_id`='".$edit_tracker_id."' AND `user_id`='".$mysql['user_id']."'
                            FOR UPDATE";
                $locked = $db->query($lock_sql);
                if (!$locked) {
                    record_mysql_error($db, $lock_sql);
                }
                if ($locked->num_rows !== 1) {
                    die(p202_flash('bad', 'That tracking link is not one of yours, or it was removed.'));
                }
                // Every column the form owns, the unsent cost type cleared as an insert left it.
                $edit_sql = "UPDATE `202_trackers`
                            SET			`aff_campaign_id`='".$mysql['aff_campaign_id']."',
                                        `text_ad_id`='".$mysql['text_ad_id']."',
                                        `ppc_account_id`='".$mysql['ppc_account_id']."',
                                        `click_cpc`=" . (isset($mysql['click_cpc']) ? "'".$mysql['click_cpc']."'" : 'NULL') . ",
                                        `click_cpa`=" . (isset($mysql['click_cpa']) ? "'".$mysql['click_cpa']."'" : 'NULL') . ",
                                        `landing_page_id`='".$mysql['landing_page_id']."',
                                        `rotator_id`='".$mysql['rotator_id']."',
                                        `click_cloaking`='".$mysql['click_cloaking']."',
                                        `tracker_time`='".$mysql['tracker_time']."'
                            WHERE		`tracker_id`='".$edit_tracker_id."' AND `user_id`='".$mysql['user_id']."'";
                if (!$db->query($edit_sql)) {
                    record_mysql_error($db, $edit_sql);
                }
                $grant();

                return [['tracker_id' => $get_tracker_row['tracker_id']], (string) $get_tracker_row['tracker_id_public']];
            }

            // Before the insert and the check below: two links made at once
            // otherwise both find one id free (PublicIdLock, SCHEMA-23).
            \Prosper202\Setup\PublicIdLock::take($trackerConn, \Prosper202\Setup\PublicIdLock::TRACKER);

            $tracker_sql = "INSERT INTO `202_trackers`
                            SET			`user_id`='".$mysql['user_id']."',
                                        `aff_campaign_id`='".$mysql['aff_campaign_id']."',
                                        `tracker_id_public`='0',
                                        `text_ad_id`='".$mysql['text_ad_id']."',
                                        `ppc_account_id`='".$mysql['ppc_account_id']."',
                                        ".$cost_sql."
                                        `landing_page_id`='".$mysql['landing_page_id']."',
                                        `rotator_id`='".$mysql['rotator_id']."',
                                        `click_cloaking`='".$mysql['click_cloaking']."',
                                        `tracker_time`='".$mysql['tracker_time']."'";
            $tracker_result = $db->query($tracker_sql);
            if (!$tracker_result) {
                record_mysql_error($db, $tracker_sql);
                die('Error creating tracker');
            }

            $tracker_row['tracker_id'] = $db->insert_id;
            $mysql['tracker_id'] = $db->real_escape_string((string)$tracker_row['tracker_id']);

            // A digit, the tracker's id, a digit, as every Get Links link has
            // been -- drawn until no tracker in any account holds it: the click
            // endpoints find a tracker by this id alone (TrackerPublicId).
            try {
                $tracker_id_public = \Prosper202\Setup\TrackerPublicId::forPage(
                    $db,
                    (int) $tracker_row['tracker_id']
                );
            } catch (\RuntimeException $e) {
                record_mysql_error($db, 'choosing a free tracker public id', $e->getMessage());
            }
            $mysql['tracker_id_public'] = $db->real_escape_string((string)$tracker_id_public);

            $tracker_id_public = $mysql['tracker_id_public'];

            $tracker_sql = "UPDATE 		`202_trackers`
                            SET			`tracker_id_public`='".$mysql['tracker_id_public']."'
                            WHERE		`tracker_id`='".$mysql['tracker_id']."'"
                            . " AND `user_id`='" . $mysql['user_id'] . "'";
            $tracker_result = $db->query($tracker_sql);
            if (!$tracker_result) {
                record_mysql_error($db, $tracker_sql);
                die('Error setting tracker ID');
            }
            $grant();

            return [$tracker_row, $tracker_id_public];
        });
    } catch (\Prosper202\Database\Exceptions\QueryException $e) {
        record_mysql_error($db, 'the transaction for tracker creation', $e->getMessage());
    }

	// Milestone event on create only (edits delete + re-insert; must not emit).
	// Analytics tier → self-gates on consent; failures log + swallow.
	if (empty($_POST['edit_tracker'])) {
		require_once dirname(__DIR__, 2) . '/202-config/Messaging/Analytics.class.php';
		Analytics::event('tracker_created', ['via' => 'ui'], 'analytics');
	}

	$parsed_url = [];
	if (!empty($landing_page_row['landing_page_url'])) {
		$parsed_url = parse_url((string) $landing_page_row['landing_page_url']);
	}

	//setup array of all internally recognized url variables
	$t202variables = [
	    "c1",
	    "c2",
	    "c3",
	    "c4",
	    "utm_source",
	    "utm_medium",
	    "utm_campaign",
	    "utm_term",
	    "utm_content",
	    "t202ref",
	    "t202b",
	    "t202kw"
	];
	
	$tracking_variable_string = '&';
	
	// Initialize html array
	$html = [];
	
	//loop over all our internal vars to see if user has set up a custom var in step 1
	if ($get_variables_result->num_rows > 0) {
	    while ($get_variables_row = $get_variables_result->fetch_assoc()) {

	        $key=array_search($get_variables_row['parameter'], $t202variables); // look for the current paramaeter in the list of internal url variables

	        if($key===FALSE){ //if not found the output 
	             $tracking_variable_string .= $get_variables_row['parameter'].'=' . $get_variables_row['placeholder'] . '&';
	        }
	        else{ //if found save into our html array for later
	            $html[$t202variables[$key]]=$get_variables_row['placeholder'];
	        }
	       unset($key); //unset just in case old values get stuck
	        
	    }
	}

	//loop over all our internal variables again
    foreach ($t202variables as $key) {

        if (isset($_POST[$key]) && trim((string) $_POST[$key]) != '') { //if there is a non empty value posted, then overwrite current value in html array with it 
            $html[$key] = $db->real_escape_string(trim((string) $_POST[$key]));
        }
        if (isset($html[$key]) || $key=='t202kw')
            $tracking_variable_string .= $key . '=' . ($html[$key] ?? '') . '&'; //now write out the values/ but only if they are not empty with the exception of t202kw with we will write out no matter what
    }
    
    //remove & from end of the variable
    $tracking_variable_string=rtrim($tracking_variable_string,'&');


    // A row a Slack notice of an edit names, read after the edit committed:
    // null when there is none, false when the read failed. The edit has
    // landed, and Get Links shows the error page as a failed request, so a
    // failure is logged, that notice is not sent, and the answer says so
    // above the link (CLAUDE.md #13).
    $noticeRow = static function (string $sql) use ($db): array|false|null {
        static $told = false;
        $result = $db->query($sql);
        if ($result === false) {
            p202LogFailedQuery($db, $sql, debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0] ?? []);
            if (!$told) {
                $told = true;
                echo p202_flash('warn', 'Slack was not told about every change to this link:'
                    . ' a name for its message could not be read. The server log has the error.');
            }
            return false;
        }

        return p202FetchRow($result, $sql);
    };

	if ($slack) {
		$editTracker = !empty($_POST['edit_tracker']);

		$tracker_type = 'Unknown';
		switch ($_POST['tracker_type'] ?? '') {
			case '0':
				if (($_POST['method_of_promotion'] ?? '') == 'directlink') {
						$tracker_type = 'Direct Link';
				} else if (($_POST['method_of_promotion'] ?? '') == 'landingpage') {
						$tracker_type = 'Simple Landing Page';
				}
				break;

			case '1':
				$tracker_type = 'Advanced Landing Page';
				break;

			case '2':
				$tracker_type = 'Smart Rotator';
				break;
		}

		if (!$editTracker) {

			$slack->push('tracking_link_created', ['type' => $tracker_type, 'id' => $tracker_row['tracker_id'], 'user' => $user_row['username']]);

		} else if($editTracker && !empty($_POST['tracker_id']) && $get_tracker_result->num_rows > 0) {

			if ($_POST['tracker_type'] == '0') {
				if ($_POST['aff_campaign_id'] != $get_tracker_row['aff_campaign_id']) {
					
					$mysql['aff_campaign_id'] = $db->real_escape_string((string)$_POST['aff_campaign_id']);
					$sql = "SELECT aff_network_name, aff_campaign_name FROM 202_aff_campaigns LEFT JOIN 202_aff_networks USING (aff_network_id, user_id) WHERE aff_campaign_id = '".$mysql['aff_campaign_id']."' AND user_id = '".$mysql['user_id']."'";
                    $row = $noticeRow($sql);

                    if ($row !== false) {
                        $slack->push('tracking_link_category_changed', ['type' => $tracker_type, 'id' => $tracker_row['tracker_id'], 'old_category' => $get_tracker_row['aff_network_name'], 'new_category' => $row['aff_network_name'], 'user' => $user_row['username']]);
                        $slack->push('tracking_link_campaign_changed', ['type' => $tracker_type, 'id' => $tracker_row['tracker_id'], 'old_campaign' => $get_tracker_row['aff_campaign_name'], 'new_campaign' => $row['aff_campaign_name'], 'user' => $user_row['username']]);
                    }
				}

				if ($_POST['method_of_promotion'] == 'directlink') {
					if ($get_tracker_row['landing_page_id']) {
						$slack->push('tracking_link_method_of_promotion_changed', ['type' => $tracker_type, 'id' => $tracker_row['tracker_id'], 'old_method' => 'Landing Page', 'new_method' => 'Direct Link', 'user' => $user_row['username']]);
					}
				}

				if ($_POST['method_of_promotion'] == 'landingpage') {
					if ($get_tracker_row['landing_page_id'] == 0) {
						$slack->push('tracking_link_method_of_promotion_changed', ['type' => $tracker_type, 'id' => $tracker_row['tracker_id'], 'old_method' => 'Direct Link', 'new_method' => 'Landing Page', 'user' => $user_row['username']]);
					}
				}
			}

			if (($_POST['method_of_promotion'] ?? '') == 'landingpage' || $_POST['tracker_type'] == '1') {
				if (($get_tracker_row['landing_page_id']) && $_POST['landing_page_id'] != $get_tracker_row['landing_page_id']) {
					
					$mysql['landing_page_id'] = $db->real_escape_string((string)($_POST['landing_page_id'] ?? '0'));
					$sql = "SELECT landing_page_nickname FROM 202_landing_pages WHERE landing_page_id = '".$mysql['landing_page_id']."' AND user_id = '".$mysql['user_id']."'";
                    $row = $noticeRow($sql);

                    if ($row !== false) {
                        $slack->push('tracking_link_landing_page_changed', ['type' => $tracker_type, 'id' => $tracker_row['tracker_id'], 'old_lp' => $get_tracker_row['landing_page_nickname'], 'new_lp' => $row['landing_page_nickname'], 'user' => $user_row['username']]);
                    }
				}
			}

			if (isset($_POST['tracker_type']) && ($_POST['tracker_type'] == '0' || $_POST['tracker_type'] == '1')) {

				if (!empty($_POST['text_ad_id']) && $get_tracker_row['text_ad_id']) {
					$mysql['text_ad_id'] = $db->real_escape_string((string)($_POST['text_ad_id'] ?? '0'));
					$sql = "SELECT text_ad_name FROM 202_text_ads WHERE text_ad_id = '".$mysql['text_ad_id']."' AND user_id = '".$mysql['user_id']."'";
                    $row = $noticeRow($sql);

					if (is_array($row)) {
						$slack->push('tracking_link_text_ad_changed', ['type' => $tracker_type, 'id' => $tracker_row['tracker_id'], 'old_ad' => $get_tracker_row['text_ad_name'], 'new_ad' => $row['text_ad_name'], 'user' => $user_row['username']]);
					}
				}

				if (!empty($_POST['text_ad_id']) && !$get_tracker_row['text_ad_id']) {
					$mysql['text_ad_id'] = $db->real_escape_string((string)($_POST['text_ad_id'] ?? '0'));
					$sql = "SELECT text_ad_name FROM 202_text_ads WHERE text_ad_id = '".$mysql['text_ad_id']."' AND user_id = '".$mysql['user_id']."'";
                    $row = $noticeRow($sql);

					if (is_array($row)) {
						$slack->push('tracking_link_text_ad_added', ['type' => $tracker_type, 'id' => $tracker_row['tracker_id'], 'ad' => $row['text_ad_name'], 'user' => $user_row['username']]);
					}
				}

				if (!$_POST['text_ad_id'] && $get_tracker_row['text_ad_id']) {
					
					$slack->push('tracking_link_text_ad_removed', ['type' => $tracker_type, 'id' => $tracker_row['tracker_id'], 'ad' => $get_tracker_row['text_ad_name'], 'user' => $user_row['username']]);

				}

				if ($_POST['click_cloaking'] != $get_tracker_row['click_cloaking']) {
					if ($get_tracker_row['click_cloaking'] == '-1') {
						$from_type = 'Campaign Default On/Off';
					} else if ($get_tracker_row['click_cloaking'] == '0') {
						$from_type = 'Off - Overide Campaign Default';
					} else {
						$from_type = 'On - Overide Campaign Default';
					}

					if ($_POST['click_cloaking'] == '-1') {
						$to_type = 'Campaign Default On/Off';
					} else if ($_POST['click_cloaking'] == '0') {
						$to_type = 'Off - Overide Campaign Default';
					} else {
						$to_type = 'On - Overide Campaign Default';
					}

					$slack->push('tracking_link_cloaking_changed', ['type' => $tracker_type, 'id' => $tracker_row['tracker_id'], 'old_type' => $from_type, 'new_type' => $to_type, 'user' => $user_row['username']]);
				}
			}

			if ($_POST['ppc_account_id'] != $get_tracker_row['ppc_account_id']) {
				$mysql['ppc_account_id'] = $db->real_escape_string((string)$_POST['ppc_account_id']);
				$sql = "SELECT ppc_account_name, ppc_network_name FROM 202_ppc_accounts LEFT JOIN 202_ppc_networks USING (ppc_network_id, user_id) WHERE ppc_account_id = '".$mysql['ppc_account_id']."' AND user_id = '".$mysql['user_id']."'";
                $row = $noticeRow($sql);

                if ($row !== false) {
                    $slack->push('tracking_link_pcc_network_changed', ['type' => $tracker_type, 'id' => $tracker_row['tracker_id'], 'old_source' => $get_tracker_row['ppc_network_name'], 'new_source' => $row['ppc_network_name'], 'user' => $user_row['username']]);
                    $slack->push('tracking_link_ppc_account_changed', ['type' => $tracker_type, 'id' => $tracker_row['tracker_id'], 'old_account' => $get_tracker_row['ppc_account_name'], 'new_account' => $row['ppc_account_name'], 'user' => $user_row['username']]);
                }
			}

			if (isset($_POST['cost_type']) && $_POST['cost_type'] == 'cpc') {
				if ($get_tracker_row['click_cpc'] == null) {
					$slack->push('tracking_link_cost_type_changed', ['type' => $tracker_type, 'id' => $tracker_row['tracker_id'], 'old_type' => 'CPA', 'new_type' => 'CPC', 'user' => $user_row['username']]);
				} else {
					if ($click_cpc != $get_tracker_row['click_cpc']) {
						$slack->push('tracking_link_cost_value_changed', ['type' => $tracker_type, 'id' => $tracker_row['tracker_id'], 'old_value' => $get_tracker_row['click_cpc'], 'new_value' => $click_cpc, 'user' => $user_row['username']]);
					}
				}

			} else if ($_POST['cost_type'] == 'cpa') {
				if ($get_tracker_row['click_cpa'] == null) {
					$slack->push('tracking_link_cost_type_changed', ['type' => $tracker_type, 'id' => $tracker_row['tracker_id'], 'old_type' => 'CPC', 'new_type' => 'CPA', 'user' => $user_row['username']]);
				} else if ($click_cpa != $get_tracker_row['click_cpa']) {
					$slack->push('tracking_link_cost_value_changed', ['type' => $tracker_type, 'id' => $tracker_row['tracker_id'], 'old_value' => $get_tracker_row['click_cpa'], 'new_value' => $click_cpa, 'user' => $user_row['username']]);
				}
			}

			if ($_POST['tracker_type'] == '2') {
				if ($_POST['tracker_rotator'] != $get_tracker_row['rotator_id']) {
					$mysql['rotator_id'] = $db->real_escape_string((string)$_POST['tracker_rotator']);
					$sql = "SELECT name FROM 202_rotators WHERE id = '".$mysql['rotator_id']."' AND user_id = '".$mysql['user_id']."'";
                    $row = $noticeRow($sql);

                    if ($row !== false) {
                        $slack->push('tracking_link_rotator_changed', ['type' => $tracker_type, 'id' => $tracker_row['tracker_id'], 'old_rotator' => $get_tracker_row['name'], 'new_rotator' => $row['name'], 'user' => $user_row['username']]);
                    }
				}
			}
		}
	}
	

    // ── The answer ─────────────────────────────────────────────────────
    $trackingLinkParts = [];
    $onLinkBase = false;
    if (($_POST['method_of_promotion'] ?? '') == 'directlink') {
        $trackingLinkParts[] = $linkBase . 'tracking202/redirect/dl.php?t202id=' . $tracker_id_public
            . $publisherParam . $tracking_variable_string;
        $onLinkBase = true;
    }
    if (($_POST['tracker_type'] ?? '') == 2) {
        $trackingLinkParts[] = $linkBase . 'tracking202/redirect/rtr.php?t202id=' . $tracker_id_public
            . $publisherParam . $tracking_variable_string;
        $onLinkBase = true;
    }
    if ((($_POST['method_of_promotion'] ?? '') == 'landingpage') or (($_POST['tracker_type'] ?? '') == 1)) {
        $destination_url = ($parsed_url['scheme'] ?? 'http') . '://' .
                           ($parsed_url['host'] ?? '') .
                           (!empty($parsed_url['port']) ? ':' . $parsed_url['port'] : '') .
                           ($parsed_url['path'] ?? '') . '?';
        if (!empty($parsed_url['query'])) {
            $destination_url .= $parsed_url['query'] . '&';
        }
        // The variables go before the page's #fragment: after it, a browser
        // never sends them, and the click arrives with no keyword or c1-c4.
        // GET /trackers/{id}/url builds the same link.
        $destination_url .= 't202id=' . $tracker_id_public . $publisherParam . $tracking_variable_string;
        if (!empty($parsed_url['fragment'])) {
            $destination_url .= '#' . $parsed_url['fragment'];
        }
        $trackingLinkParts[] = $destination_url;
        $googleAdsLinks = [
            \Prosper202\Click\GoogleAdsParallelTracking::finalUrl(
                (string) ($landing_page_row['landing_page_url'] ?? '')
            ),
            \Prosper202\Click\GoogleAdsParallelTracking::trackingTemplate(
                $linkBase,
                (string) $tracker_id_public,
                $publisherParam,
                $tracking_variable_string
            ),
        ];
    }

    // A tracker on the ChatGPT Ads source (by the platform Add ChatGPT Ads
    // stored, never its name): the two values Ads Manager takes, first. The
    // account decides, as GET /trackers/{id}/url decides it.
    // The link is saved by now: a failed read says so above the link rather
    // than answering the request as failed (CLAUDE.md #13).
    $chatGptLinks = null;
    $onChatGpt = false;
    if (isset($ownedRows['ppc_account_id'])) {
        try {
            $onChatGpt = (new \Prosper202\Setup\ChatGptAdsSource($ownedConn))
                ->isAccountOnSource((int) $_SESSION['user_id'], (int) $ownedRows['ppc_account_id']['ppc_account_id']);
        } catch (\Throwable $e) {
            error_log('generate_tracking_link.php: traffic source platform read failed: ' . $e->getMessage());
            echo p202_flash('warn', 'Your link is saved, but whether its traffic source is ChatGPT Ads could not be read just now,'
                . ' so its ChatGPT Ads tracking template is not shown. Get the link again to see it.');
        }
    }
    if ($onChatGpt) {
        $onLandingPage = (($_POST['method_of_promotion'] ?? '') == 'landingpage') || (($_POST['tracker_type'] ?? '') == 1);
        $chatGptLinks = \Prosper202\Setup\ChatGptAdsSource::links(
            $linkBase,
            (string) $tracker_id_public,
            $publisherParam,
            $tracking_variable_string,
            $onLandingPage ? (string) ($landing_page_row['landing_page_url'] ?? '') : '',
            ($_POST['tracker_type'] ?? '') == 2
        );
    }

    if (isset($_POST['edit_tracker']) && $_POST['edit_tracker'] && isset($_POST['tracker_id']) && $_POST['tracker_id']) {
        echo p202_flash('ok', 'Tracker updated. Your tracking link stays the same.');
    }
    if ($chatGptLinks !== null) {
        echo '<h3 class="h6">ChatGPT Ads</h3>';
        echo '<p class="form-text">In Ads Manager, put the destination URL in the ad and the tracking template in its'
            . ' tracking settings. ChatGPT fills in the campaign and the ad, and adds its click id (oppref) to the URL itself.'
            . ($chatGptLinks['destination'] === 'landing_page'
                ? ' The visitor goes straight to your page, whose landing page code records the click.'
                : ' The visitor goes through your tracking link to the offer.')
            . '</p>';
        if (strlen($chatGptLinks['tracking_template']) > \Prosper202\Setup\ChatGptAdsSource::TEMPLATE_MAX_LENGTH) {
            echo p202_flash('warn', 'This tracking template is longer than the ' . \Prosper202\Setup\ChatGptAdsSource::TEMPLATE_MAX_LENGTH
                . ' characters Ads Manager takes. Remove some of this traffic source\'s custom variables.');
        }
        echo p202_setup_code_box($chatGptLinks['destination_url'], ['label' => 'Destination URL']);
        echo p202_setup_code_box($chatGptLinks['tracking_template'], ['label' => 'Tracking template', 'long' => true]);
        $onLinkBase = $onLinkBase || $chatGptLinks['destination'] === 'tracking_link';
        echo '<details class="p202-disclosure" data-p202-remember="setup-get-links-chatgpt-full">';
        echo '<summary>Advanced <span class="p202-disclosure__hint">the link with every variable, for anywhere but Ads Manager</span></summary>';
        echo '<div class="p202-disclosure__body">';
    }
    foreach ($trackingLinkParts as $trackingLink) {
        echo p202_setup_code_box($trackingLink, ['label' => $chatGptLinks !== null ? 'Tracking link' : 'Destination URL']);
    }
    if ($chatGptLinks !== null) {
        echo '</div></details>';
    }
    if (isset($googleAdsLinks) && $chatGptLinks === null) {
        // Paid 1.9.56's clean destination URL and parallel tracking URL.
        echo '<h3 class="h6 mt-3">Google Ads (parallel tracking)</h3>';
        echo '<p class="form-text">Optional, instead of the destination URL above: put the final URL in the ad'
            . ' and the tracking template in its tracking settings. Google records the click through the'
            . ' template while the visitor goes straight to your page. Auto-tagging must be on: the page finds'
            . ' the click by its Google click id.</p>';
        echo p202_setup_code_box($googleAdsLinks[0], ['label' => 'Final URL']);
        echo p202_setup_code_box($googleAdsLinks[1], ['label' => 'Tracking template']);
        $onLinkBase = true;
    }
    if ($onLinkBase) {
        echo p202_setup_link_scheme_note(
            $linkBase,
            \Prosper202\Click\TrackingBaseUrl::storedSchemeForResponse($storedDomain),
            get_absolute_url() . '202-account/account.php#profile',
            'This link uses'
        );
    }
	if ($chatGptLinks !== null) {
		exit;
	}
	?>
<p class="form-text">Use this as the destination URL in your campaign at the traffic source. It carries everything set above, so when you change the cost, the account or the ad, get a new link. To track keywords, put your traffic source's keyword token right after <code>t202kw=</code>. Test the link yourself before you run traffic to it.</p>
<details class="p202-disclosure" data-p202-remember="setup-get-links-keywords">
	<summary>Keyword tokens <span class="p202-disclosure__hint">examples for the big ad networks</span></summary>
	<div class="p202-disclosure__body">
		<ul class="mb-2">
			<li>Microsoft Advertising (Bing): <code>&amp;t202kw={QueryString}</code></li>
			<li>Google Ads: <code>&amp;t202kw={keyword}</code></li>
		</ul>
		<p class="mb-0">When you change a bid, get a new link: an old link keeps reporting the cost it was made with. In most cases each text ad should have its own link.</p>
	</div>
</details>
