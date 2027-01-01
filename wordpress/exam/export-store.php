<?php
/**
 * Writes, from the store itself, orders.csv and what the three other plugins say about each order (FORMAT.md).
 *
 *   EXAM_KEY=<64 hex digits> [GA4_PIXELYOURSITE=file.csv] [GA4_PIXELMANAGER=file.csv] \
 *     wp eval-file export-store.php /a/directory/outside/the/web/root
 *
 * It only reads the store. The two GA4 files are the result of the query in PROTOCOL.md, one per property.
 * sent.csv lists the purchase requests each order's browser sent, for the "no interference" check; nothing is scored from it.
 * private-orders.csv holds buyers' addresses for landings.py: keep it on this machine and delete it after.
 */

defined('ABSPATH') || exit(1);

const EXAM_ANSWERS = array('order_id', 'platform', 'click_id_type', 'click_id', 'campaign_id', 'ad_group_id', 'ad_id', 'source', 'medium', 'campaign', 'content', 'term', 'clicked_at', 'currency', 'net');
const EXAM_ORDERS = array('order_id', 'buyer', 'created_at', 'placed_at', 'currency', 'decimals', 'gross', 'refunded', 'net', 'status', 'counted', 'is_renewal', 'original_order_id', 'consent');
const EXAM_GA4 = array('transaction_id', 'click_id_type', 'click_id', 'source', 'medium', 'campaign', 'content', 'term', 'clicked_at', 'currency', 'net');
const EXAM_CLICK_IDS = array('gclid' => 'google', 'wbraid' => 'google', 'gbraid' => 'google', 'dclid' => 'google', 'msclkid' => 'microsoft', 'ttclid' => 'tiktok', 'twclid' => 'x', 'li_fat_id' => 'linkedin', 'sccid' => 'snapchat', 'rdt_cid' => 'reddit', 'fbclid' => 'meta', 'epik' => 'pinterest', 'other' => 'other');
const EXAM_SENT = array('order_id', 'to', 'sender', 'requests');
// The same two rules landings.py uses, so that no plugin is asked for what the log would not call an ad.
const EXAM_PAID = '/(^|[^a-z])(cpc|ppc|cpm|cpv|cpa|cpp|cpl|cpe|cpi|paid[a-z]*|ad|ads|banner|sponsored|retargeting|remarketing|display|pmax|sem)([^a-z]|$)/';
const EXAM_SOURCES = array('google' => 'google', 'adwords' => 'google', 'youtube' => 'google', 'bing' => 'microsoft', 'microsoft' => 'microsoft', 'facebook' => 'meta', 'instagram' => 'meta', 'meta' => 'meta', 'fb' => 'meta', 'ig' => 'meta', 'tiktok' => 'tiktok', 'pinterest' => 'pinterest', 'twitter' => 'x', 'x' => 'x', 'linkedin' => 'linkedin', 'snapchat' => 'snapchat', 'reddit' => 'reddit');
const EXAM_DIGITS = array(
    0 => array('BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'UYI', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'),
    3 => array('BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND'),
    4 => array('CLF', 'UYW'),
);
const EXAM_NOT_ISO = array('BTC');

function exam_fail(string $why): void
{
    WP_CLI::error('export-store.php: ' . $why);
}

/** One line of text, trimmed, as the scorer accepts it. */
function exam_clean($value): string
{
    return is_scalar($value) ? trim((string) preg_replace('/[\x00-\x1f\x7f]+/', ' ', wp_check_invalid_utf8((string) $value, true))) : '';
}

function exam_digits(string $currency): int
{
    foreach (EXAM_DIGITS as $digits => $codes) {
        if (in_array($currency, $codes, true)) {
            return $digits;
        }
    }
    return in_array($currency, EXAM_NOT_ISO, true) ? min(4, wc_get_price_decimals()) : 2;
}

function exam_platform(string $source): string
{
    $words = preg_split('/[^a-z0-9]+/', strtolower($source));
    foreach (EXAM_SOURCES as $word => $platform) {
        if (in_array($word, $words, true)) {
            return $platform;
        }
    }
    return 'other';
}

