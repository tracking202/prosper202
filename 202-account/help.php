<?php
declare(strict_types=1);
include_once(str_repeat("../", 1).'202-config/connect.php');

AUTH::require_user();

$e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');

/** Where to find help, [title, what it is, url, opens elsewhere]. */
$resources = [
	['Tracking202 tutorials', 'Step-by-step guides to every part of Prosper202.', 'https://support.prosper202.com/', true],
	['202 on YouTube', 'Walkthroughs and interviews.', 'https://youtube.com/t202nana', true],
	['Tracking202 videos', 'Short videos on setting up campaigns and reading reports.', 'http://tracking202.com/videos/', true],
	['Prosper202 blog', 'Release notes and tracking tips.', 'https://prosper202.com/blog/', true],
];
// An install that came from paid 1.9.56 finds its upgrade notes here too.
if (p202_came_from_paid_1956($db)) {
    array_unshift($resources, [
        'Upgrading from paid Prosper202 1.9.56',
        'Coming from the paid 1.9.56 release? What the upgrade keeps working, what it changes and what is not'
            . ' back yet.',
        get_absolute_url() . \Prosper202\Update\PaidOrigin::NOTES_PAGE,
        true,
    ]);
}
$attributionDocs = [
	['Advanced Attribution Engine', 'Setup guide.', 'docs.php?doc=attribution-engine'],
	['Attribution troubleshooting', 'When numbers look wrong, start here.', 'docs.php?doc=attribution-troubleshooting'],
	['Attribution API endpoints', 'API reference.', 'docs.php?doc=api-integrations'],
];

// "Is my tracking working?", for the roles that set tracking up. A read that
// fails says so there: the rest of Help is still wanted.
$setsUpTracking = $userObj->hasPermission('access_to_setup_section');
$health = null;
if ($setsUpTracking) {
	try {
		$health = (new \Api\V3\Controllers\TrackingCheckController($db, (int) $_SESSION['user_id']))->show()['data'];
	} catch (\Throwable $healthError) {
		error_log('help.php: the tracking health could not be read: ' . $healthError->getMessage());
	}
}

template_top('Help Resources');  ?>

<div class="p202-page-header">
	<div class="p202-page-header__icon"><i class="bi bi-question-circle"></i></div>
	<div class="p202-page-header__text">
		<h1 class="p202-page-header__title">Help</h1>
		<p class="p202-page-header__desc">Where to find help with Tracking202 and Prosper202.</p>
	</div>
	<div class="p202-page-header__actions">
		<a class="btn btn-primary" href="https://support.prosper202.com/" target="_blank" rel="noopener"><i class="bi bi-life-preserver"></i> Open the tutorials</a>
	</div>
</div>

<?php if ($setsUpTracking) { ?>
<section class="p202-panel mb-4" id="tracking">
	<div class="p202-panel__head"><h2 class="p202-panel__title">Is my tracking working?</h2></div>
	<div class="p202-panel__body">
		<?php echo $health === null
			? p202_flash('bad', 'Whether your tracking works could not be read. The PHP error log says why.')
			: p202_flash(['working' => 'ok', 'attention' => 'warn', 'broken' => 'bad', 'not_checked' => 'info'][$health['status']], $health['summary']); ?>
		<form method="post" class="mb-3" action="<?php echo $e(get_absolute_url() . '202-account/ajax/tracking-check.php'); ?>" data-p202-ajax-target="#tracking-check-result">
			<input type="hidden" name="token" value="<?php echo $e((string) $_SESSION['token']); ?>">
			<button type="submit" class="btn btn-primary"><i class="bi bi-activity"></i> Run a test</button>
			<div class="form-text">Records a test click and conversion through your tracking domain. Your reports leave them out, and nothing is sent to an ad platform.</div>
		</form>
		<div id="tracking-check-result" aria-live="polite"></div>
		<?php if ($health !== null) { ?>
		<details class="p202-disclosure">
			<summary>What was checked</summary>
			<div class="p202-disclosure__body"><?php echo \Prosper202\Setup\TrackingCheck\HealthPanel::health($health); ?></div>
		</details>
		<?php } ?>
	</div>
</section>
<?php } ?>

<div class="row g-4">
	<div class="col-12 col-lg-7">
		<section class="p202-panel h-100" id="resources">
			<div class="p202-panel__head"><h2 class="p202-panel__title">Guides and videos</h2><span class="p202-panel__sub">open in a new tab</span></div>
			<div class="p202-panel__body">
				<div class="list-group">
					<?php foreach ($resources as [$title, $what, $url]) { ?>
						<a class="list-group-item list-group-item-action" href="<?php echo $e($url); ?>" target="_blank" rel="noopener">
							<strong class="d-block"><?php echo $e($title); ?> <i class="bi bi-box-arrow-up-right small text-secondary" aria-hidden="true"></i></strong>
							<span class="small text-secondary"><?php echo $e($what); ?> <?php echo $e($url); ?></span>
						</a>
					<?php } ?>
				</div>
			</div>
		</section>
	</div>
	<div class="col-12 col-lg-5">
		<section class="p202-panel h-100" id="attribution">
			<div class="p202-panel__head"><h2 class="p202-panel__title">Advanced attribution</h2><span class="p202-panel__sub">documentation that ships with this install</span></div>
			<div class="p202-panel__body">
				<div class="list-group">
					<?php foreach ($attributionDocs as [$title, $what, $url]) { ?>
						<a class="list-group-item list-group-item-action" href="<?php echo $e($url); ?>">
							<strong class="d-block"><?php echo $e($title); ?></strong>
							<span class="small text-secondary"><?php echo $e($what); ?></span>
						</a>
					<?php } ?>
				</div>
			</div>
		</section>
	</div>
</div>
<?php echo '<script src="' . $e(p202_own_asset_url('202-js/p202-setup.js', get_absolute_url())) . '" defer></script>';
template_bottom();
