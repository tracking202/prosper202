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

//set the timezone for the user, for entering their dates.
AUTH::set_timezone($_SESSION['user_timezone']);

/**
 * Customer detail partial for the LTV report. Three modes:
 *   default          — read-only detail view with an Edit button
 *   mode=edit        — edit form (CRM fields + all defined custom fields)
 *   action=save      — CSRF-checked save via MysqlCustomerCrmRepository::upsert(),
 *                      then the detail view again (or the form + error message
 *                      with the entered values preserved on validation failure)
 */

$userId = (int) $_SESSION['user_id'];

require_once __DIR__ . '/ltv_ui.php';
$esc = p202_ltv_esc(...);
$when = static fn (mixed $ts): string => p202_ltv_when($ts, true);

$selfUrl = get_absolute_url() . 'tracking202/ajax/ltv_customer.php';

$saveError = null;
$saved = false;
$crmColumns = ['first_name', 'last_name', 'phone', 'company',
    'address_line1', 'address_line2', 'city', 'region', 'postal_code', 'country'];

// The customer every action here acts on and the page shows, read exactly
// (an Erase posted with `12abc` erased customer 12), and what to do with it;
// a request that names neither exactly runs nothing.
$customerId = 0;
$mode = '';
$action = '';
$noCustomer = 'Pick the customer from the Customer LTV list.';
try {
    $customerId = p202_ltv_posted_id($_POST['customer_id'] ?? $_GET['customer_id'] ?? null, $noCustomer);
    $mode = p202_ltv_posted_text($_POST['mode'] ?? null, 'mode');
    $action = p202_ltv_posted_choice(
        $_POST['action'] ?? null,
        array_fill_keys(['erase', 'merge', 'add_alias', 'delete_alias', 'save'], ''),
        '',
        'Unknown action.'
    );
} catch (\RuntimeException $requestError) {
    $saveError = $requestError->getMessage();
}

