<?php

declare(strict_types=1);
include_once(substr(__DIR__, 0, -18) . '/202-config/connect.php');

AUTH::require_user();

// Initialize default variables to avoid undefined notices
$error = [];
$html  = [];
$edit_tracker_row = [];
$cpc_value = ['0', '00'];
$cpa_value = ['0', '00'];

if (!$userObj->hasPermission("access_to_setup_section")) {
	header('location: ' . get_absolute_url() . 'tracking202/');
	die();
}

$mysql['user_id'] = $db->real_escape_string((string)$_SESSION['user_id']);
// The link to edit, by its public id read exactly, compared as a number: the
// sanitizing read kept a sign and a dash and dropped letters, and MySQL cast
// what was left, so `12abc`, `+12` and `12-1` opened link 12. Anything else
// opens no link, as one that is not this account's does.
$editTrackerId = \Prosper202\Click\PublicId::parse($_GET['edit_tracker_id'] ?? null);
$showEdit = $editTrackerId !== null;
if ($showEdit) {
	$edit_tracker_sql = "SELECT * FROM 202_trackers AS 2tr
						 LEFT JOIN 202_landing_pages AS 2lp ON (2tr.landing_page_id = 2lp.landing_page_id AND 2lp.user_id = 2tr.user_id)
						 LEFT JOIN 202_aff_campaigns AS 2ac ON (2tr.aff_campaign_id = 2ac.aff_campaign_id AND 2ac.user_id = 2tr.user_id)
						 LEFT JOIN 202_ppc_accounts AS 2pa ON (2tr.ppc_account_id = 2pa.ppc_account_id AND 2pa.user_id = 2tr.user_id)
						 WHERE 2tr.user_id = '" . $mysql['user_id'] . "' AND (2ac.aff_campaign_deleted='0' OR 2tr.aff_campaign_id = 0 OR 2ac.aff_campaign_id IS NULL) AND 2tr.tracker_id_public = " . $editTrackerId;
	// An advanced-landing-page or redirector link has no campaign, so the
	// campaign join is empty for it; before U4 the deleted-campaign filter
	// above excluded exactly those links, and they could not be edited.
	// A landing page, campaign or account is read only when it is this
	// account's (CLAUDE.md #27): a link saved before 229df10 naming another
	// account's opens with that field empty, to be chosen again -- the
	// form offers this account's records only, and saving one refuses
	// anything else (generate_tracking_link.php) -- rather than not opening
	// at all. Its row's columns are SELECT *'s, so the joined tables' NULLs
	// stand in the tracker's own ids for those fields.

	$edit_tracker_result = $db->query($edit_tracker_sql) or record_mysql_error($db, $edit_tracker_sql);
    $edit_tracker_row = $edit_tracker_result->fetch_assoc();
    if ($edit_tracker_row === false) {
        // A failed fetch, not "no such link".
        record_mysql_error($db, $edit_tracker_sql);
    }
    $edit_tracker_row ??= [];

	if ($edit_tracker_row === []) {
		$showEdit = false;
	} else {
		$cpc_value = explode(".", (string) $edit_tracker_row['click_cpc'], 2);
		$cpa_value = explode(".", (string) $edit_tracker_row['click_cpa'], 2);
	}
}
// A link asked for that opened nothing is said, not a blank add form alone.
$editRefused = isset($_GET['edit_tracker_id']) && !$showEdit;




require_once __DIR__ . '/_includes/setup_ui.php';

$base = get_absolute_url();
$self = $base . 'tracking202/setup/get_trackers.php';
$token = (string) ($_SESSION['token'] ?? '');
$uid = (int) $_SESSION['user_id'];

