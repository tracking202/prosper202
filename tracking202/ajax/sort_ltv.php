<?php

declare(strict_types=1);
include_once(substr(__DIR__, 0, -17) . '/202-config/connect.php');

AUTH::require_user();
AUTH::require_permissions('access_to_campaign_data'); // LTV shows customers' revenue

// Draw the window ltv.php drew, not whatever the stored one says by now: a
// second tab may have stored another (ReportView). ltv.js sends the view
// with every request under tracking202/ajax/.
require_once(substr(__DIR__, 0, -17) . '/202-config/functions-report-prefs.php');
$reportView = p202_report_view_begin();

//set the timezone for the user, for entering their dates.
AUTH::set_timezone($_SESSION['user_timezone']);

//grab user time range preference
$time = grab_timeframe();
$timeFrom = (int) $time['from'];
$timeTo = (int) $time['to'];
$userId = (int) $_SESSION['user_id'];

$limit = 50;

$allowedDimensions = [
    'campaign' => 'Campaign',
    'ppc_account' => 'Traffic Source',
    'landing_page' => 'Landing Page',
    'product' => 'Product',
    'abm' => 'Company (ABM)',
];
$segments = ['' => 'All customers', 'repeat' => 'Repeat buyers', 'subscribers' => 'Active subscribers', 'at_risk' => 'At risk (past-due subs)'];

require_once __DIR__ . '/ltv_ui.php';
$esc = p202_ltv_esc(...);

// A page, grouping or segment the report does not have is said, and shown as
// the report's default, where it was shown so without a word.
$error = null;
$offset = p202_ltv_posted_or(fn (): int => p202_ltv_posted_offset($_POST['offset'] ?? null), 0, $error);
$by = p202_ltv_posted_or(fn (): string => p202_ltv_posted_choice(
    $_POST['ltv_by'] ?? null,
    $allowedDimensions,
    'campaign',
    'Pick what to group LTV by from the list.'
), 'campaign', $error);
$search = p202_ltv_posted_or(fn (): string => trim(p202_ltv_posted_text($_POST['q'] ?? null, 'q')), '', $error);
$segment = p202_ltv_posted_or(fn (): string => p202_ltv_posted_choice(
    $_POST['segment'] ?? null,
    $segments,
    '',
    'Pick a segment from the list.'
), '', $error);

try {
    $conn = new \Prosper202\Database\Connection($db);
    $ltv = new \Prosper202\Ltv\MysqlLtvRepository($conn);
    $query = new \Prosper202\Ltv\LtvQuery($userId, $timeFrom, $timeTo);

    // One moment for the page: its tables are all labelled in the summary's currency.
    [$summary, $mrr, $breakdown, $customers, $cohorts] = $conn->atOneMoment(static fn (): array => [
        $ltv->summary($query),
        $ltv->mrr($userId),
        // ABM: engagement-based account rollup over the last 90 days.
        $by === 'abm'
            ? (new \Prosper202\Ltv\MysqlEngagementRepository($conn))->abmBreakdown($userId, 90, 25, 0)
            : $ltv->breakdown($query, $by, 25, 0),
        $ltv->customers($query, 'total_revenue', 'DESC', $limit, $offset, $search, $segment !== '' ? $segment : null),
        // The account's calendar months: AUTH::set_timezone() put the account's zone
        // in force for this request, as grab_timeframe() reads it.
        $ltv->cohorts($userId, 6, null, date_default_timezone_get()),
    ]);
    $spendLedger = $ltv->spendLedger(date_default_timezone_get());
    // Reuse the aggregates computed above — predict($query) would re-run
    // the same summary and MRR queries in the hottest LTV render.
    $predict = $ltv->predictFromComputed($summary, $mrr);
} catch (\Throwable $e) {
    // Most likely cause: the LTV schema has not been installed yet.
    error_log('sort_ltv: ' . $e->getMessage());
    echo '<div class="alert alert-warning">Customer LTV data is unavailable. '
        . 'If you just upgraded, run the database upgrade (202-config/upgrade.php) or '
        . '<code>202-config/migrations/run_ltv_migration.php</code> to install the LTV tables.</div>';
    return;
}

