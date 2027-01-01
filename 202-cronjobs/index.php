<?php

declare(strict_types=1);
error_reporting(E_ALL);
ini_set('display_errors', '1');
ob_start();

// Initialize variables
$logFile = __DIR__ . '/../202-config/cronjob.log';

try {
    // Bootstrap before taking the lock: a run that cannot start (the
    // database needs an upgrade, 202-config.php is missing) stops inside
    // connect.php — on the command line with the reason and exit status 1 —
    // and the lock's class comes with its autoloader.
    require_once __DIR__ . '/../202-config/connect.php';
    require_once __DIR__ . '/../202-config/class-dataengine.php';

    // The installer waits to read this, before there is an account too.
    if (PHP_SAPI === 'cli') {
        \Prosper202\Install\CronSighting::record(ROOT_PATH, getenv(\Prosper202\Install\CronSighting::VARIABLE), time());
    }

    // Before the install has made its tables there is nothing to run: a
    // scheduler that starts with the server (the Docker stack's cron
    // service) logged a missing-table error for every job, every minute.
    // A run that cannot start says so in its status (CronEntryPointsFailLoudlyTest).
    if (!is_installed()) {
        p202_cli_fail('Prosper202 is not installed yet: no cron job was run. Finish the install first.');
        http_response_code(503);
        exit("Prosper202 is not installed yet: no cron job was run.\n");
    }

    // One run at a time, for as long as it runs (Prosper202\Cron\CronLock):
    // every way in (a page's ping, a scheduler, AutoCron) comes through here.
    // A run that finds it held does nothing and records nothing.
    $cronLock = \Prosper202\Cron\CronLock::take(\Prosper202\Cron\CronLock::path());
    if ($cronLock === null) {
        error_log('Cron job already running: another run holds ' . \Prosper202\Cron\CronLock::path()
            . '; this run did nothing.');
        exit("Cron job already running\n");
    }

    // Cron does not need to hold the user's session lock while it runs.
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }

/**
 * Helper to reuse the application singleton DB connection inside cron.
 */
function getDatabaseConnection(): mysqli
{
    $database = DB::getInstance();
    if (!$database) {
        throw new Exception('Unable to initialise database singleton');
    }

    $connection = $database->getConnection();
    if (!$connection instanceof mysqli) {
        throw new Exception('Database connection unavailable');
    }

    return $connection;
}

    set_time_limit(0);
    ignore_user_abort(true);

    // Get database connection
    try {
        $db = getDatabaseConnection();
    } catch (Exception $e) {
        error_log("Cron job: " . $e->getMessage());
        throw new Exception("Database connection failed");
    }

    $startedAt = time();

    // First, and in every run: on a server that cannot work after its answer
    // these postbacks wait for this job.
    RecordWaitingPostbacks();

    if (RunSecondsCronjob() == true) {
        if (RunHourlyCronJob() == true) {
            RunDailyCronjob();
        }
        AutoOptimizeDatabase();
        ClearOldClicks();
    } else {
        AutoOptimizeDatabase();
        ClearOldClicks();
    }

    // The signed licence, renewed at its time and at most hourly while
    // failing. Not in the hourly tier: that runs on the hour everywhere, and
    // every install would ask at once.
    RenewLicence();

    // The cron job's last run, which Account › Settings, health.php, the
    // /system routes and `p202 system cron` read: a scheduler's run that held
    // the lock and got through its tiers (a tier statement that fails throws past this),
    // due or not, stamped with the time it started. A signed-in page's ping
    // runs the same work and is not recorded (CronRun).
    if (\Prosper202\Cron\CronRun::isScheduled(PHP_SAPI, $_GET)) {
        cronQuery(
            $db,
            'REPLACE INTO 202_cronjob_logs (id, last_execution_time) VALUES (1, ' . $startedAt . ')',
            'the record of this run'
        );
    }

    // The database backup, when one is due or was asked for: after the run's
    // record, and with the cron lock let go, since a big database takes longer
    // than the minute until the next run. It has a lock of its own. A failure
    // is recorded, shown on Settings and Home, and ends this run with status 1.
    $cronLock = null;
    $backup = \Prosper202\Backup\BackupRunner::forInstall()->runIfDue(time());
    if ($backup !== null) {
        echo 'Database backup: ' . htmlspecialchars($backup->line(), ENT_QUOTES) . '<br>';
        flushOutput();
    }
} catch (Exception $e) {
    $errorMsg = date('Y-m-d H:i:s') . " - Cronjob Error: " . $e->getMessage() . "\n";
    echo "Error: " . $e->getMessage();
    error_log($errorMsg, 3, $logFile);

    // A run that stopped says so where it is read: exit 1 on the command
    // line, 500 over HTTP while nothing has been sent.
    if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
        fwrite(STDERR, 'Prosper202 (index.php): ' . $e->getMessage() . PHP_EOL);
        exit(1);
    }
    if (!headers_sent()) {
        http_response_code(500);
    }
}

function flushOutput(): void
{
    ob_flush();
    flush();
}

/**
 * One of the tiers' own statements. A failure throws to the catch at the
 * top, which ends the run and says so: a tier that could not ask whether it
 * ran, or record that it did, neither runs twice nor reports itself done.
 */
function cronQuery(mysqli $db, string $sql, string $what): mysqli_result|true
{
    $result = $db->query($sql);
    if ($result === false) {
        error_log('Cron job: ' . $what . ' failed: ' . p202FailedQueryMessage($db->errno, $db->error)
            . ' [errno ' . $db->errno . ']');
        throw new \Prosper202\Database\Exceptions\QueryException($what . ' failed [errno ' . $db->errno . ']');
    }

    return $result;
}


function RunDailyCronjob()
{
    try {
        $db = getDatabaseConnection();
    } catch (Exception $e) {
        error_log("RunDailyCronjob: Database connection failed - " . $e->getMessage());
        return false;
    }

    //check to run the daily cronjob
    $now = time();

    $today_day = date('j', $now);
    $today_month = date('n', $now);
    $today_year = date('Y', $now);

    //the click_time is recorded in the middle of the day
    $cronjob_time = mktime(12, 0, 0, (int)$today_month, (int)$today_day, (int)$today_year);
    $mysql['cronjob_time'] = $db->real_escape_string((string)$cronjob_time);
    $mysql['cronjob_type'] = $db->real_escape_string('daily');

    //check to make sure this cronjob doesn't already exist
    $check_sql = "SELECT  *  FROM 202_cronjobs WHERE cronjob_type='" . $mysql['cronjob_type'] . "' AND cronjob_time='" . $mysql['cronjob_time'] . "'";
    $check_result = cronQuery($db, $check_sql, 'the daily tier\'s check for today\'s run');

    $check_count = $check_result->num_rows;

    if ($check_count == 0) {
        echo 'Processing Daily Jobs...';
        flushOutput();

        // Today's run is recorded once its work is done (below): a run that
        // fails part way is tried again with the next hour's run (this tier
        // runs when the hourly one does), and every step is safe to repeat.
        $insert_sql = "INSERT INTO 202_cronjobs SET cronjob_type='" . $mysql['cronjob_type'] . "', cronjob_time='" . $mysql['cronjob_time'] . "'";

        /* -------- THIS CLEARS OUT THE CLICK SPY MEMORY TABLE --------- */
        //this function runs everyday at midnight to clear out the temp clicks_memory table
        //Every account's rows, on purpose: the install's own housekeeping,
        //by age alone, and nothing is read on any account's behalf.
        $from = $now - 86400;

        //this makes it so we only have the most recent last 24 hour stuff, anything older, kill it.
        //we want to keep our SPY TABLE, low
        $click_sql = "DELETE FROM 202_clicks_spy WHERE click_time < $from";
        cronQuery($db, $click_sql, 'the daily clear of the click spy table');

        //clear the last 24 hour ip addresses, kept longer for an account
        //whose click filter's repeat window is longer
        $last_ip_sql = \Prosper202\Click\Filter\RepeatVisitCleanup::sql($now);
        cronQuery($db, $last_ip_sql, 'the daily clear of the last addresses');

        // LTV maintenance: the customer rollups reconciled with the ledger
        // (its 48-hour window is a daily run's, with a day to spare), the
        // next-offer transitions, company linking and the personalization
        // purge. The subscription sweep is the hourly tier's.
        RunLtvMaintenance(\Prosper202\Ltv\LtvMaintenance::DAILY_JOBS, \Prosper202\Ltv\LtvMaintenance::DAILY_SECONDS);

        // Shared benchmarks: each opted-in account's contribution for the
        // open half-year, sent once a period (Prosper202\Benchmarks\ContributionSender).
        SendSharedBenchmarks();

        // The hosting survey, sent once if an administrator said yes to it.
        SendHostSurvey();

        /* -------- NOW DELETE ALL THE OLD CRONJOB ENTRIES STUFF --------- */
        $mysql['cronjob_time'] = (int)$mysql['cronjob_time'] - 86400;
        $delete_sql = "DELETE FROM 202_cronjobs WHERE cronjob_time < " . $mysql['cronjob_time'] . "";
        cronQuery($db, $delete_sql, 'the daily clear of old cron records');

        cronQuery($db, $insert_sql, 'the daily tier\'s record of today\'s run');

        echo 'Done';
        flush();
        return true;
    } else {
        return false;
    }
}

