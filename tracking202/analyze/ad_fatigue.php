<?php

/**
 * Analyze › Ad Fatigue: which ads are wearing out, how sure that is, when
 * each will cost more per sale than the target, and the day a new ad should
 * be live to replace it.
 *
 * The figures are GET /reports/fatigue's, from the same controller, over the
 * window the other Analyze reports share (read and stored as
 * wasted_spend.php does it). The controller reads `by`, the target and the
 * lead time and refuses a malformed one with a sentence naming it.
 */

declare(strict_types=1);

use Api\V3\Controllers\FatigueController;
use Api\V3\Controllers\FatigueLearningView;
use Api\V3\Exception\ValidationException;
use Prosper202\Report\Fatigue\FatigueModel;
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

$byOptions = [
    '' => 'Best available',
    'Ad platform' => ['ad' => 'Ads (imported spend)'],
    'What the click carried' => [
        'utm_content' => 'utm_content', 'text_ad' => 'Text ads',
        'c1' => 'c1', 'c2' => 'c2', 'c3' => 'c3', 'c4' => 'c4',
    ],
];
// A field sent as a list (?target[]=40) is refused by name, never read as absent (CLAUDE.md #4).
$asked = [];
$askedErrors = [];
foreach (['by', 'target', 'lead'] as $name) {
    $value = $_GET[$name] ?? '';
    if (!is_string($value)) {
        $askedErrors[$name] = 'One value, not a list';
        $value = '';
    }
    $asked[$name] = trim($value);
}

$base = rtrim(get_absolute_url(), '/');
$self = $base . '/tracking202/analyze/ad_fatigue.php';
$e = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

$accountId = (int) ($_SESSION['user_own_id'] ?? 0);
$report = null;
$fieldErrors = $askedErrors;
try {
    if ($askedErrors === []) {
        $report = (new FatigueController($db, $accountId))->fatigue(array_filter([
            'time_from' => (string) $time['from'],
            'time_to' => (string) $time['to'],
        ] + $asked, static fn (string $v): bool => $v !== ''));
    }
} catch (ValidationException $invalid) {
    $fieldErrors = $invalid->getFieldErrors() ?: ['by' => $invalid->getMessage()];
} catch (\Throwable $failure) {
    error_log('Analyze ad fatigue report failed: ' . $failure->getMessage());
    $report = null;
}
$currency = $report['currency'] ?? 'USD';
$money = static fn (?float $amount): string => $amount === null ? '&ndash;' : $e(dollar_format($amount, $currency));
$percent = static fn (?float $share, int $digits = 0): string => $share === null ? '&ndash;'
    : $e(number_format($share * 100, $digits)) . '%';
$signed = static fn (?float $share): string => $share === null ? '&ndash;'
    : ($share > 0 ? '+' : ($share < 0 ? '&minus;' : '')) . $e(number_format(abs($share) * 100, 1)) . '%';
$day = static fn (?string $date): string => $date === null ? '&ndash;'
    : $e(date('M j', (int) strtotime($date . ' 12:00')));

$filters = [
    [
        'name' => 'by',
        'label' => 'Ads are',
        'type' => 'select',
        'value' => $asked['by'],
        'options' => $byOptions,
        'any' => null,
        'error' => $fieldErrors['by'] ?? '',
    ],
    [
        'name' => 'target',
        'label' => 'Target cost per sale',
        'type' => 'text',
        'value' => $asked['target'],
        'placeholder' => 'what a sale brings in',
        'hint' => 'The cost per sale an ad may reach before it should be replaced, in ' . $currency . '.',
        'error' => $fieldErrors['target'] ?? '',
        'advanced' => true,
    ],
    [
        'name' => 'lead',
        'label' => 'Days to get a new ad live',
        'type' => 'text',
        'value' => $asked['lead'],
        'placeholder' => (string) FatigueModel::DEFAULT_LEAD,
        'hint' => 'The new-ad date is this many days before the ad crosses the target.',
        'error' => $fieldErrors['lead'] ?? '',
        'advanced' => true,
    ],
];
// Every other field the controller refused names one of these three, or the window.
$fieldLabels = [
    'by' => 'Ads are', 'target' => 'Target cost per sale', 'lead' => 'Days to get a new ad live',
    'time_from' => 'Range', 'time_to' => 'Range',
];

