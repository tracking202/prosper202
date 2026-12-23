<?php

declare(strict_types=1);

include_once(str_repeat("../", 1) . '202-config/connect.php');
require_once __DIR__ . '/../202-config/functions-account-ui.php';

use Api\V3\Controllers\LicenceController;
use Api\V3\HttpException;
use Prosper202\License\Entitlement\LicenceView;

/*
 * Account › Licence: the signed licence this install holds, when it ends,
 * asking for a new one, and installing the licence file on a server that
 * cannot reach whoever issues it. Everything here is GET and POST
 * /system/licence's, from the same controller.
 *
 * Login and access_to_settings are asked, but NOT a licence: an install
 * without one has to be able to take one.
 */

AUTH::require_user('', false);

if (!isset($userObj) || !$userObj->hasPermission('access_to_settings')) {
    header('location: ' . get_absolute_url() . '202-account/');
    exit;
}

$self = '202-account/licence.php';
$controller = new LicenceController($db);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!AUTH::check_csrf_token()) {
        p202_account_flash('bad', P202_ACCOUNT_TOKEN_REFUSED);
        p202_account_redirect($self);
    }
    $action = isset($_POST['licence_action']) && is_string($_POST['licence_action']) ? $_POST['licence_action'] : '';
    $file = isset($_POST['licence_file']) && is_string($_POST['licence_file']) ? $_POST['licence_file'] : '';
    try {
        $done = match ($action) {
            'ask' => $controller->renew(),
            'install' => $controller->installText($file),
            default => null,
        };
        p202_account_flash(
            $done === null ? 'bad' : 'ok',
            $done === null ? 'Nothing was changed: the form did not say what to do.' : (string) $done['data']['message']
        );
    } catch (HttpException $refused) {
        if ($refused->getPrevious() !== null) {
            error_log('202-account: licence: ' . $refused->getPrevious()->getMessage());
        }
        p202_account_flash('bad', $refused->getHttpStatus() === 500
            ? 'The licence could not be stored just now; nothing changed. Try again.'
            : $refused->getMessage());
    }
    p202_account_redirect($self);
}

$e = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$view = $controller->show()['data'];
$inUse = $view['state'] !== 'unavailable';
// A partner company's tenant: its licence is that company's, not Tracking202's.
$tenant = str_starts_with((string) $view['install_id'], 'ten_');
$moment = static fn (?int $time): string => $time === null ? 'Never' : gmdate('j F Y, H:i', $time) . ' UTC';
[$pill, $pillText] = match ($view['state']) {
    'licensed' => ['p202-pill--good', 'Licensed'],
    'grace' => ['p202-pill--warn', 'Ran out, still working'],
    'none', 'unavailable' => ['', 'Not in use'],
    'expired' => ['p202-pill--bad', 'Ran out'],
    'revoked' => ['p202-pill--bad', 'Withdrawn'],
    'unreadable' => ['p202-pill--warn', 'Could not be read'],
    default => ['p202-pill--bad', 'Not valid here'],
};
$rows = [];
if ($view['expires_at'] !== null) {
    $rows['Licensed until'] = LicenceView::day($view['expires_at']);
    if ($view['works_until'] > $view['expires_at']) {
        $rows['Works until'] = LicenceView::day($view['works_until']);
    }
}
if ($tenant && $view['issued_by'] !== null) {
    $rows['Issued by'] = $view['issued_by'];
}
if ($inUse) {
    $rows['Tracking domain'] = $view['tracking_domain'] ?? 'None saved';
    $rows['Install'] = $view['install_id'] ?? 'Not known';
    $rows['Last asked for'] = $moment($view['last_asked_at']);
    if ($view['last_message'] !== null) {
        $rows['Last answer'] = $view['last_message'];
    }
}

template_top('Licence');
?>

<div class="p202-page-header">
    <div class="p202-page-header__icon"><i class="bi bi-key"></i></div>
    <div class="p202-page-header__text">
        <h1 class="p202-page-header__title">Licence</h1>
        <p class="p202-page-header__desc">The signed licence this install holds, and how to give it a new one. Clicks, conversions and redirects keep working whatever it says.</p>
    </div>
</div>

<?php echo p202_account_render_flashes(); ?>

<section class="p202-panel mb-4" id="licence">
    <div class="p202-panel__head">
        <h2 class="p202-panel__title">This install's licence</h2>
        <span class="p202-pill <?php echo $e($pill); ?>"><?php echo $e($pillText); ?></span>
    </div>
    <div class="p202-panel__body">
        <p class="mb-1"><strong><?php echo $e($view['headline']); ?></strong></p>
        <p><?php echo $e($view['what_to_do']); ?></p>
        <?php if ($rows !== []) { ?>
        <div class="p202-strip mb-3">
            <?php foreach ($rows as $label => $value) { ?>
            <div class="p202-strip__row"><span class="p202-strip__label"><?php echo $e($label); ?></span><span class="p202-strip__value" title="<?php echo $e($value); ?>"><?php echo $e($value); ?></span></div>
            <?php } ?>
        </div>
        <?php } ?>
        <?php if ($inUse) { ?>
        <form method="post" id="licence-ask" action="<?php echo $e(get_absolute_url() . $self); ?>">
            <?php echo p202_account_token_field(); ?>
            <input type="hidden" name="licence_action" value="ask">
            <button type="submit" class="btn btn-primary">Ask for a new licence</button>
        </form>
        <?php } ?>
    </div>
</section>

<?php if ($inUse) { ?>
<section class="p202-panel" id="licence-file">
    <div class="p202-panel__head"><h2 class="p202-panel__title">Install a licence file</h2></div>
    <div class="p202-panel__body">
        <p class="text-secondary"><?php echo $tenant
            ? 'For a first licence, or a server that cannot ask for the next one. Ask the company that hosts this install for the licence file and paste the whole of it here.'
            : 'For a server that cannot reach my.tracking202.com. Sign in there, open this install\'s licence, copy the whole licence file and paste it here.'; ?></p>
        <form method="post" id="licence-install" action="<?php echo $e(get_absolute_url() . $self); ?>">
            <?php echo p202_account_token_field(); ?>
            <input type="hidden" name="licence_action" value="install">
            <div class="mb-3">
                <label class="form-label" for="licence-text">Licence file</label>
                <textarea class="form-control font-monospace" id="licence-text" name="licence_file" rows="6" autocomplete="off" spellcheck="false" required></textarea>
                <div class="form-text">It starts with { and ends with }. It is checked before anything is replaced.</div>
            </div>
            <button type="submit" class="btn btn-secondary">Install</button>
        </form>
    </div>
</section>
<?php }

template_bottom();