$totalCustomers = (int) ($summary['customers'] ?? 0);
$currency = (string) $summary['currency'];
$inTwoCurrencies = array_column([$summary, ...$breakdown, ...$cohorts, ...$customers['rows']], 'other_currencies') !== [];
?>

<?php echo p202_ltv_ui_styles(); ?>
<?php echo p202_ltv_tabs('report'); ?>

<?php if ($error !== null) { ?>
    <?php echo p202_ltv_flash('error', $esc($error)); ?>
<?php } ?>

<?php if ($totalCustomers === 0) { ?>
    <?php echo p202_ltv_flash(
        'info',
        '<strong>No customers tracked in this date range yet.</strong><br>'
        . 'Link conversions to customers by adding <code>&amp;cust=CUSTOMER_ID</code> to your conversion '
        . 'pixel/postback, by pushing orders to the <code>/api/v3/ltv</code> endpoints, or by designating '
        . 'one of your c1&ndash;c4 tracking params as the customer reference '
        . '(then run <code>202-config/migrations/run_ltv_backfill.php</code> to import history).'
    ); ?>
<?php } ?>

<?php if ($inTwoCurrencies) { ?>
    <?php echo p202_ltv_flash('info', 'Part of this revenue was recorded in other currencies. Nothing converts it to '
        . $esc($currency) . ', so each currency is on its own line, and averages, LTV:CAC and predictions that would need both show a dash.'); ?>
<?php } ?>

<!-- Summary KPIs -->
<div class="p202-tiles" id="ltv-summary">
    <?php echo p202_ltv_stat('Customers', number_format($totalCustomers),
        number_format((int) ($summary['purchasing_customers'] ?? 0)) . ' purchasing'); ?>
    <?php echo p202_ltv_stat('Revenue', p202_ltv_amount($summary['total_revenue'] ?? 0, $currency),
        p202_ltv_amount($summary['refunded_amount'] ?? 0, $currency) . ' refunded', '',
        p202_ltv_others($summary, 'total_revenue') . p202_ltv_others($summary, 'refunded_amount', ' refunded')); ?>
    <?php echo p202_ltv_stat('Orders', number_format((int) ($summary['total_orders'] ?? 0))); ?>
    <?php echo p202_ltv_stat('Avg LTV', p202_ltv_amount($summary['avg_ltv'], $currency)); ?>
    <?php echo p202_ltv_stat('AOV', p202_ltv_amount($summary['aov'], $currency)); ?>
    <?php echo p202_ltv_stat('Repeat Rate', number_format(((float) ($summary['repeat_rate'] ?? 0)) * 100, 1) . '%'); ?>
    <?php // MRR + active subs are cohort-scoped (from $summary) so a filtered
          // acquisition range never shows the whole account's recurring
          // revenue; churn stays account-level (it is a trailing-window rate,
          // not a cohort statistic). ?>
    <?php echo p202_ltv_stat('MRR', p202_ltv_amount($summary['mrr'] ?? 0, $currency),
        number_format((int) ($summary['active_subscriptions'] ?? 0)) . ' active subs', '', p202_ltv_others($summary, 'mrr')); ?>
    <?php echo p202_ltv_stat('Monthly Churn', number_format(((float) ($mrr['monthly_churn_rate'] ?? 0)) * 100, 2) . '%'); ?>
</div>

<!-- Predictive LTV (deterministic projection; inputs + caps shown) -->
<?php echo p202_ltv_card_open('Predicted LTV', 'deterministic projection from this range\'s realized data'); ?>
    <div class="p202-panel__body">
        <div class="p202-tiles" style="margin-bottom: 8px;">
            <?php echo p202_ltv_stat('Predicted LTV / Customer', p202_ltv_amount($predict['predicted_ltv_per_customer'], $currency)); ?>
            <?php echo p202_ltv_stat('Subscriber Pool Value', p202_ltv_amount($predict['predicted_subscriber_pool_value'], $currency)); ?>
            <?php echo p202_ltv_stat('AOV Input', p202_ltv_amount($predict['inputs']['aov'], $currency)); ?>
            <?php echo p202_ltv_stat('Repeat Rate Input', number_format(((float) ($predict['inputs']['repeat_rate'] ?? 0)) * 100, 1) . '%'); ?>
            <?php echo p202_ltv_stat('Monthly Churn Input', number_format(((float) ($predict['inputs']['monthly_churn_rate'] ?? 0)) * 100, 2) . '%'); ?>
        </div>
        <div class="form-text">Guards applied:
            <?php echo ($predict['caps_applied'] ?? []) !== []
                ? $esc(implode(', ', array_map(strval(...), (array) $predict['caps_applied'])))
                : 'none'; ?></div>
    </div>
