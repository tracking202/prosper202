<?php
// Store settings and products for the test bed. Run by store.sh through wp eval-file.
defined('ABSPATH') || exit;

WC_Install::create_pages();
foreach (array(
    'woocommerce_default_country' => 'US:CA',
    'woocommerce_currency' => 'USD',
    'woocommerce_calc_taxes' => 'yes',
    'woocommerce_coming_soon' => 'no',
    'woocommerce_onboarding_profile' => array('skipped' => true, 'completed' => true),
    'woocommerce_enable_guest_checkout' => 'yes',
    'woocommerce_enable_signup_and_login_from_checkout' => 'yes',
    'woocommerce_registration_generate_password' => 'yes',
    'woocommerce_cod_settings' => array('enabled' => 'yes', 'title' => 'Cash on delivery'),
    'woocommerce_bacs_settings' => array('enabled' => 'yes', 'title' => 'Bank transfer'),
    'woocommerce_bed_offsite_settings' => array('enabled' => 'yes'),
    'woocommerce_allow_tracking' => 'no',
) as $name => $value) {
    update_option($name, $value);
}
WC_Tax::_insert_tax_rate(array(
    'tax_rate_country' => 'US', 'tax_rate_state' => '', 'tax_rate' => '8.2500', 'tax_rate_name' => 'Tax',
    'tax_rate_priority' => 1, 'tax_rate_compound' => 0, 'tax_rate_shipping' => 1, 'tax_rate_order' => 1, 'tax_rate_class' => '',
));
$zone = new WC_Shipping_Zone(0);
$flat = $zone->add_shipping_method('flat_rate');
update_option('woocommerce_flat_rate_' . $flat . '_settings', array('title' => 'Flat rate', 'tax_status' => 'taxable', 'cost' => '5.99'));

foreach (array(array('Blue mug', 'blue-mug', '19.99'), array('Oak shelf', 'oak-shelf', '149.00'), array('Tea tin', 'tea-tin', '7.35')) as $p) {
    $product = new WC_Product_Simple();
    $product->set_name($p[0]);
    $product->set_slug($p[1]);
    $product->set_regular_price($p[2]);
    $product->set_status('publish');
    $product->save();
}
wp_insert_post(array('post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Classic checkout', 'post_name' => 'classic-checkout', 'post_content' => '[woocommerce_checkout]'));
wp_insert_post(array('post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Spring sale', 'post_name' => 'spring-sale', 'post_content' => '<p>Everything for the kitchen.</p><p><a href="/shop/">Shop now</a></p>'));
WC_Cache_Helper::get_transient_version('shipping', true);
flush_rewrite_rules();
