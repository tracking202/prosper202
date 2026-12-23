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

$slack = false;
$mysql['user_id'] = $db->real_escape_string((string)$_SESSION['user_own_id']);
$mysql['user_own_id'] = $db->real_escape_string((string)$_SESSION['user_own_id']);
$user_sql = "SELECT 2u.user_name as username FROM 202_users AS 2u WHERE 2u.user_id = '".$mysql['user_own_id']."'";
$user_results = $db->query($user_sql);
if ($user_results === false) {
    record_mysql_error($user_sql);
}
$user_row = p202FetchRow($user_results, $user_sql);

$slack = Slack::forAccount($db, (int) ($_SESSION['user_id'] ?? 0)) ?? false;

if (!empty($_POST['edit_rotator'])) {
	$editing = true;
}

if (!empty($_GET['rules_added'])) {
	$add_success = true;
}

if ($_SERVER['REQUEST_METHOD'] == "POST") {

	// Require a valid session token for this state-changing request.
	if (!AUTH::check_csrf_token()) {
		$error['token'] = '<div class="error">Invalid or expired form token. Please reload the page and try again.</div>';
	}

	$rotator_name = trim((string) $_POST['rotator_name']);
	if (empty($rotator_name)) {
		$error['rotator_name'] = '<div class="error">Type in the name of your rotator!</div>';
	}

	if (!$error) {
		$mysql['rotator_name'] = $db->real_escape_string($_POST['rotator_name']);
		$mysql['user_id'] = $db->real_escape_string((string)$_SESSION['user_id']);

		if ($editing == true) {
            // Renamed only when it is the account's own. The UPDATE named the
            // account, so another account's redirector, or one removed, was
            // left as it was while the page said it had been renamed.
            $rawRenameId = $_POST['rotator_id'] ?? '';
            $renameId = is_string($rawRenameId) && preg_match('/\A[1-9][0-9]{0,9}\z/', $rawRenameId) === 1
                ? (int) $rawRenameId : 0;
            $renameName = (string) $_POST['rotator_name'];
            $renameUserId = (int) $_SESSION['user_id'];
            $renamed = false;
            try {
                $rotatorConn = new \Prosper202\Database\Connection($db);
                $renamed = $rotatorConn->transaction(
                    static function () use ($rotatorConn, $renameId, $renameName, $renameUserId): bool {
                        $owned = $rotatorConn->prepareWrite('SELECT id FROM 202_rotators WHERE id = ? AND user_id = ? FOR UPDATE');
                        $rotatorConn->bind($owned, 'ii', [$renameId, $renameUserId]);
                        if ($rotatorConn->fetchOne($owned) === null) {
                            return false;
                        }
                        $rename = $rotatorConn->prepareWrite('UPDATE 202_rotators SET name = ?'
                            . ' WHERE id = ? AND user_id = ?');
                        $rotatorConn->bind($rename, 'sii', [$renameName, $renameId, $renameUserId]);
                        $rotatorConn->executeUpdate($rename);

                        return true;
                    }
                );
            } catch (\Prosper202\Database\Exceptions\QueryException | \mysqli_sql_exception $e) {
                record_mysql_error($db, 'UPDATE 202_rotators (redirector ' . $renameId . ')', $e->getMessage());
            }
            if (!$renamed) {
                $error['rotator_id'] = 'That redirector was not found on this account. Nothing was saved.';
            }
		} else {
			$sql = "INSERT INTO 202_rotators SET name='" . $mysql['rotator_name'] . "', user_id='" . $mysql['user_id'] . "'";
            if ($db->query($sql) === false) {
                record_mysql_error($sql);
            }
			$rotator_id = $db->insert_id;

			// public_id is derived from insert_id, so only generate it for the INSERT path
			$sql = "UPDATE 202_rotators SET public_id='" . random_int(1, 9) . $rotator_id . random_int(1, 9) . "' WHERE id='" . $rotator_id . "' AND user_id='" . $mysql['user_id'] . "'";
            if ($db->query($sql) === false) {
                record_mysql_error($sql);
            }
		}

        if (!$error) {
            $add_success = true;
            if ($slack) {
                $slack->push('rotator_created', ['name' => $_POST['rotator_name'], 'user' => $user_row['username']]);
            }
        }
	}
}

