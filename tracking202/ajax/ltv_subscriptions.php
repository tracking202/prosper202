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
AUTH::set_timezone($_SESSION['user_timezone']);

/**
 * Account-wide subscriptions view: MRR/churn strip plus every subscription
 * across customers, filterable by lifecycle status, each row clickable
 * through to the owning customer.
 */

$userId = (int) $_SESSION['user_id'];
$limit = 50;

$statuses = ['' => 'All', 'trialing' => 'Trialing', 'active' => 'Active',
    'past_due' => 'Past Due', 'paused' => 'Paused', 'canceled' => 'Canceled'];

require_once __DIR__ . '/ltv_ui.php';
$esc = p202_ltv_esc(...);
$when = p202_ltv_when(...);

// A page or a status the list does not have is said, and shown as the
// list's default, where it was shown so without a word.
$error = null;
$offset = p202_ltv_posted_or(fn (): int => p202_ltv_posted_offset($_POST['offset'] ?? null), 0, $error);
$status = p202_ltv_posted_or(fn (): string => p202_ltv_posted_choice(
    $_POST['status'] ?? null,
    $statuses,
    '',
    'Pick a status from the list.'
), '', $error);

$selfUrl = get_absolute_url() . 'tracking202/ajax/ltv_subscriptions.php';

try {
    $conn = new \Prosper202\Database\Connection($db);
    $customersRepo = new \Prosper202\Ltv\MysqlCustomerRepository($conn);
    $subsRepo = new \Prosper202\Ltv\MysqlSubscriptionRepository($conn, $customersRepo);
    [$mrr, $list] = $conn->atOneMoment(static fn (): array => [
        (new \Prosper202\Ltv\MysqlLtvRepository($conn))->mrr($userId),
        $subsRepo->listForUser($userId, $status !== '' ? $status : null, $limit, $offset),
    ]);
} catch (\Throwable $e) {
    error_log('ltv_subscriptions: ' . $e->getMessage());
    echo '<div class="alert alert-warning">Subscription data is unavailable. '
        . 'Run the LTV migration if you have not yet.</div>';
    return;
}
?>

<?php echo p202_ltv_ui_styles(); ?>
<?php echo p202_ltv_tabs('subscriptions'); ?>

<?php if ($error !== null) { ?>
    <?php echo p202_ltv_flash('error', $esc($error)); ?>
<?php } ?>

<!-- Recurring revenue summary -->
<div class="p202-tiles">
    <?php echo p202_ltv_stat('MRR', p202_ltv_amount($mrr['mrr'] ?? 0, $mrr['currency']), '', '', p202_ltv_others($mrr, 'mrr')); ?>
    <?php echo p202_ltv_stat('ARR', p202_ltv_amount(((float) ($mrr['mrr'] ?? 0)) * 12, $mrr['currency'])); ?>
    <?php echo p202_ltv_stat('Active', number_format((int) ($mrr['active_subscriptions'] ?? 0))); ?>
    <?php echo p202_ltv_stat('Trialing', number_format((int) ($mrr['trialing'] ?? 0))); ?>
    <?php echo p202_ltv_stat('Past Due', number_format((int) ($mrr['past_due'] ?? 0)),
        '', ((int) ($mrr['past_due'] ?? 0)) > 0 ? 'bad' : ''); ?>
    <?php echo p202_ltv_stat('Paused', number_format((int) ($mrr['paused'] ?? 0))); ?>
    <?php echo p202_ltv_stat('Canceled (90d)', number_format((int) ($mrr['churn_inputs']['canceled_in_window'] ?? 0))); ?>
    <?php echo p202_ltv_stat('Monthly Churn', number_format(((float) ($mrr['monthly_churn_rate'] ?? 0)) * 100, 2) . '%'); ?>
</div>

