<?php
include_once(str_repeat("../", 1) . '202-config/connect.php');
include_once(str_repeat("../", 1) . '202-config/functions-db.php');
include_once(str_repeat("../", 1) . '202-config/functions-icons.php');
include_once(str_repeat("../", 1) . '202-config/functions-api.php');
include_once(str_repeat("../", 1) . '202-config/functions-utils.php');
include_once(str_repeat("../", 1) . '202-config/functions-empty.php');
require_once __DIR__ . '/../202-config/functions-account-ui.php';
require_once __DIR__ . '/../202-config/functions-host-survey-ui.php';
require_once __DIR__ . '/../202-config/functions-traffic-source-owners-ui.php';
require_once __DIR__ . '/../202-config/functions-restore-notice-ui.php';
require_once __DIR__ . '/../202-config/functions-backups-ui.php';

AUTH::require_user();

/*
 * Account › Settings (administration), on the v2 shell.
 *
 * The page the account menu shows only to users with access_to_settings, and
 * now the page itself asks the same question: the classic page answered
 * anyone signed in, including the click-data deletion form.
 *
 * Every form posts the session token under `token`, and every handler checks
 * it before writing and says so when it refuses. The AutoCron and MaxMind
 * switches were AJAX posts from the classic shell's scripts; they are plain
 * forms now, posting the same fields (`autocron` 1/0, `maxmind` true/false).
 *
 * Click-data retention (the automatic deletion days and the one-off deletion
 * marker) is the install's, kept on user 1's preferences because that is the
 * only row the cron job reads; any admin's save lands there, as through
 * /api/v3/system/retention. AutoCron and ISP lookup stay on the signed-in
 * user's row, which is the one the redirects read for that user's trackers.
 * The GeoIP database's refresh is the install's too, in 202_geoip_refresh
 * (Prosper202\GeoIp); its MaxMind credentials are never rendered back.
 */

if (!isset($userObj) || !$userObj->hasPermission('access_to_settings')) {
	header('location: ' . get_absolute_url() . '202-account/');
	exit;
}

$slack = false;
$mysql['user_own_id'] = $db->real_escape_string((string) $_SESSION['user_own_id']);
$user_sql = "SELECT 2u.user_name as username, maxmind_isp, user_time_register, 2up.user_auto_database_optimization_days, 2up.user_request_headers_days FROM 202_users AS 2u LEFT JOIN 202_users_pref AS 2up ON (2up.user_id = 1) WHERE 2u.user_id = '" . $mysql['user_own_id'] . "'";
$user_results = _mysqli_query($db, $user_sql);
if ($user_results === false) {
    record_mysql_error($user_sql);
}
$user_row = p202FetchRow($user_results, $user_sql) ?? [];
$username = $user_row['username'];
$user_time_register = $user_row['user_time_register'];

$slack = Slack::forAccount($db, (int) ($_SESSION['user_id'] ?? 0)) ?? false;

/** Settings this page changes, and the field errors of a refused submit. */
$fieldErrors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
	if (!AUTH::check_csrf_token()) {
		p202_account_flash('bad', P202_ACCOUNT_TOKEN_REFUSED);
		p202_account_redirect('202-account/administration.php');
	}
}

// The stored values each settings form here shows (ShownSettings): its field
// carries their version, and its save reads them again under the settings
// lock of the row it writes and goes on only when they are what the page showed.
$adminShownRows = [
    'autocron' => ['auto_cron', (int) $_SESSION['user_id']],
    'maxmind' => ['maxmind_isp', (int) $_SESSION['user_id']],
    // User 1's row, where AutoOptimizeDatabase() reads it.
    'auto_database_management' => ['user_auto_database_optimization_days', 1],
    // User 1's row, where PruneRequestFlags() reads it.
    'request_headers_days' => ['user_request_headers_days', 1],
];
// The saved egress proxy as its form shows it: the URL, and the stored
// credentials only by digest.
$egressShownValues = static fn (?\Prosper202\Http\StoredEgressProxy $saved): array => $saved === null
    ? ['url' => null]
    : ['url' => $saved->url, 'credentials' => $saved->credentialsFingerprint()];
$adminShown = static function (string $form) use ($db, $adminShownRows, $egressShownValues): array {
    if ($form === 'egress_proxy') {
        return $egressShownValues(
            (new \Prosper202\Http\EgressProxyStore(new \Prosper202\Database\Connection($db)))->read()
        );
    }
    if ($form === 'sign_in_ad') {
        return ['hide_ad' => (new \Prosper202\User\SignInPageAd(new \Prosper202\Database\Connection($db)))->hidden()];
    }
    if ($form === 'two_factor') {
        return ['required' => (new \Prosper202\User\TwoFactor\TwoFactorPolicy(new \Prosper202\Database\Connection($db)))->required()];
    }
    if ($form === 'host_survey') {
        $survey = (new \Prosper202\HostSurvey\HostSurvey(new \Prosper202\Database\Connection($db)))->read();

        return ['answer' => $survey['answer'], 'values' => $survey['values']?->toArray()];
    }
    if ($form === 'geoip') {
        $refresh = new \Prosper202\GeoIp\RefreshStore(new \Prosper202\Database\Connection($db));

        return ['credentials' => $refresh->read()->credentialsFingerprint()];
    }
    if ($form === 'backups') {
        return p202_backups_shown(new \Prosper202\Backup\BackupStore(new \Prosper202\Database\Connection($db)));
    }
    [$column, $userId] = $adminShownRows[$form];
    $conn = new \Prosper202\Database\Connection($db);
    $stmt = $conn->prepareWrite('SELECT ' . $column . ' FROM 202_users_pref WHERE user_id = ?');
    $conn->bind($stmt, 'i', [$userId]);
    $row = $conn->fetchOne($stmt);
    return [$column => $row[$column] ?? null];
};
$adminRequireShown = static function (string $form, string $anchor) use ($db, $adminShown, $adminShownRows): void {
    p202_account_require_shown(
        $db,
        $adminShownRows[$form][1] ?? 1,
        $form,
        static fn (): array => $adminShown($form),
        '202-account/administration.php#' . $anchor
    );
};

// The SQL that partitions the tables in one piece (Prosper202\Database\TablePartitions): the
// operator runs it, nothing here does.
if (($_GET['partitions'] ?? null) === 'sql') {
    $partitionSql = \Prosper202\Database\TablePartitions::sql(
        \Prosper202\Database\TablePartitions::read($db),
        time()
    );
    if ($partitionSql === null) {
        p202_account_flash('ok', 'There is nothing to partition here.');
        p202_account_redirect('202-account/administration.php');
    }
    header('Content-Type: application/sql; charset=utf-8');
    header('Content-Disposition: attachment; filename="prosper202-partitions.sql"');
    header('Cache-Control: no-store');
    echo $partitionSql;
    exit;
}

// A traffic source moved back or split from the panel:
// TrafficSourceOwnersController's repair or split, behind the routes' checks
// (functions-traffic-source-owners-ui.php).
if (isset($_POST['traffic_source_repair'])) {
    p202_ts_owners_repair_posted($db, (int) $_SESSION['user_own_id'], $_POST);
}
if (isset($_POST['traffic_source_split'])) {
    p202_ts_owners_split_posted($db, (int) $_SESSION['user_own_id'], $_POST);
}

if (isset($_POST['restore_notice_dismiss'])) {
    p202_restore_notice_dismiss_posted($db, $_POST['restore_notice_dismiss']);
}

if (isset($_POST['autocron'])) {
    $turnOn = \Prosper202\Cron\AutoCronSwitch::posted($_POST['autocron']);
    if ($turnOn === null) {
        p202_account_flash('bad', 'AutoCron is set On or Off, and the form sent neither, so nothing was changed.');
        p202_account_redirect('202-account/administration.php#autocron');
    }
    $adminRequireShown('autocron', 'autocron');
    if ($turnOn) {
        $endpoint = 'register';
        // Whether this install has its own cron job: the last run a scheduler
        // recorded (Prosper202\Cron\AutoCronSwitch). The footer's ping, which
        // this page sent as it loaded, records nothing (CronRun), so it no
        // longer reads as "your own cron job ran".
        $unchecked = 'Whether your own cron job is running could not be checked just now,'
            . ' so AutoCron was not changed. Try again in a few minutes.';
        $cron_sql = "SELECT last_execution_time FROM 202_cronjob_logs WHERE id = 1";
        $cron_result = _mysqli_query($cron_sql);
        if ($cron_result === false) {
            p202_account_flash('bad', $unchecked);
            p202_account_redirect('202-account/administration.php#autocron');
        }
        $mysql['user_id'] = $db->real_escape_string((string) $_SESSION['user_id']);
        $on_sql = "SELECT auto_cron FROM 202_users_pref WHERE user_id = '" . $mysql['user_id'] . "'";
        $on_result = _mysqli_query($on_sql);
        if ($on_result === false) {
            p202_account_flash('bad', $unchecked);
            p202_account_redirect('202-account/administration.php#autocron');
        }
        $cron_row = p202FetchRow($cron_result, $cron_sql);
        $on_row = p202FetchRow($on_result, $on_sql);
        $lastRun = $cron_row === null ? null : (int) $cron_row['last_execution_time'];
        $alreadyOn = $on_row !== null && (string) $on_row['auto_cron'] === '1';
        // The record is advice: anyone can open the cron's address, so a run
        // recorded is no proof of a cron job, and the owner may say so.
        $noOwnJob = ($_POST['autocron_no_own_job'] ?? null) === '1';
        if (!$noOwnJob && \Prosper202\Cron\AutoCronSwitch::ownCronJobRanRecently($lastRun, $alreadyOn, time())) {
            p202_account_flash('info', \Prosper202\Cron\AutoCronSwitch::RAN_RECENTLY);
            p202_account_redirect('202-account/administration.php?autocron=confirm#autocron');
        }
    } else {
        $endpoint = 'deregister';
    }

    // Registering needs this install's address, and a read of it that fails
    // throws rather than register the server's own name
    // (p202StoredTrackingDomain()): said here, the setting left as it was,
    // as Personal Settings says it for the daily email.
    // A deregister whose stored token is damaged or unreadable is not sent
    // (AutoCronKeyUnreadable, its sentence), and the setting stays as it was.
    try {
        $autoCronUrl = autoCronUrl($endpoint);
    } catch (Throwable $e) {
        error_log('AutoCron ' . $endpoint . ' failed: ' . $e->getMessage());
        p202_account_flash('bad', 'This install\'s address could not be read just now, so AutoCron was not changed. Try again in a few minutes.');
        p202_account_redirect('202-account/administration.php#autocron');
    }
    try {
        $autoCronCall = autoCronClient()->call($endpoint, $autoCronUrl, time());
    } catch (\Prosper202\Cron\AutoCronKeyUnreadable $e) {
        p202_account_flash('bad', $e->getMessage());
        p202_account_redirect('202-account/administration.php#autocron');
    }

    $refusal = \Prosper202\Cron\AutoCronAnswer::refusal($autoCronCall->answer);
    if ($refusal === null) {
        $mysql['auto_cron'] = $turnOn ? '1' : '0';
        $mysql['user_id'] = $db->real_escape_string((string) $_SESSION['user_id']);
        $sql = "UPDATE 202_users_pref SET auto_cron = '" . $mysql['auto_cron'] . "' WHERE user_id = '" . $mysql['user_id'] . "'";
        if (_mysqli_query($sql)) {
            p202_account_flash('ok', $turnOn ? 'AutoCron is on.' : 'AutoCron is off.');
        } else {
            p202_account_flash('bad', 'AutoCron answered, but the setting could not be saved here; try again.');
        }
        if ($autoCronCall->warning !== null) {
            p202_account_flash('bad', $autoCronCall->warning);
        }
    } else {
        p202_account_flash('bad', $refusal);
    }
    p202_account_redirect('202-account/administration.php#autocron');
}