if (isset($_GET['delete_rotator_id'])) {

	// Require a valid session token for this state-changing request.
	if (!AUTH::csrf_token_matches($_GET['token'] ?? null)) {
		header('location: ' . get_absolute_url() . 'tracking202/setup/rotator.php');
		die();
	}

	if ($userObj->hasPermission("remove_rotator")) {
        // The redirector, its rules, their criteria and redirects go
        // together, and only when the redirector is the account's, as
        // DELETE /api/v3/rotators/{id} does. The rules and criteria were
        // deleted by the redirector's id alone after its own delete, which
        // names the account, had matched nothing: another account's
        // redirector kept its row and lost its rules. Each delete's failure
        // was a page that said nothing.
        $rawRotatorId = $_GET['delete_rotator_id'];
        $deleteRotatorId = is_string($rawRotatorId) && preg_match('/\A[1-9][0-9]{0,9}\z/', $rawRotatorId) === 1
            ? (int) $rawRotatorId : 0;
        $deleteUserId = (int) $_SESSION['user_id'];
        try {
            $rotatorConn = new \Prosper202\Database\Connection($db);
            $delete_success = $rotatorConn->transaction(
                static function () use ($rotatorConn, $deleteRotatorId, $deleteUserId): bool {
                    $owned = $rotatorConn->prepareWrite('SELECT id FROM 202_rotators WHERE id = ? AND user_id = ? FOR UPDATE');
                    $rotatorConn->bind($owned, 'ii', [$deleteRotatorId, $deleteUserId]);
                    if ($rotatorConn->fetchOne($owned) === null) {
                        return false;
                    }
                    foreach ([
                        ['DELETE FROM 202_rotator_rules_criteria WHERE rotator_id = ?', [$deleteRotatorId]],
                        ['DELETE FROM 202_rotator_rules_redirects WHERE rule_id IN (SELECT id FROM 202_rotator_rules WHERE rotator_id = ?)', [$deleteRotatorId]],
                        ['DELETE FROM 202_rotator_rules WHERE rotator_id = ?', [$deleteRotatorId]],
                        ['DELETE FROM 202_rotators WHERE id = ? AND user_id = ?', [$deleteRotatorId, $deleteUserId]],
                    ] as [$deleteSql, $deleteParams]) {
                        $stmt = $rotatorConn->prepareWrite($deleteSql);
                        $rotatorConn->bind($stmt, str_repeat('i', count($deleteParams)), $deleteParams);
                        $rotatorConn->executeUpdate($stmt);
                    }

                    return true;
                }
            );
        } catch (\Prosper202\Database\Exceptions\QueryException | \mysqli_sql_exception $e) {
            record_mysql_error($db, 'DELETE FROM 202_rotators (redirector ' . $deleteRotatorId . ')', $e->getMessage());
        }
        if (!$delete_success) {
            $error['delete_rotator'] = 'That redirector was not found on this account. Nothing was removed.';
        } elseif ($slack) {
            $slack->push('rotator_deleted', ['name' => $_GET['delete_rotator_name'], 'user' => $user_row['username']]);
        }
	} else {
		header('location: ' . get_absolute_url() . 'tracking202/setup/rotator.php');
	}
}


// Post-redirect-get: a new redirector opens straight in the rules editor,
// since rules are the next thing it needs; a removal answers with a redirect.
if ($_SERVER['REQUEST_METHOD'] == 'POST' && $add_success == true) {
	$newId = $editing ? (int) ($_POST['rotator_id'] ?? 0) : (int) ($rotator_id ?? 0);
	header('location: ' . get_absolute_url() . 'tracking202/setup/rotator.php?' . ($newId > 0 ? 'rotator_id=' . $newId . '&' : '') . ($editing ? 'saved=1' : 'added=1'));
	exit;
}
if ($delete_success == true) {
	header('location: ' . get_absolute_url() . 'tracking202/setup/rotator.php?deleted=1');
	exit;
}

require_once __DIR__ . '/_includes/setup_ui.php';
require_once __DIR__ . '/_includes/split_test_ui.php';

$base = get_absolute_url();
$self = $base . 'tracking202/setup/rotator.php';
$token = (string) ($_SESSION['token'] ?? '');
$uid = (int) $_SESSION['user_id'];

$rotators = p202_setup_rows($db, "SELECT * FROM `202_rotators` WHERE `user_id`='" . $uid . "' ORDER BY `name` ASC");
$rulesByRotator = [];
$ruleOrder = \Prosper202\Rotator\RuleOrder::orderBy('r');
foreach (p202_setup_rows($db, "SELECT r.* FROM 202_rotator_rules AS r INNER JOIN 202_rotators AS ro ON (ro.id = r.rotator_id) WHERE ro.user_id = '" . $uid . "' " . $ruleOrder) as $rule) {
	$rulesByRotator[(int) $rule['rotator_id']][] = $rule;
}
$criteriaByRule = [];
foreach (p202_setup_rows($db, "SELECT c.* FROM 202_rotator_rules_criteria AS c INNER JOIN 202_rotators AS ro ON (ro.id = c.rotator_id) WHERE ro.user_id = '" . $uid . "' ORDER BY c.id ASC") as $criterion) {
	$criteriaByRule[(int) $criterion['rule_id']][] = $criterion;
}
$redirectsByRule = [];
foreach (p202_setup_rows($db, "SELECT rr.* FROM 202_rotator_rules_redirects AS rr INNER JOIN 202_rotator_rules AS r ON (r.id = rr.rule_id) INNER JOIN 202_rotators AS ro ON (ro.id = r.rotator_id) WHERE ro.user_id = '" . $uid . "' ORDER BY rr.id ASC") as $redirect) {
	$redirectsByRule[(int) $redirect['rule_id']][] = $redirect;
}

// Destinations: this account's campaigns and landing pages. A simple page
// is offered while its campaign is live; an advanced page belongs to no
// campaign (aff_campaign_id 0, and no campaign row 0 exists), so an inner
// join to the campaigns dropped every one of them — a rule that already
// pointed at one rendered its <select> with nothing chosen, and the next
// save repointed it (#164, #173).
$campaignOptions = p202_setup_campaign_options($db, $uid);
$campaignNames = [];
foreach ($campaignOptions as $group) {
	foreach ($group['options'] as $id => $option) {
		$campaignNames[(string) $id] = $option['label'];
	}
}
$pageOptions = [];
foreach (p202_setup_rows($db, "SELECT lp.landing_page_id, lp.landing_page_nickname, lp.landing_page_type FROM 202_landing_pages AS lp"
	. " LEFT JOIN 202_aff_campaigns AS ac ON (ac.aff_campaign_id = lp.aff_campaign_id AND ac.user_id = lp.user_id)"
	. " WHERE lp.user_id = '" . $uid . "' AND COALESCE(lp.landing_page_deleted,0) = 0"
	. " AND (lp.landing_page_type = 1 OR (ac.aff_campaign_id IS NOT NULL AND COALESCE(ac.aff_campaign_deleted,0) = 0))"
	. " ORDER BY lp.landing_page_type, lp.landing_page_nickname") as $page) {
	$pageOptions[(string) $page['landing_page_id']] = (string) $page['landing_page_nickname'] . ((string) $page['landing_page_type'] === '1' ? ' (advanced)' : ' (simple)');
}