function RunHourlyCronJob()
{
    try {
        $db = getDatabaseConnection();
    } catch (Exception $e) {
        error_log("RunHourlyCronJob: Database connection failed - " . $e->getMessage());
        return false;
    }

    //check to run the hourly cronjob
    $now = time();

    $today_day = date('j', $now);
    $today_month = date('n', $now);
    $today_year = date('Y', $now);
    $today_hour = date('G', $now);

    //the click_time is recorded at the start of the hour
    $cronjob_time = mktime((int)$today_hour, 0, 0, (int)$today_month, (int)$today_day, (int)$today_year);
    $mysql['cronjob_time'] = $db->real_escape_string((string)$cronjob_time);
    // cronjob_type is char(5): a longer name is stored cut short and never
    // matches the check below, so the hour's row was never found and this
    // tier ran every minute. 'hour' is the name 1.9.55 wrote; 'hourl' is
    // what the six-letter 'hourly' was stored as, still on the day of the
    // upgrade until the daily prune. CronjobTypesFitTheColumnTest.
    $mysql['cronjob_type'] = $db->real_escape_string('hour');

    //check to make sure this cronjob doesn't already exist
    $check_sql = "SELECT  *  FROM 202_cronjobs WHERE cronjob_type IN ('" . $mysql['cronjob_type'] . "', 'hourl') AND cronjob_time='" . $mysql['cronjob_time'] . "'";
    $check_result = cronQuery($db, $check_sql, 'the hourly tier\'s check for this hour\'s run');

    $check_count = $check_result->num_rows;

    if ($check_count == 0) {
        echo 'Processing Hourly Jobs...';
        flushOutput();

        // Recorded once the work is done (below): a run that fails part way
        // is tried again the next minute.
        $insert_sql = "INSERT INTO 202_cronjobs SET cronjob_type='" . $mysql['cronjob_type'] . "', cronjob_time='" . $mysql['cronjob_time'] . "'";

        // Landing Page Optimizer (segments-v2 G10): push the dimension
        // snapshot for paired users the dictionary CRUD flagged dirty.
        // Self-contained and never fatal — the nightly full sync
        // (202-cronjobs/lpo_dimensions.php) remains the backstop.
        PushDirtyLpoDimensions();

        // App measurement retention (202-cronjobs/app-retention.php is
        // the same prune with a report and options). No default
        // scheduler runs that file, and the receiver's opportunistic
        // pass covers only Apple postbacks and only while they arrive,
        // so without this nothing aged out Android install rows at all.
        PruneAppRetention();
        PrunePurLinkExitOrder();

        // Clicks' request headers past user 1's user_request_headers_days.
        PruneRequestFlags();

        // The inbound log keeps each account's newest requests (InboundLog::KEEP_PER_ACCOUNT).
        PruneInboundLog();
        PruneContactHashes();
        PruneLicenceAnswers();
        PrunePaymentReferences();
        PruneWaitingPostbacks();

        // The audit log's lines past the days an administrator keeps them; none by default.
        PruneAuditLog();

        // An edge that is set up and not asking leaves its change notes here (EdgeConfig).
        GatherEdgeConfig();

        // Replaced API keys that ended over a week ago (ApiKeyStore::ENDED_KEY_KEPT).
        PruneEndedApiKeys();

        // Page views the usage analytics delivered over 30 days ago (MessagingService::PAGE_VIEW_DAYS).
        PruneDeliveredPageViews();

        // Visitors who refused consent, out of the identity graph (VisitorWithdrawal).
        WithdrawRefusedVisitors();

        // The identity graph's hashing keys: new ones on schedule, old ones out with their rows (IdentityKeys).
        RotateIdentityKeys();

        // Each account's own retention windows (AccountRetention); none are set until an account sets one.
        ApplyAccountRetention();

        // Traffic source accounts on another user's traffic source record no
        // custom variable values. Where every such account was put on the
        // source after it was last saved, each of those users is given a copy
        // of their own (TrafficSourceOwners::splitAutomatically()); the rest
        // stay listed on Account › Settings.
        SplitTrafficSourcesOfOtherUsers();

        // Product analytics a page recorded and could not deliver (held
        // back by the throttle, then the tab closed, or a backlog left by
        // a portal outage). Hourly, not every minute: each failed try
        // spends one of an event's five attempts.
        DeliverPendingAnalytics();

        // Money-loss alerts: a steady campaign that stopped converting while
        // it buys clicks, or one past its daily cost cap with no conversion.
        RunMoneyLossAlerts();

        // Review plans: each saved check whose time has come reads its
        // report and records the rows past its action points.
        RunReviewPlans();

        // The weekly brief, for the users who turned it on: Mondays from
        // 06:00 in their own zone.
        SendWeeklyBriefs();

        // The key registry, when this install serves one: entries a day old
        // are read again from their domains.
        RefreshReferralRegistry();

        // Shared benchmarks: deletes the service could not be reached for,
        // asked again until it confirms them.
        RetrySharedBenchmarkDeletes();
        // Learned settings: each registered setting learned again from each
        // account's own data when due (weekly, sooner after a failure),
        // under its own budget (Prosper202\Learning\LearningRefresh).
        RunLearnedSettings();

        // LTV subscriptions that stopped renewing (trials and pauses too):
        // past_due once their period and grace are over, canceled 30 days
        // later, which MRR, churn and the customers' rollups read. Last,
        // under its own budget.
        RunLtvMaintenance([\Prosper202\Ltv\LtvMaintenance::SWEEP], \Prosper202\Ltv\LtvMaintenance::HOURLY_SECONDS);

        cronQuery($db, $insert_sql, 'the hourly tier\'s record of this hour\'s run');

        // Empty partitions folded away, and the weeks ahead kept made. After
        // the hour is recorded: a table it finds busy waits for the next hour.
        KeepPartitionsFew();

        // Each landing page's code check, kept current: a few of the pages
        // not checked in a day are fetched again, so a page that lost its
        // code says so on Setup › Landing Pages. After the hour is
        // recorded, as the GeoIP refresh is: these are outbound fetches.
        RecheckLandingPageCode();

        // The links each account sends visitors to: one that stopped working
        // or goes somewhere new is told at once. Outbound fetches, as above.
        WatchLinks();

        // ChatGPT Ads spend, for the connections whose sync is on: the
        // trailing 72 hours from OpenAI into the spend ledger. After the hour
        // is recorded: these are outbound fetches.
        SyncAdSpend();
        CheckExtensionHealth();

        // The GeoIP database, refreshed with the operator's MaxMind account
        // when a refresh is due (weekly once one has succeeded). After the
        // hour is recorded: a download that outlasts this run's lock must not
        // have the next run take the whole hourly tier again beside it.
        RefreshGeoIpDatabase();

        // The exchange rates a postback's amount is converted with, for the
        // campaigns paid in another currency than their account's: each pair
        // once a day, a failed one again next hour. After the hour is
        // recorded, as the download above is, since it asks another host.
        RefreshExchangeRates();

        // Signed updates of the media buyer skills that take them, each
        // checked once a day; nothing is fetched while updates cannot be
        // verified here. After the hour is recorded: an outbound fetch.
        CheckSkillUpdates();
        // The address lists AI assistants' operators publish, which a click
        // naming an assistant is checked against: each a day after its last
        // good fetch, an hour after a failed one. After the hour is recorded,
        // as the fetches above are.
        RefreshAssistantRanges();

        // The learning jobs, after the hour is recorded and last: each holds
        // an account's history in memory, and one that ended the process
        // would otherwise have the next minute's run take the whole tier
        // again, that account first, and stop every job after it.
        // Ad fatigue: each account's settings learned again from its ledger
        // once a week (FatigueLearningStore::REFRESH_DAYS).
        RunFatigueLearning();
        // The payback models fitted from each account's own customers,
        // refitted once a day each, under their own budget.
        RunPaybackLearning();

        echo 'Done<br>';
        ob_flush();
        flush();
        return true;
    } else {
        return false;
    }
}

/**
 * Refresh the kept exchange rates (Prosper202\User\ExchangeRates::refreshKept())
 * that are a day old or missing, at most ten pairs a run, each request
 * given 10 seconds and the run 30. A failure is logged and the tier goes on:
 * a pair without a rate has its postback amounts recorded as sent, in their
 * own currency.
 */
function RefreshExchangeRates(): void
{
    try {
        $result = \Prosper202\User\ExchangeRates::refreshKept(new \Prosper202\Database\Connection(getDatabaseConnection()), time());
        if ($result['fetched'] > 0) {
            echo 'Exchange rates: ' . $result['fetched'] . ' refreshed<br>';
        }
    } catch (\Throwable $e) {
        error_log('Exchange rate refresh failed: ' . $e->getMessage());
    }
}

/**
 * Fetch and verify updates of the skills that take them
 * (Prosper202\Skills\SkillUpdates::check()), each at most once a day. A
 * failure is recorded on the skill's row, or logged, and the tier goes on.
 */
function CheckSkillUpdates(): void
{
    try {
        $updates = \Prosper202\Skills\SkillUpdates::forInstall(new \Prosper202\Database\Connection(getDatabaseConnection()));
        foreach ($updates->check(time(), null, true) as $result) {
            if ($result['result'] === 'installed') {
                echo 'Skill update: ' . $result['skill'] . ' ' . ($result['version'] ?? '') . ' installed<br>';
            }
        }
    } catch (\Throwable $e) {
        error_log('Skill update check failed: ' . $e->getMessage());
    }
}