if (isset($_POST['maxmind'])) {
    $ispOn = \Prosper202\Http\PostedSwitch::read($_POST['maxmind'], 'true', 'false');
    if ($ispOn === null) {
        p202_account_flash(
            'bad',
            'ISP and carrier lookup is set On or Off, and the form sent neither, so nothing was changed.'
        );
        p202_account_redirect('202-account/administration.php#maxmind');
    }
    $adminRequireShown('maxmind', 'maxmind');
    if ($ispOn) {
        // Same resolution as getisp() in connect2.php: P202_GEO_DIR (persistent
        // volume on container deployments) or the in-docroot default.
        $geo_dir = getenv('P202_GEO_DIR') ?: substr(__DIR__, 0, -12) . '/202-config/geo';
        if (file_exists($geo_dir . '/GeoIP2-ISP.mmdb') || file_exists($geo_dir . '/GeoIPISP.dat')) {
            $mysql['user_id'] = $db->real_escape_string((string) $_SESSION['user_id']);
            $sql = "UPDATE 202_users_pref SET maxmind_isp='1' WHERE user_id='" . $mysql['user_id'] . "'";
            if (_mysqli_query($sql)) {
                if ($slack)
                    $slack->push('maxmind_isp_changed', ['user' => $username, 'type' => 'Activated']);
                p202_account_flash('ok', 'ISP and carrier lookup is on. Live traffic picks it up within five minutes.');
            } else {
                p202_account_flash('bad', 'ISP and carrier lookup could not be turned on; try again.');
            }
        } else {
            p202_account_flash('bad', "The ISP database file isn't there, so lookup stays off. Upload GeoIP2-ISP.mmdb (or legacy GeoIPISP.dat) to "
                . (getenv('P202_GEO_DIR') ?: '/202-config/geo') . ', then turn it on.');
        }
    } else {
        $mysql['user_id'] = $db->real_escape_string((string) $_SESSION['user_id']);
        $sql = "UPDATE 202_users_pref SET maxmind_isp='0' WHERE user_id='" . $mysql['user_id'] . "'";
        if (_mysqli_query($sql)) {
            if ($slack)
                $slack->push('maxmind_isp_changed', ['user' => $username, 'type' => 'Deactivated']);
            p202_account_flash('ok', 'ISP and carrier lookup is off.');
        } else {
            p202_account_flash('bad', 'ISP and carrier lookup could not be turned off; try again.');
        }
    }

    p202_account_redirect('202-account/administration.php#maxmind');
}

// Whether everyone signs in with two-factor (Prosper202\User\TwoFactor\TwoFactorPolicy).
if (isset($_POST['two_factor'])) {
    $requireTwoFactor = \Prosper202\Http\PostedSwitch::read($_POST['two_factor'], 'required', 'optional');
    if ($requireTwoFactor === null) {
        p202_account_flash('bad', 'Two-factor sign-in is set Required or Optional, and the form sent neither, so nothing was changed.');
        p202_account_redirect('202-account/administration.php#two-factor');
    }
    $adminRequireShown('two_factor', 'two-factor');
    try {
        $policy = new \Prosper202\User\TwoFactor\TwoFactorPolicy(new \Prosper202\Database\Connection($db));
        if ($requireTwoFactor !== $policy->required()) {
            if ($requireTwoFactor) {
                $signedOut = $policy->require((int) $_SESSION['user_own_id'], time());
                p202_account_flash('ok', 'Everyone signs in with two-factor now. ' . match ($signedOut) {
                    0 => 'Every user already has it on.',
                    1 => '1 user without it was signed out, and sets it up at their next sign-in.',
                    default => $signedOut . ' users without it were signed out, and set it up at their next sign-in.',
                });
            } else {
                $policy->makeOptional((int) $_SESSION['user_own_id'], time());
                p202_account_flash('ok', 'Each user chooses whether to use two-factor sign-in. Whoever has it on keeps it on.');
            }
            if ($slack) {
                $slack->push('two_factor_required', ['user' => $username, 'status' => $requireTwoFactor ? 'required' : 'optional']);
            }
        } else {
            p202_account_flash('ok', 'Two-factor sign-in was already ' . ($requireTwoFactor ? 'required' : 'optional') . '.');
        }
    } catch (\Prosper202\User\TwoFactor\TwoFactorRefused $refused) {
        p202_account_flash('bad', $refused->getMessage(), ['href' => get_absolute_url() . '202-account/two-factor.php', 'text' => 'Set it up']);
    } catch (\Throwable $failed) {
        error_log('administration.php: the two-factor setting could not be saved: ' . $failed->getMessage());
        p202_account_flash('bad', 'The two-factor setting could not be saved just now; nothing changed. Try again.');
    }
    p202_account_redirect('202-account/administration.php#two-factor');
}

// The sign-in page's ad, for the whole install (Prosper202\User\SignInPageAd):
// only a licence the licence service last said is paid may hide it, so the
// save asks the same record the page reads, and refuses when it is not paid.
if (isset($_POST['sign_in_ad'])) {
    $hideSignInAd = \Prosper202\Http\PostedSwitch::read($_POST['sign_in_ad'], 'hide', 'show');
    if ($hideSignInAd === null) {
        p202_account_flash('bad', 'The sign-in page ad is set Shown or Hidden, and the form sent neither, so nothing was changed.');
        p202_account_redirect('202-account/administration.php#sign-in-ad');
    }
    $adminRequireShown('sign_in_ad', 'sign-in-ad');
    if ($hideSignInAd && \Prosper202\License\PaidLicence::ofThisInstall($db) !== true) {
        p202_account_flash('bad', 'Hiding the sign-in page ad needs a paid licence on this install, and this install\'s'
            . ' licence is not known to be paid, so the ad stays.');
        p202_account_redirect('202-account/administration.php#sign-in-ad');
    }
    try {
        (new \Prosper202\User\SignInPageAd(new \Prosper202\Database\Connection($db)))
            ->save($hideSignInAd, (int) ($_SESSION['user_id'] ?? 0), time());
        p202_account_flash('ok', $hideSignInAd ? 'The sign-in page no longer shows its ad.' : 'The sign-in page shows its ad.');
    } catch (\Throwable $failed) {
        error_log('administration.php: the sign-in page ad setting could not be saved: ' . $failed->getMessage());
        p202_account_flash('bad', 'The sign-in page ad setting could not be saved just now; nothing changed. Try again.');
    }
    p202_account_redirect('202-account/administration.php#sign-in-ad');
}

// The hosting survey's answer, for the whole install (Prosper202\HostSurvey\HostSurvey).
if (isset($_POST['host_survey_save'])) {
    $adminRequireShown('host_survey', 'host-survey');
    try {
        $surveyAnswer = p202_host_survey_posted($_POST, (new \Prosper202\HostSurvey\HostProbe())->values((string) $db->server_info), $surveyValues);
    } catch (\Prosper202\HostSurvey\ValueRefused $refused) {
        p202_account_flash('bad', 'The hosting details could not be read, so nothing was changed: ' . $refused->getMessage() . '.');
        p202_account_redirect('202-account/administration.php#host-survey');
    }
    if ($surveyAnswer === null) {
        p202_account_flash('bad', 'Choose Yes or No; nothing was changed.');
        p202_account_redirect('202-account/administration.php#host-survey');
    }
    try {
        $survey = new \Prosper202\HostSurvey\HostSurvey(new \Prosper202\Database\Connection($db));
        if ($surveyValues !== null) {
            $survey->agree($surveyValues, (int) ($_SESSION['user_id'] ?? 0), time());
            p202_account_flash('ok', $survey->read()['sent_at'] === null
                ? 'Thank you. The daily cron job sends the values below, once.'
                : 'Saved. This install has sent its values already, and sends them only once.');
        } else {
            $survey->decline((int) ($_SESSION['user_id'] ?? 0), time());
            p202_account_flash('ok', 'Nothing about this server is sent.');
        }
    } catch (\Throwable $failed) {
        error_log('administration.php: the hosting survey answer could not be saved: ' . $failed->getMessage());
        p202_account_flash('bad', 'Your answer could not be saved just now; nothing changed. Try again.');
    }
    p202_account_redirect('202-account/administration.php#host-survey');
}

// The GeoIP database's refresh (Prosper202\GeoIp): the install's MaxMind
// account ID and licence key, which are stored and never shown again (an
// empty box keeps the stored one), their removal, and a refresh now.
if (isset($_POST['geoip_action'])) {
    $geoipStore = new \Prosper202\GeoIp\RefreshStore(new \Prosper202\Database\Connection($db));
    $geoipAction = (string) $_POST['geoip_action'];
    try {
        if ($geoipAction === 'save') {
            $adminRequireShown('geoip', 'geoip');
            $account = trim((string) ($_POST['geoip_account_id'] ?? ''));
            $key = trim((string) ($_POST['geoip_license_key'] ?? ''));
            $stored = $geoipStore->read();
            $accountError = $account === ''
                ? ($stored->accountIdStored() ? null : 'Enter your MaxMind account ID: the download needs it.')
                : \Prosper202\GeoIp\Credentials::accountIdError($account);
            $keyError = $key === ''
                ? ($stored->licenseKeyStored() ? null : 'Enter your MaxMind licence key: the download needs it.')
                : \Prosper202\GeoIp\Credentials::licenseKeyError($key);
            if ($accountError !== null) {
                $fieldErrors['geoip_account_id'] = $accountError;
            }
            if ($keyError !== null) {
                $fieldErrors['geoip_license_key'] = $keyError;
            }
            if ($fieldErrors === []) {
                if ($account === '' && $key === '') {
                    p202_account_flash('info', 'Nothing was changed: the stored account ID and licence key are kept.'
                        . ' Type a new one to replace it.');
                } else {
                    $geoipStore->saveCredentials($account === '' ? null : $account, $key === '' ? null : $key);
                    p202_account_flash('ok', 'Saved. The cron job refreshes the GeoIP database within the hour, then'
                        . ' weekly; Refresh now does it at once.');
                }
                p202_account_redirect('202-account/administration.php#geoip');
            }
        } elseif ($geoipAction === 'forget') {
            $geoipStore->forgetCredentials();
            p202_account_flash('ok', 'The MaxMind account ID and licence key were removed, so the GeoIP database is'
                . ' no longer refreshed. The installed database stays.');
            p202_account_redirect('202-account/administration.php#geoip');
        } elseif ($geoipAction === 'refresh') {
            // A download of tens of megabytes: let it finish if the tab closes.
            @set_time_limit(\Prosper202\GeoIp\GeoIpRefresh::BUDGET_SECONDS + 120);
            ignore_user_abort(true);
            $refresh = (new \Prosper202\GeoIp\GeoIpRefresh($geoipStore, new \Prosper202\GeoIp\DatabaseInstaller()))
                ->run();
            $kind = match ($refresh->outcome) {
                \Prosper202\GeoIp\RefreshResult::REFRESHED => 'ok',
                \Prosper202\GeoIp\RefreshResult::CURRENT, \Prosper202\GeoIp\RefreshResult::BUSY => 'info',
                default => 'bad',
            };
            p202_account_flash($kind, $refresh->message);
            p202_account_redirect('202-account/administration.php#geoip');
        } else {
            p202_account_flash('bad', 'The GeoIP form sent an action this page does not know, so nothing was changed.');
            p202_account_redirect('202-account/administration.php#geoip');
        }
    } catch (\Throwable $e) {
        error_log('administration.php: the GeoIP refresh settings could not be read or written: ' . $e->getMessage());
        p202_account_flash('bad', 'The GeoIP refresh settings could not be read or recorded just now; the server log'
            . ' says why, and the panel below shows the database installed.');
        p202_account_redirect('202-account/administration.php#geoip');
    }
}

