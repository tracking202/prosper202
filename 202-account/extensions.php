<?php

declare(strict_types=1);

/**
 * My Account › Extensions: add, look at and run the account's extensions
 * (Prosper202\Extension). Every read and write goes through
 * ExtensionsController, the API's own handler, behind the routes' own
 * checks, so this page, the API and the CLI refuse alike.
 */

use Api\V3\Auth as ApiAuth;
use Api\V3\AuthException;
use Api\V3\Controllers\ExtensionsController;
use Api\V3\Exception\ValidationException;
use Api\V3\HttpException;
use Prosper202\Extension\Manifest;

$rootPath = dirname(__DIR__);
include_once $rootPath . '/202-config/connect.php';
require_once $rootPath . '/202-config/functions-account-ui.php';
require_once $rootPath . '/202-config/functions-extensions-ui.php';

AUTH::require_user();
AUTH::require_permissions('access_to_api_integrations');
AUTH::set_timezone($_SESSION['user_timezone']);

$userId = (int) $_SESSION['user_id'];
try {
    $auth = ApiAuth::forSignedInUser($userId, $db);
    $auth->requireAdmin();
    $auth->requirePermission($db, 'access_to_api_integrations');
} catch (AuthException $denied) {
    if ($denied->getCode() >= 500) {
        throw $denied;
    }
    header('Location: ' . get_absolute_url() . '202-account/account.php');
    exit;
}
$api = new ExtensionsController($db, $userId, $auth, 'page');
$page = '202-account/extensions.php';
$self = get_absolute_url() . $page;
$e = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$post = static fn (string $key): string => is_string($_POST[$key] ?? null) ? $_POST[$key] : '';
$when = static fn (?int $ts): string => $ts === null ? 'not yet' : date('j M Y, g:i a', $ts);

// What the settings form shows: every value, and which secrets are saved.
$shown = static fn (array $view): array => [
    'version' => $view['version'], 'settings' => (array) $view['settings'], 'secrets' => (array) $view['secrets'],
];

$flashes = [];
$review = null;       // a manifest read and checked, waiting for the decision
$credentials = null;  // shown once
$open = is_string($_GET['extension'] ?? null) ? $_GET['extension'] : '';

