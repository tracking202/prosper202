<?php

declare(strict_types=1);
include_once(str_repeat('../', 2) . '202-config/connect.php');

AUTH::require_user();
AUTH::require_permissions('access_to_setup_section');

// Home's "Get started" as it is now; the page asks again while it is open.
$userId = (int) $_SESSION['user_id'];
session_write_close();
header('Cache-Control: no-store');
echo \Prosper202\Setup\ProgressPanel::body((new \Api\V3\Controllers\SetupProgressController($db, $userId))->show()['data'], get_absolute_url());
