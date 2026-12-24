<?php
declare(strict_types=1);
include_once(substr(__DIR__, 0,-18) . '/202-config/connect.php');

AUTH::require_user();

if (!$userObj->hasPermission("access_to_setup_section")) {
	header('location: '.get_absolute_url().'tracking202/');
	die();
}

require_once __DIR__ . '/_includes/setup_ui.php';
require_once __DIR__ . '/_includes/saved_postbacks.php';
require_once dirname(__DIR__, 2) . '/202-config/functions-account-ui.php';

/*
 * Setup › Postback / Pixel: the conversion pixels and postback URLs, built
 * in the browser from three choices (p202-setup.js, "postback builder"). The
 * page renders every snippet for the defaults, so the URLs are complete
 * without its script; the script only rewrites them as the amount, sub id,
 * campaign or protocol change. They carry the account's token, or with
 * ?postback=<id> name that saved postback and carry its own.
 *
 * What posts is the saved postbacks (_includes/saved_postbacks.php), which
 * ask for access_to_api_integrations as the account's own setting does, and
 * the test conversion below them (202-account/ajax/tracking-check.php).
 *
 * The protocol is decided, not asked (UI standard, rule 3), as GET
 * /conversions/postback-code decides it: the tracking domain's own when it
 * is saved with one, otherwise HTTPS when this page was served over HTTPS
 * (p202TrackingBaseForResponse()). The choice stays under Advanced for an
 * install whose tracking domain answers differently.
 */

$account = (int) $_SESSION['user_id'];
$mayManage = $userObj->hasPermission('access_to_api_integrations');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
	if (!AUTH::check_csrf_token()) {
		p202_account_flash('bad', P202_ACCOUNT_TOKEN_REFUSED);
		p202_account_redirect(P202_SAVED_POSTBACKS_PAGE);
	}
	if (!$mayManage) {
		p202_account_flash('bad', 'Your role may not change postbacks: that needs access to Account › API Integrations. Nothing was changed.');
		p202_account_redirect(P202_SAVED_POSTBACKS_PAGE);
	}
	p202_saved_postbacks_save($db, $account, (int) $_SESSION['user_own_id'], $_POST);
}

$base = get_absolute_url();
$storedDomain = p202StoredTrackingDomain();
$linkBase = p202TrackingBaseForResponse($storedDomain);
$secure = str_starts_with($linkBase, 'https://');
$campaignOptions = p202_setup_campaign_options($db, $account);

// The account's postback token, minted the first time a URL is handed out:
// every URL carries it (Prosper202\Conversion\PostbackAuth).
$postbackAuth = null;
try {
	$postbackAuth = (new \Prosper202\Conversion\PostbackAuth\PostbackAuthStore(new \Prosper202\Database\Connection($db)))
		->ensureCredentials($account, time());
} catch (\Throwable $postbackAuthError) {
	error_log('get_postback.php: the postback token could not be read: ' . $postbackAuthError->getMessage());
}
$postbackToken = (string) ($postbackAuth->token ?? '');

// The saved postbacks, and the one these URLs are for. One that cannot be
// shown leaves no URLs of the account's in its place.
$now = time();
$savedPostbacks = null;
$open = null;
$openShown = null;
$openReady = null;
$openMissing = false;
try {
	$savedStore = new \Prosper202\Conversion\PostbackAuth\SavedPostbackStore(new \Prosper202\Database\Connection($db));
	$savedPostbacks = $savedStore->all($account, $now);
	if (isset($_GET['postback'])) {
		$openId = \Prosper202\Http\PostedId::read($_GET['postback']);
		$open = $openId === null ? null : $savedStore->find($account, $openId, $now);
		$openMissing = $open === null;
	}
	if ($open !== null) {
		$openShown = $savedStore->shown($open, $now);
		$postbackToken = (string) $openShown['settings']->token;
	}
} catch (\Throwable $savedError) {
	error_log('get_postback.php: the saved postbacks could not be read: ' . $savedError->getMessage());
	$savedPostbacks = null;
	$openMissing = isset($_GET['postback']);
}
if ($open !== null && $mayManage) {
	try {
		$openReady = (new \Prosper202\Conversion\PostbackAuth\PostbackAuthReadiness(new \Prosper202\Database\Connection($db)))->forPostback($open, $now);
	} catch (\Throwable $openReadyError) {
		error_log('get_postback.php: what a saved postback\'s requests carried could not be read: ' . $openReadyError->getMessage());
	}
}
$urlsMode = $open === null ? ($postbackAuth->mode ?? null) : $open->mode;
$urlsReady = $openMissing || ($open === null ? $postbackAuth !== null : $postbackToken !== '');

