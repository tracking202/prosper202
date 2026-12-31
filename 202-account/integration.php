<?php

declare(strict_types=1);

use Api\V3\AuthException;
use Api\V3\Controllers\IntegrationsController;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\ValidationException;
use Api\V3\HttpException;
use Prosper202\Database\Connection;
use Prosper202\Integrations\AccountSecret;
use Prosper202\Integrations\Connections;
use Prosper202\Integrations\Registry;

include_once(dirname(__DIR__) . '/202-config/connect.php');
require_once dirname(__DIR__) . '/202-config/functions-account-ui.php';
require_once dirname(__DIR__) . '/202-config/functions-integrations-ui.php';

AUTH::require_user();

/*
 * One connection of the account (?connection=<key>): its health, the URLs its
 * provider is given, its secret's state, its newest events, its test, and
 * disconnecting it. The same reads and test as GET /api/v3/integrations/{key}
 * and POST .../test. Without a key, the list, for a role that sees some
 * connections and may not open Account › API integrations. Opening either
 * sends nothing: a test runs only on its button's POST.
 */

$userId = (int) $_SESSION['user_id'];
$base = get_absolute_url();
$may = static fn (string $permission): bool => (bool) $userObj->hasPermission($permission);
$connections = new Connections($db, $userId, $may);
if (!$connections->any()) {
    header('location: ' . $base . '202-account/');
    exit;
}
// A page has no API key, so no scope to ask of one; the role is asked by Connections.
$integrations = new IntegrationsController($db, $userId, $may, static function (string $scope): void {
});
$key = is_string($_GET['connection'] ?? null) ? $_GET['connection'] : '';
$here = '202-account/integration.php' . ($key === '' ? '' : '?connection=' . rawurlencode($key));

$connection = null;
$problem = null;
$answer = 200;
if ($key !== '') {
    try {
        $connection = $integrations->get($key, $_SERVER)['data'];
    } catch (NotFoundException) {
        $answer = 404;
        $problem = 'That is not one of your connections, or your role may not see it.';
    } catch (\Throwable $e) {
        error_log(p202UncaughtLogLine('Account › API integrations: a connection could not be read', $e));
        $answer = 503;
        $problem = 'This connection could not be read just now. If it keeps failing, the server\'s error log says why (an upgrade may be pending).';
    }
}

// Only a provider's own secret is removed here; every other connection is removed on the page that made it.
$manifest = $connection === null || !$may('access_to_api_integrations') ? null : Registry::find($key);
$secret = $manifest === null || $connection['secret']['stored'] === false ? null : $manifest->secret;
$stored = $secret === null ? null : new AccountSecret(new Connection($db), $userId, $secret);
$readShown = static function () use ($db, $userId, $secret, $stored): array {
    if ($secret === null || $stored === null) {
        throw new \LogicException('this connection has no secret to remove');
    }
    $prefs = [];
    if (!$secret->isSealed()) {
        $conn = new Connection($db);
        $stmt = $conn->prepareWrite('SELECT `' . $secret->name . '` FROM 202_users_pref WHERE user_id = ? LIMIT 1');
        $conn->bind($stmt, 'i', [$userId]);
        $prefs = $conn->fetchOne($stmt) ?? throw new \RuntimeException('the account\'s settings row was not found');
    }

    return $stored->shown($prefs);
};

$test = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!AUTH::check_csrf_token()) {
        p202_account_flash('bad', 'This form expired or did not come from this page, so nothing was done. Reload the page and try again.');
        p202_account_redirect($here);
    }
    $action = $_POST['connection_action'] ?? null;
    if ($connection !== null && $action === 'test') {
        try {
            // Kept for the page this redirects to, so a reload does not send the test again.
            $_SESSION['p202_connection_test'] = $integrations->test($key)['data'];
        } catch (ValidationException $e) {
            p202_account_flash('bad', $e->getMessage() . ': ' . implode(' ', $e->getFieldErrors()) . '.');
        } catch (HttpException | AuthException $e) {
            p202_account_flash('bad', $e->getMessage());
        } catch (\Throwable $e) {
            error_log(p202UncaughtLogLine('Account › API integrations: a connection could not be tested', $e));
            p202_account_flash('bad', 'The test could not be finished just now. If it keeps failing, the server\'s error log says why.');
        }
    } elseif ($secret !== null && $stored !== null && $action === 'disconnect') {
        p202_account_require_shown($db, $userId, $secret->name, $readShown, $here);
        try {
            $stored->save('', $userId, 'page');
            p202_account_flash('ok', $connection['name'] . ' is disconnected: its ' . $secret->label . ' was removed.');
        } catch (\RuntimeException $e) {
            error_log('integration.php: ' . $e->getMessage());
            p202_account_flash('bad', 'It could not be disconnected just now; nothing changed. Try again.');
        }
    } else {
        p202_account_flash('bad', 'That cannot be done for this connection; nothing changed.');
    }
    p202_account_redirect($here);
}
$kept = $_SESSION['p202_connection_test'] ?? null;
unset($_SESSION['p202_connection_test']);
if (is_array($kept) && ($kept['key'] ?? null) === $key) {
    $test = $kept;
}

