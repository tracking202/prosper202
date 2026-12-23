<?php

/**
 * Analyze › Wasted Spend: the odds that each keyword, placement, location or
 * source is losing money, the money the sure ones waste, and lists to paste
 * into Google Ads, Meta, TikTok and Microsoft Advertising.
 *
 * The figures are GET /reports/waste's, from the same controller, over the
 * window the other Analyze reports share (read and stored as publishers.php
 * does it). Targets are read by the controller, which refuses a malformed one
 * with a sentence naming it.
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

$breakdowns = [
    'Search terms' => ['keyword' => 'Keywords', 'utm_term' => 'utm_term'],
    'Placements' => ['c1' => 'c1', 'c2' => 'c2', 'c3' => 'c3', 'c4' => 'c4', 'referer' => 'Referers'],
    'Targeting' => [
        'country' => 'Countries', 'region' => 'Regions', 'city' => 'Cities',
        'device_type' => 'Device types', 'platform' => 'Operating systems', 'browser' => 'Browsers',
    ],
    'Ads and campaigns' => ['text_ad' => 'Text ads', 'utm_content' => 'utm_content', 'utm_campaign' => 'utm_campaign', 'campaign' => 'Campaigns'],
    'Sources' => ['ppc_account' => 'Traffic source accounts', 'utm_source' => 'utm_source', 'utm_medium' => 'utm_medium'],
    'Other' => ['ip' => 'IPs', 'landing_page' => 'Landing pages'],
];
$listed = array_merge(...array_values($breakdowns));
$text = static fn (string $name): string => isset($_GET[$name]) && is_string($_GET[$name]) ? trim($_GET[$name]) : '';
$breakdown = $text('breakdown');
$fieldErrors = [];
if ($breakdown === '') {
    $breakdown = 'keyword';
} elseif (!isset($listed[$breakdown])) {
    $fieldErrors['breakdown'] = 'Choose one of the listed breakdowns.';
    $breakdown = 'keyword';
}
$targets = ['target_roas' => $text('target_roas'), 'payout' => $text('payout'), 'target_cpa' => $text('target_cpa')];

$base = rtrim(get_absolute_url(), '/');
$self = $base . '/tracking202/analyze/wasted_spend.php';
$e = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

$accountId = (int) ($_SESSION['user_own_id'] ?? 0);
$report = null;
$currency = 'USD';
if ($fieldErrors === []) {
    try {
        $reports = new ReportsController($db, $accountId);
        [$currency, $report] = (new \Prosper202\Database\Connection($db))->atOneMoment(static fn (): array => [
            $reports->accountCurrency(),
            $reports->waste(array_filter([
                'breakdown' => $breakdown,
                'time_from' => (string) $time['from'],
                'time_to' => (string) $time['to'],
                'limit' => '100',
            ] + $targets, static fn (string $v): bool => $v !== '')),
        ]);
    } catch (ValidationException $invalid) {
        $fieldErrors = $invalid->getFieldErrors() ?: ['breakdown' => $invalid->getMessage()];
    } catch (\Throwable $failure) {
        error_log('Analyze wasted spend report failed: ' . $failure->getMessage());
        $report = null;
    }
}
$money = static fn (float $amount): string => $e(dollar_format($amount, $currency));

$filters = [[
    'name' => 'breakdown',
    'label' => 'Judge',
    'type' => 'select',
    'value' => $breakdown,
    'options' => $breakdowns,
    'any' => null,
    'error' => $fieldErrors['breakdown'] ?? '',
]];
$targetSpecs = [
    'target_roas' => ['Target ROAS', '1 (break-even)', 'Revenue each dollar of cost must earn. 2 means twice the cost.'],
    'payout' => ['Value of a conversion', 'your recorded revenue', 'Use when a sale is worth a set amount; otherwise each row is valued at its own revenue.'],
    'target_cpa' => ['Target cost per conversion', 'not used', 'Judges by cost per conversion alone, ignoring revenue. Takes neither of the two above.'],
];
foreach ($targetSpecs as $name => [$label, $placeholder, $hint]) {
    $filters[] = [
        'name' => $name,
        'label' => $label,
        'type' => 'text',
        'value' => $targets[$name],
        'placeholder' => $placeholder,
        'hint' => $hint,
        'error' => $fieldErrors[$name] ?? '',
        'advanced' => true,
    ];
}

$verdictLabels = ['waste' => 'Wasting money', 'watch' => 'Watch', 'winner' => 'Winner', 'ok' => 'Not sure yet'];
$verdictTone = ['waste' => 'text-danger-emphasis', 'watch' => 'text-warning-emphasis', 'winner' => 'text-success-emphasis', 'ok' => 'text-secondary'];
$actionText = static function (array $row): string {
    return $row['action'] === 'cut' ? 'Cut' : 'Bid ' . (int) $row['bid_adjust'] . '%';
};

template_top('Wasted Spend');
?>

<div class="p202-page-header">
    <div class="p202-page-header__icon"><i class="bi bi-cash-coin"></i></div>
    <div class="p202-page-header__text">
        <h1 class="p202-page-header__title">Wasted Spend</h1>
        <p class="p202-page-header__desc">How sure it is that each keyword, placement, location or source is losing money, judged on your own sales and revenue, with lists to paste into your ad platforms.</p>
    </div>
</div>

<?php if ($errors !== []) {
    echo p202_flash('bad', 'The range was not applied: ' . implode(' ', $errors) . ' The report still shows your previous range.');
} ?>
<?php if ($fieldErrors !== []) {
    $fieldLabels = ['breakdown' => 'Judge'] + array_map(static fn (array $spec): string => $spec[0], $targetSpecs);
    echo p202_flash('bad', 'The report was not run. ' . implode(' ', array_map(
        static fn (string $f, string $m): string => ($fieldLabels[$f] ?? $f) . ': ' . rtrim($m, '.') . '.',
        array_keys($fieldErrors),
        $fieldErrors
    )));
} ?>

<?php echo p202_report_filter_bar([
    'action' => $self,
    'id' => 'waste',
    'range' => $rangeSpec,
    'filters' => $filters,
    'advanced_hint' => 'targets',
    'note' => 'A row pays its way when its revenue covers its cost. Rows are called wasting money together, '
        . 'as a set expected to hold at most one wrong call in ten.',
]); ?>

<?php if ($fieldErrors === [] && $report === null) { ?>
    <?php echo p202_flash('bad', 'The report could not be read. Try again in a moment; if it keeps happening, the server log says why.'); ?>
<?php } elseif ($fieldErrors !== []) {
    // The flash above says what to change; the form keeps what was typed.
} elseif ($report['model'] === null) { ?>
    <div class="p202-empty">
        <i class="bi bi-inbox p202-empty__icon"></i>
        <strong class="p202-empty__title">No spend in this range</strong>
        <div>With no cost recorded, nothing can be wasted. Costs come from your traffic source's CPC or from imported spend.</div>
    </div>
<?php } else {
    $t = $report['totals']; ?>
    <div class="p202-tiles mb-3">
        <div class="p202-tile<?php echo $t['wasted'] > 0 ? ' is-bad' : ''; ?>">
            <div class="p202-tile__label">Wasted spend</div>
            <div class="p202-tile__value"><?php echo $money((float) $t['wasted']); ?></div>
            <div class="p202-tile__sub">
                <?php echo number_format((int) $t['wasted_rows']); ?> rows called,
                about <?php echo (int) round(100 * (float) ($t['false_share'] ?? 0)); ?>% of them expected to be fine
            </div>
        </div>
        <div class="p202-tile">
            <div class="p202-tile__label">From cuts</div>
            <div class="p202-tile__value"><?php echo $money((float) $t['cut']); ?></div>
        </div>
        <div class="p202-tile">
            <div class="p202-tile__label">From lower bids</div>
            <div class="p202-tile__value"><?php echo $money((float) $t['bid_down']); ?></div>
        </div>
        <div class="p202-tile is-muted">
            <div class="p202-tile__label">Watching</div>
            <div class="p202-tile__value"><?php echo $money((float) $t['watch']); ?></div>
            <div class="p202-tile__sub">
                <?php echo number_format((int) $t['watch_rows']); ?> rows 70% sure or more, not counted
            </div>
        </div>
        <div class="p202-tile is-muted">
            <div class="p202-tile__label">Spend judged</div>
            <div class="p202-tile__value"><?php echo $money((float) $t['spend']); ?></div>
            <div class="p202-tile__sub"><?php echo number_format((int) $report['rows_judged']); ?> rows<?php echo $report['truncated'] ? ', the costliest 5,000' : ''; ?></div>
        </div>
    </div>

    <?php if ($report['data'] === []) { ?>
        <div class="p202-empty">
            <i class="bi bi-inbox p202-empty__icon"></i>
            <strong class="p202-empty__title">Nothing to judge</strong>
            <div>No row in this range had spend or conversions.</div>
        </div>
    <?php } else { ?>
        <div class="p202-table-wrap">
            <table class="table table-hover p202-table" id="waste-table">
                <caption class="visually-hidden">Rows judged, the surest waste first</caption>
                <thead>
                    <tr>
                        <th scope="col"><?php echo $e($listed[$breakdown]); ?></th>
                        <th scope="col">Verdict</th>
                        <th scope="col" class="num">Sure</th>
                        <th scope="col">Do</th>
                        <th scope="col" class="num">Overspend</th>
                        <th scope="col" class="num">Cost</th>
                        <th scope="col" class="num">Sales in</th>
                        <th scope="col" class="num">Conv.</th>
                        <th scope="col" class="num">Revenue</th>
                        <th scope="col" class="num">Target CPA</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($report['data'] as $row) { ?>
                        <tr>
                            <td><?php echo $e($row['name'] ?? ''); ?></td>
                            <td><span class="<?php echo $verdictTone[$row['verdict']]; ?>"><?php echo $e($verdictLabels[$row['verdict']]); ?></span></td>
                            <td class="num"><?php echo (int) $row['sure']; ?>%</td>
                            <td><?php echo $row['verdict'] === 'waste' || $row['verdict'] === 'watch' ? $e($actionText($row)) : ''; ?></td>
                            <td class="num"><?php echo $money((float) $row['overspend']); ?></td>
                            <td class="num"><?php echo $money((float) $row['total_cost']); ?></td>
                            <td class="num"><?php echo $money((float) $row['matured_cost']); ?></td>
                            <td class="num"><?php echo number_format((float) $row['total_leads']); ?></td>
                            <td class="num"><?php echo $money((float) $row['total_income']) . p202_other_income($row['other_currencies'] ?? []); ?></td>
                            <td class="num"><?php echo $money((float) $row['target_cpa']); ?></td>
                        </tr>
                    <?php } ?>
                </tbody>
            </table>
        </div>
        <p class="form-text">
            Sure is the chance a row costs more per conversion than its target, read at the cautious end of what
            your other rows allow. A row with little spend starts out looking like your typical row and its own
            traffic moves it, so it is never called sure on a few clicks. Overspend is what the row is expected to
            waste, not what it spent beyond its sales. A lower bid is sized so that even a row converting better
            than it has so far (the 75th percentile) would reach the target. A row is called wasting money only once
            the spend whose sales are in (Sales in) reaches its target cost per conversion. A row that made a sale
            is never cut, only bid down. Only real clicks are judged: your own clicks, filtered addresses, crawlers
            and repeat visits are left out.
            <?php if ($report['delay'] !== null) {
                $delay = $report['delay']; ?>
                Clicks from the last <?php echo (int) $delay['horizon_days']; ?> days count for the share of their
                sales that are in by now: half of your sales come in
                <?php echo $e(number_format((float) $delay['median_days'], 1)); ?> days after the click, 90% in
                <?php echo $e(number_format((float) $delay['days_to_90'], 1)); ?>.
            <?php } ?>
            The <?php echo number_format(count($report['data'])); ?> surest are listed; the totals and lists cover
            every row judged.
        </p>

        <h2 class="h5 mt-4">Paste into your ad platforms</h2>
        <div class="row g-3">
            <?php foreach ($report['fixes'] as $fix) { ?>
                <div class="col-lg-6">
                    <div class="p202-panel">
                        <div class="p202-panel__head"><h3 class="p202-panel__title"><?php echo $e($fix['name']); ?></h3></div>
                        <div class="p202-panel__body">
                            <?php if ($fix['lists'] === []) { ?>
                                <p class="text-secondary mb-0"><?php echo $e((string) $fix['note']); ?></p>
                            <?php } ?>
                            <?php foreach ($fix['lists'] as $list) { ?>
                                <div class="mb-3">
                                    <div class="d-flex justify-content-between align-items-center gap-2">
                                        <strong><?php echo $e($list['title']); ?></strong>
                                        <button type="button" class="btn btn-secondary btn-sm p202-copy" data-p202-copy="<?php echo $e($list['text']); ?>"><i class="bi bi-clipboard"></i> Copy</button>
                                    </div>
                                    <div class="form-text"><?php echo $e($list['where']); ?></div>
                                    <textarea class="form-control form-control-sm font-monospace" rows="<?php echo min(8, max(2, (int) $list['count'])); ?>" readonly aria-label="<?php echo $e($fix['name'] . ': ' . $list['title']); ?>"><?php echo $e($list['text']); ?></textarea>
                                    <div class="form-text"><?php echo number_format((int) $list['count']); ?> lines, <?php echo $money((float) $list['saves']); ?> of overspend<?php echo $list['overlaps'] ? ', overlapping the lists above' : ''; ?></div>
                                </div>
                            <?php } ?>
                        </div>
                    </div>
                </div>
            <?php } ?>
        </div>
    <?php } ?>
<?php } ?>

<?php template_bottom();
