<?php

declare(strict_types=1);

include_once(substr(__DIR__, 0, -18) . '/202-config/connect.php');

AUTH::require_user();

if (!$userObj->hasPermission('access_to_setup_section')) {
	header('location: ' . get_absolute_url() . 'tracking202/');
	die();
}

require_once __DIR__ . '/_includes/setup_ui.php';

use Api\V3\Controllers\CampaignsController;
use Api\V3\Controllers\SetupTemplatesController;
use Api\V3\Controllers\TrackersController;
use Api\V3\Exception\HttpException;
use Api\V3\Exception\ValidationException;
use Api\V3\Exception\WriteCommittedException;
use Prosper202\Setup\SetupTemplates;

/*
 * Setup › Start from a Template: a campaign made from an ad platform and an
 * affiliate network of SetupTemplates, through POST /api/v3/campaigns/setup's
 * own handler (CampaignsController::setup()), so the page and the API make
 * the same records.
 *
 * A made campaign is shown on this page's own address (?made=<tracker>), so a
 * reload makes no second one; form_key does the same for a form posted twice.
 * ?postback=<network> shows that network's postback URL alone.
 */

$base = get_absolute_url();
$self = $base . 'tracking202/setup/campaign_template.php';
$userId = (int) $_SESSION['user_id'];
$token = (string) ($_SESSION['token'] ?? '');
$sources = SetupTemplates::sources();
$networks = SetupTemplates::networks();

/** What setup() names a field, by this form's name for it. */
$fieldOf = [
	'template.source' => 'source',
	'template.network' => 'network',
	'ppc_network' => 'ppc_account_id',
	'ppc_account' => 'ppc_account_id',
	'aff_network' => 'aff_network_id',
	'campaign.aff_campaign_name' => 'offer_name',
	'campaign.aff_campaign_url' => 'offer_url',
	'campaign.aff_campaign_payout' => 'payout',
	'landing_page.landing_page_nickname' => 'page_name',
	'landing_page.landing_page_url' => 'page_url',
	'tracker.click_cpc' => 'cpc',
];
$form = array_fill_keys([...array_values($fieldOf), 'form_key'], '');
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
	foreach (array_keys($form) as $field) {
		$form[$field] = is_string($_POST[$field] ?? null) ? trim($_POST[$field]) : '';
	}
	$last = is_array($_SESSION['campaign_template'] ?? null) ? $_SESSION['campaign_template'] : [];
	if (!AUTH::check_csrf_token()) {
		$errors['token'] = 'That form had expired. Check it over and choose Create campaign again.';
	} elseif ($form['form_key'] !== '' && ($last['form'] ?? null) === $form) {
		header('location: ' . $self . '?made=' . (int) $last['tracker_id']);
		die();
	} else {
		$required = ['source' => 'Choose where you buy the traffic.', 'network' => 'Choose the network the offer is from.',
			'offer_name' => 'Name the offer.', 'payout' => 'Enter what one conversion pays you. The network\'s postback can report another amount.'];
		foreach ($required as $field => $why) {
			if ($form[$field] === '') {
				$errors[$field] = $why;
			}
		}
		foreach (['offer_url' => 'Paste the offer\'s link, starting with http:// or https://.', 'page_url' => 'Start the landing page\'s address with http:// or https://.'] as $field => $why) {
			if (preg_match('~^https?://[^/\s]+~i', $form[$field]) !== 1 && ($field === 'offer_url' || $form[$field] !== '')) {
				$errors[$field] = $why;
			}
		}
		if ($form['page_name'] !== '' && $form['page_url'] === '') {
			$errors['page_url'] = 'Enter the landing page\'s address, or clear its name.';
		}
	}
	if ($errors === []) {
		$body = [
			'template' => ['source' => $form['source'], 'network' => $form['network']],
			'campaign' => ['aff_campaign_name' => $form['offer_name'], 'aff_campaign_url' => $form['offer_url'], 'aff_campaign_payout' => $form['payout']],
		];
		foreach (['ppc_account' => 'ppc_account_id', 'aff_network' => 'aff_network_id'] as $part => $field) {
			if ($form[$field] !== '') {
				$body[$part] = $form[$field];
			}
		}
		if ($form['page_url'] !== '') {
			$body['landing_page'] = ['landing_page_url' => $form['page_url'],
				'landing_page_nickname' => $form['page_name'] !== '' ? $form['page_name'] : mb_substr($form['offer_name'], 0, 50)];
		}
		if ($form['cpc'] !== '') {
			$body['tracker'] = ['click_cpc' => $form['cpc']];
		}
		try {
			$made = (new CampaignsController($db, $userId))->setup($body, false)['data'];
			$_SESSION['campaign_template'] = ['form' => $form, 'tracker_id' => (int) $made['tracker']['tracker_id'],
				'source' => $form['source'], 'network' => $form['network'], 'reused' => $made['reused'],
				'missing' => array_column($made['template']['missing_variables'], 'name'),
				'link_warnings' => array_values(array_filter($made['template']['warnings'], static fn (string $w): bool => str_starts_with($w, 'aff_campaign_url ')))];
			header('location: ' . $self . '?made=' . (int) $made['tracker']['tracker_id']);
			die();
		} catch (ValidationException $e) {
			foreach ($e->getFieldErrors() as $field => $why) {
				$to = $fieldOf[$field] ?? (string) $field;
				// Nothing chosen under Advanced, so what is refused is the template's own pick between several.
				$errors[$to] = match (($form[$to] ?? null) === '' ? (string) $field : '') {
					'ppc_network', 'ppc_account' => 'You have more than one ' . $sources[$form['source']]['name'] . ' traffic source or account. Choose the one to use.',
					'aff_network' => 'You have more than one category called ' . $networks[$form['network']]['name'] . '. Choose the one to use.',
					default => $why,
				};
			}
		} catch (WriteCommittedException $e) {
			error_log('campaign_template.php: ' . $e->getMessage() . ' ' . $e->getPrevious()?->getMessage());
			$errors['saved'] = 'The campaign may have been created, but its links could not be read. Look under Campaigns and Get Links before you try again.';
		} catch (HttpException | \mysqli_sql_exception | \Prosper202\Database\Exceptions\QueryException $e) {
			error_log('campaign_template.php: ' . $e->getMessage() . ' ' . $e->getPrevious()?->getMessage());
			$errors['saved'] = 'The campaign could not be created, and nothing was saved. Try again in a moment; if it persists, see the server\'s error log.';
		}
	}
}

