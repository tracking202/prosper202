<?php

declare(strict_types=1);

include_once(substr(__DIR__, 0, -18) . '/202-config/connect.php');

AUTH::require_user();

// The log is Setup's; the Shopify refunds above it are also shown to the
// role that runs the Shopify connection (RefundAccess), and to that role
// alone they are the whole page.
$hasPermission = static fn (string $permission): bool => $userObj->hasPermission($permission);
$seesLog = $hasPermission('access_to_setup_section');
if (!\Prosper202\PaymentNotification\Shopify\RefundAccess::maySee($hasPermission)) {
    header('location: ' . get_absolute_url() . 'tracking202/');
    die();
}

require_once __DIR__ . '/_includes/setup_ui.php';
require_once dirname(__DIR__, 2) . '/202-config/functions-ui-overview.php';

use Api\V3\Controllers\InboundLogController;
use Api\V3\Exception\ValidationException;
use Prosper202\Conversion\PostbackQueue\PostbackQueue;
use Prosper202\Http\PostedId;
use Prosper202\InboundLog\InboundLog;
use Prosper202\InboundLog\InboundReplay;
use Prosper202\Integrations\Manifest;
use Prosper202\Integrations\Registry;
use Prosper202\PaymentNotification\InboundRequest;
use Prosper202\PaymentNotification\OutcomeKind;
use Prosper202\PaymentNotification\Shopify\RefundAccess;
use Prosper202\PaymentNotification\Shopify\RefundsToSettle;
use Prosper202\PaymentNotification\Shopify\ShopifyWebhookSecret;
use Prosper202\PaymentNotification\Shopify\WebhookStatus;

/*
 * Setup › Inbound Log: the postbacks, pixels and payment notifications this
 * install answered for the account, newest first, and why each one that
 * recorded nothing was refused. The same list as GET
 * /api/v3/conversions/inbound-log; secrets and visitor details are never kept.
 * A refused postback or pixel can be recorded from its row (InboundReplay) by a
 * role that may also record conversions under Update.
 * Above it, the Shopify refunds that are not recorded while their order's
 * sale is (RefundsToSettle), each with a form to record or close it for a
 * role RefundAccess lets settle them, as the API asks.
 */

$userId = (int) $_SESSION['user_id'];
$base = get_absolute_url();
$self = $base . 'tracking202/setup/inbound_log.php';
$shopifyCard = $base . '202-account/api-integrations.php#shopify';
$seesUnattributed = $seesLog && $userObj->hasPermission('add_users');
// Recording writes a conversion: the Update section's permission, beside this page's (Setup).
$mayRecord = $seesLog && $userObj->hasPermission('access_to_update_section');
$recorded = null;
// "Record it now" names a row of the log (inbound_id) and answers on this page; the refunds desk below redirects.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && array_key_exists('inbound_id', $_POST)) {
    $inboundId = PostedId::read($_POST['inbound_id'] ?? null);
    if (!AUTH::check_csrf_token()) {
        $recorded = ['status' => 'refused', 'message' => 'That was not recorded: the page had expired. Reload it and try again.'];
    } elseif (!$mayRecord) {
        $recorded = ['status' => 'refused', 'message' => 'Your role may not record conversions, so nothing was recorded.'];
    } elseif ($inboundId === null) {
        $recorded = ['status' => 'refused', 'message' => 'That is not a request of this log, so nothing was recorded.'];
    } else {
        $recorded = (new InboundReplay($db))->replay($userId, $inboundId);
    }
}

