<?php

use PHPUnit\Framework\TestCase;
use Prosper202\OrderAttribution\Capture\Visit;
use Prosper202\OrderAttribution\Capture\Visitor;

final class CaptureVisitorTest extends TestCase
{
    public function testTheAgeOfAClickComesFromTheBrowsersOwnClock(): void
    {
        $now = time();
        $tenDaysFast = $now + 864000;
        $packet = Visitor::open('prosper202_at=' . ($tenDaysFast - 600) . '&prosper202_now=' . $tenDaysFast . '&gclid=Ab');
        self::assertEqualsWithDelta($now - 600, $packet['at'], 2);
        self::assertSame(array('gclid' => 'Ab'), $packet['params']);
    }

    public function testAClickIsNeverInTheFuture(): void
    {
        $packet = Visitor::open('prosper202_at=' . (time() + 5000) . '&gclid=Ab');
        self::assertEqualsWithDelta(time(), $packet['at'], 2);
    }

    public function testHostilePackets(): void
    {
        foreach (array('', 'gclid=x', 'prosper202_at=&gclid=x', 'prosper202_at[]=1&gclid=x', 'prosper202_at=-5&gclid=x', 'prosper202_at=1e9&gclid=x', 'prosper202_at=' . (time() - 8 * 86400) . '&gclid=x') as $text) {
            self::assertNull(Visitor::open($text), $text);
        }
        $packet = Visitor::open('prosper202_at=' . time() . '&prosper202_path[]=a&prosper202_ref[x]=b&prosper202_tab=ZZ&prosper202_consent[]=yes&gclid[]=x');
        self::assertSame(array('', '', '', ''), array($packet['path'], $packet['referrer'], $packet['tab'], $packet['consent']));
        self::assertSame(array(), $packet['params']);
    }

    public function testPrograms(): void
    {
        foreach (array('', 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', 'AdsBot-Google (+http://www.google.com/adsbot.html)', 'facebookexternalhit/1.1', 'meta-externalagent/1.1', 'Mozilla/5.0 (compatible; bingbot/2.0)', 'Mozilla/5.0 ... Chrome/140 Mobile Safari/537.36 (compatible; Google-InspectionTool/1.0; bot)', 'WhatsApp/2.23', 'Pinterestbot/1.0', 'Bytespider', 'curl/8.5.0', 'Wget/1.21.4', 'python-requests/2.32.3', 'Python-urllib/3.12', 'Go-http-client/2.0', 'Java/17.0.2', 'okhttp/4.12.0', 'Mozilla/5.0 (compatible; Google-InspectionTool/1.0;)', 'GoogleOther', 'Apache-HttpClient/4.5 (Java/11)', 'node-fetch/1.0 (+https://github.com/bitinn/node-fetch)', 'axios/1.7', 'WordPress/6.6; https://shop.example', 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; ChatGPT-User/1.0; +https://openai.com/bot)', 'PostmanRuntime/7.4') as $agent) {
            self::assertTrue(Visit::isBot($agent), $agent);
        }
        $headless = str_replace(' Chrome/', ' HeadlessChrome/', CaptureClickParamsTest::CHROME); // No sign of a program by itself: ours are counted the same with a window and without.
        self::assertStringContainsString('Headless', $headless);
        foreach (array($headless, CaptureClickParamsTest::CHROME, CaptureClickParamsTest::IPHONE, 'Mozilla/5.0 (Linux; Android 11; CUBOT KING KONG 5) Chrome/120.0 Mobile Safari/537.36', 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0) AppleWebKit/605.1.15 [FBAN/FBIOS;FBAV/440.0]', 'Mozilla/5.0 (Linux; Android 14) Chrome/130 Mobile Safari/537.36 Instagram 300.0', 'Mozilla/5.0 (Linux; Android 14; wv) Chrome/130 Mobile Safari/537.36 [Pinterest/Android]', 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) GSA/330.0 Mobile/15E148 Safari/604.1') as $agent) {
            self::assertFalse(Visit::isBot($agent), $agent);
        }
    }
}
