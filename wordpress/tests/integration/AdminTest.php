<?php

use PHPUnit\Framework\TestCase;
use Prosper202\OrderAttribution\Admin\Actions;
use Prosper202\OrderAttribution\Admin\AdsTab;
use Prosper202\OrderAttribution\Admin\Menu;
use Prosper202\OrderAttribution\Admin\OrderScreens;
use Prosper202\OrderAttribution\Admin\OrdersTab;
use Prosper202\OrderAttribution\Labels;
use Prosper202\OrderAttribution\OrderRows;
use Prosper202\OrderAttribution\Schema;
use Prosper202\OrderAttribution\Touches;

final class AdminTest extends TestCase
{
    /** @var int[] */
    private $users = array();
    /** @var WC_Order[] */
    private $orders = array();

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
        $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE name LIKE 'T: %%'", Schema::table('labels')));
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
        $this->assertMatchesRegularExpression('/Paid\s+\$\s*10\.00\s+Refunded\s+−\s*\$\s*2\.50\s+1 renewal\s+\+\s*\$\s*10\.00\s+Worth\s+\$\s*17\.50/u', $text);
        ob_start();
        OrderScreens::box($renewal);
        $this->assertStringContainsString('renewal of order #' . $first->get_order_number(), ob_get_clean());
    }
}
