<?php

declare(strict_types=1);
include_once(substr(__DIR__, 0, -17) . '/202-config/connect.php');

AUTH::require_user();
AUTH::require_permissions('access_to_campaign_data'); // LTV shows customers' revenue
AUTH::set_timezone($_SESSION['user_timezone']);

/**
 * Compact all-time customer-LTV strip for the account overview page, as a
 * panel of tiles on the v2 shell. Renders nothing when the LTV schema is
 * missing or no customers are tracked yet, so the overview stays clean for
 * accounts not using the feature; 202-js/p202-overview.js removes the empty
 * placeholder when it gets nothing back.
 */

$userId = (int) $_SESSION['user_id'];
require_once __DIR__ . '/ltv_helpers.php';

try {
    $conn = new \Prosper202\Database\Connection($db);
    $ltv = new \Prosper202\Ltv\MysqlLtvRepository($conn);

    [$summary, $mrr] = $conn->atOneMoment(static fn (): array => [
        $ltv->summary(new \Prosper202\Ltv\LtvQuery($userId)),
        $ltv->mrr($userId),
    ]);
} catch (\Throwable $e) {
    error_log('ltv_snapshot: ' . $e->getMessage());
    return;
}

if ((int) ($summary['customers'] ?? 0) === 0) {
    return;
}
$tiles = [
    ['Customers', number_format((int) ($summary['customers'] ?? 0)), 'all time'],
    ['Revenue', p202_ltv_amount($summary['total_revenue'] ?? 0, $summary['currency']), 'all time', p202_ltv_others($summary, 'total_revenue')],
    ['Avg LTV', p202_ltv_amount($summary['avg_ltv'], $summary['currency']), 'per customer'],
    ['Repeat rate', number_format(((float) ($summary['repeat_rate'] ?? 0)) * 100, 1) . '%', 'bought more than once'],
    ['MRR', p202_ltv_amount($mrr['mrr'] ?? 0, $mrr['currency']), 'monthly recurring', p202_ltv_others($mrr, 'mrr')],
    ['Monthly churn', number_format(((float) ($mrr['monthly_churn_rate'] ?? 0)) * 100, 2) . '%', 'of subscribers'],
];
$e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
?>
<section class="p202-panel" aria-labelledby="ltv-snapshot-title">
    <div class="p202-panel__head">
        <h2 class="p202-panel__title" id="ltv-snapshot-title">Customer lifetime value</h2>
        <span class="p202-panel__sub">all time</span>
        <div class="p202-panel__aside"><a class="btn btn-secondary btn-sm" href="<?php echo $e(get_absolute_url() . 'tracking202/analyze/ltv.php'); ?>">Full report</a></div>
    </div>
    <div class="p202-panel__body">
        <div class="p202-tiles mb-0">
            <?php foreach ($tiles as $tile) {
                [$label, $value, $sub] = $tile; ?>
                <div class="p202-tile"><div class="p202-tile__label"><?php echo $e($label); ?></div><div class="p202-tile__value"><?php echo $e($value) . ($tile[3] ?? ''); ?></div><div class="p202-tile__sub"><?php echo $e($sub); ?></div></div>
            <?php } ?>
        </div>
    </div>
</section>