/** An answers row, or null when what the plugin kept names no ad. */
function exam_answer(int $order_id, array $ad, string $click_type = '', string $click_id = ''): ?array
{
    $ad = array_map('exam_clean', $ad) + array_fill_keys(array('source', 'medium', 'campaign', 'content', 'term', 'ad_id', 'clicked_at'), '');
    $click_id = exam_clean($click_id);
    if ($click_id === '') {
        $click_type = '';
        $paid = preg_match(EXAM_PAID, strtolower($ad['medium'])) || $ad['ad_id'] !== '';
        if (!$paid || $ad['source'] === '' || $ad['campaign'] . $ad['content'] . $ad['ad_id'] === '') {
            return null;
        }
    }
    return array_merge(array_fill_keys(EXAM_ANSWERS, ''), $ad, array(
        'order_id' => $order_id,
        'platform' => $click_type !== '' ? EXAM_CLICK_IDS[$click_type] : exam_platform($ad['source']),
        'click_id_type' => $click_type,
        'click_id' => $click_id,
        'ad_id' => preg_match('/^\d{1,30}$/', $ad['ad_id']) ? $ad['ad_id'] : '',
    ));
}

/** PixelYourSite's "utm_source:google|utm_medium:cpc|...", read as its own reports read it. */
function exam_pys_terms($text): array
{
    $terms = array();
    foreach (explode('|', is_string($text) ? $text : '') as $pair) {
        list($name, $value) = array_pad(explode(':', $pair, 2), 2, '');
        $value = trim(html_entity_decode(urldecode($value)));
        if ($value !== '' && $value !== 'undefined' && $value !== 'recurring payment') {
            $terms[str_replace('utm_', '', $name)] = $value;
        }
    }
    return $terms;
}

function exam_pixelyoursite(WC_Order $order, array $pages): array
{
    $rows = array();
    $kept = $order->get_meta('pys_enrich_data');
    $kept = is_array($kept) ? $kept : array();
    foreach (array('last_pys', 'pys') as $visit) {
        $ids = exam_pys_terms($kept[$visit . '_utm_id'] ?? '');
        $rows[] = exam_answer($order->get_id(), exam_pys_terms($kept[$visit . '_utm'] ?? '') + array('ad_id' => $ids['gadid'] ?? $ids['fbadid'] ?? $ids['bingid'] ?? $ids['padid'] ?? ''));
    }
    $meta = $order->get_meta('pys_fb_cookie');
    $fbc = is_array($meta) ? (string) ($meta['fbc'] ?? '') : '';
    $pixel = class_exists('PixelYourSite\PYS') ? (array) PixelYourSite\Facebook()->getPixelIDs() : array();
    if ($fbc === '' && exam_sent($pages, 'facebook.com', $pixel, 'pixelmanager')) {
        $fbc = exam_cookie($pages, '_fbc');
    }
    $rows[] = exam_answer($order->get_id(), array(), 'fbclid', explode('.', $fbc, 4)[3] ?? '');
    return $rows;
}

/**
 * Who received this request, which plugin sent it where that can be seen, or null when it is not an order's purchase.
 *
 * Both rivals call Meta's fbq('track'), which reaches every pixel on the page, so each one's purchase can also arrive in
 * the other's pixel. PixelYourSite writes its name on its own; Pixel Manager numbers its own "pmw_...".
 */
function exam_purchase(string $url): ?array
{
    $host = (string) parse_url($url, PHP_URL_HOST);
    $path = (string) parse_url($url, PHP_URL_PATH);
    parse_str((string) parse_url($url, PHP_URL_QUERY), $all);
    $said = array_filter($all, 'is_string');
    // gcs=G10x: Google's tag says ad storage was refused, so the cookie on the page played no part.
    if (strpos($said['gcs'] ?? '', 'G10') === 0) {
        return null;
    }
    $event = strtolower($said['ev'] ?? $said['en'] ?? $said['ea'] ?? $said['evt'] ?? '');
    // Google may send several events at once and name them in the body, which nobody here can read: that counts.
    if ($event === '' ? !preg_match('#/(collect|conversion|1p-conversion)(/|$)#', $path) : !in_array($event, array('purchase', 'conversion'), true)) {
        return null;
    }
    $meta = (bool) preg_match('/(^|\.)facebook\.com$/', $host);
    return array(
        'to' => $host . ' ' . ($said['tid'] ?? $said['ti'] ?? ($meta ? $said['id'] ?? '' : (preg_match('#/(\d+)/?$#', $path, $found) ? $found[1] : ''))),
        'sender' => !$meta ? '' : (($all['cd']['plugin'] ?? '') === 'PixelYourSite' ? 'pixelyoursite' : (strpos($said['eid'] ?? '', 'pmw_') === 0 ? 'pixelmanager' : 'not known')),
    );
}