$statusLabels = [
    'worn' => 'Worn out', 'over_target' => 'Over target', 'wearing' => 'Wearing', 'holding' => 'Holding',
    'rising' => 'Rising',
    'thin' => 'Too little data', 'off' => 'Stopped',
];
$statusTone = [
    'worn' => 'text-danger-emphasis', 'over_target' => 'text-danger-emphasis',
    'wearing' => 'text-warning-emphasis', 'holding' => 'text-secondary',
    'rising' => 'text-success-emphasis', 'thin' => 'text-secondary', 'off' => 'text-secondary',
];

template_top('Ad Fatigue');
?>

<div class="p202-page-header">
    <div class="p202-page-header__icon"><i class="bi bi-hourglass-split"></i></div>
    <div class="p202-page-header__text">
        <h1 class="p202-page-header__title">Ad Fatigue</h1>
        <p class="p202-page-header__desc">Which ads are wearing out, how sure that is, when each will cost
            more per sale than your target, and the day a new ad should be live.</p>
    </div>
</div>

<?php if ($errors !== []) {
    echo p202_flash('bad', 'The range was not applied: ' . implode(' ', $errors)
        . ' The report still shows your previous range.');
} ?>
<?php if ($fieldErrors !== []) {
    echo p202_flash('bad', 'The report was not run. ' . implode(' ', array_map(
        static fn (string $f, string $m): string => ($fieldLabels[$f] ?? $f) . ': ' . rtrim($m, '.') . '.',
        array_keys($fieldErrors),
        $fieldErrors
    )));
} ?>

<?php echo p202_report_filter_bar([
    'action' => $self,
    'id' => 'fatigue',
    'range' => $rangeSpec,
    'filters' => $filters,
    'advanced_hint' => 'target and lead time',
    'note' => 'Each ad is judged on its last ' . FatigueModel::WINDOW
        . ' days, the latest counting most. Pick a range of 30 days or more.',
]); ?>

<?php
// Each ad is judged on its last WINDOW days and read against its first days: a shorter range judges less.
// Today is left out by the report (its sales are still coming in).
$rangeEnd = min((int) $time['to'], (int) strtotime('today') - 1);
$rangeDays = max(0, (int) round(($rangeEnd + 1 - (int) $time['from']) / 86400));
if ($fieldErrors === [] && $report !== null && $rangeDays < FatigueModel::WINDOW) {
    echo p202_flash('warn', 'This range holds ' . $rangeDays . ' day' . ($rangeDays === 1 ? '' : 's')
        . '. Each ad is judged on its last ' . FatigueModel::WINDOW
        . ' days and against its launch, so pick Last 30 Days or longer.');
}
?>