$canSettle = RefundAccess::maySettle($hasPermission);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? null) === 'retry_postbacks') {
    if (!AUTH::check_csrf_token()) {
        $flash = ['bad', 'That form has expired. Reload the page and try again; nothing was changed.'];
    } elseif (!$mayRecord) {
        $flash = ['bad', 'Your role may not record conversions, so nothing was changed.'];
    } else {
        try {
            $again = (new PostbackQueue(new \Prosper202\Database\Connection($db)))->retry($userId, null, time());
            $flash = [$again > 0 ? 'ok' : 'info', PostbackQueue::retryMessage($again)];
        } catch (\Throwable $e) {
            error_log(p202UncaughtLogLine('Setup › Inbound Log: the failed postbacks could not be tried again', $e));
            $flash = ['bad', 'That could not be done just now, and nothing was changed. If it keeps failing, the server\'s error log says why.'];
        }
    }
    $_SESSION['p202_inbound_log_flash'] = $flash;
    header('location: ' . $self);
    die();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !array_key_exists('inbound_id', $_POST)) {
    $flash = ['bad', 'That form has expired. Reload the page and try again; nothing was changed.'];
    if (!$canSettle) {
        $flash = ['bad', 'Your role cannot record or close a refund: that needs Account › API Integrations,'
            . ' or the Update section beside Setup. Nothing was changed.'];
    } elseif (AUTH::check_csrf_token()) {
        $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
        $refundId = PostedId::read($_POST['refund_id'] ?? null);
        $flash = ['bad', 'That is not a refund this page lists; nothing was changed.'];
        try {
            $desk = new RefundsToSettle($db);
            if ($refundId !== null && $action === 'record_refund') {
                $postedClick = $_POST['click_id'] ?? null;
                $amount = is_string($_POST['amount'] ?? null) ? trim($_POST['amount']) : '';
                $outcome = $desk->takeBack(
                    $userId,
                    (string) $refundId,
                    $amount,
                    $postedClick === null || $postedClick === '' ? null : PostedId::read($postedClick),
                    new InboundRequest('POST', '', [], '', '', 'Prosper202 Setup › Inbound Log'),
                    RefundsToSettle::THE_PAGE,
                    is_string($_POST['currency'] ?? null) && $_POST['currency'] !== '' ? $_POST['currency'] : null
                );
                $refundRecorded = in_array($outcome->kind, [OutcomeKind::REVERSED, OutcomeKind::DUPLICATE], true);
                $flash = [$refundRecorded ? 'ok' : 'bad', 'Refund ' . $refundId . ': ' . $outcome->message];
            } elseif ($refundId !== null && $action === 'close_refund') {
                $flash = $desk->close($userId, (string) $refundId)
                    ? ['ok', 'Refund ' . $refundId . ' was closed with nothing recorded.']
                    : ['bad', $desk->closeRefusal($userId, (string) $refundId)
                        ?? 'Refund ' . $refundId . ' was recorded or closed already; nothing was changed.'];
            }
        } catch (\Throwable $e) {
            error_log(p202UncaughtLogLine('Setup › Inbound Log: a Shopify refund could not be settled', $e));
            $flash = ['bad', 'That could not be done just now, and the refund is still listed. If it keeps failing,'
                . ' the server\'s error log says why.'];
        }
    }
    $_SESSION['p202_inbound_log_flash'] = $flash;
    header('location: ' . $self . '#shopify-refunds');
    die();
}
$flash = $_SESSION['p202_inbound_log_flash'] ?? null;
unset($_SESSION['p202_inbound_log_flash']);

