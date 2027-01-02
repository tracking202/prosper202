<?php

use PHPUnit\Framework\TestCase;
use Prosper202\OrderAttribution\Capture\Visitor;
use Prosper202\OrderAttribution\Identities;
use Prosper202\OrderAttribution\OrderRows;
use Prosper202\OrderAttribution\Orders\MoneySync;
use Prosper202\OrderAttribution\Orders\Recorder;
use Prosper202\OrderAttribution\Orders\Store;
use Prosper202\OrderAttribution\Schema;
use Prosper202\OrderAttribution\Touches;

require_once __DIR__ . '/OrderHelpers.php';

final class OrderCreditTest extends TestCase
{
    use OrderHelpers;

    private function consent(string $state): void
    {
        if ($state === 'unknown') {
            $this->setting('consent', 'always_ask');
            return;
        }
        $this->on('prosper202_oa_consent', static function () use ($state) {
            return $state === 'allowed';
        });
    }

    public function testTheBuyersOwnBrowserGivesTheOrderItsAd(): void
    {
        $visitor = $this->visitor();
        $email = $this->email();
        $ad = $this->touch($visitor, time() - 3600);
        $newsletter = $this->touch($visitor, time() - 60, 0);
        $this->browser($visitor);
        $order = $this->order($email);
        do_action('woocommerce_checkout_order_processed', $order->get_id(), array(), $order);

        $row = OrderRows::get($order->get_id());
        $this->assertNotNull($row, 'the row must exist before the payment page, not at the end of the request');
        $this->assertSame(array('browser', (string) $ad, (string) $newsletter, (string) $ad, $visitor), array($row['evidence'], $row['ad_touch_id'], $row['last_touch_id'], $row['first_touch_id'], $row['visitor']));
        $this->assertSame(array($visitor), $this->links($email));
        $this->assertCount(1, $this->seen('credited', $order->get_id()));
        $this->assertSame($order->get_id(), (int) $this->seen('credited', $order->get_id())[0][2]['order_id']);
    }

    public function testARetriedCheckoutChangesNothing(): void
    {
        $visitor = $this->visitor();
        $this->touch($visitor, time() - 3600);
        $this->browser($visitor);
        $order = $this->order($this->email());
        do_action('woocommerce_checkout_order_processed', $order->get_id(), array(), $order);
        $times = array('placed_gmt' => 0, 'synced_gmt' => 0);
        $first = array_diff_key($this->row($order), $times);
        $events = count($this->events);
        do_action('woocommerce_checkout_order_processed', $order->get_id(), array(), $order);
        do_action('woocommerce_store_api_checkout_order_processed', wc_get_order($order->get_id()));
        $this->assertSame($first, array_diff_key($this->row($order), $times));
        $this->assertCount($events, $this->events);
    }

    public function testAnotherBrowserIsFoundByTheEmailAndByTheAccount(): void
    {
        $phone = $this->visitor();
        $laptop = $this->visitor();
        $email = $this->email();
        $user = wp_create_user('u' . bin2hex(random_bytes(6)), 'x', strtolower($this->email()));
        $ad = $this->touch($phone, time() - 7200);
        Identities::link('email', Identities::hash('email', $email), $phone);
        Identities::link('account', Identities::hash('account', $user), $phone);

        $this->browser($laptop);
        $order = $this->order($email);
        Recorder::place($order, true);
        $row = $this->row($order);
        $this->assertSame(array('email', (string) $ad, $laptop), array($row['evidence'], $row['ad_touch_id'], $row['visitor']));
        $this->assertEqualsCanonicalizing(array($phone, $laptop), $this->links($email));

        wp_set_current_user($user);
        $order = $this->order($this->email(), array('customer' => $user));
        Recorder::place($order, true);
        $this->assertSame(array('account', (string) $ad), array($this->row($order)['evidence'], $this->row($order)['ad_touch_id']));

        // The laptop's own later click wins, and is the browser's.
        $own = $this->touch($laptop, time() - 60);
        $order = $this->order($email);
        Recorder::place($order, true);
        $this->assertSame(array('browser', (string) $own), array($this->row($order)['evidence'], $this->row($order)['ad_touch_id']));
    }

    public function testAnOrderMadeByStaffUsesTheCustomerAndNotTheStaffsBrowser(): void
    {
        $staff = $this->visitor();
        $customer = $this->visitor();
        $email = $this->email();
        $this->touch($staff, time() - 60);
        $ad = $this->touch($customer, time() - 3600);
        Identities::link('email', Identities::hash('email', $email), $customer);
        $this->browser($staff);
        wp_set_current_user(1);
        $order = $this->order($email);
        // Staff can also take an order through the checkout or a payment link.
        do_action('woocommerce_checkout_order_processed', $order->get_id(), array(), $order);
        do_action('woocommerce_before_pay_action', $order);
        $row = $this->row($order);
        $this->assertSame(array('email', (string) $ad, ''), array($row['evidence'], $row['ad_touch_id'], $row['visitor']));
        $this->assertSame(array($customer), $this->links($email));

        $order = $this->order($this->email());
        $this->assertSame(array('none', '0', ''), array($this->row($order)['evidence'], $this->row($order)['ad_touch_id'], $this->row($order)['visitor']));
    }

    public function testStaffBuyingForThemselvesAreBuyers(): void
    {
        $visitor = $this->visitor();
        $ad = $this->touch($visitor, time() - 60);
        $this->browser($visitor);
        wp_set_current_user(1);
        $email = wp_get_current_user()->user_email;
        $row = $this->checkout($this->order(strtoupper($email), array('customer' => 1)));
        $this->assertSame(array('browser', (string) $ad, $visitor), array($row['evidence'], $row['ad_touch_id'], $row['visitor']));
        $this->assertContains($visitor, $this->links($email));
    }

    /** In the shop's own checkout the order belongs to whoever is signed in, and WooCommerce notes that browser's visit. */
    public function testStaffWhoPlaceACustomersOrderInTheShopAreNotTheCustomer(): void
    {
        $editor = wp_insert_user(array('user_login' => 'e' . bin2hex(random_bytes(6)), 'user_pass' => 'x', 'user_email' => strtolower($this->email()), 'role' => 'editor'));
        foreach (array(1, $editor) as $user) {
            wp_set_current_user($user);
            $staff = $this->visitor();
            $this->touch($staff, time() - 60);
            $this->browser($staff);
            $email = $this->email();
            $order = $this->order($email, $this->wooEntry('gclid=Staffs_' . $user, time() - 60) + array('customer' => $user));
            $row = $this->checkout($order);
            $this->assertSame(array('staff', '0', ''), array($row['evidence'], $row['ad_touch_id'], $row['visitor']));
            $this->assertSame(array(), $this->links($email));

            // The customer then pays for it at home.
            $this->nextRequest();
            wp_set_current_user(0);
            $this->browser($this->visitor());
            do_action('woocommerce_before_pay_action', wc_get_order($order->get_id()));
            $this->assertSame('0', $this->row($order)['ad_touch_id'], 'the staff\'s visit is not the customer\'s');
            // The ad of the customer's own phone is found all the same.
            $phone = $this->visitor();
            $ad = $this->seenAt($phone, time() - 7200);
            Identities::link('email', Identities::hash('email', $email), $phone);
            Recorder::recredit($order->get_id());
            $this->assertSame((string) $ad, $this->row($order)['ad_touch_id']);
        }
    }

    /** An order made for a customer in the shop's own checkout can carry the account of whoever made it. */
    public function testWhatStaffBuyForThemselvesIsNoCustomersAd(): void
    {
        $user = wp_insert_user(array('user_login' => 'e' . bin2hex(random_bytes(6)), 'user_pass' => 'x', 'user_email' => strtolower($this->email()), 'role' => 'shop_manager'));
        wp_set_current_user($user);
        $visitor = $this->visitor();
        $ad = $this->seenAt($visitor, time() - 600);
        $this->browser($visitor);
        $own = wp_get_current_user()->user_email;
        $this->assertSame((string) $ad, $this->checkout($this->order($own, array('customer' => $user)))['ad_touch_id']);
        $this->assertSame(array($visitor), $this->links($own));
        $order = $this->order($this->email(), array('customer' => $user));
        $this->assertSame(array('staff', '0', ''), array($this->checkout($order)['evidence'], $this->row($order)['ad_touch_id'], $this->row($order)['visitor']));
        Recorder::recredit($order->get_id());
        $this->assertSame('0', $this->row($order)['ad_touch_id']);
    }

    public function testASiteCanSayWhoItsStaffAre(): void
    {
        $visitor = $this->visitor();
        $ad = $this->touch($visitor, time() - 60);
        $this->browser($visitor);
        $user = wp_insert_user(array('user_login' => 'e' . bin2hex(random_bytes(6)), 'user_pass' => 'x', 'user_email' => strtolower($this->email()), 'role' => 'administrator'));
        wp_set_current_user($user);
        $this->on('prosper202_oa_is_staff', '__return_false');
        $this->assertSame((string) $ad, $this->checkout($this->order($this->email(), array('customer' => $user)))['ad_touch_id']);
    }

    /** @dataProvider checkouts */
    public function testAReusedOrderIsDecidedAsOfWhenItWasPlaced(bool $block): void
    {
        $visitor = $this->visitor();
        $this->browser($visitor);
        $made = time() - 86400;
        $old = $this->seenAt($visitor, $made - 600);
        $new = $this->seenAt($visitor, time() - 600);
        // WooCommerce made the draft, or the order that was never paid, a day ago.
        $order = $this->order($this->email(), array('at' => $made));
        $row = $this->checkout($order, $block);
        $this->assertSame(array('browser', (string) $new, gmdate('Y-m-d H:i:s', $made)), array($row['evidence'], $row['ad_touch_id'], $row['created_gmt']));
        $this->assertEqualsWithDelta(time(), strtotime($row['placed_gmt'] . ' UTC'), 5);

        Recorder::recredit($order->get_id());
        $this->assertSame((string) $new, $this->row($order)['ad_touch_id'], 'decided again later');
        $order->set_billing_email($this->email());
        $order->save();
        $this->assertSame((string) $new, $this->row($order)['ad_touch_id'], 'and for another customer');

        // Placed before, left unpaid, and placed again after another ad.
        $this->age($order, $made);
        Recorder::recredit($order->get_id());
        $this->assertSame((string) $old, $this->row($order)['ad_touch_id']);
        $this->assertSame((string) $new, $this->checkout($order, $block)['ad_touch_id']);
    }

    public function checkouts(): array
    {
        return array('the checkout page' => array(false), 'the block checkout' => array(true));
    }

    public function testPayingThroughAPaymentLinkIsNotPlacing(): void
    {
        $visitor = $this->visitor();
        $this->browser($visitor);
        $made = time() - 86400;
        $ad = $this->seenAt($visitor, $made - 600);
        $order = $this->order($this->email());
        $order->set_created_via('checkout');
        $order->save();
        $this->checkout($order);
        $this->age($order, $made);
        $this->seenAt($visitor, time() - 600);
        $before = $this->row($order);
        $this->assertSame((string) $ad, $before['ad_touch_id']);

        do_action('woocommerce_before_pay_action', wc_get_order($order->get_id()));
        $this->assertSame($before, $this->row($order));
        // The block checkout fires the hook of a new order; only its address says that this one is paid for.
        if (!preg_grep('~^/wc/store/v1/checkout/\(~', array_keys(rest_get_server()->get_routes()))) {
            // Older WooCommerce sends every payment link to the classic page.
            return;
        }
        $this->on('woocommerce_store_api_disable_nonce_check', '__return_true');
        $paid = false;
        $this->on('woocommerce_store_api_checkout_order_processed', static function () use (&$paid) {
            $paid = true;
        });
        $address = array('first_name' => 'Ada', 'last_name' => 'Byron', 'address_1' => '1 Main St', 'city' => 'Fresno', 'state' => 'CA', 'postcode' => '93650', 'country' => 'US', 'phone' => '5555550100');
        $request = new WP_REST_Request('POST', '/wc/store/v1/checkout/' . $order->get_id());
        $request->set_body_params(array('key' => $order->get_order_key(), 'billing_email' => $order->get_billing_email(), 'billing_address' => $address + array('email' => $order->get_billing_email()), 'shipping_address' => $address, 'payment_method' => 'cod'));
        $answer = rest_do_request($request);
        $this->assertTrue($paid, wp_json_encode($answer->get_data()));
        $after = $this->row($order);
        foreach (array('ad_touch_id', 'placed_gmt', 'visitor', 'evidence') as $column) {
            $this->assertSame($before[$column], $after[$column]);
        }
    }

    public function testAnInvoiceTakesTheBrowserThatPaysForItAndLinksNobody(): void
    {
        $made = time() - 86400;
        $email = $this->email();
        $order = $this->order($email, array('at' => $made));
        $this->assertSame('', $this->row($order)['visitor']);
        $visitor = $this->visitor();
        $ad = $this->seenAt($visitor, $made - 600);
        $this->seenAt($visitor, time() - 600);
        $this->browser($visitor);
        $this->nextRequest();
        do_action('woocommerce_before_pay_action', wc_get_order($order->get_id()));
        $row = $this->row($order);
        $this->assertSame(array('browser', (string) $ad, $visitor), array($row['evidence'], $row['ad_touch_id'], $row['visitor']));
        $this->assertSame(array(), $this->links($email), 'whoever pays may be somebody else');
    }

