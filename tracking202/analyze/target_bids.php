<?php

/**
 * Analyze › Target Bids: what a campaign's new customer is worth over a
 * horizon, and the cost per click, per sale and per 1,000 views that keeps
 * the profit the owner wants (Api\V3\Support\BidReport, as GET /reports/bids
 * and `p202 report bids` answer it).
 *
 * Every figure is filled from the campaign's own traffic and customers, or
 * a default, and the form below changes it: "Try these figures" answers
 * with the form as the whole of the economics, saving nothing; "Save for
 * this campaign" stores them (CampaignEconomics, the record PATCH
 * /campaigns/{id}/economics writes, held to the same Setup permission).
 */

declare(strict_types=1);

use Api\V3\Controllers\ReportsController;
use Api\V3\Exception\ValidationException;
use Api\V3\HttpException;
use Api\V3\Support\BidReport;
use Prosper202\Bids\CampaignEconomics;
use Prosper202\Conversion\ConversionLog;
use Prosper202\Database\Connection;
use Prosper202\Http\PostedId;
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
// Whose campaigns and clicks: the signed-in account's, as the other reports read them.
$accountId = (int) ($_SESSION['user_own_id'] ?? 0);
$canSave = isset($userObj) && $userObj->hasPermission('access_to_setup_section');
$input = ReportFilterInput::fromQuery($_GET, []);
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

$base = rtrim(get_absolute_url(), '/');
$self = $base . '/tracking202/analyze/target_bids.php';
$e = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

$conn = new Connection($db);
$economicsStore = new CampaignEconomics($conn);
$currencyContext = null;
try {
    $currencyContext = $economicsStore->formCurrency($accountId);
} catch (\Throwable $failure) {
    error_log('Analyze target bids: the form currency could not be read: ' . $failure->getMessage());
}
$campaigns = [];
$campaignsRead = true;
try {
    $campaigns = (new ConversionLog($conn))->campaigns($accountId);
} catch (\Throwable $failure) {
    error_log('Analyze target bids: the campaigns could not be read: ' . $failure->getMessage());
    $campaignsRead = false;
}

$campaignError = '';
$campaignId = null;
$campaignPicked = null;
if (isset($_GET['aff_campaign_id']) && $_GET['aff_campaign_id'] !== '') {
    $campaignId = PostedId::read($_GET['aff_campaign_id']);
    if ($campaignId === null || !isset($campaigns[$campaignId])) {
        $campaignError = 'That is not one of your campaigns.';
        $campaignId = null;
    }
} elseif (count($campaigns) === 1) {
    $campaignId = (int) array_key_first($campaigns);
} elseif ($campaigns !== [] && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    // None picked: the campaign that spent the most in the range (or, with
    // no cost recorded, had the most clicks), so the page opens on an answer.
    try {
        $topReports = new ReportsController($db, $accountId);
        $topWindow = ['time_from' => (string) (int) $time['from'], 'time_to' => (string) (int) $time['to'],
            'breakdown' => 'campaign', 'sort_dir' => 'DESC', 'limit' => '1'];
        foreach (['total_cost', 'total_clicks'] as $topSort) {
            $top = $topReports->breakdown($topWindow + ['sort' => $topSort])['data'][0] ?? null;
            if ($top !== null && (float) $top[$topSort] > 0 && isset($campaigns[(int) $top['id']])) {
                $campaignId = (int) $top['id'];
                $campaignPicked = $topSort;
                break;
            }
        }
    } catch (\Throwable $failure) {
        error_log('Analyze target bids: the top campaign could not be read: ' . $failure->getMessage());
    }
}

$query = static function (array $extra = []) use ($window, &$campaignId): string {
    $q = ['range' => $window['range']];
    if ($window['range'] === 'custom') {
        $q['from'] = $window['from'];
        $q['to'] = $window['to'];
    }
    if ($campaignId !== null) {
        $q['aff_campaign_id'] = (string) $campaignId;
    }

    return http_build_query($q + $extra);
};