http_response_code($answer);
$e = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
AUTH::set_timezone($_SESSION['user_timezone'] ?? date_default_timezone_get());
template_top($connection === null ? 'Integrations' : $connection['name']);
?>

<div class="p202-page-header">
    <div class="p202-page-header__icon"><i class="bi bi-plug"></i></div>
    <div class="p202-page-header__text">
        <h1 class="p202-page-header__title"><?php echo $e($connection['name'] ?? 'Integrations'); ?></h1>
        <p class="p202-page-header__desc"><?php echo $connection === null ? 'Everything your account is connected to, and how each connection is doing.'
            : ($connection['direction'] === 'in' ? 'What it sends to Prosper202, and how that is going.' : 'What Prosper202 sends to it, and how that is going.'); ?></p>
    </div>
</div>

<?php
echo p202_account_render_flashes($problem === null ? [] : [['kind' => 'warn', 'text' => $problem]]);
if ($connection === null) {
    echo p202_connections_panel($connections->list(), $base);
    template_bottom();
    exit;
}
$lastEvent = static fn (?int $at): string => $at === null ? 'None yet' : date('M j, Y g:i a', $at);
$failures = p202_connection_failures($connection['recent']);
?>
<p class="mb-3"><a href="<?php echo $e($base . ($may('access_to_api_integrations') ? '202-account/api-integrations.php#connections' : '202-account/integration.php')); ?>"><i class="bi bi-arrow-left"></i> All connections</a></p>

<section class="p202-panel mb-3" id="health">
    <div class="p202-panel__head"><h2 class="p202-panel__title">How it is doing</h2> <?php echo p202_connection_pill($connection['status']); ?></div>
    <div class="p202-panel__body">
        <p id="connection-detail"><?php echo $e($connection['detail']); ?></p>
        <dl class="row mb-0">
            <?php if ($connection['direction'] === 'in') { ?>
                <dt class="col-sm-3">Last received</dt><dd class="col-sm-9"><?php echo $e($lastEvent($connection['last_in_at'])); ?></dd>
            <?php } else { ?>
                <dt class="col-sm-3">Last sent</dt><dd class="col-sm-9"><?php echo $e($connection['last_out_at'] === null && $connection['recent'] !== null
                    ? 'None of its newest ' . $connection['recent']['tries'] . ' went through' : $lastEvent($connection['last_out_at'])); ?></dd>
            <?php } ?>
            <?php if ($failures !== null) { ?>
                <dt class="col-sm-3">Recent</dt><dd class="col-sm-9"><?php echo $e($failures . ', since ' . date('M j, Y', $connection['recent']['since'])); ?></dd>
            <?php } ?>
            <?php if ($connection['secret'] !== null) { ?>
                <dt class="col-sm-3"><?php echo $e($secret === null ? 'Secret' : ucfirst($secret->label)); ?></dt>
                <dd class="col-sm-9"><?php echo $e(p202_connection_secret($connection['secret'])); ?>
                    <div class="form-text"><?php echo $e(ucfirst($connection['secret']['does'])); ?>.</div></dd>
            <?php } ?>
        </dl>
        <?php foreach ($connection['urls'] as $url) { ?>
            <label class="form-label mt-2"><?php echo $e($url['label']); ?></label>
            <div class="p202-code"><pre class="p202-code__value"><?php echo $e($url['url']); ?></pre>
                <button type="button" class="btn btn-secondary btn-sm p202-copy" data-p202-copy="<?php echo $e($url['url']); ?>">Copy</button></div>
        <?php } ?>
        <div class="p202-toolbar mt-3">
            <a class="btn btn-secondary" href="<?php echo $e($base . $connection['settings']); ?>">Settings</a>
        </div>
    </div>