try {
    $conn = new \Prosper202\Database\Connection($db);
    $customersRepo = new \Prosper202\Ltv\MysqlCustomerRepository($conn);
    $fieldsRepo = new \Prosper202\Ltv\MysqlCustomerFieldRepository($conn);
    $crm = new \Prosper202\Ltv\MysqlCustomerCrmRepository($conn, $customersRepo, $fieldsRepo);

    // Every action acts only on one of the account's own customers.
    if ($action !== '' && $customerId > 0 && !$customersRepo->customerBelongsToUser($customerId, $userId)) {
        $saveError = $noCustomer;
        $action = '';
    }

    // ---- Erase (CSRF-gated, destructive: PII removed, ledger kept) ----
    if ($action === 'erase' && $customerId > 0) {
        if (!AUTH::check_csrf_token()) {
            $saveError = 'Your session token was invalid — please try again.';
        } else {
            try {
                $crm->erase($userId, $customerId);
                echo p202_ltv_ui_styles()
                    . '<a href="#" class="btn btn-link btn-sm px-0 mb-2" onclick="ltvNav(\'report\'); return false;">'
                    . '<i class="bi bi-chevron-left"></i> Back to Customer LTV</a>'
                    . p202_ltv_flash('success', 'Customer erased: personal data, aliases, custom fields and '
                        . 'personalization tokens removed. Revenue totals were kept for reporting integrity.');
                return;
            } catch (\RuntimeException $eraseError) {
                $saveError = $eraseError->getMessage();
            }
        }
    }

    // ---- Merge (CSRF-gated: another customer merges INTO this one) ----
    if ($action === 'merge' && $customerId > 0) {
        if (!AUTH::check_csrf_token()) {
            $saveError = 'Your session token was invalid — please try again.';
        } else {
            try {
                $pickSource = 'Pick the customer to merge away from the list.';
                $sourceId = p202_ltv_posted_id($_POST['source_customer_id'] ?? null, $pickSource);
                p202_ltv_write(
                    fn () => $crm->merge($userId, $sourceId, $customerId),
                    $noCustomer,
                    'One of the two customers was changed by another request while this merge ran, and nothing'
                        . ' was merged. Refresh the list and select both customers again.',
                    $pickSource
                );
                $saved = true; // fall through to render the refreshed detail
            } catch (\RuntimeException $mergeError) {
                $saveError = $mergeError->getMessage();
            }
        }
    }

    // ---- Alias add/remove (CSRF-gated identity edits) ----
    if ($action === 'add_alias' && $customerId > 0) {
        if (!AUTH::check_csrf_token()) {
            $saveError = 'Your session token was invalid — please try again.';
        } else {
            try {
                $aliasType = p202_ltv_posted_text($_POST['alias_type'] ?? 'custom', 'alias_type');
                $aliasValue = p202_ltv_posted_text($_POST['alias_value'] ?? null, 'alias_value');
                $owner = $conn::retryLockErrors(fn (): int => $conn->transaction(fn (): int => $customersRepo->addAlias(
                    $userId,
                    $customerId,
                    $aliasType,
                    $aliasValue,
                    time()
                )), timeoutTries: 1);
                if ($owner !== $customerId) {
                    $saveError = 'That identity already belongs to customer #' . $owner
                        . ' — merge the two records instead of re-pointing the alias.';
                } else {
                    $saved = true;
                }
            } catch (\RuntimeException $aliasError) {
                $saveError = $aliasError->getMessage();
            }
        }
    }
    if ($action === 'delete_alias' && $customerId > 0) {
        if (!AUTH::check_csrf_token()) {
            $saveError = 'Your session token was invalid — please try again.';
        } else {
            try {
                $pick = 'Pick the identity to unlink from the list.';
                $aliasId = p202_ltv_posted_id($_POST['alias_id'] ?? null, $pick);
                p202_ltv_write(fn () => $customersRepo->deleteAlias($userId, $customerId, $aliasId), $pick);
                $saved = true;
            } catch (\RuntimeException $aliasError) {
                $saveError = $aliasError->getMessage();
            }
        }
    }

    // ---- Save (CSRF-gated write) ----
    if ($action === 'save' && $customerId > 0) {
        if (!AUTH::check_csrf_token()) {
            $saveError = 'Your session token was invalid — please try again.';
            $mode = 'edit';
        } else {
            try {
                // The form posts every field, and an emptied one clears the
                // stored value; so one left out, or the group sent as one
                // value, is refused rather than read as emptied.
                $crmInput = p202_ltv_posted_group($_POST['crm'] ?? null, 'crm');
                $cfInput = p202_ltv_posted_group($_POST['cf'] ?? null, 'cf');
                $payload = ['customer_id' => $customerId];
                foreach ($crmColumns as $column) {
                    if (!array_key_exists($column, $crmInput)) {
                        throw new \RuntimeException('The form left out "crm[' . $column . ']"; nothing was saved.');
                    }
                    $payload[$column] = trim($crmInput[$column]);
                }
                $unknown = array_diff_key($crmInput, array_flip($crmColumns));
                if ($unknown !== []) {
                    throw new \RuntimeException(
                        'The form sent "crm[' . array_key_first($unknown) . ']", which is no customer field.'
                    );
                }
                if (!array_key_exists('email', $_POST)) {
                    throw new \RuntimeException('The form left out "email"; nothing was saved.');
                }
                $payload['email'] = trim(p202_ltv_posted_text($_POST['email'], 'email'));
                if ($cfInput !== []) {
                    $payload['custom_fields'] = array_map(trim(...), $cfInput);
                }

                $crm->upsert($userId, $payload);
                $saved = true;
            } catch (\RuntimeException $validation) {
                $saveError = $validation->getMessage();
                $mode = 'edit'; // re-render the form with the entered values
            }
        }
    }

    $customer = $customerId > 0 ? $crm->get($userId, $customerId, 50) : null;
    $fieldDefinitions = $customer !== null ? $fieldsRepo->list($userId) : [];

    $engagement = [];
    $engagementEvents = [];
    $nextOffer = null;
    $nextOfferShown = null;
    $engagementScore = 0;
    if ($customer !== null) {
        $engagementRepo = new \Prosper202\Ltv\MysqlEngagementRepository($conn);
        $engagement = $engagementRepo->customerEngagement($userId, $customerId, 90);
        $engagementEvents = $engagementRepo->customerEvents($userId, $customerId, 90, 25);
        try {
            $offerView = (new \Prosper202\Ltv\MysqlRecommendationRepository($conn))->customerView($userId, $customerId);
        } catch (\Prosper202\Ltv\RecordNotFoundException) {
            // A merged customer still has a profile, but cannot receive an offer.
            $offerView = ['offer' => null, 'pools' => null];
        }
        $nextOffer = $offerView['offer'];
        $nextOfferShown = null;
        if ($nextOffer !== null) {
            // Exposure so far, from the recommendation decision log.
            $shownStmt = $conn->prepareRead(
                'SELECT SUM(times_shown) AS shown, MIN(first_shown_at) AS first_at
                 FROM 202_offer_recommendations
                 WHERE user_id = ? AND customer_id = ? AND campaign_id = ?'
            );
            $conn->bind($shownStmt, 'iii', [$userId, $customerId, (int) $nextOffer['campaign_id']]);
            $shownRow = $conn->fetchOne($shownStmt);
            if ($shownRow !== null && (int) ($shownRow['shown'] ?? 0) > 0) {
                $nextOfferShown = ['shown' => (int) $shownRow['shown'], 'first_at' => (int) $shownRow['first_at']];
            }
        }
        $engagementScore = \Prosper202\Ltv\MysqlEngagementRepository::engagementScore(
            $engagementRepo->customerEngagementAggregates($userId, $customerId, 90),
            null,
            $engagementRepo->scoreWeights($userId)
        );
    }
} catch (\Throwable $e) {
    error_log('ltv_customer: ' . $e->getMessage());
    $customer = null;
    $fieldDefinitions = [];
    $engagement = [];
    $engagementEvents = [];
    $nextOffer = null;
    $nextOfferShown = null;
    $engagementScore = 0;
}
?>

<?php echo p202_ltv_ui_styles(); ?>

<a href="#" class="btn btn-link btn-sm px-0 mb-2" onclick="ltvNav('report'); return false;"><i class="bi bi-chevron-left"></i> Back to Customer LTV</a>

<?php if ($customer === null) { ?>
    <?php echo $saveError !== null
        ? p202_ltv_flash('error', $esc($saveError))
        : p202_ltv_flash('warn', 'Customer not found.'); ?>
    <?php return; ?>
<?php } ?>

<?php if ($saved) { ?>
    <?php echo p202_ltv_flash('success', 'Customer updated.'); ?>
<?php } ?>
<?php if ($saveError !== null) { ?>
    <?php echo p202_ltv_flash('error', $esc($saveError)); ?>
<?php } ?>

<?php
$displayName = trim(((string) ($customer['first_name'] ?? '')) . ' ' . ((string) ($customer['last_name'] ?? '')));
if ($displayName === '') {
    $displayName = (string) ($customer['company'] ?? '');
}
if ($displayName === '') {
    $displayName = (string) ($customer['primary_ref'] ?? ('Customer #' . $customerId));
}
$avatarInitial = mb_strtoupper(mb_substr($displayName, 0, 1));