    public function testADateChangedByHandMovesAnOrderNobodyPlacedAtTheCheckout(): void
    {
        $visitor = $this->visitor();
        $email = $this->email();
        $old = $this->seenAt($visitor, time() - 5 * 86400);
        $new = $this->seenAt($visitor, time() - 86400);
        Identities::link('email', Identities::hash('email', $email), $visitor);
        $order = $this->order($email);
        $this->assertSame((string) $new, $this->row($order)['ad_touch_id']);
        $order->set_date_created(time() - 4 * 86400);
        $order->save();
        $row = $this->row($order);
        $this->assertSame(array($row['created_gmt'], (string) $old), array($row['placed_gmt'], $row['ad_touch_id']));

        $order = $this->order($email);
        $order->set_created_via('checkout');
        $order->save();
        $placed = $this->checkout($order)['placed_gmt'];
        $order = wc_get_order($order->get_id());
        $order->set_date_created(time() - 4 * 86400);
        $order->save();
        $row = $this->row($order);
        $this->assertSame(array($placed, (string) $new), array($row['placed_gmt'], $row['ad_touch_id']));
        $this->assertNotSame($placed, $row['created_gmt']);

        // Moved to where the days no longer reach back to its ad, it is still the same order.
        $order = $this->order($email, array('at' => time() - 4 * 86400));
        $this->assertSame((string) $old, $this->row($order)['ad_touch_id']);
        $this->setting('window_days', 2);
        $order->set_date_created(time() - 2 * 86400);
        $order->save();
        $row = $this->row($order);
        $this->assertSame(array($row['created_gmt'], 'email', (string) $old), array($row['placed_gmt'], $row['evidence'], $row['ad_touch_id']));
    }

    /** Anybody can give an email at the checkout, and say that a click was last week. */
    public function testAClickOfAnotherBrowserCountsOnlyWhenTheStoreHadSeenItBeforeTheOrder(): void
    {
        $placed = time() - 3600;
        foreach (array('email', 'account') as $kind) {
            $email = $this->email();
            $user = wp_create_user('u' . bin2hex(random_bytes(6)), 'x', strtolower($this->email()));
            $order = $this->order($email, array('at' => $placed, 'customer' => $user));
            $this->row($order);
            $other = $this->visitor();
            $this->touch($other, $placed - 600);
            Identities::link($kind, Identities::hash($kind, $kind === 'email' ? $email : $user), $other);
            Recorder::recredit($order->get_id());
            $this->assertSame('0', $this->row($order)['ad_touch_id'], $kind);
            $ad = $this->seenAt($other, $placed - 700);
            Recorder::recredit($order->get_id());
            $this->assertSame((string) $ad, $this->row($order)['ad_touch_id'], $kind);
        }
        // What the order's own browser held back, for a slow connection or a banner, still counts.
        $own = $this->visitor();
        $this->browser($own);
        $order = $this->order($this->email(), array('at' => $placed));
        Recorder::place($order, true);
        $ad = $this->touch($own, $placed - 600);
        Recorder::recredit($order->get_id());
        $this->assertSame((string) $ad, $this->row($order)['ad_touch_id']);
    }

    public function testAnEmailFillsAGapAndNeverTakesAnAdsPlace(): void
    {
        $placed = time() - 3600;
        $orderOf = function (?int $isAd) use ($placed) {
            $own = $this->visitor();
            $this->browser($own);
            $ad = $isAd === null ? 0 : $this->seenAt($own, $placed - 7200, $isAd);
            $order = $this->order($this->email(), array('at' => $placed));
            Recorder::place($order, true);
            $this->assertSame((string) $ad, $this->row($order)['ad_touch_id']);
            return array($order, (string) $ad);
        };
        $link = function (WC_Order $order, string $kind = 'email') use ($placed) {
            $other = $this->visitor();
            $ad = $this->seenAt($other, $placed - 60);
            Identities::link($kind, Identities::hash($kind, $kind === 'email' ? $order->get_billing_email() : $order->get_customer_id()), $other);
            Recorder::recredit($order->get_id());
            return (string) $ad;
        };
        $now = function (WC_Order $order) {
            return array($this->row($order)['evidence'], $this->row($order)['ad_touch_id']);
        };

        list($order, $ad) = $orderOf(2);
        $link($order);
        $this->assertSame(array('browser', $ad), $now($order), 'a proven ad stays');
        $this->assertSame($ad, $this->row($order)['last_touch_id']);
        // Nor does it when the order is saved with another customer.
        $order->set_customer_id(wp_create_user('u' . bin2hex(random_bytes(6)), 'x', strtolower($this->email())));
        $order->save();
        $this->assertSame(array('browser', $ad), $now($order));
        $theirs = $link($order, 'account');
        $this->assertSame(array('account', $theirs), $now($order), 'an account is proof');
        $link($order);
        $this->assertSame(array('account', $theirs), $now($order));

        foreach (array(1, null) as $isAd) {
            list($order) = $orderOf($isAd);
            $filled = $link($order);
            $this->assertSame(array('email', $filled), $now($order));
            $link($order);
            $this->assertSame(array('email', $filled), $now($order), 'now it has one');
        }
    }

    public function testAnOrderPlacedAgainBelongsToTheBuyersLatestAdOnAnyDevice(): void
    {
        $laptop = $this->visitor();
        $this->browser($laptop);
        $email = $this->email();
        $this->seenAt($laptop, time() - 3 * 86400);
        $order = $this->order($email);
        $this->checkout($order);
        $this->age($order, time() - 2 * 86400);
        $phone = $this->visitor();
        Identities::link('email', Identities::hash('email', $email), $phone);
        $ad = $this->seenAt($phone, time() - 3600);
        $this->assertSame(array('email', (string) $ad), array($this->checkout($order)['evidence'], $this->row($order)['ad_touch_id']));
    }

    public function testAnEmailCorrectedByAnAdminKeepsTheAdOfTheBrowserThatOrdered(): void
    {
        $own = $this->visitor();
        $ad = $this->touch($own, time() - 600);
        $this->browser($own);
        $order = $this->order($this->email());
        $this->checkout($order);
        $_COOKIE = array();
        wp_set_current_user(1);
        $right = $this->email();
        $order->set_billing_email($right);
        $order->save();
        $row = $this->row($order);
        $this->assertSame(array('browser', (string) $ad, Identities::hash('email', $right)), array($row['evidence'], $row['ad_touch_id'], $row['email_hash']));
        $this->assertSame(array(), $this->links($right), 'an admin\'s correction links no browser');
    }

    /** @return array<int, string|int> */
    private function credits(WC_Order $order): array
    {
        $row = $this->row($order);
        return array($row['evidence'], (int) $row['ad_touch_id'], (int) $row['last_touch_id'], (int) $row['first_touch_id']);
    }

    /** @dataProvider older */
    public function testADeletedAccountTakesNoAdOffItsOrders(bool $hasOlder, bool $isOther): void
    {
        $phone = $this->visitor();
        $email = strtolower($this->email());
        $user = $this->customer($isOther ? $this->email() : $email);
        $older = $hasOlder ? $this->seenAt($phone, time() - 7200) : 0;
        wp_set_current_user($user);
        $ad = $this->seenAt($phone, time() - 3600);
        Identities::link('account', Identities::hash('account', $user), $phone);
        Identities::link('email', Identities::hash('email', get_userdata($user)->user_email), $phone);
        $this->browser($this->visitor());
        $order = $this->order($email, array('customer' => $user));
        $this->assertSame((string) $ad, $this->checkout($order)['ad_touch_id']);
        $before = $this->credits($order);
        $_COOKIE = array();
        wp_set_current_user(1);
        require_once ABSPATH . 'wp-admin/includes/user.php';
        $this->assertTrue(wp_delete_user($user));
        wp_set_current_user(0);
        $this->assertSame(0, (int) Store::fresh($order->get_id())->get_customer_id());
        $this->nextRequest();
        MoneySync::noteId($order->get_id());
        $row = $this->row($order);
        $this->assertSame('', $row['account_hash']);
        $this->assertSame(array((int) $ad, $hasOlder ? $older : (int) $ad), array((int) $row['ad_touch_id'], (int) $row['first_touch_id']));
        $this->assertSame(array_slice($before, 1), array_slice($this->credits($order), 1));
        Recorder::recredit($order->get_id());
        $this->assertSame((string) $ad, $this->row($order)['ad_touch_id']);
    }

    public function older(): array
    {
        return array('with an older ad of a guest' => array(true, false), 'with no other ad' => array(false, false), 'billed to another address' => array(false, true));
    }

    public function testFewerDaysTakeNoAdFromAnOrderThatHasIt(): void
    {
        $own = $this->visitor();
        $email = strtolower($this->email());
        $placed = time() - 10 * 86400;
        $first = $this->seenAt($own, $placed - 40 * 86400, 0);
        $ad = $this->seenAt($own, $placed - 30 * 86400);
        $last = $this->seenAt($own, $placed - 20 * 86400, 0);
        $this->browser($own);
        $order = $this->order($email);
        $this->checkout($order);
        $this->age($order, $placed);
        Recorder::recredit($order->get_id());
        $this->assertSame(array('browser', $ad, $last, $first), $this->credits($order));
        $_COOKIE = array();
        $this->setting('window_days', 7);
        $this->customer($email);
        wc_update_new_customer_past_orders(get_user_by('email', $email)->ID);
        $this->assertNotSame('', $this->row($order)['account_hash']);
        $this->assertSame(array('browser', $ad, $last, $first), $this->credits($order));
        // A later ad inside the days is a better one. A new order has the seven days alone.
        $better = $this->seenAt($own, $placed - 86400);
        Recorder::recredit($order->get_id());
        $this->assertSame(array('browser', $better, $better, $first), $this->credits($order));
        $this->assertSame('0', $this->row($this->order($email, array('at' => $placed - 10 * 86400)))['ad_touch_id']);
    }

    /**
     * Whose the old address was is not known: it may have been another customer's, or the order theirs. What came by it
     * alone goes, and what the buyer's own browser or account came by stays.
     */
    public function testACorrectedEmailLeavesOnlyWhatTheOldOneFound(): void
    {
        list($phone, $tablet, $own) = array($this->visitor(), $this->visitor(), $this->visitor());
        list($wrong, $right) = array($this->email(), $this->email());
        $user = $this->customer($this->email());
        $strangers = $this->seenAt($phone, time() - 3600);
        Identities::link('email', Identities::hash('email', $wrong), $phone);
        $theirs = $this->seenAt($tablet, time() - 5400);
        Identities::link('account', Identities::hash('account', $user), $tablet);
        $mine = $this->seenAt($own, time() - 7200);
        $correct = function (WC_Order $order) use ($right) {
            $order->set_billing_email($right);
            $order->save();
            $this->assertSame(Identities::hash('email', $right), $this->row($order)['email_hash']);
            return $this->credits($order);
        };
        $order = $this->order($wrong);
        $this->assertSame(array('email', $strangers, $strangers, $strangers), $this->credits($order));
        $this->assertSame(array('none', 0, 0, 0), $correct($order));

        $this->browser($own);
        $order = $this->order($wrong);
        $this->checkout($order);
        $_COOKIE = array();
        $this->assertSame(array('email', $strangers, $strangers, $mine), $this->credits($order));
        $this->assertSame(array('browser', $mine, $mine, $mine), $correct($order));

        $order = $this->order($wrong, array('customer' => $user));
        $this->assertSame(array('email', $strangers, $strangers, $theirs), $this->credits($order));
        $this->assertSame(array('account', $theirs, $theirs, $theirs), $correct($order));
        // Nor is it lost when the days are fewer by then, or the browser is one of very many.
        $order = $this->order($this->email(), array('customer' => $user));
        $this->assertSame(array('account', $theirs, $theirs, $theirs), $this->credits($order));
        $this->setting('window_days', 1);
        $GLOBALS['wpdb']->query($GLOBALS['wpdb']->prepare('UPDATE %i SET touched_gmt = %s WHERE touch_id = %d', Schema::table('touches'), gmdate('Y-m-d H:i:s', time() - 3 * 86400), $theirs));
        for ($i = 0; $i < 51; $i++) {
            Identities::link('account', Identities::hash('account', $user), $this->visitor());
        }
        $GLOBALS['wpdb']->query($GLOBALS['wpdb']->prepare('UPDATE %i SET seen_gmt = %s WHERE visitor = %s', Schema::table('identities'), gmdate('Y-m-d H:i:s', time() - 86400), $tablet));
        $this->assertSame(array('account', $theirs, $theirs, $theirs), $correct($order));
        $this->browser($own);
        $this->setting('window_days', 30);
        $order = $this->order($this->email());
        $this->checkout($order);
        $_COOKIE = array();
        $this->setting('window_days', 1);
        $GLOBALS['wpdb']->query($GLOBALS['wpdb']->prepare('UPDATE %i SET touched_gmt = %s WHERE touch_id = %d', Schema::table('touches'), gmdate('Y-m-d H:i:s', time() - 3 * 86400), $mine));
        $this->assertSame(array('browser', $mine, $mine, $mine), $correct($order));
    }

    /**
     * In one save or in several, and whoever comes first.
     *
     * @dataProvider handovers
     */
    public function testAnOrderGivenAwayInStepsLeavesTheAdOfTheFirst(bool $isGuests, array $steps): void
    {
        $phone = $this->visitor();
        list($annas, $bens) = array(strtolower($this->email()), strtolower($this->email()));
        list($anna, $ben) = array($isGuests ? 0 : $this->customer($annas), $this->customer($bens));
        $ad = $this->seenAt($phone, time() - 3600);
        Identities::link('account', Identities::hash('account', $anna), $phone);
        Identities::link('email', Identities::hash('email', $annas), $phone);
        $this->order($annas, array('customer' => $anna));
        $order = $this->order($annas, array('customer' => $anna));
        $this->assertSame((string) $ad, $this->row($order)['ad_touch_id']);
        foreach ($steps as $step) {
            strpos($step, 'account') === false || $order->set_customer_id($ben);
            strpos($step, 'email') === false || $order->set_billing_email($bens);
            $order->save();
            $this->row($order);
            $told = wp_json_encode(Prosper202\OrderAttribution\Privacy\PersonalData::export($bens));
            $this->assertStringNotContainsString(Touches::get($ad)['click_id'], $told, $step);
            $this->assertStringNotContainsString($phone, $told, $step);
            $this->assertStringNotContainsString(Touches::get($ad)['campaign'], $told, $step);
        }
        $this->assertSame(array('none', 0, 0, 0), $this->credits($order));
        $own = $this->visitor();
        $his = $this->seenAt($own, time() - 9000);
        Identities::link('account', Identities::hash('account', $ben), $own);
        Recorder::recredit($order->get_id());
        $this->assertSame(array('account', $his, $his, $his), $this->credits($order));
    }