// ─── What there is to show ──────────────────────────────────────────────
$postbackOf = static fn (string $network): array
	=> (new SetupTemplatesController($db, $userId))->withPostback(['data' => ['template' => ['network' => $network]]], null)['data']['postback'];
$result = null;
$made = is_array($_SESSION['campaign_template'] ?? null) ? $_SESSION['campaign_template'] : [];
if ($errors === [] && is_string($_GET['made'] ?? null) && $made !== [] && $_GET['made'] === (string) $made['tracker_id']) {
	try {
		$link = (new TrackersController($db, $userId))->getTrackingUrl((int) $made['tracker_id'])['data']['direct_url'];
		$result = $made + ['link' => $link];
	} catch (HttpException $e) {
		error_log('campaign_template.php: ' . $e->getMessage());
		$errors['saved'] = 'That campaign\'s link could not be read. Get Links has it.';
	}
}

$postbackNetwork = $result['network'] ?? (is_string($_GET['postback'] ?? null) && isset($networks[$_GET['postback']]) ? $_GET['postback'] : '');
$postback = $postbackNetwork === '' ? null : $postbackOf($postbackNetwork);

if ($result === null) {
	$accountOptions = [];
	foreach (p202_setup_rows($db, "SELECT a.ppc_account_id, a.ppc_account_name, n.ppc_network_id, n.ppc_network_name
		FROM 202_ppc_accounts AS a INNER JOIN 202_ppc_networks AS n ON (n.ppc_network_id = a.ppc_network_id AND n.user_id = a.user_id)
		WHERE a.user_id = '" . $userId . "' AND a.ppc_account_deleted = 0 AND n.ppc_network_deleted = 0
		ORDER BY n.ppc_network_name, n.ppc_network_id, a.ppc_account_name") as $row) {
		$group = 'n' . $row['ppc_network_id'];
		$accountOptions[$group]['label'] = (string) $row['ppc_network_name'];
		$accountOptions[$group]['options'][(string) $row['ppc_account_id']] = (string) $row['ppc_account_name'];
	}
	$categoryOptions = array_column(p202_setup_rows($db, "SELECT aff_network_id, aff_network_name FROM 202_aff_networks
		WHERE user_id = '" . $userId . "' AND aff_network_deleted = 0 ORDER BY aff_network_name"), 'aff_network_name', 'aff_network_id');
}
$advanced = ['ppc_account_id', 'aff_network_id', 'page_name', 'page_url', 'cpc'];
$advancedOpen = array_filter($advanced, static fn (string $field): bool => isset($errors[$field]) || $form[$field] !== '') !== [];
$partNames = ['aff_network' => 'category', 'ppc_network' => 'traffic source', 'ppc_account' => 'traffic source account'];
/** @param list<string> $notes */
$noteList = static fn (array $notes): string => $notes === [] ? ''
	: '<ul class="mb-0">' . implode('', array_map(static fn (string $note): string => '<li>' . p202_setup_e($note) . '</li>', $notes)) . '</ul>';
$nameOf = static fn (array $entry): string => $entry['name'];
/** @param array{url: ?string, auth_mode: ?string, recovered: ?string, notes: list<string>} $postback */
$postbackBody = static fn (array $postback): string => ($postback['url'] !== null
		? p202_setup_code_box($postback['url'], ['id' => 'postback_url'])
		: '<p>The postback URL could not be read just now. Reload this page to try again.</p>')
	. ($postback['auth_mode'] === 'signed'
		? p202_flash('warn', 'Your account accepts only signed postbacks, so this URL is refused as it is. Accept the token again under Postback authentication, on API Integrations.') : '')
	. ($postback['recovered'] !== null ? p202_flash('warn', $postback['recovered']) : '')
	. $noteList($postback['notes']);

template_top('Start from a Template');
?>

<div class="p202-page-header">
	<div class="p202-page-header__icon"><i class="bi bi-magic"></i></div>
	<div class="p202-page-header__text">
		<h1 class="p202-page-header__title">Start from a Template</h1>
		<p class="p202-page-header__desc">Choose where you buy traffic and which network the offer is from, and get the tracking link and the postback URL.</p>
	</div>
</div>

<?php echo p202_setup_error_flashes($errors, array_values($fieldOf)); ?>

<?php if ($result !== null) {
	$sourceName = $sources[$result['source']]['name'];
	?>
<?php echo p202_flash('ok', 'Your campaign is ready. Paste these two links where they go.'); ?>
<?php if ($result['form']['page_url'] !== '') { ?>
<p class="p202-decided"><i class="bi bi-code-slash"></i> Your landing page also needs its code before it tracks. <a href="<?php echo p202_setup_e($base . 'tracking202/setup/get_landing_code.php'); ?>">Get LP Code</a></p>
<?php } ?>
<?php foreach ($result['link_warnings'] as $warning) {
	echo p202_flash('warn', 'The offer link' . substr($warning, strlen('aff_campaign_url')) . '.');
}
if ($result['missing'] !== []) {
	echo p202_flash('warn', 'Your traffic source was there already and was not changed. It lacks these ' . $sourceName . ' variables: '
		. implode(', ', $result['missing']) . '. Add the ones you want under Traffic Sources.');
} ?>
<div class="row g-4">
	<div class="col-12 col-lg-6">
		<section class="p202-panel">
			<div class="p202-panel__head">
				<h2 class="p202-panel__title">1. Your tracking link</h2>
				<span class="p202-panel__sub">Use it as your ad's link in <?php echo p202_setup_e($sourceName); ?>.</span>
			</div>
			<div class="p202-panel__body">
				<?php echo p202_setup_code_box($result['link'], ['id' => 'tracking_link']); ?>
				<?php echo $noteList($sources[$result['source']]['notes']); ?>
			</div>
		</section>
	</div>
	<div class="col-12 col-lg-6">
		<section class="p202-panel">
			<div class="p202-panel__head">
				<h2 class="p202-panel__title">2. Your postback URL</h2>
				<span class="p202-panel__sub">Give it to <?php echo p202_setup_e($networks[$result['network']]['name']); ?>, so your conversions come back.</span>
			</div>
			<div class="p202-panel__body">
				<?php echo $postbackBody($postback); ?>
			</div>
		</section>
	</div>
</div>
<?php if ($result['reused'] !== []) { ?>
<p class="p202-decided mt-3"><i class="bi bi-check2-circle"></i> Used the <?php echo p202_setup_e(implode(', ', array_map(static fn (string $part): string => $partNames[$part], $result['reused']))); ?> you had already, unchanged. <a href="<?php echo p202_setup_e($base . 'tracking202/setup/ppc_accounts.php'); ?>">Traffic Sources</a></p>
<?php } ?>
<div class="p202-form-actions mt-3">
	<a class="btn btn-secondary" href="<?php echo p202_setup_e($self); ?>">Create another</a>
</div>
<?php } else { ?>
<div class="row g-4">
	<div class="col-12 col-lg-7">
		<section class="p202-panel">
			<div class="p202-panel__body">
				<form method="post" action="<?php echo p202_setup_e($self); ?>">
					<?php echo p202_setup_token_field($token); ?>
					<input type="hidden" name="form_key" value="<?php echo p202_setup_e($form['form_key'] !== '' ? $form['form_key'] : bin2hex(random_bytes(8))); ?>">
					<div class="mb-3">
						<label class="form-label" for="source">Where you buy traffic <span class="text-danger">*</span></label>
						<select class="form-select<?php echo p202_setup_invalid($errors, 'source'); ?>" id="source" name="source" required>
							<?php echo p202_setup_options(array_map($nameOf, $sources), $form['source'], 'Choose…'); ?>
						</select>
						<div class="form-text">Its tokens go in your link, so reports show the campaign, ad and placement. Not listed? Add it under <a href="<?php echo p202_setup_e($base . 'tracking202/setup/ppc_accounts.php'); ?>">Traffic Sources</a>.</div>
						<?php echo p202_setup_feedback($errors, 'source'); ?>
					</div>
					<div class="mb-3">
						<label class="form-label" for="network">Affiliate network <span class="text-danger">*</span></label>
						<select class="form-select<?php echo p202_setup_invalid($errors, 'network'); ?>" id="network" name="network" required>
							<?php echo p202_setup_options(array_map($nameOf, $networks), $form['network'], 'Choose…'); ?>
						</select>
						<div class="form-text">Not listed? Add the offer under <a href="<?php echo p202_setup_e($base . 'tracking202/setup/aff_campaigns.php'); ?>">Campaigns</a> and build its URL under <a href="<?php echo p202_setup_e($base . 'tracking202/setup/get_postback.php'); ?>">Postback/Pixel</a>.</div>
						<?php echo p202_setup_feedback($errors, 'network'); ?>
					</div>
					<div class="mb-3">
						<label class="form-label" for="offer_name">Offer name <span class="text-danger">*</span></label>
						<input class="form-control<?php echo p202_setup_invalid($errors, 'offer_name'); ?>" type="text" id="offer_name" name="offer_name" maxlength="50" required value="<?php echo p202_setup_e($form['offer_name']); ?>">
						<?php echo p202_setup_feedback($errors, 'offer_name'); ?>
					</div>
					<div class="mb-3">
						<label class="form-label" for="offer_url">Offer link <span class="text-danger">*</span></label>
						<input class="form-control<?php echo p202_setup_invalid($errors, 'offer_url'); ?>" type="url" id="offer_url" name="offer_url" required placeholder="https://" value="<?php echo p202_setup_e($form['offer_url']); ?>">
						<div class="form-text">The affiliate link from your network. The click id is added for you.</div>
						<?php echo p202_setup_feedback($errors, 'offer_url'); ?>
					</div>
					<div class="mb-3">
						<label class="form-label" for="payout">Payout <span class="text-danger">*</span></label>
						<input class="form-control<?php echo p202_setup_invalid($errors, 'payout'); ?>" type="text" inputmode="decimal" id="payout" name="payout" required placeholder="0.00" value="<?php echo p202_setup_e($form['payout']); ?>">
						<div class="form-text">For one conversion. The amount your network sends is used instead when it sends one.</div>
						<?php echo p202_setup_feedback($errors, 'payout'); ?>
					</div>
					<details class="p202-disclosure mb-3" data-p202-remember="setup-template-advanced"<?php echo $advancedOpen ? ' open' : ''; ?>>
						<summary>Advanced <span class="p202-disclosure__hint">landing page, cost per click, account, category</span></summary>
						<div class="p202-disclosure__body">
							<div class="mb-3">
								<label class="form-label" for="page_url">Landing page</label>
								<input class="form-control<?php echo p202_setup_invalid($errors, 'page_url'); ?>" type="url" id="page_url" name="page_url" placeholder="https://" value="<?php echo p202_setup_e($form['page_url']); ?>">
								<div class="form-text">Empty sends the click straight to the offer. A page needs its code too, from <a href="<?php echo p202_setup_e($base . 'tracking202/setup/get_landing_code.php'); ?>">Get LP Code</a>.</div>
								<?php echo p202_setup_feedback($errors, 'page_url'); ?>
							</div>
							<div class="mb-3">
								<label class="form-label" for="page_name">Landing page name</label>
								<input class="form-control<?php echo p202_setup_invalid($errors, 'page_name'); ?>" type="text" id="page_name" name="page_name" maxlength="50" value="<?php echo p202_setup_e($form['page_name']); ?>">
								<div class="form-text">Empty uses the offer's name.</div>
								<?php echo p202_setup_feedback($errors, 'page_name'); ?>
							</div>
							<div class="mb-3">
								<label class="form-label" for="cpc">Cost per click</label>
								<input class="form-control<?php echo p202_setup_invalid($errors, 'cpc'); ?>" type="text" inputmode="decimal" id="cpc" name="cpc" placeholder="0.00" value="<?php echo p202_setup_e($form['cpc']); ?>">
								<?php echo p202_setup_feedback($errors, 'cpc'); ?>
							</div>
							<div class="mb-3">
								<label class="form-label" for="ppc_account_id">Traffic source account</label>
								<select class="form-select<?php echo p202_setup_invalid($errors, 'ppc_account_id'); ?>" id="ppc_account_id" name="ppc_account_id">
									<?php echo p202_setup_options($accountOptions, $form['ppc_account_id'], 'The one named after the ad platform, or a new one'); ?>
								</select>
								<?php echo p202_setup_feedback($errors, 'ppc_account_id'); ?>
							</div>
							<div>
								<label class="form-label" for="aff_network_id">Category</label>
								<select class="form-select<?php echo p202_setup_invalid($errors, 'aff_network_id'); ?>" id="aff_network_id" name="aff_network_id">
									<?php echo p202_setup_options($categoryOptions, $form['aff_network_id'], 'The one named after the network, or a new one'); ?>
								</select>
								<?php echo p202_setup_feedback($errors, 'aff_network_id'); ?>
							</div>
						</div>
					</details>
					<div class="p202-form-actions">
						<button type="submit" class="btn btn-primary">Create campaign</button>
					</div>
				</form>
			</div>
		</section>
	</div>
	<div class="col-12 col-lg-5">
		<section class="p202-panel">
			<div class="p202-panel__head">
				<h2 class="p202-panel__title">Only need a postback URL?</h2>
				<span class="p202-panel__sub">One URL serves all your campaigns on a network.</span>
			</div>
			<div class="p202-panel__body">
				<form method="get" action="<?php echo p202_setup_e($self); ?>" class="mb-3">
					<label class="form-label" for="postback">Affiliate network</label>
					<div class="input-group">
						<select class="form-select" id="postback" name="postback" required>
							<?php echo p202_setup_options(array_map($nameOf, $networks), $postbackNetwork, 'Choose…'); ?>
						</select>
						<button type="submit" class="btn btn-secondary">Show</button>
					</div>
				</form>
				<?php echo $postback === null ? '' : $postbackBody($postback); ?>
			</div>
		</section>
	</div>
</div>
<?php } ?>

<?php template_bottom(); ?>
