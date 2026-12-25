<?php

declare(strict_types=1);
include_once(str_repeat("../", 1) . '202-config/connect.php');
require_once __DIR__ . '/../202-config/functions-account-ui.php';
require_once __DIR__ . '/../202-config/functions-two-factor-ui.php';

AUTH::require_user();

if (!$userObj->hasPermission("add_users")) {
	header('location: ' . get_absolute_url() . '202-account/');
	exit;
}

/*
 * Account › User management, on the v2 shell.
 *
 * Add, edit and remove the other users of this install and choose their role.
 * The form posts the fields it always posted (user_fname, user_lname,
 * user_email, user_name, user_password, user_password2, user_role,
 * user_active, and user_id when editing) with the session token.
 *
 * Removing a user was a GET link (?delete_user_id=) guarded only by a
 * confirm() in the browser, so any page could make a signed-in admin's
 * browser remove a user by loading an image. It is a POST now, with the
 * token, behind the same confirmation; a GET to the old address removes
 * nothing and says so.
 */

$e = static fn (mixed $v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$self = get_absolute_url() . '202-account/user-management.php';

/** Roles this form may assign, id => [name, what it can do]. Role 1 (Super user) never is. */
$roles = [
	'2' => ['Admin', 'Everything, including users and settings.'],
	'3' => ['Campaign manager', 'Sets up and changes campaigns, and sees their data.'],
	'4' => ['Campaign optimizer', 'Sees campaign data and updates costs and subids.'],
	'5' => ['Campaign viewer', 'Sees campaign data; changes nothing.'],
];
if (function_exists('random_bytes')) {
	$roles['6'] = ['Publisher', 'Sees only the traffic they send.'];
}

$error = [];
$mysql = [];
$form = [];
$editing = false;
$canManageAdmins = $userObj->hasPermission("add_edit_delete_admin");

$slack = false;
$mysql['user_own_id'] = $db->real_escape_string((string)$_SESSION['user_own_id']);
$user_sql = "SELECT 2u.user_name as username FROM 202_users AS 2u WHERE 2u.user_id = '" . $mysql['user_own_id'] . "'";
$user_results = _mysqli_query($db, $user_sql);
if ($user_results === false) {
    record_mysql_error($user_sql);
}
$user_row = p202FetchRow($user_results, $user_sql) ?? [];
$username = $user_row['username'];

$slack = Slack::forAccount($db, (int) ($_SESSION['user_id'] ?? 0)) ?? false;

//set the timezone for the user, for entering their dates.
AUTH::set_timezone($_SESSION['user_timezone']);

$editUserId = (int)($_GET['edit_user_id'] ?? 0);
if ($editUserId > 0) {
	$editing = true;
}

$roleName = static fn (string $roleId): string => $roles[$roleId][0] ?? '';

// ─── Remove ──────────────────────────────────────────────────────────

if (!empty($_GET['delete_user_id'])) {
	// The retired GET address: never a write.
	p202_account_flash('warn', 'Removing a user now asks first. Use remove beside the user in the list.');
	p202_account_redirect('202-account/user-management.php');
}

if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['delete_user_id'])) {
	if (!AUTH::check_csrf_token()) {
		p202_account_flash('bad', P202_ACCOUNT_TOKEN_REFUSED);
		p202_account_redirect('202-account/user-management.php');
	}
	if (!$canManageAdmins) {
		p202_account_flash('bad', 'You are not allowed to remove users.');
		p202_account_redirect('202-account/user-management.php');
	}

	$deleteUserId = (int)$_POST['delete_user_id'];
	// The list never offers the super user or yourself; refuse both by id
	// too, because the id is whatever the request says it is.
	if ($deleteUserId <= 1 || $deleteUserId === (int)($_SESSION['user_own_id'] ?? 0)) {
		p202_account_flash('bad', 'That user cannot be removed here.');
		p202_account_redirect('202-account/user-management.php');
	}

    try {
        $targetConn = new \Prosper202\Database\Connection($db);
        $target_stmt = $targetConn->prepareWrite('SELECT user_name, role_id FROM 202_users LEFT JOIN 202_user_role USING (user_id) WHERE user_id = ? AND user_deleted != 1 ORDER BY role_id LIMIT 1');
        $targetConn->bind($target_stmt, 'i', [$deleteUserId]);
        $target = $targetConn->fetchOne($target_stmt);
    } catch (\Prosper202\Database\Exceptions\QueryException | \mysqli_sql_exception) {
        // Read as no row, it said the user was already removed.
        p202_account_flash('bad', 'That user could not be read just now, so nothing was removed. Try again.');
        p202_account_redirect('202-account/user-management.php');
    }
	if (!$target) {
		p202_account_flash('warn', 'That user was not found, or was already removed.');
		p202_account_redirect('202-account/user-management.php');
	}

	// The soft delete and the purge of the data that must not outlive the
	// user (MTA state, the identity graph, app registrations, goals) commit
	// together, through the class DELETE /api/v3/users/{id} uses too.
	try {
		(new \Prosper202\User\UserDataPurge($db))->deleteUser($deleteUserId);
	} catch (\Throwable $exception) {
		error_log('user-management: ' . $exception->getMessage());
		p202_account_flash('bad', 'The user could not be removed, and nothing was changed; they can still sign in. The error log has the reason.');
		p202_account_redirect('202-account/user-management.php');
	}

	if ($slack) {
		$slack->push('user_management_user', ['user' => $username, 'type' => 'Removed', 'username' => $target['user_name'], 'role' => $roleName((string)$target['role_id'])]);
	}

	p202_account_flash('ok', $target['user_name'] . ' is removed and can no longer sign in.');
	p202_account_redirect('202-account/user-management.php');
}

