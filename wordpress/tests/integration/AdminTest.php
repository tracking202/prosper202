<?php

use PHPUnit\Framework\TestCase;
use Prosper202\OrderAttribution\Admin\Actions;
use Prosper202\OrderAttribution\Admin\AdsTab;
use Prosper202\OrderAttribution\Admin\Health;
use Prosper202\OrderAttribution\Admin\Menu;
use Prosper202\OrderAttribution\Admin\OrderScreens;
use Prosper202\OrderAttribution\Admin\OrdersTab;
use Prosper202\OrderAttribution\Admin\RangeForm;
use Prosper202\OrderAttribution\Admin\SetupTab;
use Prosper202\OrderAttribution\Labels;
use Prosper202\OrderAttribution\OrderRows;
use Prosper202\OrderAttribution\Report\Orders;
use Prosper202\OrderAttribution\Schema;
use Prosper202\OrderAttribution\Touches;

final class AdminTest extends TestCase
{
    /** @var int[] */
    private $users = array();
    /** @var WC_Order[] */
    private $orders = array();
    /** @var int[] */
    private $touches = array();

    public static function setUpBeforeClass(): void
    {
        // The admin's own parts register only on an admin page.
        Actions::register();
    }

    protected function setUp(): void
    {
        add_filter('wp_die_handler', array($this, 'dying'));
        add_filter('wp_redirect', array($this, 'leaving'));
    }

    protected function tearDown(): void
    {
        remove_filter('wp_die_handler', array($this, 'dying'));
        remove_filter('wp_redirect', array($this, 'leaving'));
        $_GET = $_POST = $_REQUEST = array();
        wp_set_current_user(0);
        require_once ABSPATH . 'wp-admin/includes/user.php';
        array_map('wp_delete_user', $this->users);
        foreach ($this->orders as $order) {
            $order->delete(true);
        }
        global $wpdb;
        foreach ($this->touches as $touch) {
            $wpdb->delete(Schema::table('touches'), array('touch_id' => $touch), array('%d'));
        }
        remove_filter('woocommerce_order_number', array(self::class, 'numbered'));
        delete_option('prosper202_oa_banner_seen');
        $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE name LIKE 'T: %%'", Schema::table('labels')));
    }

    private function touch(array $touch, int $ago = 60): int
    {
        return $this->touches[] = Touches::store(bin2hex(random_bytes(16)), $touch + array('is_ad' => 2, 'source' => $touch['platform']), time() - $ago);
    }

    private static function html(callable $draw): string
    {
        ob_start();
        try {
            $draw();
        } finally {
            $html = (string) ob_get_clean();
        }
        return $html;
    }