$criterionTypes = \Prosper202\Rotator\CriterionMatcher::TYPES;

// What each rule would do with a visitor that its maker should hear before the traffic does (NeverMatches).
try {
	$matchAccount = \Prosper202\Rotator\NeverMatches::account(new \Prosper202\Database\Connection($db), $uid);
} catch (\Throwable $matchAccountError) {
	record_mysql_error($db, 'reading what the redirector rules of account ' . $uid . ' can ask', $matchAccountError->getMessage());
}
// The account's own MaxMind ISP setting, the one its redirects read (ClickPathReads::redirectorTracker()).
$ispEnabled = $matchAccount['isp'];
$integrationsUrl = $base . '202-account/api-integrations.php#ipqs';
$typeWarnings = [];
foreach (\Prosper202\Rotator\NeverMatches::types($matchAccount) as $warnedType => $warnedText) {
	$typeWarnings[$warnedType] = ['text' => $warnedText]
		+ ($warnedType === 'fraud' && !$matchAccount['ipqs_key'] ? ['href' => $integrationsUrl, 'link' => 'Add a key'] : []);
}
/** @var array<int, array<int, array{rule: ?string, criteria: array<int, string>}>> $ruleWarnings by redirector, then the rule's place */
$ruleWarnings = [];
foreach ($rulesByRotator as $warnedRotator => $warnedRules) {
	$read = [];
	foreach ($warnedRules as $warnedRule) {
		$read[] = $warnedRule + ['criteria' => $criteriaByRule[(int) $warnedRule['id']] ?? []];
	}
	foreach (\Prosper202\Rotator\NeverMatches::rules($read, $matchAccount) as $warning) {
		$ruleWarnings[$warnedRotator][$warning['rule']] ??= ['rule' => null, 'criteria' => []];
		if ($warning['criterion'] === null) {
			$ruleWarnings[$warnedRotator][$warning['rule']]['rule'] = $warning['message'];
		} else {
			$ruleWarnings[$warnedRotator][$warning['rule']]['criteria'][$warning['criterion']] = $warning['message'];
		}
	}
}
$suggestUrl = $base . 'tracking202/ajax/rotator.php?autocomplete=true&type=%TYPE%&query=%QUERY';

/** Where a redirect or default goes, in words, for the list. */
$destination = static function (array $row, string $prefix) use ($campaignNames, $pageOptions): string {
	if (!empty($row[$prefix . 'campaign'])) {
		return 'campaign ' . ($campaignNames[(string) $row[$prefix . 'campaign']] ?? '#' . $row[$prefix . 'campaign']);
	}
	if (!empty($row[$prefix . 'lp'])) {
		return 'landing page ' . ($pageOptions[(string) $row[$prefix . 'lp']] ?? '#' . $row[$prefix . 'lp']);
	}
	if (!empty($row[$prefix . 'url'])) {
		return (string) $row[$prefix . 'url'];
	}
	return 'nowhere yet';
};

/**
 * Whether a rule is shown as a split test. The redirects split a rule with
 * more than one destination by weight whatever its splittest says (the API
 * stores such rules with 0), and the editor keeps only the first destination
 * of a rule it shows as not one: its Save would remove the rest.
 */
$isSplit = static fn (array $rule, array $redirects): bool => !empty($rule['splittest']) || count($redirects) > 1;

$selectedId = (int) ($_GET['rotator_id'] ?? 0);
$selected = null;
foreach ($rotators as $rotator) {
	if ((int) $rotator['id'] === $selectedId) {
		$selected = $rotator;
	}
}

// The chosen redirector's split tests, read from their real clicks (GET
// /rotators/{id}/rules/{ruleId}/split-test's answer). Each reads the rule's
// clicks, so only the first few are read with the page and the rest on request.
$splitMost = 3;
$splitRules = [];
$splitRest = [];
$splitFrom = is_string($_GET['split_from'] ?? null) ? trim($_GET['split_from']) : '';
$splitFromError = $splitFrom === '' || preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $splitFrom) === 1
	? null : 'That is not a day. Choose one, or leave it empty to count every visitor.';
