<?php

declare(strict_types=1);

include_once(str_repeat('../', 2) . '202-config/connect.php');

/*
 * Home's Special offers, after asking the ads host for them if they are due:
 * the panel as HTML (empty when there is none to show). POST only, since it
 * records the attempt. Nobody whose ad settings hide offers causes a request.
 */
AUTH::require_user();
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit;
}
if (!AUTH::check_csrf_token()) {
    http_response_code(403);
    die('Invalid token');
}
$accountId = (int) $_SESSION['user_id'];
$userId = (int) ($_SESSION['user_own_id'] ?? $accountId);
$token = (string) ($_SESSION['token'] ?? '');
session_write_close();
try {
    $offers = new \Prosper202\Home\HomeOffers(new \Prosper202\Home\OfferStore(new \Prosper202\Database\Connection($db)));
    $offers->refresh(TRACKING202_ADS_URL, $accountId, time());
    echo \Prosper202\Home\OfferPanel::html($offers->shown($accountId, $userId, time())['offer'], get_absolute_url(), $token);
} catch (\Throwable $e) {
    error_log('Home offers could not be read: ' . $e->getMessage());
    http_response_code(500);
}