$params = array_intersect_key($_GET, array_flip(['outcome', 'endpoint', 'search', 'click_id', 'postback_id', 'before']));
$params = array_filter($params, static fn (mixed $v): bool => is_string($v) && $v !== '');
$rows = [];
$errors = [];
$limit = 100;
// A role that sees only the refunds is shown no log.
if ($seesLog) {
    try {
        $filters = InboundLogController::filters($params);
        // An account that stores a Shopify secret sees the webhooks no secret verified: one may be its own.
        $storesSecret = ShopifyWebhookSecret::accountStores(new \Prosper202\Database\Connection($db), $userId);
        $rows = (new InboundLog($db))->list($userId, $seesUnattributed, $filters, $limit, $storesSecret);
    } catch (ValidationException $e) {
        $errors = $e->getFieldErrors();
    } catch (\Throwable $e) {
        error_log(p202UncaughtLogLine('Setup › Inbound Log: the log could not be read', $e));
        $errors['log'] = 'The log could not be read just now. If it keeps failing, the server\'s error log says why'
            . ' (an upgrade may be pending).';
    }
}
$toSettle = ['refunds' => [], 'more' => false, 'transaction_webhook_seen' => true, 'account_currency' => ''];
try {
    $toSettle = (new RefundsToSettle($db))->list($userId);
} catch (\Throwable $e) {
    error_log(p202UncaughtLogLine('Setup › Inbound Log: the Shopify refunds could not be read', $e));
    $errors['shopify_refunds'] = 'The Shopify refunds that are not recorded could not be read just now. If it keeps'
        . ' failing, the server\'s error log says why (an upgrade may be pending).';
}
$postbacks = ['waiting' => 0, 'failed' => 0, 'oldest_waiting_at' => null, 'failed_receipts' => []];
if ($seesLog) {
    try {
        $postbacks = (new PostbackQueue(new \Prosper202\Database\Connection($db)))->status($userId, 1);
    } catch (\Throwable $e) {
        // The log says what each request got; an upgrade that is pending has no queue.
        error_log(p202UncaughtLogLine('Setup › Inbound Log: the waiting postbacks could not be read', $e));
    }
}
// What an edge accepted from the network and nothing recorded: listed only when there is any.
$undelivered = ['rows' => [], 'complete' => true];
if ($seesLog) {
    try {
        $undelivered = (new InboundLog($db))->undelivered($userId, $seesUnattributed, $limit, time());
    } catch (\Throwable $e) {
        error_log(p202UncaughtLogLine('Setup › Inbound Log: the conversions the edge accepted could not be read', $e));
        $errors['undelivered'] = 'The conversions your edge accepted and this install did not record could not be read just'
            . ' now. If it keeps failing, the server\'s error log says why (an upgrade may be pending).';
    }
}
$older = count($rows) === $limit ? (int) $rows[$limit - 1]['inbound_id'] : null;

$endpointLabels = [
    'pb' => 'Postback (pb.php)',
    'gpb' => 'Global postback (gpb.php)',
    'px' => 'Pixel (px.php)',
    'gpx' => 'Global pixel (gpx.php)',
    'upx' => 'Universal pixel (upx.php)',
] + array_map(
    static fn (Manifest $m): string => $m->name . ' ' . $m->inbound?->noun,
    Registry::inbound()
);
$outcomeChoices = ['' => 'Everything', 'refused' => 'Refused or nothing recorded', 'accepted' => 'Accepted'];
$endpointChoices = ['' => 'Every endpoint'] + $endpointLabels;
$when = static fn (int $ts): string => date('Y-m-d H:i:s', $ts);
// What a postback or pixel carried to say who sent it.
$carried = ['none' => 'carried no token', 'invalid' => 'carried a wrong token or signature', 'token' => 'carried your token',
    'signed' => 'signed'];
// The account's destinations, which the question before recording warns about when the request is too old for one.
$destinations = [];
try {
    $destinations = (new \Prosper202\Destinations\DestinationStore(new \Prosper202\Database\Connection($db)))->list($userId);
} catch (\Throwable $e) {
    error_log('Setup › Inbound Log: the destinations could not be read for the record question: ' . $e->getMessage());
}
// A row's click, as the destinations judge it, read only when a switched-on destination could refuse one for its age.
$switchedOn = array_filter($destinations, static fn (array $d): bool => ($d['enabled'] ?? false) === true);
// Whether the sale a reversal or a negative amount names is on file, so the question says what becomes of it.
$saleFor = static function (array $row) use ($db, $userId): ?bool {
    $plan = InboundReplay::plan($row);
    $click = InboundReplay::clickOf($row);
    $takesBack = $plan !== null && ($plan['reversal'] || ($plan['amount'] !== null && (float) $plan['amount'] < 0));
    if (!$takesBack || $click === null || $plan['transaction'] === '') {
        return null;
    }
    try {
        return (new InboundReplay($db))->saleOnFile($userId, $click, $plan['transaction']);
    } catch (\Throwable $e) {
        error_log('Setup › Inbound Log: the sale of request ' . (int) $row['inbound_id'] . ' could not be read: ' . $e->getMessage());

        return null;
    }
};
$clickFor = static function (array $row) use ($db, $userId, $switchedOn): ?array {
    if ($switchedOn === []) {
        return null;
    }
    try {
        return (new InboundReplay($db))->clickFacts($userId, $row);
    } catch (\Throwable $e) {
        error_log('Setup › Inbound Log: the click of request ' . (int) $row['inbound_id'] . ' could not be read: ' . $e->getMessage());

        return null;
    }
};

