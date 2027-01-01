<?php
// Runs inside a test-bed store's container, with the real WordPress, WooCommerce and plugin loaded.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$_SERVER['HTTP_HOST'] = (string) getenv('P202_STORE_HOST');
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/';
require '/var/www/html/wp-load.php';
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