/**
 * The AI assistants' address lists (Prosper202\Click\AssistantRangeRefresh)
 * that are due. A list that cannot be fetched is logged and recorded on its
 * row, and the one fetched before is kept; only a database error lands in
 * the catch.
 */
function RefreshAssistantRanges(): void
{
    try {
        $refresh = new \Prosper202\Click\AssistantRangeRefresh(
            new \Prosper202\Click\AssistantRangeStore(new \Prosper202\Database\Connection(getDatabaseConnection()))
        );
        $result = $refresh->runIfDue(time());
        if ($result['fetched'] !== [] || $result['failed'] !== []) {
            echo 'Assistant address lists: ' . count($result['fetched']) . ' refreshed, '
                . count($result['failed']) . ' failed<br>';
            flushOutput();
        }
    } catch (\Throwable $e) {
        error_log('Assistant address list refresh failed: ' . $e->getMessage());
    }
}

/**
 * The money-loss alerts (Prosper202\Alerts\AlertRun) for every account that
 * has not turned them off, for up to 60 seconds; accounts the time did not
 * reach are checked next hour. A failure is logged and the tier goes on.
 */
function RunMoneyLossAlerts(): void
{
    try {
        $line = \Prosper202\Alerts\AlertRun::hourly(getDatabaseConnection(), $_SERVER, dirname(__DIR__));
        if ($line !== null) {
            echo 'Money-loss alerts: ' . htmlspecialchars($line, ENT_QUOTES) . '<br>';
            flushOutput();
        }
    } catch (\Throwable $e) {
        error_log('Money-loss alerts failed: ' . $e->getMessage());
    }
}

function RecordWaitingPostbacks(): void
{
    try {
        $worked = (new \Prosper202\Conversion\PostbackQueue\PostbackWorker(new \Prosper202\Database\Connection(getDatabaseConnection())))
            ->drain(20);
        if ($worked['done'] + $worked['waiting'] + $worked['failed'] > 0) {
            echo 'Postbacks: ' . $worked['done'] . ' recorded, ' . $worked['waiting'] . ' to try again, ' . $worked['failed'] . ' failed<br>';
        }
    } catch (\Throwable $e) {
        error_log('The waiting postbacks were not all recorded, the next minute goes on: ' . $e->getMessage());
    }
}

function PruneWaitingPostbacks(): void
{
    try {
        (new \Prosper202\Conversion\PostbackQueue\PostbackQueue(new \Prosper202\Database\Connection(getDatabaseConnection())))->prune(time());
    } catch (\Throwable $e) {
        error_log('The recorded postbacks\' receipts were not pruned, the next hour tries again: ' . $e->getMessage());
    }
}

function SealAuditLog(): void
{
    try {
        (new \Prosper202\Audit\AuditLog(new \Prosper202\Database\Connection(getDatabaseConnection())))->seal(time() + 10);
    } catch (\Throwable $e) {
        error_log('The audit log\'s new lines were not sealed, the next minute tries again: ' . $e->getMessage());
    }
}

function PruneAuditLog(): void
{
    try {
        (new \Prosper202\Audit\AuditRetention(new \Prosper202\Database\Connection(getDatabaseConnection())))->run(time() + 60);
    } catch (\Throwable $e) {
        error_log('Audit log retention failed, the next hour tries again: ' . $e->getMessage());
    }
}

/**
 * The learned settings that are due (Prosper202\Learning\LearningRefresh::due()),
 * one subject at a time under each account's lock, for at most
 * CRON_BUDGET_SECONDS. A subject or a listing that fails is recorded with a backoff;
 * an account another session is learning is skipped; only a database error
 * listing the accounts lands in the catch.
 */
function RunLearnedSettings(): void
{
    try {
        $conn = new \Prosper202\Database\Connection(getDatabaseConnection());
        $refresh = new \Prosper202\Learning\LearningRefresh(
            $conn,
            \Prosper202\Learning\Registry::installed(),
            new \Prosper202\Learning\LearnedSettingStore($conn)
        );
        $tally = $refresh->due(time(), microtime(true) + \Prosper202\Learning\LearningRefresh::CRON_BUDGET_SECONDS);
        if ($tally['outcomes'] !== [] || $tally['busy'] > 0) {
            $parts = [];
            foreach ($tally['outcomes'] as $outcome => $count) {
                $parts[] = (int) $count . ' ' . $outcome;
            }
            if ($tally['busy'] > 0) {
                $parts[] = (int) $tally['busy'] . ' accounts busy';
            }
            echo 'Learned settings: ' . htmlspecialchars(implode(', ', $parts), ENT_QUOTES) . '<br>';
            flushOutput();
        }
    } catch (\Throwable $e) {
        error_log('Learned settings failed: ' . $e->getMessage());
    }
}

/**
 * What each traffic source's outbound click is worth to the Facebook Pixel
 * Assistant: a source with no value yet is worked out in the minute, the
 * others once an hour.
 */
function WorkOutPixelValues(): void
{
    try {
        $conn = new \Prosper202\Database\Connection(getDatabaseConnection());
        $done = (new \Prosper202\Click\FacebookPixelValues($conn))->workOutDue(time());
        if ($done['sources'] + $done['failed'] > 0) {
            echo 'Facebook Pixel Assistant values: ' . $done['sources'] . ' traffic source(s) worked out, '
                . $done['failed'] . ' account(s) failed<br>';
        }
    } catch (\Throwable $e) {
        error_log('The Facebook Pixel Assistant\'s values were not worked out, the next minute tries again: '
            . $e->getMessage());
    }
}

/**
 * The event ledger (Prosper202\Referral\EventLedger): records new clicks
 * and conversions, chains them, and has the witness, when one is set, date
 * the head. What a run leaves is the next minute's.
 */
function RunReferralLedger(): void
{
    try {
        $conn = new \Prosper202\Database\Connection(getDatabaseConnection());
        $keys = new \Prosper202\Referral\ReferralKeys($conn);
        (new \Prosper202\Referral\EventLedger($conn, $keys))->run(time() + 20);
        (new \Prosper202\Referral\Witness($conn))->submit(time());
    } catch (\Throwable $e) {
        error_log('Event ledger run failed, the next minute tries again: ' . $e->getMessage());
    }
}

function RefreshReferralRegistry(): void
{
    try {
        $conn = new \Prosper202\Database\Connection(getDatabaseConnection());
        if ((new \Prosper202\Referral\ReferralSettings($conn))->install()['registry_open']) {
            (new \Prosper202\Referral\Registry($conn))->refresh(time(), time() + 60);
        }
    } catch (\Throwable $e) {
        error_log('Key registry refresh failed: ' . $e->getMessage());
    }
}

/**
 * The review plans' checks that are due (Prosper202\Report\ReviewPlan\
 * ReviewPlanRunner), for up to two minutes. A check that fails records
 * itself and is tried again an hour later; only a database error reading
 * what is due lands in the catch.
 */
function RunReviewPlans(): void
{
    try {
        $db = getDatabaseConnection();
        $runner = new \Prosper202\Report\ReviewPlan\ReviewPlanRunner(new \Prosper202\Database\Connection($db), $db, dirname(__DIR__));
        $tally = $runner->due(time(), time() + 120);
        if ($tally['ran'] > 0) {
            echo 'Review plans: ' . $tally['ran'] . ' checks ran, ' . $tally['flagged'] . ' found rows past an action point, '
                . $tally['failed'] . ' failed<br>';
            flushOutput();
        }
    } catch (\Throwable $e) {
        error_log('Review plans failed: ' . $e->getMessage());
    }
}

/**
 * The weekly briefs that are due (Prosper202\Brief\BriefRun), for up to two
 * minutes; the ones the time did not reach go out next hour. Slack's and
 * Telegram's join the notice queue, email goes out here.
 */
function SendWeeklyBriefs(): void
{
    try {
        $tally = \Prosper202\Brief\BriefRun::forInstall(getDatabaseConnection(), $_SERVER, dirname(__DIR__))
            ->run(time(), time() + 120);
        if ($tally['sent'] + $tally['failed'] > 0) {
            echo 'Weekly briefs: ' . $tally['sent'] . ' sent, ' . $tally['failed'] . ' failed<br>';
            flushOutput();
        }
    } catch (\Throwable $e) {
        error_log('Weekly briefs failed: ' . $e->getMessage());
    }
}

/**
 * The daily send of the shared benchmarks: deletes still queued are asked
 * first, then each account with a tool switched on sends the open
 * half-year's contribution, once, or again when its group or values changed,
 * for up to two minutes. A send the service could not be reached for stays
 * queued and goes with the next run; only a database error reading what to
 * send lands in the catch, and the next day's run tries again.
 */
function SendSharedBenchmarks(): void
{
    if (!\Prosper202\Install\HeldFeatures::isOpen(\Prosper202\Install\HeldFeatures::SHARED_BENCHMARKS)) {
        return;
    }
    try {
        $db = getDatabaseConnection();
        $conn = new \Prosper202\Database\Connection($db);
        $registry = \Prosper202\Benchmarks\Registry::forDatabase($db);
        (new \Prosper202\Benchmarks\BenchmarkDeletes($conn, $db, $registry))->retryQueued(time(), time() + 30);
        $tally = (new \Prosper202\Benchmarks\ContributionSender($conn, $db, $registry))->run(time(), time() + 120);
        if ($tally['sent'] + $tally['queued'] + $tally['refused'] + $tally['expired'] > 0) {
            echo 'Shared benchmarks: ' . $tally['sent'] . ' sent, ' . $tally['queued'] . ' waiting for the service, '
                . $tally['refused'] . ' refused, ' . $tally['expired'] . ' expired with their half-year<br>';
            flushOutput();
        }
    } catch (\Throwable $e) {
        error_log('Shared benchmarks send failed: ' . $e->getMessage());
    }
}

