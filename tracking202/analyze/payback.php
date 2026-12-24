<?php

/**
 * Analyze › Payback: how many months each traffic source takes to pay back
 * what a new paying customer cost, and lifetime value against that cost,
 * each with its likely range and a verdict, as GET /reports/payback and
 * `p202 ltv payback` answer it (PaybackController).
 *
 * The window is the reports' shared range, or the last 90 days while that
 * is shorter than four weeks and was not picked here (paybackWindow()):
 * a day's spend over a day's customers is no cost per customer. Lifetime
 * value is undiscounted, and said so. The gross margin is the one
 * figure Prosper202 cannot find: it is asked for once, with typical margins
 * to pick from, and saved for the account (PaybackMargin), so the API and
 * the CLI use it too. A margin typed under Advanced is for that view only
 * and travels in the URL with the other figures.
 */

declare(strict_types=1);

use Api\V3\Controllers\PaybackController;
use Api\V3\HttpException;
use Api\V3\Exception\ValidationException;
use Prosper202\Database\Connection;
use Prosper202\Ltv\Payback\PaybackMargin;
use Prosper202\Ltv\Payback\PaybackMeasures;
use Prosper202\Ltv\Payback\PaybackReport;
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
// Whose customers and spend: the signed-in account's, as the other reports read them.
$accountId = (int) ($_SESSION['user_own_id'] ?? 0);
$margins = new PaybackMargin(new Connection($db));
$base = rtrim(get_absolute_url(), '/');
$self = $base . '/tracking202/analyze/payback.php';
$e = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

// Saving the account's gross margin: the one write here, posted with the
// session's token, then back to the report as it was asked for (a margin
// typed for one view is dropped, so the saved one shows).
$saveError = '';
$refitError = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && array_key_exists('refit', $_POST)) {
    // Fitting the payback model now, as the daily maintenance does.
    if (!AUTH::csrf_token_matches($_POST['token'] ?? null)) {
        $refitError = 'The model was not refitted: the page had been open too long. Press Refit now again.';
    } else {
        try {
            (new PaybackController($db, $accountId))->refreshLearning([], []);
            header('Location: ' . $self . ($_GET === [] ? '' : '?' . http_build_query($_GET)), true, 303);
            exit;
        } catch (\Api\V3\Exception\ConflictException $thrown) {
            // Another fit of this account is running: its own words name it.
            $refitError = $thrown->getMessage();
        } catch (\Throwable $thrown) {
            error_log('Analyze payback: the model could not be fitted: ' . $thrown->getMessage());
            $refitError = 'The model could not be refitted; the figures below are from the last fit that worked,'
                . ' and why it failed is under What it learned from your customers.';
        }
    }
} elseif (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $posted = $_POST['margin'] ?? null;
    if (!AUTH::csrf_token_matches($_POST['token'] ?? null)) {
        $saveError = 'Your gross margin was not saved: the page had been open too long. Pick it again.';
    } elseif (
        !is_string($posted) || preg_match('/^[0-9]{1,3}(\.[0-9]{1,2})?$/D', trim($posted)) !== 1
        || !((float) trim($posted) > 0) || (float) trim($posted) > 100
    ) {
        $saveError = 'Your gross margin was not saved: give it as a percent above 0 and at most 100, for'
            . ' example 80.';
    } else {
        try {
            $margins->save($accountId, (float) trim($posted));
            $back = array_diff_key($_GET, ['gross_margin_pct' => true]);
            header('Location: ' . $self . ($back === [] ? '' : '?' . http_build_query($back)), true, 303);
            exit;
        } catch (\Throwable $thrown) {
            error_log('Analyze payback: the gross margin could not be saved: ' . $thrown->getMessage());
            $saveError = 'Your gross margin could not be saved. Try again in a moment; if it keeps happening,'
                . ' the server log says why.';
        }
    }
}

$input = ReportFilterInput::fromQuery($_GET, []);
$errors = array_diff_key($input->errors, ['page' => true, 'order' => true]);
if ($input->speaks && $errors === []) {
    $errors = $store->save($userId, [], $input->window);
}

$shared = grab_timeframe();
$sharedRange = AnalyzeReportController::windowOf($shared);
$time = AnalyzeReportController::paybackWindow($shared, $input->window !== null, date_default_timezone_get(), time());
$window = AnalyzeReportController::windowOf($time);
$rangeSpec = ['range' => $window['range'], 'from' => $window['from'], 'to' => $window['to']];
if (isset($errors['range'])) {
    $rangeSpec['error'] = $errors['range'];
}