// The form: what was posted, or the saved economics.
$formErrors = [];
$flash = '';
$tried = null;
$current = null;
$currentText = '';
$posted = null;
$postedVersion = $_POST['economics_currency_version'] ?? null;
$currencyChanged = 'The account currency changed. Review the figures in the current currency before continuing.';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $tokenGood = AUTH::check_csrf_token();
    $act = $_POST['act'] ?? null;
    $postedCampaign = PostedId::read($_POST['aff_campaign_id'] ?? null);
    if (!$tokenGood) {
        $flash = p202_flash('bad', 'Invalid or expired form token. Please reload the page and try again.');
    } elseif ($postedCampaign === null || !isset($campaigns[$postedCampaign])) {
        $flash = p202_flash('bad', 'The figures were not for one of your campaigns. Pick the campaign again.');
    } elseif ($act !== 'try' && $act !== 'save') {
        $flash = p202_flash('bad', 'The form was sent without saying whether to try or save the figures.');
    } elseif ($act === 'save' && !$canSave) {
        $flash = p202_flash('bad', 'Saving a campaign\'s figures needs access to Setup. You can still try them.');
    } elseif ($currencyContext === null || $postedVersion !== $currencyContext['version']) {
        $campaignId = $postedCampaign;
        $flash = p202_flash('bad', $currencyChanged);
    } else {
        $campaignId = $postedCampaign;
        $posted = [];
        foreach (CampaignEconomics::FIELDS as $field) {
            $raw = $_POST[$field] ?? '';
            $posted[$field] = is_string($raw) ? $raw : '';
        }
        $economics = CampaignEconomics::fromForm($_POST, $formErrors);
        $currentRaw = $_POST['current_cpc'] ?? '';
        $currentText = is_string($currentRaw) ? trim($currentRaw) : '';
        if ($currentText !== '') {
            if (preg_match('/^[0-9]{1,9}(\.[0-9]{1,8})?$/D', $currentText) === 1 && (float) $currentText > 0) {
                $current = (float) $currentText;
            } else {
                $formErrors['current_cpc'] = 'The cost per click paid now: a number above 0,'
                    . ' or nothing to use the campaign\'s average.';
            }
        }
        if ($formErrors !== []) {
            $flash = p202_flash(
                'bad',
                'The figures were not ' . ($act === 'save' ? 'saved' : 'tried') . ': see the fields marked below.'
            );
        } elseif ($act === 'save') {
            try {
                $written = $economicsStore->saveForCurrency(
                    $accountId,
                    $postedCampaign,
                    $economics,
                    $currencyContext['version']
                );
                if ($written === null) {
                    $posted = null;
                    $current = null;
                    $currentText = '';
                    $flash = p202_flash('bad', $currencyChanged);
                } elseif (!$written) {
                    $flash = p202_flash('bad', 'That campaign is not one of yours, or was deleted. Nothing was saved.');
                } else {
                    header('Location: ' . $self . '?' . $query(['saved' => '1']), true, 303);
                    exit;
                }
            } catch (\Throwable $failure) {
                error_log('Analyze target bids: the figures could not be saved: ' . $failure->getMessage());
                $flash = p202_flash('bad', 'The figures could not be saved. Try again in a moment;'
                    . ' if it keeps happening, the server log says why.');
            }
        } else {
            $tried = $economics;
        }
    }
}
if ($flash === '' && ($_GET['saved'] ?? null) === '1') {
    $flash = p202_flash(
        'ok',
        'Saved. These figures are this campaign\'s from now on, in the app, the API and the CLI.'
    );
}

