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
 * Company (ABM account) management: every company entity with live contact
 * and revenue rollups, plus rename, email-domain assignment (drives customer
 * auto-attach), merge and delete-if-empty. Company names click through to
 * the engagement drill-down.
 */

$userId = (int) $_SESSION['user_id'];
$action = $_POST['action'] ?? '';
if (!is_string($action)) {
    $action = '?'; // a list names no action: the switch below says "Unknown action."
}
$limit = 50;

require_once __DIR__ . '/ltv_ui.php';
$money = p202_ltv_money(...);
$esc = p202_ltv_esc(...);
$when = p202_ltv_when(...);

$selfUrl = get_absolute_url() . 'tracking202/ajax/ltv_companies.php';

$notice = null;
$error = null;

// What to show is read first: a request naming a page or a row nobody can
// name runs no action either.
$offset = p202_ltv_posted_or(fn (): int => p202_ltv_posted_offset($_POST['offset'] ?? null), 0, $error);
$editId = p202_ltv_posted_or(fn (): int => p202_ltv_posted_id_or_none(
    $_POST['edit'] ?? null,
    'Pick the company to edit from the list.'
), 0, $error);

try {
    $conn = new \Prosper202\Database\Connection($db);
    $companiesRepo = new \Prosper202\Ltv\MysqlCompanyRepository($conn);

    if ($action !== '' && $error === null) {
        if (!AUTH::check_csrf_token()) {
            $error = 'Your session token was invalid — please try again.';
        } else {
            try {
                switch ($action) {
                    case 'add_company':
                        $companiesRepo->resolveOrCreate(
                            $userId,
                            p202_ltv_posted_text($_POST['company_name'] ?? null, 'company_name')
                        );
                        $notice = 'Company saved.';
                        break;

                    case 'update_company':
                        $pick = 'Pick the company to edit from the list.';
                        $companyId = p202_ltv_posted_id($_POST['company_id'] ?? null, $pick);
                        $changes = [
                            'name' => p202_ltv_posted_text($_POST['company_name'] ?? null, 'company_name'),
                            'domain' => p202_ltv_posted_text($_POST['company_domain'] ?? null, 'company_domain'),
                        ];
                        // One atomic update: name and domain are validated
                        // together before anything commits, so a rejected
                        // domain can never leave a half-applied rename.
                        p202_ltv_write(fn () => $companiesRepo->update($userId, $companyId, $changes), $pick);
                        $notice = 'Company updated. Customers with matching email domains will auto-attach.';
                        break;

                    case 'merge_company':
                        $pickKept = 'Pick the company to keep from the list.';
                        $pickGone = 'Pick the company to merge away from the list.';
                        $keptId = p202_ltv_posted_id($_POST['company_id'] ?? null, $pickKept);
                        $goneId = p202_ltv_posted_id($_POST['source_company_id'] ?? null, $pickGone);
                        // merge() refuses another account's source as API input ("source_company_id N not found").
                        if ($companiesRepo->get($userId, $goneId) === null) {
                            throw new \RuntimeException($pickGone);
                        }
                        p202_ltv_write(
                            fn () => $companiesRepo->merge($userId, $goneId, $keptId),
                            $pickKept,
                            'One of the two companies was merged or deleted while this merge ran, and nothing was'
                                . ' merged. ' . $pickGone
                        );
                        $notice = 'Companies merged.';
                        break;

                    case 'delete_company':
                        $pick = 'Pick the company to delete from the list.';
                        $companyId = p202_ltv_posted_id($_POST['company_id'] ?? null, $pick);
                        // A conflict here is what the company still holds, said by the repository.
                        p202_ltv_write(fn () => $companiesRepo->delete($userId, $companyId), $pick);
                        $notice = 'Company deleted.';
                        break;

                    default:
                        throw new \RuntimeException('Unknown action.');
                }
            } catch (\RuntimeException $actionError) {
                $error = $actionError->getMessage();
            }
        }
    }

    $list = $companiesRepo->listWithRollups($userId, $limit, $offset);
} catch (\Throwable $e) {
    error_log('ltv_companies: ' . $e->getMessage());
    echo '<div class="alert alert-warning">Company data is unavailable. '
        . 'Run the LTV migration (or the 1.9.70 upgrade) if you have not yet.</div>';
    return;
}