    /** What a person reads, with one space between the parts. */
    private static function text(callable $draw): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(wp_strip_all_tags(str_replace('<', ' <', self::html($draw))), ENT_QUOTES | ENT_HTML5)));
    }

    /** @return string[] the addresses of a page's links, by their words */
    private static function links(string $html): array
    {
        preg_match_all('/<a [^>]*href="([^"]*)"[^>]*>(.*?)<\/a>/s', $html, $found);
        return array_combine(array_map('wp_strip_all_tags', $found[2]), array_map('html_entity_decode', $found[1]));
    }

    private function csv(array $query, string $credit = 'ad'): array
    {
        return iterator_to_array(Actions::orderLines(Orders::each($query + OrdersTab::query(RangeForm::read(), OrdersTab::filters())), $credit), false);
    }

    public function dying(): callable
    {
        return static function ($message) {
            throw new RuntimeException('died: ' . (is_wp_error($message) ? $message->get_error_message() : $message));
        };
    }

    public function leaving($url)
    {
        throw new RuntimeException('went to ' . $url);
    }

    private function signIn(string $role): void
    {
        $id = wp_insert_user(array('user_login' => 'p202-' . $role . '-' . wp_rand(), 'user_pass' => wp_generate_password(), 'role' => $role));
        $this->users[] = $id;
        wp_set_current_user($id);
    }

    private function ask(string $action, array $fields, string $nonce): string
    {
        $_POST = $_GET = $_REQUEST = array_merge($fields, array('_wpnonce' => $nonce));
        ob_start();
        try {
            do_action('admin_post_' . $action);
            return 'nothing happened';
        } catch (RuntimeException $e) {
            return $e->getMessage();
        } finally {
            ob_end_clean();
        }
    }

    public static function actions(): array
    {
        $all = array();
        foreach (array('name', 'names', 'names_csv', 'report_csv', 'orders_csv', 'run') as $action) {
            $all[$action] = array('prosper202_oa_' . $action);
        }
        return $all;
    }

    /** @dataProvider actions */
    public function testEveryActionAsksWhoAndWhetherTheyMeantIt(string $action): void
    {
        $this->assertNotFalse(has_action('admin_post_' . $action));
        $this->assertFalse(has_action('admin_post_nopriv_' . $action));
        $fields = array('platform' => 'google', 'level' => 'campaign', 'id' => '5150', 'name' => 'T: planted');
        $this->signIn('customer');
        $this->assertStringContainsString('allowed to manage WooCommerce', $this->ask($action, $fields, wp_create_nonce($action)));
        $this->signIn('shop_manager');
        foreach (array('', 'wrong', wp_create_nonce('another_action')) as $nonce) {
            $this->assertStringContainsString('link you followed has expired', $this->ask($action, $fields, $nonce));
        }
        $this->assertSame('', Labels::name('google', 'campaign', '5150'));
    }

    public function testAShopManagerNamesACampaignAndIsToldWhatIsWrong(): void
    {
        $this->signIn('shop_manager');
        $fields = array('platform' => 'google', 'level' => 'campaign', 'id' => '5150', 'name' => wp_slash("T: 20%20 off \"now\"\\ <b>"));
        $this->assertStringStartsWith('went to ', $this->ask('prosper202_oa_name', $fields, wp_create_nonce('prosper202_oa_name')));
        $this->assertSame("T: 20%20 off \"now\"\\ <b>", Labels::name('google', 'campaign', '5150'));
        ob_start();
        Actions::flash();
        $said = ob_get_clean();
        $this->assertStringContainsString('notice-success', $said);
        $this->assertStringContainsString('&lt;b&gt;', $said);

        $this->ask('prosper202_oa_name', array('platform' => 'gogle') + $fields, wp_create_nonce('prosper202_oa_name'));
        ob_start();
        Actions::flash();
        $this->assertStringContainsString('notice-error', ob_get_clean());
    }

    public function testThePageIsForThoseWhoManageTheStore(): void
    {
        $this->signIn('customer');
        $this->expectExceptionMessage('allowed to manage WooCommerce');
        Menu::render();
    }

    public function testTextFromALinkIsShownAsText(): void
    {
        $evil = '<script>alert(1)</script>"\'><img src=x onerror=alert(1)>';
        $visitor = bin2hex(random_bytes(16));
        $touch = Touches::store($visitor, array('is_ad' => 2, 'platform' => 'google', 'source' => $evil, 'campaign' => $evil, 'content' => $evil, 'term' => $evil, 'landing_path' => '/' . $evil), time() - 60);
        $order = $this->order();
        OrderRows::save($order->get_id(), array('evidence' => 'browser', 'ad_touch_id' => $touch, 'last_touch_id' => $touch, 'first_touch_id' => $touch));
        $this->signIn('shop_manager');
        try {
            foreach (array('ad', 'first') as $credit) {
                $campaign = 'google/' . rawurlencode('name:' . $evil);
                $_GET = wp_slash(array('tab' => 'ads', 'range' => 'today', 'credit' => $credit, 'open' => array('google', $campaign, '"><script>')));
                ob_start();
                AdsTab::render();
                $ads = ob_get_clean();
                $_GET = wp_slash(array('tab' => 'orders', 'range' => 'today', 'group' => 'ad', 'platform' => 'google', 'campaign' => 'name:' . $evil, 'search' => ''));
                ob_start();
                OrdersTab::render();
                OrderScreens::column(OrderScreens::COLUMN, $order);
                OrderScreens::box($order);
                $html = $ads . ob_get_clean();
                $this->assertStringContainsString('&lt;script&gt;alert(1)', $ads);
                $this->assertStringNotContainsString('<script', $html);
                $this->assertStringNotContainsString('<img', $html);
                $this->assertStringContainsString('#' . $order->get_order_number() . '<', $html);
            }
            foreach (iterator_to_array(Actions::orderLines(Prosper202\OrderAttribution\Report\Orders::each(OrdersTab::query(Prosper202\OrderAttribution\Admin\RangeForm::read(), OrdersTab::filters()))), false) as $i => $line) {
                $this->assertSame($i === 0 ? 'Campaign' : $evil, $line[6]);
            }
        } finally {
            $GLOBALS['wpdb']->delete(Schema::table('touches'), array('touch_id' => $touch), array('%d'));
        }
    }

    private function order(): WC_Order
    {
        $order = wc_create_order(array('status' => 'completed'));
        $order->set_billing_email('admin.test@example.com');
        $order->set_total('10');
        $order->save();
        Prosper202\OrderAttribution\Orders\MoneySync::sync($order->get_id());
        $this->orders[] = $order;
        return $order;
    }

    public function testWooCommercesListIsNarrowedByAdAndOnlyThatList(): void
    {
        $touch = Touches::store(bin2hex(random_bytes(16)), array('is_ad' => 2, 'platform' => 'reddit', 'source' => 'reddit'), time() - 60);
        $ours = $this->order();
        $other = $this->order();
        OrderRows::save($ours->get_id(), array('evidence' => 'browser', 'ad_touch_id' => $touch));
        OrderScreens::register();
        $_GET = array('page' => 'wc-orders', OrderScreens::COLUMN => 'reddit');
        $ids = static function (array $args) {
            return wc_get_orders($args + array('limit' => 200, 'return' => 'ids', 'status' => 'completed'));
        };
        try {
            if (get_option('woocommerce_custom_orders_table_enabled') === 'yes') {
                $this->assertSame(array($ours->get_id()), $ids(OrderScreens::markQuery(array())));
                $_GET[OrderScreens::COLUMN] = 'none';
                $none = $ids(OrderScreens::markQuery(array()));
                $this->assertContains($other->get_id(), $none);
                $this->assertNotContains($ours->get_id(), $none);
            } else {
                $GLOBALS['pagenow'] = 'edit.php';
                $query = new WP_Query();
                $GLOBALS['wp_the_query'] = $query;
                $this->assertSame(array($ours->get_id()), $query->query(array('post_type' => 'shop_order', 'post_status' => 'wc-completed', 'fields' => 'ids', 'posts_per_page' => 200)));
                $second = new WP_Query(array('post_type' => 'shop_order', 'post_status' => 'wc-completed', 'fields' => 'ids', 'posts_per_page' => 200));
                $this->assertContains($other->get_id(), $second->posts, 'a second query of the same page was narrowed too');
            }
            $_GET[OrderScreens::COLUMN] = 'reddit';
            $this->assertContains($other->get_id(), $ids(array()), 'another query of the same page was narrowed too');
            $_GET[OrderScreens::COLUMN] = "x' OR 1=1";
            $this->assertSame(array(), OrderScreens::markQuery(array()));
        } finally {
            $GLOBALS['wpdb']->delete(Schema::table('touches'), array('touch_id' => $touch), array('%d'));
        }
    }

    /** WooCommerce keeps the date of a checkout that was begun, or an order that was never paid, when it is placed days later. */
    public function testTheTimeFromClickToOrderEndsWhenTheOrderWasPlaced(): void
    {
        $order = $this->order();
        $now = time();
        $touch = Touches::store(bin2hex(random_bytes(16)), array('is_ad' => 2, 'platform' => 'google', 'source' => 'google', 'click_id_type' => 'gclid', 'click_id' => 'placed-later'), $now - 2 * HOUR_IN_SECONDS);
        $at = static function (int $time): string {
            return gmdate('Y-m-d H:i:s', $time);
        };
        $shown = function () use ($order): array {
            $_GET = array('search' => (string) $order->get_id());
            ob_start();
            OrdersTab::render();
            $list = wp_strip_all_tags(ob_get_clean());
            $_GET = array();
            ob_start();
            OrderScreens::box($order);
            return array($list, html_entity_decode(wp_strip_all_tags(str_replace('<', ' <', ob_get_clean()))));
        };
        $this->signIn('shop_manager');
        try {
            OrderRows::save($order->get_id(), array('ad_touch_id' => $touch, 'evidence' => 'browser', 'created_gmt' => $at($now - 3 * DAY_IN_SECONDS), 'placed_gmt' => $at($now)));
            list($list, $box) = $shown();
            $this->assertStringContainsString('clicked 2 hours before', $list);
            $this->assertStringContainsString('2 hours before the order', $box);
            $this->assertStringContainsString('Placed ' . Prosper202\OrderAttribution\Report\Words::moment($at($now)) . ' the order was begun before that', preg_replace('/\s+/u', ' ', $box));

            OrderRows::save($order->get_id(), array('created_gmt' => $at($now)));
            $this->assertStringNotContainsString('Placed', $shown()[1]);
        } finally {
            $GLOBALS['wpdb']->delete(Schema::table('touches'), array('touch_id' => $touch), array('%d'));
        }
    }

    public function testTheOrderBoxAddsUpARefundAndARenewal(): void
    {
        $first = $this->order();
        $renewal = $this->order();
        OrderRows::save($first->get_id(), array('gross' => 1000, 'refunded' => 250, 'net' => 750));
        OrderRows::save($renewal->get_id(), array('root_order_id' => $first->get_id(), 'kind' => 'renewal', 'gross' => 1000, 'net' => 1000));
        $this->signIn('shop_manager');
        ob_start();
        OrderScreens::box($first);
        $text = html_entity_decode(wp_strip_all_tags(str_replace('<', ' <', ob_get_clean())));
        $this->assertMatchesRegularExpression('/Order total\s+\$\s*10\.00\s+Refunded\s+−\s*\$\s*2\.50\s+Worth\s+\$\s*7\.50\s+1 renewal\s+\+\s*\$\s*10\.00\s+Worth with renewals\s+\$\s*17\.50/u', $text);
        ob_start();
        OrderScreens::box($renewal);
        $this->assertStringContainsString('renewal of order #' . $first->get_order_number(), ob_get_clean());
    }

    /** An order whose first visit came by Google and whose last ad was Meta's. */
    public function testTheChosenCreditStaysWithTheReportAndIsNamedOnTheOrders(): void
    {
        $meta = $this->touch(array('platform' => 'meta'));
        $google = $this->touch(array('platform' => 'google'), 3600);
        $order = $this->order();
        OrderRows::save($order->get_id(), array('evidence' => 'browser', 'ad_touch_id' => $meta, 'last_touch_id' => $meta, 'first_touch_id' => $google));
        $this->signIn('shop_manager');

        $_GET = array('tab' => 'ads', 'range' => 'today', 'credit' => 'first');
        $links = self::links(self::html(array(Menu::class, 'render')));
        $this->assertStringContainsString('range=today', $links['Orders']);
        $this->assertStringNotContainsString('credit', $links['Orders'], 'the tab carries the choice along');
        preg_match('/data-path="google".*?data-column="orders"[^>]*><a href="([^"]*)"/s', self::html(array(AdsTab::class, 'render')), $row);
        parse_str((string) wp_parse_url(html_entity_decode($row[1]), PHP_URL_QUERY), $behind);
        $this->assertSame(array('first', 'google'), array($behind['credit'], $behind['platform']), 'the row\'s own orders need it');

        $_GET = $behind;
        $shown = self::html(array(OrdersTab::class, 'render'));
        $this->assertStringContainsString('Each order here is shown with the first visit, ad or not, as chosen in the Ads report.', wp_strip_all_tags($shown));
        foreach (array('Show the last ad clicked, as everywhere else', 'Show all orders') as $words) {
            $this->assertStringNotContainsString('credit', self::links($shown)[$words]);
        }
        $this->assertSame('Came from (the first visit, ad or not)', $this->csv(array('credit' => 'first'), 'first')[0][5]);

        $_GET = array('tab' => 'orders', 'search' => (string) $order->get_id());
        $this->assertStringNotContainsString('Each order here is shown with', self::text(array(OrdersTab::class, 'render')));
        $this->assertSame(array('Came from', 'Meta (Facebook, Instagram)'), array_column($this->csv(array()), 5));
    }

    public function testABannerThatABrowserReportedIsNotShownAsAsked(): void
    {
        $now = time();
        update_option('prosper202_oa_banner_seen', array('banner' => 'OneTrust', 'at' => $now, 'none' => 0));
        foreach (array('auto' => Health::LOOK, 'always_ask' => Health::LOOK) as $mode => $state) {
            add_filter('option_prosper202_oa_settings', $set = static function ($settings) use ($mode) {
                return array('consent' => $mode) + (array) $settings;
            });
            add_filter('default_option_prosper202_oa_settings', $set);
            try {
                $check = Health::checks()[2];
            } finally {
                remove_filter('option_prosper202_oa_settings', $set);
                remove_filter('default_option_prosper202_oa_settings', $set);
            }
            $this->assertSame(array($state, 'No consent banner plugin found'), array($check['state'], $check['title']), $mode);
            $this->assertStringNotContainsString('OneTrust', $check['text']);
        }
    }

    public function testTheAnswerToAFileIsInsideItsOwnPart(): void
    {
        $this->signIn('shop_manager');
        $this->assertStringEndsWith('#name-file', $this->ask('prosper202_oa_names', array(), wp_create_nonce('prosper202_oa_names')));
        $_GET = array('tab' => 'setup');
        $page = self::html(array(Menu::class, 'render'));
        $this->assertSame(1, substr_count($page, 'No file arrived.'));
        $this->assertGreaterThan(strpos($page, 'id="name-file"'), strpos($page, 'No file arrived.'), 'the answer is above the part the page goes to');
        $this->assertStringNotContainsString('No file arrived.', self::html(array(Menu::class, 'render')), 'said twice');
    }

    public function testARenewalSaysTheFirstOrderWasPlacedByTheBrowser(): void
    {
        $this->signIn('shop_manager');
        $first = $this->order();
        $renewal = $this->order();
        $touch = $this->touch(array('platform' => 'google'));
        OrderRows::save($first->get_id(), array('evidence' => 'browser', 'ad_touch_id' => $touch));
        OrderRows::save($renewal->get_id(), array('root_order_id' => $first->get_id(), 'kind' => 'renewal'));
        $box = static function (WC_Order $order): string {
            return self::text(static function () use ($order) {
                OrderScreens::box($order);
            });
        };
        $this->assertStringContainsString('The browser that clicked the ad placed this order.', $box($first));
        $this->assertStringContainsString('The browser that clicked the ad placed the first order.', $box($renewal));
        $_GET = array('search' => (string) $renewal->get_id());
        $this->assertStringContainsString('title="The browser that clicked the ad placed the first order."', self::html(array(OrdersTab::class, 'render')));
        $this->assertSame('First order\'s ad', $this->csv(array())[1][13]);
    }

    /** The screen and the file say the same of an order whose buyer refused, or was erased. */
    public function testTheFileSaysNoMoreThanTheScreenOfARefusalOrAnErasure(): void
    {
        $order = $this->order();
        $touch = $this->touch(array('platform' => 'google'));
        foreach (array('No longer kept' => array('evidence' => 'erased', 'ad_touch_id' => $touch), 'Consent refused' => array('evidence' => 'no_consent', 'ad_touch_id' => 0)) as $words => $row) {
            OrderRows::save($order->get_id(), $row);
            $_GET = array('search' => (string) $order->get_id());
            $shown = self::text(array(OrdersTab::class, 'render'));
            $this->assertStringContainsString($words, $shown);
            $this->assertStringNotContainsString(' before ', $shown);
            $line = $this->csv(array())[1];
            $this->assertSame(array('', $words), array($line[12], $line[13]), 'click time and how it was matched');
        }
    }

    /** As a plugin for order numbers does. */
    public static function numbered($number, $order): string
    {
        return 'SHOP-' . $order->get_id();
    }

    public function testAnOrderHasOneNumberEverywhere(): void
    {
        $first = $this->order();
        $renewal = $this->order();
        OrderRows::save($first->get_id(), array('evidence' => 'browser', 'ad_touch_id' => $this->touch(array('platform' => 'google')), 'created_gmt' => gmdate('Y-m-d H:i:s', time() + 60)));
        OrderRows::save($renewal->get_id(), array('root_order_id' => $first->get_id(), 'kind' => 'renewal'));
        add_filter('woocommerce_order_number', array(self::class, 'numbered'), 10, 2);
        $number = 'SHOP-' . $first->get_id();
        $_GET = array('search' => (string) $renewal->get_id());
        $this->assertStringContainsString("Renewal of order #$number", self::text(array(OrdersTab::class, 'render')));
        $line = $this->csv(array())[1];
        $this->assertSame(array('SHOP-' . $renewal->get_id(), $number), array($line[0], $line[4]));
        $this->assertStringContainsString("order #$number,", Health::checks()[1]['text']);
    }

    /** A translation's capitals are part of its words: German nouns and names keep theirs. */
    public function testATranslatedTextIsShownAsItIsWritten(): void
    {
        $this->signIn('shop_manager');
        $order = $this->order();
        $order->set_status('pending');
        $order->save();
        $touch = $this->touch(array('platform' => 'google', 'campaign_id' => '5150'));
        OrderRows::save($order->get_id(), array('evidence' => 'none', 'ad_touch_id' => 0, 'woo_source' => 'organic:google', 'status' => 'pending', 'counted' => 0));
        $own = array('Unpaid search on %s' => 'Google-Suche bei %s', 'WooCommerce does not know' => 'WooCommerce weiß es nicht', 'Campaign' => 'Kampagne', 'Pending payment' => 'Zahlung steht aus');
        $translate = static function ($text, $english) use ($own) {
            return $own[$english] ?? $text;
        };
        add_filter('gettext', $translate, 10, 2);
        add_filter('wc_order_statuses', $statuses = static function ($all) {
            return array('wc-pending' => 'Zahlung steht aus') + $all;
        });
        $box = static function () use ($order): string {
            return self::text(static function () use ($order) {
                OrderScreens::box($order);
            });
        };
        try {
            $this->assertStringContainsString('Google-Suche bei google', $box());
            $this->assertStringContainsString('Zahlung steht aus', $box());
            OrderRows::save($order->get_id(), array('woo_source' => ''));
            $this->assertStringNotContainsString('wooCommerce', $box());
            $_GET = array('tab' => 'ads', 'range' => 'today');
            $rows = self::html(static function () {
                AdsTab::renderBelow('google');
            });
            $this->assertMatchesRegularExpression('/<label [^>]*>[^<]*Kampagne 5150/', $rows);
        } finally {
            remove_filter('gettext', $translate, 10);
            remove_filter('wc_order_statuses', $statuses);
        }
    }

    /** Whoever WooCommerce lets see its orders sees the ad in the list and on the order. */
    public function testStaffWhoEditOrdersSeeTheSameInTheListAndOnTheOrder(): void
    {
        $order = $this->order();
        OrderRows::save($order->get_id(), array('evidence' => 'browser', 'ad_touch_id' => $this->touch(array('platform' => 'meta', 'is_ad' => 1))));
        $this->signIn('customer');
        wp_get_current_user()->add_cap('edit_shop_orders');
        $this->assertFalse(current_user_can('manage_woocommerce'));
        $box = self::html(static function () use ($order) {
            OrderScreens::box($order);
        });
        $this->assertStringContainsString('Meta (Facebook, Instagram)', $box);
        $this->assertStringContainsString('did not say whether it was an ad', $box);
        $this->assertStringNotContainsString('page=prosper202', $box, 'a link to a page they may not open');
        $this->assertStringContainsString('Meta (Facebook, Instagram)', self::html(static function () use ($order) {
            OrderScreens::column(OrderScreens::COLUMN, $order);
        }));
    }

    public function testAPageOfWooCommercesListIsReadAtOnce(): void
    {
        $touch = $this->touch(array('platform' => 'google', 'campaign_id' => '5150'));
        $shown = function (int $count) use ($touch): array {
            while (count($this->orders) < $count) {
                OrderRows::save($this->order()->get_id(), array('evidence' => 'browser', 'ad_touch_id' => $touch));
            }
            $args = array('limit' => $count, 'status' => 'completed', 'orderby' => 'id', 'order' => 'DESC');
            if (get_option('woocommerce_custom_orders_table_enabled') === 'yes') {
                $page = wc_get_orders(OrderScreens::markQuery($args + array('paginate' => true)))->orders;
            } else {
                $GLOBALS['wp_query'] = new WP_Query(array('post_type' => 'shop_order', 'post_status' => 'wc-completed', 'posts_per_page' => $count, 'orderby' => 'ID', 'order' => 'DESC'));
                $page = wp_list_pluck($GLOBALS['wp_query']->posts, 'ID');
            }
            $this->assertCount($count, $page);
            $queries = 0;
            add_filter('query', $counting = static function ($sql) use (&$queries) {
                $queries += strpos($sql, 'prosper202_') !== false ? 1 : 0;
                return $sql;
            });
            $cells = array();
            foreach ($page as $order) {
                $cells[] = self::text(static function () use ($order) {
                    OrderScreens::column(OrderScreens::COLUMN, $order);
                });
            }
            remove_filter('query', $counting);
            return array($queries, $cells);
        };
        $was = $GLOBALS['wp_query'] ?? null;
        OrderScreens::register();
        try {
            list($few) = $shown(3);
            list($many, $cells) = $shown(12);
            $this->assertSame(array_fill(0, 12, 'Google Ads Campaign 5150'), $cells);
            $this->assertSame($few, $many, 'more orders on the page cost more queries');
            $this->assertLessThanOrEqual(4, $many);
        } finally {
            $GLOBALS['wp_query'] = $was;
        }
    }

    public function testWhatCouldNotBeReadIsNotCalledUnknown(): void
    {
        $this->signIn('shop_manager');
        global $wpdb;
        $order = $this->order();
        OrderRows::save($order->get_id(), array('evidence' => 'browser', 'ad_touch_id' => $this->touch(array('platform' => 'google'))));
        $break = static function ($sql) {
            return strpos($sql, 'prosper202_touches') !== false ? 'SELECT nothing FROM nowhere_at_all' : $sql;
        };
        add_filter('query', $break);
        $quiet = $wpdb->suppress_errors(true);
        try {
            foreach (array('box' => array($order), 'column' => array(OrderScreens::COLUMN, $order)) as $method => $with) {
                $said = self::text(static function () use ($method, $with) {
                    OrderScreens::$method(...$with);
                });
                $this->assertMatchesRegularExpression('/could not be read|did not answer/', $said, $method);
            }
        } finally {
            remove_filter('query', $break);
            $wpdb->suppress_errors($quiet);
            $wpdb->last_error = '';
        }
    }

    public function testTheListsFilterBeginsWithAllOrders(): void
    {
        $this->assertMatchesRegularExpression('/<option value="">All orders<\/option>/', self::html(static function () {
            OrderScreens::filterOnTables('shop_order', 'top');
        }));
    }
}
