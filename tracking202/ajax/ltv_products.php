<?php

declare(strict_types=1);
include_once(substr(__DIR__, 0, -17) . '/202-config/connect.php');

AUTH::require_user();
AUTH::require_permissions('access_to_campaign_data'); // LTV shows customers' revenue
if (isset($_POST['action']) && $_POST['action'] !== '') {
    AUTH::require_permissions('access_to_setup_section'); // a write
}

// Draw the window ltv.php drew, not whatever the stored one says by now: a
// second tab may have stored another (ReportView). ltv.js sends the view
// with every request under tracking202/ajax/.
require_once(substr(__DIR__, 0, -17) . '/202-config/functions-report-prefs.php');
$reportView = p202_report_view_begin();
AUTH::set_timezone($_SESSION['user_timezone']);

/**
 * Product catalog view: every product ingested from orders, with lifetime
 * revenue aggregated from line items, plus catalog editing (name/sku/price)
 * and delete-if-unreferenced. Line items snapshot product_name at sale time,
 * so edits here never rewrite order history.
 */

$userId = (int) $_SESSION['user_id'];
$action = $_POST['action'] ?? '';
if (!is_string($action)) {
    $action = '?'; // a list names no action: the switch below says "Unknown action."
}
$limit = 50;

require_once __DIR__ . '/ltv_ui.php';
$esc = p202_ltv_esc(...);
$when = p202_ltv_when(...);

$selfUrl = get_absolute_url() . 'tracking202/ajax/ltv_products.php';

$notice = null;
$error = null;

// What to show is read first: a request naming a page or a row nobody can
// name runs no action either.
$offset = p202_ltv_posted_or(fn (): int => p202_ltv_posted_offset($_POST['offset'] ?? null), 0, $error);
$editId = p202_ltv_posted_or(fn (): int => p202_ltv_posted_id_or_none(
    $_POST['edit'] ?? null,
    'Pick the product to edit from the list.'
), 0, $error);