// The manifest is carried as base64: a text field's line ends are rewritten
// by the browser, and the signature is over the file's exact bytes.
$package = static function () use ($post): array {
    $manifest = base64_decode($post('manifest_b64'), true);

    return array_filter([
        'manifest' => $manifest === false ? '' : $manifest,
        'signature' => trim($post('signature')),
        'public_key' => trim($post('public_key')),
    ], static fn (string $v): bool => $v !== '');
};
$installed = static function (string $id) use ($api): ?array {
    foreach ($api->list()['data'] as $one) {
        if ($one['id'] === $id) {
            return $one;
        }
    }

    return null;
};

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = $post('action');
    $id = $post('extension');
    if (!AUTH::check_csrf_token()) {
        $flashes[] = ['kind' => 'bad', 'text' => P202_ACCOUNT_TOKEN_REFUSED];
        $action = '';
    }
    try {
        switch ($action) {
            case '':
                break;
            case 'review':
                $file = $_FILES['manifest'] ?? null;
                if (!is_array($file) || ($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $file['tmp_name'])) {
                    throw new ValidationException('Nothing was read', ['manifest' => 'choose the manifest file (.json) the publisher gave you']);
                }
                $text = (int) $file['size'] > Manifest::MAX_BYTES ? false : file_get_contents((string) $file['tmp_name']);
                if ($text === false) {
                    throw new ValidationException('Nothing was read', ['manifest' => 'the file could not be read, or is larger than '
                        . Manifest::MAX_BYTES . ' bytes']);
                }
                $sent = array_filter(
                    ['manifest' => $text, 'signature' => trim($post('signature')), 'public_key' => trim($post('public_key'))],
                    static fn (string $v): bool => $v !== ''
                );
                $review = ['sent' => $sent] + $api->validate($sent)['data'];
                $review['installed'] = $installed($review['manifest']['id']);
                break;
            case 'install':
                $body = $package();
                $grant = is_array($_POST['grant'] ?? null) ? array_values(array_filter($_POST['grant'], is_string(...))) : [];
                $body += ['grant' => $grant];
                if ($post('acknowledge_unsigned') === '1') {
                    $body['acknowledge_unsigned'] = true;
                }
                if ($post('trust_publisher_key') !== '') {
                    $body['trust_publisher_key'] = $post('trust_publisher_key');
                }
                if ($id === '') {
                    $id = $api->install($body)['data']['id'];
                    p202_account_flash('ok', 'The extension is installed. It does nothing until you turn it on.');
                } else {
                    $view = $api->upgrade($id, $body)['data'];
                    p202_account_flash('ok', 'The extension is now version ' . $view['version'] . '.');
                }
                p202_account_redirect($page . '?extension=' . rawurlencode($id));
                // no break: the redirect ends the request
            case 'activate':
            case 'rotate':
                $done = $action === 'activate' ? $api->activate($id, []) : $api->rotateCredentials($id, []);
                $credentials = $done['data']['credentials'];
                $open = $id;
                header('Cache-Control: no-store');
                break;
            case 'deactivate':
                $api->deactivate($id, []);
                p202_account_flash('ok', 'The extension is off. Its API key and signing secret no longer work.');
                p202_account_redirect($page . '?extension=' . rawurlencode($id));
            case 'go_back':
                $view = $api->returnToPrevious($id, [])['data'];
                p202_account_flash('ok', 'The extension is back on version ' . $view['version'] . '.');
                p202_account_redirect($page . '?extension=' . rawurlencode($id));
            case 'health':
                $health = $api->healthCheck($id, [])['data'];
                p202_account_flash($health['status'] === 'ok' ? 'ok' : 'warn', 'Health: ' . $health['message'] . '.');
                p202_account_redirect($page . '?extension=' . rawurlencode($id));
            case 'uninstall':
                $done = $api->uninstall($id, $post('force') === '1' ? ['force' => true] : [])['data'];
                p202_account_flash('ok', 'The extension is removed. Its own records: ' . $done['service_records']['note'] . '.');
                p202_account_redirect($page);
            case 'settings':
                $view = $api->get($id)['data'];
                p202_account_require_shown($db, $userId, 'extension_settings', static fn (): array => $shown($api->get($id)['data']),
                    $page . '?extension=' . rawurlencode($id));
                $changes = [];
                foreach ($view['manifest']['settings'] ?? [] as $setting) {
                    $name = $setting['name'];
                    $value = $post('setting_' . $name);
                    if ($setting['kind'] === 'secret') {
                        if ($post('clear_' . $name) === '1') {
                            $changes[$name] = null;
                        } elseif ($value !== '') {
                            $changes[$name] = $value;
                        }
                        continue;
                    }
                    // Not a whole number: left as typed, so it is refused by name.
                    $typed = match ($setting['kind']) {
                        'integer' => preg_match('/^-?[0-9]{1,18}$/D', trim($value)) === 1 ? (int) trim($value) : $value,
                        'boolean' => ['1' => true, '0' => false][$value] ?? $value,
                        default => $value,
                    };
                    $changes[$name] = $value === '' ? null : $typed;
                }
                if ($changes !== []) {
                    $api->configure($id, ['settings' => $changes]);
                }
                p202_account_flash('ok', 'The settings are saved.');
                p202_account_redirect($page . '?extension=' . rawurlencode($id));
            default:
                $flashes[] = ['kind' => 'bad', 'text' => 'Nothing was changed: the form asked for something this page does not do.'];
        }
    } catch (ValidationException $invalid) {
        $parts = [];
        foreach ($invalid->getFieldErrors() as $field => $problem) {
            $parts[] = $field . ' ' . $problem;
        }
        $flashes[] = ['kind' => 'bad', 'text' => $invalid->getMessage() . ($parts === [] ? '.' : ': ' . implode('; ', $parts) . '.')];
        $open = $id !== '' ? $id : $open;
    } catch (HttpException $refused) {
        $flashes[] = ['kind' => 'bad', 'text' => rtrim($refused->getMessage(), '.') . '.'];
        $open = $id !== '' ? $id : $open;
    }
}