// The figures as typed; PaybackController reads each strictly and names the
// one it refuses.
$fields = ['by', 'gross_margin_pct', 'other_spend', 'horizon_months', 'payback_window_months', 'target_ltv_cac'];
$given = [];
foreach ($fields as $name) {
    $raw = $_GET[$name] ?? '';
    $given[$name] = is_string($raw) ? trim($raw) : "\0";
}
$byLabels = ['ppc_network' => 'Traffic source', 'ppc_account' => 'Traffic source account', 'campaign' => 'Campaign'];

$answer = null;
$fieldErrors = [];
$failure = '';
$saved = null;
try {
    $saved = $margins->saved($accountId);
} catch (\Throwable $thrown) {
    error_log('Analyze payback: the saved gross margin could not be read: ' . $thrown->getMessage());
    $failure = 'Your saved gross margin could not be read. Try again in a moment; if it keeps happening, the'
        . ' server log says why.';
}
$hasMargin = $given['gross_margin_pct'] !== '' || $saved !== null;
if ($hasMargin && $failure === '') {
    $params = array_filter($given, static fn (string $v): bool => $v !== '') + [
        'time_from' => (string) (int) $time['from'],
        'time_to' => (string) (int) $time['to'],
        'limit' => '500',
    ];
    try {
        $answer = (new PaybackController($db, $accountId))->payback($params);
    } catch (ValidationException $refused) {
        $fieldErrors = $refused->getFieldErrors() ?: ['gross_margin_pct' => $refused->getMessage()];
    } catch (\Throwable $thrown) {
        if ($thrown instanceof HttpException && $thrown->getHttpStatus() < 500) {
            $failure = $thrown->getMessage() . '.';
        } else {
            // A DatabaseException's own message is "Internal server error"; its cause is the reason.
            $reason = ($thrown->getPrevious() ?? $thrown)->getMessage();
            error_log('Analyze payback: the report failed: ' . $reason);
            $failure = 'The payback could not be worked out. Try again in a moment; if it keeps happening,'
                . ' the server log says why.';
        }
    }
}

$currency = (string) ($answer['currency'] ?? 'USD');
$money = static fn (mixed $v): string => $v === null ? '–' : dollar_format((float) $v, $currency);
$months = static fn (mixed $v): string => $v === null ? 'Not in 600 months' : number_format((float) $v, 1) . ' mo';
$ratio = static fn (mixed $v): string => $v === null ? '–' : number_format((float) $v, 1) . 'x';
$pct = static fn (mixed $v): string => $v === null ? '–' : number_format((float) $v * 100, 1) . '%';
// A likely range as words: "5.8 to 10.2 mo", "5.8 mo to never".
$between = static function (mixed $low, mixed $high, callable $shown, string $never = 'never'): string {
    if ($low === null && $high === null) {
        return '';
    }
    $lowShown = $low === null ? $never : $shown($low);
    $highShown = $high === null ? $never : $shown($high);

    return $lowShown . ' to ' . $highShown;
};
$monthsShort = static fn (mixed $v): string => number_format((float) $v, 1);
$tones = ['ok' => ['is-good', 'p202-pill--good', 'Good'], 'warn' => ['', 'p202-pill--warn', 'Watch'],
    'bad' => ['is-bad', 'p202-pill--bad', 'Poor']];
