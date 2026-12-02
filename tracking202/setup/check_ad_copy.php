<?php

declare(strict_types=1);

include_once(substr(__DIR__, 0, -18) . '/202-config/connect.php');

AUTH::require_user();

if (!$userObj->hasPermission('access_to_setup_section')) {
	header('location: ' . get_absolute_url() . 'tracking202/');
	die();
}

require_once __DIR__ . '/_includes/setup_ui.php';

use Api\V3\Controllers\TextAdsController;
use Api\V3\Exception\ValidationException;
use Prosper202\AdCopy\AdCopyCheck;

/*
 * Setup › Check Ad Copy: pasted copy, or the account's saved text ads,
 * checked against each ad platform's character limits and its style and
 * policy rules, through POST /api/v3/text-ads/check-copy's own handler
 * (TextAdsController::checkCopy), so the page and the API answer alike.
 * Nothing is stored; the form posts back to this page.
 */

$base = get_absolute_url();
$self = $base . 'tracking202/setup/check_ad_copy.php';
$token = (string) ($_SESSION['token'] ?? '');
$unlabeledLabels = [
	'auto' => 'Guess: 30 characters or fewer is a headline',
	'headline' => 'Headlines',
	'description' => 'Descriptions',
	'primary_text' => 'Primary text (Meta)',
];

$copy = '';
$keywordText = '';
$platforms = array_keys(AdCopyCheck::PLATFORMS);
$unlabeledAs = 'auto';
$answer = null;
$refusal = null;
$source = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
	if (!AUTH::check_csrf_token()) {
		$refusal = ['That form had expired. Reload the page and check again.'];
	} else {
		$source = ($_POST['source'] ?? null) === 'saved' ? 'saved' : 'copy';
		$copy = is_string($_POST['copy'] ?? null) ? $_POST['copy'] : '';
		$keywordText = is_string($_POST['keywords'] ?? null) ? $_POST['keywords'] : '';
		$posted = $_POST['platforms'] ?? [];
		$platforms = is_array($posted) ? array_values(array_filter($posted, 'is_string')) : [];
		$posted = $_POST['unlabeled_as'] ?? 'auto';
		$unlabeledAs = is_string($posted) ? $posted : '';
		$keywords = array_values(array_filter(
			array_map('trim', explode(',', $keywordText)),
			static fn (string $k): bool => $k !== ''
		));

		$body = ['keywords' => $keywords];
		if ($source === 'saved') {
			$body['all_text_ads'] = true;
		} else {
			$body['copy'] = $copy;
			$body['unlabeled_as'] = $unlabeledAs;
		}
		if ($platforms === []) {
			$refusal = ['Tick at least one platform to check for.'];
		} else {
			$body['platforms'] = $platforms;
			try {
				$answer = (new TextAdsController($db, (int) $_SESSION['user_id']))->checkCopy($body)['data'];
			} catch (ValidationException $e) {
				$refusal = [];
				foreach ($e->getFieldErrors() as $field => $why) {
					$refusal[] = ucfirst(str_replace('_', ' ', (string) $field)) . ' ' . $why . '.';
				}
			}
		}
	}
}

$pill = static fn (string $status): string => match ($status) {
	'fix' => '<span class="p202-pill p202-pill--bad">fix</span>',
	'check' => '<span class="p202-pill p202-pill--warn">check</span>',
	'good' => '<span class="p202-pill p202-pill--good">good</span>',
	default => '<span class="p202-pill p202-pill--good">fits</span>',
};
$roleNames = [
	'headline' => 'Headline', 'description' => 'Description', 'path' => 'Path', 'primary_text' => 'Primary text',
	'link_description' => 'Link description', 'intro_text' => 'Intro text', 'ad_text' => 'Ad text',
];
/** @param list<array<string, mixed>> $issues */
$issueList = static function (array $issues) use ($pill): string {
	$html = '';
	foreach ($issues as $issue) {
		$html .= '<li>' . $pill((string) $issue['severity']) . ' <strong>' . p202_setup_e($issue['what']) . '</strong>. '
			. p202_setup_e($issue['why'])
			. ($issue['fix'] !== null ? ' <em>' . p202_setup_e($issue['fix']) . '</em>' : '') . '</li>';
	}

	return $html === '' ? '' : '<ul class="list-unstyled mb-0">' . $html . '</ul>';
};

