<?php

declare(strict_types=1);

/**
 * Account › Referral tokens: whether the account's links carry the signed
 * token in place of the bare click id, and, for an Admin, whether the install
 * keeps the event ledger the tokens are checked against. The reads and saves
 * are ReferralController's, the API's own handler.
 */

use Api\V3\Auth as ApiAuth;
use Api\V3\Controllers\ReferralController;

$rootPath = dirname(__DIR__);
include_once $rootPath . '/202-config/connect.php';
require_once $rootPath . '/202-config/functions-account-ui.php';

AUTH::require_user();
AUTH::require_permissions('access_to_campaign_data');
AUTH::set_timezone($_SESSION['user_timezone']);

$userId = (int) $_SESSION['user_id'];
$self = '202-account/referral.php';
$e = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$api = new ReferralController($db, $userId);
$auth = ApiAuth::forSignedInUser((int) $_SESSION['user_own_id'], $db);
$mayChangeLinks = $auth->hasPermission($db, 'access_to_setup_section');
$mayChangeInstall = $auth->isAdmin() && $auth->hasPermission($db, 'access_to_settings');
$needSetup = static function () use ($auth, $db): void {
    $auth->requirePermission($db, 'access_to_setup_section');
};
$needAdmin = static function () use ($auth, $db): void {
    $auth->requireAdmin();
    $auth->requirePermission($db, 'access_to_settings');
};

// Each form shows, and saves, one setting: form => [its field, whether this user may, what a save says].
$forms = [
    'referral_links' => ['emit_token', $mayChangeLinks, 'Your links now carry the referral token.', 'Your links now carry the bare click id.'],
    'referral_ledger' => ['ledger_enabled', $mayChangeInstall, 'The event ledger is on.', 'The event ledger is off. What it holds is kept.'],
];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!AUTH::check_csrf_token()) {
        p202_account_flash('bad', P202_ACCOUNT_TOKEN_REFUSED);
        p202_account_redirect($self);
    }
    $form = isset($_POST['form']) && is_string($_POST['form']) && isset($forms[$_POST['form']]) ? $_POST['form'] : null;
    $choice = $form !== null && isset($_POST[$forms[$form][0]]) ? $_POST[$forms[$form][0]] : null;
    if ($form === null || ($choice !== '0' && $choice !== '1')) {
        p202_account_flash('bad', 'Nothing was changed: the form did not say what to do.');
        p202_account_redirect($self);
    }
    [$field, $may, $on, $off] = $forms[$form];
    if (!$may) {
        p202_account_flash('bad', 'Nothing was changed: your role may not change this setting.');
        p202_account_redirect($self);
    }
    $now = static fn (): array => [$field => $api->settings()['data'][$field]];
    if ($form === 'referral_links') {
        p202_account_require_shown($db, $userId, 'referral_links', $now, $self);
    } else {
        p202_account_require_shown($db, $userId, 'referral_ledger', $now, $self);
    }
    try {
        $api->updateSettings([$field => $choice === '1'], $needSetup, $needAdmin);
    } catch (\Throwable $failed) {
        error_log('202-account: referral settings: ' . $failed->getMessage());
        p202_account_flash('bad', 'The save did not finish. This page shows the settings in force now; check them and try again.');
        p202_account_redirect($self);
    }
    p202_account_flash('ok', $choice === '1' ? $on : $off);
    p202_account_redirect($self);
}

$view = null;
$ledger = [];
try {
    $view = $api->settings()['data'];
    $ledger = $api->ledger()['data'];
} catch (\Throwable $failed) {
    error_log('202-account: the referral settings could not be read: ' . $failed->getMessage());
    $view = null;
}
$when = static fn (?array $place): string => $place === null ? 'Not yet' : date('j M Y, g:i a', $place['at']);
$options = static fn (bool $on, string $yes, string $no): string => '<option value="0"' . ($on ? '' : ' selected') . '>' . $e($no) . '</option>'
    . '<option value="1"' . ($on ? ' selected' : '') . '>' . $e($yes) . '</option>';

template_top('Referral tokens');
?>

<div class="p202-page-header">
    <div class="p202-page-header__icon"><i class="bi bi-link-45deg"></i></div>
    <div class="p202-page-header__text">
        <h1 class="p202-page-header__title">Referral tokens</h1>
        <p class="p202-page-header__desc">A signed click id for your links. It lets you prove to a merchant which clicks you sent, and what each click was when it left.</p>
    </div>