// When re-rendering the edit form after a failed save, show what the user
// typed, not the stored values, so nothing they entered is lost; a field the
// request left out or sent as a list shows the stored value.
$fromPost = $saveError !== null && $action === 'save';
$typed = static function (string $group, string $key) use ($fromPost): ?string {
    $posted = $group === '' ? ($_POST[$key] ?? null) : ($_POST[$group] ?? null);
    if ($group !== '') {
        $posted = is_array($posted) ? ($posted[$key] ?? null) : null;
    }

    return $fromPost && is_string($posted) ? trim($posted) : null;
};
$crmValue = static fn (string $column): string => $typed('crm', $column) ?? (string) ($customer[$column] ?? '');
$emailValue = $typed('', 'email') ?? (string) ($customer['email'] ?? '');
$cfValue = static function (array $field) use ($typed, $customer): string {
    $key = (string) $field['field_key'];
    $posted = $typed('cf', $key);
    if ($posted !== null) {
        return $posted;
    }
    $value = $customer['custom_fields'][$key] ?? null;
    if ($value === null) {
        return '';
    }
    return match ((string) $field['field_type']) {
        'boolean' => $value ? '1' : '0',
        'date' => date('Y-m-d', (int) $value),
        default => (string) $value,
    };
};
?>

<?php if ($mode === 'edit') { ?>
    <!-- ================= EDIT MODE ================= -->
    <div class="p202-page-header">
        <span class="p202-page-header__icon"><?php echo $esc($avatarInitial); ?></span>
        <div class="p202-page-header__text">
            <div class="p202-page-header__title">Edit <?php echo $esc($displayName); ?></div>
            <div class="p202-page-header__desc">Customer #<?php echo (int) $customer['customer_id']; ?></div>
        </div>
    </div>

    <form id="ltv-customer-edit-form" onsubmit="return false;">
        <input type="hidden" name="token" value="<?php echo $esc($_SESSION['token'] ?? ''); ?>" />
        <input type="hidden" name="customer_id" value="<?php echo (int) $customer['customer_id']; ?>" />
        <input type="hidden" name="action" value="save" />

        <div class="d-grid gap-3 mb-3" style="grid-template-columns: repeat(auto-fit, minmax(min(100%, 380px), 1fr));">
            <?php echo p202_ltv_card_open('Profile'); ?>
                <div class="p202-panel__body">
                    <div class="row g-2 py-2 border-bottom"><div class="col-sm-4 text-secondary">Customer Ref
                            <small class="d-block">Identity key — managed via aliases, not editable.</small></div>
                        <div class="col-sm-8 text-break"><?php echo $esc($customer['primary_ref'] ?? ''); ?></div></div>
                    <div class="row g-2 py-2 border-bottom"><div class="col-sm-4 text-secondary">First Name</div>
                        <div class="col-sm-8 text-break"><input type="text" class="form-control form-control-sm" name="crm[first_name]" maxlength="100" value="<?php echo $esc($crmValue('first_name')); ?>"></div></div>
                    <div class="row g-2 py-2 border-bottom"><div class="col-sm-4 text-secondary">Last Name</div>
                        <div class="col-sm-8 text-break"><input type="text" class="form-control form-control-sm" name="crm[last_name]" maxlength="100" value="<?php echo $esc($crmValue('last_name')); ?>"></div></div>
                    <div class="row g-2 py-2 border-bottom"><div class="col-sm-4 text-secondary">Email</div>
                        <div class="col-sm-8 text-break"><input type="text" class="form-control form-control-sm" name="email" maxlength="255" value="<?php echo $esc($emailValue); ?>"></div></div>
                    <div class="row g-2 py-2 border-bottom"><div class="col-sm-4 text-secondary">Phone</div>
                        <div class="col-sm-8 text-break"><input type="text" class="form-control form-control-sm" name="crm[phone]" maxlength="50" value="<?php echo $esc($crmValue('phone')); ?>"></div></div>
                    <div class="row g-2 py-2 border-bottom"><div class="col-sm-4 text-secondary">Company</div>
                        <div class="col-sm-8 text-break"><input type="text" class="form-control form-control-sm" name="crm[company]" maxlength="255" value="<?php echo $esc($crmValue('company')); ?>"></div></div>
                </div>
            <?php echo p202_ltv_card_close(); ?>
            <?php echo p202_ltv_card_open('Address'); ?>
                <div class="p202-panel__body">
                    <div class="row g-2 py-2 border-bottom"><div class="col-sm-4 text-secondary">Address Line 1</div>
                        <div class="col-sm-8 text-break"><input type="text" class="form-control form-control-sm" name="crm[address_line1]" maxlength="255" value="<?php echo $esc($crmValue('address_line1')); ?>"></div></div>
                    <div class="row g-2 py-2 border-bottom"><div class="col-sm-4 text-secondary">Address Line 2</div>
                        <div class="col-sm-8 text-break"><input type="text" class="form-control form-control-sm" name="crm[address_line2]" maxlength="255" value="<?php echo $esc($crmValue('address_line2')); ?>"></div></div>
                    <div class="row g-2 py-2 border-bottom"><div class="col-sm-4 text-secondary">City</div>
                        <div class="col-sm-8 text-break"><input type="text" class="form-control form-control-sm" name="crm[city]" maxlength="100" value="<?php echo $esc($crmValue('city')); ?>"></div></div>
                    <div class="row g-2 py-2 border-bottom"><div class="col-sm-4 text-secondary">Region / State</div>
                        <div class="col-sm-8 text-break"><input type="text" class="form-control form-control-sm" name="crm[region]" maxlength="100" value="<?php echo $esc($crmValue('region')); ?>"></div></div>
                    <div class="row g-2 py-2 border-bottom"><div class="col-sm-4 text-secondary">Postal Code</div>
                        <div class="col-sm-8 text-break"><input type="text" class="form-control form-control-sm" name="crm[postal_code]" maxlength="20" value="<?php echo $esc($crmValue('postal_code')); ?>"></div></div>
                    <div class="row g-2 py-2 border-bottom"><div class="col-sm-4 text-secondary">Country <small>2-letter code</small></div>
                        <div class="col-sm-8 text-break"><input type="text" class="form-control form-control-sm" name="crm[country]" maxlength="2" value="<?php echo $esc($crmValue('country')); ?>"></div></div>
                </div>
            <?php echo p202_ltv_card_close(); ?>
        </div>

        <?php if ($fieldDefinitions !== []) { ?>
            <?php echo p202_ltv_card_open('Custom Fields'); ?>
                <div class="p202-panel__body">
                    <?php foreach ($fieldDefinitions as $field) {
                        $key = (string) $field['field_key'];
                        $label = (string) ($field['label'] ?? $key);
                        $type = (string) $field['field_type'];
                        $value = $cfValue($field);
                    ?>
                        <div class="row g-2 py-2 border-bottom">
                            <div class="col-sm-4 text-secondary"><?php echo $esc($label); ?>
                                <small class="d-block"><?php echo $esc($type); ?></small></div>
                            <div class="col-sm-8 text-break">
                                <?php if ($type === 'boolean') { ?>
                                    <select class="form-select form-select-sm" name="cf[<?php echo $esc($key); ?>]">
                                        <option value="" <?php if ($value === '') { echo 'selected'; } ?>>&mdash;</option>
                                        <option value="1" <?php if ($value === '1') { echo 'selected'; } ?>>Yes</option>
                                        <option value="0" <?php if ($value === '0') { echo 'selected'; } ?>>No</option>
                                    </select>
                                <?php } elseif ($type === 'select') {
                                    $options = is_string($field['options'] ?? null) ? json_decode((string) $field['options'], true) : ($field['options'] ?? []);
                                    $options = is_array($options) ? $options : [];
                                ?>
                                    <select class="form-select form-select-sm" name="cf[<?php echo $esc($key); ?>]">
                                        <option value="" <?php if ($value === '') { echo 'selected'; } ?>>&mdash;</option>
                                        <?php foreach ($options as $option) { ?>
                                            <option value="<?php echo $esc($option); ?>" <?php if ($value === (string) $option) { echo 'selected'; } ?>><?php echo $esc($option); ?></option>
                                        <?php } ?>
                                    </select>
                                <?php } else { ?>
                                    <input type="text" class="form-control form-control-sm" name="cf[<?php echo $esc($key); ?>]"
                                        value="<?php echo $esc($value); ?>"
                                        <?php if ($type === 'date') { echo 'placeholder="YYYY-MM-DD"'; } ?>
                                        <?php if ($type === 'number') { echo 'placeholder="e.g. 42.5"'; } ?>>
                                <?php } ?>
                            </div>
                        </div>
                    <?php } ?>
                </div>
            <?php echo p202_ltv_card_close(); ?>
        <?php } ?>

        <div style="display: flex; gap: 8px; align-items: center; margin-bottom: 16px;">
            <button type="button" class="btn btn-sm btn-primary" onclick="ltvCustomerSave();">Save Changes</button>
            <button type="button" class="btn btn-secondary btn-sm" onclick="ltvCustomerView(<?php echo (int) $customer['customer_id']; ?>);">Cancel</button>
            <span class="form-text">Emptying a field clears its stored value.</span>
        </div>
    </form>

    <script type="text/javascript">
        function ltvCustomerView(customerId) {
            ltvNav('customer', { customer_id: customerId });
        }
        function ltvCustomerSave() {
            loadContentPost('<?php echo $selfUrl; ?>', $('#ltv-customer-edit-form').serialize());
        }
    </script>

    <?php return; ?>
<?php } ?>

