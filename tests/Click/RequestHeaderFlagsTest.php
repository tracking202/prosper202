<?php

declare(strict_types=1);

namespace Tests\Click;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\ClickRecordBuilder;
use Prosper202\Click\RequestHeaderFlags as F;

/**
 * What a click's request headers are stored as (202_click_request_flags), and
 * that every script recording a new click passes its own entry point.
 */
final class RequestHeaderFlagsTest extends TestCase
{
    private const F = '\\Prosper202\\Click\\RequestHeaderFlags::';
    /**
     * script => the entry it passes. A landing page's recorder is pt.php's
     * too, and a tracking template's hit is not the page's request.
     *
     * @var array<string, string>
     */
    private const ENTRY_POINTS = [
        'tracking202/redirect/dl.php' => self::F . 'ENTRY_DIRECT_LINK',
        'tracking202/redirect/rtr.php' => self::F . 'ENTRY_REDIRECTOR',
        'tracking202/static/record_simple.php' => '($ptTemplateHit ?? false) === true ? ' . self::F
            . 'ENTRY_PARALLEL_TEMPLATE : ' . self::F . 'ENTRY_LANDING_SIMPLE',
        'tracking202/static/record_adv.php' => '($ptTemplateHit ?? false) === true ? ' . self::F
            . 'ENTRY_PARALLEL_TEMPLATE : ' . self::F . 'ENTRY_LANDING_ADVANCED',
    ];

    public function testAChromeNavigationOverHttps(): void
    {
        $flags = F::fromServer([
            'SERVER_PROTOCOL' => 'HTTP/2.0',
            'HTTP_SEC_FETCH_DEST' => 'document',
            'HTTP_SEC_FETCH_MODE' => 'navigate',
            'HTTP_SEC_FETCH_SITE' => 'cross-site',
            'HTTP_SEC_FETCH_USER' => '?1',
            'HTTP_SEC_CH_UA' => '"Chromium";v="142", "Google Chrome";v="142", "Not_A Brand";v="99"',
            'HTTP_SEC_CH_UA_MOBILE' => '?0',
            'HTTP_SEC_CH_UA_PLATFORM' => '"Windows"',
            'HTTP_ACCEPT_LANGUAGE' => 'en-US,en;q=0.9',
            'HTTP_USER_AGENT' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko)'
                . ' Chrome/142.0.0.0 Safari/537.36',
        ], F::ENTRY_DIRECT_LINK, true);

