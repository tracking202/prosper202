<?php
/**
 * Cron Job Health Check
 * 
 * This file provides status information about cron job execution.
 * Can be used for monitoring and alerting.
 */

declare(strict_types=1);

// Require authentication for health endpoint
require_once __DIR__ . '/../202-config/connect.php';
require_once __DIR__ . '/../202-config/functions-auth.php';

// connect.php already starts the session on the non-AJAX path; guard against a duplicate start.
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

// Check if user is authenticated
if (!AUTH::logged_in()) {
    http_response_code(401);
    header('Content-Type: application/json');
    echo json_encode([
        'error' => 'Authentication required',
        'status' => 'unauthorized'
    ]);
    exit;
}

header('Content-Type: application/json');

try {
    $db = DB::getInstance()->getConnection();
    
    // Get last cron execution time
    $log_sql = "SELECT last_execution_time FROM 202_cronjob_logs WHERE id = 1";
    $log_result = $db->query($log_sql);
    // A read that failed is an error (the catch below), not "never run".
    if ($log_result === false) {
        throw new \Prosper202\Database\Exceptions\QueryException(
            'MySQL query failed: ' . p202FailedQueryMessage($db->errno, $db->error) . ' [errno ' . $db->errno . ']'
        );
    }
    
    $lastRun = null;
    $timeSinceLastRun = null;
    $status = 'unknown';
    
    $log_row = p202FetchRow($log_result, $log_sql);
    if ($log_row !== null) {
        $lastRun = (int)$log_row['last_execution_time'];
        $timeSinceLastRun = time() - $lastRun;
        
        // Status based on time since last run
        if ($timeSinceLastRun < 120) { // Less than 2 minutes
            $status = 'healthy';
        } elseif ($timeSinceLastRun < 600) { // Less than 10 minutes
            $status = 'warning';
        } else {
            $status = 'critical';
        }
    } else {
        $status = 'never_run';
    }
    
    // Get DataEngine job status
    $de_sql = "SELECT COUNT(*) as total, SUM(processed) as done FROM 202_dataengine_job";
    $de_result = $db->query($de_sql);
    if ($de_result === false) {
        throw new \Prosper202\Database\Exceptions\QueryException(
            'MySQL query failed: ' . p202FailedQueryMessage($db->errno, $db->error) . ' [errno ' . $db->errno . ']'
        );
    }
    
    $dataEngineStatus = [
        'total' => 0,
        'processed' => 0,
        'pending' => 0,
        'percentage' => 0
    ];
    
    $de_row = p202FetchRow($de_result, $de_sql);
    if ($de_row !== null) {
        $dataEngineStatus['total'] = (int)($de_row['total'] ?? 0);
        $dataEngineStatus['processed'] = (int)($de_row['done'] ?? 0);
        $dataEngineStatus['pending'] = $dataEngineStatus['total'] - $dataEngineStatus['processed'];
        
        if ($dataEngineStatus['total'] > 0) {
            $dataEngineStatus['percentage'] = round(($dataEngineStatus['processed'] / $dataEngineStatus['total']) * 100, 2);
        }
    }
    
    // Whether a run holds the cron lock now (null: that could not be read).
    // The file stays between runs, and the lock records no start.
    $isLocked = \Prosper202\Cron\CronLock::isHeld(\Prosper202\Cron\CronLock::path());
    
    // The GeoIP database's build date and age, from the file's own metadata:
    // its state and date only, since any signed-in user may read this page
    // (Account › Settings shows the path and the reader's error to admins).
    $geoip = \Prosper202\GeoIp\CityDatabase::status();

    // Visitors the click path sent on without saving the click, the database
    // being out of reach (Prosper202\Click\UnsavedClickRedirects).
    $unsavedClicks = \Prosper202\Click\UnsavedClickRedirects::read(ROOT_PATH);

    // Traffic-source postbacks queued with their conversions and left unsent: every account's
    // for a role that manages users, the signed-in account's own for any other.
    $seesEveryAccount = isset($userObj) && $userObj instanceof \User && $userObj->hasPermission('add_users');
    // The cron's own health is still answered when this reading fails: null says it is not known.
    $postbackQueue = null;
    try {
        $postbackQueue = \Prosper202\Notifications\OutboxBacklog::read(
            new \Prosper202\Database\Connection($db),
            time(),
            $seesEveryAccount ? null : (int) ($_SESSION['user_own_id'] ?? $_SESSION['user_id'] ?? 0)
        );
    } catch (\Throwable $queueError) {
        error_log('health.php: the traffic-source postback queue could not be read: ' . $queueError->getMessage());
    }

    // Build response
    $response = [
        'status' => $status,
        'lastRun' => $lastRun ? date('Y-m-d H:i:s', $lastRun) : null,
        'lastRunTimestamp' => $lastRun,
        'timeSinceLastRun' => $timeSinceLastRun,
        'timeSinceLastRunFormatted' => $timeSinceLastRun ? formatTimeDiff($timeSinceLastRun) : null,
        'isLocked' => $isLocked,
        'dataEngine' => $dataEngineStatus,
        'geoipDatabase' => $geoip->healthFields(),
        'unsavedClickRedirects' => $unsavedClicks,
        'trafficSourcePostbacks' => $postbackQueue === null ? null : [
            'stuck' => $postbackQueue['stuck'],
            'overdue' => $postbackQueue['overdue'],
            'oldestDueTimestamp' => $postbackQueue['oldest_due_at'],
        ],
        'serverTime' => date('Y-m-d H:i:s'),
        'serverTimestamp' => time()
    ];
    
    // Add recommendations
    $response['recommendations'] = [];
    
    if ($status === 'critical' || $status === 'never_run') {
        $response['recommendations'][] = 'Cron jobs have not run recently. Check AutoCron or set up server cron.';
    }
    
    if ($postbackQueue !== null && $postbackQueue['warning'] !== null) {
        $response['recommendations'][] = $postbackQueue['warning'];
    }

    if ($isLocked === null) {
        $response['recommendations'][] = 'The cron lock file (202-cronjobs/' . \Prosper202\Cron\CronLock::FILE
            . ') could not be opened or locked here, so a cron run the web server makes cannot take it either:'
            . ' 202-config/cronjob.log has what the run said.';
    }
    
    if ($dataEngineStatus['pending'] > 1000) {
        $response['recommendations'][] = 'Large DataEngine backlog. Consider running manual processing.';
    }

    $geoipWarning = $geoip->warning();
    if ($geoipWarning !== null) {
        $response['recommendations'][] = $geoipWarning;
    }

    $unsavedWarning = \Prosper202\Click\UnsavedClickRedirects::warning($unsavedClicks);
    if ($unsavedWarning !== null) {
        $response['recommendations'][] = $unsavedWarning;
    }

    // A proxy nobody listed in P202_TRUSTED_PROXIES: its address, for the
    // roles that manage the install (any signed-in user reads this page).
    if ($seesEveryAccount) {
        $proxyWarning = \Prosper202\Http\UnlistedProxySighting::warning(
            \Prosper202\Http\UnlistedProxySighting::read(ROOT_PATH)
        );
        if ($proxyWarning !== null) {
            $response['recommendations'][] = $proxyWarning;
        }
        $proxyHeaderWarning = \Prosper202\Http\ListedProxyHeaderSighting::warning(
            \Prosper202\Http\ListedProxyHeaderSighting::read(ROOT_PATH)
        );
        if ($proxyHeaderWarning !== null) {
            $response['recommendations'][] = $proxyHeaderWarning;
        }
    }

    echo json_encode($response, JSON_PRETTY_PRINT);
    
} catch (Exception $e) {
    // Log the full exception details internally
    error_log('Exception caught in health check: ' . $e->getMessage() . "\n" . $e->getTraceAsString());
    
    // Return a generic error message to the client
    http_response_code(500);
    echo json_encode([
        'status' => 'error',
        'error' => 'An internal server error occurred.',
        'serverTime' => date('Y-m-d H:i:s')
    ], JSON_PRETTY_PRINT);
}

function formatTimeDiff($seconds) {
    if ($seconds < 60) {
        return $seconds . ' seconds';
    } elseif ($seconds < 3600) {
        return round($seconds / 60) . ' minutes';
    } elseif ($seconds < 86400) {
        return round($seconds / 3600, 1) . ' hours';
    } else {
        return round($seconds / 86400, 1) . ' days';
    }
}