    public function handovers(): array
    {
        $ways = array();
        foreach (array('of an account' => false, 'of a guest' => true) as $whose => $isGuests) {
            foreach (array(array('account and email'), array('account', 'email'), array('email', 'account')) as $steps) {
                $ways[$whose . ', ' . implode(' then ', $steps)] = array($isGuests, $steps);
            }
        }
        return $ways;
    }

    /** It is what brought the sale, so the store goes on seeing it. Whoever has the order now is told nothing of it. */
    public function testWhoeverIsGivenAnOrderIsNotToldOfTheBrowserThatPlacedIt(): void
    {
        $own = $this->visitor();
        list($annas, $bens) = array(strtolower($this->email()), strtolower($this->email()));
        list($anna, $ben) = array($this->customer($annas), $this->customer($bens));
        $ad = $this->seenAt($own, time() - 1800);
        $this->browser($own);
        $order = $this->order($annas, array('customer' => $anna) + $this->wooEntry('', time() - 60, array('_wc_order_attribution_utm_source' => 'annas-letter')));
        $this->checkout($order);
        $_COOKIE = array();
        $tell = static function (string $email): array {
            $told = Prosper202\OrderAttribution\Privacy\PersonalData::export($email);
            return array(wp_json_encode($told['data']), array_column($told['data'], 'group_id'));
        };
        list($told, $groups) = $tell($annas);
        $this->assertSame(array('prosper202-orders', 'prosper202-clicks'), $groups);
        $order->set_customer_id($ben);
        $order->set_billing_email($bens);
        $order->save();
        $this->assertSame(array('browser', $ad, $ad, $ad), $this->credits($order));
        $this->assertSame('utm:annas-letter', $this->row($order)['woo_source']);
        list($told, $groups) = $tell($bens);
        $this->assertSame(array('prosper202-orders'), $groups);
        foreach (array($own, Touches::get($ad)['click_id'], Touches::get($ad)['campaign'], 'Google', 'annas-letter') as $hers) {
            $this->assertStringNotContainsString($hers, $told);
        }
        $this->assertStringContainsString('linked to another account or email address', $told);
        // Once he has used it himself it is his too.
        Identities::link('account', Identities::hash('account', $ben), $own);
        $this->assertSame(array('prosper202-orders', 'prosper202-clicks'), $tell($bens)[1]);
    }

    public function testAnOrderGivenToAnotherCustomerLeavesTheAdOfTheFirst(): void
    {
        $phone = $this->visitor();
        list($annas, $bens) = array(strtolower($this->email()), strtolower($this->email()));
        list($anna, $ben) = array($this->customer($annas), $this->customer($bens));
        $ad = $this->seenAt($phone, time() - 3600);
        Identities::link('account', Identities::hash('account', $anna), $phone);
        Identities::link('email', Identities::hash('email', $annas), $phone);
        $order = $this->order($annas, array('customer' => $anna));
        $this->assertSame(array('account', (string) $ad), array($this->row($order)['evidence'], $this->row($order)['ad_touch_id']));
        $order->set_customer_id($ben);
        $order->save();
        $this->assertSame(array('email', $ad, $ad, $ad), $this->credits($order), 'it still carries her address');
        $order->set_customer_id($anna);
        $order->save();
        $this->row($order);
        $order->set_customer_id($ben);
        $order->set_billing_email($bens);
        $order->save();
        $this->assertSame(array('none', 0, 0, 0), $this->credits($order));

        // The browser that placed it is the order's, whoever staff say the customer is.
        $own = $this->visitor();
        $ad = $this->seenAt($own, time() - 1800);
        $this->browser($own);
        $order = $this->order($annas, array('customer' => $anna));
        $this->checkout($order);
        $_COOKIE = array();
        $this->setting('window_days', 7);
        $order->set_customer_id($ben);
        $order->set_billing_email($bens);
        $order->save();
        $this->assertSame(array('browser', $ad, $ad, $ad), $this->credits($order));
    }

    /**
     * Somebody else was the next to order on the computer she clicked it on. Her order had the ad before that.
     *
     * @dataProvider arrivalsInAnAccount
     */
    public function testAGuestsOrderThatGoesIntoTheAccountOfItsAddressKeepsItsAd(string $how): void
    {
        $shared = $this->visitor();
        $annas = $this->email();
        $this->orderedIn($shared, $annas, 0, time() - 12000);
        $ad = $this->seenAt($shared, time() - 9000);
        $order = $this->orderedIn($this->visitor(), $annas, 0, time() - 7200);
        $this->orderedIn($shared, $this->email(), 0, time() - 5400);
        $this->assertSame(array('email', $ad, $ad, $ad), $this->credits($order));
        $anna = $this->customer($annas);
        if ($how === 'she registers') {
            wc_update_new_customer_past_orders($anna);
        } else {
            $order->set_customer_id($how === 'staff choose her' ? $anna : $this->customer($this->email()));
            $order->save();
        }
        $this->assertSame($how === 'staff choose another' ? array('none', 0, 0, 0) : array('email', $ad, $ad, $ad), $this->credits($order));
    }

    public function arrivalsInAnAccount(): array
    {
        return array('she registers' => array('she registers'), 'staff choose her' => array('staff choose her'), 'staff choose another' => array('staff choose another'));
    }

    /** By now it is known to be his click, and the one on her tablet to be hers. */
    public function testWhatIsSomebodyElsesMakesPlaceForAnAdOfHers(): void
    {
        list($shared, $tablet, $annas) = array($this->visitor(), $this->visitor(), $this->email());
        foreach (array($shared, $tablet) as $browser) {
            $this->orderedIn($browser, $annas, 0, time() - 12000);
        }
        $hers = $this->seenAt($tablet, time() - 9500);
        $his = $this->seenAt($shared, time() - 9000);
        $order = $this->orderedIn($this->visitor(), $annas, 0, time() - 7200);
        $this->assertSame(array('email', $his), array_slice($this->credits($order), 0, 2));
        $this->orderedIn($shared, $this->email(), 0, time() - 5400);
        wc_update_new_customer_past_orders($this->customer($annas));
        $this->assertSame(array('email', $hers, $hers, $hers), $this->credits($order));
    }

    /** In two saves, and each alone could be only a correction. */
    public function testAnOrderLeftWithTheAddressOfAnotherAccountLeavesTheAdOfTheFirst(): void
    {
        $phone = $this->visitor();
        list($anna, $ben) = array($this->customer($this->email()), $this->customer($bens = $this->email()));
        $ad = $this->seenAt($phone, time() - 3600);
        Identities::link('account', Identities::hash('account', $anna), $phone);
        $order = $this->order($this->email(), array('customer' => $anna));
        $this->assertSame(array('account', $ad, $ad, $ad), $this->credits($order));
        $order->set_billing_email($bens);
        $order->save();
        $this->assertSame(array('account', $ad, $ad, $ad), $this->credits($order), 'it is still in her account');
        $order->set_customer_id(0);
        $order->save();
        $this->assertSame(array('none', 0, 0, 0), $this->credits($order));
    }

    /** Staff clear a mistyped address, save, and type the right one: meanwhile the order names nobody. */
    public function testAnOrderWhoseAddressIsClearedAndTypedInAgainKeepsTheAdOfItsBrowser(): void
    {
        $own = $this->visitor();
        $ad = $this->seenAt($own, time() - 1800);
        $order = $this->orderedIn($own, $this->email(), 0, time() - 600);
        foreach (array('', $right = $this->email()) as $email) {
            $order->set_billing_email($email);
            $order->save();
            $this->assertSame(array('browser', $ad, $ad, $ad), $this->credits($order), $email);
        }
        $this->assertSame(array($own, Identities::hash('email', $right)), array($this->row($order)['visitor'], $this->row($order)['email_hash']));
    }

    /** Of a click cut from an erased person only the day is left, and its time reads as midday: later than an order of that morning. */
    public function testAClickOfWhichOnlyTheDayIsLeftStaysUntilALaterDaysIsFound(): void
    {
        global $wpdb;
        $placed = strtotime('yesterday 09:00 UTC') - 86400;
        $email = $this->email();
        $shared = $this->visitor();
        $ad = $this->seenAt($shared, $placed - 600);
        Identities::link('email', Identities::hash('email', $email), $shared);
        $order = $this->order($email, array('at' => $placed));
        $this->assertSame(array('email', $ad, $ad, $ad), $this->credits($order));
        $wpdb->update(Schema::table('touches'), array('visitor' => $this->visitor(), 'click_id' => '', 'touched_gmt' => gmdate('Y-m-d 12:00:00', $placed), 'stored_gmt' => gmdate('Y-m-d 12:00:00', $placed)), array('touch_id' => $ad));
        $this->seenAt($shared, $placed - 300);
        $order->set_billing_email($this->email());
        $order->save();
        $this->assertSame(array('email', $ad, $ad, $ad), $this->credits($order));
        $this->assertSame('ad', Prosper202\OrderAttribution\Report\Orders::one($order->get_id())['group']);

        $old = $this->order($email, array('at' => $placed + 86400 - 3600));
        $wpdb->update(Schema::table('orders'), array('evidence' => 'email', 'ad_touch_id' => $ad, 'last_touch_id' => $ad, 'first_touch_id' => $ad), array('order_id' => $this->row($old)['order_id']));
        $next = $this->visitor();
        $better = $this->seenAt($next, $placed + 86400 - 7200);
        $wpdb->update(Schema::table('orders'), array('visitor' => $next), array('order_id' => $old->get_id()));
        Recorder::recredit($old->get_id());
        $this->assertSame(array('browser', $better, $better, $ad), $this->credits($old));
    }

    /**
     * The shopper presses "Place order" again, or is erased, after this request has read the order's row and before it
     * writes what it made of it.
     *
     * @dataProvider meanwhile
     */
    public function testWhatAnotherRequestStoredMeanwhileIsNotOverwritten(string $work, string $other): void
    {
        global $wpdb;
        list($before, $now, $phone) = array($this->visitor(), $this->visitor(), $this->visitor());
        $email = $this->email();
        $this->seenAt($before, time() - 7200);
        $last = $this->seenAt($now, time() - 600);
        $this->browser($before);
        $order = $this->order($email);
        $this->checkout($order);
        $_COOKIE = array();
        $this->seenAt($phone, time() - 3600);
        Identities::link('email', Identities::hash('email', $email), $phone);
        if ($work === 'sync') {
            // Something it has to decide again for.
            $wpdb->update(Schema::table('orders'), array('account_hash' => Identities::hash('account', 999999999)), array('order_id' => $order->get_id()));
        } else {
            $wpdb->update(Schema::table('orders'), array('first_touch_id' => 0), array('order_id' => $order->get_id()));
        }
        $comes = true;
        $want = null;
        $this->on('query', function ($sql) use (&$comes, &$want, $order, $now, $other, $email) {
            if ($comes && preg_match('/^UPDATE `[^`]*prosper202_orders` SET/', $sql)) {
                $comes = false;
                if ($other === 'placed') {
                    $this->browser($now);
                    Recorder::place(wc_get_order($order->get_id()), true, true);
                    $_COOKIE = array();
                } else {
                    Prosper202\OrderAttribution\Privacy\PersonalData::erase($email);
                }
                $want = OrderRows::get($order->get_id());
            }
            return $sql;
        });
        $work === 'sync' ? MoneySync::sync($order->get_id()) : Recorder::recredit($order->get_id());
        $this->assertFalse($comes);
        $row = OrderRows::get($order->get_id());
        $this->assertSame($other === 'placed' ? array($now, 'browser', (string) $last) : array('', 'erased', $want['ad_touch_id']), array($row['visitor'], $row['evidence'], $row['ad_touch_id']));
        foreach (array('placed_gmt', 'email_hash', 'account_hash', 'last_touch_id', 'first_touch_id') as $column) {
            $this->assertSame($want[$column], $row[$column], $column);
        }
    }

    public function meanwhile(): array
    {
        $all = array();
        foreach (array('recredit', 'sync') as $work) {
            foreach (array('placed', 'erased') as $other) {
                $all["$work, $other"] = array($work, $other);
            }
        }
        return $all;
    }

    public function testARowThatNeverStaysTheSameIsLeftToTheNextRun(): void
    {
        $visitor = $this->visitor();
        $this->seenAt($visitor, time() - 600);
        $order = $this->order($this->email());
        $this->row($order);
        $GLOBALS['wpdb']->update(Schema::table('orders'), array('visitor' => $visitor), array('order_id' => $order->get_id()));
        $times = 0;
        $this->on('query', static function ($sql) use (&$times, $order) {
            if (preg_match('/^UPDATE `[^`]*prosper202_orders` SET `visitor`/', $sql) && ++$times < 9) {
                $GLOBALS['wpdb']->query('UPDATE ' . Schema::table('orders') . " SET last_touch_id = 999999990 + $times WHERE order_id = " . $order->get_id());
            }
            return $sql;
        });
        $this->expectExceptionMessage('changed by other requests');
        try {
            Recorder::recredit($order->get_id());
        } finally {
            $this->assertSame(5, $times);
            $this->assertSame('0', OrderRows::get($order->get_id())['ad_touch_id']);
        }
    }

    public function testAGuestWhoMakesAnAccountKeepsTheAdsOfEarlierOrders(): void
    {
        $own = $this->visitor();
        $email = strtolower($this->email());
        $ad = $this->touch($own, time() - 600);
        $this->browser($own);
        $order = $this->order($email);
        $this->checkout($order);
        $user = wp_create_user('u' . bin2hex(random_bytes(6)), 'x', $email);
        wc_update_new_customer_past_orders($user);
        $row = $this->row($order);
        $this->assertSame(array('browser', (string) $ad, Identities::hash('account', $user)), array($row['evidence'], $row['ad_touch_id'], $row['account_hash']));
        // Signed in on a phone that never saw an ad, the customer orders with another address.
        wp_set_current_user($user);
        $this->browser($this->visitor());
        $row = $this->checkout($this->order($this->email(), array('customer' => $user)));
        $this->assertSame(array('account', (string) $ad), array($row['evidence'], $row['ad_touch_id']));
    }