/** Whether a page of this order sent its purchase to one of these ids, and the other rival was not the one who sent it. */
function exam_sent(array $pages, string $hosts, array $ids, string $not = 'nobody'): bool
{
    foreach ($pages as $page) {
        foreach ($page['requests'] as $url) {
            $purchase = preg_match('#^https://[^/]*(' . $hosts . ')/#', $url) ? exam_purchase($url) : null;
            foreach (array_filter(array_map('strval', $ids)) as $id) {
                if ($purchase && $purchase['sender'] !== $not && strpos($url, rawurlencode($id)) !== false) {
                    return true;
                }
            }
        }
    }
    return false;
}

/** receiver and sender => how many purchase requests. A page is noted more than once; each note holds the earlier ones too. */
function exam_purchases(array $pages): array
{
    $sent = array();
    foreach ($pages as $page) {
        $here = array_count_values(array_map(function ($purchase) {
            return $purchase['to'] . '|' . $purchase['sender'];
        }, array_filter(array_map('exam_purchase', $page['requests']))));
        foreach ($here as $what => $times) {
            $sent[$what] = max($sent[$what] ?? 0, $times);
        }
    }
    ksort($sent);
    return $sent;
}

function exam_cookie(array $pages, string $name): string
{
    $value = '';
    foreach ($pages as $page) {
        $value = is_string($page['cookies'][$name] ?? null) ? $page['cookies'][$name] : $value;
    }
    return $value;
}

function exam_pixelmanager(WC_Order $order, array $pages): array
{
    $options = get_option('wgact_plugin_options');
    $options = is_array($options) ? $options : array();
    $google = array($options['google']['ads']['conversion_id'] ?? '', $options['google']['analytics']['ga4']['measurement_id'] ?? '');
    $rows = array();
    if (exam_sent($pages, 'google-analytics.com|analytics.google.com|googleadservices.com|doubleclick.net|google.com', $google)) {
        // GCL.<time>.<click id>
        $rows[] = exam_answer($order->get_id(), array(), 'gclid', explode('.', exam_cookie($pages, '_gcl_aw'), 3)[2] ?? '');
        foreach (array('wbraid', 'gbraid') as $type) {
            $rows[] = exam_answer($order->get_id(), array(), $type, explode('.', exam_cookie($pages, '_gcl_gb'), 3)[2] ?? '');
        }
    }
    if (exam_sent($pages, 'facebook.com', array($options['facebook']['pixel_id'] ?? ''), 'pixelyoursite')) {
        $rows[] = exam_answer($order->get_id(), array(), 'fbclid', explode('.', exam_cookie($pages, '_fbc'), 4)[3] ?? '');
    }
    if (exam_sent($pages, 'bat.bing.com|bat.bing.net', array($options['bing']['uet_tag_id'] ?? ''))) {
        $rows[] = exam_answer($order->get_id(), array(), 'msclkid', (string) preg_replace('/^_uet/', '', exam_cookie($pages, '_uetmsclkid')));
    }
    return $rows;
}

function exam_woocommerce(WC_Order $order): array
{
    $ad = array();
    foreach (array('source', 'medium', 'campaign', 'content', 'term') as $name) {
        $ad[$name] = $order->get_meta('_wc_order_attribution_utm_' . $name);
    }
    if ($order->get_meta('_wc_order_attribution_source_type') !== 'utm') {
        $ad = array();
    }
    if (($ad['campaign'] ?? '') === 'google_cpc') {
        $ad['campaign'] = ''; // WooCommerce's own word for "a Google ad, not known which".
    }
    // WooCommerce keeps the page a visit began on without what followed the "?", so there is no click id to read.
    return array(exam_answer($order->get_id(), $ad));
}

/** transaction id => the rows a Google Analytics 4 property gives it. */
function exam_ga4(string $variable): array
{
    $path = (string) getenv($variable);
    if ($path === '') {
        return array();
    }
    $handle = fopen($path, 'rb');
    if (!$handle || fgetcsv($handle, 0, ',', '"', '') !== EXAM_GA4) {
        exam_fail($path . ' cannot be read, or its first line is not ' . implode(',', EXAM_GA4));
    }
    $found = array();
    for ($line = 2; ($row = fgetcsv($handle, 0, ',', '"', '')) !== false; $line++) {
        if (count($row) !== count(EXAM_GA4)) {
            exam_fail($path . ' line ' . $line . ' has ' . count($row) . ' columns');
        }
        $row = array_combine(EXAM_GA4, $row);
        $found[$row['transaction_id']][] = $row;
    }
    return $found;
}

