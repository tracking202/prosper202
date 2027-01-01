<?php

use PHPUnit\Framework\TestCase;
use Prosper202\OrderAttribution\Capture\Consent;
use Prosper202\OrderAttribution\Capture\Customers;
use Prosper202\OrderAttribution\Capture\Endpoint;
use Prosper202\OrderAttribution\Capture\ServerCapture;
use Prosper202\OrderAttribution\Capture\Visitor;
use Prosper202\OrderAttribution\Identities;
use Prosper202\OrderAttribution\Schema;
use Prosper202\OrderAttribution\Settings;
use Prosper202\OrderAttribution\Touches;

final class CaptureStoreTest extends TestCase
{
    const AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/140.0 Safari/537.36';

    /** @var array */
    private $settings;
    /** @var array */
    private $server;
    /** @var array<int, array> */
    private $fired = array();
    /** @var int[] */
    private $users = array();

    protected function setUp(): void
    {
        $this->settings = Settings::all();
        $this->server = $_SERVER;
        $_COOKIE = array();
        $_SERVER['HTTP_USER_AGENT'] = self::AGENT;
        $this->set(Settings::DEFAULTS);
        delete_option(Consent::SEEN);
        wp_set_current_user(0);
        foreach (array('prosper202_oa_identity_linked', 'prosper202_oa_touches_deleted') as $hook) {
            add_action($hook, array($this, 'note'), 1, 3);
        }
    }

    protected function tearDown(): void
    {
        require_once ABSPATH . 'wp-admin/includes/user.php';
        wp_set_current_user(0);
        foreach ($this->users as $id) {
            wp_delete_user($id);
        }
        remove_all_filters('prosper202_oa_consent');
        foreach (array('prosper202_oa_identity_linked', 'prosper202_oa_touches_deleted') as $hook) {
            remove_action($hook, array($this, 'note'), 1);
        }
        $this->set($this->settings);
        delete_option(Consent::SEEN);
        $_SERVER = $this->server;
        $_COOKIE = array();
    }

    public function note(...$arguments): void
    {
        $this->fired[] = array_merge(array(current_action()), $arguments);
    }

    private function set(array $settings): void
    {
        self::assertSame(array(), Settings::save($settings));
    }

    private static function touches(): array
    {
        return Touches::between(array(Visitor::current()), 0, time() + 10);
    }

    private static function report(string $query, int $age = 0, string $more = ''): string
    {
        return 'prosper202_at=' . (time() - $age) . '&prosper202_now=' . time() . '&prosper202_path=%2Fshop%2F&prosper202_ref=www.google.com' . $more . '&' . $query;
    }

    private static function hold(string $packet): void
    {
        $_COOKIE[Visitor::CLICK] = rtrim(strtr(base64_encode($packet), '+/', '-_'), '=');
    }

    private function user(string $role): WP_User
    {
        $name = 'cap' . bin2hex(random_bytes(6));
        remove_action('user_register', array(Customers::class, 'registered'), 20);
        $id = wp_insert_user(array('user_login' => $name, 'user_email' => $name . '@example.test', 'user_pass' => 'x' . $name, 'role' => $role));
        add_action('user_register', array(Customers::class, 'registered'), 20);
        self::assertIsInt($id);
        $this->users[] = $id;
        return get_userdata($id);
    }