    public function testAnOrderNoCheckoutHookAnnouncedIsMetAtTheEndOfTheRequest(): void
    {
        $visitor = $this->visitor();
        $ad = $this->touch($visitor, time() - 60);
        $this->browser($visitor);
        $order = $this->order($this->email());
        $this->assertNull(OrderRows::get($order->get_id()));
        $row = $this->row($order);
        $this->assertSame(array('browser', (string) $ad, '2000'), array($row['evidence'], $row['ad_touch_id'], $row['gross']));
    }

    /** What the payment service's own request does to an order: it has no cookie, and did not make it. */
    private function notice(WC_Order $order): array
    {
        $cookies = $_COOKIE;
        $_COOKIE = array();
        Recorder::place(wc_get_order($order->get_id()), false);
        $_COOKIE = $cookies;
        $row = OrderRows::get($order->get_id());
        $this->assertSame(array('none', '0', ''), array($row['evidence'], $row['ad_touch_id'], $row['visitor']));
        return $row;
    }

    public function testTheBrowserThatMadeAnOrderIsFoundThoughThePaymentServicesNoticeCameFirst(): void
    {
        $visitor = $this->visitor();
        $ad = $this->touch($visitor, time() - 60);
        $this->browser($visitor);
        $email = $this->email();
        $order = $this->order($email);
        $this->notice($order);
        $row = $this->row($order);
        $this->assertSame(array('browser', (string) $ad, $visitor), array($row['evidence'], $row['ad_touch_id'], $row['visitor']));
        $this->assertSame(array($visitor), $this->links($email), 'it is the buyer\'s as at any checkout');

        // Whoever comes across it later did not make it.
        $order = $this->order($this->email());
        $this->notice($order);
        $this->nextRequest();
        MoneySync::noteId($order->get_id());
        $this->assertSame('', $this->row($order)['visitor']);
    }

    public function testANoticeThatComesFirstChangesNoRuleAboutConsentOrStaff(): void
    {
        $visitor = $this->visitor();
        $this->touch($visitor, time() - 60);
        $this->browser($visitor);
        $of = function (string $email = '') {
            $email = $email ?: $this->email();
            $order = $this->order($email);
            $this->notice($order);
            $row = $this->row($order);
            $this->assertSame(array(), $this->links($email));
            return array($row['evidence'], $row['ad_touch_id'], $row['visitor']);
        };
        wp_set_current_user(1);
        $this->assertSame(array('none', '0', ''), $of(), 'staff');
        wp_set_current_user(0);
        $_SERVER['HTTP_USER_AGENT'] = 'WordPress/6.9; https://shop.example';
        $this->assertSame(array('none', '0', ''), $of(), 'background work with the cookies of whoever started it');
        unset($_SERVER['HTTP_USER_AGENT']);
        $this->consent('unknown');
        $this->assertSame(array('none', '0', ''), $of(), 'not asked yet');
        $this->consent('refused');
        $this->assertSame(array('no_consent', '0', ''), $of(), 'refused');
    }

    /**
     * Only what the checkout itself knew. A banner that PHP cannot read, or a store that was told to ask and does not, tells nothing.
     *
     * @dataProvider whyThereIsNoAd
     */
    public function testAnOrderWithoutAnAdSaysWhyWhereTheCheckoutKnew(string $how, string $why): void
    {
        $visitor = $this->visitor();
        $this->seenAt($visitor, time() - 3600);
        $email = $this->email();
        $this->browser($visitor);
        $type = static function () {
            return 'optin';
        };
        if ($how === 'staff for a customer') {
            wp_set_current_user(1);
        } elseif ($how === 'staff for themselves') {
            // Registering would tell that this browser is theirs.
            $_COOKIE = array();
            wp_set_current_user($this->customer($email));
            wp_get_current_user()->set_role('shop_manager');
            $this->browser($this->visitor());
        } elseif ($how === 'its script found a banner') {
            $_COOKIE = array('prosper202_known' => 'asked');
        } elseif (strpos($how, 'a banner PHP reads') === 0) {
            // Its stand-in for the WP Consent API.
            require_once __DIR__ . '/CaptureStoreTest.php';
            CaptureStoreTest::setUpBeforeClass();
            $this->on('wp_get_consent_type', $type, 1, 99);
            $how === 'a banner PHP reads, when the page is there' && $this->on('wp_consent_api_waitfor_consent_hook', '__return_true');
        } elseif ($how === 'a banner nobody can read') {
            $this->option('gdpr_enable_privacy_bar', '1');
            class_exists('GDPR_Public', false) || class_alias(self::class, 'GDPR_Public');
            $this->assertSame('GDPR', Prosper202\OrderAttribution\Capture\Consent::banner());
        } elseif ($how === 'told to ask, and no banner') {
            $this->consent('unknown');
        } elseif ($how === 'agreed, and came by no ad') {
            $this->browser($this->visitor());
            $this->consent('allowed');
        } else {
            $this->consent('refused');
        }
        try {
            $order = $this->order($email, array('customer' => $how === 'staff for themselves' ? get_current_user_id() : 0));
            $this->assertSame(array($why, '0', '0'), array_slice(array_values(array_intersect_key($this->checkout($order), array('evidence' => 1, 'ad_touch_id' => 1, 'last_touch_id' => 1))), 0, 3));
            $_COOKIE = array();
            wp_set_current_user(0);
            $this->nextRequest();

            // It is of the checkout, so nothing that is found out later changes it but an ad.
            $email = $this->email();
            $order = wc_get_order($order->get_id());
            $order->set_billing_email($email);
            $order->save();
            $this->assertSame($why, $this->row($order)['evidence']);
            Recorder::recredit($order->get_id());
            $this->assertSame($why, $this->row($order)['evidence']);
            $known = $this->visitor();
            $ad = $this->seenAt($known, time() - 7200);
            Identities::link('email', Identities::hash('email', $email), $known);
            Recorder::recredit($order->get_id());
            $this->assertSame($why === 'no_consent' ? array('no_consent', 0) : array('email', $ad), array($this->row($order)['evidence'], (int) $this->row($order)['ad_touch_id']));
        } finally {
            if (class_exists('GDPR_Public', false)) {
                // The class stays for the rest of the run, and is a banner unless it is switched off.
                unset($this->options['gdpr_enable_privacy_bar']);
                update_option('gdpr_enable_privacy_bar', '0');
            }
        }
    }

    public function whyThereIsNoAd(): array
    {
        $all = array();
        foreach (array('staff for a customer' => 'staff', 'staff for themselves' => 'staff', 'its script found a banner' => 'no_answer', 'a banner PHP reads' => 'no_answer', 'a banner PHP reads, when the page is there' => 'none',
            'a banner nobody can read' => 'none', 'told to ask, and no banner' => 'none', 'agreed, and came by no ad' => 'none', 'refused' => 'no_consent') as $how => $why) {
            $all[$how] = array($how, $why);
        }
        return $all;
    }

    /** What an order says is of its last time at the checkout. */
    public function testAnAnswerBeforeItIsPlacedAgainTakesTheReasonAway(): void
    {
        $visitor = $this->visitor();
        $ad = $this->seenAt($visitor, time() - 3600);
        $orders = array($this->order($this->email()), $this->order($this->email()));
        foreach ($orders as $i => $order) {
            $_COOKIE = array('prosper202_known' => 'asked');
            $this->assertSame('no_answer', $this->checkout($order)['evidence']);
            $this->browser($i ? $this->visitor() : $visitor);
            $this->assertSame($i ? array('none', '0') : array('browser', (string) $ad), array($this->checkout($order)['evidence'], $this->row($order)['ad_touch_id']));
        }
    }

    /** The two requests can also store the order's first row at the same moment. */
    public function testWhoeverStoresARowLastDoesNotTakeTheBrowserOffIt(): void
    {
        $visitor = $this->visitor();
        $ad = $this->touch($visitor, time() - 60);
        $order = $this->order($this->email());
        $shopper = function ($of, $made) use (&$shopper, $order, $visitor) {
            if ($made->get_id() === $order->get_id()) {
                remove_filter('prosper202_oa_renewal_of', $shopper);
                $this->browser($visitor);
                do_action('woocommerce_checkout_order_processed', $order->get_id(), array(), wc_get_order($order->get_id()));
                $_COOKIE = array();
            }
            return $of;
        };
        $this->on('prosper202_oa_renewal_of', $shopper, 2);
        Recorder::place(wc_get_order($order->get_id()), false);
        $row = OrderRows::get($order->get_id());
        $this->assertSame(array('browser', (string) $ad, $visitor, '2000'), array($row['evidence'], $row['ad_touch_id'], $row['visitor'], $row['gross']));
    }

    public function testWhoPaysForAnOrderPlacedAtTheCheckoutDoesNotGiveItAnAd(): void
    {
        foreach (array('checkout', 'store-api') as $checkout) {
            $_COOKIE = array();
            $this->session(array(Recorder::PAYING => null));
            $placed = time() - 7200;
            $order = $this->order($this->email());
            $order->set_created_via($checkout);
            $order->save();
            // The buyer came by no ad, and has no cookie of ours.
            $this->assertSame(array('none', ''), array($this->checkout($order)['evidence'], $this->row($order)['visitor']));
            $this->age($order, $placed);
            $payer = $this->visitor();
            $ad = $this->seenAt($payer, $placed - 600);
            $this->browser($payer);
            $this->nextRequest();
            do_action('woocommerce_before_pay_action', wc_get_order($order->get_id()));
            $this->assertSame(array('none', '0', ''), array($this->row($order)['evidence'], $this->row($order)['ad_touch_id'], $this->row($order)['visitor']));
            // At its second try too: after the first, WooCommerce's session names the order whoever pays.
            $this->session(array('order_awaiting_payment' => $order->get_id()));
            do_action('woocommerce_before_pay_action', wc_get_order($order->get_id()));
            $this->assertSame('none', $this->row($order)['evidence']);

            // Unless it is the browser whose cart became that order, which has answered the banner since.
            $this->session(array(Recorder::PAYING => null, 'order_awaiting_payment' => null, ($checkout === 'checkout' ? 'order_awaiting_payment' : 'store_api_draft_order') => $order->get_id()));
            do_action('woocommerce_before_pay_action', wc_get_order($order->get_id()));
            $this->session(array('order_awaiting_payment' => null, 'store_api_draft_order' => null));
            $this->assertSame(array('browser', (string) $ad), array($this->row($order)['evidence'], $this->row($order)['ad_touch_id']));
        }
    }

    private function session(array $values): void
    {
        WC()->session || WC()->initialize_session();
        foreach ($values as $name => $value) {
            WC()->session->set($name, $value);
        }
    }

    public function testWhoeverPaysCannotRefuseForTheBuyer(): void
    {
        $buyer = $this->visitor();
        $this->touch($buyer, time() - 600);
        $email = $this->email();
        $this->browser($buyer);
        $shop = $this->order($email);
        $shop->set_created_via('checkout');
        $shop->save();
        $this->checkout($shop);
        $_COOKIE = array();
        $this->nextRequest();
        // Made by staff for the same customer, and for one of whom nothing is known.
        $invoice = $this->order($email);
        $blank = $this->order($this->email());
        $this->assertSame(array('browser', 'email', 'none'), array($this->row($shop)['evidence'], $this->row($invoice)['evidence'], $this->row($blank)['evidence']));
        $this->nextRequest();

        $this->browser($this->visitor());
        $this->consent('refused');
        $this->session(array(Recorder::PAYING => null, 'order_awaiting_payment' => null, 'store_api_draft_order' => null));
        $before = array($this->row($shop), $this->row($invoice));
        foreach (array('at first', 'after a declined card') as $try) {
            foreach (array($shop, $invoice) as $order) {
                do_action('woocommerce_before_pay_action', wc_get_order($order->get_id()));
                $this->session(array('order_awaiting_payment' => $order->get_id()));
            }
            $this->assertSame($before, array($this->row($shop), $this->row($invoice)), $try);
        }
        do_action('woocommerce_before_pay_action', wc_get_order($blank->get_id()));
        $this->assertSame('no_consent', $this->row($blank)['evidence'], 'who pays is all that is known of its buyer');

        // The browser that placed it may still say no.
        $this->session(array(Recorder::PAYING => null, 'order_awaiting_payment' => $shop->get_id()));
        do_action('woocommerce_before_pay_action', wc_get_order($shop->get_id()));
        $this->session(array('order_awaiting_payment' => null));
        $this->assertSame(array('no_consent', '0', ''), array($this->row($shop)['evidence'], $this->row($shop)['ad_touch_id'], $this->row($shop)['email_hash']));
    }

    public function testADraftIsNoOrderUntilItBecomesOne(): void
    {
        $order = $this->order($this->email(), array('status' => 'checkout-draft'));
        do_action('woocommerce_store_api_checkout_order_processed', $order);
        $this->assertNull($this->row($order));
        $order->set_status('pending');
        $order->save();
        $this->assertNotNull($this->row($order));
    }

    public function testRefusedConsentUsesAndLinksNothingForGood(): void
    {
        $visitor = $this->visitor();
        $email = $this->email();
        $this->touch($visitor, time() - 60);
        $this->browser($visitor);
        $this->consent('refused');
        $order = $this->order($email, array('meta' => array('_wc_order_attribution_session_entry' => home_url('/?gclid=Refused_1'), '_wc_order_attribution_session_start_time' => gmdate('Y-m-d H:i:s'))));
        do_action('woocommerce_checkout_order_processed', $order->get_id(), array(), $order);
        $want = array('no_consent', '0', '0', '', '', '');
        $read = function () use ($order) {
            $row = $this->row($order);
            return array($row['evidence'], $row['ad_touch_id'], $row['last_touch_id'], $row['visitor'], $row['email_hash'], $row['account_hash']);
        };
        $this->assertSame($want, $read());
        $this->assertSame(array(), $this->links($email));

        // Another browser with the same email becomes known later; this order stays out of it.
        $other = $this->visitor();
        $this->touch($other, time() - 60);
        Identities::link('email', Identities::hash('email', $email), $other);
        Recorder::recredit($order->get_id());
        $order->set_status('processing');
        $order->save();
        $this->assertSame($want, $read());
        $this->assertSame('1', $this->row($order)['counted'], 'the money is kept all the same');
    }

