<?php

declare(strict_types=1);

include_once(substr(__DIR__, 0, -18) . '/202-config/connect.php');

AUTH::require_user();

if (!$userObj->hasPermission('access_to_setup_section')) {
    header('location: ' . get_absolute_url() . 'tracking202/');
    die();
}

require_once __DIR__ . '/_includes/setup_ui.php';

use Api\V3\AuthException;
use Api\V3\Controllers\DeliveriesController;
use Api\V3\Exception\ValidationException;
use Api\V3\HttpException;
use Prosper202\Delivery\DeliveryLog;
use Prosper202\Delivery\RetryPolicy;
use Prosper202\Http\PostedId;

/*
 * Setup › Outbound Log: what the account sent to webhooks, Slack, Telegram, traffic sources
 * and destinations, newest first, and a button to send a failed one again. The same
 * list and replay as GET /api/v3/deliveries and POST .../replay; a role sees the
 * channels DeliveriesController::channelsFor() gives it.
 */

$userId = (int) $_SESSION['user_id'];
$base = get_absolute_url();
$self = $base . 'tracking202/setup/outbound_log.php';
$log = new DeliveriesController($db, $userId, DeliveriesController::channelsFor(static fn (string $p): bool => $userObj->hasPermission($p)));

$params = array_filter(
    array_intersect_key($_GET, array_flip(['channel', 'endpoint_id', 'status', 'before'])),
    static fn (mixed $v): bool => is_string($v) && $v !== ''
);
$here = $self . ($params === [] ? '' : '?' . http_build_query($params));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $flash = ['bad', 'That form has expired. Reload the page and try again; nothing was sent.'];
    if (AUTH::check_csrf_token()) {
        $id = PostedId::read($_POST['delivery_id'] ?? null);
        $channel = is_string($_POST['channel'] ?? null) ? $_POST['channel'] : '';
        $flash = ['bad', 'That is not a delivery of this log; nothing was sent.'];
        if ($id !== null) {
            try {
                $log->replay($channel, $id);
                $flash = ['ok', 'Delivery ' . $id . ' is queued again and goes out within a minute or two.'];
            } catch (HttpException | AuthException $e) {
                $flash = ['bad', $e->getMessage()];
            } catch (\Throwable $e) {
                error_log(p202UncaughtLogLine('Setup › Outbound Log: a delivery could not be queued again', $e));
                $flash = ['bad', 'That could not be done just now. If it keeps failing, the server\'s error log says why.'];
            }
        }
    }
    $_SESSION['p202_outbound_log_flash'] = $flash;
    header('location: ' . $here);
    die();
}
$flash = $_SESSION['p202_outbound_log_flash'] ?? null;
unset($_SESSION['p202_outbound_log_flash']);

$page = ['data' => [], 'next_before' => null, 'channels' => []];
$errors = [];
try {
    $page = $log->list($params);
} catch (ValidationException $e) {
    $errors = $e->getFieldErrors();
} catch (HttpException | AuthException $e) {
    $errors['channel'] = $e->getMessage();
} catch (\Throwable $e) {
    error_log(p202UncaughtLogLine('Setup › Outbound Log: the log could not be read', $e));
    $errors['log'] = 'The log could not be read just now. If it keeps failing, the server\'s error log says why (an upgrade may be pending).';
}

$channels = [DeliveryLog::WEBHOOK => 'Webhook', DeliveryLog::POSTBACK => 'Traffic source postback', DeliveryLog::DESTINATION => 'Destination',
    DeliveryLog::SLACK => 'Slack notice', DeliveryLog::TELEGRAM => 'Telegram notice', DeliveryLog::EXPORT => 'Attribution export'];
$channelPages = [DeliveryLog::WEBHOOK => 'tracking202/analyze/ltv.php?view=settings', DeliveryLog::POSTBACK => 'tracking202/setup/ppc_accounts.php',
    DeliveryLog::DESTINATION => 'tracking202/setup/destinations.php', DeliveryLog::SLACK => '202-account/api-integrations.php#slack',
    DeliveryLog::TELEGRAM => '202-account/api-integrations.php#telegram',
    DeliveryLog::EXPORT => '202-account/attribution.php?view=exports'];
$pills = ['pending' => ' p202-pill--accent', 'delivered' => ' p202-pill--good', 'failed' => ' p202-pill--bad', 'withheld' => ' p202-pill--warn', 'cancelled' => ''];
$when = static fn (?int $ts): string => $ts === null ? '' : date('Y-m-d H:i:s', $ts);

AUTH::set_timezone($_SESSION['user_timezone'] ?? date_default_timezone_get());
template_top('Outbound Log');
?>

<div class="p202-page-header">
    <div class="p202-page-header__icon"><i class="bi bi-send"></i></div>
    <div class="p202-page-header__text">
        <h1 class="p202-page-header__title">Outbound Log</h1>
        <p class="p202-page-header__desc">What was sent to your webhooks, Slack, Telegram, traffic sources and destinations, and how each was answered. A delivery that fails is tried up to <?php echo RetryPolicy::MAX_ATTEMPTS; ?> times over about three days; after that you can send it again here.</p>
    </div>
</div>

<?php
echo p202_setup_error_flashes($errors, ['channel', 'status']);
if (is_array($flash) && is_string($flash[0] ?? null) && is_string($flash[1] ?? null)) {
    echo p202_flash($flash[0], $flash[1]);
}
?>