// Every list the form offers, rendered once: the v2 page filters them in the
// browser (p202-setup.js) instead of fetching a select per choice.
$campaignOptions = p202_setup_campaign_options($db, $uid);
$simplePageOptions = [];
foreach (p202_setup_rows($db, "SELECT lp.landing_page_id, lp.landing_page_nickname, lp.aff_campaign_id FROM 202_landing_pages AS lp INNER JOIN 202_aff_campaigns AS ac ON (ac.aff_campaign_id = lp.aff_campaign_id AND ac.user_id = lp.user_id) WHERE lp.user_id = '" . $uid . "' AND lp.landing_page_type = '0' AND lp.landing_page_deleted = '0' AND ac.aff_campaign_deleted = '0' ORDER BY lp.landing_page_nickname ASC") as $page) {
	$simplePageOptions[(string) $page['landing_page_id']] = ['label' => (string) $page['landing_page_nickname'], 'data' => ['campaign' => (string) $page['aff_campaign_id']]];
}
$advancedPageOptions = [];
foreach (p202_setup_rows($db, "SELECT landing_page_id, landing_page_nickname FROM 202_landing_pages WHERE user_id = '" . $uid . "' AND landing_page_type = '1' AND landing_page_deleted = '0' ORDER BY landing_page_nickname ASC") as $page) {
	$advancedPageOptions[(string) $page['landing_page_id']] = (string) $page['landing_page_nickname'];
}
$campaignAdOptions = [];
$pageAdOptions = [];
foreach (p202_setup_rows($db, "SELECT text_ad_id, text_ad_name, text_ad_headline, text_ad_description, text_ad_display_url, aff_campaign_id, landing_page_id, text_ad_type FROM 202_text_ads WHERE user_id = '" . $uid . "' AND text_ad_deleted = '0' ORDER BY text_ad_name ASC") as $ad) {
	$entry = ['label' => (string) $ad['text_ad_name'], 'data' => [
		'headline' => (string) $ad['text_ad_headline'],
		'description' => (string) $ad['text_ad_description'],
		'display' => (string) $ad['text_ad_display_url'],
	]];
	if ((string) $ad['text_ad_type'] === '1') {
		$entry['data']['lp'] = (string) $ad['landing_page_id'];
		$pageAdOptions[(string) $ad['text_ad_id']] = $entry;
	} else {
		$entry['data']['campaign'] = (string) $ad['aff_campaign_id'];
		$campaignAdOptions[(string) $ad['text_ad_id']] = $entry;
	}
}
$rotatorOptions = [];
foreach (p202_setup_rows($db, "SELECT id, name FROM 202_rotators WHERE user_id = '" . $uid . "' ORDER BY name ASC") as $rotator) {
	$rotatorOptions[(string) $rotator['id']] = (string) $rotator['name'];
}
$accountOptions = [];
foreach (p202_setup_rows($db, "SELECT pa.ppc_account_id, pa.ppc_account_name, pn.ppc_network_id, pn.ppc_network_name FROM 202_ppc_accounts AS pa INNER JOIN 202_ppc_networks AS pn ON (pn.ppc_network_id = pa.ppc_network_id AND pn.user_id = pa.user_id) WHERE pa.user_id = '" . $uid . "' AND pa.ppc_account_deleted = '0' AND pn.ppc_network_deleted = '0' ORDER BY pn.ppc_network_name ASC, pa.ppc_account_name ASC") as $account) {
	$group = 's' . $account['ppc_network_id'];
	$accountOptions[$group]['label'] = (string) $account['ppc_network_name'];
	$accountOptions[$group]['options'][(string) $account['ppc_account_id']] = ['label' => (string) $account['ppc_account_name'], 'data' => ['source' => (string) $account['ppc_network_id']]];
}

// Publishers this account may put on a link (t202pubid): users with the
// Publisher role, offered only to an account that may grant it. Making a
// link for one grants it; the granted ones are listed to take back.
$publisherCredit = new \Prosper202\Click\PublisherCredit(new \Prosper202\Database\Connection($db));
$publisherOptions = [];
foreach ($publisherCredit->grantable($uid) as $publisher) {
	$publisherOptions[(string) $publisher['user_id']] = $publisher['name'];
}
$grantedPublishers = $publisherCredit->granted($uid);

// The form's starting values: a tracker being edited, or the common case.
$row = $showEdit ? $edit_tracker_row : [];
$trackerType = '0';
if ($showEdit && !empty($row['rotator_id'])) {
	$trackerType = '2';
} elseif ($showEdit && (string) ($row['landing_page_type'] ?? '') === '1') {
	$trackerType = '1';
}
$method = $showEdit && $trackerType === '0' && !empty($row['landing_page_id']) ? 'landingpage' : 'directlink';
$costType = $showEdit && isset($row['click_cpa']) && (float) $row['click_cpa'] > 0 ? 'cpa' : 'cpc';
$cloaking = (string) ($row['click_cloaking'] ?? '-1');
$pick = static fn (string $key): string => (string) ($row[$key] ?? '');

