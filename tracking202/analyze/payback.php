<?php

/**
 * Analyze › Payback: how many months each traffic source takes to pay back
 * what a new paying customer cost, and lifetime value against that cost,
 * each with its likely range and a verdict, as GET /reports/payback and
 * `p202 ltv payback` answer it (PaybackController).
 *
 * The window is the reports' shared range. The gross margin is the one
 * figure Prosper202 cannot find: it is asked for once, with typical margins
 * to pick from, and saved for the account (PaybackMargin), so the API and
 * the CLI use it too. A margin typed under Advanced is for that view only
 * and travels in the URL with the other figures.
 */

declare(strict_types=1);

use Api\V3\Controllers\PaybackController;
use Api\V3\Exception\HttpException;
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
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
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

$time = grab_timeframe();
$window = AnalyzeReportController::windowOf($time);
$rangeSpec = ['range' => $window['range'], 'from' => $window['from'], 'to' => $window['to']];
if (isset($errors['range'])) {
    $rangeSpec['error'] = $errors['range'];
}

// The figures as typed; PaybackController reads each strictly and names the
// one it refuses.
$fields = ['by', 'gross_margin_pct', 'other_spend', 'horizon_months'];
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
    } catch (HttpException $refused) {
        $failure = $refused->getMessage() . '.';
    } catch (\Throwable $thrown) {
        error_log('Analyze payback: the report failed: ' . $thrown->getMessage());
        $failure = 'The payback could not be worked out. Try again in a moment; if it keeps happening,'
            . ' the server log says why.';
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
    ],
    'advanced_hint' => 'another margin, other spend, months to count',
    'note' => 'Spend and new paying customers are counted over this range; what a customer pays, refunds, cancels'
        . ' and upgrades is measured on your subscribers as they stand. The range is shared with your other reports.',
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
                    . ', lifetime value ' . $money($total['ltv']),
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
                        <th class="num">LTV:CAC</th></tr></thead>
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
                        $trial = (int) $row['new_on_trial'] > 0
                            ? '<div class="form-text">+' . number_format((int) $row['new_on_trial']) . ' on trial</div>'
                            : '';
                        ?>
                        <tr><td><?php echo $e($row['name'] ?? '#' . $row['id']) . $basisNote; ?></td>
                            <td><?php echo $verdictPill($row['verdict'], $row['verdict_reason']); ?>
                                <div class="form-text"><?php echo $e($row['verdict_reason']); ?></div></td>
                            <td class="num"><?php echo $e($money($row['spend'])); ?></td>
                            <td class="num"><?php echo number_format((int) $row['new_customers']) . $trial; ?></td>
                            <td class="num"><?php echo $e($judgedRow ? $money($row['cac']) : '–'); ?></td>
                            <td class="num"><?php echo $e($judgedRow ? $months($row['payback_months']) : '–');
                            echo $paybackRange !== ''
                                ? '<div class="form-text">' . $e($paybackRange) . ' mo</div>' : '';
                            ?></td>
                            <td class="num"><?php echo $e($judgedRow ? $ratio($row['ltv_cac']) : '–');
                            echo $ratioRange !== '' ? '<div class="form-text">' . $e($ratioRange) . '</div>' : '';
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
        . ' counts once they have paid. Likely ranges are 80%'
        . ' ranges from how many cancellations and new paying customers each figure rests on.';
    ?>
    <div class="form-text mb-3"><?php echo $e($methodLine); ?></div>
<?php } ?>

<?php template_bottom(); ?>
