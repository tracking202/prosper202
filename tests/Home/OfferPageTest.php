<?php

declare(strict_types=1);

namespace Tests\Home;

use PHPUnit\Framework\TestCase;
use Prosper202\Home\OfferPage;
use Prosper202\Home\OfferPanel;
use Tests\Support\SourceScan;

/** The ads host's page read as plain offers, and drawn with nothing of its markup. */
final class OfferPageTest extends TestCase
{
    private const HOST = 'https://ads.example.com';

    private static function card(string $key, string $parts = '', string $class = 'card'): string
    {
        return '<div class="' . $class . '" data-variant="' . $key . '">' . ($parts !== '' ? $parts
            : '<div class="text"><p class="tag"><b>Ad</b>From us</p><p class="l1">Title ' . $key . '</p><p class="l2">Line</p></div>'
                . '<a class="cta" href="/prosper202-home/go/' . $key . '/none">Go</a>') . '</div>';
    }

    /** @return list<string> */
    private static function keys(string $html): array
    {
        return array_column(OfferPage::read($html, self::HOST), 'key');
    }

    public function testACardIsReadAsPlainText(): void
    {
        $html = '<!DOCTYPE html><html><head><meta charset="utf-8"><style>.card{}</style></head><body>'
            . self::card('pro', '<p class="tag"><b>Ad</b>From the  Prosper202 team</p><p class="l1">Pro — “more” &amp; better' . "\n"
                . '<img src=x onerror=alert(1)></p><p class="l2">$594 <em>a year</em></p><a class="btn cta" href="/go/pro">Start</a>')
            . "<script>var ROTATION = ['pro'];</script></body></html>";

        self::assertSame([[
            'key' => 'pro', 'from' => 'From the Prosper202 team', 'title' => 'Pro — “more” & better', 'text' => '$594 a year',
            'button' => 'Start', 'url' => 'https://ads.example.com/go/pro',
        ]], OfferPage::read($html, self::HOST));
    }

    public function testOnlyTheOffersThePageRunsAreRead(): void
    {
        $cards = self::card('one') . self::card('two') . self::card('three');
        self::assertSame(['one', 'two', 'three'], self::keys($cards), 'a page that names none runs them all');
        self::assertSame(['one', 'three'], self::keys($cards . '<script>var ROTATION = ["three", "one"];</script>'));
        self::assertSame([], self::keys($cards . '<script>var ROTATION = [];</script>'));
        self::assertSame([], self::keys('<html><body><p>Nothing today.</p></body></html>'));
        self::assertSame([], self::keys(''));
    }

    public function testACardThatCannotBeShownIsLeftOutAndTheRestAreKept(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'offers');
        self::assertIsString($log);
        $before = ini_set('error_log', $log);
        try {
            $keys = self::keys(
                self::card('untitled', '<a class="cta" href="/go">Go</a>')
                . self::card('nowhere', '<p class="l1">T</p><p>no button</p>')
                . self::card('script', '<p class="l1">T</p><a class="cta" href="javascript:alert(1)">Go</a>')
                . self::card('Odd Name!')
                . self::card('other', '', 'panel')
                . self::card('good') . self::card('good')
            );
        } finally {
            ini_set('error_log', (string) $before);
            $logged = (string) file_get_contents($log);
            unlink($log);
        }
        self::assertSame(['good'], $keys);
        foreach (['"untitled"', '"nowhere"', '"script"', 'not a plain one'] as $named) {
            self::assertStringContainsString($named, $logged);
        }
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function addresses(): iterable
    {
        yield 'a path' => ['/go/pro/none', self::HOST . '/go/pro/none'];
        yield 'an address' => ['https://prosper202.com/pro?a=1#b', 'https://prosper202.com/pro?a=1#b'];
        yield 'no TLS' => ['http://prosper202.com/', null];
        yield 'another host by //' => ['//evil.example/', null];
        yield 'another host by /\\' => ['/\\evil.example/', null];
        yield 'a script' => ['javascript:alert(1)', null];
        yield 'a user before the host' => ['https://prosper202.com@evil.example/', null];
        yield 'a quote' => ['https://prosper202.com/"x', null];
        yield 'a line break' => ["https://prosper202.com/\nx", null];
        yield 'relative' => ['go/pro', null];
        yield 'nothing' => ['', null];
        yield 'too long' => ['/' . str_repeat('a', 500), null];
    }

    /** @dataProvider addresses */
    public function testALinkIsHttpsOrNothing(string $href, ?string $address): void
    {
        self::assertSame($address, OfferPage::address($href, self::HOST));
    }

    public function testThePanelEscapesEveryValueAndSaysItIsAnAd(): void
    {
        self::assertSame('', OfferPanel::html(null, '/', 't'));
        $x = '"><script>x</script>';
        $html = OfferPanel::html(
            ['key' => "k$x", 'from' => "f$x", 'title' => "t$x", 'text' => "l$x", 'button' => "b$x", 'url' => "https://a.example/$x"],
            "/b$x/",
            "s$x"
        );
        self::assertStringNotContainsString('<script', $html);
        foreach (['k', 'f', 't', 'l', 'b', 's'] as $value) {
            self::assertStringContainsString($value . '&quot;&gt;&lt;script&gt;', $html);
        }
        self::assertStringContainsString('>Ad</span>', $html);
        self::assertStringNotContainsString('<img', $html);
    }

    /** The logo and the offers were frames from the ads host on every signed-in page and on Home. */
    public function testNoServedPageScriptOrStylesheetFramesOrLoadsTheAdsHost(): void
    {
        $named = [];
        foreach (SourceScan::phpFiles() as $file => $source) {
            if (preg_match('/TRACKING202_ADS_URL|\bads\.(?:prosper202|tracking202)\.com/', (string) php_strip_whitespace(SourceScan::repoRoot() . '/' . $file)) === 1) {
                $named[] = $file;
            }
        }
        foreach (array_merge(glob(SourceScan::repoRoot() . '/202-js/*.js') ?: [], glob(SourceScan::repoRoot() . '/202-css/*.css') ?: []) as $path) {
            if (preg_match('/\bads\.(?:prosper202|tracking202)\.com/', (string) file_get_contents($path)) === 1) {
                $named[] = basename($path);
            }
        }
        sort($named);
        self::assertSame([
            '202-account/ajax/home-offer.php', // hands it to HomeOffers::refresh()
            '202-config/Privacy/OutboundFlows.php', // says so
            '202-config/connect.php', // defines it
            'phpstan-legacy-stubs.php',
        ], $named);
    }
}