try {
    $conn = new \Prosper202\Database\Connection($db);

    if ($action !== '' && $error === null) {
        if (!AUTH::check_csrf_token()) {
            $error = 'Your session token was invalid — please try again.';
        } else {
            try {
                switch ($action) {
                    case 'save_product':
                        $productId = p202_ltv_posted_id(
                            $_POST['product_id'] ?? null,
                            'Pick the product to edit from the list.'
                        );
                        $name = trim(p202_ltv_posted_text($_POST['product_name'] ?? null, 'product_name'));
                        $sku = trim(p202_ltv_posted_text($_POST['product_sku'] ?? null, 'product_sku'));
                        $priceRaw = trim(p202_ltv_posted_text($_POST['product_price'] ?? null, 'product_price'));
                        if ($name === '') {
                            throw new \RuntimeException('Product name must not be empty.');
                        }
                        $price = null;
                        if ($priceRaw !== '') {
                            if (!is_numeric($priceRaw) || (float) $priceRaw < 0) {
                                throw new \RuntimeException('Price must be a non-negative number.');
                            }
                            $price = (float) $priceRaw;
                        }
                        $stmt = $conn->prepareWrite(
                            'UPDATE 202_products SET name = ?, sku = ?, price = ?, updated_at = ?
                             WHERE product_id = ? AND user_id = ?'
                        );
                        $conn->bind($stmt, 'ssdiii', [
                            mb_substr($name, 0, 255),
                            $sku !== '' ? mb_substr($sku, 0, 191) : null,
                            $price,
                            time(),
                            $productId,
                            $userId,
                        ]);
                        if ($conn->executeUpdate($stmt) === 0) {
                            // Zero rows can mean "unchanged", so verify existence
                            // before calling it an error.
                            $check = $conn->prepareRead(
                                'SELECT product_id FROM 202_products WHERE product_id = ? AND user_id = ? LIMIT 1'
                            );
                            $conn->bind($check, 'ii', [$productId, $userId]);
                            if ($conn->fetchOne($check) === null) {
                                throw new \RuntimeException('Product not found.');
                            }
                        }
                        $notice = 'Product updated. Past order line items keep their sale-time snapshot.';
                        break;

                    case 'delete_product':
                        $productId = p202_ltv_posted_id(
                            $_POST['product_id'] ?? null,
                            'Pick the product to delete from the list.'
                        );
                        $check = $conn->prepareRead(
                            'SELECT COUNT(*) AS c FROM 202_revenue_line_items WHERE product_id = ? AND user_id = ?'
                        );
                        $conn->bind($check, 'ii', [$productId, $userId]);
                        $refs = $conn->fetchOne($check);
                        if (((int) ($refs['c'] ?? 0)) > 0) {
                            throw new \RuntimeException(
                                'This product appears on ' . (int) $refs['c'] . ' order line item(s) and cannot be deleted.'
                            );
                        }
                        $stmt = $conn->prepareWrite(
                            'DELETE FROM 202_products WHERE product_id = ? AND user_id = ?'
                        );
                        $conn->bind($stmt, 'ii', [$productId, $userId]);
                        if ($conn->executeUpdate($stmt) === 0) {
                            throw new \RuntimeException('Product not found.');
                        }
                        $notice = 'Product deleted.';
                        break;

                    default:
                        throw new \RuntimeException('Unknown action.');
                }
            } catch (\RuntimeException $actionError) {
                $error = $actionError->getMessage();
            }
        }
    }

    $countStmt = $conn->prepareRead('SELECT COUNT(*) AS total FROM 202_products WHERE user_id = ?');
    $conn->bind($countStmt, 'i', [$userId]);
    $totalProducts = (int) ($conn->fetchOne($countStmt)['total'] ?? 0);

    // Deleting the last product on the final page would leave the posted
    // offset past the end — snap back to the last real page instead of
    // rendering a misleading empty state.
    if ($offset >= $totalProducts) {
        $offset = $totalProducts > 0 ? (int) (floor(($totalProducts - 1) / $limit) * $limit) : 0;
    }

    [$cur, $products, $others] = $conn->atOneMoment(static function () use ($conn, $userId, $limit, $offset): array {
        $cur = \Prosper202\Ltv\LtvCurrencies::of($conn, $userId);
        $stmt = $conn->prepareRead(
            'SELECT p.product_id, p.external_product_id, p.sku, p.name, p.price, p.currency,
                    p.created_at, p.updated_at,
                    COALESCE(li.revenue, 0) AS revenue,
                    COALESCE(li.orders, 0) AS orders,
                    COALESCE(li.units, 0) AS units
             FROM 202_products p
             LEFT JOIN (
                SELECT li.product_id, SUM(' . $cur->own('li.amount', 're') . ') AS revenue,
                       COUNT(DISTINCT CASE WHEN re.event_type IN (\'purchase\',\'renewal\',\'one_time\')
                                           THEN li.event_id END) AS orders,
                       SUM(li.quantity) AS units
                FROM 202_revenue_line_items li
                INNER JOIN 202_revenue_events re ON re.event_id = li.event_id
                WHERE li.user_id = ? AND li.product_id IS NOT NULL
                GROUP BY li.product_id
             ) li ON li.product_id = p.product_id
             WHERE p.user_id = ?
             ORDER BY revenue DESC, p.product_id ASC
             LIMIT ? OFFSET ?'
        );
        $conn->bind($stmt, 'iiii', [$userId, $userId, $limit, $offset]);
        $products = $conn->fetchAll($stmt);
        $others = !$cur->mixed() ? [] : $cur->others(
            'SELECT li.product_id AS k, re.currency, SUM(li.amount) AS total_revenue
             FROM 202_revenue_line_items li
             INNER JOIN 202_revenue_events re ON re.event_id = li.event_id AND re.user_id = li.user_id
             WHERE li.user_id = ? AND li.product_id IS NOT NULL
             GROUP BY li.product_id, re.currency',
            'i',
            [$userId]
        );

        return [$cur, $products, $others];
    });
} catch (\Throwable $e) {
    error_log('ltv_products: ' . $e->getMessage());
    echo '<div class="alert alert-warning">Product data is unavailable. Run the LTV migration if you have not yet.</div>';
    return;
}

$csrfToken = (string) ($_SESSION['token'] ?? '');
if ($error !== null && $action === 'save_product') {
    // The row a refused save named stays open, when it names one exactly.
    $editId = \Prosper202\Http\PostedId::read($_POST['product_id'] ?? null) ?? 0;
}
?>

<?php echo p202_ltv_ui_styles(); ?>
<?php echo p202_ltv_tabs('products'); ?>

<?php if ($notice !== null && $error === null) { ?>
    <?php echo p202_ltv_flash('success', $esc($notice)); ?>
<?php } ?>
<?php if ($error !== null) { ?>
    <?php echo p202_ltv_flash('error', $esc($error)); ?>
<?php } ?>

<?php echo p202_ltv_card_open('Product Catalog',
    number_format($totalProducts) . ' product(s) — created automatically from order line items'); ?>
    <div class="p202-table-wrap">
        <table class="table p202-table table-hover">
            <thead>
                <tr>
                    <th>Product</th>
                    <th>SKU</th>
                    <th>External ID</th>
                    <th class="num">List Price</th>
                    <th class="num">Orders</th>
                    <th class="num">Units</th>
                    <th class="num">Revenue</th>
                    <th>First Seen</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                <?php if ($products === []) { ?>
                    <tr><td colspan="9">
                        <?php echo p202_ltv_empty('bi-cart', 'No products yet',
                            'They appear automatically when conversions or API revenue include line items.'); ?>
                    </td></tr>
                <?php } ?>
                <?php foreach ($products as $product) {
                    $productId = (int) $product['product_id'];
                    $earned = ['total_revenue' => $product['revenue'], 'currency' => $cur->currency, 'other_currencies' => $others[(string) $productId] ?? []];
                    if ($productId === $editId) {
                ?>
                    <tr id="ltv-product-row-<?php echo $productId; ?>">
                        <td>
                            <input type="hidden" name="token" value="<?php echo $esc($csrfToken); ?>" />
                            <input type="hidden" name="action" value="save_product" />
                            <input type="hidden" name="product_id" value="<?php echo $productId; ?>" />
                            <input type="text" class="form-control form-control-sm" name="product_name" maxlength="255"
                                value="<?php echo $esc($product['name'] ?? ''); ?>">
                        </td>
                        <td><input type="text" class="form-control form-control-sm" name="product_sku" maxlength="191"
                                value="<?php echo $esc($product['sku'] ?? ''); ?>"></td>
                        <td><?php echo $esc($product['external_product_id'] ?? '') ?: '<span class="text-secondary">—</span>'; ?></td>
                        <td class="num"><input type="text" class="form-control form-control-sm" name="product_price" size="8" style="width: 90px;"
                                value="<?php echo ($product['price'] ?? null) !== null ? $esc($product['price']) : ''; ?>"></td>
                        <td class="num"><?php echo number_format((int) ($product['orders'] ?? 0)); ?></td>
                        <td class="num"><?php echo number_format((float) ($product['units'] ?? 0)); ?></td>
                        <?php echo p202_ltv_sum_cell($earned, 'total_revenue'); ?>
                        <td><?php echo $when($product['created_at'] ?? 0); ?></td>
                        <td class="num" style="white-space: nowrap;">
                            <button type="button" class="btn btn-sm btn-primary" onclick="ltvProductSave(<?php echo $productId; ?>);">Save</button>
                            <button type="button" class="btn btn-secondary btn-sm" onclick="ltvProductsReload();">Cancel</button>
                        </td>
                    </tr>
                <?php } else { ?>
                    <tr>
                        <td class="fw-bold"><?php echo $esc($product['name'] ?? ''); ?></td>
                        <td><?php echo $esc($product['sku'] ?? '') ?: '<span class="text-secondary">—</span>'; ?></td>
                        <td><?php echo $esc($product['external_product_id'] ?? '') ?: '<span class="text-secondary">—</span>'; ?></td>
                        <td class="num"><?php echo ($product['price'] ?? null) !== null ? $esc(p202_ltv_amount($product['price'], $product['currency'])) : '<span class="text-secondary">—</span>'; ?></td>
                        <td class="num"><?php echo number_format((int) ($product['orders'] ?? 0)); ?></td>
                        <td class="num"><?php echo number_format((float) ($product['units'] ?? 0)); ?></td>
                        <?php echo p202_ltv_sum_cell($earned, 'total_revenue', 'num fw-bold'); ?>
                        <td><?php echo $when($product['created_at'] ?? 0); ?></td>
                        <td class="num" style="white-space: nowrap;">
                            <button type="button" class="btn btn-secondary btn-sm" onclick="ltvProductEdit(<?php echo $productId; ?>);"><i class="bi bi-pencil"></i> Edit</button>
                            <button type="button" class="btn btn-sm btn-outline-danger" onclick="ltvProductDelete(<?php echo $productId; ?>);">Delete</button>
                        </td>
                    </tr>
                <?php } ?>
                <?php } ?>
            </tbody>
        </table>
    </div>
    <?php echo p202_ltv_pager($offset, $limit, $totalProducts, 'ltvProductsLoad'); ?>
<?php echo p202_ltv_card_close(); ?>

<script type="text/javascript">
    function ltvProductsLoad(offset) {
        ltvNav('products', { offset: offset });
    }
    function ltvProductsReload() {
        ltvProductsLoad(<?php echo $offset; ?>);
    }
    function ltvProductEdit(productId) {
        ltvNav('products', { edit: productId, offset: <?php echo $offset; ?> });
    }
    function ltvProductSave(productId) {
        loadContentPost('<?php echo $selfUrl; ?>',
            $('#ltv-product-row-' + productId).find('input').serialize() + '&offset=<?php echo $offset; ?>');
    }
    function ltvProductDelete(productId) {
        if (!window.confirm('Delete this product? Only possible when no order line items reference it.')) { return; }
        loadContentPost('<?php echo $selfUrl; ?>', {
            action: 'delete_product',
            product_id: productId,
            offset: <?php echo $offset; ?>,
            token: <?php echo json_encode($csrfToken); ?>
        });
    }
</script>