// The database backups (functions-backups-ui.php).
$backupErrors = [];
if (isset($_POST['backup_action'])) {
    $backupErrors = p202_backups_posted(
        $db,
        (int) ($_SESSION['user_id'] ?? 0),
        $_POST,
        static function () use ($adminRequireShown): void {
            $adminRequireShown('backups', 'backups');
        }
    );
    $fieldErrors += $backupErrors;
}

// The egress proxy (Prosper202\Http\EgressProxy): saved here for the
// install, overridden by P202_EGRESS_PROXY in 202-config.php. The URL is
// shown back; its user name and password never are (an empty box keeps the
// stored ones). Test connection sends one guarded request through the proxy
// typed in the form, or the constant's when it overrides, and saves nothing.
$egressTest = null;
if (isset($_POST['egress_action'])) {
    $egressStore = new \Prosper202\Http\EgressProxyStore(new \Prosper202\Database\Connection($db));
    $egressAction = (string) $_POST['egress_action'];
    $egressBy = (int) ($_SESSION['user_id'] ?? 0);
    try {
        if ($egressAction === 'save' || $egressAction === 'test') {
            if ($egressAction === 'save') {
                // Test connection saves nothing, so only a save is held to the version.
                $adminRequireShown('egress_proxy', 'egress-proxy');
            }
            $egressUrl = trim((string) ($_POST['egress_proxy_url'] ?? ''));
            $egressUser = (string) ($_POST['egress_proxy_username'] ?? '');
            $egressPassword = (string) ($_POST['egress_proxy_password'] ?? '');
            $egressClear = ($_POST['egress_proxy_clear_credentials'] ?? null) === '1';
            $egressStored = $egressStore->read();
            $egressProxy = null;
            if ($egressUrl === '') {
                $fieldErrors['egress_proxy_url'] = 'Enter the proxy URL, such as http://proxy.example:3128, or use'
                    . ' Remove the proxy to send directly.';
            } elseif (str_contains($egressUrl, '@')) {
                $fieldErrors['egress_proxy_url'] = 'Put the user name and password in their own boxes under Advanced,'
                    . ' not in the URL.';
            } else {
                try {
                    $egressProxy = \Prosper202\Http\EgressProxy::parse($egressUrl, 'The proxy URL');
                } catch (\UnexpectedValueException $egressFailure) {
                    $fieldErrors['egress_proxy_url'] = (string) preg_replace('/; nothing this server sends out.*$/', '.',
                        $egressFailure->getMessage());
                }
            }
            $userError = \Prosper202\Http\EgressProxyStore::credentialError($egressUser, 'user name', true);
            $passwordError = \Prosper202\Http\EgressProxyStore::credentialError($egressPassword, 'password', false);
            if ($userError !== null) {
                $fieldErrors['egress_proxy_username'] = $userError;
            }
            if ($passwordError !== null) {
                $fieldErrors['egress_proxy_password'] = $passwordError;
            }
            $typedCredentials = !$egressClear && ($egressUser !== '' || $egressPassword !== '');
            if ($typedCredentials && $egressUser === '') {
                $fieldErrors['egress_proxy_username'] = 'Enter the user name that goes with the password.';
            }
            if ($fieldErrors === [] && $egressProxy !== null) {
                // The stored credentials go only to the proxy they were saved
                // for: a new host or port without them typed again drops them,
                // so no one can have this server hand them to another proxy.
                $egressSameProxy = $egressStored !== null && $egressStored->url === $egressProxy->label();
                $egressDropped = !$typedCredentials && !$egressClear && !$egressSameProxy
                    && $egressStored !== null && $egressStored->credentialsStored();
                $credentials = match (true) {
                    $egressClear => ['', ''],
                    $typedCredentials => [$egressUser, $egressPassword],
                    $egressSameProxy => $egressStored->credentials(),
                    default => ['', ''],
                };
                if ($egressAction === 'save') {
                    $egressStore->save(
                        (string) $egressProxy->label(),
                        $typedCredentials ? $egressUser : null,
                        $typedCredentials ? $egressPassword : null,
                        $egressClear || $egressDropped,
                        $egressBy,
                        time()
                    );
                    p202_account_flash('ok', (defined(\Prosper202\Http\EgressProxy::CONSTANT)
                        ? 'Saved. P202_EGRESS_PROXY in 202-config.php still overrides it: remove that line to use this one.'
                        : 'Saved. Webhooks, postbacks, notices, syncs and calls to Tracking202 now go out through '
                            . $egressProxy->label() . '.')
                        . ($egressDropped ? ' The stored user name and password were for another proxy, so they were'
                            . ' removed; type them again if this one needs them.' : ''));
                    p202_account_redirect('202-account/administration.php#egress-proxy');
                }
                try {
                    $testing = defined(\Prosper202\Http\EgressProxy::CONSTANT)
                        ? \Prosper202\Http\EgressProxy::configured()
                        : \Prosper202\Http\EgressProxy::fromStored(
                            new \Prosper202\Http\StoredEgressProxy($egressProxy->label(), $credentials[0], $credentials[1], null)
                        );
                    $egressTest = $testing === null
                        ? ['ok' => false, 'message' => 'P202_EGRESS_PROXY in 202-config.php is empty, so no proxy is in use.']
                        : (new \Prosper202\Http\EgressProxyCheck())->run($testing);
                    if ($testing !== null && $testing->source === \Prosper202\Http\EgressProxy::FROM_CONSTANT) {
                        $egressTest['message'] = 'Tested P202_EGRESS_PROXY from 202-config.php, which overrides this form. '
                            . $egressTest['message'];
                    }
                } catch (\UnexpectedValueException $egressFailure) {
                    $egressTest = ['ok' => false, 'message' => $egressFailure->getMessage()];
                }
            }
        } elseif ($egressAction === 'forget') {
            $egressStore->forget($egressBy, time());
            p202_account_flash('ok', defined(\Prosper202\Http\EgressProxy::CONSTANT)
                ? 'The saved proxy was removed. P202_EGRESS_PROXY in 202-config.php is still in force.'
                : 'The proxy was removed: requests go out directly again.');
            p202_account_redirect('202-account/administration.php#egress-proxy');
        } else {
            p202_account_flash('bad', 'The egress proxy form sent an action this page does not know, so nothing was changed.');
            p202_account_redirect('202-account/administration.php#egress-proxy');
        }
    } catch (\Throwable $egressFailure) {
        error_log('administration.php: the egress proxy could not be read or written: ' . $egressFailure->getMessage());
        p202_account_flash('bad', 'The egress proxy setting could not be read or saved just now; the server log says'
            . ' why. Nothing was changed.');
        p202_account_redirect('202-account/administration.php#egress-proxy');
    }
}

if (isset($_POST['database_management'])) {
    // The date comes from a native date input (YYYY-MM-DD); the classic
    // datepicker posted DD-MM-YYYY, which is still read. An empty or
    // unreadable date is refused: strtotime() of the classic concatenation
    // with no date in it resolved to today, so a blank submit (the classic
    // label said "leave blank to reset") queued every click before today for
    // deletion.
    $postedDate = trim((string) $_POST['database_management']);
    // Midnight that begins the day in the account's zone (AUTH::require_user()
    // put it in force), as POST /system/retention/delete-before reads it.
    // strtotime() of the day with date('T') appended read today's
    // abbreviation as the day's offset: "IST" is Israel's to PHP, so India
    // and Ireland were cut hours off, and a day across a daylight-saving
    // change from today an hour off (CLAUDE.md #29).
    $zone = new DateTimeZone(date_default_timezone_get());
    // A day as written, never rolled over, and not after today, as
    // POST /system/retention/delete-before reads it: createFromFormat()
    // read 2026-02-31 as March 3 and 2026-13-01 as 2027-01-01, a day after
    // every click there is, which deletes all of them in every account. The
    // input's max stops a browser from picking a later day; this stops a
    // request that did not come from it.
    $eraseDate = false;
    foreach (['Y-m-d', 'd-m-Y'] as $format) {
        $parsed = DateTimeImmutable::createFromFormat('!' . $format, $postedDate, $zone);
        if ($parsed !== false && $parsed->format($format) === $postedDate) {
            $eraseDate = $parsed;
            break;
        }
    }
    $today = (new DateTimeImmutable('now', $zone))->format('Y-m-d');
    if ($postedDate === '' || $eraseDate === false) {
        $fieldErrors['database_management'] = 'Pick the date: click data from before it is deleted.';
    } elseif ($eraseDate->format('Y-m-d') > $today) {
        $fieldErrors['database_management'] = 'Pick today or an earlier day: every click recorded so far is from before a later one.';
    } else {
        $cutoff = $eraseDate->getTimestamp();
        $day = $eraseDate->format('M j, Y');
        // Every account's clicks, on purpose: this is the install's data
        // retention, set by a role with access_to_settings, and the cron
        // deletes every click whose rows are all older than the time, in
        // every account (ClickRetention, the rule the API previews by).
        try {
            $retention = new \Prosper202\Click\ClickRetention(new \Prosper202\Database\Connection($db));
            $anything = $retention->anyOlderThan($cutoff);
        } catch (\Throwable $e) {
            error_log('administration.php: the clicks before ' . $cutoff . ' could not be read: ' . $e->getMessage());
            $anything = null;
        }
        if ($anything === null) {
            $fieldErrors['database_management'] = 'The clicks could not be read just now, so nothing is scheduled '
                . 'for deletion. Try again.';
        } else {
            if ($anything) {
                // On user 1's row: the cron job reads it there only
                // (ClearOldClicks()); on another admin's row it deleted
                // nothing. The id an earlier version stored is cleared in the
                // same statement: this schedule replaces it.
                $sql = "UPDATE 202_users_pref SET user_delete_data_before = '" . (int) $cutoff . "',"
                    . " user_delete_data_clickid = NULL WHERE user_id = '1'";
                if (_mysqli_query($db, $sql)) {
                    if ($slack) {
                        $slack->push('click_data_deleted', [
                            'user' => $username,
                            'date' => $eraseDate->format('Y-m-d'),
                        ]);
                    }
                    p202_account_flash('ok', 'Click data from before ' . $day . ' is scheduled for deletion. '
                        . 'The cron job removes it in batches.');
                } else {
                    p202_account_flash('bad', 'The deletion could not be scheduled; nothing will be removed. '
                        . 'Try again.');
                }
            } else {
                p202_account_flash('info', 'There are no clicks from before ' . $day . ', so nothing is deleted.');
            }
            p202_account_redirect('202-account/administration.php#database');
        }
    }
}

if (isset($_POST['auto_database_management'])) {
	$postedDays = trim((string) $_POST['auto_database_management']);
	if ($postedDays === '') {
		$postedDays = '0';
	}
	if (!ctype_digit($postedDays) || (int) $postedDays > 36500) {
		$fieldErrors['auto_database_management'] = 'Enter a whole number of days, or 0 to keep all click data.';
	} else {
        $adminRequireShown('auto_database_management', 'database');
		$mysql['auto_database_management'] = $db->real_escape_string((string) (int) $postedDays);
		// User 1's row, where AutoOptimizeDatabase() reads it (as
		// PUT /api/v3/system/retention writes it).
		$sql = "UPDATE 202_users_pref SET user_auto_database_optimization_days = '" . $mysql['auto_database_management'] . "' WHERE user_id = '1'";
		if (!_mysqli_query($db, $sql)) {
			p202_account_flash('bad', 'The automatic deletion setting could not be saved; try again.');
		} else {
			p202_account_flash('ok', (int) $postedDays === 0
				? 'Automatic deletion is off; click data is kept.'
				: 'Click data older than ' . (int) $postedDays . ' days is deleted automatically from now on.');
			p202_account_redirect('202-account/administration.php#database');
		}
	}
}

