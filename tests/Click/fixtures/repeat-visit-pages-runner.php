<?php

/**
 * The totals the report pages draw for the signed-in account, from the
 * scratch database, in a process of its own: the pages' engine and form read
 * the connection from the DB class, which connect.php makes from a
 * 202-config.php. Here DB is a stand-in that hands back the scratch
 * connection. For RepeatVisitReportPagesIntegrationTest.
 *
 * argv: <user id> <show> <from> <to> ['groups']
 * env:  P202_TEST_DB_HOST/PORT/USER/PASS/NAME
 * Prints each page's totals as JSON: the engine's from the data its row
 * reader is handed, Group Overview's from its form, the Visitors list's count.
 * With 'groups', Group Overview's rows instead, by level and the row's key.
 */

declare(strict_types=1);

// A checkout served as the web root serves tests/ too (TestScriptsAreNotServedTest).
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

[, $user, $show, $from, $to, $only] = $argv + array_fill(0, 6, '');
$root = dirname(__DIR__, 3);
require $root . '/vendor/autoload.php';
require $root . '/202-config/mysql-error-args.php';

mysqli_report(MYSQLI_REPORT_OFF);
$db = new mysqli(
    (string) getenv('P202_TEST_DB_HOST'),
    (string) getenv('P202_TEST_DB_USER'),
    (string) getenv('P202_TEST_DB_PASS'),
    (string) getenv('P202_TEST_DB_NAME'),
    (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
);
if ($db->connect_errno !== 0 || $db->query("SET SESSION sql_mode = ''") === false) {
    fwrite(STDERR, "could not connect to the scratch database\n");
    exit(2);
}
$standIn = new class {
    public static ?mysqli $connection = null;

    public static function getInstance(): self
    {
        return new self();
    }

    public function getConnection(): ?mysqli
    {
        return self::$connection;
    }
};
$standIn::$connection = $db;
class_alias($standIn::class, 'DB');
$GLOBALS['db'] = $db;
require $root . '/202-config/functions-shared.php';
require $root . '/202-config/functions-tracking202.php';
require $root . '/202-config/class-dataengine.php';
require $root . '/202-config/ReportSummaryForm.class.php';

$_SESSION = ['user_id' => $user, 'user_own_id' => $user, 'user_timezone' => 'UTC'];
date_default_timezone_set('UTC');
if ($db->query("UPDATE 202_users_pref SET user_pref_show = '" . $db->real_escape_string($show) . "' WHERE user_id = " . (int) $user) === false) {
    fwrite(STDERR, $db->error . "\n");
    exit(2);
}
$prefs = $db->query('SELECT * FROM 202_users_pref WHERE user_id = ' . (int) $user)->fetch_assoc();
$number = static fn (mixed $v): float => (float) preg_replace('/[^0-9.\-]/', '', html_entity_decode((string) $v));

$out = $groups = [];
foreach ($only === 'groups' ? [] : ['ip', 'breakdown', 'hourly', 'weekly', 'campaignOverview'] as $type) {
    $rows = (new DataEngine())->getReportData($type, $from, $to, false);
    $out[$type] = $rows[array_key_last($rows)];
}
if ($only !== 'groups') {
    $engine = new DataEngine();
    $engine->prepareAccountOverview((int) $from, (int) $to);
    $rows = $engine->getReportData('campaignOverview', $from, $to, false);
    $out['prepared campaignOverview'] = $rows[array_key_last($rows)];
}
foreach ($out as $type => $row) {
    $out[$type] = [
        'clicks' => $number($row['total_clicks'] ?? $row['clicks'] ?? 'x'),
        'leads' => $number($row['total_leads'] ?? $row['leads'] ?? 'x'),
        'income' => $number($row['total_income'] ?? $row['income'] ?? 'x'),
        'cost' => $number($row['total_cost'] ?? $row['cost'] ?? 'x'),
    ];
}

$levels = ['CAMPAIGN', 'KEYWORD', 'TRANSACTIONS', 'GOAL_SOURCE', 'MATCH_METHOD'];
foreach ($levels as $level) {
    $constant = 'ReportBasicForm::DETAIL_LEVEL_' . $level;
    $form = new ReportSummaryForm();
    $form->setDetails([constant($constant)]);
    $form->setDetailsSort([ReportBasicForm::SORT_NAME]);
    $form->setDisplayType([ReportBasicForm::DISPLAY_TYPE_TABLE]);
    $form->setStartTime((int) $from);
    $form->setEndTime((int) $to);
    $rows = $db->query($form->getQuery($user, $prefs));
    if (!$rows instanceof mysqli_result) {
        fwrite(STDERR, $level . ': ' . $db->error . "\n");
        exit(2);
    }
    $sum = ['clicks' => 0.0, 'leads' => 0.0, 'income' => 0.0, 'cost' => 0.0];
    $key = ReportSummaryForm::translateDetailKeyById(constant($constant));
    foreach ($rows->fetch_all(MYSQLI_ASSOC) as $row) {
        foreach (array_keys($sum) as $k) {
            $sum[$k] += (float) $row[$k];
            $groups[$level][(string) $row[$key]][$k] = (float) $row[$k];
        }
        foreach (Prosper202\DataEngine\ClickCurrencies::others($row) as $other) {
            $groups[$level][(string) $row[$key]][$other['currency'] ?? 'none'] = [$other['conversions'], (float) $other['amount']];
        }
    }
    $out['group ' . $level] = $sum;
}

if ($only === 'groups') {
    echo json_encode($groups, JSON_THROW_ON_ERROR);
    exit;
}

$breakdown = (new Tracking202\Report\RotatorBreakdown($db))->rotators((int) $user, (int) $from, (int) $to, $show);
$t = $breakdown[0]['totals'];
$out['rotator breakdown'] = array_map('floatval', array_intersect_key($t, ['clicks' => 1, 'leads' => 1, 'income' => 1, 'cost' => 1]));

$_POST = $_GET = [];
$list = query('SELECT 2c.click_id FROM 202_dataengine AS 2c', '2c', false, null, null, null, 0, null, null);
$listed = $db->query($list['click_sql']);
$out['visitors'] = ['count' => (int) $list['rows'], 'listed' => $listed instanceof mysqli_result ? $listed->num_rows : $db->error];

echo json_encode($out, JSON_THROW_ON_ERROR);