$csrfToken = (string) ($_SESSION['token'] ?? '');
if ($error !== null && $action === 'update_company') {
    // The row a refused save named stays open, when it names one exactly.
    $editId = \Prosper202\Http\PostedId::read($_POST['company_id'] ?? null) ?? 0;
}
?>

<?php echo p202_ltv_ui_styles(); ?>
<?php echo p202_ltv_tabs('companies'); ?>

<?php if ($notice !== null && $error === null) { ?>
    <?php echo p202_ltv_flash('success', $esc($notice)); ?>
<?php } ?>
<?php if ($error !== null) { ?>
    <?php echo p202_ltv_flash('error', $esc($error)); ?>
<?php } ?>

<?php echo p202_ltv_card_open('Companies',
    number_format((int) $list['total']) . ' account(s) — customers attach by company name or email domain'); ?>
    <div class="p202-table-wrap">
        <table class="table p202-table table-hover">
            <thead>
                <tr>
                    <th>Company</th>
                    <th>Email Domain</th>
                    <th class="num">Contacts</th>
                    <th class="num">Orders</th>
                    <th class="num">Revenue</th>
                    <th class="num">MRR</th>
                    <th>Last Activity</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                <?php if ($list['rows'] === []) { ?>
                    <tr><td colspan="8">
                        <?php echo p202_ltv_empty('bi-building', 'No companies yet',
                            'They are created when a customer gets a company name, by the nightly linking sweep, or manually below.'); ?>
                    </td></tr>
                <?php } ?>
                <?php foreach ($list['rows'] as $companyRow) {
                    $companyId = (int) $companyRow['company_id'];
                    if ($companyId === $editId) {
                ?>
                    <tr id="ltv-company-row-<?php echo $companyId; ?>">
                        <td>
                            <input type="hidden" name="token" value="<?php echo $esc($csrfToken); ?>" />
                            <input type="hidden" name="company_id" value="<?php echo $companyId; ?>" />
                            <input type="text" class="form-control form-control-sm" name="company_name" maxlength="255"
                                value="<?php echo $esc($companyRow['name'] ?? ''); ?>">
                        </td>
                        <td><input type="text" class="form-control form-control-sm" name="company_domain" maxlength="191"
                                placeholder="example.com" value="<?php echo $esc($companyRow['domain'] ?? ''); ?>"></td>
                        <td class="num"><?php echo number_format((int) ($companyRow['contacts'] ?? 0)); ?></td>
                        <td class="num"><?php echo number_format((int) ($companyRow['order_count'] ?? 0)); ?></td>
                        <td class="num">$<?php echo $money($companyRow['total_revenue'] ?? 0); ?></td>
                        <td class="num">$<?php echo $money($companyRow['mrr'] ?? 0); ?></td>
                        <td><?php echo $when($companyRow['last_activity_time'] ?? 0); ?></td>
                        <td class="num" style="white-space: nowrap;">
                            <button type="button" class="btn btn-sm btn-primary" onclick="ltvCompanySave(<?php echo $companyId; ?>);">Save</button>
                            <button type="button" class="btn btn-secondary btn-sm" onclick="ltvCompaniesLoad(<?php echo $offset; ?>);">Cancel</button>
                        </td>
                    </tr>
                <?php } else { ?>
                    <tr>
                        <td class="p202-table__link-row" onclick="ltvCompanyView(this.getAttribute('data-company'));"
                            data-company="<?php echo $esc($companyRow['name'] ?? ''); ?>" title="View engagement drill-down">
                            <a href="#" onclick="return false;" class="fw-bold"><?php echo $esc($companyRow['name'] ?? ''); ?></a>
                            <span class="text-secondary" style="font-size: 12px;">#<?php echo $companyId; ?></span>
                        </td>
                        <td><?php echo $esc($companyRow['domain'] ?? '') ?: '<span class="text-secondary">—</span>'; ?></td>
                        <td class="num"><?php echo number_format((int) ($companyRow['contacts'] ?? 0)); ?></td>
                        <td class="num"><?php echo number_format((int) ($companyRow['order_count'] ?? 0)); ?></td>
                        <td class="num fw-bold">$<?php echo $money($companyRow['total_revenue'] ?? 0); ?></td>
                        <td class="num">$<?php echo $money($companyRow['mrr'] ?? 0); ?></td>
                        <td><?php echo $when($companyRow['last_activity_time'] ?? 0); ?></td>
                        <td class="num" style="white-space: nowrap;">
                            <button type="button" class="btn btn-secondary btn-sm" onclick="ltvCompanyEdit(<?php echo $companyId; ?>);"><i class="bi bi-pencil"></i> Edit</button>
                            <?php $mergeTargetJson = json_encode([
                                'id' => $companyId,
                                'label' => (string) ($companyRow['name'] ?? ('#' . $companyId)),
                                'sub' => trim(implode(' · ', array_filter([(string) ($companyRow['domain'] ?? ''), '#' . $companyId]))),
                                'meta' => number_format((int) ($companyRow['contacts'] ?? 0)) . ' contact' . (((int) ($companyRow['contacts'] ?? 0)) === 1 ? '' : 's'),
                            ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>
                            <button type="button" class="btn btn-secondary btn-sm" onclick='ltvCompanyMerge(<?php echo $mergeTargetJson; ?>);' title="Merge another company into this one"><i class="bi bi-arrows-collapse"></i> Merge</button>
                            <button type="button" class="btn btn-sm btn-outline-danger" onclick="ltvCompanyDelete(<?php echo $companyId; ?>);">Delete</button>
                        </td>
                    </tr>
                <?php } ?>
                <?php } ?>
            </tbody>
        </table>
    </div>
    <?php echo p202_ltv_pager($offset, $limit, (int) $list['total'], 'ltvCompaniesLoad'); ?>
    <div class="p202-toolbar p202-panel__filter border-top py-3">
        <input type="text" class="form-control form-control-sm" id="ltv-new-company" maxlength="255" placeholder="New company name"
               onkeydown="if (event.key === 'Enter') { ltvCompanyAdd(); return false; }">
        <button type="button" class="btn btn-secondary btn-sm" onclick="ltvCompanyAdd();"><i class="bi bi-plus-lg"></i> Add Company</button>
    </div>
<?php echo p202_ltv_card_close(); ?>

<script type="text/javascript">
    function ltvCompaniesLoad(offset) {
        ltvNav('companies', { offset: offset });
    }
    function ltvCompanyEdit(companyId) {
        ltvNav('companies', { edit: companyId, offset: <?php echo $offset; ?> });
    }
    function ltvCompanySave(companyId) {
        var row = $('#ltv-company-row-' + companyId);
        loadContentPost('<?php echo $selfUrl; ?>', {
            action: 'update_company',
            token: row.find('input[name=token]').val(),
            company_id: companyId,
            company_name: row.find('input[name=company_name]').val(),
            company_domain: row.find('input[name=company_domain]').val()
        });
    }
    function ltvCompanyAdd() {
        var name = $('#ltv-new-company').val();
        if (!name || !name.trim()) { return; }
        loadContentPost('<?php echo $selfUrl; ?>', {
            action: 'add_company',
            company_name: name.trim(),
            token: <?php echo json_encode($csrfToken); ?>
        });
    }
    function ltvCompanyMerge(target) {
        ltvMergeOpen({
            entity: 'company',
            noun: 'company',
            placeholder: 'Search companies by name or domain…',
            moves: 'all attached contacts (their company name is rewritten to the kept record)',
            target: target,
            confirm: function(keptId, goneId) {
                loadContentPost('<?php echo $selfUrl; ?>', {
                    action: 'merge_company',
                    company_id: keptId,
                    source_company_id: goneId,
                    token: <?php echo json_encode($csrfToken); ?>
                });
            }
        });
    }
    function ltvCompanyDelete(companyId) {
        if (!window.confirm('Delete this company? Only possible when no customers are attached.')) { return; }
        loadContentPost('<?php echo $selfUrl; ?>', {
            action: 'delete_company',
            company_id: companyId,
            token: <?php echo json_encode($csrfToken); ?>
        });
    }
    function ltvCompanyView(company) {
        ltvNav('company', { company: company });
    }
</script>

<?php require __DIR__ . '/ltv_merge_modal.php'; ?>