/** The hosting survey's answer, when it is a yes not sent yet (Prosper202\HostSurvey\HostSurvey::sendWhenDue()). */
function SendHostSurvey(): void
{
    try {
        $sent = (new \Prosper202\HostSurvey\HostSurvey(new \Prosper202\Database\Connection(getDatabaseConnection())))
            ->sendWhenDue(\Prosper202\HostSurvey\HostSurveyClient::send(...), time());
        if ($sent !== null) {
            echo 'Hosting survey: ' . ($sent ? 'sent' : 'not sent, tried again tomorrow') . '<br>';
            flushOutput();
        }
    } catch (\Throwable $e) {
        error_log('Hosting survey send failed: ' . $e->getMessage());
    }
}

/** The shared benchmarks' deletes still queued, asked again every hour until the service confirms them. */
function RetrySharedBenchmarkDeletes(): void
{
    if (!\Prosper202\Install\HeldFeatures::isOpen(\Prosper202\Install\HeldFeatures::SHARED_BENCHMARKS)) {
        return;
    }
    try {
        $db = getDatabaseConnection();
        $tally = (new \Prosper202\Benchmarks\BenchmarkDeletes(new \Prosper202\Database\Connection($db), $db, \Prosper202\Benchmarks\Registry::forDatabase($db)))
            ->retryQueued(time(), time() + 30);
        if ($tally['deleted'] + $tally['pending'] + $tally['refused'] > 0) {
            echo 'Shared benchmark deletes: ' . $tally['deleted'] . ' confirmed, ' . $tally['pending'] . ' still pending, '
                . $tally['refused'] . ' refused<br>';
            flushOutput();
        }
    } catch (\Throwable $e) {
        error_log('Shared benchmark deletes failed: ' . $e->getMessage());
    }
}

/**
 * The accounts whose fatigue learning is due (Prosper202\Report\Fatigue\
 * Learning\FatigueLearningStore::due()), learned one at a time while two
 * minutes have not passed; a learning is bounded by its replay's reads
 * (FatigueLearner::MAX_AD_READS), so one may run past them. An account that
 * fails is logged and the rest go on; it is due again next hour. An
 * account another session is learning (the account's lock,
 * FatigueLearningLock) is skipped.
 */
function RunFatigueLearning(): void
{
    try {
        $db = getDatabaseConnection();
        $conn = new \Prosper202\Database\Connection($db);
        $store = new \Prosper202\Report\Fatigue\Learning\FatigueLearningStore($conn);
        $start = time();
        $learned = 0;
        foreach ($store->due($start, 20) as $userId) {
            if (time() - $start >= 120) {
                break;
            }
            try {
                // An account another session is learning (POST /reports/fatigue/learn) is left to it.
                $run = (new \Api\V3\Controllers\FatigueController($db, $userId))->learnExclusive($conn, $store, time());
                if ($run['ran'] === true && $run['result'] === true) {
                    $learned++;
                }
            } catch (\Throwable $e) {
                error_log("Fatigue learning failed for account $userId: " . $e->getMessage());
            }
        }
        if ($learned > 0) {
            echo 'Ad fatigue: ' . $learned . ' accounts learned<br>';
            flushOutput();
        }
    } catch (\Throwable $e) {
        error_log('Fatigue learning failed: ' . $e->getMessage());
    }
}

/**
 * The GeoIP database's refresh (Prosper202\GeoIp\GeoIpRefresh), run only
 * when due: no MaxMind credentials stored is never; otherwise a week after
 * the last check that got an answer, a day after a failure, and at once when
 * the file is not the one the last refresh put in place (a container image
 * redeployed over it). A failed refresh is logged and recorded on its row,
 * which Account › Settings shows; only a database error reading or recording
 * the row lands in the catch.
 */
function RefreshGeoIpDatabase(): void
{
    try {
        $conn = new \Prosper202\Database\Connection(getDatabaseConnection());
        $result = \Prosper202\GeoIp\GeoIpRefresh::forConnection($conn)->runIfDue();
        if ($result !== null) {
            echo 'GeoIP database: ' . htmlspecialchars($result->message, ENT_QUOTES) . '<br>';
            flushOutput();
        }
    } catch (\Throwable $e) {
        error_log('GeoIP refresh failed: ' . $e->getMessage());
    }
}

/**
 * Asks for this install's signed licence when one is due: my.prosper202.com,
 * or the service of the partner company that hosts the install
 * (Prosper202\License\Entitlement\Renewal). A failure leaves the held one as
 * it is and is shown on Account › Licence. Nothing is read or asked by a
 * release without a licence root key.
 */
function RenewLicence(): void
{
    try {
        $licence = \Prosper202\License\InstallLicence::of(getDatabaseConnection());
        $result = $licence->usable() ? $licence->renewal()->runIfDue() : null;
        if ($result !== null) {
            echo 'Licence: ' . htmlspecialchars($result['message'], ENT_QUOTES) . '<br>';
            flushOutput();
        }
    } catch (\Throwable $e) {
        error_log('p202: the licence renewal failed: ' . $e->getMessage());
    }
}

/**
 * LTV maintenance (Prosper202\Ltv\LtvMaintenance) for the tier that calls it,
 * until time() + $seconds: 202-cronjobs/ltv_maintenance.php is the same run
 * on its own, and the maintenance's named lock keeps the two apart. A job's
 * failure is logged by the run and the jobs after it go on; work the budget
 * did not reach is the next run's.
 *
 * @param list<string> $jobs
 */
function RunLtvMaintenance(array $jobs, int $seconds): void
{
    try {
        $report = \Prosper202\Ltv\LtvMaintenance::runExclusive(
            new \Prosper202\Database\Connection(getDatabaseConnection()),
            time() + $seconds,
            $jobs
        );
        if ($report === null) {
            echo 'LTV maintenance: another run holds the lock; skipped<br>';
        } elseif (\Prosper202\Ltv\LtvMaintenance::didWork($report)) {
            $ltvSummary = \Prosper202\Ltv\LtvMaintenance::summary($report);
            echo 'LTV maintenance: ' . htmlspecialchars($ltvSummary, ENT_QUOTES) . '<br>';
        }
    } catch (\Throwable $e) {
        error_log('LTV maintenance failed: ' . $e->getMessage());
    }
}

/**
 * The payback models (Prosper202\Ltv\Payback\Learning\PaybackLearningRefresh):
 * each account with LTV revenue whose model is a day old is refitted from
 * its own data, until the budget runs out; the rest wait for the next hour.
 * A failed account is logged by the refresh and the next one goes on.
 */
function RunPaybackLearning(): void
{
    try {
        $refresh = new \Prosper202\Ltv\Payback\Learning\PaybackLearningRefresh(
            new \Prosper202\Database\Connection(getDatabaseConnection())
        );
        $tally = $refresh->due(time(), time() + \Prosper202\Ltv\Payback\Learning\PaybackLearningRefresh::BUDGET_SECONDS);
        if ($tally['fitted'] + $tally['failed'] > 0) {
            echo 'Payback models: ' . (int) $tally['fitted'] . ' fitted, ' . (int) $tally['failed'] . ' failed<br>';
            flushOutput();
        }
    } catch (\Throwable $e) {
        error_log('Payback learning failed: ' . $e->getMessage());
    }
}

/**
 * Hourly analytics delivery: MessagingService::deliverPendingExclusive(), the
 * run 202-cronjobs/sync-messaging.php makes on its own, under the same lock,
 * so the two never deliver at once; while that run holds it this one skips.
 * Its failures are logged by the service; what it does not deliver stays
 * pending for the next hour.
 */
function DeliverPendingAnalytics(): void
{
    try {
        $analytics = MessagingService::deliverPendingExclusive(
            getDatabaseConnection(),
            \Prosper202\Cron\CronLock::path(\Prosper202\Cron\CronLock::ANALYTICS_DELIVERY_FILE)
        );
        if ($analytics === null) {
            echo 'Analytics delivery: another run holds the lock; skipped<br>';
        } elseif ($analytics['sent'] + $analytics['more'] + $analytics['failed'] > 0) {
            echo 'Analytics delivery: ' . (int) $analytics['sent'] . ' delivered, ' . (int) $analytics['more'] . ' with more pending, '
                . (int) $analytics['failed'] . ' failed<br>';
        }
    } catch (\Throwable $e) {
        error_log('Analytics delivery failed: ' . $e->getMessage());
    }
}

/**
 * Hourly app-measurement retention: the passes 202-cronjobs/app-retention.php
 * would run, bounded so one hourly tier cannot hold the cron for long (40
 * passes clear 20k rows per class; a larger backlog drains over the next
 * hours and is logged). The windows are read from this process's
 * environment, the same one the receiver's opportunistic pass reads. A
 * database failure is logged and leaves the rest of the tier running; the
 * rows it did not reach are pruned next hour.
 */
