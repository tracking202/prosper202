<?php

/**
 * Analyze › Cohort curves: customer retention by the month of first payment,
 * the curve fitted to it and extended to 36 months with ranges, and lifetime
 * value over 12, 24 and 36 months, as GET /reports/cohort-curves and
 * `p202 ltv curves` answer it (CohortCurvesController).
 *
 * The cohort months, margin and discount travel in the URL, so a link is the
 * report; nothing on this page is stored.
 */

declare(strict_types=1);

use Api\V3\Controllers\CohortCurvesController;
use Api\V3\Exception\ValidationException;
use Api\V3\HttpException;
use Prosper202\Ltv\Cohort\CohortReport;

$rootPath = dirname(__DIR__, 2);
include_once $rootPath . '/202-config/connect.php';

AUTH::require_user();
AUTH::require_permissions('access_to_campaign_data');
AUTH::set_timezone($_SESSION['user_timezone']);

// Whose customers: the signed-in account's, as the other reports read them.
$accountId = (int) ($_SESSION['user_own_id'] ?? 0);
$base = rtrim(get_absolute_url(), '/');
$self = $base . '/tracking202/analyze/cohort_curves.php';
$e = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

// The figures as typed; CohortCurvesController reads each strictly and names
// the one it refuses.
$given = [];
foreach (['by', 'months', 'gross_margin_pct', 'discount_rate_pct'] as $name) {
    $raw = $_GET[$name] ?? '';
    $given[$name] = is_string($raw) ? trim($raw) : "\0";
}
$byLabels = ['cohort' => 'Month of first payment', 'ppc_network' => 'Traffic source',
    'ppc_account' => 'Traffic source account', 'campaign' => 'Campaign'];
$monthChoices = ['6' => 'Last 6 months', '12' => 'Last 12 months', '24' => 'Last 24 months',
    '36' => 'Last 36 months', '60' => 'Last 60 months'];
$monthsShown = $given['months'] === '' ? (string) CohortCurvesController::DEFAULT_MONTHS : $given['months'];
if (!isset($monthChoices[$monthsShown])) {
    // A select offers the value it was given, so Apply sends it back unchanged.
    $monthChoices[$monthsShown] = 'Last ' . $monthsShown . ' months';
}

$answer = null;
$fieldErrors = [];
$failure = '';
$params = array_filter($given, static fn (string $v): bool => $v !== '');
$bySource = $given['by'] !== '' && $given['by'] !== 'cohort';
$params['limit'] = (string) ($bySource ? CohortCurvesController::MAX_SOURCE_LIMIT : CohortCurvesController::MAX_MONTHS);
// Sources come a page at a time, most customers first; the pager below the
// table carries the offset, and Apply starts again from the first page.
$offsetRaw = $_GET['offset'] ?? '';
if ($bySource && $offsetRaw !== '') {
    $params['offset'] = is_string($offsetRaw) ? $offsetRaw : "\0";
}
try {
    $answer = (new CohortCurvesController($db, $accountId))->curves($params);
} catch (ValidationException $refused) {
    $fieldErrors = $refused->getFieldErrors() ?: ['months' => $refused->getMessage()];
} catch (\Throwable $thrown) {
    if ($thrown instanceof HttpException && $thrown->getHttpStatus() < 500) {
        $failure = $thrown->getMessage() . '.';
    } else {
        // A DatabaseException's own message is "Internal server error"; its cause is the reason.
        $reason = ($thrown->getPrevious() ?? $thrown)->getMessage();
        error_log('Analyze cohort curves: the report failed: ' . $reason);
        $failure = 'The cohort curves could not be worked out. Try again in a moment; if it keeps happening,'
            . ' the server log says why.';
    }
}