/** What a subscription plugin says: each subscription an order renews => the order that began it, or 0. */
function exam_subscriptions(WC_Order $order): array
{
    $renews = array();
    if (function_exists('wcs_get_subscription')) {
        // One order can renew several subscriptions: one row of this note for each.
        foreach ($order->get_meta('_subscription_renewal', false) as $note) {
            $subscription = (int) $note->value ? wcs_get_subscription((int) $note->value) : false;
            $renews['wcs' . (int) $note->value] = $subscription ? (int) $subscription->get_parent_id() : 0;
        }
    }
    if (!$renews && $order->get_meta('wps_sfw_renewal_order') === 'yes') {
        $renews['wps' . $order->get_meta('wps_sfw_subscription')] = (int) $order->get_meta('wps_sfw_parent_order_id');
    }
    if (!$renews && $order->get_meta('is_a_renew') === 'yes') {
        foreach ((array) $order->get_meta('subscriptions') as $subscription) {
            $renews['yith' . $subscription] = (int) get_post_meta((int) $subscription, 'order_id', true);
        }
    }
    unset($renews['wcs0']);
    return $renews;
}

/**
 * The first order each renewal goes back to, or 0 for an order that is no renewal.
 *
 * @param array $renews order id => (subscription => the order that began it, 0 when the store has it no more)
 * @param array $at     order id => when it was created
 */
function exam_originals(array $renews, array $at): array
{
    $earlier = function (int $a, int $b) use ($at): int {
        return array($at[$a], $a) <=> array($at[$b], $b);
    };
    $first = array();
    foreach ($renews as $id => $subscriptions) {
        foreach ($subscriptions as $subscription => $parent) {
            $first[$subscription][] = isset($at[$parent]) ? $parent : $id;
        }
    }
    foreach ($first as $subscription => $orders) {
        usort($orders, $earlier);
        $first[$subscription] = $orders[0];
    }
    $originals = array();
    foreach ($renews as $id => $subscriptions) {
        $began = array_diff(array_intersect_key($first, $subscriptions), array($id));
        usort($began, $earlier);
        $originals[$id] = $began[0] ?? 0;
    }
    // The order found may itself renew another subscription; then that one's first order is the first.
    foreach ($originals as $id => $original) {
        for ($seen = array($id => true); $original && !empty($originals[$original]) && !isset($seen[$original]); $original = $originals[$original]) {
            $seen[$original] = true;
        }
        $originals[$id] = $original;
    }
    return $originals;
}

/**
 * When the buyer last pressed "Place order" for it: the recorder's note. An order no checkout made was placed when
 * it was made. Blank when a checkout made it and the recorder noted nothing.
 */
function exam_placed(WC_Order $order, string $created, array $notes): string
{
    if ($notes) {
        return max($created, (string) end($notes));
    }
    return in_array($order->get_created_via(), array('checkout', 'store-api'), true) ? '' : $created;
}

function exam_open(string $path, array $header)
{
    $handle = fopen($path, 'wb');
    if (!$handle) {
        exam_fail($path . ' cannot be written');
    }
    exam_put($handle, $header, $header);
    return $handle;
}

function exam_put($handle, array $header, array $row): void
{
    $line = array();
    foreach ($header as $at => $name) {
        $line[] = $row[$name] ?? $row[$at] ?? '';
    }
    if (fputcsv($handle, $line, ',', '"', '') === false) {
        exam_fail('the disk refused a line');
    }
}

