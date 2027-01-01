<?php
/**
 * Plugin Name:          Prosper202 Order Attribution
 * Plugin URI:           https://prosper202.com/
 * Description:          See which ad brought each WooCommerce order, and what it is worth after refunds and renewals. Nothing to host, nothing leaves your store.
 * Version:              0.3.0
 * Requires at least:    6.4
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * WC requires at least: 8.2
 * WC tested up to:      11.4
 * Author:               Tracking202
 * License:              @@LICENSE@@
 * License URI:          @@LICENSE_URI@@
 * Text Domain:          prosper202-order-attribution
 */

defined('ABSPATH') || exit;

define('PROSPER202_OA_VERSION', '0.3.0');
define('PROSPER202_OA_FILE', __FILE__);
define('PROSPER202_OA_DIR', __DIR__);

spl_autoload_register(static function ($class) {
    $prefix = 'Prosper202\\OrderAttribution\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $file = PROSPER202_OA_DIR . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_readable($file)) {
        require $file;
    }
});

register_activation_hook(__FILE__, array('Prosper202\\OrderAttribution\\Plugin', 'activate'));
register_deactivation_hook(__FILE__, array('Prosper202\\OrderAttribution\\Plugin', 'deactivate'));
add_action('before_woocommerce_init', array('Prosper202\\OrderAttribution\\Plugin', 'declareCompatibility'));
add_action('plugins_loaded', array('Prosper202\\OrderAttribution\\Plugin', 'boot'), 20);
add_filter('wpmu_drop_tables', array('Prosper202\\OrderAttribution\\Schema', 'withSite'), 10, 2);