/** The snippets for the defaults: no amount, no campaign, no sub id. */
$root = $linkBase . 'tracking202/static/';
// Prosper202\Setup\PostbackCode builds them, as it does for the REST API
// (GET /conversions/postback-code); the script rebuilds the same strings.
$built = \Prosper202\Setup\PostbackCode::snippets($root, '', '', '', $postbackToken, $open === null ? '' : $open->publicId);
$snippets = [
	'simple_pixel' => $built['simple']['pixel'],
	'simple_postback' => $built['simple']['postback_url'],
	'advanced_pixel' => $built['advanced']['pixel'],
	'advanced_postback' => $built['advanced']['postback_url'],
	'universal_js' => $built['universal']['javascript'],
	'universal_iframe' => $built['universal']['iframe'],
];

template_top('Pixel And Postback URLs');
?>

<div class="p202-page-header">
	<div class="p202-page-header__icon"><i class="bi bi-arrow-left-right"></i></div>
	<div class="p202-page-header__text">
		<h1 class="p202-page-header__title">Postback / Pixel</h1>
		<p class="p202-page-header__desc">Report conversions back to Prosper202: a pixel on the thank-you page, or a postback URL the network calls.</p>
	</div>
</div>

<div id="your-urls">
<?php echo p202_account_render_flashes(); ?>
<?php if ($openMissing) { ?>
<div class="alert alert-warning" role="alert"><?php echo $savedPostbacks === null ? 'That saved postback could not be read just now.' : 'That saved postback is not here: it was deleted, or it is not yours.'; ?>
	<a href="<?php echo p202_setup_e($base . P202_SAVED_POSTBACKS_PAGE); ?>">Use your account's URLs</a>, or choose another below.</div>
<?php } elseif (!$urlsReady) { ?>
<div class="alert alert-danger" role="alert"><?php echo $open === null
	? 'Your postback token could not be read just now, so these URLs carry none, and an account that requires one refuses them. Reload the page; if it persists, see the server\'s error log.'
	: 'The token of this saved postback cannot be opened, so these URLs carry none. Rotate its token below to make a new one.'; ?></div>
<?php } else { ?>
<?php if ($open === null && $postbackAuth?->recoveryNotice() !== null) { ?>
<div class="alert alert-warning" role="alert"><?php echo p202_setup_e((string) $postbackAuth->recoveryNotice()); ?></div>
<?php } ?>
<?php if ($open !== null) { ?>
<p class="mb-2" id="urls-of"><strong><?php echo p202_setup_e('These URLs are for ' . $open->name . ' only.'); ?></strong>
	<a href="<?php echo p202_setup_e($base . P202_SAVED_POSTBACKS_PAGE); ?>">Use your account's URLs instead</a></p>
<?php } ?>
<p class="p202-decided mb-3"><i class="bi bi-shield-lock"></i> <?php
$who = $open === null ? 'Your account' : 'This postback';
echo match ($urlsMode) {
	\Prosper202\Conversion\PostbackAuth\PostbackAuthMode::TOKEN => $who . ' accepts only postbacks and pixels that carry its token (<code>p202_token</code>), as these URLs do, or a signature.',
	\Prosper202\Conversion\PostbackAuth\PostbackAuthMode::OFF => $who . ' also accepts postbacks and pixels without a token. These URLs carry it; once your networks use them, require it.',
	\Prosper202\Conversion\PostbackAuth\PostbackAuthMode::SIGNED => '<strong>' . $who . ' accepts only signed postbacks</strong>, so these URLs are refused as they are: the token alone is not enough, and the pixels below cannot sign, so they are refused. Sign each postback with '
		. ($open === null ? 'your' : 'its') . ' signing secret, or accept the token again.',
	default => '',
}; ?>
<?php if ($open === null) { ?>
	<a href="<?php echo p202_setup_e($base . '202-account/api-integrations.php#postback-auth'); ?>">Postback authentication settings</a>
<?php } elseif ($mayManage) { ?>
	<a href="#saved-postback">Change it</a>
<?php } ?></p>
<?php } ?>
</div>

