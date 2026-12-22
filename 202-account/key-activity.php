<?php

declare(strict_types=1);

include_once(str_repeat("../", 1) . '202-config/connect.php');
require_once __DIR__ . '/../202-config/functions-account-ui.php';

use Api\V3\Auth as ApiAuth;
use Api\V3\AuthException;
use Api\V3\Support\AiConnect;
use Api\V3\Support\ServerStateStore;
use Prosper202\Database\Connection;
use Prosper202\Database\Exceptions\QueryException;
use Prosper202\Http\PostedId;
use Prosper202\User\ApiKeyActivity;
use Prosper202\User\KeyActivityReport;

/*
 * Account › Key activity: what each API key and AI connection read, changed
 * and proposed, by area and when, with the key's own Revoke beside it.
 *
 * Your own keys; an admin may pick another user, by the rule the API's
 * /users/{id}/api-keys asks (Auth::requirePersonalSettingsOf()). Revoking is
 * p202_account_revoke_key(), which My Account › API keys calls too.
 */

AUTH::require_user();

$e = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$self = '202-account/key-activity.php';
$userId = (int) $_SESSION['user_own_id'];

if (!$userObj->hasPermission('access_to_personal_settings')) {
    header('location: ' . get_absolute_url() . '202-account/');
    exit;
}

/** The user a request names, or null when it is not one this user may see. */
$target = static function (mixed $asked) use ($db, $userId): ?int {
    if ($asked === null) {
        return $userId;
    }
    $id = PostedId::read($asked);
    if ($id === null) {
        return null;
    }
    try {
        ApiAuth::forSignedInUser($userId, $db)->requirePersonalSettingsOf($db, $id);
    } catch (AuthException $refused) {
        if ($refused->getCode() >= 500) {
            throw $refused;
        }
        return null;
    }
    if ($id !== $userId) {
        $conn = new Connection($db);
        $stmt = $conn->prepareRead('SELECT user_id FROM 202_users WHERE user_id = ? AND user_deleted = 0');
        $conn->bind($stmt, 'i', [$id]);
        if ($conn->fetchOne($stmt) === null) {
            return null;
        }
    }

    return $id;
};
$unavailable = 'That user\'s keys are not available to you.';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!AUTH::check_csrf_token()) {
        p202_account_flash('bad', P202_ACCOUNT_TOKEN_REFUSED);
        p202_account_redirect($self);
    }
    try {
        $of = $target($_POST['user'] ?? '');
    } catch (AuthException | QueryException $failed) {
        error_log('202-account: key activity: ' . $failed->getMessage());
        p202_account_flash('bad', 'Whose key it is could not be checked just now; nothing was revoked. Try again.');
        p202_account_redirect($self);
    }
    if ($of === null) {
        p202_account_flash('warn', $unavailable . ' Nothing was revoked.');
        p202_account_redirect($self);
    }
    if (($_POST['action'] ?? '') === 'revoke') {
        $revoked = p202_account_revoke_key($db, $of, $_POST['api_key_ref'] ?? null);
        $slack = $revoked ? Slack::forAccount($db, (int) ($_SESSION['user_id'] ?? 0)) : null;
        $slack?->push('user_removed_app_api_key', ['user' => (string) $_SESSION['user_name']]);
    } else {
        p202_account_flash('bad', 'Nothing was changed: the form did not say what to do.');
    }
    p202_account_redirect($self . ($of === $userId ? '' : '?user=' . $of));
}

$extraFlashes = [];
$of = $userId;
$users = [];
$keys = null;
$report = null;
$now = time();
try {
    $asked = $target($_GET['user'] ?? null);
    if ($asked === null) {
        $extraFlashes[] = ['kind' => 'warn', 'text' => $unavailable . ' These are your own.'];
    }
    $of = $asked ?? $userId;
    $viewer = ApiAuth::forSignedInUser($userId, $db);
    $conn = new Connection($db);
    if ($viewer->isAdmin()) {
        // Every user with a key, less those the API would refuse this admin.
        $holders = $conn->fetchAll($conn->prepareRead(
            'SELECT u.user_id, u.user_name FROM 202_users u WHERE u.user_deleted = 0'
            . ' AND EXISTS (SELECT 1 FROM 202_api_keys k WHERE k.user_id = u.user_id) ORDER BY u.user_name'
        ));
        foreach ($holders as $holder) {
            if ((int) $holder['user_id'] === $userId || $target((string) $holder['user_id']) !== null) {
                $users[(int) $holder['user_id']] = (string) $holder['user_name'];
            }
        }
    }
    $keys = p202_account_api_keys($db, $of);
} catch (\Throwable $failed) {
    error_log('202-account: key activity: the keys could not be read: ' . $failed->getMessage());
    $extraFlashes[] = ['kind' => 'bad', 'text' => 'The keys could not be read just now. Reload the page to try again.'];
}
if ($keys !== null && $keys !== []) {
    try {
        $report = KeyActivityReport::of(new Connection($db), ServerStateStore::forInstall($db), $of, array_column($keys, 'ref'), $now);
    } catch (\Throwable $failed) {
        error_log('202-account: key activity could not be read: ' . $failed->getMessage());
        $extraFlashes[] = ['kind' => 'bad', 'text' => 'What the keys did could not be read just now, so none of it is shown. Revoke still works.'];
    }
}