    public function testUnknownConsentCountsAsYesOnlyForABrowserThatSaidItBefore(): void
    {
        $this->consent('unknown');
        $email = $this->email();
        $visitor = $this->visitor();
        $ad = $this->touch($visitor, time() - 60);
        $this->browser($visitor);
        $order = $this->order($email, $this->wooEntry('gclid=Unasked_1', time() - 60));
        $row = $this->checkout($order);
        $this->assertSame(array('none', '0', ''), array($row['evidence'], $row['ad_touch_id'], $row['visitor']), 'nothing of this browser is used');
        $this->assertSame(array(), $this->links($email));

        // The answer is still open, so a browser of the same customer that said yes can explain the order.
        $phone = $this->visitor();
        $theirs = $this->seenAt($phone, time() - 7200);
        Identities::link('email', Identities::hash('email', $email), $phone);
        Recorder::recredit($order->get_id());
        $this->assertSame(array('email', (string) $theirs), array($this->row($order)['evidence'], $this->row($order)['ad_touch_id']));

        $_COOKIE['prosper202_known'] = 'yes';
        $row = $this->checkout($this->order($this->email()));
        $this->assertSame(array('browser', (string) $ad, $visitor), array($row['evidence'], $row['ad_touch_id'], $row['visitor']));
    }

    /** A banner was added since this browser's click was kept, and waits for an answer. */
    public function testABrowserThatIsBeingAskedIsUsedAndNotLinked(): void
    {
        $visitor = $this->visitor();
        $ad = $this->touch($visitor, time() - 60);
        $this->browser($visitor);
        $_COOKIE[Visitor::KNOWN . Visitor::suffix()] = 'asked';
        $user = $this->customer($this->email());
        foreach (array('at the checkout', 'by a button') as $how) {
            $order = $this->order($email = $this->email(), array('customer' => $user));
            if ($how === 'by a button') {
                $this->notice($order);
            }
            $row = $how === 'by a button' ? $this->row($order) : $this->checkout($order);
            $this->assertSame(array('browser', (string) $ad, $visitor), array($row['evidence'], $row['ad_touch_id'], $row['visitor']), $how);
            $this->assertSame(array(), $this->links($email), $how);
            $this->assertSame(array(), Identities::visitors('account', Identities::hash('account', $user)), $how);
        }
    }

    public function testAnOrderWaitingForAnAnswerIsGivenItsAdByTheBuyersLaterYes(): void
    {
        $this->consent('unknown');
        $visitor = $this->visitor();
        $ad = $this->touch($visitor, time() - 60);
        $this->browser($visitor);
        $order = $this->order($this->email());
        $this->assertSame('none', $this->checkout($order)['evidence']);
        $_COOKIE['prosper202_known'] = 'yes';
        $this->assertSame(array('browser', (string) $ad), array($this->checkout($order)['evidence'], $this->row($order)['ad_touch_id']));
    }

    public function testAnInvoicePaidFromAnotherDeviceKeepsTheAdItHad(): void
    {
        $visitor = $this->visitor();
        $ad = $this->touch($visitor, time() - 60);
        $this->browser($visitor);
        $order = $this->order($this->email());
        do_action('woocommerce_checkout_order_processed', $order->get_id(), array(), $order);
        $this->consent('unknown');
        $_COOKIE = array('woocommerce_cart_hash' => 'x');
        do_action('woocommerce_before_pay_action', $order);
        $this->assertSame(array('browser', (string) $ad, $visitor), array($this->row($order)['evidence'], $this->row($order)['ad_touch_id'], $this->row($order)['visitor']));
    }

    public function testGlobalPrivacyControlIsNotedAndKept(): void
    {
        $this->browser($this->visitor());
        $_SERVER['HTTP_SEC_GPC'] = '1';
        $order = $this->order($this->email());
        do_action('woocommerce_checkout_order_processed', $order->get_id(), array(), $order);
        unset($_SERVER['HTTP_SEC_GPC']);
        do_action('woocommerce_checkout_order_processed', $order->get_id(), array(), $order);
        $this->assertSame('1', $this->row($order)['gpc']);
        $order = $this->order($this->email());
        do_action('woocommerce_checkout_order_processed', $order->get_id(), array(), $order);
        $this->assertSame('0', $this->row($order)['gpc']);
    }

    public function testTheWindowIsCountedBackFromTheOrder(): void
    {
        $this->setting('window_days', 7);
        $visitor = $this->visitor();
        $this->browser($visitor);
        $placed = time() - 1000;
        $this->touch($visitor, $placed - 7 * 86400 - 1);
        $order = $this->order($this->email(), array('at' => $placed));
        Recorder::place($order, true);
        $this->assertSame('0', $this->row($order)['ad_touch_id']);
        $edge = $this->touch($visitor, $placed - 7 * 86400);
        $this->touch($visitor, $placed + 1);
        Recorder::recredit($order->get_id());
        $this->assertSame((string) $edge, $this->row($order)['ad_touch_id']);
    }

    public function testABrowserLinkedLaterBringsTheCustomersRecentOrdersTheirAd(): void
    {
        $email = $this->email();
        $order = $this->order($email);
        $this->assertSame('0', $this->row($order)['ad_touch_id']);
        $phone = $this->visitor();
        $ad = $this->seenAt($phone, time() - 3600);
        $hash = Identities::hash('email', $email);
        Identities::link('email', $hash, $phone);
        $this->events = array();
        do_action('prosper202_oa_identity_linked', 'email', $hash, $phone);
        Recorder::recreditLinked();
        $this->assertSame(array('email', (string) $ad), array($this->row($order)['evidence'], $this->row($order)['ad_touch_id']));
        $this->assertCount(1, $this->seen('credited', $order->get_id()));
    }

    private function wooEntry(string $query, int $at, array $more = array()): array
    {
        return array('meta' => $more + array(
            '_wc_order_attribution_source_type' => 'utm',
            '_wc_order_attribution_utm_source' => 'google',
            '_wc_order_attribution_session_entry' => home_url('/product/tea-tin/?' . $query),
            '_wc_order_attribution_session_start_time' => gmdate('Y-m-d H:i:s', $at),
        ));
    }

    /** Its script makes a list of a tag the address repeats. */
    public function testATagThatTheAddressRepeatsInWooCommercesOwnRecord(): void
    {
        $order = $this->order($this->email(), $this->wooEntry('utm_source=old&utm_campaign=Old&utm_content=Oneword&gclid=Old_1&utm_source=google&utm_campaign=New&gclid=Real_2', time() - 60, array(
            '_wc_order_attribution_utm_source' => 'old,google', '_wc_order_attribution_utm_campaign' => 'Old,New', '_wc_order_attribution_utm_content' => 'One word',
        )));
        $touch = Touches::get((int) $this->row($order)['ad_touch_id']);
        $this->assertSame(array('Real_2', 'google', 'New', 'One word'), array($touch['click_id'], $touch['source'], $touch['campaign'], $touch['content']));
    }

    /**
     * WooCommerce 11.4 keeps the entry page without its query.
     *
     * @dataProvider recordsWithoutAnAddress
     */
    public function testTheTagsAreReadWhereWooCommerceKeepsNoAddress(array $tags, ?array $wanted): void
    {
        $meta = array('_wc_order_attribution_session_entry' => '/product/tea-tin/', '_wc_order_attribution_referrer' => 'https://www.google.com/');
        foreach ($tags as $name => $value) {
            $meta['_wc_order_attribution_' . $name] = $value;
        }
        $row = $this->row($this->order($this->email(), $this->wooEntry('', time() - 3600, $meta)));
        if ($wanted === null) {
            $this->assertSame(array('none', '0'), array($row['evidence'], $row['ad_touch_id']));
            return;
        }
        $touch = Touches::get((int) $row['ad_touch_id']);
        $this->assertSame('woocommerce', $row['evidence']);
        $this->assertSame($wanted, array($touch['platform'], $touch['source'], $touch['medium'], $touch['campaign'], $touch['campaign_id'], $touch['click_id']));
        $this->assertSame(array('/product/tea-tin/', 'www.google.com', 'woo'), array($touch['landing_path'], $touch['referrer_host'], $touch['seen_by']));
    }

    public function recordsWithoutAnAddress(): array
    {
        return array(
            'a click id without tags' => array(array('utm_source' => 'google', 'utm_medium' => 'cpc', 'utm_campaign' => 'google_cpc'), array('google', 'google', 'cpc', '', '', '')),
            'tags of an ad' => array(array('utm_source' => 'facebook', 'utm_medium' => 'paid_social', 'utm_campaign' => 'Mugs, blue', 'utm_id' => '120212345678901'), array('meta', 'facebook', 'paid_social', 'Mugs, blue', '120212345678901', '')),
            'tagged twice' => array(array('utm_source' => 'old,google', 'utm_medium' => 'email,cpc', 'utm_campaign' => 'Old,New'), array('google', 'google', 'cpc', 'New', '', '')),
            'tagged twice, with one name that has commas' => array(array('utm_source' => 'old,google', 'utm_medium' => 'email,cpc', 'utm_campaign' => 'Mugs, blue, large'), array('google', 'google', 'cpc', 'Mugs, blue, large', '', '')),
            'a newsletter' => array(array('utm_source' => 'news', 'utm_medium' => 'email', 'utm_campaign' => 'May'), null),
            'a search' => array(array('source_type' => 'organic', 'utm_source' => 'google', 'utm_medium' => 'organic'), null),
            'a word of the shop\'s own for a visit that had no tags' => array(array('source_type' => 'typein', 'utm_source' => '(direct)', 'utm_medium' => 'cpc'), null),
        );
    }

    public function testAnOrderFromBeforeTheInstallGetsTheAdInWooCommercesOwnRecord(): void
    {
        $at = time() - 5 * 86400;
        $order = $this->order($this->email(), $this->wooEntry('gclid=Old-Click_1&gad_campaignid=12345678901', $at));
        $row = $this->row($order);
        $touch = Touches::get((int) $row['ad_touch_id']);
        $this->assertSame(array('woocommerce', 'utm:google', ''), array($row['evidence'], $row['woo_source'], $row['visitor']));
        $this->assertSame(array('gclid', 'Old-Click_1', '12345678901', gmdate('Y-m-d H:i:s', $at), 'woo'), array($touch['click_id_type'], $touch['click_id'], $touch['campaign_id'], $touch['touched_gmt'], $touch['seen_by']));

        Recorder::recredit($order->get_id());
        $this->assertSame($row, $this->row($order), 'deciding again must not lose it');

        // WooCommerce's record is of the browser that ordered, so an email does not outvote it. An account does.
        $user = wp_create_user('u' . bin2hex(random_bytes(6)), 'x', strtolower($this->email()));
        $order->set_customer_id($user);
        $order->save();
        foreach (array('email' => $order->get_billing_email(), 'account' => $user) as $kind => $who) {
            $visitor = $this->visitor();
            Identities::link($kind, Identities::hash($kind, $who), $visitor);
            $this->seenAt($visitor, $at - 86400);
            $later = $this->seenAt($visitor, $at + 86400);
            Recorder::recredit($order->get_id());
            $this->assertSame($kind === 'email' ? array('woocommerce', $row['ad_touch_id']) : array('account', (string) $later), array($this->row($order)['evidence'], $this->row($order)['ad_touch_id']));
        }
    }

    public function testWooCommercesRecordNeverBeatsAProvenClickOfOurs(): void
    {
        $visitor = $this->visitor();
        $ad = $this->touch($visitor, time() - 3 * 86400);
        $this->browser($visitor);
        $order = $this->order($this->email(), $this->wooEntry('gclid=Later-Click_2', time() - 60));
        do_action('woocommerce_checkout_order_processed', $order->get_id(), array(), $order);
        $this->assertSame(array('browser', (string) $ad), array($this->row($order)['evidence'], $this->row($order)['ad_touch_id']));

        // A maybe-ad of ours gives way to a proven one of WooCommerce's, and to nothing less.
        $visitor = $this->visitor();
        $maybe = $this->touch($visitor, time() - 3600, 1);
        $this->browser($visitor);
        $order = $this->order($this->email(), $this->wooEntry('gclid=Proven_3', time() - 60));
        do_action('woocommerce_checkout_order_processed', $order->get_id(), array(), $order);
        $this->assertSame('woocommerce', $this->row($order)['evidence']);
        $order = $this->order($this->email(), $this->wooEntry('fbclid=Maybe_4', time() - 60));
        do_action('woocommerce_checkout_order_processed', $order->get_id(), array(), $order);
        $this->assertSame((string) $maybe, $this->row($order)['ad_touch_id']);
    }

    public function testWooCommercesRecordIsNoAdWhenItHoldsNoneOrIsTooOld(): void
    {
        foreach (array(
            $this->wooEntry('utm_source=news&utm_medium=email', time() - 60),
            $this->wooEntry('color=blue', time() - 60),
            $this->wooEntry('gclid=Too_Old', time() - 91 * 86400),
            array('meta' => array('_wc_order_attribution_source_type' => 'typein')),
            array('meta' => array('_wc_order_attribution_session_entry' => 'http:///?gclid=x')),
        ) as $more) {
            $row = $this->row($this->order($this->email(), $more));
            $this->assertSame(array('none', '0'), array($row['evidence'], $row['ad_touch_id']));
            $this->assertSame(array(), Touches::between(array(Prosper202\OrderAttribution\Orders\WooRecord::visitor((int) $row['order_id'])), 0, time()), 'nothing is stored for it either');
        }
    }