template_top('Check Ad Copy');
?>

<div class="p202-page-header">
	<div class="p202-page-header__icon"><i class="bi bi-spellcheck"></i></div>
	<div class="p202-page-header__text">
		<h1 class="p202-page-header__title">Check Ad Copy</h1>
		<p class="p202-page-header__desc">Check headlines and descriptions against Google Ads, Microsoft Advertising, Meta, TikTok and LinkedIn limits and their style and policy rules before you upload them. Nothing is saved.</p>
	</div>
</div>

<?php
if ($refusal !== null) {
	echo p202_flash('bad', implode(' ', $refusal));
}
?>

<div class="row g-4">
	<div class="col-12 col-lg-5">
		<section class="p202-panel">
			<div class="p202-panel__head">
				<h2 class="p202-panel__title">Your copy</h2>
				<p class="p202-panel__sub">One line each, labelled <code>H1:</code>, <code>D1:</code> or <code>Path1:</code>, or paste an export with Headline and Description columns.</p>
			</div>
			<div class="p202-panel__body">
				<form method="post" action="<?php echo p202_setup_e($self); ?>">
					<?php echo p202_setup_token_field($token); ?>
					<div class="mb-3">
						<label class="form-label" for="copy">Ad copy</label>
						<textarea class="form-control font-monospace" id="copy" name="copy" rows="12" placeholder="H1: Trail Running Shoes&#10;H2: Free Returns For 60 Days&#10;D1: Grip that holds on wet rock."><?php echo p202_setup_e($copy); ?></textarea>
						<div class="form-text">A line of <code>---</code> starts the next ad; <code>[pin 1]</code> pins a line.</div>
					</div>
					<fieldset class="mb-3">
						<legend class="form-label">Platforms</legend>
						<?php foreach (AdCopyCheck::PLATFORMS as $key => $name) { ?>
						<div class="form-check form-check-inline">
							<input class="form-check-input" type="checkbox" name="platforms[]" id="platform_<?php echo p202_setup_e($key); ?>" value="<?php echo p202_setup_e($key); ?>"<?php echo in_array($key, $platforms, true) ? ' checked' : ''; ?>>
							<label class="form-check-label" for="platform_<?php echo p202_setup_e($key); ?>"><?php echo p202_setup_e($name); ?></label>
						</div>
						<?php } ?>
					</fieldset>
					<details class="p202-disclosure" data-p202-remember="setup-ad-copy-advanced">
						<summary>Advanced <span class="p202-disclosure__hint">keywords, unlabelled lines</span></summary>
						<div class="p202-disclosure__body">
							<div class="mb-3">
								<label class="form-label" for="keywords">Keywords</label>
								<input class="form-control" type="text" id="keywords" name="keywords" value="<?php echo p202_setup_e($keywordText); ?>" placeholder="trail shoes, running shoes">
								<div class="form-text">Up to <?php echo AdCopyCheck::MAX_KEYWORDS; ?>, separated by commas: each ad is checked for a headline that carries them.</div>
							</div>
							<div class="mb-3">
								<label class="form-label" for="unlabeled_as">Lines with no label are</label>
								<select class="form-select" id="unlabeled_as" name="unlabeled_as">
									<?php echo p202_setup_options($unlabeledLabels, $unlabeledAs); ?>
								</select>
							</div>
						</div>
					</details>
					<div class="p202-form-actions">
						<button type="submit" class="btn btn-primary" name="source" value="copy">Check copy</button>
						<button type="submit" class="btn btn-secondary" name="source" value="saved">Check my saved text ads</button>
					</div>
				</form>
			</div>
		</section>
	</div>

	<div class="col-12 col-lg-7">
