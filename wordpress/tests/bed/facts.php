<?php
// What this store really runs on, as its web server sees it. Served by matrix.sh, then removed.
defined('ABSPATH') || exit;
$memory = ini_get('memory_limit');
wp_raise_memory_limit('admin');
global $wpdb, $wp_version;

$named = 0;
foreach (array('debug.log', 'php-errors.log') as $log) {
    foreach (is_readable(WP_CONTENT_DIR . '/' . $log) ? file(WP_CONTENT_DIR . '/' . $log) : array() as $line) {
        $named += false !== stripos($line, 'prosper202') ? 1 : 0;
    }
}
echo implode('|', array(
    PHP_VERSION,
    preg_replace('/^(5\.5\.5-)?([0-9.]+)(-MariaDB)?.*$/', '$2$3', $wpdb->get_var('SELECT VERSION()')),
    $wp_version,
    WC_VERSION,
    Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ? 'hpos' : 'posts',
    $memory . (ini_get('memory_limit') === $memory ? '' : ' raised to ' . ini_get('memory_limit')),
    WP_DEBUG && WP_CONTENT_DIR . '/debug.log' === ini_get('error_log') && E_ALL === error_reporting() ? 'on' : 'off',
    $named,
)), "\n";