$splitFigures = $userObj->hasPermission('access_to_campaign_data');
if ($selected !== null && $splitFromError === null) {
	AUTH::set_timezone($_SESSION['user_timezone'] ?? date_default_timezone_get());
	$splitAsked = \Prosper202\Http\PostedId::read($_GET['split_rule'] ?? null);
	$splitIn = array_values(array_filter(
		$rulesByRotator[$selectedId] ?? [],
		static fn (array $rule): bool => count($redirectsByRule[(int) $rule['id']] ?? []) > 1
	));
	// Sorting is stable: the rule asked for comes first, the others keep their order.
	usort($splitIn, static fn (array $a, array $b): int => ((int) $b['id'] === $splitAsked) <=> ((int) $a['id'] === $splitAsked));
	$splitTests = new \Api\V3\Controllers\SplitTestsController($db, $uid);
	foreach ($splitIn as $splitRule) {
		if (count($splitRules) >= $splitMost) {
			$splitRest[] = $splitRule;
			continue;
		}
		$splitData = null;
		try {
			$splitData = \Api\V3\Controllers\SplitTestsController::asSeenBy(
				$splitTests->rotatorRule($selectedId, (int) $splitRule['id'], $splitFrom === '' ? [] : ['time_from' => $splitFrom]),
				$splitFigures
			)['data'];
		} catch (\Api\V3\Exception\ValidationException) {
			$splitFromError = 'That is not a day. Choose one, or leave it empty to count every visitor.';
			break;
		} catch (\Throwable $splitFailure) {
			error_log('rotator.php: the split test of rule ' . (int) $splitRule['id'] . ' could not be read: ' . $splitFailure->getMessage());
		}
		$splitRules[] = ['rule' => $splitRule, 'data' => $splitData];
	}
}

// ── The editor's parts, rendered for saved rules and as <template>s ──────
$criterionRow = static function (array $criterion, ?string $warning = null) use ($criterionTypes, $ispEnabled, $suggestUrl, $typeWarnings): string {
	$type = (string) ($criterion['type'] ?? 'country');
	// The script keeps a warning while the row is as it was saved, and shows a type's own as the type is chosen.
	$typeWarning = $typeWarnings[$type] ?? null;
	$warningHtml = $warning === null ? '' : p202_setup_e($warning)
		. ($typeWarning !== null && $typeWarning['text'] === $warning && isset($typeWarning['href'])
			? ' <a href="' . p202_setup_e($typeWarning['href']) . '">' . p202_setup_e($typeWarning['link']) . '</a>' : '');
	$typeOptions = '';
	// A stored type the redirects do not read is shown as it is, not as the first option.
	if (!isset($criterionTypes[$type])) {
		$typeOptions .= '<option value="' . p202_setup_e($type) . '" selected>' . p202_setup_e($type . ' (unknown type: never matches)') . '</option>';
	}
	foreach ($criterionTypes as $value => $label) {
		$disabled = $value === 'isp' && !$ispEnabled ? ' disabled' : '';
		$typeOptions .= '<option value="' . $value . '"' . ($type === $value ? ' selected' : '') . $disabled . '>' . p202_setup_e($label) . ($disabled !== '' ? ' (needs MaxMind ISP)' : '') . '</option>';
	}
	return '<div class="row g-2 align-items-end mb-2" data-p202-row data-criteria data-criteria-id="' . p202_setup_e($criterion['id'] ?? 'none') . '">'
		. '<div class="col-6 col-md-3"><label class="form-label small w-100">If<select class="form-select form-select-sm" data-rule-field="type">' . $typeOptions . '</select></label></div>'
		. '<div class="col-6 col-md-2"><label class="form-label small w-100">is or is not<select class="form-select form-select-sm" data-rule-field="statement">'
		. p202_setup_options(['is' => 'is', 'is_not' => 'is not'], (string) ($criterion['statement'] ?? 'is')) . '</select></label></div>'
		. '<div class="col-10 col-md-6"><label class="form-label small w-100">Values, comma separated'
		. '<input type="text" class="form-control form-control-sm" data-rule-field="value" required value="' . p202_setup_e($criterion['value'] ?? '') . '" data-p202-suggest-url="' . p202_setup_e($suggestUrl) . '" autocomplete="off"></label></div>'
		. '<div class="col-2 col-md-1"><button type="button" class="btn btn-link btn-sm text-danger" data-p202-remove-row aria-label="Remove this criterion"><i class="bi bi-x-lg"></i></button></div>'
		. '<div class="col-12 small text-warning-emphasis" role="status" data-criterion-warning data-warning-type="' . p202_setup_e($type) . '"' . ($warningHtml === '' ? ' hidden' : '') . '>' . $warningHtml . '</div>'
		. '</div>';
};

/**
 * The most a weight field takes: 100, as the API (RotatorsController::destination())
 * takes a weight; or the stored weight where an older page saved one above
 * 100, which the save keeps when it is posted back unchanged, so the form
 * holding it can still be sent.
 */
$weightMax = static function (mixed $stored): int {
	$held = is_scalar($stored) && preg_match('/^\d{1,3}$/D', (string) $stored) === 1 ? (int) $stored : 0;

	return max(100, $held);
};

