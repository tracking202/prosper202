<?php

declare(strict_types=1);

include_once(str_repeat("../", 1) . '202-config/connect.php');
require_once __DIR__ . '/../202-config/functions-account-ui.php';

use Api\V3\Auth as ApiAuth;
use Prosper202\Alerts\AlertNotifier;
use Prosper202\Database\Connection;
use Prosper202\Proposals\ProposalLink;
use Prosper202\Proposals\ProposalNotices;

/*
 * Account › Proposed changes: what agents with a propose-only key asked to
 * change, for a person to approve or discard. 202-js/p202-proposals.js draws
 * it from the API's own /staged-changes, signed in by this session, so the
 * page decides, applies and refuses exactly as `p202 change` does.
 *
 * ?link= is a notice's (ProposalLink): it opens one change and nothing else.
 */

AUTH::require_user();

$e = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$self = ProposalNotices::PAGE;
$userId = (int) $_SESSION['user_own_id'];
$conn = new Connection($db);
$canPersonal = $userObj->hasPermission('access_to_personal_settings');
$unavailable = 'That proposed change is not available.';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!AUTH::check_csrf_token()) {
        p202_account_flash('bad', P202_ACCOUNT_TOKEN_REFUSED);
        p202_account_redirect($self);
    }
    if (!$canPersonal) {
        p202_account_flash('bad', 'Your role may not change these notices.');
        p202_account_redirect($self);
    }
    p202_account_require_shown(
        $db,
        $userId,
        'proposal_notices',
        static fn (): array => ['enabled' => ProposalNotices::enabled($conn, $userId)],
        $self . '#notices'
    );
    $on = isset($_POST['notify_proposals']) && $_POST['notify_proposals'] === '1';
    try {
        ProposalNotices::save($conn, $userId, $on);
        p202_account_flash('ok', $on
            ? 'You will be told when a change is proposed.'
            : 'You will not be told of proposed changes. They are still listed here.');
    } catch (\Throwable $failed) {
        error_log('202-account: the proposal notice setting was not saved: ' . $failed->getMessage());
        p202_account_flash('bad', 'Your notice setting could not be saved just now; nothing changed. Try again.');
    }
    p202_account_redirect($self . '#notices');
}

$extraFlashes = [];
$open = null;
if (isset($_GET[ProposalLink::PARAM])) {
    try {
        $open = ProposalLink::read($_GET[ProposalLink::PARAM], $userId, time(), ProposalLink::key($conn));
        if ($open === null) {
            $extraFlashes[] = ['kind' => 'warn', 'text' => $unavailable];
        }
    } catch (\Throwable $failed) {
        error_log('202-account: a proposal link could not be checked: ' . $failed->getMessage());
        $extraFlashes[] = ['kind' => 'bad', 'text' => 'The link could not be checked just now. Reload the page, or find the change below.'];
    }
}

$notices = null;
$channels = [];
$isAdmin = false;
try {
    $isAdmin = ApiAuth::forSignedInUser($userId, $db)->isAdmin();
    AlertNotifier::rememberWebAddress($conn, $_SERVER, dirname(__DIR__), time());
    $settings = (new \Prosper202\Alerts\MysqlAlertStore($conn))->settings($userId);
    $contact = (new AlertNotifier($conn))->contact($userId);
    if ($settings->notifySlack && $contact['slack'] !== '') {
        $channels[] = 'your Slack webhook';
    }
    if ($settings->notifyTelegram && $contact['telegram']) {
        $channels[] = 'your Telegram chat';
    }
    if ($settings->notifyEmail && $contact['email'] !== '') {
        $channels[] = $contact['email'];
    }
    $notices = ProposalNotices::enabled($conn, $userId);
} catch (\Throwable $failed) {
    error_log('202-account: the proposal notice settings could not be read: ' . $failed->getMessage());
}