</section>

<?php if ($connection['test'] !== null) { ?>
<section class="p202-panel mb-3" id="test">
    <div class="p202-panel__head"><h2 class="p202-panel__title">Test it</h2></div>
    <div class="p202-panel__body">
        <?php echo $test === null ? '' : p202_connection_test_result($test); ?>
        <form method="post" action="<?php echo $e($base . $here . '#test'); ?>">
            <?php echo p202_account_token_field(); ?>
            <input type="hidden" name="connection_action" value="test">
            <p><?php echo $connection['test']['sends'] === null
                ? 'Walks a made-up sale through this connection here on your server. Nothing is sent and nothing is recorded.'
                : $e('Sends ' . $connection['test']['sends'] . '. Nothing is recorded here.'); ?></p>
            <button type="submit" class="btn btn-primary"><?php echo $connection['test']['sends'] === null ? 'Run the test' : 'Send the test'; ?></button>
        </form>
    </div>
</section>
<?php } ?>

<?php if ($connection['events'] !== null) { ?>
<section class="p202-panel mb-3" id="events">
    <div class="p202-panel__head"><h2 class="p202-panel__title">Newest events</h2></div>
    <div class="p202-panel__body">
        <?php if ($connection['events'] === []) { ?>
            <p class="text-body-secondary mb-0">None yet. Each one shows up here as it comes in or goes out.</p>
        <?php } else { ?>
            <div class="p202-table-wrap"><table class="table p202-table" id="connection-events">
                <thead><tr><th>When</th><th>Event</th><th>Status</th><th>Why</th></tr></thead>
                <tbody>
                <?php foreach ($connection['events'] as $event) { ?>
                    <tr>
                        <td class="text-nowrap"><?php echo $e(date('M j, g:i:s a', $event['at'])); ?></td>
                        <td><?php echo $e($event['event']); ?></td>
                        <td><span class="p202-pill<?php echo $event['ok'] === null ? '' : ($event['ok'] ? ' p202-pill--good' : ' p202-pill--bad'); ?>"><?php echo $e(ucfirst(str_replace('_', ' ', $event['status']))); ?></span></td>
                        <td><?php echo $e(mb_strimwidth((string) $event['reason'], 0, 300, '…', 'UTF-8')); ?></td>
                    </tr>
                <?php } ?>
                </tbody>
            </table></div>
            <?php if (($connection['log']['page'] ?? null) !== null) { ?>
                <p class="mt-2 mb-0"><a href="<?php echo $e($base . $connection['log']['page']); ?>">The whole log</a></p>
            <?php } ?>
        <?php } ?>
    </div>
</section>
<?php } ?>

<?php if ($secret !== null) { ?>
<details class="p202-disclosure" data-p202-remember="account-integration-advanced">
    <summary>Advanced <span class="p202-disclosure__hint">disconnect</span></summary>
    <div class="p202-disclosure__body">
        <p>Disconnecting removes the saved <?php echo $e($secret->label); ?>. <?php echo $connection['direction'] === 'in'
            ? 'What it sends after that is refused. Sales already recorded stay.' : 'Prosper202 stops using it.'; ?></p>
        <?php
        $shown = null;
        try {
            $shown = $readShown();
        } catch (\Throwable $failed) {
            error_log('integration.php: the saved secret\'s version could not be read: ' . $failed->getMessage());
        }
        if ($shown === null) { ?>
            <p class="text-danger mb-0">It cannot be disconnected just now. Reload the page to try again.</p>
        <?php } else { ?>
        <form method="post" action="<?php echo $e($base . $here); ?>" data-p202-confirm="<?php echo $e('Disconnect ' . $connection['name'] . '? You can connect it again by saving its secret again.'); ?>">
            <?php echo p202_account_token_field(); ?>
            <?php echo p202_account_shown_field($secret->name, $shown); ?>
            <input type="hidden" name="connection_action" value="disconnect">
            <button type="submit" class="btn btn-outline-danger">Disconnect…</button>
        </form>
        <?php } ?>
    </div>
</details>
<?php } ?>
<?php template_bottom();
