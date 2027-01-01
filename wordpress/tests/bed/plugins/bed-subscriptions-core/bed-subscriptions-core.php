<?php
/**
 * Plugin Name: Bed: subscriptions
 * Description: Test bed only. Lets the bed's payment methods sell subscriptions, and boots the library that WooCommerce Subscriptions is built on from wp-content/subscriptions-core, or from the path in P202_SUBSCRIPTIONS_CORE. WooPayments 7.9.0 and older carry a copy in vendor/woocommerce/subscriptions-core. Without the library it does the first only, for Subscriptions for WooCommerce.
 */

defined('ABSPATH') || exit;

// As WooPayments starts it. Later than this it misses the hooks that register its order types.
add_action('plugins_loaded', static function () {
    $core = rtrim(getenv('P202_SUBSCRIPTIONS_CORE') ?: WP_CONTENT_DIR . '/subscriptions-core', '/') . '/includes/class-wc-subscriptions-core-plugin.php';
    if (class_exists('WooCommerce') && !class_exists('WC_Subscriptions_Core_Plugin', false) && is_readable($core)) {
        require_once $core;
        new WC_Subscriptions_Core_Plugin();
    }
}, 0);

add_filter('woocommerce_payment_gateway_supports', static function ($supports, $feature, $gateway) {
    return $supports || (strpos($feature, 'subscription') === 0 && in_array($gateway->id, array('bed_offsite', 'cod'), true));
}, 10, 3);
add_filter('wps_sfw_supported_payment_gateway_for_woocommerce', static function ($ids) {
    return array_merge((array) $ids, array('bed_offsite', 'cod'));
});
// Alone, the library sells subscriptions through WooPayments only. WooCommerce Subscriptions replaces that rule.
add_action('wp_loaded', static function () {
    remove_filter('woocommerce_available_payment_gateways', 'WC_Subscriptions_Core_Payment_Gateways::get_available_payment_gateways');
});
