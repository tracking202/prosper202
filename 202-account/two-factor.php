<?php

declare(strict_types=1);

include_once(str_repeat("../", 1) . '202-config/connect.php');
require_once __DIR__ . '/../202-config/functions-account-ui.php';
require_once __DIR__ . '/../202-config/functions-two-factor-ui.php';

AUTH::require_user();

/*
 * Account › Two-factor sign-in, for every user: turn it on, move it to
 * another phone, make new recovery codes, turn it off. Turning it on asks
 * for the password; every change after that for the password and a code.
 */

use Prosper202\User\TwoFactor\CodeVerdict;
use Prosper202\User\TwoFactor\SetupSession;
use Prosper202\User\TwoFactor\TwoFactorPolicy;
use Prosper202\User\TwoFactor\TwoFactorRefused;
use Prosper202\User\TwoFactor\TwoFactorStore;

header('Cache-Control: no-store');

$e = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$userId = (int) $_SESSION['user_own_id'];
$userName = (string) $_SESSION['user_name'];
$conn = new \Prosper202\Database\Connection($db);
$store = new TwoFactorStore($conn);
$now = time();
// Where a sign-in that had to set it up was going (202-two-factor.php).
$return = p202_sign_in_return();
$here = '202-account/two-factor.php' . ($return === null ? '' : '?redirect=' . rawurlencode($return));
$self = get_absolute_url() . $here;

try {
    AUTH::set_timezone($_SESSION['user_timezone']);
    $status = $store->status($userId, $now);
    $required = (new TwoFactorPolicy($conn))->required();
    $readable = true;
} catch (\Throwable $failed) {
    error_log('202-account/two-factor.php: ' . $failed->getMessage());
    $status = null;
    $required = false;
    $readable = false;
}

/** @var array<string, string> $errors which form was refused, and field => sentence */
$errors = [];
$refusedForm = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!AUTH::check_csrf_token()) {
        p202_account_flash('bad', P202_ACCOUNT_TOKEN_REFUSED);
        p202_account_redirect($here);
    }
    if (!$readable) {
        p202_account_flash('bad', 'Two-factor sign-in could not be read just now, so nothing was changed. Try again.');
        p202_account_redirect($here);
    }
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    $slack = Slack::forAccount($db, (int) $_SESSION['user_own_id']);

    if ($action === 'saved') {
        SetupSession::clear();
        $return === null ? p202_account_redirect($here) : p202_signed_in_redirect();
    }
    if ($action === 'cancel') {
        SetupSession::clear();
        p202_account_redirect($here);
    }

    $changed = false;
    try {
        if ($action === 'confirm') {
            $secret = SetupSession::secret($userId, $status !== null);
            if ($secret === null) {
                p202_account_flash('warn', 'That setup had expired, so nothing was changed. Start again.');
                p202_account_redirect($here);
            }
            $refusedForm = 'confirm';
            $made = $store->enable($userId, $secret, is_string($_POST['code'] ?? null) ? $_POST['code'] : '', $status !== null, $userId, $now);
            $changed = true;
            // Every other session and remembered browser of the user is gone; this one goes on.
            AUTH::keepSessionAfterPasswordChange($made['generation']);
            AUTH::forgetRememberMeCookie();
            SetupSession::finish($userId, $made['codes']);
            $slack?->push($status === null ? 'two_factor_on' : 'two_factor_moved', ['user' => $userName]);
            p202_account_flash('ok', ($status === null ? 'Two-factor sign-in is on.' : 'Two-factor sign-in uses your new phone, and the old codes no longer work.')
                . ' Every other browser signed in as you is signed out.');
            p202_account_redirect($here);
        }

        $needsCode = in_array($action, ['move', 'codes', 'off'], true);
        if (!$needsCode && $action !== 'setup') {
            p202_account_flash('bad', 'That form is not one this page has, so nothing was changed.');
            p202_account_redirect($here);
        }
        if ($needsCode !== ($status !== null)) {
            p202_account_flash('warn', 'Two-factor sign-in was changed in another window. The page now shows what is set.');
            p202_account_redirect($here);
        }
        $refusedForm = $action;
        $password = p202_account_check_password($db, $userId, $_POST['password'] ?? null);
        if ($password !== 'ok') {
            $errors['password'] = match ($password) {
                'missing' => 'Enter your password.',
                'unread' => 'Your password could not be checked just now. Try again.',
                default => 'That password is not right.',
            };
        } elseif ($needsCode) {
            $verdict = $store->check($userId, is_string($_POST['code'] ?? null) ? $_POST['code'] : '', $now);
            if (!$verdict->passed()) {
                $errors['code'] = $verdict->sentence();
            }
        }
        if ($errors === []) {
            if ($action === 'codes') {
                $made = $store->newRecoveryCodes($userId, $now);
                $changed = true;
                SetupSession::finish($userId, $made);
                p202_account_flash('ok', 'Your new recovery codes are below. The old ones no longer work.');
            } elseif ($action === 'off') {
                $store->turnOffOwn($userId, $now);
                $changed = true;
                SetupSession::clear();
                $slack?->push('two_factor_off', ['user' => $userName]);
                p202_account_flash('ok', 'Two-factor sign-in is off. You sign in with your password alone.');
            } else {
                SetupSession::clear();
                SetupSession::begin($userId, $needsCode);
            }
            p202_account_redirect($here);
        }
    } catch (TwoFactorRefused $refused) {
        $errors['code'] = $refused->getMessage() . ($refusedForm === 'confirm' ? ' ' . p202_two_factor_clock_hint($now) : '');
    } catch (\Throwable $failed) {
        error_log('202-account/two-factor.php: ' . $action . ' failed: ' . $failed->getMessage());
        p202_account_flash('bad', $changed
            ? 'Two-factor sign-in was changed, but the page could not finish. Check what it shows now, and make new recovery codes if you did not get yours.'
            : 'Two-factor sign-in could not be changed just now; nothing changed. Try again.');
        p202_account_redirect($here);
    }
}