function exam_export(string $directory): void
{
    global $wpdb;
    $key = (string) getenv('EXAM_KEY');
    if (!preg_match('/^[0-9a-f]{64}$/', $key)) {
        exam_fail('EXAM_KEY must be 64 hex digits (python3 -c "import secrets; print(secrets.token_hex(32))")');
    }
    if (!is_dir($directory)) {
        exam_fail($directory . ' is not a directory');
    }
    $notes = array();
    $table = $wpdb->prefix . 'exam_recorder';
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table) {
        $rows = $wpdb->get_results("SELECT order_id, kind, value FROM $table ORDER BY id");
        if ($wpdb->last_error !== '') {
            exam_fail('the recorder table cannot be read: ' . $wpdb->last_error);
        }
        foreach ($rows as $row) {
            $notes[(int) $row->order_id][$row->kind][] = $row->kind === 'page' ? json_decode($row->value, true) : $row->value;
        }
    }
    $ids = wc_get_orders(array('type' => 'shop_order', 'limit' => -1, 'return' => 'ids', 'orderby' => 'ID', 'order' => 'ASC',
        'status' => array_diff(array_merge(array_keys(wc_get_order_statuses()), array('trash')), array('wc-checkout-draft'))));

    // First pass: which orders are renewals, and of what.
    $renews = $at = array();
    foreach ($ids as $id) {
        $order = wc_get_order($id);
        if (!$order->get_date_created()) {
            exam_fail("order $id has no creation date");
        }
        $at[$id] = $order->get_date_created()->getTimestamp();
        $renews[$id] = exam_subscriptions($order);
    }
    $originals = exam_originals(array_filter($renews), $at);

    $ga4 = array('pixelyoursite' => exam_ga4('GA4_PIXELYOURSITE'), 'pixelmanager' => exam_ga4('GA4_PIXELMANAGER'));
    $files = array();
    foreach (array('pixelyoursite', 'pixelmanager', 'woocommerce') as $plugin) {
        $files[$plugin] = exam_open("$directory/answers_$plugin.csv", EXAM_ANSWERS);
    }
    $orders = exam_open("$directory/orders.csv", EXAM_ORDERS);
    $private = exam_open("$directory/private-orders.csv", array('order_id', 'buyer', 'placed_at', 'ip', 'user_agent'));
    $sent = exam_open("$directory/sent.csv", EXAM_SENT);
    $consents = array();
    foreach ($ids as $id) {
        $order = wc_get_order($id);
        $original = $originals[$id] ?? 0;
        $currency = $order->get_currency();
        $digits = exam_digits($currency);
        $gross = round((float) $order->get_total(), $digits);
        $refunded = round((float) $order->get_total_refunded(), $digits);
        $counted = !in_array($order->get_status(), array('pending', 'failed', 'cancelled', 'trash'), true);
        $email = strtolower(trim($order->get_billing_email()));
        $buyer = hash_hmac('sha256', $email !== '' ? 'email:' . $email : 'order:' . $id, hex2bin($key));
        $consents[$id] = $original && isset($consents[$original]) ? $consents[$original]
            : (isset($notes[$id]['consent']) ? end($notes[$id]['consent']) : (function_exists('wp_get_consent_type') && wp_get_consent_type() !== '' ? 'unknown' : 'not_asked'));
        $created = gmdate('Y-m-d\TH:i:s\Z', $at[$id]);
        $placed = exam_placed($order, $created, $notes[$id]['placed'] ?? array());
        exam_put($orders, EXAM_ORDERS, array(
            'order_id' => $id, 'buyer' => $buyer, 'created_at' => $created, 'placed_at' => $placed, 'currency' => $currency, 'decimals' => $digits,
            'gross' => number_format($gross, $digits, '.', ''), 'refunded' => number_format($refunded, $digits, '.', ''),
            'net' => number_format($counted ? $gross - $refunded : 0, $digits, '.', ''), 'status' => $order->get_status(),
            'counted' => $counted ? 'yes' : 'no', 'is_renewal' => $original ? 'yes' : 'no', 'original_order_id' => $original ?: '', 'consent' => $consents[$id],
        ));
        exam_put($private, array('order_id', 'buyer', 'placed_at', 'ip', 'user_agent'), array(
            'order_id' => $id, 'buyer' => $buyer, 'placed_at' => $placed ?: $created, 'ip' => exam_clean($order->get_customer_ip_address()), 'user_agent' => exam_clean($order->get_customer_user_agent())));

        $pages = $notes[$id]['page'] ?? array();
        foreach (exam_purchases($pages) as $what => $times) {
            exam_put($sent, EXAM_SENT, array_merge(array($id), explode('|', $what), array($times)));
        }
        $rows = array('pixelyoursite' => exam_pixelyoursite($order, $pages), 'pixelmanager' => exam_pixelmanager($order, $pages), 'woocommerce' => exam_woocommerce($order));
        foreach ($ga4 as $plugin => $property) {
            // PixelYourSite sends the order's id to Google, Pixel Manager its number.
            foreach ($property[$plugin === 'pixelyoursite' ? (string) $id : (string) $order->get_order_number()] ?? array() as $hit) {
                $row = exam_answer($id, $hit, $hit['click_id_type'], $hit['click_id']) ?? array_merge(array_fill_keys(EXAM_ANSWERS, ''), array('order_id' => $id));
                $rows[$plugin][] = array_merge($row, array('currency' => $hit['net'] === '' ? '' : $hit['currency'], 'net' => $hit['currency'] === '' ? '' : $hit['net'], 'clicked_at' => $hit['clicked_at']));
            }
        }
        foreach ($rows as $plugin => $found) {
            foreach (array_filter($found) as $row) {
                exam_put($files[$plugin], EXAM_ANSWERS, $row);
            }
        }
    }
    foreach (array_merge($files, array($orders, $private, $sent)) as $handle) {
        if (!fclose($handle)) {
            exam_fail('a file could not be closed; the disk may be full');
        }
    }
    WP_CLI::success(count($ids) . ' orders written to ' . $directory);
}

exam_export(rtrim((string) ($args[0] ?? '.'), '/'));