$when = static fn (int $at): string => date('M j, Y H:i', $at);
$operations = ['create' => 'Created in', 'update' => 'Changed in', 'delete' => 'Deleted in'];
$methods = ['POST' => 'Create or run', 'PUT' => 'Change', 'PATCH' => 'Change', 'DELETE' => 'Delete'];
$statuses = [
    'staged' => ['Waiting', 'p202-pill--accent'],
    'applying' => ['Being applied', 'p202-pill--warn'],
    'applied' => ['Approved', 'p202-pill--good'],
    'discarded' => ['Discarded', ''],
    'apply_interrupted' => ['Unsure if applied', 'p202-pill--bad'],
    'expired' => ['Expired', ''],
];

template_top('Key activity');
?>

<div class="p202-page-header">
    <div class="p202-page-header__icon"><i class="bi bi-activity"></i></div>
    <div class="p202-page-header__text">
        <h1 class="p202-page-header__title">Key activity</h1>
        <p class="p202-page-header__desc">What each API key and AI connection read, changed and proposed, and when. Revoke one that does something you did not expect.</p>
    </div>
</div>

<?php echo p202_account_render_flashes($extraFlashes); ?>

<?php if (count($users) > 1 || ($users !== [] && !isset($users[$userId]))) { ?>
<form method="get" action="<?php echo $e(get_absolute_url() . $self); ?>" class="mb-3">
    <label class="form-label" for="key-activity-user">Whose keys</label>
    <div class="input-group">
        <select class="form-select" id="key-activity-user" name="user">
            <?php foreach ($users + [$userId => 'You'] as $id => $name) { ?>
            <option value="<?php echo $id; ?>"<?php echo $id === $of ? ' selected' : ''; ?>><?php echo $e($id === $userId ? 'You' : $name); ?></option>
            <?php } ?>
        </select>
        <button type="submit" class="btn btn-secondary">Show</button>
    </div>
</form>
<?php } ?>

<details class="p202-disclosure mb-4">
    <summary>What this page cannot know <span class="p202-disclosure__hint">web pages, older activity, how often</span></summary>
    <div class="p202-disclosure__body">
        <ul class="mb-0">
            <li>A change made on these web pages is made by a signed-in person, not a key, so it is not here.</li>
            <li>Areas are recorded from version 1.9.82 on, to within five minutes, and without how often a key called. Nothing from before is known.</li>
            <li>Single changes are kept for campaigns, categories, traffic sources and their accounts, landing pages, text ads and tracking links: the newest <?php echo number_format(ServerStateStore::DEFAULT_RETENTION); ?> of each on this whole install, whoever made them. In any other area only the time of the last change is kept.</li>
            <li>Calls to the older API versions 1 and 2 show only as the key’s last use.</li>
            <li>What a revoked key did is no longer listed once it is revoked.</li>
        </ul>
    </div>
</details>

<?php if ($keys === []) { ?>
<div class="p202-empty">
    <i class="bi bi-key p202-empty__icon"></i>
    <strong class="p202-empty__title">No API keys</strong>
    <div><?php echo $of === $userId
        ? 'Make one under <a href="' . $e(get_absolute_url() . '202-account/account.php#api-keys') . '">API keys</a>, or connect an AI assistant.'
        : 'This user has none.'; ?></div>
</div>
<?php } ?>

