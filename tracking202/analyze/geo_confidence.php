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

use Api\V3\Controllers\DestinationsController;
use Api\V3\Controllers\ReportsController;
use Api\V3\Exception\ValidationException;
use Prosper202\Database\Connection;
use Prosper202\Destinations\DestinationStore;
use Prosper202\Http\PostedId;
use Prosper202\Report\Geo\GeoInputs;
use Prosper202\Report\Geo\MoveHeadline;
use Prosper202\Report\Geo\WorldMap;
use Tracking202\Analyze\AnalyzeReportController;
use Tracking202\Analyze\GeoGoogleAdsPanel;
use Tracking202\Report\ReportFilterInput;
use Tracking202\Report\ReportPrefsStore;

$rootPath = dirname(__DIR__, 2);
include_once $rootPath . '/202-config/connect.php';
require_once __DIR__ . '/AnalyzeReportController.php';
require_once __DIR__ . '/GeoGoogleAdsPanel.php';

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
$read = GeoInputs::pageWindow($input->window !== null, (int) $time['from'], (int) $time['to'], date_default_timezone_get(), time());
if ($read['widened']) {
    $time = ['from' => $read['from'], 'to' => $read['to'], 'user_pref_time_predefined' => ''];
}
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
    'aff_campaign_id' => $text('aff_campaign_id'),
    'ppc_account_id' => $text('ppc_account_id'),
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
// The report's parameters, as the Apply to Google Ads preview sends them on.
$reportParams = array_filter([
    'time_from' => (string) $time['from'],
    'time_to' => (string) $time['to'],
] + $asked, static fn (string $v): bool => $v !== '');
$report = null;
$fieldErrors = [];
$currency = 'USD';
$lists = ['aff_campaign_id' => [], 'ppc_account_id' => []];
try {
    $lists = array_intersect_key($store->lists($accountId), $lists) + $lists;
    $reports = new ReportsController($db, $accountId);
    $currency = $reports->accountCurrency();
    $report = $reports->geo(['compare' => 'previous'] + $reportParams);
} catch (ValidationException $invalid) {
    $fieldErrors = $invalid->getFieldErrors() ?: ['level' => $invalid->getMessage()];
} catch (\Throwable $failure) {
    error_log('Analyze geo confidence report failed: ' . $failure->getMessage());
    $report = null;
}
// Apply to Google Ads: the calls written to one campaign of a connected
// Google Ads destination, previewed first, then applied with the preview's
// plan (POST /destinations/{id}/google-ads/geo-bids's own controller).
$token = is_string($_SESSION['token'] ?? null) ? $_SESSION['token'] : '';
$gads = [
    'allowed' => $userObj instanceof \User && $userObj->hasPermission('access_to_setup_section'),
    'destinations' => [], 'waiting' => 0, 'destination' => null, 'campaign' => '', 'all_sources' => false,
    'report' => $reportParams, 'campaigns' => null, 'preview' => null, 'applied' => null, 'error' => null,
];
if ($gads['allowed']) {
    $destinationsController = new DestinationsController($db, $userId);
    try {
        [$gads['destinations'], $gads['waiting']] = GeoGoogleAdsPanel::destinations(new DestinationStore(new Connection($db)), $userId);
    } catch (\Throwable $failure) {
        error_log(p202UncaughtLogLine('Analyze geo confidence: the Google Ads destinations could not be read', $failure));
        $gads['error'] = 'Your Google Ads destinations could not be read. Try again in a moment; if it keeps happening, the server log says why.';
    }
    $posted = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' ? ($_POST['gads_action'] ?? null) : null;
    if ($posted !== null && $gads['error'] === null) {
        $destinationId = PostedId::read($_POST['gads_destination'] ?? null);
        $campaignId = $_POST['gads_campaign'] ?? null;
        $postedReport = GeoGoogleAdsPanel::report($_POST['gads_report'] ?? null);
        $allSources = $_POST['gads_all_sources'] ?? null;
        $plan = $_POST['gads_plan'] ?? null;
        $refusal = match (true) {
            !AUTH::csrf_token_matches($_POST['token'] ?? null) => 'Nothing was sent to Google Ads: the page had been open too long. Preview again.',
            $posted !== 'preview' && $posted !== 'apply' => 'Nothing was sent to Google Ads: the form asked for neither a preview nor an apply.',
            $destinationId === null || !isset($gads['destinations'][$destinationId]) => 'Nothing was sent to Google Ads: that is not one of your connected Google Ads destinations.',
            !is_string($campaignId) || trim($campaignId) === '' => 'Nothing was sent to Google Ads: choose a campaign.',
            $postedReport === null => 'Nothing was sent to Google Ads: the report\'s settings did not come back whole. Preview again.',
            $allSources !== null && $allSources !== '1' => 'Nothing was sent to Google Ads: "every traffic source" must be ticked or not.',
            $allSources === null && !isset($postedReport['ppc_account_id']) && !isset($postedReport['ppc_network_id'])
                => 'Nothing was sent to Google Ads: pick the traffic source account Google sends in the filters above, or tick "Judge on every traffic source\'s clicks" under Advanced.',
            $posted === 'apply' && !is_string($plan) => 'Nothing was applied: the preview\'s plan did not come back. Preview again.',
            default => null,
        };
        if ($refusal !== null) {
            $gads['error'] = $refusal;
        } else {
            $gads['destination'] = $destinationId;
            $gads['campaign'] = trim($campaignId);
            $gads['all_sources'] = $allSources === '1';
            $gads['report'] = array_map('strval', $postedReport);
            $payload = ['campaign_id' => $gads['campaign'], 'report' => $gads['report'], 'all_traffic_sources' => $gads['all_sources']];
            $answer = $posted === 'apply'
                ? GeoGoogleAdsPanel::apply($destinationsController, $destinationId, $payload + ['plan' => $plan])
                : GeoGoogleAdsPanel::preview($destinationsController, $destinationId, $payload);
            $gads['error'] = $answer['error'];
            $gads[$posted === 'apply' ? 'applied' : 'preview'] = $answer['data'];
        }
    } elseif (array_key_exists('gads', $_GET) && $gads['error'] === null) {
        $destinationId = PostedId::read($_GET['gads']);
        if ($destinationId === null || !isset($gads['destinations'][$destinationId])) {
            $gads['error'] = 'That is not one of your connected Google Ads destinations.';
        } else {
            $gads['destination'] = $destinationId;
            $answer = GeoGoogleAdsPanel::campaigns($destinationsController, $destinationId);
            $gads['error'] = $answer['error'];
            $gads['campaigns'] = $answer['data'];
        }
    }
}

