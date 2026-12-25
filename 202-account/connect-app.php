<?php

declare(strict_types=1);

include_once(str_repeat("../", 1) . '202-config/connect.php');
require_once __DIR__ . '/../202-config/functions-account-ui.php';

use Api\V3\Support\AiConnect;
use Api\V3\Support\AppSignIn;
use Api\V3\Support\ServerStateStore;
use Prosper202\Click\TrackingBaseUrl;

/*
 * Sign an app in: the approval step of Api\V3\Support\AppSignIn.
 *
 * An app on the person's computer opens this page in their browser. Signed
 * in, they choose what it may do, and on Allow the browser takes a one-time
 * code to the app at the loopback address the link names, or to the one web
 * address it can name, the app Tracking202 hosts (AppSignIn::HOSTED_CALLBACK).
 * Every refusal is shown here, never sent anywhere.
 * Making a key needs access_to_personal_settings, as on Account › API keys.
 */

AUTH::require_user();

// A consent page must not be framed: a click on Allow is the decision.
header('X-Frame-Options: DENY');
header("Content-Security-Policy: frame-ancestors 'none'");
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');

$e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$request = AppSignIn::readRequest($isPost ? $_POST : $_GET);
$userName = (string) ($_SESSION['user_name'] ?? '');
$error = '';
// This install as the person's browser reached it: what the app must have
// been told (and is told back, as iss), or another server sent them here.
$self = TrackingBaseUrl::forRequest($_SERVER);
if (is_array($request) && !AiConnect::sameInstall($request['install'], $self)) {
    $request = 'This sign-in link was made for ' . $request['install'] . ', not for this install (' . $self
        . '), so nothing can be approved here. If you did not expect to be sent here, close this page.';
}
$mayMakeKeys = $userObj->hasPermission('access_to_personal_settings');

if (is_string($request)) {
    http_response_code(400);
} elseif (!$mayMakeKeys) {
    http_response_code(403);
    $error = 'Signing an app in creates an API key, which your role cannot do. '
        . 'Ask an administrator of this Prosper202 to give you that permission.';
} elseif ($isPost) {
    $decision = $_POST['decision'] ?? null;
    $access = $_POST['access'] ?? null;
    $answer = ['state' => $request['state'], 'iss' => $self];
    if (!AUTH::check_csrf_token()) {
        $error = P202_ACCOUNT_TOKEN_REFUSED;
    } elseif ($decision === 'deny') {
        $answer = ['error' => 'access_denied'] + $answer;
    } elseif ($decision !== 'allow') {
        $error = 'Choose Allow or Cancel.';
    } elseif (!in_array($access, AppSignIn::ACCESSES, true)) {
        $error = 'Choose what the app may do.';
    } else {
        try {
            AppSignIn::requireSchema($db);
            $code = AppSignIn::approve(
                ServerStateStore::forInstall($db),
                (int) $_SESSION['user_own_id'],
                (int) ($_SESSION['user_session_generation'] ?? 0),
                $access,
                $request
            );
            $answer = ['code' => $code] + $answer;
        } catch (\Api\V3\Exception\ConflictException $pending) {
            $error = $pending->getMessage();
        } catch (\Throwable $failed) {
            error_log('connect-app.php: the approval was not stored: ' . $failed->getMessage());
            $error = 'The approval could not be stored, so the app was not signed in. Try again.';
        }
    }
    if ($error === '') {
        // readRequest() accepted this address: a loopback one, on this computer, or HOSTED_CALLBACK.
        header('Location: ' . $request['redirect_uri'] . '?' . http_build_query($answer), true, 303);
        exit;
    }
}

info_top(['title' => 'Sign in an app - Prosper202 ClickServer']);

if (is_string($request)) {
    echo p202_standalone_card('This link cannot be used', $request);
    echo p202_standalone_card_end();
    info_bottom();
    exit;
}