<?php if ($fieldErrors === [] && $report === null) { ?>
    <?php echo p202_flash('bad', 'The report could not be read. Try again in a moment;'
        . ' if it keeps happening, the server log says why.'); ?>
<?php } elseif ($fieldErrors !== []) {
    // The flash above says what to change; the form keeps what was typed.
} elseif ($report['data'] === []) { ?>
    <div class="p202-empty">
        <i class="bi bi-inbox p202-empty__icon"></i>
        <strong class="p202-empty__title">No ads in this range</strong>
        <div><?php echo $report['by'] === 'ad'
            ? 'No imported spend has impressions in this range.'
            : 'No click in this range carried a ' . $e($report['by'])
                . ' value. Pick another range, or read ads by what else your clicks carry.'; ?></div>
    </div>
<?php } else {
    $s = $report['summary'];
    $byClicks = $report['by'] !== 'ad';
    $rateLabel = $byClicks ? 'Sales per click' : 'Click rate'; ?>
    <?php if ($report['by_is_default']) { ?>
        <p class="form-text"><?php echo $byClicks
            ? 'Ads are read by the utm_content each click carried, judged on sales per click.'
                . ' Import your ad platform\'s spend to judge them on impressions and click rate.'
            : 'Ads are read from your imported spend, judged on clicks per impression.'; ?></p>
    <?php } ?>
    <?php if (($report['sales_tied'] ?? true) === false) {
        echo p202_flash('info', (string) $report['sales_note']);
    } elseif (isset($report['ads_without_sales'])) {
        $untied = (int) $report['ads_without_sales'];
        echo p202_flash('info', number_format($untied) . ($untied === 1 ? ' ad is' : ' ads are')
            . ' not carried by any click\'s ad_id, so ' . ($untied === 1 ? 'its' : 'their')
            . ' sales and cost per sale are not judged.');
    } ?>
    <?php if (isset($report['sales_settled_note'])) {
        echo p202_flash('info', (string) $report['sales_settled_note']);
    } ?>
    <?php if ($s['all_falling']) {
        echo p202_flash('info', 'Nearly every ad is falling together. That points to the season or the audience'
            . ' more than to any one ad: a new ad may fall the same way.');
    } ?>
    <?php if ($report['truncated']) {
        echo p202_flash('info', 'Only the ' . number_format((int) $report['ads_read'])
            . ' ads with the most traffic are judged.');
    } ?>

    <div class="p202-tiles mb-3">
        <div class="p202-tile<?php echo $s['worn'] > 0 ? ' is-bad' : ''; ?>">
            <div class="p202-tile__label">Worn out</div>
            <div class="p202-tile__value"><?php echo number_format((int) $s['worn']); ?></div>
            <div class="p202-tile__sub">of <?php echo number_format((int) $s['judged']); ?> ads with enough data</div>
        </div>
        <div class="p202-tile">
            <div class="p202-tile__label">Wearing</div>
            <div class="p202-tile__value"><?php echo number_format((int) $s['tired'] - (int) $s['worn']); ?></div>
        </div>
        <div class="p202-tile">
            <div class="p202-tile__label">Spent on them, 7 days</div>
            <div class="p202-tile__value"><?php echo $money($s['spend_tired_7d']); ?></div>
            <div class="p202-tile__sub">of <?php echo $money($s['spend_7d']); ?></div>
        </div>
        <div class="p202-tile<?php echo ($s['wear_cost_7d'] ?? 0) > 0 ? ' is-bad' : ''; ?>">
            <div class="p202-tile__label">Lost to wear, 7 days</div>
            <div class="p202-tile__value"><?php echo $money($s['wear_cost_7d']); ?></div>
            <div class="p202-tile__sub">against each ad's launch rate</div>
        </div>
        <div class="p202-tile<?php echo $s['statuses']['over_target'] > 0 ? ' is-bad' : ''; ?>">
            <div class="p202-tile__label">Over target</div>
            <div class="p202-tile__value"><?php echo number_format((int) $s['statuses']['over_target']); ?></div>
            <div class="p202-tile__sub">surely past the target, not falling</div>
        </div>
        <div class="p202-tile is-muted">
            <div class="p202-tile__label">All ads, a week</div>
            <div class="p202-tile__value"><?php echo $signed($s['account_change_per_week']); ?></div>
            <div class="p202-tile__sub"><?php echo $s['account_chance_falling'] === null
                ? 'too little data' : $percent($s['account_chance_falling']) . ' sure it is falling'; ?></div>
        </div>
    </div>

    <div class="p202-table-wrap">
        <table class="table table-hover p202-table" id="fatigue-table">
            <caption class="visually-hidden">Ads, the most worn first</caption>
            <thead>
                <tr>
                    <th scope="col">Ad</th>
                    <th scope="col">Status</th>
                    <th scope="col" class="num">A week</th>
                    <th scope="col" class="num">Sure</th>
                    <th scope="col" class="num"><?php echo $e($rateLabel); ?> now</th>
                    <th scope="col" class="num">At launch</th>
                    <th scope="col" class="num">Cost per sale now</th>
                    <th scope="col">Over target</th>
                    <th scope="col">New ad live by</th>
                    <th scope="col" class="num">Spend, 7 days</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($report['data'] as $row) {
                    $cross = $row['crosses_target'];
                    if ($cross === null) {
                        $over = '&ndash;';
                    } elseif ($cross['in_days'] === 0) {
                        $over = ($cross['surely'] ?? false) ? 'Already'
                            : '<span title="Its cost per sale now is past the target, but its last 7 days\' sales'
                                . ' could bring it under">Maybe already</span>';
                    } elseif ($cross['in_days'] === null) {
                        $over = 'Not within 90 days';
                    } else {
                        $over = $day($cross['date'])
                            . ' <span class="text-secondary">(' . (int) $cross['in_days'] . ' days)</span>';
                        $learnedCross = $cross['learned'] ?? null;
                        if ($learnedCross !== null) {
                            $over .= ' <span class="text-secondary" title="The range this account\'s past'
                                . ' forecasts came true in">' . (int) $learnedCross['earliest_in_days'] . '&ndash;'
                                . ($learnedCross['latest_in_days'] === null ? 'later' : (int) $learnedCross['latest_in_days'])
                                . ' days</span>';
                        }
                    } ?>
                    <tr>
                        <td><?php echo $e($row['name']); ?><?php if ($row['falling_with_account']) {
                            ?> <span class="text-secondary">&middot; falling with the rest</span><?php
                            } ?></td>
                        <td><span class="<?php echo $statusTone[$row['status']]; ?>"<?php
                            echo $row['why'] === null ? '' : ' title="' . $e($row['why']) . '"'; ?>><?php
                            echo $e($statusLabels[$row['status']]); ?></span></td>
                        <td class="num"><?php echo $signed($row['change_per_week']); ?></td>
                        <td class="num"><?php
                            echo $row['chance_falling'] === null ? '&ndash;' : $percent($row['chance_falling']); ?></td>
                        <td class="num"><?php echo $percent($row['rate_now'], 2); ?></td>
                        <td class="num"><?php echo $percent($row['rate_at_launch'], 2);
                        if ($row['rate_at_launch'] !== null && !$row['launched_in_window']) {
                            ?> <span class="text-secondary" title="It ran before this range: its first 3 days in the range">(range start)</span><?php
                        } ?></td>
                        <td class="num"><?php echo $money($row['cost_per_sale_now']); ?></td>
                        <td><?php echo $over; ?></td>
                        <td><?php echo $day($row['new_ad_live_by']); ?></td>
                        <td class="num"><?php echo $money($row['spend_7d']); ?></td>
                    </tr>
                <?php } ?>
            </tbody>
        </table>
    </div>

    <?php
    $plan = [];
    foreach ($report['data'] as $row) {
        if ($row['new_ad_live_by'] !== null) {
            $plan[] = $row['new_ad_live_by'] . '  ' . $row['name'] . '  (' . $statusLabels[$row['status']]
                . ($row['change_per_week'] === null
                    ? '' : ', ' . number_format($row['change_per_week'] * 100, 1) . '% a week')
                . ')';
        }
    }
    if ($plan !== []) {
        $planText = implode("\n", $plan); ?>
        <div class="p202-panel mt-4">
            <div class="p202-panel__head">
                <h2 class="p202-panel__title">Refresh plan</h2>
                <button type="button" class="btn btn-secondary btn-sm p202-copy"
                    data-p202-copy="<?php echo $e($planText); ?>"><i class="bi bi-clipboard"></i> Copy</button>
            </div>
            <div class="p202-panel__body">
                <p class="form-text">The day each new ad should be live,
                    <?php echo (int) $report['lead_days']; ?> days before the old one <?php
                    echo $report['target'] === null
                        ? 'has lost another 20% of its ' . $e(strtolower($rateLabel))
                            . match ($report['target_basis']) {
                                'nonpositive_revenue' => ' (net tracked revenue is zero or negative, so there is no break-even target)',
                                'unverified_currency' => ' (the revenue currency could not be verified against the spend currency)',
                                default => ' (with no cost per sale to read, no target is judged)',
                            }
                        : 'costs more than ' . $money($report['target']) . ' a sale'
                            . match ($report['target_basis']) {
                                'break_even' => ' (what a sale brings in: past it an ad loses money)',
                                'above_average' => ' (your average cost per sale plus 20%:'
                                    . ' no sale has revenue recorded)',
                                default => '',
                            }; ?>.</p>
                <textarea class="form-control form-control-sm font-monospace"
                    rows="<?php echo min(10, max(2, count($plan))); ?>" readonly
                    aria-label="Refresh plan"><?php echo $e($planText); ?></textarea>
            </div>
        </div>
    <?php } ?>

    <p class="form-text mt-3">Each ad's <?php echo $e(strtolower($rateLabel)); ?> is fitted over its last
        <?php echo FatigueModel::WINDOW; ?> days, each day counting half as much as the day a week after it,
        allowing for the day-to-day swings real traffic has, so a noisy ad is judged less surely than a steady
        one. A week is the ad's own change, once the weekday cycle, the swings and the fall every ad shared
        are taken out, and Sure
        the odds that it is really falling on its own. An ad is wearing when that holds two days running, so
        one uneven day does not flag it. One whose rate stepped down to half or less and has stayed there for
        3 days read, or whose last 7 days are half its first 3 or less (each on its own, the account's slide
        over the last <?php echo FatigueModel::WINDOW; ?> days taken out), is worn out, and one surely past the
        target that is not falling is over target: each is in the refresh plan. Falling with the rest means its rate falls only as the other ads' do:
        the season or the audience is the likelier cause. An ad needs 5 days, 2,000
        <?php echo $byClicks ? 'clicks and 30 sales' : 'impressions and 30 clicks'; ?> in those
        <?php echo FatigueModel::WINDOW; ?> days to be judged. Today is left out while its sales come in. Times are in
        <?php echo $e($report['timezone']); ?>.</p>
    <?php $learning = $report['learning'] ?? null;
    if ($learning !== null && $learning['applies']) { ?>
        <p class="form-text"><?php echo $e(FatigueLearningView::sentence($learning)); ?></p>
    <?php } ?>
<?php } ?>

<?php template_bottom();
