<?php

declare(strict_types=1);

// What another host puts on a standalone page (info_top()): the wallpaper, or
// null, and the sign-in page's ad, or ''. Those pages show before a sign-in,
// before an install and while the database is down, so this opens no session
// and no connection.
require_once dirname(__DIR__, 2) . '/202-config/functions.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
$answer = getWallpaper();
echo json_encode([
    'wallpaper' => \Prosper202\User\SignInAds::wallpaper($answer),
    'ad' => p202_sign_in_banner($answer),
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
