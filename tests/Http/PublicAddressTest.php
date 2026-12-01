<?php

declare(strict_types=1);

namespace Tests\Http;

use PHPUnit\Framework\TestCase;
use Prosper202\Http\PublicAddress;

/**
 * One answer to "is this address public", whatever the PHP build: the
 * ranges FILTER_FLAG_NO_RES_RANGE judged differently before and after PHP
 * 8.3.16 are named, and an IPv4-mapped address is judged as its IPv4 address.
 */
final class PublicAddressTest extends TestCase
{
    /** @return array<string, array{0: string, 1: ?string}> address => what of() answers */
    public static function addresses(): array
    {
        return [
            // Public: the positive controls, the ranges' neighbours, and IPv4 documentation addresses (every build passes them).
            'IPv4' => ['8.8.4.4', '8.8.4.4'],
            'IPv4 documentation' => ['198.51.100.7', '198.51.100.7'],
            'below shared' => ['100.63.255.9', '100.63.255.9'],
            'above shared' => ['100.128.0.9', '100.128.0.9'],
            'below benchmarking' => ['198.17.255.9', '198.17.255.9'],
            'last before multicast' => ['223.255.255.9', '223.255.255.9'],
            'IPv6' => ['2606:4700:4700::1111', '2606:4700:4700::1111'],
            'below IPv6 documentation' => ['2001:db7:ffff::7', '2001:db7:ffff::7'],
            'above IPv6 documentation' => ['2001:db9::7', '2001:db9::7'],
            'above ORCHID' => ['2001:20::7', '2001:20::7'],
            // IPv4-mapped: judged as, and answered as, the IPv4 address it carries.
            'mapped public' => ['::ffff:8.8.4.4', '8.8.4.4'],
            'mapped public, hex' => ['::ffff:808:404', '8.8.4.4'],
            'mapped private' => ['::ffff:10.0.0.9', null],
            'mapped loopback' => ['::ffff:127.0.0.1', null],
            'mapped link-local' => ['::ffff:169.254.1.1', null],
            'mapped shared' => ['::ffff:100.64.0.9', null],
            // The IPv6 ranges PHP 8.3.16 stopped refusing: refused here on every build.
            'IPv6 documentation' => ['2001:db8::7', null],
            'IPv6 documentation, top' => ['2001:db8:ffff:ffff:ffff:ffff:ffff:ffff', null],
            'ORCHID' => ['2001:10::7', null],
            'ORCHID, top' => ['2001:1f:ffff::7', null],
            '3ff3::/16' => ['3ff3::7', null],
            '5f::/16' => ['5f::7', null],
            // Not public on any build.
            'private' => ['10.0.0.9', null],
            'private 172' => ['172.31.255.9', null],
            'private 192' => ['192.168.1.1', null],
            'this network' => ['0.1.2.3', null],
            'loopback' => ['127.0.0.1', null],
            'link-local' => ['169.254.0.9', null],
            'shared' => ['100.64.0.9', null],
            'IETF protocol' => ['192.0.0.9', null],
            'benchmarking' => ['198.19.255.9', null],
            'multicast' => ['224.0.0.9', null],
            'reserved' => ['240.0.0.1', null],
            'broadcast' => ['255.255.255.255', null],
            'unspecified' => ['::', null],
            'IPv6 loopback' => ['::1', null],
            'unique-local' => ['fd00::9', null],
            'IPv6 link-local' => ['fe80::9', null],
            'IPv6 multicast' => ['ff02::1', null],
            'NAT64' => ['64:ff9b::a00:9', null],
            'local NAT64' => ['64:ff9b:1::a00:9', null],
            '6to4' => ['2002:a00:9::1', null],
            'Teredo' => ['2001:0:4136:e378:8000:63bf:3fff:fdd2', null],
            'not an address' => ['shop.example.com', null],
            'empty' => ['', null],
            'an address with a port' => ['8.8.4.4:80', null],
        ];
    }

    /** @dataProvider addresses */
    public function testTheAnswerIsTheSameOnEveryBuild(string $address, ?string $public): void
    {
        self::assertSame($public, PublicAddress::of($address));
        self::assertSame($public !== null, PublicAddress::is($address));
    }
}