<?php echo p202_ltv_card_close(); ?>

<!-- LTV by acquisition dimension / product / company -->
<?php echo p202_spend_ledger_note($spendLedger); ?>
<?php echo p202_ltv_card_open('LTV by', '', '<a href="' . $esc(p202_report_view_url(get_absolute_url() . 'tracking202/analyze/ltv_download.php', $reportView)) . '" target="_blank">'
    . '<i class="bi bi-download"></i> Export customers</a>'); ?>
    <div class="p202-toolbar p202-panel__filter" style="padding-top: 4px;">
        <?php echo p202_ltv_chips('ltv-by-select', $allowedDimensions, $by, 'ltvLoad(0);'); ?>
    </div>
    <div class="p202-table-wrap">
        <table class="table p202-table table-hover" id="ltv-breakdown-table" data-p202-sort>
            <thead>
                <tr>
                    <?php if ($by === 'abm') { ?>
                        <th><button type="button" class="p202-sort">Company</button></th>
                        <th class="num" data-sort-method="number"><button type="button" class="p202-sort">Score</button></th>
                        <th class="num" data-sort-method="number"><button type="button" class="p202-sort">Contacts</button></th>
                        <th class="num" data-sort-method="number"><button type="button" class="p202-sort">Engagements (90d)</button></th>
                        <th class="num" data-sort-method="number"><button type="button" class="p202-sort">Avg Time</button></th>
                        <th class="num" data-sort-method="number"><button type="button" class="p202-sort">Avg Scroll</button></th>
                        <th><button type="button" class="p202-sort">Top Interest</button></th>
                        <th><button type="button" class="p202-sort">Top Event</button></th>
                        <th class="num" data-sort-method="number"><button type="button" class="p202-sort">Revenue</button></th>
                        <th class="num" data-sort-method="number"><button type="button" class="p202-sort">MRR</button></th>
                        <th><button type="button" class="p202-sort">Last Activity</button></th>
                    <?php } elseif ($by === 'product') { ?>
                        <th><button type="button" class="p202-sort"><?php echo $esc($allowedDimensions[$by]); ?></button></th>
                        <th class="num" data-sort-method="number"><button type="button" class="p202-sort">Customers</button></th>
                        <th class="num" data-sort-method="number"><button type="button" class="p202-sort">Orders</button></th>
                        <th class="num" data-sort-method="number"><button type="button" class="p202-sort">Units</button></th>
                        <th class="num" data-sort-method="number"><button type="button" class="p202-sort">Revenue</button></th>
                        <th class="num" data-sort-method="number"><button type="button" class="p202-sort">Revenue / Customer</button></th>
                    <?php } else { ?>
                        <th><button type="button" class="p202-sort"><?php echo $esc($allowedDimensions[$by]); ?></button></th>
                        <th class="num" data-sort-method="number"><button type="button" class="p202-sort">Customers</button></th>
                        <th class="num" data-sort-method="number"><button type="button" class="p202-sort">Orders</button></th>
                        <th class="num" data-sort-method="number"><button type="button" class="p202-sort">Revenue</button></th>
                        <th class="num" data-sort-method="number"><button type="button" class="p202-sort">Avg LTV</button></th>
                        <th class="num" data-sort-method="number"><button type="button" class="p202-sort">AOV</button></th>
                        <th class="num" data-sort-method="number"><button type="button" class="p202-sort">Repeat Rate</button></th>
                        <th class="num" data-sort-method="number"><button type="button" class="p202-sort">MRR</button></th>
                        <th class="num" data-sort-method="number"><button type="button" class="p202-sort">Spend</button></th>
                        <th class="num" data-sort-method="number"><button type="button" class="p202-sort">CAC</button></th>
                        <th class="num" title="Lifetime revenue returned per ad dollar spent in this range" data-sort-method="number"><button type="button" class="p202-sort">LTV:CAC</button></th>
                    <?php } ?>
                </tr>
            </thead>
            <tbody>
                <?php if ($breakdown === []) { ?>
                    <tr><td colspan="<?php echo $by === 'abm' ? 11 : ($by === 'product' ? 6 : 11); ?>">
                        <?php echo p202_ltv_empty('bi-bar-chart', 'No data for this range',
                            'Try a wider date range, or a different dimension.'); ?>
                    </td></tr>
                <?php } ?>
                <?php foreach ($breakdown as $row) { ?>
                    <tr>
                        <?php if ($by === 'abm') { ?>
                            <td class="p202-table__link-row" onclick="ltvCompany(this.getAttribute('data-company'));"
                                data-company="<?php echo $esc($row['company'] ?? ''); ?>" title="View account detail">
                                <a href="#" onclick="return false;"><?php echo $esc($row['company'] ?? ''); ?></a>
                            </td>
                            <td class="num"><span class="fw-bold"><?php echo (int) ($row['engagement_score'] ?? 0); ?></span><span class="text-secondary">/100</span></td>
                            <td class="num"><?php echo number_format((int) ($row['contacts'] ?? 0)); ?></td>
                            <td class="num"><?php echo number_format((int) ($row['engagements'] ?? 0)); ?></td>
                            <td class="num"><?php echo ((float) ($row['avg_time_on_page'] ?? 0)) > 0 ? number_format((float) $row['avg_time_on_page']) . 's' : '—'; ?></td>
                            <td class="num"><?php echo ((float) ($row['avg_scroll_depth'] ?? 0)) > 0 ? number_format((float) $row['avg_scroll_depth']) . '%' : '—'; ?></td>
                            <td><?php echo $esc($row['top_campaign_name'] ?? '') ?: '—'; ?></td>
                            <td><?php echo $esc($row['top_event_name'] ?? '') ?: '—'; ?></td>
                            <?php echo p202_ltv_sum_cell($row, 'total_revenue'); ?>
                            <?php echo p202_ltv_sum_cell($row, 'mrr'); ?>
                            <td data-sort="<?php echo (int) ($row['last_activity'] ?? 0); ?>"><?php echo ((int) ($row['last_activity'] ?? 0)) > 0 ? date('M j, Y', (int) $row['last_activity']) : '—'; ?></td>
                        <?php } elseif ($by === 'product') { ?>
                            <td><?php echo $esc($row['name'] ?? ('#' . ($row['id'] ?? ''))); ?></td>
                            <td class="num"><?php echo number_format((int) ($row['customers'] ?? 0)); ?></td>
                            <td class="num"><?php echo number_format((int) ($row['orders'] ?? 0)); ?></td>
                            <td class="num"><?php echo number_format((float) ($row['units'] ?? 0), 1); ?></td>
                            <?php echo p202_ltv_sum_cell($row, 'total_revenue'); ?>
                            <td class="num"><?php echo $esc(p202_ltv_amount($row['avg_revenue_per_customer'], $currency)); ?></td>
                        <?php } else { ?>
                            <td><?php echo $esc($row['name'] ?? ('#' . ($row['id'] ?? ''))); ?></td>
                            <td class="num"><?php echo number_format((int) ($row['customers'] ?? 0)); ?></td>
                            <td class="num"><?php echo number_format((int) ($row['total_orders'] ?? 0)); ?></td>
                            <?php echo p202_ltv_sum_cell($row, 'total_revenue'); ?>
                            <td class="num"><?php echo $esc(p202_ltv_amount($row['avg_ltv'], $currency)); ?></td>
                            <td class="num"><?php echo $esc(p202_ltv_amount($row['aov'], $currency)); ?></td>
                            <td class="num"><?php echo number_format(((float) ($row['repeat_rate'] ?? 0)) * 100, 1); ?>%</td>
                            <?php echo p202_ltv_sum_cell($row, 'mrr'); ?>
                            <td class="num"><?php echo $esc(p202_ltv_amount($row['spend'] ?? 0, $currency)); ?></td>
                            <td class="num"><?php echo ((float) ($row['spend'] ?? 0)) > 0 ? $esc(p202_ltv_amount($row['cac'] ?? 0, $currency)) : '—'; ?></td>
                            <?php $ltvCac = (float) ($row['ltv_cac'] ?? 0); $judged = ((float) ($row['spend'] ?? 0)) > 0 && $row['ltv_cac'] !== null; ?>
                            <td class="num <?php echo $judged ? ($ltvCac >= 3 ? 'text-success-emphasis fw-bold' : ($ltvCac < 1 ? 'text-danger-emphasis' : '')) : ''; ?>">
                                <?php echo $judged ? number_format($ltvCac, 2) . 'x' : '—'; ?>
                            </td>
                        <?php } ?>
                    </tr>
                <?php } ?>
            </tbody>
        </table>
    </div>