$verdicts = [
    'scale' => ['p202-pill--good', 'Scale it'],
    'keep' => ['p202-pill--accent', 'Keep'],
    'unsure' => ['p202-pill--warn', 'Too early'],
    'cut' => ['p202-pill--bad', 'Cut back'],
];
$confidences = [
    'high' => 'High: the figures rest on enough cancellations and new customers to move little.',
    'medium' => 'Medium: they could move by a third or so as more customers pay for longer.',
    'low' => 'Low: few cancellations or new paying customers so far, so read the range, not the middle.',
];
$verdictPill = static function (?string $verdict, string $reason) use ($verdicts, $e): string {
    if ($verdict === null || !isset($verdicts[$verdict])) {
        return '<span class="p202-pill" title="' . $e($reason) . '">Not judged</span>';
    }

    return '<span class="p202-pill ' . $verdicts[$verdict][0] . '" title="' . $e($reason) . '">'
        . $e($verdicts[$verdict][1]) . '</span>';
};
$tile = static function (string $label, string $value, string $sub, ?string $mark = null) use ($tones, $e): string {
    $tone = $mark !== null ? ($tones[$mark][0] ?? '') : '';

    return '<div class="p202-tile' . ($tone !== '' ? ' ' . $tone : '') . '">'
        . '<div class="p202-tile__label">' . $e($label) . '</div><div class="p202-tile__value">' . $e($value) . '</div>'
        . '<div class="p202-tile__sub">' . $e($sub) . '</div></div>';
};
$empty = static function (string $title, string $body) use ($e): string {
    return '<div class="p202-empty"><i class="bi bi-hourglass-split p202-empty__icon"></i>'
        . '<strong class="p202-empty__title">' . $e($title) . '</strong><div>' . $e($body) . '</div></div>';
};
$errorOf = static function (string $name) use ($fieldErrors): string {
    $message = $fieldErrors[$name] ?? '';

    return is_string($message) ? $message : '';
};
$token = (string) ($_SESSION['token'] ?? '');
$query = $_SERVER['QUERY_STRING'] ?? '';
$action = $self . (is_string($query) && $query !== '' ? '?' . $query : '');
// The margin forms: a typical margin in one press, or the exact one.
$marginForms = static function (?float $current) use ($e, $token, $action): string {
    $presets = '';
    foreach (PaybackMargin::PRESETS as $label => $percent) {
        $pressed = $current !== null && abs($current - $percent) < 0.005 ? ' active' : '';
        $presets .= '<button type="submit" class="btn btn-outline-primary' . $pressed . '" name="margin" value="'
            . $e($percent) . '">' . $e($label) . ' <strong>' . $e($percent) . '%</strong></button>';
    }

    return '<form method="post" action="' . $e($action) . '" class="d-flex flex-wrap gap-2 mb-2"'
        . ' id="payback-margin-presets"><input type="hidden" name="token" value="' . $e($token) . '">'
        . $presets . '</form>'
        . '<form method="post" action="' . $e($action) . '" class="d-flex flex-wrap gap-2 align-items-center"'
        . ' id="payback-margin-exact"><input type="hidden" name="token" value="' . $e($token) . '">'
        . '<label class="form-label mb-0" for="payback-margin-input">Or your own</label>'
        . '<input class="form-control w-auto" size="6" id="payback-margin-input" name="margin"'
        . ' inputmode="decimal" placeholder="e.g. 72" value="' . $e($current === null ? '' : $current) . '">'
        . '<span>%</span><button type="submit" class="btn btn-primary">Save</button></form>';
};

// A custom range of the last 180 days, for a source too new to judge on a
// short range.
$longer = $self . '?' . http_build_query([
    'range' => 'custom',
    'from' => date('Y-m-d', strtotime('-179 days')),
    'to' => date('Y-m-d'),
] + array_diff_key(
    array_filter($given, static fn (string $v): bool => $v !== '' && $v !== "\0"),
    ['range' => true]
));

template_top('Payback');
?>

<div class="p202-page-header">
    <div class="p202-page-header__icon"><i class="bi bi-hourglass-split"></i></div>
    <div class="p202-page-header__text">
        <h1 class="p202-page-header__title">Payback</h1>
        <p class="p202-page-header__desc">Which traffic sources earn back what a paying customer costs, how soon, and
            how sure that is, from your spend and what your subscribers actually pay, refund, cancel and upgrade.</p>
    </div>
</div>

<?php if ($errors !== []) {
    echo p202_flash(
        'bad',
        'The range was not applied: ' . implode(' ', $errors) . ' The report still shows your previous range.'
    );
} ?>
<?php if ($saveError !== '') {
    echo p202_flash('bad', $saveError);
} ?>
<?php if ($refitError !== '') {
    echo p202_flash('bad', $refitError);
} ?>

<?php if ($saved === null && $failure === '') { ?>
    <div class="p202-panel mb-4" id="payback-margin-setup">
        <div class="p202-panel__head">
            <h3 class="p202-panel__title">One question first: what is your gross margin?</h3>
            <span class="p202-panel__sub">Prosper202 sees what customers pay, not what serving them costs you.
                Payback is counted in the profit you keep, so pick the closest or type your own. It is saved for
                your account, and the API and CLI use it too.</span>
        </div>
        <?php echo $marginForms(null); ?>
    </div>
<?php } elseif ($saved !== null) {
    $typed = $given['gross_margin_pct'] !== '' && !isset($fieldErrors['gross_margin_pct']);
    $marginLine = $typed
        ? 'Gross margin ' . $given['gross_margin_pct'] . '% for this view only; your saved margin is '
            . rtrim(rtrim(number_format($saved, 2, '.', ''), '0'), '.') . '%.'
        : 'Gross margin ' . rtrim(rtrim(number_format($saved, 2, '.', ''), '0'), '.') . '%, saved for your account.';
    ?>
    <details class="p202-disclosure mb-3" id="payback-margin-change">
        <summary><i class="bi bi-check2-circle"></i> <?php echo $e($marginLine); ?>
            <span class="p202-disclosure__hint">change</span></summary>
        <div class="p202-disclosure__body"><?php echo $marginForms($saved); ?></div>
    </details>
<?php } ?>

