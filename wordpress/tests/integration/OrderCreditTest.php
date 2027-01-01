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
        $first = $this->row($order);
        $events = count($this->events);
        do_action('woocommerce_checkout_order_processed', $order->get_id(), array(), $order);
        do_action('woocommerce_store_api_checkout_order_processed', wc_get_order($order->get_id()));
        $this->assertSame($first, $this->row($order));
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
        $order = $this->order($this->email(), array('customer' => 1));
        do_action('woocommerce_checkout_order_processed', $order->get_id(), array(), $order);
        $this->assertSame((string) $ad, $this->row($order)['ad_touch_id']);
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
        $_COOKIE = array('woocommerce_cart_hash' => 'x');
        $email = $this->email();
        $order = $this->order($email);
        do_action('woocommerce_checkout_order_processed', $order->get_id(), array(), $order);
        $this->assertSame('no_consent', $this->row($order)['evidence']);

        $visitor = $this->visitor();
        $ad = $this->touch($visitor, time() - 60);
        $this->browser($visitor);
        $order = $this->order($email);
        do_action('woocommerce_checkout_order_processed', $order->get_id(), array(), $order);
        $this->assertSame((string) $ad, $this->row($order)['ad_touch_id']);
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
        $ad = $this->touch($phone, time() - 3600);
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

        // A browser linked later brings an older click, which does not take the order, and then a later one, which does.
        $visitor = $this->visitor();
        $hash = Identities::hash('email', $order->get_billing_email());
        Identities::link('email', $hash, $visitor);
        $this->touch($visitor, $at - 86400);
        Recorder::recredit($order->get_id());
        $this->assertSame(array('woocommerce', $row['ad_touch_id']), array($this->row($order)['evidence'], $this->row($order)['ad_touch_id']));
        $later = $this->touch($visitor, $at + 86400);
        Recorder::recredit($order->get_id());
        $this->assertSame(array('email', (string) $later), array($this->row($order)['evidence'], $this->row($order)['ad_touch_id']));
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