<?php echo p202_ltv_card_close(); ?>

<!-- LTV maturation by acquisition cohort -->
<?php echo p202_ltv_card_open('LTV Maturation by Acquisition Cohort',
    'revenue by months since first seen (last 6 months, all time ranges)'); ?>
    <div class="p202-table-wrap">
        <table class="table p202-table">
            <thead>
                <tr>
                    <th>Cohort</th><th class="num">Customers</th>
                    <th class="num">Month 0</th><th class="num">Month 1</th><th class="num">Month 2</th>
                    <th class="num">Month 3</th><th class="num">Month 4</th><th class="num">Month 5+</th>
                    <th class="num">Total</th><th class="num">LTV / Customer</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($cohorts === []) { ?>
                    <tr><td colspan="10">
                        <?php echo p202_ltv_empty('bi-calendar', 'No customers acquired in the last 6 months'); ?>
                    </td></tr>
                <?php } ?>
                <?php foreach ($cohorts as $cohort) { ?>
                    <tr>
                        <td class="fw-bold"><?php echo $esc($cohort['cohort_month'] ?? ''); ?></td>
                        <td class="num"><?php echo number_format((int) ($cohort['customers'] ?? 0)); ?></td>
                        <?php foreach (['m0', 'm1', 'm2', 'm3', 'm4', 'm5_plus'] as $bucket) { ?>
                            <td class="num"><?php echo ((float) ($cohort[$bucket] ?? 0)) != 0.0 ? $esc(p202_ltv_amount($cohort[$bucket], $currency)) : '<span class="text-secondary">—</span>'; ?></td>
                        <?php } ?>
                        <?php echo p202_ltv_sum_cell($cohort, 'total_revenue'); ?>
                        <td class="num fw-bold"><?php echo $esc(p202_ltv_amount($cohort['ltv_per_customer'], $currency)); ?></td>
                    </tr>
                <?php } ?>
            </tbody>
        </table>
    </div>