function PruneAppRetention(): void
{
    $maxPasses = 40;
    try {
        $retention = \Api\V3\Apps\AppRetention::forRegisteredSources(getDatabaseConnection());
        if ($retention->missingTable() !== null) {
            return; // a schema that predates the app tables has nothing to prune
        }
        $now = time();
        $before = $retention->backlog($now);
        $needed = (int) ceil(($before === [] ? 0 : max($before)) / \Api\V3\Apps\AppRetention::PRUNE_BATCH_LIMIT);
        $passes = min($needed, $maxPasses);
        for ($i = 0; $i < $passes; $i++) {
            $retention->prune($now);
        }
        if ($passes > 0) {
            echo 'App retention: ' . $passes . ' pass(es)<br>';
        }
        if ($needed > $maxPasses) {
            error_log('App retention: backlog needed ' . $needed . ' passes, ran ' . $maxPasses
                . '; the rest drains next hour');
        }
    } catch (\Throwable $e) {
        error_log('App retention failed: ' . $e->getMessage());
    }
}

function PruneInboundLog(): void
{
    try {
        $deleted = (new \Prosper202\InboundLog\InboundLog(getDatabaseConnection()))->prune();
        if ($deleted > 0) {
            echo 'Inbound log: ' . $deleted . ' old request(s) pruned<br>';
        }
    } catch (\Throwable $e) {
        error_log('Inbound log prune failed: ' . $e->getMessage());
    }
    // Payment notifications held for their currency longer than HeldNotifications::KEEP_SECONDS.
    try {
        $dropped = (new \Prosper202\PaymentNotification\HeldNotifications(getDatabaseConnection()))->prune(time());
        if ($dropped > 0) {
            echo 'Held payment notifications: ' . $dropped . ' older than 90 days dropped<br>';
        }
    } catch (\Throwable $e) {
        error_log('Held payment notifications prune failed: ' . $e->getMessage());
    }
}

/** Hashed emails and phone numbers sent with a sale, once no ad platform would take it (ContactHashes::KEEP_DAYS). */
function PruneContactHashes(): void
{
    try {
        $deleted = \Prosper202\Conversion\ContactHashes::prune(
            new \Prosper202\Database\Connection(getDatabaseConnection()),
            time()
        );
        if ($deleted > 0) {
            echo 'Sales: ' . $deleted . ' hashed contact detail(s) past their keeping time deleted<br>';
        }
    } catch (\Throwable $e) {
        error_log('Hashed contact details prune failed: ' . $e->getMessage());
    }
}

/** Licence answers no grace period reads any more: every key ever typed left one before 1.9.80. */
function PruneLicenceAnswers(): void
{
    try {
        $deleted = (new \Prosper202\License\MysqlLicenceAnswerStore(getDatabaseConnection()))
            ->prune(time() - \Prosper202\License\ShellAccessCache::GRACE_SECONDS);
        if ($deleted > 0) {
            echo 'Licence answers: ' . $deleted . ' older than 30 days deleted<br>';
        }
    } catch (\Throwable $e) {
        error_log('Licence answers prune failed: ' . $e->getMessage());
    }
}

/** Which sale a platform's payment belongs to, once it is too old to be refunded or disputed (PaymentReferences). */
function PrunePaymentReferences(): void
{
    try {
        $deleted = (new \Prosper202\PaymentNotification\PaymentReferences(
            new \Prosper202\Database\Connection(getDatabaseConnection())
        ))->prune(time());
        if ($deleted > 0) {
            echo 'Payment platforms: ' . $deleted . ' old payment reference(s) deleted<br>';
        }
    } catch (\Throwable $e) {
        error_log('Payment references prune failed: ' . $e->getMessage());
    }
}

function GatherEdgeConfig(): void
{
    try {
        $conn = new \Prosper202\Database\Connection(getDatabaseConnection());
        if ((new \Prosper202\Edge\EdgeKeys($conn))->anyWorking(time())) {
            (new \Prosper202\Edge\EdgeConfig($conn))->version(time());
        }
    } catch (\Throwable $e) {
        error_log('Gathering the changes for the edge failed: ' . $e->getMessage());
    }
}

/** The tables' partitions (Prosper202\Database\PartitionMaintenance). A failure is logged and the tier goes on. */
function KeepPartitionsFew(): void
{
    try {
        $report = (new \Prosper202\Database\PartitionMaintenance(
            new \Prosper202\Database\Connection(getDatabaseConnection()),
            time()
        ))->runExclusive(microtime(true) + \Prosper202\Database\PartitionMaintenance::RUN_SECONDS);
        foreach ($report['changed'] ?? [] as $table => [$before, $after]) {
            echo 'Partitions of ' . $table . ': ' . $before . ' to ' . $after . '<br>';
        }
        if (($report['stopped'] ?? null) !== null) {
            echo 'Partitions: ' . $report['stopped'] . '; the rest next hour<br>';
        }
        if (($report['failed'] ?? []) !== []) {
            error_log('Partition maintenance failed: ' . implode('; ', array_map(
                static fn (string $table, string $why): string => $table . ': ' . $why,
                array_keys($report['failed']),
                $report['failed']
            )));
        }
    } catch (\Throwable $e) {
        error_log('Partition maintenance failed: ' . $e->getMessage());
    }
}

function PruneEndedApiKeys(): void
{
    try {
        $removed = \Prosper202\User\ApiKeyStore::removeEnded(getDatabaseConnection(), time());
        if ($removed > 0) {
            echo 'API keys: ' . $removed . ' replaced key(s) that ended over a week ago removed<br>';
        }
    } catch (\Throwable $e) {
        error_log('Ended API key removal failed: ' . $e->getMessage());
    }
    try {
        $conn = new \Prosper202\Database\Connection(getDatabaseConnection());
        \Prosper202\User\RevokedKeys::removeExpired($conn, time());
        \Prosper202\User\ApiKeyActivity::removeOrphans($conn);
    } catch (\Throwable $e) {
        error_log('Removing the activity of deleted API keys failed: ' . $e->getMessage());
    }
}

function RotateIdentityKeys(): void
{
    try {
        $report = (new \Prosper202\Identity\IdentityKeys(new \Prosper202\Database\Connection(getDatabaseConnection())))
            ->rotateDue(time(), microtime(true) + 60);
        foreach ($report['errors'] as $error) {
            error_log('Identity key rotation: ' . $error);
        }
        if ($report['rotated'] + $report['retired'] > 0) {
            echo 'Identity keys: ' . $report['rotated'] . ' replaced, ' . $report['retired'] . ' old one(s) removed<br>';
        }
    } catch (\Throwable $e) {
        error_log('Identity key rotation failed: ' . $e->getMessage());
    }
}

function ApplyAccountRetention(): void
{
    try {
        $report = (new \Prosper202\Privacy\AccountRetention(new \Prosper202\Database\Connection(getDatabaseConnection())))
            ->run(time(), microtime(true) + \Prosper202\Privacy\AccountRetention::RUN_SECONDS);
        foreach ($report['errors'] as $error) {
            error_log('Account retention: ' . $error);
        }
        foreach (array_filter($report['done']) as $window => $n) {
            echo htmlspecialchars($window) . ': ' . $n . ' record(s)' . ($report['complete'] ? '' : ', more next run') . '<br>';
        }
    } catch (\Throwable $e) {
        error_log('Account retention failed: ' . $e->getMessage());
    }
}

function WithdrawRefusedVisitors(): void
{
    try {
        $report = (new \Prosper202\Identity\VisitorWithdrawal(new \Prosper202\Database\Connection(getDatabaseConnection())))
            ->run(time(), microtime(true) + 60);
        if (array_sum($report) > 0) {
            echo 'Withdrawn visitors: ' . $report['refusals'] . ' refused click(s), ' . $report['erased'] . ' erased, '
                . $report['pruned'] . ' old mark(s) removed, ' . $report['failed'] . ' failed<br>';
        }
    } catch (\Throwable $e) {
        error_log('Withdrawing refused visitors failed: ' . $e->getMessage());
    }
}

function PruneDeliveredPageViews(): void
{
    try {
        $removed = MessagingService::pruneDeliveredPageViews(getDatabaseConnection(), time());
        if ($removed > 0) {
            echo 'Usage analytics: ' . $removed . ' delivered page view(s) over '
                . MessagingService::PAGE_VIEW_DAYS . ' days old removed<br>';
        }
    } catch (\Throwable $e) {
        error_log('Delivered page view removal failed: ' . $e->getMessage());
    }
}

/**
 * The landing page code check (Prosper202\Setup\LandingPageCheckStore) for
 * the pages longest unchecked, for up to 30 seconds. A failure is logged
 * and the tier goes on.
 */
function RecheckLandingPageCode(): void
{
    try {
        $checks = (new \Prosper202\Setup\LandingPageCheckStore(new \Prosper202\Database\Connection(getDatabaseConnection())))
            ->recheckDue(time() + 30);
        if ($checks['checked'] + $checks['failed'] > 0) {
            echo 'Landing page code checks: ' . (int) $checks['checked'] . ' checked, ' . (int) $checks['failed'] . ' failed<br>';
        }
    } catch (\Throwable $error) {
        error_log('Landing page code checks failed: ' . $error->getMessage());
    }
}