<?php if ($answer === null) { ?>
		<section class="p202-panel">
			<div class="p202-panel__body">
				<div class="p202-empty">
					<i class="bi bi-spellcheck p202-empty__icon"></i>
					<strong class="p202-empty__title">Nothing checked yet</strong>
					<p>Paste your copy and choose Check copy, or check the text ads saved under Setup › Text Ads.</p>
				</div>
			</div>
		</section>
<?php } else {
	$summary = $answer['summary'];
	?>
		<div class="p202-tiles mb-3">
			<div class="p202-tile"><div class="p202-tile__label">Ads</div><div class="p202-tile__value"><?php echo (int) $summary['ads']; ?></div><div class="p202-tile__sub"><?php echo (int) $summary['lines']; ?> lines</div></div>
			<div class="p202-tile<?php echo $summary['lines_to_fix'] > 0 ? ' is-bad' : ' is-good'; ?>"><div class="p202-tile__label">To fix</div><div class="p202-tile__value"><?php echo (int) $summary['lines_to_fix']; ?></div><div class="p202-tile__sub"><?php echo (int) $summary['over_hard_limit']; ?> over a hard limit</div></div>
			<div class="p202-tile"><div class="p202-tile__label">To check</div><div class="p202-tile__value"><?php echo (int) $summary['lines_to_check']; ?></div><div class="p202-tile__sub"><?php echo (int) $summary['cut_off']; ?> cut off</div></div>
			<div class="p202-tile<?php echo $summary['ad_problems'] > 0 ? ' is-bad' : ''; ?>"><div class="p202-tile__label">Ad problems</div><div class="p202-tile__value"><?php echo (int) $summary['ad_problems']; ?></div><div class="p202-tile__sub">headline counts, pins, keywords</div></div>
		</div>
<?php
	foreach ($answer['skipped'] as $skipped) {
		echo p202_flash('warn', 'Not read: ' . $skipped . '.');
	}
	if ($answer['ads_not_checked'] > 0) {
		echo p202_flash('warn', $answer['ads_not_checked'] . ' more ads were not checked: at most ' . AdCopyCheck::MAX_ADS . ' ads and ' . number_format(AdCopyCheck::MAX_LINES) . ' lines are checked at a time.');
	}
	if ($answer['ads'] === []) {
		echo p202_flash('info', $source === 'saved' ? 'You have no saved text ads to check.' : 'No ads were found in that copy.');
	}
	foreach ($answer['ads'] as $ad) {
		?>
		<section class="p202-panel mb-3">
			<div class="p202-panel__head">
				<h2 class="p202-panel__title"><?php echo p202_setup_e($ad['label']); ?></h2>
				<?php if ($ad['issues'] !== []) { ?><div class="p202-panel__sub"><?php echo $issueList($ad['issues']); ?></div><?php } ?>
			</div>
			<div class="p202-table-wrap">
				<table class="table p202-table">
					<thead><tr><th>Line</th><th>Text</th><th class="num">Length</th><th>Status</th></tr></thead>
					<tbody>
<?php foreach ($ad['lines'] as $line) {
	$lengths = [];
	foreach ($line['counts'] as $c) {
		$lengths[] = '<span title="' . p202_setup_e(AdCopyCheck::PLATFORMS[$c['platform']] . ($c['hard'] ? ' refuses more than ' : ' cuts off after ') . $c['limit']) . '">'
			. ($c['over'] > 0 ? '<strong>' . (int) $c['count'] . '/' . (int) $c['limit'] . '</strong>' : (int) $c['count'] . '/' . (int) $c['limit']) . '</span>';
	}
	?>
						<tr>
							<td><?php echo p202_setup_e(($roleNames[$line['role']] ?? $line['role']) . ' ' . $line['index']) . ($line['pin'] !== null ? ' <span class="p202-pill">pin ' . (int) $line['pin'] . '</span>' : ''); ?></td>
							<td>
								<?php echo p202_setup_e($line['text']); ?>
								<?php echo $issueList($line['issues']); ?>
								<?php if ($line['suggested'] !== null) { ?>
								<div class="form-text">Suggested: <code><?php echo p202_setup_e($line['suggested']); ?></code><?php echo $line['suggested_still_over'] > 0 ? ' (still ' . (int) $line['suggested_still_over'] . ' over)' : ''; ?></div>
								<?php } ?>
							</td>
							<td class="num"><?php echo implode('<br>', array_unique($lengths)); ?></td>
							<td><?php echo $pill((string) $line['status']); ?></td>
						</tr>
<?php } ?>
					</tbody>
				</table>
			</div>
		</section>
<?php
	}
}
?>
	</div>
</div>

<?php template_bottom(); ?>