<!-- ================= VIEW MODE ================= -->
<?php
$addressParts = array_filter([
    (string) ($customer['address_line1'] ?? ''),
    (string) ($customer['address_line2'] ?? ''),
    trim(((string) ($customer['city'] ?? '')) . ' ' . ((string) ($customer['region'] ?? ''))),
    (string) ($customer['postal_code'] ?? ''),
    (string) ($customer['country'] ?? ''),
], static fn (string $part): bool => trim($part) !== '');
$customerStatus = (string) ($customer['status'] ?? 'active');
?>

<div class="p202-page-header">
    <span class="p202-page-header__icon"><?php echo $esc($avatarInitial); ?></span>
    <div class="p202-page-header__text">
        <div class="p202-page-header__title"><?php echo $esc($displayName); ?>
            <?php if ($customerStatus !== 'active') { ?>
                <?php echo p202_ltv_status_pill($customerStatus); ?>
            <?php } ?>
            <?php echo p202_ltv_pill('Engagement ' . (int) $engagementScore . '/100',
                $engagementScore >= 70 ? 'green' : ($engagementScore >= 40 ? 'blue' : 'gray')); ?>
        </div>
        <div class="p202-page-header__desc">Customer #<?php echo (int) $customer['customer_id']; ?></div>
    </div>
    <div class="p202-page-header__actions">
        <button type="button" class="btn btn-secondary btn-sm" onclick="ltvCustomerEdit(<?php echo (int) $customer['customer_id']; ?>);">
            <i class="bi bi-pencil"></i> Edit
        </button>
        <button type="button" class="btn btn-secondary btn-sm" onclick="ltvCustomerMerge(<?php echo (int) $customer['customer_id']; ?>);" title="Merge another customer record into this one">
            <i class="bi bi-arrows-collapse"></i> Merge
        </button>
        <button type="button" class="btn btn-sm btn-outline-danger" onclick="ltvCustomerErase(<?php echo (int) $customer['customer_id']; ?>);" title="Erase personal data (GDPR); revenue totals are kept">
            <i class="bi bi-eraser"></i> Erase
        </button>
    </div>