/**
 * The hourly check of the links visitors are sent to (Prosper202\Links\LinkWatch),
 * for up to a minute and a half, with the alerts of what it found. A failure is logged and the tier goes on.
 */
function WatchLinks(): void
{
    try {
        $line = \Prosper202\Links\LinkWatch::hourly(getDatabaseConnection(), $_SERVER, dirname(__DIR__));
        if ($line !== null) {
            echo 'Links: ' . htmlspecialchars($line, ENT_QUOTES) . '<br>';
            flushOutput();
        }
    } catch (\Throwable $error) {
        error_log('Link checks failed: ' . $error->getMessage());
    }
}

/**
 * The ChatGPT Ads spend sync (Prosper202\Spend\OpenAi\SpendSync) for the
 * connections whose sync is on, for up to two minutes, checked between
 * pages. A connection's failure is recorded on it; anything else is logged and the tier goes on.
 */
function SyncAdSpend(): void
{
    try {
        $conn = new \Prosper202\Database\Connection(getDatabaseConnection());
        $done = (new \Prosper202\Spend\OpenAi\SpendSync(
            $conn,
            new \Prosper202\Spend\OpenAi\AdConnectionSpendConnections(new \Prosper202\AdPlatforms\AdConnectionStore($conn))
        ))->runDue(time() + 120);
        if ($done['synced'] + $done['incomplete'] + $done['failed'] > 0) {
            echo 'ChatGPT Ads spend: ' . (int) $done['synced'] . ' connection(s) synced, ' . (int) $done['incomplete']
                . ' not complete (they go on next hour), ' . (int) $done['failed'] . ' failed, ' . (int) $done['rows'] . ' hour row(s) written<br>';
        }
    } catch (\Throwable $error) {
        error_log('ChatGPT Ads spend sync failed: ' . $error->getMessage());
    }
}

/** What the agents' kill switch has left to pause (Api\V3\Support\AgentPauses), under its own time budget. */
function FinishAgentPauses(): void
{
    try {
        \Api\V3\Support\AgentPauses::runDue(getDatabaseConnection());
    } catch (\Throwable $error) {
        error_log('The agents\' kill switch could not be finished: ' . $error->getMessage());
    }
}

/** The hourly health checks of extensions, under their own time budget. */
function CheckExtensionHealth(): void
{
    try {
        $health = (new \Prosper202\Extension\HealthSweep(new \Prosper202\Database\Connection(getDatabaseConnection())))
            ->run(time() + \Prosper202\Extension\HealthSweep::RUN_SECONDS);
        if ($health['failing'] > 0) {
            echo 'Extensions: ' . (int) $health['failing'] . ' failing their health check, ' . (int) $health['ok'] . ' ok<br>';
        }
    } catch (\Throwable $error) {
        error_log('Extension health checks failed: ' . $error->getMessage());
    }
}

/**
 * The hourly automatic split of traffic sources. Hourly, not every minute:
 * since 1.9.79 nothing puts an account on another user's source, so what
 * there is to split is what an upgrade found, and a source that cannot be
 * split says so once an hour. A failure is logged and the tier goes on.
 */
function SplitTrafficSourcesOfOtherUsers(): void
{
    try {
        $conn = new \Prosper202\Database\Connection(getDatabaseConnection());
        $owners = new \Prosper202\Setup\TrafficSourceOwners($conn);
        foreach ($owners->splitAutomatically() as $split) {
            echo 'Traffic source ' . (int) $split['ppc_network_id'] . ': ' . count($split['copies'])
                . ' user(s) given a copy of their own<br>';
        }
        // What the click path noted saying for the sources still listed, kept a day.
        \Prosper202\Click\UnrecordedSourceVariables::prune($conn);
    } catch (\Throwable $e) {
        error_log('The automatic traffic source split failed: ' . $e->getMessage());
    }
}

/** Remove expired PurLink replay fences in bounded hourly batches. */
function PrunePurLinkExitOrder(): void
{
    try {
        $retention = new \Prosper202\Click\PurLinkExitRetention(new \Prosper202\Database\Connection(getDatabaseConnection()));
        $now = time();
        for ($pass = 0; $pass < 40; $pass++) {
            if ($retention->prune($now) < \Prosper202\Click\PurLinkExitRetention::BATCH) {
                return;
            }
        }
        error_log('PurLink exit retention: backlog remains; the next hourly run continues');
    } catch (\Throwable $error) {
        error_log('PurLink exit retention failed: ' . $error->getMessage());
    }
}

/**
 * Delete the request headers bot checks read (202_click_request_flags) once
 * older than user 1's user_request_headers_days, ahead of their clicks
 * (Prosper202\Click\RequestFlagsRetention). A backlog drains over the
 * following hours; a failure is logged and the tier goes on.
 */
function PruneRequestFlags(): void
{
    try {
        $conn = new \Prosper202\Database\Connection(getDatabaseConnection());
        $retention = new \Prosper202\Click\RequestFlagsRetention($conn);
        $report = $retention->run(time() + \Prosper202\Click\RequestFlagsRetention::RUN_SECONDS);
        if ($report['rows'] > 0) {
            echo ' Request headers: ' . (int) $report['rows'] . ' click(s)\' headers older than '
                . date('Y-m-d', (int) $report['cutoff']) . ' deleted'
                . ($report['complete'] ? '' : ', more next run') . '<br>';
            flushOutput();
        }
    } catch (\Throwable $error) {
        error_log('Request header retention failed: ' . $error->getMessage());
    }
}

/**
 * Hourly tier of the Landing Page Optimizer dimension sync (segments-v2 G10).
 *
 * The dictionary CRUD pages (setup/ppc_accounts.php, setup/aff_campaigns.php,
 * setup/aff_networks.php, setup/landing_pages.php) never talk to the SaaS
 * inline — they only set `dims_dirty` inside the lpo_bridge_config JSON
 * pref via DimensionSync::markDirty. This job pushes the fresh snapshot for
 * those flagged users through the exact per-user path the nightly full sync
 * uses (DimensionSync::pushForUser) and clears the flag only on success: a
 * failed push keeps the flag set, so the next hourly tick retries and the
 * nightly lpo_dimensions.php run remains the backstop.
 */
function PushDirtyLpoDimensions()
{
    try {
        try {
            $db = getDatabaseConnection();
        } catch (Exception $e) {
            error_log("PushDirtyLpoDimensions: Database connection failed - " . $e->getMessage());
            return;
        }

        $conn = new \Prosper202\Database\Connection($db);

        try {
            $stmt = $conn->prepareRead(
                "SELECT p.user_id, p.lpo_bridge_config, u.install_hash
                 FROM 202_users_pref p
                 JOIN 202_users u ON u.user_id = p.user_id
                 WHERE p.lpo_status = 'active'"
            );
            $paired = $conn->fetchAll($stmt);
        } catch (\Throwable $e) {
            if (\Prosper202\Database\Connection::isMysqlError($e, 1054, 'Unknown column')) {
                // Pre-upgrade schema: the Landing Page Optimizer columns do not exist yet.
                return;
            }
            error_log("PushDirtyLpoDimensions: " . $e->getMessage());
            return;
        }

        $client = null;
        foreach ($paired as $row) {
            $userId = (int) $row['user_id'];
            $stateJson = (string) ($row['lpo_bridge_config'] ?? '');
            $state = json_decode($stateJson, true);
            if (!is_array($state) || empty($state['dims_dirty'])) {
                continue;
            }

            try {
                echo 'Pushing Landing Page Optimizer dimensions for user ' . $userId . '...';
                flushOutput();

                if ($client === null) {
                    $client = new \Prosper202\Lpo\PairingClient();
                }
                \Prosper202\Lpo\DimensionSync::pushForUser(
                    $conn,
                    $client,
                    $userId,
                    $stateJson,
                    isset($row['install_hash']) ? (string) $row['install_hash'] : null
                );
                // Clear only on success — and only if no dictionary save
                // landed mid-push (dims_dirty_at unchanged).
                \Prosper202\Lpo\DimensionSync::clearDirty($conn, $userId, $state['dims_dirty_at'] ?? null);

                echo 'Done<br>';
                flushOutput();
            } catch (\Throwable $e) {
                // Keep dims_dirty set: the next hourly tick retries, and the
                // nightly full sync covers it regardless.
                echo 'Failed<br>';
                flushOutput();
                error_log("PushDirtyLpoDimensions: user " . $userId . " push failed - " . $e->getMessage());
            }
        }
    } catch (\Throwable $e) {
        error_log("PushDirtyLpoDimensions Exception: " . $e->getMessage());
    }
}