$codes = $readable && $status !== null ? SetupSession::codes($userId) : [];
$secret = $readable && $codes === [] ? SetupSession::secret($userId, $status !== null) : null;

/** The password (and code) a change asks for, with what was refused of this form. */
$proofFields = static function (string $form, bool $code) use (&$errors, &$refusedForm): string {
    $shown = $refusedForm === $form ? $errors : [];

    return '<div class="mb-3"><label class="form-label" for="password_' . $form . '">Your password</label>'
        . '<input type="password" class="form-control' . p202_account_invalid($shown, 'password') . '" id="password_' . $form
        . '" name="password" required autocomplete="current-password">' . p202_account_field_error($shown, 'password') . '</div>'
        . ($code ? p202_two_factor_code_field('A code from your app, or a recovery code', $shown['code'] ?? '', false, 'code_' . $form) : '');
};

$changes = [
    ['move', 'Use another phone', 'scan a new QR code', 'Continue', 'btn-primary'],
    ['codes', 'New recovery codes', 'the old ones stop working', 'Make new codes', 'btn-primary'],
    ['off', 'Turn off', 'sign in with your password alone', 'Turn off', 'btn-outline-danger'],
];

template_top('Two-factor sign-in');
?>

<div class="p202-page-header">
    <div class="p202-page-header__icon"><i class="bi bi-shield-lock"></i></div>
    <div class="p202-page-header__text">
        <h1 class="p202-page-header__title">Two-factor sign-in</h1>
        <p class="p202-page-header__desc">Sign in with your password and a code from an app on your phone, so a stolen password is not enough.</p>
    </div>
</div>

<?php
$extra = $readable ? [] : [['kind' => 'bad', 'text' => 'Two-factor sign-in could not be read just now. Reload the page to see it.']];
echo p202_account_render_flashes($extra);

