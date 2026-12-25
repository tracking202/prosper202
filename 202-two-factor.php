<?php

declare(strict_types=1);

/*
 * The second step of a sign-in whose password 202-login.php accepted: the
 * code from the user's authenticator app or a recovery code, or, where the
 * install requires two-factor and the user has none, setting it up. Nobody
 * is signed in here until it passes; AUTH::heldSignIn() says who is asking.
 */

use Prosper202\User\SignInLog;
use Prosper202\User\SignInOutcome;
use Prosper202\User\TwoFactor\CodeVerdict;
use Prosper202\User\TwoFactor\SecondStep;
use Prosper202\User\TwoFactor\SetupSession;
use Prosper202\User\TwoFactor\SignInProof;
use Prosper202\User\TwoFactor\TwoFactorRefused;
use Prosper202\User\TwoFactor\TwoFactorStore;

include_once(__DIR__ . '/202-config/connect.php');
include_once(__DIR__ . '/vendor/autoload.php');
require_once __DIR__ . '/202-config/functions-account-ui.php';
require_once __DIR__ . '/202-config/functions-two-factor-ui.php';

header('Cache-Control: no-store');

if (!is_installed()) {
    header('Location: ' . get_absolute_url() . '202-config/setup-config.php');
    exit;
}
if (AUTH::logged_in()) {
    p202_signed_in_redirect();
}

$e = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$title = 'Two-factor sign-in - Prosper202 ClickServer';

try {
    $held = AUTH::heldSignIn($db);
} catch (\Throwable $failed) {
    prosper_log('login', 'The sign-in in progress could not be read: ' . $failed->getMessage());
    http_response_code(503);
    info_top(['title' => $title]);
    echo p202_standalone_card('Your sign-in could not be checked', 'The database did not answer. Reload this page in a moment.');
    echo p202_standalone_card_end();
    info_bottom();
    exit;
}
// None in progress, or two-factor was turned off since the password was typed.
if ($held === null || $held['step'] === SecondStep::None) {
    AUTH::dropHeldSignIn();
    p202_sign_in_goto('202-login.php', $held === null ? 'again=1' : '');
}

$userId = (int) $held['user']['user_id'];
$userName = (string) $held['user']['user_name'];
$settingUp = $held['step'] === SecondStep::SetUp;
$store = new TwoFactorStore(new \Prosper202\Database\Connection($db));
$now = time();
$error = '';

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $login_ip = AUTH::client_ip();
    $code = is_string($_POST['code'] ?? null) ? $_POST['code'] : '';
    $passed = false;
    $usedRecoveryCode = false;

    $csrf_ok = AUTH::check_csrf_token();
    if (!$csrf_ok) {
        $error = 'Your session has expired. Please reload the page and try again.';
    }
    if ($csrf_ok) {
        try {
            if ($settingUp) {
                $secret = SetupSession::secret($userId, false);
                if ($secret === null) {
                    $error = 'The key on the page had expired. Remove it from your app, then scan the new one.';
                } else {
                    $made = $store->enable($userId, $secret, $code, false, $userId, $now);
                    SetupSession::finish($userId, $made['codes']);
                    $held['user']['user_session_generation'] = $made['generation'];
                    $passed = true;
                }
            } elseif (AUTH::is_rate_limited($db, $userName, $login_ip)) {
                $error = 'Too many failed login attempts. Please wait a few minutes and try again.';
            } else {
                $verdict = $store->check($userId, $code, $now);
                $passed = $verdict->passed();
                $usedRecoveryCode = $verdict === CodeVerdict::RecoveryCodeAccepted;
                $error = $verdict->sentence();
                if ($verdict->isGuess()) {
                    // Counted by the throttle, as a wrong password is.
                    SignInLog::on($db)->append($userName, $login_ip, SignInOutcome::Failed, ['user' => $error], AUTH::login_audit_snapshot());
                    Slack::forAccount($db, $userId)?->push('failed_login', ['username' => $userName, 'ip' => $login_ip]);
                }
            }
        } catch (TwoFactorRefused $refused) {
            $error = $refused->getMessage() . ' ' . p202_two_factor_clock_hint($now);
        } catch (\Throwable $failed) {
            prosper_log('login', 'The two-factor step of user_id ' . $userId . ' failed: ' . $failed->getMessage());
            $error = 'Your code could not be checked. Please try again in a moment.';
            $passed = false;
        }
    }

    if ($passed) {
        try {
            AUTH::completeSignIn($db, $held['user'], $login_ip, SignInProof::PasswordAndCode);
        } catch (\Throwable $failed) {
            prosper_log('login', 'Sign-in of user_id ' . $userId . ' not completed: ' . $failed->getMessage());
            if ($settingUp) {
                AUTH::dropHeldSignIn();
                info_top(['title' => $title]);
                echo p202_standalone_card('Two-factor sign-in is on', 'Your sign-in could not be completed just now. Sign in again,'
                    . ' with your password and the next code your app shows.');
                echo '<a class="btn btn-primary w-100" href="' . $e(get_absolute_url()) . '202-login.php">Sign in</a>';
                echo p202_standalone_card_end();
                info_bottom();
                exit;
            }
            $passed = false;
            $error = 'Your sign-in could not be completed. Please try again in a moment, with the next code your app shows.';
        }
    }
    if ($passed) {
        try {
            SignInLog::on($db)->passed($held['login_id'], $userId, $login_ip, AUTH::login_audit_snapshot());
        } catch (\Throwable $failed) {
            prosper_log('login', 'Unable to write login log row: ' . $failed->getMessage());
        }
        prosper_log('login', 'Login succeeded for user_id ' . $userId . ' with two-factor');
        if ($held['remember']) {
            AUTH::remember_me_on_auth();
        }
        if ($settingUp) {
            Slack::forAccount($db, $userId)?->push('two_factor_on', ['user' => $userName]);
            p202_sign_in_goto('202-account/two-factor.php');
        }
        if ($usedRecoveryCode) {
            p202_account_flash('warn', 'You signed in with a recovery code, which cannot be used again. If your phone is lost,'
                . ' set up another one here.');
            p202_sign_in_goto('202-account/two-factor.php');
        }
        p202_signed_in_redirect();
    }
}

