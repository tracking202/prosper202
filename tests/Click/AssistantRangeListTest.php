<?php

declare(strict_types=1);

namespace Tests\Click;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\AssistantRangeList;

/**
 * An operator's published address list read into networks (AssistantRangeList):
 * the shape all three operators publish, IPv4 and IPv6, and every way a list
 * can fail to read refused whole, naming the entry, rather than read in part
 * or wider than written. Addresses are from the documentation ranges.
 */
final class AssistantRangeListTest extends TestCase
{
    private const PUBLISHED = <<<'JSON'
        {
          "creationTime": "2026-12-08T00:00:00Z",
          "prefixes": [
            { "ipv4Prefix": "192.0.2.0/24" },
            { "ipv4Prefix": "198.51.100.7/32" },
            { "ipv6Prefix": "2001:db8:4c12::/48" }
          ]
        }
        JSON;

    public function testAPublishedListReadsWithItsCreationTime(): void
    {
        $list = AssistantRangeList::parse(self::PUBLISHED);

        self::assertSame('2026-12-08T00:00:00Z', $list->creationTime);
        self::assertSame(['192.0.2.0/24', '198.51.100.7/32', '2001:db8:4c12::/48'], $list->prefixes());
    }

    public function testAnAddressIsInTheListOnlyInsideAPublishedNetwork(): void
    {
        $list = AssistantRangeList::parse(self::PUBLISHED);

        self::assertTrue($list->contains('192.0.2.1'));
        self::assertTrue($list->contains('192.0.2.255'));
        self::assertFalse($list->contains('192.0.3.0'));
        self::assertTrue($list->contains('198.51.100.7'));
        self::assertFalse($list->contains('198.51.100.8'), 'a /32 names one address');
        self::assertTrue($list->contains('2001:db8:4c12:ffff::1'));
        self::assertFalse($list->contains('2001:db8:4c13::1'));
        self::assertTrue($list->contains('::ffff:192.0.2.9'), 'an IPv4-mapped IPv6 address is its IPv4 address');
        self::assertFalse($list->contains('::ffff:203.0.113.1'));
    }

    public function testAnAddressThatDoesNotReadIsInNoList(): void
    {
        $list = AssistantRangeList::parse(self::PUBLISHED);

        foreach (['', 'unknown', '192.0.2', '192.0.2.1/24', '192.0.2.1, 10.0.0.1', '0300.0.2.1'] as $address) {
            self::assertFalse($list->contains($address), var_export($address, true));
        }
    }

    public function testHostBitsInAPrefixAreClearedNotWidened(): void
    {
        $list = AssistantRangeList::parse('{"prefixes":[{"ipv4Prefix":"192.0.2.77/30"}]}');

        self::assertSame(['192.0.2.76/30'], $list->prefixes());
        self::assertTrue($list->contains('192.0.2.79'));
        self::assertFalse($list->contains('192.0.2.80'));
    }

    /** Amazon's lists name addresses with no length; no other list may. */
    public function testABareAddressIsOneAddressAndOnlyWhereItIsAllowed(): void
    {
        $json = '{"prefixes":[{"ipv4Prefix":"192.0.2.7"},{"ipv6Prefix":"2001:db8::7"},{"ipv4Prefix":"198.51.100.0/24"}]}';
        $list = AssistantRangeList::parse($json, true);
        self::assertSame(['192.0.2.7/32', '2001:db8::7/128', '198.51.100.0/24'], $list->prefixes());
        self::assertFalse($list->contains('192.0.2.8'));
        try {
            AssistantRangeList::parse('{"prefixes":[{"ipv4Prefix":"2001:db8::7"}]}', true);
            self::fail('an IPv6 address read as an IPv4 one');
        } catch (\UnexpectedValueException $e) {
            self::assertStringContainsString('prefixes.0.ipv4Prefix', $e->getMessage());
        }
        $this->expectException(\UnexpectedValueException::class);
        AssistantRangeList::parse($json);
    }

    public function testAStoredListReadsBackAsTheSameNetworks(): void
    {
        $list = AssistantRangeList::parse(self::PUBLISHED);
        $again = AssistantRangeList::fromPrefixes($list->prefixes(), $list->creationTime);

        self::assertSame($list->prefixes(), $again->prefixes());
        self::assertSame($list->creationTime, $again->creationTime);
    }

