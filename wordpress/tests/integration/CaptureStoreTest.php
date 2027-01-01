<?php

use PHPUnit\Framework\TestCase;
use Prosper202\OrderAttribution\Background;
use Prosper202\OrderAttribution\Capture\Consent;
use Prosper202\OrderAttribution\Capture\Customers;
use Prosper202\OrderAttribution\Capture\Endpoint;
use Prosper202\OrderAttribution\Capture\ServerCapture;
use Prosper202\OrderAttribution\Capture\Visitor;
use Prosper202\OrderAttribution\Identities;
use Prosper202\OrderAttribution\OrderRows;
use Prosper202\OrderAttribution\Orders\Recorder;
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
        // As on a store some browser has looked at.
        update_option(Consent::SEEN, array('none' => time()));
        add_filter('prosper202_oa_page_cache', '__return_false');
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
        foreach (array('prosper202_oa_consent', 'prosper202_oa_page_cache') as $filter) {
            remove_all_filters($filter);
        }
        foreach (array('prosper202_oa_identity_linked', 'prosper202_oa_touches_deleted') as $hook) {
            remove_action($hook, array($this, 'note'), 1);
        }
        $this->set($this->settings);
        update_option(Consent::SEEN, array('none' => time()));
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

    /** Makes this request one for that address. */
    private static function open(string $address): void
    {
        $_SERVER['REQUEST_URI'] = $address;
        $_SERVER['QUERY_STRING'] = explode('?', $address, 2)[1] ?? '';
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
            $told = array();
            $listen = static function () use (&$told) { $told[] = array(func_get_args(), Visitor::current()); };
            add_action('prosper202_oa_browser_forgotten', $listen, 10, 5);
            Visitor::forget();
            Visitor::forget();
            remove_action('prosper202_oa_browser_forgotten', $listen, 10);
            self::assertSame(array(array(array($visitor), '')), $told, 'told once, when it is done');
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
        for ($i = 0; $i < 30; $i++) {
            // Whatever time it claims.
            self::assertSame(array(200, 'stored'), Endpoint::record(self::report('gclid=C' . $i, $i * 18000)));
        }
        self::assertSame(array(429, 'retry'), Endpoint::record(self::report('gclid=C31', 86400)));
        self::assertCount(30, self::touches());
    }

    public function testACeilingPerNetworkAddress(): void
    {
        $most = static function () { return 3; };
        add_filter('prosper202_oa_new_visitors_max', $most, 20);
        $try = static function (string $address, string $forwarded = '') {
            $_COOKIE = array();
            $_SERVER['REMOTE_ADDR'] = $address;
            $_SERVER['HTTP_X_FORWARDED_FOR'] = $forwarded;
            return Endpoint::record(self::report('gclid=N' . bin2hex(random_bytes(5))))[0];
        };
        try {
            $last = random_int(1, 250);
            self::assertSame(array(200, 200, 200, 429), array_map($try, array_fill(0, 4, '8.8.4.' . $last)));
            self::assertSame(200, $try('8.8.5.' . $last));
            $net = '2a00:' . dechex(random_int(1, 65535)) . ':1:2:';
            self::assertSame(array(200, 200, 200, 429), array_map($try, array($net . ':1', $net . 'a::2', $net . 'b:c:d:e', $net . 'ffff::')), 'one network, however many addresses it has');

            // Behind the host's own proxy: the address it saw, whatever that one claims for others.
            self::assertSame(array(200, 200, 200, 429, 200), array_map($try, array_fill(0, 5, '10.0.0.1'), array('8.8.6.' . $last, '8.8.6.' . $last, '8.8.6.' . $last, '8.8.6.' . $last, '8.8.7.' . $last)));
            // Behind Cloudflare: each of its visitors, and far more of them together than one address may send.
            $edge = '172.70.1.' . $last;
            self::assertSame(array(200, 200, 200, 429), array_map($try, array_fill(0, 4, $edge), array_fill(0, 4, '9.9.1.1')));
            $sent = array();
            for ($i = 0; $i < 80; $i++) {
                $sent[] = $try($edge, '9.9.2.' . $i);
            }
            self::assertSame(array_merge(array_fill(0, 72, 200), array_fill(0, 8, 429)), $sent, 'but invented addresses do not make it endless');
            global $wpdb;
            $kept = $wpdb->get_results("SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE '%prosper202\\_oa\\_new\\_%'");
            self::assertNotEmpty($kept);
            // Nothing but a hash, which only the store's secret and this hour can make again, and a number.
            foreach ($kept as $row) {
                self::assertMatchesRegularExpression('/^_transient_(timeout_)?prosper202_oa_new_[0-9a-f]{32} \d+$/D', $row->option_name . ' ' . $row->option_value);
                if (strpos($row->option_name, '_transient_timeout_') === 0) {
                    self::assertLessThanOrEqual(intdiv(time(), 3600) * 3600 + 3601, (int) $row->option_value);
                }
            }
            $wpdb->query("UPDATE {$wpdb->options} SET option_value = '1' WHERE option_name LIKE '\\_transient\\_timeout\\_prosper202\\_oa\\_new\\_%'");
            do_action(Background::HOOK);
            self::assertSame('0', $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '%prosper202\\_oa\\_new\\_%'"), 'the hourly run clears them away');
        } finally {
            remove_filter('prosper202_oa_new_visitors_max', $most, 20);
        }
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
            self::assertSame(array($state === 'allowed', $state === 'allowed'), array(Consent::allowed(), Consent::mayRecord()));
            $_COOKIE += array(Visitor::COOKIE => str_repeat('a', 32), Visitor::KNOWN => 'set');
            self::assertSame(array($state === 'allowed', $state === 'allowed'), array(Consent::allowed(), Consent::mayRecord()), 'having been recorded is no answer to a banner that asks');
            $_COOKIE[Visitor::KNOWN] = 'yes';
            self::assertSame(array($state !== 'refused', $state !== 'refused'), array(Consent::allowed(), Consent::mayRecord()), 'an earlier yes is');
        }
    }

    public function testAYesInTheShortCookieCounts(): void
    {
        $this->set(array('consent' => 'always_ask'));
        self::hold(self::report('gclid=Short_1', 0, '&prosper202_consent=implied'));
        self::assertFalse(Visitor::saidYes());
        ServerCapture::capture();
        self::assertSame('', Visitor::current());
        self::assertNotNull(Visitor::held(), 'left to the script');
        self::hold(self::report('gclid=Short_1', 0, '&prosper202_consent=yes'));
        self::assertTrue(Visitor::saidYes());
        ServerCapture::capture();
        self::assertSame('Short_1', self::touches()[0]['click_id']);
        self::assertSame('yes', $_COOKIE[Visitor::KNOWN]);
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
        Endpoint::record('prosper202_banner=none');
        self::assertSame('unknown', Consent::state(), 'a browser that found none does not outweigh one that did');
        update_option(Consent::SEEN, array('banner' => 'OneTrust', 'at' => time() - 31 * 86400, 'none' => time()));
        self::assertSame(array('', 'allowed'), array(Consent::banner(), Consent::state()));
    }

    /** Anybody can post that there is a banner. That must not stop the script, nor cost an order its ad. */
    public function testAForgedBannerReportHoldsBackOnlyPhp(): void
    {
        self::assertSame(array(200, 'noted'), Endpoint::record('prosper202_banner=OneTrust'));
        self::assertSame(array(false, false), array(Consent::mayRecord(), Consent::allowed()));
        self::assertSame(array(200, 'stored'), Endpoint::record(self::report('gclid=Forged_1')), 'this browser looked and found nobody asking');
        self::assertSame('set', $_COOKIE[Visitor::KNOWN]);
        self::assertSame(array(false, true), array(Consent::mayRecord(), Consent::allowed()));
        $_COOKIE = array('cookieyes-consent' => 'action:,advertisement:no');
        self::assertSame(array(200, 'no consent'), Endpoint::record(self::report('gclid=Forged_2')), 'not where PHP itself reads that somebody asks');
        $_COOKIE = array();
        $this->set(array('consent' => 'always_ask'));
        self::assertSame(array(200, 'no consent'), Endpoint::record(self::report('gclid=Forged_3')));
    }

    /** A browser recorded before the store had its banner comes back by a new ad, with that banner not answered yet. */
    public function testAnEarlierRecordingCountsForTheOrderButNotForANewClick(): void
    {
        self::open('/shop/?gclid=Before_1');
        ServerCapture::capture();
        $visitor = Visitor::current();
        self::assertSame('set', $_COOKIE[Visitor::KNOWN]);
        Endpoint::record('prosper202_banner=Google%20consent%20mode');
        self::open('/shop/?gclid=After_1');
        ServerCapture::capture();
        self::assertSame(array('Before_1'), array_column(self::touches(), 'click_id'));

        $order = wc_create_order();
        $order->set_billing_email('cap' . bin2hex(random_bytes(5)) . '@example.test');
        $order->save();
        try {
            Recorder::place($order, true);
            $row = OrderRows::get($order->get_id());
            self::assertSame(array($visitor, 'browser'), array($row['visitor'], $row['evidence']));
            self::assertSame('Before_1', Touches::get((int) $row['ad_touch_id'])['click_id']);
        } finally {
            $order->delete(true);
        }
    }

    public function testPhpWaitsUntilABrowserHasLooked(): void
    {
        delete_option(Consent::SEEN);
        self::assertTrue(Consent::isLookDue());
        self::open('/shop/?gclid=Early_1');
        ServerCapture::capture();
        self::assertSame(array('unknown', ''), array(Consent::state(), Visitor::current()));
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';
        self::assertSame(array(200, 'ignored'), Endpoint::record('prosper202_banner=none'), 'banners hide from programs');
        $_SERVER['HTTP_USER_AGENT'] = self::AGENT;
        wp_set_current_user($this->user('shop_manager')->ID);
        self::assertSame(array(200, 'ignored'), Endpoint::record('prosper202_banner=none'), 'and often from staff');
        self::assertSame('unknown', Consent::state());
        self::assertSame(array(200, 'noted'), Endpoint::record('prosper202_banner=OneTrust'), 'but what staff do see is there');
        self::assertSame('OneTrust', Consent::banner());
        wp_set_current_user(0);

        delete_option(Consent::SEEN);
        self::assertSame(array(200, 'noted'), Endpoint::record('prosper202_banner=none'));
        self::assertFalse(Consent::isLookDue());
        ServerCapture::capture();
        self::assertSame('Early_1', self::touches()[0]['click_id']);
    }

    public function testWhatBrowsersFoundGrowsOld(): void
    {
        $day = 86400;
        foreach (array(
            // what is kept, the state, whether to look again
            array(array('none' => time() - 6 * $day), 'allowed', false), array(array('none' => time() - 8 * $day), 'allowed', true),
            array(array('none' => time() - 31 * $day), 'unknown', true),
            array(array('banner' => 'OneTrust', 'at' => time() - 6 * $day), 'unknown', false), array(array('banner' => 'OneTrust', 'at' => time() - 8 * $day), 'unknown', true),
            array(array('banner' => 'OneTrust', 'at' => time() - 8 * $day, 'none' => time()), 'unknown', false),
            array(array(), 'unknown', true), array('broken', 'unknown', true), array(array('banner' => array('x'), 'at' => time(), 'none' => time()), 'allowed', false),
        ) as list($kept, $state, $isDue)) {
            update_option(Consent::SEEN, $kept);
            self::assertSame(array($state, $isDue), array(Consent::state(), Consent::isLookDue()), json_encode($kept));
        }
        $this->set(array('consent' => 'not_needed'));
        update_option(Consent::SEEN, array());
        self::assertFalse(Consent::isLookDue());
    }

    public function testSightingsAreWrittenOnceADay(): void
    {
        update_option(Consent::SEEN, array('banner' => 'OneTrust', 'at' => time() - 2 * 86400));
        Endpoint::record('prosper202_banner=OneTrust');
        $now = get_option(Consent::SEEN);
        self::assertEqualsWithDelta(time(), $now['at'], 3, 'seen again, so dated again');
        foreach (array('Cookiebot', 'Termly', 'OneTrust') as $name) {
            Endpoint::record('prosper202_banner=' . $name);
        }
        self::assertSame($now, get_option(Consent::SEEN), 'a stream of reports is not a stream of writes');
    }

    public function testCapturingFromThePage(): void
    {
        self::open('/product/tea/?color=red');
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

    /** An email in a checkout that is never placed is anybody's to type. */
    public function testATypedEmailLinksNobody(): void
    {
        $mail = 'typed' . bin2hex(random_bytes(5)) . '@example.test';
        Endpoint::record(self::report('gclid=Typed_1', 0, '&prosper202_consent=yes'));
        do_action('woocommerce_checkout_update_order_review', 'a=1&billing_email=' . rawurlencode($mail));
        $shopper = new WC_Customer();
        $shopper->set_billing_email($mail);
        do_action('woocommerce_store_api_cart_update_customer_from_request', $shopper, new WP_REST_Request());
        self::assertSame(array(), Identities::visitors(Identities::EMAIL, Identities::hash(Identities::EMAIL, $mail)));
        self::assertSame(array(), $this->fired);
    }

    /** Once an order is due to go to the cart, a redirect must carry the click, and every other one must be left alone. */
    public function testARedirectThatLosesTheClick(): void
    {
        $home = home_url();
        $host = (string) getenv('P202_STORE_HOST');
        $go = static function (string $asked, $target) {
            self::open($asked);
            return ServerCapture::carry($target);
        };
        self::assertSame($home . '/cart/', $go('/?add-to-cart=5&gclid=Go_1', $home . '/cart/'), 'stored, so it need not travel');
        self::assertSame(array('Go_1', 'page'), array(self::touches()[0]['click_id'], self::touches()[0]['seen_by']));
        self::assertSame($home . '/cart/?again', $go('/?add-to-cart=5&gclid=Go_1', $home . '/cart/?again'));
        self::assertCount(1, self::touches());

        $_COOKIE = array();
        Endpoint::record('prosper202_banner=OneTrust');
        foreach (array($home . '/cart/', '/cart/', '/cart/?x=1') as $target) {
            $asked = '/?add-to-cart=5&utm_source=google&gclid=Go_' . md5($target);
            $went = $go($asked, $target);
            self::assertStringStartsWith($target . '#prosper202-', $went);
            $packet = Visitor::open(base64_decode(strtr(explode('#prosper202-', $went)[1], '-_', '+/')));
            self::assertSame(array('gclid' => 'Go_' . md5($target), 'utm_source' => 'google'), $packet['params']);
            self::assertSame(array('/', ''), array($packet['path'], $packet['referrer']));
            self::assertSame($went, wp_sanitize_redirect($went), 'WordPress sends it as it is');
        }
        foreach (array(
            array('/?gclid=Go_2', $home . '/cart/#top'), array('/?gclid=Go_2', 'https://pay.example/?return=1'), array('/?gclid=Go_2', $home . '/shop/?gclid=Go_2'),
            array('/?gclid=Go_2', $home . '/wp-admin/'), array('/?gclid=Go_2', $home . '/wp-login.php?redirect_to=x'), array('/?color=red', $home . '/cart/'),
            array('/?utm_source=google&utm_medium=cpc', $home . '/shop/?utm_medium=cpc'), array('/?gclid=Go_2&wc-api=x', $home . '/cart/'),
        ) as list($asked, $target)) {
            parse_str(explode('?', $asked)[1], $_GET);
            self::assertSame($target, $go($asked, $target), $asked . ' to ' . json_encode($target));
        }
        $_GET = array();
        $_SERVER['REQUEST_METHOD'] = 'POST';
        self::assertSame($home . '/cart/', $go('/?gclid=Go_2', $home . '/cart/'));
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_COOKIE['cookieyes-consent'] = 'action:yes,advertisement:no';
        self::assertSame($home . '/cart/', $go('/?gclid=Go_2', $home . '/cart/'), 'refused is refused');
        self::assertSame('', Visitor::current());

        // www.shop.example to shop.example: a cookie set on the way would not arrive.
        $_COOKIE = array();
        update_option(Consent::SEEN, array('none' => time()));
        $_SERVER['HTTP_HOST'] = 'www.' . $host;
        self::assertStringStartsWith($home . '/shop/#prosper202-', $go('/shop/?gclid=Go_3', $home . '/shop/'));
        ServerCapture::capture();
        self::assertSame('', Visitor::current());
    }

    /** An old tab loaded again looks to PHP like a new arrival by the same link. */
    public function testATaggedLinkOfAKnownBrowserIsLeftToTheScript(): void
    {
        self::open('/shop/?utm_source=google&utm_medium=cpc&utm_campaign=old');
        ServerCapture::capture();
        self::assertCount(1, self::touches());
        self::open('/shop/?gclid=Newer_1');
        ServerCapture::capture();
        self::open('/shop/?utm_source=google&utm_medium=cpc&utm_campaign=old2');
        ServerCapture::capture();
        self::assertSame(array('Newer_1', ''), array_column(self::touches(), 'click_id'));
        self::assertStringStartsWith('/cart/#prosper202-', ServerCapture::carry('/cart/'));
    }

    public function testWithAPageCacheTheScriptRecords(): void
    {
        add_filter('prosper202_oa_page_cache', '__return_true', 20);
        self::open('/shop/?gclid=Cached_1');
        ServerCapture::capture();
        self::assertSame('', Visitor::current());
        self::assertSame('/cart/', ServerCapture::carry('/cart/'));
        self::assertSame('Cached_1', self::touches()[0]['click_id'], 'a redirect is no page to cache');
        self::hold(self::report('gclid=Cached_2'));
        self::open('/shop/');
        ServerCapture::capture();
        self::assertCount(2, self::touches(), 'a click the script holds is taken');
        $_COOKIE['cookieyes-consent'] = 'action:yes,advertisement:no';
        ServerCapture::capture();
        self::assertSame('', Visitor::current(), 'and a no is followed');
    }

    public function testATableThatIsGoneIsMissed(): void
    {
        self::assertTrue(Schema::isWhole());
        $gone = static function ($sql) {
            return strpos($sql, 'SHOW TABLES LIKE') === 0 ? str_replace('prosper202', 'nowhere', $sql) : $sql;
        };
        add_filter('query', $gone);
        self::assertFalse(Schema::isWhole());
        remove_filter('query', $gone);
    }

    public function testActivatingLeavesNothingForAPageToAskFor(): void
    {
        global $wpdb;
        delete_option(Consent::SEEN);
        Prosper202\OrderAttribution\Plugin::activate();
        wp_cache_flush();
        wp_load_alloptions();
        $before = $wpdb->num_queries;
        Consent::state();
        Consent::isLookDue();
        self::assertSame($before, $wpdb->num_queries);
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