// ─── Turn two-factor off for a user who lost their phone ─────────────

if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['two_factor_off_user_id'])) {
	$resetUserId = $editing && $_POST['two_factor_off_user_id'] === (string) $editUserId ? $editUserId : 0;
	$resetBack = '202-account/user-management.php' . ($resetUserId > 0 ? '?edit_user_id=' . $resetUserId : '');
	if (!AUTH::check_csrf_token()) {
		p202_account_flash('bad', P202_ACCOUNT_TOKEN_REFUSED);
		p202_account_redirect($resetBack);
	}
	// The super user and yourself are refused as in the forms below; your own
	// is turned off with a code, on your own page.
	if ($resetUserId <= 1 || $resetUserId === (int) ($_SESSION['user_own_id'] ?? 0)) {
		p202_account_flash('bad', 'Two-factor sign-in cannot be turned off for that user here.');
		p202_account_redirect('202-account/user-management.php');
	}
	try {
		$resetConn = new \Prosper202\Database\Connection($db);
		// Of several roles the lowest: Super user is 1 and Admin 2.
		$reset_stmt = $resetConn->prepareWrite('SELECT user_name, role_id FROM 202_users LEFT JOIN 202_user_role USING (user_id) WHERE user_id = ? AND user_deleted != 1 ORDER BY role_id LIMIT 1');
		$resetConn->bind($reset_stmt, 'i', [$resetUserId]);
		$resetUser = $resetConn->fetchOne($reset_stmt);
	} catch (\Prosper202\Database\Exceptions\QueryException | \mysqli_sql_exception) {
		p202_account_flash('bad', 'That user could not be read just now, so nothing was changed. Try again.');
		p202_account_redirect($resetBack);
	}
	if (!$resetUser || (!$canManageAdmins && in_array((string) $resetUser['role_id'], ['1', '2'], true))) {
		p202_account_flash('bad', 'You are not authorized to modify this account.');
		p202_account_redirect('202-account/user-management.php');
	}
	$resetPassword = p202_account_check_password($db, (int) $_SESSION['user_own_id'], $_POST['admin_password'] ?? null);
	if ($resetPassword !== 'ok') {
		p202_account_flash('bad', match ($resetPassword) {
			'missing' => 'Enter your own password to turn two-factor sign-in off for ' . $resetUser['user_name'] . '.',
			'unread' => 'Your password could not be checked just now, so nothing was changed. Try again.',
			default => 'That is not your password, so nothing was changed.',
		});
		p202_account_redirect($resetBack);
	}
	try {
		$wasOn = (new \Prosper202\User\TwoFactor\TwoFactorStore($resetConn))
			->turnOffFor($resetUserId, (int) $_SESSION['user_own_id'], time());
	} catch (\Throwable $failed) {
		error_log('user-management.php: two-factor of user ' . $resetUserId . ' was not turned off: ' . $failed->getMessage());
		p202_account_flash('bad', 'Two-factor sign-in could not be turned off just now; nothing changed. Try again.');
		p202_account_redirect($resetBack);
	}
	if ($slack && $wasOn) {
		$slack->push('two_factor_off_for', ['user' => $username, 'username' => $resetUser['user_name']]);
	}
	p202_account_flash('ok', $wasOn
		? 'Two-factor sign-in is off for ' . $resetUser['user_name'] . ', who is signed out everywhere and signs in with their password.'
		: $resetUser['user_name'] . ' did not have two-factor sign-in on; they are signed out everywhere.');
	p202_account_redirect($resetBack);
}