<section class="p202-panel">
    <div class="p202-panel__body">
        <?php if (isset($params['endpoint_id']) && $errors === []) { ?>
            <p class="p202-decided">Only what was sent to one <?php echo p202_setup_e(lcfirst($channels[$params['channel'] ?? ''] ?? 'receiver')); ?> · <a href="<?php echo p202_setup_e($self); ?>">show everything</a></p>
        <?php } ?>
        <form method="get" action="<?php echo p202_setup_e($self); ?>" class="row g-2 align-items-end mb-3">
            <div class="col-12 col-md-4">
                <label class="form-label" for="channel">Sent to</label>
                <select class="form-select<?php echo p202_setup_invalid($errors, 'channel'); ?>" id="channel" name="channel">
                    <?php echo p202_setup_options(['' => 'Everywhere'] + $channels, (string) ($params['channel'] ?? '')); ?>
                </select>
                <?php echo p202_setup_feedback($errors, 'channel'); ?>
            </div>
            <div class="col-12 col-md-3">
                <label class="form-label" for="status">Status</label>
                <select class="form-select<?php echo p202_setup_invalid($errors, 'status'); ?>" id="status" name="status">
                    <?php echo p202_setup_options(['' => 'Every status'] + array_combine(DeliveryLog::STATUSES, array_map('ucfirst', DeliveryLog::STATUSES)), (string) ($params['status'] ?? '')); ?>
                </select>
                <?php echo p202_setup_feedback($errors, 'status'); ?>
            </div>
            <div class="col-12 col-md-2">
                <button type="submit" class="btn btn-primary">Show</button>
            </div>
        </form>

        <?php if ($page['data'] === [] && $errors === []) { ?>
            <p class="text-body-secondary mb-0"><?php echo $params === []
                ? 'Nothing has been sent yet. A delivery shows up here as soon as it is queued.'
                : 'No delivery matches.'; ?></p>
        <?php } elseif ($page['data'] !== []) { ?>
        <div class="p202-table-wrap">
            <table class="table p202-table" id="outbound-log">
                <thead>
                    <tr><th>Queued</th><th>Sent to</th><th>Event</th><th>Status</th><th class="num">Tries</th><th>Answer</th><th></th></tr>
                </thead>
                <tbody>
                <?php foreach ($page['data'] as $row) { ?>
                    <tr>
                        <td><?php echo p202_setup_e($when($row['created_at'])); ?></td>
                        <td><?php echo p202_setup_e($row['endpoint'] ?? 'deleted'); ?>
                            <div class="form-text"><a href="<?php echo p202_setup_e($base . $channelPages[$row['channel']]); ?>"><?php echo p202_setup_e($channels[$row['channel']]); ?></a></div></td>
                        <td><?php echo p202_setup_e($row['event']); ?>
                            <?php if ($row['conversion_id'] !== null) { ?><div class="form-text">Conversion <?php echo (int) $row['conversion_id']; ?></div><?php } ?>
                            <?php if ($row['channel'] === DeliveryLog::EXPORT) { ?><div class="form-text">Export <?php echo (int) $row['endpoint_id']; ?></div><?php } ?></td>
                        <td><span class="p202-pill<?php echo $pills[$row['status']]; ?>"><?php echo p202_setup_e(ucfirst($row['status'])); ?></span>
                            <?php if ($row['next_attempt_at'] !== null) { ?><div class="form-text">Next try <?php echo p202_setup_e($when($row['next_attempt_at'])); ?></div><?php } ?>
                            <?php if ($row['first_failed_at'] !== null) { ?><div class="form-text">First failed <?php echo p202_setup_e($when($row['first_failed_at'])); ?></div><?php } ?></td>
                        <td class="num"><?php echo (int) $row['attempts']; ?></td>
                        <td><?php echo $row['last_status_code'] === null ? '' : 'HTTP ' . (int) $row['last_status_code'] . ' '; ?><?php echo p202_setup_e(mb_strimwidth((string) $row['reason'], 0, 300, '…', 'UTF-8')); ?></td>
                        <td><?php if ($row['can_replay']) { ?>
                            <form method="post" action="<?php echo p202_setup_e($here); ?>">
                                <?php echo p202_setup_token_field((string) ($_SESSION['token'] ?? '')); ?>
                                <input type="hidden" name="channel" value="<?php echo p202_setup_e($row['channel']); ?>">
                                <input type="hidden" name="delivery_id" value="<?php echo (int) $row['delivery_id']; ?>">
                                <button type="submit" class="btn btn-sm btn-outline-primary">Send again</button>
                            </form>
                        <?php } elseif ($row['replay_note'] !== null) { ?>
                            <div class="form-text"><?php echo p202_setup_e('Not sent again here: ' . $row['replay_note']); ?>.</div>
                        <?php } ?></td>
                    </tr>
                <?php } ?>
                </tbody>
            </table>
        </div>
        <?php if ($page['next_before'] !== null) { ?>
            <a class="btn btn-outline-secondary" href="<?php echo p202_setup_e($self . '?' . http_build_query(['before' => $page['next_before']] + $params)); ?>">Older deliveries</a>
        <?php } ?>
        <?php } ?>
    </div>
</section>

<?php echo p202_setup_script_tag($base); ?>
<?php template_bottom();