function RunSecondsCronjob()
{
    try {
        $db = getDatabaseConnection();
    } catch (Exception $e) {
        error_log("RunSecondsCronjob: Database connection failed - " . $e->getMessage());
        return false;
    }

    //check to run the 1minute cronjob
    $now = time();

    $everySeconds = 60; // Changed to 60 seconds for performance

    $today_second = date('s', $now);
    $today_minute = date('i', $now);
    $today_hour = date('G', $now);
    $today_day = date('j', $now);
    $today_month = date('n', $now);
    $today_year = date('Y', $now);

    $today_second = (int)ceil((int)$today_second / $everySeconds);
    if ($today_second == 0) $today_second++;

    //record cronjob time
    $cronjob_time = mktime((int)$today_hour, (int)$today_minute, (int)$today_second, (int)$today_month, (int)$today_day, (int)$today_year);

    $mysql['cronjob_time'] = $db->real_escape_string((string)$cronjob_time);
    // 'secon', not 'second': cronjob_type is char(5), and a six-letter
    // name is stored as 'secon' while the check below asks for 'second',
    // so it never found the minute's row (CronjobTypesFitTheColumnTest).
    $mysql['cronjob_type'] = $db->real_escape_string('secon');

    //check to make sure this cronjob doesn't already exist
    $check_sql = "SELECT  *  FROM 202_cronjobs WHERE cronjob_type='" . $mysql['cronjob_type'] . "' AND cronjob_time='" . $mysql['cronjob_time'] . "'";
    $check_result = cronQuery($db, $check_sql, 'the minute tier\'s check for this minute\'s run');

    $check_count = $check_result->num_rows;

    if ($check_count == 0) {
        echo 'Processing Seconds Jobs...';
        flushOutput();

        //if a cronjob hasn't run, record it now.
        $insert_sql = "INSERT INTO 202_cronjobs SET cronjob_type='" . $mysql['cronjob_type'] . "', cronjob_time='" . $mysql['cronjob_time'] . "'";
        cronQuery($db, $insert_sql, 'the minute tier\'s record of this minute\'s run');

        /* -------- THIS RUNS THE DELAYED QUERIES --------- */
        $delayed_sql = "
            SELECT delayed_sql
            FROM 202_delayed_sqls
            WHERE delayed_time <=" . $now . "
        ";
        $delayed_result = cronQuery($db, $delayed_sql, 'the read of the delayed statements');

        // Taken off the queue before they run (the rows are already read),
        // so a delete that fails runs none of them, rather than all again.
        $delayed_sql = "DELETE FROM 202_delayed_sqls WHERE delayed_time <=" . $now;
        cronQuery($db, $delayed_sql, 'the clear of the delayed statements');

        while ($delayed_row = $delayed_result->fetch_assoc()) {
            //run each sql
            $update_sql = $delayed_row['delayed_sql'];
            // Nothing in the tree queues one any more: a stored statement
            // the server refuses is logged and dropped, or one that can
            // never run would stop this tier every minute.
            if ($db->query($update_sql) === false) {
                error_log('Delayed SQL failed [errno ' . $db->errno . ']: '
                    . p202FailedQueryMessage($db->errno, $db->error) . ' | ' . p202RedactedStatement($update_sql));
            }
        }

        FinishAgentPauses();

        SealAuditLog();

        RunReferralLedger();

        // Process DataEngine tasks: two jobs, so the one that fails does not
        // keep the other from running.
        try {
            $de = new DataEngine();
            if ($de->isDatabaseConnected()) {
                $de->processDirtyHours();
            }
        } catch (Exception $e) {
            error_log("DataEngine dirty hours failed: " . $e->getMessage());
        }
        try {
            $de = new DataEngine();
            if ($de->isDatabaseConnected()) {
                $de->processClickUpgrade();
            }
        } catch (Exception $e) {
            error_log("DataEngine rebuild failed: " . $e->getMessage());
        }

        // The clicks re-clicked through a redirector before 1.9.79, brought
        // to the rule a re-click is written by since
        // (Prosper202\Click\ReClickBackfill). Before the attribution worker,
        // whose rollup takes the clicks this marks. A no-op once done, and on
        // an install that never had such a click. A click that fails is
        // logged by the walk and is where the next run starts, until it has
        // failed for an hour of runs and is stepped over; while it stops the
        // walk, the output says so, as Settings does.
        try {
            $reClickStop = (new \Prosper202\Click\ReClickBackfill(new \Prosper202\Database\Connection($db)))
                ->runFromCron(time());
            if ($reClickStop !== null) {
                echo htmlspecialchars($reClickStop, ENT_QUOTES) . '<br>';
            }
        } catch (\Throwable $e) {
            $tagged = preg_match('/ \[errno (\d+)\]\z/', $e->getMessage(), $m) === 1 ? (int) $m[1] : 0;
            error_log('Re-click backfill failed: ' . p202FailedQueryMessage($tagged, $e->getMessage()));
            echo 'Re-click backfill: this run failed before it reached a click; the server\'s error log says why'
                . ' ("Re-click backfill failed: ...").<br>';
        }

        // Where the outcomes of the repeat visits recorded before 1.9.80
        // count (Prosper202\Click\RepeatVisitBackfill). A no-op once done.
        try {
            (new \Prosper202\Click\RepeatVisitBackfill(new \Prosper202\Database\Connection($db)))
                ->run(time() + \Prosper202\Click\RepeatVisitBackfill::RUN_SECONDS);
        } catch (\Throwable $e) {
            error_log('Repeat visit backfill failed: ' . $e->getMessage());
            echo 'Repeat visit backfill: this run stopped early and the next one goes on from there; the server\'s'
                . ' error log says why ("Repeat visit backfill failed: ...").<br>';
        }

        // Multi-touch attribution: drain the conversion outbox into
        // journeys and credits (202-cronjobs/attribution-worker.php is
        // the same run for deployments that schedule it on its own; the
        // named lock keeps the two from overlapping). A failure here
        // loses nothing — every pending row stays for the next run — so
        // it is logged and the rest of the cron carries on.
        try {
            $attribution = \Prosper202\Attribution\AttributionWorker::runExclusive(
                new \Prosper202\Database\Connection($db),
                20
            );
            $unitsFailed = $attribution === null ? 0 : $attribution->mergesFailed + $attribution->modelsFailed;
            $worthALine = $attribution !== null
                && ($attribution->processed() > 0 || $attribution->backfill !== null || $unitsFailed > 0);
            if ($worthALine) {
                echo 'Attribution: ' . htmlspecialchars($attribution->summary(), ENT_QUOTES) . '<br>';
            }
        } catch (\Throwable $e) {
            error_log('Attribution worker failed: ' . $e->getMessage());
        }

        // Attribution exports whose time has come (202-cronjobs/
        // attribution-exports.php is the same run on its own), and the
        // finished ones' files that are due at their webhooks. A failure
        // is recorded on its row; only a database error lands here, and
        // what it did not reach is still pending.
        try {
            $exports = (new \Prosper202\Attribution\ExportRunner(new \Prosper202\Database\Connection($db)))->run(15);
            if (array_sum($exports) > 0) {
                echo 'Attribution exports: ' . \Prosper202\Attribution\ExportRunner::summary($exports) . '<br>';
            }
        } catch (\Throwable $e) {
            error_log('Attribution export runner failed: ' . $e->getMessage());
        }

        // Android intake (plan §5.2, §5.3, §5.6): decode Play Integrity
        // verdicts and settle pending_click installs. Every default
        // scheduler runs only this file, so without this call an
        // integrity_mode=require install stayed pending_integrity for
        // good and a pending_click install never settled.
        // 202-cronjobs/app-installs.php is the same run on its own; the
        // job's named lock keeps the two from overlapping. It runs
        // before the notification send below so an install it settles
        // has its postback sent in the same run. A row's failure stays
        // due for the next run and is logged by the pass that met it.
        try {
            if (\Api\V3\Apps\Android\AndroidIntakeJob::installed($db)) {
                $intake = \Api\V3\Apps\Android\AndroidIntakeJob::runExclusive($db);
                if ($intake === null) {
                    echo 'Android intake: another run holds the lock; skipped<br>';
                } else {
                    $intakeSummary = \Api\V3\Apps\Android\AndroidIntakeJob::summary($intake);
                    echo nl2br(htmlspecialchars($intakeSummary, ENT_QUOTES)) . '<br>';
                    $failedInstalls = $intake['integrity']['failed'] + $intake['settle']['failed'];
                    if ($failedInstalls > 0) {
                        error_log('Android intake: ' . $failedInstalls . ' install(s) failed; ' . $intakeSummary);
                    }
                }
            }
        } catch (\Throwable $e) {
            error_log('Android intake failed: ' . $e->getMessage());
        }

        // Traffic-source postbacks for goal outcomes, web and app alike
        // (plan §5.8, §5.10), queued in the notification outbox with the
        // conversions they announce. 202-cronjobs/app-installs.php sends
        // them too; each row is claimed by a compare-and-set on its
        // attempt count, so two senders never send one row. A send's
        // failure is recorded on its row and retried with backoff.
        try {
            $notifications = (new \Prosper202\Notifications\NotificationOutbox(new \Prosper202\Database\Connection($db)))->sendDue(200);
            if ($notifications['sent'] + $notifications['failed'] + $notifications['retrying'] + $notifications['withheld'] > 0) {
                echo 'Traffic-source notifications: ' . (int) $notifications['sent'] . ' sent, ' . (int) $notifications['retrying'] . ' retrying, '
                    . (int) $notifications['failed'] . ' failed, ' . (int) $notifications['withheld'] . ' held back for consent<br>';
            }
        } catch (\Throwable $e) {
            error_log('Notification outbox failed: ' . $e->getMessage());
        }

        // Changes proposed since the last notice, for the users who asked to
        // be told: Slack's joins the queue below, email goes out here.
        try {
            $proposals = \Prosper202\Proposals\ProposalNotices::forInstall($db, $_SERVER, dirname(__DIR__))->sendDue(time());
            if ($proposals > 0) {
                echo 'Proposed-change notices: ' . (int) $proposals . '<br>';
            }
        } catch (\Throwable $e) {
            error_log('Proposed-change notices failed: ' . $e->getMessage());
        }

        // Slack and Telegram notices the pages queued (Prosper202\Notifications\NoticeQueue),
        // through the delivery queue and by its retry rules.
        foreach (\Prosper202\Notifications\NoticeQueue::all(new \Prosper202\Database\Connection($db)) as $noticeQueue) {
            try {
                $notices = $noticeQueue->sendDue(200);
                if ($notices['sent'] + $notices['failed'] + $notices['retrying'] > 0) {
                    echo $noticeQueue::SERVICE . ' notices: ' . (int) $notices['sent'] . ' sent, '
                        . (int) $notices['retrying'] . ' retrying, ' . (int) $notices['failed'] . ' given up on<br>';
                }
            } catch (\Throwable $e) {
                error_log($noticeQueue::SERVICE . ' notice queue failed: ' . $e->getMessage());
            }
        }

        WorkOutPixelValues();

        // IPQualityScore fraud scoring for the accounts that saved a key
        // (Prosper202\Fraud\IpqsScoring): the minute's new clicks, under its
        // own budget and lookup cap. A failed lookup is recorded on the
        // account's row and retried with backoff; only a database error
        // lands here, and the next run starts where this one saved.
        try {
            $ipqsScoring = new \Prosper202\Fraud\IpqsScoring(
                new \Prosper202\Database\Connection($db),
                new \Prosper202\Fraud\IpqsClient()
            );
            $ipqs = $ipqsScoring->run(time() + \Prosper202\Fraud\IpqsScoring::RUN_SECONDS);
            if ($ipqs['lookups'] + $ipqs['filtered'] + $ipqs['failed'] > 0) {
                echo 'IPQualityScore: ' . (int) $ipqs['clicks'] . ' click(s) scored, ' . (int) $ipqs['lookups']
                    . ' lookup(s), ' . (int) $ipqs['filtered'] . ' filtered, ' . (int) $ipqs['failed']
                    . ' account(s) failed<br>';
            }
        } catch (\Throwable $e) {
            error_log('IPQualityScore scoring failed: ' . $e->getMessage());
        }

        // After an upgrade, the extensions made for another version are
        // stopped, before the events below reach them.
        try {
            $swept = \Prosper202\Extension\CompatibilitySweep::forInstall(new \Prosper202\Database\Connection($db))->run(time());
            if ($swept['quarantined'] + $swept['restored'] + $swept['failed'] > 0) {
                echo 'Extensions: ' . (int) $swept['quarantined'] . ' stopped, ' . (int) $swept['restored'] . ' started again, '
                    . (int) $swept['failed'] . ' could not be checked<br>';
            }
        } catch (\Throwable $e) {
            error_log('The extension compatibility check failed: ' . $e->getMessage());
        }

        // LTV webhooks, the Landing Page Optimizer's pairing among them:
        // the deliveries the /ltv writes queued (202-cronjobs/ltv_webhooks.php
        // is the same run on its own; the dispatcher's named lock keeps the
        // two from overlapping, and each delivery is claimed before it is
        // sent). Last, under its own budget: a receiver that times out ends
        // the run, not the jobs above. A delivery's failure is recorded on
        // its row and retried with backoff; only a database error lands here.
        try {
            $ltvWebhooks = \Prosper202\Ltv\WebhookDispatcher::runExclusive(
                new \Prosper202\Database\Connection($db),
                time() + \Prosper202\Ltv\WebhookDispatcher::RUN_SECONDS
            );
            if ($ltvWebhooks === null) {
                echo 'LTV webhooks: another run holds the lock; skipped<br>';
            } elseif (\Prosper202\Ltv\WebhookDispatcher::didWork($ltvWebhooks)) {
                $ltvSummary = \Prosper202\Ltv\WebhookDispatcher::summary($ltvWebhooks);
                echo 'LTV webhooks: ' . htmlspecialchars($ltvSummary, ENT_QUOTES) . '<br>';
            }
        } catch (\Throwable $e) {
            error_log('LTV webhooks failed: ' . $e->getMessage());
        }

        // Destinations: the conversions queued for the account's ad
        // platforms (Prosper202\Destinations), under their own budget. Each
        // row is claimed before it is sent; a failure is recorded on its row.
        try {
            $destinations = (new \Prosper202\Destinations\DestinationQueue(new \Prosper202\Database\Connection($db)))
                ->sendDue(200, \Prosper202\Destinations\DestinationQueue::RUN_SECONDS);
            if (array_sum($destinations) > 0) {
                echo 'Destinations: ' . (int) $destinations['sent'] . ' sent, ' . (int) $destinations['retrying'] . ' retrying, '
                    . (int) $destinations['failed'] . ' failed, ' . (int) $destinations['withheld'] . ' withheld<br>';
            }
        } catch (\Throwable $e) {
            error_log('Destinations failed: ' . $e->getMessage());
        }

        // The Data Manager API says later whether it counted what it took.
        try {
            $verdicts = (new \Prosper202\Destinations\DestinationVerdicts(new \Prosper202\Database\Connection($db)))->checkDue(200);
            if (array_sum($verdicts) > 0) {
                echo 'Google Ads said: ' . (int) $verdicts['counted'] . ' counted, ' . (int) $verdicts['retrying'] . ' retrying, '
                    . (int) $verdicts['failed'] . ' failed, ' . (int) $verdicts['undecided'] . ' undecided<br>';
            }
        } catch (\Throwable $e) {
            error_log('Asking Google about sent conversions failed: ' . $e->getMessage());
        }

        echo 'Done<br>';
        ob_flush();
        flush();
        return true;
    } else {
        return false;
    }
}