$report = null;
$reportError = '';
$saved = null;
$savedRead = true;
if ($campaignId !== null) {
    try {
        $saved = $economicsStore->load($accountId, $campaignId);
    } catch (\Throwable $failure) {
        error_log('Analyze target bids: the saved figures could not be read: ' . $failure->getMessage());
        $savedRead = false;
    }
    if ($savedRead && $formErrors === []) {
        try {
            $bidReport = new BidReport($db, $accountId);
            $windowParams = ['time_from' => (string) (int) $time['from'], 'time_to' => (string) (int) $time['to']];
            $given = $tried !== null ? array_filter($tried, static fn ($v): bool => $v !== null) : [];
            $answer = $bidReport->forCampaign($campaignId, $windowParams, $given, $current, $tried === null)['data'];
            if ($tried !== null && (
                $answer['currency'] !== ($currencyContext['currency'] ?? null)
                || $economicsStore->formCurrency($accountId) !== $currencyContext
            )) {
                $tried = null;
                $posted = null;
                $currentText = '';
                $flash = p202_flash('bad', $currencyChanged);
            } else {
                $report = $answer;
            }
        } catch (ValidationException $refused) {
            $reportError = implode(' ', $refused->getFieldErrors() ?: [$refused->getMessage()]);
        } catch (\Throwable $failure) {
            if ($failure instanceof HttpException && $failure->getHttpStatus() < 500) {
                $reportError = $failure->getMessage() . '.';
            } else {
                // A DatabaseException's own message is "Internal server error"; its cause is the reason.
                $reason = ($failure->getPrevious() ?? $failure)->getMessage();
                error_log('Analyze target bids: the report failed: ' . $reason);
                $reportError = 'The bids could not be worked out. Try again in a moment;'
                    . ' if it keeps happening, the server log says why.';
            }
        }
    }
}
$form = $posted ?? CampaignEconomics::asForm($saved ?? CampaignEconomics::none());
$currency = (string) ($report['currency'] ?? $currencyContext['currency'] ?? 'USD');
$money = static fn (?float $v): string => $v === null ? '–' : dollar_format($v, $currency);
$pct = static fn (?float $v, int $places = 2): string => $v === null ? '–' : number_format($v, $places) . '%';

$labels = [
    'model' => ['Revenue model', 'Orders: a sale, with repeat orders. Subscription: a monthly price, with churn.'],
    'order_value' => ['Order value', 'What a sale brings in, or a subscription\'s monthly price.'],
    'gross_margin_pct' => ['Gross margin %', 'What is left of a sale after the cost of goods.'],
    'conv_rate_pct' => [
        'Conversion rate %',
        'Clicks that become a lead or a sale. Measured, it is taken low while few sales stand behind it.',
    ],
    'keep_profit_pct' => [
        'Profit to keep %', 'The share of a customer\'s profit not spent on ads. The most to bid keeps none.',
    ],
    'monthly_churn_pct' => ['Monthly churn %', 'Subscribers who cancel each month.'],
    'repeat_orders_per_year' => ['Repeat orders a year', 'Orders a customer places after the first, each year.'],
    'horizon_months' => ['Months to count', 'How far ahead a customer\'s revenue counts, 1 to 60.'],
    'payment_fees_pct' => ['Payment fees %', 'The processor\'s cut of each sale.'],
    'refund_rate_pct' => [
        'Refund rate %', 'Share of first-sale value refunded. A refunded customer buys nothing after.',
    ],
    'fixed_cost_per_customer' => [
        'Cost per customer', 'What each new customer costs besides the ads: onboarding, a sample, a call.',
    ],
    'close_rate_pct' => ['Close rate %', 'Leads that become customers. 100 when a lead is the sale.'],
    'platforms' => [
        'Ad platforms',
        'One per line: name, your CTR % there, and relative conversion % (100 is the same).'
            . ' Put names with commas in double quotes. None are assumed: leave blank or use [] for none.',
    ],
];
$common = ['model', 'order_value', 'gross_margin_pct', 'conv_rate_pct', 'keep_profit_pct'];
$sources = [
    'override' => 'this try', 'saved' => 'saved', 'measured' => 'measured',
    'payout' => 'campaign payout', 'default' => 'default',
];
$inUse = static function (string $field) use ($report): string {
    $input = $report['inputs'][$field] ?? null;
    if ($input === null || $input['value'] === null || in_array($input['source'], ['saved', 'override'], true)) {
        return '';
    }
    $value = is_float($input['value'])
        ? rtrim(rtrim(number_format($input['value'], 4, '.', ''), '0'), '.')
        : (string) $input['value'];

    return ($input['source'] === 'default' ? 'Default ' : 'Measured ') . $value;
};
$field = static function (string $name) use ($labels, $form, $formErrors, $inUse, $e, $report): string {
    [$label, $help] = $labels[$name];
    $id = 'econ-' . str_replace('_', '-', $name);
    $error = $formErrors[$name] ?? '';
    foreach ($formErrors as $key => $message) {
        if ($error === '' && str_starts_with((string) $key, $name . '.')) {
            $error = $message;
        }
    }
    $invalid = $error !== '' ? ' is-invalid' : '';
    $value = $form[$name] ?? '';
    $hint = $inUse($name);
    if ($name === 'model') {
        $control = '<select class="form-select' . $invalid . '" id="' . $id . '" name="model">'
            . '<option value=""' . ($value === '' ? ' selected' : '') . '>'
            . $e($hint !== '' ? 'Not given (' . strtolower($hint) . ')' : 'Not given') . '</option>';
        foreach (CampaignEconomics::MODELS as $model) {
            $control .= '<option value="' . $e($model) . '"' . ($value === $model ? ' selected' : '') . '>'
                . $e(ucfirst($model)) . '</option>';
        }
        if ($value !== '' && !in_array($value, CampaignEconomics::MODELS, true)) {
            $control .= '<option value="' . $e($value) . '" selected>' . $e($value) . '</option>';
        }
        $control .= '</select>';
    } elseif ($name === 'platforms') {
        // The format, not figures: a CTR here is yours to measure.
        $control = '<textarea class="form-control' . $invalid . '" id="' . $id . '" name="platforms" rows="5"'
            . ' placeholder="name, CTR %, converts %">' . $e($value) . '</textarea>';
    } else {
        $control = '<input type="text" inputmode="decimal" class="form-control' . $invalid . '" id="' . $id . '"'
            . ' name="' . $e($name) . '" value="' . $e($value) . '"'
            . ($hint !== '' ? ' placeholder="' . $e($hint) . '"' : '') . '>';
    }

    return '<div class="col-sm-6 col-lg-4"><label class="form-label" for="' . $id . '">' . $e($label) . '</label>'
        . $control
        . ($error !== '' ? '<div class="invalid-feedback">' . $e($error) . '</div>' : '')
        . '<div class="form-text">' . $e($help) . '</div></div>';
};
$verdicts = [
    'under_target' => ['p202-pill--good', 'At or under target'],
    'above_target' => ['p202-pill--warn', 'Above target, under the most'],
    'over_max' => ['p202-pill--bad', 'Over the most to bid'],
    'no_leads' => ['', 'No leads yet'],
    'too_few_sales' => ['', 'Too few sales to judge'],
    'no_cost' => ['', 'No cost recorded'],
];
$pill = static function (string $verdict) use ($verdicts, $e): string {
    [$tone, $text] = $verdicts[$verdict] ?? ['', $verdict];

    return '<span class="p202-pill' . ($tone !== '' ? ' ' . $tone : '') . '">' . $e($text) . '</span>';
};
$empty = static function (
    string $icon,
    string $title,
    string $body,
    string $action = '',
    string $href = ''
) use ($e): string {
    return '<div class="p202-empty">'
        . '<i class="bi ' . $e($icon) . ' p202-empty__icon"></i>'
        . '<strong class="p202-empty__title">' . $e($title) . '</strong>'
        . '<div>' . $e($body) . '</div>'
        . ($action === '' ? '' : '<div class="p202-empty__action"><a class="btn btn-primary btn-sm"'
            . ' href="' . $e($href) . '">' . $e($action) . '</a></div>')
        . '</div>';
};

