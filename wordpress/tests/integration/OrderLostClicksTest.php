<?php

use PHPUnit\Framework\TestCase;
use Prosper202\OrderAttribution\Admin\Health;
use Prosper202\OrderAttribution\Background;
use Prosper202\OrderAttribution\Identities;
use Prosper202\OrderAttribution\Orders\Recorder;
use Prosper202\OrderAttribution\Plugin;
use Prosper202\OrderAttribution\Report\Orders;
use Prosper202\OrderAttribution\Report\Query;
use Prosper202\OrderAttribution\Report\Range;
use Prosper202\OrderAttribution\Schema;
use Prosper202\OrderAttribution\Touches;

require_once __DIR__ . '/OrderHelpers.php';

/** The table of ad clicks is lost or older than the orders, as after a move or a partial restore, and counts from a lower number again. */
final class OrderLostClicksTest extends TestCase
{
    use OrderHelpers {
        setUp as private helpersUp;
        tearDown as private helpersDown;
    }

    protected function setUp(): void
    {
        $this->helpersUp();
        foreach (array(Background::PLACE => array(), Background::STATUS => array(), Background::LOOKED => time()) as $name => $value) {
            $this->option($name, $value);
        }
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['current_screen']);
        self::assertTrue(Schema::install());
        $this->helpersDown();
    }

    /** @return WC_Order[] each placed by a browser of its own, which came by an ad an hour before */
    private function orders(int $count): array
    {
        $orders = array();
        for ($i = 0; $i < $count; $i++) {
            $visitor = $this->visitor();
            $this->seenAt($visitor, time() - 7200);
            $this->browser($visitor);
            $order = $this->order($this->email(), array('status' => 'processing'));
            $this->assertSame('browser', $this->checkout($order)['evidence']);
            $this->age($order, time() - 3600);
            $orders[] = $order;
        }
        $_COOKIE = array();
        $this->nextRequest();
        return $orders;
    }

    private function adOf(WC_Order $order): int
    {
        return (int) $this->row($order)['ad_touch_id'];
    }

    private static function group(WC_Order $order): string
    {
        return Orders::one($order->get_id())['group'];
    }

    private static function checkAll(): void
    {
        for ($i = 0; $i < 20 && !Background::run(30)['finished']; $i++) {
            continue;
        }
    }

    /** @dataProvider losses */
    public function testALostClicksNumberIsNotGivenToAnother(string $how): void
    {
        global $wpdb;
        $touches = Schema::table('touches');
        list($kept, $lost, $known) = $this->orders(3);
        // WooCommerce kept this one's visit.
        $known->update_meta_data('_wc_order_attribution_source_type', 'utm');
        $known->update_meta_data('_wc_order_attribution_session_entry', home_url('/?gclid=Known_' . $known->get_id()));
        $known->update_meta_data('_wc_order_attribution_session_start_time', gmdate('Y-m-d H:i:s', time() - 7200));
        $known->save();
        $numbers = array_map(array($this, 'adOf'), array($kept, $lost, $known));
        update_option(Background::PLACE, array('identity' => PHP_INT_MAX, 'prune_id' => 5));
        if ($how === 'dropped') {
            $wpdb->query("DROP TABLE $touches");
            // The next page of the owner's makes it again.
            require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
            require_once ABSPATH . 'wp-admin/includes/screen.php';
            $GLOBALS['current_screen'] = WP_Screen::get('dashboard');
            $hasTables = new ReflectionMethod(Plugin::class, 'hasTables');
            $hasTables->setAccessible(true);
            $this->assertTrue($hasTables->invoke(null));
            $this->assertFalse(get_option(Background::PLACE), 'it counted up to the old numbers');
            remove_all_actions('admin_notices');
        } elseif ($how === 'emptied') {
            $wpdb->query("TRUNCATE TABLE $touches");
        } else {
            $wpdb->query("DELETE FROM $touches WHERE touch_id > $numbers[0]");
            // InnoDB takes the highest there is instead.
            $wpdb->query("ALTER TABLE $touches AUTO_INCREMENT = 1");
        }

        $strangers = array();
        for ($i = 0; $i < 3; $i++) {
            $strangers[] = $this->touch($this->visitor(), time() - 60);
        }
        $this->assertSame(array(), array_intersect($strangers, $numbers));
        $this->assertGreaterThan(max($numbers), min($strangers));
        $this->assertSame(range($strangers[0], $strangers[0] + 2), $strangers, 'the counter goes on from there');
        $this->assertSame('3', $wpdb->get_var("SELECT COUNT(*) FROM $touches WHERE touch_id > $numbers[2]"), 'nothing but the clicks is left behind');
        $isOlder = $how === 'restored from an older copy';
        $this->assertSame(array($isOlder ? 'ad' : 'none', 'none', 'none'), array(self::group($kept), self::group($lost), self::group($known)));

        // The next run sees to the orders, and reads again what WooCommerce kept.
        self::checkAll();
        $this->assertSame($isOlder ? array('browser', $numbers[0]) : array('none', 0), array($this->row($kept)['evidence'], $this->adOf($kept)));
        $this->assertSame(array('none', 0), array($this->row($lost)['evidence'], $this->adOf($lost)));
        $this->assertSame(array('woocommerce', 'ad'), array($this->row($known)['evidence'], self::group($known)));
        $this->assertSame('Known_' . $known->get_id(), Touches::get($this->adOf($known))['click_id']);
        $this->assertNotContains($this->adOf($known), array_merge($numbers, $strangers));
        $changed = count($this->events);
        self::checkAll();
        $this->assertCount($changed, $this->events, 'once is enough');
    }

    public function losses(): array
    {
        return array('dropped' => array('dropped'), 'emptied' => array('emptied'), 'restored' => array('restored from an older copy'));
    }

    public function testTheNextNumberPassesEveryNumberAnOrderNames(): void
    {
        global $wpdb;
        list($order) = $this->orders(1);
        $ad = $this->adOf($order);
        foreach (array('last_touch_id' => $ad + 40, 'first_touch_id' => $ad + 20) as $column => $number) {
            $wpdb->update(Schema::table('orders'), array($column => $number), array('order_id' => $order->get_id()));
            $wpdb->query('TRUNCATE TABLE ' . Schema::table('touches'));
            $this->assertGreaterThan($ad + 40, $this->touch($this->visitor(), time() - 60));
        }
        $wpdb->update(Schema::table('orders'), array('first_touch_id' => $ad + 60), array('order_id' => $order->get_id()));
        $wpdb->query('TRUNCATE TABLE ' . Schema::table('touches'));
        $this->assertGreaterThan($ad + 60, $this->touch($this->visitor(), time() - 60));
        // Or an add-on has ids for.
        $found = Schema::table('touches') . '_found';
        $wpdb->query("CREATE TABLE $found (touch_id bigint unsigned NOT NULL PRIMARY KEY)");
        $wpdb->insert($found, array('touch_id' => $ad + 80));
        $this->on('prosper202_oa_found_ids_table', static function () use ($found) {
            return $found;
        });
        $wpdb->query('TRUNCATE TABLE ' . Schema::table('touches'));
        $next = $this->touch($this->visitor(), time() - 60);
        $wpdb->query("DROP TABLE $found");
        $this->assertGreaterThan($ad + 80, $next);
    }

    /** As when the numbers were given again before this was seen to. */
    public function testAClickLaterThanTheOrderIsShownNowhereAsItsAd(): void
    {
        global $wpdb;
        list($wrong, $right) = $this->orders(2);
        $own = $this->adOf($wrong);
        $stranger = $this->touch($this->visitor(), time() - 60);
        foreach (array('ad_touch_id', 'last_touch_id', 'first_touch_id') as $column) {
            $wpdb->update(Schema::table('orders'), array($column => $stranger), array('order_id' => $wrong->get_id()));
        }
        foreach (array_keys(Query::CREDITS) as $credit) {
            $query = array('from' => wp_date('Y-m-d', time() - 86400), 'to' => wp_date('Y-m-d'), 'by' => 'platform', 'credit' => $credit, 'currency' => get_woocommerce_currency());
            $of = array();
            foreach (Orders::each($query) as $row) {
                $of[$row['order_id']] = $row['group'];
            }
            $this->assertSame(array('none', 'ad'), array($of[$wrong->get_id()], $of[$right->get_id()]), $credit);
            $ads = array_sum(array_column(array_filter(Query::rows($query), static function ($row) {
                return $row['group'] === 'ad';
            }), 'orders'));
            $this->assertSame(count(array_keys($of, 'ad', true)), (int) $ads, $credit);
            $this->assertSame((int) $ads, array_sum(array_column(Query::bars($query, Range::custom($query['from'], $query['to'])), 'ad_orders')), $credit);
        }
        $why = (new ReflectionClass(Prosper202\OrderAttribution\Cli::class))->getMethod('explain');
        $why->setAccessible(true);
        $this->assertStringContainsString('No ad was found', implode("\n", $why->invoke(null, $this->row($wrong))));
        $this->assertStringContainsString('Its ad:', implode("\n", $why->invoke(null, $this->row($right))));
        $last = array_values(array_filter(Health::checks(), static function ($check) {
            return strpos($check['title'], 'matched to ads') !== false;
        }));
        $this->assertCount(1, $last);

        // The next run gives it its own again. An erased order, which is not decided again, only loses what is not its own.
        $wpdb->update(Schema::table('orders'), array('ad_touch_id' => $stranger, 'evidence' => 'erased', 'visitor' => ''), array('order_id' => $right->get_id()));
        self::checkAll();
        $this->assertSame(array('browser', $own), array($this->row($wrong)['evidence'], $this->adOf($wrong)));
        $this->assertSame(array('erased', 0), array($this->row($right)['evidence'], $this->adOf($right)));
    }

    public function testTheLinksOfCustomersAreReadFromTheStartWhenTheyCountLower(): void
    {
        $email = $this->email();
        $order = $this->order($email);
        $this->row($order);
        $visitor = $this->visitor();
        $ad = $this->seenAt($visitor, time() - 3600);
        Identities::link('email', Identities::hash('email', $email), $visitor);
        update_option(Background::PLACE, array('identity' => 1000000000, 'pruned' => time()));
        self::checkAll();
        $this->assertSame($ad, $this->adOf($order));
        $this->assertLessThan(1000000000, get_option(Background::PLACE)['identity']);
    }
}
