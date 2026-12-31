<?php

declare(strict_types=1);

/**
 * The page around an extension's page: it holds one sandboxed iframe of the
 * extension's own origin and the bridge to it (202-js/p202-extension-frame.js).
 * GET draws it; POST, with the session's form token, answers a new slot
 * token. The session and its token stay on this side of the bridge.
 */

use Prosper202\Click\TrackingBaseUrl;
use Prosper202\Database\Connection;
use Prosper202\Extension\ExtensionStore;
use Prosper202\Extension\SlotToken;
use Prosper202\Extension\UiSlots;

include_once dirname(__DIR__) . '/202-config/connect.php';
require_once dirname(__DIR__) . '/202-config/functions-extensions-ui.php';

AUTH::require_user();

$asked = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' ? $_POST : $_GET;
$text = static fn (string $key): string => is_string($asked[$key] ?? null) ? $asked[$key] : '';
$userId = (int) $_SESSION['user_id'];

$refusal = null;
$slot = null;
foreach (p202_extension_slots($text('slot')) as $one) {
    if ($one['extension'] === $text('extension')) {
        $slot = $one;
    }
}
if ($slot === null) {
    $refusal = 'This extension is not active, or has no page here.';
} else {
    $why = UiSlots::hostRefusal($slot['origin'], (string) parse_url(TrackingBaseUrl::forRequest($_SERVER), PHP_URL_HOST));
    if ($why !== null) {
        $refusal = 'This extension cannot be shown: ' . $why . '.';
    }
}

// The campaign a campaign.sidebar page is about, when it is this account's.
$context = [];
if ($refusal === null && $slot !== null && $slot['slot'] === 'campaign.sidebar') {
    $conn = new Connection($db);
    $campaignId = $text('campaign_id');
    $owned = null;
    if (preg_match('/^[1-9][0-9]{0,8}$/D', $campaignId) === 1) {
        $stmt = $conn->prepareRead('SELECT aff_campaign_id FROM 202_aff_campaigns WHERE aff_campaign_id = ? AND user_id = ? LIMIT 1');
        $conn->bind($stmt, 'ii', [(int) $campaignId, $userId]);
        $owned = $conn->fetchOne($stmt);
    }
    if ($owned === null) {
        $refusal = 'This campaign was not found on this account.';
    } else {
        $context['campaign_id'] = (int) $owned['aff_campaign_id'];
    }
}

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    if (!AUTH::check_csrf_token()) {
        http_response_code(403);
        echo json_encode(['error' => 'This page expired. Reload it.'], JSON_THROW_ON_ERROR);
        exit;
    }
    $secret = $refusal === null && $slot !== null
        ? (new ExtensionStore(new Connection($db)))->signingSecret($userId, $slot['installation_id'])
        : null;
    if ($slot === null || $secret === null) {
        http_response_code(404);
        echo json_encode(['error' => $refusal ?? 'This extension has no credentials.'], JSON_THROW_ON_ERROR);
        exit;
    }
    $now = time();
    echo json_encode([
        'token' => SlotToken::mint($secret, [
            'extension' => $slot['extension'],
            'installation_id' => $slot['installation_id'],
            'account_id' => $userId,
            'slot' => $slot['slot'],
            'slot_version' => $slot['version'],
            'context' => $context,
        ], $now),
        'expires_at' => $now + SlotToken::SECONDS,
    ], JSON_THROW_ON_ERROR);
    exit;
}

header('Content-Type: text/html; charset=utf-8');
header('Referrer-Policy: no-referrer');
header('Content-Security-Policy: ' . UiSlots::policy($refusal === null && $slot !== null ? $slot['origin'] : null));
if ($refusal !== null) {
    http_response_code(404);
}
$e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
$base = get_absolute_url();
?><!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title><?php echo $e($slot['title'] ?? 'Extension'); ?></title>
    <link rel="stylesheet" href="<?php echo $e(p202_own_asset_url('202-css/p202-components.css', $base)); ?>">
</head>
<body class="p202-extension-page">
<?php if ($refusal !== null || $slot === null) { ?>
    <p class="p202-extension-page__note" role="alert"><?php echo $e((string) $refusal); ?></p>
<?php } else { ?>
    <p class="p202-extension-page__note" id="p202-extension-note" role="status" hidden></p>
    <iframe id="p202-extension" class="p202-extension-page__frame" title="<?php echo $e($slot['title']); ?>"
        sandbox="allow-scripts allow-forms allow-same-origin" referrerpolicy="no-referrer"
        data-src="<?php echo $e($slot['origin'] . $slot['path']); ?>"
        data-origin="<?php echo $e($slot['origin']); ?>"
        data-extension="<?php echo $e($slot['extension']); ?>"
        data-slot="<?php echo $e($slot['slot']); ?>"
        data-slot-version="<?php echo (int) $slot['version']; ?>"
        data-campaign-id="<?php echo $e((string) ($context['campaign_id'] ?? '')); ?>"
        data-token="<?php echo $e((string) ($_SESSION['token'] ?? '')); ?>"></iframe>
    <script src="<?php echo $e(p202_own_asset_url('202-js/p202-extension-frame.js', $base)); ?>"></script>
<?php } ?>
</body>
</html>