AUTH::set_timezone($_SESSION['user_timezone'] ?? date_default_timezone_get());
template_top('Inbound Log');
?>

<?php if (!$seesLog) { ?>
<div class="p202-page-header">
    <div class="p202-page-header__icon"><i class="bi bi-bag"></i></div>
    <div class="p202-page-header__text">
        <h1 class="p202-page-header__title">Shopify refunds</h1>
        <p class="p202-page-header__desc">The Shopify refunds not recorded while their order’s sale is, from your
            <a href="<?php echo p202_setup_e($shopifyCard); ?>">Shopify connection</a>.
            The rest of the Inbound Log is in the Setup section.</p>
    </div>
</div>
<?php } else { ?>
<div class="p202-page-header">
    <div class="p202-page-header__icon"><i class="bi bi-inbox"></i></div>
    <div class="p202-page-header__text">
        <h1 class="p202-page-header__title">Inbound Log</h1>
        <p class="p202-page-header__desc">Every postback, pixel and payment notification this install answered, and why one that recorded nothing was refused. The newest <?php echo number_format(InboundLog::KEEP_PER_ACCOUNT); ?> that recorded something are kept, and the newest <?php echo number_format(InboundLog::KEEP_REFUSED); ?> others; signatures, keys, addresses and buyers' details never are.</p>
    </div>
</div>
<?php } ?>

<?php
if ($recorded !== null) {
    echo p202_flash(match ($recorded['status']) {
        'recorded' => 'ok',
        'duplicate', 'already_recorded', 'in_progress' => 'info',
        default => 'bad',
    }, $recorded['message']);
}
echo p202_setup_error_flashes($errors, ['outcome', 'endpoint', 'search', 'before']);
if ($postbacks['waiting'] > 0) {
    $waited = time() - (int) $postbacks['oldest_waiting_at'];
    echo p202_flash($waited > 600 ? 'bad' : 'info', $postbacks['waiting'] . ($postbacks['waiting'] === 1 ? ' postback is' : ' postbacks are')
        . ' answered and not recorded yet, the oldest from ' . $when((int) $postbacks['oldest_waiting_at']) . '.'
        . ($waited > 600 ? ' That is longer than it should take: check that the cron job runs (Account › Settings).' : ''));
}
if ($postbacks['failed'] > 0) { ?>
<div class="alert alert-danger p202-flash" role="alert">
    <i class="bi bi-exclamation-triangle"></i>
    <div class="p202-flash__body">
        <?php echo p202_setup_e($postbacks['failed'] . ($postbacks['failed'] === 1 ? ' postback was' : ' postbacks were')
            . ' answered and could not be recorded. The last: click ' . ($postbacks['failed_receipts'][0]['click_id'] ?? '?') . ', '
            . ($postbacks['failed_receipts'][0]['error'] ?? '')); ?>
        <?php if ($mayRecord) { ?>
        <form method="post" action="<?php echo p202_setup_e($self); ?>">
            <?php echo p202_setup_token_field((string) ($_SESSION['token'] ?? '')); ?>
            <input type="hidden" name="action" value="retry_postbacks">
            <button type="submit" class="btn btn-sm btn-outline-danger">Try again</button>
        </form>
        <?php } ?>
    </div>
</div>
<?php }
if (isset($filters['click_id'])) {
    echo '<div class="alert alert-info p202-flash" role="status"><i class="bi bi-info-circle"></i><div class="p202-flash__body">'
        . p202_setup_e('Showing the requests for click ' . $filters['click_id'] . '.')
        . ' <a class="alert-link" href="' . p202_setup_e($self) . '">Show every request</a></div></div>';
}
if (isset($filters['postback_id'])) {
    echo '<div class="alert alert-info p202-flash" role="status"><i class="bi bi-info-circle"></i><div class="p202-flash__body">'
        . p202_setup_e('Showing the requests that named ' . ($rows === [] ? 'saved postback ' . $filters['postback_id'] : (string) $rows[0]['postback']['name']) . '.')
        . ' <a class="alert-link" href="' . p202_setup_e($self) . '">Show every request</a></div></div>';
}
if (is_array($flash) && is_string($flash[0] ?? null) && is_string($flash[1] ?? null)) {
    echo p202_flash($flash[0], $flash[1]);
}
if ($seesUnattributed) {
    echo p202_flash('info', 'As an admin you also see the requests no account could be found for (an unknown campaign, a signature no stored key verifies); they show "—" as the account.');
} elseif (array_filter($rows, static fn (array $row): bool => $row['user_id'] === null) !== []) {
    echo p202_flash('info', 'The Shopify webhooks no stored secret verified are listed too, as account "—". One may be from your store, or from another store pointed at this install: if your orders are not arriving, the secret saved under Account › API integrations › Shopify is not the one Shopify signs with.');
}
?>

