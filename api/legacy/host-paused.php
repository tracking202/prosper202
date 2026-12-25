<?php

declare(strict_types=1);

// Included by v1's and v2's entry files after functions.php: an install its
// host has paused answers every request with that.

require_once dirname(__DIR__, 2) . '/202-config/Install/HostPause.php';
if (\Prosper202\Install\HostPause::isOn(dirname(__DIR__, 2))) {
    require_once __DIR__ . '/functions.php';
    http_response_code(403);
    header('Content-Type: application/json');
    exit(legacy_api_json(['msg' => \Prosper202\Install\HostPause::MESSAGE, 'error' => true, 'status' => 403]));
}
