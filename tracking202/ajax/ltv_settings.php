<?php

declare(strict_types=1);
include_once(substr(__DIR__, 0, -17) . '/202-config/connect.php');

AUTH::require_user();
AUTH::require_permissions('access_to_campaign_data'); // LTV shows customers' revenue
AUTH::require_permissions('access_to_api_integrations'); // webhooks and integrations, as Account › API Integrations

// Draw the window ltv.php drew, not whatever the stored one says by now: a
// second tab may have stored another (ReportView). ltv.js sends the view
// with every request under tracking202/ajax/.
require_once(substr(__DIR__, 0, -17) . '/202-config/functions-report-prefs.php');
$reportView = p202_report_view_begin();
AUTH::set_timezone($_SESSION['user_timezone']);

/**
 * LTV settings partial: everything that configures the LTV feature set lives
 * here — the two account prefs (c-param identity fallback, personalization
 * field allowlist), custom field definitions, outbound webhooks, and
 * integration records. Every write is CSRF-gated and re-renders this page.
 */

$userId = (int) $_SESSION['user_id'];
$action = $_POST['action'] ?? '';
if (!is_string($action)) {
    $action = '?'; // a list names no action: the switch below says "Unknown action."
}

require_once __DIR__ . '/ltv_ui.php';
$esc = p202_ltv_esc(...);
$when = p202_ltv_when(...);

$selfUrl = get_absolute_url() . 'tracking202/ajax/ltv_settings.php';

$notice = null;
$error = null;
$newWebhookSecret = null;

/**
 * Validate the personalization-allowlist pref against the SAME grammar the
 * redeem path uses (MysqlPersonalizationRepository::isAllowedEntry — one
 * shared source of truth), but REJECT unknown entries instead of silently
 * dropping them — a typo the user never sees would otherwise just make
 * personalization mysteriously not work.
 *
 * @return string normalized comma-separated list
 */
function ltv_settings_validate_p13n_fields(string $raw): string
{
    // The rule lives with the other preference rules, so the API's
    // PUT /users/{id}/preferences holds the value to the same one.
    try {
        return \Prosper202\User\PreferenceRules::personalizationFields($raw);
    } catch (\InvalidArgumentException $e) {
        throw new \RuntimeException($e->getMessage(), 0, $e);
    }
}

/**
 * A field as the form posts it: one string, '' when absent. A list
 * (`name[]=…`) is refused, where `(string)` read it as "Array".
 */
function ltv_settings_posted(string $field): string
{
    $value = $_POST[$field] ?? '';
    if (!is_string($value)) {
        throw new \RuntimeException('The form sent "' . $field . '" as a list; it takes one value.');
    }

    return $value;
}

/**
 * The id a row's button posts, read exactly (PostedId), or the page's
 * sentence: `(int)` made `12abc` row 12, one of the account's own and not
 * the one named.
 */
function ltv_settings_posted_id(string $field, string $refusal): int
{
    return \Prosper202\Http\PostedId::read($_POST[$field] ?? null) ?? throw new \RuntimeException($refusal);
}

