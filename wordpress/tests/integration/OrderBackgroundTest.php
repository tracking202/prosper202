<?php

use PHPUnit\Framework\TestCase;
use Prosper202\OrderAttribution\Background;
use Prosper202\OrderAttribution\Identities;
use Prosper202\OrderAttribution\OrderRows;
use Prosper202\OrderAttribution\Orders\Recorder;
use Prosper202\OrderAttribution\Orders\Store;
use Prosper202\OrderAttribution\Schema;
use Prosper202\OrderAttribution\Touches;

require_once __DIR__ . '/OrderHelpers.php';

final class OrderBackgroundTest extends TestCase
{
    use OrderHelpers {
        setUp as private helpersUp;
    }

    protected function setUp(): void
    {
        $this->helpersUp();
        Background::run(30);
        foreach (array(Background::PLACE => array(), Background::STATUS => array(), Background::LOOKED => time()) as $name => $value) {
            $this->option($name, $value);
        }
    }

    private function forgetRows(WC_Order ...$orders): void
    {
        global $wpdb;
        foreach ($orders as $order) {
            $this->row($order);
            $wpdb->delete(Schema::table('orders'), array('order_id' => $order->get_id()));
        }
    }

    /** Runs until nothing is left to do, however slow the machine is, and adds the runs up. */
    private function finish(): array
    {
        $all = array();
        for ($i = 0; $i < 20; $i++) {
            $done = Background::run(30);
            foreach (array('placed', 'changed', 'removed', 'matched', 'pruned') as $count) {
                $done[$count] += $all[$count] ?? 0;
            }
            $all = $done;
            if ($done['finished']) {
                break;
            }
        }
        return $all;
    }

    private function place(string $name)
    {
        return get_option(Background::PLACE)[$name] ?? null;
    }

    public function testOrdersFromBeforeTheInstallAreRead(): void
    {
        $email = $this->email();
        $visitor = $this->visitor();
        $old = $this->order($email, array('at' => time() - 40 * 86400, 'status' => 'completed', 'meta' => array('_wc_order_attribution_source_type' => 'organic', '_wc_order_attribution_utm_source' => 'google')));
        $this->forgetRows($old);
        $this->assertSame(1, Store::unread());
        $done = $this->finish();
        $this->assertSame(array(1, 0, true), array($done['placed'], $done['left'], $done['finished']));
        $row = OrderRows::get($old->get_id());
        $this->assertSame(array('organic:google', 'none', '2000'), array($row['woo_source'], $row['evidence'], $row['net']));
        $this->assertEqualsWithDelta(time(), Background::lastRun()['at'], 5);
        $this->assertFalse(Background::overdue());
    }

    public function testAnOrderThatCannotBeReadIsPassedCountedAndNeverHoldsUpTheRest(): void
    {
        $before = $this->order($this->email());
        $broken = $this->order($this->email());
        $after = $this->order($this->email());
        $this->forgetRows($before, $broken, $after);
        $this->on('prosper202_oa_renewal_of', $fails = static function ($of, $order) use ($broken) {
            if ($order->get_id() === $broken->get_id()) {
                throw new TypeError('planted');
            }
            return $of;
        }, 2);
        $done = $this->finish();
        $this->assertSame(array(2, 1, 0, true), array($done['placed'], $done['skipped'], $done['left'], $done['finished']));
        $this->assertNotNull(OrderRows::get($before->get_id()));
        $this->assertNotNull(OrderRows::get($after->get_id()));
        $this->assertSame(1, Background::lastRun()['skipped']);
        $this->assertSame(1, Store::unread(), 'it is still missing');
        $this->option(Background::STATUS, array('at' => time() - 61) + get_option(Background::STATUS));
        $this->assertFalse(Background::overdue(), 'it must not start a run on every admin page');

        // Another one that waits is counted, and the broken one is read once it can be.
        $waiting = $this->order($this->email());
        $this->forgetRows($waiting);
        $come = function ($sql) use ($waiting) {
            // As if it came in after the orders were read.
            if (strpos($sql, 'SELECT identity_id, kind, hash') === 0) {
                $this->forgetRows($waiting);
            }
            return $sql;
        };
        $this->on('query', $come);
        $this->assertSame(1, $this->finish()['left']);
        remove_filter('query', $come);
        remove_filter('prosper202_oa_renewal_of', $fails);
        $this->assertSame(array(2, 0), array_values(array_intersect_key($this->finish(), array('placed' => 1, 'left' => 1))));
    }