$redirectRow = static function (array $redirect) use ($campaignOptions, $pageOptions, $weightMax): string {
	$type = !empty($redirect['redirect_lp']) ? 'lp' : (!empty($redirect['redirect_url']) ? 'url' : 'campaign');
	return '<div class="row g-2 align-items-end mb-2" data-p202-row data-redirect data-redirect-id="' . p202_setup_e($redirect['id'] ?? 'none') . '">'
		. '<div class="col-12 col-md-3"><label class="form-label small w-100">Send to<select class="form-select form-select-sm" data-rule-field="redirect_type">'
		. p202_setup_options(['campaign' => 'Campaign', 'lp' => 'Landing page', 'url' => 'URL'], $type) . '</select></label></div>'
		. '<div class="col-12 col-md-6">'
		. '<label class="form-label small w-100" data-destination="campaign"' . ($type === 'campaign' ? '' : ' hidden') . '>Campaign<select class="form-select form-select-sm" data-rule-field="redirect_campaign" required>'
		. p202_setup_options($campaignOptions, (string) ($redirect['redirect_campaign'] ?? ''), 'Choose a campaign') . '</select></label>'
		. '<label class="form-label small w-100" data-destination="lp"' . ($type === 'lp' ? '' : ' hidden') . '>Landing page<select class="form-select form-select-sm" data-rule-field="redirect_lp" required>'
		. p202_setup_options($pageOptions, (string) ($redirect['redirect_lp'] ?? ''), 'Choose a landing page') . '</select></label>'
		. '<label class="form-label small w-100" data-destination="url"' . ($type === 'url' ? '' : ' hidden') . '>URL<input type="url" class="form-control form-control-sm" data-rule-field="redirect_url" required placeholder="https://" value="' . p202_setup_e($redirect['redirect_url'] ?? '') . '"></label>'
		. '</div>'
		. '<div class="col-8 col-md-2" data-split-only><label class="form-label small w-100">Weight<input type="number" min="0" max="' . $weightMax($redirect['weight'] ?? null) . '" class="form-control form-control-sm" data-rule-field="weight" required value="' . p202_setup_e($redirect['weight'] ?? '') . '" placeholder="50"></label></div>'
		. '<div class="col-4 col-md-1" data-split-only><button type="button" class="btn btn-link btn-sm text-danger" data-p202-remove-row aria-label="Remove this destination"><i class="bi bi-x-lg"></i></button></div>'
		. '</div>';
};

$ruleCard = static function (array $rule, array $criteria, array $redirects, bool $removable, array $warnings = []) use ($criterionRow, $redirectRow, $isSplit): string {
	$ruleKey = isset($rule['id']) ? (string) $rule['id'] : 'new';
	$split = $isSplit($rule, $redirects);
	$inactive = isset($rule['status']) && (string) $rule['status'] === '0';
	if ($criteria === []) {
		$criteria = [[]];
	}
	if ($redirects === []) {
		$redirects = [[]];
	}
	$criteriaHtml = '';
	foreach (array_values($criteria) as $place => $criterion) {
		$criteriaHtml .= $criterionRow($criterion, $warnings['criteria'][$place] ?? null);
	}
	$redirectsHtml = '';
	foreach ($redirects as $redirect) {
		$redirectsHtml .= $redirectRow($redirect);
	}
	return '<section class="p202-panel mb-3" data-p202-row data-rule data-rule-id="' . p202_setup_e($rule['id'] ?? 'none') . '">'
		. '<div class="p202-panel__head">'
		. '<h3 class="p202-panel__title">Rule</h3>'
		. '<div class="p202-panel__aside p202-toolbar">'
		. '<div class="form-check form-switch mb-0"><input class="form-check-input" type="checkbox" role="switch" id="split-' . $ruleKey . '" data-rule-field="split"' . ($split ? ' checked' : '') . '><label class="form-check-label" for="split-' . $ruleKey . '">Split test</label></div>'
		. '<div class="form-check form-switch mb-0"><input class="form-check-input" type="checkbox" role="switch" id="inactive-' . $ruleKey . '" data-rule-field="inactive"' . ($inactive ? ' checked' : '') . '><label class="form-check-label" for="inactive-' . $ruleKey . '">Inactive</label></div>'
		. ($removable ? '<button type="button" class="btn btn-outline-danger btn-sm" data-p202-remove-row>Remove rule</button>' : '')
		. '</div></div>'
		. '<div class="p202-panel__body">'
		. (isset($warnings['rule']) ? p202_flash('warn', $warnings['rule']) : '')
		. '<div class="mb-3"><label class="form-label" for="rule-name-' . $ruleKey . '">Rule name</label>'
		. '<input type="text" class="form-control" id="rule-name-' . $ruleKey . '" data-rule-field="rule_name" required value="' . p202_setup_e($rule['rule_name'] ?? '') . '" placeholder="US mobile visitors"></div>'
		. '<div class="form-label">When a visitor matches every criterion</div>'
		. '<div data-criteria-list>' . $criteriaHtml . '</div>'
		. '<button type="button" class="btn btn-secondary btn-sm mb-3" data-add-criterion><i class="bi bi-plus"></i> Add a criterion</button>'
		. '<div class="form-label">send them to</div>'
		. '<div data-redirect-list data-split="' . ($split ? '1' : '0') . '">' . $redirectsHtml . '</div>'
		. '<button type="button" class="btn btn-secondary btn-sm" data-add-redirect data-split-only><i class="bi bi-plus"></i> Add a destination</button>'
		. '</div></section>';
};

template_top('Smart Redirector'); ?>

<div class="p202-page-header">
	<div class="p202-page-header__icon"><i class="bi bi-arrow-repeat"></i></div>
	<div class="p202-page-header__text">
		<h1 class="p202-page-header__title">Redirector</h1>
		<p class="p202-page-header__desc">Send each visitor where they convert best: by country, device, browser and more, or split-test several destinations.</p>
	</div>
</div>

<?php
echo p202_setup_query_flashes([
	'added' => 'Redirector added. Give it a default destination and its first rule below.',
	'saved' => 'Redirector renamed.',
	'deleted' => 'Redirector removed, with its rules.',
	'rules_added' => 'Rules saved.',
], $_GET);
echo p202_split_winner_flash();
if ($error) {
	echo p202_setup_error_flashes($error, ['rotator_name']);
}
?>

