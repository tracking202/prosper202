<?php

/**
 * Analyze › Payback: how many months each traffic source takes to pay back
 * what a new customer cost, and lifetime value against that cost, as GET
 * /reports/payback and `p202 ltv payback` answer it (PaybackController).
 *
 * The window is the reports' shared range. The gross margin is the owner's
 * to give and travels in the URL with the other figures, so a link is the
 * report; nothing on this page is stored.
 */

declare(strict_types=1);

use Api\V3\Controllers\PaybackController;
use Api\V3\Exception\HttpException;
use Api\V3\Exception\ValidationException;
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
$self = $base . '/tracking202/analyze/payback.php';
$e = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

// The figures as typed; PaybackController reads each strictly and names the
// one it refuses.
$fields = ['by', 'gross_margin_pct', 'other_spend', 'annual_discount_pct', 'horizon_months'];
$given = [];
foreach ($fields as $name) {
    $raw = $_GET[$name] ?? '';
    $given[$name] = is_string($raw) ? trim($raw) : "\0";
}
$byLabels = ['ppc_network' => 'Traffic source', 'ppc_account' => 'Traffic source account', 'campaign' => 'Campaign'];

$answer = null;
$fieldErrors = [];
$failure = '';
if ($given['gross_margin_pct'] !== '') {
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
$tones = ['ok' => ['is-good', 'p202-pill--good', 'Good'], 'warn' => ['', 'p202-pill--warn', 'Watch'],
    'bad' => ['is-bad', 'p202-pill--bad', 'Poor']];
$pill = static function (?string $mark) use ($tones, $e): string {
    if ($mark === null || !isset($tones[$mark])) {
        return '<span class="p202-pill">–</span>';
    }

    return '<span class="p202-pill ' . $tones[$mark][1] . '">' . $e($tones[$mark][2]) . '</span>';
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

template_top('Payback');
?>

<div class="p202-page-header">
    <div class="p202-page-header__icon"><i class="bi bi-hourglass-split"></i></div>
    <div class="p202-page-header__text">
        <h1 class="p202-page-header__title">Payback</h1>
        <p class="p202-page-header__desc">How many months each traffic source takes to earn back what a new customer
            cost, and what a customer is worth against that cost (LTV:CAC), from your spend and your subscribers'
            revenue, churn and expansion.</p>
    </div>
</div>

<?php if ($errors !== []) {
    echo p202_flash(
        'bad',
        'The range was not applied: ' . implode(' ', $errors) . ' The report still shows your previous range.'
    );
} ?>

<?php echo p202_report_filter_bar([
    'action' => $self,
    'id' => 'payback-range',
    'range' => $rangeSpec,
    'filters' => [
        ['name' => 'by', 'label' => 'By', 'type' => 'select', 'any' => null,
            'options' => $byLabels, 'value' => $given['by'] === '' ? 'ppc_network' : $given['by'],
            'error' => $errorOf('by')],
        ['name' => 'gross_margin_pct', 'label' => 'Gross margin %', 'type' => 'text', 'placeholder' => 'e.g. 80',
            'value' => $given['gross_margin_pct'], 'error' => $errorOf('gross_margin_pct')],
        ['name' => 'other_spend', 'label' => 'Other spend', 'type' => 'text', 'advanced' => true,
            'value' => $given['other_spend'], 'error' => $errorOf('other_spend'),
            'hint' => 'Spend in this range no click carries (salaries, tools), for the blended figure.'],
        ['name' => 'annual_discount_pct', 'label' => 'Annual plan discount %', 'type' => 'text', 'advanced' => true,
            'value' => $given['annual_discount_pct'], 'error' => $errorOf('annual_discount_pct'),
            'hint' => 'What yearly plans save; moves the cash payback, 0 to 90.'],
        ['name' => 'horizon_months', 'label' => 'Months to count', 'type' => 'text', 'advanced' => true,
            'value' => $given['horizon_months'], 'error' => $errorOf('horizon_months'), 'placeholder' => '60',
            'hint' => 'How far ahead lifetime value counts gross profit, 12 to 240.'],
    ],
    'advanced_hint' => 'other spend, annual discount, months to count',
    'note' => 'Spend and new customers are counted over this range; revenue per account, churn and expansion are your'
        . ' subscribers\' as they stand. The range is shared with your other reports.',
]); ?>

<?php if ($given['gross_margin_pct'] === '') { ?>
    <?php echo $empty(
        'Enter your gross margin',
        'Prosper202 knows what your customers pay, not what it costs you to serve them. Payback is counted in gross'
        . ' profit, so give your gross margin as a percent of revenue, for example 80, and press Apply.'
    ); ?>
<?php } elseif ($fieldErrors !== []) { ?>
    <?php echo p202_flash('bad', 'Nothing was worked out: see the fields marked above.'); ?>
<?php } elseif ($failure !== '') { ?>
    <?php echo p202_flash('bad', $failure); ?>
<?php } elseif ($answer !== null) {
    $total = $answer['total'];
    $view = $total['main'] !== null ? $total[$total['main']] : null;
    $measured = $total['measured'];
    ?>
    <?php if (isset($total['problems'])) {
        echo p202_flash('warn', 'Not enough to judge the account yet: ' . implode(' ', $total['problems']));
    } ?>
    <?php if ($view !== null) { ?>
        <div class="p202-tiles">
            <?php
            $spendNamed = $total['main'] === 'blended' ? 'with other spend' : 'paid traffic';
            echo $tile('Payback', $months($view['payback_months']), $spendNamed, $view['payback_mark']);
            echo $tile('Cash payback', $months($view['cash_payback_months']), 'with yearly plans paid up front');
            $ltvNamed = 'lifetime value ' . $money($total['ltv']);
            echo $tile('LTV:CAC', $ratio($view['ltv_cac']), $ltvNamed, $view['ltv_cac_mark']);
            $newNamed = number_format((int) $total['new_customers']) . ' new customers';
            echo $tile('Cost per new customer', $money($view['cac']), $newNamed);
            ?>
        </div>
    <?php } ?>
    <?php
    $ratesLine = 'Revenue per account ' . $money($measured['arpa']) . ' a month, customer churn '
        . $pct($measured['logo_churn']) . ', revenue churn ' . $pct($measured['revenue_churn'])
        . ' and expansion ' . $pct($measured['expansion']) . ' a month, ' . $pct($measured['annual_share'])
        . ' billed yearly. Good: payback in 12 months or less and LTV:CAC of 3 or more.';
    $caveats = [];
    if ($measured['basis_reason'] !== null) {
        $caveats[] = $measured['basis_reason'];
    }
    if ($measured['expansion_capped'] === true) {
        $caveats[] = 'Expansion measured ' . $pct($measured['expansion_measured']) . ' a month; the model uses '
            . $pct($measured['expansion']) . ', the most that keeps a year\'s revenue retention at '
            . round(PaybackReport::MAX_NET_RETENTION_12M * 100) . '%, since a few large upgrades in a short'
            . ' history would otherwise compound into a lifetime value no business reaches.';
    }
    if ($measured['other_currency_active'] > 0 && !isset($total['problems']['arpa'])) {
        $caveats[] = number_format((int) $measured['other_currency_active']) . ' active subscriptions bill in'
            . ' another currency than ' . $currency . ' and are not counted.';
    }
    ?>
    <div class="form-text mb-3"><?php echo $e($ratesLine); ?></div>
    <?php if ($caveats !== []) { ?>
        <div class="form-text mb-3" id="payback-caveats"><?php echo $e(implode(' ', $caveats)); ?></div>
    <?php } ?>

    <div class="p202-panel mb-4">
        <div class="p202-panel__head">
            <h3 class="p202-panel__title">By <?php echo $e(strtolower($byLabels[$answer['by']])); ?></h3>
            <span class="p202-panel__sub">a source with fewer than <?php echo PaybackReport::MIN_PAYING_CUSTOMERS; ?>
                paying customers uses the account's revenue, churn and expansion with its own cost</span>
        </div>
        <?php if ($answer['data'] === []) { ?>
            <?php
            echo $empty('No sources in this range', 'No source had spend or brought in a customer in this range.');
            ?>
        <?php } else { ?>
            <div class="p202-table-wrap">
                <table class="table table-hover p202-table" id="payback-sources">
                    <thead><tr><th>Source</th><th class="num">Spend</th><th class="num">New customers</th>
                        <th class="num">Cost each</th><th class="num">Payback</th><th class="num">LTV</th>
                        <th class="num">LTV:CAC</th></tr></thead>
                    <tbody>
                    <?php foreach ($answer['data'] as $row) {
                        $accountRates = $row['measured']['basis'] === 'account'
                            ? '<div class="form-text">account rates</div>' : '';
                        $paybackShown = $row['problems'] !== null ? '–' : $months($row['payback_months']);
                        ?>
                        <tr><td><?php echo $e($row['name'] ?? '#' . $row['id']) . $accountRates; ?></td>
                            <td class="num"><?php echo $e($money($row['spend'])); ?></td>
                            <td class="num"><?php echo number_format((int) $row['new_customers']); ?></td>
                            <td class="num"><?php echo $e($money($row['cac'])); ?></td>
                            <td class="num"><?php echo $e($paybackShown) . ' ' . $pill($row['payback_mark']); ?></td>
                            <td class="num"><?php echo $e($money($row['ltv'])); ?></td>
                            <td class="num"><?php
                                echo $e($ratio($row['ltv_cac'])) . ' ' . $pill($row['ltv_cac_mark']);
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
    $methodLine = 'Churn counts cancellations in the last ' . PaybackMeasures::CHURN_WINDOW_DAYS . ' days; revenue'
        . ' churn and expansion compare monthly-billed revenue month on month over the last '
        . PaybackMeasures::REVENUE_MONTHS . ' complete months, in ' . $currency . '.';
    ?>
    <div class="form-text mb-3"><?php echo $e($methodLine); ?></div>
<?php } ?>

<?php template_bottom(); ?>
