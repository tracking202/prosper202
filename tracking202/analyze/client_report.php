<?php

/**
 * Analyze › Client Report: a write-up of a date range for a client or a
 * manager, in plain sentences. What happened against the window before, why,
 * which campaigns drove it, what is worth knowing (days with spend and no
 * conversions, a fading second half) and what to do next, with the key
 * figures and a table by campaign. Copied as text, downloaded as HTML or
 * text, or opened for printing to PDF.
 *
 * The report is GET /reports/client's, from the same controller. A range
 * named in the URL is the one the other Analyze reports share (read and
 * stored as publishers.php does it); with none, the page opens on last month,
 * whole, without storing it, and on the last 30 days when last month
 * recorded nothing. It counts the clicks the Overview does: real ones when
 * the account's Show is set to real, every click otherwise. Campaign,
 * traffic source account and the report's own options come from this page's
 * URL and are not stored: the URL is the report.
 */

declare(strict_types=1);

use Api\V3\Controllers\ReportsController;
use Api\V3\Exception\ValidationException;
use Prosper202\Report\ClientReport\ClientReportHtml;
use Tracking202\Analyze\AnalyzeReportController;
use Tracking202\Report\ReportFilterInput;
use Tracking202\Report\ReportPrefsStore;
use Tracking202\Report\ReportWindow;

$rootPath = dirname(__DIR__, 2);
include_once $rootPath . '/202-config/connect.php';
require_once __DIR__ . '/AnalyzeReportController.php';

AUTH::require_user();
AUTH::require_permissions('access_to_campaign_data');
AUTH::set_timezone($_SESSION['user_timezone']);

$store = new ReportPrefsStore($db);
$userId = (int) $_SESSION['user_id'];
$input = ReportFilterInput::fromQuery($_GET, []);
// Only the window is read here; a stray `page` or `order` neither holds it back nor is blamed for it.
$errors = array_diff_key($input->errors, ['page' => true, 'order' => true]);
if ($input->speaks && $errors === []) {
    $errors = $store->save($userId, [], $input->window);
}

// A URL that names no range opens on last month, whole: a client report
// is read a month at a time, and the shared range (often today) is not one.
$defaulted = $input->window === null && !isset($errors['range']);
$openOn = static fn (string $range): array => ['user_pref_time_predefined' => $range]
    + ReportWindow::preset($range, date_default_timezone_get(), time());
$time = $defaulted ? $openOn('lastmonth') : grab_timeframe();
$window = AnalyzeReportController::windowOf($time);
$rangeSpec = ['range' => $window['range'], 'from' => $window['from'], 'to' => $window['to']];
if (isset($errors['range'])) {
    $rangeSpec['error'] = $errors['range'];
}

$base = rtrim(get_absolute_url(), '/');
$self = $base . '/tracking202/analyze/client_report.php';
$e = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

// This page's own fields, handed to the report as given: it reads each one
// strictly and names the field it refuses (ClientReportOptions, ReportFilter).
$own = ['aff_campaign_id', 'ppc_account_id', 'goal', 'target', 'client', 'prepared_by', 'conversion_word'];
$asked = [];
foreach ($own as $field) {
    if (array_key_exists($field, $_GET) && $_GET[$field] !== '') {
        $asked[$field] = $_GET[$field];
    }
}
$shown = static fn (string $field): string => is_string($asked[$field] ?? null) ? $asked[$field] : '';

$output = array_key_exists('output', $_GET) ? $_GET['output'] : '';
$outputs = ['', 'html', 'text', 'print'];
$outputError = in_array($output, $outputs, true) ? null : 'That is not a way to open the report; choose Download HTML, Download text or Print.';

// The window as the API names it: a preset by its name, so the one before it
// is the same preset a unit back; dates as whole days in the account's zone.
$windowParams = null;
if ($window['range'] === ReportFilterInput::RANGE_CUSTOM) {
    if ($window['from'] !== '' && $window['to'] !== '') {
        $windowParams = ['time_from' => $window['from'], 'time_to' => $window['to']];
    }
} elseif ($window['range'] !== 'alltime') {
    $windowParams = ['period' => $window['range']];
}