<?php if ($toSettle['refunds'] !== []) {
    $waiting = count(array_filter($toSettle['refunds'], static fn (array $r): bool => $r['waiting']));
    $stale = count(array_filter($toSettle['refunds'], static fn (array $r): bool => $r['stale']));
    $token = (string) ($_SESSION['token'] ?? '');
    ?>
<section class="p202-panel mb-4" id="shopify-refunds">
    <div class="p202-panel__head">
        <h2 class="p202-panel__title">Shopify refunds not recorded</h2>
        <span class="p202-pill p202-pill--warn"><?php echo count($toSettle['refunds']) . ($toSettle['more'] ? '+' : ''); ?></span>
    </div>
    <div class="p202-panel__body">
        <p class="text-body-secondary">Each of these refunds is still counted in its order’s sale. A waiting refund is recorded when Shopify says its transaction settled; a refused one is not tried again. Check each in Shopify, then record what it returned, or close it if no money went back.</p>
        <?php
        if ($stale > 0 && !$toSettle['transaction_webhook_seen']) {
            echo p202_flash('warn', 'Shopify’s Transaction creation webhook has never arrived for this account, and ' . ($stale === 1 ? 'a refund has' : $stale . ' refunds have') . ' waited more than a day. Without that webhook a refund that starts as pending is never settled here: in Shopify, under Settings › Notifications › Webhooks, add Transaction creation to the same URL as your order webhooks, and record the waiting refunds below.');
        } elseif ($stale > 0) {
            echo p202_flash('warn', ($stale === 1 ? 'A refund has' : $stale . ' refunds have') . ' waited more than a day for Shopify to say the transaction settled. Check ' . ($stale === 1 ? 'it' : 'them') . ' in Shopify and record or close ' . ($stale === 1 ? 'it' : 'them') . ' below.');
        }
        if ($toSettle['more']) {
            echo p202_flash('info', 'The oldest ' . RefundsToSettle::LIMIT . ' are listed; the rest show as these are settled.');
        }
        ?>
        <div class="p202-table-wrap">
            <table class="table p202-table" id="shopify-refunds-table">
                <thead>
                    <tr><th>Refunded</th><th>Order</th><th>Refund</th><th class="num">Refund states</th><th>Why it is not recorded</th><th>Settle</th></tr>
                </thead>
                <tbody>
                <?php foreach ($toSettle['refunds'] as $refund) {
                    $formId = 'refund-' . $refund['refund_id'];
                    ?>
                    <tr class="<?php echo $refund['stale'] || !$refund['waiting'] ? 'table-warning' : ''; ?>">
                        <td><?php echo $refund['occurred_at'] > 0 ? p202_setup_e($when($refund['occurred_at']) . ' (' . WebhookStatus::ago($refund['occurred_at']) . ')') : '—'; ?></td>
                        <td><?php echo p202_setup_e($refund['order_id']); ?></td>
                        <td><?php echo p202_setup_e($refund['refund_id']); ?></td>
                        <td class="num"><?php echo p202_setup_e(trim($refund['amount'] . ' ' . $refund['currency'])); ?></td>
                        <td><?php echo p202_setup_e($refund['waiting'] ? 'Waiting for Shopify to say its transaction settled.' : $refund['reason']); ?><?php
                            if ($refund['other_currency']) {
                                echo ' <strong>' . p202_setup_e('Stated in ' . $refund['currency'] . ': enter what it returned in ' . $refund['amount_currency'] . '.') . '</strong>';
                            } ?></td>
                        <td>
                            <?php if (!$canSettle) { ?>
                                <span class="text-body-secondary">Recording needs access to the Update section,
                                    or to Account › API Integrations.</span>
                            <?php } else { ?>
                            <form method="post" action="<?php echo p202_setup_e($self); ?>" class="d-flex flex-wrap gap-2 align-items-center mb-2" id="<?php echo p202_setup_e($formId); ?>">
                                <?php echo p202_setup_token_field($token); ?>
                                <input type="hidden" name="action" value="record_refund">
                                <input type="hidden" name="refund_id" value="<?php echo p202_setup_e($refund['refund_id']); ?>">
                                <input type="text" inputmode="decimal" class="form-control form-control-sm w-auto" name="amount" size="9" required
                                    aria-label="Amount refunded, in <?php echo p202_setup_e($refund['amount_currency']); ?>" title="Amount refunded, in <?php echo p202_setup_e($refund['amount_currency']); ?>"
                                    value="<?php echo p202_setup_e($refund['amount'] === '0' || $refund['other_currency'] ? '' : $refund['amount']); ?>">
                                <span class="text-body-secondary"><?php echo p202_setup_e($refund['amount_currency']); ?></span>
                                <?php if ($refund['other_currency']) { ?>
                                    <?php // The amount typed is the operator's own conversion, never Shopify's figure. ?>
                                    <input type="hidden" name="currency" value="<?php echo p202_setup_e($refund['amount_currency']); ?>">
                                <?php } ?>
                                <?php if (count($refund['clicks']) > 1) { ?>
                                    <select class="form-select form-select-sm w-auto" name="click_id" required aria-label="The click this refund takes back from">
                                        <option value="">Click…</option>
                                        <?php foreach ($refund['clicks'] as $click) { ?>
                                            <option value="<?php echo (int) $click; ?>">click <?php echo (int) $click; ?></option>
                                        <?php } ?>
                                    </select>
                                <?php } ?>
                                <button type="submit" class="btn btn-primary btn-sm">Record refund</button>
                            </form>
                            <form method="post" action="<?php echo p202_setup_e($self); ?>" class="d-inline"
                                data-p202-confirm="Close refund <?php echo p202_setup_e($refund['refund_id']); ?> with nothing recorded? Its amount stays counted in the sale.">
                                <?php echo p202_setup_token_field($token); ?>
                                <input type="hidden" name="action" value="close_refund">
                                <input type="hidden" name="refund_id" value="<?php echo p202_setup_e($refund['refund_id']); ?>">
                                <button type="submit" class="btn btn-outline-secondary btn-sm">Close, no money returned</button>
                            </form>
                            <?php } ?>
                        </td>
                    </tr>
                <?php } ?>
                </tbody>
            </table>
        </div>
        <p class="form-text mb-0">The amount is in the currency its sale was recorded in: your account’s<?php echo $toSettle['account_currency'] !== '' ? ' (' . p202_setup_e($toSettle['account_currency']) . ')' : ''; ?>, unless the sale was recorded before you changed it. It is taken from the order’s sale, at most what is left of it. Prosper202 does not convert a refund stated in another currency.</p>
    </div>
</section>
<?php } elseif (!$seesLog && !isset($errors['shopify_refunds'])) { ?>
<div class="p202-empty" id="shopify-refunds">
    <i class="bi bi-check-circle p202-empty__icon"></i>
    <strong class="p202-empty__title">No Shopify refund is waiting to be recorded</strong>
    <div>Each refund Shopify reports is recorded as it settles. One that cannot be is listed here to record or
        close.</div>
    <div class="p202-empty__action">
        <a class="btn btn-outline-secondary btn-sm" href="<?php echo p202_setup_e($shopifyCard); ?>">Back to Shopify</a>
    </div>
</div>
<?php } ?>

