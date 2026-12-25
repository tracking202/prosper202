<?php
include_once(str_repeat("../", 1) . '202-config/connect.php');

AUTH::require_user();


// "Get started": GET /setup/progress's answer, for whoever may do its steps. The
// card goes once every step is done, and is read afresh so a step ticks at once.
$gs_user_id = (int) ($_SESSION['user_own_id'] ?? $_SESSION['user_id'] ?? 0);
$gs_progress = $gs_user_id > 0 && $userObj->hasPermission('access_to_setup_section')
    ? (new \Api\V3\Controllers\SetupProgressController($db, (int) $_SESSION['user_id']))->show()['data']
    : null;

$base = get_absolute_url();
$e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');

$apps = [
    ['ClickServer', 'Advanced conversion tracking and optimization.', $base . 'tracking202/', 'shield.svg', false],
    ['TV202', 'Exclusive marketing interviews and tutorials.', $base . '202-tv/', 'video.svg', false],
    ['Resources202', 'More applications to help you sell.', $base . '202-resources/', 'basket.svg', false],
];
$resources = [
    ['Blog', 'The latest updates.', 'https://prosper202.com/blog/', 'news.svg'],
    ['Twitter', 'Follow along.', 'https://twitter.tracking202.com/', 'news.svg'],
    ['Newsletter', 'Updates in your inbox.', 'https://newsletter.tracking202.com/', 'news.svg'],
    ['Community support', 'Talk with other users, and get help.', 'https://support.prosper202.com/', 'support.svg'],
    ['Developers', 'Do cool things with the Tracking202 APIs.', 'https://prosper202.com/documentation/api/api-integrations', 'settings.svg'],
];

template_top('Prosper202 ClickServer');  ?>

<div class="p202-page-header">
    <div class="p202-page-header__icon"><i class="bi bi-house"></i></div>
    <div class="p202-page-header__text">
        <h1 class="p202-page-header__title">Home</h1>
        <p class="p202-page-header__desc">Your applications, the next step in setting up, and where to get help.</p>
    </div>
    <div class="p202-page-header__actions">
        <a class="btn btn-primary" href="<?php echo $e($base . 'tracking202/'); ?>">Open the ClickServer</a>
    </div>
</div>

<?php
// The account's money-loss alerts of the last week, whatever became of their messages.
require_once __DIR__ . '/../202-config/functions-alerts-ui.php';
echo p202_alerts_home_panel($db, (int) ($_SESSION['user_id'] ?? 0), $base, time());
// While postbacks and pixels need no token, anyone who guesses a click id records revenue.
require_once __DIR__ . '/../202-config/functions-postback-auth-ui.php';
echo p202_postback_auth_home_notice(
    $db,
    (int) ($_SESSION['user_id'] ?? 0),
    $userObj->hasPermission('access_to_api_integrations'),
    $base
);
echo p202_saved_postbacks_home_notice($db, (int) ($_SESSION['user_id'] ?? 0), $userObj->hasPermission('access_to_api_integrations'), $base);
?>
<?php echo p202_postback_queue_notice($db, $gs_user_id, $base); ?>
<?php if (isset($userObj) && $userObj->hasPermission('access_to_settings')) {
    require_once __DIR__ . '/../202-config/functions-backups-ui.php';
    echo p202_backups_notice($db);
} ?>

<?php echo p202_old_google_feed_notice(
    $db,
    (int) ($_SESSION['user_id'] ?? 0),
    $userObj->hasPermission('access_to_setup_section') && $userObj->hasPermission('access_to_campaign_data'),
    get_absolute_url()
); ?>

<?php
require_once __DIR__ . '/../202-config/functions-extensions-ui.php';
echo p202_extension_panels('dashboard.widgets');
?>

