<?php

/**
 * Analyze › Geo Confidence: how sure each country's, region's or city's
 * cost per sale (or return on spend) is, what to do about each location, and
 * lists to paste into Google Ads, Microsoft Advertising and platforms without
 * location bids.
 *
 * The figures are GET /reports/geo's, from the same controller, over the
 * window the other Analyze reports share (read and stored as publishers.php
 * does it). The target and the bid cap are read by the controller, which
 * refuses a malformed one with a sentence naming it.
 */

declare(strict_types=1);

use Api\V3\Controllers\ReportsController;
use Api\V3\Exception\ValidationException;
use Tracking202\Analyze\AnalyzeReportController;
use Tracking202\Report\ReportFilterInput;
use Tracking202\Report\ReportPrefsStore;

$rootPath = dirname(__DIR__, 2);
include_once $rootPath . '/202-config/connect.php';
require_once __DIR__ . '/AnalyzeReportController.php';

AUTH::require_user();
AUTH::require_permissions('access_to_campaign_data');
AUTH::set_timezone($_SESSION['user_timezone']);

$store = new ReportPrefsStore($db);
$userId = (int) $_SESSION['user_id'];
$input = ReportFilterInput::fromQuery($_GET, []);
// Only the window is read by the shared store; this page's own fields are read below.
$errors = array_diff_key($input->errors, ['page' => true, 'order' => true]);
if ($input->speaks && $errors === []) {
    $errors = $store->save($userId, [], $input->window);
}

$time = grab_timeframe();
$window = AnalyzeReportController::windowOf($time);
$rangeSpec = ['range' => $window['range'], 'from' => $window['from'], 'to' => $window['to']];
if (isset($errors['range'])) {
    $rangeSpec['error'] = $errors['range'];
}

$levels = ['country' => 'Countries', 'region' => 'Regions', 'city' => 'Cities'];
$levelNames = ['country' => 'Country', 'region' => 'Region', 'city' => 'City'];
$metrics = ['cpa' => 'Cost per sale', 'roas' => 'Return on spend'];
$text = static fn (string $name): string => isset($_GET[$name]) && is_string($_GET[$name]) ? trim($_GET[$name]) : '';
$asked = [
    'level' => $text('level'),
    'metric' => $text('metric'),
    'target' => $text('target'),
    'max_increase' => $text('max_increase'),
];
$level = $asked['level'] === '' ? 'country' : $asked['level'];
$metric = $asked['metric'] === '' ? 'cpa' : $asked['metric'];

$base = rtrim(get_absolute_url(), '/');
$self = $base . '/tracking202/analyze/geo_confidence.php';
$e = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

$accountId = (int) ($_SESSION['user_own_id'] ?? 0);
$report = null;
$fieldErrors = [];
$currency = 'USD';
try {
    $reports = new ReportsController($db, $accountId);
    $currency = $reports->accountCurrency();
    $report = $reports->geo(array_filter([
        'time_from' => (string) $time['from'],
        'time_to' => (string) $time['to'],
    ] + $asked, static fn (string $v): bool => $v !== ''));
} catch (ValidationException $invalid) {
    $fieldErrors = $invalid->getFieldErrors() ?: ['level' => $invalid->getMessage()];
} catch (\Throwable $failure) {
    error_log('Analyze geo confidence report failed: ' . $failure->getMessage());
    $report = null;
}
$money = static fn (float $amount): string => $e(dollar_format($amount, $currency));
$unplacedLine = static function (array $unplaced) use ($money): string {
    $clicks = (int) $unplaced['total_clicks'];
    $sales = (int) $unplaced['total_leads'];

    return 'Traffic GeoIP could not place (' . number_format($clicks) . ($clicks === 1 ? ' click, ' : ' clicks, ')
        . $money((float) $unplaced['total_cost']) . ' spend, ' . number_format($sales) . ($sales === 1 ? ' sale' : ' sales')
        . ') is left out: no ad platform can target it.';
};
// Rounded toward 50%: a chance short of a verdict's 80% (or past its 20%)
// never shows as reaching it.
$percent = static fn (float $fraction): string => number_format(
    $fraction >= 0.5 ? floor($fraction * 100 + 1e-9) : ceil($fraction * 100 - 1e-9)
) . '%';
$floorsNote = 'Nothing is called before your account has 10 sales'
    . ($metric === 'roas'
        ? ', and a location needs 10 sales of its own to be scaled on return: until then'
            . ' one large sale is not read as its sale value, and its sales count in your'
            . ' target at your average'
        : '')
    . '.';
