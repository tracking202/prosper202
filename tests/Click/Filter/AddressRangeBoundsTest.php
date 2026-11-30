<?php

declare(strict_types=1);

namespace Tests\Click\Filter;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\Filter\AddressRange;
use Random\Randomizer;
use Tests\Support\Property;

/**
 * A block's first and last address are the block's
 * (documentation/invariants/click.md, CLICK-08 and CLICK-09): the click
 * filter's list is matched in SQL by `range_start <= address <= range_end`,
 * so a last address one bit off counts or filters the neighbouring block.
 */
final class AddressRangeBoundsTest extends TestCase
{
    /**
     * AddressRange::masked() reads one byte of the address at a time, so its
     * whole behaviour is its answer for every (family, prefix, byte position,
     * byte value): each is asked here, with the other bytes zero.
     */
    public function testEveryByteOfABlocksLastAddressIsTheStartWithItsHostBitsSet(): void
    {
        $checked = Property::exhaust(
            'end = start | ~mask(prefix), for every prefix, byte position and byte value',
            (static function (): iterable {
                foreach ([4 => 32, 6 => 128] as $family => $bits) {
                    for ($prefix = 0; $prefix <= $bits; $prefix++) {
                        for ($position = 0; $position < $bits / 8; $position++) {
                            for ($byte = 0; $byte < 256; $byte++) {
                                yield [$family, $bits, $prefix, $position, $byte];
                            }
                        }
                    }
                }
            })(),
            static function (array $case): void {
                [$family, $bits, $prefix, $position, $byte] = $case;
                $start = str_repeat("\0", intdiv($bits, 8));
                $start[$position] = chr($byte);
                $range = AddressRange::fromStored($family, $start, $prefix);

                self::assertSame($start, $range->start);
                self::assertSame(bin2hex($start | ~self::mask($bits, $prefix)), bin2hex($range->end));
            }
        );

        self::assertSame(33 * 4 * 256 + 129 * 16 * 256, $checked);
    }

    public function testABlockHoldsExactlyTheAddressesThatShareItsPrefix(): void
    {
        Property::forAll(
            'parse(block) starts at the block, ends at its last address, prints back, and contains(x) iff x has its prefix',
            static function (Randomizer $r): array {
                $family = $r->getInt(0, 1) === 0 ? 4 : 6;
                $bits = $family === 4 ? 32 : 128;
                $prefix = $r->getInt($family === 4 ? AddressRange::IPV4_WIDEST : AddressRange::IPV6_WIDEST, $bits);
                $address = $r->getBytes(intdiv($bits, 8));
                if ($family === 6 && substr($address, 0, 2) === "\0\0") {
                    $address[0] = "\x20";
                }
                // Half the probes are near the block: the block's own address with its low bits changed.
                $probe = $r->getInt(0, 1) === 0
                    ? $r->getBytes(intdiv($bits, 8))
                    : $address ^ str_pad(chr(1 << $r->getInt(0, 7)), intdiv($bits, 8), "\0", $r->getInt(0, 1) === 0 ? STR_PAD_LEFT : STR_PAD_RIGHT);

                return [$bits, $prefix, bin2hex($address), bin2hex($probe)];
            },
            static function (array $case): void {
                [$bits, $prefix, $address, $probe] = $case;
                $address = (string) hex2bin($address);
                $probe = (string) hex2bin($probe);
                $mask = self::mask($bits, $prefix);
                $start = $address & $mask;
                $text = inet_ntop($start) . '/' . $prefix;

                $range = AddressRange::parse($text);
                self::assertSame(bin2hex($start), bin2hex($range->start));
                self::assertSame(bin2hex($start | ~$mask), bin2hex($range->end));
                self::assertLessThanOrEqual(0, strcmp($range->start, $range->end));
                self::assertSame($prefix, $range->prefix);

                $again = AddressRange::parse($range->text());
                self::assertSame([$range->family, $range->start, $range->end, $range->prefix], [$again->family, $again->start, $again->end, $again->prefix]);
                $stored = AddressRange::fromStored($range->family, $range->start, $range->prefix);
                self::assertSame($range->end, $stored->end);

                self::assertSame(($probe & $mask) === $start, $range->contains($probe), bin2hex($probe) . ' in ' . $text);
                self::assertTrue($range->contains($range->start));
                self::assertTrue($range->contains($range->end));
                self::assertFalse($range->contains(strlen($probe) === 4 ? str_repeat("\0", 12) . $probe : substr($probe, 0, 4)));

                // An address inside a block that is not its start is refused, naming the block.
                if (($address & $mask) !== $address) {
                    try {
                        AddressRange::parse(inet_ntop($address) . '/' . $prefix);
                        self::fail('a block that does not start at its address was read');
                    } catch (\InvalidArgumentException $e) {
                        self::assertStringContainsString($text, $e->getMessage());
                    }
                }
            },
            2000
        );
    }

    /** An IPv4 click that arrived written as IPv6 is compared as IPv4, and every other address as itself. */
    public function testAMappedAddressIsMatchedAsItsIpv4(): void
    {
        Property::forAll(
            'packedForMatch(::ffff:a.b.c.d) is packedForMatch(a.b.c.d)',
            static fn (Randomizer $r): string => (string) inet_ntop($r->getBytes(4)),
            static function (string $ipv4): void {
                self::assertSame(inet_pton($ipv4), AddressRange::packedForMatch($ipv4));
                self::assertSame(inet_pton($ipv4), AddressRange::packedForMatch('::ffff:' . $ipv4));
                self::assertSame(16, strlen((string) AddressRange::packedForMatch('2001:db8::' . $ipv4)));
            },
            300
        );
    }

    private static function mask(int $bits, int $prefix): string
    {
        $mask = '';
        foreach (str_split(str_repeat('1', $prefix) . str_repeat('0', $bits - $prefix), 8) as $byte) {
            $mask .= chr((int) bindec($byte));
        }

        return $mask;
    }
}