        self::assertSame(F::ENTRY_DIRECT_LINK, $flags->entry);
        self::assertSame(20, $flags->httpVersion);
        self::assertSame([1, 1, 4, 1], [$flags->fetchDest, $flags->fetchMode, $flags->fetchSite, $flags->chPlatform]);
        self::assertSame(142, $flags->chromeMajor);
        self::assertSame(
            F::HTTPS | F::FETCH_USER | F::CH_UA | F::CH_UA_CHROMIUM | F::CH_UA_MOBILE_SENT | F::ACCEPT_LANGUAGE,
            $flags->flags
        );
        self::assertFalse($flags->has(F::CH_UA_MOBILE));
        self::assertNull($flags->requestedWith);
    }

    public function testABareScriptSendsNothing(): void
    {
        $flags = F::fromServer(['SERVER_PROTOCOL' => 'HTTP/1.1', 'HTTP_USER_AGENT' => 'python-requests/2.32.3'], F::ENTRY_REDIRECTOR, false);

        self::assertSame(11, $flags->httpVersion);
        self::assertSame([0, 0, 0, 0, 0, 0], [
            $flags->fetchDest, $flags->fetchMode, $flags->fetchSite, $flags->chPlatform, $flags->chromeMajor, $flags->flags,
        ]);
        self::assertNull($flags->requestedWith);
    }

    public function testAnUnknownValueIsOtherAndAnUnknownVersionIsZero(): void
    {
        $flags = F::fromServer([
            'SERVER_PROTOCOL' => 'HTTP/0.9',
            'HTTP_SEC_FETCH_DEST' => 'video',
            'HTTP_SEC_FETCH_MODE' => 'NAVIGATE',
            'HTTP_SEC_FETCH_SITE' => 'elsewhere',
            'HTTP_SEC_CH_UA_PLATFORM' => '"Haiku"',
        ], F::ENTRY_LANDING_SIMPLE, true);

        self::assertSame(0, $flags->httpVersion);
        self::assertSame([F::OTHER, 1, F::OTHER, F::OTHER], [$flags->fetchDest, $flags->fetchMode, $flags->fetchSite, $flags->chPlatform]);
    }

    public function testPlatformHints(): void
    {
        foreach (['"macOS"' => 2, '"Android"' => 4, '"Chrome OS"' => 6, '""' => 8, '"Unknown"' => 8, 'Linux' => 3] as $sent => $code) {
            $flags = F::fromServer(['HTTP_SEC_CH_UA_PLATFORM' => $sent], F::ENTRY_DIRECT_LINK, true);
            self::assertSame($code, $flags->chPlatform, $sent);
        }
    }

    public function testAMobileHintAndAnotherBrand(): void
    {
        $flags = F::fromServer([
            'HTTP_SEC_CH_UA' => '"Brave";v="1"',
            'HTTP_SEC_CH_UA_MOBILE' => '?1',
            'HTTP_ACCEPT_LANGUAGE' => '',
        ], F::ENTRY_DIRECT_LINK, true);

        self::assertTrue($flags->has(F::CH_UA));
        self::assertFalse($flags->has(F::CH_UA_CHROMIUM));
        self::assertTrue($flags->has(F::CH_UA_MOBILE_SENT | F::CH_UA_MOBILE));
        self::assertFalse($flags->has(F::ACCEPT_LANGUAGE), 'an empty Accept-Language is none');
    }

    public function testOnlyABrandInTheListIdentifiesChromium(): void
    {
        $cases = [
            '"Example";v="1";note="Chromium"' => false,
            '"Example";v="Chromium", "Other";v="2"' => false,
            '"Example";note="a, \"Chromium\""' => false,
            '"Not Chromium";v="1"' => false,
            '"Chromium"extra' => false,
            '"Example";note="a, b", "Chromium";v="130"' => true,
            '"Example";v="1","Chromium"' => true,
            "\"Example\";v=\"1\",\t\"chromium\";v=\"130\"" => true,
        ];
        foreach ($cases as $sent => $chromium) {
            $flags = F::fromServer(['HTTP_SEC_CH_UA' => $sent], F::ENTRY_DIRECT_LINK, false);
            self::assertTrue($flags->has(F::CH_UA), $sent);
            self::assertSame($chromium, $flags->has(F::CH_UA_CHROMIUM), $sent);
        }
    }

    public function testRequestedWith(): void
    {
        $cases = [
            'com.facebook.katana' => ['com.facebook.katana', 0],
            'com.Shop2.reader_3' => ['com.Shop2.reader_3', 0],
            'client.12345' => [null, F::REQUESTED_WITH_OTHER],
            'com.3rd.app' => [null, F::REQUESTED_WITH_OTHER],
            'com.app._helper' => [null, F::REQUESTED_WITH_OTHER],
            'com..app' => [null, F::REQUESTED_WITH_OTHER],
            'XMLHttpRequest' => [null, F::REQUESTED_WITH_XHR],
            'xmlhttprequest' => [null, F::REQUESTED_WITH_XHR],
            'nonsense value' => [null, F::REQUESTED_WITH_OTHER],
            'com' => [null, F::REQUESTED_WITH_OTHER],
            'com.' . str_repeat('a', F::PACKAGE_CHARS) => [null, F::REQUESTED_WITH_OTHER],
            "com.app'; DROP" => [null, F::REQUESTED_WITH_OTHER],
            '' => [null, 0],
        ];
        foreach ($cases as $sent => [$package, $flag]) {
            $flags = F::fromServer(['HTTP_X_REQUESTED_WITH' => $sent], F::ENTRY_DIRECT_LINK, false);
            self::assertSame($package, $flags->requestedWith, (string) $sent);
            self::assertSame($flag, $flags->flags, (string) $sent);
        }
    }

    public function testChromeMajorComesOnlyFromAChromiumUserAgent(): void
    {
        $agents = [
            'Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/141.0.7390.122 Mobile Safari/537.36' => 141,
            'Mozilla/5.0 (X11; Linux x86_64) HeadlessChrome/120.0.0.0 Safari/537.36' => 0,
            'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 CriOS/142.0.0.0 Mobile/15E148' => 0,
            'Mozilla/5.0 (Windows NT 10.0; rv:145.0) Gecko/20100101 Firefox/145.0' => 0,
            'Mozilla/5.0 Chromium/99.0.1 Safari/537.36' => 99,
        ];
        foreach ($agents as $agent => $major) {
            self::assertSame($major, F::fromServer(['HTTP_USER_AGENT' => $agent], F::ENTRY_DIRECT_LINK, true)->chromeMajor, $agent);
        }
    }

    public function testANonStringHeaderIsAbsent(): void
    {
        $flags = F::fromServer(['HTTP_SEC_FETCH_DEST' => ['document'], 'SERVER_PROTOCOL' => 2], F::ENTRY_DIRECT_LINK, false);

        self::assertSame([0, 0], [$flags->fetchDest, $flags->httpVersion]);
    }

    public function testAnEntryPointMustBeOneOfTheFive(): void
    {
        self::assertSame(F::ENTRY_PARALLEL_TEMPLATE, F::fromServer([], F::ENTRY_PARALLEL_TEMPLATE, false)->entry);
        foreach ([0, 6] as $entry) {
            try {
                F::fromServer([], $entry, false);
                self::fail("entry $entry was taken");
            } catch (\InvalidArgumentException) {
                // refused
            }
        }
    }

    public function testTheBuilderCarriesTheFlagsToTheRecord(): void
    {
        $mysql = ['user_id' => '1', 'click_time' => '1700000000'];
        $flags = F::fromServer([], F::ENTRY_DIRECT_LINK, true);

        self::assertSame($flags, ClickRecordBuilder::fromLegacyArray($mysql, 1, null, $flags)->requestFlags);
        self::assertNull(ClickRecordBuilder::fromLegacyArray($mysql, 1)->requestFlags);
        $redirector = ['rotator_id' => '1', 'rule_id' => '1', 'rule_redirect_id' => '1'] + $mysql;
        self::assertSame($flags, ClickRecordBuilder::forRedirector($redirector, 1, null, true, $flags)->requestFlags);
    }

    public function testEveryNewClickScriptPassesItsOwnEntryPoint(): void
    {
        $root = dirname(__DIR__, 2);
        foreach (self::ENTRY_POINTS as $script => $entry) {
            $source = (string) file_get_contents($root . '/' . $script);
            self::assertSame(
                1,
                substr_count($source, 'RequestHeaderFlags::forRequest('),
                "$script takes its request's headers once, for the click it records"
            );
            self::assertStringContainsString(
                (string) preg_replace('/\s+/', '', "RequestHeaderFlags::forRequest($entry)"),
                (string) preg_replace('/\s+/', '', $source),
                $script
            );
        }
    }
}