$figure = static fn (?float $v): string => $v === null ? '' : ($metric === 'cpa' ? $money($v) : number_format($v, 2) . 'x');

$filters = [
    [
        'name' => 'level',
        'label' => 'Judge',
        'type' => 'select',
        'value' => $level,
        'options' => $levels,
        'any' => null,
        'default' => 'country',
        'error' => $fieldErrors['level'] ?? '',
    ],
    [
        'name' => 'metric',
        'label' => 'By',
        'type' => 'select',
        'value' => $metric,
        'options' => $metrics,
        'any' => null,
        'default' => 'cpa',
        'error' => $fieldErrors['metric'] ?? '',
    ],
    [
        'name' => 'target',
        'label' => 'Target',
        'type' => 'text',
        'value' => $asked['target'],
        'placeholder' => "your account's own",
        'hint' => 'The cost per sale to beat, or for return on spend the income each dollar of cost must earn (2 means twice the cost).',
        'error' => $fieldErrors['target'] ?? '',
        'advanced' => true,
    ],
    [
        'name' => 'max_increase',
        'label' => 'Largest bid increase (%)',
        'type' => 'text',
        'value' => $asked['max_increase'],
        'placeholder' => '50',
        'hint' => 'How far a sure winner\'s bid may rise, 10 to 300.',
        'error' => $fieldErrors['max_increase'] ?? '',
        'advanced' => true,
    ],
];

$classLabels = [
    'scale' => 'Scale', 'keep' => 'Keep', 'early' => 'Too early', 'pull' => 'Pull back', 'exclude' => 'Exclude',
];
$classTone = [
    'scale' => 'text-success-emphasis', 'keep' => 'text-secondary', 'early' => 'text-secondary',
    'pull' => 'text-warning-emphasis', 'exclude' => 'text-danger-emphasis',
];
$bidText = static function (array $row): string {
    $adjustment = (float) $row['bid_adjustment'];
    if ($adjustment == 0.0) {
        return '';
    }

    return ($adjustment > 0 ? '+' : '-') . number_format(abs($adjustment) * 100) . '%';
};
$exportTitles = [
    'google_ads' => ['Google Ads', 'Location bid adjustments: paste into Locations, then Edit, Upload.'],
    'microsoft_ads' => ['Microsoft Advertising', 'Location bid adjustments: paste into Locations, then Bulk edit.'],
    'exclusions' => ['Locations to exclude', 'Paste into each campaign\'s excluded locations.'],
    'budget_moves' => ['Budget moves', 'For Meta, TikTok and other platforms without location bids.'],
];

template_top('Geo Confidence');
?>

<div class="p202-page-header">
    <div class="p202-page-header__icon"><i class="bi bi-globe2"></i></div>
    <div class="p202-page-header__text">
        <h1 class="p202-page-header__title">Geo Confidence</h1>
        <p class="p202-page-header__desc">How sure each country's, region's or city's results are, judged on your own sales, and which to scale, pull back or exclude.</p>
    </div>
</div>

<?php if ($errors !== []) {
    echo p202_flash('bad', 'The range was not applied: ' . implode(' ', $errors) . ' The report still shows your previous range.');
} ?>
<?php if ($fieldErrors !== []) {
    $fieldLabels = array_column($filters, 'label', 'name');
    echo p202_flash('bad', 'The report was not run. ' . implode(' ', array_map(
        static fn (string $f, string $m): string => ($fieldLabels[$f] ?? $f) . ': ' . rtrim($m, '.') . '.',
        array_keys($fieldErrors),
        $fieldErrors
    )));
} ?>