</div>

<!-- Lifetime rollups -->
<div class="p202-tiles">
    <?php echo p202_ltv_stat('Lifetime Revenue', p202_ltv_amount($customer['total_revenue'] ?? 0, $customer['currency']),
        ((float) ($customer['refunded_amount'] ?? 0)) > 0 ? p202_ltv_amount($customer['refunded_amount'], $customer['currency']) . ' refunded' : '',
        '', p202_ltv_others($customer, 'total_revenue') . p202_ltv_others($customer, 'refunded_amount', ' refunded')); ?>
    <?php echo p202_ltv_stat('Orders', number_format((int) ($customer['order_count'] ?? 0))); ?>
    <?php echo p202_ltv_stat('Avg Order', p202_ltv_amount(match (true) {
        // The orders are counted in every currency, so revenue in one is not theirs.
        p202_ltv_others($customer, 'total_revenue') !== '' => null,
        ((int) ($customer['order_count'] ?? 0)) > 0 => ((float) ($customer['total_revenue'] ?? 0)) / (int) $customer['order_count'],
        default => 0,
    }, $customer['currency'])); ?>
    <?php echo p202_ltv_stat('Active Subs', number_format((int) ($customer['active_subscription_count'] ?? 0))); ?>
    <?php echo p202_ltv_stat('MRR', p202_ltv_amount($customer['mrr'] ?? 0, $customer['currency']), '', '', p202_ltv_others($customer, 'mrr')); ?>
    <?php echo p202_ltv_stat('First Seen', p202_ltv_when($customer['first_seen_time'] ?? 0)); ?>
    <?php echo p202_ltv_stat('Last Activity', p202_ltv_when($customer['last_activity_time'] ?? 0)); ?>
</div>

<!-- Profile + identity -->
<div class="d-grid gap-3 mb-3" style="grid-template-columns: repeat(auto-fit, minmax(min(100%, 380px), 1fr));">
    <?php echo p202_ltv_card_open('Profile'); ?>
        <div class="p202-panel__body">
            <div class="row g-2 py-2 border-bottom"><div class="col-sm-4 text-secondary">Customer Ref</div>
                <div class="col-sm-8 text-break"><?php echo $esc($customer['primary_ref'] ?? ''); ?></div></div>
            <div class="row g-2 py-2 border-bottom"><div class="col-sm-4 text-secondary">Email</div>
                <div class="col-sm-8 text-break"><?php echo $esc($customer['email'] ?? '') ?: '<span class="text-secondary">—</span>'; ?></div></div>
            <div class="row g-2 py-2 border-bottom"><div class="col-sm-4 text-secondary">Phone</div>
                <div class="col-sm-8 text-break"><?php echo $esc($customer['phone'] ?? '') ?: '<span class="text-secondary">—</span>'; ?></div></div>
            <div class="row g-2 py-2 border-bottom"><div class="col-sm-4 text-secondary">Company</div>
                <div class="col-sm-8 text-break"><?php echo $esc($customer['company'] ?? '') ?: '<span class="text-secondary">—</span>'; ?></div></div>
            <div class="row g-2 py-2 border-bottom"><div class="col-sm-4 text-secondary">Address</div>
                <div class="col-sm-8 text-break"><?php echo $addressParts !== [] ? $esc(implode(', ', $addressParts)) : '<span class="text-secondary">—</span>'; ?></div></div>
            <div class="row g-2 py-2 border-bottom"><div class="col-sm-4 text-secondary">Acquisition Click</div>
                <div class="col-sm-8 text-break"><?php echo !empty($customer['first_click_id']) ? '#' . (int) $customer['first_click_id'] : '<span class="text-secondary">—</span>'; ?></div></div>
            <?php foreach (($customer['custom_fields'] ?? []) as $key => $value) { ?>
                <div class="row g-2 py-2 border-bottom">
                    <div class="col-sm-4 text-secondary"><?php echo $esc($key); ?></div>
                    <div class="col-sm-8 text-break"><?php
                        if (is_bool($value)) {
                            echo $value ? 'Yes' : 'No';
                        } else {
                            echo $esc($value ?? '') ?: '<span class="text-secondary">—</span>';
                        }
                    ?></div>
                </div>
            <?php } ?>
        </div>
    <?php echo p202_ltv_card_close(); ?>
    <?php echo p202_ltv_card_open('Linked Identities'); ?>
        <div class="p202-table-wrap">
            <table class="table p202-table">
                <thead>
                    <tr><th>Type</th><th>Value</th><th>Linked</th><th></th></tr>
                </thead>
                <tbody>
                    <?php if (($customer['aliases'] ?? []) === []) { ?>
                        <tr><td colspan="4">
                            <?php echo p202_ltv_empty('bi-link-45deg', 'No aliases recorded'); ?>
                        </td></tr>
                    <?php } ?>
                    <?php foreach (($customer['aliases'] ?? []) as $alias) { ?>
                        <tr>
                            <td><?php echo p202_ltv_pill((string) ($alias['alias_type'] ?? ''), 'gray'); ?></td>
                            <td><?php echo $esc(mb_strimwidth((string) ($alias['alias_value'] ?? ''), 0, 60, '…')); ?></td>
                            <td><?php echo $when($alias['created_at'] ?? 0); ?></td>
                            <td class="num">
                                <button type="button" class="btn btn-sm btn-outline-danger"
                                    onclick="ltvAliasDelete(<?php echo (int) $customer['customer_id']; ?>, <?php echo (int) ($alias['alias_id'] ?? 0); ?>);"
                                    title="Unlink this identity">&times;</button>
                            </td>
                        </tr>
                    <?php } ?>
                </tbody>
            </table>
        </div>
        <form id="ltv-alias-form" onsubmit="return false;">
            <div class="p202-toolbar p202-panel__filter border-top py-3">
                <select class="form-select form-select-sm" id="ltv-alias-type">
                    <?php
                    // From the repo constant so new alias types appear here
                    // automatically; subid stays excluded — those are minted by
                    // the click pipeline, not typed by hand.
                    foreach (array_merge(
                        ['custom'],
                        array_diff(\Prosper202\Ltv\MysqlCustomerRepository::ALIAS_TYPES, ['subid', 'custom'])
                    ) as $aliasType) { ?>
                        <option value="<?php echo $esc($aliasType); ?>"><?php echo $esc($aliasType); ?></option>
                    <?php } ?>
                </select>
                <input type="text" class="form-control form-control-sm flex-grow-1" id="ltv-alias-value" maxlength="255" placeholder="Identity value (hash, id, ...)">
                <button type="button" class="btn btn-secondary btn-sm" onclick="ltvAliasAdd(<?php echo (int) $customer['customer_id']; ?>);"><i class="bi bi-plus-lg"></i> Link Identity</button>
            </div>
        </form>
    <?php echo p202_ltv_card_close(); ?>