    /** As the order list's "Remove personal data" and WooCommerce's own clean-up of old orders do it. */
    private function anonymise(WC_Order $order, bool $unseen = false): void
    {
        // WooCommerce 8.2's own eraser hands wpdb::prepare() an order object, which WP_DEBUG reports.
        $this->on('doing_it_wrong_trigger_error', '__return_false');
        do_action('woocommerce_remove_order_personal_data', wc_get_order($order->get_id()));
        if ($unseen) {
            $noted = new ReflectionProperty(MoneySync::class, 'changed');
            $noted->setAccessible(true);
            $noted->setValue(null, array());
        }
        MoneySync::flush();
    }

    /** @return string[] what is left of a click that leads to somebody, its time and its campaign */
    private function left(int $click): array
    {
        $touch = Touches::get($click);
        return array($touch['click_id'], $touch['landing_path'], $touch['account_hash'], substr($touch['touched_gmt'], 11), $touch['campaign']);
    }

    public function testAnOrderWooCommerceMakesAnonymousIsErasedHereToo(): void
    {
        $visitor = $this->visitor();
        $email = $this->email();
        $ad = $this->touch($visitor, time() - 60);
        $this->browser($visitor);
        $order = $this->order($email);
        do_action('woocommerce_checkout_order_processed', $order->get_id(), array(), $order);
        $_COOKIE = array();
        $row = OrderRows::get($order->get_id());
        $this->assertSame(array('browser', (string) $ad, $visitor), array($row['evidence'], $row['ad_touch_id'], $row['visitor']));
        $this->assertNotSame('', $row['email_hash']);
        $this->assertNotSame('12:00:00', $this->left($ad)[3]);
        $campaign = $this->left($ad)[4];
        $this->events = array();

        $this->anonymise($order);
        $row = OrderRows::get($order->get_id());
        $this->assertSame(array('erased', '', '', ''), array($row['evidence'], $row['email_hash'], $row['account_hash'], $row['visitor']));
        $this->assertSame(array((string) $ad, '2000'), array($row['ad_touch_id'], $row['gross']));
        $this->assertSame(array('', '', '', '12:00:00', $campaign), $this->left($ad));
        $this->assertNotSame($visitor, Touches::get($ad)['visitor']);
        $this->assertSame(array(), $this->links($email));
        $credited = $this->seen('credited', $order->get_id());
        $this->assertSame(array('erased'), array_column(array_column($credited, 2), 'evidence'));

        // Nothing brings it back, and it is not written again.
        $this->assertSame('same', MoneySync::sync($order->get_id()));
        $this->touch($visitor, time() - 30);
        Recorder::recredit($order->get_id());
        $this->assertSame($row, OrderRows::get($order->get_id()));
    }

    /** One of two orders of the same click: what the other needs is its, until that is forgotten too. */
    public function testAnAnonymousOrderTakesNothingFromAnother(): void
    {
        $visitor = $this->visitor();
        $email = $this->email();
        $ad = $this->touch($visitor, time() - 60);
        $this->browser($visitor);
        list($old, $new) = array($this->order($email), $this->order($email));
        foreach (array($old, $new) as $order) {
            do_action('woocommerce_checkout_order_processed', $order->get_id(), array(), $order);
        }
        $_COOKIE = array();
        $before = array(Touches::get($ad), OrderRows::get($new->get_id()));
        $this->assertSame((string) $ad, $before[1]['ad_touch_id']);

        $this->anonymise($old);
        $this->assertSame('erased', OrderRows::get($old->get_id())['evidence']);
        $this->assertSame($before, array(Touches::get($ad), OrderRows::get($new->get_id())));
        $this->assertSame(array($visitor), $this->links($email));

        $this->anonymise($new);
        $this->assertSame(array('', '12:00:00'), array($this->left($ad)[0], $this->left($ad)[3]));
        $this->assertSame(array(), $this->links($email));
    }

    /** While the plugin was off, or as 0.3.0 left it: also where the owner lets WooCommerce keep the address. */
    public function testTheBackgroundFindsAnOrderMadeAnonymousUnseen(): void
    {
        global $wpdb;
        $orders = $ads = array();
        foreach (array('whole', 'mark', 'address') as $how) {
            $visitor = $this->visitor();
            $ads[$how] = $this->touch($visitor, time() - 60);
            $this->browser($visitor);
            $orders[$how] = $this->order($this->email());
            do_action('woocommerce_checkout_order_processed', $orders[$how]->get_id(), array(), $orders[$how]);
            $_COOKIE = array();
        }
        Prosper202\OrderAttribution\Background::run(30);
        $this->anonymise($orders['whole'], true);
        $this->on('woocommerce_privacy_remove_order_personal_data_props', '__return_empty_array');
        $this->anonymise($orders['mark'], true);
        $this->assertNotSame('', wc_get_order($orders['mark']->get_id())->get_billing_email());
        // Version 0.3.0 took only the hashes off.
        $orders['address']->set_billing_email('deleted@site.invalid');
        $orders['address']->save();
        MoneySync::flush();
        $wpdb->update(Schema::table('orders'), array('evidence' => 'browser'), array('order_id' => $orders['address']->get_id()));
        foreach ($orders as $order) {
            $this->assertSame('browser', OrderRows::get($order->get_id())['evidence']);
        }
        $this->assertSame(3, Prosper202\OrderAttribution\Background::run(30)['changed']);
        foreach ($orders as $how => $order) {
            $row = OrderRows::get($order->get_id());
            $this->assertSame(array('erased', '', '', '', (string) $ads[$how]), array($row['evidence'], $row['email_hash'], $row['account_hash'], $row['visitor'], $row['ad_touch_id']));
            $this->assertSame(array('', '12:00:00'), array($this->left($ads[$how])[0], $this->left($ads[$how])[3]));
        }
        $read = array();
        $this->on('woocommerce_order_get_total', static function ($total, $order) use (&$read) {
            $read[] = $order->get_id();
            return $total;
        }, 2);
        $this->assertSame(0, Prosper202\OrderAttribution\Background::run(30)['changed']);
        $this->assertSame(array(), $read);
    }

    /** A click with its number that came after the order is a stranger's. */
    public function testAnAnonymousOrderDoesNotCutALaterClickWithItsNumber(): void
    {
        global $wpdb;
        $visitor = $this->visitor();
        $ad = $this->touch($visitor, time() - 60);
        $this->browser($visitor);
        $order = $this->order($this->email());
        do_action('woocommerce_checkout_order_processed', $order->get_id(), array(), $order);
        $_COOKIE = array();
        $wpdb->update(Schema::table('touches'), array('touched_gmt' => gmdate('Y-m-d H:i:s', time() + 3600)), array('touch_id' => $ad));
        $click = Touches::get($ad);
        $this->anonymise($order);
        $this->assertSame($click, Touches::get($ad));
        $this->assertSame(array('erased', '0'), array(OrderRows::get($order->get_id())['evidence'], OrderRows::get($order->get_id())['ad_touch_id']));
    }

    public function testAnOrderWithoutARealAddressNamesNobody(): void
    {
        // Some tools only change the address.
        $row = $this->row($this->order('deleted@site.invalid'));
        $this->assertSame(array('', 'erased'), array($row['email_hash'], $row['evidence']));
    }

    public function testAnOrderAnonymisedBeforeItWasFirstReadIsErased(): void
    {
        $order = $this->order('deleted@site.invalid', array('meta' => array('_anonymized' => 'yes') + $this->wooEntry('gclid=Forgotten_1', time() - 60)['meta']));
        $row = $this->row($order);
        $this->assertSame(array('erased', '0', '', '', '2000'), array($row['evidence'], $row['ad_touch_id'], $row['email_hash'], $row['visitor'], $row['gross']));
        $this->assertSame(array(), Touches::between(array(Prosper202\OrderAttribution\Orders\WooRecord::visitor($order->get_id())), 0, time()));
        Recorder::recredit($order->get_id());
        MoneySync::noteId($order->get_id());
        $this->assertSame('erased', $this->row($order)['evidence']);
        $why = (new ReflectionClass(Prosper202\OrderAttribution\Cli::class))->getMethod('explain');
        $why->setAccessible(true);
        $this->assertStringContainsString('counts for no ad', implode("\n", $why->invoke(null, $row)));
    }

    /** @return int a customer's account */
    private function customer(string $email): int
    {
        $user = wp_insert_user(array('user_login' => 'c' . bin2hex(random_bytes(6)), 'user_pass' => 'x', 'user_email' => strtolower($email), 'role' => 'customer'));
        $this->assertIsInt($user);
        return $user;
    }

    /** One computer that a family shares: whoever signed in there before is not who clicked an ad there later. */
    public function testAClickMadeInAnotherAccountIsNotLent(): void
    {
        $shared = $this->visitor();
        list($annas, $bens) = array($this->email(), $this->email());
        list($anna, $ben) = array($this->customer($annas), $this->customer($bens));
        foreach (array(array($anna, $annas), array($ben, $bens)) as list($user, $email)) {
            Identities::link('account', Identities::hash('account', $user), $shared);
            Identities::link('email', Identities::hash('email', $email), $shared);
        }
        // Who was the next to sign in or order there is another question.
        $GLOBALS['wpdb']->update(Schema::table('identities'), array('seen_gmt' => gmdate('Y-m-d H:i:s', time() - 86400)), array('visitor' => $shared));
        $open = $this->seenAt($shared, time() - 9000);
        wp_set_current_user($anna);
        $hers = $this->seenAt($shared, time() - 7200);
        wp_set_current_user($ben);
        $his = $this->seenAt($shared, time() - 3600);
        wp_set_current_user(0);
        $this->assertSame(array('', Identities::hash('account', $anna), Identities::hash('account', $ben)), array_map(static function ($touch) {
            return Touches::get($touch)['account_hash'];
        }, array($open, $hers, $his)));

        // On her phone, which saw no ad: signed in, and as a guest with the address of her account.
        $this->browser($this->visitor());
        $row = $this->checkout($this->order($annas, array('customer' => $anna)));
        $this->assertSame(array('account', (string) $hers, (string) $hers, (string) $open), array($row['evidence'], $row['ad_touch_id'], $row['last_touch_id'], $row['first_touch_id']));
        $row = $this->checkout($this->order($annas));
        $this->assertSame(array('email', (string) $hers), array($row['evidence'], $row['ad_touch_id']));
        $this->assertSame((string) $his, $this->checkout($this->order($bens))['ad_touch_id']);

        // An address no account has: what came in an account there is not known to be this guest's.
        $guest = $this->email();
        Identities::link('email', Identities::hash('email', $guest), $shared);
        $order = $this->order($guest);
        $this->assertSame(array('email', (string) $open), array($this->checkout($order)['evidence'], $this->row($order)['ad_touch_id']));
        Recorder::recredit($order->get_id());
        $this->assertSame((string) $open, $this->row($order)['ad_touch_id']);

        // The browser that places an order is the buyer's with all it came by.
        $this->browser($shared);
        $this->assertSame((string) $his, $this->checkout($this->order($annas, array('customer' => $anna)))['ad_touch_id']);
    }

    /** An order placed in that browser then, as the store knows of it later. */
    private function orderedIn(string $browser, string $email, int $user, int $at): WC_Order
    {
        global $wpdb;
        $this->browser($browser);
        $order = $this->order($email, array('customer' => $user));
        $this->checkout($order);
        $_COOKIE = array();
        $this->age($order, $at);
        foreach (array('account' => $user, 'email' => $email) as $kind => $value) {
            $wpdb->update(Schema::table('identities'), array('seen_gmt' => gmdate('Y-m-d H:i:s', $at)), array('visitor' => $browser, 'hash' => Identities::hash($kind, $value)));
        }
        return $order;
    }

    /**
     * Two people order on one computer after one of them clicked an ad there. That the first of them did is the best
     * that is known, so the other one's order on their own phone has no ad.
     *
     * @dataProvider sharers
     */
    public function testAClickThatSomebodyElseOrderedAfterFirstIsNotLent(bool $isAnnaGuest, bool $isBenGuest): void
    {
        $shared = $this->visitor();
        list($annas, $bens) = array($this->email(), $this->email());
        $anna = $isAnnaGuest ? 0 : $this->customer($annas);
        $ben = $isBenGuest ? 0 : $this->customer($bens);
        $phone = function (string $email, int $user): WC_Order {
            $this->browser($this->visitor());
            $order = $this->order($email, array('customer' => $user));
            $this->checkout($order);
            $_COOKIE = array();
            return $order;
        };
        $how = static function (int $user): string {
            return $user ? 'account' : 'email';
        };
        $ad = $this->seenAt($shared, time() - 9000);
        $all = array($ad, $ad, $ad);
        $hers = $this->orderedIn($shared, $annas, $anna, time() - 7200);
        $early = $phone($bens, $ben);
        $his = $this->orderedIn($shared, $bens, $ben, time() - 5400);
        // What the browser placed itself stays as it was.
        $this->assertSame(array(array_merge(array('browser'), $all), array_merge(array('browser'), $all)), array($this->credits($hers), $this->credits($his)));

        $none = array('none', 0, 0, 0);
        $later = $phone($bens, $ben);
        $this->assertSame($none, $this->credits($later), 'decided at once');
        foreach (array('account' => $ben, 'email' => $bens) as $kind => $value) {
            Identities::hash($kind, $value) === '' || Recorder::recreditCustomer($kind, Identities::hash($kind, $value), 20);
        }
        $this->assertSame(array($none, $none), array($this->credits($early), $this->credits($later)), 'decided again');
        $this->assertSame(array_merge(array($how($anna)), $all), $this->credits($phone($annas, $anna)), 'hers');

        // What came after her and before him is his.
        $next = $this->seenAt($shared, time() - 6000);
        $this->assertSame(array($how($ben), $next, $next, $next), $this->credits($phone($bens, $ben)));
        $this->assertSame(array($how($anna), $ad, $ad, $ad), $this->credits($phone($annas, $anna)));
        // Nothing tells whose one is that nobody ordered after.
        $last = $this->seenAt($shared, time() - 60);
        $this->assertSame(array($how($ben), $last, $last, $next), $this->credits($phone($bens, $ben)));
        $this->assertSame(array($how($anna), $last, $last, $ad), $this->credits($phone($annas, $anna)));
    }