$list = $review === null ? $api->list()['data'] : [];
$detail = null;
foreach ($list as $one) {
    if ($one['id'] === $open) {
        $detail = $api->get($open)['data'];
    }
}
$pill = static fn (array $one): string => [
    'active' => '<span class="p202-pill p202-pill--good">on</span>',
    'quarantined' => '<span class="p202-pill p202-pill--bad">stopped: does not work with this version</span>',
][$one['status']] ?? '<span class="p202-pill">off</span>';
$signedPill = static fn (bool $signed): string => $signed
    ? '<span class="p202-pill p202-pill--good">signed</span>'
    : '<span class="p202-pill p202-pill--warn">unsigned</span>';
$slotNames = [
    'navigation.extensions' => 'an entry in the My Account menu',
    'dashboard.widgets' => 'a panel on Home',
    'campaign.sidebar' => 'a panel beside each campaign in Setup',
    'reporting.tabs' => 'a report under Analyze',
    'customer.settings' => 'a settings page here',
];

template_top('Extensions'); ?>

<div class="p202-page-header">
    <div class="p202-page-header__icon"><i class="bi bi-puzzle"></i></div>
    <div class="p202-page-header__text">
        <h1 class="p202-page-header__title">Extensions</h1>
        <p class="p202-page-header__desc">Services from other publishers that read or change this account with permissions you give them. They run on the publisher's own servers; none of their code runs in Prosper202.</p>
    </div>
    <?php if ($review !== null || $detail !== null) { ?>
    <div class="p202-page-header__actions"><a class="btn btn-secondary" href="<?php echo $e($self); ?>">All extensions</a></div>
    <?php } ?>
</div>

<?php echo p202_account_render_flashes($flashes); ?>

<?php if ($credentials !== null) { ?>
<section class="p202-panel mb-4" id="credentials">
    <div class="p202-panel__head"><h2 class="p202-panel__title">Give these to the extension's service now</h2></div>
    <div class="p202-panel__body">
        <p>They are shown this once. Prosper202 keeps only a hash of the API key.</p>
        <?php foreach (['api_key' => 'API key', 'signing_secret' => 'Signing secret'] as $name => $label) { ?>
        <div class="mb-3">
            <span class="form-label d-block"><?php echo $label; ?></span>
            <div class="p202-code"><code class="p202-code__value"><?php echo $e($credentials[$name]); ?></code>
                <button type="button" class="btn btn-secondary btn-sm" data-p202-copy="<?php echo $e($credentials[$name]); ?>">Copy</button></div>
        </div>
        <?php } ?>
    </div>
</section>
<?php } ?>