/**
 * Automatic deletion of click data older than user 1's
 * user_auto_database_optimization_days (0 keeps everything). The deleting is
 * Prosper202\Click\ClickRetention's, shared with ClearOldClicks(): every
 * click whose rows are all older than the cutoff, from every click table,
 * with the attribution rollup's hours marked in the same transactions. A
 * backlog drains over the following runs.
 */
function AutoOptimizeDatabase()
{
    try {
        $retention = new \Prosper202\Click\ClickRetention(new \Prosper202\Database\Connection(getDatabaseConnection()));
        $report = $retention->runAutomatic(time() + \Prosper202\Click\ClickRetention::RUN_SECONDS);
        if ($report['days'] > 0 && $report['batches'] > 0) {
            echo ' Auto DB Delete: ' . (int) $report['clicks'] . ' click(s) older than ' . date('Y-m-d', (int) $report['cutoff']) . ' deleted'
                . ($report['complete'] ? '' : ', more next run') . '<br>';
            flushOutput();
        }
    } catch (\Throwable $e) {
        // Nothing half-done: each batch is one transaction.
        error_log('AutoOptimizeDatabase: ' . $e->getMessage());
    }
}

/**
 * The one-off deletion scheduled on user 1's preferences (by the page or
 * POST /system/retention/delete-before): every click all of whose rows are
 * older than user_delete_data_before — or, for an id an earlier version
 * stored in user_delete_data_clickid, every click below it — through
 * ClickRetention as above. Slack hears once, from the run that deletes the
 * last of it.
 */
function ClearOldClicks()
{
    try {
        $db = getDatabaseConnection();
        $retention = new \Prosper202\Click\ClickRetention(new \Prosper202\Database\Connection($db));
        $report = $retention->runScheduled(time() + \Prosper202\Click\ClickRetention::RUN_SECONDS);
        if (($report['before'] === null && $report['marker'] === null) || $report['batches'] === 0) {
            return;
        }
        $what = $report['before'] !== null
            ? 'from before ' . date('Y-m-d H:i T', (int) $report['before'])
            : 'below click ' . (int) $report['marker'];
        echo ' Clear Old Clicks: ' . (int) $report['clicks'] . ' click(s) ' . $what . ' deleted'
            . ($report['complete'] ? '' : ', more next run') . '<br>';
        flushOutput();
        if (!$report['complete']) {
            return;
        }
    } catch (\Throwable $e) {
        error_log('ClearOldClicks: ' . $e->getMessage());
        return;
    }

    try {
        // Account 1's, as the setting is: queued, and sent by the minute's tier.
        $slack = class_exists('Slack') ? Slack::forAccount($db, 1) : null;
        if ($slack !== null) {
            if ($report['before'] !== null) {
                $date = date('Y-m-d', (int) $report['before']);
            } else {
                // The day an id was scheduled from: the marker's click,
                // which that deletion keeps.
                $day = $db->query('SELECT click_time FROM 202_clicks WHERE click_id = ' . (int) $report['marker'] . ' LIMIT 1');
                $dayRow = null;
                if ($day === false) {
                    // Named by the click instead, which is what the setting held.
                    error_log('ClearOldClicks: the marker click could not be read: '
                        . p202FailedQueryMessage($db->errno, $db->error) . ' [errno ' . $db->errno . ']');
                } else {
                    $dayRow = $day->fetch_assoc();
                }
                $date = is_array($dayRow) ? date('Y-m-d', (int) $dayRow['click_time']) : 'click ' . (int) $report['marker'];
            }
            $slack->push('click_data_deleted', [
                'user' => 'cron',
                'date' => $date,
            ]);
        }
    } catch (\Throwable $e) {
        error_log('ClearOldClicks: the notice of it failed - ' . $e->getMessage());
    }
}

// End the output buffer properly
if (ob_get_level()) {
    ob_end_flush();
}