    public function sharers(): array
    {
        return array('two guests' => array(true, true), 'an account after a guest' => array(true, false), 'a guest after an account' => array(false, true), 'two accounts' => array(false, false));
    }

    public function testAClickThatSomebodyElseSignedInAfterFirstIsNotLent(): void
    {
        global $wpdb;
        $links = Schema::table('identities');
        list($annas, $bens) = array($this->email(), $this->email());
        $anna = $this->customer($annas);
        foreach (array(8000 => '0', 4000 => 'his') as $before => $has) {
            $shared = $this->visitor();
            $ad = $this->seenAt($shared, time() - 9000);
            Identities::link('account', Identities::hash('account', $anna), $shared);
            Identities::link('email', Identities::hash('email', $annas), $shared);
            $wpdb->update($links, array('seen_gmt' => gmdate('Y-m-d H:i:s', time() - $before)), array('visitor' => $shared));
            $this->orderedIn($shared, $bens, 0, time() - 5400);
            $this->browser($this->visitor());
            $this->assertSame($has === 'his' ? (string) $ad : '0', $this->checkout($this->order($bens))['ad_touch_id'], (string) $before);
            $_COOKIE = array();
            $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE visitor = %s', $links, $shared));
        }
        // Two guests are two people, however soon after one another they order.
        $shared = $this->visitor();
        $this->seenAt($shared, time() - 9000);
        $this->orderedIn($shared, $this->email(), 0, time() - 5400);
        $this->orderedIn($shared, $bens, 0, time() - 5399);
        $this->browser($this->visitor());
        $this->assertSame('0', $this->checkout($this->order($bens))['ad_touch_id']);
        $_COOKIE = array();
        // She is known by her address too, also where only that is on the order.
        $shared = $this->visitor();
        $ad = $this->seenAt($shared, time() - 9000);
        Identities::link('account', Identities::hash('account', $anna), $shared);
        Identities::link('email', Identities::hash('email', $annas), $shared);
        $order = $this->order($annas, array('customer' => $this->customer($bens)));
        $this->assertSame((string) $ad, $this->row($order)['ad_touch_id']);
    }

    /** Also when both have used the computer it was clicked on. */
    public function testAnOrderGivenToWhoeverSharesHerComputerLeavesTheAdThatWasHers(): void
    {
        $shared = $this->visitor();
        list($annas, $bens) = array($this->email(), $this->email());
        list($anna, $ben) = array($this->customer($annas), $this->customer($bens));
        $first = $this->seenAt($shared, time() - 9000);
        $this->orderedIn($shared, $annas, $anna, time() - 7200);
        $this->orderedIn($shared, $bens, $ben, time() - 5400);
        $nobodys = $this->seenAt($shared, time() - 3600);
        wp_set_current_user($anna);
        $hers = $this->seenAt($shared, time() - 1800);
        wp_set_current_user(0);
        $order = $this->order($annas, array('customer' => $anna));
        $this->assertSame(array('account', $hers, $hers, $first), $this->credits($order));
        $order->set_customer_id($ben);
        $order->set_billing_email($bens);
        $order->save();
        $this->assertSame(array('account', $nobodys, $nobodys, $nobodys), $this->credits($order));
    }

