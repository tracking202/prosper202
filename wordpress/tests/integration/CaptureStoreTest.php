<?php

use PHPUnit\Framework\TestCase;
use Prosper202\OrderAttribution\Admin\Health;
use Prosper202\OrderAttribution\Background;
use Prosper202\OrderAttribution\Capture\Consent;
use Prosper202\OrderAttribution\Capture\Customers;
use Prosper202\OrderAttribution\Capture\Endpoint;
use Prosper202\OrderAttribution\Capture\RealCookieBanner;
use Prosper202\OrderAttribution\Capture\Script;
use Prosper202\OrderAttribution\Capture\ServerCapture;
use Prosper202\OrderAttribution\Capture\TagManager;
use Prosper202\OrderAttribution\Capture\Visit;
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

    public static function setUpBeforeClass(): void
    {
        // The WP Consent API, whose type a test sets as a banner plugin does. Without one it asks nobody.
        if (!function_exists('wp_has_consent')) {
            // Its names are one shop's own where the shops of a network are folders.
            eval('final class WP_Consent_API { public static $config; public $prefix = "wp_consent"; public function consent_cookie_prefix() { return $this->prefix; } }');
            WP_Consent_API::$config = new WP_Consent_API();
            eval('function wp_has_consent($category) { return empty($GLOBALS["cap_old_no"]) && apply_filters("wp_get_consent_type", false) === "optout"; } function wp_get_consent_type() { return apply_filters("wp_get_consent_type", false); }');
        }
    }

    protected function setUp(): void
    {
        $this->settings = Settings::all();
        $this->server = $_SERVER;
        $_COOKIE = array();
        self::type('');
        $_SERVER['HTTP_USER_AGENT'] = self::AGENT;
        $this->set(Settings::DEFAULTS);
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
        // Only what these tests added: others may be listening beside them.
        foreach (array('prosper202_oa_consent', 'prosper202_oa_page_cache') as $filter) {
            foreach (array('__return_false', '__return_true') as $said) {
                remove_filter($filter, $said);
                remove_filter($filter, $said, 20);
            }
        }
        self::type('');
        foreach (array('prosper202_oa_identity_linked', 'prosper202_oa_touches_deleted') as $hook) {
            remove_action($hook, array($this, 'note'), 1);
        }
        $this->set($this->settings);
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
        $_COOKIE[Visitor::CLICK] = $packet;
    }

    /** @var callable|null */
    private static $type;

    /** What a banner plugin tells the WP Consent API: 'optin', 'optout', or nothing. */
    private static function type(string $type): void
    {
        if (self::$type) {
            remove_filter('wp_get_consent_type', self::$type, 99);
            self::$type = null;
        }
        if ($type !== '') {
            self::$type = static function () use ($type) { return $type; };
            add_filter('wp_get_consent_type', self::$type, 99);
        }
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
        foreach (array('!!', array('a'), str_repeat('A', 5000), 'AAAA', 'prosper202_at=5&gclid=x', 'prosper202_sealed=AAAA&gclid=x', 'prosper202_sealed=' . str_repeat('A', 200),
            str_repeat('a&', 1500)) as $value) {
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
        global $wpdb;
        $clear = static function () use ($wpdb) {
            $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '%prosper202\\_oa\\_new\\_%'");
            wp_cache_flush();
        };
        $clear();
        try {
            $last = random_int(1, 250);
            self::assertSame(array(200, 200, 200, 429), array_map($try, array_fill(0, 4, '8.8.4.' . $last)));
            self::assertSame(200, $try('8.8.5.' . $last));
            $net = '2a00:' . dechex(random_int(1, 65535)) . ':1:2:';
            self::assertSame(array(200, 200, 200, 429), array_map($try, array($net . ':1', $net . 'a::2', $net . 'b:c:d:e', $net . 'ffff::')), 'one network, however many addresses it has');

            // Behind the host's own proxy: the address it saw, whatever that one claims for others.
            self::assertSame(array(200, 200, 200, 429, 200), array_map($try, array_fill(0, 5, '10.0.0.1'), array('8.8.6.' . $last, '8.8.6.' . $last, '8.8.6.' . $last, '8.8.6.' . $last, '8.8.7.' . $last)));
            // As a server writes them that listens on IPv6 for both kinds.
            self::assertSame(array(200, 200, 200, 429), array_map($try, array('::ffff:8.8.8.' . $last, '8.8.8.' . $last, '::ffff:10.0.0.3', '::FFFF:8.8.8.' . $last), array('', '', '8.8.8.' . $last, '')));
            self::assertSame(array(200, 200, 200, 429, 200), array_map($try, array_fill(0, 5, '::ffff:10.0.0.1'), array('8.8.9.' . $last, '8.8.9.' . $last, '8.8.9.' . $last, '8.8.9.' . $last, '8.8.10.' . $last)), 'a proxy of the host\'s own');
            // Behind Cloudflare: each of its visitors, and far more of them together than one address may send.
            $edge = '172.70.1.' . $last;
            self::assertSame(array(200, 200, 200, 429), array_map($try, array_fill(0, 4, $edge), array_fill(0, 4, '9.9.1.1')));
            $sent = array();
            for ($i = 0; $i < 80; $i++) {
                $sent[] = $try($edge, '9.9.2.' . $i);
            }
            self::assertSame(array_merge(array_fill(0, 72, 200), array_fill(0, 8, 429)), $sent, 'but invented addresses do not make it endless');
            // No public address at all, so nobody can be told from anybody: one large count for all.
            $clear();
            $sent = array();
            for ($i = 0; $i < 78; $i++) {
                $sent[] = $try($i % 2 ? '10.0.0.1' : '192.168.3.' . $i, $i % 3 ? '' : '172.16.0.' . $i);
            }
            self::assertSame(array_merge(array_fill(0, 75, 200), array_fill(0, 3, 429)), $sent);
            // Such a host passes on whatever header a visitor sends. Made-up addresses share a limit of their own there,
            // and use up nothing of what the shoppers have, who send none.
            $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '%prosper202\\_oa\\_new\\_%' AND option_value NOT LIKE '10' AND option_name NOT LIKE '%timeout%'");
            wp_cache_flush();
            array_map($try, array_fill(0, 10, '10.0.0.1')); // An object cache has lost the sign of such a host as well.
            $sent = array();
            for ($i = 0; $i < 78; $i++) {
                $sent[] = $try('10.0.0.1', ($i % 2 ? '9.9.3.' . $i . ', ' : '') . '9.9.4.' . $i);
            }
            self::assertSame(array_merge(array_fill(0, 75, 200), array_fill(0, 3, 429)), $sent, 'one address is never used twice');
            self::assertSame(200, $try('10.0.0.1'), 'a shopper');
            self::assertSame(429, $try('9.9.5.1'), 'nor where the server has put the header into the address');
            // Where the proxy adds the address it saw, nobody comes without one. That store may have many shoppers, and
            // one who floods it is held by his own address. A few who do come without one are its own machines.
            $clear();
            self::assertSame(array_fill(0, 9, 200), array_map($try, array_fill(0, 9, '192.168.0.9')));
            $flood = array();
            for ($i = 0; $i < 90; $i++) {
                $flood[] = $try('10.0.0.1', '9.9.5.' . $i . ', 9.9.6.6');
            }
            self::assertSame(array_merge(array_fill(0, 75, 200), array_fill(0, 15, 429)), $flood);
            $shoppers = array();
            for ($i = 0; $i < 80; $i++) {
                $shoppers[] = $try('10.0.0.1', '9.9.7.' . $i);
            }
            self::assertSame(array_fill(0, 80, 200), $shoppers, 'nobody is shut out');
            if (wp_using_ext_object_cache()) {
                return; // The counts are in the cache then, which drops them by itself.
            }
            $kept = $wpdb->get_results("SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE '%prosper202\\_oa\\_new\\_%'");
            self::assertNotEmpty($kept);
            // Nothing but a hash, which only the store's secret and this hour can make again, and a number.
            $long = 0;
            foreach ($kept as $row) {
                self::assertMatchesRegularExpression('/^_transient_(timeout_)?prosper202_oa_new_[0-9a-f]{32} \d+$/D', $row->option_name . ' ' . $row->option_value);
                $long += strpos($row->option_name, '_transient_timeout_') === 0 && (int) $row->option_value > intdiv(time(), 3600) * 3600 + 3601 ? 1 : 0;
            }
            self::assertSame(1, $long, 'only how many came without an address, which is nobody\'s, is kept past the hour');
            $wpdb->query("UPDATE {$wpdb->options} SET option_value = '1' WHERE option_name LIKE '\\_transient\\_timeout\\_prosper202\\_oa\\_new\\_%'");
            do_action(Background::HOOK);
            self::assertSame('0', $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '%prosper202\\_oa\\_new\\_%'"), 'the hourly run clears them away');
        } finally {
            remove_filter('prosper202_oa_new_visitors_max', $most, 20);
        }
    }

    /** Everybody can make up a visitor's number. One we never saw is counted as a new visitor. */
    public function testAnInventedVisitorIsANewOne(): void
    {
        $most = static function () { return 3; };
        add_filter('prosper202_oa_new_visitors_max', $most, 20);
        $_SERVER['REMOTE_ADDR'] = '8.8.' . random_int(1, 250) . '.' . random_int(1, 250);
        $try = static function (string $visitor) {
            $_COOKIE = array(Visitor::COOKIE => $visitor, Visitor::KNOWN => 'set');
            return Endpoint::record(self::report('gclid=I' . bin2hex(random_bytes(5))))[0];
        };
        try {
            $real = bin2hex(random_bytes(16));
            self::assertSame(200, $try($real));
            self::assertSame(array(200, 200, 429, 429), array_map($try, array_map('md5', array('a' . $real, 'b' . $real, 'c' . $real, 'd' . $real))));
            self::assertSame(200, $try($real), 'one whose click we have goes on');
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

    public function testPixelYourSiteNeedsNoSessionForOurRequests(): void
    {
        foreach (array('prosper202_visit' => true, 'prosper202_seal' => true, 'prosper202_forget' => true, 'add_to_cart' => 'as it was', 'prosper202_visitx' => 'as it was', '' => 'as it was') as $asked => $skips) {
            $_GET['wc-ajax'] = $asked;
            self::assertSame($skips, apply_filters('pys_skip_session', 'as it was'), $asked);
        }
        $_GET['wc-ajax'] = array('prosper202_visit');
        self::assertFalse(apply_filters('pys_skip_session', false));
        unset($_GET['wc-ajax']);
        self::assertSame(array(false, true), array(apply_filters('pys_skip_session', false), apply_filters('pys_skip_session', true)));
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

    /** What PHP makes of each browser on a store without a banner plugin. With one: CaptureHttpTest. */
    public function testConsentStates(): void
    {
        $no = array('CookieScriptConsent' => '{"action":"reject"}');
        $yes = array('CookieScriptConsent' => '{"action":"accept","categories":"[\\"targeting\\"]"}');
        $api = array('wp_consent_marketing' => 'allow');
        $known = array(Visitor::COOKIE => str_repeat('a', 32));
        foreach (array(
            // setting, what the consent API's banner is, cookies: the state, a yes read, for an order, for a new click, for one the script held
            array('auto', '', array(), 'unknown', false, false, false, true),
            array('auto', '', $known + array('prosper202_known' => 'set'), 'unknown', false, true, false, true),
            array('auto', '', $known + array('prosper202_known' => 'asked'), 'unknown', false, true, false, false),
            array('auto', '', $known + array('prosper202_known' => 'yes'), 'unknown', true, true, true, true),
            array('auto', '', $yes, 'unknown', false, false, false, true),
            array('auto', '', $no, 'refused', false, false, false, false),
            array('auto', '', $no + $known + array('prosper202_known' => 'set'), 'refused', false, false, false, false),
            array('auto', '', $no + $known + array('prosper202_known' => 'yes'), 'unknown', true, true, true, true),
            array('auto', 'optin', array(), 'unknown', false, false, false, false),
            array('auto', 'optin', $known + array('prosper202_known' => 'set'), 'unknown', false, false, false, false),
            array('auto', 'optin', $known + array('prosper202_known' => 'yes'), 'unknown', false, false, false, false),
            array('auto', 'optin', $api, 'allowed', true, true, true, true),
            array('auto', 'optout', array(), 'allowed', false, true, true, true),
            array('always_ask', '', array(), 'unknown', false, false, false, false),
            array('always_ask', '', $known + array('prosper202_known' => 'set'), 'unknown', false, false, false, false),
            array('always_ask', '', $known + array('prosper202_known' => 'yes'), 'unknown', true, true, true, true),
            array('always_ask', 'optin', $known + array('prosper202_known' => 'yes'), 'unknown', false, false, false, false),
            array('always_ask', 'optout', array(), 'unknown', false, false, false, false),
            array('always_ask', 'optout', $api, 'allowed', true, true, true, true),
            array('not_needed', 'optin', $no, 'allowed', false, true, true, true),
        ) as $case) {
            list($mode, $type, $cookies) = $case;
            $this->set(array('consent' => $mode));
            self::type($type);
            $_COOKIE = wp_slash($cookies); // WordPress adds slashes to every cookie.
            self::assertSame(array_slice($case, 3), array(Consent::state(), Consent::answered(), Consent::allowed(), Consent::mayRecord(), Consent::mayTakeOver()), json_encode(array($mode, $type, $cookies)));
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

    public function testTheOwnersOwnRuleDecides(): void
    {
        add_filter('prosper202_oa_consent', '__return_false');
        self::assertSame('refused', Consent::state());
        self::assertSame(array(200, 'no consent'), Endpoint::record(self::report('gclid=Own_no', 0, '&prosper202_consent=yes')), 'also where the script read a yes');
        self::assertSame('', Visitor::current());
        remove_filter('prosper202_oa_consent', '__return_false');
        add_filter('prosper202_oa_consent', '__return_true');
        $_COOKIE = array('CookieScriptConsent' => '{"action":"reject"}');
        self::assertSame('allowed', Consent::state());
    }

    public function testGlobalPrivacyControl(): void
    {
        $_SERVER['HTTP_SEC_GPC'] = '1';
        self::assertSame('unknown', Consent::state());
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
        self::type('optin');
        self::assertSame(array(200, 'asked', array('banner' => '')), Endpoint::record(self::report('gclid=Con_1')), 'not where PHP itself reads that somebody asks');
        self::assertSame(array(200, 'stored'), Endpoint::record(self::report('gclid=Con_2', 0, '&prosper202_consent=implied')));
        $_COOKIE = array('wp_consent_marketing' => 'deny');
        self::assertSame(array(200, 'no consent'), Endpoint::record(self::report('gclid=Con_3', 0, '&prosper202_consent=implied')));
        self::type('');
        $_COOKIE = array();
        $this->set(array('consent' => 'always_ask'));
        self::assertSame(array(200, 'no consent'), Endpoint::record(self::report('gclid=Con_4')));
        self::assertSame(array(200, 'no consent'), Endpoint::record(self::report('gclid=Con_4', 0, '&prosper202_consent=implied')));
        self::assertFalse(Consent::answered());
        self::assertSame(array(200, 'stored'), Endpoint::record(self::report('gclid=Con_5', 0, '&prosper202_consent=yes')));
        self::assertTrue(Consent::answered(), 'the script read a yes PHP cannot see');
        self::assertTrue(Consent::allowed());
    }

    /** Anybody could say that a store has a banner, or has none. */
    public function testNoBrowserSpeaksForAnother(): void
    {
        delete_option('prosper202_oa_banner_seen');
        foreach (array('OneTrust', 'none') as $banner) {
            self::assertSame(array(422, 'not a visit'), Endpoint::record('prosper202_banner=' . $banner));
        }
        self::assertFalse(get_option('prosper202_oa_banner_seen'));
        update_option('prosper202_oa_banner_seen', array('banner' => 'OneTrust', 'at' => time()));
        self::assertSame(array(200, 'stored'), Endpoint::record(self::report('gclid=Forged_1')), 'nor does what an older version noted');
        delete_option('prosper202_oa_banner_seen');
    }

    /** A banner plugin may be on and show nothing. Then no click is ever recorded, which the owner has to read somewhere. */
    public function testTheOwnerIsToldUntilABannerWasAnswered(): void
    {
        global $wpdb;
        $check = static function () { return array(Health::checks()[2]['state'], Health::checks()[2]['title']); };
        $banner = 'A banner that uses the WP Consent API';
        $open = array(Health::LOOK, 'No answer yet: ' . $banner);
        $asked = array(Health::GOOD, $banner . ' is asked first');
        self::type('optin');
        self::open('/shop/');
        foreach (array('nothing' => false, 'of an older version' => array('banner' => 'OneTrust'), 'of another banner' => 'CookieYes') as $why => $noted) {
            update_option('prosper202_oa_banner_seen', $noted);
            ServerCapture::capture();
            self::assertSame($open, $check(), $why);
        }
        self::assertStringContainsString('no ad click is recorded', Health::checks()[2]['text']);
        self::assertSame('asked', Endpoint::record(self::report('gclid=Unasked'))[1]);
        self::assertSame($open, $check(), 'a report that is refused');
        foreach (array(
            'a no' => array('optin', array('wp_consent_marketing' => 'deny'), '', 0),
            'a yes' => array('optin', array('wp_consent_marketing' => 'allow'), '', 0),
            'the owner\'s own try' => array('optin', array('wp_consent_marketing' => 'allow'), '', $this->user('shop_manager')->ID),
            'a region that is not asked' => array('optout', array(), '', 0),
            'the script' => array('optin', array(), 'yes', 0),
        ) as $why => list($type, $cookies, $said, $user)) {
            delete_option('prosper202_oa_banner_seen');
            self::type($type);
            $_COOKIE = $cookies;
            wp_set_current_user($user);
            if ($said !== '') {
                self::assertSame(array(200, 'stored'), Endpoint::record(self::report('gclid=Told', 0, '&prosper202_consent=' . $said)));
            } else {
                ServerCapture::capture();
            }
            self::assertSame($asked, $check(), $why);
        }
        $before = $wpdb->num_queries;
        ServerCapture::capture();
        $queries = $wpdb->num_queries - $before;
        $_COOKIE = array();
        self::type('');
        $before = $wpdb->num_queries;
        ServerCapture::capture();
        self::assertSame($wpdb->num_queries - $before, $queries, 'once noted it costs a page nothing');
        delete_option('prosper202_oa_banner_seen');
    }

    /** Where PHP sees no banner the script tells what it waits for. Anybody can, so it is a note to the owner and nothing else. */
    public function testTheOwnerIsToldWhatThePagesWaitFor(): void
    {
        global $wpdb;
        $title = static function (): string { return Health::checks()[2]['title']; };
        $none = 'No consent banner plugin found';
        $seal = static function (string $banner): void { Consent::noteWaiting($banner); };
        delete_option(Consent::WAITED);
        delete_option(Consent::ANSWERED);
        self::type('');
        foreach (array('<b>Mine</b>', 'yes', 'none') as $unknown) {
            $seal($unknown);
            self::assertSame($none, $title(), $unknown);
        }
        $seal(Consent::GOOGLE);
        self::assertSame('Some ad clicks wait for a yes that never comes', $title());
        self::assertStringContainsString('A Google tag', Health::checks()[2]['text']);
        $before = $wpdb->num_queries;
        $seal('OneTrust');
        self::assertSame($before, $wpdb->num_queries, 'one write a day, whoever asks');
        $waited = static function (string $for, int $ago, int $yes = 0): void { update_option(Consent::WAITED, array('for' => $for, 'at' => time() - $ago, 'yes' => $yes), false); };
        $waited('tarteaucitron', 60);
        self::assertSame('Prosper202 cannot read tarteaucitron', $title());
        $waited('OneTrust', 60);
        self::assertStringContainsString('OneTrust', Health::checks()[2]['text']);
        $waited('OneTrust', 8 * DAY_IN_SECONDS);
        self::assertSame($none, $title(), 'long ago');
        // Nothing that is recorded hangs on it, and a yes that comes puts the note away.
        $waited('OneTrust', 60);
        self::assertSame(array(200, 'stored'), Endpoint::record(self::report('gclid=Waits_1')));
        self::assertNotSame('The banner in your pages is asked first', $title(), 'recorded, and nobody said yes');
        self::assertSame(array(200, 'stored'), Endpoint::record(self::report('gclid=Waits_2', 0, '&prosper202_consent=yes')));
        self::assertSame('The banner in your pages is asked first', $title());
        self::type('optin');
        $seal('OneTrust');
        self::assertSame('No answer yet: A banner that uses the WP Consent API', $title(), 'a plugin that is on goes before it');
        delete_option(Consent::WAITED);
    }

    /** One that was answered once may have been switched off since, or show nothing any more. */
    public function testTheOwnerIsToldOfABannerNobodyAgreesTo(): void
    {
        $title = static function (): string { return Health::checks()[2]['title']; };
        $asked = 'A banner that uses the WP Consent API is asked first';
        $wait = static function (string $more = '&prosper202_banner=other'): void {
            $was = (array) get_option(Consent::WAITED, array());
            update_option(Consent::WAITED, array('at' => time() - DAY_IN_SECONDS - 1) + $was, false); // A day goes by.
            self::assertSame('sealed', Endpoint::sealed(self::report('gclid=Days_1', 0, $more))[1]);
        };
        delete_option(Consent::WAITED);
        self::type('optin');
        update_option(Consent::ANSWERED, 'WP Consent API');
        for ($day = 1; $day < Consent::WAITED_LONG; $day++) {
            $wait();
        }
        $wait('');
        self::assertSame($asked, $title(), 'a page that could not tell yet does not count');
        $wait();
        self::assertSame('No yes lately: A banner that uses the WP Consent API', $title());
        self::assertStringContainsString('On ' . Consent::WAITED_LONG . ' days shoppers came by your ads and nobody agreed', Health::checks()[2]['text']);
        Endpoint::sealed(self::report('gclid=Days_1', 0, '&prosper202_banner=other'));
        self::assertSame(Consent::WAITED_LONG, Consent::daysWithoutYes(), 'the same day counts once');
        Endpoint::record(self::report('gclid=Days_2', 0, '&prosper202_consent=yes&prosper202_kept=1'));
        self::assertSame(Consent::WAITED_LONG, Consent::daysWithoutYes(), 'a yes from before says nothing of today\'s banner');
        Endpoint::record(self::report('gclid=Days_3', 0, '&prosper202_consent=yes'));
        self::assertSame(array(0, $asked), array(Consent::daysWithoutYes(), $title()));
        $wait();
        self::assertSame(1, Consent::daysWithoutYes(), 'and it begins again');
        delete_option(Consent::WAITED);
        delete_option(Consent::ANSWERED);
    }

    /** From a network the server sees, whatever a browser says. */
    private function none(string $address, string $zone = 'Europe/Rome', string $more = ''): array
    {
        $_COOKIE = array();
        $_SERVER['REMOTE_ADDR'] = $address;
        return Endpoint::record(self::report('gclid=N' . bin2hex(random_bytes(5)), 0, $more . '&prosper202_zone=' . rawurlencode($zone)));
    }

    /** @return string[] one of each mark a network can have, so that a run meets no two alike */
    private static function addresses(int $many): array
    {
        $found = array();
        for ($i = 1; count($found) < $many; $i++) {
            $_SERVER['REMOTE_ADDR'] = '81.' . ($i % 200 + 1) . '.' . intdiv($i, 200) . '.7';
            $found[Visit::network()] = $found[Visit::network()] ?? $_SERVER['REMOTE_ADDR'];
        }
        return array_values($found);
    }

    private static function clearCounters(): void
    {
        global $wpdb;
        $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '%prosper202\\_oa\\_new\\_%'");
        wp_cache_flush();
    }

    /** Each day that was noted becomes the one before it. */
    private static function oneDayLater(): void
    {
        $known = get_option(TagManager::LEARNED);
        foreach ($known['zones'] as $zone => $of) {
            $known['zones'][$zone]['days'] = array_map(static function (int $day): int { return $day - 1; }, $of['days']);
        }
        update_option(TagManager::LEARNED, $known, false);
    }

    private static function isFree(string $zone = 'Europe/Rome'): bool
    {
        $answer = Endpoint::sealed(self::report('gclid=Free_1', 0, '&prosper202_zone=' . rawurlencode($zone)));
        self::assertSame(array(200, 'sealed'), array($answer[0], $answer[1]));
        return $answer[2]['free'];
    }

    public function testTheStoreLearnsThatItsTagManagerBringsNoBanner(): void
    {
        self::clearCounters();
        delete_option(TagManager::LEARNED);
        delete_option(TagManager::SEEN);
        $titles = static function (): array { return array_column(Health::checks(), 'title'); };
        $many = TagManager::VISITORS;
        $addresses = self::addresses($many + 1);
        try {
            self::assertNotContains('Short visits are not counted yet', $titles(), 'no click has had to wait');
            self::assertFalse(self::isFree());
            self::assertContains('Short visits are not counted yet', $titles());

            // One person, as often as wanted, on as many days as it takes.
            for ($day = 0; $day < TagManager::DAYS; $day++) {
                for ($i = 0; $i < 8; $i++) {
                    self::assertSame('stored', $this->none($addresses[0], 'Europe/Rome', '&prosper202_ref=' . $i)[1]);
                }
                self::oneDayLater();
            }
            self::assertSame(array('Europe/Rome', 1, TagManager::DAYS), array(TagManager::report()['next'], TagManager::report()['visitors'], TagManager::report()['days']));
            // What a header names is somebody's word.
            for ($i = 0; $i < 20; $i++) {
                $_SERVER['HTTP_X_FORWARDED_FOR'] = '9.9.' . $i . '.1';
                $this->none($addresses[0]);
            }
            unset($_SERVER['HTTP_X_FORWARDED_FOR']);
            self::assertSame(1, TagManager::report()['visitors']);

            // Enough of them, and all on one day.
            delete_option(TagManager::LEARNED);
            foreach (array_slice($addresses, 0, $many) as $address) {
                $this->none($address);
            }
            self::assertSame(array($many, 1, false), array(TagManager::report()['visitors'], TagManager::report()['days'], self::isFree()));
            for ($day = 1; $day < TagManager::DAYS; $day++) {
                self::assertFalse(self::isFree());
                self::oneDayLater();
                $this->none($addresses[0]);
            }
            self::assertTrue(self::isFree());
            self::assertFalse(self::isFree('Europe/Paris'), 'a banner may be for some countries');
            self::assertFalse(self::isFree('America/New_York'));
            self::assertContains('Your tag manager adds no banner', $titles());

            // One banner seen by anybody, with or without a click of their own.
            self::assertSame(array(200, 'noted'), Endpoint::sealed('prosper202_banner=OneTrust'));
            self::assertFalse(self::isFree());
            self::assertContains('Short visits are not counted', $titles());
            foreach ($addresses as $address) {
                $this->none($address);
            }
            self::assertSame(0, TagManager::report()['visitors'], 'nothing is learned for long');
            update_option(TagManager::SEEN, time() - TagManager::OFF_SECONDS - 1, false);
            self::assertTrue(self::isFree(), 'as learned after a banner that is long gone');
            $known = get_option(TagManager::LEARNED);
            update_option(TagManager::LEARNED, array('since' => time() - TagManager::OFF_SECONDS - 60) + $known, false);
            self::assertFalse(self::isFree(), 'what was learned before the banner stays forgotten');
        } finally {
            self::clearCounters();
            delete_option(TagManager::LEARNED);
            delete_option(TagManager::SEEN);
        }
    }

    public function testWhatTeachesNothing(): void
    {
        self::clearCounters();
        delete_option(TagManager::LEARNED);
        delete_option(TagManager::SEEN);
        $addresses = self::addresses(20);
        $visitors = static function (): int { return TagManager::report()['visitors']; };
        $most = static function () { return 30; };
        add_filter('prosper202_oa_new_visitors_max', $most, 20); // The test stores have no limit, and count nobody.
        try {
            foreach (array('UTC', 'Etc/GMT+1', 'Mars/Olympus', '', 'Europe/Rome<b>') as $i => $zone) {
                self::assertSame('stored', $this->none($addresses[$i], $zone)[1], $zone);
                self::assertSame(0, $visitors(), $zone);
            }
            $this->set(array('consent' => 'not_needed'));
            $this->none($addresses[5]);
            self::assertSame(0, $visitors(), 'where nobody is asked no page waits');
            $this->set(array('consent' => 'auto'));
            self::type('optout');
            self::assertSame('stored', $this->none($addresses[6])[1]);
            self::assertSame(0, $visitors(), 'a banner that PHP sees');
            self::type('');
            $this->none($addresses[7]);
            self::assertSame(1, $visitors());
            foreach (array('yes', 'implied') as $said) {
                delete_option(TagManager::SEEN);
                $this->none($addresses[8], 'Europe/Rome', '&prosper202_consent=' . $said);
                self::assertGreaterThan(0, TagManager::report()['seen'], $said . ' is a banner\'s word');
            }
            delete_option(TagManager::SEEN);
            delete_option(TagManager::LEARNED);
            // A host that passes on whatever a visitor sends shows it by all those who send nothing.
            for ($i = 0; $i < 11; $i++) {
                $this->none('10.0.0.' . $i);
            }
            $_SERVER['HTTP_X_FORWARDED_FOR'] = $addresses[9];
            self::assertSame('stored', $this->none('10.0.0.1')[1]);
            self::assertSame(0, $visitors());
            self::clearCounters();
            self::assertSame('stored', $this->none('10.0.0.1')[1]);
            self::assertSame(1, $visitors(), 'behind a host\'s own proxy, which says whom it saw');
        } finally {
            remove_filter('prosper202_oa_new_visitors_max', $most, 20);
            unset($_SERVER['HTTP_X_FORWARDED_FOR']);
            self::clearCounters();
            delete_option(TagManager::LEARNED);
            delete_option(TagManager::SEEN);
        }
    }

    /** The owner sorts the services into groups, and can name both. */
    public function testWhichServicesInRealCookieBannerAreForAds(): void
    {
        if (!class_exists('DevOwl\\RealCookieBanner\\settings\\CookieGroup')) {
            eval('namespace DevOwl\RealCookieBanner\settings; class CookieGroup { public static function getInstance() { return new self(); } public function toJson() { return $GLOBALS["cap_groups"]; } public function getDefaultGroupNames() { return array("essential" => "Væsentlig", "marketing" => "Reklame"); } }');
        } elseif (!array_key_exists('cap_groups', $GLOBALS)) {
            self::markTestSkipped('Real Cookie Banner itself is on');
        }
        $group = static function (string $name, string $slug, array $services, bool $isEssential = false): array {
            $items = array();
            foreach ($services as $id => $service) {
                $items[] = array('id' => $id, 'name' => $service, 'uniqueName' => sanitize_title($service));
            }
            return array('name' => $name, 'slug' => $slug, 'isEssential' => $isEssential, 'items' => $items);
        };
        $essential = $group('Marketing og drift', 'marketing-og-drift', array(1 => 'Real Cookie Banner'), true);
        $statistics = $group('Statistik', 'statistik', array(2 => 'Matomo', 3 => 'Google Analytics'));
        foreach (array(
            'its own word' => array(array($essential, $statistics, $group('Reklame', 'x', array(4 => 'Meta', 5 => 'TikTok'))), array(4, 5)),
            'a Danish one, set up by hand' => array(array($essential, $statistics, $group('Markedsføring', 'markedsfoering', array(4 => 'Meta'))), array(4)),
            'renamed, with the address it had' => array(array($group('Partnere', 'marketing', array(4 => 'Meta'))), array(4)),
            'nothing in it' => array(array($essential, $statistics, $group('Marketing', 'marketing', array())), array()),
            'this plugin itself, wherever it is' => array(array($essential, $group('Statistik', 'statistik', array(6 => 'Prosper202')), $group('Marketing', 'marketing', array(4 => 'Meta'))), array(6)),
            'this plugin among what needs no yes' => array(array($group('Essential', 'essential', array(6 => 'Prosper202'), true), $group('Marketing', 'marketing', array(4 => 'Meta'))), array(4)),
        ) as $why => list($groups, $ads)) {
            $GLOBALS['cap_groups'] = $groups;
            self::assertSame($ads, RealCookieBanner::adServices(), $why);
        }
    }

    public function testWhatTheWpConsentApiSays(): void
    {
        if (!property_exists('WP_Consent_API', 'prefix')) {
            self::markTestSkipped('the WP Consent API itself is on');
        }
        $state = static function (string $type, array $cookies): array { self::type($type); $_COOKIE = $cookies; return array(Consent::state(), Consent::banner()); };
        $name = 'WP Consent API';
        self::assertSame(array('allowed', $name), $state('optout', array()));
        $GLOBALS['cap_old_no'] = true;
        try {
            self::assertSame(array('unknown', $name), $state('optout', array()), 'it knows of a no that no cookie of this shop tells');
        } finally {
            unset($GLOBALS['cap_old_no']);
        }
        WP_Consent_API::$config->prefix = 'wp_consent_7';
        try {
            self::assertSame(array('unknown', $name), $state('optin', array('wp_consent_marketing' => 'allow')), 'another shop\'s yes');
            self::assertSame(array('allowed', $name), $state('optin', array('wp_consent_marketing' => 'deny', 'wp_consent_7_marketing' => 'allow')));
        } finally {
            WP_Consent_API::$config->prefix = 'wp_consent';
        }
        self::assertSame(array('unknown', ''), $state('', array()));
        add_filter('wp_consent_api_waitfor_consent_hook', '__return_true');
        try {
            self::assertSame(array('unknown', $name), $state('', array()), 'only the page will know');
            self::assertSame(array('unknown', $name), $state('optout', array()), 'and may say otherwise');
            self::assertFalse(Consent::mayRecord());
        } finally {
            remove_filter('wp_consent_api_waitfor_consent_hook', '__return_true');
        }
    }

    /** The next page's script reads it, and need not report the click of the page before. Safari keeps it, as PHP wrote it. */
    public function testTheBrowserKnowsWhichClickTheStoreTookLast(): void
    {
        foreach (array('gclid=Mark_1' => 'Mark_1', 'fbclid=x&gclid=EAIaIQob+ChMI/%3D%3D' => 'EAIaIQob+ChMI/==', 'utm_source=google&utm_medium=cpc' => 'EAIaIQob+ChMI/==') as $query => $last) {
            self::assertSame(array(200, 'stored'), Endpoint::record(self::report($query)));
            self::assertSame(Visitor::mark($last), $_COOKIE[Visitor::MARK], $query);
        }
        self::assertSame('EAIaIQob+ChMI/==', self::touches()[1]['click_id']);
        Visitor::forget();
        self::assertArrayNotHasKey(Visitor::MARK, $_COOKIE);
        Visit::buyer();
        self::assertSame('0', $_COOKIE[Visitor::MARK], 'there is a number to forget, and no click');
        $_COOKIE[Visitor::MARK] = "1;\r\nx";
        Visitor::ensure();
        self::assertSame('0', $_COOKIE[Visitor::MARK]);
        self::assertSame(array('7', '4294967296'), array(Visitor::mark(''), (string) (Visitor::mark(str_repeat('z', 1000)) < 4294967296 ? 4294967296 : 0)));
    }

    /** TranslatePress adds the language to home_url(): a link into another language would lead out of the store. */
    public function testTheStoreBeginsWhereItBeginsInEveryLanguage(): void
    {
        $read = static function (string $name) {
            $config = new ReflectionMethod(Script::class, 'config');
            $config->setAccessible(true);
            return $config->invoke(null)[$name];
        };
        $root = static function () use ($read) { return $read('root'); };
        $plain = $root();
        $french = static function ($url) { return rtrim($url, '/') . '/fr/'; };
        add_filter('home_url', $french);
        try {
            self::assertStringEndsWith('/fr/', home_url());
            self::assertSame($plain, $root());
        } finally {
            remove_filter('home_url', $french);
        }
        $folder = static function () { return "https://shop.example/caf\u{E9}/store"; };
        add_filter('option_home', $folder);
        try {
            self::assertSame(is_multisite() ? $plain : '/caf%C3%A9/store/', $root());
            self::assertSame(is_multisite() ? $plain : '/', $read('before'), 'an ad may lead to a page beside the store, but beside a network\'s shop is another');
        } finally {
            remove_filter('option_home', $folder);
        }
    }

    /** A browser recorded before the store had its banner comes back by a new ad, with that banner not answered yet. */
    public function testAnEarlierRecordingCountsForTheOrderButNotForANewClick(): void
    {
        Endpoint::record(self::report('gclid=Before_1', 60));
        $visitor = Visitor::current();
        self::assertSame('set', $_COOKIE[Visitor::KNOWN]);
        self::open('/shop/?gclid=After_1');
        foreach (array('set', 'asked') as $known) {
            $_COOKIE[Visitor::KNOWN] = $known;
            ServerCapture::capture();
            self::assertSame(array('Before_1'), array_column(self::touches(), 'click_id'), $known);

            $order = wc_create_order();
            $order->set_billing_email('cap' . bin2hex(random_bytes(5)) . '@example.test');
            $order->save();
            try {
                Recorder::place($order, true);
                $row = OrderRows::get($order->get_id());
                self::assertSame(array($visitor, 'browser'), array($row['visitor'], $row['evidence']), $known);
                self::assertSame('Before_1', Touches::get((int) $row['ad_touch_id'])['click_id']);
            } finally {
                $order->delete(true);
            }
        }
    }

    /** The script puts 'asked' into a browser's own cookie while its banner waits. */
    public function testNothingNewIsKeptOfABrowserThatIsBeingAsked(): void
    {
        $customer = $this->user('customer');
        Endpoint::record(self::report('gclid=Asked_1', 60));
        self::assertFalse(Visitor::isBeingAsked());
        $_COOKIE[Visitor::KNOWN] = 'asked';
        self::assertTrue(Visitor::isBeingAsked());
        foreach (array('', 'implied') as $said) {
            self::assertSame(array(200, 'no consent'), Endpoint::record(self::report('gclid=Asked_2', 0, '&prosper202_consent=' . $said)));
        }
        self::hold(self::report('gclid=Asked_3', 0, '&prosper202_consent='));
        ServerCapture::capture();
        self::assertNull(Visitor::pending());
        self::assertNotNull(Visitor::held(), 'it waits in the browser');
        do_action('wp_login', $customer->user_login, $customer);
        self::assertSame(array(), $this->fired, 'no link to the customer');
        self::assertCount(1, self::touches());
        Visitor::ensure();
        self::assertSame('asked', $_COOKIE[Visitor::KNOWN], 'only the browser takes that back');

        $_COOKIE[Visitor::KNOWN] = 'yes';
        ServerCapture::capture();
        self::assertSame(array('Asked_3', 'Asked_1'), array_column(self::touches(), 'click_id'));
        $_COOKIE[Visitor::KNOWN] = 'asked';
        self::assertSame(array(200, 'stored'), Endpoint::record(self::report('gclid=Asked_4', 0, '&prosper202_consent=yes')));
        self::assertSame('yes', $_COOKIE[Visitor::KNOWN]);
    }

    /** People who bought before are shown ads again, and may then buy on another device. */
    public function testABuyerWithoutAClickGetsTheNumberThatALaterClickIsStoredUnder(): void
    {
        $number = Visit::buyer();
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $number);
        self::assertSame(array($number, 'set'), array(Visitor::current(), $_COOKIE[Visitor::KNOWN]));
        self::assertSame($number, Visit::buyer());
        self::assertSame(array(), self::touches(), 'no click, no row');
        self::assertSame(array(200, 'stored'), Endpoint::record(self::report('gclid=Later')));
        self::assertSame(array($number), array_column(self::touches(), 'visitor'));

        // Safari drops what a script wrote after a week, and the script says "yes" there.
        unset($_COOKIE[Visitor::KNOWN]);
        self::assertSame(array($number, 'set'), array(Visit::buyer(), $_COOKIE[Visitor::KNOWN]));
        $_COOKIE = array();
        self::hold(self::noClick('yes'));
        Visit::buyer();
        self::assertSame('yes', $_COOKIE[Visitor::KNOWN], 'who said yes is known as that');
    }

    public function testWhoBuysAndGetsNoNumber(): void
    {
        $_SERVER['HTTP_USER_AGENT'] = 'python-requests/2.31';
        self::assertSame('', Visit::buyer(), 'a program');
        $_SERVER['HTTP_USER_AGENT'] = self::AGENT;
        wp_set_current_user($this->user('shop_manager')->ID);
        self::assertSame('', Visit::buyer(), 'staff');
        wp_set_current_user(0);
        $_SERVER['REMOTE_ADDR'] = '93.184.' . random_int(1, 250) . '.' . random_int(1, 250);
        $most = static function () { return 2; };
        add_filter('prosper202_oa_new_visitors_max', $most, 20);
        try {
            self::assertNotSame('', Visit::buyer());
            $_COOKIE = array();
            $second = Visit::buyer();
            self::assertSame(array(429, 'retry'), Endpoint::record(self::report('gclid=Third')), 'a number without a click is no known visitor');
            $_COOKIE = array();
            self::assertSame(array('', array()), array(Visit::buyer(), $_COOKIE), 'more new ones than people send');
            $_COOKIE = array(Visitor::COOKIE => $second, Visitor::KNOWN => 'set');
            self::assertSame($second, Visit::buyer());
        } finally {
            remove_filter('prosper202_oa_new_visitors_max', $most, 20);
        }
    }

    /** What the script leaves at the checkout when a buyer may be remembered. */
    private static function noClick(string $said): string
    {
        return 'prosper202_consent=' . $said . '&prosper202_at=' . time();
    }

    public function testTheShortCookieWithoutAClick(): void
    {
        self::assertFalse(Consent::allowed(), 'PHP alone cannot tell');
        self::hold(self::noClick(''));
        self::assertTrue(Consent::allowed());
        self::assertSame(array(null, null), array(Visitor::held(), Visitor::pending()));
        self::assertFalse(Consent::mayRecord(), 'it is no yes to what PHP would store by itself');
        ServerCapture::capture();
        self::assertSame(array('', array()), array(Visitor::current(), self::touches()), 'a page view makes no visitor of it');

        foreach (array(array('always_ask', '', false), array('always_ask', 'yes', true), array('auto', 'implied', true)) as list($mode, $said, $may)) {
            $this->set(array('consent' => $mode));
            self::hold(self::noClick($said));
            self::assertSame($may, Consent::allowed(), $mode . ' ' . $said);
        }
        $this->set(array('consent' => 'auto'));
        self::hold(self::noClick(''));
        self::type('optin');
        self::assertFalse(Consent::allowed(), 'PHP sees somebody asking');
        self::type('');
        $this->set(array('respect_gpc' => 1));
        $_SERVER['HTTP_SEC_GPC'] = '1';
        self::assertFalse(Consent::allowed());
    }

    public function testWhenTheScriptHasToSayWhetherABuyerMayBeRemembered(): void
    {
        self::assertTrue(Consent::isForScript(), 'a tag may have added a banner');
        $this->set(array('consent' => 'always_ask'));
        self::assertTrue(Consent::isForScript());
        $_COOKIE[Visitor::KNOWN] = 'yes';
        self::assertFalse(Consent::isForScript(), 'it has said so');
        $_COOKIE = array();
        $this->set(array('consent' => 'not_needed'));
        self::assertFalse(Consent::isForScript());
        $this->set(array('consent' => 'auto'));
        foreach (array('optin', 'optout') as $type) {
            self::type($type);
            self::assertFalse(Consent::isForScript(), $type . ': PHP reads the answer itself');
        }
        self::type('');
        foreach (array('__return_false', '__return_true') as $said) {
            add_filter('prosper202_oa_consent', $said);
            self::assertFalse(Consent::isForScript(), 'the store\'s own code says it');
            remove_filter('prosper202_oa_consent', $said);
        }
        $this->set(array('respect_gpc' => 1));
        $_SERVER['HTTP_SEC_GPC'] = '1';
        self::assertFalse(Consent::isForScript());
    }

    public function testAClickIsSealedForThisStoreAlone(): void
    {
        $params = array('utm_campaign' => 'Café & co', 'utm_content' => str_repeat('x', 600), 'gclid' => 'a+b/c=' . str_repeat('G', 150), 'utm_source' => 'google');
        $sealed = Visitor::seal($params, '/caf%C3%A9/50%25-off/', 'https://www.google.com/search?q=private', time() - 3600);
        self::assertMatchesRegularExpression('/^[\\w-]{50,900}$/D', $sealed);
        self::assertStringNotContainsString('prosper202', (string) base64_decode(strtr($sealed, '-_', '+/')));
        self::assertNotSame($sealed, Visitor::seal($params, '/caf%C3%A9/50%25-off/', 'https://www.google.com/search?q=private', time() - 3600));
        $packet = Visitor::open('prosper202_sealed=' . $sealed . '&prosper202_consent=yes&prosper202_now=5&gclid=Other');
        self::assertSame(array('gclid' => $params['gclid'], 'utm_campaign' => 'Café & co', 'utm_source' => 'google'), $packet['params'], 'what does not fit is left out, the click id last');
        self::assertSame(array('/café/50%-off/', 'www.google.com', 'yes'), array($packet['path'], $packet['referrer'], $packet['consent']));
        self::assertEqualsWithDelta(time() - 3600, $packet['at'], 2, 'by the store\'s clock');

        self::assertNull(Visitor::open('prosper202_sealed=' . Visitor::seal($params, '/', '', time() - 86500)), 'for a day');
        $changed = $sealed;
        $changed[60] = $changed[60] === 'A' ? 'B' : 'A';
        self::assertNull(Visitor::open('prosper202_sealed=' . $changed));
        $secret = get_option('prosper202_oa_secret');
        try {
            update_option('prosper202_oa_secret', str_repeat('0', 64));
            self::assertNull(Visitor::open('prosper202_sealed=' . $sealed), 'another store cannot read it');
        } finally {
            update_option('prosper202_oa_secret', $secret);
        }
        // Where PHP has no sodium, WordPress's own copy does this.
        require_once ABSPATH . WPINC . '/sodium_compat/autoload.php';
        $bytes = base64_decode(strtr($sealed, '-_', '+/'));
        $key = hash_hmac('sha256', 'a click between pages', $secret, true);
        self::assertStringStartsWith('prosper202_at=', (string) ParagonIE_Sodium_Compat::crypto_secretbox_open(substr($bytes, 24), substr($bytes, 0, 24), $key));
    }

    public function testASealedClickIsRecorded(): void
    {
        $sealed = Visitor::seal(array('gclid' => 'Sealed_1'), '/spring/', 'www.google.com', time() - 7200);
        self::assertSame(array(200, 'stored'), Endpoint::record('prosper202_sealed=' . $sealed . '&prosper202_consent=yes&prosper202_now=' . time()));
        $row = self::touches()[0];
        self::assertSame(array('Sealed_1', '/spring/', 'www.google.com', 'script'), array($row['click_id'], $row['landing_path'], $row['referrer_host'], $row['seen_by']));
        self::assertEqualsWithDelta(time() - 7200, strtotime($row['touched_gmt'] . ' UTC'), 3);
        $_COOKIE = array();
        self::hold('prosper202_sealed=' . $sealed . '&prosper202_consent=yes');
        self::assertSame('Sealed_1', Visitor::pending()['touch']['click_id']);
    }

    /** Which banner a tag adds, or whether one comes, only the page can tell. */
    public function testWithoutABannerPluginTheScriptDecides(): void
    {
        self::open('/shop/?gclid=Early_1');
        ServerCapture::capture();
        self::assertSame('', Visitor::current());
        // What the script decided on and could not hand over, the next page takes.
        self::hold(self::report('gclid=Early_2', 0, '&prosper202_consent='));
        self::open('/shop/');
        ServerCapture::capture();
        self::assertSame(array('Early_2'), array_column(self::touches(), 'click_id'));
        self::open('/shop/?gclid=Early_3');
        ServerCapture::capture();
        self::assertCount(1, self::touches());
        $_COOKIE[Visitor::KNOWN] = 'yes';
        ServerCapture::capture();
        self::assertSame(array('Early_3', 'Early_2'), array_column(self::touches(), 'click_id'), 'for one who said yes PHP need not ask again');
    }

    public function testCapturingFromThePage(): void
    {
        $this->set(array('consent' => 'not_needed'));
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
        $_COOKIE['CookieScriptConsent'] = '{"action":"reject"}';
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
        $this->set(array('consent' => 'not_needed'));
        $go = static function (string $asked, $target) {
            self::open($asked);
            return ServerCapture::carry($target);
        };
        self::assertSame($home . '/cart/', $go('/?add-to-cart=5&gclid=Go_1', $home . '/cart/'), 'stored, so it need not travel');
        self::assertSame(array('Go_1', 'page'), array(self::touches()[0]['click_id'], self::touches()[0]['seen_by']));
        self::assertSame($home . '/cart/?again', $go('/?add-to-cart=5&gclid=Go_1', $home . '/cart/?again'));
        self::assertCount(1, self::touches());

        $_COOKIE = array();
        $this->set(array('consent' => 'auto'));
        foreach (array($home . '/cart/', '/cart/', '/cart/?x=1') as $target) {
            $asked = '/?add-to-cart=5&utm_source=google&gclid=Go_' . md5($target);
            $went = $go($asked, $target);
            self::assertStringStartsWith($target . '#prosper202-0-', $went);
            $packet = Visitor::open('prosper202_sealed=' . explode('#prosper202-0-', $went)[1]);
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
        $_COOKIE['CookieScriptConsent'] = '{"action":"reject"}';
        self::assertSame($home . '/cart/', $go('/?gclid=Go_2', $home . '/cart/'), 'refused is refused');
        self::assertSame('', Visitor::current());

        // www.shop.example to shop.example: a cookie set on the way would not arrive.
        $_COOKIE = array();
        $this->set(array('consent' => 'not_needed'));
        $_SERVER['HTTP_HOST'] = 'www.' . $host;
        self::assertStringStartsWith($home . '/shop/#prosper202-', $go('/shop/?gclid=Go_3', $home . '/shop/'));
        ServerCapture::capture();
        self::assertSame('', Visitor::current());
    }

    /** An old tab loaded again looks to PHP like a new arrival by the same link. */
    public function testATaggedLinkOfAKnownBrowserIsLeftToTheScript(): void
    {
        $this->set(array('consent' => 'not_needed'));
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
        $this->set(array('consent' => 'not_needed'));
        self::open('/shop/?gclid=Cached_1');
        ServerCapture::capture();
        self::assertSame('', Visitor::current());
        self::assertSame('/cart/', ServerCapture::carry('/cart/'));
        self::assertSame('Cached_1', self::touches()[0]['click_id'], 'a redirect is no page to cache');
        self::hold(self::report('gclid=Cached_2'));
        self::open('/shop/');
        ServerCapture::capture();
        self::assertCount(2, self::touches(), 'a click the script holds is taken');
        $this->set(array('consent' => 'auto'));
        $_COOKIE['CookieScriptConsent'] = '{"action":"reject"}';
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
        Prosper202\OrderAttribution\Plugin::activate();
        wp_cache_flush();
        wp_load_alloptions();
        $before = $wpdb->num_queries;
        Consent::state();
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
