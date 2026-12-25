<?php

declare(strict_types=1);

use Prosper202\User\SignInLog;
use Prosper202\User\SignInNotCompleted;
use Prosper202\User\SignInOutcome;
use Prosper202\User\TwoFactor\SecondStep;
use Prosper202\User\TwoFactor\SignInProof;

include_once(__DIR__ . '/202-config/connect.php');
include_once(__DIR__ . '/vendor/autoload.php');

prosper_log('login', 'Request received with method ' . ($_SERVER['REQUEST_METHOD'] ?? 'UNKNOWN') . ' from IP ' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'));

// Initialize variables to prevent undefined variable warnings
$error = [];
$html = [];
$mysql = [];
$selected = [];
$add_success = false;
$delete_success = false;

// Check if the application is installed
if (!is_installed()) {
    // Redirect to setup if not installed
    header('Location: ' . get_absolute_url() . '202-config/setup-config.php');
    exit;
}

if (AUTH::logged_in() || AUTH::remember_me_on_logged_out()) {
	p202_signed_in_redirect();
}

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
	$error = [];
	$slack = null;
	$username_raw = (string)($_POST['user_name'] ?? '');
	$password = (string)($_POST['user_pass'] ?? '');
	$username = trim($username_raw);
	// Validated client IP (VisitorIp): REMOTE_ADDR, or behind a proxy listed
	// in P202_TRUSTED_PROXIES the client it names, so the throttle is per
	// visitor behind a CDN and no forged header picks the bucket.
	$login_ip = AUTH::client_ip();
	$rate_limited = false;
	prosper_log('login', 'Processing login attempt for username ' . $username);

	// CSRF: the form embeds the session token; a cross-site POST cannot read it.
	$csrf_ok = AUTH::check_csrf_token();
	if (!$csrf_ok) {
		$error['user'] = 'Your session has expired. Please reload the page and try again.';
		prosper_log('login', 'Rejected login with missing/invalid CSRF token for username ' . $username);
	}

	if (!$error && $username === '') {
		$error['user'] = 'Please enter a username.';
	}

	if (!$error && $password === '') {
		$error['user'] = ($error['user'] ?? '') . ' Please enter a password.';
	}

	// Brute-force throttle: stop checking credentials once an IP or account has
	// piled up failures. Fail open if the throttle query itself errors.
	if (!$error) {
		try {
			$rate_limited = AUTH::is_rate_limited($db, $username, $login_ip);
		} catch (RuntimeException $exception) {
			prosper_log('login', 'Rate limit check failed: ' . $exception->getMessage());
		}
		if ($rate_limited) {
			$error['user'] = 'Too many failed login attempts. Please wait a few minutes and try again.';
			prosper_log('login', 'Throttled login attempt for username ' . $username . ' from IP ' . $login_ip);
		}
	}

	// A right password whose sign-in a write then failed: logged apart from a
	// failure, so the throttle does not count a database hiccup as a guess.
	$sign_in_not_completed = false;
	$not_completed_message = 'Your sign-in could not be completed. Please try again in a moment.';

	$login_result = null;
	if (!$error) {
		try {
			$login_result = AUTH::authenticate($username, $password, $db);
		} catch (SignInNotCompleted $exception) {
			$error['user'] = $not_completed_message;
			$sign_in_not_completed = true;
			prosper_log('login', 'Sign-in of username ' . $username . ' not completed: ' . $exception->getMessage());
		} catch (RuntimeException $exception) {
			$error['user'] = 'We were unable to process your login. Please try again later.';
			prosper_log('login', 'Login exception for username ' . $username . ': ' . $exception->getMessage());
		}
	}

	$user_row = $login_result['user'] ?? null;

	if (!$error && ($login_result['success'] ?? false) === false) {
		$error['user'] = 'Your username or password is incorrect.';
		prosper_log('login', 'Invalid credentials for username ' . $username);
	}

	if ($error && $user_row && !empty($user_row['user_slack_incoming_webhook'])) {
		$slack = Slack::forAccount($db, (int) $user_row['user_id']);
		$slack?->push('failed_login', ['username' => $username, 'ip' => $_SERVER['REMOTE_ADDR'] ?? 'unknown']);
	}

	// Before the attempt is logged, so a sign-in that stops here logs as not
	// completed rather than as passed. One that still needs its two-factor
	// step does too, until 202-two-factor.php finishes it.
	$second_step = SecondStep::None;
	if (empty($error) && $user_row) {
		try {
			$second_step = AUTH::secondStep((int) $user_row['user_id']);
			if ($second_step === SecondStep::None) {
				AUTH::completeSignIn($db, $user_row, $login_ip, SignInProof::Password);
			}
		} catch (\Throwable $exception) {
			$error['user'] = $not_completed_message;
			$sign_in_not_completed = true;
			prosper_log('login', 'Sign-in of user_id ' . (int) $user_row['user_id'] . ' not completed: ' . $exception->getMessage());
		}
	}

	// Don't record throttled/CSRF-rejected attempts: no credentials were checked,
	// and logging them would extend the rolling window and keep a legitimate user
	// locked out indefinitely.
	$login_id = null;
	if (!$rate_limited && $csrf_ok) {
		$login_outcome = $sign_in_not_completed || (empty($error) && $second_step !== SecondStep::None)
			? SignInOutcome::NotCompleted
			: (empty($error) ? SignInOutcome::Passed : SignInOutcome::Failed);
		try {
			// $login_ip: the address the throttle keys on, so its counts line up.
			$login_id = SignInLog::on($db)->append($username, $login_ip, $login_outcome, $error, AUTH::login_audit_snapshot());
		} catch (\Throwable $exception) {
			prosper_log('login', 'Unable to write login log row: ' . $exception->getMessage());
		}
	}

	if (empty($error) && $user_row && $second_step !== SecondStep::None) {
		prosper_log('login', 'Password accepted for user_id ' . (int) $user_row['user_id'] . '; two-factor step next');
		AUTH::holdSignIn($user_row, $login_id, isset($_POST['remember_me']));
		p202_sign_in_goto('202-two-factor.php');
	}

	if (empty($error) && $user_row) {
		prosper_log('login', 'Login succeeded for user_id ' . (int) $user_row['user_id']);

		if (isset($_POST['remember_me'])) {
			AUTH::remember_me_on_auth();
		}

		p202_signed_in_redirect();
	}

	$html['user_name'] = htmlentities($username, ENT_QUOTES, 'UTF-8');
} elseif (isset($_GET['again'])) {
	// 202-two-factor.php, whose sign-in in progress was gone.
	$error['user'] = 'That sign-in was not finished in time. Please sign in again.';
}