$alert = $error === '' ? '' : '<div class="alert alert-danger p202-flash" role="alert" id="login-error"><i class="bi bi-x-circle"></i>'
    . '<div class="p202-flash__body">' . $e($error) . '</div></div>';

info_top(['title' => $title]);
if ($settingUp) {
    echo p202_standalone_card('Set up two-factor sign-in', 'This install asks everyone for a code from their phone as well as a password.');
    echo $alert;
    echo p202_two_factor_scan(SetupSession::begin($userId, false), $userName, getTrackingDomain()); ?>
        <form method="post" action="" id="two-factor-form">
            <input type="hidden" name="token" value="<?php echo htmlspecialchars((string) ($_SESSION['token'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
            <?php echo p202_two_factor_code_field('Then enter the 6 digits it shows', '', true); ?>
            <button class="btn btn-primary w-100" type="submit">Turn on and sign in</button>
        </form>
<?php } else {
    echo p202_standalone_card('Enter your code', 'Open your authenticator app for the 6 digits it shows for ' . $userName . '.');
    echo $alert; ?>
        <form method="post" action="" id="two-factor-form">
            <input type="hidden" name="token" value="<?php echo htmlspecialchars((string) ($_SESSION['token'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
            <?php echo p202_two_factor_code_field('Code', '', true); ?>
            <button class="btn btn-primary w-100" type="submit">Sign in</button>
        </form>
        <details class="p202-disclosure mt-3">
            <summary>Lost your phone? <span class="p202-disclosure__hint">use a recovery code</span></summary>
            <div class="p202-disclosure__body">
                <form method="post" action="" id="recovery-form">
                    <input type="hidden" name="token" value="<?php echo htmlspecialchars((string) ($_SESSION['token'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                    <div class="mb-3">
                        <label class="form-label" for="recovery_code">Recovery code</label>
                        <input type="text" class="form-control" id="recovery_code" name="code" autocomplete="off" autocapitalize="characters" spellcheck="false" maxlength="32" placeholder="XXXX-XXXX-XXXX-XXXX" required>
                        <div class="form-text">No recovery codes either? An admin of this install can turn two-factor off for you.</div>
                    </div>
                    <button class="btn btn-secondary w-100" type="submit">Sign in with it</button>
                </form>
            </div>
        </details>
<?php } ?>
        <p class="mt-3 mb-0 text-center small"><a href="<?php echo $e(get_absolute_url()); ?>202-login.php">Sign in as someone else</a></p>
<?php
echo p202_standalone_card_end();
info_bottom();