$money = static fn (float $amount): string => $e(dollar_format($amount, $currency));
$unplacedLine = static function (array $unplaced) use ($money): string {
    $clicks = (int) $unplaced['total_clicks'];
    $sales = (int) $unplaced['kept_sales'];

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
        'name' => 'aff_campaign_id',
        'label' => 'Campaign',
        'type' => 'select',
        'value' => $asked['aff_campaign_id'],
        'options' => $lists['aff_campaign_id'],
        'error' => $fieldErrors['aff_campaign_id'] ?? '',
    ],
    [
        'name' => 'ppc_account_id',
        'label' => 'Traffic source account',
        'type' => 'select',
        'value' => $asked['ppc_account_id'],
        'options' => $lists['ppc_account_id'],
        'error' => $fieldErrors['ppc_account_id'] ?? '',
    ],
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
        'placeholder' => "break-even, or your account's own",
        'hint' => 'The cost per sale to beat, or for return on spend the income each dollar of cost must earn (2 means twice the cost). Where income is revenue rather than profit, set one that covers your costs.',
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
    'google_ads' => ['Google Ads', 'Location bid adjustments: paste into Locations, then Edit, Upload. Each is the change from what the location pays now and replaces its adjustment: where it has one, enter (1 + now) × (1 + change) − 1 (+20% now and +35% here is +62%).'],
    'microsoft_ads' => ['Microsoft Advertising', 'Location bid adjustments: paste into Locations, then Bulk edit. Each is the change from what the location pays now and replaces its adjustment: where it has one, enter (1 + now) × (1 + change) − 1 (20 now and 35 here is 62).'],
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