    /**
     * What told that she was the first of them goes: with her data, with her order, or with what one order says of her.
     *
     * @dataProvider goings
     */
    public function testAClickStaysSomebodyElsesWhenTheFirstBuyerIsForgotten(string $how, bool $isAnnaGuest): void
    {
        $shared = $this->visitor();
        list($annas, $bens) = array(strtolower($this->email()), strtolower($this->email()));
        $anna = $isAnnaGuest ? 0 : $this->customer($annas);
        // The one between is counted for no order, so nothing of it is cut.
        $clicks = array($this->seenAt($shared, time() - 9000), $this->seenAt($shared, time() - 8800), $this->seenAt($shared, time() - 8600));
        $hers = $this->orderedIn($shared, $annas, $anna, time() - 7200);
        $this->assertSame(array('browser', $clicks[2], $clicks[2], $clicks[0]), $this->credits($hers));
        $this->orderedIn($shared, $bens, 0, time() - 5400);
        if ($how === 'erased') {
            Prosper202\OrderAttribution\Privacy\PersonalData::erase($annas);
            $this->assertSame('erased', $this->row($hers)['evidence']);
        } elseif ($how === 'deleted') {
            $hers->delete(true);
            $this->assertNull($this->row($hers));
        } elseif ($how === 'made anonymous') {
            $this->on('doing_it_wrong_trigger_error', '__return_false');
            WC_Privacy_Erasers::remove_order_personal_data(wc_get_order($hers->get_id()));
            $this->assertSame('erased', $this->row($hers)['evidence']);
        }
        $this->browser($this->visitor());
        $order = $this->order($bens);
        $this->checkout($order);
        $this->assertSame(array('none', 0, 0, 0), $this->credits($order));
        // His request tells him nothing of it, and nothing of it is lost to the browser.
        $this->assertNotNull(Touches::get($clicks[1]));
        $told = wp_json_encode(Prosper202\OrderAttribution\Privacy\PersonalData::export($bens));
        $this->assertStringNotContainsString(Touches::get($clicks[1])['campaign'], $told);
        foreach ($how === '' ? array($clicks[0], $clicks[2]) : array() as $counted) {
            $this->assertStringContainsString(Touches::get($counted)['click_id'], $told, 'his own order there counts it');
        }
        $this->browser($shared);
        $order = $this->order($this->email());
        $this->assertSame((string) $clicks[$how === 'erased' ? 1 : 2], $this->checkout($order)['ad_touch_id']);
        $_COOKIE = array();

        // When nobody else is left there, it goes with him.
        Prosper202\OrderAttribution\Privacy\PersonalData::erase($order->get_billing_email());
        Prosper202\OrderAttribution\Privacy\PersonalData::erase($annas);
        Prosper202\OrderAttribution\Privacy\PersonalData::erase($bens);
        $this->assertSame('0', $GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare('SELECT COUNT(*) FROM %i WHERE visitor = %s', Schema::table('touches'), $shared)));
    }

    public function goings(): array
    {
        $all = array();
        foreach (array('', 'erased', 'deleted', 'made anonymous') as $how) {
            $all[($how ?: 'nothing') . ', a guest'] = array($how, true);
            $all[($how ?: 'nothing') . ', an account'] = array($how, false);
        }
        return $all;
    }

    /**
     * She clicked signed in, and he orders on the same computer: his order counts for her ad, and he is told nothing of it.
     *
     * @dataProvider whoClicked
     */
    public function testWhatSomebodyElseClickedSignedInIsNotInABuyersExport(string $who, bool $isTold): void
    {
        global $wpdb;
        $shared = $this->visitor();
        list($annas, $bens) = array(strtolower($this->email()), strtolower($this->email()));
        $anna = $this->customer($annas);
        wp_set_current_user($who === 'nobody signed in' ? 0 : $anna);
        $ad = $this->seenAt($shared, time() - 7200, 2, array('term' => 'green tea'));
        wp_set_current_user(0);
        $hers = $who === 'nobody signed in' ? null : $this->orderedIn($shared, $annas, $anna, time() - 5400);
        $his = $this->orderedIn($shared, $bens, 0, time() - 3600);
        $this->assertSame(array('browser', $ad, $ad, $ad), $this->credits($his));
        if ($who === 'an account that is gone') {
            $hers->delete(true);
            $wpdb->delete($wpdb->users, array('ID' => $anna));
            clean_user_cache($anna);
        } elseif ($who === 'somebody, and it is forgotten who') {
            $wpdb->update(Schema::table('touches'), array('account_hash' => 'somebody'), array('touch_id' => $ad));
        } elseif ($who === 'whoever ordered next') {
            $wpdb->update(Schema::table('touches'), array('account_hash' => '~' . substr(Identities::hash('account', $anna), 1)), array('touch_id' => $ad));
        }
        $this->row($his);
        $told = Prosper202\OrderAttribution\Privacy\PersonalData::export($bens)['data'];
        $this->assertSame($isTold ? array('prosper202-order-' . $his->get_id(), 'prosper202-click-' . $ad) : array('prosper202-order-' . $his->get_id()), array_column($told, 'item_id'));
        $order = wp_list_pluck($told[0]['data'], 'value', 'name');
        $this->assertSame(array($isTold, $isTold), array(isset($order['Campaign']), isset($order['Ad platform'])));
        $this->assertStringContainsString($isTold ? 'The browser that clicked the ad placed this order.' : 'nothing is told of it here', $order['How it was matched']);
        $this->assertSame($isTold, strpos(wp_json_encode($told), 'green tea') !== false);
        if ($who === 'she') {
            $this->assertStringContainsString('green tea', wp_json_encode(Prosper202\OrderAttribution\Privacy\PersonalData::export($annas)));
        }
    }

    public function whoClicked(): array
    {
        $all = array();
        foreach (array('she' => false, 'nobody signed in' => true, 'an account that is gone' => true, 'somebody, and it is forgotten who' => true, 'whoever ordered next' => true) as $who => $isTold) {
            $all[$who] = array($who, $isTold);
        }
        return $all;
    }

    /**
     * Of a click cut from an erased person only the day is left. What an order says of it stays true when it is decided
     * again: it came before the ad or the last click of that day.
     *
     * @dataProvider whatACutClickIs
     */
    public function testAClickOfWhichOnlyTheDayIsLeftDoesNotPassALaterOne(string $is): void
    {
        global $wpdb;
        $own = $this->visitor();
        $email = strtolower($this->email());
        $user = $this->customer($email);
        $day = strtotime('yesterday 00:00 UTC');
        // The numbers of clicks follow when they were told, not when they were made.
        $last = $is === 'its first, and told late' ? $this->seenAt($own, $day + 15 * 3600) : 0;
        $cut = $this->seenAt($own, $day + 9 * 3600);
        $later = $last ?: $this->seenAt($own, $day + 15 * 3600, $is === 'its ad' ? 0 : 2);
        $order = $this->orderedIn($own, $email, $user, $day + 20 * 3600);
        Recorder::recredit($order->get_id());
        $want = $is === 'its ad' ? array('browser', $cut, $later, $cut) : array('browser', $later, $later, $cut);
        $this->assertSame($want, $this->credits($order));
        $wpdb->update(Schema::table('touches'), array('visitor' => $this->visitor(), 'click_id' => '', 'landing_path' => '', 'touched_gmt' => gmdate('Y-m-d 12:00:00', $day), 'stored_gmt' => gmdate('Y-m-d 12:00:00', $day)), array('touch_id' => $cut));
        $this->assertTrue(Touches::isCut(Touches::get($cut)));
        // She orders on her phone, so all of hers are decided again.
        $this->orderedIn($this->visitor(), $email, $user, time() - 60);
        Recorder::recredit($order->get_id());
        $this->assertSame($want, $this->credits($order));
        if ($is === 'its ad') {
            // Nobody knows which was the later one, and it keeps the one it has.
            $phone = $this->visitor();
            $this->seenAt($phone, $day + 14 * 3600);
            Identities::link('account', Identities::hash('account', $user), $phone);
            Recorder::recredit($order->get_id());
            $this->assertSame(array_slice($want, 0, 3), array_slice($this->credits($order), 0, 3));
        }
        // An ad of the day before is earlier than all of them.
        $before = $this->seenAt($own, $day - 3600);
        Recorder::recredit($order->get_id());
        $this->assertSame(array_merge(array_slice($want, 0, 3), array($before)), $this->credits($order));
    }

    public function whatACutClickIs(): array
    {
        return array('its first' => array('its first'), 'its first, and told late' => array('its first, and told late'), 'its ad' => array('its ad'));
    }

    /** A payment that failed is an order too, and WooCommerce deletes those after a while. */
    public function testOneOfHerOrdersLessTakesNothingFromHer(): void
    {
        $shared = $this->visitor();
        list($annas, $bens) = array($this->email(), $this->email());
        $ad = $this->seenAt($shared, time() - 9000);
        $failed = $this->orderedIn($shared, $annas, 0, time() - 8000);
        $this->orderedIn($shared, $annas, 0, time() - 7200);
        $this->orderedIn($shared, $bens, 0, time() - 5400);
        $failed->delete(true);
        $this->row($failed);
        foreach (array(array($annas, (string) $ad), array($bens, '0')) as list($email, $has)) {
            $this->browser($this->visitor());
            $this->assertSame($has, $this->checkout($this->order($email))['ad_touch_id']);
        }
        // Nor when she alone used the browser.
        $own = $this->visitor();
        $ad = $this->seenAt($own, time() - 9000);
        $only = $this->orderedIn($own, $annas = $this->email(), 0, time() - 8000);
        $only->delete(true);
        $this->row($only);
        $this->browser($this->visitor());
        $this->assertSame((string) $ad, $this->checkout($this->order($annas))['ad_touch_id']);
    }

    /**
     * She signed in there once, and later clicked and ordered without: her account is no stranger to her address.
     *
     * @dataProvider goings
     */
    public function testAnOrderLessLeavesAClickHersWhereHerAccountIsKnown(string $how, bool $isGuest): void
    {
        $own = $this->visitor();
        $anna = $this->customer($annas = $this->email());
        Identities::link('account', Identities::hash('account', $anna), $own);
        Identities::link('email', Identities::hash('email', $annas), $own);
        $GLOBALS['wpdb']->update(Schema::table('identities'), array('seen_gmt' => gmdate('Y-m-d H:i:s', time() - 20000)), array('visitor' => $own));
        // An order is counted for the first and the last. What lies between is left when they go with it.
        $clicks = array($this->seenAt($own, time() - 9000), $this->seenAt($own, time() - 8800), $this->seenAt($own, time() - 8600));
        $order = $this->orderedIn($own, $annas, 0, time() - 7200);
        $left = array('' => $clicks[2], 'deleted' => $clicks[2], 'made anonymous' => $clicks[1], 'erased' => 0)[$how];
        if ($how === 'deleted') {
            $order->delete(true);
        } elseif ($how === 'made anonymous') {
            $this->on('doing_it_wrong_trigger_error', '__return_false');
            WC_Privacy_Erasers::remove_order_personal_data(wc_get_order($order->get_id()));
        } elseif ($how === 'erased') {
            Prosper202\OrderAttribution\Privacy\PersonalData::erase($annas);
        }
        $this->row($order);
        // Whoever signs in there next was not the first.
        $ben = $this->customer($bens = $this->email());
        Identities::link('account', Identities::hash('account', $ben), $own);
        Identities::link('email', Identities::hash('email', $bens), $own);
        $ads = array();
        foreach (array(array($annas, $isGuest ? 0 : $anna), array($bens, $isGuest ? 0 : $ben)) as list($email, $user)) {
            $this->browser($this->visitor());
            $ads[] = (int) $this->checkout($this->order($email, array('customer' => $user)))['ad_touch_id'];
            $_COOKIE = array();
        }
        // No address is left on the browser once the only order that had it names nobody.
        $this->assertSame(array($isGuest && $how === 'made anonymous' ? 0 : $left, 0), $ads);
    }

    private function signedIn(string $browser, int $user, string $email, int $at): void
    {
        foreach (array('account' => $user, 'email' => $email) as $kind => $value) {
            Identities::link($kind, Identities::hash($kind, $value), $browser);
            $GLOBALS['wpdb']->update(Schema::table('identities'), array('seen_gmt' => gmdate('Y-m-d H:i:s', $at)), array('visitor' => $browser, 'hash' => Identities::hash($kind, $value)));
        }
    }

    /** When she was last signed in there is no later than her order for long: with the next time it is after his. */
    public function testAnOrderLessLeavesAClickHersThoughSheSignsInAgain(): void
    {
        $shared = $this->visitor();
        list($annas, $bens) = array($this->email(), $this->email());
        $anna = $this->customer($annas);
        $ad = $this->seenAt($shared, time() - 9000);
        $order = $this->orderedIn($shared, $annas, 0, time() - 8000);
        $this->signedIn($shared, $anna, $annas, time() - 7000);
        $order->delete(true);
        $this->row($order);
        $this->orderedIn($shared, $bens, 0, time() - 6000);
        $this->signedIn($shared, $anna, $annas, time() - 5000);
        foreach (array($bens => '0', $annas => (string) $ad) as $email => $has) {
            $this->browser($this->visitor());
            $this->assertSame($has, $this->checkout($this->order($email))['ad_touch_id']);
            $_COOKIE = array();
        }
    }

    /** He signed in after his click and again after she did, and until she is there again it looks like hers. */
    public function testAnOrderLessSaysNothingOfWhatWasClickedAfterIt(): void
    {
        $shared = $this->visitor();
        list($annas, $bens) = array($this->email(), $this->email());
        list($anna, $ben) = array($this->customer($annas), $this->customer($bens));
        $order = $this->orderedIn($shared, $annas, 0, time() - 9000);
        $ad = $this->seenAt($shared, time() - 8000);
        $this->signedIn($shared, $anna, $annas, time() - 7000);
        $this->signedIn($shared, $ben, $bens, time() - 6000);
        $order->delete(true);
        $this->row($order);
        $this->signedIn($shared, $anna, $annas, time() - 5000);
        $this->browser($this->visitor());
        $this->assertSame((string) $ad, $this->checkout($this->order($bens))['ad_touch_id']);
    }

    /** One account after the other, and each leaves what its sign-in told of the clicks before it. */
    public function testWhatTheSignInOfADeletedAccountToldIsKept(): void
    {
        require_once ABSPATH . 'wp-admin/includes/user.php';
        $shared = $this->visitor();
        $at = time() - 9000;
        $people = array();
        for ($i = 0; $i < 3; $i++) {
            $email = strtolower($this->email());
            $people[] = array('email' => $email, 'user' => $this->customer($email), 'ad' => $this->seenAt($shared, $at + $i * 1000));
            $this->signedIn($shared, $people[$i]['user'], $email, $at + $i * 1000 + 500);
        }
        $check = function (string $when) use ($people) {
            foreach ($people as $one) {
                $this->browser($this->visitor());
                $this->assertSame((string) $one['ad'], $this->checkout($this->order($one['email']))['ad_touch_id'], $when);
                $_COOKIE = array();
                $told = wp_json_encode(Prosper202\OrderAttribution\Privacy\PersonalData::export($one['email']));
                foreach ($people as $other) {
                    $this->assertSame($one === $other, strpos($told, Touches::get($other['ad'])['click_id']) !== false, $when);
                }
            }
        };
        $check('all are there');
        foreach (array(0, 1, 2) as $i) {
            wp_delete_user($people[$i]['user']);
            $check($i . ' is deleted');
        }
        Prosper202\OrderAttribution\Privacy\PersonalData::erase($people[0]['email']);
        $this->assertSame('', Touches::get($people[0]['ad'])['click_id']);
        $this->assertSame((string) $people[1]['ad'], OrderRows::get($this->orderedIn($this->visitor(), $people[1]['email'], 0, time() - 60)->get_id())['ad_touch_id']);
    }

    /** More than are read at once: who came first after the later clicks is not known. */
    public function testAComputerOfVeryManyCustomersLendsNothingUnknown(): void
    {
        global $wpdb;
        $desk = $this->visitor();
        $ad = $this->seenAt($desk, time() - 600);
        $this->seenAt($desk, time() - 9000);
        Identities::link('email', Identities::hash('email', $email = $this->email()), $desk);
        $wpdb->update(Schema::table('identities'), array('seen_gmt' => gmdate('Y-m-d H:i:s', time() - 9999)), array('visitor' => $desk));
        $last = (int) $wpdb->get_var('SELECT MAX(order_id) FROM ' . Schema::table('orders')) + 100000;
        $rows = array();
        $most = Prosper202\OrderAttribution\Orders\SharedBrowser::MOST;
        for ($i = 0; $i < $most; $i++) {
            $rows[] = '(' . ($last + $i) . ', ' . ($last + $i) . ", '$desk', '" . gmdate('Y-m-d H:i:s', time() - 8000 + $i) . "', '" . gmdate('Y-m-d H:i:s', time() - 8000 + $i) . "', '" . md5("$desk $i") . "', '1970-01-01')";
        }
        $this->assertSame($most, $wpdb->query('INSERT INTO ' . Schema::table('orders') . ' (order_id, root_order_id, visitor, created_gmt, placed_gmt, email_hash, synced_gmt) VALUES ' . implode(', ', $rows)));
        try {
            $this->browser($this->visitor());
            $order = $this->order($email);
            $this->checkout($order);
            $this->assertSame(array('none', 0, 0, 0), $this->credits($order));
            // Nor what is read after those that were too many to read: she signed in there, but another ordered before that.
            $wpdb->insert(Schema::table('orders'), array('order_id' => $last + $most, 'root_order_id' => $last + $most, 'visitor' => $desk, 'created_gmt' => gmdate('Y-m-d H:i:s', time() - 500), 'placed_gmt' => gmdate('Y-m-d H:i:s', time() - 500), 'email_hash' => md5($desk), 'synced_gmt' => '1970-01-01'));
            Identities::link('account', Identities::hash('account', $user = $this->customer($email)), $desk);
            $this->browser($this->visitor());
            $hers = $this->order($email, array('customer' => $user));
            $this->checkout($hers);
            $this->assertSame(array('none', 0, 0, 0), $this->credits($hers));
            $wpdb->query('DELETE FROM ' . Schema::table('orders') . " WHERE order_id IN ($last, $last + $most)");
            Recorder::recredit($order->get_id());
            $this->assertSame(array('email', $ad, $ad, $ad), $this->credits($order));
        } finally {
            $wpdb->query('DELETE FROM ' . Schema::table('orders') . " WHERE order_id >= $last");
        }
    }

    public function testWhoeverOrdersTwiceKeepsTheAdThatCameBeforeTheFirstTime(): void
    {
        foreach (array(array(false, false), array(true, true), array(false, true), array(true, false)) as $case) {
            $email = $this->email();
            $user = $this->customer($email);
            $desk = $this->visitor();
            $ad = $this->seenAt($desk, time() - 9000);
            $this->orderedIn($desk, $email, $case[0] ? $user : 0, time() - 7200);
            $this->orderedIn($desk, $this->email(), 0, time() - 5400);
            $this->browser($this->visitor());
            $order = $this->order($email, array('customer' => $case[1] ? $user : 0));
            $this->checkout($order);
            $_COOKIE = array();
            $this->assertSame((string) $ad, $this->row($order)['ad_touch_id'], json_encode($case));
        }
    }

    /** Nor does it cost its buyer time at the checkout, or what her own tablet lends. */
    public function testATillIsNotReadToItsEnd(): void
    {
        global $wpdb;
        list($desk, $tablet, $email) = array($this->visitor(), $this->visitor(), $this->email());
        $this->seenAt($desk, time() - 9000);
        $ad = $this->seenAt($tablet, time() - 9500);
        foreach (array($desk, $tablet) as $browser) {
            Identities::link('email', Identities::hash('email', $email), $browser);
        }
        $last = (int) $wpdb->get_var('SELECT MAX(order_id) FROM ' . Schema::table('orders')) + 100000;
        $most = Prosper202\OrderAttribution\Orders\SharedBrowser::MOST;
        $rows = array();
        // All but a few are from before the click.
        for ($i = 0; $i < 5 * $most; $i++) {
            $at = gmdate('Y-m-d H:i:s', time() - ($i < 5 * $most - 9 ? 90000 : 8000));
            $rows[] = '(' . ($last + $i) . ', ' . ($last + $i) . ", '$desk', '$at', '$at', '" . md5("$desk $i") . "', '1970-01-01')";
        }
        try {
            foreach (array_chunk($rows, 2000) as $some) {
                $wpdb->query('INSERT INTO ' . Schema::table('orders') . ' (order_id, root_order_id, visitor, created_gmt, placed_gmt, email_hash, synced_gmt) VALUES ' . implode(', ', $some));
            }
            $wpdb->query('ANALYZE TABLE ' . Schema::table('orders'));
            $this->browser($this->visitor());
            $order = $this->order($email);
            $read = static function () use ($wpdb): int {
                return (int) array_sum(array_map('intval', array_column($wpdb->get_results("SHOW SESSION STATUS WHERE Variable_name IN ('Handler_read_next', 'Handler_read_prev', 'Handler_read_rnd', 'Handler_read_rnd_next')", ARRAY_A), 'Value')));
            };
            $before = $read();
            $this->assertSame((string) $ad, $this->checkout($order)['ad_touch_id']);
            $this->assertLessThan(3 * $most, $read() - $before);
        } finally {
            $wpdb->query('DELETE FROM ' . Schema::table('orders') . " WHERE order_id >= $last");
        }
    }

    public function testABusySharedBrowserDoesNotPushTheBuyersOwnAdAside(): void
    {
        global $wpdb;
        $shared = $this->visitor();
        list($annas, $bens) = array($this->email(), $this->email());
        list($anna, $ben) = array($this->customer($annas), $this->customer($bens));
        Identities::link('account', Identities::hash('account', $anna), $shared);
        Identities::link('email', Identities::hash('email', $annas), $shared);
        wp_set_current_user($anna);
        $hers = $this->seenAt($shared, time() - 7200);
        wp_set_current_user(0);
        $rows = array();
        for ($i = 0; $i < Recorder::MOST_TOUCHES; $i++) {
            $at = gmdate('Y-m-d H:i:s', time() - 3600 + $i);
            $rows[] = $wpdb->prepare("(%s, %s, %s, %s, 1, 'google', '', %s)", md5($shared . $i), $shared, $at, $at, Identities::hash('account', $ben));
        }
        $this->assertSame(Recorder::MOST_TOUCHES, $wpdb->query($wpdb->prepare('INSERT INTO %i (touch_key, visitor, touched_gmt, stored_gmt, is_ad, platform, click_id, account_hash) VALUES ', Schema::table('touches')) . implode(', ', $rows)));

        $this->browser($this->visitor());
        $this->assertSame((string) $hers, $this->checkout($this->order($annas, array('customer' => $anna)))['ad_touch_id']);
        $this->assertSame((string) $hers, $this->checkout($this->order($annas))['ad_touch_id'], 'as a guest');
    }

    public function testWhoReadsAnOldOrderIsNotOnItsClick(): void
    {
        wp_set_current_user(1);
        $row = $this->row($this->order($this->email(), $this->wooEntry('gclid=Old_9', time() - 60)));
        $this->assertSame(array('woocommerce', ''), array($row['evidence'], Touches::get((int) $row['ad_touch_id'])['account_hash']));
    }

    public function testAFailureOfOursNeverReachesTheCheckout(): void
    {
        $fail = static function () {
            throw new Error('planted');
        };
        add_filter('prosper202_oa_renewal_of', $fail);
        $this->browser($this->visitor());
        $order = $this->order($this->email());
        do_action('woocommerce_checkout_order_processed', $order->get_id(), array(), $order);
        $order->set_status('processing');
        $order->save();
        MoneySync::flush();
        remove_filter('prosper202_oa_renewal_of', $fail);
        $this->assertNull(OrderRows::get($order->get_id()));
        $this->assertSame('processing', wc_get_order($order->get_id())->get_status());
    }

    public function testACustomerChangedOnTheOrderIsMatchedAgain(): void
    {
        $email = $this->email();
        $visitor = $this->visitor();
        $ad = $this->touch($visitor, time() - 3600);
        Identities::link('email', Identities::hash('email', $email), $visitor);
        $order = $this->order($this->email());
        $this->assertSame('0', $this->row($order)['ad_touch_id']);
        $order->set_billing_email($email);
        $order->save();
        $this->assertSame(array('email', (string) $ad), array($this->row($order)['evidence'], $this->row($order)['ad_touch_id']));
    }
}