if (isset($_POST['request_headers_days'])) {
    $postedHeaderDays = trim((string) $_POST['request_headers_days']);
    $maxHeaderDays = \Prosper202\Click\RequestFlagsRetention::MAX_DAYS;
    if (
        preg_match('/^[1-9][0-9]{0,4}$/D', $postedHeaderDays) !== 1
        || (int) $postedHeaderDays > $maxHeaderDays
    ) {
        $fieldErrors['request_headers_days'] = 'Enter a whole number of days from 1 to ' . $maxHeaderDays . '.';
    } else {
        $adminRequireShown('request_headers_days', 'database');
        // User 1's row, where PruneRequestFlags() reads it (as
        // PUT /api/v3/system/retention writes it).
        $sql = "UPDATE 202_users_pref SET user_request_headers_days = '" . (int) $postedHeaderDays . "'"
            . " WHERE user_id = '1'";
        if (!_mysqli_query($db, $sql)) {
            p202_account_flash('bad', 'The request header setting could not be saved; try again.');
        } else {
            p202_account_flash('ok', 'Request headers are kept for ' . (int) $postedHeaderDays
                . ' days from now on, or less when the click itself is deleted sooner.');
            p202_account_redirect('202-account/administration.php#database');
        }
    }
}

// The last run a scheduler recorded: a cron job's or AutoCron's, never a
// signed-in page's ping (Prosper202\Cron\CronRun).
$cron_log_query = "SELECT last_execution_time FROM 202_cronjob_logs WHERE id = 1";
$cron_log_result = _mysqli_query($db, $cron_log_query);
if ($cron_log_result === false) {
	// Not "never": a cron that ran would read the same.
	record_mysql_error($db, $cron_log_query);
}
$cron_log_row = p202FetchRow($cron_log_result, $cron_log_query);
$last_cron_ran = $cron_log_row !== null;
$last_cron_job_execution_time = $cron_log_row === null
    ? 'never'
    : CronJobLastExecution('@' . $cron_log_row['last_execution_time']);

$de_query = "SELECT count(*) as total, sum(processed) as done FROM 202_dataengine_job";
$de_result = _mysqli_query($db, $de_query);
if ($de_result === false) {
	// Not "0 of 0": the report rebuild's progress is unknown, not done.
	record_mysql_error($db, $de_query);
}
$de_row = p202FetchRow($de_result, $de_query);

if ($de_row && $de_row['total'] != 0) {
	$de_total = $de_row['total'];
	$de_done = $de_row['done'];
	$de_ratio = @round(($de_done / $de_total) * 100, 2);
} else {
	$de_total = '0';
	$de_done = '0';
	$de_ratio = '0';
}

$de_minutes = @round($de_total - $de_done, 0);

$d = floor($de_minutes / 1440);
$h = floor(($de_minutes - $d * 1440) / 60);
$m = $de_minutes - ($d * 1440) - ($h * 60);

$clicks = \Prosper202\Click\ClicksRecorded::total(new \Prosper202\Database\Connection($db));

$mysql['user_id'] = $db->real_escape_string((string) $_SESSION['user_id']);
$pref_sql = "SELECT * FROM 202_users_pref WHERE user_id='" . $mysql['user_id'] . "'";
$pref_result = _mysqli_query($pref_sql);
if ($pref_result === false) {
    // Read as no row, the page would say AutoCron and MaxMind are off.
    record_mysql_error($pref_sql);
}
$pref_row = p202FetchRow($pref_result, $pref_sql) ?? [];

/** What a deletion by date keeps, said under the form (ClickRetention's rule). */
const P202_ADMIN_RECLICK_KEPT = 'A click visited again on or after the day is kept whole.';

/**
 * The scheduled one-off deletion, on user 1's row, which the cron job reads:
 * ['day' => Y-m-d for the date input, 'text' => what the form says], or null
 * when none is scheduled. A time is shown as its day in the viewer's zone,
 * with the hour when it is not that day's midnight (another admin scheduled
 * it in another zone); an id an earlier version stored, as the day of the
 * click it names. A row that cannot be read says so rather than reading as
 * "nothing is scheduled".
 *
 * @return array{day: string, text: string}|null
 */
function p202_admin_scheduled_deletion(): ?array
{
    global $db;

    $result = _mysqli_query(
        $db,
        "SELECT user_delete_data_before, user_delete_data_clickid FROM 202_users_pref WHERE user_id = '1'"
    );
    $row = $result instanceof mysqli_result ? $result->fetch_assoc() : false;
    try {
        if ($row === false) {
            throw new \RuntimeException('the row could not be read: ' . $db->error);
        }
        ['before' => $cutoff, 'marker' => $marker] = \Prosper202\Click\ClickRetention::scheduled($row ?? []);
    } catch (\Throwable $e) {
        error_log('administration.php: the scheduled deletion could not be read: ' . $e->getMessage());
        return ['day' => '', 'text' => 'The scheduled deletion could not be read just now; the server log says why.'];
    }
    if ($cutoff !== null) {
        $at = (new DateTimeImmutable('@' . $cutoff))->setTimezone(new DateTimeZone(date_default_timezone_get()));
        $label = $at->format('H:i:s') === '00:00:00' ? $at->format('M j, Y') : $at->format('M j, Y H:i T');
        return [
            'day' => $at->format('Y-m-d'),
            'text' => 'Currently set: clicks from before ' . $label . ' are deleted. ' . P202_ADMIN_RECLICK_KEPT,
        ];
    }
    if ($marker !== null) {
        $result = _mysqli_query(
            $db,
            'SELECT click_time FROM `202_clicks` WHERE click_id <= ' . (int) $marker . ' ORDER BY click_id DESC LIMIT 1'
        );
        $click = $result instanceof mysqli_result ? $result->fetch_assoc() : null;
        if (!is_array($click)) {
            return ['day' => '', 'text' => 'Currently set: clicks below click ' . (int) $marker . ' are deleted.'];
        }
        return [
            'day' => date('Y-m-d', (int) $click['click_time']),
            'text' => 'Currently set: clicks from before ' . date('M j, Y', (int) $click['click_time'])
                . ' are deleted (by click id, as an earlier version scheduled it).',
        ];
    }

    return null;
}

function database_size()
{
	global $db;
	define('GIG', 1000000000);
	$MB = 1024 * 1024;
	$GB = 1024 * 1024 * 1024;
	$decimals = 2;

	$sql = _mysqli_query($db, "SHOW TABLE STATUS");
	if (!$sql) {
		return 'unknown';
	}

	$size = 0;
	while ($row = $sql->fetch_array(MYSQLI_ASSOC)) {
		$size += $row["Data_length"] + $row["Index_length"];
	}

	if ($size > GIG) {
		$mbytes = number_format($size / ($GB), $decimals) . " GB";
	} else {
		$mbytes = number_format($size / ($MB), $decimals) . " MB";
	}

	return $mbytes;
}

function CronJobLastExecution($datetime, $full = false)
{
	$now = new DateTime;
	$ago = new DateTime($datetime);
	$diff = $now->diff($ago);
	$week = ['w' => (int) floor($diff->d / 7)];
	$diff->d -= $week['w'] * 7;
	$diff = (object) array_merge((array)$diff, $week);
	$string = [
		'y' => 'year',
		'm' => 'month',
		'w' => 'week',
		'd' => 'day',
		'h' => 'hour',
		'i' => 'minute',
		's' => 'second',
	];
	foreach ($string as $k => &$v) {
		if ($diff->$k) {
			$v = $diff->$k . ' ' . $v . ($diff->$k > 1 ? 's' : '');
		} else {
			unset($string[$k]);
		}
	}

	if (!$full) $string = array_slice($string, 0, 1);
	return $string ? implode(', ', $string) . ' ago' : 'just now';
}

$e = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$self = get_absolute_url() . '202-account/administration.php';
$scheduledDeletion = p202_admin_scheduled_deletion();
$autoDays = (string) ($_POST['auto_database_management'] ?? ($user_row['user_auto_database_optimization_days'] ?? '0'));
$headerDays = (string) ($_POST['request_headers_days']
    ?? $user_row['user_request_headers_days']
    ?? \Prosper202\Click\RequestFlagsRetention::DEFAULT_DAYS);
$autoCronOn = !empty($pref_row['auto_cron']);
// After Settings left AutoCron off for a recent run, the owner may say that
// run was not their cron job's (AutoCronSwitch::RAN_RECENTLY).
$autoCronAsksToConfirm = !$autoCronOn && ($_GET['autocron'] ?? null) === 'confirm' && $cron_log_row !== null
    && \Prosper202\Cron\AutoCronSwitch::ownCronJobRanRecently(
        (int) $cron_log_row['last_execution_time'],
        false,
        time()
    );
$maxmindOn = !empty($pref_row['maxmind_isp']);
// The sign-in page ad: what is saved, and whether the licence lets it count.
try {
    $signInAdHidden = (new \Prosper202\User\SignInPageAd(new \Prosper202\Database\Connection($db)))->hidden();
} catch (\Throwable $failed) {
    error_log('administration.php: the sign-in page ad setting could not be read: ' . $failed->getMessage());
    $signInAdHidden = null;
}
$signInAdPaid = \Prosper202\License\PaidLicence::ofThisInstall($db);
try {
    $twoFactorPolicy = new \Prosper202\User\TwoFactor\TwoFactorPolicy(new \Prosper202\Database\Connection($db));
    $twoFactorRequired = $twoFactorPolicy->required();
    $twoFactorWithout = $twoFactorPolicy->usersWithout();
} catch (\Throwable $failed) {
    error_log('administration.php: the two-factor setting could not be read: ' . $failed->getMessage());
    $twoFactorRequired = null;
    $twoFactorWithout = 0;
}
$hostSurvey = null;
try {
    $hostSurvey = (new \Prosper202\HostSurvey\HostSurvey(new \Prosper202\Database\Connection($db)))->read();
} catch (\Throwable $surveyError) {
    error_log('Settings: the hosting survey answer could not be read: ' . $surveyError->getMessage());
}
$geoDirShown = getenv('P202_GEO_DIR') ?: getTrackingDomain() . get_absolute_url() . '202-config/geo/';
$geoipNow = time();
$geoipDatabase = \Prosper202\GeoIp\CityDatabase::status(\Prosper202\GeoIp\CityDatabase::PATH, $geoipNow);
try {
    $geoipState = (new \Prosper202\GeoIp\RefreshStore(new \Prosper202\Database\Connection($db)))->read();
} catch (\Throwable $geoipFailure) {
    // Not "no account stored": that would offer to set up what may be set up.
    error_log('administration.php: the GeoIP refresh row could not be read: ' . $geoipFailure->getMessage());
    $geoipState = null;
}
$geoipPill = match ($geoipDatabase->state) {
    \Prosper202\GeoIp\DatabaseStatus::CURRENT => '<span class="p202-pill p202-pill--good">Current</span>',
    \Prosper202\GeoIp\DatabaseStatus::STALE => '<span class="p202-pill p202-pill--warn">Stale</span>',
    \Prosper202\GeoIp\DatabaseStatus::MISSING => '<span class="p202-pill p202-pill--bad">Missing</span>',
    default => '<span class="p202-pill p202-pill--bad">Unreadable</span>',
};
$geoipWhen = static fn (?int $at): string => $at === null ? 'never' : date('M j, Y g:ia', $at);
$geoipLast = $geoipWhen($geoipState?->lastAttemptAt);
$geoipLastPill = match ($geoipState?->lastOutcome) {
    \Prosper202\GeoIp\RefreshState::REFRESHED => '<span class="p202-pill p202-pill--good">Refreshed</span>',
    \Prosper202\GeoIp\RefreshState::CURRENT => '<span class="p202-pill p202-pill--good">Up to date</span>',
    \Prosper202\GeoIp\RefreshState::FAILED => '<span class="p202-pill p202-pill--bad">Failed</span>',
    default => '',
};
$geoipDue = $geoipState?->dueAt($geoipDatabase);
$geoipBuilt = match (true) {
    $geoipDatabase->builtAt !== null => gmdate('M j, Y', $geoipDatabase->builtAt) . ' · '
        . number_format((float) $geoipDatabase->ageDays) . ' days ago',
    $geoipDatabase->state === \Prosper202\GeoIp\DatabaseStatus::MISSING => 'unknown: there is no file',
    default => 'unknown: the file cannot be read',
};
$geoipOn = $geoipState !== null && $geoipState->credentials() !== null;
$geoipFormOpen = isset($fieldErrors['geoip_account_id']) || isset($fieldErrors['geoip_license_key'])
    || ($geoipState !== null && !$geoipOn);