<?php echo p202_report_filter_bar([
    'action' => $self,
    'id' => 'geo',
    'range' => $rangeSpec,
    'filters' => $filters,
    'note' => 'Judged against your account\'s own cost per sale unless you set a target. A location is called only when it is 80% sure or more to beat or miss it by 5%.',
]); ?>

<?php if ($fieldErrors === [] && $report === null) { ?>
    <?php echo p202_flash('bad', 'The report could not be read. Try again in a moment; if it keeps happening, the server log says why.'); ?>
<?php } elseif ($fieldErrors !== []) {
    // The flash above says what to change; the form keeps what was typed.
} elseif ($report['data'] === []) { ?>
    <div class="p202-empty">
        <i class="bi bi-inbox p202-empty__icon"></i>
        <strong class="p202-empty__title">No located traffic in this range</strong>
        <div>No <?php echo $e(strtolower($levels[$report['level']])); ?> had cost or sales<?php echo $report['unplaced']['locations'] > 0 ? ' that GeoIP could place' : ''; ?>.</div>
        <?php if ($report['unplaced']['locations'] > 0) { ?><div><?php echo $unplacedLine($report['unplaced']); ?></div><?php } ?>
    </div>
<?php } else {
    if (!$report['judged']) {
        echo p202_flash('info', 'Listed but not judged: ' . (string) $report['not_judged_because']);
    } else {
        $model = $report['model'];
        $classes = $report['totals']['classes']; ?>
        <div class="p202-tiles mb-3">
            <div class="p202-tile is-muted">
                <div class="p202-tile__label">Target</div>
                <div class="p202-tile__value"><?php echo $metric === 'cpa' ? $money((float) $model['target']) : $e(number_format((float) $model['target'], 2) . 'x'); ?></div>
                <div class="p202-tile__sub"><?php echo $model['target_set'] ? 'as set' : "your account's own"; ?></div>
            </div>
            <div class="p202-tile<?php echo $classes['scale']['locations'] > 0 ? ' is-good' : ''; ?>">
                <div class="p202-tile__label">Scale</div>
                <div class="p202-tile__value"><?php echo number_format((int) $classes['scale']['locations']); ?></div>
                <div class="p202-tile__sub"><?php echo $money((float) $classes['scale']['cost']); ?> spend, each 80% sure or more to beat the target by 5%</div>
            </div>
            <div class="p202-tile<?php echo $report['totals']['pull_and_exclude_cost'] > 0 ? ' is-bad' : ''; ?>">
                <div class="p202-tile__label">Pull back or exclude</div>
                <div class="p202-tile__value"><?php echo number_format((int) $classes['pull']['locations'] + (int) $classes['exclude']['locations']); ?></div>
                <div class="p202-tile__sub"><?php echo $money((float) $report['totals']['pull_and_exclude_cost']); ?> spend, <?php echo $money((float) $report['totals']['pull_and_exclude_not_earning']); ?> of it not earning</div>
            </div>
            <div class="p202-tile is-muted">
                <div class="p202-tile__label">Too early</div>
                <div class="p202-tile__value"><?php echo number_format((int) $classes['early']['locations']); ?></div>
                <div class="p202-tile__sub"><?php echo $money((float) $classes['early']['cost']); ?> spend</div>
            </div>
        </div>
    <?php } ?>

    <div class="p202-table-wrap">
        <table class="table table-hover p202-table" id="geo-table">
            <caption class="visually-hidden">Each location and what to do about it, the ones to scale first</caption>
            <thead>
                <tr>
                    <th scope="col"><?php echo $e($levelNames[$report['level']]); ?></th>
                    <th scope="col">Do</th>
                    <th scope="col" class="num">Bid</th>
                    <th scope="col" class="num">Chance it beats the target</th>
                    <th scope="col" class="num">Likely <?php echo $metric === 'cpa' ? 'cost per sale' : 'return'; ?></th>
                    <th scope="col" class="num">Range</th>
                    <th scope="col" class="num">Seen</th>
                    <th scope="col" class="num">Cost</th>
                    <th scope="col" class="num">Sales</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($report['data'] as $row) { ?>
                    <tr>
                        <td><?php echo $e($row['location']); ?></td>
                        <td><?php if ($row['class'] !== null) { ?><span class="<?php echo $classTone[$row['class']]; ?>"><?php echo $e($classLabels[$row['class']]); ?></span><?php } ?></td>
                        <td class="num"><?php echo $row['class'] === null ? '' : $e($bidText($row)); ?></td>
                        <td class="num"><?php echo $row['chance_beats_target'] === null ? '' : $percent((float) $row['chance_beats_target']); ?></td>
                        <td class="num"><?php echo $figure($row['estimate'] === null ? null : (float) $row['estimate']); ?></td>
                        <td class="num"><?php echo $row['estimate_low'] === null ? '' : $figure((float) $row['estimate_low']) . ' &ndash; ' . $figure((float) $row['estimate_high']); ?></td>
                        <td class="num"><?php echo $figure($row['seen'] === null ? null : (float) $row['seen']); ?></td>
                        <td class="num"><?php echo $money((float) $row['total_cost']); ?></td>
                        <td class="num"><?php echo number_format((float) $row['total_leads']); ?></td>
                    </tr>
                <?php } ?>
            </tbody>
        </table>
    </div>
    <?php if ($report['judged'] || $report['unplaced']['locations'] > 0) { ?><p class="form-text"><?php if ($report['judged']) { ?>Each location starts from your account's average and its own sales move it, so a few lucky sales are not called a winner. Range is the 10th to 90th percentile. Scale and Pull back are 80% sure or more to beat or miss the target by 5%, half the smallest bid change, so a Keep can show 80% or more: likely ahead, by less than a bid change is worth. Exclude is 90% sure with enough seen. <?php echo $e($floorsNote); ?><?php } ?><?php if ($report['unplaced']['locations'] > 0) { ?> <?php echo $unplacedLine($report['unplaced']); ?><?php } ?></p><?php } ?>

    <?php
    $accountSales = $report['judged'] ? (float) $report['model']['account_sales'] : 0.0;
    $salesNeeded = $report['judged'] ? (int) $report['model']['min_account_sales'] : 0;
    if ($accountSales < $salesNeeded) {
        ?>
        <p class="form-text">Every location is Too early: your account has
            <?php echo $e(number_format($accountSales)); ?> of the
            <?php echo $salesNeeded; ?> sales it needs before any is called.</p>
        <?php
    }
    ?>

    <?php if ($report['judged'] && (int) $report['totals']['no_cost']['locations'] > 0) { ?>
        <p class="form-text">A location with no cost recorded is Too early: nothing says what a sale costs
            there, so it is left out of your average too.</p>
    <?php } ?>

    <?php $lists = array_filter($report['exports'], static fn (?string $t): bool => $t !== null);
    if ($lists !== []) { ?>
        <h2 class="h5 mt-4">Paste into your ad platforms</h2>
        <div class="row g-3">
            <?php foreach ($lists as $key => $list) {
                [$title, $where] = $exportTitles[$key]; ?>
                <div class="col-lg-6">
                    <div class="p202-panel">
                        <div class="p202-panel__head"><h3 class="p202-panel__title"><?php echo $e($title); ?></h3></div>
                        <div class="p202-panel__body">
                            <div class="d-flex justify-content-between align-items-center gap-2">
                                <div class="form-text"><?php echo $e($where); ?></div>
                                <button type="button" class="btn btn-secondary btn-sm p202-copy" data-p202-copy="<?php echo $e($list); ?>"><i class="bi bi-clipboard"></i> Copy</button>
                            </div>
                            <textarea class="form-control form-control-sm font-monospace" rows="<?php echo min(8, max(2, substr_count($list, "\n") + 1)); ?>" readonly aria-label="<?php echo $e($title); ?>"><?php echo $e($list); ?></textarea>
                        </div>
                    </div>
                </div>
            <?php } ?>
        </div>
    <?php } ?>
<?php } ?>

<?php template_bottom();