try {
    $conn = new \Prosper202\Database\Connection($db);
    $fieldsRepo = new \Prosper202\Ltv\MysqlCustomerFieldRepository($conn);
    $webhooksRepo = new \Prosper202\Ltv\MysqlWebhookRepository($conn);
    $integrationsRepo = new \Prosper202\Ltv\MysqlIntegrationRepository($conn);

    if ($action !== '') {
        if (!AUTH::check_csrf_token()) {
            $error = 'Your session token was invalid — please try again.';
        } else {
            try {
                switch ($action) {
                    case 'save_prefs':
                        $cparamPosted = ltv_settings_posted('cparam');
                        if (preg_match('/^[0-4]$/D', $cparamPosted) !== 1) {
                            throw new \RuntimeException('Customer c-param must be Off or c1–c4.');
                        }
                        $cparam = (int) $cparamPosted;
                        $p13nFields = ltv_settings_validate_p13n_fields(ltv_settings_posted('p13n_fields'));

                        // Engagement-score weights: five inputs -> canonical
                        // pref string, validated by the same parser the read
                        // path uses. All-defaults stores '' (follow future
                        // default changes automatically).
                        $weightInput = [];
                        foreach (array_keys(\Prosper202\Ltv\MysqlEngagementRepository::DEFAULT_SCORE_WEIGHTS) as $component) {
                            $value = trim(ltv_settings_posted('weight_' . $component));
                            if (preg_match('/^\d{1,3}$/', $value) !== 1) {
                                throw new \RuntimeException('Score weight "' . $component . '" must be an integer 0-100.');
                            }
                            $weightInput[$component] = (int) $value;
                        }
                        $weightsPref = '';
                        if ($weightInput !== \Prosper202\Ltv\MysqlEngagementRepository::DEFAULT_SCORE_WEIGHTS) {
                            $pairs = [];
                            foreach ($weightInput as $component => $value) {
                                $pairs[] = $component . ':' . $value;
                            }
                            $weightsPref = implode(',', $pairs);
                            \Prosper202\Ltv\MysqlEngagementRepository::parseScoreWeights($weightsPref);
                        }

                        // Recommendation fatigue: '' = defaults, '0' = off,
                        // otherwise "shown,days" — validated by the same
                        // parser the serving path uses.
                        $fatiguePref = trim(ltv_settings_posted('rec_fatigue'));
                        if ($fatiguePref !== '' && preg_match('/^\d{1,3}(,\d{1,4})?$/', $fatiguePref) !== 1) {
                            throw new \RuntimeException('Offer fatigue must be empty (defaults), 0 (off), or "times,days" — e.g. 3,21.');
                        }

                        $stmt = $conn->prepareWrite(
                            'UPDATE 202_users_pref
                             SET user_ltv_customer_cparam = ?, user_ltv_personalization_fields = ?, user_ltv_score_weights = ?,
                                 user_ltv_rec_fatigue = ?
                             WHERE user_id = ?'
                        );
                        $conn->bind($stmt, 'isssi', [$cparam, $p13nFields, $weightsPref, $fatiguePref, $userId]);
                        $conn->executeUpdate($stmt);
                        $notice = 'Settings saved.';
                        break;

                    case 'add_field':
                        // The box posts 1 when ticked and nothing when not.
                        $required = match ($_POST['field_required'] ?? null) {
                            null => false,
                            '1' => true,
                            default => throw new \RuntimeException(
                                'Required is ticked or left clear; the form sent something else.'
                            ),
                        };
                        $payload = [
                            'field_key' => ltv_settings_posted('field_key'),
                            'label' => ltv_settings_posted('field_label'),
                            'field_type' => ltv_settings_posted('field_type'),
                            'is_required' => $required,
                        ];
                        if ($payload['field_type'] === 'select') {
                            $options = array_values(array_filter(array_map(
                                trim(...),
                                explode(',', ltv_settings_posted('field_options'))
                            ), static fn (string $o): bool => $o !== ''));
                            $payload['options'] = $options;
                        }
                        $fieldsRepo->create($userId, $payload);
                        $notice = 'Custom field created.';
                        break;

                    case 'delete_field':
                        $fieldsRepo->delete(
                            $userId,
                            ltv_settings_posted_id('field_id', 'Pick the field to delete from the list.')
                        );
                        $notice = 'Custom field and all its stored values deleted.';
                        break;

                    case 'add_webhook':
                        // No box ticked posts nothing, which create() would
                        // read as every event; a string is not the list.
                        $events = $_POST['webhook_events'] ?? [];
                        if (!is_array($events) || $events === []) {
                            throw new \RuntimeException('Tick the events this webhook is sent.');
                        }
                        foreach ($events as $event) {
                            if (!is_string($event)) {
                                throw new \RuntimeException('The form sent an event as a list; each event is one name.');
                            }
                        }
                        $created = $webhooksRepo->create(
                            $userId,
                            trim(ltv_settings_posted('webhook_url')),
                            array_values($events)
                        );
                        $newWebhookSecret = $created['secret'];
                        $notice = 'Webhook #' . $created['webhookId'] . ' registered.';
                        break;

                    case 'delete_webhook':
                        $webhooksRepo->delete(
                            $userId,
                            ltv_settings_posted_id('webhook_id', 'Pick the webhook to delete from the list.')
                        );
                        $notice = 'Webhook deleted.';
                        break;

                    case 'revive_webhook':
                        $reviveId = ltv_settings_posted_id('webhook_id', 'Pick the webhook to revive from the list.');
                        try {
                            $revival = $webhooksRepo->revive($userId, $reviveId, true, time());
                        } catch (\Prosper202\Ltv\RecordNotFoundException) {
                            throw new \RuntimeException('That webhook is not one of this account\'s.');
                        } catch (\Prosper202\Ltv\LtvConflictException) {
                            // revive() waited for a dispatcher run still sending, and changed nothing.
                            throw new \RuntimeException('Webhook #' . $reviveId . ' was not revived: webhook'
                                . ' deliveries are being sent right now. Nothing was changed; Revive it again'
                                . ' in a minute.');
                        }
                        $notice = $revival['revived']
                            ? 'Webhook #' . $reviveId . ' is active again; ' . $revival['requeued']
                                . ' delivery(ies) it missed in the last 7 days will be sent on the next cron run.'
                            : 'Webhook #' . $reviveId . ' was already active.';
                        break;

                    case 'rotate_webhook':
                        $rotateId = ltv_settings_posted_id('webhook_id', 'Pick the webhook whose secret to rotate from the list.');
                        try {
                            $rotated = $webhooksRepo->rotateSecret(
                                $userId,
                                $rotateId,
                                \Prosper202\Ltv\MysqlWebhookRepository::ROTATION_OVERLAP_DEFAULT_SECONDS,
                                time()
                            );
                        } catch (\Prosper202\Ltv\RecordNotFoundException) {
                            throw new \RuntimeException('That webhook is not one of this account\'s.');
                        }
                        $newWebhookSecret = $rotated['secret'];
                        $notice = 'Webhook #' . $rotateId . ' has a new secret. For the next '
                            . intdiv(\Prosper202\Ltv\MysqlWebhookRepository::ROTATION_OVERLAP_DEFAULT_SECONDS, 3600)
                            . ' hours its deliveries are signed by the old secret too, so give the receiver the new one'
                            . ' before then.';
                        break;

                    case 'add_integration':
                        $integrationsRepo->create(
                            $userId,
                            ltv_settings_posted('integration_provider'),
                            ltv_settings_posted('integration_name')
                        );
                        $notice = 'Integration added.';
                        break;

                    case 'delete_integration':
                        $integrationsRepo->delete(
                            $userId,
                            ltv_settings_posted_id('integration_id', 'Pick the integration to delete from the list.')
                        );
                        $notice = 'Integration deleted.';
                        break;

                    default:
                        throw new \RuntimeException('Unknown action.');
                }
            } catch (\RuntimeException $actionError) {
                $error = $actionError->getMessage();
            }
        }
    }

    // ---- Current state (always re-read after any write) ----
    $stmt = $conn->prepareRead(
        'SELECT user_ltv_customer_cparam, user_ltv_personalization_fields, user_ltv_score_weights, user_ltv_rec_fatigue
         FROM 202_users_pref WHERE user_id = ? LIMIT 1'
    );
    $conn->bind($stmt, 'i', [$userId]);
    $prefs = $conn->fetchOne($stmt) ?? [];
    $cparamValue = (int) ($prefs['user_ltv_customer_cparam'] ?? 0);
    $p13nValue = (string) ($prefs['user_ltv_personalization_fields'] ?? '');
    $fatigueValue = (string) ($prefs['user_ltv_rec_fatigue'] ?? '');
    $fatigueDefaults = \Prosper202\Ltv\MysqlRecommendationRepository::DEFAULT_FATIGUE;
    try {
        $weightValues = \Prosper202\Ltv\MysqlEngagementRepository::parseScoreWeights(
            (string) ($prefs['user_ltv_score_weights'] ?? '')
        );
    } catch (\RuntimeException) {
        $weightValues = \Prosper202\Ltv\MysqlEngagementRepository::DEFAULT_SCORE_WEIGHTS;
    }

    $fieldDefinitions = $fieldsRepo->list($userId);
    $webhooks = $webhooksRepo->list($userId);
    // The optimizer's webhook is not rotated here (rotateSecret() refuses it).
    $optimizerWebhookId = $webhooks === [] ? null : $webhooksRepo->pairingWebhookOf($userId);
    $rotateHours = intdiv(\Prosper202\Ltv\MysqlWebhookRepository::ROTATION_OVERLAP_DEFAULT_SECONDS, 3600);
    $missedDeliveries = in_array('dead', array_column($webhooks, 'status'), true)
        ? $webhooksRepo->missedCounts($userId, time())
        : [];

    // Read-only delivery log for one endpoint (no CSRF needed — no write).
    $deliveryLogWebhookId = 0;
    if (($_POST['show_deliveries'] ?? '') !== '') {
        $deliveryLogWebhookId = \Prosper202\Http\PostedId::read($_POST['show_deliveries']) ?? 0;
        if ($deliveryLogWebhookId === 0) {
            $error ??= 'Pick the webhook whose log to show from the list.';
        }
    }
    $deliveryLog = $deliveryLogWebhookId > 0
        ? $webhooksRepo->recentDeliveries($userId, $deliveryLogWebhookId, 25)
        : [];

    $integrations = $integrationsRepo->list($userId);
} catch (\Throwable $e) {
    error_log('ltv_settings: ' . $e->getMessage());
    echo '<div class="alert alert-danger">LTV settings could not be loaded. '
        . 'Run the LTV migration (202-config/migrations/run_ltv_migration.php) if you have not yet.</div>';
    return;
}

