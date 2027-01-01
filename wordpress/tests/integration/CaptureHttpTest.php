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
        update_option(Consent::SEEN, array('none' => time()));
    }

    protected function tearDown(): void
    {
        Settings::save($this->settings);
        update_option(Consent::SEEN, array('none' => time()));
        foreach (array('woocommerce_cart_redirect_after_add', 'cap_broken_create') as $option) {
            delete_option($option);
        }
        if (is_file(self::breaker())) {
            unlink(self::breaker());
        }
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
        $id = self::id();
        $answer = self::ask('/?post_type=product&p=' . $post->ID . '&gclid=' . $id, array('Sec-Fetch-Dest' => 'document', 'Sec-Fetch-Mode' => 'navigate'));
        self::assertSame(301, $answer['status']);
        self::assertSame($id, self::stored($answer)[0]['click_id']);
    }

    /** With "redirect to the cart page after adding", an add-to-cart link in an ad never becomes a page. */
    public function testAnAdThatAddsToTheCart(): void
    {
        $post = get_page_by_path('blue-mug', OBJECT, 'product');
        if (!$post) {
            self::markTestSkipped('the store has no blue mug');
        }
        update_option('woocommerce_cart_redirect_after_add', 'yes');
        $id = self::id();
        $answer = self::ask('/?add-to-cart=' . $post->ID . '&gclid=' . $id);
        self::assertSame(array(302, wc_get_cart_url()), array($answer['status'], $answer['headers']['location']));
        self::assertSame($id, self::stored($answer)[0]['click_id']);

        update_option(Consent::SEEN, array('banner' => 'OneTrust', 'at' => time()));
        $answer = self::ask('/?add-to-cart=' . $post->ID . '&gclid=' . $id, array('Referer' => 'https://www.google.com/'));
        list($to, $packet) = explode('#prosper202-', $answer['headers']['location'] . '#prosper202-');
        self::assertSame(array(302, wc_get_cart_url(), array()), array($answer['status'], $to, $answer['cookies']));
        $held = Visitor::open(base64_decode(strtr($packet, '-_', '+/')));
        self::assertSame(array($id, 'www.google.com', '/'), array($held['params']['gclid'], $held['referrer'], $held['path']));
        self::assertMatchesRegularExpression('/private|no-store/', $answer['headers']['cache-control'] ?? '', 'nobody else is sent there');
    }

    public function testOnAnotherNameOfTheStoreNothingIsStored(): void
    {
        $answer = self::ask(self::page() . '?gclid=' . self::id(), array('Host' => 'www.' . getenv('P202_STORE_HOST')));
        self::assertSame(array(301, array()), array($answer['status'], $answer['cookies']));
        self::assertStringContainsString('gclid=', $answer['headers']['location']);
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
        self::assertDoesNotMatchRegularExpression('/[0-9a-f]{32}|nonce/', $script[1], 'nothing of one visitor in a page that may be cached');
        self::assertDoesNotMatchRegularExpression('~^\s*//(?!# sourceURL)~m', $script[1]);
        self::assertLessThan(18500, strlen($script[0]));
        self::assertLessThan(6500, strlen((string) gzencode($script[0])), 'as it travels');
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
        $held = rtrim(strtr(base64_encode('prosper202_at=' . (time() - 300) . '&prosper202_path=%2Flanding%2F&gclid=' . $id), '+/', '-_'), '=');
        $answer = self::ask('/shop/', array('Cookie' => 'prosper202_click=' . $held));
        self::assertMatchesRegularExpression('/^(deleted|); expires=Thu, 01/', $answer['cookies']['prosper202_click'] ?? 'kept');
        $rows = self::stored($answer);
        self::assertSame(array($id, 'cookie', '/landing/'), array($rows[0]['click_id'], $rows[0]['seen_by'], $rows[0]['landing_path']));
        self::assertStringContainsString('private', $answer['headers']['cache-control']);
    }

    public function testARefusalClearsTheCookies(): void
    {
        $visitor = bin2hex(random_bytes(16));
        $answer = self::ask('/shop/', array('Cookie' => 'prosper202_visitor=' . $visitor . '; prosper202_known=yes; cookieyes-consent=action:yes,advertisement:no'));
        self::assertSame(array('prosper202_visitor', 'prosper202_known'), array_keys($answer['cookies']));
        $clicked = self::ask(self::page() . '?gclid=' . self::id(), array('Cookie' => 'cookieyes-consent=action:yes,advertisement:no'));
        self::assertSame(array(), $clicked['cookies']);
    }
}