$currency = (string) ($answer['currency'] ?? 'USD');
$money = static fn (mixed $v): string => $v === null ? '–' : dollar_format((float) $v, $currency);
$pct = static fn (mixed $v): string => $v === null ? '–' : number_format((float) $v * 100, 1) . '%';
$monthsOf = static fn (mixed $v): string => $v === null ? '–' : number_format((float) $v, 1) . ' mo';
$at = static function (?array $values, int $months): ?array {
    foreach ($values ?? [] as $v) {
        if ($v['months'] === $months) {
            return $v;
        }
    }

    return null;
};
$rangeOf = static function (?array $value, callable $shown): string {
    if ($value === null || $value['low'] === null || $value['high'] === null) {
        return '';
    }

    return $shown($value['low']) . ' to ' . $shown($value['high']);
};
$retentionAt = static function (?array $points, int $month): mixed {
    foreach ($points ?? [] as $p) {
        if ($p['month'] === $month) {
            return $p['retention'];
        }
    }

    return null;
};
$tile = static function (string $label, string $value, string $sub, string $tone = '') use ($e): string {
    return '<div class="p202-tile' . ($tone !== '' ? ' ' . $tone : '') . '">'
        . '<div class="p202-tile__label">' . $e($label) . '</div><div class="p202-tile__value">' . $e($value) . '</div>'
        . '<div class="p202-tile__sub">' . $e($sub) . '</div></div>';
};
$empty = static function (string $title, string $body) use ($e): string {
    return '<div class="p202-empty"><i class="bi bi-people p202-empty__icon"></i>'
        . '<strong class="p202-empty__title">' . $e($title) . '</strong><div>' . $e($body) . '</div></div>';
};
// A page of sources: the figures as given and the offset, back to the table.
$pageAt = static function (int $offset) use ($given, $self): string {
    $query = array_filter($given, static fn (string $v): bool => $v !== '' && $v !== "\0");
    if ($offset > 0) {
        $query['offset'] = (string) $offset;
    }

    return $self . ($query === [] ? '' : '?' . http_build_query($query)) . '#cohort-curves-rows';
};
$errorOf = static function (string $name) use ($fieldErrors): string {
    $message = $fieldErrors[$name] ?? '';

    return is_string($message) ? $message : '';
};

/**
 * The all-cohort retention curve as an SVG: the fitted line, its likely range
 * as a band, and the share still active where cohorts have reached the month.
 *
 * @param list<array{month: int, observed: ?float, fitted: float, low: ?float, high: ?float}> $curve
 */
$chart = static function (array $curve) use ($e): string {
    $w = 640;
    $h = 220;
    $left = 40;
    $bottom = 24;
    $x = static fn (int $m): float => $left + ($w - $left - 10) * $m / 36;
    $y = static fn (float $s): float => 8 + ($h - $bottom - 8) * (1 - $s);
    $line = [];
    $upper = [];
    $lower = [];
    $dots = '';
    foreach ($curve as $p) {
        $line[] = round($x($p['month']), 1) . ',' . round($y($p['fitted']), 1);
        if ($p['low'] !== null && $p['high'] !== null) {
            $upper[] = round($x($p['month']), 1) . ',' . round($y($p['high']), 1);
            $lower[] = round($x($p['month']), 1) . ',' . round($y($p['low']), 1);
        }
        if ($p['observed'] !== null) {
            $dots .= '<circle cx="' . round($x($p['month']), 1) . '" cy="' . round($y($p['observed']), 1)
                . '" r="3" class="p202-cohort-curve__dot"><title>' . $e('Month ' . $p['month'] . ': '
                . number_format($p['observed'] * 100, 1) . '% still active') . '</title></circle>';
        }
    }
    $grid = '';
    foreach ([0, 0.25, 0.5, 0.75, 1] as $s) {
        $grid .= '<line x1="' . $left . '" x2="' . ($w - 10) . '" y1="' . round($y($s), 1) . '" y2="'
            . round($y($s), 1) . '" class="p202-cohort-curve__grid" />'
            . '<text x="' . ($left - 6) . '" y="' . round($y($s) + 4, 1) . '" text-anchor="end" font-size="11"'
            . ' class="p202-cohort-curve__axis">' . (int) ($s * 100) . '%</text>';
    }
    foreach ([0, 6, 12, 18, 24, 30, 36] as $m) {
        $grid .= '<text x="' . round($x($m), 1) . '" y="' . ($h - 6) . '" text-anchor="middle" font-size="11"'
            . ' class="p202-cohort-curve__axis">' . $m . '</text>';
    }
    $band = $upper === [] ? '' : '<polygon points="' . implode(' ', array_merge($upper, array_reverse($lower)))
        . '" class="p202-cohort-curve__band" />';

    return '<svg viewBox="0 0 ' . $w . ' ' . $h . '" width="100%" class="p202-cohort-curve" role="img" aria-label="'
        . $e('Share of customers still active by months since first payment: fitted curve, likely range and what'
        . ' cohorts showed') . '">' . $grid . $band . '<polyline points="' . implode(' ', $line)
        . '" class="p202-cohort-curve__line" />' . $dots . '</svg>';
};