</div>

<?php echo p202_account_render_flashes(); ?>

<?php if ($view === null) {
    echo p202_flash('bad', 'These settings could not be read just now. Reload the page to try again.');
} else { ?>
<section class="p202-panel mb-4" id="links">
    <div class="p202-panel__head"><h2 class="p202-panel__title">Your links</h2></div>
    <div class="p202-panel__body">
        <?php if ($mayChangeLinks) { ?>
        <form method="post" action="<?php echo $e(get_absolute_url() . $self); ?>">
            <?php echo p202_account_token_field(); ?>
            <?php echo p202_account_shown_field('referral_links', ['emit_token' => $view['emit_token']]); ?>
            <input type="hidden" name="form" value="referral_links">
            <div class="mb-3">
                <label class="form-label" for="emit_token">Where a campaign URL has <code>[[subid]]</code>, send</label>
                <select class="form-select" id="emit_token" name="emit_token">
                    <?php echo $options($view['emit_token'], 'The referral token', 'The click id'); ?>
                </select>
                <div class="form-text">Before you choose the token, check that your network's subid field takes 40 characters and hyphens: a network that shortens it returns something Prosper202 cannot match to a click. Postbacks, pixels and uploads take either.</div>
            </div>
            <div class="p202-form-actions"><button type="submit" class="btn btn-primary">Save</button></div>
        </form>
        <?php } else { ?>
        <p class="mb-0">Where a campaign URL has <code>[[subid]]</code>, your links send <?php echo $view['emit_token'] ? 'the referral token' : 'the click id'; ?>. A user with access to Setup can change it.</p>
        <?php } ?>
        <p class="text-secondary mt-3 mb-0">To try it on one campaign first, put <code>[[t202ref]]</code> in that campaign's URL. It always sends the token.</p>
    </div>
</section>

<section class="p202-panel mb-4" id="ledger">
    <div class="p202-panel__head">
        <h2 class="p202-panel__title">Event ledger</h2>
        <span class="p202-pill <?php echo $view['ledger_enabled'] ? 'p202-pill--good' : ''; ?>"><?php echo $view['ledger_enabled'] ? 'On' : 'Off'; ?></span>
    </div>
    <div class="p202-panel__body">
        <p class="text-secondary">Each click and conversion on this install gets an entry that shows if its record was changed later. An entry holds no address, browser or keyword.</p>
        <div class="p202-strip mb-3">
            <div class="p202-strip__row"><span class="p202-strip__label">Entries</span><span class="p202-strip__value"><?php echo $e(number_format((int) $ledger['entries'])); ?></span></div>
            <div class="p202-strip__row"><span class="p202-strip__label">Last signed</span><span class="p202-strip__value"><?php echo $e($when($ledger['signed'])); ?></span></div>
            <div class="p202-strip__row"><span class="p202-strip__label">Install's id in a token</span><span class="p202-strip__value"><?php echo $e($view['referrer_id'] ?? 'Made at the next cron run'); ?></span></div>
        </div>
        <?php if ($mayChangeInstall) { ?>
        <details class="p202-disclosure" data-p202-remember="referral-ledger">
            <summary>Advanced <span class="p202-disclosure__hint">turn the ledger on or off</span></summary>
            <div class="p202-disclosure__body">
                <form method="post" action="<?php echo $e(get_absolute_url() . $self); ?>">
                    <?php echo p202_account_token_field(); ?>
                    <?php echo p202_account_shown_field('referral_ledger', ['ledger_enabled' => $view['ledger_enabled']]); ?>
                    <input type="hidden" name="form" value="referral_ledger">
                    <div class="mb-3">
                        <label class="form-label" for="ledger_enabled">Keep the event ledger</label>
                        <select class="form-select" id="ledger_enabled" name="ledger_enabled">
                            <?php echo $options($view['ledger_enabled'], 'Yes', 'No'); ?>
                        </select>
                        <div class="form-text">For every account on this install. It takes about 500 bytes of disk for each click and each conversion.</div>
                    </div>
                    <div class="p202-form-actions"><button type="submit" class="btn btn-secondary">Save</button></div>
                </form>
            </div>
        </details>
        <?php } ?>
    </div>
</section>
<?php }

template_bottom();
