<?php

declare(strict_types=1);

namespace Tests\Destinations;

use PHPUnit\Framework\TestCase;
use Prosper202\Destinations\VisitorIp;
use Prosper202\Destinations\VisitorUserAgent;
use Prosper202\InboundLog\InboundReplay;

/**
 * Whether a destination sends the visitor's address (its ip_address
 * setting), and which conversions carry the visitor's own browser.
 */
final class VisitorIpAndAgentTest extends TestCase
{
    /**
     * A platform reads its address field as the visitor's own, so the
     * address goes whole or not at all: a network address (a /24, a /48)
     * would name another visitor, and would pass LinkedIn's need for an
     * email or an address on a value that is not the visitor's.
     */
    public function testTheAddressIsSentWholeOrNotAtAllNeverCutToItsNetwork(): void
    {
        self::assertSame('198.51.100.23', VisitorIp::apply('198.51.100.23', VisitorIp::FULL));
        self::assertSame([VisitorIp::FULL, VisitorIp::NONE], VisitorIp::VALUES, 'no network-only choice');
        self::assertNull(VisitorIp::apply('198.51.100.23', VisitorIp::NONE));
        self::assertNull(VisitorIp::apply('198.51.100.23', 'truncated'), 'a network-only setting stored before sends no address');
        self::assertNull(VisitorIp::apply(null, VisitorIp::FULL));
        self::assertNull(VisitorIp::apply('', VisitorIp::FULL));
    }

    public function testASettingThatCannotBeReadSendsNoAddress(): void
    {
        self::assertSame(VisitorIp::FULL, VisitorIp::setting([]), 'a destination saved before the setting sends as it did');
        self::assertSame(VisitorIp::NONE, VisitorIp::setting(['ip_address' => 'none']));
        foreach (['', 'truncated', 'Truncated', 'masked', null, 1, ['none']] as $unread) {
            self::assertSame(VisitorIp::NONE, VisitorIp::setting(['ip_address' => $unread]), var_export($unread, true));
        }
    }

    public function testOnlyAPixelInTheVisitorsBrowserCarriesTheirBrowser(): void
    {
        $ua = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X)';
        self::assertSame($ua, VisitorUserAgent::of('pixel', '1', $ua));
        self::assertSame($ua, VisitorUserAgent::of('universal_pixel', 3, ' ' . $ua . ' '));
        self::assertSame($ua, VisitorUserAgent::of('legacy_pixel', '1', $ua), 'the old image pixel');
        $notTheVisitor = [
            ['postback', '2', 'Mozilla/5.0'],
            ['legacy_pixel', '2', 'Mozilla/5.0'],
            ['api', '0', 'p202-cli/1.9'],
            ['subid_upload', '0', 'subid-upload'],
            ['pixel', '1', InboundReplay::USER_AGENT],
            ['pixel', '2', 'Mozilla/5.0'],
            ['pixel', '1', ''],
            ['pixel', '1', "Mozilla/5.0\r\nX-Injected: 1"],
            ['pixel', '1', str_repeat('a', 513)],
            ['pixel', 'one', 'Mozilla/5.0'],
            [null, '1', 'Mozilla/5.0'],
            ['', '1', 'Mozilla/5.0'],
            ['pixel', null, 'Mozilla/5.0'],
            ['pixel', '1', null],
        ];
        foreach ($notTheVisitor as [$source, $type, $agent]) {
            self::assertNull(VisitorUserAgent::of($source, $type, $agent), var_export([$source, $type, $agent], true));
        }
    }
}