$csrfToken = (string) ($_SESSION['token'] ?? '');
?>

<?php echo p202_ltv_ui_styles(); ?>
<?php echo p202_ltv_tabs('settings'); ?>

<?php if ($notice !== null && $error === null) { ?>
    <?php echo p202_ltv_flash('success', $esc($notice)); ?>
<?php } ?>
<?php if ($newWebhookSecret !== null) { ?>
    <?php echo p202_ltv_flash('warn',
        '<strong>Webhook signing secret (shown once — store it now):</strong> '
        . '<code>' . $esc($newWebhookSecret) . '</code><br>'
        . '<small>Deliveries are signed the Standard Webhooks way (<code>webhook-id</code>, <code>webhook-timestamp</code>,'
        . ' <code>webhook-signature</code>): give this secret to a Standard Webhooks library to verify them. Through'
        . ' 1.9.82 they also carry <code>X-P202-Signature: sha256=HMAC-SHA256(body, secret)</code>.</small>'); ?>
<?php } ?>
<?php if ($error !== null) { ?>
    <?php echo p202_ltv_flash('error', $esc($error)); ?>
<?php } ?>

<!-- ================= Tracking & personalization prefs ================= -->
<?php echo p202_ltv_card_open('Identity & Personalization'); ?>
    <form id="ltv-prefs-form" onsubmit="return false;">
        <input type="hidden" name="token" value="<?php echo $esc($csrfToken); ?>" />
        <input type="hidden" name="action" value="save_prefs" />
        <div class="p202-panel__body">
            <div class="row g-2 py-2 border-bottom">
                <div class="col-sm-4 text-secondary">Customer ID from c-param
                    <small class="d-block">When a conversion has no explicit customer id, resolve it from this tracking token. Run the backfill script after enabling.</small></div>
                <div class="col-sm-8 text-break">
                    <select class="form-select form-select-sm" name="cparam" style="width: auto;">
                        <option value="0" <?php if ($cparamValue === 0) { echo 'selected'; } ?>>Off</option>
                        <?php for ($i = 1; $i <= 4; $i++) { ?>
                            <option value="<?php echo $i; ?>" <?php if ($cparamValue === $i) { echo 'selected'; } ?>>c<?php echo $i; ?></option>
                        <?php } ?>
                    </select>
                </div>
            </div>
            <div class="row g-2 py-2 border-bottom">
                <div class="col-sm-4 text-secondary">Landing page personalization fields
                    <small class="d-block">Comma-separated. Empty = personalization off.
                    Allowed: <?php echo $esc(implode(', ', \Prosper202\Ltv\MysqlPersonalizationRepository::ALLOWED_CRM_FIELDS)); ?>,
                    <code>cf:&lt;field_key&gt;</code>, <code>rec:next_offer</code>.
                    Email, phone and address are never eligible. A <code>cust</code> or c-param value on the
                    page URL unlocks them only with <code>cust_sig</code>, signed with your identity linking key
                    (<code>p202 user identity-key get</code>).</small></div>
                <div class="col-sm-8 text-break"><input type="text" class="form-control form-control-sm" name="p13n_fields" maxlength="500"
                    value="<?php echo $esc($p13nValue); ?>" placeholder="e.g. first_name, rec:next_offer"></div>
            </div>
            <div class="row g-2 py-2 border-bottom">
                <div class="col-sm-4 text-secondary">Engagement score weights
                    <small class="d-block">Points each component contributes; must total exactly 100.
                    Volume saturates at 10 engagements/contact, time at a 5-minute average.</small></div>
                <div class="col-sm-8 text-break">
                    <?php foreach ($weightValues as $component => $value) { ?>
                        <label class="text-secondary small me-3 mb-2"><?php echo $esc(ucfirst((string) $component)); ?>
                            <input type="number" class="form-control form-control-sm d-inline-block" style="width: 64px;"
                                name="weight_<?php echo $esc($component); ?>" min="0" max="100"
                                value="<?php echo (int) $value; ?>">
                        </label>
                    <?php } ?>
                </div>
            </div>
            <div class="row g-2 py-2 border-bottom">
                <div class="col-sm-4 text-secondary">Offer fatigue
                    <small class="d-block">Stop suggesting an offer to a customer after it has been shown
                    <em>times</em> visits over at least <em>days</em> days without a purchase (a fresh click on
                    the offer resets it). Format <code>times,days</code>; empty =
                    <?php echo (int) $fatigueDefaults['shown']; ?>,<?php echo (int) $fatigueDefaults['days']; ?>;
                    <code>0</code> disables.</small></div>
                <div class="col-sm-8 text-break"><input type="text" class="form-control form-control-sm" style="width: 120px;" name="rec_fatigue"
                    maxlength="20" value="<?php echo $esc($fatigueValue); ?>"
                    placeholder="<?php echo (int) $fatigueDefaults['shown']; ?>,<?php echo (int) $fatigueDefaults['days']; ?>"></div>
            </div>
        </div>
        <div class="p202-panel__body">
            <button type="button" class="btn btn-sm btn-primary" onclick="ltvSettingsSubmit('ltv-prefs-form');">Save Settings</button>
        </div>
    </form>