</div>

<!-- Suggested next offer + engagement -->
<div class="d-grid gap-3 mb-3" style="grid-template-columns: repeat(auto-fit, minmax(min(100%, 380px), 1fr));">
    <?php echo p202_ltv_card_open('Suggested Next Offer'); ?>
        <div class="p202-panel__body">
        <?php if ($offerView['pools'] !== null) {
            require_once dirname(__DIR__) . '/setup/_includes/offer_decisions.php';
            p202_offer_decisions($offerView['pools']);
        } elseif ($nextOffer === null) { ?>
            <?php echo p202_ltv_empty('bi-lightbulb', 'Not enough data yet to suggest an offer',
                'No usable purchase history, tracked browsing, or recent account conversions.'); ?>
        <?php } else { ?>
            <p style="margin: 2px 0 0;">
                <span class="fw-bold" style="font-size: 14px;"><?php echo $esc($nextOffer['name']); ?></span>
                <span class="text-secondary" style="font-size: 12px;">campaign #<?php echo (int) $nextOffer['campaign_id']; ?></span><br>
                <?php $why = $nextOffer['why'] ?? null; ?>
                <?php if (is_array($why) && ($why['basis'] ?? '') === 'transition') { ?>
                    <span class="form-text">
                        Based on <?php echo (int) $why['direct_transitions']; ?> direct
                        and <?php echo (int) $why['eventual_transitions']; ?> eventual follow-on purchase(s)
                        from campaign(s) #<?php echo $esc(implode(', #', array_map(strval(...), (array) $why['based_on_campaigns']))); ?>
                        &middot; score <?php echo number_format((float) $why['score'], 3); ?><?php
                        if ((float) ($why['avg_order_value'] ?? 0) > 0) { ?>
                            &middot; avg order <?php echo $esc(p202_ltv_amount($why['avg_order_value'], $customer['currency'])); ?><?php
                        } ?>
                    </span>
                <?php } elseif (is_array($why) && ($why['basis'] ?? '') === 'engagement') { ?>
                    <span class="form-text">
                        They've been browsing this offer but haven't bought:
                        <?php echo (int) ($why['clicks'] ?? 0); ?> tracked visit(s), last seen
                        <?php echo $esc(date('M j, Y', (int) ($why['last_engaged_at'] ?? 0))); ?>.
                    </span>
                <?php } else { ?>
                    <span class="form-text">No purchase or browsing signal for this customer yet &mdash; showing the account's top-selling live campaign of the last <?php echo (int) (is_array($why) ? ($why['window_days'] ?? 180) : 180); ?> days they haven't bought.</span>
                <?php } ?>
                <?php if ($nextOfferShown !== null) { ?>
                    <br><span class="form-text">Shown to this customer <?php echo (int) $nextOfferShown['shown']; ?> time(s)
                    since <?php echo $esc(date('M j, Y', $nextOfferShown['first_at'])); ?>.</span>
                <?php } ?>
                <?php if (is_array($why) && !empty($why['suppressed_campaigns'])) { ?>
                    <br><span class="form-text">Paused after repeated exposure without purchase:
                    campaign #<?php echo $esc(implode(', #', array_map(strval(...), (array) $why['suppressed_campaigns']))); ?>.</span>
                <?php } ?>
            </p>
        <?php } ?>
        <?php if ($userObj->hasPermission('access_to_setup_section')) { ?>
            <a class="d-inline-block mt-2" href="<?= htmlspecialchars(get_absolute_url(), ENT_QUOTES, 'UTF-8') ?>tracking202/setup/offer_pools.php?customer=<?= $customerId ?>">Preview offer pools</a>
        <?php } ?>
        </div>
    <?php echo p202_ltv_card_close(); ?>
    <?php echo p202_ltv_card_open('Engagement', 'last 90 days'); ?>
        <div class="p202-table-wrap">
            <table class="table p202-table table-hover">
                <thead>
                    <tr><th>Campaign</th><th>Landing Page</th><th class="num">Views</th><th class="num">Conv.</th><th>Last Seen</th></tr>
                </thead>
                <tbody>
                    <?php if ($engagement === []) { ?>
                        <tr><td colspan="5">
                            <?php echo p202_ltv_empty('bi-cursor', 'No tracked browsing in this window'); ?>
                        </td></tr>
                    <?php } ?>
                    <?php foreach ($engagement as $row) { ?>
                        <tr>
                            <td><?php echo $esc($row['campaign_name'] ?? ('#' . ($row['campaign_id'] ?? ''))); ?></td>
                            <td><?php echo $esc($row['landing_page'] ?? '') ?: '<span class="text-secondary">—</span>'; ?></td>
                            <td class="num"><?php echo number_format((int) ($row['clicks'] ?? 0)); ?></td>
                            <td class="num"><?php echo number_format((int) ($row['conversions'] ?? 0)); ?></td>
                            <td><?php echo $when($row['last_seen'] ?? 0); ?></td>
                        </tr>
                    <?php } ?>
                </tbody>
            </table>
        </div>

        <?php if ($engagementEvents !== []) { ?>
            <div class="p202-panel__head" style="padding-top: 6px;"><span class="p202-panel__title">Instrumented Events</span>
                <span class="p202-panel__sub">last 90 days</span></div>
            <div class="p202-table-wrap">
                <table class="table p202-table table-hover">
                    <thead>
                        <tr><th>Event</th><th class="num">Value</th><th>Source</th><th>When</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($engagementEvents as $event) {
                            $eventName = (string) ($event['event_name'] ?? '');
                            $eventValue = $event['event_value'] ?? null;
                            // Friendly units for the auto-instrumented depth metrics.
                            $valueLabel = '—';
                            if ($eventValue !== null) {
                                $valueLabel = match ($eventName) {
                                    'time_on_page' => number_format((float) $eventValue) . 's',
                                    'scroll_depth', 'video_viewed' => number_format((float) $eventValue) . '%',
                                    default => rtrim(rtrim(number_format((float) $eventValue, 3), '0'), '.'),
                                };
                            }
                        ?>
                            <tr>
                                <td><?php echo $esc($eventName); ?></td>
                                <td class="num"><?php echo $esc($valueLabel); ?></td>
                                <td><?php echo $esc($event['source'] ?? ''); ?></td>
                                <td><?php echo $when($event['occurred_at'] ?? 0); ?></td>
                            </tr>
                        <?php } ?>
                    </tbody>
                </table>
            </div>
        <?php } ?>
    <?php echo p202_ltv_card_close(); ?>