// The tracking links already made, with the link each one answers to. A
// landing page, campaign, redirector or traffic source (and so its
// variables) is read only when it is this account's (CLAUDE.md #27): a link
// saved before 229df10 can name another account's, and this list built the
// link on that landing page's URL with that source's variables.
$trackers_sql = "SELECT
	tr.tracker_id, tr.tracker_id_public, tr.tracker_time, tr.rotator_id, tr.landing_page_id AS named_landing_page_id,
	lp.landing_page_id, lp.landing_page_url, ac.aff_campaign_name, lp.landing_page_nickname, ro.id AS redirector_id, ro.name,
	pn.ppc_network_id, pn.ppc_network_platform
	FROM 202_trackers AS tr
	LEFT JOIN 202_landing_pages AS lp ON (tr.landing_page_id = lp.landing_page_id AND lp.user_id = tr.user_id)
	LEFT JOIN 202_aff_campaigns AS ac ON (tr.aff_campaign_id = ac.aff_campaign_id AND ac.user_id = tr.user_id)
	LEFT JOIN 202_rotators AS ro ON (tr.rotator_id = ro.id AND ro.user_id = tr.user_id)
	LEFT JOIN 202_ppc_accounts AS ppc ON (tr.ppc_account_id = ppc.ppc_account_id AND ppc.user_id = tr.user_id)
	LEFT JOIN 202_ppc_networks AS pn ON (pn.ppc_network_id = ppc.ppc_network_id AND pn.user_id = tr.user_id)
	WHERE tr.user_id ='" . $mysql['user_id'] . "'
	ORDER BY tr.tracker_id DESC";
