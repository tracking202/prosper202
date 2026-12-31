<?php

declare(strict_types=1);

/**
 * Overview › Late Sales: the recent days' sales still to come.
 *
 * A click today may buy next week, so the last days' cost per sale reads too
 * high until their sales are in. This page shows each recent day and each
 * traffic source with the sales seen, the sales expected once its clicks
 * have had the horizon to convert, and cost per sale and ROI both ways. The
 * figures are GET /reports/late-sales's, from the same controller
 * (Prosper202\Report\LateSales says how they are worked out).
 *
 * The days end now, so the page has no date range: its own small form, read
 * by the controller, which refuses a bad value by name.
 */

use Api\V3\Controllers\ReportsController;
use Api\V3\Exception\ValidationException;
use Prosper202\Database\Connection;
use Prosper202\DataEngine\DataScope;
use Prosper202\Report\LateSales\LagCurve;

include_once dirname(__DIR__, 2) . '/202-config/connect.php';

AUTH::require_user();
AUTH::require_permissions('access_to_campaign_data');
AUTH::set_timezone($_SESSION['user_timezone']);

$base = rtrim(get_absolute_url(), '/');
$self = $base . '/tracking202/overview/late-sales.php';
$e = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

/** The form's fields, as the controller names them; anything else in the URL is not passed on. */
const P202_LATE_SALES_FIELDS = ['ppc_network_id', 'days', 'horizon', 'history', 'fallback_curve'];

$asked = [];
$unread = [];
foreach (P202_LATE_SALES_FIELDS as $field) {
    if (!isset($_GET[$field])) {
        continue;
    }
    if (!is_string($_GET[$field])) {
        $unread[] = str_replace('_', ' ', $field);
    } elseif ($_GET[$field] !== '') {
        $asked[$field] = $_GET[$field];
    }
}

