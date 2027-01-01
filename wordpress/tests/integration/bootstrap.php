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
// Deprecations do not fail a test; they reach debug.log, where matrix.sh looks for the plugin's name.
error_reporting(E_ALL);
// As on a store that some browser has looked at and found no consent banner on.
update_option('prosper202_oa_banner_seen', array('none' => time()));