<div class="row g-4">
    <div class="col-12 col-lg-7">
        <?php if ($gs_progress !== null && !$gs_progress['complete']) { ?>
            <section class="p202-panel mb-4" id="p202-getting-started" hidden>
                <div class="p202-panel__head">
                    <h2 class="p202-panel__title">Get started</h2>
                    <div class="p202-panel__aside"><button type="button" class="btn-close" id="p202-gs-dismiss" aria-label="Dismiss the getting started checklist"></button></div>
                </div>
                <div class="p202-panel__body">
                    <div id="p202-gs-body" aria-live="polite"><?php echo \Prosper202\Setup\ProgressPanel::body($gs_progress, $base); ?></div>
                    <p class="form-text mb-0">Prefer hands-free? Connect Claude to Prosper202 and ask it to <strong>“set up my first campaign”</strong>. <button type="button" class="btn btn-link btn-sm p-0 align-baseline p202-copy" data-p202-copy="Use Prosper202 to set up my first campaign: ask me what you need, then create the traffic source, the campaign and the tracking link, and give me the postback URL for my network.">Copy the request</button></p>
                </div>
            </section>
            <script>
            (function () {
                /* Dismissed per browser: a convenience, so localStorage, and a
                   browser that refuses storage simply shows the card. */
                var card = document.getElementById('p202-getting-started');
                if (!card) { return; }
                var dismissed = false;
                try { dismissed = localStorage.getItem('p202_getting_started_dismissed') === '1'; } catch (err) {}
                card.hidden = dismissed;
                var x = document.getElementById('p202-gs-dismiss');
                if (x) {
                    x.addEventListener('click', function () {
                        try { localStorage.setItem('p202_getting_started_dismissed', '1'); } catch (err) {}
                        card.hidden = true;
                    });
                }
                /* A step ticks while the page is open and in view: asked again every
                   10 seconds, for half an hour so an idle tab ends its session. */
                var body = document.getElementById('p202-gs-body');
                var asked = 0;
                var timer = window.setInterval(function () {
                    if (card.hidden || document.hidden) { return; }
                    asked += 1;
                    if (asked > 180) { window.clearInterval(timer); return; }
                    fetch(<?php echo json_encode($base . '202-account/ajax/setup-progress.php', JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP); ?>, { credentials: 'same-origin', cache: 'no-store' })
                        .then(function (response) { return response.ok && !response.redirected ? response.text() : ''; })
                        .then(function (html) {
                            /* A signed-out answer is not the checklist, and an unchanged one is left alone. */
                            var next = document.createElement('div');
                            next.innerHTML = html;
                            var state = next.querySelector('[data-setup-progress]');
                            if (!state || next.innerHTML === body.innerHTML) { return; }
                            body.replaceChildren(state);
                            if (state.getAttribute('data-setup-progress') === 'complete') { window.clearInterval(timer); }
                        })
                        .catch(function () { /* asked again at the next turn */ });
                }, 10000);
            })();
            </script>
        <?php } ?>

        <?php if (isset($_SESSION['user_pref_ad_settings']) && $_SESSION['user_pref_ad_settings'] != 'hide_all') { ?>
            <section class="p202-panel" id="special-offers">
                <div class="p202-panel__head">
                    <h2 class="p202-panel__title">Special offers</h2>
                    <span class="p202-panel__sub"><a href="<?php echo $e($base . '202-account/account.php#profile'); ?>">hide these</a></span>
                </div>
                <div class="p202-panel__body">
                    <iframe class="w-100 border-0 d-block" height="420" title="Special offers" src="<?php echo $e(TRACKING202_ADS_URL . '/prosper202-home/'); ?>" scrolling="no"></iframe>
                </div>
            </section>
        <?php } ?>
    </div>

    <div class="col-12 col-lg-5">
        <section class="p202-panel mb-4" id="applications">
            <div class="p202-panel__head"><h2 class="p202-panel__title">My applications</h2></div>
            <div class="p202-panel__body">
                <div class="list-group">
                    <?php foreach ($apps as [$name, $what, $href, $icon]) { ?>
                        <a class="list-group-item list-group-item-action d-flex align-items-center gap-3" href="<?php echo $e($href); ?>">
                            <img src="<?php echo $e($base . '202-img/new/icons/' . $icon); ?>" width="36" height="36" alt="">
                            <span><strong class="d-block"><?php echo $e($name); ?></strong><span class="small text-secondary"><?php echo $e($what); ?></span></span>
                        </a>
                    <?php } ?>
                </div>
            </div>
        </section>

        <section class="p202-panel" id="extra-resources">
            <div class="p202-panel__head"><h2 class="p202-panel__title">Extra resources</h2><span class="p202-panel__sub">open in a new tab</span></div>
            <div class="p202-panel__body">
                <div class="list-group">
                    <?php foreach ($resources as [$name, $what, $href]) { ?>
                        <a class="list-group-item list-group-item-action" href="<?php echo $e($href); ?>" target="_blank" rel="noopener">
                            <strong class="d-block"><?php echo $e($name); ?></strong><span class="small text-secondary"><?php echo $e($what); ?></span>
                        </a>
                    <?php } ?>
                </div>
            </div>
        </section>
    </div>
</div>
<img src="https://my.prosper202.com/api/v2/dni/deeplink/cookie/set/<?php echo base64_encode(p202TrackingBaseUrl()); ?>" width="1" height="1" alt="" class="position-absolute">

<?php template_bottom(); ?>
