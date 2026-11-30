<?php

declare(strict_types=1);

namespace Tests\Rotator;

use PHPUnit\Framework\TestCase;
use Prosper202\Rotator\IpRange;
use Tests\Support\Property;

/**
 * An IP range holds exactly the addresses its notation names, checked
 * against whole-number arithmetic on every address of a /16
 * (documentation/invariants/rotator.md, ROTATOR-10 and ROTATOR-11).
 *
 * IpRange compares packed strings; the model here is ip2long() and a
 * shift, which share no code with it.
 */
final class IpRangeExhaustiveTest extends TestCase
{
    private const BASE = '198.51.100.77';

    public function testACidrBlockHoldsExactlyTheAddressesThatShareItsPrefix(): void
    {
        $base = ip2long(self::BASE);
        $inside = ip2long('198.51.0.0');
        $cases = static function () use ($base, $inside): iterable {
            for ($prefix = 0; $prefix <= 32; $prefix++) {
                // Every address of 198.51.0.0/16, and one bit away from the base in the other sixteen.
                for ($low = 0; $low < 65536; $low++) {
                    yield [$prefix, $inside + $low];
                }
                for ($bit = 16; $bit < 32; $bit++) {
                    yield [$prefix, $base ^ (1 << $bit)];
                }
            }
        };

        $checked = Property::exhaust(
            'contains("198.51.100.77/p", a) is whether a and the base share their first p bits',
            $cases(),
            static function (array $case) use ($base): void {
                [$prefix, $address] = $case;
                $expected = $prefix === 0 || ($address >> (32 - $prefix)) === ($base >> (32 - $prefix));
                if (IpRange::contains(self::BASE . '/' . $prefix, long2ip($address)) !== $expected) {
                    self::fail(long2ip($address) . ' in ' . self::BASE . "/$prefix should be " . var_export($expected, true));
                }
            }
        );

        self::assertSame(33 * (65536 + 16), $checked);
    }

    public function testANetmaskIsItsPrefixAndAPartialNetworkItsPaddedOne(): void
    {
        $inside = ip2long('198.51.0.0');
        $cases = static function () use ($inside): iterable {
            for ($prefix = 0; $prefix <= 32; $prefix++) {
                for ($low = 0; $low < 65536; $low += 251) {
                    yield [$prefix, $inside + $low];
                }
            }
        };

        Property::exhaust(
            'address/netmask reads as address/prefix for each of the 33 contiguous netmasks',
            $cases(),
            static function (array $case): void {
                [$prefix, $address] = $case;
                $netmask = long2ip($prefix === 0 ? 0 : (0xFFFFFFFF << (32 - $prefix)) & 0xFFFFFFFF);
                self::assertSame(
                    IpRange::contains(self::BASE . '/' . $prefix, long2ip($address)),
                    IpRange::contains(self::BASE . '/' . $netmask, long2ip($address))
                );
            }
        );

        foreach (['198.51/16' => '198.51.0.0/16', '198/8' => '198.0.0.0/8', '198.51.100/24' => '198.51.100.0/24'] as $partial => $whole) {
            foreach (['198.51.100.9', '198.51.101.9', '198.52.0.0', '199.0.0.1'] as $ip) {
                self::assertSame(IpRange::contains($whole, $ip), IpRange::contains($partial, $ip), "$partial against $ip");
            }
        }
    }

    public function testASpanHoldsExactlyTheAddressesFromItsFirstToItsLast(): void
    {
        $net = ip2long('198.51.100.0');
        $cases = static function (): iterable {
            for ($low = 0; $low < 256; $low++) {
                for ($high = $low; $high < 256; $high++) {
                    yield [$low, $high];
                }
            }
        };

        $checked = Property::exhaust(
            'contains("a-b", x) is a <= x <= b, at both ends and one address outside each',
            $cases(),
            static function (array $span) use ($net): void {
                [$low, $high] = $span;
                $range = long2ip($net + $low) . '-' . long2ip($net + $high);
                foreach ([$low - 1, $low, intdiv($low + $high, 2), $high, $high + 1] as $x) {
                    $expected = $x >= $low && $x <= $high;
                    if (IpRange::contains($range, long2ip($net + $x)) !== $expected) {
                        self::fail(long2ip($net + $x) . " in $range should be " . var_export($expected, true));
                    }
                }
            }
        );

        self::assertSame(256 * 257 / 2, $checked);
        self::assertFalse(IpRange::isRange('198.51.100.9-198.51.100.8'), 'a span that ends before it starts is no range');
    }

    public function testATrailingWildcardIsItsBlock(): void
    {
        $inside = ip2long('198.51.0.0');
        foreach (['198.51.100.*' => 24, '198.51.*.*' => 16, '198.*.*.*' => 8, '*.*.*.*' => 0] as $wildcard => $prefix) {
            for ($low = 0; $low < 65536; $low += 7) {
                $ip = long2ip($inside + $low);
                self::assertSame(IpRange::contains(self::BASE . '/' . $prefix, $ip), IpRange::contains($wildcard, $ip), "$wildcard against $ip");
            }
            self::assertSame($prefix <= 8, IpRange::contains($wildcard, '198.52.0.1'));
        }
    }
}
