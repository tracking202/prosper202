<?php

declare(strict_types=1);

include_once(substr(__DIR__, 0, -18) . '/202-config/connect.php');

AUTH::require_user();

if (!$userObj->hasPermission('access_to_setup_section')) {
    header('location: ' . get_absolute_url() . 'tracking202/');
    die();
}

require_once __DIR__ . '/_includes/setup_ui.php';
require_once substr(__DIR__, 0, -18) . '/202-config/functions-alerts-ui.php';

use Prosper202\Database\Connection;
use Prosper202\Links\TrackerLinkCheck;
use Prosper202\Links\TrackingLinkLint;

/*
 * Setup › Check Links: paste the links, tracking templates or final URL
 * suffixes going into an ad platform, one a line, and each is checked as the
 * platform will be handed it (TrackingLinkLint), then held to the account's
 * own trackers (TrackerLinkCheck). The same check as POST
 * /api/v3/trackers/check-links. It reads only and stores nothing; it posts
 * because a paste of 300 links does not fit in an address. Below it, the
 * links the hourly check watches (p202_watched_links_panel()).
 */

$base = get_absolute_url();
$self = $base . 'tracking202/setup/check_links.php';
$token = (string) ($_SESSION['token'] ?? '');
$pasted = '';
$platform = '';
$flashes = [];
$checked = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $pasted = is_string($_POST['links'] ?? null) ? $_POST['links'] : '';
    $platform = is_string($_POST['platform'] ?? null) ? $_POST['platform'] : '';
    if (!AUTH::check_csrf_token()) {
        $flashes[] = p202_flash('bad', 'That form had expired, so nothing was checked. Press Check links again.');
    } elseif ($platform !== '' && !isset(TrackingLinkLint::PLATFORMS[$platform])) {
        $flashes[] = p202_flash('bad', 'That is not an ad platform this page offers, so nothing was checked.'
            . ' Choose one under Advanced, or leave it to tell from each link.');
    } else {
        $lines = TrackingLinkLint::linesOf($pasted);
        if ($lines['links'] === []) {
            $flashes[] = p202_flash('bad', 'There were no links to check. Paste one a line.');
        } else {
            if ($lines['cut']) {
                $flashes[] = p202_flash('warn', 'Only the first ' . TrackingLinkLint::MAX_LINKS
                    . ' links were checked. Check the rest in another run.');
            }
            $checked = TrackingLinkLint::checkAll($lines['links'], $platform !== '' ? $platform : null);
            try {
                $trackerCheck = new TrackerLinkCheck(
                    new Connection($db),
                    (int) $_SESSION['user_id'],
                    p202StoredTrackingDomain()
                );
                $checked = $trackerCheck->apply($checked);
            } catch (\Throwable $trackerError) {
                error_log('check_links.php: the trackers could not be read: ' . $trackerError->getMessage());
                $flashes[] = p202_flash('warn', 'Your trackers could not be read just now, so the links were checked'
                    . ' as the ad platform will see them, but not against your trackers. Check again in a moment.');
            }
        }
    }
}

$statusPill = [
    'break' => ['p202-pill p202-pill--bad', 'Breaks tracking'],
    'warn' => ['p202-pill p202-pill--warn', 'Check this'],
    'ok' => ['p202-pill p202-pill--good', 'Looks right'],
];
$severityLabel = ['break' => 'Breaks', 'warn' => 'Warning', 'info' => 'Note'];

template_top('Check Links');
?>

<div class="p202-page-header">
    <div class="p202-page-header__icon"><i class="bi bi-link-45deg"></i></div>
    <div class="p202-page-header__text">
        <h1 class="p202-page-header__title">Check Links</h1>
        <p class="p202-page-header__desc">Before a link goes into Google Ads, Microsoft Ads, Meta, TikTok or LinkedIn, see whether it will track, and get it back fixed.</p>
    </div>
</div>

<?php echo implode('', $flashes); ?>

