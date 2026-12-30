<?php

/**
 * Overview › Untracked Sales: how many sales came from visitors who refused
 * tracking, by day and campaign, and what they came to.
 *
 * The figures are GET /reports/refused-sales's, from the same controller.
 * They are in no other report and stay apart from every ad's results here
 * too: nothing says which ad brought these visitors.
 */

declare(strict_types=1);

use Api\V3\Controllers\RefusedSalesController;
use Api\V3\Exception\ValidationException;
use Prosper202\DataEngine\DataScope;

include_once dirname(__DIR__, 2) . '/202-config/connect.php';

AUTH::require_user();
AUTH::require_permissions('access_to_campaign_data');
AUTH::set_timezone($_SESSION['user_timezone']);

$base = rtrim(get_absolute_url(), '/');
$self = $base . '/tracking202/overview/refused-sales.php';
$e = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

// The windows every report offers, which the controller names the same way.
$periods = p202_report_ranges();
$period = $_GET['period'] ?? 'last30';
$accountId = DataScope::userId();
$report = null;
$problem = null;
if ($accountId === null) {
    $problem = 'These sales are counted for one account; this session reads every account\'s.';
} else {
    try {
        if (!is_string($period) || !isset($periods[$period])) {
            $period = 'last30';
            throw new ValidationException('Untracked sales', ['period' => 'choose one from the list']);
        }
        $report = (new RefusedSalesController($db, $accountId))->refusedSales(['period' => $period]);
    } catch (ValidationException $refused) {
        $problem = 'That was not shown: ' . implode(' ', array_map(
            static fn (string $field, string $why): string => $field . ': ' . $why . '.',
            array_keys($refused->getFieldErrors()),
            $refused->getFieldErrors()
        ));
    } catch (\Throwable $failure) {
        error_log('Untracked sales page failed: ' . $failure->getMessage());
        $problem = 'The report could not be read. Try again in a moment; if it keeps happening, the server log says why.';
    }
}

// Sales whose pixel sent no amount are counted, never shown as worth 0.
$worth = static function (array $row) use ($e): string {
    if ($row['sales'] === $row['without_amount']) {
        return '<span class="text-secondary">No amount sent</span>';
    }
    $amount = $row['currency'] === null
        ? $e(number_format($row['amount'], 2)) . ' <span class="text-secondary">(currency not recorded)</span>'
        : $e(dollar_format($row['amount'], $row['currency']));

    return $amount . ($row['without_amount'] === 0 ? '' : ' <span class="text-secondary">('
        . $e(number_format($row['without_amount'])) . ' with no amount)</span>');
};

template_top('Untracked Sales');
?>

<div class="p202-page-header">
    <div class="p202-page-header__icon"><i class="bi bi-incognito"></i></div>
    <div class="p202-page-header__text">
        <h1 class="p202-page-header__title">Untracked sales</h1>
        <p class="p202-page-header__desc">Sales from visitors who refused tracking, counted without keeping anything
            about the visitor. They are in no other report, because nothing says which ad brought them.</p>
    </div>
</div>

<form method="get" action="<?php echo $e($self); ?>" class="mb-3" id="refused-sales-form">
    <div class="p202-toolbar mb-2">
        <label class="form-label mb-0" for="refused-sales-period">Show</label>
        <select class="form-select form-select-sm w-auto" id="refused-sales-period" name="period">
            <?php foreach ($periods as $value => $label) { ?>
                <option value="<?php echo $e($value); ?>"<?php echo $value === $period ? ' selected' : ''; ?>><?php echo $e($label); ?></option>
            <?php } ?>
        </select>
        <button type="submit" class="btn btn-primary btn-sm">Show</button>
    </div>
</form>

<?php if ($problem !== null) { ?>
    <div class="alert alert-warning p202-flash" role="alert"><i class="bi bi-exclamation-triangle"></i><div class="p202-flash__body"><?php echo $e($problem); ?></div></div>
<?php } elseif ($report !== null && $report['data'] === []) { ?>
    <div class="p202-empty">
        <i class="bi bi-inbox p202-empty__icon"></i>
        <strong class="p202-empty__title">No sales from visitors who refused in this window</strong>
        <div>A sale is counted here when your thank-you page's pixel fires for a visitor who said no to tracking.</div>
    </div>
<?php } elseif ($report !== null) { ?>
    <ul class="list-unstyled fs-5" id="refused-sales-totals">
        <?php foreach ($report['totals'] as $total) { ?>
            <li>Sales from visitors who refused tracking: <strong><?php echo $e(number_format($total['sales'])); ?></strong>, <?php echo $worth($total); ?></li>
        <?php } ?>
    </ul>
    <div class="p202-table-wrap">
        <table class="table table-hover p202-table" id="refused-sales-days">
            <thead><tr><th>Day</th><th>Campaign</th><th class="num">Sales</th><th class="num">Amount</th></tr></thead>
            <tbody>
                <?php foreach ($report['data'] as $row) { ?>
                    <tr>
                        <td><?php echo $e((new DateTimeImmutable($row['day']))->format('M j, Y')); ?></td>
                        <td><?php echo $row['aff_campaign_id'] === null
                            ? '<span class="text-secondary">None named by the pixel</span>'
                            : $e($row['aff_campaign_name'] ?? 'Campaign ' . $row['aff_campaign_id']); ?></td>
                        <td class="num"><?php echo $e(number_format($row['sales'])); ?></td>
                        <td class="num"><?php echo $worth($row); ?></td>
                    </tr>
                <?php } ?>
            </tbody>
        </table>
    </div>
    <?php if ($report['truncated']) { ?>
        <p class="form-text">Only the newest <?php echo $e(number_format(count($report['data']))); ?> rows are listed; the total above covers the whole window.</p>
    <?php } ?>
<?php } ?>

<p class="form-text mt-3">
    Days are in <?php echo $e($report['window']['timezone'] ?? $_SESSION['user_timezone']); ?>. Only the day, the campaign,
    the number of sales and their amount are kept, so a repeat cannot be told from a new sale: a visitor who reloads
    the thank-you page is counted again.
</p>

<?php template_bottom();
