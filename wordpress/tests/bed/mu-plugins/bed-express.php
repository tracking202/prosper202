<?php
// Orders that no checkout hook announces, as payment plugins' express buttons and background work make them.
defined('ABSPATH') || exit;

function bed_express_order(string $email): WC_Order
{
    wc_load_cart();
    $order = wc_create_order(array('customer_id' => get_current_user_id()));
    foreach (WC()->cart->get_cart() as $item) {
        $order->add_product($item['data'], $item['quantity']);
    }
    $order->set_address(array('first_name' => 'Ada', 'last_name' => 'Byron', 'email' => $email, 'country' => 'US', 'state' => 'CA', 'postcode' => '93650', 'address_1' => '1 Main St', 'city' => 'Fresno'));
    $order->calculate_totals();
    $order->save();
    return $order;
}

// The payment service tells the store that the order is paid before the shopper's own request is over.
add_action('wc_ajax_bed_express', static function () {
    $order = bed_express_order(sanitize_email(wp_unslash($_POST['email'])));
    $told = wp_remote_post(rest_url('bed/v1/notice'), array('body' => array('id' => $order->get_id()), 'timeout' => 20));
    wp_send_json(array('id' => $order->get_id(), 'told' => wp_remote_retrieve_response_code($told)));
});

// A plugin's queue: a request of the store to itself, with the cookies of whoever is there, that makes somebody's order.
add_action('wc_ajax_bed_queue', static function () {
    $cookies = array();
    foreach ($_COOKIE as $name => $value) {
        $cookies[] = new WP_Http_Cookie(array('name' => $name, 'value' => $value));
    }
    $made = wp_remote_post(admin_url('admin-ajax.php?action=bed_queue'), array('body' => array('email' => $_POST['email']), 'cookies' => $cookies, 'timeout' => 20));
    wp_send_json(json_decode(wp_remote_retrieve_body($made), true));
});
foreach (array('wp_ajax_bed_queue', 'wp_ajax_nopriv_bed_queue') as $hook) {
    add_action($hook, static function () {
        $order = bed_express_order(sanitize_email(wp_unslash($_POST['email'])));
        $order->payment_complete('BED');
        wp_send_json(array('id' => $order->get_id(), 'told' => count($_COOKIE) ? 200 : 0));
    });
}

add_action('rest_api_init', static function () {
    register_rest_route('bed/v1', '/notice', array('methods' => 'POST', 'permission_callback' => '__return_true', 'callback' => static function ($request) {
        return array('paid' => wc_get_order((int) $request['id'])->payment_complete('BED'));
    }));
    register_rest_route('bed/v1', '/express', array('methods' => 'POST', 'permission_callback' => '__return_true', 'callback' => static function ($request) {
        $order = bed_express_order(sanitize_email($request['email']));
        $order->payment_complete('BED');
        return array('id' => $order->get_id(), 'told' => 200);
    }));
});