if ($readable) { ?>
<div class="row g-4">
    <div class="col-12 col-lg-7">
        <section class="p202-panel" id="two-factor">
            <div class="p202-panel__head">
                <h2 class="p202-panel__title"><?php echo $codes !== [] ? 'Save your recovery codes' : ($secret !== null ? 'Add it to your app' : 'Your sign-in'); ?></h2>
                <?php echo p202_two_factor_pill($status !== null); ?>
            </div>
            <div class="p202-panel__body">
    <?php if ($codes !== []) {
        echo p202_two_factor_codes($codes); ?>
                <form method="post" action="<?php echo $e($self); ?>" id="two-factor-saved"><?php echo p202_account_token_field(); ?><input type="hidden" name="action" value="saved">
                    <div class="p202-form-actions"><button class="btn btn-primary" type="submit">I have saved these codes</button></div>
                </form>
    <?php } elseif ($secret !== null) {
        echo p202_two_factor_scan($secret, $userName, getTrackingDomain()); ?>
                <form method="post" action="<?php echo $e($self); ?>" id="two-factor-confirm"><?php echo p202_account_token_field(); ?><input type="hidden" name="action" value="confirm">
                        <?php echo p202_two_factor_code_field('Then enter the 6 digits it shows', $refusedForm === 'confirm' ? ($errors['code'] ?? '') : '', true); ?>
                    <div class="p202-form-actions"><button class="btn btn-primary" type="submit"><?php echo $status === null ? 'Turn on' : 'Use this phone'; ?></button></div>
                </form>
                <form method="post" action="<?php echo $e($self); ?>" id="two-factor-cancel"><?php echo p202_account_token_field(); ?><input type="hidden" name="action" value="cancel"><button class="btn btn-link btn-sm p-0" type="submit">Cancel</button></form>
    <?php } elseif ($status === null) { ?>
                <form method="post" action="<?php echo $e($self); ?>" id="two-factor-setup"><?php echo p202_account_token_field(); ?><input type="hidden" name="action" value="setup">
                        <?php echo $proofFields('setup', false); ?>
                    <div class="form-text mb-2">Turning it on signs you out of every other browser.</div>
                    <div class="p202-form-actions"><button class="btn btn-primary" type="submit">Set up</button></div>
                </form>
    <?php } else { ?>
                <div class="p202-strip mb-3">
                    <div class="p202-strip__row"><span class="p202-strip__label">On since</span><span class="p202-strip__value"><?php echo $e(date('j M Y', $status->enabledAt)); ?></span></div>
                    <div class="p202-strip__row"><span class="p202-strip__label">Recovery codes left</span><span class="p202-strip__value" id="codes-left"><?php echo $status->recoveryCodesLeft; ?></span></div>
                </div>
                    <?php if ($status->lockedUntil !== null) {
                        echo p202_flash('warn', 'Too many wrong codes were entered, so codes from your app are refused until '
                        . date('H:i T', $status->lockedUntil) . '. Recovery codes still work. If it was not you, change your password.');
                    } ?>
                <?php foreach ($changes as [$form, $label, $hint, $button, $style]) { ?>
                <details class="p202-disclosure mb-2"<?php echo $refusedForm === $form ? ' open' : ''; ?>>
                    <summary><?php echo $e($label); ?> <span class="p202-disclosure__hint"><?php echo $e($hint); ?></span></summary>
                    <div class="p202-disclosure__body">
                        <?php if ($form === 'off' && $required) { ?>
                        <p class="mb-0">This install requires two-factor sign-in, so it stays on.</p>
                        <?php } else { ?>
                        <form method="post" action="<?php echo $e($self); ?>" id="two-factor-<?php echo $form; ?>"><?php echo p202_account_token_field(); ?><input type="hidden" name="action" value="<?php echo $form; ?>">
                            <?php echo $proofFields($form, true); ?>
                            <div class="p202-form-actions"><button class="btn <?php echo $style; ?>" type="submit"><?php echo $e($button); ?></button></div>
                        </form>
                        <?php } ?>
                    </div>
                </details>
                <?php } ?>
                    <?php if ($return !== null) { ?>
                <a class="btn btn-secondary mt-3" href="<?php echo $e($return); ?>">Continue</a>
                    <?php } ?>
    <?php } ?>
            </div>
        </section>
    </div>
</div>
<?php }
template_bottom();