<?php if ($review !== null) {
    $m = $review['manifest'];
    $upgrade = $review['installed'] !== null;
    $held = $upgrade ? $review['installed']['granted'] : $m['permissions'];
    $hold = $review['permissions_you_cannot_grant']; ?>
<section class="p202-panel" id="review">
    <div class="p202-panel__head">
        <h2 class="p202-panel__title"><?php echo $e($m['name'] . ' ' . $m['version']); ?></h2>
        <span class="p202-panel__sub">by <?php echo $e($m['publisher']); ?> · <?php echo $e($m['id']); ?></span>
        <div class="p202-panel__aside"><?php echo $signedPill($review['signed']); ?></div>
    </div>
    <div class="p202-panel__body">
        <?php if ($m['description'] !== '') { ?><p><?php echo $e($m['description']); ?></p><?php } ?>
        <?php if (!$review['compatible']) { ?>
        <?php echo p202_flash('bad', 'It cannot be installed here: ' . implode('; ', $review['problems']) . '.'); ?>
        <?php } else { ?>
        <form method="post" action="<?php echo $e($self); ?>">
            <?php echo p202_account_token_field(); ?>
            <input type="hidden" name="action" value="install">
            <input type="hidden" name="extension" value="<?php echo $e($upgrade ? $m['id'] : ''); ?>">
            <input type="hidden" name="manifest_b64" value="<?php echo $e(base64_encode($review['sent']['manifest'])); ?>">
            <input type="hidden" name="signature" value="<?php echo $e($review['sent']['signature'] ?? ''); ?>">
            <input type="hidden" name="public_key" value="<?php echo $e($review['sent']['public_key'] ?? ''); ?>">
            <div class="mb-3">
                <span class="form-label d-block" id="grant-label">What it may do with this account</span>
                <div role="group" aria-labelledby="grant-label">
                <?php if ($m['permissions'] === []) { ?><div class="form-text">It asks for no permission.</div><?php } ?>
                <?php foreach ($m['permissions'] as $i => $scope) {
                    $cannot = in_array($scope, $hold, true);
                    $new = $upgrade && !in_array($scope, $review['installed']['manifest']['permissions'] ?? [], true); ?>
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="grant[]" id="grant-<?php echo $i; ?>" value="<?php echo $e($scope); ?>"<?php echo $cannot ? ' disabled' : (in_array($scope, $held, true) ? ' checked' : ''); ?>>
                        <label class="form-check-label" for="grant-<?php echo $i; ?>"><?php echo $e($scope); ?><?php echo $new ? ' <span class="p202-pill p202-pill--accent">new in this version</span>' : ''; ?><?php echo $cannot ? ' (you do not hold this yourself)' : ''; ?></label>
                    </div>
                <?php } ?>
                </div>
                <div class="form-text">Read lets it see, write lets it change, stage lets it propose changes you approve. You can clear any of them; it is sent no event whose records it may not read.</div>
            </div>
            <ul>
                <li>Its service: <?php echo $e($m['service']); ?></li>
                <li>It is sent: <?php echo $m['events'] === [] ? 'no events' : $e(implode(', ', $m['events'])); ?></li>
                <?php if (in_array('conversions:read', $m['permissions'], true)) { ?><li>The sales it may read include those of visitors who refused tracking, marked so. It must not pass these on to anyone. Prosper202 cannot check that, so install it only if you trust <?php echo $e($m['publisher']); ?> to keep to it.</li><?php } ?>
                <?php foreach ($m['slots'] as $ui) { ?><li>It adds <?php echo $e($slotNames[$ui['slot']] ?? $ui['slot']); ?>: “<?php echo $e($ui['title']); ?>”</li><?php } ?>
                <li>It keeps: <?php echo $e($m['data']['description']); ?>. When you uninstall it, its publisher says it will <?php echo $e($m['data']['on_uninstall']); ?> this.</li>
            </ul>
            <?php if ($review['signed'] && !($upgrade && $review['installed']['signed'])) { ?>
            <div class="form-check mb-3">
                <input class="form-check-input" type="checkbox" required name="trust_publisher_key" id="trust" value="<?php echo $e($review['publisher_key_fingerprint']); ?>">
                <label class="form-check-label" for="trust">I compared this key with the one <?php echo $e($m['publisher']); ?> gives as theirs</label>
                <div class="form-text"><code><?php echo $e($review['publisher_key_fingerprint']); ?></code>. Later versions must be signed by it.</div>
            </div>
            <?php } elseif (!$review['signed']) { ?>
            <div class="form-check mb-3">
                <input class="form-check-input" type="checkbox" required name="acknowledge_unsigned" id="ack" value="1">
                <label class="form-check-label" for="ack">Install it although it is unsigned</label>
                <div class="form-text">Nothing shows who published it or that it was not changed. It stays marked unsigned.</div>
            </div>
            <?php } ?>
            <div class="p202-form-actions">
                <a class="btn btn-secondary" href="<?php echo $e($self); ?>">Cancel</a>
                <button type="submit" class="btn btn-primary"><?php echo $upgrade ? 'Upgrade from ' . $e($review['installed']['version']) : 'Install'; ?></button>
            </div>
        </form>
        <?php } ?>
    </div>
</section>

<?php } elseif ($detail !== null) {
    $m = $detail['manifest'];
    $id = $detail['id'];
    $here = $self . '?extension=' . rawurlencode($id);
    $on = in_array($detail['status'], ['active', 'quarantined'], true); ?>
<section class="p202-panel mb-4" id="extension">
    <div class="p202-panel__head">
        <h2 class="p202-panel__title"><?php echo $e(($m['name'] ?? $id) . ' ' . $detail['version']); ?></h2>
        <span class="p202-panel__sub"><?php echo $e($m === null ? $id : 'by ' . $m['publisher'] . ' · ' . $id); ?></span>
        <div class="p202-panel__aside"><?php echo $pill($detail) . ' ' . $signedPill($detail['signed']); ?></div>
    </div>
    <div class="p202-panel__body">
        <?php if ($detail['status'] === 'quarantined') { ?>
        <?php echo p202_flash('warn', 'Prosper202 stopped it because ' . $detail['status_reason'] . '. Install a version made for this Prosper202, or turn it off.'); ?>
        <?php } ?>
        <ul>
            <li>It may: <?php echo $detail['granted'] === [] ? 'do nothing' : $e(implode(', ', $detail['granted'])); ?></li>
            <li>It is sent: <?php echo $detail['events_sent'] === [] ? 'no events' : $e(implode(', ', $detail['events_sent'])); ?></li>
            <?php if ($m !== null) { ?><li>Its service: <?php echo $e($m['service']); ?></li><?php } ?>
            <li>Health: <?php echo $e($detail['health']['checked_at'] === null ? 'not checked yet' : $detail['health']['status'] . ($detail['health']['message'] === null ? '' : ', ' . $detail['health']['message']) . ' (checked ' . $when($detail['health']['checked_at']) . ')'); ?></li>
        </ul>
        <?php if ($detail['missing_settings'] !== [] && !$on) { ?>
        <?php echo p202_flash('info', 'Fill in ' . implode(', ', $detail['missing_settings']) . ' below before turning it on.'); ?>
        <?php } ?>
        <div class="p202-toolbar">
            <?php if ($on) { ?>
            <form method="post" class="d-inline" action="<?php echo $e($here); ?>" data-p202-confirm="Turn this extension off? Its API key and signing secret stop working at once, and turning it on again makes new ones.">
                <?php echo p202_account_token_field(); ?>
                <input type="hidden" name="action" value="deactivate">
                <input type="hidden" name="extension" value="<?php echo $e($id); ?>">
                <button type="submit" class="btn btn-sm btn-secondary">Turn off</button>
            </form>
            <?php } elseif ($detail['missing_settings'] === []) { ?>
            <form method="post" class="d-inline" action="<?php echo $e($here); ?>">
                <?php echo p202_account_token_field(); ?>
                <input type="hidden" name="action" value="activate">
                <input type="hidden" name="extension" value="<?php echo $e($id); ?>">
                <button type="submit" class="btn btn-sm btn-primary">Turn on</button>
            </form>
            <?php } ?>
            <?php if ($detail['status'] === 'active') { ?>
            <form method="post" class="d-inline" action="<?php echo $e($here); ?>" data-p202-confirm="Replace the API key and signing secret? The old ones stop working at once.">
                <?php echo p202_account_token_field(); ?>
                <input type="hidden" name="action" value="rotate">
                <input type="hidden" name="extension" value="<?php echo $e($id); ?>">
                <button type="submit" class="btn btn-sm btn-secondary">Replace credentials</button>
            </form>
            <?php } ?>
            <?php if ($m !== null) { ?>
            <form method="post" class="d-inline" action="<?php echo $e($here); ?>">
                <?php echo p202_account_token_field(); ?>
                <input type="hidden" name="action" value="health">
                <input type="hidden" name="extension" value="<?php echo $e($id); ?>">
                <button type="submit" class="btn btn-sm btn-secondary">Check health</button>
            </form>
            <?php } ?>
            <?php if ($detail['rollback_to'] !== null) { ?>
            <form method="post" class="d-inline" action="<?php echo $e($here); ?>" data-p202-confirm="Go back to version <?php echo $e($detail['rollback_to']); ?>? It gets the permissions it had then.">
                <?php echo p202_account_token_field(); ?>
                <input type="hidden" name="action" value="go_back">
                <input type="hidden" name="extension" value="<?php echo $e($id); ?>">
                <button type="submit" class="btn btn-sm btn-secondary">Go back to <?php echo $e($detail['rollback_to']); ?></button>
            </form>
            <?php } ?>
        </div>
    </div>
</section>

    <?php if ($m !== null && $m['settings'] !== []) { ?>
<section class="p202-panel mb-4" id="settings">
    <div class="p202-panel__head"><h2 class="p202-panel__title">Settings</h2></div>
    <div class="p202-panel__body">
        <form method="post" action="<?php echo $e($here); ?>">
            <?php echo p202_account_token_field(); ?>
            <?php echo p202_account_shown_field('extension_settings', $shown($detail)); ?>
            <input type="hidden" name="action" value="settings">
            <input type="hidden" name="extension" value="<?php echo $e($id); ?>">
            <?php foreach ($m['settings'] as $setting) {
                $name = $setting['name'];
                $value = ((array) $detail['settings'])[$name] ?? null; ?>
            <div class="mb-3">
                <label class="form-label" for="s-<?php echo $e($name); ?>"><?php echo $e($setting['title']); ?><?php echo $setting['required'] ? ' <span class="text-danger">*</span>' : ''; ?></label>
                <?php if ($setting['kind'] === 'secret') {
                    $set = ((array) $detail['secrets'])[$name]['set'] ?? false; ?>
                <input type="password" autocomplete="new-password" class="form-control" id="s-<?php echo $e($name); ?>" name="setting_<?php echo $e($name); ?>" value="" placeholder="<?php echo $set ? 'Saved. Type a new value to replace it' : ''; ?>">
                    <?php if ($set) { ?><div class="form-check mt-1"><input class="form-check-input" type="checkbox" id="c-<?php echo $e($name); ?>" name="clear_<?php echo $e($name); ?>" value="1"><label class="form-check-label" for="c-<?php echo $e($name); ?>">Remove the saved value</label></div><?php } ?>
                <?php } elseif ($setting['kind'] === 'choice' || $setting['kind'] === 'boolean') {
                    $choices = $setting['kind'] === 'boolean' ? ['1' => 'Yes', '0' => 'No'] : array_combine($setting['choices'], $setting['choices']);
                    $stored = is_bool($value) ? ($value ? '1' : '0') : (string) $value; ?>
                <select class="form-select" id="s-<?php echo $e($name); ?>" name="setting_<?php echo $e($name); ?>">
                    <?php if ($value === null) { ?><option value="" selected>Not set</option><?php } ?>
                    <?php foreach ($choices as $choice => $label) { ?><option value="<?php echo $e($choice); ?>"<?php echo (string) $choice === $stored && $value !== null ? ' selected' : ''; ?>><?php echo $e($label); ?></option><?php } ?>
                </select>
                <?php } else { ?>
                <input type="text" class="form-control" id="s-<?php echo $e($name); ?>" name="setting_<?php echo $e($name); ?>" value="<?php echo $e($value); ?>"<?php echo $setting['kind'] === 'integer' ? ' inputmode="numeric"' : ''; ?>>
                <?php } ?>
            </div>
            <?php } ?>
            <div class="p202-form-actions"><button type="submit" class="btn btn-primary">Save settings</button></div>
        </form>
    </div>
</section>
    <?php } ?>

    <?php foreach (p202_extension_slots('customer.settings') as $slot) {
        if ($slot['extension'] === $id) { ?>
<section class="p202-panel mb-4" id="extension-settings">
    <div class="p202-panel__head"><h2 class="p202-panel__title"><?php echo $e($slot['title']); ?></h2><?php echo p202_extension_byline($slot); ?></div>
    <div class="p202-panel__body"><?php echo p202_extension_frame($slot); ?></div>
</section>
    <?php }
    } ?>

<section class="p202-panel mb-4" id="log">
    <div class="p202-panel__head"><h2 class="p202-panel__title">What was done</h2></div>
    <div class="p202-panel__body">
        <ul class="p202-list">
            <?php foreach ($detail['log'] as $entry) { ?>
            <li class="p202-list__item"><span class="p202-list__name"><?php echo $e(str_replace('_', ' ', $entry['action']) . ' ' . $entry['version']); ?></span><span class="p202-list__meta"><?php echo $e($when((int) $entry['created_at']) . ($entry['detail'] === null ? '' : ' · ' . $entry['detail'])); ?></span></li>
            <?php } ?>
        </ul>
    </div>
</section>

<section class="p202-panel" id="uninstall">
    <div class="p202-panel__head"><h2 class="p202-panel__title">Uninstall</h2></div>
    <div class="p202-panel__body">
        <p>Removes its credentials, settings and secrets from Prosper202. Its own records are on its publisher's servers<?php echo $m === null ? '' : '; the publisher says it will ' . $e($m['data']['on_uninstall']) . ' them'; ?>.</p>
        <form method="post" class="d-inline" action="<?php echo $e($here); ?>" data-p202-confirm="Uninstall this extension?">
            <?php echo p202_account_token_field(); ?>
            <input type="hidden" name="action" value="uninstall">
            <input type="hidden" name="extension" value="<?php echo $e($id); ?>">
            <div class="form-check mb-3"><input class="form-check-input" type="checkbox" id="force" name="force" value="1"><label class="form-check-label" for="force">Uninstall even if its service does not answer</label></div>
            <button type="submit" class="btn btn-sm btn-danger">Uninstall</button>
        </form>
    </div>
</section>

<?php } else { ?>
<div class="row g-4">
    <div class="col-12 col-lg-6">
        <section class="p202-panel" id="add">
            <div class="p202-panel__head"><h2 class="p202-panel__title">Add or upgrade an extension</h2><span class="p202-panel__sub">you see what it asks for before anything is installed</span></div>
            <div class="p202-panel__body">
                <form method="post" enctype="multipart/form-data" action="<?php echo $e($self); ?>">
                    <?php echo p202_account_token_field(); ?>
                    <input type="hidden" name="action" value="review">
                    <div class="mb-3">
                        <label class="form-label" for="manifest">Manifest file <span class="text-danger">*</span></label>
                        <input type="file" class="form-control" id="manifest" name="manifest" accept=".json,application/json" required>
                        <div class="form-text">The .json file its publisher gives you.</div>
                    </div>
                    <details class="p202-disclosure mb-3" data-p202-remember="extensions-signature">
                        <summary>Advanced <span class="p202-disclosure__hint">the publisher's signature</span></summary>
                        <div class="p202-disclosure__body">
                            <div class="mb-3"><label class="form-label" for="signature">Signature</label><input type="text" class="form-control" id="signature" name="signature" value="<?php echo $e($post('signature')); ?>"><div class="form-text">The <code>signature</code> value in the publisher's .sig file.</div></div>
                            <div class="mb-3"><label class="form-label" for="public_key">Publisher's public key</label><input type="text" class="form-control" id="public_key" name="public_key" value="<?php echo $e($post('public_key')); ?>"><div class="form-text">The <code>public_key</code> value in the same file. An upgrade can leave it out: the key you trust is used.</div></div>
                        </div>
                    </details>
                    <div class="p202-form-actions"><button type="submit" class="btn btn-primary">Review</button></div>
                </form>
            </div>
        </section>
    </div>
    <div class="col-12 col-lg-6">
        <?php if ($list === []) { ?>
        <div class="p202-empty">
            <i class="bi bi-puzzle p202-empty__icon"></i>
            <strong class="p202-empty__title">No extensions yet</strong>
            <div>Add one with the manifest file its publisher gives you.</div>
        </div>
        <?php } else { ?>
        <section class="p202-panel">
            <div class="p202-panel__head"><h2 class="p202-panel__title">Your extensions</h2><span class="p202-pill"><?php echo count($list); ?></span></div>
            <div class="p202-panel__body">
                <ul class="p202-list">
                    <?php foreach ($list as $one) { ?>
                    <li class="p202-list__item">
                        <span class="p202-list__name"><?php echo $e($one['manifest']['name'] ?? $one['id']); ?></span>
                        <?php echo $pill($one) . $signedPill($one['signed']); ?>
                        <span class="p202-list__actions"><a class="p202-list__action" href="<?php echo $e($self . '?extension=' . rawurlencode($one['id'])); ?>">open</a></span>
                        <span class="p202-list__meta"><?php echo $e($one['version'] . ($one['manifest'] === null ? '' : ' by ' . $one['manifest']['publisher'])); ?></span>
                    </li>
                    <?php } ?>
                </ul>
            </div>
        </section>
        <?php } ?>
    </div>
</div>
<?php } ?>
<?php template_bottom(); ?>