<div class="row g-4 mb-4">
	<div class="col-12 col-lg-5">
		<section class="p202-panel" id="rotator-form">
			<div class="p202-panel__head">
				<h2 class="p202-panel__title">Add a redirector</h2>
				<p class="p202-panel__sub">One tracking link that decides where each visitor goes.</p>
			</div>
			<div class="p202-panel__body">
				<form method="post" action="<?php echo p202_setup_e($self); ?>">
					<?php echo p202_setup_token_field($token); ?>
					<div class="mb-3">
						<label class="form-label" for="rotator_name">Redirector name</label>
						<input type="text" class="form-control<?php echo p202_setup_invalid($error, 'rotator_name'); ?>" id="rotator_name" name="rotator_name" value="<?php echo p202_setup_e($_SERVER['REQUEST_METHOD'] == 'POST' ? (string) ($_POST['rotator_name'] ?? '') : ''); ?>" maxlength="255" required>
						<?php echo p202_setup_feedback($error, 'rotator_name'); ?>
					</div>
					<div class="p202-form-actions">
						<button type="submit" class="btn <?php echo $selected === null ? 'btn-primary' : 'btn-secondary'; ?>" id="addRotator">Add redirector</button>
					</div>
				</form>
			</div>
		</section>
	</div>

	<div class="col-12 col-lg-7">
		<section class="p202-panel">
			<div class="p202-panel__head">
				<h2 class="p202-panel__title">Your redirectors</h2>
				<span class="p202-pill p202-pill--accent"><?php echo count($rotators); ?></span>
				<?php if (count($rotators) > 5) { ?>
					<div class="p202-panel__aside"><?php echo p202_setup_list_filter('rotator-list', 'Filter redirectors…'); ?></div>
				<?php } ?>
			</div>
			<div class="p202-panel__body">
				<?php if ($rotators === []) { ?>
					<div class="p202-empty">
						<i class="bi bi-arrow-repeat p202-empty__icon"></i>
						<strong class="p202-empty__title">No redirectors yet</strong>
						<div>Name one, and its rules editor opens here.</div>
						<div class="p202-empty__action"><a class="btn btn-secondary btn-sm" href="#rotator_name">Name your first redirector</a></div>
					</div>
				<?php } else { ?>
					<ul class="p202-list" id="rotator-list">
						<?php foreach ($rotators as $rotator) {
							$rid = (int) $rotator['id'];
							$rules = $rulesByRotator[$rid] ?? []; ?>
							<li class="p202-list__item<?php echo $rid === $selectedId ? ' is-active' : ''; ?>" data-p202-filter-text="<?php echo p202_setup_e($rotator['name']); ?>">
								<span class="p202-list__name"><?php echo p202_setup_e($rotator['name']); ?></span>
								<span class="p202-pill"><?php echo count($rules) . ' ' . (count($rules) === 1 ? 'rule' : 'rules'); ?></span>
								<span class="p202-list__actions">
									<a class="p202-list__action" href="<?php echo p202_setup_e($self . '?rotator_id=' . $rid . '#rules'); ?>">edit rules</a>
									<?php if ($userObj->hasPermission("remove_rotator")) {
										echo p202_setup_remove_form($self, ['delete_rotator_id' => $rid, 'delete_rotator_name' => (string) $rotator['name'], 'token' => $token],
											'Remove the redirector "' . $rotator['name'] . '" and its rules? Tracking links that use it stop redirecting.');
									} ?>
								</span>
								<span class="p202-list__meta">Default: <?php echo p202_setup_e($destination($rotator, 'default_')); ?></span>
								<?php if ($rules !== []) { ?>
									<ul class="p202-list__children">
										<?php foreach (array_values($rules) as $rulePlace => $rule) {
											$ruleId = (int) $rule['id'];
											$warned = $ruleWarnings[$rid][$rulePlace] ?? null;
											$warnedTexts = $warned === null ? [] : array_merge($warned['rule'] === null ? [] : [$warned['rule']], array_values($warned['criteria']));
											$conditions = array_map(
												static fn (array $c): string => \Prosper202\Rotator\Criterion::describe((string) $c['type'], (string) $c['statement'], $c['value'], $criterionTypes),
												$criteriaByRule[$ruleId] ?? []
											);
											$split = $isSplit($rule, $redirectsByRule[$ruleId] ?? []);
											$targets = array_map(
												static fn (array $r): string => $destination($r, 'redirect_') . ($split && $r['weight'] !== null ? ' (weight ' . $r['weight'] . ')' : ''),
												$redirectsByRule[$ruleId] ?? []
											); ?>
											<li class="p202-list__item">
												<span class="p202-list__name"><?php echo p202_setup_e($rule['rule_name']); ?></span>
												<?php if ((string) $rule['status'] === '0') { ?><span class="p202-pill p202-pill--warn">inactive</span><?php } ?>
												<?php if ($split) { ?><span class="p202-pill">split test</span><?php } ?>
												<?php if ($warnedTexts !== [] && (string) $rule['status'] !== '0') { ?><span class="p202-pill p202-pill--warn">check this rule</span><?php } ?>
												<span class="p202-list__meta">If <?php echo p202_setup_e($conditions === [] ? 'any visitor (no criteria)' : implode(' and ', $conditions)); ?> · to <?php echo p202_setup_e($targets === [] ? 'nowhere yet' : implode(', ', $targets)); ?></span>
												<?php foreach ($warnedTexts as $warnedText) { ?><span class="p202-list__meta text-warning-emphasis"><?php echo p202_setup_e($warnedText); ?></span><?php } ?>
											</li>
										<?php } ?>
									</ul>
								<?php } ?>
							</li>
						<?php } ?>
					</ul>
				<?php } ?>
			</div>
		</section>
	</div>