// ─── Add or edit ─────────────────────────────────────────────────────

$user_sql = "SELECT user_id,user_email,user_time_register,user_timezone,install_hash,user_hash,modal_status,vip_perks_status FROM 202_users WHERE user_id=1";
$user_result2 = _mysqli_query($user_sql);
if ($user_result2 === false) {
    record_mysql_error($user_sql);
}
$user_row2 = p202FetchRow($user_result2, $user_sql);

// The user being edited, as the form shows them: the edit form carries the
// version of this row (ShownSettings), and its save reads it again under that
// user's settings lock and goes on only when it is what the page showed.
$editedUserRow = static function (int $userId) use ($db): ?array {
    $conn = new \Prosper202\Database\Connection($db);
    $stmt = $conn->prepareWrite(
        'SELECT user_fname,user_lname,user_name,user_id,user_email,user_time_register,user_active,role_id'
        . ' FROM 202_users LEFT JOIN 202_user_role USING (user_id) WHERE user_id = ? AND user_deleted != 1 ORDER BY role_id LIMIT 1'
    );
    $conn->bind($stmt, 'i', [$userId]);
    return $conn->fetchOne($stmt);
};

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
	// validate token
	if (!AUTH::check_csrf_token()) {
		p202_account_flash('bad', P202_ACCOUNT_TOKEN_REFUSED);
		p202_account_redirect('202-account/user-management.php' . ($editing ? '?edit_user_id=' . $editUserId : ''));
	}

	$mysql['form_user_id'] = $db->real_escape_string(trim((string)($_POST['user_id'] ?? '')));
	if ($editing && (int)$mysql['form_user_id'] !== $editUserId) {
		// The form posts the id it was opened for; a mismatch with the
		// address means the two were not the same form.
		$error['user_role'] = 'This form was opened for a different user. Open the user again from the list.';
    } elseif ($editing) {
        p202_account_require_shown(
            $db,
            $editUserId,
            'edited_user',
            static fn (): array => ['user' => $editedUserRow($editUserId)],
            '202-account/user-management.php?edit_user_id=' . $editUserId
        );
	}
	$mysql['user_fname'] = $db->real_escape_string(trim((string)($_POST['user_fname'] ?? '')));
	if (empty($mysql['user_fname'])) {
		$error['user_fname'] = 'Enter a first name.';
	}

	$mysql['user_lname'] = $db->real_escape_string(trim((string)($_POST['user_lname'] ?? '')));
	if (empty($mysql['user_lname'])) {
		$error['user_lname'] = 'Enter a last name.';
	}

	$mysql['user_email'] = $db->real_escape_string(trim((string)($_POST['user_email'] ?? '')));
	if (empty($mysql['user_email'])) {
		$error['user_email'] = 'Enter an email address.';
	} elseif (!check_email_address(trim((string)$_POST['user_email']))) {
		$error['user_email'] = 'Enter a valid email address.';
	} else {
		// Another account with this email. When editing, the user's own row
		// is not "another": the classic page counted it, so saving any edit
		// without changing the email was refused as a duplicate.
		$check_user_email = "select user_name,user_id from 202_users where user_email='" . $mysql['user_email'] . "'";
		if ($editing) {
			$check_user_email .= " and user_id != '" . $db->real_escape_string((string)$editUserId) . "'";
		}
		$check_user_email_result = _mysqli_query($check_user_email);
		if ($check_user_email_result === false) {
			$error['user_email'] = 'The email could not be checked just now; try again.';
		} elseif ($check_user_email_result->num_rows != 0) {
			$error['user_email'] = 'The email you entered already exists.';
		}
	}

	$mysql['user_name'] = $db->real_escape_string(trim((string)($_POST['user_name'] ?? '')));
	if (empty($mysql['user_name'])) {
		$error['user_name'] = 'Enter a username.';
	}

	if (!empty($mysql['user_name'])) {
		// A username belongs to one account. The classic page skipped this
		// check when editing, so a rename could take another user's name.
		$check_user = "select user_name,user_id from 202_users where user_name='" . $mysql['user_name'] . "'";
		if ($editing) {
			$check_user .= " and user_id != '" . $db->real_escape_string((string)$editUserId) . "'";
		}
		$check_user_result = _mysqli_query($check_user);
		if ($check_user_result === false) {
			$error['user_name'] = 'The username could not be checked just now; try again.';
		} elseif ($check_user_result->num_rows != 0) {
			$error['user_name'] = 'The username you entered already exists.';
		}
	}

	$postedPassword = (string)($_POST['user_password'] ?? '');
	if ($editing !== true) {
		if (trim($postedPassword) === '') {
			$error['user_password'] = 'Enter a password.';
		}
	}
	// A password is set when creating, or when editing and a new one is typed.
	$settingPassword = $editing !== true || trim($postedPassword) !== '';
	if ($settingPassword && !isset($error['user_password'])) {
		$mysql['user_password'] = trim($postedPassword);
		// The same rule as Personal settings: bcrypt reads only the first 72
		// bytes, so a longer password would be accepted with any tail.
		if (strlen($mysql['user_password']) < 8 || strlen($mysql['user_password']) > 72) {
			$error['user_password'] = 'The password must be between 8 and 72 characters long.';
		}
		$mysql['user_password2'] = trim((string)($_POST['user_password2'] ?? ''));
		if ($mysql['user_password2'] === '') {
			$error['user_password2'] = 'Retype the password.';
		} elseif (strcmp($mysql['user_password'], $mysql['user_password2']) !== 0) {
			$error['user_password2'] = 'Make sure the passwords you entered match.';
		}
	}

	$mysql['user_role'] = $db->real_escape_string(trim((string)($_POST['user_role'] ?? '')));
	if (empty($mysql['user_role'])) {
		$error['user_role'] = 'Please select user role';
	}

	if (($_POST['user_active'] ?? '') !== 'on')
		$mysql['user_active'] = 0;
	else
		$mysql['user_active'] = 1;

	// Allow-list the requested role. The dropdown only offers roles 2-6; role 1
	// (Super user) must never be assignable through this form.
	if (!isset($error['user_role']) && !array_key_exists($mysql['user_role'], $roles)) {
		$error['user_role'] = 'Invalid user role.';
	}

	// Authorization gate that MUST run before the write: only users who can manage
	// admins may assign the Admin role or modify an existing Admin/Super-user account.
	// (The role_id==2 check further down only guards the GET form-render path.)
    if (!$canManageAdmins) {
        if ($mysql['user_role'] === '2') {
            $error['user_role'] = 'You are not authorized to assign the Admin role.';
        }
        if ($editing === true) {
            $target_role_sql = "SELECT role_id FROM 202_user_role WHERE user_id = '" . $mysql['form_user_id'] . "' ORDER BY role_id LIMIT 1";
            $target_role_result = _mysqli_query($target_role_sql);
            if ($target_role_result === false) {
                $error['user_role'] = 'This account\'s role could not be read just now, so nothing was changed. Try again.';
            } else {
                $target_role_row = p202FetchRow($target_role_result, $target_role_sql);
                $target_role_id = $target_role_row['role_id'] ?? null;
                if ($mysql['form_user_id'] === '1' || $target_role_id === '1' || $target_role_id === '2') {
                    $error['user_role'] = 'You are not authorized to modify this account.';
                }
            }
        }
    }
	if ($editing === true && $mysql['form_user_id'] === '1') {
		$error['user_role'] = 'You are not authorized to modify this account.';
	}

	if (!$error) {

		// Every column this form writes, with the values as typed (bound, not
		// escaped into the SQL). A password is set when creating, or when
		// editing and a new one was typed.
		$userSet = [
			'user_fname' => trim((string)($_POST['user_fname'] ?? '')),
			'user_lname' => trim((string)($_POST['user_lname'] ?? '')),
			'user_email' => trim((string)($_POST['user_email'] ?? '')),
			'user_name' => trim((string)($_POST['user_name'] ?? '')),
			'user_time_register' => (int) $user_row2['user_time_register'],
			'user_timezone' => (string) $user_row2['user_timezone'],
		];
		if (isset($mysql['user_password'])) {
			$hasher = function_exists('hash_user_pass') ? 'hash_user_pass' : 'salt_user_pass';
			$userSet['user_pass'] = (string) $hasher($mysql['user_password']);
		}
		if ($editing !== true) {
			// NOT NULL with no default, as POST /users and the installer write it.
			$userSet['user_dash_email'] = $userSet['user_email'];
			$userSet['install_hash'] = (string) $user_row2['install_hash'];
			$userSet['user_hash'] = '';
			// Integer columns that may hold NULL: copied as they are.
			$userSet['modal_status'] = $user_row2['modal_status'] === null ? null : (int) $user_row2['modal_status'];
			$userSet['vip_perks_status'] = $user_row2['vip_perks_status'] === null ? null : (int) $user_row2['vip_perks_status'];
			if (function_exists('random_bytes')) {
				$userSet['user_public_publisher_id'] = (string) createId(5);
			}
		}
		$userSet['user_active'] = (int) $mysql['user_active'];

		// The user row, its role and (for a new user) its preferences land
		// together or not at all (see the helper in functions-account-ui.php).
		$saved = false;
		$gone = false;
		$savedUserId = 0;
		try {
			// Every account starts with its default attribution model (plan
			// §6.4), written in the account's own transaction so a new user
			// never commits without one.
			$conn = new \Prosper202\Database\Connection($db);
			$savedUserId = p202_account_save_user($conn, $editing === true ? (int) $mysql['form_user_id'] : null, $userSet, (int) $mysql['user_role'],
				static fn (int $newUserId): int => \Prosper202\Attribution\DefaultModel::ensureFor($conn, $newUserId),
				(int) $_SESSION['user_id']);
			$saved = true;
		} catch (DomainException $missing) {
			$gone = true;
		} catch (Throwable $failed) {
			error_log('user-management.php: the user was not saved: ' . $failed->getMessage());
		}

		if (!$saved) {
			// Nothing was kept: the writes were one transaction.
			$error['save'] = $gone
				? 'That user is not there any more. Open the list to see who is.'
				: ($editing
					? 'The changes could not be saved, and nothing about the user changed. Try again.'
					: 'The user could not be created, and nothing was added. Try again.');
		} else {
			$role = $roleName((string)$_POST['user_role']);
			if ($slack) {
				if ($editing === true) {
					$slack->push('user_management_user', ['user' => $username, 'type' => 'Updated', 'username' => $_POST['user_name'], 'role' => $role]);
				} else {
					$slack->push('user_management_user', ['user' => $username, 'type' => 'Created', 'username' => $_POST['user_name'], 'role' => $role]);
				}
			}

			p202_account_flash('ok', $editing
				? trim((string)$_POST['user_name']) . ' is saved as ' . $role . '.'
				: trim((string)$_POST['user_name']) . ' is added as ' . $role . '. They sign in with the username and password you set.');
			p202_account_redirect('202-account/user-management.php');
		}
	}

	// Refused: keep what was typed, never a password.
	foreach (['user_fname', 'user_lname', 'user_email', 'user_name', 'user_role'] as $field) {
		$form[$field] = trim((string)($_POST[$field] ?? ''));
	}
	$form['role_id'] = $form['user_role'];
	$form['user_active'] = ($_POST['user_active'] ?? '') === 'on' ? '1' : '0';
}

