<?php
declare(strict_types=1);
//include functions
require_once(__DIR__ . '/functions.php');
require_once(__DIR__ . '/Security/PlaceholderSecret.php');

// The wizard runs before 202-config.php exists, so connect.php (which starts
// the session and mints the token) cannot load; the token is minted here, in
// the same session the rest of the install keeps.
$wizard_token = p202_standalone_wizard_token();


//check to see if the sample config file exists
if (!file_exists(substr(__DIR__, 0, -10) . '/202-config-sample.php')) {
	_die('Sorry, I need a 202-config-sample.php file to work from. Please re-upload this file from your Prosper202 installation.');
}


//lets make a new config file
$configFile = file(substr(__DIR__, 0, -10) . '/202-config-sample.php');
if ($configFile === false) {
	_die('Sorry, I could not read 202-config-sample.php. Please re-upload this file from your Prosper202 installation.');
}


//check to see if the directory is writable
if (!is_writable(substr(__DIR__, 0, -10) . '/')) {
	_die("Sorry, I can't write to the directory. You'll have to either change the permissions on your Prosper202 directory or create your 202-config.php manually.");
}


require_once __DIR__ . '/functions-setup-config.php';
if (p202_setup_config_is_terminals(dirname(__DIR__))) {
	http_response_code(403);
	_die("<h6>This copy is set up from a terminal</h6>
	<p><small>Run <code>php bin/p202-install install</code> in its directory. To use this page instead, delete the file <code>202-config/terminal-install</code> on the server first.</small></p>");
}
$config_line_re = P202_SETUP_CONFIG_LINE_RE;

// Check if 202-config.php has been created
if (file_exists(substr(__DIR__, 0, -10) . '/202-config.php')) {
	//_die("<p>The file '202-config.php' already exists. If you need to reset any of the configuration items in this file, please delete it first. You may try <a href='install.php'>installing now</a>.</p>");
	$handle = fopen(substr(__DIR__, 0, -10) . '/202-config.php', 'r');
	$old = [];
	while ($handle !== false && !feof($handle)) {
		$line = fgets($handle);
		if ($line === false) {
			continue;
		}
		$matches = [];
			if (preg_match($config_line_re, $line, $matches)) {
			$value = unescape_config_value($matches[2]);
			switch ($matches[1]) {
			case '$dbname':
				$odbname = $value;
				break;
			case '$dbuser':
				$odbuser = $value;
				break;
			case '$dbpass':
				$odbpass = $value;
				break;
			case '$dbhost':
				$odbhost = $value;
				break;
			case '$dbhostro':
				$odbhostro = $value;
				break;
			case '$mchost':
				$omchost = $value;
				break;
			}
		}
	}
	if ($handle !== false) {
		fclose($handle);
	}
}



$config_path = substr(__DIR__, 0, -10) . '/202-config.php';
$config_source = file_exists($config_path) ? @file_get_contents($config_path) : false;
// A 202-config.php in the format before the DB class (see
// p202_setup_config_is_legacy()); false when it cannot be read.
$config_legacy = is_string($config_source) && p202_setup_config_is_legacy($config_source);

$config_locked = p202_setup_config_locked(
	file_exists(substr(__DIR__, 0, -10) . '/202-config.php'),
	$odbhost ?? null,
	$odbuser ?? null,
	$odbpass ?? null,
	$odbname ?? null
);

// A database is configured and nobody has an account: whoever set it up may
// change it, not the first visitor, and the form below holds its password.
$config_owner = $config_source === false || \Prosper202\Install\InstallOwner::holds($_SESSION ?? [], dirname(__DIR__));

if (isset($_GET['step'])) {
	$step = $_GET['step'];
} else {
	$step = 0;
}

/*
 * The legacy format migration (step=1.1, then a POST to step=2.2) rewrites a
 * 202-config.php from a release before the DB class into the current format.
 * The installs that need it are installed ones, so the lock above does not
 * stop it — but it is the only thing that passes the lock, and it is built so
 * that passing it wins nothing:
 *
 *  - it runs only while 202-config.php is in the legacy format, read
 *    narrowly (p202_setup_config_is_legacy(): plain settings and no code), so
 *    a current configuration is never rewritten by it;
 *  - it takes no settings from the request. Every value — database, user,
 *    password, hosts — is carried over from the old file unchanged, so it
 *    cannot point the install at another database, replica or cache; changing
 *    one is an edit on the server, as the lock says. The page does not show
 *    them either;
 *  - its POST carries the session token, and the carried settings must
 *    connect to their database before anything is written; the file is
 *    replaced in one rename, never truncated in place.
 *
 * So an unauthenticated visitor can do no more than the operator was asked
 * to: bring the file to the current format with the settings it already has.
 */
$migrating = $step === '1.1' || $step === '2.2';
if ($migrating) {
	if (!$config_legacy) {
		_die("<h6>Nothing to update</h6>
		<p><small>" . (is_string($config_source)
			? "This install's <code>202-config.php</code> is already in the current format."
			: "There is no <code>202-config.php</code> to update yet.") . "</small></p>
		<p><a class='btn btn-primary w-100' href='" . (is_string($config_source) ? get_absolute_url() . "202-login.php'>Sign in" : "setup-config.php?step=1'>Enter the database settings") . "</a></p>");
	}
	$carried = p202_setup_config_values((string) $config_source);
	$carried += ['dbpass' => ''];
	$carried += ['dbhostro' => $carried['dbhost'], 'mchost' => 'localhost'];

	if ($step === '1.1') {
		info_top(['title' => 'Update 202-config.php - Prosper202 ClickServer', 'wide' => true]);
		echo p202_standalone_card('Update 202-config.php', 'Your 202-config.php is from an older release and needs to be rewritten in the current format.');
?>
			<p>The database name, user, password and hosts in it are carried over unchanged; nothing else in the install changes. To change any of them, edit <code>202-config.php</code> on the server instead.</p>
			<form method="post" action="setup-config.php?step=2.2" id="setup-config-migrate">
				<input type="hidden" name="token" value="<?php echo htmlspecialchars($wizard_token, ENT_QUOTES, 'UTF-8'); ?>">
				<button class="btn btn-primary w-100" type="submit">Update 202-config.php</button>
			</form>
<?php
		echo p202_standalone_card_end();
		info_bottom();
		exit;
	}

	if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !p202_standalone_wizard_token_ok()) {
		_die("<h6>Security check failed</h6>
		<p><small>Your session has expired or the security check failed, so nothing was written. Open the update again.</small></p>
		<p><a href='setup-config.php?step=1.1' class='btn btn-primary w-100'>Update 202-config.php</a></p>");
	}
	mysqli_report(MYSQLI_REPORT_OFF);
	$probe = @mysqli_connect($carried['dbhost'], $carried['dbuser'], $carried['dbpass'], $carried['dbname']);
	if (!$probe) {
		$db_error_msg = htmlspecialchars((string) mysqli_connect_error(), ENT_QUOTES, 'UTF-8');
		_die("<h6>The settings in 202-config.php do not connect</h6>
		<p><small>Nothing was written. The database settings in your old <code>202-config.php</code> could not reach their database, so they are not carried into the new format. Correct them in the file on the server, then open the update again.</small></p>
		<p class='text-danger'><strong>MySQL Error: $db_error_msg</strong></p>
		<p><a href='setup-config.php?step=1.1' class='btn btn-primary w-100'>Update 202-config.php</a></p>");
	}
	mysqli_close($probe);
	if (!p202_setup_config_replace($config_path, p202_setup_config_render($configFile, $carried))) {
		_die("<p>Could not write <code>202-config.php</code>. Nothing was changed; check the directory permissions, or update the file by hand from <code>202-config-sample.php</code>.</p>");
	}
	_die("<h6>202-config.php updated</h6><p><small>It is in the current format now, with the same database settings.</small></p><p><a class='btn btn-primary w-100' href='" . get_absolute_url() . "202-login.php'>Sign in</a></p>");
}

if ($config_locked) {
	_die("<h6>Prosper202 is already set up</h6>
		<p><small>This install already has a <code>202-config.php</code> and an account, so the setup wizard will not change its database settings. To change them, edit <code>202-config.php</code> on the server.</small></p>"
		. ($config_legacy ? "<p><small>Its <code>202-config.php</code> is from an older release and needs updating to the current format, which keeps every setting.</small></p><p><a class='btn btn-primary w-100' href='setup-config.php?step=1.1'>Update 202-config.php</a></p>" : '')
		. "<p><a class='btn " . ($config_legacy ? 'btn-secondary' : 'btn-primary') . " w-100' href='" . get_absolute_url() . "202-login.php'>Sign in</a></p>");
}
if (!$config_owner) {
	header('Location: ' . get_absolute_url() . '202-config/claim.php');
	exit;
}

/**
 * The database form, with what is already known filled in.
 *
 * @param array<string, string|null> $known dbname, dbuser, dbpass, dbhost, dbhostro, mchost; null for the usual value
 * @param string $code '' for no set-up code, else 'ask' or 'wrong' (Prosper202\Install\SetupCode)
 */
function p202_setup_config_form(array $known, string $token, string $code = ''): void
{
		info_top(['title' => 'Database - Prosper202 ClickServer', 'wide' => true]);
		echo p202_standalone_card('Your database', "Enter your database connection details. If you're not sure about these, contact your host.");
		if ($code === 'wrong') { ?>
			<div class="alert alert-danger p202-flash" role="alert"><i class="bi bi-x-circle"></i>
				<div class="p202-flash__body">That is not the code in the file. Nothing was written.</div>
			</div>
<?php } ?>
			<form method="post" action="setup-config.php?step=2" id="setup-config-form">
				<input type="hidden" name="token" value="<?php echo htmlspecialchars($token, ENT_QUOTES, 'UTF-8'); ?>">
				<?php if ($code !== '') { ?>
				<div class="mb-3">
					<label for="setup_code" class="form-label">Set-up code</label>
					<input type="text" class="form-control" id="setup_code" name="setup_code" autocomplete="off" autocapitalize="characters" spellcheck="false" required autofocus>
					<div class="form-text">
						One check that this server is yours, because these settings do not show it: they do when the database is on
						this server and has a password. On your server, open <code><?php echo htmlspecialchars(\Prosper202\Install\SetupCode::FILE, ENT_QUOTES, 'UTF-8'); ?></code>,
						the file next to <code>202-config-sample.php</code> (your host's file manager or FTP shows it), and type the code in it.
					</div>
				</div>
				<?php } ?>
				<div class="mb-3">
					<label for="dbname" class="form-label">Database name</label>
					<input type="text" class="form-control" id="dbname" name="dbname" value="<?php echo htmlspecialchars($known['dbname'] ?? 'prosper202', ENT_QUOTES, 'UTF-8'); ?>" required>
					<div class="form-text">The database to run Prosper202 in. It is created if it does not exist and your user may create it.</div>
				</div>
				<div class="row g-3 mb-3">
					<div class="col-sm-6">
						<label for="dbuser" class="form-label">Username</label>
						<input type="text" class="form-control" id="dbuser" name="dbuser" value="<?php echo htmlspecialchars($known['dbuser'] ?? 'root', ENT_QUOTES, 'UTF-8'); ?>" autocomplete="off" required>
					</div>
					<div class="col-sm-6">
						<label for="dbpass" class="form-label">Password</label>
						<input type="password" class="form-control" id="dbpass" name="dbpass" value="<?php echo htmlspecialchars($known['dbpass'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" autocomplete="off">
					</div>
				</div>
				<div class="mb-3">
					<label for="dbhost" class="form-label">Database host</label>
					<input type="text" class="form-control" id="dbhost" name="dbhost" value="<?php echo htmlspecialchars($known['dbhost'] ?? 'localhost', ENT_QUOTES, 'UTF-8'); ?>" required>
					<div class="form-text">Almost always localhost.</div>
				</div>
				<details class="p202-disclosure mb-3" data-p202-remember="setup-config-advanced">
					<summary>Advanced <span class="p202-disclosure__hint">reporting database, Memcache, table prefix</span></summary>
					<div class="p202-disclosure__body">
						<div class="mb-3">
							<label for="dbhostro" class="form-label">Reporting database host</label>
							<input type="text" class="form-control" id="dbhostro" name="dbhostro" value="<?php echo htmlspecialchars($known['dbhostro'] ?? 'localhost', ENT_QUOTES, 'UTF-8'); ?>">
							<div class="form-text">A dedicated database for reports, if you have one. Leave it as localhost if not.</div>
						</div>
						<div class="mb-3">
							<label for="mchost" class="form-label">Memcache host</label>
							<input type="text" class="form-control" id="mchost" name="mchost" value="<?php echo htmlspecialchars($known['mchost'] ?? 'localhost', ENT_QUOTES, 'UTF-8'); ?>">
							<div class="form-text">Leave it alone if you do not know what it is.</div>
						</div>
						<div class="mb-1">
							<label for="prefix" class="form-label">Table prefix</label>
							<input type="text" class="form-control" id="prefix" name="prefix" value="202_" readonly>
							<div class="form-text">Always 202_; it cannot be changed.</div>
						</div>
					</div>
				</details>
				<button class="btn btn-primary w-100" type="submit">Save database settings</button>
			</form>
<?php
		echo p202_standalone_card_end();

		info_bottom();
}

switch ($step) {
	case 0:
		info_top(['title' => 'Set up - Prosper202 ClickServer', 'wide' => true]);
		echo p202_standalone_card('Welcome to Prosper202', 'Before getting started, Prosper202 needs to know how to reach your database.');
?>
			<p>Have these ready; your host supplies them:</p>
			<ul>
				<li>Database name</li>
				<li>Database username and password</li>
				<li>Database host</li>
				<li>Reporting database host and Memcache host (optional)</li>
			</ul>
			<p class="small text-secondary">All this step does is write them into <code>202-config.php</code>. If it cannot, open <code>202-config-sample.php</code> in a text editor, fill in your details and save it as <code>202-config.php</code>.</p>
			<a href="setup-config.php?step=1" class="btn btn-primary w-100">Let&#8217;s go</a>
<?php
		echo p202_standalone_card_end();

		info_bottom();

		break;

	case 1:
		p202_setup_config_form([
			'dbname' => $odbname ?? null,
			'dbuser' => $odbuser ?? null,
			'dbpass' => $odbpass ?? null,
			'dbhost' => $odbhost ?? null,
			'dbhostro' => $odbhostro ?? null,
			'mchost' => $omchost ?? null,
		], $wizard_token);
		break;

	case 2:
		// Writing 202-config.php is a POST from the form above, carrying the
		// session token; a link or a cross-site form writes nothing.
		if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !p202_standalone_wizard_token_ok()) {
			_die("<h6>Security check failed</h6>
			<p><small>Your session has expired or the security check failed, so nothing was written. Enter your database settings again.</small></p>
			<p><a href='setup-config.php?step=1' class='btn btn-primary w-100'>Enter the database settings</a></p>");
		}

		$dbname  = trim((string) ($_POST['dbname'] ?? ''));
		$dbuser   = trim((string) ($_POST['dbuser'] ?? ''));
		$dbpass = trim((string) ($_POST['dbpass'] ?? ''));
		$dbhost  = trim((string) ($_POST['dbhost'] ?? ''));
		$dbhostro  = trim((string) ($_POST['dbhostro'] ?? ''));
		$mchost  = trim((string) ($_POST['mchost'] ?? ''));

		if (\Prosper202\Security\PlaceholderSecret::isPassword($dbpass)) {
			_die("<h6>Choose another database password</h6>
			<p><small>That password is a sample value anyone can guess, so nothing was written. Give the database user a password of its own in your hosting control panel, then enter it here.</small></p>
			<p><a href='setup-config.php?step=1' class='btn btn-primary w-100'>Enter the database settings</a></p>");
		}

		// Tells wrong credentials from a missing database, which it creates.
		$target = new \Prosper202\Install\DatabaseTarget($dbhost, $dbname, $dbuser, $dbpass, $dbhostro, $mchost);

		// Typing a password this server's own database takes shows whose install
		// this is. Other settings do not, and are not connected to until the code does.
		$setup_code = new \Prosper202\Install\SetupCode(dirname(__DIR__));
		$unproven = $config_source === false && !\Prosper202\Install\InstallOwner::holds($_SESSION ?? [], dirname(__DIR__));
		$code_needed = $unproven && \Prosper202\Install\SetupCode::neededFor($target);
		$guess_lock = null;
		if ($unproven && !$code_needed) {
			// A password might be guessed: one wrong one a second for the whole install, as on claim.php.
			try {
				$guess_lock = \Prosper202\Lock\FileLock::take(__DIR__ . '/temp/claim.lock');
				if ($guess_lock === null) {
					_die("<h6>Someone else is setting this up</h6>
			<p><small>Another set-up request is being checked at this moment, so yours was not. Nothing was written. Try again in a few seconds.</small></p>
			<p><a href='setup-config.php?step=1' class='btn btn-primary w-100'>Enter the database settings</a></p>");
				}
			} catch (\Prosper202\Lock\FileLockFailed $e) {
				error_log('Prosper202 install: ' . $e->getMessage() . '; the setup wizard asks for its code instead');
				$code_needed = true;
			}
		}
		if ($code_needed) {
			$typed_code = is_string($_POST['setup_code'] ?? null) ? trim($_POST['setup_code']) : '';
			if ($typed_code === '' || !$setup_code->accepts($typed_code)) {
				if (!$setup_code->isReady()) {
					_die("<p>Could not write <code>" . \Prosper202\Install\SetupCode::FILE . "</code>, which holds a code to check that this server is yours. Nothing was changed; check the directory permissions, or create <code>202-config.php</code> yourself from <code>202-config-sample.php</code>.</p>");
				}
				p202_setup_config_form($target->toConfig(), $wizard_token, $typed_code === '' ? 'ask' : 'wrong');
				break;
			}
			\Prosper202\Install\InstallOwner::grant(dirname(__DIR__));
		}

		try {
			(new \Prosper202\Install\ExistingProvisioner())->apply($target);
			$database_problem = null;
		} catch (\Prosper202\Install\InstallProblem $e) {
			$database_problem = $e;
		}

		//if it could not connect, error
		if ($database_problem?->step === \Prosper202\Install\ExistingProvisioner::CONNECT) {
			if ($guess_lock !== null) {
				sleep(1);
				$guess_lock->release();
			}
			$db_error_msg = htmlspecialchars($database_problem->getMessage(), ENT_QUOTES, 'UTF-8');
			$db_error_no = $database_problem->errno;
			$dbhost_html = htmlspecialchars($dbhost, ENT_QUOTES, 'UTF-8');

			_die("<h6>Error establishing a database connection</h6>
			<p><small>This either means that the username and password information is incorrect or we can't contact the database server at <code>$dbhost_html</code>. This could mean your host's database server is down.</small></p>
			<p class='text-danger'><strong>MySQL Error ($db_error_no): $db_error_msg</strong></p>
			<small>
			<ul>
				<li>Are you sure you have the correct username and password?</li>
				<li>Are you sure that you have typed the correct hostname?</li>
				<li>Are you sure that the database server is running?</li>
			</ul>
			</small>
			<p><small>If you're unsure what these terms mean you should probably contact your host. If you still need help, please visit the <a href='http://support.tracking202.com/how-to-set-up-and-use-prosper202-pro/installing-prosper202?utm_source=db-install-error'>Prosper202 Support Site</a>.</small> </p>
			<p><a href='setup-config.php?step=1' class='btn btn-primary w-100'>Go back and enter your database credentials again</a></p>
		");
		}

		// On shared hosting the account often may not create a database (it must
		// be made in the control panel first), so say that.
		if ($database_problem !== null) {
			$dbname_html = htmlspecialchars($dbname, ENT_QUOTES, 'UTF-8');
			$dbhost_html = htmlspecialchars($dbhost, ENT_QUOTES, 'UTF-8');
			$dbuser_html = htmlspecialchars($dbuser, ENT_QUOTES, 'UTF-8');
			$create_error_html = htmlspecialchars($database_problem->getMessage(), ENT_QUOTES, 'UTF-8');
			_die("<h6>Could not create the database</h6>
			<p><small>We connected to <code>$dbhost_html</code> as <code>$dbuser_html</code>, but the database <code>$dbname_html</code> does not exist and we couldn't create it. On shared hosting you usually have to create the database yourself first (for example cPanel &rarr; <em>MySQL Databases</em>), then come back and re-run this step.</small></p>
			<p class='text-danger'><strong>MySQL Error: $create_error_html</strong></p>
			<p><a href='setup-config.php?step=1' class='btn btn-primary w-100'>Go back and check your database details</a></p>
		");
		}

		if ($config_source === false) { // never replaces one that appeared meanwhile
			try {
				$config_file = new \Prosper202\Install\ConfigFile(dirname(__DIR__));
				$config_file->create($target, \Prosper202\Install\WebUser::none());
				$written = true;
			} catch (\Prosper202\Install\InstallProblem $e) {
				error_log('Prosper202 install: ' . $e->getMessage());
				$written = false;
			}
		} else {
			$written = p202_setup_config_replace($config_path, p202_setup_config_render($configFile, $target->toConfig()));
		}
		if (!$written) {
			_die("<p>Could not write <code>202-config.php</code>. Please check the directory permissions, or create the file manually from <code>202-config-sample.php</code>.</p>");
		}
		\Prosper202\Install\InstallOwner::grant(dirname(__DIR__));
		$setup_code->discard();

			_die("<h6>Database connected</h6><p><small>All right sparky! You've made it through this part of the installation. Prosper202 can now communicate with your database.</small></p><p><a class='btn btn-primary w-100' href=\"requirements.php\">Continue the install</a></p>");
	}
