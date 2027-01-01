<?php
/**
 * A store with 60 days of orders, for trying the screens: wp eval-file seed-demo.php
 * Orders are real WooCommerce orders and every match is made by the plugin's own code, from ad clicks stored the
 * way a visit stores them. Runs once; a second run says so and changes nothing.
 */

use Prosper202\OrderAttribution\Capture\ClickParams;
use Prosper202\OrderAttribution\Identities;
use Prosper202\OrderAttribution\Labels;
use Prosper202\OrderAttribution\OrderRows;
use Prosper202\OrderAttribution\Orders\MoneySync;
use Prosper202\OrderAttribution\Orders\Recorder;
use Prosper202\OrderAttribution\Schema;
use Prosper202\OrderAttribution\Touches;

defined('ABSPATH') || exit;

(static function () {
    if (get_option('prosper202_demo_seeded')) {
        echo "The demo orders are here already.\n";
        return;
    }
    add_filter('pre_wp_mail', '__return_true');
    wp_raise_memory_limit('admin');
    if (function_exists('set_time_limit')) {
        set_time_limit(600);
    }
    mt_srand(202);
    $now = time();
    update_option('prosper202_oa_installed_gmt', gmdate('Y-m-d H:i:s', $now - 64 * DAY_IN_SECONDS), false);

    $products = array();
    foreach (array('blue-mug' => array('Blue mug', '24.00'), 'oak-shelf' => array('Oak shelf', '149.00'), 'tea-tin' => array('Tea tin', '12.50'), 'linen-apron' => array('Linen apron', '39.00'), 'tea-of-the-month' => array('Tea of the month', '18.00')) as $slug => $one) {
        $known = get_page_by_path($slug, OBJECT, 'product');
        $product = $known ? wc_get_product($known->ID) : new WC_Product_Simple();
        if (!$known) {
            $product->set_name($one[0]);
            $product->set_slug($slug);
            $product->set_regular_price($one[1]);
            $product->set_status('publish');
            $product->save();
        }
        $products[$slug] = $product;
    }

    // Each ad: the address its click opens ({n} is a click id), how many clicks and orders, what those buy.
    $ads = array(
        array('utm_source=google&utm_medium=cpc&utm_campaign=20987654321&utm_id=20987654321&utm_content=700111222333&utm_term=oak%20shelf&ad_group_id=158001122334&ad_id=700111222333&device=c&gclid={n}', '/product/oak-shelf/', 74, 11, array('oak-shelf')),
        array('utm_source=google&utm_medium=cpc&utm_campaign=20987654321&utm_id=20987654321&utm_content=700111222444&utm_term=wall%20shelf&ad_group_id=158001122334&ad_id=700111222444&device=m&gclid={n}', '/product/oak-shelf/', 61, 4, array('oak-shelf', 'blue-mug')),
        array('utm_source=google&utm_medium=cpc&utm_campaign=20987654321&utm_id=20987654321&utm_content=700111222555&utm_term=ceramic%20mug&ad_group_id=158001122999&ad_id=700111222555&device=m&gclid={n}', '/product/blue-mug/', 38, 5, array('blue-mug')),
        array('gad_source=1&gad_campaignid=21345678901&gclid={n}', '/shop/', 66, 7, array('linen-apron', 'blue-mug')),
        array('utm_source=fb&utm_medium=paid_social&utm_campaign=Winter%20kitchen%20refresh&utm_id=120210000000000111&utm_term=Home%20cooks%2025-45&utm_content=Blue%20mug%20video&ad_group_id=120210000000000211&ad_id=120210000000000311&fbclid={n}', '/product/blue-mug/', 92, 12, array('blue-mug', 'tea-tin')),
        array('utm_source=ig&utm_medium=paid_social&utm_campaign=Winter%20kitchen%20refresh&utm_id=120210000000000111&utm_term=Home%20cooks%2025-45&utm_content=Oak%20shelf%20carousel&ad_group_id=120210000000000211&ad_id=120210000000000312&fbclid={n}', '/product/oak-shelf/', 58, 4, array('oak-shelf')),
        array('utm_source=ig&utm_medium=paid_social&utm_campaign=Winter%20kitchen%20refresh&utm_id=120210000000000111&utm_term=Past%20visitors&utm_content=Blue%20mug%20video&ad_group_id=120210000000000212&ad_id=120210000000000313&fbclid={n}', '/shop/', 27, 5, array('blue-mug', 'linen-apron')),
        array('utm_source=fb&utm_medium=paid_social&utm_campaign=Tea%20subscription&utm_id=120210000000000122&utm_term=Tea%20lovers&utm_content=Unboxing&ad_group_id=120210000000000222&ad_id=120210000000000322&fbclid={n}', '/product/tea-of-the-month/', 64, 9, array('tea-of-the-month')),
        array('fbclid={n}', '/product/blue-mug/', 31, 3, array('blue-mug')),
        array('utm_source=tiktok&utm_medium=paid_social&utm_campaign=Mug%20unboxing&utm_id=1790000000000111&utm_term=US%20all%20ages&utm_content=Steam%20close-up&ad_group_id=1790000000000222&ad_id=1790000000000333&ttclid={n}', '/product/blue-mug/', 83, 3, array('blue-mug')),
        array('utm_source=bing&utm_medium=cpc&utm_campaign=512340001&utm_id=512340001&utm_content=812340009&utm_term=oak%20shelf&ad_group_id=612340005&ad_id=812340009&device=c&msclkid={n}', '/product/oak-shelf/', 22, 3, array('oak-shelf')),
        array('utm_source=pinterest&utm_medium=paid_social&utm_campaign=Shelf%20ideas&utm_id=626730000111&utm_term=Home%20decor&utm_content=687230000333&ad_group_id=2680000000222&ad_id=687230000333&epik={n}', '/product/oak-shelf/', 29, 2, array('oak-shelf', 'tea-tin')),
        array('utm_source=newsletter&utm_medium=email&utm_campaign=New%20year%20letter', '/shop/', 40, 6, array('tea-tin', 'linen-apron')),
    );
    foreach (array(array('google', 'campaign', '20987654321', 'Shelves and mugs, search'), array('google', 'adgroup', '158001122334', 'Oak shelf'), array('google', 'adgroup', '158001122999', 'Mugs'), array('google', 'ad', '700111222333', 'Solid oak, made to last'), array('microsoft', 'campaign', '512340001', 'Shelves, Bing')) as $label) {
        Labels::save($label[0], $label[1], $label[2], $label[3]);
    }

    $first = array('Ava', 'Noah', 'Mia', 'Liam', 'Zoe', 'Omar', 'Priya', 'Lucas', 'Hana', 'Ben', 'Ines', 'Tom', 'Sofia', 'Kofi', 'Elena', 'Jack', 'Mei', 'Sam', 'Ruth', 'Diego');
    $last = array('Hartley', 'Okafor', 'Lindqvist', 'Moreau', 'Patel', 'Nakamura', 'Silva', 'Brennan', 'Kowalski', 'Haddad', 'Fischer', 'Reyes', 'Novak', 'Whitlock', 'Costa');
    $people = 0;
    $person = static function () use (&$people, $first, $last) {
        $a = $first[$people % count($first)];
        $b = $last[($people * 7 + intdiv($people, 20)) % count($last)];
        $people++;
        return array('first_name' => $a, 'last_name' => $b, 'email' => strtolower($a . '.' . $b . $people . '@example.com'), 'address_1' => (10 + $people) . ' Market Street', 'city' => 'San Francisco', 'state' => 'CA', 'postcode' => '94103', 'country' => 'US');
    };
    // More visits by day than by night, and more near today than two months ago.
    $moment = static function (int $oldest = 59) use ($now) {
        $days = (int) floor($oldest * (mt_rand(0, 1000) / 1000) ** 1.25);
        return min($now - 3600, (int) strtotime(gmdate('Y-m-d', $now - $days * DAY_IN_SECONDS) . ' 00:00:00 UTC') + mt_rand(13 * 3600, 23 * 3600));
    };
    $click = static function (array $ad, int $at, string $visitor = ''): string {
        $visitor = $visitor !== '' ? $visitor : md5('demo visitor ' . mt_rand() . mt_rand());
        $id = 'demo' . substr(hash('sha256', $visitor . $ad[0]), 0, 40);
        $touch = ClickParams::read(ClickParams::parse(str_replace('{n}', $id, $ad[0])), '', $ad[1], mt_rand(0, 2) ? 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) Mobile' : 'Mozilla/5.0 (Windows NT 10.0; Win64; x64)');
        $stored = Touches::store($visitor, $touch + array('seen_by' => 'page'), $at);
        // As if the store had been told at the time: a click it heard of after an order does not count for it by email.
        global $wpdb;
        if ($wpdb->update(Schema::table('touches'), array('stored_gmt' => gmdate('Y-m-d H:i:s', $at)), array('touch_id' => $stored)) === false) {
            throw new RuntimeException('a demo click could not be dated: ' . $wpdb->last_error);
        }
        return $visitor;
    };
    $order = static function (array $buyer, int $at, array $slugs, string $status = 'completed', array $meta = array()) use ($products): WC_Order {
        $order = new WC_Order();
        $order->set_currency(get_woocommerce_currency());
        $order->set_date_created($at);
        $order->set_address($buyer, 'billing');
        $order->set_address(array_diff_key($buyer, array('email' => 1)), 'shipping');
        foreach ($slugs as $slug) {
            $order->add_product($products[$slug], $slug === 'oak-shelf' || $slug === 'tea-of-the-month' ? 1 : mt_rand(1, 3));
        }
        $order->set_payment_method('bacs');
        $order->set_payment_method_title('Bank transfer');
        foreach ($meta as $name => $value) {
            $order->update_meta_data($name, $value);
        }
        $order->calculate_totals(false);
        $order->set_status($status);
        if (in_array($status, array('completed', 'processing'), true)) {
            $order->set_date_paid($at + 60);
        }
        $order->save();
        MoneySync::sync($order->get_id());
        return $order;
    };
    $refund = static function (WC_Order $order, float $share, int $at, string $why) {
        $refund = wc_create_refund(array('order_id' => $order->get_id(), 'amount' => wc_format_decimal((float) $order->get_total() * $share, 2), 'reason' => $why, 'date_created' => $at));
        if (is_wp_error($refund)) {
            throw new RuntimeException('a demo refund was refused: ' . $refund->get_error_message());
        }
        MoneySync::sync($order->get_id());
    };
    $woo = static function (string $type, string $source, string $medium = ''): array {
        return array_filter(array('_wc_order_attribution_source_type' => $type, '_wc_order_attribution_utm_source' => $source, '_wc_order_attribution_utm_medium' => $medium));
    };

    $made = array('orders' => 0, 'renewals' => 0, 'refunds' => 0, 'clicks' => 0);
    foreach ($ads as $number => $ad) {
        $isTea = $ad[4] === array('tea-of-the-month');
        for ($i = $ad[3]; $i < $ad[2]; $i++) {
            $click($ad, $moment());
            $made['clicks']++;
        }
        for ($i = 0; $i < $ad[3]; $i++) {
            $clicked = $isTea ? $now - (array(58, 53, 47, 42, 38, 34, 32, 19, 6)[$i % 9] * 24 + mt_rand(1, 9)) * HOUR_IN_SECONDS : $moment(55);
            $visitor = $click($ad, $clicked);
            $made['clicks']++;
            // Most people buy the same day, some come back for it days later.
            $placed = $clicked + ($i % 3 === 2 ? mt_rand(1, 12) * DAY_IN_SECONDS + mt_rand(0, 7200) : mt_rand(300, 5400));
            if ($placed > $now - 300) {
                $placed = $clicked + mt_rand(300, 3000);
            }
            $buyer = $person();
            $email = Identities::hash(Identities::EMAIL, $buyer['email']);
            Identities::link(Identities::EMAIL, $email, $visitor);
            $bought = $order($buyer, $placed, $ad[4], $placed > $now - 2 * DAY_IN_SECONDS ? 'processing' : 'completed', $woo('utm', explode('&', substr((string) strstr($ad[0] . '&', 'utm_source='), 11))[0] ?: 'facebook'));
            $made['orders']++;
            if ($i % 5 !== 4) {
                // Placed in the browser that clicked. The others bought on a second device, known by their email.
                OrderRows::save($bought->get_id(), array('visitor' => $visitor));
                Recorder::recredit($bought->get_id());
            }
            if ($isTea) {
                for ($next = $placed + 30 * DAY_IN_SECONDS; $next < $now - 3600; $next += 30 * DAY_IN_SECONDS) {
                    $order($buyer, $next, $ad[4], 'completed', array('wps_sfw_renewal_order' => 'yes', 'wps_sfw_parent_order_id' => $bought->get_id()));
                    $made['renewals']++;
                }
            } elseif (($number * 5 + $i) % 9 === 3) {
                $refund($bought, $i % 2 ? 1.0 : 0.5, min($now - 600, $placed + 4 * DAY_IN_SECONDS), $i % 2 ? 'Sent back' : 'Arrived chipped');
                $made['refunds']++;
            }
        }
    }

    // Orders that no ad is known for, by what WooCommerce noted of them.
    $plain = array(
        array($woo('organic', 'google', 'organic'), 17), array($woo('typein', '(direct)'), 14), array($woo('referral', 'kitchenstories.example', 'referral'), 5),
        array($woo('organic', 'bing', 'organic'), 2), array($woo('admin', ''), 3), array(array(), 4),
    );
    foreach ($plain as $one) {
        for ($i = 0; $i < $one[1]; $i++) {
            $bought = $order($person(), $moment(), array(array('blue-mug'), array('oak-shelf'), array('tea-tin', 'blue-mug'), array('linen-apron'))[$i % 4], 'completed', $one[0]);
            $made['orders']++;
            if ($i === 6) {
                $refund($bought, 1.0, $now - 3600, 'Changed their mind');
                $made['refunds']++;
            }
        }
    }
    // Orders placed just before the plugin came, whose ad is read from WooCommerce's own record of the visit.
    foreach (array(61, 62, 63) as $days) {
        $at = $now - $days * DAY_IN_SECONDS;
        $order($person(), $at, array('oak-shelf'), 'completed', $woo('utm', 'google', 'cpc') + array('_wc_order_attribution_session_entry' => home_url('/product/oak-shelf/?gad_source=1&gad_campaignid=20987654321&gclid=demoentry' . $days), '_wc_order_attribution_session_start_time' => gmdate('Y-m-d H:i:s', $at - 1200)));
        $made['orders']++;
    }
    foreach (array('failed', 'cancelled', 'pending', 'cancelled') as $status) {
        $order($person(), $moment(20), array('blue-mug'), $status, $woo('typein', '(direct)'));
        $made['orders']++;
    }
    // Buyers who came by one ad, came back by another, and then bought. Each: days ago => which of the ads above.
    $returning = array(
        array(array(52 => 4, 43 => 0), array('oak-shelf', 'blue-mug')),
        array(array(39 => 9, 35 => 6), array('blue-mug', 'linen-apron')),
        array(array(27 => 9, 24 => 6, 21 => 2), array('blue-mug')),
        array(array(23 => 11, 16 => 0), array('oak-shelf')),
        array(array(17 => 5, 12 => 10), array('oak-shelf')),
        array(array(14 => 4, 11 => 3), array('linen-apron', 'tea-tin')),
        array(array(9 => 1, 5 => 5), array('oak-shelf')),
    );
    foreach ($returning as $one) {
        $visitor = '';
        foreach ($one[0] as $days => $number) {
            $at = (int) strtotime(gmdate('Y-m-d', $now - $days * DAY_IN_SECONDS) . ' 00:00:00 UTC') + mt_rand(14 * 3600, 21 * 3600);
            $visitor = $click($ads[$number], $at, $visitor);
            $made['clicks']++;
        }
        $buyer = $person();
        Identities::link(Identities::EMAIL, Identities::hash(Identities::EMAIL, $buyer['email']), $visitor);
        $bought = $order($buyer, $at + mt_rand(600, 5400), $one[1], 'completed', $woo('utm', explode('&', substr((string) strstr($ads[$number][0] . '&', 'utm_source='), 11))[0] ?: 'google'));
        OrderRows::save($bought->get_id(), array('visitor' => $visitor));
        Recorder::recredit($bought->get_id());
        $made['orders']++;
    }
    update_option('prosper202_demo_seeded', gmdate('Y-m-d H:i:s'), false);
    echo 'Made ' . $made['orders'] . ' orders, ' . $made['renewals'] . ' renewals, ' . $made['refunds'] . ' refunds and ' . $made['clicks'] . " ad clicks.\n";
})();