<?php echo p202_ltv_card_close(); ?>

<!-- ================= Custom field definitions ================= -->
<?php echo p202_ltv_card_open('Custom Fields', 'typed fields available on every customer record'); ?>
    <div class="p202-table-wrap">
        <table class="table p202-table table-hover">
            <thead>
                <tr><th>Key</th><th>Label</th><th>Type</th><th>Required</th><th>Created</th><th></th></tr>
            </thead>
            <tbody>
                <?php if ($fieldDefinitions === []) { ?>
                    <tr><td colspan="6">
                        <?php echo p202_ltv_empty('bi-card-list', 'No custom fields defined yet',
                            'Typed fields (text, number, date, boolean, select) become editable on every customer record and filterable via the API.'); ?>
                    </td></tr>
                <?php } ?>
                <?php foreach ($fieldDefinitions as $field) { ?>
                    <tr>
                        <td><code><?php echo $esc($field['field_key']); ?></code></td>
                        <td><?php echo $esc($field['label'] ?? ''); ?></td>
                        <td><?php echo p202_ltv_pill((string) $field['field_type'], 'gray'); ?><?php
                            if ((string) $field['field_type'] === 'select') {
                                $options = is_string($field['options'] ?? null) ? json_decode((string) $field['options'], true) : null;
                                if (is_array($options) && $options !== []) {
                                    echo ' <span class="text-secondary" style="font-size: 12px;">(' . $esc(implode(', ', array_map(strval(...), $options))) . ')</span>';
                                }
                            }
                        ?></td>
                        <td><?php echo !empty($field['is_required']) ? 'Yes' : '<span class="text-secondary">No</span>'; ?></td>
                        <td><?php echo $when($field['created_at'] ?? 0); ?></td>
                        <td class="num">
                            <button type="button" class="btn btn-sm btn-outline-danger"
                                onclick="ltvSettingsDelete('delete_field', 'field_id', <?php echo (int) $field['field_id']; ?>, 'Delete this field AND every value stored on customers? This cannot be undone.');">Delete</button>
                        </td>
                    </tr>
                <?php } ?>
            </tbody>
        </table>
    </div>
    <form id="ltv-field-form" onsubmit="return false;">
        <div class="p202-toolbar p202-panel__filter border-top py-3">
            <input type="hidden" name="token" value="<?php echo $esc($csrfToken); ?>" />
            <input type="hidden" name="action" value="add_field" />
            <input type="text" class="form-control form-control-sm" name="field_key" maxlength="64" placeholder="field_key (a-z, 0-9, _)">
            <input type="text" class="form-control form-control-sm" name="field_label" maxlength="255" placeholder="Label">
            <select class="form-select form-select-sm" name="field_type" id="ltv-field-type">
                <?php foreach (\Prosper202\Ltv\MysqlCustomerFieldRepository::FIELD_TYPES as $type) { ?>
                    <option value="<?php echo $esc($type); ?>"><?php echo $esc($type); ?></option>
                <?php } ?>
            </select>
            <input type="text" class="form-control form-control-sm" name="field_options" maxlength="1000" placeholder="Options, comma-separated (select only)">
            <label class="text-secondary small mb-0"><input type="checkbox" name="field_required" value="1"> Required</label>
            <button type="button" class="btn btn-secondary btn-sm" onclick="ltvSettingsSubmit('ltv-field-form');"><i class="bi bi-plus-lg"></i> Add Field</button>
        </div>
    </form>
