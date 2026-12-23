<?php

/**
 * Analyze › Hour by Day: every hour of every weekday judged on the
 * account's own sales (credited to the hour of the click), the odds each
 * misses the target, a bid adjustment, the hours to switch off, and the
 * schedule to paste into Google Ads, Microsoft Advertising, Meta and TikTok.
 *
 * The figures are GET /reports/hour-by-day's, from the same controller, over
 * the window the other Analyze reports share (read and stored through
 * ReportPrefsStore, as publishers.php does it). Its own fields are read by the controller,
 * which refuses a malformed one with a sentence naming it.
 */

declare(strict_types=1);

use Api\V3\Controllers\ReportsController;
use Api\V3\Exception\ValidationException;
use Api\V3\Support\HourByDayAnswer;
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
// A window of a day or two shows no weekly pattern. Unless this request
// names a window, a saved range that short reads the last four weeks of
// whole days instead, and says so; the saved range is left as it is.
$widened = $input->window === null && (int) $time['to'] - (int) $time['from'] < 6 * 86400;
if ($widened) {
    [$from, $to] = HourByDayAnswer::defaultWindow(date_default_timezone_get(), time());
    $time = ['from' => $from, 'to' => $to, 'user_pref_time_predefined' => ''];
}
$window = AnalyzeReportController::windowOf($time);
$rangeSpec = ['range' => $window['range'], 'from' => $window['from'], 'to' => $window['to']];
if (isset($errors['range'])) {
    $rangeSpec['error'] = $errors['range'];
}

$text = static fn (string $name): string => isset($_GET[$name]) && is_string($_GET[$name]) ? trim($_GET[$name]) : '';
$fields = [];
foreach (['aff_campaign_id', 'ppc_account_id', 'show', 'metric', 'target', 'max_increase', 'same_every_day'] as $name) {
    $fields[$name] = $text($name);
}
// Which clicks count, as the other Analyze pages' Clicks menu stored it
// until this page's own says otherwise.
$shows = ['all' => 'All clicks', 'real' => 'Real clicks'];
if ($fields['show'] === '') {
    $stored = (string) ($store->load($userId)['user_pref_show'] ?? '');
    $fields['show'] = isset($shows[$stored]) ? $stored : 'all';
}

$base = rtrim(get_absolute_url(), '/');
$self = $base . '/tracking202/analyze/hour_by_day.php';
$e = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

$accountId = (int) ($_SESSION['user_own_id'] ?? 0);
$report = null;
$currency = 'USD';
$fieldErrors = [];
$lists = ['aff_campaign_id' => [], 'ppc_account_id' => []];
try {
    $lists = array_intersect_key($store->lists($accountId), $lists) + $lists;
    $reports = new ReportsController($db, $accountId);
    [$currency, $report] = (new \Prosper202\Database\Connection($db))->atOneMoment(static fn (): array => [
        $reports->accountCurrency(),
        $reports->hourByDay(array_filter([
            'time_from' => (string) $time['from'],
            'time_to' => (string) $time['to'],
        ] + $fields, static fn (string $v): bool => $v !== '')),
    ]);
} catch (ValidationException $invalid) {
    $fieldErrors = $invalid->getFieldErrors() ?: ['metric' => $invalid->getMessage()];
} catch (\Throwable $failure) {
    error_log('Analyze hour by day report failed: ' . $failure->getMessage());
    $report = null;
}
$money = static fn (float $amount): string => $e(dollar_format($amount, $currency));

$metrics = [
    'cpa' => 'Cost per conversion',
    'roas' => 'Return on ad spend',
    'conv_rate' => 'Conversion rate',
    'epc' => 'Earnings per click',
];
// A figure in the metric's own unit.
$figure = static function (?float $value, string $metric) use ($money, $e): string {
    if ($value === null) {
        return '';
    }

    return match ($metric) {
        'cpa', 'epc' => $money($value),
        'roas' => $e(number_format($value, 2)) . '&times;',
        default => $e(number_format($value, 2)) . '%',
    };
};