// Which clicks: the ones the Overview counts under the account's Show
// setting. The report can say "real" or "all"; a Show that keeps only
// filtered clicks or only converted ones is no client report, so it counts
// every click and says so.
$showPref = 'all';
try {
    $showPref = ReportPrefsStore::valuesFromRow($store->load($userId), ['user_pref_show'])['user_pref_show'];
} catch (\Throwable $failure) {
    error_log('Analyze client report show preference failed: ' . $failure->getMessage());
}
$show = $showPref === 'real' ? 'real' : 'all';

// Whose clicks: the signed-in account's, as the other reports read them (DataScope).
$accountId = (int) ($_SESSION['user_own_id'] ?? 0);
$answer = null;
$fieldErrors = [];
$failed = false;
$fellBack = false;
$make = static function (array $windowParams) use ($db, $accountId, $asked, $show): array {
    $controller = new ReportsController($db, $accountId);

    return $controller->clientReport($windowParams + $asked + ['show' => $show, 'html' => '1']);
};
if ($windowParams !== null) {
    try {
        $answer = $make($windowParams);
        if ($defaulted && !$answer['data']['recorded']) {
            $time = $openOn('last30');
            $window = AnalyzeReportController::windowOf($time);
            $rangeSpec = ['range' => $window['range'], 'from' => $window['from'], 'to' => $window['to']];
            $answer = $make(['period' => 'last30']);
            $fellBack = true;
        }
    } catch (ValidationException $refused) {
        $fieldErrors = $refused->getFieldErrors();
    } catch (\Throwable $failure) {
        error_log('Analyze client report failed: ' . $failure->getMessage());
        $failed = true;
    }
}

