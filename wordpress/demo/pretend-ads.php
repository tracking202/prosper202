<?php
/** Demo only: a front page of pretend ads, and a way to pay, so that anyone can click an ad and buy. */

defined('ABSPATH') || exit;

(static function () {
    update_option('woocommerce_cod_settings', array('enabled' => 'yes', 'title' => 'Pay on delivery (pretend)', 'instructions' => '', 'enable_for_methods' => '', 'enable_for_virtual' => 'yes'));
    if (!WC_Shipping_Zones::get_zone(0)->get_shipping_methods()) {
        WC_Shipping_Zones::get_zone(0)->add_shipping_method('free_shipping');
    }
    $ads = array(
        array('Google', 'Solid oak shelf, made to last', '/product/oak-shelf/?utm_source=google&utm_medium=cpc&utm_campaign=20987654321&utm_id=20987654321&ad_group_id=158001122334&ad_id=700111222333&gclid=PretendGoogleClick01'),
        array('Facebook', 'The blue mug is back', '/product/blue-mug/?utm_source=fb&utm_medium=paid_social&utm_campaign=Winter%20kitchen%20refresh&utm_id=120210000000000111&utm_content=Blue%20mug%20video&ad_group_id=120210000000000211&ad_id=120210000000000311&fbclid=PretendFacebookClick01'),
        array('TikTok', 'Watch it steam', '/product/blue-mug/?utm_source=tiktok&utm_medium=paid_social&utm_campaign=Mug%20unboxing&utm_id=1790000000000111&utm_content=Steam%20close-up&ad_id=1790000000000333&ttclid=PretendTikTokClick01'),
    );
    $blocks = '<!-- wp:paragraph --><p>Each link below opens the store the way a real ad would. Click one, buy something, then open <strong>Prosper202 &rarr; Orders</strong> in the admin: your order is at the top, with that ad beside it.</p><!-- /wp:paragraph -->';
    foreach ($ads as $ad) {
        $blocks .= '<!-- wp:heading --><h2 class="wp-block-heading"><a href="' . esc_url(home_url($ad[2])) . '">' . esc_html($ad[1]) . '</a></h2><!-- /wp:heading -->'
            . '<!-- wp:paragraph --><p>A pretend ' . esc_html($ad[0]) . ' ad</p><!-- /wp:paragraph -->';
    }
    $blocks .= '<!-- wp:paragraph --><p><a href="' . esc_url(admin_url('admin.php?page=prosper202&tab=orders')) . '">See the orders and their ads</a></p><!-- /wp:paragraph -->';
    $page = wp_insert_post(wp_slash(array('post_title' => 'Click a pretend ad', 'post_name' => 'pretend-ads', 'post_type' => 'page', 'post_status' => 'publish', 'post_content' => $blocks)), true);
    if (is_wp_error($page)) {
        throw new RuntimeException('the page of pretend ads was not made: ' . $page->get_error_message());
    }
    // Whoever tries the demo is signed in as its admin, and the plugin leaves store staff out. Here they are the buyer.
    wp_mkdir_p(WPMU_PLUGIN_DIR);
    if (file_put_contents(WPMU_PLUGIN_DIR . '/demo-admin-buys.php', "<?php\nadd_filter('prosper202_oa_is_staff', '__return_false');\n") === false) {
        throw new RuntimeException('the demo could not be told to count its admin as a buyer');
    }
    // This store has no cookie banner and no visitors but the one who tries it, so PHP records each pretend ad at once.
    $wrong = Prosper202\OrderAttribution\Settings::save(array('consent' => 'not_needed'));
    if ($wrong) {
        throw new RuntimeException('the demo could not be told that it asks nobody: ' . implode(' ', $wrong));
    }
    update_option('show_on_front', 'page');
    update_option('page_on_front', $page);
})();
