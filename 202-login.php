<?php

declare(strict_types=1);

use Prosper202\User\SignInLog;
use Prosper202\User\SignInNotCompleted;
use Prosper202\User\SignInOutcome;
use Prosper202\User\SignInRecord;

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

function logged_in_redirect($safe_context = false)
{
	prosper_log('login', 'User already authenticated, preparing redirect.');

	// A page on this install only; PHP decoded it once, as each link encodes it once.
	if (isset($_GET['redirect'])) {
		$target = \Prosper202\Http\SignInReturn::path((string) $_GET['redirect']);
		if ($target !== null) {
			prosper_log('login', 'Redirecting authenticated user to ' . $target);
			header('location: ' . $target);
			exit;
		}
	}

	// Default: redirect to account dashboard
	prosper_log('login', 'Redirecting to account dashboard.');
	header('location: ' . get_absolute_url() . '202-account');
	exit;
}

if (AUTH::logged_in() || AUTH::remember_me_on_logged_out()) {
	//die('already logged in, redirecting...');
	logged_in_redirect();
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

	// Brute-force throttle: one account's attempts are counted, checked and
	// logged one at a time under its sign-in lock, so requests in flight
	// together cannot all pass the count (AUTH::begin_sign_in_attempt()). It
	// fails open when the lock or the log cannot be read, and says so.
	$begun = ['lock' => null, 'throttled' => false, 'busy' => false, 'failure' => null];
	if (!$error) {
		$begun = AUTH::begin_sign_in_attempt($db, $username, $login_ip);
		$rate_limited = $begun['throttled'];
		if ($begun['failure'] !== null) {
			prosper_log('login', 'Sign-in throttle: ' . $begun['failure']);
		}
		if ($begun['busy']) {
			$error['user'] = 'Your sign-in could not be completed. Please try again in a moment.';
			prosper_log('login', 'Sign-in of username ' . $username . ' waited too long for another attempt at the account');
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
		$slack?->push('failed_login', ['username' => $username, 'ip' => $login_ip]);
	}

	// Before the attempt is logged, so a sign-in that stops here logs as not
	// completed rather than as passed.
	if (empty($error) && $user_row) {
		AUTH::delete_old_auth_hash();

		[$modal_status, $vip_perks_status] = SignInRecord::surveyFlags(getSurveyData($user_row['install_hash']));

		try {
			SignInRecord::on($db)->record((int) $user_row['user_id'], $login_ip, $modal_status, $vip_perks_status);

			$mod_sql = "SHOW COLUMNS FROM 202_landing_pages LIKE 'leave_behind_page_url'";
			$mod_row = memcache_mysql_fetch_assoc($mod_sql);
			$user_row['user_mods_lb'] = ($mod_row && (int) ($user_row['user_mods_lb'] ?? 0) === 1) ? 1 : 0;

			// Its owner lookup throws before the session is written.
			AUTH::begin_user_session($user_row);
			$_SESSION['user_mods_lb'] = $user_row['user_mods_lb'];
		} catch (\Throwable $exception) {
			$error['user'] = $not_completed_message;
			$sign_in_not_completed = true;
			prosper_log('login', 'Sign-in of user_id ' . (int) $user_row['user_id'] . ' not completed: ' . $exception->getMessage());
		}
	}

	// Don't record throttled, busy or CSRF-rejected attempts: no credentials
	// were checked, and logging them would extend the rolling window and keep a
	// legitimate user locked out indefinitely.
	if (!$rate_limited && !$begun['busy'] && $csrf_ok) {
		$login_outcome = $sign_in_not_completed
			? SignInOutcome::NotCompleted
			: (empty($error) ? SignInOutcome::Passed : SignInOutcome::Failed);
		try {
			// $login_ip: the address the throttle keys on, so its counts line up.
			SignInLog::on($db)->append($username, $login_ip, $login_outcome, $error, AUTH::login_audit_snapshot());
		} catch (\Throwable $exception) {
			prosper_log('login', 'Unable to write login log row: ' . $exception->getMessage());
		}
	}

	// After the attempt's row: the next attempt at the account counts it.
	AUTH::end_sign_in_attempt($db, $begun);

	if (empty($error) && $user_row) {
		prosper_log('login', 'Login succeeded for user_id ' . (int) $user_row['user_id']);

		if (isset($_POST['remember_me'])) {
			AUTH::remember_me_on_auth();
		}

		logged_in_redirect(true);
	}

	$html['user_name'] = htmlentities($username, ENT_QUOTES, 'UTF-8');
}

info_top(['title' => 'Sign in - Prosper202 ClickServer', 'ads' => true]);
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
		<!-- P202_CS_Login_Page_288x200 -->
		<div class="p202-standalone__ad" id="div-gpt-ad-1398648278789-0">
			<script>
				googletag.cmd.push(function() {
					googletag.display('div-gpt-ad-1398648278789-0');
				});
			</script>
		</div>
<?php info_bottom();