if ($answer !== null && $outputError === null && $output !== '') {
    $report = $answer['data'];
    $name = 'client-report-' . $report['period_label'];
    $name = trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', strtolower($name)), '-');
    header('X-Content-Type-Options: nosniff');
    if ($output === 'text') {
        header('Content-Type: text/plain; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $name . '.txt"');
        echo $answer['text'];
    } else {
        header('Content-Type: text/html; charset=utf-8');
        if ($output === 'html') {
            header('Content-Disposition: attachment; filename="' . $name . '.html"');
        }
        echo $answer['html'];
    }
    exit;
}

$lists = [];
try {
    $lists = $store->lists($accountId);
} catch (\Throwable $failure) {
    error_log('Analyze client report lists failed: ' . $failure->getMessage());
}

// A range the page chose itself stays out of the links, so following one
// does not store it as the shared range.
$link = static function (string $out) use ($self, $asked, $window, $defaulted): string {
    $query = $defaulted ? [] : ['range' => $window['range']];
    if (!$defaulted && $window['range'] === ReportFilterInput::RANGE_CUSTOM) {
        $query += ['from' => $window['from'], 'to' => $window['to']];
    }
    $query += array_filter($asked, 'is_string') + ['output' => $out];

    return $self . '?' . http_build_query($query);
};

$aside = '';
if ($answer !== null) {
    $aside = '<button type="button" class="btn btn-secondary btn-sm p202-copy" data-p202-copy="' . $e($answer['text']) . '">'
        . '<i class="bi bi-clipboard"></i> Copy text</button> '
        . '<a class="btn btn-secondary btn-sm" href="' . $e($link('html')) . '"><i class="bi bi-filetype-html"></i> Download HTML</a> '
        . '<a class="btn btn-secondary btn-sm" href="' . $e($link('text')) . '"><i class="bi bi-filetype-txt"></i> Download text</a> '
        . '<a class="btn btn-secondary btn-sm" href="' . $e($link('print')) . '" target="_blank" rel="noopener"><i class="bi bi-printer"></i> Print</a>';
}

$filters = [
    ['name' => 'aff_campaign_id', 'label' => 'Campaign', 'type' => 'select', 'any' => 'All campaigns',
        'options' => $lists['aff_campaign_id'] ?? [], 'value' => $shown('aff_campaign_id'), 'error' => $fieldErrors['aff_campaign_id'] ?? ''],
    ['name' => 'goal', 'label' => 'Judge by', 'type' => 'select', 'any' => 'Automatic',
        'options' => ['cpa' => 'Cost per conversion', 'roas' => 'Return on ad spend'], 'value' => $shown('goal'), 'error' => $fieldErrors['goal'] ?? ''],
    ['name' => 'ppc_account_id', 'label' => 'Traffic source account', 'type' => 'select', 'advanced' => true,
        'options' => $lists['ppc_account_id'] ?? [], 'value' => $shown('ppc_account_id'), 'error' => $fieldErrors['ppc_account_id'] ?? ''],
    ['name' => 'target', 'label' => 'Target', 'type' => 'text', 'advanced' => true, 'placeholder' => '25 per conversion, or 2.5x',
        'hint' => 'In the unit of Judge by, which it needs.', 'value' => $shown('target'), 'error' => $fieldErrors['target'] ?? ''],
    ['name' => 'client', 'label' => 'Client name', 'type' => 'text', 'advanced' => true,
        'value' => $shown('client'), 'error' => $fieldErrors['client'] ?? ''],
    ['name' => 'prepared_by', 'label' => 'Prepared by', 'type' => 'text', 'advanced' => true,
        'value' => $shown('prepared_by'), 'error' => $fieldErrors['prepared_by'] ?? ''],
    ['name' => 'conversion_word', 'label' => 'A conversion is called', 'type' => 'text', 'advanced' => true, 'placeholder' => 'conversion',
        'hint' => 'Leads, sales, trials: the word the report uses.', 'value' => $shown('conversion_word'), 'error' => $fieldErrors['conversion_word'] ?? ''],
];
$known = array_column($filters, 'name');
$otherErrors = array_diff_key($fieldErrors, array_flip($known));

template_top('Client Report');
?>

<div class="p202-page-header">
    <div class="p202-page-header__icon"><i class="bi bi-file-earmark-text"></i></div>
    <div class="p202-page-header__text">
        <h1 class="p202-page-header__title">Client Report</h1>
        <p class="p202-page-header__desc">A date range written up for a client or a manager: what happened against the period before, why, and what to do next.</p>
    </div>
</div>

<?php if ($errors !== []) {
    echo p202_flash('bad', 'The range was not applied: ' . implode(' ', $errors) . ' The report still shows your previous range.');
} ?>
<?php if ($fellBack) {
    echo p202_flash('info', 'Last month recorded nothing, so this report covers the last 30 days.');
} ?>
<?php if ($showPref !== 'all' && $showPref !== 'real') {
    echo p202_flash(
        'info',
        'Your reports are set to show only some clicks; a client report counts every click, and says so.'
    );
} ?>
<?php if ($outputError !== null) {
    echo p202_flash('bad', $outputError);
} ?>
<?php if ($otherErrors !== []) {
    echo p202_flash('bad', 'The report was not made: ' . implode(' ', $otherErrors));
} ?>

<?php echo p202_report_filter_bar([
    'action' => $self,
    'id' => 'client-report',
    'range' => $rangeSpec,
    'filters' => $filters,
    'aside' => $aside,
    'note' => 'Compared with the period just before. Opens on last month;'
        . ' a range you choose here is shared with your other reports.',
]); ?>

<?php if ($answer !== null && isset($answer['spend_ledger'])) {
    echo p202_spend_ledger_note($answer['spend_ledger'] + ['currency' => $answer['currency']], \Prosper202\Report\CampaignDataMask::hidden());
} ?>

<?php if ($windowParams === null) { ?>
    <div class="p202-empty">
        <i class="bi bi-calendar-range p202-empty__icon"></i>
        <strong class="p202-empty__title">Choose a range with a start and an end</strong>
        <div>A client report compares a period with the one before it, so it needs dates on both sides. All time has no period before it.</div>
        <div class="p202-empty__action"><a class="btn btn-primary btn-sm" href="<?php echo $e($self . '?range=lastmonth'); ?>">Report on last month</a></div>
    </div>
<?php } elseif ($failed) { ?>
    <?php echo p202_flash('bad', 'The report could not be made. Try again in a moment; if it keeps happening, the server log says why.'); ?>
<?php } elseif ($answer !== null) { ?>
    <iframe class="w-100 border rounded bg-white" height="1100" sandbox title="<?php echo $e(ClientReportHtml::title($answer['data'], ['client' => (string) $answer['client']])); ?>"
        srcdoc="<?php echo $e($answer['html']); ?>"></iframe>
    <p class="form-text">The report reads only totals: no visitor or customer details are in it.
        A change marked &ldquo;could be chance&rdquo; is too small for the traffic behind it to call;
        one marked &ldquo;not final&rdquo; waits for sales still to come from recent clicks.</p>
<?php } ?>

<?php template_bottom();