<?php if (!$openMissing) { ?>
<div class="row g-4 mb-4" data-postback-builder data-postback-id="<?php echo p202_setup_e($open === null ? '' : $open->publicId); ?>" data-postback-token="<?php echo p202_setup_e($postbackToken); ?>" data-root-path="<?php echo p202_setup_e(substr($root, (int) strpos($root, '://') + 3)); ?>">
	<div class="col-12 col-lg-5">
		<section class="p202-panel">
			<div class="p202-panel__head">
				<h2 class="p202-panel__title">Your pixel</h2>
				<p class="p202-panel__sub">The simple pixel suits most campaigns.</p>
			</div>
			<div class="p202-panel__body">
				<form id="tracking_form" onsubmit="return false;">
					<fieldset class="mb-3" id="pixel-type">
						<legend class="form-label">Pixel type</legend>
						<div class="form-check">
							<input class="form-check-input" type="radio" name="pixel_type" id="pixel_type0" value="0" checked>
							<label class="form-check-label" for="pixel_type0">Simple: one click tracked at a time</label>
						</div>
						<div class="form-check">
							<input class="form-check-input" type="radio" name="pixel_type" id="pixel_type1" value="1">
							<label class="form-check-label" for="pixel_type1">Advanced: several clicks at once, per campaign</label>
						</div>
						<div class="form-check">
							<input class="form-check-input" type="radio" name="pixel_type" id="pixel_type2" value="2">
							<label class="form-check-label" for="pixel_type2">Universal smart pixel: also fires your traffic sources' pixels</label>
						</div>
					</fieldset>

					<div class="mb-3" data-p202-show-when="pixel_type=1" hidden>
						<label class="form-label" for="aff_campaign_id">Campaign</label>
						<select class="form-select" id="aff_campaign_id" name="aff_campaign_id">
							<?php echo p202_setup_options($campaignOptions, null, 'Choose a campaign', ''); ?>
						</select>
						<div class="form-text">Fills the <code>cid</code> the advanced pixel reports under.</div>
					</div>

					<div class="mb-3">
						<label class="form-label" for="subid_value">Sub id placeholder</label>
						<input class="form-control" type="text" name="subid_value" id="subid_value" placeholder="{aff_sub}" list="subid-formats">
						<datalist id="subid-formats"><option value="{aff_sub}">HasOffers</option><option value="#s2#">Cake</option><option value="xxC1xx">HitPath</option><option value="[=SID=]">LinkTrust</option><option value="%subid1%"></option><option value="#s1#"></option></datalist>
						<div class="form-text">Your network's token for the sub id, such as <code>{aff_sub}</code> or <code>#s1#</code>; empty leaves <code>subid=</code> for you to fill.</div>
					</div>

					<details class="p202-disclosure" data-p202-remember="setup-postback-advanced">
						<summary>Advanced <span class="p202-disclosure__hint">amount, protocol</span></summary>
						<div class="p202-disclosure__body">
							<div class="mb-3">
								<label class="form-label" for="amount_value">Amount</label>
								<input class="form-control" type="text" inputmode="decimal" name="amount_value" id="amount_value">
								<div class="form-text">Empty by default, so each conversion pays the campaign's payout. An amount here overrides it.</div>
							</div>
							<fieldset id="secure-pixels">
								<legend class="form-label">Protocol</legend>
								<div class="form-check form-check-inline">
									<input class="form-check-input" type="radio" name="secure_type" id="secure_type0" value="0"<?php echo $secure ? '' : ' checked'; ?>>
									<label class="form-check-label" for="secure_type0">http://</label>
								</div>
								<div class="form-check form-check-inline">
									<input class="form-check-input" type="radio" name="secure_type" id="secure_type1" value="1"<?php echo $secure ? ' checked' : ''; ?>>
									<label class="form-check-label" for="secure_type1">https://</label>
								</div>
								<div class="form-text">Use https:// only when your tracking domain has a certificate.</div>
							</fieldset>
						</div>
					</details>
					<p class="p202-decided mt-2 mb-0"><i class="bi bi-check2-circle"></i> <span data-postback-decided><?php echo p202_setup_e(p202_setup_link_scheme_sentence($linkBase, \Prosper202\Click\TrackingBaseUrl::storedSchemeForResponse($storedDomain))); ?></span> <a href="#secure-pixels" data-postback-change>change</a></p>
				</form>
			</div>
		</section>
	</div>

	<div class="col-12 col-lg-7">
		<section class="p202-panel" data-p202-show-when="pixel_type=0">
			<div class="p202-panel__head"><h2 class="p202-panel__title">Simple pixel and postback</h2></div>
			<div class="p202-panel__body">
				<p>Put the pixel on your conversion or thank-you page. It records the conversion whenever it loads.</p>
				<?php echo p202_setup_code_box($snippets['simple_pixel'], ['label' => 'Global tracking pixel', 'id' => 'unsecure_pixel']); ?>
				<p>Or give the network this postback URL for server-to-server tracking: it calls it with the sub id when a conversion happens. If the network only supports <code>sid</code>, change <code>?subid=</code> to <code>?sid=</code>.</p>
				<?php echo p202_setup_code_box($snippets['simple_postback'], ['label' => 'Global postback URL', 'id' => 'unsecure_postback']); ?>
			</div>
		</section>
		<section class="p202-panel" data-p202-show-when="pixel_type=1" hidden>
			<div class="p202-panel__head"><h2 class="p202-panel__title">Advanced pixel and postback</h2></div>
			<div class="p202-panel__body">
				<p>For several clicks at once: the campaign you choose fills <code>cid</code>, so each conversion lands on its own campaign.</p>
				<?php echo p202_setup_code_box($snippets['advanced_pixel'], ['label' => 'Advanced global tracking pixel', 'id' => 'unsecure_pixel_2']); ?>
				<?php echo p202_setup_code_box($snippets['advanced_postback'], ['label' => 'Advanced global postback URL', 'id' => 'unsecure_postback_2']); ?>
			</div>
		</section>
		<section class="p202-panel" data-p202-show-when="pixel_type=2" hidden>
			<div class="p202-panel__head"><h2 class="p202-panel__title">Universal smart pixel</h2></div>
			<div class="p202-panel__body">
				<p>Records the conversion and fires your traffic sources' pixels too. The JavaScript version carries a fallback for browsers without JavaScript.</p>
				<?php echo p202_setup_code_box($snippets['universal_js'], ['label' => 'JavaScript universal smart pixel', 'id' => 'unsecure_universal_pixel_js', 'long' => true]); ?>
				<?php echo p202_setup_code_box($snippets['universal_iframe'], ['label' => 'Iframe universal smart pixel', 'id' => 'unsecure_universal_pixel']); ?>
			</div>
		</section>
	</div>
</div>
<?php } ?>