// The ad shows unless an admin of a paid install hid it (Account › Settings).
$showAd = !($db instanceof \mysqli) || \Prosper202\User\SignInPageAd::shows($db);
// One request answers both the wallpaper and the banner.
$signInAds = getWallpaper();
info_top(['title' => 'Sign in - Prosper202 ClickServer', 'wallpaper' => $signInAds]);
echo p202_standalone_card('Sign in', 'to your Prosper202 ClickServer'); ?>
		<?php if (isset($error['user'])) { ?>
			<div class="alert alert-danger p202-flash" role="alert" id="login-error"><i class="bi bi-x-circle"></i><div class="p202-flash__body"><?php echo htmlspecialchars(trim((string) $error['user']), ENT_QUOTES, 'UTF-8'); ?></div></div>
		<?php } ?>
		<form method="post" action="" id="login-form">
			<input type="hidden" name="token" value="<?php echo htmlspecialchars((string) ($_SESSION['token'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
			<div class="mb-3">
				<label class="form-label" for="user_name">Username</label>
				<input type="text" class="form-control" id="user_name" name="user_name" value="<?php echo $html['user_name'] ?? ''; ?>" autocomplete="username" autocapitalize="none" spellcheck="false" required<?php echo isset($html['user_name']) ? '' : ' autofocus'; ?>>
			</div>
			<div class="mb-3">
				<label class="form-label" for="user_pass">Password</label>
				<input type="password" class="form-control" id="user_pass" name="user_pass" autocomplete="current-password" required<?php echo isset($html['user_name']) ? ' autofocus' : ''; ?>>
			</div>
			<div class="form-check mb-3">
				<input class="form-check-input" type="checkbox" id="remember_me" name="remember_me">
				<label class="form-check-label" for="remember_me">Keep me signed in on this browser</label>
			</div>
			<button class="btn btn-primary w-100" type="submit">Sign in</button>
		</form>
		<p class="mt-3 mb-0 text-center small"><a href="<?php echo htmlspecialchars(get_absolute_url(), ENT_QUOTES, 'UTF-8'); ?>202-lost-pass.php">Forgot your password or username?</a></p>
<?php echo p202_standalone_card_end(); ?>
<?php echo $showAd ? p202_sign_in_banner($signInAds) : ''; ?>
<?php info_bottom();
