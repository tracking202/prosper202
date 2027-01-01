<?php
/**
 * Test bed only. An off-site payment page, like PayPal Standard: the buyer leaves for another host
 * (127.0.0.1 instead of localhost, so no cookie follows), pays there, and either returns or closes
 * the tab. The payment notice reaches the store server to server either way.
 */
defined('ABSPATH') || exit;

add_action('plugins_loaded', function () {
    if (!class_exists('WC_Payment_Gateway')) {
        return;
    }
    class Bed_Offsite_Gateway extends WC_Payment_Gateway
    {
        public function __construct()
        {
            $this->id = 'bed_offsite';
            $this->title = 'Pay off-site';
            $this->method_title = 'Pay off-site (test bed)';
            $this->has_fields = false;
            $this->supports = array('products', 'refunds', 'subscriptions', 'multiple_subscriptions', 'subscription_cancellation', 'subscription_suspension', 'subscription_reactivation', 'subscription_date_changes', 'subscription_amount_changes');
            $this->init_settings();
            $this->enabled = $this->get_option('enabled', 'yes');
        }

        public function process_payment($order_id)
        {
            $order = wc_get_order($order_id);
            $order->update_status('pending');
            $port = wp_parse_url(home_url(), PHP_URL_PORT);
            return array('result' => 'success', 'redirect' => 'http://127.0.0.1:' . $port . '/?bed_pay=' . $order_id . '&key=' . $order->get_order_key());
        }

        public function process_refund($order_id, $amount = null, $reason = '')
        {
            return true;
        }
    }
    add_filter('woocommerce_payment_gateways', function ($gateways) {
        $gateways[] = 'Bed_Offsite_Gateway';
        return $gateways;
    });
}, 20);

add_action('woocommerce_blocks_payment_method_type_registration', function ($registry) {
    if (!class_exists('Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType')) {
        return;
    }
    $registry->register(new class extends Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType {
        protected $name = 'bed_offsite';
        public function initialize()
        {
        }
        public function is_active()
        {
            return true;
        }
        public function get_payment_method_script_handles()
        {
            wp_register_script('bed-offsite', false, array('wc-blocks-registry', 'wp-element'), '1', true);
            wp_add_inline_script('bed-offsite', "(function(){var e=wp.element.createElement('span',null,'You will pay on another site.');wc.wcBlocksRegistry.registerPaymentMethod({name:'bed_offsite',label:'Pay off-site',ariaLabel:'Pay off-site',content:e,edit:e,canMakePayment:function(){return true},supports:{features:['products']}})})();");
            return array('bed-offsite');
        }
    });
});

// The off-site page and its payment notice. Runs before the store sets any cookie of its own.
add_action('muplugins_loaded', function () {
    if (!isset($_GET['bed_pay'])) {
        return;
    }
    add_action('wp_loaded', function () {
        $order = wc_get_order((int) $_GET['bed_pay']);
        if (!$order || !hash_equals($order->get_order_key(), (string) ($_GET['key'] ?? ''))) {
            wp_die('Unknown payment', '', array('response' => 404));
        }
        if (isset($_GET['paid'])) {
            $order->payment_complete('BED-' . $order->get_id());
            if ('return' === $_GET['paid']) {
                wp_redirect($order->get_checkout_order_received_url());
                exit;
            }
            wp_die('<h1 id="bed-paid">Paid. You can close this tab.</h1>', 'Paid', array('response' => 200));
        }
        $base = esc_url(add_query_arg(array('bed_pay' => $order->get_id(), 'key' => $order->get_order_key()), 'http://' . $_SERVER['HTTP_HOST'] . '/'));
        wp_die('<h1>Pay ' . esc_html($order->get_total()) . '</h1><p><a id="bed-pay-return" href="' . $base . '&paid=return">Pay and return to the store</a></p><p><a id="bed-pay-close" href="' . $base . '&paid=close">Pay and close</a></p>', 'Pay', array('response' => 200));
    }, 1);
}, 1);