    public function testMoreVanishedOrdersThanOnePageAreAllRemoved(): void
    {
        global $wpdb;
        $values = array();
        for ($id = 800000001; $id <= 800000000 + Background::GONE + 3; $id++) {
            $values[] = "($id, $id, '2020-01-01 00:00:00', '2020-01-01 00:00:00')";
        }
        foreach (array_chunk($values, 1000) as $some) {
            $wpdb->query($wpdb->prepare('INSERT INTO %i (order_id, root_order_id, created_gmt, synced_gmt) VALUES ' . implode(', ', $some), Schema::table('orders')));
        }
        $done = $this->finish();
        $this->assertSame(array(true, Background::GONE + 3), array($done['finished'], $done['removed']));
        $this->assertSame('0', $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE order_id > 800000000 AND order_id < 900000000', Schema::table('orders'))));
    }

    public function testADateCustomerOrEmailChangedBehindOurBackIsFollowed(): void
    {
        global $wpdb;
        $orders = array($this->order($this->email()), $this->order($this->email()), $this->order($this->email()), $this->order($this->email()));
        foreach ($orders as $order) {
            $this->row($order);
        }
        $this->finish();
        $email = $this->email();
        $visitor = $this->visitor();
        $ad = $this->seenAt($visitor, time() - 9 * 86400);
        Identities::link('email', Identities::hash('email', $email), $visitor);
        $hpos = Store::usesOrderTables();
        $at = gmdate('Y-m-d H:i:s', time() - 8 * 86400);
        $change = static function (WC_Order $order, string $column, string $meta, $value) use ($wpdb, $hpos) {
            $hpos ? $wpdb->update($wpdb->prefix . 'wc_orders', array($column => $value), array('id' => $order->get_id()))
                : $wpdb->update($wpdb->postmeta, array('meta_value' => $value), array('post_id' => $order->get_id(), 'meta_key' => $meta));
        };
        // With order tables the one beside the order, a copy for searches, stays as it was.
        $hpos ? $wpdb->update($wpdb->prefix . 'wc_order_addresses', array('email' => $email), array('order_id' => $orders[0]->get_id(), 'address_type' => 'billing'))
            : $change($orders[0], '', '_billing_email', $email);
        $change($orders[1], 'customer_id', '_customer_user', 1);
        $hpos ? $wpdb->update($wpdb->prefix . 'wc_orders', array('date_created_gmt' => $at), array('id' => $orders[2]->get_id()))
            : $wpdb->update($wpdb->posts, array('post_date_gmt' => $at, 'post_date' => get_date_from_gmt($at)), array('ID' => $orders[2]->get_id()));
        wp_cache_flush();
        $loaded = array();
        $this->on('prosper202_oa_renewal_of', static function ($of, $order) use (&$loaded) {
            $loaded[] = $order->get_id();
            return $of;
        }, 2);
        $this->assertSame(3, $this->finish()['changed']);
        $this->assertSame(array('email', (string) $ad), array(OrderRows::get($orders[0]->get_id())['evidence'], OrderRows::get($orders[0]->get_id())['ad_touch_id']));
        $this->assertSame(Identities::hash('account', 1), OrderRows::get($orders[1]->get_id())['account_hash']);
        $this->assertSame(array($at, $at), array(OrderRows::get($orders[2]->get_id())['created_gmt'], OrderRows::get($orders[2]->get_id())['placed_gmt']));
        $this->assertNotContains($orders[3]->get_id(), $loaded, 'an order that did not change is not loaded');
        $loaded = array();
        $this->finish();
        $this->assertSame(array(), $loaded, 'nor is any, once all is well');
    }

    public function testAnOrderWithoutADateIsNotReadEveryTime(): void
    {
        global $wpdb;
        $order = $this->order($this->email());
        $wpdb->query(Store::usesOrderTables()
            ? $wpdb->prepare('UPDATE %i SET date_created_gmt = NULL WHERE id = %d', $wpdb->prefix . 'wc_orders', $order->get_id())
            : $wpdb->prepare("UPDATE %i SET post_date_gmt = '0000-00-00 00:00:00' WHERE ID = %d", $wpdb->posts, $order->get_id()));
        wp_cache_flush();
        $this->assertNull(wc_get_order($order->get_id())->get_date_created());
        $first = $this->row($order)['created_gmt'];
        $wpdb->update(Schema::table('orders'), array('created_gmt' => '2026-12-01 00:00:00', 'placed_gmt' => '2026-12-01 00:00:00'), array('order_id' => $order->get_id()));
        $this->assertEqualsWithDelta(time(), strtotime($first . ' UTC'), 30);
        $done = Background::run(30, true, true);
        $this->assertSame(0, $done['changed']);
        $this->assertSame('2026-12-01 00:00:00', OrderRows::get($order->get_id())['created_gmt']);
    }

    /** Most ids of a store are products, pages and revisions, and there can be many between two orders. */
    /** Version 0.1 did not note when an order was placed. Its rows are dated in the background, and read right until then. */
    public function testOrdersOfTheFirstVersionCountAsPlacedOnTheirDate(): void
    {
        global $wpdb;
        $table = Schema::table('orders');
        $visitor = $this->visitor();
        $email = $this->email();
        $at = time() - 86400 * 3;
        $ad = $this->seenAt($visitor, $at - 600);
        $this->seenAt($visitor, $at + 600);
        $this->browser($visitor);
        $orders = array($this->order($email, array('at' => $at, 'status' => 'processing')), $this->order($email, array('at' => $at - 300, 'status' => 'processing')));
        $_COOKIE = array();
        foreach ($orders as $order) {
            $this->row($order);
            $wpdb->update($table, array('visitor' => $visitor, 'evidence' => 'browser', 'ad_touch_id' => $ad, 'last_touch_id' => $ad, 'first_touch_id' => $ad, 'placed_gmt' => '1970-01-01 00:00:00'), array('order_id' => $order->get_id()));
        }
        list($id, $other) = array($orders[0]->get_id(), $orders[1]->get_id());
        $asStored = static function () use ($wpdb, $table, $id, $other): array {
            return $wpdb->get_col("SELECT placed_gmt FROM $table WHERE order_id IN ($id, $other) ORDER BY order_id");
        };
        $undated = array_fill(0, 2, '1970-01-01 00:00:00');
        $day = gmdate('Y-m-d H:i:s', $at);
        // Every reader of it, before the background run has come so far.
        $this->assertSame($undated, $asStored());
        $this->assertSame($day, OrderRows::get($id)['placed_gmt']);
        $shown = Prosper202\OrderAttribution\Report\Orders::one($id);
        $this->assertSame(array('ad', $ad, $day), array($shown['group'], (int) $shown['touch_id'], $shown['root_placed_gmt']));
        $export = wp_list_pluck(Prosper202\OrderAttribution\Privacy\PersonalData::export($email)['data'][0]['data'], 'value', 'name');
        $this->assertSame('Google Ads', $export['Ad platform'] ?? '');
        $this->assertStringContainsString(wp_date('Y', $at), $export['Placed']);
        $this->assertStringNotContainsString('1970', $export['Placed']);
        $this->assertSame('same', Prosper202\OrderAttribution\Orders\MoneySync::sync($id));
        $this->assertSame((string) $ad, OrderRows::get($id)['ad_touch_id']);
        // A link that is found out now matches it again, as any order of the last months.
        $better = $this->seenAt($phone = $this->visitor(), $at - 60);
        $this->assertSame($undated, $asStored());
        Recorder::recreditCustomer(Identities::EMAIL, Identities::hash('email', $email), 10);
        $this->assertSame((string) $ad, OrderRows::get($id)['ad_touch_id'], 'an email takes no ad\'s place');
        $wpdb->update(Schema::table('touches'), array('visitor' => $visitor), array('touch_id' => $better));
        Recorder::recreditCustomer(Identities::EMAIL, Identities::hash('email', $email), 10);
        $this->assertSame(array((string) $better, $day), array(OrderRows::get($id)['ad_touch_id'], OrderRows::get($id)['placed_gmt']));
        $this->assertSame((string) $ad, OrderRows::get($other)['ad_touch_id'], 'placed before that click');

        // In steps that can stop anywhere, and then never again.
        $wpdb->query($wpdb->prepare("UPDATE $table SET placed_gmt = %s WHERE order_id IN ($id, $other)", $undated[0]));
        $asked = 0;
        $this->on('query', static function ($sql) use (&$asked) {
            $asked += strpos($sql, 'SET placed_gmt = created_gmt') !== false ? 1 : 0;
            return $sql;
        });
        $this->assertTrue($this->finish()['finished']);
        $this->assertSame(array($day, gmdate('Y-m-d H:i:s', $at - 300)), $asStored());
        $this->assertSame(array('all', 1), array($this->place('dated'), $asked));

        // Nor does a wish to be forgotten pass over their clicks as later ones. Nothing but the orders leads to these.
        $wpdb->query($wpdb->prepare("UPDATE $table SET placed_gmt = %s, visitor = '' WHERE order_id IN ($id, $other)", $undated[0]));
        $wpdb->delete(Schema::table('identities'), array('visitor' => $visitor));
        Prosper202\OrderAttribution\Privacy\PersonalData::erase($email);
        foreach (array($ad, $better) as $click) {
            $this->assertSame(array('', '12:00:00'), array(Touches::get($click)['click_id'], substr(Touches::get($click)['touched_gmt'], 11)));
        }
        Background::run(30);
        $this->assertSame(1, $asked);
        $this->assertSame((string) $better, OrderRows::get($id)['ad_touch_id']);
    }

    public function testOrdersFarApartAreAllFound(): void
    {
        global $wpdb;
        $low = $this->order($this->email());
        $wpdb->insert($wpdb->posts, array('ID' => $low->get_id() + 300000, 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'far'));
        $high = $this->order($this->email());
        $this->assertGreaterThan($low->get_id() + 300000, $high->get_id());
        $page = Store::page(0, 2);
        $this->assertSame(array($high->get_id(), $low->get_id()), array_keys($page));
        $this->assertSame(array($low->get_id()), array_keys(Store::page($high->get_id(), 1)));
        $this->assertSame($low->get_billing_email(), $page[$low->get_id()]['email']);
        $this->assertSame(array(), Store::page(1, 5));
    }

    public function testASliceOutOfTimeGoesOnWhereItStopped(): void
    {
        $orders = array();
        for ($i = 0; $i < 4; $i++) {
            $orders[] = $this->order($this->email());
        }
        $this->forgetRows(...$orders);
        $slow = static function ($of) {
            usleep(600000);
            return $of;
        };
        $this->on('prosper202_oa_renewal_of', $slow);
        $done = Background::run(1);
        $this->assertFalse($done['finished']);
        $placed = $done['placed'];
        $this->assertContains($placed, array(1, 2), 'a slow machine gets less done in its second');
        $this->assertSame(4 - $placed, $done['left']);
        $this->assertNotNull(OrderRows::get($orders[3]->get_id()), 'the newest first');
        $this->assertSame($orders[3 - $placed]->get_id() + 1, $this->place('below'));
        $this->option(Background::STATUS, array('at' => time() - 61) + get_option(Background::STATUS));
        $this->assertTrue(Background::overdue(), 'with orders left to read, the next admin page goes on after a minute');
        remove_filter('prosper202_oa_renewal_of', $slow);
        $done = $this->finish();
        $this->assertSame(array(4 - $placed, 0, true), array($done['placed'], $done['left'], $done['finished']));
    }

    public function testTwoAtOnceDoTheWorkOnce(): void
    {
        global $wpdb;
        $inside = null;
        $this->on('prosper202_oa_background', static function () use (&$inside) {
            if ($inside === null) {
                $inside = array();
                $inside = Background::run(5);
            }
        });
        $this->assertArrayNotHasKey('busy', Background::run(5));
        $this->assertTrue($inside['busy'] ?? false);

        // The lock of a run that was killed ends by itself. Read as numbers, these two are far off and nought.
        $wpdb->insert($wpdb->options, array('option_name' => Background::LOCK, 'option_value' => (time() - 1) . '.15e35e59b8b27142', 'autoload' => 'no'));
        $this->assertArrayNotHasKey('busy', Background::run(5));
        $this->assertSame('0', $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE option_name = %s', $wpdb->options, Background::LOCK)));
        $wpdb->insert($wpdb->options, array('option_name' => Background::LOCK, 'option_value' => (time() + 50) . '.5e366c03f11ad96c', 'autoload' => 'no'));
        $this->assertTrue(Background::run(5)['busy']);
        $wpdb->delete($wpdb->options, array('option_name' => Background::LOCK));
    }

    public function testAnOrderThatKillsTheProcessTwiceIsLeftAlone(): void
    {
        $fatal = $this->order($this->email());
        $fine = $this->order($this->email());
        $this->forgetRows($fatal, $fine);
        // What a killed run leaves behind: first without knowing which order it was, then with it, twice.
        update_option(Background::PLACE, array('inside' => true, 'trying' => 0, 'pruned' => time()));
        $marked = null;
        $this->on('prosper202_oa_renewal_of', function ($of, $order) use ($fatal, &$marked) {
            if ($order->get_id() === $fatal->get_id()) {
                $marked = $this->place('trying');
            }
            return $of;
        }, 2);
        Background::run(30);
        $this->assertSame($fatal->get_id(), $marked, 'after a death each order is named before it is touched');

        $this->forgetRows($fatal);
        $marked = null;
        update_option(Background::PLACE, array('inside' => true, 'trying' => $fatal->get_id(), 'deaths' => array($fatal->get_id() => 1), 'pruned' => time()));
        $done = $this->finish();
        $this->assertNull($marked);
        $this->assertSame(array(0, 1, 0), array($done['placed'], $done['skipped'], $done['left']));
        $this->assertNull(OrderRows::get($fatal->get_id()));

        // Read by name it is tried again, but not by the very run that it has just ended.
        update_option(Background::PLACE, array('inside' => true, 'trying' => 0, 'below_all' => 0) + get_option(Background::PLACE));
        Background::run(30, true, true);
        $this->assertNull(OrderRows::get($fatal->get_id()));
        Background::run(30, true, true);
        $this->assertNotNull(OrderRows::get($fatal->get_id()));
        $this->assertSame(array(), $this->place('deaths'));
    }

    /** A run that an order has just ended, and the next one, which finds what it left. */
    private function dieOn(WC_Order $order): array
    {
        update_option(Background::PLACE, array('inside' => true, 'trying' => $order->get_id()) + get_option(Background::PLACE));
        return Background::run(30);
    }

    /** @dataProvider amends */
    public function testAnOrderLeftAloneHasAnotherChance(string $how): void
    {
        $order = $this->order($this->email());
        $this->forgetRows($order);
        $id = $order->get_id();
        $asked = 0;
        $this->on('prosper202_oa_renewal_of', $count = static function ($of, $one) use ($id, &$asked) {
            $asked += $one->get_id() === $id ? 1 : 0;
            return $of;
        }, 2);
        update_option(Background::PLACE, array('deaths' => array($id => array(1, time())), 'version' => PROSPER202_OA_VERSION, 'pruned' => time()));
        $this->assertSame(1, $this->dieOn($order)['skipped']);
        $this->assertSame(array(0, 1), array($asked, Background::run(30)['skipped']));
        $again = false;
        $set = function (array $values) {
            update_option(Background::PLACE, $values + get_option(Background::PLACE));
        };
        if ($how === 'a day has passed') {
            $set(array('deaths' => array($id => array(2, time() - 86340))));
            $this->assertSame(array(0, 1), array($asked, Background::run(30)['skipped']));
            $set(array('deaths' => array($id => array(2, time() - 86401))));
        } elseif ($how === 'the plugin was updated') {
            $set(array('version' => '0.0.1'));
        } elseif ($how === 'its mark is of version 0.3') {
            $set(array('deaths' => array($id => 2)));
        } else {
            $again = true;
        }
        $place = get_option(Background::PLACE);
        $this->assertSame(array(0, 0), array_values(array_intersect_key(Background::run(30, false, false, $again), array('skipped' => 1, 'left' => 1))));
        $this->assertSame(array(1, array(), 0), array($asked, $this->place('deaths'), $this->place('trying')));
        $this->assertNotNull(OrderRows::get($id));

        // Had it ended that run too, it would be left alone again at once.
        $this->forgetRows($order);
        $asked = 0;
        update_option(Background::PLACE, $place);
        $named = null;
        $this->on('prosper202_oa_renewal_of', $note = function ($of) use (&$named) {
            $named = $this->place('trying');
            throw new RuntimeException('the process ends here');
        }, 2);
        Background::run(30, false, false, $again);
        remove_filter('prosper202_oa_renewal_of', $note);
        $this->assertSame($id, $named, 'it is named before it is touched, without a death before it in this pass');
        update_option(Background::PLACE, $place);
        if ($again || $how === 'the plugin was updated') {
            update_option(Background::PLACE, array('deaths' => array($id => array(1, 0)), 'version' => PROSPER202_OA_VERSION) + $place);
        }
        $asked = 0;
        $this->assertSame(1, $this->dieOn($order)['skipped']);
        for ($i = 0; $i < 3; $i++) {
            Background::run(30);
        }
        $this->assertSame(0, $asked);
    }

    public function amends(): array
    {
        return array('asked' => array('"Check now" was chosen'), 'a day' => array('a day has passed'), 'an update' => array('the plugin was updated'), 'an old mark' => array('its mark is of version 0.3'));
    }

    /** @dataProvider steps */
    public function testAStepThatFailsIsNotCalledDone(string $begin): void
    {
        $this->on('query', $break = static function ($sql) use ($begin) {
            return preg_match($begin, $sql) ? 'SELECT nothing FROM nowhere_at_all' : $sql;
        });
        $quiet = $GLOBALS['wpdb']->suppress_errors(true);
        $done = Background::run(30);
        $GLOBALS['wpdb']->suppress_errors($quiet);
        $this->assertSame(array(false, 0), array($done['finished'], $done['skipped']), 'no order is at fault');
        $this->assertStringContainsString('nowhere_at_all', $done['failed']);
        $this->assertTrue(Background::lastRun()['failed']);
        $shown = array_column(Prosper202\OrderAttribution\Admin\Health::checks(), 'state', 'title');
        $this->assertSame('look', $shown['The last check was cut short']);
        // It would fail in five seconds too: the hourly run tries again.
        as_unschedule_all_actions(Background::MORE);
        $quiet = $GLOBALS['wpdb']->suppress_errors(true);
        Background::onSchedule();
        $GLOBALS['wpdb']->suppress_errors($quiet);
        $this->assertSame(array(), as_get_scheduled_actions(array('hook' => Background::MORE, 'status' => 'pending'), 'ids'));

        remove_filter('query', $break);
        $GLOBALS['wpdb']->last_error = '';
        $done = Background::run(30);
        $this->assertSame(array(true, ''), array($done['finished'], $done['failed']));
        $this->assertFalse(Background::lastRun()['failed']);
        $this->assertArrayNotHasKey('The last check was cut short', array_column(Prosper202\OrderAttribution\Admin\Health::checks(), 'state', 'title'));
    }

    public function steps(): array
    {
        return array('dating' => array('/^UPDATE .*prosper202_orders. SET placed_gmt = created_gmt/'), 'reading the orders' => array('/^SELECT o\.order_id, o\.kind, o\.evidence/'), 'matching' => array('/^SELECT identity_id, kind, hash/'), 'deleting' => array('/^SELECT touch_id, touched_gmt FROM .* ORDER BY touched_gmt/'));
    }

    public function testOneCustomerWhoseOrdersCannotBeMatchedIsSaid(): void
    {
        foreach (array(1, 2) as $i) {
            $email = $this->email();
            $this->row($this->order($email));
            Identities::link('email', Identities::hash('email', $email), $this->visitor());
        }
        $last = Identities::hash('email', $email);
        $this->on('query', static function ($sql) use ($last) {
            return strpos($sql, 'SELECT o.order_id, CASE') === 0 && strpos($sql, $last) === false ? 'SELECT nothing FROM nowhere_at_all' : $sql;
        });
        $quiet = $GLOBALS['wpdb']->suppress_errors(true);
        $done = Background::run(30);
        $GLOBALS['wpdb']->suppress_errors($quiet);
        $this->assertSame(array(true, 1), array($done['finished'], $done['matched']), 'the other one is seen to');
        $this->assertStringContainsString('nowhere_at_all', $done['failed']);
        $this->assertTrue(Background::lastRun()['failed']);
    }

    /** What could not be read is counted for the whole pass, however many slices that takes. */
    public function testASliceRemembersWhatTheOnesBeforeItCouldNotRead(): void
    {
        $orders = array();
        for ($i = 0; $i < 4; $i++) {
            $orders[] = $this->order($this->email());
        }
        $this->forgetRows(...$orders);
        $broken = array($orders[3]->get_id(), $orders[0]->get_id());
        $this->on('prosper202_oa_renewal_of', $fails = static function ($of, $order) use (&$broken) {
            usleep(600000);
            if (in_array($order->get_id(), $broken, true)) {
                throw new RuntimeException('planted');
            }
            return $of;
        }, 2);
        $told = array();
        do {
            $done = Background::run(1);
            $told[] = $done['skipped'];
            $this->assertSame($done['skipped'], Background::lastRun()['skipped']);
        } while (!$done['finished'] && count($told) < 12);
        $this->assertGreaterThan(1, count($told));
        $this->assertSame(array(1, 2), array($told[0], end($told)));
        // Read again in the next pass, they are not called missing any more when that is over, and not before.
        $broken = array($orders[0]->get_id());
        $told = array();
        do {
            $done = Background::run(1);
            $told[] = $done['skipped'];
        } while (!$done['finished'] && count($told) < 12);
        $this->assertSame(1, end($told));
        // Those far below the newest page are not met again.
        update_option(Background::PLACE, array('below' => 2, 'failing' => array(3 => 1), 'failing_more' => 4) + get_option(Background::PLACE));
        $broken = array();
        $this->assertSame(array(5, true), array_values(array_intersect_key(Background::run(20), array('skipped' => 1, 'finished' => 1))));
        $this->assertSame(0, Background::run(20)['skipped']);
    }

    public function testACommandReadsAllOrdersOnceAndThenTheCustomers(): void
    {
        $email = $this->email();
        $order = $this->order($email);
        $this->row($order);
        foreach (array(1, 2, 3) as $i) {
            Identities::link('email', Identities::hash('email', $email), $this->visitor());
        }
        $read = array();
        $matched = 0;
        $this->on('prosper202_oa_renewal_of', static function ($of, $one) use (&$read) {
            $read[] = $one->get_id();
            return $of;
        }, 2);
        $hash = Identities::hash('email', $email);
        $this->on('query', static function ($sql) use (&$matched, $hash) {
            if (strpos($sql, 'SELECT o.order_id, CASE') === 0 && strpos($sql, $hash) !== false) {
                $matched++;
                usleep(700000);
            }
            return $sql;
        });
        $all = $matchedInOneSlice = 0;
        for ($i = 0; $i < 12; $i++) {
            $done = Background::run(1, true, $i === 0);
            $matchedInOneSlice = max($matchedInOneSlice, $matched - $all);
            $all = $matched;
            if ($done['finished']) {
                break;
            }
        }
        $this->assertTrue($done['finished'], 'each slice goes on with the customers where the last one stopped');
        $this->assertLessThan($all, $matchedInOneSlice);
        $this->assertSame(1, count(array_keys($read, $order->get_id(), true)));
    }

    /** Where the clocks go forward at midnight a day begins at 01:00, and the one before it must not get an hour of it. */
    public function testTheCommandsDaysAreTheStoresWholeDays(): void
    {
        $days = (new ReflectionClass(Prosper202\OrderAttribution\Cli::class))->getMethod('days');
        $days->setAccessible(true);
        foreach (array(
            array('America/Santiago', '2026-09-05', '2026-09-05 04:00:00', '2026-09-06 04:00:00'),
            array('America/Santiago', '2026-09-06', '2026-09-06 04:00:00', '2026-09-07 03:00:00'),
            array('America/Havana', '2026-03-07', '2026-03-07 05:00:00', '2026-03-08 05:00:00'),
            array('America/Havana', '2026-03-08', '2026-03-08 05:00:00', '2026-03-09 04:00:00'),
            array('America/New_York', '2026-03-08', '2026-03-08 05:00:00', '2026-03-09 04:00:00'),
        ) as list($zone, $day, $from, $until)) {
            $this->option('timezone_string', $zone);
            $this->assertSame(array($from, $until), $days->invoke(null, array('from' => $day, 'to' => $day)), "$zone $day");
        }
    }

    public function testOldClicksGoButNotTheOnesAnOrderStandsOn(): void
    {
        $this->setting('keep_days', 30);
        $visitor = $this->visitor();
        $gone = $this->visitor();
        $email = $this->email();
        $old = time() - 31 * 86400;
        $credited = $this->touch($visitor, $old - 60);
        $order = $this->order($email, array('at' => $old));
        $this->browser($visitor);
        Prosper202\OrderAttribution\Orders\Recorder::place($order, true);
        $_COOKIE = array();
        $uncredited = $this->touch($gone, $old - 60);
        $recent = $this->touch($gone, time() - 29 * 86400);
        $links = array($this->visitor(), $visitor, $gone);
        global $wpdb;
        foreach ($links as $link) {
            Identities::link('email', Identities::hash('email', $email), $link);
            $wpdb->update(Schema::table('identities'), array('seen_gmt' => gmdate('Y-m-d H:i:s', $old)), array('visitor' => $link));
        }
        $deleted = array();
        $this->on('prosper202_oa_touches_deleted', static function ($ids) use (&$deleted) {
            $deleted = array_merge($deleted, $ids);
        });
        $done = $this->finish();
        $this->assertTrue($done['finished']);
        $this->assertNotNull(Touches::get($credited));
        $this->assertNull(Touches::get($uncredited));
        $this->assertNotNull(Touches::get($recent));
        $this->assertContains($uncredited, $deleted);
        $this->assertNotContains($credited, $deleted);
        $this->assertEqualsCanonicalizing(array($visitor, $gone), $this->links($email), 'a browser with no click left is no longer linked');
        $this->assertSame((string) $credited, $this->row($order)['ad_touch_id']);
    }

    public function testABrowserLinkedSinceTheLastRunIsMatchedToEarlierOrders(): void
    {
        $email = $this->email();
        $order = $this->order($email);
        $this->row($order);
        Background::run(30);
        $visitor = $this->visitor();
        $ad = $this->seenAt($visitor, time() - 3600);
        Identities::link('email', Identities::hash('email', $email), $visitor);
        $done = $this->finish();
        $this->assertSame(1, $done['matched']);
        $this->assertSame((string) $ad, $this->row($order)['ad_touch_id']);
        $this->assertSame(0, Background::run(30)['matched']);
    }

    /** Nothing was lost when they went: what is matched again is only what came since. */
    public function testDeletingTheNewestLinksDoesNotStartTheCustomersOver(): void
    {
        global $wpdb;
        $links = Schema::table('identities');
        $known = array();
        for ($i = 0; $i < 5; $i++) {
            $email = $this->email();
            $this->row($this->order($email));
            Identities::link('email', Identities::hash('email', $email), $this->visitor());
            $known[] = (int) $wpdb->get_var("SELECT MAX(identity_id) FROM $links");
        }
        $this->assertGreaterThanOrEqual(5, $this->finish()['matched']);
        $wpdb->query($wpdb->prepare("UPDATE $links SET seen_gmt = %s WHERE identity_id <= %d", gmdate('Y-m-d H:i:s', time() - 7200), end($known)));
        $wpdb->query($wpdb->prepare("DELETE FROM $links WHERE identity_id = %d", end($known)));
        $this->assertSame(array(0, true), array($this->finish()['matched'], $this->place('identity') < end($known)));
        // As after an old InnoDB forgot its counter: a new one has a number that was passed already.
        $wpdb->query($wpdb->prepare("DELETE FROM $links WHERE identity_id IN (%d, %d)", $known[3], $known[2]));
        $email = $this->email();
        $order = $this->order($email);
        $this->row($order);
        $phone = $this->visitor();
        $ad = $this->seenAt($phone, time() - 3600);
        $wpdb->query($wpdb->prepare("INSERT INTO $links (identity_id, kind, hash, visitor, seen_gmt) VALUES (%d, 'email', %s, %s, %s)", $known[2], Identities::hash('email', $email), $phone, gmdate('Y-m-d H:i:s')));
        $this->assertSame(1, $this->finish()['matched']);
        $this->assertSame((string) $ad, $this->row($order)['ad_touch_id']);
        $this->assertSame(0, $this->finish()['matched']);
    }

    /** @return int[] more orders than a page holds, all newer than any other, as WooCommerce stores one of which nothing else is known */
    private function manyOrders(): array
    {
        global $wpdb;
        $hpos = Store::usesOrderTables();
        $from = 100000 + (int) $wpdb->get_var("SELECT MAX(ID) FROM $wpdb->posts") + ($hpos ? (int) $wpdb->get_var("SELECT MAX(id) FROM {$wpdb->prefix}wc_orders") : 0);
        $ids = range($from, $from + Background::PAGE);
        $now = gmdate('Y-m-d H:i:s');
        $rows = implode(', ', array_map(static function ($id) use ($hpos, $now) {
            return $hpos ? "($id, 'shop_order', 'wc-completed', 'USD', 5, '$now', '$now')" : "($id, 'shop_order', 'wc-completed', '$now', '$now', '$now', '$now', '', '', '', '', '', '')";
        }, $ids));
        $this->assertSame(count($ids), $wpdb->query($hpos
            ? "INSERT INTO {$wpdb->prefix}wc_orders (id, type, status, currency, total_amount, date_created_gmt, date_updated_gmt) VALUES $rows"
            : "INSERT INTO $wpdb->posts (ID, post_type, post_status, post_date, post_date_gmt, post_modified, post_modified_gmt, post_content, post_title, post_excerpt, to_ping, pinged, post_content_filtered) VALUES $rows"));
        return $ids;
    }

    /** Also when that takes more than one slice. */
    public function testCustomersThatTakeManySlicesDoNotHaveEveryOrderReadEachTime(): void
    {
        global $wpdb;
        $old = $this->order($this->email());
        $ids = $this->manyOrders();
        $links = Schema::table('identities');
        $isRead = static function () use ($old): bool {
            return OrderRows::get($old->get_id()) !== null;
        };
        try {
            $this->finish();
            $last = (int) $wpdb->get_var("SELECT MAX(identity_id) FROM $links");
            for ($i = 0; $i < 4; $i++) {
                $email = $this->email();
                $this->row($this->order($email));
                Identities::link('email', Identities::hash('email', $email), $this->visitor());
            }
            update_option(Background::PLACE, array('identity' => $last) + get_option(Background::PLACE));
            $matched = 0;
            $until = new ReflectionProperty(Background::class, 'until');
            $until->setAccessible(true);
            $this->on('query', static function ($sql) use (&$matched, $until) {
                if (strpos($sql, 'AS placed FROM') !== false && strpos($sql, "o.kind = 'order'") !== false) {
                    $matched++;
                    // The slice is over after each of them.
                    $until->setValue(null, 0.0);
                }
                return $sql;
            });
            for ($slices = 1; !Background::run(30)['finished'] && $slices < 20; $slices++) {
                $this->assertSame($slices === 1, $isRead(), "slice $slices");
                $this->forgetRows($old);
            }
            $this->assertSame(array(4, true), array($matched, $slices > 3));
            $this->assertFalse($isRead());
            $this->assertTrue(Background::run(30)['finished']);
            $this->assertTrue($isRead());

            // "Check now" reads them all again at once, and every other run does an hour later.
            foreach (array('at once' => array(time(), false, false), 'again' => array(time(), true, true), 'later' => array(time() - 3601, false, true)) as $how => $case) {
                $this->forgetRows($old);
                update_option(Background::PLACE, array('walked' => $case[0]) + get_option(Background::PLACE));
                Background::run(30, false, false, $case[1]);
                $this->assertSame($case[2], $isRead(), $how);
            }
        } finally {
            $wpdb->query(Store::usesOrderTables() ? "DELETE FROM {$wpdb->prefix}wc_orders WHERE id >= $ids[0]" : "DELETE FROM $wpdb->posts WHERE ID >= $ids[0]");
            $wpdb->query('DELETE FROM ' . Schema::table('orders') . " WHERE order_id >= $ids[0]");
        }
    }

    /** A store that had the tables before gets them while shoppers go on ordering, and not in a shopper's request. */
    public function testWhatATableGotLaterIsAddedInTheBackground(): void
    {
        $table = Schema::table('orders');
        $missing = array('orders' => array('order_key', 'KEY last_touch_id', 'KEY first_touch_id'));
        $this->assertSame(array(), Schema::missing());
        try {
            $this->addLaterKeys($table, $missing);
        } finally {
            Schema::drop();
            $this->assertTrue(Schema::install());
        }
        $this->assertSame(array(), Schema::missing(), 'a new table has them from the start');
    }

    private function addLaterKeys(string $table, array $missing): void
    {
        global $wpdb;
        $known = $this->order($this->email(), array('status' => 'processing'));
        $this->row($known);
        $this->assertNotFalse($wpdb->query("ALTER TABLE $table DROP KEY last_touch_id, DROP KEY first_touch_id, DROP COLUMN order_key"));
        $has = new ReflectionProperty(Schema::class, 'has');
        $has->setAccessible(true);
        $has->setValue(null, array());
        $this->assertTrue(Schema::install());
        $this->assertSame($missing, Schema::missing());

        // Somebody reads the table for long: nobody is to queue behind this.
        $other = new mysqli(...$this->database());
        $other->query('BEGIN');
        $other->query("SELECT 1 FROM $table LIMIT 1");
        $wait = $wpdb->get_var('SELECT @@SESSION.lock_wait_timeout');
        $limit = 0;
        $this->on('query', static function ($sql) use (&$limit, $other, $wpdb) {
            if (strpos($sql, 'ALTER TABLE') === 0 && $limit === 0) {
                $limit = (int) $wpdb->dbh->query('SELECT @@SESSION.lock_wait_timeout')->fetch_row()[0];
                // It would wait for this test for ever.
                $limit < 10 || $other->query('COMMIT');
            }
            return $sql;
        });
        $done = $this->finish();
        $still = Schema::missing();
        // Before anything can fail: the tables are made anew after this, which would wait for it.
        $other->query('COMMIT');
        $other->close();
        $this->assertSame(2, $limit);
        $this->assertSame(array('', $missing), array($done['failed'], $still));
        $this->assertSame($wait, $wpdb->get_var('SELECT @@SESSION.lock_wait_timeout'));
        $this->finish();
        $this->assertSame($missing, Schema::missing(), 'not every hour');

        // Until it is there, and where the database never allows it, shoppers and orders notice nothing.
        $visitor = $this->visitor();
        $ad = $this->seenAt($visitor, time() - 600);
        $this->browser($visitor);
        $placed = $this->order($this->email());
        $this->checkout($placed);
        $placed->payment_complete();
        wc_create_refund(array('order_id' => $placed->get_id(), 'amount' => '5.00'));
        $this->assertSame(array('browser', (string) $ad, '1500', null), array_map(function ($column) use ($placed) {
            return $this->row($placed)[$column] ?? null;
        }, array('evidence', 'ad_touch_id', 'net', 'order_key')));
        $behind = $this->order($this->email(), array('status' => 'processing'));
        $this->forgetRows($behind);
        $wpdb->update($table, array('status' => 'pending'), array('order_id' => $known->get_id()));
        $done = $this->finish();
        $this->assertSame(array('', 0, 1, 1), array($done['failed'], $done['skipped'], $done['placed'], $done['changed']));
        $this->option(Background::PLACE, array('keys' => time() - 25 * 3600 - 1) + get_option(Background::PLACE));
        $this->finish();
        $this->assertSame(array(), Schema::missing());
        foreach (array($known, $placed, $behind) as $order) {
            $this->assertSame(md5($order->get_order_key()), OrderRows::get($order->get_id())['order_key']);
        }
        $this->assertSame(0, $this->finish()['changed']);
    }

    /** @return array<int, string|int|null> how to connect to the store's database beside WordPress */
    private function database(): array
    {
        $at = $GLOBALS['wpdb']->parse_db_host(DB_HOST);
        return array($at[0], DB_USER, DB_PASSWORD, DB_NAME, $at[1] ?: 3306, $at[2]);
    }

    public function testAnotherPluginsBackgroundWorkCannotEndOurs(): void
    {
        $this->on('prosper202_oa_background', static function () {
            throw new Error('planted');
        });
        $this->assertTrue(Background::run(10)['finished']);
        $this->assertGreaterThan(0, Background::lastRun()['at']);
    }

    public function testAnAddOnThatFailsHasItsNextTurnInAnHour(): void
    {
        $calls = 0;
        $fails = true;
        $seen = array();
        $this->on('prosper202_oa_background', static function () use (&$calls, &$fails, &$seen) {
            $calls++;
            $seen = array('status' => get_option(Background::STATUS), 'overdue' => Background::overdue());
            if ($fails) {
                throw new Error('planted');
            }
        }, 0);
        Background::run(10);
        $this->assertFalse($seen['overdue'], 'the run counts as done before the add-on has its turn');
        $this->assertGreaterThan(time() - 60, $seen['status']['at']);
        Background::run(10);
        $this->assertSame(1, $calls);

        $fails = false;
        $this->option(Background::STATUS, array('addons' => time() - HOUR_IN_SECONDS - 1) + get_option(Background::STATUS));
        Background::run(10);
        Background::run(10);
        $this->assertSame(3, $calls, 'one that works has a turn in every run');
    }

    /**
     * A page reads its options once, when it begins, and may end long after the run.
     *
     * @return array{0: callable, 1: callable} what a page that begins now would read, and the run is over for everybody but it
     */
    private function pages(): array
    {
        $read = null;
        return array(
            static function () use (&$read) {
                wp_cache_delete('alloptions', 'options');
                $read = wp_load_alloptions();
            },
            static function () use (&$read) {
                wp_cache_set('alloptions', $read, 'options');
            },
        );
    }

    private function stored(): array
    {
        wp_cache_delete('alloptions', 'options');
        return get_option(Background::STATUS);
    }

    /** It saw the mark that other plugins' work has begun. The run is over by the time the page writes. */
    public function testAPageThatBeganDuringARunWritesNothingOfItBack(): void
    {
        $calls = 0;
        list($begin, $end) = $this->pages();
        $this->on('prosper202_oa_background', static function () use (&$calls, $begin) {
            $calls++ === 0 && $begin();
        }, 0);
        $this->option(Background::STATUS, array('at' => time() - 7200, 'left' => 5));
        $this->option(Background::LOOKED, time() - DAY_IN_SECONDS - 1);
        Background::run(10);
        $after = $this->stored();
        $this->assertSame(0, $after['addons']);

        $end();
        $this->assertGreaterThan(0, get_option(Background::STATUS)['addons'], 'what the page knows');
        Background::ensureScheduled();
        $this->assertSame($after, $this->stored());

        // A page of the admin can begin a run of its own.
        $end();
        Background::run(10);
        $this->assertSame(array(2, 0), array($calls, $this->stored()['addons']));
    }

    /** Other plugins' work may take longer than the lock lasts. */
    public function testARunThatIsOvertakenKeepsTheLaterOnesNotes(): void
    {
        $this->on('prosper202_oa_background', static function () {
            $GLOBALS['wpdb']->update($GLOBALS['wpdb']->options, array('option_value' => serialize(array('at' => 1999999999, 'left' => 7, 'addons' => time()))), array('option_name' => Background::STATUS));
        }, 0);
        Background::run(10);
        $this->assertSame(array('at' => 1999999999, 'left' => 7, 'addons' => 0), $this->stored());
    }

    /** What a run leaves when an add-on ends the process: its notes, and no hourly action any more. */
    public function testAfterAnAddOnEndedTheProcessTheHourlyRunComesBack(): void
    {
        $calls = 0;
        $left = null;
        $this->on('prosper202_oa_background', static function () use (&$calls, &$left) {
            $calls++;
            $left = $left ?? get_option(Background::STATUS);
        }, 0);
        Background::run(10);
        as_unschedule_all_actions(Background::HOOK);
        $find = static function () {
            return count(as_get_scheduled_actions(array('hook' => Background::HOOK, 'status' => 'pending'), 'ids'));
        };
        // For five minutes it may only be slow. Action Scheduler does not say either.
        $this->option(Background::STATUS, array('addons' => time() - 290) + $left);
        $this->option(Background::LOOKED, time() - 400);
        $this->assertFalse(Background::overdue());
        Background::ensureScheduled();
        $this->assertSame(0, $find());
        $this->option(Background::STATUS, array('addons' => time() - 301) + $left);
        Background::ensureScheduled();
        $this->assertSame(1, $find());
        // One look is enough.
        as_unschedule_all_actions(Background::HOOK);
        Background::ensureScheduled();
        $this->assertSame(0, $find());
        Background::run(10);
        $this->assertSame(1, $calls);
    }

    /** Asked from inside the follow-up, Action Scheduler says there is one: itself. */
    public function testEachFollowUpPlansTheNextWhileOrdersAreLeft(): void
    {
        $orders = array();
        for ($i = 0; $i < 9; $i++) {
            $orders[] = $this->order($this->email());
        }
        $this->forgetRows(...$orders);
        $this->on('prosper202_oa_renewal_of', $slow = static function ($of) {
            usleep(600000);
            return $of;
        });
        $waiting = static function () {
            return as_get_scheduled_actions(array('hook' => Background::MORE, 'group' => Background::GROUP, 'status' => 'pending'), 'ids');
        };
        as_unschedule_all_actions(Background::MORE);
        $next = as_schedule_single_action(time() - 1, Background::MORE, array(), Background::GROUP);
        // A server that allows little time, so that a slice ends after a second.
        ini_set('max_execution_time', '4');
        try {
            for ($run = 0; $run < 3; $run++) {
                ActionScheduler::runner()->process_action($next, 'test');
                $this->assertCount(1, $waiting(), "after follow-up $run");
                $next = $waiting()[0];
            }
            $left = Background::lastRun()['left'];
            $this->assertGreaterThan(0, $left);

            // One that finds another run at work does not end the chain either.
            global $wpdb;
            $wpdb->insert($wpdb->options, array('option_name' => Background::LOCK, 'option_value' => (time() + 50) . '.5e366c03f11ad96c', 'autoload' => 'no'));
            ActionScheduler::runner()->process_action($next, 'test');
            $wpdb->delete($wpdb->options, array('option_name' => Background::LOCK));
            $this->assertCount(1, $waiting());
            $this->assertSame($left, Background::lastRun()['left']);
        } finally {
            ini_set('max_execution_time', '0');
            as_unschedule_all_actions(Background::MORE);
            // Or every later test would pass for background work.
            unset($GLOBALS['wp_actions']['action_scheduler_before_execute']);
        }
        remove_filter('prosper202_oa_renewal_of', $slow);
        $this->assertSame(0, $this->finish()['left']);
        Background::onSchedule();
        $this->assertSame(array(), $waiting(), 'nothing is left to do');
    }

    public function testARunThatEndedTheProcessIsMissedWithinTheHour(): void
    {
        $find = static function () {
            return count(as_get_scheduled_actions(array('hook' => Background::HOOK, 'status' => 'pending'), 'ids'));
        };
        // Action Scheduler does not repeat an action that died. The last run that ended well is three hours ago.
        Background::unschedule();
        $this->option(Background::STATUS, array('at' => time() - 3 * HOUR_IN_SECONDS));
        $this->option(Background::LOOKED, time() - HOUR_IN_SECONDS - 1);
        $this->assertSame(0, $find());
        Background::ensureScheduled();
        $this->assertSame(1, $find());

        // Nobody looks again on every page: not within the hour, and not within the day while runs come.
        foreach (array(array(3 * HOUR_IN_SECONDS, HOUR_IN_SECONDS - 60), array(60, DAY_IN_SECONDS - 60)) as list($ran, $looked)) {
            as_unschedule_all_actions(Background::HOOK);
            $this->option(Background::STATUS, array('at' => time() - $ran));
            $this->option(Background::LOOKED, time() - $looked);
            Background::ensureScheduled();
            $this->assertSame(0, $find());
        }
    }

    public function testItIsScheduledOnceAndUnscheduled(): void
    {
        Background::unschedule();
        $this->assertFalse(as_has_scheduled_action(Background::HOOK));
        Background::ensureScheduled();
        Background::ensureScheduled();
        $find = static function () {
            return count(as_get_scheduled_actions(array('hook' => Background::HOOK, 'status' => 'pending'), 'ids'));
        };
        $this->assertSame(1, $find());
        $this->assertEqualsWithDelta(time(), get_option(Background::LOOKED), 5);
        $this->option(Background::LOOKED, time() - 86401);
        Background::ensureScheduled();
        $this->assertSame(1, $find());
        $this->assertEqualsWithDelta(time(), get_option(Background::LOOKED), 5);
    }

    /** "wp plugin uninstall --deactivate" deletes the files in the request that switches the plugin off. */
    public function testNoRunStartsAtTheEndOfTheRequestThatSwitchesThePluginOff(): void
    {
        foreach (array(false, true) as $isNetwork) {
            add_action('shutdown', array(Background::class, 'onAdminPage'), 1000, 0);
            Prosper202\OrderAttribution\Plugin::deactivate($isNetwork);
            $this->assertFalse(has_action('shutdown', array(Background::class, 'onAdminPage')));
            $this->assertFalse(as_has_scheduled_action(Background::HOOK));
        }
    }

    public function testOfPagesThatLookAtOnceOnePlansTheRun(): void
    {
        $find = static function () {
            return count(as_get_scheduled_actions(array('hook' => Background::HOOK, 'status' => 'pending'), 'ids'));
        };
        // The other page comes before this one notes that it looks, or before it plans the run.
        foreach (array('query' => '/^(INSERT|UPDATE|REPLACE) .*prosper202_oa_background_looked/s', 'pre_as_schedule_recurring_action' => '//') as $moment => $which) {
            foreach (array(false, time() - 86401) as $looked) {
                Background::unschedule();
                wp_cache_flush();
                $looked && $this->option(Background::LOOKED, $looked);
                list($begin, $end) = $this->pages();
                $begin();
                $other = true;
                $this->on($moment, $come = static function ($what) use ($which, $end, &$other) {
                    if ($other && preg_match($which, (string) $what)) {
                        $other = false;
                        $end();
                        Background::ensureScheduled();
                    }
                    return $what;
                });
                Background::ensureScheduled();
                remove_filter($moment, $come);
                $this->assertSame(array(false, 1), array($other, $find()), $moment . ' ' . $looked);
            }
        }
    }
}