<?php if ($undelivered['rows'] !== []) { ?>
<section class="p202-panel mb-4" id="undelivered">
    <div class="p202-panel__head">
        <h2 class="p202-panel__title">Accepted by your edge, not recorded here</h2>
        <span class="p202-pill p202-pill--warn"><?php echo count($undelivered['rows']) . (count($undelivered['rows']) === $limit ? '+' : ''); ?></span>
    </div>
    <div class="p202-panel__body">
        <p class="text-body-secondary">Your edge told the network it accepted each of these, so the network’s own log shows no error. This install then recorded nothing for it.<?php echo $undelivered['complete'] ? '' : ' More came this week than the log keeps, so some may be missing.'; ?></p>
        <div class="p202-table-wrap">
            <table class="table p202-table" id="undelivered-table">
                <thead>
                    <tr><th>Accepted</th><th>Endpoint</th><th>Why it is not recorded</th><th class="num">Click</th><th>Transaction</th><th>Request</th></tr>
                </thead>
                <tbody>
                <?php foreach ($undelivered['rows'] as $row) { ?>
                    <tr>
                        <td><?php echo p202_setup_e($when((int) $row['edge']['accepted_at'])); ?></td>
                        <td><?php echo p202_setup_e($endpointLabels[$row['endpoint']] ?? $row['endpoint']); ?><?php echo $row['user_id'] === null ? ' <span class="text-body-secondary">(account —)</span>' : ''; ?></td>
                        <td><?php echo p202_setup_e((string) $row['reason']); ?></td>
                        <td class="num"><?php echo p202_setup_e((string) $row['click_id']); ?></td>
                        <td><?php echo p202_setup_e((string) $row['transaction_id']); ?></td>
                        <td><a href="<?php echo p202_setup_e($base . InboundLogController::logPage((int) $row['inbound_id'])); ?>">See the request</a></td>
                    </tr>
                <?php } ?>
                </tbody>
            </table>
        </div>
    </div>
</section>
<?php } ?>