<?php if ($read['widened'] && $errors === []) {
    echo p202_flash('info', 'Your saved range is shorter than a week, too short to call most locations,'
        . ' so this page reads the last ' . GeoInputs::DEFAULT_DAYS . ' whole days. Pick a range above to read another.');
} ?>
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
    'note' => 'Judged against break-even (a sale costing what it earns) where your sales carry income, or your account\'s own result where they carry none, unless you set a target. A location is called only when it is 80% sure or more to beat or miss it by 5%.',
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
    // What the figures rest on, when it is something to weigh before acting on them.
    $share = static fn (float $f): string => number_format(round($f * 100)) . '%';
    $basis = $report['cost_basis'];
    $cautions = [];
    if ((float) $basis['flat_cpc_share'] >= 0.05) {
        $flat = array_map(
            static fn (array $a): string => ($a['name'] ?? '') !== '' ? (string) $a['name'] . ' at ' . dollar_format((float) $a['cpc'], $currency)
                : 'account ' . (int) $a['id'] . ' at ' . dollar_format((float) $a['cpc'], $currency),
            $basis['flat_cpc_accounts']
        );
        $cautions[] = $share((float) $basis['flat_cpc_share']) . ' of the cost is one set CPC on every click (' . implode(', ', $flat)
            . '): a price set in Prosper202, not what was paid. Import the real spend for a truer cost per sale.';
    }
    if ($report['judged'] && (float) $basis['on_sales_share'] >= 0.05) {
        $cautions[] = $share((float) $basis['on_sales_share']) . ' of the cost is recorded only on clicks with a sale, so those locations pay only when they sell.';
    }
    if ($report['judged'] && (float) $report['model']['arrived'] < 0.95) {
        $cautions[] = 'Only ' . $share((float) $report['model']['arrived']) . ' of the cost has had time to bring its sales in. Each location counts only that part, so recent spend is not read as a miss.';
    }
    foreach ([$report['placement']['geoip']['warning'], $report['placement']['proxy_warning']] as $warning) {
        if ($warning !== null) {
            $cautions[] = (string) $warning;
        }
    }
    foreach ($cautions as $caution) {
        echo p202_flash('warn', $caution);
    }
    if (!$report['judged']) {
        echo p202_flash('info', 'Listed but not judged: ' . (string) $report['not_judged_because']);
    } else {
        $model = $report['model'];
        $classes = $report['totals']['classes'];
        $moved = $report['totals']['move_to_scale'];
        if ($moved !== null) {
            $pulled = (int) $classes['pull']['locations'] + (int) $classes['exclude']['locations'];
            $headline = MoveHeadline::html($moved, $metric, $pulled, $money); ?>
            <div class="p202-panel mb-3">
                <div class="p202-panel__body">
                    <p class="fs-5 mb-1"><?php echo $headline; ?></p>
                    <div class="form-text">At your winners' pace in this range, 10th to 90th percentile. More spend in a location usually costs more per sale, so treat it as the most the move is likely worth.</div>
                </div>
            </div>
        <?php } ?>
        <div class="p202-tiles mb-3">
            <div class="p202-tile is-muted">
                <div class="p202-tile__label">Target</div>
                <div class="p202-tile__value"><?php echo $metric === 'cpa' ? $money((float) $model['target']) : $e(number_format((float) $model['target'], 2) . 'x'); ?></div>
                <div class="p202-tile__sub"><?php echo $model['target_set'] ? 'as set' : ($model['target_basis'] === 'break_even' ? 'break-even: a sale costs what it earns' : "your account's own: your sales carry no income"); ?></div>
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
        <?php if ($report['level'] === 'country') {
            $onMap = [];
            foreach ($report['data'] as $row) {
                $code = strtoupper((string) ($row['country_code'] ?? ''));
                if ($code === '' || !WorldMap::drawn($code) || $row['class'] === null) {
                    continue;
                }
                $sure = match ($row['class']) {
                    'scale' => $row['chance_beats_target'],
                    'pull', 'exclude' => $row['chance_beats_target'] === null ? null : 1.0 - (float) $row['chance_beats_target'],
                    default => null,
                };
                $line = $row['location'] . ': ' . $classLabels[$row['class']];
                $bid = $bidText($row);
                $line .= ($bid === '' ? '' : ", bid $bid") . ($sure === null ? '' : ', ' . $percent((float) $sure) . ' sure');
                $onMap[$code] = ['class' => $row['class'], 'sure' => $sure === null ? null : (float) $sure, 'title' => $line];
            }
            if ($onMap !== []) { ?>
                <figure class="p202-geo-map">
                    <?php echo WorldMap::svg($onMap, 'Map of each country\'s verdict'); ?>
                    <figcaption class="p202-geo-map__legend">
                        <span><span class="p202-geo-map__key is-scale"></span>Scale</span>
                        <span><span class="p202-geo-map__key is-pull"></span>Pull back</span>
                        <span><span class="p202-geo-map__key is-exclude"></span>Exclude</span>
                        <span><span class="p202-geo-map__key is-keep"></span>Keep or too early</span>
                        <span><span class="p202-geo-map__key"></span>No cost or sales</span>
                        <span>Darker is surer. Point at a country for its call.</span>
                    </figcaption>
                </figure>
            <?php }
        } ?>
    <?php } ?>

    <?php
    // Last range's verdict beside each row, when both ranges were judged.
    $comparable = $report['judged'] && ($report['previous']['judged'] ?? false);
    if ($comparable) {
        $changed = 0;
        foreach ($report['data'] as $row) {
            if ($row['class'] !== null && ($row['previous_class'] ?? null) !== null && $row['previous_class'] !== $row['class']) {
                $changed++;
            }
        }
        $previousSpan = date('M j', (int) $report['previous']['time_from']) . ' to ' . date('M j', (int) $report['previous']['time_to']);
        ?>
        <p class="form-text"><?php echo $changed === 0
            ? 'No location changed its call since the range before (' . $e($previousSpan) . ').'
            : $e(number_format($changed)) . ($changed === 1 ? ' location changed its call' : ' locations changed their call') . ' since the range before (' . $e($previousSpan) . '), judged against this range\'s target.'; ?></p>
    <?php } ?>

    <div class="p202-table-wrap">
        <table class="table table-hover p202-table" id="geo-table">
            <caption class="visually-hidden">Each location and what to do about it, the ones to scale first</caption>
            <thead>
                <tr>
                    <th scope="col"><?php echo $e($levelNames[$report['level']]); ?></th>
                    <th scope="col">Do</th>
                    <th scope="col" class="num">Bid</th>
                    <th scope="col">Test budget</th>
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
                        <td><?php echo $e($row['location']);
                            if ($row['ambiguous'] ?? false) { ?><div class="form-text">every city of this name GeoIP gave no region for, so not in the lists below</div><?php } ?></td>
                        <td><?php if ($row['class'] !== null) { ?><span class="<?php echo $classTone[$row['class']]; ?>"><?php echo $e($classLabels[$row['class']]); ?></span><?php
                            if ($comparable) {
                                $was = $row['previous_class'] ?? null;
                                if ($was === null) { ?><div class="form-text">new this range</div><?php
                                } elseif ($was !== $row['class']) { ?><div class="form-text">was <?php echo $e($classLabels[$was] ?? $was); ?></div><?php }
                            }
                        } ?></td>
                        <td class="num"><?php echo $row['class'] === null ? '' : $e($bidText($row)); ?></td>
                        <td><?php
                            if (($row['call_at'] ?? null) !== null) { ?><div><?php echo $row['call_toward'] === 'scale' ? 'Likely a winner at about' : 'Likely pulled back at about'; ?> <?php echo $money((float) $row['call_at']); ?> spent</div><?php }
                            if (($row['stop_at'] ?? null) !== null) { ?><div class="form-text">Pull back at <?php echo $money((float) $row['stop_at']); ?> spent with no more sales</div><?php }
                        ?></td>
                        <td class="num"><?php echo $row['chance_beats_target'] === null ? '' : $percent((float) $row['chance_beats_target']); ?></td>
                        <td class="num"><?php echo $figure($row['estimate'] === null ? null : (float) $row['estimate']); ?></td>
                        <td class="num"><?php echo $row['estimate_low'] === null ? '' : $figure((float) $row['estimate_low']) . ' &ndash; ' . $figure((float) $row['estimate_high']); ?></td>
                        <td class="num"><?php echo $figure($row['seen'] === null ? null : (float) $row['seen']); ?></td>
                        <td class="num"><?php echo $money((float) $row['total_cost']); ?></td>
                        <td class="num"><?php echo number_format((float) $row['kept_sales']);
                            if ((int) $row['refunded_sales'] > 0) { ?><div class="form-text"><?php echo number_format((int) $row['refunded_sales']); ?> refunded</div><?php }
                            if (($row['sales_to_come'] ?? null) !== null && (float) $row['sales_to_come'] >= 0.5) { ?><div class="form-text">about <?php echo number_format((float) $row['sales_to_come']); ?> to come</div><?php }
                        ?></td>
                    </tr>
                <?php } ?>
            </tbody>
        </table>
    </div>
    <?php if ($report['judged'] || $report['unplaced']['locations'] > 0) { ?><p class="form-text"><?php if ($report['judged']) { ?>Each city starts from its country's result, and each country or region from your account's, and its own sales move it, so a few lucky sales are not called a winner. Sales are read as varying from day to day as much as your locations' do, so a run of good days is not either. Range is the 10th to 90th percentile. Scale and Pull back are 80% sure or more to beat or miss the target by 5%, half the smallest bid change, so a Keep can show 80% or more: likely ahead, by less than a bid change is worth. Exclude is 90% sure with enough seen. A bid change goes as far as the next dollar there still earns the target: a location 50% ahead gets +35%, not +50%, since the clicks a higher bid adds cost more than those it has. Under ROAS the chance also allows for how far one sale's value can stray. Sales are those kept after refunds; cost from the last 30 days counts only the share whose sales have had time to arrive, by how long your sales took over the 90 days before, and "to come" is what that cost will likely still bring. Test budget, for a location not yet called: about where its pace so far would call it, and the most it can spend with no further sale before it is pulled back, each its total spend in this range. <?php echo $e($floorsNote); ?><?php } ?><?php if ($report['unplaced']['locations'] > 0) { ?> <?php echo $unplacedLine($report['unplaced']); ?><?php } ?></p><?php } ?>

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

    <?php
    // Apply to Google Ads (GeoGoogleAdsPanel): nothing is written before Apply.
    $acting = $report['judged'] ? count(array_filter($report['data'], static fn (array $r): bool => in_array($r['class'], ['scale', 'pull', 'exclude'], true))) : 0;
    if ($gads['allowed'] && ($acting > 0 || $gads['preview'] !== null || $gads['applied'] !== null || $gads['error'] !== null)) {
        $query = array_diff_key($_GET, ['gads' => true]);
        $postTo = $self . ($query === [] ? '' : '?' . http_build_query($query));
        $campaignsLink = static fn (int $id): string => $self . '?' . http_build_query($query + ['gads' => (string) $id]) . '#geo-google-ads';
        ?>
        <div class="p202-panel mt-4" id="geo-google-ads">
            <div class="p202-panel__head"><h2 class="p202-panel__title">Apply to Google Ads</h2></div>
            <div class="p202-panel__body">
                <?php if ($gads['error'] !== null) {
                    echo p202_flash('bad', $gads['error']);
                }
                if ($gads['applied'] !== null) {
                    $applied = $gads['applied'];
                    $done = $applied['applied'];
                    $campaignLabel = GeoGoogleAdsPanel::campaignLabel($applied);
                    echo p202_flash('ok', $done === []
                        ? 'Nothing needed changing in ' . $campaignLabel . '.'
                        : 'Applied ' . count($done) . (count($done) === 1 ? ' change' : ' changes') . ' to ' . $campaignLabel . '. Read back from Google Ads, the campaign shows each one.');
                    if ($done !== []) {
                        echo GeoGoogleAdsPanel::table($done, 'The changes applied to the campaign');
                    }
                } elseif ($gads['preview'] !== null) {
                    $preview = $gads['preview'];
                    $campaignLabel = GeoGoogleAdsPanel::campaignLabel($preview);
                    $changes = $preview['changes'];
                    $check = $preview['google_check'];
                    foreach ($preview['warnings'] as $warning) {
                        echo p202_flash('warn', (string) $warning);
                    }
                    if ($check['accepted'] === false) {
                        echo p202_flash('bad', 'Google Ads would refuse these changes: ' . (string) $check['message']);
                    } elseif ($check['accepted'] === null && $changes !== []) {
                        echo p202_flash('warn', 'Google Ads could not check these changes just now: ' . (string) $check['message']);
                    } ?>
                    <p class="mb-2"><?php echo $changes === []
                        ? 'No new changes are available for <strong>' . $e($campaignLabel) . '</strong>.'
                        : 'These ' . count($changes) . ' changes would be written to <strong>' . $e($campaignLabel) . '</strong>. Bid percentages apply once to the effective current bid.'; ?></p>
                    <?php if ($changes !== []) {
                        echo GeoGoogleAdsPanel::table($changes, 'The changes Apply would write to the campaign');
                    }
                    if ($preview['left_alone'] !== []) { ?>
                        <details class="p202-disclosure mb-3">
                            <summary><?php echo count($preview['left_alone']) . (count($preview['left_alone']) === 1 ? ' location left alone' : ' locations left alone'); ?></summary>
                            <div class="p202-disclosure__body">
                                <ul class="mb-0">
                                    <?php foreach ($preview['left_alone'] as $alone) { ?>
                                        <li><?php echo $e($alone['location']); ?>: <?php echo $e($alone['reason']); ?></li>
                                    <?php } ?>
                                </ul>
                            </div>
                        </details>
                    <?php }
                    if ($changes !== [] && $check['accepted'] !== false) { ?>
                        <form method="post" action="<?php echo $e($postTo); ?>#geo-google-ads">
                            <?php echo GeoGoogleAdsPanel::carried($token, (int) $gads['destination'], $gads['campaign'], $gads['report'], $gads['all_sources']); ?>
                            <input type="hidden" name="gads_action" value="apply">
                            <input type="hidden" name="gads_plan" value="<?php echo $e($preview['plan']); ?>">
                            <div class="p202-form-actions">
                                <button type="submit" class="btn btn-primary">Apply <?php echo count($changes) . (count($changes) === 1 ? ' change' : ' changes'); ?></button>
                                <a class="btn btn-secondary" href="<?php echo $e($campaignsLink((int) $gads['destination'])); ?>">Choose another campaign</a>
                            </div>
                            <div class="form-text mt-2">If the campaign or these figures change before you press Apply, nothing is written and you are asked to preview again.</div>
                        </form>
                    <?php } else { ?>
                        <?php if ($preview['verification_pending']) { ?>
                            <form method="post" action="<?php echo $e($postTo); ?>#geo-google-ads">
                                <?php echo GeoGoogleAdsPanel::carried($token, (int) $gads['destination'], $gads['campaign'], $gads['report'], $gads['all_sources']); ?>
                                <input type="hidden" name="gads_action" value="preview">
                                <button type="submit" class="btn btn-primary">Check Google Ads again</button>
                            </form>
                        <?php } ?>
                        <a class="btn btn-secondary" href="<?php echo $e($campaignsLink((int) $gads['destination'])); ?>">Choose another campaign</a>
                    <?php }
                } elseif ($gads['campaigns'] !== null) {
                    foreach ($gads['campaigns']['notes'] as $note) {
                        echo p202_flash('warn', (string) $note);
                    }
                    $options = [];
                    foreach ($gads['campaigns']['campaigns'] as $campaign) {
                        $options[(string) $campaign['id']] = (string) $campaign['name'] . ' (campaign ' . $campaign['id'] . ')' . ($campaign['status'] === 'PAUSED' ? ' (paused)' : '')
                            . ($campaign['note'] !== null ? ': ' . (string) $campaign['note'] : '');
                    }
                    if ($options === []) {
                        echo '<p class="mb-0">This Google Ads account has no enabled or paused campaign.</p>';
                    } else { ?>
                        <form method="post" action="<?php echo $e($postTo); ?>#geo-google-ads">
                            <input type="hidden" name="token" value="<?php echo $e($token); ?>">
                            <input type="hidden" name="gads_action" value="preview">
                            <input type="hidden" name="gads_destination" value="<?php echo (int) $gads['destination']; ?>">
                            <?php echo GeoGoogleAdsPanel::reportField($gads['report']); ?>
                            <label class="form-label" for="geo-gads-campaign">Campaign</label>
                            <select class="form-select mb-2" id="geo-gads-campaign" name="gads_campaign" required>
                                <option value="">Choose a campaign</option>
                                <?php foreach ($options as $id => $label) { ?>
                                    <option value="<?php echo $e($id); ?>"><?php echo $e($label); ?></option>
                                <?php } ?>
                            </select>
                            <?php if (!isset($gads['report']['ppc_account_id'])) {
                                echo p202_flash('warn', 'Pick the traffic source account Google sends above, so only Google\'s clicks decide this campaign\'s bids.');
                            } ?>
                            <details class="p202-disclosure mb-3">
                                <summary>Advanced</summary>
                                <div class="p202-disclosure__body">
                                    <div class="form-check">
                                        <input class="form-check-input" type="checkbox" id="geo-gads-all" name="gads_all_sources" value="1">
                                        <label class="form-check-label" for="geo-gads-all">Judge on every traffic source's clicks</label>
                                        <div class="form-text">Off: the report must name Google's traffic source account, so another source's sales do not move Google's bids.</div>
                                    </div>
                                </div>
                            </details>
                            <div class="p202-form-actions"><button type="submit" class="btn btn-primary">Preview changes</button></div>
                        </form>
                    <?php }
                } elseif ($gads['destinations'] === []) { ?>
                    <p class="mb-0"><?php echo $gads['waiting'] > 0
                        ? 'Your Google Ads destination is not connected yet. Connect it on <a href="' . $e($base . '/tracking202/setup/destinations.php') . '">Setup › Destinations</a> to write these calls to a campaign.'
                        : 'Add a Google Ads destination on <a href="' . $e($base . '/tracking202/setup/destinations.php') . '">Setup › Destinations</a> to write these bids and exclusions to a campaign in one step.'; ?></p>
                <?php } else { ?>
                    <p class="mb-2">Write these calls to one Google Ads campaign: bid changes where it already shows, and exclusions that never cover a place it targets. You see every change before anything is sent.</p>
                    <div class="p202-form-actions">
                        <?php foreach ($gads['destinations'] as $id => $name) { ?>
                            <a class="btn btn-primary" href="<?php echo $e($campaignsLink($id)); ?>">Choose a campaign<?php echo count($gads['destinations']) > 1 ? ' in ' . $e($name) : ''; ?></a>
                        <?php } ?>
                    </div>
                <?php } ?>
            </div>
        </div>
    <?php } ?>

    <?php if (($report['exports_withheld_because'] ?? null) !== null) {
        echo p202_flash('info', 'No lists to paste: ' . (string) $report['exports_withheld_because']);
    } ?>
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