template_top('Cohort curves');
?>

<div class="p202-page-header">
    <div class="p202-page-header__icon"><i class="bi bi-people"></i></div>
    <div class="p202-page-header__text">
        <h1 class="p202-page-header__title">Cohort curves</h1>
        <p class="p202-page-header__desc">How long customers stay, grouped by the month they first paid: the share
            still active month by month, the curve fitted to it out to 36 months, and the revenue a new customer
            brings over one, two and three years (gross profit, once you give your margin).</p>
    </div>
</div>

<?php echo p202_report_filter_bar([
    'action' => $self,
    'id' => 'cohort-curves',
    'range' => null,
    'filters' => [
        ['name' => 'by', 'label' => 'By', 'type' => 'select', 'any' => null, 'options' => $byLabels,
            'value' => $given['by'] === '' ? 'cohort' : $given['by'], 'error' => $errorOf('by')],
        ['name' => 'months', 'label' => 'Cohorts', 'type' => 'select', 'any' => null, 'options' => $monthChoices,
            'value' => $monthsShown, 'error' => $errorOf('months')],
        ['name' => 'gross_margin_pct', 'label' => 'Gross margin %', 'type' => 'text', 'placeholder' => 'not set',
            'value' => $given['gross_margin_pct'], 'error' => $errorOf('gross_margin_pct'),
            'hint' => 'Your margin, above 0 and up to 100. Left empty, values are revenue, not profit.'],
        ['name' => 'discount_rate_pct', 'label' => 'Yearly discount rate %', 'type' => 'text', 'advanced' => true,
            'placeholder' => '0', 'value' => $given['discount_rate_pct'], 'error' => $errorOf('discount_rate_pct'),
            'hint' => 'Counts revenue further out for less, 0 to 50.'],
    ],
    'advanced_hint' => 'discount rate',
    'note' => 'A customer is active until their last payment or the end of what their subscription covers. The month'
        . ' in progress is left out, and so are customers refunded in full. Without a gross margin, values are'
        . ' revenue per customer, not profit.',
]); ?>