<?php echo p202_ltv_card_close(); ?>

<!-- ================= Outbound webhooks ================= -->
<?php echo p202_ltv_card_open('Outbound Webhooks', 'signed HMAC-SHA256 pushes for customer / revenue / subscription changes'); ?>
    <div class="p202-table-wrap">
        <table class="table p202-table table-hover">
            <thead>
                <tr><th>#</th><th>URL</th><th>Events</th><th>Status</th><th>Created</th><th></th></tr>
            </thead>
            <tbody>
                <?php if ($webhooks === []) { ?>
                    <tr><td colspan="6">
                        <?php echo p202_ltv_empty('bi-send', 'No webhooks registered',
                            'Register an HTTPS endpoint below to receive signed pushes when customers, revenue or subscriptions change.'); ?>
                    </td></tr>
                <?php } ?>
                <?php foreach ($webhooks as $webhook) {
                    $status = (string) ($webhook['status'] ?? '');
                    $hookId = (int) $webhook['webhook_id'];
                    $reviveConfirm = 'Revive webhook #' . $hookId . '? It is sent new events again, and '
                        . ($missedDeliveries[$hookId] ?? 0) . ' delivery(ies) from the last 7 days'
                        . ' that it did not get are sent again, oldest first.';
                    $rotateConfirm = 'Give webhook #' . $hookId . ' a new signing secret? The old one still signs'
                        . ' its deliveries for ' . $rotateHours . ' hours, then stops.';
                ?>
                    <tr>
                        <td class="text-secondary">#<?php echo (int) $webhook['webhook_id']; ?></td>
                        <td><?php echo $esc(mb_strimwidth((string) ($webhook['webhook_url'] ?? ''), 0, 70, '…')); ?></td>
                        <td><span class="text-secondary" style="font-size: 12px;"><?php echo $esc(str_replace(',', ', ', (string) ($webhook['subscribed_events'] ?? ''))); ?></span></td>
                        <td>
                            <?php if ($status === 'dead') { ?>
                                <span title="A delivery failed 6 times; events are held. Fix the endpoint, then Revive."><?php echo p202_ltv_status_pill('dead'); ?></span>
                            <?php } else { ?>
                                <?php echo p202_ltv_status_pill($status); ?>
                            <?php } ?>
                        </td>
                        <td><?php echo $when($webhook['created_at'] ?? 0); ?></td>
                        <td class="num" style="white-space: nowrap;">
                            <?php if ($status === 'dead') { ?>
                                <button type="button" class="btn btn-sm btn-primary" onclick="ltvSettingsAction(
                                    'revive_webhook', 'webhook_id', <?php echo $hookId; ?>,
                                    <?php echo $esc(json_encode($reviveConfirm)); ?>);">
                                    <i class="bi bi-arrow-clockwise"></i> Revive</button>
                            <?php } ?>
                            <button type="button" class="btn btn-secondary btn-sm"
                                onclick="ltvWebhookLog(<?php echo (int) $webhook['webhook_id']; ?>);"><i class="bi bi-list-ul"></i> Log</button>
                            <?php if ($optimizerWebhookId !== $hookId) { ?>
                                <button type="button" class="btn btn-secondary btn-sm" onclick="ltvSettingsAction(
                                    'rotate_webhook', 'webhook_id', <?php echo $hookId; ?>,
                                    <?php echo $esc(json_encode($rotateConfirm)); ?>);">
                                    <i class="bi bi-key"></i> Rotate secret</button>
                            <?php } ?>
                            <button type="button" class="btn btn-sm btn-outline-danger"
                                onclick="ltvSettingsDelete('delete_webhook', 'webhook_id', <?php echo (int) $webhook['webhook_id']; ?>, 'Delete this webhook and its delivery history?');">Delete</button>
                        </td>
                    </tr>
                <?php } ?>
            </tbody>
        </table>
    </div>
    <form id="ltv-webhook-form" onsubmit="return false;">
        <div class="p202-toolbar p202-panel__filter border-top pt-3">
            <input type="hidden" name="token" value="<?php echo $esc($csrfToken); ?>" />
            <input type="hidden" name="action" value="add_webhook" />
            <input type="text" class="form-control form-control-sm flex-grow-1" name="webhook_url" maxlength="500" placeholder="https://example.com/hooks/p202">
            <?php foreach (\Prosper202\Ltv\MysqlWebhookRepository::KNOWN_EVENTS as $eventName) { ?>
                <label class="text-secondary small mb-0 text-nowrap">
                    <input type="checkbox" name="webhook_events[]" value="<?php echo $esc($eventName); ?>" checked> <?php echo $esc($eventName); ?>
                </label>
            <?php } ?>
            <button type="button" class="btn btn-secondary btn-sm" onclick="ltvSettingsSubmit('ltv-webhook-form');"><i class="bi bi-plus-lg"></i> Register Webhook</button>
        </div>
        <div class="p202-panel__body form-text" style="padding-top: 4px;">HTTPS only; hosts resolving to private or reserved addresses are rejected. The signing secret is shown once after registration.</div>
    </form>

    <?php if ($deliveryLogWebhookId > 0) { ?>
        <div class="p202-panel__head border-top pt-3">
            <span class="p202-panel__title">Delivery Log</span>
            <span class="p202-panel__sub">webhook #<?php echo $deliveryLogWebhookId; ?>, most recent 25</span>
        </div>
        <div class="p202-table-wrap">
            <table class="table p202-table">
                <thead>
                    <tr><th>#</th><th>Event</th><th>Status</th><th>Last Response</th><th class="num">Attempts</th>
                        <th class="num">Last HTTP</th><th>Next Retry</th><th>Queued</th><th>Updated</th></tr>
                </thead>
                <tbody>
                    <?php if ($deliveryLog === []) { ?>
                        <tr><td colspan="9">
                            <?php echo p202_ltv_empty('bi-inbox', 'No deliveries recorded for this webhook yet'); ?>
                        </td></tr>
                    <?php } ?>
                    <?php foreach ($deliveryLog as $delivery) {
                        $deliveryStatus = (string) ($delivery['status'] ?? '');
                        $lastAnswer = $delivery['last_response_body'] ?? null;
                        $lastResponse = \Prosper202\Ltv\DeliveryReason::line($lastAnswer);
                        $lastResponseTitle = \Prosper202\Ltv\DeliveryReason::line($lastAnswer, 1000);
                        $lastResponseTitle = $lastResponseTitle !== $lastResponse
                            ? ' title="' . $esc($lastResponseTitle) . '"'
                            : '';
                        $lastResponse = $lastResponse !== ''
                            ? $esc($lastResponse)
                            : '<span class="text-secondary">—</span>';
                    ?>
                        <tr>
                            <td class="text-secondary">#<?php echo (int) $delivery['delivery_id']; ?></td>
                            <td><?php echo $esc($delivery['event_name'] ?? ''); ?></td>
                            <td><?php echo p202_ltv_status_pill($deliveryStatus); ?></td>
                            <td class="small"<?php echo $lastResponseTitle; ?>><?php echo $lastResponse; ?></td>
                            <td class="num"><?php echo (int) ($delivery['attempts'] ?? 0); ?></td>
                            <td class="num"><?php echo ($delivery['last_status_code'] ?? null) !== null ? (int) $delivery['last_status_code'] : '<span class="text-secondary">—</span>'; ?></td>
                            <td><?php echo $deliveryStatus === 'pending' ? date('M j, g:ia', (int) ($delivery['next_attempt_at'] ?? 0)) : '<span class="text-secondary">—</span>'; ?></td>
                            <td><?php echo $when($delivery['created_at'] ?? 0); ?></td>
                            <td><?php echo $when($delivery['updated_at'] ?? 0); ?></td>
                        </tr>
                    <?php } ?>
                </tbody>
            </table>
        </div>
    <?php } ?>
