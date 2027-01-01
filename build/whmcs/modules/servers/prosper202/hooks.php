<?php

/**
 * Follows the installs that are on their way, after each run of the WHMCS cron job: asks for one once its cPanel
 * account is there, has WHMCS mark the add-on active once Prosper202 runs, and stops one whose add-on or service is
 * stopped in WHMCS. Before that it replaces the partner credential when it nears its end.
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use Prosper202\Whmcs\Credentials;
use Prosper202\Whmcs\Installs;
use Prosper202\Whmcs\Lifecycle;
use Prosper202\Whmcs\Whmcs;

require_once __DIR__ . '/prosper202.php';

function prosper202_follow(int $limit = 50, int $seconds = 60)
{
    Installs::make();
    $until = time() + $seconds;
    foreach (Installs::due($limit) as $row) {
        if (time() >= $until) {
            break;
        }
        $id = (int) $row['addon_id'];
        try {
            $now = (new Lifecycle(Whmcs::clientOf((int) $row['server_id'])))->follow($row);
            if (Lifecycle::runs($now) && $row['addon_status'] === 'Pending') {
                $answer = Whmcs::activate($id);
                Whmcs::log(
                    $answer === 'success'
                        ? "add-on $id is active, Prosper202 runs" . ($now['url'] === null ? '' : ' at ' . $now['url'])
                        : "add-on $id could not be made active: $answer"
                );
            } elseif ($now['state'] !== $row['state'] && in_array($now['state'], ['suspended', 'terminated'], true)) {
                Whmcs::log(
                    "add-on $id is "
                    . $now['state']
                    . ', since WHMCS has the add-on as '
                    . ($row['addon_status'] ?? 'deleted')
                    . ' and its service as '
                    . ($row['service_status'] ?? 'deleted')
                );
            } elseif ($now['last_error'] !== null && $now['last_error'] !== $row['last_error']) {
                Whmcs::log("add-on $id: " . Lifecycle::words($now));
            }
        } catch (\Throwable $e) {
            // Read last from now on, so that it does not stand before the others.
            Installs::save(
                $row,
                ['checked_at' => time()] + ($row['state'] === 'waiting' ? ['last_error' => $e->getMessage()] : [])
            );
            if ($e->getMessage() !== $row['last_error']) {
                Whmcs::log("add-on $id: " . $e->getMessage());
            }
        }
    }
}

/** Never throws: an install is followed whatever becomes of the credential. */
function prosper202_credentials(bool $say)
{
    try {
        Credentials::renew($say);
    } catch (\Throwable $e) {
        Whmcs::log('the Prosper202 servers could not be read: ' . $e->getMessage());
    }
}

add_hook('DailyCronJob', 1, static function () {
    prosper202_credentials(true);
});

add_hook('AfterCronJob', 1, static function () {
    prosper202_credentials(false);
    try {
        prosper202_follow();
    } catch (\Throwable $e) {
        Whmcs::log('the installs could not be followed: ' . $e->getMessage());
    }
});