<?php echo p202_ltv_card_open('Subscriptions', number_format((int) $list['total']) . ' record(s)'); ?>
    <div class="p202-toolbar p202-panel__filter" style="padding-top: 4px;">
        <?php echo p202_ltv_chips('ltv-sub-status', $statuses, $status, 'ltvSubsLoad(0);'); ?>
    </div>
    <div class="p202-table-wrap">
        <table class="table p202-table table-hover">
            <thead>
                <tr>
                    <th>Plan</th>
                    <th>Customer</th>
                    <th class="num" title="The customer's lifetime revenue across ALL purchases and subscriptions, net of refunds">Customer LTV</th>
                    <th>Status</th>
                    <th class="num">Amount</th>
                    <th class="num">MRR</th>
                    <th>Started</th>
                    <th>Paid Through</th>
                    <th>Canceled</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($list['rows'] === []) { ?>
                    <tr><td colspan="9">
                        <?php echo p202_ltv_empty('bi-arrow-repeat',
                            $status !== '' ? 'No subscriptions with this status' : 'No subscriptions recorded yet',
                            $status !== '' ? '' : 'Push them via <code>POST /api/v3/ltv/subscriptions</code>.'); ?>
                    </td></tr>
                <?php } ?>
                <?php foreach ($list['rows'] as $sub) {
                    $customerName = trim(((string) ($sub['first_name'] ?? '')) . ' ' . ((string) ($sub['last_name'] ?? '')));
                    if ($customerName === '') {
                        $customerName = (string) ($sub['email'] ?? '');
                    }
                    if ($customerName === '') {
                        $customerName = '#' . (int) ($sub['customer_id'] ?? 0);
                    }
                    $subStatus = (string) ($sub['status'] ?? '');
                ?>
                    <tr class="p202-table__link-row" onclick="ltvSubCustomer(<?php echo (int) ($sub['customer_id'] ?? 0); ?>);" title="View customer">
                        <td title="<?php echo $esc($sub['external_sub_id'] ?? ''); ?>">
                            <?php echo $esc(($sub['plan_name'] ?? '') !== '' && $sub['plan_name'] !== null ? $sub['plan_name'] : ($sub['external_sub_id'] ?? '')); ?>
                        </td>
                        <td><?php echo $esc($customerName); ?>
                            <?php if (($sub['company'] ?? '') !== '' && $sub['company'] !== null) { ?>
                                <span class="text-secondary" style="font-size: 12px;">(<?php echo $esc($sub['company']); ?>)</span>
                            <?php } ?>
                        </td>
                        <td class="num fw-bold"><?php echo $esc(p202_ltv_amount($sub['customer_ltv'] ?? 0, $sub['customer_ltv_currency']))
                            . p202_ltv_others(['other_currencies' => $sub['customer_ltv_other_currencies'] ?? []], 'total_revenue'); ?></td>
                        <td><?php echo p202_ltv_status_pill($subStatus); ?></td>
                        <td class="num"><?php echo $esc(p202_ltv_amount($sub['amount'] ?? 0, $sub['currency'])); ?> <span class="text-secondary">/
                            <?php echo ((int) ($sub['billing_interval_count'] ?? 1)) > 1 ? (int) $sub['billing_interval_count'] . ' ' : ''; ?><?php echo $esc($sub['billing_interval'] ?? 'month'); ?></span></td>
                        <td class="num"><?php echo $esc(p202_ltv_amount($sub['mrr'] ?? 0, $sub['currency'])); ?></td>
                        <td><?php echo $when($sub['started_at'] ?? 0); ?></td>
                        <td><?php echo $when($sub['current_period_end'] ?? 0); ?></td>
                        <td><?php echo !empty($sub['canceled_at']) ? $when($sub['canceled_at']) : '<span class="text-secondary">—</span>'; ?></td>
                    </tr>
                <?php } ?>
            </tbody>
        </table>
    </div>
    <?php echo p202_ltv_pager($offset, $limit, (int) $list['total'], 'ltvSubsLoad'); ?>
<?php echo p202_ltv_card_close(); ?>

<script type="text/javascript">
    function ltvSubsLoad(offset) {
        ltvNav('subscriptions', {
            offset: offset,
            status: $('#ltv-sub-status').val()
        });
    }
    function ltvSubCustomer(customerId) {
        ltvNav('customer', { customer_id: customerId });
    }
</script>