$editingRow = null;
if ($editing == true) {
    try {
        $editingRow = $editedUserRow($editUserId);
    } catch (\Prosper202\Database\Exceptions\QueryException | \mysqli_sql_exception) {
        // Read as no row, it said the user was removed.
        p202_account_flash('bad', 'That user could not be read just now. Try again.');
        p202_account_redirect('202-account/user-management.php');
    }

	if (!$editingRow || $editUserId === 1) {
		p202_account_flash('warn', 'That user was not found, or was removed.');
		p202_account_redirect('202-account/user-management.php');
	}
	if ((string)$editingRow['role_id'] === '2' && !$canManageAdmins) {
		header('location: ' . $self);
		die();
	}
	if (!$form) {
		$form = array_map(static fn ($v): string => (string)$v, $editingRow);
	}
}

$users = [];
$user_sql = "SELECT user_fname,user_lname,user_name,user_id,user_email,user_active,role_id,role_name FROM 202_users LEFT JOIN 202_user_role USING (user_id) LEFT JOIN 202_roles USING (role_id) WHERE user_id!=1 and user_deleted!=1 ORDER BY user_fname, user_name";
$user_result = _mysqli_query($user_sql);
$usersReadable = $user_result !== false;
if ($usersReadable) {
	while ($row = $user_result->fetch_assoc()) {
		$users[] = $row;
	}
}