<?php echo p202_ltv_card_close(); ?>

<!-- Top customers -->
<?php echo p202_ltv_card_open('Customers by Lifetime Value',
    number_format((int) $customers['total']) . ' total'); ?>
    <div class="p202-toolbar p202-panel__filter">
        <input type="text" class="form-control form-control-sm flex-grow-1" id="ltv-customer-search" maxlength="255"
               placeholder="Search ref, name, email or company&hellip;" value="<?php echo $esc($search); ?>"
               onkeydown="if (event.key === 'Enter') { ltvLoad(0); return false; }">
        <?php echo p202_ltv_chips('ltv-segment-select', $segments, $segment, 'ltvLoad(0);'); ?>
        <button type="button" class="btn btn-secondary btn-sm" onclick="ltvLoad(0);"><i class="bi bi-search"></i> Search</button>
        <?php if ($search !== '' || $segment !== '') { ?>
            <a href="#" style="font-size: 12px;" onclick="$('#ltv-customer-search').val(''); $('#ltv-segment-select').val(''); ltvLoad(0); return false;">clear</a>
        <?php } ?>
    </div>
    <div class="p202-table-wrap">
        <?php
        // Sorting in place is honest only when every customer is on this
        // page; a longer list is ordered by lifetime revenue on the server
        // and paged, so its headings are plain labels.
        $customersSortable = $offset === 0 && (int) $customers['total'] <= $limit;
        $customerColumns = [
            ['Customer', false], ['Name / Company', false], ['First Seen', false], ['Last Activity', false],
            ['Orders', true], ['Revenue', true], ['Refunded', true], ['Active Subs', true], ['MRR', true],
        ];
        ?>
        <table class="table p202-table table-hover" id="ltv-customers-table"<?php echo $customersSortable ? ' data-p202-sort' : ''; ?>>
            <thead>
                <tr>
                    <?php foreach ($customerColumns as [$label, $numeric]) { ?>
                        <th<?php echo $numeric ? ' class="num"' . ($customersSortable ? ' data-sort-method="number"' : '') : ''; ?>><?php
                            echo $customersSortable ? '<button type="button" class="p202-sort">' . $esc($label) . '</button>' : $esc($label);
                        ?></th>
                    <?php } ?>
                </tr>
            </thead>
            <tbody>
                <?php if ($customers['rows'] === []) { ?>
                    <tr><td colspan="9">
                        <?php echo p202_ltv_empty('bi-people', 'No customers in this range',
                            $search !== '' || $segment !== '' ? 'Try clearing the search or segment filter.' : ''); ?>
                    </td></tr>
                <?php } ?>
                <?php foreach ($customers['rows'] as $c) {
                    $displayName = trim(((string) ($c['first_name'] ?? '')) . ' ' . ((string) ($c['last_name'] ?? '')));
                    if ($displayName === '' && !empty($c['company'])) {
                        $displayName = (string) $c['company'];
                    }
                ?>
                    <tr class="p202-table__link-row" onclick="ltvCustomer(<?php echo (int) $c['customer_id']; ?>);"
                        title="View customer detail">
                        <td title="<?php echo $esc($c['primary_ref'] ?? ''); ?>">
                            <?php echo $esc(mb_strimwidth((string) ($c['primary_ref'] ?? ('#' . $c['customer_id'])), 0, 40, '…')); ?>
                        </td>
                        <td><?php echo $displayName !== '' ? $esc($displayName) : '<span class="text-secondary">—</span>'; ?></td>
                        <td data-sort="<?php echo (int) ($c['first_seen_time'] ?? 0); ?>"><?php echo date('M j, Y', (int) ($c['first_seen_time'] ?? 0)); ?></td>
                        <td data-sort="<?php echo (int) ($c['last_activity_time'] ?? 0); ?>"><?php echo date('M j, Y', (int) ($c['last_activity_time'] ?? 0)); ?></td>
                        <td class="num"><?php echo number_format((int) ($c['order_count'] ?? 0)); ?></td>
                        <?php echo p202_ltv_sum_cell($c, 'total_revenue', 'num fw-bold'); ?>
                        <td class="num"><?php echo ((float) ($c['refunded_amount'] ?? 0)) > 0 ? $esc(p202_ltv_amount($c['refunded_amount'], $currency)) : '<span class="text-secondary">—</span>'; echo p202_ltv_others($c, 'refunded_amount'); ?></td>
                        <td class="num"><?php echo number_format((int) ($c['active_subscription_count'] ?? 0)); ?></td>
                        <?php echo p202_ltv_sum_cell($c, 'mrr'); ?>
                    </tr>
                <?php } ?>
            </tbody>
        </table>
    </div>
    <?php echo p202_ltv_pager($offset, $limit, (int) $customers['total'], 'ltvLoad'); ?>
<?php echo p202_ltv_card_close(); ?>

<script type="text/javascript">
    function ltvLoad(offset) {
        ltvNav('report', {
            offset: offset,
            ltv_by: $('#ltv-by-select').val(),
            q: $('#ltv-customer-search').val(),
            segment: $('#ltv-segment-select').val()
        });
    }
    function ltvCustomer(customerId) {
        ltvNav('customer', { customer_id: customerId });
    }
    function ltvCompany(company) {
        ltvNav('company', { company: company });
    }

    // Both tables sort in place (data-p202-sort): ltvRender() hands the
    // new markup to p202ui.init(), which wires them.
</script>
