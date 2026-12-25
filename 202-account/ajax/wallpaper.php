<?php

declare(strict_types=1);

// The partner wallpaper of a standalone page (info_top()), as {image, link} or
// null. Those pages show before a sign-in, before an install and while the
// database is down, so this opens no session and no connection.
require_once dirname(__DIR__, 2) . '/202-config/functions.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
echo json_encode(p202_standalone_wallpaper(getWallpaper()), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