$tile = static function (string $label, string $value, string $sub, string $tone = '') use ($e): string {
    return '<div class="p202-tile' . ($tone !== '' ? ' ' . $tone : '') . '">'
        . '<div class="p202-tile__label">' . $e($label) . '</div><div class="p202-tile__value">' . $e($value) . '</div>'
        . '<div class="p202-tile__sub">' . $e($sub) . '</div></div>';
};
$figure = static fn (float $v, string $thousands = ''): string
    => rtrim(rtrim(number_format($v, 4, '.', $thousands), '0'), '.');
$usedValue = static fn (mixed $v): string => match (true) {
    $v === null => '–',
    is_float($v) => $figure($v, ','),
    default => (string) $v,
};
$advancedSet = count(array_filter(
    array_diff_key($form, array_flip($common)),
    static fn (string $v): bool => trim($v) !== ''
)) + ($currentText !== '' ? 1 : 0);
$advancedOpen = $advancedSet > 0 || array_diff_key($formErrors, array_flip($common)) !== [];
$currentHint = ($report['current']['source'] ?? '') === 'measured'
    ? 'Measured ' . $figure((float) $report['current']['cpc'])
    : '';

template_top('Target Bids');
?>

<div class="p202-page-header">
    <div class="p202-page-header__icon"><i class="bi bi-bullseye"></i></div>
    <div class="p202-page-header__text">
        <h1 class="p202-page-header__title">Target Bids</h1>
        <p class="p202-page-header__desc">What a new customer is worth over their lifetime, and the cost per click,
            per sale and per 1,000 views to bid to keep your profit.</p>
    </div>
