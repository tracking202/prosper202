<?php
/**
 * Plugin Name: Exam recorder
 * Description: Notes, for the exam only, when each order was placed, what its buyer had consented to and which purchase requests the browser sent. Copy to wp-content/mu-plugins/ for the test and delete it afterwards.
 *
 * It reads and never changes: no cookie, no order note, no wrapped function, nothing on any page but the
 * "order received" one. Its rows go to a table of its own, {prefix}exam_recorder.
 */

defined('ABSPATH') || exit;

const EXAM_RECORDER_COOKIES = '/^(_gcl_aw|_gcl_gb|_gcl_dc|_fbc|_uetmsclkid)$/';
const EXAM_RECORDER_HOSTS = '/(^|\.)(google-analytics\.com|analytics\.google\.com|googleadservices\.com|doubleclick\.net|google\.com|facebook\.com|bat\.bing\.com|bat\.bing\.net)$/';

function exam_recorder_table(): string
{
    global $wpdb;
    return $wpdb->prefix . 'exam_recorder';
}

add_action('init', function () {
    global $wpdb;
    if (get_option('exam_recorder_ready') === '1') {
        return;
    }
    $made = $wpdb->query('CREATE TABLE IF NOT EXISTS ' . exam_recorder_table() . ' (
        id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, order_id bigint unsigned NOT NULL,
        kind varchar(10) NOT NULL, value longtext NOT NULL, at datetime NOT NULL, KEY order_id (order_id)) ' . $wpdb->get_charset_collate());
    if ($made === false) {
        error_log('Exam recorder: its table could not be made: ' . $wpdb->last_error);
        return;
    }
    update_option('exam_recorder_ready', '1');
});

function exam_recorder_note(int $order_id, string $kind, string $value): void
{
    global $wpdb;
    $row = array('order_id' => $order_id, 'kind' => $kind, 'value' => $value, 'at' => gmdate('Y-m-d H:i:s'));
    if ($wpdb->insert(exam_recorder_table(), $row, array('%d', '%s', '%s', '%s')) === false) {
        error_log('Exam recorder: order ' . $order_id . ' was not noted: ' . $wpdb->last_error);
    }
}

/**
 * granted, refused, unanswered (a banner stood there and nobody answered it) or not_asked (no banner). A store whose
 * banner does not use the WP Consent API answers the filter with one of these.
 */
function exam_recorder_consent(): string
{
    $asked = function_exists('wp_has_consent') && function_exists('wp_get_consent_type') && wp_get_consent_type() !== '';
    $cookie = (class_exists('WP_Consent_API', false) && isset(WP_Consent_API::$config) ? WP_Consent_API::$config->consent_cookie_prefix() : 'wp_consent') . '_marketing';
    $consent = !$asked ? 'not_asked' : (wp_has_consent('marketing') ? 'granted' : (isset($_COOKIE[$cookie]) ? 'refused' : 'unanswered'));
    return (string) apply_filters('exam_recorder_consent', $consent);
}

// WooCommerce runs the same hook when a block page pays an order that stands already; that is not placing it.
function exam_recorder_paying(?bool $now = null): bool
{
    static $paying = false;
    $paying = $now ?? $paying;
    return $paying;
}
add_filter('rest_request_before_callbacks', function ($response, $handler, $request) {
    exam_recorder_paying(preg_match('#^/wc/store(/v\d+)?/checkout/\d+/?$#', $request->get_route()) === 1);
    return $response;
}, 10, 3);

// Both also run when WooCommerce takes up an unpaid order again and keeps its first date. The last note counts.
foreach (array('woocommerce_checkout_order_created', 'woocommerce_store_api_checkout_order_processed') as $hook) {
    add_action($hook, function ($order) {
        if (!exam_recorder_paying()) {
            exam_recorder_note($order->get_id(), 'placed', gmdate('Y-m-d\TH:i:s\Z'));
            exam_recorder_note($order->get_id(), 'consent', exam_recorder_consent());
        }
    }, 1000);
}

add_action('wp_footer', function () {
    if (!function_exists('is_order_received_page') || !is_order_received_page()) {
        return;
    }
    $order_id = absint(get_query_var('order-received'));
    $key = isset($_GET['key']) ? sanitize_text_field(wp_unslash($_GET['key'])) : '';
    $order = $order_id ? wc_get_order($order_id) : false;
    if (!$order || !hash_equals($order->get_order_key(), $key)) {
        return;
    }
    $send = wp_json_encode(array('url' => home_url('/?exam-recorder=1'), 'order' => $order_id, 'key' => $key));
    ?>
<script>
(function (to) {
  var last = '';
  function send() {
    var cookies = {}, requests = performance.getEntriesByType('resource').map(function (e) { return e.name; }).filter(function (u) {
      try { return <?php echo EXAM_RECORDER_HOSTS; ?>.test(new URL(u).hostname); } catch (e) { return false; }
    });
    document.cookie.split('; ').forEach(function (c) {
      var at = c.indexOf('=');
      if (<?php echo EXAM_RECORDER_COOKIES; ?>.test(c.slice(0, at))) { try { cookies[c.slice(0, at)] = decodeURIComponent(c.slice(at + 1)); } catch (e) { cookies[c.slice(0, at)] = c.slice(at + 1); } }
    });
    var body = JSON.stringify({order: to.order, key: to.key, cookies: cookies, requests: requests});
    if (body !== last) { last = body; navigator.sendBeacon(to.url, body); }
  }
  setTimeout(send, 3000); setTimeout(send, 8000); addEventListener('pagehide', send);
})(<?php echo $send; ?>);
</script>
    <?php
}, 1000);

add_action('wp_loaded', function () {
    if (!isset($_GET['exam-recorder']) || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        return;
    }
    $body = json_decode((string) file_get_contents('php://input', false, null, 0, 200000), true);
    $order = is_array($body) && is_int($body['order'] ?? null) && is_string($body['key'] ?? null) ? wc_get_order($body['order']) : false;
    if (!$order || !hash_equals($order->get_order_key(), $body['key']) || !is_array($body['cookies'] ?? null) || !is_array($body['requests'] ?? null)) {
        status_header(400);
        exit;
    }
    $requests = array_slice(array_filter($body['requests'], 'is_string'), 0, 200);
    exam_recorder_note($order->get_id(), 'page', (string) wp_json_encode(array('cookies' => $body['cookies'], 'requests' => $requests)));
    status_header(204);
    exit;
});