try {
	$twoFactorUsers = \Prosper202\User\TwoFactor\TwoFactorStore::usersWithIt(new \Prosper202\Database\Connection($db));
} catch (\Throwable $failed) {
	error_log('user-management.php: who has two-factor on could not be read: ' . $failed->getMessage());
	$twoFactorUsers = null;
}

$formValue = static fn (string $field): string => (string)($form[$field] ?? '');
$active = $editing ? ($formValue('user_active') === '1') : (!$form || $formValue('user_active') === '1');
$currentRole = $formValue('role_id');

template_top('User Management');
?>

<div class="p202-page-header">
	<div class="p202-page-header__icon"><i class="bi bi-people"></i></div>
	<div class="p202-page-header__text">
		<h1 class="p202-page-header__title">Users</h1>
		<p class="p202-page-header__desc">Give the people you work with their own sign-in, and choose what each of them can see and change.</p>
	</div>
</div>

<?php
$extra = [];
if (!$usersReadable) {
	$extra[] = ['kind' => 'bad', 'text' => 'The user list could not be read just now. Reload the page to see it.'];
}
if (isset($error['save'])) {
	$extra[] = ['kind' => 'bad', 'text' => $error['save']];
} elseif ($error) {
	$extra[] = ['kind' => 'bad', 'text' => ($editing ? 'The changes were not saved.' : 'The user was not added.') . ' The fields below say why.'];
}
echo p202_account_render_flashes($extra);
?>