// Whose clicks: the signed-in account's, as the other reports read them.
$accountId = DataScope::userId();
$report = null;
$problem = null;
$sources = [];
$currency = 'USD';
if ($accountId === null) {
    $problem = 'Late sales are worked out for one account\'s traffic sources; this session reads every account\'s clicks.';
} else {
    try {
        $conn = new Connection($db);
        $stmt = $conn->prepareRead('SELECT ppc_network_id, ppc_network_name FROM 202_ppc_networks
            WHERE user_id = ? AND ppc_network_deleted = 0 ORDER BY ppc_network_name, ppc_network_id');
        $conn->bind($stmt, 'i', [$accountId]);
        $sources = $conn->fetchAll($stmt);
        if ($unread !== []) {
            throw new ValidationException('Late sales', array_fill_keys($unread, 'it takes one value'));
        }
        $reports = new ReportsController($db, $accountId);
        $report = $reports->lateSales($asked);
        $currency = (string) ($report['currency'] ?? $reports->accountCurrency());
    } catch (ValidationException $refused) {
        $problem = 'That was not shown: ' . implode(' ', array_map(
            static fn (string $field, string $why): string => str_replace('_', ' ', $field) . ': ' . $why . '.',
            array_keys($refused->getFieldErrors()),
            $refused->getFieldErrors()
        ));
    } catch (\Throwable $failure) {
        error_log('Late sales page failed: ' . $failure->getMessage());
        $problem = 'The report could not be read. Try again in a moment; if it keeps happening, the server log says why.';
    }
}

$shown = static fn (string $field, string $default): string => $asked[$field] ?? $default;
// Each select offers the value in use, selected, so Show keeps it (#4): days
// the server took that are not in the list, and a source not in the list (a
// deleted one, or several).
$dayChoices = ['7', '14', '30', '60'];
if ($report !== null && !in_array((string) $report['window_days'], $dayChoices, true)) {
    $dayChoices[] = (string) $report['window_days'];
    usort($dayChoices, static fn (string $a, string $b): int => (int) $a <=> (int) $b);
}
$sourceInUse = null;
$askedSource = $shown('ppc_network_id', '');
if ($report !== null && $askedSource !== '' && $askedSource !== 'none'
    && !in_array($askedSource, array_map(static fn (array $s): string => (string) $s['ppc_network_id'], $sources), true)) {
    $names = array_values(array_filter(array_map(
        static fn (array $s): ?string => $s['ppc_network_name'] ?? null,
        $report['data']['sources'] ?? []
    )));
    $sourceInUse = $names === [] ? 'Traffic source ' . $askedSource : implode(', ', $names);
}
$money = static fn (mixed $v): string => $v === null ? '&ndash;' : $e(dollar_format((float) $v, $currency));
$percent = static fn (mixed $v): string => $v === null ? '&ndash;' : $e(number_format((float) $v, 0) . '%');
// A row whose estimate is not known says so; it never reads as 0 to come.
$sales = static fn (array $r): string => $r['sales_expected'] === null
    ? '<span class="text-secondary">Not known yet</span>'
    : $e(number_format((float) $r['sales_expected'], 1))
        . ' <span class="text-secondary">(' . $e($r['sales_low']) . '&ndash;' . $e($r['sales_high']) . ')</span>';
$bases = [
    'measured' => 'its own sales',
    'blended' => 'its own sales and the account\'s',
    'account' => 'the account\'s sales',
    'preset' => 'the assumed delay',
];
$figures = static function (array $r) use ($e, $money, $percent, $sales): string {
    $cells = [
        $e(number_format((int) $r['total_clicks'])),
        $money($r['total_cost']),
        $e(number_format((int) $r['sales_seen'])),
        $sales($r),
        $r['share_arrived'] === null ? '&ndash;' : $e(number_format((float) $r['share_arrived'] * 100, 0) . '%'),
        $money($r['cpa_seen']) . ' <span class="text-secondary">&rarr;</span> ' . $money($r['cpa_expected']),
        $percent($r['roi_seen']) . ' <span class="text-secondary">&rarr;</span> ' . $percent($r['roi_expected']),
    ];

    return '<td class="num">' . implode('</td><td class="num">', $cells) . '</td>';
};
// A delay in days, read as a person says it: hours under a day.
$span = static function (mixed $days): string {
    $days = (float) $days;
    $hours = (int) round($days * 24);
    if ($hours < 24) {
        return $hours <= 1 ? 'an hour' : $hours . ' hours';
    }

    $shown = rtrim(rtrim(number_format($days, 1), '0'), '.');

    return $shown === '1' ? '1 day' : $shown . ' days';
};
$headings = ['Clicks', 'Cost', 'Sales so far', 'Sales expected (range)', 'In so far', 'Cost per sale, now &rarr; expected', 'ROI, now &rarr; expected'];

template_top('Late Sales');
?>

<div class="p202-page-header">
    <div class="p202-page-header__icon"><i class="bi bi-hourglass-split"></i></div>
    <div class="p202-page-header__text">
        <h1 class="p202-page-header__title">Late sales</h1>
        <p class="p202-page-header__desc">The sales your recent clicks have still to bring, so the last days' cost per sale and ROI read as they will end up, not only as they are now.</p>
    </div>
</div>

<form method="get" action="<?php echo $e($self); ?>" class="mb-3" id="late-sales-form">
    <div class="p202-toolbar mb-2">
        <label class="form-label mb-0" for="late-sales-source">Traffic source</label>
        <select class="form-select form-select-sm w-auto" id="late-sales-source" name="ppc_network_id">
            <option value="">All</option>
            <?php foreach ($sources as $source) { ?>
                <option value="<?php echo $e($source['ppc_network_id']); ?>"<?php echo $shown('ppc_network_id', '') === (string) $source['ppc_network_id'] ? ' selected' : ''; ?>><?php echo $e($source['ppc_network_name']); ?></option>
            <?php } ?>
            <option value="none"<?php echo $shown('ppc_network_id', '') === 'none' ? ' selected' : ''; ?>>No traffic source</option>
            <?php if ($sourceInUse !== null) { ?>
                <option value="<?php echo $e($askedSource); ?>" selected><?php echo $e($sourceInUse); ?></option>
            <?php } ?>
        </select>
        <label class="form-label mb-0" for="late-sales-days">Days</label>
        <select class="form-select form-select-sm w-auto" id="late-sales-days" name="days">
            <?php foreach ($dayChoices as $days) { ?>
                <option value="<?php echo $days; ?>"<?php echo ($report !== null ? (string) $report['window_days'] : $shown('days', '14')) === $days ? ' selected' : ''; ?>>Last <?php echo $days; ?> days</option>
            <?php } ?>
        </select>
        <button type="submit" class="btn btn-primary btn-sm">Show</button>
    </div>
    <details class="p202-disclosure" data-p202-remember="late-sales-advanced">
        <summary>Advanced <span class="p202-disclosure__hint">how long sales take, and what to assume without them</span></summary>
        <div class="p202-disclosure__body">
            <div class="row g-3">
                <div class="col-sm-4">
                    <label class="form-label" for="late-sales-horizon">Days a click has to convert</label>
                    <input class="form-control form-control-sm" type="number" min="3" max="120" id="late-sales-horizon" name="horizon" value="<?php echo $e($shown('horizon', '30')); ?>">
                    <div class="form-text">Sales later than this are not expected.</div>
                </div>
                <div class="col-sm-4">
                    <label class="form-label" for="late-sales-history">Days of older clicks to measure on</label>
                    <input class="form-control form-control-sm" type="number" min="7" max="365" id="late-sales-history" name="history" value="<?php echo $e($shown('history', '90')); ?>">
                    <div class="form-text">The clicks before those days, whose sales are all in.</div>
                </div>
                <div class="col-sm-4">
                    <label class="form-label" for="late-sales-fallback">With too few sales to measure</label>
                    <select class="form-select form-select-sm" id="late-sales-fallback" name="fallback_curve">
                        <?php foreach (LagCurve::PRESETS as $name => $preset) { ?>
                            <option value="<?php echo $e($name); ?>"<?php echo $shown('fallback_curve', 'days') === $name ? ' selected' : ''; ?>><?php echo $e($preset['label']); ?></option>
                        <?php } ?>
                    </select>
                    <div class="form-text">The delay assumed until your own sales say otherwise.</div>
                </div>
            </div>
        </div>
    </details>
</form>

<?php if ($problem !== null || $report === null) { ?>
    <?php echo p202_flash('bad', $problem ?? 'The report could not be read.'); ?>
<?php } elseif ((int) $report['data']['totals']['total_clicks'] === 0 && $report['data']['totals']['sales_seen'] === 0) { ?>
    <div class="p202-empty">
        <i class="bi bi-inbox p202-empty__icon"></i>
        <strong class="p202-empty__title">No clicks in these days</strong>
        <div>Nothing came in over the last <?php echo $e($report['window_days']); ?> days<?php echo isset($asked['ppc_network_id']) ? ' from this traffic source' : ''; ?>.</div>
        <div class="p202-empty__action"><a class="btn btn-primary btn-sm" href="<?php echo $e($base . '/tracking202/setup/get_trackers.php'); ?>">Get tracking links</a></div>
    </div>
<?php } else { ?>
    <?php $data = $report['data']; ?>
    <?php if (isset($report['spend_ledger'])) {
        echo p202_spend_ledger_note($report['spend_ledger'] + ['currency' => $currency], false);
    } ?>
    <?php // Why a day has no ROI: it earned in two currencies.
    $otherCurrencies = \Prosper202\Conversion\Ledger\RevenueCurrencies::sentence($report['other_currencies'], $currency);
    if ($otherCurrencies !== '') {
        echo p202_flash('info', $otherCurrencies);
    } ?>
    <?php if ($data['totals']['estimate_known'] === false) {
        echo p202_flash('info', 'Some sales still to come are not known yet: there are too few older clicks and sales to measure how often they convert, and too little time has passed for these clicks to say. Those rows show the sales so far only.');
    } ?>
    <?php if ($data['curve']['basis'] === 'preset') {
        echo p202_flash('info', 'No sale was measured on the older clicks, so the delay is the one assumed under Advanced. Choose the one closest to how your customers buy.');
    } ?>
    <div class="p202-table-wrap">
        <table class="table table-hover p202-table" id="late-sales-by-day">
            <caption class="visually-hidden">Each recent day: its sales so far and the sales expected once its clicks have had time to convert</caption>
            <thead>
                <tr>
                    <th scope="col">Day</th>
                    <?php foreach ($headings as $label) { ?>
                        <th scope="col" class="num"><?php echo $label; ?></th>
                    <?php } ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach (array_reverse($data['days']) as $day) { ?>
                    <tr>
                        <td><?php echo $e($day['date']); ?></td>
                        <?php echo $figures($day); ?>
                    </tr>
                <?php } ?>
                <tr class="p202-table__totals">
                    <td>All <?php echo $e($report['window_days']); ?> days</td>
                    <?php echo $figures($data['totals']); ?>
                </tr>
            </tbody>
        </table>
    </div>

    <?php if ($data['sources'] !== []) { ?>
        <h2 class="h5 mt-4">By traffic source</h2>
        <div class="p202-table-wrap">
            <table class="table table-hover p202-table" id="late-sales-sources">
                <caption class="visually-hidden">Each traffic source: how long its sales take, and its sales so far and expected</caption>
                <thead>
                    <tr>
                        <th scope="col">Traffic source</th>
                        <th scope="col">How long sales take</th>
                        <?php foreach ($headings as $label) { ?>
                            <th scope="col" class="num"><?php echo $label; ?></th>
                        <?php } ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($data['sources'] as $source) { ?>
                        <?php $curve = $source['curve']; ?>
                        <tr>
                            <td><?php echo $source['ppc_network_id'] === null ? '<span class="text-secondary">No traffic source</span>' : $e($source['ppc_network_name']); ?></td>
                            <td>
                                Half in <?php echo $e($span($curve['median_days'])); ?>, 90% in <?php echo $e($span($curve['days_to_90'])); ?>
                                <div class="form-text">From <?php echo $e($bases[$curve['basis']] ?? $curve['basis']); ?><?php echo $curve['sales_measured'] > 0 ? ' (' . $e(number_format((int) $curve['sales_measured'])) . ' measured)' : ''; ?></div>
                            </td>
                            <?php echo $figures($source['totals']); ?>
                        </tr>
                    <?php } ?>
                </tbody>
            </table>
        </div>
    <?php } ?>

    <p class="form-text">
        Each traffic source's delay is measured from its own clicks and sales over the <?php echo $e($report['history_days']); ?> days before the last <?php echo $e($report['horizon_days']); ?>; one with few sales leans on your account's.
        The range is where the expected sales fall 8 times in 10. Days are in <?php echo $e($report['timezone']); ?>.
        <?php if ($data['curve']['sales_after_horizon'] > 0) { ?>
            <?php echo $e(number_format((int) $data['curve']['sales_after_horizon'])); ?> measured sales came later than <?php echo $e($report['horizon_days']); ?> days and are not expected; a longer time under Advanced counts them.
        <?php } ?>
    </p>
<?php } ?>

<?php template_bottom();