</div>

<?php if ($errors !== []) {
    echo p202_flash(
        'bad',
        'The range was not applied: ' . implode(' ', $errors) . ' The report still shows your previous range.'
    );
} ?>
<?php echo $flash; ?>

<?php echo p202_report_filter_bar([
    'action' => $self,
    'id' => 'bids-range',
    'range' => $rangeSpec,
    'filters' => [[
        'name' => 'aff_campaign_id', 'label' => 'Campaign', 'type' => 'select', 'any' => 'Pick a campaign',
        'options' => $campaigns, 'value' => $campaignId === null ? '' : (string) $campaignId, 'error' => $campaignError,
    ]],
    'note' => ($campaignPicked !== null
            ? 'Showing the campaign with the most ' . ($campaignPicked === 'total_cost' ? 'spend' : 'clicks')
                . ' in this range; pick another above. '
            : '')
        . 'Conversion rate, order value and refunds are measured over this range;'
        . ' repeat orders over all of the campaign\'s customers, churn over its last 90 days.'
        . ' The range is shared with your other reports.',
]); ?>

<?php if (!$campaignsRead) { ?>
    <?php echo p202_flash('bad', 'Your campaigns could not be read. Try again in a moment;'
        . ' if it keeps happening, the server log says why.'); ?>
<?php } elseif ($campaigns === []) { ?>
    <?php echo $empty(
        'bi-bullseye',
        'No campaigns yet',
        'Target bids are worked out per campaign. Add one in Setup, then send it traffic.',
        'Add a campaign',
        $base . '/tracking202/setup/aff_campaigns.php'
    ); ?>
<?php } elseif ($campaignId === null) { ?>
    <?php echo $empty(
        'bi-bullseye',
        'Pick a campaign',
        'Its target bids are worked out from its own clicks, leads and customers, and any figures you give it.'
    ); ?>
<?php } else { ?>
    <?php if (!$savedRead) {
        echo p202_flash('bad', 'This campaign\'s saved figures could not be read, so no bids are shown.'
            . ' The server log says why.');
    } elseif ($reportError !== '') {
        echo p202_flash('bad', $reportError);
    } elseif ($report !== null && $report['problems'] !== []) {
        echo p202_flash('warn', 'Not enough to work out bids yet: ' . implode(' ', $report['problems']));
    } ?>
    <?php if ($tried !== null && ($report['result'] ?? null) !== null) {
        echo p202_flash('info', 'These bids use the figures you tried. Nothing was saved.');
    } ?>
    <?php if ($report !== null) {
        echo \Prosper202\Conversion\Ledger\RevenueCurrencies::notice(
            $db,
            $accountId,
            (int) $time['from'],
            (int) $time['to']
        );
    } ?>

    <?php if ($report !== null && $report['result'] !== null) {
        $r = $report['result'];
        $c = $report['current'];
        $payback = $r['payback_months_target'];
        ?>
        <div class="p202-tiles">
            <?php
            echo $tile('Target CPC', $money($r['target_cpc']), 'most ' . $money($r['max_cpc']));
            echo $tile('Target cost per customer', $money($r['target_cpa']), 'most ' . $money($r['max_cpa']));
            echo $tile(
                'Customer profit',
                $money($r['lifetime_profit']),
                'first sale ' . $money($r['first_sale_profit'])
            );
            echo $tile(
                'Payback at target',
                $payback === null ? 'Not in horizon' : number_format($payback, 1) . ' mo',
                'target ROAS ' . number_format((float) $r['target_roas'], 2) . 'x'
            );
            if ($c !== null) {
                $tone = $c['verdict'] === 'under_target' ? 'is-good' : ($c['verdict'] === 'over_max' ? 'is-bad' : '');
                echo $tile('CPC now', $money($c['cpc']), $verdicts[$c['verdict']][1], $tone);
            }
            ?>
        </div>
        <?php if ($r['first_sale_loss']) {
            echo p202_flash('info', 'At the target, the first sale does not cover what the customer cost:'
                . ' the profit comes from what they buy later. The most to bid on the first sale alone is '
                . $money($r['first_sale_cpc']) . ' a click.');
        } ?>
        <?php if ($report['assumptions'] !== []) { ?>
            <div class="form-text mb-3"><?php echo $e(implode(' ', $report['assumptions'])); ?></div>
        <?php } ?>

        <div class="p202-panel mb-4">
            <div class="p202-panel__head"><h3 class="p202-panel__title">By ad platform</h3>
                <span class="p202-panel__sub">the click-through rate turns a cost per click
                    into a cost per 1,000 views</span>
            </div>
            <?php if ($report['platforms'] === []) { ?>
                <div class="p202-panel__body"><p class="mb-0">No ad platforms given. Add each one's
                    click-through rate under Advanced, Ad platforms, below, to see the most to pay per
                    1,000 views there.</p></div>
            <?php } else { ?>
            <div class="p202-table-wrap">
                <table class="table table-hover p202-table" id="bids-platforms">
                    <thead><tr><th>Platform</th><th class="num">CTR</th><th class="num">Converts</th>
                        <th class="num">Target CPC</th><th class="num">Most CPC</th>
                        <th class="num">Target CPM</th><th class="num">Most CPM</th></tr></thead>
                    <tbody>
                    <?php foreach ($report['platforms'] as $p) { ?>
                        <tr><td><?php echo $e($p['name']); ?></td>
                            <td class="num"><?php echo $e($pct($p['ctr_pct'])); ?></td>
                            <td class="num"><?php echo $e($pct($p['converts_pct'], 0)); ?></td>
                            <td class="num"><?php echo $e($money($p['target_cpc'])); ?></td>
                            <td class="num"><?php echo $e($money($p['max_cpc'])); ?></td>
                            <td class="num"><?php echo $e($money($p['target_cpm'])); ?></td>
                            <td class="num"><?php echo $e($money($p['max_cpm'])); ?></td></tr>
                    <?php } ?>
                    </tbody>
                </table>
            </div>
            <?php } ?>
        </div>

        <?php if ($report['traffic_sources'] !== []) { ?>
            <div class="p202-panel mb-4">
                <div class="p202-panel__head"><h3 class="p202-panel__title">By traffic source</h3>
                    <span class="p202-panel__sub">each source's conversion rate, weighed with the
                        campaign's and taken low while few sales stand behind it; judged from 10 sales</span>
                </div>
                <div class="p202-table-wrap">
                    <table class="table table-hover p202-table" id="bids-sources">
                        <thead><tr><th>Traffic source</th><th class="num">Clicks</th><th class="num">Leads</th>
                            <th class="num">Conv. rate</th><th class="num">Rate used</th><th class="num">CPC now</th>
                            <th class="num">Target CPC</th>
                            <th class="num">Most CPC</th><th>Where it stands</th></tr></thead>
                        <tbody>
                        <?php foreach ($report['traffic_sources'] as $s) { ?>
                            <tr><td><?php echo $e($s['name']); ?></td>
                                <td class="num"><?php echo number_format($s['clicks']); ?></td>
                                <td class="num"><?php echo number_format($s['leads']); ?></td>
                                <td class="num"><?php echo $e($pct($s['conv_rate_pct'])); ?></td>
                                <td class="num"><?php echo $e($pct($s['conv_rate_used_pct'])); ?></td>
                                <td class="num"><?php echo $e($money($s['avg_cpc'])); ?></td>
                                <td class="num"><?php echo $e($money($s['target_cpc'])); ?></td>
                                <td class="num"><?php echo $e($money($s['max_cpc'])); ?></td>
                                <td><?php echo $pill($s['verdict']); ?></td></tr>
                        <?php } ?>
                        </tbody>
                    </table>
                </div>
            </div>
        <?php } ?>

        <div class="p202-panel mb-4">
            <div class="p202-panel__head"><h3 class="p202-panel__title">What moves the target most</h3>
                <span class="p202-panel__sub">the target CPC if each figure were 20% better or worse</span>
            </div>
            <div class="p202-table-wrap">
                <table class="table table-hover p202-table" id="bids-drivers">
                    <thead><tr><th>Figure</th><th class="num">20% better</th><th class="num">20% worse</th></tr></thead>
                    <tbody>
                    <?php foreach ($report['drivers'] as $d) {
                        $better = $d['target_cpc_change_if_20pct_better'];
                        $worse = $d['target_cpc_change_if_20pct_worse'];
                        ?>
                        <tr><td><?php echo $e($d['label']); ?></td>
                            <td class="num"><?php echo $e(($better >= 0 ? '+' : '') . $money($better)); ?></td>
                            <td class="num"><?php echo $e(($worse >= 0 ? '+' : '') . $money($worse)); ?></td></tr>
                    <?php } ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php } ?>

    <form class="p202-panel mb-4" method="post" action="<?php echo $e($self . '?' . $query()); ?>" id="bids-economics">
        <div class="p202-panel__head"><h3 class="p202-panel__title">This campaign's figures</h3>
            <span class="p202-panel__sub">leave a figure empty to use the measured one or the default</span>
        </div>
        <div class="p202-panel__body">
            <input type="hidden" name="token" value="<?php echo $e((string) ($_SESSION['token'] ?? '')); ?>">
            <input type="hidden" name="aff_campaign_id" value="<?php echo $e((string) $campaignId); ?>">
            <input type="hidden" name="economics_currency_version" value="<?php echo $e($currencyContext['version'] ?? ''); ?>">
            <div class="row g-3 mb-3">
                <?php foreach ($common as $name) {
                    echo $field($name);
                } ?>
            </div>
            <details class="p202-disclosure mb-3"<?php
                echo $advancedOpen ? ' open' : ' data-p202-remember="bids-economics-advanced"'; ?>>
                <summary>Advanced <span class="p202-disclosure__hint"><?php
                    echo $advancedSet > 0
                        ? $e($advancedSet . ' set')
                        : 'churn, repeat orders, fees, refunds, platforms';
                ?></span></summary>
                <div class="p202-disclosure__body">
                    <div class="row g-3">
                        <?php foreach (array_diff(CampaignEconomics::FIELDS, $common) as $name) {
                            echo $field($name);
                        } ?>
                        <div class="col-sm-6 col-lg-4">
                            <label class="form-label" for="econ-current-cpc">CPC now</label>
                            <input type="text" inputmode="decimal"
                                class="form-control<?php
                                    echo isset($formErrors['current_cpc']) ? ' is-invalid' : ''; ?>"
                                id="econ-current-cpc" name="current_cpc" value="<?php echo $e($currentText); ?>"<?php
                                echo $currentHint !== '' ? ' placeholder="' . $e($currentHint) . '"' : ''; ?>>
                            <?php if (isset($formErrors['current_cpc'])) {
                                ?><div class="invalid-feedback"><?php echo $e($formErrors['current_cpc']); ?></div><?php
                            } ?>
                            <div class="form-text">What a click costs you now, to compare with the target.
                                Tried, never saved.</div>
                        </div>
                    </div>
                </div>
            </details>
            <div class="p202-form-actions">
                <button type="submit" class="btn btn-secondary" name="act" value="try">Try these figures</button>
                <?php if ($canSave) { ?>
                    <button type="submit" class="btn btn-primary" name="act"
                        value="save">Save for this campaign</button>
                <?php } ?>
            </div>
        </div>
    </form>

    <?php if ($report !== null) { ?>
        <details class="p202-disclosure mb-3" data-p202-remember="bids-inputs">
            <?php $measuredHint = $report['measured']['clicks'] . ' clicks, '
                . $report['measured']['leads'] . ' leads in this range'; ?>
            <summary>Where each figure came from <span class="p202-disclosure__hint"><?php
                echo $e($measuredHint); ?></span></summary>
            <div class="p202-disclosure__body">
                <div class="p202-table-wrap">
                    <table class="table p202-table" id="bids-inputs">
                        <thead><tr><th>Figure</th><th class="num">Used</th><th>From</th></tr></thead>
                        <tbody>
                        <?php foreach ($report['inputs'] as $name => $used) { ?>
                            <tr><td><?php echo $e($labels[$name][0] ?? $name); ?></td>
                                <td class="num"><?php echo $e($usedValue($used['value'])); ?></td>
                                <td><?php echo $e($sources[$used['source']] ?? $used['source']); ?></td></tr>
                        <?php } ?>
                            <tr><td><?php echo $e($labels['platforms'][0]); ?></td>
                                <td class="num"><?php echo count($report['platforms']) ?: '–'; ?></td>
                                <td><?php
                                    echo $e($sources[$report['platforms_source']] ?? $report['platforms_source']);
                                ?></td></tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </details>
    <?php } ?>
<?php } ?>

<?php template_bottom(); ?>
