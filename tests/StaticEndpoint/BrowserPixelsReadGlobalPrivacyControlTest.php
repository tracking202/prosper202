<?php

declare(strict_types=1);

namespace Tests\StaticEndpoint;

use PHPUnit\Framework\TestCase;

/**
 * Every conversion endpoint a visitor's browser loads turns Global Privacy
 * Control into its refusal before anything reads the request: before the
 * inbound log keeps it (a replay from the log reads what was kept) and
 * before any reader of $_GET, so a reader added later reads it too.
 * GlobalPrivacyControlOnPixelsServedIntegrationTest runs each one.
 */
final class BrowserPixelsReadGlobalPrivacyControlTest extends TestCase
{
    private const REWRITE = '$_GET = \\Prosper202\\Identity\\RequestSignals::withGlobalPrivacyControl($_GET, $_SERVER);';

    /** The endpoints that log an inbound request, and whether a browser loads them. */
    private const ENDPOINTS = [
        'px' => true,
        'upx' => true,
        'gpx' => true,
        // Server to server: a network's server sends no visitor's browser header.
        'pb' => false,
        'gpb' => false,
    ];

    public function testEveryInboundEndpointIsListed(): void
    {
        $found = [];
        foreach (glob(dirname(__DIR__, 2) . '/tracking202/static/*.php') ?: [] as $file) {
            if (preg_match("/p202InboundLogWatch\\(\\\$db, '([a-z]+)'\\)/", (string) file_get_contents($file), $m) === 1) {
                $found[] = $m[1];
            }
        }
        sort($found);
        $listed = array_keys(self::ENDPOINTS);
        sort($listed);
        self::assertSame($listed, $found, 'a new pixel or postback says whether a browser loads it');
    }

    public function testABrowserPixelRewritesTheRequestFirst(): void
    {
        foreach (self::ENDPOINTS as $endpoint => $browser) {
            $source = (string) file_get_contents(dirname(__DIR__, 2) . "/tracking202/static/$endpoint.php");
            if (!$browser) {
                self::assertStringNotContainsString('withGlobalPrivacyControl', $source, "$endpoint.php");
                continue;
            }
            self::assertSame(1, substr_count($source, self::REWRITE), "$endpoint.php rewrites the request once");
            $at = strpos($source, self::REWRITE);
            self::assertLessThan(strpos($source, 'p202InboundLogWatch('), $at, "$endpoint.php: before the inbound log keeps it");
            self::assertSame($at, strpos($source, '$_GET'), "$endpoint.php: nothing reads \$_GET before it");
        }
    }
}