<?php echo p202_ltv_card_close(); ?>

<!-- ================= Integrations ================= -->
<?php echo p202_ltv_card_open('Integrations', 'label inbound pushes from ESPs, membership and billing platforms'); ?>
    <div class="p202-table-wrap">
        <table class="table p202-table table-hover">
            <thead>
                <tr><th>#</th><th>Provider</th><th>Name</th><th>Status</th><th>Created</th><th></th></tr>
            </thead>
            <tbody>
                <?php if ($integrations === []) { ?>
                    <tr><td colspan="6">
                        <?php echo p202_ltv_empty('bi-plug', 'No integrations configured',
                            'Inbound pushes use the API with an <code>ltv:write</code> key.'); ?>
                    </td></tr>
                <?php } ?>
                <?php foreach ($integrations as $integration) { ?>
                    <tr>
                        <td class="text-secondary">#<?php echo (int) $integration['integration_id']; ?></td>
                        <td><code><?php echo $esc($integration['provider']); ?></code></td>
                        <td><?php echo $esc($integration['name'] ?? ''); ?></td>
                        <td><?php echo p202_ltv_status_pill((string) ($integration['status'] ?? '')); ?>
                            <?php if (!empty($integration['config_invalid'])) { ?>
                                <span class="text-danger-emphasis" style="font-size: 12px;" title="The stored configuration is not valid JSON; re-save it via the API.">&#9888; config unreadable</span>
                            <?php } ?>
                        </td>
                        <td><?php echo $when($integration['created_at'] ?? 0); ?></td>
                        <td class="num">
                            <button type="button" class="btn btn-sm btn-outline-danger"
                                onclick="ltvSettingsDelete('delete_integration', 'integration_id', <?php echo (int) $integration['integration_id']; ?>, 'Delete this integration record?');">Delete</button>
                        </td>
                    </tr>
                <?php } ?>
            </tbody>
        </table>
    </div>
    <form id="ltv-integration-form" onsubmit="return false;">
        <div class="p202-toolbar p202-panel__filter border-top py-3">
            <input type="hidden" name="token" value="<?php echo $esc($csrfToken); ?>" />
            <input type="hidden" name="action" value="add_integration" />
            <input type="text" class="form-control form-control-sm" name="integration_provider" maxlength="50" placeholder="provider (e.g. shopify, aweber)">
            <input type="text" class="form-control form-control-sm" name="integration_name" maxlength="255" placeholder="Display name">
            <button type="button" class="btn btn-secondary btn-sm" onclick="ltvSettingsSubmit('ltv-integration-form');"><i class="bi bi-plus-lg"></i> Add Integration</button>
        </div>
    </form>
<?php echo p202_ltv_card_close(); ?>

<script type="text/javascript">
    function ltvSettingsSubmit(formId) {
        loadContentPost('<?php echo $selfUrl; ?>', $('#' + formId).serialize());
    }
    function ltvWebhookLog(webhookId) {
        ltvNav('settings', { show_deliveries: webhookId });
    }
    function ltvSettingsDelete(action, idField, id, message) {
        ltvSettingsAction(action, idField, id, message);
    }
    function ltvSettingsAction(action, idField, id, message) {
        if (!window.confirm(message)) { return; }
        var payload = {
            action: action,
            token: <?php echo json_encode($csrfToken); ?>
        };
        payload[idField] = id;
        loadContentPost('<?php echo $selfUrl; ?>', payload);
    }
</script>