<?php echo p202_report_filter_bar([
    'action' => $self,
    'id' => 'payback-range',
    'range' => $rangeSpec,
    'filters' => [
        ['name' => 'by', 'label' => 'By', 'type' => 'select', 'any' => null,
            'options' => $byLabels, 'value' => $given['by'] === '' ? 'ppc_network' : $given['by'],
            'error' => $errorOf('by')],
        ['name' => 'gross_margin_pct', 'label' => 'Try another margin %', 'type' => 'text', 'advanced' => true,
            'placeholder' => $saved === null ? 'e.g. 80' : (string) $saved,
            'value' => $given['gross_margin_pct'], 'error' => $errorOf('gross_margin_pct'),
            'hint' => 'For this view only; your saved margin stays as it is.'],
        ['name' => 'other_spend', 'label' => 'Other spend', 'type' => 'text', 'advanced' => true,
            'value' => $given['other_spend'], 'error' => $errorOf('other_spend'),
            'hint' => 'Spend in this range no click carries (salaries, tools), for the blended figure.'],
        ['name' => 'horizon_months', 'label' => 'Months to count', 'type' => 'text', 'advanced' => true,
            'value' => $given['horizon_months'], 'error' => $errorOf('horizon_months'), 'placeholder' => '60',
            'hint' => 'How far ahead lifetime value counts gross profit, 12 to 240.'],
        ['name' => 'payback_window_months', 'label' => 'Pay back within', 'type' => 'text', 'advanced' => true,
            'value' => $given['payback_window_months'], 'error' => $errorOf('payback_window_months'),
            'placeholder' => '12', 'hint' => 'Months a customer has to earn back its cost, for the most it can cost.'],
        ['name' => 'target_ltv_cac', 'label' => 'Target LTV:CAC', 'type' => 'text', 'advanced' => true,
            'value' => $given['target_ltv_cac'], 'error' => $errorOf('target_ltv_cac'), 'placeholder' => '3',
            'hint' => 'The lifetime value a customer has to return over its cost, for the most it can cost.'],
    ],
    'advanced_hint' => 'another margin, other spend, months to count, cost targets',
    'note' => ($time['widened']
        ? 'Your reports\' range (' . ($sharedRange['range'] === 'custom'
            ? $sharedRange['from'] . ' to ' . $sharedRange['to'] : $sharedRange['range'])
            . ') is too short to judge payback on, so this shows the last '
            . AnalyzeReportController::PAYBACK_DEFAULT_DAYS . ' days; pick a range above to use another. '
        : '')
        . 'Spend and the new paying customers it brought are counted over this range, each customer by when the'
        . ' click they came through was made; what a customer pays, refunds, cancels and upgrades is measured on'
        . ' your subscribers as they stand. The range is shared with your other reports.',
]); ?>