<div class="row g-4">
	<div class="col-12 col-lg-7">
		<section class="p202-panel" id="user-form">
			<div class="p202-panel__head">
				<h2 class="p202-panel__title"><?php echo $editing ? 'Edit ' . $e($formValue('user_name')) : 'Add a user'; ?></h2>
				<span class="p202-panel__sub"><?php echo $editing ? 'leave the password alone to keep it' : 'they sign in with the username and password you set'; ?></span>
			</div>
			<div class="p202-panel__body">
				<form method="post" action="<?php echo $e($self . ($editing ? '?edit_user_id=' . $editUserId : '')); ?>">
					<?php echo p202_account_token_field(); ?>
					<?php if ($editing) { ?>
						<input type="hidden" name="user_id" value="<?php echo $e($editUserId); ?>">
                        <?php echo p202_account_shown_field('edited_user', ['user' => $editingRow]); ?>
					<?php } ?>
					<div class="row g-3">
						<div class="col-sm-6">
							<label class="form-label" for="user_fname">First name <span class="text-danger">*</span></label>
							<input type="text" class="form-control<?php echo p202_account_invalid($error, 'user_fname'); ?>" id="user_fname" name="user_fname" required autocomplete="off" value="<?php echo $e($formValue('user_fname')); ?>">
							<?php echo p202_account_field_error($error, 'user_fname'); ?>
						</div>
						<div class="col-sm-6">
							<label class="form-label" for="user_lname">Last name <span class="text-danger">*</span></label>
							<input type="text" class="form-control<?php echo p202_account_invalid($error, 'user_lname'); ?>" id="user_lname" name="user_lname" required autocomplete="off" value="<?php echo $e($formValue('user_lname')); ?>">
							<?php echo p202_account_field_error($error, 'user_lname'); ?>
						</div>
						<div class="col-sm-6">
							<label class="form-label" for="user_email">Email <span class="text-danger">*</span></label>
							<input type="email" class="form-control<?php echo p202_account_invalid($error, 'user_email'); ?>" id="user_email" name="user_email" required autocomplete="off" value="<?php echo $e($formValue('user_email')); ?>">
							<?php echo p202_account_field_error($error, 'user_email'); ?>
						</div>
						<div class="col-sm-6">
							<label class="form-label" for="user_name">Username <span class="text-danger">*</span></label>
							<input type="text" class="form-control<?php echo p202_account_invalid($error, 'user_name'); ?>" id="user_name" name="user_name" required autocomplete="off" value="<?php echo $e($formValue('user_name')); ?>">
							<?php echo p202_account_field_error($error, 'user_name'); ?>
						</div>
						<?php
						$passwordFields = '
						<div class="col-sm-6">
							<label class="form-label" for="user_password">' . ($editing ? 'New password' : 'Password <span class="text-danger">*</span>') . '</label>
							<input type="password" class="form-control' . p202_account_invalid($error, 'user_password') . '" id="user_password" name="user_password"' . ($editing ? '' : ' required') . ' minlength="8" autocomplete="new-password">
							<div class="form-text">8 to 72 characters.</div>
							' . p202_account_field_error($error, 'user_password') . '
						</div>
						<div class="col-sm-6">
							<label class="form-label" for="user_password2">Retype password' . ($editing ? '' : ' <span class="text-danger">*</span>') . '</label>
							<input type="password" class="form-control' . p202_account_invalid($error, 'user_password2') . '" id="user_password2" name="user_password2"' . ($editing ? '' : ' required') . ' minlength="8" autocomplete="new-password">
							' . p202_account_field_error($error, 'user_password2') . '
						</div>';
						if (!$editing) {
							echo $passwordFields;
						}
						?>
						<div class="col-sm-6">
							<label class="form-label" for="user_role">Role <span class="text-danger">*</span></label>
							<select class="form-select<?php echo p202_account_invalid($error, 'user_role'); ?>" id="user_role" name="user_role" required>
								<?php foreach ($roles as $roleId => [$label, $can]) {
									if ((string)$roleId === '2' && !$canManageAdmins && $currentRole !== '2') {
										continue;
									} ?>
									<option value="<?php echo $e($roleId); ?>"<?php echo ($currentRole === (string)$roleId || ($currentRole === '' && (string)$roleId === '5')) ? ' selected' : ''; ?>><?php echo $e($label . ' — ' . $can); ?></option>
								<?php } ?>
							</select>
							<div class="form-text">Campaign viewer is the default: it can look and change nothing.</div>
							<?php echo p202_account_field_error($error, 'user_role'); ?>
						</div>
						<div class="col-sm-6">
							<span class="form-label d-block">Status</span>
							<div class="form-check form-switch">
								<input class="form-check-input" type="checkbox" role="switch" id="user_active" name="user_active"<?php echo $active ? ' checked' : ''; ?>>
								<label class="form-check-label" for="user_active">Active</label>
							</div>
							<div class="form-text">Off keeps the account, signs it out at once, bars sign-in.</div>
						</div>
					</div>

					<?php if ($editing) { ?>
						<details class="p202-disclosure mt-3" data-p202-remember="account-user-password"<?php echo (isset($error['user_password']) || isset($error['user_password2'])) ? ' open' : ''; ?>>
							<summary>Advanced <span class="p202-disclosure__hint">set a new password</span></summary>
							<div class="p202-disclosure__body">
								<div class="row g-3">
									<?php echo $passwordFields; ?>
								</div>
							</div>
						</details>
					<?php } ?>

					<div class="p202-form-actions">
						<?php if ($editing) { ?>
							<a class="btn btn-secondary" href="<?php echo $e($self); ?>">Cancel</a>
							<button class="btn btn-primary" type="submit">Save changes</button>
						<?php } else { ?>
							<button class="btn btn-primary" type="submit">Add user</button>
						<?php } ?>
					</div>
				</form>
			</div>
		</section>
		<?php if ($editing && isset($twoFactorUsers[$editUserId]) && $editUserId !== (int) $_SESSION['user_own_id']) { ?>
		<section class="p202-panel mt-4" id="two-factor">
			<div class="p202-panel__head">
				<h2 class="p202-panel__title">Two-factor sign-in</h2>
				<?php echo p202_two_factor_pill(true); ?>
			</div>
			<div class="p202-panel__body">
				<details class="p202-disclosure">
					<summary>Turn it off <span class="p202-disclosure__hint">they lost their phone and their recovery codes</span></summary>
					<div class="p202-disclosure__body">
						<form method="post" action="<?php echo $e($self . '?edit_user_id=' . $editUserId); ?>" id="two-factor-off">
							<?php echo p202_account_token_field(); ?>
							<input type="hidden" name="two_factor_off_user_id" value="<?php echo $e($editUserId); ?>">
							<p>Make sure it is really them who asked: anyone with their password could then sign in. It signs them out everywhere.</p>
							<div class="mb-3">
								<label class="form-label" for="admin_password">Your own password</label>
								<input type="password" class="form-control" id="admin_password" name="admin_password" required autocomplete="current-password">
							</div>
							<div class="p202-form-actions"><button class="btn btn-outline-danger" type="submit">Turn off</button></div>
						</form>
					</div>
				</details>
			</div>
		</section>
		<?php } ?>
	</div>

	<div class="col-12 col-lg-5">
		<section class="p202-panel" id="users">
			<div class="p202-panel__head">
				<h2 class="p202-panel__title">Your users</h2>
				<span class="p202-pill"><?php echo count($users) === 1 ? '1 user' : count($users) . ' users'; ?></span>
			</div>
			<div class="p202-panel__body">
				<?php if (!$users && $usersReadable) { ?>
					<div class="p202-empty">
						<i class="bi bi-person-plus p202-empty__icon"></i>
						<strong class="p202-empty__title">No other users yet</strong>
						<div>Everyone you add signs in with their own username and sees only what their role allows.</div>
						<div class="p202-empty__action"><a class="btn btn-secondary btn-sm" href="#user_fname">Add the first user</a></div>
					</div>
				<?php } else { ?>
					<ul class="p202-list">
						<?php foreach ($users as $listed) {
							$listedName = trim((string)$listed['user_fname'] . ' ' . (string)$listed['user_lname']);
							if ($listedName === '') {
								$listedName = (string)$listed['user_name'];
							}
							$isAdmin = (string)$listed['role_id'] === '2';
							$mayChange = !$isAdmin || $canManageAdmins;
							?>
							<li class="p202-list__item<?php echo ($editing && (int)$listed['user_id'] === $editUserId) ? ' is-active' : ''; ?>" data-user-id="<?php echo $e($listed['user_id']); ?>">
								<span class="p202-list__name"><?php echo $e($listedName); ?></span>
								<span class="p202-pill<?php echo $isAdmin ? ' p202-pill--accent' : ''; ?>"><?php echo $e($listed['role_name'] ?? 'no role'); ?></span>
								<?php if ((string)$listed['user_active'] !== '1') { ?>
									<span class="p202-pill p202-pill--warn">inactive</span>
								<?php } ?>
								<?php if (isset($twoFactorUsers[(int) $listed['user_id']])) { ?>
									<span class="p202-pill p202-pill--good">two-factor</span>
								<?php } ?>
								<?php if ($mayChange) { ?>
									<span class="p202-list__actions">
										<a class="p202-list__action" href="<?php echo $e($self . '?edit_user_id=' . (int)$listed['user_id']); ?>">edit</a>
										<?php if ($canManageAdmins) { ?>
											<form method="post" action="<?php echo $e($self); ?>" class="d-inline" data-p202-confirm="<?php echo $e('Remove ' . $listedName . '? They can no longer sign in, and their attribution models and reports are deleted. Campaigns and click data are kept.'); ?>">
												<?php echo p202_account_token_field(); ?>
												<input type="hidden" name="delete_user_id" value="<?php echo $e($listed['user_id']); ?>">
												<button type="submit" class="p202-list__action p202-list__action--danger">remove</button>
											</form>
										<?php } ?>
									</span>
								<?php } ?>
								<span class="p202-list__meta"><?php echo $e($listed['user_name'] . ' · ' . $listed['user_email']); ?></span>
							</li>
						<?php } ?>
					</ul>
				<?php } ?>
			</div>
		</section>
	</div>
</div>

<?php template_bottom();