</div>

<!-- Subscriptions -->
<?php if (($customer['subscriptions'] ?? []) !== []) { ?>
<?php echo p202_ltv_card_open('Subscriptions'); ?>
    <div class="p202-table-wrap">
        <table class="table p202-table table-hover">
            <thead>
                <tr>
                    <th>Plan</th>
                    <th>Status</th>
                    <th class="num">Amount</th>
                    <th class="num">MRR</th>
                    <th>Started</th>
                    <th>Paid Through</th>
                    <th>Canceled</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($customer['subscriptions'] as $sub) { ?>
                    <tr>
                        <td title="<?php echo $esc($sub['external_sub_id'] ?? ''); ?>">
                            <?php echo $esc(($sub['plan_name'] ?? '') !== '' && $sub['plan_name'] !== null ? $sub['plan_name'] : ($sub['external_sub_id'] ?? '')); ?>
                        </td>
                        <td><?php echo p202_ltv_status_pill((string) ($sub['status'] ?? '')); ?></td>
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
<?php echo p202_ltv_card_close(); ?>
<?php } ?>

<!-- Purchase history -->
<?php echo p202_ltv_card_open('Purchase History',
    'most recent ' . count($customer['recent_events'] ?? []) . ' events'); ?>
    <div class="p202-table-wrap">
        <table class="table p202-table table-hover">
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Type</th>
                    <th>Source</th>
                    <th class="num">Amount</th>
                    <th>Products</th>
                    <th>Transaction</th>
                </tr>
            </thead>
            <tbody>
                <?php if (($customer['recent_events'] ?? []) === []) { ?>
                    <tr><td colspan="6">
                        <?php echo p202_ltv_empty('bi-bag', 'No revenue recorded yet'); ?>
                    </td></tr>
                <?php } ?>
                <?php foreach (($customer['recent_events'] ?? []) as $event) {
                    $amount = (float) ($event['amount'] ?? 0);
                    $eventType = (string) ($event['event_type'] ?? '');
                ?>
                    <tr>
                        <td><?php echo $when($event['occurred_at'] ?? 0); ?></td>
                        <td><?php echo p202_ltv_pill($eventType, match ($eventType) {
                            'refund', 'chargeback' => 'red',
                            'adjustment' => 'amber',
                            'renewal' => 'blue',
                            default => 'green', // purchase, one_time
                        }); ?></td>
                        <td><?php echo $esc($event['source'] ?? ''); ?>
                            <?php if (!empty($event['conv_id'])) { ?><span class="text-secondary" style="font-size: 12px;">(conv #<?php echo (int) $event['conv_id']; ?>)</span><?php } ?>
                        </td>
                        <td class="num <?php echo $amount < 0 ? 'text-danger-emphasis' : ''; ?>">
                            <?php echo ($amount < 0 ? '-' : '') . $esc(p202_ltv_amount(abs($amount), $event['currency'])); ?>
                        </td>
                        <td>
                            <?php if (($event['items'] ?? []) === []) { ?>
                                <?php // No SKU line items — a subscription-sourced event shows its plan. ?>
                                <?php echo ($event['plan_name'] ?? null) !== null && $event['plan_name'] !== ''
                                    ? $esc($event['plan_name'])
                                    : '<span class="text-secondary">—</span>'; ?>
                            <?php } else { ?>
                                <?php foreach ($event['items'] as $item) { ?>
                                    <div>
                                        <?php echo $esc(($item['product_name'] ?? '') !== '' && $item['product_name'] !== null
                                            ? $item['product_name']
                                            : ($item['sku'] ?? 'product #' . ($item['product_id'] ?? '?'))); ?>
                                        <span class="text-secondary">&times;<?php echo number_format((float) ($item['quantity'] ?? 1), (fmod((float) ($item['quantity'] ?? 1), 1.0) === 0.0) ? 0 : 2); ?></span>
                                        &mdash; <?php echo $esc(p202_ltv_amount($item['amount'] ?? 0, $event['currency'])); ?>
                                    </div>
                                <?php } ?>
                            <?php } ?>
                        </td>
                        <td><?php echo $esc(mb_strimwidth((string) ($event['transaction_id'] ?? ''), 0, 30, '…')) ?: '<span class="text-secondary">—</span>'; ?></td>
                    </tr>
                <?php } ?>
            </tbody>
        </table>
    </div>
<?php echo p202_ltv_card_close(); ?>

<script type="text/javascript">
    function ltvCustomerEdit(customerId) {
        ltvNav('customer', { customer_id: customerId, mode: 'edit' });
    }
    // Merge picker (ltv_merge_modal.php): type-ahead search instead of a
    // raw-id prompt, with a confirm step and a keep-direction swap.
    var ltvMergeSelf = <?php echo json_encode($customer !== null ? [
        'id' => (int) $customer['customer_id'],
        'label' => trim(((string) ($customer['first_name'] ?? '')) . ' ' . ((string) ($customer['last_name'] ?? ''))) !== ''
            ? trim(((string) ($customer['first_name'] ?? '')) . ' ' . ((string) ($customer['last_name'] ?? '')))
            : (string) ($customer['primary_ref'] ?? ('#' . (int) $customer['customer_id'])),
        'sub' => trim(implode(' · ', array_filter([
            (string) ($customer['email'] ?? ''),
            (string) ($customer['company'] ?? ''),
            '#' . (int) $customer['customer_id'],
        ]))),
        'meta' => p202_ltv_amount($customer['total_revenue'] ?? 0, $customer['currency'])
            . ' · ' . (int) ($customer['order_count'] ?? 0) . ' order' . (((int) ($customer['order_count'] ?? 0)) === 1 ? '' : 's'),
    ] : null, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;
    function ltvCustomerMerge(customerId) {
        if (!ltvMergeSelf) { return; }
        ltvMergeOpen({
            entity: 'customer',
            noun: 'customer',
            placeholder: 'Search by name, email, ref or company…',
            moves: 'aliases, revenue history, conversions, subscriptions and engagement',
            target: ltvMergeSelf,
            confirm: function(keptId, goneId) {
                loadContentPost('<?php echo $selfUrl; ?>', {
                    customer_id: keptId,
                    action: 'merge',
                    source_customer_id: goneId,
                    token: <?php echo json_encode((string) ($_SESSION['token'] ?? '')); ?>
                });
                // When the direction was swapped, this page's URL points at
                // the record that just merged away — move it to the survivor.
                if (String(keptId) !== String(ltvMergeSelf.id) && window.history && window.history.replaceState) {
                    window.history.replaceState(
                        { ltvView: 'customer', ltvParams: { customer_id: keptId } }, '',
                        ltvUrl('customer', { customer_id: keptId })
                    );
                }
            }
        });
    }
    function ltvCustomerErase(customerId) {
        if (!window.confirm('Erase this customer\'s personal data?\n\nName, contact info, custom fields, aliases and personalization tokens will be deleted. Revenue totals are kept for reporting. This cannot be undone.')) { return; }
        loadContentPost('<?php echo $selfUrl; ?>', {
            customer_id: customerId,
            action: 'erase',
            token: <?php echo json_encode((string) ($_SESSION['token'] ?? '')); ?>
        });
    }
    function ltvAliasAdd(customerId) {
        loadContentPost('<?php echo $selfUrl; ?>', {
            customer_id: customerId,
            action: 'add_alias',
            alias_type: $('#ltv-alias-type').val(),
            alias_value: $('#ltv-alias-value').val(),
            token: <?php echo json_encode((string) ($_SESSION['token'] ?? '')); ?>
        });
    }
    function ltvAliasDelete(customerId, aliasId) {
        if (!window.confirm('Unlink this identity? Future events using it will create or match a different customer.')) { return; }
        loadContentPost('<?php echo $selfUrl; ?>', {
            customer_id: customerId,
            action: 'delete_alias',
            alias_id: aliasId,
            token: <?php echo json_encode((string) ($_SESSION['token'] ?? '')); ?>
        });
    }
</script>

<?php require __DIR__ . '/ltv_merge_modal.php'; ?>