$geoipStoredPill = '<span class="p202-pill p202-pill--good">Stored</span>';
$geoipReplace = 'stored; type a new one to replace it';
$geoipAccountStored = $geoipState?->accountIdStored() ? $geoipStoredPill : '';
$geoipKeyStored = $geoipState?->licenseKeyStored() ? $geoipStoredPill : '';
$geoipAccountHint = $geoipState?->accountIdStored() ? $geoipReplace : '123456';
$geoipKeyHint = $geoipState?->licenseKeyStored() ? $geoipReplace : 'the key MaxMind showed you';
$geoipAccountInvalid = p202_account_invalid($fieldErrors, 'geoip_account_id');
$geoipKeyInvalid = p202_account_invalid($fieldErrors, 'geoip_license_key');
$geoipForgetConfirm = 'Remove the MaxMind account ID and licence key? The installed database stays, and is no longer'
    . ' refreshed.';
// The egress proxy panel: the setting in force and the saved one, which
// differ when P202_EGRESS_PROXY overrides it. A value that does not read is
// said, never shown as "none".
$egressError = null;
try {
    $egressInForce = \Prosper202\Http\EgressProxy::configured();
} catch (\UnexpectedValueException $egressFailure) {
    $egressInForce = null;
    $egressError = $egressFailure->getMessage();
}
try {
    $egressSaved = (new \Prosper202\Http\EgressProxyStore(new \Prosper202\Database\Connection($db)))->read();
    $egressSavedRead = true;
} catch (\Throwable $egressFailure) {
    error_log('administration.php: the egress proxy row could not be read: ' . $egressFailure->getMessage());
    $egressSaved = null;
    $egressSavedRead = false;
}
$egressOverridden = defined(\Prosper202\Http\EgressProxy::CONSTANT);
$egressPill = match (true) {
    $egressError !== null => '<span class="p202-pill p202-pill--bad">Not sending</span>',
    $egressInForce !== null => '<span class="p202-pill p202-pill--good">On</span>',
    default => '<span class="p202-pill p202-pill--warn">Off</span>',
};
$egressInForceText = match (true) {
    $egressError !== null => 'unreadable: nothing is sent until it is fixed',
    $egressInForce === null => 'none: requests go out directly',
    default => $egressInForce->label() . ($egressInForce->source === \Prosper202\Http\EgressProxy::FROM_CONSTANT
        ? ' (P202_EGRESS_PROXY in 202-config.php)' : ' (saved here)'),
};
$egressFormOpen = isset($fieldErrors['egress_proxy_username']) || isset($fieldErrors['egress_proxy_password']);
$egressFormUrl = isset($_POST['egress_action']) ? trim((string) ($_POST['egress_proxy_url'] ?? '')) : ($egressSaved?->url ?? '');
$egressCredentialsStored = $egressSaved?->credentialsStored() ?? false;
$egressCredentialHint = $egressCredentialsStored ? 'stored; type a new one to replace it' : 'none';
$egressForgetConfirm = 'Remove the saved proxy? Requests then go out directly'
    . ($egressOverridden ? ', unless P202_EGRESS_PROXY in 202-config.php names one.' : '.');
$yesNo = static fn (bool $on, string $yes = 'Yes', string $no = 'No'): string => $on
	? '<span class="p202-pill p202-pill--good">' . $yes . '</span>'
	: '<span class="p202-pill p202-pill--warn">' . $no . '</span>';

$user_log_result = _mysqli_query("SELECT * FROM 202_users_log ORDER BY login_id DESC LIMIT 50");

// Traffic sources another user's accounts name: a notice to whoever GET
// /system/traffic-source-owners answers, and the panel when they open it.
$tsReview = ($_GET['traffic_sources'] ?? null) === 'review';
$tsOwners = p202_ts_owners_read($db, (int) $_SESSION['user_own_id'], $tsReview);
$tsPanel = null;
if ($tsReview && $tsOwners['controller'] !== null && $tsOwners['report'] !== null) {
    try {
        $tsPanel = p202_ts_owners_panel($tsOwners['report'], $tsOwners['controller'], $self);
    } catch (\Throwable $tsFailure) {
        error_log('Account › Settings: the traffic source owners panel could not be drawn: ' . $tsFailure->getMessage());
        $tsOwners['error'] = 'Who may move each traffic source could not be checked just now; the server log says why.'
            . ' Reload the page to try again.';
    }
}

// The notice: sources that wait for a decision, or splits of the last 30 days.
$tsReport = $tsOwners['report'];
$tsSaid = $tsReport !== null && ($tsReport['sources'] !== [] || $tsReport['splits'] !== []);
// The splits of the last 30 days, a panel in a column of its own under the open panel.
$tsSplitsColumn = ($tsPanel['splits'] ?? '') === '' ? '' : '<div class="col-12">' . $tsPanel['splits'] . '</div>';

// Clicks sent on unsaved while the database was out of reach (Prosper202\Click\UnsavedClickRedirects).
$unsavedClicks = \Prosper202\Click\UnsavedClickRedirects::read(ROOT_PATH);
// The tables a new install partitions that are in one piece here (Prosper202\Database\TablePartitions).
$tablePartitions = null;
try {
    $tablePartitions = \Prosper202\Database\TablePartitions::read($db);
} catch (\Throwable $partitionsError) {
    error_log('Settings: the table partitions could not be read: ' . $partitionsError->getMessage());
}
$unsavedClicksCounted = static fn (array $read): string => number_format((int) $read['count']) . ' since '
    . gmdate('Y-m-d', (int) $read['first_at']) . ', the last ' . gmdate('Y-m-d H:i', (int) $read['last_at']) . ' UTC';
$unsavedClicksText = match ($unsavedClicks['state']) {
    'none' => 'none counted on this web server',
    'unreadable' => 'the count cannot be read',
    'unrecordable' => '202-config/temp/ is not writable, so none can be counted'
        . ($unsavedClicks['count'] === null ? '' : ' (' . $unsavedClicksCounted($unsavedClicks) . ' before)'),
    default => $unsavedClicksCounted($unsavedClicks),
};
$unsavedClicksAside = match ($unsavedClicks['state']) {
    'none' => 'None',
    'unreadable' => 'Unknown',
    'unrecordable' => 'Not counted',
    default => 'Some',
};

// The installed version's notes, as GET /system/release-notes answers them.
try {
	$releaseNotes = (new \Api\V3\Controllers\AdministrationController($db, (int) $_SESSION['user_id']))->releaseNotes([])['data'];
} catch (\RuntimeException $notesUnread) {
	error_log('Settings: ' . $notesUnread->getMessage());
	$releaseNotes = null;
}

template_top('Administration');
?>

<div class="p202-page-header">
	<div class="p202-page-header__icon"><i class="bi bi-gear"></i></div>
	<div class="p202-page-header__text">
		<h1 class="p202-page-header__title">Settings</h1>
		<p class="p202-page-header__desc">How this install is running, how long it keeps click data, and who has tried to sign in. <a href="<?php echo $e(get_absolute_url()); ?>202-account/disclosure.php">What Prosper202 sends</a></p>
	</div>
</div>

<?php
$extra = [];
if ($fieldErrors) {
	$extra[] = ['kind' => 'bad', 'text' => 'That was not saved. The field below says why.'];
}
echo p202_account_render_flashes($extra);
if ($tsOwners['error'] !== null) {
    echo p202_flash('bad', $tsOwners['error']);
} elseif ($tsSaid) {
    echo p202_ts_owners_notice($tsOwners['report'], $self);
}
echo p202_postback_queue_notice($db, (int) ($_SESSION['user_own_id'] ?? $_SESSION['user_id'] ?? 0), get_absolute_url());
echo p202_restore_notice(p202_restore_notices($db), $self, (string) ($_SESSION['token'] ?? ''));
echo p202_backups_notice($db);
echo p202_reclick_backfill_notice($db);
echo p202_placeholder_secret_notice($db);
$unsavedWarning = \Prosper202\Click\UnsavedClickRedirects::warning($unsavedClicks);
if ($unsavedWarning !== null) {
    echo p202_flash('warn', $unsavedWarning);
}
$heldLicence = \Prosper202\License\InstallLicence::of($db)->state();
$partitionsNotice = $tablePartitions === null ? null : \Prosper202\Database\TablePartitions::notice($tablePartitions);
if ($partitionsNotice !== null) { ?>
    <div class="alert alert-info p202-flash" role="status" id="table-partitions-notice"><i class="bi bi-info-circle"></i><div class="p202-flash__body"><?php echo $e($partitionsNotice); ?> <a href="<?php echo $e($self . '?partitions=sql'); ?>">Download the SQL</a>: its first lines say what it costs and how to run it.</div></div>
<?php }
// A proxy nobody listed in P202_TRUSTED_PROXIES (Prosper202\Http\UnlistedProxySighting).
$proxyWarning = \Prosper202\Http\UnlistedProxySighting::warning(\Prosper202\Http\UnlistedProxySighting::read(ROOT_PATH));
if ($proxyWarning !== null) {
    echo p202_flash('warn', $proxyWarning);
}
?>

<div class="p202-tiles">
	<div class="p202-tile"><div class="p202-tile__label">Clicks recorded</div><div class="p202-tile__value"><?php echo $clicks === null ? '–' : $e(number_format((float) $clicks)); ?></div><div class="p202-tile__sub">to date</div></div>
	<div class="p202-tile"><div class="p202-tile__label">Database size</div><div class="p202-tile__value"><?php echo $e(database_size()); ?></div></div>
	<div class="p202-tile<?php echo $last_cron_ran ? '' : ' is-bad'; ?>"><div class="p202-tile__label">Cron job last ran</div><div class="p202-tile__value"><?php echo $e($last_cron_job_execution_time); ?></div><div class="p202-tile__sub">a cron job or AutoCron</div></div>
	<div class="p202-tile"><div class="p202-tile__label">DataEngine conversion</div><div class="p202-tile__value"><?php echo $e($de_ratio); ?>%</div><div class="p202-tile__sub"><?php echo $e($de_done . ' of ' . $de_total . ' tasks · ' . "{$d}d {$h}h {$m}m" . ' left'); ?></div></div>
</div>