<div class="row g-4">
	<div class="col-12 col-lg-5">
		<section class="p202-panel" id="saved-postbacks">
			<div class="p202-panel__head">
				<h2 class="p202-panel__title">Saved postbacks</h2>
				<p class="p202-panel__sub">One per network, each with its own token, so replacing one leaves the others working.</p>
			</div>
			<div class="p202-panel__body">
				<?php if ($savedPostbacks === null) { ?>
				<p class="text-danger mb-0">Your saved postbacks could not be read just now. Reload the page; if it persists, see the server's error log.</p>
				<?php } else {
					echo p202_saved_postbacks_list($savedPostbacks, $open?->id, $base, $mayManage, $now);
					$page = $base . P202_SAVED_POSTBACKS_PAGE;
					$formToken = (string) ($_SESSION['token'] ?? '');
					if ($mayManage && $postbackAuth !== null) { ?>
				<div class="mt-3"><?php echo p202_saved_postback_new_form($page, $formToken, $postbackAuth->mode); ?></div>
				<?php echo $savedPostbacks === [] ? '' : p202_saved_postbacks_apply_form($postbackAuth, $savedPostbacks, $page, $formToken); ?>
					<?php } elseif (!$mayManage) { ?>
				<p class="form-text mb-0">Making or changing one needs access to Account › API Integrations.</p>
					<?php }
				} ?>
			</div>
		</section>
	</div>
	<?php if ($open !== null && $openShown !== null && $mayManage && $postbackAuth !== null) { ?>
	<div class="col-12 col-lg-7">
		<?php echo p202_saved_postback_panel($open, $openShown, $openReady, $postbackAuth->mode, $base . P202_SAVED_POSTBACKS_PAGE, (string) ($_SESSION['token'] ?? ''), $now); ?>
	</div>
	<?php } ?>
</div>

<?php if (!$openMissing) { ?>
<section class="p202-panel mt-4" id="test-conversion">
	<div class="p202-panel__head">
		<h2 class="p202-panel__title">Send a test conversion</h2>
	</div>
	<div class="p202-panel__body">
		<form method="post" class="mb-3" action="<?php echo p202_setup_e($base . '202-account/ajax/tracking-check.php'); ?>" data-p202-ajax-target="#test-conversion-result">
			<input type="hidden" name="token" value="<?php echo p202_setup_e((string) $_SESSION['token']); ?>">
			<div class="mb-3">
				<label class="form-label" for="test-conversion-url">The postback or pixel URL you gave your network</label>
				<input class="form-control" type="text" id="test-conversion-url" name="url" required maxlength="<?php echo \Prosper202\Setup\TrackingCheck\TestUrl::MAX_LENGTH; ?>" placeholder="<?php echo p202_setup_e($root . 'gpb.php?amount={payout}&subid={aff_sub}'); ?>" autocomplete="off" spellcheck="false">
				<div class="form-text">Prosper202 records a test click, fills in the URL as your network would, and shows what was recorded. Your reports leave the test out, and nothing is sent to an ad platform.</div>
			</div>
			<button type="submit" class="btn btn-primary"><i class="bi bi-send-check"></i> Send a test conversion</button>
		</form>
		<div id="test-conversion-result" aria-live="polite"></div>
	</div>
</section>
<?php } ?>

<?php echo p202_setup_script_tag($base); ?>
<?php template_bottom();