</div>

<?php if ($rotators !== []) { ?>
<section class="p202-section" id="rules">
	<h2 class="p202-section__title">Rules</h2>
	<form class="p202-toolbar mb-3" method="get" action="<?php echo p202_setup_e($self); ?>" data-rotator-picker>
		<label class="form-label mb-0" for="rotator_id">Redirector</label>
		<select class="form-select" id="rotator_id" name="rotator_id" style="max-width: 20rem;">
			<?php
			$rotatorOptions = [];
			foreach ($rotators as $rotator) {
				$rotatorOptions[(string) $rotator['id']] = (string) $rotator['name'];
			}
			echo p202_setup_options($rotatorOptions, $selectedId > 0 ? (string) $selectedId : null, 'Choose a redirector', '0');
			?>
		</select>
		<button type="submit" class="btn btn-secondary">Open</button>
	</form>

	<?php if ($selected === null) { ?>
		<p class="text-body-secondary">Choose a redirector to edit its default destination and rules.</p>
	<?php } else {
		$rules = $rulesByRotator[(int) $selected['id']] ?? [];
		$defaultType = !empty($selected['default_lp']) ? 'lp' : (!empty($selected['default_url']) ? 'url' : 'campaign');
		foreach ($splitRules as ['rule' => $splitRule, 'data' => $splitData]) {
			$splitId = 'split-' . (int) $splitRule['id'] . '-results';
			$splitForm = 'split-' . (int) $splitRule['id'] . '-winner'; ?>
			<section class="p202-panel mb-3">
				<div class="p202-panel__head">
					<h3 class="p202-panel__title" id="<?php echo $splitId; ?>">Split test: <?php echo p202_setup_e($splitRule['rule_name']); ?></h3>
				</div>
				<div class="p202-panel__body">
					<?php if ($splitData === null) { ?>
						<p class="mb-0">This test's results could not be read just now.</p>
					<?php } else {
						$splitRates = array_column($splitData['analysis']['versions'] ?? [], null, 'name');
						$splitHeld = ($splitData['analysis']['verdict']['held'] ?? null) !== null;
						$splitCount = static fn (?int $n): string => $n === null ? '?' : number_format($n);
						echo p202_split_lines($splitData), p202_split_winner_button($splitData, $splitForm);
						echo p202_split_winner_form($splitData, $splitForm, $base . 'tracking202/setup/split_test_winner.php', $token,
							['rotator_id' => $selectedId, 'rule_id' => (int) $splitRule['id']] + ($splitFrom === '' ? [] : ['time_from' => $splitFrom])); ?>
						<div class="p202-table-wrap">
							<table class="table p202-table" aria-describedby="<?php echo $splitId; ?>">
								<thead><tr><th>Destination</th><th class="num">Profit per visitor</th><th class="num">Weight</th><th class="num">Visitors</th><th class="num">Conversions</th><th class="num">Conv. rate</th><th class="num">Chance best</th></tr></thead>
								<tbody>
									<?php foreach ($splitData['versions'] as $splitVersion) {
										$splitRow = $splitRates[$splitVersion['name']] ?? null;
										$splitRate = \Api\V3\Controllers\SplitTestsController::shownRate($splitVersion, $splitRow);
										$splitChance = $splitHeld ? null : ($splitRow['chance_best'] ?? null); ?>
										<tr>
											<td><?php echo p202_setup_e($splitVersion['name']); ?></td>
											<td class="num"><?php echo p202_split_profit($splitVersion, $splitData['profit']['currency']); ?></td>
											<td class="num"><?php echo (int) $splitVersion['weight']; ?></td>
											<td class="num"><?php echo $splitCount($splitVersion['visitors']); ?></td>
											<td class="num"><?php echo $splitCount($splitVersion['conversions']); ?></td>
											<td class="num"><?php echo $splitRate === null ? '–' : number_format($splitRate * 100, 2) . '%'; ?></td>
											<td class="num"><?php echo $splitChance === null ? '–' : ($splitChance > 0.999 ? '&gt;99.9%' : number_format($splitChance * 100, 1) . '%'); ?></td>
										</tr>
									<?php } ?>
								</tbody>
							</table>
						</div>
						<div class="form-text">From this rule's real clicks<?php echo $splitFrom === '' ? ', all time' : ' since ' . p202_setup_e($splitFrom); ?>. Profit is what the clicks earned less what they cost, as your reports show both. A destination with weight 0 is listed but not compared.</div>
					<?php } ?>
				</div>
			</section>
		<?php }
		if ($splitFromError !== null) {
			echo p202_flash('bad', $splitFromError);
		}
		if ($splitRest !== []) { ?>
			<p class="form-text">More split tests on this redirector:
				<?php foreach ($splitRest as $splitPlace => $splitRule) {
					echo ($splitPlace > 0 ? ', ' : '') . '<a href="' . p202_setup_e($self . '?rotator_id=' . $selectedId . '&split_rule=' . (int) $splitRule['id'] . ($splitFrom === '' ? '' : '&split_from=' . rawurlencode($splitFrom)) . '#rules') . '">' . p202_setup_e($splitRule['rule_name']) . '</a>';
				} ?>.</p>
		<?php }
		if ($splitRules !== [] || $splitFromError !== null) { ?>
			<details class="p202-disclosure mb-3"<?php echo $splitFrom !== '' ? ' open' : ''; ?>>
				<summary>Advanced <span class="p202-disclosure__hint">count visitors from a later day</span></summary>
				<div class="p202-disclosure__body">
					<form class="p202-toolbar" method="get" action="<?php echo p202_setup_e($self . '#rules'); ?>">
						<input type="hidden" name="rotator_id" value="<?php echo $selectedId; ?>">
						<label class="form-label mb-0" for="split_from">Count from</label>
						<input type="date" class="form-control w-auto" id="split_from" name="split_from" value="<?php echo p202_setup_e($splitFrom); ?>">
						<button type="submit" class="btn btn-secondary">Read again</button>
					</form>
					<div class="form-text">Choose the day after a rule's weights last changed. Visitors from before then were split another way, and their numbers do not test these weights. Do not choose a day because its result looks better: that makes a lucky result look certain.</div>
				</div>
			</details>
		<?php } ?>
		<form id="rules-form" data-rules-url="<?php echo p202_setup_e($base . 'tracking202/ajax/rotator.php'); ?>" data-rotator-id="<?php echo (int) $selected['id']; ?>" data-done-url="<?php echo p202_setup_e($self . '?rotator_id=' . (int) $selected['id'] . '&rules_added=1#rules'); ?>" data-type-warnings="<?php echo p202_setup_e((string) json_encode($typeWarnings, JSON_INVALID_UTF8_SUBSTITUTE)); ?>">
			<?php echo p202_setup_token_field($token); ?>
			<div data-rules-error></div>
			<section class="p202-panel mb-3">
				<div class="p202-panel__head">
					<h3 class="p202-panel__title">Default destination</h3>
					<p class="p202-panel__sub">Where a visitor goes when no rule matches.</p>
				</div>
				<div class="p202-panel__body">
					<div class="row g-2 align-items-end" data-defaults>
						<div class="col-12 col-md-3"><label class="form-label w-100" for="default_type_select">Send to
							<select class="form-select" id="default_type_select" name="default_type">
								<?php echo p202_setup_options(['campaign' => 'Campaign', 'lp' => 'Landing page', 'url' => 'URL'], $defaultType); ?>
							</select></label></div>
						<div class="col-12 col-md-9">
							<label class="form-label w-100" data-destination="campaign"<?php echo $defaultType === 'campaign' ? '' : ' hidden'; ?>>Campaign
								<select class="form-select" name="default_campaign" required><?php echo p202_setup_options($campaignOptions, (string) ($selected['default_campaign'] ?? ''), 'Choose a campaign'); ?></select></label>
							<label class="form-label w-100" data-destination="lp"<?php echo $defaultType === 'lp' ? '' : ' hidden'; ?>>Landing page
								<select class="form-select" name="default_lp" required><?php echo p202_setup_options($pageOptions, (string) ($selected['default_lp'] ?? ''), 'Choose a landing page'); ?></select></label>
							<label class="form-label w-100" data-destination="url"<?php echo $defaultType === 'url' ? '' : ' hidden'; ?>>URL
								<input type="url" class="form-control" name="default_url" required placeholder="https://" value="<?php echo p202_setup_e($selected['default_url'] ?? ''); ?>"></label>
						</div>
					</div>
				</div>
			</section>

			<div id="rule-list">
				<?php if ($rules === []) {
					echo $ruleCard([], [], [], false);
				} else {
					foreach ($rules as $index => $rule) {
						echo $ruleCard($rule, $criteriaByRule[(int) $rule['id']] ?? [], $redirectsByRule[(int) $rule['id']] ?? [], $index > 0 && $userObj->hasPermission("remove_rotator_rule"), $ruleWarnings[(int) $selected['id']][$index] ?? []);
					}
				} ?>
			</div>
			<template id="rule-template"><?php echo $ruleCard([], [], [], true); ?></template>
			<template id="criterion-template"><?php echo $criterionRow([]); ?></template>
			<template id="redirect-template"><?php echo $redirectRow([]); ?></template>
			<datalist id="rotator-devices"><option value="bot">Bot</option><option value="mobile">Mobile</option><option value="tablet">Tablet</option><option value="desktop">Desktop</option></datalist>
			<?php foreach (\Prosper202\Rotator\Criterion::FIXED_VALUES as $fixedType => $fixedValues) { ?>
			<datalist id="rotator-<?php echo p202_setup_e($fixedType); ?>"><?php foreach ($fixedValues as $fixedValue) { ?><option value="<?php echo p202_setup_e($fixedValue); ?>"></option><?php } ?></datalist>
			<?php } ?>

			<p class="form-text">To split-test every visitor, give a rule one criterion with the value <code>ALL</code>. A country can be typed as its code (<code>US</code>) or its name; it is saved as <code>United States(US)</code>.</p>
			<div class="p202-form-actions">
				<button type="button" class="btn btn-secondary" data-add-rule><i class="bi bi-plus"></i> Add a rule</button>
				<button type="submit" class="btn btn-primary" id="post_rules">Save rules</button>
			</div>
		</form>
	<?php } ?>
</section>
<?php } ?>

<?php echo p202_setup_script_tag($base); ?>
<?php template_bottom();