<div class="row g-4">
    <div class="col-12 col-lg-5">
        <form class="p202-panel" method="post" action="<?php echo p202_setup_e($self); ?>">
            <div class="p202-panel__head">
                <h2 class="p202-panel__title">Your links</h2>
                <p class="p202-panel__sub">One a line: a link, a tracking template or a final URL suffix.</p>
            </div>
            <div class="p202-panel__body">
                <?php echo p202_setup_token_field($token); ?>
                <div class="mb-3">
                    <label class="form-label" for="links">Links</label>
                    <textarea class="form-control" id="links" name="links" rows="8" spellcheck="false" placeholder="https://example.com/landing?utm_source=google&amp;utm_medium=cpc&amp;utm_campaign={campaignid}"><?php echo p202_setup_e($pasted); ?></textarea>
                    <div class="form-text">Up to <?php echo TrackingLinkLint::MAX_LINKS; ?> at once. A link with <code>t202id</code> is also checked against your trackers. Nothing is stored.</div>
                </div>
                <details class="p202-disclosure mb-3" data-p202-remember="setup-check-links-advanced"<?php echo $platform !== '' ? ' open' : ''; ?>>
                    <summary>Advanced <span class="p202-disclosure__hint">ad platform</span></summary>
                    <div class="p202-disclosure__body">
                        <label class="form-label" for="platform">Ad platform</label>
                        <select class="form-select" id="platform" name="platform">
                            <option value=""<?php echo $platform === '' ? ' selected' : ''; ?>>Tell from each link</option>
                            <?php foreach (TrackingLinkLint::PLATFORMS as $key => $spec) { ?>
                            <option value="<?php echo p202_setup_e($key); ?>"<?php echo $platform === $key ? ' selected' : ''; ?>><?php echo p202_setup_e($spec['name']); ?></option>
                            <?php } ?>
                        </select>
                        <div class="form-text">Each link's platform is told from its macros or utm_source. Choose one when the links have neither.</div>
                    </div>
                </details>
                <div class="p202-form-actions">
                    <button type="submit" class="btn btn-primary"><i class="bi bi-check2-square"></i> Check links</button>
                </div>
            </div>
        </form>
    </div>

    <div class="col-12 col-lg-7">
        <?php if ($checked === null) { ?>
        <section class="p202-panel">
            <div class="p202-panel__body">
                <div class="p202-empty">
                    <i class="bi bi-link-45deg p202-empty__icon"></i>
                    <strong class="p202-empty__title">Nothing checked yet</strong>
                    <div>Paste a link and press Check links. You get each problem in plain words, and the link with every fix made.</div>
                    <div class="mt-2">To check every link you have made, press Check these links under the list in <a href="<?php echo p202_setup_e($base . 'tracking202/setup/get_trackers.php'); ?>">Setup › Get Links</a>.</div>
                </div>
            </div>
        </section>
        <?php } else { ?>
        <section class="p202-panel">
            <div class="p202-panel__head">
                <h2 class="p202-panel__title"><?php echo (int) $checked['total']; ?> link<?php echo $checked['total'] === 1 ? '' : 's'; ?> checked</h2>
                <p class="p202-panel__sub"><?php echo (int) $checked['counts']['break']; ?> break tracking, <?php echo (int) $checked['counts']['warn']; ?> to check, <?php echo (int) $checked['counts']['ok']; ?> look right</p>
            </div>
            <div class="p202-panel__body">
                <?php foreach ($checked['links'] as $i => $result) {
                    [$pillClass, $pillLabel] = $statusPill[$result['status']];
                    $tracker = $result['tracker'] ?? null;
                    ?>
                <div class="mb-4">
                    <p class="mb-1"><span class="<?php echo $pillClass; ?>"><?php echo p202_setup_e($pillLabel); ?></span>
                        <?php if (is_string($result['platform'] ?? null) && isset(TrackingLinkLint::PLATFORMS[$result['platform']])) { ?>
                        <span class="p202-pill"><?php echo p202_setup_e(TrackingLinkLint::PLATFORMS[$result['platform']]['name']); ?></span>
                        <?php } ?>
                    </p>
                    <p class="mb-2 text-break"><code><?php echo p202_setup_e($result['link']); ?></code></p>
                    <?php if (is_array($tracker)) { ?>
                    <p class="mb-2 small text-secondary">Tracker <?php echo (int) $tracker['tracker_id_public']; ?>: <?php echo p202_setup_e($tracker['campaign'] ?? 'no campaign'); ?>, <?php echo p202_setup_e($tracker['traffic_source'] ?? 'no traffic source'); ?></p>
                    <?php } ?>
                    <?php if ($result['issues'] !== []) { ?>
                    <ul class="mb-2">
                        <?php foreach ($result['issues'] as $issue) { ?>
                        <li><strong><?php echo p202_setup_e($severityLabel[$issue['severity']] ?? $issue['severity']); ?>:</strong> <?php echo p202_setup_e($issue['text']); ?><?php echo $issue['fix'] !== null ? ' <span class="text-secondary">' . p202_setup_e($issue['fix']) . '</span>' : ''; ?></li>
                        <?php } ?>
                    </ul>
                    <?php } ?>
                    <?php if (is_string($result['fixed'] ?? null)) {
                        echo p202_setup_code_box($result['fixed'], ['label' => 'Fixed link', 'id' => 'fixed-link-' . ((int) $i + 1)]);
                    } elseif ($result['status'] === 'break' && $result['kind'] !== 'bad') { ?>
                    <p class="mb-0 small text-secondary">No fixed link: a problem above needs your hand first, so any link handed back would still break.</p>
                    <?php } ?>
                </div>
                <?php } ?>
            </div>
        </section>
        <?php } ?>
    </div>
</div>

<?php echo p202_watched_links_panel($db, (int) $_SESSION['user_id'], $base); ?>

<?php echo p202_setup_script_tag($base); ?>
<?php template_bottom();
