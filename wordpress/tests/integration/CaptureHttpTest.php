<?php

use PHPUnit\Framework\TestCase;
use Prosper202\OrderAttribution\Background;
use Prosper202\OrderAttribution\Capture\Consent;
use Prosper202\OrderAttribution\Capture\PageCache;
use Prosper202\OrderAttribution\Capture\Visitor;
use Prosper202\OrderAttribution\Schema;
use Prosper202\OrderAttribution\Settings;
use Prosper202\OrderAttribution\Touches;

/** What a browser gets from the store's own web server. */
final class CaptureHttpTest extends TestCase
{
    /** @var array */
    private $settings;

    protected function setUp(): void
    {
        $this->settings = Settings::all();
        self::assertSame(array(), Settings::save(Settings::DEFAULTS));
    }

    protected function tearDown(): void
    {
        Settings::save($this->settings);
        foreach (array('woocommerce_cart_redirect_after_add', 'cap_broken_create') as $option) {
            delete_option($option);
        }
        foreach (array(self::breaker(), self::teller()) as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    /** From now on the store needs to ask nobody, so that PHP records by itself. */
    private static function askNobody(): void
    {
        self::assertSame(array(), Settings::save(array('consent' => 'not_needed')));
    }

    private static function needsNoPageCache(): void
    {
        if (PageCache::isActive()) {
            self::markTestSkipped('behind a page cache the script records');
        }
    }

    /** @return array{status: int, headers: array<string, string>, cookies: array<string, string>, lines: string[], body: string} */
    private static function ask(string $path, array $headers = array(), string $method = 'GET', string $body = ''): array
    {
        // Each address is new, so that on a store with a page cache PHP answers.
        $ask = curl_init('http://' . getenv('P202_STORE_HOST') . $path . (strpos($path, '?') ? '&' : '?') . 'probe=' . bin2hex(random_bytes(4)));
        $lines = array();
        $all = array_merge(array('User-Agent' => CaptureStoreTest::AGENT, 'Expect' => ''), $headers);
        curl_setopt_array($ask, array(
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_NOBODY => $method === 'HEAD', CURLOPT_PROXY => '',
            CURLOPT_HTTPHEADER => array_map(static function ($name, $value) { return $name . ': ' . $value; }, array_keys($all), $all),
            CURLOPT_HEADERFUNCTION => static function ($ask, $line) use (&$lines) { $lines[] = trim($line); return strlen($line); },
        ));
        if ($method === 'POST') {
            curl_setopt($ask, CURLOPT_POSTFIELDS, $body);
        }
        $text = curl_exec($ask);
        self::assertNotFalse($text, curl_error($ask));
        $answer = array('status' => (int) curl_getinfo($ask, CURLINFO_RESPONSE_CODE), 'headers' => array(), 'cookies' => array(), 'lines' => $lines, 'body' => (string) $text);
        foreach ($lines as $line) {
            if (preg_match('/^set-cookie: (prosper202_\w+)=(.*)$/i', $line, $found)) {
                $answer['cookies'][$found[1]] = $found[2];
            } elseif (strpos($line, ': ')) {
                list($name, $value) = explode(': ', $line, 2);
                $answer['headers'][strtolower($name)] = $value;
            }
        }
        return $answer;
    }

    private static function page(): string
    {
        $product = get_page_by_path('blue-mug', OBJECT, 'product');
        return $product ? '/product/blue-mug/' : '/shop/';
    }

    private static function id(): string
    {
        return 'Http_' . bin2hex(random_bytes(8));
    }

    private static function stored(array $answer): array
    {
        return Touches::between(array(substr($answer['cookies']['prosper202_visitor'] ?? '', 0, 32)), 0, time() + 10);
    }

    private static function post(string $query, array $headers = array()): array
    {
        return self::ask('/?wc-ajax=prosper202_visit', $headers + array('Content-Type' => 'application/x-www-form-urlencoded'), 'POST', 'prosper202_at=' . time() . '&prosper202_now=' . time() . '&prosper202_path=%2F&' . $query);
    }

    public function testAnAdClickOnAPage(): void
    {
        self::needsNoPageCache();
        $left = self::ask(self::page() . '?gclid=' . self::id());
        self::assertSame(array(), $left['cookies'], 'whether a tag adds a banner only the script can tell');
        self::assertArrayNotHasKey('cdn-cache-control', $left['headers']);
        self::askNobody();
        $id = self::id();
        $answer = self::ask(self::page() . '?gclid=' . $id . '&utm_campaign=Caf%C3%A9', array('Referer' => 'https://www.google.com/search?q=private'));
        self::assertSame(200, $answer['status']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}; expires=[^;]+; max-age=34560000; path=\/; httponly; samesite=lax$/i', $answer['cookies']['prosper202_visitor'] ?? '');
        self::assertDoesNotMatchRegularExpression('/httponly/i', $answer['cookies']['prosper202_known']);
        self::assertStringContainsString('private', $answer['headers']['cache-control']);
        self::assertStringNotContainsString('no-store', $answer['headers']['cache-control'], 'the back button still works');
        self::assertSame('no-store', $answer['headers']['cdn-cache-control']);
        $rows = self::stored($answer);
        self::assertCount(1, $rows);
        self::assertSame(array($id, 'Café', 'page', 'www.google.com', 'desktop', '0'), array($rows[0]['click_id'], $rows[0]['campaign'], $rows[0]['seen_by'], $rows[0]['referrer_host'], $rows[0]['device'], $rows[0]['gpc']));
    }

    public function testPagesThatAreNotAnArrival(): void
    {
        self::askNobody();
        $id = self::id();
        $click = self::page() . '?gclid=' . $id;
        foreach (array(
            'no ad' => array(self::page(), array()),
            'a shop filter' => array('/shop/?orderby=price&keyword=mug', array()),
            'prefetched' => array($click, array('Sec-Purpose' => 'prefetch;anonymous-client-ip')),
            'prerendered' => array($click, array('Sec-Purpose' => 'prefetch;prerender')),
            'prefetched by an old browser' => array($click, array('Purpose' => 'prefetch')),
            'in a frame of another page' => array($click, array('Sec-Fetch-Dest' => 'iframe', 'Sec-Fetch-Mode' => 'navigate')),
            'asked for by a script' => array($click, array('Sec-Fetch-Dest' => 'empty', 'Sec-Fetch-Mode' => 'cors')),
            'as a picture' => array($click, array('Sec-Fetch-Dest' => 'image', 'Sec-Fetch-Mode' => 'no-cors')),
            'a program' => array($click, array('User-Agent' => 'curl/8.5.0')),
            'an ad reviewer' => array($click, array('User-Agent' => 'AdsBot-Google (+http://www.google.com/adsbot.html)')),
            'a feed' => array('/feed/?utm_source=feed&gclid=' . $id, array()),
            'the REST API' => array('/wp-json/?gclid=' . $id, array()),
            'asked for its headers only' => array($click, array(), 'HEAD'),
            'hostile' => array('/?gclid[]=a&utm_source[a][b]=c&wbraid=%00&fbclid=' . str_repeat('a', 2000), array()),
        ) as $what => $request) {
            $answer = self::ask(...$request);
            self::assertSame(200, $answer['status'], $what);
            self::assertSame(array(), $answer['cookies'], $what);
            self::assertArrayNotHasKey('cdn-cache-control', $answer['headers'], $what);
        }
    }

    public function testARedirectThatDropsTheClickStillRecordsIt(): void
    {
        $post = get_page_by_path('blue-mug', OBJECT, 'product');
        if (!$post) {
            self::markTestSkipped('the store has no blue mug');
        }
        self::needsNoPageCache();
        self::askNobody();
        $id = self::id();
        $answer = self::ask('/?post_type=product&p=' . $post->ID . '&gclid=' . $id, array('Sec-Fetch-Dest' => 'document', 'Sec-Fetch-Mode' => 'navigate'));
        self::assertSame(301, $answer['status']);
        self::assertSame($id, self::stored($answer)[0]['click_id']);

        // An old id in the address the advertiser typed, and the platform's behind it.
        $answer = self::ask('/?post_type=product&p=' . $post->ID . '&gclid=Http_old&gclid=' . $id . '2', array('Sec-Fetch-Dest' => 'document', 'Sec-Fetch-Mode' => 'navigate'));
        self::assertSame(array($id . '2'), array_column(self::stored($answer), 'click_id'));
    }

    /** With "redirect to the cart page after adding", an add-to-cart link in an ad never becomes a page. */
    public function testAnAdThatAddsToTheCart(): void
    {
        $post = get_page_by_path('blue-mug', OBJECT, 'product');
        if (!$post) {
            self::markTestSkipped('the store has no blue mug');
        }
        update_option('woocommerce_cart_redirect_after_add', 'yes');
        self::askNobody();
        $id = self::id();
        $answer = self::ask('/?add-to-cart=' . $post->ID . '&gclid=' . $id);
        self::assertSame(array(302, wc_get_cart_url()), array($answer['status'], $answer['headers']['location']));
        self::assertSame($id, self::stored($answer)[0]['click_id']);

        self::assertSame(array(), Settings::save(array('consent' => 'auto')));
        $answer = self::ask('/?add-to-cart=' . $post->ID . '&gclid=' . $id, array('Referer' => 'https://www.google.com/'));
        list($to, $sealed) = explode('#prosper202-0-', $answer['headers']['location'] . '#prosper202-0-');
        self::assertSame(array(302, wc_get_cart_url(), array()), array($answer['status'], $to, $answer['cookies']));
        $held = Visitor::open('prosper202_sealed=' . $sealed);
        self::assertSame(array($id, 'www.google.com', '/'), array($held['params']['gclid'], $held['referrer'], $held['path']));
        self::assertMatchesRegularExpression('/private|no-store/', $answer['headers']['cache-control'] ?? '', 'nobody else is sent there');
    }

    public function testOnAnotherNameOfTheStoreNothingIsStored(): void
    {
        $answer = self::ask(self::page() . '?gclid=' . self::id(), array('Host' => 'www.' . getenv('P202_STORE_HOST')));
        self::assertSame(array(301, array()), array($answer['status'], $answer['cookies']));
        self::assertStringContainsString('gclid=', $answer['headers']['location']);
    }

    private static function teller(): string
    {
        return WPMU_PLUGIN_DIR . '/cap-consent-state.php';
    }

    /** The settings in which an owner switches a banner on or off, as each plugin keeps them. */
    const SWITCHES = '$on = empty($_SERVER["HTTP_X_CAP_OFF"]);
        foreach (($_SERVER["HTTP_X_CAP_OFF"] ?? "") === "unsaved" ? array() : array(
            "rcb-banner-active" => $on ? "1" : "", "wpconsent_settings" => array("enable_consent_banner" => $on ? 1 : 0), "nsc_bar_activate_banner" => $on ? "1" : "0",
            "cap_gdpr" => array("is_on" => $on ? "true" : "false"), "argpd_settings" => array("option-cookies" => $on ? "1" : "0"), "eu_cookies_bar_params" => array("enable" => $on ? "1" : ""),
            "seopress_toggle" => array("toggle-google-analytics" => "1"), "seopress_google_analytics_option_name" => $on ? array("seopress_google_analytics_disable" => "1") : array(),
            "slimstat_options" => array("gdpr_enabled" => "on", "use_slimstat_banner" => $on ? "on" : "off"), "king_addons_cookie_consent_options" => array("enabled" => $on, "advanced" => array("cookie_name" => "ka.mine")),
        ) as $switch => $value) { add_filter("pre_option_" . $switch, static function () use ($value) { return $value; }); }';

    /** Requests to a store that has this banner plugin, by the constant it defines. */
    public function testABannerPluginsOwnCookie(): void
    {
        file_put_contents(self::teller(), '<?php if (!empty($_SERVER["HTTP_X_CAP_SIGN"])) { define(strtok($_SERVER["HTTP_X_CAP_SIGN"], " "), "1"); $id = (string) strtok(" "); foreach (array("cookiebot-cbid", "tarteaucitronUUID", "gdpr_enable_popup") as $switch) { add_filter("pre_option_" . $switch, static function () use ($id) { return $id; }); } }
            if (!empty($_SERVER["HTTP_X_CAP_TYPE"])) { add_filter("wp_get_consent_type", static function () { return $_SERVER["HTTP_X_CAP_TYPE"]; }); }
            if (!empty($_SERVER["HTTP_X_CAP_HERE"])) { add_filter("cmplz_user_consenttype", static function () { return $_SERVER["HTTP_X_CAP_HERE"]; }); }
            if (!empty($_SERVER["HTTP_X_CAP_NAME"])) { add_filter("surecookie_consent_cookie_name", static function () { return $_SERVER["HTTP_X_CAP_NAME"]; }); }
            ' . self::SWITCHES . '
            add_action("wp_loaded", static function () { if (isset($_GET["cap_state"])) { $c = "Prosper202\\OrderAttribution\\Capture\\Consent"; wp_send_json(array($c::plugin(), $c::state(), $c::answered(), $c::allowed(), $c::mayRecord())); } });');
        sleep(3); // PHP keeps a changed folder's old files for two seconds.
        $set = '; prosper202_visitor=' . str_repeat('a', 32) . '; prosper202_known=';
        foreach (array(
            // what the plugin defines, cookies: its name, the state, a yes read, for an order, for a new click
            array('CLI_VERSION', 'cookieyes-consent=action:yes,advertisement:yes', array('CookieYes', 'allowed', true, true, true)),
            array('CLI_VERSION', 'cookieyes-consent=action:yes,advertisement:no' . $set . 'yes', array('CookieYes', 'refused', false, false, false)),
            array('CLI_VERSION', 'cookieyes-consent=action:,advertisement:yes' . $set . 'set', array('CookieYes', 'allowed', false, true, true)),
            array('CLI_VERSION', 'cookieyes-consent=action:,advertisement:no', array('CookieYes', 'unknown', false, false, false)),
            array('CLI_VERSION', 'cookieyes-consent=action:,advertisement:no' . $set . 'yes', array('CookieYes', 'unknown', false, false, false)),
            array('CLI_VERSION', 'x=1' . $set . 'yes', array('CookieYes', 'unknown', false, false, false)),
            array('CLI_VERSION', 'CookieScriptConsent={"action":"reject"}' . $set . 'yes', array('CookieYes', 'unknown', false, false, false)),
            array('CYBOT_COOKIEBOT_PLUGIN_DIR', "CookieConsent={stamp:'-1'%2Cnecessary:true%2Cmarketing:true%2Cmethod:'implied'%2Cver:1}", array('Cookiebot', 'allowed', false, true, true)),
            array('CYBOT_COOKIEBOT_PLUGIN_DIR', "CookieConsent={stamp:'x'%2Cnecessary:true%2Cmarketing:true%2Cmethod:'explicit'%2Cver:1}", array('Cookiebot', 'allowed', true, true, true)),
            array('CYBOT_COOKIEBOT_PLUGIN_DIR 00000000-1111-2222-3333-4444aaaabbbb', 'x=1' . $set . 'yes', array('Cookiebot', 'unknown', false, false, false)),
            // With an id of its maker's other kind, its plugin shows another banner, which never writes Cookiebot's cookie.
            array('CYBOT_COOKIEBOT_PLUGIN_DIR AbCdEfGhI', 'x=1' . $set . 'yes', array('Usercentrics', 'unknown', true, true, true)),
            array('CYBOT_COOKIEBOT_PLUGIN_DIR AbCdEfGhI', 'x=1' . $set . 'asked', array('Usercentrics', 'unknown', false, false, false)),
            array('IUBENDA_PLUGIN_BASENAME', '_iub_cs-123={"consent":true%2C"id":1}', array('iubenda', 'allowed', true, true, true)),
            array('IUBENDA_PLUGIN_BASENAME', '_iub_cs-123={"consent":false%2C"id":1}', array('iubenda', 'refused', false, false, false)),
            // A link's own words, as WooCommerce keeps them in a cookie.
            array('CLI_VERSION', 'sbjs_current=src%3Dx%3B cookieyes-consent%3Daction:yes%2Cadvertisement:yes', array('CookieYes', 'unknown', false, false, false)),
            array('CLI_VERSION', 'sbjs_current=src%3Dx%3B cookieyes-consent%3Daction:yes%2Cadvertisement:no; cookieyes-consent=action:yes%2Cadvertisement:yes', array('CookieYes', 'allowed', true, true, true)),
            // PHP cannot read these, so a yes the script read is all there is.
            array('TERMLY_FILE', 'x=1' . $set . 'yes', array('Termly', 'unknown', true, true, true)),
            array('RCB_FILE', 'x=1' . $set . 'asked', array('Real Cookie Banner', 'unknown', false, false, false)),
            array('RCB_FILE', 'x=1' . $set . 'set', array('Real Cookie Banner', 'unknown', false, false, false)),
            // Nobody can read these, so an earlier yes, which the script did read, is of another banner. Only where they are on.
            array('TARTEAUCITRON_FILE', 'x=1' . $set . 'yes', array('', 'unknown', true, true, true)),
            array('TARTEAUCITRON_FILE 0123', 'x=1' . $set . 'yes', array('tarteaucitron', 'unknown', false, false, false)),
            array('GDPR_FRAMEWORK_VERSION', 'cookieconsent_status=allow', array('', 'unknown', false, false, false)),
            array('GDPR_FRAMEWORK_VERSION 1', 'cookieconsent_status=allow' . $set . 'yes', array('GDPR Framework', 'unknown', false, false, false)),
            array('COOKIEADMIN_VERSION', 'cookieadmin_consent={"accept":"true"}', array('CookieAdmin', 'allowed', true, true, true)),
            array('COOKIEADMIN_VERSION', 'cookieadmin_consent={"reject":"true"}' . $set . 'yes', array('CookieAdmin', 'refused', false, false, false)),
            array('COOKIEADMIN_VERSION', 'x=1' . $set . 'set', array('CookieAdmin', 'unknown', false, false, false)),
            array('CDP_COOKIES_VERSION', 'cdp_cookie_consent={"marketing":false}', array('Asesor de Cookies', 'refused', false, false, false)),
            array('COOKIEZ_VERSION', 'x=1', array('Cookiez', 'unknown', false, false, false)),
            // Banners that allow until somebody refuses, and keep nothing in the browser before that.
            array('WPCONSENT_VERSION', 'x=1' . $set . 'set', array('WPConsent', 'unknown', false, false, false), array('X-Cap-Type' => 'optin')),
            array('WPCONSENT_VERSION', 'x=1' . $set . 'set', array('WPConsent', 'allowed', false, true, true), array('X-Cap-Type' => 'optout')),
            array('WPCONSENT_VERSION', 'wpconsent_preferences={"marketing":false}', array('WPConsent', 'refused', false, false, false), array('X-Cap-Type' => 'optout')),
            array('CMPLZ_VERSION', 'x=1' . $set . 'set', array('Complianz', 'allowed', false, true, true), array('X-Cap-Type' => 'optout')),
            array('CMPLZ_VERSION', 'x=1' . $set . 'set', array('Complianz', 'unknown', false, false, false), array('X-Cap-Type' => 'optout', 'X-Cap-Here' => 'optin')),
            array('CLI_VERSION', 'x=1' . $set . 'set', array('CookieYes', 'unknown', false, false, false), array('X-Cap-Type' => 'optout')),
            array('SURECOOKIE_VERSION', 'x=1' . $set . 'set', array('SureCookie', 'unknown', false, false, false), array('X-Cap-Type' => 'optout')),
            array('SURECOOKIE_VERSION', 'surecookie_user_consent_old={"marketing":true}', array('SureCookie', 'unknown', false, false, false), array('X-Cap-Name' => 'surecookie_user_consent_new')),
            array('SURECOOKIE_VERSION', 'surecookie_user_consent_new={"marketing":true}', array('SureCookie', 'allowed', true, true, true), array('X-Cap-Name' => 'surecookie_user_consent_new')),
            array('Adapta_RGPD', 'hasConsent=true; hasConsents=ANLTCS SCLS', array('Adapta RGPD', 'allowed', true, true, true)),
            array('Adapta_RGPD', 'hasConsent=true; hasConsents=SCLS' . $set . 'yes', array('Adapta RGPD', 'refused', false, false, false)),
            array('Adapta_RGPD', 'x=1' . $set . 'yes', array('Adapta RGPD', 'unknown', false, false, false)),
            array('EU_COOKIES_BAR_VERSION', 'eu_cookies_bar=1799999999; eu_cookies_bar_block=', array('EU Cookies Bar', 'allowed', true, true, true)),
            array('EU_COOKIES_BAR_VERSION', 'eu_cookies_bar=1799999999; eu_cookies_bar_block=_ga; eu_cookies_bar_decline=1', array('EU Cookies Bar', 'refused', false, false, false)),
            array('SEOPRESS_VERSION', 'x=1', array('SEOPress', 'unknown', false, false, false)),
            array('SLIMSTAT_ANALYTICS_VERSION', 'slimstat_gdpr_consent=denied', array('SlimStat', 'refused', false, false, false)),
            // Its cookie has the name the owner gave it, and no other.
            array('King_Addons\\Cookie_Consent', 'ka_cookie_consent={"categories":["marketing"]}', array('King Addons', 'unknown', false, false, false)),
            array('King_Addons\\Cookie_Consent', 'kaxmine={"categories":["marketing"]}', array('King Addons', 'unknown', false, false, false)),
        ) as $case) {
            list($sign, $cookies, $expected) = $case;
            $answer = self::ask('/?cap_state=1', array('X-Cap-Sign' => $sign, 'Cookie' => $cookies) + ($case[3] ?? array()));
            self::assertSame(json_encode($expected), $answer['body'], $sign . ' ' . $cookies . ' ' . json_encode($case[3] ?? ''));
        }
    }

    /** On, and its banner off in its own settings: nobody is asked there, and another banner that is on is the one to follow. */
    public function testABannerSwitchedOffInItsOwnSettings(): void
    {
        file_put_contents(self::teller(), '<?php foreach (explode(" ", $_SERVER["HTTP_X_CAP_SIGN"] ?? "") as $sign) { if ($sign) { define($sign, "1"); } } define("GDPR_COOKIE_CONSENT_SETTINGS_FIELD", "cap_gdpr");
            ' . self::SWITCHES . '
            add_action("wp_loaded", static function () { if (isset($_GET["cap_state"])) { $c = "Prosper202\OrderAttribution\Capture\Consent"; wp_send_json(array($c::plugins(), $c::plugins(false), $c::allowed(), array_column(Prosper202\OrderAttribution\Admin\Health::checks(), "text", "title"), $c::state())); } });
            if (defined("CAP_ADDON")) { add_filter("wpconsent_get_option_enable_consent_banner", "__return_true"); add_filter("nsc_bar_filter_banner_is_active", "__return_true"); }
            if (defined("CAP_SLIMSTAT")) { class wp_slimstat { public static $settings = array("gdpr_enabled" => "on", "use_slimstat_banner" => "on"); } }
            if (!empty($_SERVER["HTTP_X_CAP_GROUPS"])) { eval("namespace DevOwl\\\\RealCookieBanner\\\\settings; class CookieGroup { public static function getInstance() { return new self(); } public function toJson() { return json_decode(stripslashes(\\$_SERVER[\'HTTP_X_CAP_GROUPS\'])); } }"); }');
        sleep(3); // PHP keeps a changed folder's old files for two seconds.
        $cookie = array('Cookie' => 'prosper202_visitor=' . str_repeat('a', 32) . '; prosper202_known=set');
        $ask = static function (string $signs, $isOff) use ($cookie): array {
            return json_decode(self::ask('/?cap_state=1', array('X-Cap-Sign' => $signs) + ($isOff ? array('X-Cap-Off' => $isOff) : array()) + $cookie)['body'], true);
        };
        $none = 'No consent banner plugin found';
        delete_option(Consent::WAITED); // What browsers told this store before.
        foreach (array(
            'RCB_FILE' => 'Real Cookie Banner', 'WPCONSENT_VERSION' => 'WPConsent', 'nsc_bar_plugin_configs' => 'Cookie Consent', 'GDPR_COOKIE_CONSENT_VERSION' => 'WP Cookie Consent', 'Adapta_RGPD' => 'Adapta RGPD',
            'EU_COOKIES_BAR_VERSION' => 'EU Cookies Bar', 'SEOPRESS_VERSION' => 'SEOPress', 'SLIMSTAT_ANALYTICS_VERSION' => 'SlimStat', 'King_Addons\\Cookie_Consent' => 'King Addons',
        ) as $sign => $name) {
            $silent = $name . ' is on, but shows no banner';
            $said = $ask($sign, false);
            self::assertSame(array(array($name), array(), false, false, false), array($said[0], $said[1], $said[2], isset($said[3][$silent]), isset($said[3][$none])), $name);
            $said = $ask($sign, '1');
            // Of those that do more than show a banner an owner may well want the rest alone.
            $isToldOf = !in_array($name, array('SEOPress', 'SlimStat', 'King Addons'), true);
            self::assertSame(array(array(), array($name), true, $isToldOf, !$isToldOf), array($said[0], $said[1], $said[2], isset($said[3][$silent]), isset($said[3][$none])), $name . ' is off');
            $said = $ask($sign . ' CMPLZ_VERSION', '1');
            self::assertSame(array(array('Complianz'), array($name), false, false), array($said[0], $said[1], $said[2], isset($said[3][$silent])), $name . ' is off and another on');
            self::assertArrayNotHasKey('More than one consent banner is on', $said[3]);
            // Nothing saved, or saved where a later version has it: one that is a banner and no more is waited for.
            self::assertSame($isToldOf ? array(array($name), array(), false) : array(array(), array($name), true), array_slice($ask($sign, 'unsaved'), 0, 3), $name . ', nothing saved');
        }
        // A paid add-on decides for each visitor.
        foreach (array('WPCONSENT_VERSION' => 'WPConsent', 'nsc_bar_plugin_configs' => 'Cookie Consent') as $sign => $name) {
            self::assertSame(array($name), $ask($sign . ' CAP_ADDON', '1')[0]);
        }
        // And SlimStat as it starts.
        self::assertSame(array('SlimStat'), $ask('SLIMSTAT_ANALYTICS_VERSION CAP_SLIMSTAT', '1')[0]);
        // A no to a banner that is off now counts on, a yes does not.
        foreach (array('no' => 'refused', 'yes' => 'unknown') as $answer => $state) {
            $cookie = array('Cookie' => 'hasConsent=' . ($answer === 'no' ? 'false' : 'true'));
            self::assertSame($state, json_decode(self::ask('/?cap_state=1', array('X-Cap-Sign' => 'Adapta_RGPD', 'X-Cap-Off' => '1') + $cookie)['body'], true)[4], $answer);
        }
        $said = $ask('CMPLZ_VERSION CLI_VERSION', false);
        self::assertSame(array('CookieYes', 'Complianz'), $said[0]);
        self::assertStringStartsWith('CookieYes and Complianz are on together. Prosper202 follows CookieYes,', $said[3]['More than one consent banner is on'] ?? '');

        // One that has nothing to agree to for ads asks, and nobody can say yes.
        $group = static function (string $name, int $id): array { return array('name' => $name, 'slug' => sanitize_title($name), 'isEssential' => false, 'items' => array(array('id' => $id, 'name' => 'X', 'uniqueName' => 'x'))); };
        foreach (array('[]' => array($group('Statistik', 3)), '[4]' => array($group('Statistik', 3), $group('Markedsføring', 4)), 'null' => null) as $ads => $groups) {
            $headers = array('X-Cap-Sign' => 'RCB_FILE') + ($groups === null ? array() : array('X-Cap-Groups' => (string) json_encode($groups)));
            self::assertSame($ads === '[]', isset(json_decode(self::ask('/?cap_state=1', $headers)['body'], true)[3]['Real Cookie Banner has nothing that stands for advertising']), $ads);
            self::assertStringContainsString('"ads":' . $ads, self::ask(self::page(), $headers)['body']);
        }
    }

    /** The page is the shop's. Where a banner plugin cannot be asked whether it is on, its answer is waited for. */
    public function testAFaultInABannerPluginCostsNoPage(): void
    {
        file_put_contents(self::teller(), '<?php $fault = $_SERVER["HTTP_X_CAP_FAULT"] ?? "";
            if ($fault === "changed") { final class SPDSGVOSettings {} }
            if ($fault === "services") { define("RCB_FILE", "1"); add_filter("pre_option_rcb-banner-active", "__return_true"); eval("namespace DevOwl\\\\RealCookieBanner\\\\settings; class CookieGroup { public static function getInstance() { throw new \\\\Error(\'cap\'); } }"); }
            if ($fault === "throws") { define("SURECOOKIE_VERSION", "1"); add_filter("surecookie_consent_cookie_name", static function () { throw new Error("cap"); }); }');
        sleep(3);
        foreach (array('' => '"banner":""', 'changed' => '"banner":"WP DSGVO Tools"', 'services' => '"ads":null', 'throws' => null) as $fault => $config) {
            $answer = self::ask(self::page() . '?gclid=' . self::id(), array('X-Cap-Fault' => $fault));
            self::assertSame(array(200, true), array($answer['status'], strpos($answer['body'], '</html>') !== false), $fault);
            self::assertSame($config !== null, strpos($answer['body'], 'prosper202-visit-js-after') !== false, $fault);
            $config === null || self::assertStringContainsString($config, $answer['body'], $fault);
            self::assertSame(array(), $fault === '' ? array() : $answer['cookies'], $fault);
        }
        // Nor does it keep anybody from signing in.
        require_once ABSPATH . 'wp-admin/includes/user.php';
        $name = 'cap' . bin2hex(random_bytes(6));
        $user = wp_insert_user(array('user_login' => $name, 'user_pass' => $name, 'user_email' => $name . '@example.test', 'role' => 'customer'));
        try {
            $answer = self::ask('/wp-login.php', array('X-Cap-Fault' => 'throws', 'Cookie' => 'wordpress_test_cookie=WP%20Cookie%20check; prosper202_visitor=' . str_repeat('a', 32)), 'POST', http_build_query(array('log' => $name, 'pwd' => $name, 'testcookie' => 1)));
            self::assertSame(array(302, true), array($answer['status'], strpos(implode("\n", $answer['lines']), 'wordpress_logged_in_') !== false));
        } finally {
            wp_delete_user($user);
        }
    }

    /** PHP cannot read Termly's answers. A yes that this browser gave to the banner before it says nothing of this one. */
    public function testAnOldYesIsNoAnswerToANewBanner(): void
    {
        global $wpdb;
        file_put_contents(self::teller(), '<?php if (!empty($_SERVER["HTTP_X_CAP_SIGN"])) { define($_SERVER["HTTP_X_CAP_SIGN"], "1"); }');
        sleep(3); // PHP keeps a changed folder's old files for two seconds.
        delete_option('prosper202_oa_banner_seen');
        $noted = static function () use ($wpdb) { return $wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name = 'prosper202_oa_banner_seen'"); };
        $headers = array('X-Cap-Sign' => 'TERMLY_FILE', 'Cookie' => 'prosper202_visitor=' . str_repeat('b', 32) . '; prosper202_known=yes');
        self::assertSame(200, self::ask(self::page() . '?gclid=' . self::id(), $headers)['status']);
        self::assertNull($noted());
        $report = 'prosper202_at=' . time() . '&prosper202_consent=yes&prosper202_tab=' . str_repeat('c', 32) . '&gclid=' . self::id();
        $answer = self::ask('/?wc-ajax=prosper202_visit', $headers + array('Content-Type' => 'application/x-www-form-urlencoded'), 'POST', $report);
        self::assertSame('{"prosper202":"stored"}', $answer['body']);
        self::assertSame('Termly', $noted(), 'the script reads Termly itself');
        delete_option('prosper202_oa_banner_seen');
    }

    public function testAClickIsSealedOverTheRouteAndNothingIsKept(): void
    {
        global $wpdb;
        $id = self::id();
        $count = static function () use ($wpdb) { return array($wpdb->get_var('SELECT COUNT(*) FROM ' . Schema::table('touches')), $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '%prosper202%'")); };
        $before = $count();
        $form = array('Content-Type' => 'application/x-www-form-urlencoded');
        $body = 'prosper202_at=' . (time() - 60) . '&prosper202_now=' . time() . '&prosper202_path=%2Fshop%2F&prosper202_ref=www.google.com&gclid=' . $id;
        $answer = self::ask('/?wc-ajax=prosper202_seal', $form, 'POST', $body);
        $said = json_decode($answer['body'], true);
        self::assertSame(array(200, array(), 'sealed', false), array($answer['status'], $answer['cookies'], $said['prosper202'], $said['free']));
        self::assertStringNotContainsString($id, $answer['body'] . base64_decode(strtr($said['click'], '-_', '+/')));
        $packet = Visitor::open('prosper202_sealed=' . $said['click']);
        self::assertSame(array($id, '/shop/', 'www.google.com'), array($packet['params']['gclid'], $packet['path'], $packet['referrer']));
        self::assertEqualsWithDelta(time() - 60, $packet['at'], 3);
        self::assertSame(422, self::ask('/?wc-ajax=prosper202_seal', $form, 'POST', 'color=red')['status']);
        self::assertSame(403, self::ask('/?wc-ajax=prosper202_seal', $form + array('Origin' => 'https://evil.example'), 'POST', $body)['status']);
        self::assertSame($before, $count());
        // Only what is waited for, where no plugin says it.
        delete_option(Consent::WAITED);
        self::ask('/?wc-ajax=prosper202_seal', $form, 'POST', $body . '&prosper202_banner=' . rawurlencode(Consent::GOOGLE));
        wp_cache_flush();
        self::assertSame(Consent::GOOGLE, get_option(Consent::WAITED)['for']);
        delete_option(Consent::WAITED);
    }

    private static function breaker(): string
    {
        return WPMU_PLUGIN_DIR . '/cap-broken-create.php';
    }

    private static function tableIsThere(): bool
    {
        global $wpdb;
        return $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like(Schema::table('labels')))) !== null;
    }

    public function testAMissingTableIsMadeAgainFromTheAdmin(): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare('DROP TABLE %i', Schema::table('labels')));
        self::ask('/shop/');
        self::assertFalse(self::tableIsThere(), 'a shopper\'s page is not the place for it');
        self::ask('/wp-admin/admin-ajax.php', array(), 'POST', 'action=nothing');
        self::assertFalse(self::tableIsThere());
        update_option(Background::PLACE, array('identity' => 999999999), false);
        self::ask('/wp-admin/');
        self::assertTrue(self::tableIsThere());
        wp_cache_flush();
        self::assertNotSame(array('identity' => 999999999), get_option(Background::PLACE), 'new tables count from 1 again');
    }

    public function testAFailedInstallIsTriedAgainOnlyFromTheAdmin(): void
    {
        file_put_contents(self::breaker(), '<?php add_filter("query", static function ($sql) { if (strpos($sql, "CREATE TABLE") === 0 && strpos($sql, "prosper202_labels")) { $GLOBALS["wpdb"]->suppress_errors(true); update_option("cap_broken_create", get_option("cap_broken_create", 0) + 1); return "NOT SQL"; } return $sql; });');
        global $wpdb;
        $wpdb->query($wpdb->prepare('DROP TABLE %i', Schema::table('labels')));
        update_option(Schema::OPTION, '1');
        $tries = static function () {
            wp_cache_flush();
            return (int) get_option('cap_broken_create', 0);
        };
        try {
            self::assertSame(200, self::ask('/shop/')['status']);
            $first = $tries();
            self::assertGreaterThan(0, $first, 'after an update a shopper\'s page may be the first');
            $page = self::ask('/shop/?gclid=' . self::id());
            self::ask('/shop/');
            self::assertSame(array($first, array()), array($tries(), $page['cookies']));
            self::assertStringNotContainsString('prosper202-visit', $page['body']);
            self::ask('/wp-admin/');
            self::assertGreaterThan($first, $tries());
        } finally {
            unlink(self::breaker());
            self::ask('/wp-admin/');
        }
        self::assertTrue(self::tableIsThere());
        wp_cache_flush();
        self::assertTrue(Schema::isCurrent());
    }

    public function testTheScriptIsInTheHeadAndTheSameForEverybody(): void
    {
        $answer = self::ask(self::page());
        $head = substr($answer['body'], 0, (int) strpos($answer['body'], '</head>'));
        self::assertSame(1, preg_match('~<script[^>]*id="prosper202-visit-js-after"[^>]*>(.*?)</script>~s', $head, $script), 'one script in the head');
        foreach (array('data-cfasync="false"', 'data-no-optimize="1"', 'data-no-defer="1"', 'nowprocket') as $attribute) {
            self::assertStringContainsString($attribute, $script[0]);
        }
        self::assertDoesNotMatchRegularExpression('/gtm/i', $script[1], 'the word by which optimisers find a tag manager to hold back');
        self::assertDoesNotMatchRegularExpression('/[0-9a-f]{32}|nonce/', $script[1], 'nothing of one visitor in a page that may be cached');
        self::assertDoesNotMatchRegularExpression('~^\s*//(?!# sourceURL)~m', $script[1]);
        // readme.txt says about 28 KB, and 9.5 KB as it travels.
        self::assertLessThan(28000, strlen($script[0]));
        self::assertLessThan(9500, strlen((string) gzencode($script[0])), 'as it travels');
        $again = self::ask(self::page(), array('Cookie' => 'prosper202_visitor=' . str_repeat('a', 32)));
        self::assertStringContainsString($script[0], $again['body']);
    }

    public function testTheRouteStoresAClick(): void
    {
        $id = self::id();
        $answer = self::post('gclid=' . $id . '&prosper202_consent=yes', array('Origin' => 'http://' . getenv('P202_STORE_HOST'), 'Sec-Fetch-Site' => 'same-origin'));
        self::assertSame(array(200, '{"prosper202":"stored"}'), array($answer['status'], $answer['body']));
        self::assertStringStartsWith('application/json', $answer['headers']['content-type']);
        self::assertStringContainsString('no-cache', $answer['headers']['cache-control']);
        self::assertStringStartsWith('yes;', $answer['cookies']['prosper202_known']);
        self::assertSame($id, self::stored($answer)[0]['click_id']);
    }

    /** Whatever a browser says its cookies are, no page and no log line suffers. */
    public function testCraftedCookies(): void
    {
        $log = WP_CONTENT_DIR . '/debug.log';
        $from = is_file($log) ? filesize($log) : 0;
        $sealed = 'prosper202_sealed%3D';
        foreach (array(
            str_repeat('a%26', 1100), rawurlencode(base64_encode(str_repeat('a&', 1100))), 'prosper202_at[a][b]%3D1', $sealed . str_repeat('A', 60), $sealed . str_repeat('!', 60), $sealed . 'AAAA', '%FF%FE%00', 'prosper202_at%3D' . time() . '%26gclid%3D%FF%FE',
            'prosper202_at%3D' . time() . '%26prosper202_path%3D%2525%2500%26utm_source%3Dx%26gclid%5B%5D%3D1',
        ) as $value) {
            foreach (array('prosper202_click=' . $value, 'prosper202_click[]=' . $value, 'prosper202_known=' . $value, 'prosper202_visitor=' . $value, 'CookieScriptConsent=' . $value) as $cookie) {
                self::assertSame(200, self::ask('/shop/', array('Cookie' => $cookie))['status'], $cookie);
            }
        }
        clearstatcache();
        $said = is_file($log) ? (string) file_get_contents($log, false, null, $from) : '';
        // WordPress looks for updates twice a day, in any request, and a test store cannot reach it.
        self::assertSame('', preg_replace('~^.* in \S+/wp-includes/update\.php on line \d+\n~m', '', $said));
    }

    public function testWhatTheRouteRefuses(): void
    {
        $id = self::id();
        $get = self::ask('/?wc-ajax=prosper202_visit&gclid=' . $id);
        self::assertSame(array(405, 'POST', array()), array($get['status'], $get['headers']['allow'] ?? '', $get['cookies']));
        foreach (array('prosper202_visit', 'prosper202_forget') as $action) {
            foreach (array(array('Origin' => 'https://evil.example'), array('Origin' => 'null'), array('Sec-Fetch-Site' => 'cross-site'), array('Sec-Fetch-Site' => 'same-site')) as $headers) {
                $answer = self::ask('/?wc-ajax=' . $action, $headers + array('Cookie' => 'prosper202_visitor=' . str_repeat('b', 32)), 'POST', 'prosper202_at=' . time() . '&gclid=' . $id);
                self::assertSame(array(403, array()), array($answer['status'], $answer['cookies']), json_encode($headers));
            }
        }
        self::assertSame(413, self::post('gclid=' . $id . '&x=' . str_repeat('a', 13000))['status']);
        self::assertSame(422, self::post('x=1')['status']);
        self::assertSame(array('{"prosper202":"not a visit"}', array()), array(self::post('gclid[]=1')['body'], self::post('gclid[]=1')['cookies']));
    }

    public function testTheHeldClickIsTakenByTheNextPage(): void
    {
        $id = self::id();
        $held = rawurlencode('prosper202_at=' . (time() - 300) . '&prosper202_path=%2Flanding%2F&gclid=' . $id . '&utm_campaign=a%26b+c');
        $answer = self::ask('/shop/', array('Cookie' => 'prosper202_click=' . $held));
        self::assertMatchesRegularExpression('/^(deleted|); expires=Thu, 01/', $answer['cookies']['prosper202_click'] ?? 'kept');
        $rows = self::stored($answer);
        self::assertSame(array($id, 'cookie', '/landing/', 'a&b c'), array($rows[0]['click_id'], $rows[0]['seen_by'], $rows[0]['landing_path'], $rows[0]['campaign']));
        self::assertStringContainsString('private', $answer['headers']['cache-control']);
    }

    public function testARefusalClearsTheCookies(): void
    {
        $visitor = bin2hex(random_bytes(16));
        $no = 'CookieScriptConsent=' . rawurlencode('{"action":"reject"}');
        $answer = self::ask('/shop/', array('Cookie' => 'prosper202_visitor=' . $visitor . '; prosper202_known=set; ' . $no));
        self::assertSame(array('prosper202_visitor', 'prosper202_known'), array_keys($answer['cookies']));
        $clicked = self::ask(self::page() . '?gclid=' . self::id(), array('Cookie' => $no));
        self::assertSame(array(), $clicked['cookies']);
    }
}
