<?php

use PHPUnit\Framework\TestCase;
use Prosper202\OrderAttribution\Identities;
use Prosper202\OrderAttribution\OrderRows;
use Prosper202\OrderAttribution\Orders\MoneySync;
use Prosper202\OrderAttribution\Orders\Recorder;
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
            $this->assertSame(array('none', '0', ''), array($row['evidence'], $row['ad_touch_id'], $row['visitor']));
            $this->assertSame(array(), $this->links($email));

            // The customer then pays for it at home.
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
        $this->assertSame(array('none', '0', ''), array($this->checkout($order)['evidence'], $this->row($order)['ad_touch_id'], $this->row($order)['visitor']));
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

    public function testAnAnonymisedOrderNamesNobody(): void
    {
        $visitor = $this->visitor();
        $email = $this->email();
        $ad = $this->touch($visitor, time() - 60);
        $this->browser($visitor);
        $order = $this->order($email);
        do_action('woocommerce_checkout_order_processed', $order->get_id(), array(), $order);
        $this->assertNotSame('', $this->row($order)['email_hash']);
        $_COOKIE = array();
        // WooCommerce 8.2's own eraser hands wpdb::prepare() an order object, which WP_DEBUG reports.
        $this->on('doing_it_wrong_trigger_error', '__return_false');
        WC_Privacy_Erasers::remove_order_personal_data($order);
        $row = $this->row($order);
        $this->assertSame(array('', '', ''), array($row['email_hash'], $row['account_hash'], $row['visitor']));
        $this->assertSame((string) $ad, $row['ad_touch_id']);
        // Some tools only change the address.
        $this->assertSame('', $this->row($this->order('deleted@site.invalid'))['email_hash']);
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