<?php if ($seesLog) { ?>
<section class="p202-panel">
    <div class="p202-panel__body">
        <form method="get" action="<?php echo p202_setup_e($self); ?>" class="row g-2 align-items-end mb-3">
            <div class="col-12 col-md-3">
                <label class="form-label" for="outcome">Show</label>
                <select class="form-select<?php echo p202_setup_invalid($errors, 'outcome'); ?>" id="outcome" name="outcome">
                    <?php echo p202_setup_options($outcomeChoices, (string) ($params['outcome'] ?? '')); ?>
                </select>
                <?php echo p202_setup_feedback($errors, 'outcome'); ?>
            </div>
            <div class="col-12 col-md-3">
                <label class="form-label" for="endpoint">Endpoint</label>
                <select class="form-select<?php echo p202_setup_invalid($errors, 'endpoint'); ?>" id="endpoint" name="endpoint">
                    <?php echo p202_setup_options($endpointChoices, (string) ($params['endpoint'] ?? '')); ?>
                </select>
                <?php echo p202_setup_feedback($errors, 'endpoint'); ?>
            </div>
            <div class="col-12 col-md-4">
                <label class="form-label" for="search">Subid or transaction id</label>
                <input type="search" class="form-control<?php echo p202_setup_invalid($errors, 'search'); ?>" id="search" name="search"
                    value="<?php echo p202_setup_e((string) ($params['search'] ?? '')); ?>" placeholder="The whole id" autocomplete="off">
                <?php echo p202_setup_feedback($errors, 'search'); ?>
            </div>
            <div class="col-12 col-md-2">
                <button type="submit" class="btn btn-primary">Show</button>
            </div>
        </form>

        <?php if ($rows === [] && $errors === []) { ?>
            <p class="text-body-secondary mb-0"><?php echo $params === []
                ? 'Nothing here yet. A postback, pixel or payment notification shows up here as soon as it arrives.'
                : 'No request the log still holds matches. A search finds a subid, conversion id or transaction id given whole.'; ?></p>
        <?php } elseif ($rows !== []) { ?>
        <div class="p202-table-wrap">
            <table class="table p202-table" id="inbound-log">
                <thead>
                    <tr><th>Time</th><th>Endpoint</th><th class="num">Status</th><th>Outcome</th><th>Why</th><th class="num">Click</th><th class="num">Conversion</th><th>Request</th></tr>
                </thead>
                <tbody>
                <?php foreach ($rows as $row) {
                    $fields = $row['fields'];
                    $fieldsText = is_array($fields) ? (string) json_encode($fields, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : '';
                    $fix = $row['fix'];
                    ?>
                    <tr class="<?php echo $row['accepted'] ? '' : 'table-warning'; ?>">
                        <td id="request-<?php echo (int) $row['inbound_id']; ?>"><?php echo p202_setup_e($when((int) $row['received_at'])); ?></td>
                        <td><?php echo p202_setup_e($endpointLabels[$row['endpoint']] ?? $row['endpoint']); ?><?php echo $row['user_id'] === null ? ' <span class="text-body-secondary">(account —)</span>' : ''; ?>
                            <?php if ($row['postback'] !== null) { ?><div class="form-text" data-inbound-postback="<?php echo (int) $row['postback']['postback_id']; ?>"><?php
                                echo $row['postback']['postback_id'] === null ? 'on a saved postback that is not yours'
                                    : p202_setup_e('on ' . $row['postback']['name'] . ($row['postback']['deleted'] ? ' (deleted)' : '')); ?></div><?php } ?></td>
                        <td class="num"><?php echo (int) $row['http_status']; ?></td>
                        <td><?php echo p202_setup_e(str_replace('_', ' ', (string) $row['outcome'])); ?>
                            <?php if ($row['auth'] !== null) { ?><div class="form-text"><?php echo p202_setup_e($carried[$row['auth']] ?? $row['auth']); ?></div><?php } ?></td>
                        <td><?php echo p202_setup_e((string) $row['reason']); ?>
                            <?php if ($fix !== null) { ?>
                                <div class="form-text"><?php echo p202_setup_e($fix['text']); ?>
                                    <?php if ($fix['page'] !== null) { ?><a href="<?php echo p202_setup_e($base . $fix['page']); ?>"><?php echo p202_setup_e((string) $fix['label']); ?></a><?php } ?></div>
                            <?php } ?>
                            <?php if ($row['recorded_later_at'] !== null) { ?>
                                <div class="form-text">Recorded from this log on <?php echo p202_setup_e($when((int) $row['recorded_later_at'])); ?>.</div>
                            <?php } elseif ($mayRecord && $row['can_record'] && $row['user_id'] === $userId) { ?>
                                <form method="post" action="<?php echo p202_setup_e($self . ($params === [] ? '' : '?' . http_build_query($params))); ?>" class="mt-1"
                                    data-p202-confirm="<?php echo p202_setup_e(InboundReplay::question($row, $destinations, time(), $clickFor($row), $saleFor($row))); ?>">
                                    <?php echo p202_setup_token_field((string) ($_SESSION['token'] ?? '')); ?>
                                    <input type="hidden" name="inbound_id" value="<?php echo (int) $row['inbound_id']; ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-primary">Record it now</button>
                                </form>
                            <?php } ?></td>
                        <td class="num"><?php echo $row['click_id'] === null || $row['user_id'] !== $userId ? p202_setup_e((string) $row['click_id']) : p202_click_breakdown_button($base, (int) $row['click_id']); ?></td>
                        <td class="num"><?php echo $row['conversion_id'] === null ? '' : p202_setup_e((string) $row['conversion_id']); ?></td>
                        <td><?php if ($fieldsText !== '') { ?><details><summary>fields</summary><pre class="mb-0 small"><?php echo p202_setup_e($fieldsText); ?></pre></details><?php } ?></td>
                    </tr>
                <?php } ?>
                </tbody>
            </table>
        </div>
        <?php if ($older !== null) { ?>
            <a class="btn btn-outline-secondary" href="<?php echo p202_setup_e($self . '?' . http_build_query(['before' => $older] + array_diff_key($params, ['before' => true]))); ?>">Older requests</a>
        <?php } ?>
        <?php } ?>
    </div>
</section>
<?php } ?>

<?php echo $seesLog ? p202_click_breakdown_modal($base) : ''; ?>
<?php echo p202_setup_script_tag($base); ?>
<?php template_bottom();