$accessHelp = [
    'read' => 'It sees what your role can see, customer records included, and changes nothing.',
    'full' => 'It can do everything your role can do here, now and if your role changes: change and delete what you can, '
        . 'and make other API keys.',
];
echo p202_standalone_card('Sign in an app');
?>
    <?php // The link's words: nothing signs them, so anyone can make a link that names any app and device. ?>
    <p class="text-break">
        An app that calls itself <strong>&ldquo;<bdi><?php echo $e($request['client_name']); ?></bdi>&rdquo;</strong>,
        on a device it calls <strong>&ldquo;<bdi><?php echo $e($request['device_name']); ?></bdi>&rdquo;</strong>,
        asks to sign in to this Prosper202 (<strong><?php echo $e($self); ?></strong>) as
        <strong><bdi><?php echo $e($userName); ?></bdi></strong>. The names are the link's; this page cannot
        check them.
    </p>
    <?php if (AppSignIn::isHostedCallback($request['redirect_uri'])) { ?>
    <p>
        Allowing it gives access to the Prosper202 app that Tracking202 hosts at
        <strong><?php echo $e(AppSignIn::HOSTED_HOST); ?></strong>, not to an app on this computer. Tracking202's
        servers will hold the API key it gets, with the access you choose.
    </p>
    <p class="small text-secondary">
        Allow it only if you started signing in at <?php echo $e(AppSignIn::HOSTED_HOST); ?> yourself, just now.
        Whoever started it gets the access you choose: a link someone sent you signs them in as you. Never send anyone
        the address of the page you land on, whatever they say it is for.
    </p>
    <?php } else { ?>
    <p class="small text-secondary">
        Allow it only if you started signing in from that app on this computer, just now. The browser then goes to
        the app at <?php echo $e((string) parse_url($request['redirect_uri'], PHP_URL_HOST)); ?>. Never send anyone the
        address of the page you land on, whatever they say it is for: it signs their app in as you.
    </p>
    <?php } ?>
<?php if ($error !== '') { ?>
    <div class="alert alert-danger p202-flash" role="alert">
        <i class="bi bi-x-circle"></i><div class="p202-flash__body"><?php echo $e($error); ?></div>
    </div>
<?php }
if ($mayMakeKeys) { ?>
    <form method="post" action="">
        <?php echo p202_account_token_field(); ?>
        <input type="hidden" name="redirect_uri" value="<?php echo $e($request['redirect_uri']); ?>">
        <input type="hidden" name="state" value="<?php echo $e($request['state']); ?>">
        <input type="hidden" name="code_challenge" value="<?php echo $e($request['code_challenge']); ?>">
        <input type="hidden" name="code_challenge_method" value="S256">
        <input type="hidden" name="client_name" value="<?php echo $e($request['client_name']); ?>">
        <input type="hidden" name="device_name" value="<?php echo $e($request['device_name']); ?>">
        <input type="hidden" name="install" value="<?php echo $e($request['install']); ?>">
        <?php // Nothing is checked: how much access a key gets is the person's choice, not the link's or a default's. ?>
        <fieldset class="mb-3">
            <legend class="form-label fs-6 fw-semibold">What may it do?</legend>
            <?php foreach (AppSignIn::ACCESSES as $access) { ?>
            <div class="form-check mb-2">
                <input class="form-check-input" type="radio" name="access" id="access-<?php echo $access; ?>"
                    value="<?php echo $access; ?>" required>
                <label class="form-check-label" for="access-<?php echo $access; ?>"><?php echo $e(AppSignIn::ACCESS_LABELS[$access]); ?></label>
                <div class="form-text"><?php echo $e($accessHelp[$access]); ?></div>
            </div>
            <?php } ?>
        </fieldset>
        <p class="small text-secondary">
            This makes an API key for the app, listed in My Account › Personal Settings › API keys. Sign the device
            out there to end it.
        </p>
        <div class="d-flex gap-2">
            <button class="btn btn-primary" type="submit" name="decision" value="allow">Allow</button>
            <button class="btn btn-outline-secondary" type="submit" name="decision" value="deny" formnovalidate>Cancel</button>
        </div>
    </form>
<?php }
echo p202_standalone_card_end();
info_bottom();