<?php if (isset($fieldErrors['offset']) && is_string($fieldErrors['offset'])) { ?>
    <?php echo p202_flash('bad', 'Nothing was worked out: the page of sources asked for is not one ('
        . $fieldErrors['offset'] . '). Apply again to start from the first page.'); ?>
<?php } elseif ($fieldErrors !== []) { ?>
    <?php echo p202_flash('bad', 'Nothing was worked out: see the fields marked above.'); ?>
<?php } elseif ($failure !== '') { ?>
    <?php echo p202_flash('bad', $failure); ?>
<?php } elseif ($answer !== null) {
    $total = $answer['total'];
    $window = $answer['window'];
    $sourceRows = $answer['by'] !== 'cohort';
    ?>
    <?php if (isset($total['problems'])) {
        echo p202_flash('warn', implode(' ', $total['problems']));
    } ?>
    <?php if ($total['cohorts'] === 0) { ?>
        <?php echo $empty(
            'No paying customers in these months',
            'Cohorts are built from Customer LTV revenue: a customer joins the month of their first payment. Send'
            . ' revenue from your checkout or billing tool, or widen the months.'
        ); ?>
    <?php } else {
        $ltv36 = $at($total['ltv'], 36);
        $ltv12 = $at($total['ltv'], 12);
        $isProfit = ($answer['settings']['value_basis'] ?? 'revenue') === 'gross_profit';
        $valueName = $isProfit ? 'Gross profit per customer' : 'Revenue per customer';
        $maturing = (int) $window['maturing_months'];
        $active36 = $at($total['months_active'], 36);
        $trend = $total['trend'];
        ?>
        <div class="p202-tiles">
            <?php
            echo $tile(
                'Customers',
                number_format((int) $total['customers']),
                $total['cohorts'] . ' cohorts, ' . $window['first_cohort'] . ' to ' . $window['last_cohort']
            );
            $fitted12 = $total['curve'][12]['fitted'] ?? null;
            echo $tile('Still active at 12 months', $pct($fitted12), 'fitted across all cohorts');
            if ($ltv12 !== null && $ltv36 !== null) {
                echo $tile($valueName . ', 1 year', $money($ltv12['expected']), 'likely ' . $rangeOf($ltv12, $money));
                echo $tile($valueName . ', 3 years', $money($ltv36['expected']), 'likely ' . $rangeOf($ltv36, $money));
            } elseif ($active36 !== null) {
                echo $tile('Months active, 3 years', $monthsOf($active36['expected']), 'likely '
                    . $rangeOf($active36, $monthsOf));
            }
            if ($trend !== null) {
                $trendWords = ['better' => ['Newer cohorts stay longer', 'is-good'],
                    'worse' => ['Newer cohorts leave sooner', 'is-bad'], 'flat' => ['No clear change', '']];
                [$trendValue, $trendTone] = $trendWords[$trend['direction']] ?? ['–', ''];
                echo $tile('Newer against older', $trendValue, 'at month ' . $trend['month'] . ': '
                    . $pct($trend['older_retention']) . ' then ' . $pct($trend['newer_retention'])
                    . ' (p ' . number_format((float) $trend['p_value'], 2) . ')', $trendTone);
            }
            ?>
        </div>

        <?php if ($total['curve'] !== []) { ?>
            <div class="p202-panel mb-4">
                <div class="p202-panel__head">
                    <h3 class="p202-panel__title">Still active by month since first payment</h3>
                    <span class="p202-panel__sub"><?php echo $e('line: fitted across all cohorts; band: likely range;'
                        . ' dots: what the cohorts that reached the month showed'
                        . ($maturing > 0 ? ', counted through ' . $window['settled_through'] : '')); ?></span>
                </div>
                <?php echo $chart($total['curve']); ?>
            </div>
        <?php } ?>

        <div class="p202-panel mb-4">
            <div class="p202-panel__head">
                <h3 class="p202-panel__title">By <?php echo $e(strtolower($byLabels[$answer['by']])); ?></h3>
                <span class="p202-panel__sub"><?php echo $e($sourceRows
                    ? 'the source of each customer\'s first click; fewer than ' . CohortReport::MIN_SOURCE_CUSTOMERS
                        . ' customers is too few to read much into'
                    : ($maturing > 0
                        ? 'active counted through ' . $window['settled_through'] . ': customers here can go '
                            . ($maturing + 1) . ' months between payments, so the last ' . $maturing
                            . ' may still bring some; '
                        : 'observed through ' . $window['observed_through'] . '; ')
                        . 'a cohort of fewer than ' . CohortReport::MIN_CUSTOMERS
                        . ' customers is shown as it happened, not projected'); ?></span>
            </div>
            <?php if ($answer['data'] === []) { ?>
                <?php echo $empty('Nothing to show', 'No customers first paid in these months.'); ?>
            <?php } else { ?>
                <div class="p202-table-wrap">
                    <table class="table table-hover p202-table" id="cohort-curves-rows">
                        <thead><tr>
                            <th><?php echo $sourceRows ? 'Source' : 'Cohort'; ?></th>
                            <th class="num">Customers</th>
                            <th class="num"><?php echo $sourceRows ? 'Cohorts'
                                : ($maturing > 0 ? 'Still active, last month counted' : 'Still active now'); ?></th>
                            <th class="num">At 12 months</th>
                            <th class="num"><?php echo $e($valueName); ?>, 1 year</th>
                            <th class="num"><?php echo $e($valueName); ?>, 3 years</th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($answer['data'] as $row) {
                            $rowLtv36 = $at($row['ltv'], 36);
                            $rowActive36 = $at($row['months_active'], 36);
                            $three = $rowLtv36 !== null ? $money($rowLtv36['expected'])
                                : ($rowActive36 !== null ? $monthsOf($rowActive36['expected']) : '–');
                            $threeRange = $rowLtv36 !== null ? $rangeOf($rowLtv36, $money)
                                : ($rowActive36 !== null ? $rangeOf($rowActive36, $monthsOf) : '');
                            if ($sourceRows) {
                                $name = $row['name'] ?? ($row['id'] === null ? 'No source' : '#' . $row['id']);
                                $first = $e($name) . ($row['few_customers']
                                    ? ' <span class="p202-pill p202-pill--warn">Few customers</span>' : '');
                                $third = number_format((int) $row['cohorts']);
                            } else {
                                $first = $e($row['cohort']) . ($row['few_customers']
                                    ? ' <span class="p202-pill p202-pill--warn">Few customers</span>' : '');
                                $last = $row['retention'] === [] ? null : $row['retention'][count($row['retention']) - 1];
                                $third = count($row['retention']) <= 1 && $row['months_maturing'] > 0
                                    ? 'maturing' : $e($pct($last));
                            }
                            ?>
                            <tr><td><?php echo $first; ?></td>
                                <td class="num"><?php echo number_format((int) $row['customers']); ?></td>
                                <td class="num"><?php echo $third; ?></td>
                                <td class="num"><?php echo $e($pct($retentionAt($row['projected_retention'], 12))); ?></td>
                                <td class="num"><?php echo $e($money($at($row['ltv'], 12)['expected'] ?? null)); ?></td>
                                <td class="num"><?php echo $e($three); ?><?php if ($threeRange !== '') { ?>
                                    <div class="form-text"><?php echo $e($threeRange); ?></div><?php } ?></td></tr>
                        <?php } ?>
                        </tbody>
                    </table>
                </div>
            <?php } ?>
            <?php if ($sourceRows && ($answer['truncated'] || $answer['offset'] > 0)) { ?>
                <nav class="mt-3 d-flex align-items-center gap-3" aria-label="Pages of sources">
                    <span class="form-text"><?php echo $e($answer['data'] === []
                        ? 'No sources past the first ' . number_format($answer['offset'])
                        : 'Sources ' . number_format($answer['offset'] + 1) . ' to '
                            . number_format($answer['offset'] + count($answer['data']))
                            . ', most customers first' . ($answer['truncated'] ? '; more follow' : '')); ?></span>
                    <ul class="pagination pagination-sm mb-0">
                        <?php if ($answer['offset'] > 0) { ?>
                            <li class="page-item"><a class="page-link" href="<?php echo $e($pageAt(
                                max(0, $answer['offset'] - $answer['limit'])
                            )); ?>">‹ Previous</a></li>
                        <?php } ?>
                        <?php if ($answer['truncated']) { ?>
                            <li class="page-item"><a class="page-link" href="<?php echo $e($pageAt(
                                $answer['offset'] + $answer['limit']
                            )); ?>">Next ›</a></li>
                        <?php } ?>
                    </ul>
                </nav>
            <?php } ?>
        </div>
        <?php
        $level = (int) round(100 * (float) ($total['range_level'] ?? 0.9));
        $methodLine = $valueName . ' is what each cohort was paid in each month since its customers\' first'
            . ' payment, in ' . $currency . ', a newer cohort\'s months still to come taken from how revenue grew'
            . ' in the cohorts that have reached them'
            . ($isProfit
                ? ', times your ' . rtrim(rtrim(number_format((float) $answer['settings']['gross_margin_pct'], 2), '0'), '.')
                    . '% gross margin'
                : '; it is revenue, not profit: give a gross margin to see profit')
            . '. Each "likely" range is meant to hold the true value ' . ($level === 90 ? '9 times in 10' : $level . '% of the time')
            . ', and allows for a curve that stops flattening past the oldest cohort; in simulations it did 89 to 97%'
            . ' of the time. It assumes newer cohorts go on as older ones did at the same age: if something changed'
            . ' for newer customers (a price, an offer, a source), the value and its range lag behind the change.'
            . ' For reading: first-month revenue ' . $money($total['revenue_first_month']) . ' and revenue per active'
            . ' customer in a later month ' . $money($total['revenue_per_active_month']) . ', over the last '
            . CohortReport::ARPA_MONTHS . ' complete months.';
        if ($maturing > 0) {
            $methodLine .= ' Customers here can go ' . ($maturing + 1) . ' months between payments, so retention is'
                . ' counted through ' . $window['settled_through'] . ': a customer who has not paid in the last '
                . $maturing . ' months may still be active.';
        }
        if (($total['months_active_settled_through'] ?? $window['settled_through']) !== $window['settled_through']) {
            $methodLine .= ' Months active are counted through ' . $total['months_active_settled_through']
                . ', earlier still, since each month counted short would be carried into every month after it;'
                . ' while cohorts are young they can still read short.';
        }
        if ((int) ($total['refunded_customers'] ?? 0) > 0) {
            $methodLine .= ' ' . number_format((int) $total['refunded_customers']) . ' customers refunded in full'
                . ' are left out.';
        }
        if ($total['other_currency_events'] > 0) {
            $methodLine .= ' ' . number_format((int) $total['other_currency_events']) . ' payments in another'
                . ' currency are not added.';
        }
        ?>
        <div class="form-text mb-3"><?php echo $e($methodLine); ?></div>
    <?php } ?>
<?php } ?>

<?php template_bottom(); ?>