$filters = [
    [
        'name' => 'aff_campaign_id',
        'label' => 'Campaign',
        'type' => 'select',
        'value' => $fields['aff_campaign_id'],
        'options' => $lists['aff_campaign_id'],
        'error' => $fieldErrors['aff_campaign_id'] ?? '',
    ],
    [
        'name' => 'ppc_account_id',
        'label' => 'Traffic source account',
        'type' => 'select',
        'value' => $fields['ppc_account_id'],
        'options' => $lists['ppc_account_id'],
        'error' => $fieldErrors['ppc_account_id'] ?? '',
    ],
    [
        'name' => 'show',
        'label' => 'Clicks',
        'type' => 'select',
        'value' => $fields['show'],
        'options' => $shows,
        'hint' => 'Real clicks leaves out filtered and bot clicks, and their cost.',
        'error' => $fieldErrors['show'] ?? '',
    ],
    [
        'name' => 'metric',
        'label' => 'Judge on',
        'type' => 'select',
        'value' => $fields['metric'],
        'options' => $metrics,
        'any' => 'Cost per conversion (conversion rate without cost)',
        'error' => $fieldErrors['metric'] ?? '',
    ],
    [
        'name' => 'target',
        'label' => 'Target',
        'type' => 'text',
        'value' => $fields['target'],
        'placeholder' => 'your average',
        'hint' => 'In the unit of what you judge on: money per conversion, a multiple like 2.5, a percent, or money per click. Pick a metric with it.',
        'error' => $fieldErrors['target'] ?? '',
        'advanced' => true,
    ],
    [
        'name' => 'max_increase',
        'label' => 'Largest bid increase (%)',
        'type' => 'text',
        'value' => $fields['max_increase'],
        'placeholder' => '50',
        'error' => $fieldErrors['max_increase'] ?? '',
        'advanced' => true,
    ],
    [
        'name' => 'same_every_day',
        'label' => 'Days',
        'type' => 'select',
        'value' => $fields['same_every_day'],
        'options' => ['1' => 'Same hours every day'],
        'any' => 'Each day on its own',
        'hint' => 'For a thin account: reads the hours across the week together.',
        'error' => $fieldErrors['same_every_day'] ?? '',
        'advanced' => true,
    ],
];
$fieldLabels = array_column($filters, 'label', 'name');

$verdictLabels = ['losing' => 'Missing the target', 'winning' => 'Beating the target', 'unsure' => 'Not sure yet', 'no_traffic' => 'No traffic', 'not_judged' => 'Not judged'];
// Cell shading by verdict; an hour switched off is marked whatever its verdict.
$verdictTone = ['losing' => 'bg-danger-subtle', 'winning' => 'bg-success-subtle', 'unsure' => '', 'no_traffic' => 'text-body-tertiary', 'not_judged' => 'text-body-tertiary'];
$hourLabel = static fn (int $h): string => $h === 0 ? '12a' : ($h < 12 ? $h . 'a' : ($h === 12 ? '12p' : ($h - 12) . 'p'));
$bidText = static fn (array $cell): string => match (true) {
    $cell['off'] => 'Off',
    $cell['bid_adjust'] === null => "\u{2013}",
    $cell['bid_adjust'] === 0 => '',
    default => sprintf('%+d', $cell['bid_adjust']),
};
// The model's reasons name the API's parameters; the page names its own menu.
$reasonText = static fn (string $reason): string => strtr($reason, [
    'metric cpa' => 'Judge on: Cost per conversion',
    'metric conv_rate' => 'Judge on: Conversion rate',
    'metric roas' => 'Judge on: Return on ad spend',
    'metric epc' => 'Judge on: Earnings per click',
    'click throughs' => 'click-throughs',
]);

template_top('Hour by Day');
?>

<div class="p202-page-header">
    <div class="p202-page-header__icon"><i class="bi bi-calendar-week"></i></div>
    <div class="p202-page-header__text">
        <h1 class="p202-page-header__title">Hour by Day</h1>
        <p class="p202-page-header__desc">How each hour of each weekday does against your target, judged on your own sales, with the bid adjustments and hours to switch off as a schedule to paste into your ad platforms.</p>
    </div>
</div>

<?php if ($errors !== []) {
    echo p202_flash('bad', 'The range was not applied: ' . implode(' ', $errors) . ' The report still shows your previous range.');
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
    'id' => 'hour-by-day',
    'range' => $rangeSpec,
    'filters' => $filters,
    'advanced_hint' => 'target and bids',
    'note' => 'Sales count in the hour of the click, in your account\'s time zone. A thin hour leans on its hour and day pattern until its own traffic says otherwise.',
]); ?>

