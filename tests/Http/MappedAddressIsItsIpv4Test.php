<?php

declare(strict_types=1);

namespace Tests\Http;

use Api\V3\Support\ReportFilter;
use PHPUnit\Framework\TestCase;
use Prosper202\Http\IpAddressText;
use Prosper202\Http\StoredVisitorIp;
use Prosper202\Http\TrustedProxies;
use Prosper202\Http\VisitorIp;
use Prosper202\Rotator\IpCriterion;

/**
 * An IPv4 visitor that a dual-stack listener reports as `::ffff:a.b.c.d` is
 * read as `a.b.c.d` where the visitor's address is first read (VisitorIp),
 * so every consumer sees one form (documentation/invariants/click.md
 * CLICK-22), and the readers of a stored or typed address accept both.
 * The server-side halves (sign-in, repeat check, the rung) are
 * MappedAddressIsOneAddressIntegrationTest's.
 */
final class MappedAddressIsItsIpv4Test extends TestCase
{
    public function testEveryMappedAddressIsReadAsItsIpv4(): void
    {
        // Every first byte, and the edges of the others: the IPv4 bytes are copied, never read.
        for ($a = 0; $a < 256; $a++) {
            foreach ([[0, 0, 0], [255, 255, 255], [1, 2, 3], [$a, 255 - $a, $a]] as [$b, $c, $d]) {
                $v4 = "$a.$b.$c.$d";
                self::assertSame($v4, IpAddressText::canonical("::ffff:$v4"));
                self::assertSame($v4, IpAddressText::canonical('::FFFF:' . bin2hex(chr($a) . chr($b)) . ':' . bin2hex(chr($c) . chr($d))));
                self::assertSame($v4, IpAddressText::canonical($v4));
                self::assertSame([$v4, "::ffff:$v4"], IpAddressText::forms("::ffff:$v4"));
                self::assertSame($v4, VisitorIp::fromServer(['REMOTE_ADDR' => "::ffff:$v4"], TrustedProxies::none()));
            }
        }
        // Not mapped: kept as IPv6.
        foreach (['::198.51.100.9', '::ffff:0:198.51.100.9', '64:ff9b::198.51.100.9', '2001:db8::1', '::1', '::'] as $v6) {
            self::assertSame((string) inet_ntop((string) inet_pton($v6)), IpAddressText::canonical($v6), $v6);
            self::assertCount(1, IpAddressText::forms($v6), $v6);
        }
        self::assertSame('', IpAddressText::canonical('::ffff:198.51.100'));
        self::assertSame([], IpAddressText::forms('nothing'));
    }

    public function testAHopNamedByAListedProxyIsReadAsItsIpv4(): void
    {
        $proxy = TrustedProxies::parse('10.0.0.0/8');
        self::assertSame('198.51.100.9', VisitorIp::fromServer(['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '::ffff:198.51.100.9'], $proxy));
        self::assertSame('198.51.100.9', VisitorIp::fromServer(['REMOTE_ADDR' => '10.0.0.1', 'HTTP_FORWARDED' => 'for="[::ffff:198.51.100.9]"'], $proxy));
        // The proxy itself reported mapped is the listed proxy.
        self::assertSame('198.51.100.9', VisitorIp::fromServer(['REMOTE_ADDR' => '::ffff:10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '198.51.100.9'], $proxy));
    }

    public function testAProxyListedInEitherFormIsTrustedInEitherAndNoWiderIpv6EntryTakesInIpv4(): void
    {
        foreach (['10.0.0.0/8', '::ffff:10.0.0.0/104', '::ffff:10.0.0.1'] as $listing) {
            $proxies = TrustedProxies::parse($listing);
            self::assertTrue($proxies->trusts('10.0.0.1'), $listing);
            self::assertTrue($proxies->trusts('::ffff:10.0.0.1'), $listing);
            self::assertFalse($proxies->trusts('11.0.0.1'), $listing);
        }
        foreach (['::/1', '::/80', '::ffff:0:0/95'] as $wide) {
            self::assertFalse(TrustedProxies::parse($wide)->trusts('10.0.0.1'), $wide);
        }
    }

    /** Masked as an IPv6 /48, a mapped address was `::`: every IPv4 visitor of the listener one address. */
    public function testUnderPrivacyAMappedVisitorIsMaskedAsItsIpv4Block(): void
    {
        self::assertSame('198.51.100.0', StoredVisitorIp::mask(VisitorIp::fromServer(['REMOTE_ADDR' => '::ffff:198.51.100.9'], TrustedProxies::none())));
    }

    public function testARedirectorRuleAndAReportFilterMatchEitherForm(): void
    {
        self::assertTrue(IpCriterion::contains(['::ffff:198.51.100.9'], '198.51.100.9'));
        self::assertTrue(IpCriterion::contains(['198.51.100.9'], '::ffff:198.51.100.9'));
        self::assertSame('198.51.100.9', IpCriterion::normalize('::ffff:198.51.100.9')['value']);

        foreach (['198.51.100.9', '::ffff:198.51.100.9'] as $typed) {
            [, $binds] = ReportFilter::where(['ip' => $typed], static fn (): string => 'UTC', ['ip_id' => 'c.ip_id']);
            self::assertContains('198.51.100.9', $binds, $typed);
            self::assertContains((string) inet_pton('::ffff:198.51.100.9'), $binds, $typed);
        }
    }
}
