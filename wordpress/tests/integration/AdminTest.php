<?php

use PHPUnit\Framework\TestCase;
use Prosper202\OrderAttribution\Admin\Actions;
use Prosper202\OrderAttribution\Admin\AdsTab;
use Prosper202\OrderAttribution\Admin\Health;
use Prosper202\OrderAttribution\Admin\Menu;
use Prosper202\OrderAttribution\Admin\OrderScreens;
use Prosper202\OrderAttribution\Admin\OrdersTab;
use Prosper202\OrderAttribution\Admin\RangeForm;
use Prosper202\OrderAttribution\Admin\SettingsTab;
use Prosper202\OrderAttribution\Admin\SetupTab;
use Prosper202\OrderAttribution\Background;
use Prosper202\OrderAttribution\Capture\Consent;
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
        delete_option('prosper202_oa_waits_for'); // What browsers told this store before.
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
        // The number may be in another order's address too.
        $from = array_column($this->csv(array()), 5, 0);
        $this->assertSame(array('Came from', 'Meta (Facebook, Instagram)'), array(reset($from), $from[$order->get_id()]));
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

    /** Its sign stays for the tests that follow, so its own switch, which is asked for too, is off for them. */
    public function testABannerNobodyCanReadIsSaidToBeOne(): void
    {
        $switch = '0';
        add_filter('pre_option_gdpr_enable_popup', static function () use (&$switch) { return $switch; });
        defined('GDPR_FRAMEWORK_VERSION') || define('GDPR_FRAMEWORK_VERSION', '1');
        $this->assertSame('No consent banner plugin found', Health::checks()[2]['title'], 'there, and not switched on');
        $switch = '1';
        try {
            $check = Health::checks()[2];
            update_option(Consent::ANSWERED, 'GDPR Framework');
            $after = Health::checks()[2]['title'];
        } finally {
            $switch = '0';
        }
        $this->assertSame(array(Health::LOOK, 'Prosper202 cannot read GDPR Framework'), array($check['state'], $check['title']));
        $this->assertStringContainsString('no ad click is recorded', $check['text']);
        $this->assertSame('GDPR Framework is asked first', $after, 'it answers through an interface after all');
    }

    public function testNoScreenPromisesWhatOnlySomeBannersCanDo(): void
    {
        $this->signIn('shop_manager');
        $_GET = array('tab' => 'settings');
        $shown = self::text(array(SettingsTab::class, 'render'));
        $this->assertStringContainsString('This works only with a banner Prosper202 can read', $shown);
        $this->assertStringContainsString('because a Google tag says so', $shown);
        $said = Health::checks()[2]['text'];
        $this->assertStringNotContainsString('recorded at once', $said);
        $this->assertStringNotContainsString('Always wait', $said, 'no way out for a banner that cannot be read');
    }

    public function testALinkIsReadAsTheReportReadsIt(): void
    {
        $this->signIn('shop_manager');
        $ask = static function (string $link): string {
            $_GET = array('tab' => 'setup', 'link' => $link);
            return self::text(array(Menu::class, 'render'));
        };
        $meta = $ask(home_url('/?utm_source=fb&utm_medium=paid_social&utm_campaign=Spring&utm_id=11&utm_term=Home+cooks&utm_content=Mug&ad_group_id=41&ad_id=51&fbclid=Abc_1234567890'));
        $this->assertStringContainsString('Campaign Spring (11) Ad set Home cooks (41) Ad Mug (51)', $meta);
        $this->assertStringContainsString('Ad group 41', $ask(home_url('/?utm_source=google&utm_medium=cpc&utm_term=mug&ad_group_id=41&gclid=Abc_1234567890')), 'on Google that is the word searched for');
        foreach (SetupTab::platforms() as $platform => $one) {
            $this->assertStringContainsString('An ad click would be recorded.', $ask(home_url('/?' . str_replace(array('{', '}', '__'), '', $one['text']))), $platform);
            $this->assertStringContainsString('This is the text for your ad platform, not an address.', $ask($one['text']), $platform);
        }
        $this->assertStringContainsString('nothing after a question mark', $ask(home_url('/shop/')));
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

    /** WooCommerce lists no order of the trash unless it is asked for it, and opens none. */
    public function testAnOrderInTheTrashIsSaidToBeThere(): void
    {
        $this->signIn('administrator');
        $orders = array('trash' => $this->order(), 'deleted' => $this->order(), 'strange' => $this->order());
        $renewal = $this->order();
        foreach ($orders as $how => $order) {
            $order->set_billing_first_name('Ada' . $how);
            $order->save();
            $orders[$how] = $order->get_id();
        }
        $orders += array('renewal' => $renewal->get_id());
        foreach (array('trash' => 'trash', 'strange' => 'a-plugins-own') as $how => $status) {
            wc_get_order($orders[$how])->delete(false);
            $this->assertSame('trash', wc_get_order($orders[$how])->get_status());
            if ($status !== 'trash') {
                global $wpdb;
                Prosper202\OrderAttribution\Orders\Store::usesOrderTables() ? $wpdb->update($wpdb->prefix . 'wc_orders', array('status' => "wc-$status"), array('id' => $orders[$how]))
                    : $wpdb->update($wpdb->posts, array('post_status' => "wc-$status"), array('ID' => $orders[$how]));
            }
        }
        wp_cache_flush();
        wc_get_order($orders['deleted'])->delete(true);
        Prosper202\OrderAttribution\Orders\MoneySync::flush();
        $common = array('created_gmt' => gmdate('Y-m-d H:i:s'), 'synced_gmt' => gmdate('Y-m-d H:i:s'), 'counted' => 0);
        OrderRows::save($orders['trash'], array('status' => 'trash', 'root_order_id' => $orders['trash']) + $common);
        OrderRows::save($orders['strange'], array('status' => 'a-plugins-own', 'root_order_id' => $orders['strange']) + $common);
        OrderRows::save($orders['deleted'], array('status' => 'completed', 'root_order_id' => $orders['deleted']) + $common);
        OrderRows::save($orders['renewal'], array('root_order_id' => $orders['trash'], 'kind' => 'renewal'));
        $_GET = array('uncounted' => '1');
        $list = self::html(array(OrdersTab::class, 'render'));
        $shown = array();
        foreach ($orders as $how => $id) {
            $this->assertSame(1, preg_match('~<th scope="row" role="rowheader">(<a [^>]*>)?#' . $id . '\b.*?</th>~s', $list, $found), $how);
            $shown[$how] = array(!empty($found[1]), trim(preg_replace('/\s+/', ' ', wp_strip_all_tags(str_replace('<', ' <', $found[0])))));
        }
        $gone = '(no longer in WooCommerce)';
        $this->assertSame(array(false, true), array($shown['trash'][0], strpos($shown['trash'][1], "#{$orders['trash']} Adatrash") === 0));
        $this->assertStringContainsString('In the trash, so not counted', $shown['trash'][1]);
        $this->assertStringNotContainsString($gone, $shown['trash'][1]);
        $this->assertSame(array(true, true), array($shown['strange'][0], strpos($shown['strange'][1], "#{$orders['strange']} Adastrange") === 0));
        $this->assertSame(array(false, true), array($shown['deleted'][0], strpos($shown['deleted'][1], "#{$orders['deleted']} $gone") === 0));
        $this->assertSame('In the trash', array_column($this->csv(array('uncounted' => '1')), 2, 0)[$orders['trash']]);
        $box = self::html(static function () use ($renewal) {
            OrderScreens::box(wc_get_order($renewal->get_id()));
        });
        $this->assertStringContainsString("This is a renewal of order #{$orders['trash']}", $box);
        $this->assertStringNotContainsString('<a ', $box);
    }

    /** @dataProvider reasons */
    public function testAnOrderWithoutAnAdSaysWhyWhereItIsKnown(string $evidence, string $words, string $sentence): void
    {
        $this->signIn('administrator');
        $order = $this->order();
        $other = $this->order();
        $renewal = $this->order();
        OrderRows::save($order->get_id(), array('evidence' => $evidence, 'ad_touch_id' => 0, 'last_touch_id' => 0, 'first_touch_id' => 0));
        OrderRows::save($other->get_id(), array('evidence' => 'none', 'ad_touch_id' => 0, 'last_touch_id' => 0, 'first_touch_id' => 0));
        OrderRows::save($renewal->get_id(), array('root_order_id' => $order->get_id(), 'kind' => 'renewal', 'evidence' => 'none'));
        foreach (array(array($order, true), array($renewal, true), array($other, false)) as $case) {
            $_GET = array('search' => (string) $case[0]->get_id());
            // The number may be in another order's address too.
            $this->assertSame(1, preg_match('~#' . $case[0]->get_id() . '</a>.*?</tr>~s', self::html(array(OrdersTab::class, 'render')), $found));
            $list = $found[0];
            $this->assertSame($case[1], strpos($list, 'title="' . $sentence . '">' . $words . '<') !== false);
            $this->assertSame(!$case[1], strpos($list, 'not matched') !== false);
            $box = self::text(static function () use ($case) {
                OrderScreens::box($case[0]);
            });
            $this->assertSame($case[1], strpos($box, html_entity_decode($sentence, ENT_QUOTES)) !== false);
            $this->assertSame($case[1] ? $words : '', array_column($this->csv(array()), 13, 0)[$case[0]->get_id()]);
        }
        $_GET = array('evidence' => $evidence);
        $this->assertSame($evidence, OrdersTab::filters()['evidence']);
        $list = self::html(array(OrdersTab::class, 'render'));
        $this->assertStringContainsString("<option value=\"$evidence\" selected='selected'>No: ", $list);
        $this->assertStringContainsString('#' . $order->get_id() . '</a>', $list);
        $this->assertStringNotContainsString('#' . $other->get_id() . '</a>', $list);
    }

    public function reasons(): array
    {
        return array(
            'refused' => array('no_consent', 'Consent refused', 'This shopper did not agree to be remembered, so no ad is looked for.'),
            'no answer' => array('no_answer', 'Banner not answered', 'No answer to the cookie banner was found when this was ordered, so what that browser had clicked could not be used.'),
            'staff' => array('staff', 'Bought by staff', 'Somebody signed in as the store&#039;s staff went through the checkout. What staff click is not recorded.'),
        );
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

    /** @return array{type: string, words: string} what "Check now" answers */
    private function checkNow(): array
    {
        $this->assertStringStartsWith('went to ', $this->ask('prosper202_oa_run', array(), wp_create_nonce('prosper202_oa_run')));
        return array_intersect_key(get_transient('prosper202_oa_flash_' . get_current_user_id()), array('type' => 1, 'words' => 1));
    }

    public function testCheckNowSaysWhatCameOfIt(): void
    {
        global $wpdb;
        for ($i = 0; $i < 20 && !Background::run(30)['finished']; $i++) {
            continue;
        }
        $this->signIn('shop_manager');
        $good = array('type' => 'success', 'words' => 'Checked. Every order is up to date.');
        $this->assertSame($good, $this->checkNow());

        $order = $this->order();
        // It has a row, from before; only what has changed since is missing.
        $wpdb->update(Schema::table('orders'), array('gross' => 1), array('order_id' => $order->get_id()));
        $break = static function ($total, $one) use ($order) {
            if ($one->get_id() === $order->get_id()) {
                throw new Exception('another plugin breaks on this order');
            }
            return $total;
        };
        add_filter('woocommerce_order_get_total', $break, 10, 2);
        $said = $this->checkNow();
        $shown = array_column(Health::checks(), 'text', 'title');
        remove_filter('woocommerce_order_get_total', $break);
        $this->assertSame(array('error', 'Checked. 1 order could not be read; every other one is up to date. The reason is under WooCommerce > Status > Logs > prosper202.'), array_values($said));
        $this->assertSame('1 order is missing from these reports or out of date in them. The reason is under WooCommerce > Status > Logs > prosper202.', $shown['Some orders could not be read']);
        $this->assertSame($good, $this->checkNow());

        $quiet = $wpdb->suppress_errors(true);
        foreach (array('SELECT o.order_id, o.kind, o.evidence' => 'of an order', 'SELECT option_value FROM' => 'of the lock') as $read => $what) {
            add_filter('query', $refuse = static function ($sql) use ($read) {
                return strpos($sql, $read) === 0 && ($read[7] === 'o' && $read[8] === '.' || strpos($sql, Background::LOCK)) ? 'SELECT nothing FROM nowhere_at_all' : $sql;
            });
            $said = $this->checkNow();
            remove_filter('query', $refuse);
            $this->assertSame('error', $said['type'], "a failed read $what");
            $this->assertStringStartsWith('A part of the check failed', $said['words']);
            $this->assertSame($what === 'of an order', in_array('The last check was cut short', array_column(Health::checks(), 'title'), true), $what);
            $this->assertSame($good, $this->checkNow());
            $this->assertNotContains('The last check was cut short', array_column(Health::checks(), 'title'));
        }
        $wpdb->suppress_errors($quiet);
        $wpdb->last_error = '';
        $this->assertSame($good, $this->checkNow());

        // An order that ended two runs is tried again when asked.
        $wpdb->delete(Schema::table('orders'), array('order_id' => $order->get_id()));
        update_option(Background::PLACE, array('deaths' => array($order->get_id() => array(2, time()))) + get_option(Background::PLACE));
        $this->assertSame(1, Background::run(30)['skipped']);
        $this->assertSame($good, $this->checkNow());
        $this->assertNotNull(OrderRows::get($order->get_id()));
    }

    public function testAnAdKnownOnlyFromWooCommercesRecordIsNotCalledAClickSeen(): void
    {
        $before = Health::lastClick();
        $order = $this->order();
        foreach (array('' => 'The tags of the ad\'s link were in WooCommerce\'s own record of the visit.', 'Kept_1' => 'The ad\'s click id was in WooCommerce\'s own record of the visit.') as $clickId => $sentence) {
            $touch = $this->touch(array('platform' => 'google', 'campaign' => 'Spring', 'click_id' => $clickId, 'seen_by' => 'woo'), $clickId === '' ? 2 : 1);
            OrderRows::save($order->get_id(), array('evidence' => 'woocommerce', 'ad_touch_id' => $touch));
            $this->assertStringContainsString($sentence, self::text(static function () use ($order) {
                OrderScreens::box($order);
            }));
            $export = wp_list_pluck(array_column(Prosper202\OrderAttribution\Privacy\PersonalData::export('admin.test@example.com')['data'], 'data', 'item_id')['prosper202-order-' . $order->get_id()], 'value', 'name');
            $this->assertSame($sentence, $export['How it was matched']);
            $why = new ReflectionMethod(Prosper202\OrderAttribution\Cli::class, 'explain');
            $why->setAccessible(true);
            $this->assertStringContainsString('visit holds ' . ($clickId === '' ? 'the tags of the ad\'s link' : 'the ad\'s click id') . '.', implode(' ', $why->invoke(null, OrderRows::get($order->get_id()))));
        }
        $this->assertSame($before, Health::lastClick());
        if ($before === null) {
            $this->assertSame('No ad click seen since you installed this', Health::checks()[0]['title'], 'the report shows clicks, and this must not say there are none');
            $this->assertMatchesRegularExpression('/^The \d+ ad clicks? in the report (is|are) from WooCommerce\'s own record/', Health::checks()[0]['text']);
        }
        $this->touch(array('platform' => 'meta', 'seen_by' => 'server'), 0);
        $this->assertSame('meta', Health::lastClick()['platform']);
        $this->assertSame('Ad clicks arrive', Health::checks()[0]['title']);
    }

    /** @return array{0: int, 1: array<string, string>, 2: string} status, headers and body, as the signed-in owner's browser gets them */
    private function download(string $action, array $fields): array
    {
        $user = get_current_user_id();
        $until = time() + 600;
        $token = WP_Session_Tokens::get_instance($user)->create($until);
        $signed = array(AUTH_COOKIE => wp_generate_auth_cookie($user, $until, 'auth', $token), LOGGED_IN_COOKIE => wp_generate_auth_cookie($user, $until, 'logged_in', $token));
        $_COOKIE[LOGGED_IN_COOKIE] = $signed[LOGGED_IN_COOKIE];
        $nonce = wp_create_nonce($action);
        unset($_COOKIE[LOGGED_IN_COOKIE]);
        $headers = array();
        $ask = curl_init('http://' . getenv('P202_STORE_HOST') . '/wp-admin/admin-post.php?' . http_build_query(array('action' => $action, '_wpnonce' => $nonce) + $fields));
        curl_setopt_array($ask, array(
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_PROXY => '', CURLOPT_COOKIE => http_build_query($signed, '', '; '),
            CURLOPT_HEADERFUNCTION => static function ($ask, $line) use (&$headers) {
                list($name, $value) = array_map('trim', explode(':', $line, 2)) + array('', '');
                $headers[strtolower($name)] = $value;
                return strlen($line);
            },
        ));
        $body = curl_exec($ask);
        $this->assertNotFalse($body, curl_error($ask));
        return array(curl_getinfo($ask, CURLINFO_RESPONSE_CODE), $headers, $body);
    }

    public function testAFileIsSentWholeOrNotAtAll(): void
    {
        global $wpdb;
        $first = 800000000;
        $fault = WPMU_PLUGIN_DIR . '/ord-fault.php';
        $left = static function (): array {
            clearstatcache();
            return glob(get_temp_dir() . 'p202*') ?: array();
        };
        $before = $left();
        $days = array('range' => 'custom', 'from' => '2018-05-01', 'to' => '2018-05-31');
        // A background run started by one of these requests would remove rows that have no order.
        $wpdb->replace($wpdb->options, array('option_name' => Background::LOCK, 'option_value' => (time() + 120) . '.test', 'autoload' => 'no'));
        try {
            for ($i = 0; $i < 620; $i++) {
                OrderRows::save($first + $i, array('root_order_id' => $first + $i, 'kind' => 'order', 'created_gmt' => '2018-05-10 00:00:00', 'evidence' => 'none', 'woo_source' => 'organic:bing', 'status' => 'completed', 'counted' => 1, 'currency' => 'USD', 'decimals' => 2, 'gross' => 100, 'net' => 100, 'synced_gmt' => '2018-05-10 00:00:00'));
            }
            $this->signIn('shop_manager');
            list($status, $headers, $file) = $this->download('prosper202_oa_orders_csv', $days);
            $this->assertSame(array(200, 'text/csv; charset=utf-8'), array($status, $headers['content-type']));
            $this->assertSame(621, substr_count($file, "\r\n"));
            $this->assertSame((string) strlen($file), $headers['content-length']);
            $this->assertStringStartsWith("\xEF\xBB\xBFOrder,", $file);

            // Behind a buffer that cannot be ended.
            file_put_contents($fault, '<?php if (strpos($_SERVER["REQUEST_URI"] ?? "", "_csv")) { add_action("admin_init", static function () { ob_start(null, 0, 0); set_time_limit(5); }); }');
            sleep(3);
            $this->assertSame($file, $this->download('prosper202_oa_orders_csv', $days)[2]);

            // The second page of orders cannot be read, or a plugin breaks at the last order, where nothing else holds
            // back what is printed: nothing of the file, and why.
            foreach (array(
                'add_filter("query", static function ($sql) { static $n = 0; $GLOBALS["wpdb"]->suppress_errors(true); return strpos($sql, "LIMIT 500") && strpos($sql, "prosper202_orders") && ++$n === 2 ? "SELECT nothing FROM nowhere_at_all" : $sql; });',
                'add_action("admin_init", static function () { while (ob_get_level()) { ob_end_clean(); } }); add_filter("wc_order_statuses", static function ($all) { static $n = 0; echo str_repeat("a warning that is shown ", 500); if (++$n === 620) { throw new Error("planted"); } return $all; });',
            ) as $how) {
                file_put_contents($fault, '<?php if (strpos($_SERVER["REQUEST_URI"] ?? "", "_csv")) { ' . $how . ' }');
                sleep(3);
                list($status, $headers, $file) = $this->download('prosper202_oa_orders_csv', $days);
                $this->assertSame(500, $status, $how);
                $this->assertStringContainsString('The file could not be made, so nothing was downloaded.', $file);
                $this->assertStringNotContainsString('attachment', $headers['content-disposition'] ?? '');
                $this->assertStringNotContainsString($first . ',', $file);
            }
            $this->assertSame($before, $left());
        } finally {
            is_file($fault) && unlink($fault);
            $wpdb->delete($wpdb->options, array('option_name' => Background::LOCK));
            $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE order_id BETWEEN %d AND %d', Schema::table('orders'), $first, $first + 619));
        }
    }

    public function testWhoeverAsksForAVeryLongFileIsToldBefore(): void
    {
        $this->signIn('shop_manager');
        $this->order();
        foreach (array(1 => false, 100000 => false, 100001 => true) as $orders => $isTold) {
            add_filter('query', $count = static function ($sql) use ($orders) {
                return preg_replace("/^SELECT COUNT\\(\\*\\) AS n, COALESCE\\(SUM\\(CASE WHEN o.kind/", "SELECT $orders AS n, COALESCE(SUM(CASE WHEN o.kind", $sql);
            });
            try {
                $html = self::html(array(Prosper202\OrderAttribution\Admin\OrdersTab::class, 'render'));
            } finally {
                remove_filter('query', $count);
            }
            $this->assertStringContainsString('Download as CSV', $html);
            $this->assertSame($isTold, strpos($html, 'choose fewer days and download it in parts') !== false, (string) $orders);
        }
    }

    public function testAFileThatIsTooMuchForTheServerSaysWhatToDo(): void
    {
        $fault = WPMU_PLUGIN_DIR . '/ord-fault.php';
        $days = array('range' => 'custom', 'from' => '2018-05-01', 'to' => '2018-05-31');
        $this->signIn('shop_manager');
        $mail = get_option('recovery_mode_email_last_sent');
        try {
            file_put_contents($fault, '<?php add_filter("prosper202_oa_report_rows", static function ($rows) { while (true) { $rows[] = str_repeat("x", 1000000); } });');
            sleep(3);
            list($status, $headers, $page) = $this->download('prosper202_oa_report_csv', $days);
            $this->assertSame(500, $status);
            $this->assertArrayNotHasKey('content-disposition', $headers);
            $this->assertStringContainsString('so nothing was downloaded. Go back and choose fewer days.', $page);
            $this->assertStringNotContainsString('critical error', $page);
        } finally {
            unlink($fault);
            $mail === false ? delete_option('recovery_mode_email_last_sent') : update_option('recovery_mode_email_last_sent', $mail);
        }
    }

    public function testAFileIsMadeWithTheMemoryOfAnAdminPage(): void
    {
        $was = ini_get('memory_limit');
        $limit = static function () {
            return '900M';
        };
        $die = static function () {
            return static function ($words) {
                throw new RuntimeException($words);
            };
        };
        add_filter('admin_memory_limit', $limit);
        add_filter('wp_die_handler', $die);
        $during = '';
        $lines = static function () use (&$during) {
            $during = ini_get('memory_limit');
            throw new Error('planted');
            yield array();
        };
        try {
            Prosper202\OrderAttribution\Report\Csv::send('test.csv', $lines());
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('nothing was downloaded', $e->getMessage());
        } finally {
            remove_filter('admin_memory_limit', $limit);
            remove_filter('wp_die_handler', $die);
            remove_all_filters('wp_php_error_message');
            ini_set('memory_limit', $was);
        }
        $this->assertSame('900M', $during);
    }

    public function testTheListsFilterBeginsWithAllOrders(): void
    {
        $this->assertMatchesRegularExpression('/<option value="">All orders<\/option>/', self::html(static function () {
            OrderScreens::filterOnTables('shop_order', 'top');
        }));
    }
}