<?php if (!$hasMargin && $failure === '') { ?>
    <?php echo $empty(
        'Pick your gross margin above',
        'Once it is set, every source gets a payback, a lifetime value against its cost, how sure each figure is,'
        . ' and what to do with it.'
    ); ?>
<?php } elseif ($fieldErrors !== []) { ?>
    <?php echo p202_flash('bad', 'Nothing was worked out: see the fields marked above.'); ?>
<?php } elseif ($failure !== '') { ?>
    <?php echo p202_flash('bad', $failure); ?>
<?php } elseif ($answer !== null) {
    $total = $answer['total'];
    $summary = $answer['summary'];
    $main = $total['main'];
    $view = $main !== null ? $total[$main] : null;
    $measured = $total['measured'];
    $paying = (int) ($main === 'blended' ? $total['new_customers'] : $total['paid_customers']);
    ?>
    <?php if (isset($total['problems'])) {
        echo p202_flash('warn', 'Not enough to judge the account yet: ' . implode(' ', $total['problems']));
    } ?>
    <?php if ($view !== null) {
        $spendNamed = $main === 'blended' ? 'All your spend' : 'Your paid traffic';
        $paybackRange = $between($view['payback_low'], $view['payback_high'], $monthsShort);
        $headline = match ($view['verdict']) {
            'scale' => $spendNamed . ' is worth scaling: a customer pays back in about '
                . number_format((float) $view['payback_months'], 1) . ' months and is worth '
                . $ratio($view['ltv_cac']) . ' what they cost.',
            'keep' => $spendNamed . ' earns back what it costs: a customer is worth ' . $ratio($view['ltv_cac'])
                . ' what they cost, ' . ($view['payback_months'] === null ? 'though it takes years to pay back.'
                    : 'paid back in about ' . number_format((float) $view['payback_months'], 1) . ' months.'),
            'cut' => $spendNamed . ' costs more than its customers are worth: each is worth about '
                . $ratio($view['ltv_cac']) . ' what they cost.',
            default => 'Too early to call ' . strtolower($spendNamed) . ': a customer looks worth about '
                . $ratio($view['ltv_cac']) . ' what they cost, but that could still land either side of break-even.',
        };
    ?>
        <div class="p202-panel mb-3" id="payback-headline">
            <div class="p202-panel__head">
                <h3 class="p202-panel__title"><?php echo $verdictPill($view['verdict'], $view['verdict_reason']); ?>
                    <?php echo $e($headline); ?></h3>
                <span class="p202-panel__sub"><?php echo $e($view['verdict_reason']); ?></span>
            </div>
        </div>
        <div class="p202-tiles">
            <?php
            echo $tile(
                'Payback',
                $months($view['payback_months']),
                $paybackRange === '' ? 'from gross profit' : 'likely ' . $paybackRange . ' months',
                $view['payback_mark']
            );
            echo $tile(
                'LTV:CAC',
                $ratio($view['ltv_cac']),
                'likely ' . $between($view['ltv_cac_low'], $view['ltv_cac_high'], $ratio, 'any')
                    . ', lifetime value ' . $money($total['ltv']) . ' over ' . (int) $answer['settings']['horizon_months']
                    . ' months, undiscounted',
                $view['ltv_cac_mark']
            );
            echo $tile(
                'Cost per paying customer',
                $money($view['cac']),
                number_format($paying) . ' new paying'
                    . ((int) $total['new_on_trial'] > 0 ? ', ' . number_format((int) $total['new_on_trial'])
                        . ' on trial' : '') . '; likely ' . $between($view['cac_low'], $view['cac_high'], $money)
            );
            echo $tile(
                'How sure',
                ucfirst((string) $view['confidence']),
                $confidences[$view['confidence']] ?? '',
                $view['confidence'] === 'high' ? 'ok' : ($view['confidence'] === 'low' ? 'bad' : null)
            );
            ?>
        </div>
    <?php } ?>
    <?php if ($paying < 10 && $view !== null) { ?>
        <div class="form-text mb-3" id="payback-few">
            Only <?php echo number_format($paying); ?> new paying
            <?php echo $paying === 1 ? 'customer' : 'customers'; ?> in this range, so the cost per customer could be
            far off. <a href="<?php echo $e($longer); ?>">See the last 180 days</a> for a steadier figure.
        </div>
    <?php } ?>
    <?php
    $started = $measured['arpa_start'] !== null && $measured['arpa'] !== null
        && abs($measured['arpa_start'] - $measured['arpa']) >= 0.005 * $measured['arpa'];
    $ratesLine = 'Measured on your subscribers: ' . $money($measured['arpa']) . ' a month per account'
        . ($started ? ' today, ' . $money($measured['arpa_start']) . ' when they began' : '')
        . ($measured['refund_rate'] !== null && $measured['refund_rate'] > 0
            ? ', ' . $pct($measured['refund_rate']) . ' of it refunded, so ' . $money($measured['arpa_kept']) . ' kept'
            : '')
        . '; customer churn ' . $pct($measured['logo_churn']) . ', revenue churn ' . $pct($measured['revenue_churn'])
        . ' and expansion ' . $pct($measured['expansion']) . ' a month. Good is payback in 12 months or less and'
        . ' LTV:CAC of 3 or more.';
    $caveats = [];
    $why = [];
    if ($measured['expansion_capped'] === true) {
        $why[] = 'it is held to what keeps a year\'s revenue retention at '
            . round(PaybackReport::MAX_NET_RETENTION_12M * 100) . '%, since a few large upgrades in a short'
            . ' history would otherwise compound into a lifetime value no business reaches';
    }
    if ($measured['expansion_weighed'] === true) {
        $why[] = 'your customers\' upgrades so far show only in part how long growth lasts, so '
            . $pct($measured['growth_weight']) . ' of it is believed (more as history builds), and revenue'
            . ' per account when customers began is taken back by the same rate';
    }
    if ($why !== []) {
        $caveats[] = 'Expansion measured ' . $pct($measured['expansion_measured']) . ' a month; the model uses '
            . $pct($measured['expansion']) . ': ' . implode('; ', $why) . '.';
    }
    if ($measured['other_currency_active'] > 0 && !isset($total['problems']['arpa'])) {
        $caveats[] = number_format((int) $measured['other_currency_active']) . ' active subscriptions bill in'
            . ' another currency than ' . $currency . ' and are not counted.';
    }
    if ((int) $total['untracked_new_customers'] > 0) {
        $caveats[] = number_format((int) $total['untracked_new_customers']) . ' new paying customers came with no'
            . ' traffic source; they count in the blended figure, not in any source.';
    }
    ?>
    <div class="form-text mb-3" id="payback-rates"><?php echo $e($ratesLine); ?></div>
    <?php if ($caveats !== []) { ?>
        <div class="form-text mb-3" id="payback-caveats"><?php echo $e(implode(' ', $caveats)); ?></div>
    <?php } ?>

    <div class="p202-panel mb-4">
        <div class="p202-panel__head">
            <h3 class="p202-panel__title">By <?php echo $e(strtolower($byLabels[$answer['by']])); ?></h3>
            <?php
            $counted = $summary['verdicts'];
            $parts = [];
            $verdictWords = ['scale' => 'worth scaling', 'keep' => 'to keep', 'unsure' => 'too early to call',
                'cut' => 'to cut back'];
            foreach ($verdictWords as $key => $words) {
                if ($counted[$key] > 0) {
                    $parts[] = number_format($counted[$key]) . ' ' . $words;
                }
            }
            $verdictLine = $parts === [] ? 'Hover a verdict to see why.'
                : implode(', ', $parts) . ($summary['spend_cut_share'] !== null && $summary['spend_cut_share'] > 0
                    ? '; the ones to cut back hold ' . $pct($summary['spend_cut_share']) . ' of the spend.' : '.');
            ?>
            <span class="p202-panel__sub"><?php echo $e($verdictLine); ?> A small source borrows the account's
                rates in proportion to how little it has seen, so one cancellation cannot swing it.</span>
        </div>
        <?php if ($answer['data'] === []) { ?>
            <?php
            echo $empty('No sources in this range', 'No source had spend or brought in a customer in this range.');
            ?>
        <?php } else { ?>
            <div class="p202-table-wrap">
                <table class="table table-hover p202-table" id="payback-sources">
                    <thead><tr><th>Source</th><th>Verdict</th><th class="num">Spend</th>
                        <th class="num">New paying</th><th class="num">Cost each</th><th class="num">Payback</th>
                        <th class="num">LTV:CAC</th><th class="num">Most each can cost</th></tr></thead>
                    <tbody>
                    <?php foreach ($answer['data'] as $row) {
                        $basis = $row['measured']['basis'];
                        $basisNote = $basis === 'source' ? '' : '<div class="form-text">'
                            . ($basis === 'account' ? 'account rates' : 'own rates '
                                . $e(round((float) $row['measured']['own_share'] * 100)) . '%, account the rest')
                            . '</div>';
                        $judgedRow = $row['problems'] === null;
                        $paybackRange = $judgedRow
                            ? $between($row['payback_low'], $row['payback_high'], $monthsShort) : '';
                        $ratioRange = $judgedRow
                            ? $between($row['ltv_cac_low'], $row['ltv_cac_high'], $ratio, 'any') : '';
                        $youngLabel = $row['learning']['young']['label'] ?? null;
                        $youngNote = is_string($youngLabel) && !str_contains((string) $row['verdict_reason'], $youngLabel)
                            ? '<div class="form-text">' . $e($youngLabel) . '</div>' : '';
                        $thin = $judgedRow && $row['confidence'] === 'low'
                            ? '<div class="form-text">Little to go on: read the range, not the middle</div>' : '';
                        $trial = (int) $row['new_on_trial'] > 0
                            ? '<div class="form-text">+' . number_format((int) $row['new_on_trial']) . ' on trial</div>'
                            : '';
                        ?>
                        <tr><td><?php echo $e($row['name'] ?? '#' . $row['id']) . $basisNote; ?></td>
                            <td><?php echo $verdictPill($row['verdict'], $row['verdict_reason']); ?>
                                <div class="form-text"><?php echo $e($row['verdict_reason']); ?></div>
                                <?php echo $thin . $youngNote; ?></td>
                            <td class="num"><?php echo $e($money($row['spend'])); ?></td>
                            <td class="num"><?php echo number_format((int) $row['new_customers']) . $trial; ?></td>
                            <td class="num"><?php echo $e($judgedRow ? $money($row['cac']) : '–'); ?></td>
                            <td class="num"><?php echo $e($judgedRow ? $months($row['payback_months']) : '–');
                            echo $paybackRange !== ''
                                ? '<div class="form-text">' . $e($paybackRange) . ' mo</div>' : '';
                            ?></td>
                            <td class="num"><?php echo $e($judgedRow ? $ratio($row['ltv_cac']) : '–');
                            echo $ratioRange !== '' ? '<div class="form-text">' . $e($ratioRange) . '</div>' : '';
                            ?></td>
                            <td class="num"><?php
                            $ceiling = $row['learning']['cac_ceiling'] ?? null;
                            echo $e($ceiling === null ? '–' : $money($ceiling['value']));
                            if ($ceiling !== null) {
                                echo '<div class="form-text">' . $e($ceiling['binding'] === 'payback'
                                    ? 'to pay back in ' . $ceiling['payback_window_months'] . ' mo'
                                    : 'for ' . $ratio($ceiling['target_ltv_cac']) . ' LTV:CAC') . '</div>';
                            }
                            ?></td></tr>
                    <?php } ?>
                    </tbody>
                </table>
            </div>
            <?php if ($answer['truncated'] === true) { ?>
                <div class="form-text mt-2" id="payback-truncated">
                    Only the first <?php echo number_format(count($answer['data'])); ?> rows are listed; more had
                    spend or brought in customers, and the account's totals count them all.
                    <?php echo $answer['by'] === 'ppc_network'
                        ? 'Choose a shorter range to see the rest.'
                        : 'Group by traffic source or choose a shorter range to see the rest.'; ?>
                </div>
            <?php } ?>
        <?php } ?>
    </div>

    <?php
    $learning = $answer['learning'];
    $fittedWhen = $learning['fitted_at'] === null ? null : date('M j, Y g:ia', (int) $learning['fitted_at']);
    $refitForm = '<form method="post" action="' . $e($action) . '" class="d-inline" id="payback-refit">'
        . '<input type="hidden" name="token" value="' . $e($token) . '">'
        . '<button type="submit" class="btn btn-outline-primary btn-sm" name="refit" value="1">Refit now</button></form>';
    ?>
    <div class="p202-panel mb-4" id="payback-learning">
        <div class="p202-panel__head">
            <h3 class="p202-panel__title">What it learned from your customers</h3>
            <span class="p202-panel__sub"><?php echo $e(match ($learning['status']) {
                'fitted' => 'Fitted ' . $fittedWhen . ' from your own data; it refits once a day.',
                'stale' => (string) $learning['reason'],
                'none' => 'Not fitted yet: the figures above are the measured ones. It fits once a day, or now.',
                default => 'The figures above are the measured ones: ' . $learning['reason'],
            }); ?> <?php echo $refitForm; ?></span>
        </div>
        <?php if ($learning['last_failure'] !== null) { ?>
            <div class="p202-panel__body" id="payback-learning-failure">
                <p class="mb-0"><?php echo $e($learning['last_failure']['message']); ?>
                    <?php echo $e($learning['last_failure']['failures'] > 1
                        ? '(' . $learning['last_failure']['failures'] . ' times in a row.)' : ''); ?>
                    The hourly maintenance tries again from
                    <?php echo $e(date('M j, g:ia', (int) $learning['last_failure']['next_attempt_at'])); ?>.</p>
            </div>
        <?php } ?>
        <?php if (isset($learning['churn_model'])) {
            $sentences = [];
            if ($learning['churn_model'] !== null) {
                $sentences[] = ['How long subscribers stay', $learning['churn_model']['reason']];
            }
            if (($learning['shared_benchmark'] ?? null) !== null) {
                $sentences[] = ['Shared benchmark', $learning['shared_benchmark']['sentence']];
            }
            if ($learning['repeat_model'] !== null && $learning['repeat_model']['reason'] !== null) {
                $sentences[] = ['How often buyers come back', $learning['repeat_model']['reason']];
            }
            $sentences[] = ['Track record', $learning['backtest']['track_record']];
            $share = (float) ($learning['counts']['sampled_share'] ?? 1.0);
            if ($share < 1.0) {
                $sentences[] = ['Sample', 'Your book is large, so the model was fitted on '
                    . max(1, (int) round($share * 100)) . '% of your customers, the same ones on every fit and each read whole, so'
                    . ' the fit stays within what one server request can hold. Ranges come from that sample.'];
            }
            if ($learning['bias_correction'] !== null) {
                $factor = (float) $learning['bias_correction']['factor'];
                $sentences[] = ['Correction', abs($factor - 1) < 0.005
                    ? 'Past forecasts were not off in one direction enough to correct.'
                    : 'Past forecasts ran ' . ($factor > 1 ? 'low' : 'high') . ', so forecasts are '
                        . ($factor > 1 ? 'raised' : 'lowered') . ' by ' . number_format(abs($factor - 1) * 100, 1)
                        . '%: the measured miss, counted at ' . round((float) $learning['bias_correction']['z'] * 100)
                        . '% for how many past forecasts it rests on.'];
            }
            $calibration = $learning['range_calibration'];
            if ($calibration['basis'] === 'conformal') {
                $sentences[] = ['Ranges', 'Past 80% ranges held the outcome ' . $pct($calibration['coverage_before'])
                    . ' of the time, ' . ($calibration['factor'] > 1.0
                        ? 'so ranges are widened ' . number_format((float) $calibration['factor'], 2)
                            . ' times to hold it 80% of the time.'
                        : 'so they are used as they are.')];
            }
            if ($learning['early_signals'] !== null) {
                $sentences[] = ['First week', $learning['early_signals']['reason']];
            }
            $sentences[] = ['Small sources', 'A source counts its own cancellations in proportion to how many it'
                . ' has seen against how much sources really differ in your data, and the account\'s for the rest.'];
            foreach ($learning['caveats'] as $caveat) {
                $sentences[] = [$caveat['label'], $caveat['text']];
            }
            ?>
            <div class="p202-panel__body" id="payback-learning-notes">
                <?php foreach ($sentences as [$label, $text]) { ?>
                    <p class="mb-2"><strong><?php echo $e($label); ?>.</strong> <?php echo $e($text); ?></p>
                <?php } ?>
            </div>
        <?php } ?>
    </div>

    <?php if (($total['levers'] ?? null) !== null) { ?>
        <div class="p202-panel mb-4">
            <div class="p202-panel__head"><h3 class="p202-panel__title">What would shorten it</h3>
                <span class="p202-panel__sub">the account's payback and LTV:CAC with one figure changed</span>
            </div>
            <div class="p202-table-wrap">
                <table class="table table-hover p202-table" id="payback-levers">
                    <thead><tr><th>Change</th><th class="num">Payback</th><th class="num">Cash payback</th>
                        <th class="num">LTV:CAC</th></tr></thead>
                    <tbody>
                    <?php foreach ($total['levers'] as $lever) { ?>
                        <tr><td><?php echo $e($lever['label']); ?></td>
                            <td class="num"><?php echo $e($months($lever['payback_months'])); ?></td>
                            <td class="num"><?php echo $e($months($lever['cash_payback_months'])); ?></td>
                            <td class="num"><?php echo $e($ratio($lever['ltv_cac'])); ?></td></tr>
                    <?php } ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php } ?>
    <?php
    $methodLine = 'Churn counts cancellations in the last ' . PaybackMeasures::CHURN_WINDOW_DAYS . ' days over the'
        . ' months each subscription was billing in them, so a cancelled trial is not a lost customer; refunds,'
        . ' revenue churn and expansion are read over the last ' . PaybackMeasures::REVENUE_MONTHS
        . ' complete months, in ' . $currency . ', and a renewal paid a month late is not lost revenue. A customer'
        . ' counts once they have paid. Lifetime value sums gross profit as it comes, not discounted to today.'
        . ' Likely ranges are 80%'
        . ' ranges from how many cancellations and new paying customers each figure rests on.';
    if (in_array($learning['status'], ['fitted', 'stale'], true)) {
        $methodLine = 'Each source\'s figures are forecasts from the model fitted on all your customers: how long'
            . ' subscribers of each age stay, how often buyers come back, what each source does differently (as far'
            . ' as its own customers show it), the season it signed up in and its new customers\' first weeks.'
            . ' Ranges are 80% ranges from the model\'s uncertainty, the customers\' own ups and downs and the cost'
            . ' per customer, widened where past ranges missed. The most each customer can cost uses the cautious'
            . ' end of the range. The measured figures stay in the API beside them.';
    }
    ?>
    <div class="form-text mb-3"><?php echo $e($methodLine); ?></div>
<?php } ?>

<?php template_bottom(); ?>