<?php if ($widened && $errors === []) {
    echo p202_flash('info', 'Your saved range is shorter than a week, which shows no weekly pattern,'
        . ' so this page reads the last ' . HourByDayAnswer::DEFAULT_DAYS . ' whole days.'
        . ' Pick a range above to read another.');
} ?>

<?php if ($fieldErrors === [] && $report === null) { ?>
    <?php echo p202_flash('bad', 'The report could not be read. Try again in a moment; if it keeps happening, the server log says why.'); ?>
<?php } elseif ($fieldErrors !== []) {
    // The flash above says what to change; the form keeps what was typed.
} elseif (!$report['fitted']) { ?>
    <div class="p202-empty">
        <i class="bi bi-inbox p202-empty__icon"></i>
        <strong class="p202-empty__title">Nothing to judge yet</strong>
        <div><?php echo $e($reasonText((string) $report['not_fitted_reason'])); ?>.</div>
    </div>
<?php } else {
    $metric = (string) $report['metric'];
    $s = $report['summary'];
    $onCost = $report['exposure'] === 'cost';
    $exposureWord = str_replace('_', '-', (string) $report['exposure']);
    $scheduled = $report['paste'] !== null;
    $rows = [];
    foreach ($report['data'] as $cell) {
        $rows[(string) $cell['day_name']][(int) $cell['hour_of_day']] = $cell;
    } ?>
    <div class="p202-tiles mb-3">
        <div class="p202-tile">
            <div class="p202-tile__label"><?php echo $report['target_set'] ? 'Target' : 'Target (your average)'; ?></div>
            <div class="p202-tile__value"><?php echo $figure((float) $report['target'], $metric); ?></div>
            <div class="p202-tile__sub"><?php echo $e($metrics[$metric]); ?></div>
        </div>
        <div class="p202-tile<?php echo $s['losing_hours'] > 0 ? ' is-bad' : ''; ?>">
            <div class="p202-tile__label">Hours missing it</div>
            <div class="p202-tile__value"><?php echo number_format((int) $s['losing_hours']); ?></div>
            <div class="p202-tile__sub">80% sure or more<?php echo $onCost ? ', ' . $money((float) $s['losing_exposure']) . ' spent' : ''; ?></div>
        </div>
        <?php if ($onCost) { ?>
            <div class="p202-tile<?php echo $s['lost'] > 0 ? ' is-bad' : ''; ?>">
                <div class="p202-tile__label">Over target</div>
                <div class="p202-tile__value"><?php echo $money((float) $s['lost']); ?></div>
                <div class="p202-tile__sub">spent beyond what those hours' sales were worth at the target</div>
            </div>
        <?php } ?>
        <div class="p202-tile">
            <div class="p202-tile__label">Hours to switch off</div>
            <div class="p202-tile__value"><?php echo number_format((int) $s['hours_off']); ?></div>
            <div class="p202-tile__sub"><?php echo $report['same_every_day'] ? 'each day' : 'across the week'; ?>, 90% sure and twice as bad as the target</div>
        </div>
        <div class="p202-tile is-good">
            <div class="p202-tile__label">Hours beating it</div>
            <div class="p202-tile__value"><?php echo number_format((int) $s['winning_hours']); ?></div>
        </div>
        <div class="p202-tile is-muted">
            <div class="p202-tile__label">Thin hours</div>
            <div class="p202-tile__value"><?php echo number_format((int) $s['thin_hours']); ?></div>
            <div class="p202-tile__sub">fewer than 3 conversions, leaning on the pattern</div>
        </div>
        <?php if ((int) $s['hours_not_judged'] > 0) { ?>
            <div class="p202-tile is-muted">
                <div class="p202-tile__label">Hours not judged</div>
                <div class="p202-tile__value"><?php echo number_format((int) $s['hours_not_judged']); ?></div>
                <div class="p202-tile__sub">no <?php echo $e($exposureWord); ?> in this window<?php echo $scheduled ? ', so left out of the schedule' : ''; ?></div>
            </div>
        <?php } ?>
    </div>

    <h2 class="h5">Bid adjustment by hour</h2>
    <div class="p202-table-wrap">
        <table class="table table-sm table-bordered p202-table text-center" id="hour-by-day-grid">
            <caption class="visually-hidden">Bid adjustment in percent for each hour of each day; Off for an hour to switch off. Shading: red misses the target, green beats it.</caption>
            <thead>
                <tr>
                    <th scope="col">Day</th>
                    <?php for ($h = 0; $h < 24; $h++) { ?>
                        <th scope="col"><?php echo $e($hourLabel($h)); ?></th>
                    <?php } ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rows as $day => $hours) { ?>
                    <tr>
                        <th scope="row" class="text-start text-nowrap"><?php echo $e($day); ?></th>
                        <?php foreach ($hours as $h => $cell) {
                            $tip = $cell['chance_worse'] === null
                                ? sprintf(
                                    '%s %s: %s, no %s in this window, so not judged%s',
                                    $day,
                                    $hourLabel($h),
                                    $verdictLabels[$cell['verdict']],
                                    $exposureWord,
                                    match (true) {
                                        // run with the blocks either side, so the day keeps to six
                                        $scheduled && $cell['bid_adjust'] !== null => ', but run ' . ($cell['bid_adjust'] === 0 ? 'unchanged' : sprintf('at %+d%%', $cell['bid_adjust'])) . ' with the hours either side so the day keeps to six blocks',
                                        $scheduled => ' and left out of the schedule',
                                        default => '',
                                    }
                                )
                                : sprintf(
                                    '%s %s: %s (likely %s to %s), %d%% chance of missing the target, %s',
                                    $day,
                                    $hourLabel($h),
                                    html_entity_decode(strip_tags($figure((float) $cell['estimate'], $metric))),
                                    html_entity_decode(strip_tags($figure((float) $cell['estimate_low'], $metric))),
                                    html_entity_decode(strip_tags($figure((float) $cell['estimate_high'], $metric))),
                                    (int) $cell['chance_worse'],
                                    $verdictLabels[$cell['verdict']]
                                ); ?>
                            <td class="<?php echo $verdictTone[$cell['verdict']] . ($cell['off'] ? ' fw-semibold text-danger-emphasis' : ''); ?>" title="<?php echo $e($tip); ?>"><?php echo $e($bidText($cell)); ?><span class="visually-hidden"> (<?php echo $e($tip); ?>)</span></td>
                        <?php } ?>
                    </tr>
                <?php } ?>
            </tbody>
        </table>
    </div>
    <p class="form-text">Each figure is the bid adjustment for that hour, in percent; blank is no change, and a dash is an hour with no <?php echo $e($exposureWord); ?> in this window: it is not judged, its sales do not count toward any other hour, and the schedule leaves it out, unless a day needs it run with the hours either side to keep to six blocks, when it shows their adjustment in grey. Hover an hour for its <?php echo $e(strtolower($metrics[$metric])); ?>, the likely range, and the odds it misses the target; screen readers read them with each hour. An hour's own bid moves only where it is 9 in 10 likely to be at least 10% better or worse than your average, and by about how much it likely is (a raise at most <?php echo (int) $report['max_increase']; ?>%); elsewhere the difference may be chance. Each day then has at most six blocks, the most Google Ads takes, and an hour takes its block's adjustment, so a less certain hour can share a neighbour's.</p>
    <?php $late = $report['late_sales'];
    $horizon = (int) $late['horizon_days'];
    $half = $late['median_days'] === null ? ''
        : ' (half of a click\'s sales arrive within '
            . rtrim(rtrim(number_format((float) $late['median_days'], 1), '0'), '.') . ' days)';
    if ((int) $late['hours_adjusted'] > 0) { ?>
        <p class="form-text">Some sales of the last <?php echo $horizon; ?> days' clicks have not come in
            yet<?php echo $e($half); ?>, so <?php echo number_format((int) $late['hours_adjusted']); ?> hours
            are judged on the sales their clicks will have once those arrive, estimated the way the late-sales
            report (GET /reports/late-sales) does; As recorded is what is in so far.</p>
    <?php } elseif ($late['curve'] === 'preset') { ?>
        <p class="form-text">No delay between click and sale is measured yet (the clicks <?php echo $horizon; ?>
            to <?php echo $horizon + HourByDayAnswer::LATE_SALES_HISTORY; ?> days old have no sales), so the last
            days are read as recorded: if your sales come in days after the click, those days look worse than they
            will be.</p>
    <?php } ?>

    <?php
    $losing = array_values(array_filter($report['data'], static fn (array $c): bool => $c['verdict'] === 'losing'));
    usort($losing, static fn (array $a, array $b): int => $onCost ? ($b['lost'] <=> $a['lost']) : ($b['chance_worse'] <=> $a['chance_worse']));
    if ($losing !== []) { ?>
        <h2 class="h5 mt-4">Hours missing the target</h2>
        <div class="p202-table-wrap">
            <table class="table table-hover p202-table" id="hour-by-day-losing">
                <caption class="visually-hidden">Hours 80% sure or more to miss the target, the costliest first</caption>
                <thead>
                    <tr>
                        <th scope="col">Hour</th>
                        <th scope="col" class="num">Chance of missing</th>
                        <th scope="col" class="num"><?php echo $e($metrics[$metric]); ?></th>
                        <th scope="col" class="num">As recorded</th>
                        <th scope="col" class="num">Conversions</th>
                        <?php if ($onCost) { ?>
                            <th scope="col" class="num">Cost</th>
                            <th scope="col" class="num">Over target</th>
                        <?php } ?>
                        <th scope="col">Schedule</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach (array_slice($losing, 0, 25) as $cell) { ?>
                        <tr>
                            <td><?php echo $e($cell['day_name'] . ' ' . $hourLabel((int) $cell['hour_of_day'])); ?></td>
                            <td class="num"><?php echo (int) $cell['chance_worse']; ?>%</td>
                            <td class="num"><?php echo $figure((float) $cell['estimate'], $metric); ?></td>
                            <td class="num"><?php echo $cell['raw'] === null ? '&ndash;' : $figure((float) $cell['raw'], $metric); ?></td>
                            <td class="num"><?php echo number_format((float) $cell['total_leads']); ?></td>
                            <?php if ($onCost) { ?>
                                <td class="num"><?php echo $money((float) $cell['total_cost']); ?></td>
                                <td class="num"><?php echo $money(max(0.0, (float) $cell['lost'])); ?></td>
                            <?php } ?>
                            <td><?php echo $cell['off'] ? 'Off' : $e(sprintf('%+d%%', $cell['bid_adjust'])); ?></td>
                        </tr>
                    <?php } ?>
                </tbody>
            </table>
        </div>
        <p class="form-text">The estimate is the hour's own figure pulled toward its hour and day pattern by how little traffic it has; As recorded is the raw figure. <?php echo count($losing) > 25 ? 'The 25 ' . ($onCost ? 'costliest' : 'surest') . ' of ' . number_format(count($losing)) . ' are listed.' : ''; ?></p>
    <?php } ?>

    <h2 class="h5 mt-4">Paste into your ad platforms</h2>
    <?php if (!$scheduled) {
        echo p202_flash('warn', (string) $report['not_scheduled_reason'] . '.');
    } else { ?>
    <div class="row g-3">
        <?php foreach ([
            'google_ads' => ['Google Ads', 'Campaign › Ad schedule, or paste into Google Ads Editor\'s ad schedule columns. Hours left out of the schedule do not run.'],
            'microsoft_ads' => ['Microsoft Advertising', 'Ad schedule bid adjustments, as the bulk sheet\'s Target and hour columns.'],
            'meta_tiktok' => ['Meta and TikTok', 'Run the ads only in these hours (Meta: lifetime budget with a schedule; TikTok: dayparting). Neither takes bid adjustments.'],
        ] as $key => [$name, $where]) {
            $paste = (string) $report['paste'][$key]; ?>
            <div class="col-lg-4">
                <div class="p202-panel">
                    <div class="p202-panel__head"><h3 class="p202-panel__title"><?php echo $e($name); ?></h3></div>
                    <div class="p202-panel__body">
                        <div class="d-flex justify-content-between align-items-center gap-2">
                            <span class="form-text mt-0"><?php echo $e($where); ?></span>
                            <button type="button" class="btn btn-secondary btn-sm p202-copy" data-p202-copy="<?php echo $e($paste); ?>"><i class="bi bi-clipboard"></i> Copy</button>
                        </div>
                        <textarea class="form-control form-control-sm font-monospace mt-2" rows="8" readonly aria-label="<?php echo $e($name . ' schedule'); ?>"><?php echo $e($paste); ?></textarea>
                    </div>
                </div>
            </div>
        <?php } ?>
    </div>
    <p class="form-text">Nothing is changed on any platform. Set the schedule in the same time zone as this report (<?php echo $e((string) $report['timezone']); ?>).</p>
    <?php } ?>
<?php } ?>

<?php template_bottom();