    public function testAVisitorIsMadeOnceAndKept(): void
    {
        self::assertSame('', Visitor::current());
        $visitor = Visitor::ensure();
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $visitor);
        self::assertSame($visitor, Visitor::ensure());
        self::assertSame($visitor, Visitor::current());
    }

    public function testTwoTabsWithOneNumberAreOneVisitor(): void
    {
        $tab = bin2hex(random_bytes(16));
        $first = Visitor::ensure(false, $tab);
        $_COOKIE = array();
        self::assertSame($first, Visitor::ensure(false, $tab));
        self::assertStringNotContainsString($tab, $first, 'the number a script can see is not the visitor\'s');
        $_COOKIE = array();
        self::assertNotSame($first, Visitor::ensure(false, bin2hex(random_bytes(16))));
    }

    public function testBrokenCookiesAreNoCookies(): void
    {
        foreach (array('x', str_repeat('A', 32), str_repeat('a', 31), str_repeat('a', 32) . "\n", array(str_repeat('a', 32)), "' OR 1=1") as $value) {
            $_COOKIE[Visitor::COOKIE] = $value;
            self::assertSame('', Visitor::current());
        }
        foreach (array('!!', array('a'), str_repeat('A', 5000), 'AAAA', rtrim(base64_encode('prosper202_at=5&gclid=x'), '=')) as $value) {
            $_COOKIE[Visitor::CLICK] = $value;
            self::assertNull(Visitor::pending());
        }
    }

    public function testAHeldClickKeepsItsOwnTime(): void
    {
        self::hold(self::report('gclid=Held_1&utm_campaign=Sp%C3%A9cial', 7200));
        $first = Visitor::pending();
        self::assertSame('Held_1', $first['touch']['click_id']);
        self::assertSame('Spécial', $first['touch']['campaign']);
        self::assertSame('cookie', $first['touch']['seen_by']);
        self::assertSame($first, Visitor::pending(), 'the same answer twice in one request');
        Touches::store(Visitor::ensure(), $first['touch'], $first['at']);
        $rows = self::touches();
        self::assertCount(1, $rows);
        self::assertEqualsWithDelta(time() - 7200, strtotime($rows[0]['touched_gmt'] . ' UTC'), 3);
    }

    public function testForgettingKeepsOnlyWhatOrdersAreCreditedWith(): void
    {
        global $wpdb;
        $visitor = Visitor::ensure();
        foreach (array('ad', 'last', 'first', 'none') as $name) {
            $ids[$name] = Touches::store($visitor, array('click_id' => 'F' . $name . $visitor, 'click_id_type' => 'gclid', 'is_ad' => 2), time());
        }
        Identities::link(Identities::EMAIL, Identities::hash(Identities::EMAIL, 'a@example.test'), $visitor);
        $order = 900000000 + random_int(1, 90000000);
        self::assertSame(1, $wpdb->insert(Schema::table('orders'), array(
            'order_id' => $order, 'root_order_id' => $order, 'created_gmt' => gmdate('Y-m-d H:i:s'), 'synced_gmt' => gmdate('Y-m-d H:i:s'),
            'ad_touch_id' => $ids['ad'], 'last_touch_id' => $ids['last'], 'first_touch_id' => $ids['first'],
        )));
        try {
            Visitor::forget();
            self::assertSame('', Visitor::current());
            self::assertNull(Touches::get($ids['none']));
            foreach (array('ad', 'last', 'first') as $name) {
                self::assertNotNull(Touches::get($ids[$name]), $name);
            }
            self::assertSame(array(array('prosper202_oa_touches_deleted', array($ids['none']))), $this->fired);
            self::assertSame(array(), array_intersect(array($visitor), Identities::visitors(Identities::EMAIL, Identities::hash(Identities::EMAIL, 'a@example.test'))));
        } finally {
            $wpdb->delete(Schema::table('orders'), array('order_id' => $order));
        }
    }

    public function testAReportIsStoredOnce(): void
    {
        self::assertSame(array(200, 'stored'), Endpoint::record(self::report('gclid=Rep_1&utm_source=google', 90)));
        self::assertSame(array(200, 'stored'), Endpoint::record(self::report('gclid=Rep_1&utm_source=google', 90)));
        $rows = self::touches();
        self::assertCount(1, $rows);
        self::assertSame(array('script', '2', 'www.google.com', '/shop/'), array($rows[0]['seen_by'], $rows[0]['is_ad'], $rows[0]['referrer_host'], $rows[0]['landing_path']));
        self::assertEqualsWithDelta(time() - 90, strtotime($rows[0]['touched_gmt'] . ' UTC'), 3);
    }

    public function testReportsThatAreRefused(): void
    {
        self::assertSame(array(413, 'too long'), Endpoint::record(str_repeat('a', Endpoint::BODY_MAX + 1)));
        foreach (array('', 'gclid=x', '{"gclid":"x"}', "\xff\xfe", 'prosper202_at=' . time() . '&page=1', self::report('gclid=x', 9 * 86400)) as $body) {
            self::assertSame(422, Endpoint::record($body)[0], $body);
        }
        self::assertSame(array(200, 'ignored'), Endpoint::record(self::report('keyword=mug')));
        $_SERVER['HTTP_USER_AGENT'] = 'AdsBot-Google (+http://www.google.com/adsbot.html)';
        self::assertSame(array(200, 'ignored'), Endpoint::record(self::report('gclid=bot')));
        self::assertSame('', Visitor::current(), 'nothing refused leaves a cookie');
    }

    public function testAReportOnAnOwnTaggedLinkIsNoArrival(): void
    {
        $own = 'prosper202_at=' . time() . '&prosper202_ref=' . rawurlencode((string) getenv('P202_STORE_HOST'));
        self::assertSame(array(200, 'ignored'), Endpoint::record($own . '&utm_source=home&utm_medium=banner'));
        self::assertSame(array(200, 'stored'), Endpoint::record($own . '&gclid=Own_1'));
    }

    public function testACeilingPerVisitor(): void
    {
        $visitor = Visitor::ensure();
        for ($i = 0; $i < 30; $i++) {
            Touches::store($visitor, array('click_id' => 'C' . $i, 'click_id_type' => 'gclid', 'is_ad' => 2), time());
        }
        self::assertSame(array(429, 'retry'), Endpoint::record(self::report('gclid=C31')));
        self::assertCount(30, self::touches());
    }

    public function testStaffAreNotCustomers(): void
    {
        wp_set_current_user($this->user('shop_manager')->ID);
        self::assertSame(array(200, 'ignored'), Endpoint::record(self::report('gclid=Staff')));
        wp_set_current_user($this->user('customer')->ID);
        self::assertSame(array(200, 'stored'), Endpoint::record(self::report('gclid=Customer')));
    }

    public function testAStoreCanCountItsStaffAsBuyers(): void
    {
        $owner = $this->user('administrator');
        wp_set_current_user($owner->ID);
        add_filter('prosper202_oa_is_staff', '__return_false');
        try {
            self::assertSame(array(200, 'stored'), Endpoint::record(self::report('gclid=Owner')));
            self::assertContains(Visitor::current(), Identities::visitors(Identities::ACCOUNT, Identities::hash(Identities::ACCOUNT, $owner->ID)));
        } finally {
            remove_filter('prosper202_oa_is_staff', '__return_false');
        }
        self::assertSame(array(200, 'ignored'), Endpoint::record(self::report('gclid=Owner_2')));
    }

    public function testAFailedWriteIsNotAnsweredAsDone(): void
    {
        global $wpdb;
        $wpdb->suppress_errors(true);
        $break = static function ($sql) {
            return strpos($sql, 'INSERT IGNORE') === 0 ? 'NOT SQL' : $sql;
        };
        add_filter('query', $break);
        try {
            Endpoint::record(self::report('gclid=Fail'));
            self::fail('no exception');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('storing an ad click failed', $e->getMessage());
        } finally {
            remove_filter('query', $break);
            $wpdb->suppress_errors(false);
        }
    }

    public function testConsentStates(): void
    {
        $yes = array('cookieyes-consent' => 'action:yes,advertisement:yes');
        $no = array('cookieyes-consent' => 'action:yes,advertisement:no');
        $waiting = array('cookieyes-consent' => 'action:,advertisement:no');
        $implied = array('cookieyes-consent' => 'action:,advertisement:yes');
        foreach (array(
            array('auto', array(), 'allowed', false), array('auto', $yes, 'allowed', true), array('auto', $no, 'refused', false),
            array('auto', $waiting, 'unknown', false), array('auto', $implied, 'allowed', false),
            array('always_ask', array(), 'unknown', false), array('always_ask', $yes, 'allowed', true), array('always_ask', $no, 'refused', false),
            array('always_ask', $waiting, 'unknown', false), array('always_ask', $implied, 'unknown', false),
            array('not_needed', $no, 'allowed', false), array('not_needed', array(), 'allowed', false),
        ) as list($mode, $cookies, $state, $answered)) {
            $this->set(array('consent' => $mode));
            $_COOKIE = $cookies;
            self::assertSame(array($state, $answered), array(Consent::state(), Consent::answered()), $mode . ' ' . json_encode($cookies));
            self::assertSame($state === 'allowed', Consent::allowed());
            $_COOKIE[Visitor::COOKIE] = str_repeat('a', 32);
            self::assertSame($state !== 'refused', Consent::allowed(), 'the visitor cookie is itself the sign of an earlier yes');
        }
    }

    public function testQuotedCookiesAreReadAsSent(): void
    {
        // WordPress adds slashes to every cookie.
        $_COOKIE = wp_slash(array('CookieConsent' => "{stamp:'-1',necessary:true,marketing:true,method:'implied',ver:1}", 'hu-consent' => '{}'));
        $this->set(array('consent' => 'always_ask'));
        self::assertSame('unknown', Consent::state());
        $_COOKIE = wp_slash(array('CookieConsent' => "{stamp:'x',necessary:true,marketing:true,method:'explicit',ver:1}"));
        self::assertSame('allowed', Consent::state());
    }

    public function testTheOwnersOwnRuleDecides(): void
    {
        add_filter('prosper202_oa_consent', '__return_false');
        self::assertSame('refused', Consent::state());
        remove_all_filters('prosper202_oa_consent');
        add_filter('prosper202_oa_consent', '__return_true');
        $_COOKIE = array('cookieyes-consent' => 'action:yes,advertisement:no');
        self::assertSame('allowed', Consent::state());
    }

    public function testGlobalPrivacyControl(): void
    {
        $_SERVER['HTTP_SEC_GPC'] = '1';
        self::assertSame('allowed', Consent::state());
        self::assertSame(array(200, 'stored'), Endpoint::record(self::report('gclid=Gpc_1')));
        self::assertSame('1', self::touches()[0]['gpc']);
        $this->set(array('respect_gpc' => true));
        self::assertSame('refused', Consent::state());
        self::assertSame(array(200, 'no consent'), Endpoint::record(self::report('gclid=Gpc_2', 0, '&prosper202_consent=yes')));
        unset($_SERVER['HTTP_SEC_GPC']);
        self::assertSame(array(200, 'no consent'), Endpoint::record(self::report('gclid=Gpc_3', 0, '&prosper202_gpc=1')));
        self::assertCount(1, self::touches());
    }

    public function testReportsAndConsent(): void
    {
        $_COOKIE = array('cookieyes-consent' => 'action:,advertisement:no');
        self::assertSame(array(200, 'no consent'), Endpoint::record(self::report('gclid=Con_1')));
        self::assertSame(array(200, 'stored'), Endpoint::record(self::report('gclid=Con_2', 0, '&prosper202_consent=implied')));
        $_COOKIE = array('cookieyes-consent' => 'action:yes,advertisement:no');
        self::assertSame(array(200, 'no consent'), Endpoint::record(self::report('gclid=Con_3', 0, '&prosper202_consent=implied')));
        $_COOKIE = array();
        $this->set(array('consent' => 'always_ask'));
        self::assertSame(array(200, 'no consent'), Endpoint::record(self::report('gclid=Con_4', 0, '&prosper202_consent=implied')));
        self::assertFalse(Consent::answered());
        self::assertSame(array(200, 'stored'), Endpoint::record(self::report('gclid=Con_5', 0, '&prosper202_consent=yes')));
        self::assertTrue(Consent::answered(), 'the script read a yes PHP cannot see');
        self::assertTrue(Consent::allowed());
    }

    public function testABannerOnlyTheBrowserSees(): void
    {
        self::assertSame('allowed', Consent::state());
        self::assertSame(array(200, 'noted'), Endpoint::record('prosper202_banner=Not%20a%20banner'));
        self::assertSame('', Consent::banner());
        self::assertSame(array(200, 'noted'), Endpoint::record('prosper202_banner=OneTrust'));
        self::assertSame('OneTrust', Consent::banner());
        self::assertSame('unknown', Consent::state(), 'PHP no longer records before that banner is answered');
        update_option(Consent::SEEN, array('banner' => 'OneTrust', 'at' => time() - 31 * 86400));
        self::assertSame('allowed', Consent::state());
    }

    public function testCapturingFromThePage(): void
    {
        $_SERVER['REQUEST_URI'] = '/product/tea/?color=red';
        $_SERVER['QUERY_STRING'] = 'color=red';
        ServerCapture::capture();
        self::assertSame('', Visitor::current());
        // As LiteSpeed Cache and Breeze leave it: the click id is gone everywhere but in Apache's own copy.
        $_SERVER['REDIRECT_QUERY_STRING'] = 'color=red&gclid=Strip_1&utm_source=google';
        ServerCapture::capture();
        $rows = self::touches();
        self::assertSame(array('Strip_1', 'page', '/product/tea/'), array($rows[0]['click_id'], $rows[0]['seen_by'], $rows[0]['landing_path']));
        self::assertTrue(defined('DONOTCACHEPAGE'));
    }

    public function testARefusalForgetsOnTheNextPage(): void
    {
        Endpoint::record(self::report('gclid=Gone_1'));
        $id = (int) self::touches()[0]['touch_id'];
        $_COOKIE['cookieyes-consent'] = 'action:yes,advertisement:no';
        ServerCapture::capture();
        self::assertSame('', Visitor::current());
        self::assertNull(Touches::get($id));
    }

    public function testLinkingABrowserToItsCustomer(): void
    {
        $customer = $this->user('customer');
        $account = Identities::hash(Identities::ACCOUNT, $customer->ID);
        $email = Identities::hash(Identities::EMAIL, $customer->user_email);

        do_action('wp_login', $customer->user_login, $customer);
        self::assertSame(array(), Identities::visitors(Identities::ACCOUNT, $account), 'a browser without a cookie is never given one by signing in');

        Endpoint::record(self::report('gclid=Link_1'));
        do_action('wp_login', $customer->user_login, $customer);
        do_action('wp_login', $customer->user_login, $customer);
        self::assertSame(array(Visitor::current()), Identities::visitors(Identities::ACCOUNT, $account));
        self::assertSame(array(
            array('prosper202_oa_identity_linked', 'account', $account, Visitor::current()),
            array('prosper202_oa_identity_linked', 'email', $email, Visitor::current()),
        ), $this->fired, 'told once each, when new');
    }

    public function testTypedEmails(): void
    {
        $mail = 'typed' . bin2hex(random_bytes(5)) . '@example.test';
        $hash = Identities::hash(Identities::EMAIL, $mail);
        do_action('woocommerce_checkout_update_order_review', 'billing_email=' . rawurlencode($mail));
        self::assertSame(array(), Identities::visitors(Identities::EMAIL, $hash));
        $visitor = Visitor::ensure();
        foreach (array('', 'billing_email[]=x', 'billing_email=ada%40', null) as $form) {
            do_action('woocommerce_checkout_update_order_review', $form);
        }
        do_action('woocommerce_checkout_update_order_review', 'a=1&billing_email=' . rawurlencode(strtoupper($mail)));
        self::assertSame(array($visitor), Identities::visitors(Identities::EMAIL, $hash));
        self::assertSame(array(), $this->fired, 'a browser that came from no ad explains no order');

        $_COOKIE[Visitor::COOKIE] = bin2hex(random_bytes(16));
        $shopper = new WC_Customer();
        $shopper->set_billing_email($mail);
        do_action('woocommerce_store_api_cart_update_customer_from_request', $shopper, new WP_REST_Request());
        self::assertContains(Visitor::current(), Identities::visitors(Identities::EMAIL, $hash));

        $_COOKIE[Visitor::COOKIE] = bin2hex(random_bytes(16));
        add_filter('prosper202_oa_consent', '__return_false');
        do_action('woocommerce_checkout_update_order_review', 'billing_email=' . rawurlencode($mail));
        self::assertNotContains(Visitor::current(), Identities::visitors(Identities::EMAIL, $hash));
    }

    public function testStaffMakingAnAccountAreNotThatCustomer(): void
    {
        Endpoint::record(self::report('gclid=Made_1'));
        $customer = $this->user('customer');
        wp_set_current_user($this->user('administrator')->ID);
        do_action('user_register', $customer->ID);
        self::assertSame(array(), $this->fired);
        wp_set_current_user(0);
        do_action('user_register', $customer->ID);
        self::assertCount(2, $this->fired);
    }
}