<?php foreach ($keys ?? [] as $key) {
    $ref = (string) $key['ref'];
    $label = (string) ($key['label'] ?? '');
    [$scopeLabel, $scopeTone] = p202_account_key_scope($key['scope'] ?? null);
    $use = p202_account_key_use($key, $now);
    $did = $report[$ref] ?? null;
    ?>
<section class="p202-panel mb-4" data-key-activity="<?php echo $e(substr($ref, 0, 16)); ?>">
    <div class="p202-panel__head">
        <h2 class="p202-panel__title text-break"><bdi><?php echo $e($label !== '' ? $label : $key['prefix'] . '…'); ?></bdi></h2>
        <span class="p202-pill text-wrap<?php echo $scopeTone; ?>"><?php echo $e($scopeLabel); ?></span>
    </div>
    <div class="p202-panel__body">
        <p class="text-secondary text-break"><?php echo AiConnect::isConnectionLabel($label) ? 'AI connection' : 'API key'; ?> <?php echo $e($key['prefix']); ?>… · Created <?php echo $e(date('M j, Y', (int) $key['created_at'])); ?><?php
            echo $use['used'] === '' ? '' : ' · ' . $e($use['used']);
            echo $use['ending'] === '' ? '' : ' · ' . $e($use['ending']); ?></p>
        <?php if ($did !== null && $did['areas'] === []) { ?>
        <p>Nothing recorded by area yet.</p>
        <?php } elseif ($did !== null) { ?>
        <div class="p202-table-wrap mb-3">
            <table class="table p202-table">
                <thead><tr><th>Area</th><th>Last read</th><th>Last changed</th><th>Last proposed</th><th>First seen</th></tr></thead>
                <tbody>
                <?php foreach ($did['areas'] as $area => $kinds) { ?>
                    <tr data-area="<?php echo $e($area); ?>">
                        <td><?php echo $e(KeyActivityReport::area($area)); ?></td>
                        <?php foreach ([ApiKeyActivity::READ, ApiKeyActivity::WRITE, ApiKeyActivity::PROPOSE] as $kind) { ?>
                        <td data-kind="<?php echo $kind; ?>"><?php echo isset($kinds[$kind]) ? $e($when($kinds[$kind]['last_at'])) : '<span class="text-secondary">not recorded</span>'; ?></td>
                        <?php } ?>
                        <td><?php echo $e($when(min(array_column($kinds, 'first_at')))); ?></td>
                    </tr>
                <?php } ?>
                </tbody>
            </table>
        </div>
        <?php } ?>
        <?php if ($did !== null && $did['changes'] !== []) { ?>
        <details class="p202-disclosure mb-3" data-key-changes>
            <summary>Latest changes <span class="p202-disclosure__hint">the newest <?php echo count($did['changes']); ?></span></summary>
            <div class="p202-disclosure__body"><ul class="mb-0">
                <?php foreach ($did['changes'] as $change) { ?>
                <li><?php echo $e($when($change['at'])); ?> · <?php echo $e($operations[$change['operation']] ?? $change['operation']); ?> <?php echo $e(KeyActivityReport::area($change['entity'])); ?>:
                    <?php if ($change['user_id'] !== $of) { ?>
                    a record of another user
                    <?php } else { ?>
                    <?php echo $change['name'] === null ? '' : '<bdi class="text-break">' . $e($change['name']) . '</bdi> '; ?>#<?php echo $e($change['id']); ?>
                    <?php } ?></li>
                <?php } ?>
            </ul></div>
        </details>
        <?php } ?>
        <?php if ($did !== null && $did['proposals'] !== []) { ?>
        <details class="p202-disclosure mb-3" data-key-proposals>
            <summary>Latest proposals <span class="p202-disclosure__hint">the newest <?php echo count($did['proposals']); ?></span></summary>
            <div class="p202-disclosure__body"><ul class="mb-0">
                <?php foreach ($did['proposals'] as $proposal) {
                    [$status, $tone] = $statuses[$proposal['status']] ?? [$proposal['status'], '']; ?>
                <li><?php echo $e($when($proposal['at'])); ?> · <?php echo $e($methods[$proposal['method']] ?? $proposal['method']); ?> <span class="text-break"><?php echo $e(ltrim($proposal['path'], '/')); ?></span> <span class="p202-pill <?php echo $tone; ?>"><?php echo $e($status); ?></span></li>
                <?php } ?>
            </ul></div>
        </details>
        <?php } ?>
        <form method="post" action="<?php echo $e(get_absolute_url() . $self); ?>" data-p202-confirm="Revoke this <?php echo AiConnect::isConnectionLabel($label) ? 'AI connection' : 'API key'; ?>? Anything still using it is refused from the next request. The other keys keep working.">
            <?php echo p202_account_token_field(); ?>
            <input type="hidden" name="action" value="revoke">
            <input type="hidden" name="user" value="<?php echo $of; ?>">
            <input type="hidden" name="api_key_ref" value="<?php echo $e($ref); ?>">
            <button type="submit" class="btn btn-outline-danger btn-sm">Revoke…</button>
        </form>
    </div>
</section>
<?php }

template_bottom();