<div class="row g-4 mt-0">
	<div class="col-12 col-lg-6">
		<section class="p202-panel h-100" id="system">
			<div class="p202-panel__head">
				<h2 class="p202-panel__title">System</h2>
				<span class="p202-panel__sub">versions and caches</span>
			</div>
			<div class="p202-panel__body">
				<div class="p202-strip">
					<div class="p202-strip__row"><span class="p202-strip__label">Prosper202</span><span class="p202-strip__value"><?php echo $e($version); ?></span></div>
					<?php if ($heldLicence->standing !== \Prosper202\License\Entitlement\Standing::Unavailable) { ?>
					<div class="p202-strip__row"><span class="p202-strip__label">Licence</span><span class="p202-strip__value"><?php echo $e(\Prosper202\License\Entitlement\LicenceView::of($heldLicence)['headline']); ?></span><span class="p202-strip__aside"><a class="btn btn-secondary btn-sm" href="<?php echo $e(get_absolute_url() . '202-account/licence.php'); ?>">Open</a></span></div>
					<?php } ?>
					<div class="p202-strip__row"><span class="p202-strip__label">PHP</span><span class="p202-strip__value"><?php echo $e(phpversion()); ?></span></div>
					<div class="p202-strip__row"><span class="p202-strip__label">MySQL</span><span class="p202-strip__value"><?php echo $e(getMYSQLVersion($db)); ?></span></div>
					<div class="p202-strip__row"><span class="p202-strip__label">Table partitions</span><span class="p202-strip__value"><?php echo $e(match ($tablePartitions['state'] ?? null) {
                        \Prosper202\Database\TablePartitions::PARTITIONED => 'the large tables are partitioned',
                        \Prosper202\Database\TablePartitions::UNPARTITIONED => count($tablePartitions['unpartitioned']) . ' large ' . (count($tablePartitions['unpartitioned']) === 1 ? 'table is' : 'tables are') . ' in one piece',
                        \Prosper202\Database\TablePartitions::UNSUPPORTED => 'this server cannot partition; tracking works the same',
                        default => 'could not be read just now; the server log says why',
                    }); ?></span></div>
					<div class="p202-strip__row"><span class="p202-strip__label">PHP safe mode</span><span class="p202-strip__value"><?php echo @ini_get('safe_mode') ? 'On: ask your host to turn it off' : 'Off'; ?></span><span class="p202-strip__aside"><?php echo $yesNo(!@ini_get('safe_mode'), 'Off', 'On'); ?></span></div>
					<div class="p202-strip__row"><span class="p202-strip__label">Memcache installed</span><span class="p202-strip__value">speeds up redirects</span><span class="p202-strip__aside"><?php echo $yesNo((bool) $memcacheInstalled); ?></span></div>
					<div class="p202-strip__row"><span class="p202-strip__label">Memcache running</span><span class="p202-strip__value">check 202-config.php if installed but not running</span><span class="p202-strip__aside"><?php echo $yesNo((bool) $memcacheWorking); ?></span></div>
					<div class="p202-strip__row"><span class="p202-strip__label">Clicks redirected unsaved</span><span class="p202-strip__value"><?php echo $e($unsavedClicksText); ?></span><span class="p202-strip__aside"><?php echo $yesNo($unsavedClicks['state'] === 'none', $unsavedClicksAside, $unsavedClicksAside); ?></span></div>
					<div class="p202-strip__row"><span class="p202-strip__label">Trusted proxies</span><span class="p202-strip__value"><?php echo $e(\Prosper202\Http\TrustedProxies::summary()); ?></span></div>
					<div class="p202-strip__row"><span class="p202-strip__label">Base path</span><span class="p202-strip__value"><?php echo $e(\Prosper202\Click\TrackingBaseUrl::pathSummary()); ?></span><?php if (\Prosper202\Click\TrackingBaseUrl::pathProblem() !== null) { ?><span class="p202-strip__aside"><?php echo $yesNo(false, 'Used', 'Not used'); ?></span><span class="p202-strip__note w-100 py-0"><?php echo $e(\Prosper202\Click\TrackingBaseUrl::pathProblem()); ?></span><?php } ?></div>
					<div class="p202-strip__row"><span class="p202-strip__label">BlazerCache</span><span class="p202-strip__value">redirects survive a MySQL outage; user agents parse faster</span><span class="p202-strip__aside"><?php echo $yesNo((bool) $memcacheWorking, 'Yes', 'Needs Memcache'); ?></span></div>
					<div class="p202-strip__row"><span class="p202-strip__label">Keyword preference</span><span class="p202-strip__value">pick up the <?php echo $e(strtolower((string) ($pref_row['user_keyword_searched_or_bidded'] ?? ''))); ?> keyword</span><span class="p202-strip__aside"><a class="btn btn-secondary btn-sm" href="<?php echo $e(get_absolute_url() . '202-account/account.php#profile'); ?>">Change</a></span></div>
				</div>
				<?php if ($releaseNotes === null) { ?>
					<p class="form-text mt-3 mb-0" id="release-notes">The release notes on this install could not be read. The server's error log says why.</p>
				<?php } elseif ($releaseNotes['releases'] === []) { ?>
					<p class="form-text mt-3 mb-0" id="release-notes">This install has no release notes for <?php echo $e($releaseNotes['installed_version']); ?>.</p>
				<?php } else { ?>
					<details class="p202-disclosure mt-3" id="release-notes">
						<summary>What's new in <?php echo $e($releaseNotes['installed_version']); ?> <span class="p202-disclosure__hint"><?php $noteCount = count($releaseNotes['releases'][0]['notes']); echo $e($noteCount . ($noteCount === 1 ? ' change' : ' changes')); ?></span></summary>
						<div class="p202-disclosure__body p202-disclosure__body--scroll" tabindex="0" role="region" aria-label="Release notes">
							<ul class="small mb-0">
								<?php foreach ($releaseNotes['releases'][0]['notes'] as $note) { ?>
									<li><?php echo $e($note); ?></li>
								<?php } ?>
							</ul>
						</div>
					</details>
				<?php } ?>
			</div>
		</section>
	</div>
	<div class="col-12 col-lg-6">
		<section class="p202-panel h-100" id="php-limits">
			<div class="p202-panel__head">
				<h2 class="p202-panel__title">PHP limits</h2>
				<span class="p202-panel__sub">what uploads and long reports can use</span>
			</div>
			<div class="p202-panel__body">
				<div class="p202-strip">
					<?php foreach (['post_max_size', 'upload_max_filesize', 'max_input_time', 'max_execution_time'] as $iniKey) { ?>
						<div class="p202-strip__row"><span class="p202-strip__label"><?php echo $e($iniKey); ?></span><span class="p202-strip__value"><?php echo $e((string) ini_get($iniKey)); ?></span></div>
					<?php } ?>
				</div>
			</div>
		</section>
	</div>

	<div class="col-12 col-lg-6">
		<section class="p202-panel h-100" id="database">
			<div class="p202-panel__head">
				<h2 class="p202-panel__title">Click data</h2>
				<span class="p202-panel__sub">setup data is never deleted here</span>
			</div>
			<div class="p202-panel__body">
				<form method="post" action="<?php echo $e($self . '#database'); ?>">
					<?php echo p202_account_token_field(); ?>
                    <?php
                    echo p202_account_shown_field('auto_database_management', $adminShown('auto_database_management'));
                    ?>
					<label class="form-label" for="auto_erase_clicks_date">Delete click data older than</label>
					<div class="input-group">
						<input type="number" class="form-control<?php echo p202_account_invalid($fieldErrors, 'auto_database_management'); ?>" id="auto_erase_clicks_date" name="auto_database_management" min="0" max="36500" step="1" value="<?php echo $e($autoDays); ?>">
						<span class="input-group-text">days</span>
						<button class="btn btn-primary" type="submit">Save</button>
					</div>
					<div class="form-text">0 keeps every click. The cron job deletes older clicks each night.</div>
					<?php echo p202_account_field_error($fieldErrors, 'auto_database_management'); ?>
				</form>

				<details class="p202-disclosure mt-3"<?php echo isset($fieldErrors['database_management']) || isset($fieldErrors['request_headers_days']) ? ' open' : ''; ?>>
					<summary>Advanced <span class="p202-disclosure__hint">request headers, and deleting click data before a date</span></summary>
					<div class="p202-disclosure__body">
                        <form method="post" action="<?php echo $e($self . '#database'); ?>" class="mb-3">
                            <?php echo p202_account_token_field(); ?>
                            <?php echo p202_account_shown_field(
                                'request_headers_days',
                                $adminShown('request_headers_days')
                            ); ?>
                            <label class="form-label" for="request_headers_days">Keep request headers for</label>
                            <div class="input-group">
                                <input type="number" id="request_headers_days" name="request_headers_days"
                                    class="form-control<?php
                                        echo p202_account_invalid($fieldErrors, 'request_headers_days'); ?>"
                                    min="1" max="<?php echo \Prosper202\Click\RequestFlagsRetention::MAX_DAYS; ?>"
                                    step="1" required
                                    value="<?php echo $e($headerDays); ?>">
                                <span class="input-group-text">days</span>
                                <button class="btn btn-primary" type="submit">Save</button>
                            </div>
                            <div class="form-text">What bot checks read from each click&rsquo;s request headers.
                                Older ones are deleted each hour, and a click deleted sooner takes them with it.</div>
                            <?php echo p202_account_field_error($fieldErrors, 'request_headers_days'); ?>
                        </form>
						<form method="post" action="<?php echo $e($self . '#database'); ?>" id="erase_clicks_form" data-p202-confirm="Are you sure you want to delete all your click data from before this date? Setup data (campaigns, trackers, landing pages) is kept. This cannot be undone.">
							<?php echo p202_account_token_field(); ?>
							<label class="form-label" for="erase_clicks_date">Delete click data from before</label>
							<div class="input-group">
								<input type="date" class="form-control<?php echo p202_account_invalid($fieldErrors, 'database_management'); ?>" id="erase_clicks_date" name="database_management" required max="<?php echo $e(date('Y-m-d')); ?>" value="<?php echo $e($scheduledDeletion['day'] ?? ''); ?>">
								<button class="btn btn-outline-danger" type="submit">Delete data…</button>
							</div>
							<div class="form-text"><?php echo $e($scheduledDeletion === null ? 'Nothing is scheduled for deletion. ' . P202_ADMIN_RECLICK_KEPT : $scheduledDeletion['text']); ?></div>
							<?php echo p202_account_field_error($fieldErrors, 'database_management'); ?>
						</form>
					</div>
				</details>
			</div>
		</section>
	</div>

	<div class="col-12 col-lg-6">
		<section class="p202-panel mb-4" id="autocron">
			<div class="p202-panel__head">
				<h2 class="p202-panel__title">AutoCron</h2>
				<?php echo $yesNo($autoCronOn, 'On', 'Off'); ?>
			</div>
			<div class="p202-panel__body">
				<form method="post" action="<?php echo $e($self . '#autocron'); ?>">
					<?php echo p202_account_token_field(); ?>
                    <?php echo p202_account_shown_field('autocron', $adminShown('autocron')); ?>
					<div class="d-flex gap-3 mb-2" role="radiogroup" aria-label="AutoCron">
						<div class="form-check"><input class="form-check-input" type="radio" name="autocron" id="autocron_on" value="1"<?php echo $autoCronOn ? ' checked' : ''; ?>><label class="form-check-label" for="autocron_on">On</label></div>
						<div class="form-check"><input class="form-check-input" type="radio" name="autocron" id="autocron_off" value="0"<?php echo $autoCronOn ? '' : ' checked'; ?>><label class="form-check-label" for="autocron_off">Off</label></div>
					</div>
					<div class="form-text mb-2">Prosper202's hosted service calls this install's cron every few minutes, for installs without their own cron job.</div>
					<button class="btn btn-secondary btn-sm" type="submit">Save</button>
				</form>
                <?php if ($autoCronAsksToConfirm) { ?>
                <form method="post" action="<?php echo $e($self . '#autocron'); ?>" class="mt-3"
                    id="autocron_no_own_job_form">
                    <?php echo p202_account_token_field(); ?>
                    <?php echo p202_account_shown_field('autocron', $adminShown('autocron')); ?>
                    <input type="hidden" name="autocron" value="1">
                    <input type="hidden" name="autocron_no_own_job" value="1">
                    <button class="btn btn-outline-secondary btn-sm" type="submit">
                        I have no cron job of my own: turn AutoCron on
                    </button>
                </form>
                <?php } ?>
			</div>
		</section>

		<section class="p202-panel" id="maxmind">
			<div class="p202-panel__head">
				<h2 class="p202-panel__title">ISP and carrier lookup</h2>
				<?php echo $yesNo($maxmindOn, 'On', 'Off'); ?>
			</div>
			<div class="p202-panel__body">
				<form method="post" action="<?php echo $e($self . '#maxmind'); ?>">
					<?php echo p202_account_token_field(); ?>
                    <?php echo p202_account_shown_field('maxmind', $adminShown('maxmind')); ?>
					<div class="d-flex gap-3 mb-2" role="radiogroup" aria-label="ISP and carrier lookup">
						<div class="form-check"><input class="form-check-input" type="radio" name="maxmind" id="maxmind_on" value="true"<?php echo $maxmindOn ? ' checked' : ''; ?>><label class="form-check-label" for="maxmind_on">On</label></div>
						<div class="form-check"><input class="form-check-input" type="radio" name="maxmind" id="maxmind_off" value="false"<?php echo $maxmindOn ? '' : ' checked'; ?>><label class="form-check-label" for="maxmind_off">Off</label></div>
					</div>
					<div class="form-text mb-2">Needs the <a href="http://click202.com/tracking202/redirect/dl.php?t202id=9159015&amp;t202kw=p202setup" target="_blank" rel="noopener">MaxMind ISP database</a> (GeoIP2-ISP.mmdb, or legacy GeoIPISP.dat) in <code><?php echo $e($geoDirShown); ?></code>. Live traffic picks up a change within five minutes.</div>
					<button class="btn btn-secondary btn-sm" type="submit">Save</button>
				</form>
			</div>
		</section>

		<section class="p202-panel mt-4" id="two-factor">
			<div class="p202-panel__head">
				<h2 class="p202-panel__title">Two-factor sign-in</h2>
				<?php echo $yesNo($twoFactorRequired === true, 'Required', 'Optional'); ?>
			</div>
			<div class="p202-panel__body">
				<?php if ($twoFactorRequired === null) { ?>
				<div class="form-text">The setting could not be read just now. Reload to try again.</div>
				<?php } else { ?>
				<form method="post" action="<?php echo $e($self . '#two-factor'); ?>">
					<?php echo p202_account_token_field(); ?>
					<?php echo p202_account_shown_field('two_factor', $adminShown('two_factor')); ?>
					<div class="d-flex gap-3 mb-2" role="radiogroup" aria-label="Two-factor sign-in">
						<div class="form-check"><input class="form-check-input" type="radio" name="two_factor" id="two_factor_optional" value="optional"<?php echo $twoFactorRequired ? '' : ' checked'; ?>><label class="form-check-label" for="two_factor_optional">Optional</label></div>
						<div class="form-check"><input class="form-check-input" type="radio" name="two_factor" id="two_factor_required" value="required"<?php echo $twoFactorRequired ? ' checked' : ''; ?>><label class="form-check-label" for="two_factor_required">Required for everyone</label></div>
					</div>
					<div class="form-text mb-2" id="two-factor-note"><?php echo $e(match (true) {
						$twoFactorWithout === 0 => 'Every user has it on.',
						$twoFactorRequired => ($twoFactorWithout === 1 ? '1 user has' : $twoFactorWithout . ' users have') . ' yet to set it up, and will be asked to at their next sign-in.',
						default => ($twoFactorWithout === 1 ? '1 user does' : $twoFactorWithout . ' users do') . ' not have it on. Requiring it signs them out, and they set it up when they sign in again.',
					}); ?> API keys are not asked for a code.</div>
					<button class="btn btn-secondary btn-sm" type="submit">Save</button>
				</form>
				<?php } ?>
			</div>
		</section>

		<section class="p202-panel mt-4" id="sign-in-ad">
			<div class="p202-panel__head">
				<h2 class="p202-panel__title">Sign-in page ad</h2>
				<?php echo $yesNo(!($signInAdHidden === true && $signInAdPaid === true), 'Shown', 'Hidden'); ?>
			</div>
			<div class="p202-panel__body">
				<?php if ($signInAdHidden === null) { ?>
				<div class="form-text">The setting could not be read just now, so the sign-in page shows its ad. Reload to try again.</div>
				<?php } else { ?>
				<form method="post" action="<?php echo $e($self . '#sign-in-ad'); ?>">
					<?php echo p202_account_token_field(); ?>
                    <?php echo p202_account_shown_field('sign_in_ad', $adminShown('sign_in_ad')); ?>
					<fieldset<?php echo $signInAdPaid === true ? '' : ' disabled'; ?>>
					<div class="d-flex gap-3 mb-2" role="radiogroup" aria-label="Sign-in page ad">
						<div class="form-check"><input class="form-check-input" type="radio" name="sign_in_ad" id="sign_in_ad_show" value="show"<?php echo $signInAdHidden ? '' : ' checked'; ?>><label class="form-check-label" for="sign_in_ad_show">Shown</label></div>
						<div class="form-check"><input class="form-check-input" type="radio" name="sign_in_ad" id="sign_in_ad_hide" value="hide"<?php echo $signInAdHidden ? ' checked' : ''; ?>><label class="form-check-label" for="sign_in_ad_hide">Hidden</label></div>
					</div>
					<div class="form-text mb-2" id="sign-in-ad-note"><?php echo $e(match ($signInAdPaid) {
						true => 'Hides the ad under the sign-in form for everyone who opens the sign-in page. Paid licences only.',
						false => 'Hiding the sign-in page ad needs a paid licence; this install\'s licence is free, so the ad always shows.',
						null => 'Hiding the sign-in page ad needs a paid licence, and this install\'s is not confirmed yet: sign out and in again to check it.',
					}); ?></div>
					<button class="btn btn-secondary btn-sm" type="submit">Save</button>
					</fieldset>
				</form>
				<?php } ?>
			</div>
		</section>

		<section class="p202-panel mt-4" id="host-survey">
			<div class="p202-panel__head">
				<h2 class="p202-panel__title">Hosting details</h2>
				<?php echo match (true) {
					$hostSurvey === null => '',
					$hostSurvey['sent_at'] !== null => '<span class="p202-pill p202-pill--good">Sent</span>',
					$hostSurvey['answer'] === 'yes' => '<span class="p202-pill p202-pill--good">To be sent</span>',
					default => '<span class="p202-pill">Not shared</span>',
				}; ?>
			</div>
			<div class="p202-panel__body">
				<?php if ($hostSurvey === null) { ?>
				<div class="form-text">Your answer could not be read just now. Reload to try again.</div>
				<?php } else { ?>
				<p class="form-text mt-0">Whether Tracking202 learns what this server runs, to decide which panels, databases and PHP versions to support first.</p>
				<?php if ($hostSurvey['sent_at'] !== null) { ?>
				<p class="form-text">Sent on <?php echo $e(gmdate('M j, Y', $hostSurvey['sent_at'])); ?>. An install sends its values once, so nothing more is sent whichever you choose.</p>
				<?php } elseif ($hostSurvey['tries'] >= \Prosper202\HostSurvey\HostSurvey::TRIES) { ?>
				<p class="form-text">Tracking202 could not be reached in <?php echo (int) $hostSurvey['tries']; ?> tries, so the values were not sent. Save Yes to try again.</p>
				<?php } ?>
				<form method="post" action="<?php echo $e($self . '#host-survey'); ?>">
					<?php echo p202_account_token_field(); ?>
					<?php echo p202_account_shown_field('host_survey', $adminShown('host_survey')); ?>
					<input type="hidden" name="host_survey_save" value="1">
					<?php echo p202_host_survey_fields((new \Prosper202\HostSurvey\HostProbe())->values((string) $db->server_info), $hostSurvey['answer'], $hostSurvey['values']?->toArray() ?? []); ?>
					<button class="btn btn-secondary btn-sm mt-2" type="submit">Save</button>
				</form>
				<?php } ?>
			</div>
		</section>
	</div>

    <div class="col-12">
        <section class="p202-panel" id="egress-proxy">
            <div class="p202-panel__head">
                <h2 class="p202-panel__title">Egress proxy</h2>
                <?php echo $egressPill; ?>
            </div>
            <div class="p202-panel__body">
                <p class="text-secondary">For a server that reaches the internet only through an HTTP proxy.
                    Webhooks, postbacks, Slack notices, syncs, conversion destinations, the GeoIP download and the
                    calls to Tracking202 then go out through it. This server still looks up every host itself and
                    checks the address; the proxy is asked to open a tunnel to that address, never to look up a
                    name, so it must allow CONNECT to port 443 (and 80 for http postbacks).</p>
                <div class="p202-strip mb-3">
                    <div class="p202-strip__row">
                        <?php echo $egressPill; ?>
                        <span class="p202-strip__label">In use</span>
                        <span class="p202-strip__value" id="egress-proxy-in-use"><?php echo $e($egressInForceText); ?></span>
                    </div>
                    <?php if ($egressOverridden) { ?>
                        <div class="p202-strip__note">P202_EGRESS_PROXY in 202-config.php overrides what is saved
                            here. Remove that line to use this setting.</div>
                    <?php } ?>
                </div>
                <?php if ($egressError !== null) { ?>
                    <?php echo p202_flash('bad', $egressError); ?>
                <?php } ?>
                <?php if ($egressTest !== null) { ?>
                    <div id="egress-proxy-test"><?php echo p202_flash($egressTest['ok'] ? 'ok' : 'bad', $egressTest['message']); ?></div>
                <?php } ?>
                <?php if (!$egressSavedRead) { ?>
                    <?php echo p202_flash('bad', 'The saved proxy could not be read just now; the server log says why.'
                        . ' Reload the page to try again.'); ?>
                <?php } else { ?>
                    <form method="post" action="<?php echo $e($self . '#egress-proxy'); ?>">
                        <?php echo p202_account_token_field(); ?>
                        <?php echo p202_account_shown_field('egress_proxy', $egressShownValues($egressSaved)); ?>
                        <label class="form-label" for="egress_proxy_url">Proxy URL</label>
                        <input type="text" class="form-control<?php echo p202_account_invalid($fieldErrors, 'egress_proxy_url'); ?>"
                            id="egress_proxy_url" name="egress_proxy_url" autocomplete="off" spellcheck="false"
                            placeholder="http://proxy.example:3128" value="<?php echo $e($egressFormUrl); ?>">
                        <?php echo p202_account_field_error($fieldErrors, 'egress_proxy_url'); ?>
                        <div class="form-text">http:// or https://, the host and the port.</div>
                        <details class="p202-disclosure mt-3"<?php echo $egressFormOpen ? ' open' : ''; ?>>
                            <summary>Advanced <span class="p202-disclosure__hint">a user name and password for the proxy</span></summary>
                            <div class="p202-disclosure__body">
                                <div class="row g-3">
                                    <div class="col-12 col-md-6">
                                        <label class="form-label" for="egress_proxy_username">User name
                                            <?php echo $egressCredentialsStored ? '<span class="p202-pill p202-pill--good">Stored</span>' : ''; ?></label>
                                        <input type="text" class="form-control<?php echo p202_account_invalid($fieldErrors, 'egress_proxy_username'); ?>"
                                            id="egress_proxy_username" name="egress_proxy_username" autocomplete="off"
                                            spellcheck="false" placeholder="<?php echo $e($egressCredentialHint); ?>">
                                        <?php echo p202_account_field_error($fieldErrors, 'egress_proxy_username'); ?>
                                    </div>
                                    <div class="col-12 col-md-6">
                                        <label class="form-label" for="egress_proxy_password">Password
                                            <?php echo $egressCredentialsStored ? '<span class="p202-pill p202-pill--good">Stored</span>' : ''; ?></label>
                                        <input type="password" class="form-control<?php echo p202_account_invalid($fieldErrors, 'egress_proxy_password'); ?>"
                                            id="egress_proxy_password" name="egress_proxy_password"
                                            autocomplete="new-password" spellcheck="false"
                                            placeholder="<?php echo $e($egressCredentialHint); ?>">
                                        <?php echo p202_account_field_error($fieldErrors, 'egress_proxy_password'); ?>
                                    </div>
                                </div>
                                <?php if ($egressCredentialsStored) { ?>
                                    <div class="form-check mt-2">
                                        <input class="form-check-input" type="checkbox" value="1"
                                            id="egress_proxy_clear_credentials" name="egress_proxy_clear_credentials">
                                        <label class="form-check-label" for="egress_proxy_clear_credentials">Remove the
                                            stored user name and password</label>
                                    </div>
                                <?php } ?>
                                <div class="form-text">Stored here and never shown again.</div>
                            </div>
                        </details>
                        <div class="p202-toolbar mt-3">
                            <button class="btn btn-primary btn-sm" type="submit" name="egress_action" value="save">Save</button>
                            <button class="btn btn-secondary btn-sm" type="submit" name="egress_action" value="test">Test connection</button>
                        </div>
                    </form>
                    <?php if ($egressSaved !== null) { ?>
                        <form method="post" class="mt-2" action="<?php echo $e($self . '#egress-proxy'); ?>"
                            data-p202-confirm="<?php echo $e($egressForgetConfirm); ?>">
                            <?php echo p202_account_token_field(); ?>
                            <input type="hidden" name="egress_action" value="forget">
                            <button class="btn btn-outline-danger btn-sm" type="submit">Remove the proxy</button>
                        </form>
                    <?php } ?>
                <?php } ?>
            </div>
        </section>
    </div>

    <div class="col-12">
        <?php p202_backups_panel($db, $backupErrors, $_POST, $self); ?>
    </div>

    <div class="col-12">
        <section class="p202-panel" id="geoip">
            <div class="p202-panel__head">
                <h2 class="p202-panel__title">GeoIP database</h2>
                <?php echo $geoipPill; ?>
            </div>
            <div class="p202-panel__body">
                <p class="text-secondary">The country, region and city in reports, the rotator's location rules
                    and privacy for European traffic all come from this file. MaxMind publishes a new GeoLite2 City
                    database twice a week; with your own free MaxMind account, this install downloads it weekly.
                    Without one, the file stays as it is, and visitors from address blocks handed out since it was
                    built read as unplaced or in the wrong country.</p>
                <div class="p202-strip mb-3">
                    <div class="p202-strip__row">
                        <?php echo $geoipPill; ?>
                        <span class="p202-strip__label">Built</span>
                        <span class="p202-strip__value"><?php echo $e($geoipBuilt); ?></span>
                    </div>
                    <div class="p202-strip__row">
                        <span class="p202-strip__label">File</span>
                        <span class="p202-strip__value" title="<?php echo $e($geoipDatabase->path); ?>"><?php
                            echo $e($geoipDatabase->path);
                        ?></span>
                    </div>
                    <?php if ($geoipState === null) { ?>
                        <div class="p202-strip__row">
                            <span class="p202-strip__label">Refresh</span>
                            <span class="p202-strip__value">settings unread</span>
                        </div>
                    <?php } else { ?>
                        <div class="p202-strip__row">
                            <?php echo $yesNo($geoipOn, 'On', 'Off'); ?>
                            <span class="p202-strip__label">Refresh</span>
                            <span class="p202-strip__value"><?php
                                echo $geoipOn ? 'weekly, with your MaxMind account' : 'no MaxMind account is stored';
                            ?></span>
                        </div>
                        <div class="p202-strip__row">
                            <?php echo $geoipLastPill; ?>
                            <span class="p202-strip__label">Last refresh</span>
                            <span class="p202-strip__value" id="geoip-last-refresh"><?php echo $e($geoipLast); ?></span>
                        </div>
                        <?php if ($geoipDue !== null) { ?>
                            <div class="p202-strip__row">
                                <span class="p202-strip__label">Next refresh</span>
                                <span class="p202-strip__value"><?php echo $e($geoipDue <= $geoipNow
                                    ? 'due now: the cron job\'s next hourly run'
                                    : $geoipWhen($geoipDue)); ?></span>
                            </div>
                        <?php } ?>
                    <?php } ?>
                    <?php if ($geoipDatabase->state !== \Prosper202\GeoIp\DatabaseStatus::CURRENT) { ?>
                        <div class="p202-strip__note"><?php echo $e((string) $geoipDatabase->reason); ?></div>
                    <?php } ?>
                </div>
                <?php if ($geoipState === null) { ?>
                    <?php echo p202_flash('bad', 'The refresh settings could not be read just now; the server log says'
                        . ' why. Reload the page to try again.'); ?>
                <?php } elseif ($geoipState->lastOutcome === \Prosper202\GeoIp\RefreshState::FAILED) { ?>
                    <?php echo p202_flash('bad', 'The last refresh failed: ' . (string) $geoipState->lastError); ?>
                <?php } ?>

                <?php if ($geoipState !== null) { ?>
                    <details class="p202-disclosure"<?php echo $geoipFormOpen ? ' open' : ''; ?>>
                        <summary><?php echo $geoipOn ? 'Update' : 'Set up the refresh'; ?>
                            <span class="p202-disclosure__hint">your MaxMind account ID and licence key</span></summary>
                        <div class="p202-disclosure__body">
                            <form method="post" action="<?php echo $e($self . '#geoip'); ?>">
                                <?php echo p202_account_token_field(); ?>
                                <?php echo p202_account_shown_field('geoip', $adminShown('geoip')); ?>
                                <input type="hidden" name="geoip_action" value="save">
                                <div class="row g-3">
                                    <div class="col-12 col-md-5">
                                        <label class="form-label" for="geoip_account_id">Account ID
                                            <?php echo $geoipAccountStored; ?></label>
                                        <input type="text" class="form-control<?php echo $geoipAccountInvalid; ?>"
                                            id="geoip_account_id" name="geoip_account_id" inputmode="numeric"
                                            autocomplete="off" spellcheck="false"
                                            placeholder="<?php echo $e($geoipAccountHint); ?>">
                                        <?php echo p202_account_field_error($fieldErrors, 'geoip_account_id'); ?>
                                    </div>
                                    <div class="col-12 col-md-7">
                                        <label class="form-label" for="geoip_license_key">Licence key
                                            <?php echo $geoipKeyStored; ?></label>
                                        <div class="input-group">
                                            <input type="password" class="form-control<?php echo $geoipKeyInvalid; ?>"
                                                id="geoip_license_key" name="geoip_license_key"
                                                autocomplete="new-password" spellcheck="false"
                                                placeholder="<?php echo $e($geoipKeyHint); ?>">
                                            <button class="btn btn-primary" type="submit">Save</button>
                                        </div>
                                        <?php echo p202_account_field_error($fieldErrors, 'geoip_license_key'); ?>
                                    </div>
                                </div>
                                <div class="form-text">Sign up for a free GeoLite account at
                                    <a href="https://www.maxmind.com/en/geolite2/signup" target="_blank"
                                    rel="noopener">maxmind.com</a>, then make a licence key under Manage License Keys:
                                    MaxMind shows it once. Both are stored here and never shown again.</div>
                            </form>
                        </div>
                    </details>

                    <?php if ($geoipOn) { ?>
                        <div class="p202-toolbar mt-3">
                            <form method="post" action="<?php echo $e($self . '#geoip'); ?>">
                                <?php echo p202_account_token_field(); ?>
                                <input type="hidden" name="geoip_action" value="refresh">
                                <button class="btn btn-secondary btn-sm" type="submit">Refresh now</button>
                            </form>
                            <form method="post" action="<?php echo $e($self . '#geoip'); ?>"
                                data-p202-confirm="<?php echo $e($geoipForgetConfirm); ?>">
                                <?php echo p202_account_token_field(); ?>
                                <input type="hidden" name="geoip_action" value="forget">
                                <button class="btn btn-outline-danger btn-sm" type="submit">Remove the account</button>
                            </form>
                        </div>
                    <?php } ?>
                <?php } ?>

                <div class="form-text mt-3">This product includes GeoLite2 Data created by MaxMind, available from
                    <a href="https://www.maxmind.com" target="_blank" rel="noopener">https://www.maxmind.com</a>.</div>
            </div>
        </section>
    </div>
    <?php if ($tsPanel !== null) { ?>
    <div class="col-12">
        <?php echo $tsPanel['panel']; ?>
    </div>
        <?php echo $tsSplitsColumn; ?>
    <?php } ?>

	<div class="col-12">
		<section class="p202-panel" id="logins">
			<div class="p202-panel__head">
				<h2 class="p202-panel__title">Last 50 sign-in attempts</h2>
				<span class="p202-panel__sub">newest first</span>
			</div>
			<div class="p202-panel__body">
				<?php if (!$user_log_result) { ?>
					<?php echo p202_flash('bad', 'The sign-in log could not be read just now. Reload the page to see it.'); ?>
				<?php } elseif ($user_log_result->num_rows === 0) { ?>
					<div class="p202-empty">
						<i class="bi bi-shield-check p202-empty__icon"></i>
						<strong class="p202-empty__title">No sign-in attempts yet</strong>
						<div>Every sign-in to this install, successful or not, is listed here.</div>
					</div>
				<?php } else { ?>
					<div class="p202-table-wrap">
						<table class="table p202-table" id="sign-in-attempts">
							<thead><tr><th>Time</th><th>Username</th><th>IP address</th><th>Attempt</th></tr></thead>
							<tbody>
								<?php while ($user_log_row = $user_log_result->fetch_assoc()) {
									$ip = (string) $user_log_row['ip_address']; ?>
									<tr>
										<td class="text-nowrap"><?php echo $e(date('M d, y \a\t g:ia', (int) $user_log_row['login_time'])); ?></td>
										<td><?php echo $e($user_log_row['user_name']); ?></td>
										<td><?php echo $e($ip); ?> · <a target="_blank" rel="noopener" href="https://whois.arin.net/ui/query.do?q=<?php echo rawurlencode($ip); ?>">ARIN</a> · <a target="_blank" rel="noopener" href="https://apps.db.ripe.net/search/query.html?searchtext=<?php echo rawurlencode($ip); ?>&amp;sources=RIPE_NCC">RIPE</a></td>
										<td><?php echo p202_account_sign_in_attempt_pill($user_log_row['login_success']); ?></td>
									</tr>
								<?php } ?>
							</tbody>
						</table>
					</div>
				<?php } ?>
			</div>
		</section>
	</div>
</div>

<?php
echo $tsPanel['modals'] ?? '';
template_bottom();
