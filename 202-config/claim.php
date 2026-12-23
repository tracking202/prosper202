<?php

/**
 * Who may create the first account of an install that has its configuration
 * and no account yet (Prosper202\Install\InstallOwner). The link the terminal
 * or the container printed carries its code after the #, which a browser
 * never sends, so it is in no access log until it is posted here.
 */

declare(strict_types=1);

require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/functions-setup-config.php';

use Prosper202\Install\ConfigFile;
use Prosper202\Install\InstallOwner;
use Prosper202\Install\OwnerInvitation;
use Prosper202\Lock\FileLock;
use Prosper202\Lock\FileLockFailed;

$claim_token = p202_standalone_wizard_token();
$claim_root = dirname(__DIR__);
$claim_config = new ConfigFile($claim_root);
$claim_base = get_absolute_url();

if (!$claim_config->exists()) {
    header('Location: ' . $claim_base . '202-config/setup-config.php');
    exit;
}
$claim_values = p202_setup_config_values((string) @file_get_contents($claim_config->path));
$claim_locked = p202_setup_config_locked(
    true,
    $claim_values['dbhost'] ?? null,
    $claim_values['dbuser'] ?? null,
    $claim_values['dbpass'] ?? null,
    $claim_values['dbname'] ?? null
);
if ($claim_locked) {
    _die("<h6>Nothing to claim</h6>
        <p><small>This install already has its first account, or its database cannot be read right now.</small></p>
        <p><a class='btn btn-primary w-100' href='" . $claim_base . "202-login.php'>Sign in</a></p>");
}

$claim_error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $claim_typed = is_string($_POST['proof'] ?? null) ? trim($_POST['proof']) : '';
    if (!p202_standalone_wizard_token_ok()) {
        $claim_error = 'Your session has expired. Try again.';
    } elseif ((new OwnerInvitation($claim_root))->accepts($claim_typed, time())) {
        InstallOwner::grant($claim_root);
    } else {
        // A code cannot be guessed; a database password might be. One guess a
        // second for the whole install, whoever makes it.
        try {
            $claim_lock = FileLock::take(__DIR__ . '/temp/claim.lock');
        } catch (FileLockFailed $e) {
            $claim_lock = null;
            error_log('Prosper202 install: ' . $e->getMessage() . '; only an invitation can claim this install');
        }
        if ($claim_lock !== null && InstallOwner::knowsDatabasePassword($claim_config, $claim_typed)) {
            InstallOwner::grant($claim_root);
        } else {
            $claim_error = $claim_lock === null
                ? 'That could not be checked just now. Try again in a moment.'
                : 'That is not this install\'s current invitation or its database password.'
                    . ' An invitation works until a newer one is made or it expires.';
            sleep(1);
        }
        $claim_lock?->release();
    }
}
if (InstallOwner::holds($_SESSION ?? [], $claim_root)) {
    header('Location: ' . $claim_base . '202-config/setup.php', true, 303);
    exit;
}

info_top(['title' => 'Claim this install - Prosper202 ClickServer']);
echo p202_standalone_card(
    'Is this your install?',
    'It has no account yet, and only the person who installed it can create the first one.'
);
if ($claim_error !== '') { ?>
    <div class="alert alert-danger p202-flash" role="alert"><i class="bi bi-x-circle"></i>
        <div class="p202-flash__body"><?php echo htmlspecialchars($claim_error, ENT_QUOTES, 'UTF-8'); ?></div>
    </div>
<?php } ?>
    <form method="post" action="" id="claim-form">
        <input type="hidden" name="token" value="<?php echo htmlspecialchars($claim_token, ENT_QUOTES, 'UTF-8'); ?>">
        <div class="mb-3">
            <label for="proof" class="form-label">Invitation or database password</label>
            <input type="password" class="form-control" id="proof" name="proof" autocomplete="off" required>
            <div class="form-text">
                The invitation was printed where Prosper202 was installed: the terminal, or the container's log.
                The database password is the one in <code>202-config.php</code> on the server.
            </div>
        </div>
        <button class="btn btn-primary w-100" type="submit">Continue</button>
    </form>
    <p class="small text-secondary mt-3 mb-0">
        No invitation? Run <code>php bin/p202-install invite</code> on the server for a new one.
    </p>
    <script>
        (function () {
            var code = /^#code=([A-Za-z0-9_-]+)$/.exec(window.location.hash);
            if (!code) { return; }
            history.replaceState(null, '', window.location.pathname);
            document.getElementById('proof').value = code[1];
            <?php if ($claim_error === '') { ?>
            document.getElementById('claim-form').submit();
            <?php } ?>
        })();
    </script>
<?php
echo p202_standalone_card_end();
info_bottom();