$trackers = p202_setup_rows($db, $trackers_sql);
// Each traffic source's variables as a link carries them: the live ones
// only, in the order they were added, each parameter beside its own
// placeholder, as the link generator (generate_tracking_link.php), Setup's
// Traffic Sources and GET /trackers/{id}/url give them. This list read
// every variable the source ever had, through one GROUP_CONCAT of
// parameters and another of placeholders, so a variable removed in Setup
// stayed on every link it showed, and neither list was ordered.
$linkVariables = [];
foreach (p202_setup_rows($db, "SELECT pv.ppc_network_id, pv.parameter, pv.placeholder
	FROM 202_ppc_network_variables AS pv
	INNER JOIN 202_ppc_networks AS pn ON (pn.ppc_network_id = pv.ppc_network_id)
	WHERE pn.user_id = '" . $mysql['user_id'] . "' AND pv.deleted = 0
	ORDER BY pv.ppc_variable_id ASC") as $variable) {
	$linkVariables[(int) $variable['ppc_network_id']][] = $variable;
}
// The links' base, as GET /trackers/{id}/url builds the same link on.
$storedDomain = p202StoredTrackingDomain();
$linkBase = p202TrackingBaseForResponse($storedDomain);
$trackerLink = static function (array $tracker) use ($linkBase, $linkVariables): array {
    // The variables as the link generator and GET /trackers/{id}/url write
    // them: the source's own, then `t202kw=`.
    $variables = \Prosper202\Click\TrackingLinkVariables::query($linkVariables[(int) ($tracker['ppc_network_id'] ?? 0)] ?? [], []);
    // A link whose landing page or redirector is not one of this account's
    // (another account's, or removed since) has no link to give: the page's
    // URL is not this account's to build on, and a direct link would send
    // the visitor somewhere the link was never made for. It is edited to
    // choose one again.
    if ((int) $tracker['named_landing_page_id'] !== 0 && $tracker['landing_page_id'] === null) {
        return ['', 'no landing page', ''];
    }
    if ((int) $tracker['rotator_id'] !== 0 && $tracker['redirector_id'] === null) {
        return ['', 'no redirector', ''];
    }
    if ($tracker['landing_page_id']) {
        // The landing page's own URL, built as GET /trackers/{id}/url builds
        // it: port kept, the id and variables before any #fragment. This list
        // wrote `t202kw=` with no `&` straight onto the id (`t202id=12t202kw=`,
        // an id no tracker has) and after the fragment, dropped the port, and
        // left out the source's variables. A URL with no host to build on has
        // no link either.
        $link = \Api\V3\Controllers\TrackersController::buildLandingPageUrl((string) $tracker['landing_page_url'], (int) $tracker['tracker_id_public'], $variables);
        return [(string) $tracker['landing_page_nickname'], $link === '' ? 'no landing page URL' : 'landing page', $link];
    }
    // A redirector's link or a direct link, by the API's own builder.
    $link = \Api\V3\Controllers\TrackersController::buildDirectUrl(
        $linkBase,
        (int) $tracker['tracker_id_public'],
        ['rotator_id' => $tracker['rotator_id']],
        $variables
    );
    if ($tracker['rotator_id']) {
        return [(string) $tracker['name'], 'redirector', $link];
    }
    return [(string) $tracker['aff_campaign_name'], 'direct link', $link];
};

// A link on the ChatGPT Ads source: the destination URL and tracking
// template Get Links gave it (ChatGptAdsSource::links()), or null.
$chatGptLinks = static function (array $tracker, string $kind) use ($linkBase, $linkVariables): ?array {
    if (!\Prosper202\Setup\ChatGptAdsSource::isSourceRow($tracker) || !in_array($kind, ['landing page', 'redirector', 'direct link'], true)) {
        return null;
    }

    return \Prosper202\Setup\ChatGptAdsSource::links(
        $linkBase,
        (string) $tracker['tracker_id_public'],
        '',
        \Prosper202\Click\TrackingLinkVariables::query($linkVariables[(int) ($tracker['ppc_network_id'] ?? 0)] ?? [], []),
        $kind === 'landing page' ? (string) $tracker['landing_page_url'] : '',
        $kind === 'redirector'
    );
};

// Every link the list gives, newest first, for Check Links in one press:
// it is posted there as if pasted, at most as many as one check takes.
$checkableLinks = [];
foreach ($trackers as $tracker) {
    $link = $trackerLink($tracker)[2];
    if ($link !== '') {
        $checkableLinks[] = $link;
    }
}
$uncheckedLinks = max(0, count($checkableLinks) - \Prosper202\Links\TrackingLinkLint::MAX_LINKS);
$checkableLinks = array_slice($checkableLinks, 0, \Prosper202\Links\TrackingLinkLint::MAX_LINKS);

// Which scheme those links use, and why, under the list.
$schemeNote = p202_setup_link_scheme_note(
    $linkBase,
    \Prosper202\Click\TrackingBaseUrl::storedSchemeForResponse($storedDomain),
    $base . '202-account/account.php#profile',
    'Direct and redirector links use'
);

template_top('Get Trackers'); ?>

<div class="p202-page-header">
	<div class="p202-page-header__icon"><i class="bi bi-link-45deg"></i></div>
	<div class="p202-page-header__text">
		<h1 class="p202-page-header__title">Get Links</h1>
		<p class="p202-page-header__desc">A tracking link for each place you buy traffic: it records the source, the cost and the ad before sending the visitor on.</p>
		<?php if (($edgeDelay = p202_edge_delay($db)) !== '') { ?><p class="p202-page-header__desc"><?php echo p202_setup_e($edgeDelay); ?></p><?php } ?>
	</div>
</div>

<?php
if ($editRefused) {
    echo p202_flash('bad', 'That tracking link is not one of yours, or it was removed, so there is nothing to edit.');
}
$nothingToLink = $campaignOptions === [] && $advancedPageOptions === [] && $rotatorOptions === [];
?>

<div class="row g-4">
	<div class="col-12 col-lg-6">
		<?php if ($nothingToLink) { ?>
			<div class="p202-empty mb-4">
				<i class="bi bi-link-45deg p202-empty__icon"></i>
				<strong class="p202-empty__title">Nothing to link to yet</strong>
				<div>A tracking link sends visitors to a campaign, a landing page or a redirector. Add a campaign first.</div>
				<div class="p202-empty__action"><a class="btn btn-primary btn-sm" href="<?php echo p202_setup_e($base . 'tracking202/setup/aff_campaigns.php'); ?>">Add a campaign</a></div>
			</div>
		<?php } else { ?>
		<section class="p202-panel">
			<div class="p202-panel__head">
				<h2 class="p202-panel__title"><?php echo $showEdit ? 'Edit tracking link' : 'Get a tracking link'; ?></h2>
				<p class="p202-panel__sub"><?php echo $showEdit ? 'The link stays the same; what it records changes.' : 'Test a new link yourself before you run traffic to it.'; ?></p>
			</div>
			<div class="p202-panel__body">
				<form method="post" id="tracking_form" action="<?php echo p202_setup_e($base . 'tracking202/ajax/generate_tracking_link.php'); ?>" data-p202-ajax-target="#tracking-links">
					<?php echo p202_setup_token_field($token); ?>
					<?php if ($showEdit) { ?>
						<input type="hidden" name="edit_tracker" value="1">
						<input type="hidden" name="tracker_id" value="<?php echo p202_setup_e($editTrackerId); ?>">
					<?php } ?>

					<fieldset class="mb-3" id="tracker-type">
						<legend class="form-label">Send visitors to</legend>
						<?php foreach (['0' => 'A campaign, directly or through a simple landing page', '1' => 'An advanced landing page', '2' => 'A redirector'] as $typeValue => $typeLabel) { ?>
							<div class="form-check">
								<input class="form-check-input" type="radio" name="tracker_type" id="tracker_type<?php echo $typeValue; ?>" value="<?php echo $typeValue; ?>"<?php echo $trackerType === (string) $typeValue ? ' checked' : ''; ?>>
								<label class="form-check-label" for="tracker_type<?php echo $typeValue; ?>"><?php echo p202_setup_e($typeLabel); ?></label>
							</div>
						<?php } ?>
					</fieldset>

					<div data-p202-show-when="tracker_type=0" data-p202-disable-hidden<?php echo $trackerType === '0' ? '' : ' hidden'; ?>>
						<div class="mb-3">
							<label class="form-label" for="aff_campaign_id">Campaign</label>
							<select class="form-select" id="aff_campaign_id" name="aff_campaign_id" required>
								<?php echo p202_setup_options($campaignOptions, $pick('aff_campaign_id') !== '' ? $pick('aff_campaign_id') : p202_setup_only_option($campaignOptions), $campaignOptions === [] ? 'No campaigns yet' : 'Choose a campaign'); ?>
							</select>
							<input type="hidden" name="aff_network_id" value="<?php echo p202_setup_e($pick('aff_network_id')); ?>" data-p202-sync-from="#aff_campaign_id" data-p202-sync-attr="network">
						</div>
						<div class="mb-3">
							<label class="form-label" for="method_of_promotion">Visitors land on</label>
							<select class="form-select" id="method_of_promotion" name="method_of_promotion">
								<?php echo p202_setup_options(['directlink' => 'The offer, directly', 'landingpage' => 'A landing page first'], $method); ?>
							</select>
							<div class="form-text">Directly by default: the link goes straight to the campaign URL.</div>
						</div>
						<div class="mb-3" data-p202-show-when="method_of_promotion=landingpage" data-p202-disable-hidden<?php echo $method === 'landingpage' ? '' : ' hidden'; ?>>
							<label class="form-label" for="landing_page_id">Landing page</label>
							<select class="form-select" id="landing_page_id" name="landing_page_id" required data-p202-filter-by="#aff_campaign_id" data-p202-filter-key="campaign" data-p202-filter-empty="No landing pages for this campaign" data-p202-filter-choose="Choose a landing page">
								<?php echo p202_setup_options($simplePageOptions, $trackerType === '0' ? $pick('landing_page_id') : '', 'Choose a landing page'); ?>
							</select>
						</div>
						<div class="mb-3">
							<label class="form-label" for="text_ad_id">Ad copy</label>
							<select class="form-select" id="text_ad_id" name="text_ad_id" data-p202-filter-by="#aff_campaign_id" data-p202-filter-key="campaign" data-p202-ad-preview="#ad-preview">
								<?php echo p202_setup_options($campaignAdOptions, $trackerType === '0' ? $pick('text_ad_id') : '', 'None', '0'); ?>
							</select>
							<div class="form-text">None by default. Choose the ad this link runs behind, and reports split by ad.</div>
						</div>
					</div>

					<div data-p202-show-when="tracker_type=1" data-p202-disable-hidden<?php echo $trackerType === '1' ? '' : ' hidden'; ?>>
						<div class="mb-3">
							<label class="form-label" for="adv_landing_page_id">Advanced landing page</label>
							<select class="form-select" id="adv_landing_page_id" name="landing_page_id" required>
								<?php echo p202_setup_options($advancedPageOptions, $trackerType === '1' ? $pick('landing_page_id') : p202_setup_only_option($advancedPageOptions), $advancedPageOptions === [] ? 'No advanced landing pages yet' : 'Choose a landing page'); ?>
							</select>
						</div>
						<div class="mb-3">
							<label class="form-label" for="adv_text_ad_id">Ad copy</label>
							<select class="form-select" id="adv_text_ad_id" name="text_ad_id" data-p202-filter-by="#adv_landing_page_id" data-p202-filter-key="lp" data-p202-ad-preview="#ad-preview">
								<?php echo p202_setup_options($pageAdOptions, $trackerType === '1' ? $pick('text_ad_id') : '', 'None', '0'); ?>
							</select>
						</div>
					</div>

					<div class="mb-3" data-p202-show-when="tracker_type=2" data-p202-disable-hidden<?php echo $trackerType === '2' ? '' : ' hidden'; ?>>
						<label class="form-label" for="tracker_rotator">Redirector</label>
						<select class="form-select" id="tracker_rotator" name="tracker_rotator" required>
							<?php echo p202_setup_options($rotatorOptions, $pick('rotator_id') !== '' ? $pick('rotator_id') : p202_setup_only_option($rotatorOptions), $rotatorOptions === [] ? 'No redirectors yet' : 'Choose a redirector'); ?>
						</select>
					</div>

					<div class="mb-3" data-p202-show-when="tracker_type=0,1"<?php echo $trackerType === '2' ? ' hidden' : ''; ?>>
						<span class="form-label d-block">Ad preview</span>
						<div class="card" id="ad-preview">
							<div class="card-body py-2">
								<div class="fw-bold text-primary" data-ad="headline">Luxury Cruise to Mars</div>
								<div class="small" data-ad="description">Visit the Red Planet in style. Low-gravity fun for everyone!</div>
								<div class="small text-success" data-ad="display">www.example.com</div>
							</div>
						</div>
					</div>

					<div class="mb-3">
						<label class="form-label" for="ppc_account_id">Traffic source account</label>
						<select class="form-select" id="ppc_account_id" name="ppc_account_id">
							<?php echo p202_setup_options($accountOptions, $pick('ppc_account_id'), 'No traffic source', ''); ?>
						</select>
						<input type="hidden" name="ppc_network_id" value="<?php echo p202_setup_e($pick('ppc_network_id')); ?>" data-p202-sync-from="#ppc_account_id" data-p202-sync-attr="source">
						<div class="form-text">Grouped by traffic source. Without one, clicks on this link report under no source.</div>
					</div>

					<?php if ($publisherOptions !== [] || $grantedPublishers !== []) { ?>
						<div class="mb-3">
							<?php if ($publisherOptions !== []) { ?>
								<label class="form-label" for="publisher_id">Publisher</label>
								<select class="form-select" id="publisher_id" name="publisher_id">
									<?php echo p202_setup_options($publisherOptions, '', 'None', ''); ?>
								</select>
								<div class="form-text">For a link you hand to a publisher: each click on it records the publisher, and [[t202pubid]] in your offer URL sends their publisher id. Analyze &rsaquo; Publishers shows what the link did. Publishers are users with the Publisher role in User management. A click credits only a publisher you have made a link for here or given the Publisher role.</div>
							<?php } ?>
							<?php if ($grantedPublishers !== []) { ?>
								<span class="form-label d-block mt-2">Publishers your links credit</span>
								<ul class="p202-list" id="granted-publishers" data-revoke-url="<?php echo p202_setup_e($base . 'tracking202/ajax/revoke_publisher.php'); ?>" data-revoke-token="<?php echo p202_setup_e((string) ($_SESSION['token'] ?? '')); ?>">
									<?php foreach ($grantedPublishers as $granted) { ?>
										<li class="p202-list__item" data-publisher-id="<?php echo (int) $granted['user_id']; ?>">
											<span class="p202-list__name"><?php echo p202_setup_e($granted['name']); ?></span>
											<?php if (!$granted['credits']) { ?><span class="p202-pill p202-pill--warn" title="Switched off, or without the Publisher role, in User management">not credited now</span><?php } ?>
											<span class="p202-list__actions">
												<button type="button" class="p202-list__action p202-list__action--danger" data-revoke-publisher="<?php echo (int) $granted['user_id']; ?>">stop crediting</button>
											</span>
										</li>
									<?php } ?>
								</ul>
								<div class="form-text">A click on any of your links credits one of these publishers when it carries their publisher id. If you stop crediting one, clicks on their links still count, credited to no publisher, until you make a link for them again.</div>
							<?php } ?>
						</div>
					<?php } ?>

					<fieldset class="mb-3">
						<legend class="form-label">Cost</legend>
						<div class="form-check form-check-inline">
							<input class="form-check-input" type="radio" name="cost_type" id="cost_type_cpc" value="cpc"<?php echo $costType === 'cpc' ? ' checked' : ''; ?>>
							<label class="form-check-label" for="cost_type_cpc">Per click (CPC)</label>
						</div>
						<div class="form-check form-check-inline">
							<input class="form-check-input" type="radio" name="cost_type" id="cost_type_cpa" value="cpa"<?php echo $costType === 'cpa' ? ' checked' : ''; ?>>
							<label class="form-check-label" for="cost_type_cpa">Per conversion (CPA)</label>
						</div>
						<?php foreach (['cpc' => $cpc_value, 'cpa' => $cpa_value] as $kind => $parts) {
							$dollars = $showEdit && $costType === $kind ? (string) ($parts[0] ?? '0') : '0';
							$cents = $showEdit && $costType === $kind ? (string) ($parts[1] ?? '00') : '00'; ?>
							<div class="mt-2" data-p202-show-when="cost_type=<?php echo $kind; ?>"<?php echo $costType === $kind ? '' : ' hidden'; ?>>
								<div class="input-group" style="max-width: 18rem;">
									<span class="input-group-text">$</span>
									<input class="form-control" type="text" inputmode="numeric" name="<?php echo $kind; ?>_dollars" id="<?php echo $kind; ?>_dollars" maxlength="2" value="<?php echo p202_setup_e($dollars); ?>" aria-label="<?php echo strtoupper($kind); ?> dollars">
									<span class="input-group-text">.</span>
									<input class="form-control" type="text" inputmode="numeric" name="<?php echo $kind; ?>_cents" id="<?php echo $kind; ?>_cents" maxlength="5" value="<?php echo p202_setup_e($cents); ?>" aria-label="<?php echo strtoupper($kind); ?> cents">
								</div>
								<div class="form-text">Dollars, then cents: as small as 0.00001.</div>
							</div>
						<?php } ?>
					</fieldset>

					<details class="p202-disclosure mb-3" data-p202-remember="setup-get-links-advanced"<?php echo $showEdit && $cloaking !== '-1' ? ' open' : ''; ?>>
						<summary>Advanced <span class="p202-disclosure__hint">cloaking, keyword, bid and referrer tokens, c1–c4</span></summary>
						<div class="p202-disclosure__body">
							<div class="mb-3" data-p202-show-when="tracker_type=0,1"<?php echo $trackerType === '2' ? ' hidden' : ''; ?>>
								<label class="form-label" for="click_cloaking">Cloaking</label>
								<select class="form-select" id="click_cloaking" name="click_cloaking">
									<?php echo p202_setup_options(['-1' => "The campaign's setting", '0' => 'Off for this link', '1' => 'On for this link'], $cloaking); ?>
								</select>
								<div class="form-text">The campaign decides by default.</div>
							</div>
							<?php foreach ([
								't202kw' => ['Keyword token', 'If the traffic source can insert the keyword, its token: {keyword} on Google Ads, {QueryString} on Bing.'],
								't202b' => ['Bid (dynamic CPC) token', 'If the traffic source can insert the bid, its token, for exact cost per click.'],
								't202ref' => ['Referrer token', 'When the real referrer says little, a token the traffic source fills with a better one.'],
								'c1' => ['Tracking ID c1', 'c1 to c4 carry anything you want to report on, up to 350 characters each.'],
								'c2' => ['Tracking ID c2', ''],
								'c3' => ['Tracking ID c3', ''],
								'c4' => ['Tracking ID c4', ''],
							] as $name => [$label, $hint]) { ?>
								<div class="mb-3">
									<label class="form-label" for="<?php echo $name; ?>"><?php echo p202_setup_e($label); ?></label>
									<input class="form-control" type="text" name="<?php echo $name; ?>" id="<?php echo $name; ?>">
									<?php if ($hint !== '') { ?><div class="form-text"><?php echo p202_setup_e($hint); ?></div><?php } ?>
								</div>
							<?php } ?>
						</div>
					</details>

					<div class="p202-form-actions">
						<?php if ($showEdit) { ?>
							<a class="btn btn-link" href="<?php echo p202_setup_e($self); ?>">Cancel</a>
						<?php } ?>
						<button type="submit" class="btn btn-primary" id="get-links"><?php echo $showEdit ? 'Update tracking link' : 'Get tracking link'; ?></button>
					</div>
				</form>
			</div>
		</section>

		<section class="p202-panel mt-4" aria-live="polite">
			<div class="p202-panel__head">
				<h2 class="p202-panel__title">Your link</h2>
			</div>
			<div class="p202-panel__body" id="tracking-links">
				<p class="text-body-secondary mb-0">Choose where visitors go, then Get tracking link: the link appears here, ready to copy.</p>
			</div>
		</section>
		<?php } ?>
	</div>

	<div class="col-12 col-lg-6">
		<section class="p202-panel" id="tracker-list-panel" data-p202-refresh-after="#tracking-links">
			<div class="p202-panel__head">
				<h2 class="p202-panel__title">Your tracking links</h2>
				<span class="p202-pill p202-pill--accent"><?php echo count($trackers); ?></span>
				<?php if (count($trackers) > 5) { ?>
					<div class="p202-panel__aside"><?php echo p202_setup_list_filter('tracker-list', 'Filter links…'); ?></div>
				<?php } ?>
			</div>
			<div class="p202-panel__body">
				<?php if ($trackers === []) { ?>
					<p class="text-body-secondary mb-0">None yet. The links you get are kept here, to copy or change later.</p>
				<?php } else { ?>
					<ul class="p202-list" id="tracker-list" data-delete-url="<?php echo p202_setup_e($base . 'tracking202/ajax/delete_tracker.php'); ?>">
						<?php $anyOnLinkBase = false;
						foreach ($trackers as $tracker) {
							[$name, $kind, $link] = $trackerLink($tracker);
							$chatGpt = $chatGptLinks($tracker, $kind);
							$anyOnLinkBase = $anyOnLinkBase || in_array($kind, ['redirector', 'direct link'], true);
							$tid = (int) $tracker['tracker_id']; ?>
							<li class="p202-list__item" data-p202-filter-text="<?php echo p202_setup_e($name); ?>" data-tracker-id="<?php echo $tid; ?>">
								<span class="p202-list__name"><?php echo p202_setup_e($name !== '' ? $name : 'Untitled'); ?></span>
								<span class="p202-pill<?php echo $link === '' ? ' p202-pill--warn' : ''; ?>"><?php echo p202_setup_e($kind); ?></span>
								<?php if ($chatGpt !== null) { ?><span class="p202-pill p202-pill--accent">ChatGPT Ads</span><?php } ?>
								<span class="p202-list__actions">
									<?php if ($chatGpt !== null) { ?>
										<button type="button" class="p202-list__action p202-copy" data-p202-copy="<?php echo p202_setup_e($chatGpt['destination_url']); ?>" data-chatgpt-ads="destination_url" title="The destination URL for the ad in Ads Manager">copy destination URL</button>
										<button type="button" class="p202-list__action p202-copy" data-p202-copy="<?php echo p202_setup_e($chatGpt['tracking_template']); ?>" data-chatgpt-ads="tracking_template" title="The tracking template for the ad's tracking settings in Ads Manager">copy tracking template</button>
										<button type="button" class="p202-list__action p202-copy" data-p202-copy="<?php echo p202_setup_e($link); ?>" title="The link with every variable, for anywhere but Ads Manager">copy full link</button>
									<?php } elseif ($link !== '') { ?>
										<button type="button" class="p202-list__action p202-copy" data-p202-copy="<?php echo p202_setup_e($link); ?>">copy</button>
									<?php } ?>
									<a class="p202-list__action" href="<?php echo p202_setup_e($self . '?edit_tracker_id=' . $tracker['tracker_id_public']); ?>">edit</a>
									<?php if ($userObj->hasPermission("remove_tracker")) { ?>
										<button type="button" class="p202-list__action p202-list__action--danger" data-delete-tracker="<?php echo $tid; ?>">remove</button>
									<?php } ?>
								</span>
								<span class="p202-list__meta">ID <?php echo $tid; ?> · made <?php echo p202_setup_e(date('M j, Y', (int) $tracker['tracker_time'])); ?></span>
							</li>
						<?php } ?>
					</ul>
					<?php if ($anyOnLinkBase) { ?>
						<div class="mt-3"><?php echo $schemeNote; ?></div>
					<?php } ?>
					<?php if ($checkableLinks !== []) { ?>
						<form class="mt-3" method="post" action="<?php echo p202_setup_e($base . 'tracking202/setup/check_links.php'); ?>">
							<?php echo p202_setup_token_field($token); ?>
							<textarea name="links" hidden><?php echo p202_setup_e(implode("\n", $checkableLinks)); ?></textarea>
							<button type="submit" class="btn btn-outline-secondary btn-sm"><i class="bi bi-check2-square"></i> Check <?php echo count($checkableLinks) === 1 ? 'this link' : 'these ' . count($checkableLinks) . ' links'; ?></button>
							<span class="form-text ms-2">In Setup › Check Links, against your trackers.<?php echo $uncheckedLinks > 0 ? ' The newest ' . count($checkableLinks) . '; paste the other ' . $uncheckedLinks . ' there.' : ''; ?></span>
						</form>
					<?php } ?>
				<?php } ?>
			</div>
		</section>
	</div>
</div>

<?php echo p202_setup_script_tag($base); ?>
<?php template_bottom();