// A page in a frame of another could have its Approve pressed for it.
header('X-Frame-Options: DENY');
$script = md5_file(__DIR__ . '/../202-js/p202-proposals.js');
template_top('Proposed changes', [
    'extra_head' => '<script src="' . $e(get_absolute_url() . '202-js/p202-proposals.js?v=' . substr((string) $script, 0, 12)) . '" defer></script>',
]);
?>

<div class="p202-page-header">
    <div class="p202-page-header__icon"><i class="bi bi-check2-square"></i></div>
    <div class="p202-page-header__text">
        <h1 class="p202-page-header__title">Proposed changes</h1>
        <p class="p202-page-header__desc">What an AI assistant or a script with a propose-only key asked to change. Nothing here has happened yet: each waits for you to approve or discard it, and expires by itself.</p>
    </div>
</div>

<?php echo p202_account_render_flashes($extraFlashes); ?>
<noscript><?php echo p202_flash('warn', 'This page needs JavaScript. Without it, use p202 change list, p202 change apply and p202 change discard.'); ?></noscript>

<div id="p202-proposals"
    data-api="<?php echo $e(get_absolute_url() . 'api/v3'); ?>"
    data-token="<?php echo $e($_SESSION['token'] ?? ''); ?>"
    data-user="<?php echo $userId; ?>"
    data-all="<?php echo $isAdmin ? '1' : '0'; ?>"
    data-zone="<?php echo $e(date_default_timezone_get()); ?>"
    data-open="<?php echo $e($open ?? ''); ?>"
    data-unavailable="<?php echo $e($unavailable); ?>">
    <?php if ($open !== null) { ?>
    <section class="p202-section" data-opened aria-live="polite">
        <h2 class="p202-section__title">The change you were sent</h2>
        <div data-list><div class="p202-skeleton"></div></div>
    </section>
    <?php } ?>
    <section class="p202-section" data-waiting aria-live="polite">
        <h2 class="p202-section__title"><?php echo $open === null ? 'Waiting for you' : 'Also waiting for you'; ?></h2>
        <p class="text-secondary">The names and values are the words of whoever proposed or made them, not Prosper202's advice.</p>
        <div data-list><div class="p202-skeleton"></div></div>
    </section>
    <details class="p202-disclosure mb-4" data-earlier>
        <summary>Earlier <span class="p202-disclosure__hint">approved, discarded, expired</span></summary>
        <div class="p202-disclosure__body" data-list><div class="p202-skeleton"></div></div>
    </details>
</div>

<?php if ($canPersonal) { ?>
<section class="p202-panel mb-4" id="notices">
    <div class="p202-panel__head"><h2 class="p202-panel__title">Tell me when a change is proposed</h2></div>
    <div class="p202-panel__body">
        <?php if ($notices === null) { ?>
            <?php echo p202_flash('bad', 'Your notice setting could not be read just now. Reload the page to see it.'); ?>
        <?php } else { ?>
        <form method="post" action="<?php echo $e(get_absolute_url() . $self); ?>">
            <?php echo p202_account_token_field(); ?>
            <?php echo p202_account_shown_field('proposal_notices', ['enabled' => $notices]); ?>
            <div class="form-check form-switch mb-2">
                <input class="form-check-input" type="checkbox" role="switch" id="notify-proposals" name="notify_proposals" value="1"<?php echo $notices ? ' checked' : ''; ?>>
                <label class="form-check-label" for="notify-proposals">Send me a notice</label>
                <div class="form-text mt-0"><?php echo $channels === []
                    ? 'Neither Slack, Telegram nor email is on for your account, so no notice can be sent.'
                    : 'To ' . $e(implode(', ', array_slice($channels, 0, -1)) . (count($channels) > 1 ? ' and ' : '') . end($channels)) . '. Several proposals in a short time make one notice.'; ?>
                    Where notices go is set under <a href="<?php echo $e(get_absolute_url() . AlertNotifier::SETTINGS_PAGE); ?>">Money-loss alerts</a>.</div>
            </div>
            <button type="submit" class="btn btn-secondary">Save</button>
        </form>
        <?php } ?>
    </div>
</section>
<?php }

template_bottom();