    /** @return array<string, array{string, string}> */
    public static function unreadableLists(): array
    {
        return [
            'not JSON' => ['<html>', 'not JSON'],
            'a JSON list' => ['[{"ipv4Prefix":"192.0.2.0/24"}]', 'not a JSON object'],
            'no prefixes' => ['{"creationTime":"x"}', 'prefixes is missing'],
            'prefixes not a list' => [
                '{"prefixes":{"a":{"ipv4Prefix":"192.0.2.0/24"}}}',
                'prefixes is missing or not a list',
            ],
            'an empty list' => ['{"prefixes":[]}', 'names no prefix'],
            'an entry not an object' => ['{"prefixes":["192.0.2.0/24"]}', 'prefixes.0 is not an object'],
            'an entry with neither key' => ['{"prefixes":[{"ipPrefix":"192.0.2.0/24"}]}', 'prefixes.0 names neither'],
            'an entry with both keys' => [
                '{"prefixes":[{"ipv4Prefix":"192.0.2.0/24","ipv6Prefix":"2001:db8::/32"}]}',
                'prefixes.0 names neither or both',
            ],
            'a number' => ['{"prefixes":[{"ipv4Prefix":3221225984}]}', 'prefixes.0.ipv4Prefix is not a string'],
            'no length' => ['{"prefixes":[{"ipv4Prefix":"192.0.2.0"}]}', 'is not an address/length prefix'],
            'an IPv6 address as IPv4' => ['{"prefixes":[{"ipv4Prefix":"2001:db8::/32"}]}', 'is not an IPv4 address'],
            'an IPv4 address as IPv6' => ['{"prefixes":[{"ipv6Prefix":"192.0.2.0/24"}]}', 'is not an IPv6 address'],
            'a leading zero' => ['{"prefixes":[{"ipv4Prefix":"192.0.02.0/24"}]}', 'is not an IPv4 address'],
            'a later entry' => [
                '{"prefixes":[{"ipv4Prefix":"192.0.2.0/24"},{"ipv4Prefix":"192.0.2.0/24 "}]}',
                'prefixes.1.ipv4Prefix',
            ],
            'longer than the address' => ['{"prefixes":[{"ipv4Prefix":"192.0.2.0/33"}]}', 'outside /8 to /32'],
            'everyone (IPv4)' => ['{"prefixes":[{"ipv4Prefix":"0.0.0.0/0"}]}', 'outside /8 to /32'],
            'wider than /8' => ['{"prefixes":[{"ipv4Prefix":"128.0.0.0/7"}]}', 'outside /8 to /32'],
            'everyone (IPv6)' => ['{"prefixes":[{"ipv6Prefix":"::/0"}]}', 'outside /16 to /128'],
            'a creationTime that is not text' => [
                '{"creationTime":5,"prefixes":[{"ipv4Prefix":"192.0.2.0/24"}]}',
                'creationTime',
            ],
        ];
    }

    /** @dataProvider unreadableLists */
    public function testAListThatDoesNotReadIsRefusedNamingWhy(string $json, string $why): void
    {
        try {
            AssistantRangeList::parse($json);
        } catch (\UnexpectedValueException $e) {
            self::assertStringContainsString($why, $e->getMessage());

            return;
        }
        self::fail('read a list that does not: ' . $json);
    }

    public function testAListLongerThanTheCapIsRefused(): void
    {
        $prefixes = [];
        for ($i = 0; $i <= AssistantRangeList::MAX_PREFIXES; $i++) {
            $prefixes[] = ['ipv4Prefix' => long2ip(0x0A000000 + $i) . '/32'];
        }
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('more than ' . AssistantRangeList::MAX_PREFIXES);
        AssistantRangeList::parse((string) json_encode(['prefixes' => $prefixes]));
    }

    public function testAStoredPrefixThatDoesNotReadIsRefused(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('prefix 1');
        AssistantRangeList::fromPrefixes(['192.0.2.0/24', '192.0.2.0'], null);
    }
}
